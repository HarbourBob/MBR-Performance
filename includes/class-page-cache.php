<?php
/**
 * Full Page Cache — engine.
 *
 * Stores the finished HTML of a rendered page as a static file, so subsequent
 * visitors are served that file instead of booting WordPress again.
 *
 * Two serving paths exist, fastest first:
 *
 *   1. .htaccess (MBRPE_Page_Cache_Rules) — Apache/LiteSpeed serve the file with
 *      no PHP at all. Microseconds.
 *   2. advanced-cache.php (MBRPE_Page_Cache_Dropin) — PHP starts but WordPress
 *      does not. Single-digit milliseconds. Works on every host, including Nginx.
 *
 * This class is the third path and the only *writer*. It runs inside a fully
 * booted WordPress, which is what lets it answer questions the other two cannot:
 * is this a 404, is the post password-protected, did a plugin just set a cookie.
 *
 * WHY THE BUFFER OPENS SO EARLY.
 *
 * MBR Performance already opens output buffers in five other modules — HTML
 * minify at template_redirect 99, Used CSS at 1, Mode B at 1, Google Fonts strip
 * at 1, and so on. PHP flushes nested buffers innermost-first, so whichever
 * buffer opens *first* is the one that receives everybody else's finished
 * output. To cache the same HTML the visitor actually gets — minified, with
 * unused CSS already stripped — this buffer must be the outermost one. Hence
 * priority PHP_INT_MIN on template_redirect, and hence the cacheability decision
 * being deferred to buffer-close time rather than made at open time.
 *
 * MEMBER COPIES (2.3.2).
 *
 * With the member cache switched on, logged-in members who cannot edit posts
 * get pages cached for them alone. Each copy sits next to the shared copy of
 * the same URL as index~{session}.php — so purging a URL clears every
 * member's copy with it — keyed by a hash of the member's login cookie, which
 * only the exact cookie WordPress issued can reproduce. Copies last for less
 * than the life of a nonce, are retired together whenever something about the
 * member changes (see purge_member()), and carry WordPress's no-store headers.
 *
 * @package MBRPE
 * @since   2.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MBRPE_Page_Cache {

	/**
	 * Cache-key algorithm version.
	 *
	 * MUST match MBRPE_CACHE_KEY_ALGO in includes/dropins/advanced-cache.php.
	 * Bump both together whenever file_path() changes shape, or the drop-in will
	 * read from one filename while this class writes to another and the hit rate
	 * silently drops to zero.
	 */
	const KEY_ALGO = 1;

	/**
	 * Directory name under wp-content/cache/.
	 */
	const CACHE_SLUG = 'mbr-performance';

	/**
	 * Default TTL in seconds. 0 = entries live until purged.
	 */
	const DEFAULT_TTL = 0;

	/**
	 * Version of the cache-root .htaccess guard. Bump when its rules change;
	 * protect_dir() rewrites any guard that lacks the current marker.
	 *
	 * @since 2.0.2
	 */
	const GUARD_VERSION = 2;

	/**
	 * Member-copy key algorithm version.
	 *
	 * MUST match MBRPE_CACHE_MEMBER_ALGO in includes/dropins/advanced-cache.php.
	 *
	 * @since 2.3.2
	 */
	const MEMBER_ALGO = 1;

	/**
	 * First bytes of every member copy. MUST match MBRPE_CACHE_MEMBER_HEADER.
	 *
	 * @since 2.3.2
	 */
	const MEMBER_HEADER = '<?php exit; __halt_compiler();';

	/**
	 * Longest a member copy is kept, in seconds.
	 *
	 * A WordPress nonce stays valid for at least half its lifetime — twelve
	 * hours by default — so a copy younger than that never carries a nonce
	 * that has stopped working. Ten hours leaves a margin; member_ttl()
	 * shortens it further for sites that shorten nonce_life.
	 *
	 * @since 2.3.2
	 */
	const MEMBER_MAX_TTL = 36000;

	/**
	 * Member keys for the current request, false when it is not a member
	 * request, null until worked out.
	 *
	 * @since 2.3.2
	 * @var array|false|null
	 */
	private static $member = null;

	/**
	 * User the memoised member keys belong to.
	 *
	 * @since 2.3.2
	 * @var int
	 */
	private static $member_user = 0;

	/**
	 * Why the current logged-in request is not a member request.
	 *
	 * @since 2.3.2
	 * @var string
	 */
	private static $member_reason = 'logged-in';

	/**
	 * Member resets queued during this request, user ID => reason. Written
	 * at shutdown; see purge_member().
	 *
	 * @since 2.3.2
	 * @var array
	 */
	private static $members_reset = array();

	/**
	 * Whether the queued member resets have been written.
	 *
	 * @since 2.3.2
	 * @var bool
	 */
	private static $members_flushed = false;

	/**
	 * Single instance.
	 *
	 * @var MBRPE_Page_Cache
	 */
	private static $instance = null;

	/**
	 * Reason another module has asked for this response not to be stored.
	 *
	 * @since 2.1.2
	 * @var string
	 */
	private static $deferred = '';

	/**
	 * Options for the 'cache' section.
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * Reason this request will not be cached, for the debug header.
	 *
	 * @var string
	 */
	private $skip_reason = '';

	/**
	 * Whether our buffer is open.
	 *
	 * @var bool
	 */
	private $buffering = false;

	/**
	 * Get instance.
	 *
	 * @return MBRPE_Page_Cache
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->options = mbrpe()->get_options( 'cache' );

		// Admin-side wiring runs even when caching is switched off, so the tab
		// can still report status and offer a purge.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_menu' ), 100 );

		if ( ! self::is_enabled() ) {
			return;
		}

		// Outermost buffer. See the class docblock for why PHP_INT_MIN.
		add_action( 'template_redirect', array( $this, 'start_buffer' ), PHP_INT_MIN );

		// Fallback serving for installs where the drop-in could not be written
		// (no filesystem write access to wp-content, WP_CACHE locked by the
		// host). Slower than the drop-in — WordPress has already loaded — but it
		// still skips the theme, the main query and every front-end plugin hook.
		if ( ! MBRPE_Page_Cache_Dropin::is_active() ) {
			add_action( 'template_redirect', array( $this, 'maybe_serve_fallback' ), PHP_INT_MIN + 1 );
		}

		// Hourly sweep for TTL-expired entries. The drop-in checks mtime on read,
		// but .htaccess-served hits never reach PHP, so expiry has to be enforced
		// by deletion as well as by inspection.
		add_action( 'mbrpe_cache_expire', array( __CLASS__, 'purge_expired' ) );
		add_action( 'mbrpe_cache_expire', array( __CLASS__, 'sweep_locks' ) );
	}

	// =====================================================================
	// Status
	// =====================================================================

	/**
	 * Is page caching switched on AND safe to run?
	 *
	 * A competing page cache is a hard block, not a warning. Two page caches on
	 * one site produce stale content that neither plugin can explain, and the
	 * support burden lands on whichever one the user installed most recently.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$opts = mbrpe()->get_options( 'cache' );
		if ( empty( $opts['enabled'] ) ) {
			return false;
		}

		if ( self::competing_cache() ) {
			return false;
		}

		return true;
	}

	/**
	 * Detect another active full-page cache.
	 *
	 * Deliberately narrower than MBRPE_Conflict_Detector: that class lists
	 * *overlapping* optimisations for the user to reconcile at their leisure.
	 * This one lists plugins that would fight us for the same HTML, and blocks.
	 *
	 * @return string|false Label of the competing plugin, or false.
	 */
	public static function competing_cache() {
		$suspects = array(
			'WP Rocket'        => array( 'constant' => 'WP_ROCKET_VERSION' ),
			'LiteSpeed Cache'  => array( 'constant' => 'LSCWP_V' ),
			'W3 Total Cache'   => array( 'constant' => 'W3TC' ),
			'WP Super Cache'   => array( 'function' => 'wp_cache_is_enabled' ),
			'Cache Enabler'    => array( 'class' => 'Cache_Enabler' ),
			'WP Fastest Cache' => array( 'class' => 'WpFastestCache' ),
			'FlyingPress'      => array( 'constant' => 'FLYING_PRESS_VERSION' ),
			'Surge'            => array( 'function' => 'surge_is_enabled' ),
			'Breeze'           => array( 'constant' => 'BREEZE_VERSION' ),
			'Swift Performance' => array( 'class' => 'Swift_Performance' ),
		);

		foreach ( $suspects as $label => $signal ) {
			if ( ! empty( $signal['constant'] ) && defined( $signal['constant'] ) ) {
				return $label;
			}
			if ( ! empty( $signal['class'] ) && class_exists( $signal['class'] ) ) {
				return $label;
			}
			if ( ! empty( $signal['function'] ) && function_exists( $signal['function'] ) ) {
				return $label;
			}
		}

		// SiteGround Optimizer only conflicts when its own file cache is on.
		if ( defined( 'SiteGround_Optimizer\VERSION' ) && get_option( 'siteground_optimizer_file_caching', false ) ) {
			return 'SiteGround Optimizer (file caching)';
		}

		return false;
	}

	/**
	 * Absolute path to the cache root.
	 *
	 * @return string
	 */
	public static function cache_dir() {
		/**
		 * Filter the page cache directory.
		 *
		 * @since 2.0.0
		 * @param string $dir Absolute path, no trailing slash.
		 */
		return apply_filters( 'mbrpe_cache_dir', WP_CONTENT_DIR . '/cache/' . self::CACHE_SLUG );
	}

	// =====================================================================
	// Cache key — MUST mirror advanced-cache.php
	// =====================================================================

	/**
	 * Resolve the on-disk path for the current request.
	 *
	 * Deliberately a near-copy of mbrpe_cache_file_path() and its helpers in the
	 * drop-in. They cannot share code — the drop-in runs before any of this
	 * exists — so they are kept side by side and versioned together via
	 * KEY_ALGO. If you edit one, edit the other.
	 *
	 * @return string Absolute file path, or '' if this request has no valid key.
	 */
	public static function current_file_path() {
		$path = self::request_path();
		if ( false === $path ) {
			return '';
		}

		$config = MBRPE_Page_Cache_Dropin::build_config();

		if ( ! self::path_is_canonical( $path, $config ) ) {
			return '';
		}

		$qs_key = self::query_key( $config );
		if ( false === $qs_key ) {
			return '';
		}

		$host = self::resolve_host( $config );
		if ( '' === $host ) {
			return '';
		}

		$scheme = self::resolve_scheme( $config );
		$mobile = ! empty( $config['vary_mobile'] ) && self::is_mobile( $config );
		return self::shared_file_path( self::cache_dir(), $scheme, $host, $path, $qs_key, $mobile );
	}

	/** Build the filename from validated cache key components. */
	public static function shared_file_path( $root, $scheme, $host, $path, $qs_key, $mobile ) {
		$variant = 'index';
		if ( $mobile ) {
			$variant .= '-mobile';
		}
		if ( '' !== $qs_key ) {
			$variant .= '-' . $qs_key;
		}

		return $root . '/' . $scheme . '/' . $host . '/' . trim( $path, '/' ) . '/' . $variant . '.html';
	}

	/**
	 * Resolve the scheme directory. Mirror of mbrpe_cache_resolve_scheme().
	 *
	 * Previously this side used is_ssl() while the drop-in derived the scheme
	 * from the request, forwarded proxy headers included. The two could
	 * disagree, which meant the writer populated one branch and the reader
	 * looked in the other. Both now read the scheme the plugin pinned into the
	 * config from home_url().
	 *
	 * @since 2.0.1
	 * @param array $config Compiled config.
	 * @return string 'https' or 'http'.
	 */
	public static function resolve_scheme( $config ) {
		if ( isset( $config['scheme'] ) && in_array( $config['scheme'], array( 'http', 'https' ), true ) ) {
			return $config['scheme'];
		}

		if ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTPS'] ) ) ) ) {
			return 'https';
		}
		if ( isset( $_SERVER['SERVER_PORT'] ) && '443' === (string) sanitize_text_field( wp_unslash( $_SERVER['SERVER_PORT'] ) ) ) {
			return 'https';
		}

		if ( ! empty( $config['trust_proxy'] ) ) {
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) ) ) {
				return 'https';
			}
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_SSL'] ) && 'on' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_SSL'] ) ) ) ) {
				return 'https';
			}
		}

		return 'http';
	}

	/**
	 * Resolve the host directory. Mirror of mbrpe_cache_resolve_host().
	 *
	 * @since 2.0.1
	 * @param array $config Compiled config.
	 * @return string Host, or '' if this request should not be cached.
	 */
	public static function resolve_host( $config ) {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		if ( '' === $host || strlen( $host ) > 253 ) {
			return '';
		}

		if ( ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$/', $host ) ) {
			return '';
		}
		if ( false !== strpos( $host, '..' ) ) {
			return '';
		}

		if ( ! empty( $config['hosts'] ) && is_array( $config['hosts'] ) ) {
			if ( ! in_array( $host, $config['hosts'], true ) ) {
				return '';
			}
		}

		return $host;
	}

	/**
	 * Mobile detection. Mirror of mbrpe_cache_is_mobile().
	 *
	 * Uses the same pattern the drop-in uses rather than wp_is_mobile(), so a
	 * filtered mobile_agents value cannot make the two sides disagree about
	 * which variant a request belongs to.
	 *
	 * @since 2.0.1
	 * @param array $config Compiled config.
	 * @return bool
	 */
	public static function is_mobile( $config ) {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $agent ) {
			return false;
		}

		$pattern = ! empty( $config['mobile_agents'] )
			? (string) $config['mobile_agents']
			: 'Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi';

		return (bool) preg_match( '#' . str_replace( '#', '\#', $pattern ) . '#i', $agent );
	}

	/**
	 * Normalised request path. Mirror of mbrpe_cache_request_path().
	 *
	 * @return string|false
	 */
	public static function request_path() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		return self::normalise_path( $request_uri );
	}

	/** Resolve a cache path without consulting the current request. */
	public static function normalise_path( $request_uri ) {
		// Deliberately NOT wp_parse_url(). It reads a leading "//" as a
		// protocol-relative host, so "//evil.com/x/" parses to the path "/x/" —
		// two different URLs collapsing onto one cache key, which is a poisoning
		// vector. Cutting at the first ? or # is unambiguous.
		$cut  = strcspn( $request_uri, '?#' );
		$path = substr( $request_uri, 0, $cut );
		if ( '' === $path ) {
			$path = '/';
		}

		$decoded = rawurldecode( $path );

		if ( false !== strpos( $decoded, '..' ) ) {
			return false;
		}
		if ( false !== strpos( $decoded, "\0" ) || false !== strpos( $decoded, '\\' ) ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $decoded ) ) {
			return false;
		}

		$decoded = '/' . ltrim( preg_replace( '#/+#', '/', $decoded ), '/' );

		if ( ! preg_match( '#^[A-Za-z0-9/_.~-]*$#', $decoded ) ) {
			return '/__h/' . md5( $decoded ) . '/';
		}

		return $decoded;
	}

	/**
	 * Mirror of mbrpe_cache_path_is_canonical().
	 *
	 * @param string $path   Normalised path.
	 * @param array  $config Drop-in config.
	 * @return bool
	 */
	public static function path_is_canonical( $path, $config ) {
		if ( '/' === $path ) {
			return true;
		}
		if ( ! isset( $config['trailing_slash'] ) || null === $config['trailing_slash'] ) {
			return true;
		}
		if ( false !== strpos( basename( $path ), '.' ) ) {
			return true;
		}

		$has_slash = ( '/' === substr( $path, -1 ) );

		return $config['trailing_slash'] ? $has_slash : ! $has_slash;
	}

	/** Exact and wildcard exclusions shared with the admin inspector. */
	public static function path_is_excluded( $path, $config ) {
		foreach ( (array) $config['exclude_uris'] as $rule ) {
			$rule = trim( (string) $rule );
			if ( '' === $rule ) {
				continue;
			}
			if ( '(*)' === substr( $rule, -3 ) ) {
				if ( 0 === strpos( $path, substr( $rule, 0, -3 ) ) ) {
					return true;
				}
			} elseif ( rtrim( $path, '/' ) === rtrim( $rule, '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mirror of mbrpe_cache_query_key().
	 *
	 * @param array $config Drop-in config.
	 * @return string|false
	 */
	public static function query_key( $config ) {
		$raw = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';
		return self::query_key_for( $raw, $config );
	}

	/** Resolve the shared query variant for the supplied query string. */
	public static function query_key_for( $raw, $config ) {
		if ( '' === $raw ) {
			return '';
		}

		parse_str( $raw, $params );
		if ( empty( $params ) ) {
			return '';
		}

		if ( ! empty( $config['ignored_qs'] ) ) {
			foreach ( array_keys( $params ) as $name ) {
				foreach ( $config['ignored_qs'] as $ignored ) {
					$ignored = trim( (string) $ignored );
					if ( '' === $ignored ) {
						continue;
					}
					if ( '*' === substr( $ignored, -1 ) ) {
						if ( 0 === strpos( $name, substr( $ignored, 0, -1 ) ) ) {
							unset( $params[ $name ] );
							break;
						}
					} elseif ( $name === $ignored ) {
						unset( $params[ $name ] );
						break;
					}
				}
			}
		}

		if ( empty( $params ) ) {
			return '';
		}

		if ( empty( $config['cache_query_strings'] ) ) {
			return false;
		}

		if ( ! empty( $config['allowed_qs'] ) ) {
			foreach ( array_keys( $params ) as $name ) {
				if ( ! in_array( $name, $config['allowed_qs'], true ) ) {
					return false;
				}
			}
		}

		ksort( $params );

		return substr( md5( http_build_query( $params ) ), 0, 12 );
	}

	// =====================================================================
	// Serving (fallback path only)
	// =====================================================================

	/**
	 * Serve from cache inside WordPress, for installs without a working drop-in.
	 *
	 * @return void
	 */
	public function maybe_serve_fallback() {
		if ( ! $this->is_cacheable_request() ) {
			return;
		}

		$file = self::current_file_path();
		if ( '' === $file ) {
			return;
		}

		$member = is_user_logged_in() ? self::member() : false;
		if ( $member ) {
			$this->serve_member_fallback( self::member_file( $file, $member ), $member );
			return;
		}

		if ( ! is_readable( $file ) ) {
			return;
		}

		$mtime = filemtime( $file );
		$ttl   = $this->ttl();
		if ( $ttl > 0 && ( $mtime + $ttl ) < time() ) {
			return;
		}

		// Discard anything buffered so far (including our own buffer) so the
		// cached bytes are the only thing sent.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$this->buffering = false;

		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
		header( 'Vary: Accept-Encoding' );
		if ( isset( $_SERVER['HTTP_X_MBR_PROBE'] ) ) {
			MBRPE_Cache_Probe::report( 'P' );
		}
		if ( $this->debug_header() ) {
			header( 'X-MBR-Cache: HIT-PHP' );
			header( 'X-MBR-Cache-Age: ' . max( 0, time() - $mtime ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a known-local file; WP_Filesystem would buffer it entirely.
		readfile( $file );
		exit;
	}

	/**
	 * Fallback serving of a member copy, for installs without the drop-in.
	 *
	 * Same rules as mbrpe_cache_member_serve() in the drop-in.
	 *
	 * @since 2.3.2
	 * @param string $copy   Member copy path.
	 * @param array  $member Member keys.
	 * @return void
	 */
	private function serve_member_fallback( $copy, $member ) {
		$body = self::read_member_copy( $copy, $member );
		if ( null === $body ) {
			return;
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$this->buffering = false;

		header( 'Content-Type: text/html; charset=UTF-8' );
		nocache_headers();
		if ( $this->debug_header() ) {
			header( 'X-MBR-Cache: HIT-MEMBER-PHP' );
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a stored page.
		exit;
	}

	/**
	 * Read and decompress a member copy, if it is still good.
	 *
	 * @since 2.3.2
	 * @param string $copy   Member copy path.
	 * @param array  $member Member keys.
	 * @return string|null HTML, or null when there is no usable copy.
	 */
	public static function read_member_copy( $copy, $member ) {
		clearstatcache( true, $copy );
		$mtime = @filemtime( $copy ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $mtime || ( $mtime + self::member_ttl() ) < time() ) {
			return null;
		}

		$reset = @filemtime( self::member_marker( $member['user'] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $reset && $mtime <= $reset ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$raw = @file_get_contents( $copy );
		if ( ! is_string( $raw ) || 0 !== strpos( $raw, self::MEMBER_HEADER ) ) {
			return null;
		}

		$html = function_exists( 'gzdecode' ) ? @gzdecode( substr( $raw, strlen( self::MEMBER_HEADER ) ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return is_string( $html ) && '' !== $html ? $html : null;
	}

	// =====================================================================
	// Members (2.3.2)
	// =====================================================================

	/**
	 * Is the member cache switched on?
	 *
	 * @since 2.3.2
	 * @return bool
	 */
	public static function members_enabled() {
		$opts = mbrpe()->get_options( 'cache' );
		return ! empty( $opts['members'] ) && self::is_enabled();
	}

	/**
	 * May this user have member copies?
	 *
	 * Anyone who can edit posts — contributors and up — never does. They are
	 * the people who change the site, and they need to see what WordPress
	 * renders now, edit links and all, not a copy from earlier.
	 *
	 * @since 2.3.2
	 * @param WP_User|int $user User.
	 * @return bool
	 */
	public static function member_eligible( $user ) {
		if ( ! $user instanceof WP_User ) {
			$user = get_userdata( (int) $user );
		}
		if ( ! $user || ! $user->exists() ) {
			return false;
		}

		$eligible = ! user_can( $user, 'edit_posts' );

		/**
		 * Filter whether a logged-in user's pages may be cached for them.
		 *
		 * Return false for users whose pages change in ways WordPress cannot
		 * see — live notifications, a balance kept on another system.
		 *
		 * @since 2.3.2
		 * @param bool    $eligible Default: true unless the user can edit posts.
		 * @param WP_User $user     User.
		 */
		return (bool) apply_filters( 'mbrpe_cache_member_eligible', $eligible, $user );
	}

	/**
	 * Member keys for the current request.
	 *
	 * Only true for a logged-in member, with the member cache on, whose request
	 * carries the login cookie WordPress has verified for them. That last check
	 * is what makes the copies safe: the copy is filed under a hash of that
	 * exact cookie, so the writer can only ever file a page under the cookie of
	 * the member it was rendered for.
	 *
	 * @since 2.3.2
	 * @return array|false array( 'session' => …, 'user' => … ), or false.
	 */
	public static function member() {
		$user_id = get_current_user_id();
		if ( null !== self::$member && self::$member_user === $user_id ) {
			return self::$member;
		}

		self::$member        = false;
		self::$member_user   = $user_id;
		self::$member_reason = 'logged-in';

		if ( ! $user_id || ! self::members_enabled() ) {
			return false;
		}

		$user = wp_get_current_user();
		if ( ! self::member_eligible( $user ) ) {
			self::$member_reason = 'logged-in-staff';
			return false;
		}

		self::$member_reason = 'member-cookie';

		$config = MBRPE_Page_Cache_Dropin::build_config();
		$name   = isset( $config['member_cookie'] ) ? (string) $config['member_cookie'] : '';
		$secret = isset( $config['member_secret'] ) ? (string) $config['member_secret'] : '';
		if ( '' === $name || '' === $secret || empty( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
			return false;
		}

		// The raw cookie, byte for byte as the drop-in sees it: WordPress has
		// added slashes to $_COOKIE by now, so take them off again, and nothing
		// else — sanitising would change the value and with it the key.
		$value = wp_unslash( $_COOKIE[ $name ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$parts = explode( '|', $value );
		if ( 4 !== count( $parts ) || $parts[0] !== $user->user_login ) {
			return false;
		}
		if ( (int) wp_validate_auth_cookie( $value, 'logged_in' ) !== (int) $user->ID ) {
			return false;
		}

		self::$member_reason = '';
		self::$member        = array(
			'session' => self::member_hash( 's|' . $value, $secret ),
			'user'    => self::member_hash( 'u|' . $user->user_login, $secret ),
		);

		return self::$member;
	}

	/**
	 * Keyed hash used for member copies and reset markers.
	 *
	 * Mirror of mbrpe_cache_member_hash() in the drop-in.
	 *
	 * @since 2.3.2
	 * @param string $data   Input.
	 * @param string $secret Site secret.
	 * @return string 32 hex characters.
	 */
	public static function member_hash( $data, $secret ) {
		return substr( hash_hmac( 'sha256', $data, $secret ), 0, 32 );
	}

	/**
	 * Secret for member keys, carried to the drop-in in config.php.
	 *
	 * Derived from the site's own login salt, so it is unique to the site, needs
	 * no storage, and changes — invalidating every member copy — exactly when
	 * the salts change and every member is logged out anyway.
	 *
	 * @since 2.3.2
	 * @return string
	 */
	public static function member_secret() {
		return hash_hmac( 'sha256', 'mbrpe-member-cache', wp_salt( 'logged_in' ) );
	}

	/**
	 * Path of a member's copy of a page. Mirror of mbrpe_cache_member_file().
	 *
	 * @since 2.3.2
	 * @param string $file   Shared entry path (….html).
	 * @param array  $member Member keys.
	 * @return string
	 */
	public static function member_file( $file, $member ) {
		return substr( $file, 0, -5 ) . '~' . $member['session'] . '.php';
	}

	/**
	 * Is this file name a member copy?
	 *
	 * @since 2.3.2
	 * @param string $name File name.
	 * @return bool
	 */
	public static function is_member_copy( $name ) {
		return (bool) preg_match( '/~[0-9a-f]{32}\.php$/', (string) $name );
	}

	/**
	 * Path of a member's reset marker.
	 *
	 * @since 2.3.2
	 * @param string $user_hash Member's user hash.
	 * @return string
	 */
	public static function member_marker( $user_hash ) {
		return self::cache_dir() . '/members/' . $user_hash;
	}

	/**
	 * How long a member copy is kept, in seconds.
	 *
	 * Ten hours, or less: never longer than the shared Cache Lifetime when one
	 * is set, and never longer than five-twelfths of the nonce lifetime, so a
	 * site that shortens nonce_life still never serves a dead nonce.
	 *
	 * @since 2.3.2
	 * @param array|null $opts Cache options, or null for the saved ones.
	 * @return int
	 */
	public static function member_ttl( $opts = null ) {
		if ( ! is_array( $opts ) ) {
			$opts = mbrpe()->get_options( 'cache' );
		}

		$nonce_life = (int) apply_filters( 'nonce_life', DAY_IN_SECONDS, 'mbrpe_member_cache' );
		$safe       = max( 60, (int) floor( max( 0, $nonce_life ) * 5 / 12 ) );

		$ttl = min( self::MEMBER_MAX_TTL, $safe );
		if ( ! empty( $opts['ttl'] ) ) {
			$ttl = min( $ttl, (int) $opts['ttl'] );
		}

		/**
		 * Filter how long member copies are kept, in seconds.
		 *
		 * Can only shorten it: the nonce-safe ceiling always applies.
		 *
		 * @since 2.3.2
		 * @param int $ttl Lifetime.
		 */
		$ttl = (int) apply_filters( 'mbrpe_cache_member_ttl', $ttl );

		return max( 60, min( $ttl, $safe ) );
	}

	/**
	 * Retire every member copy a user has, across all their sessions.
	 *
	 * Touches the member's reset marker; the drop-in only serves a copy whose
	 * render began after the marker was last touched. One small write however
	 * many copies the member has — this runs every time a member does
	 * something, so it has to be cheap. Old copies are deleted by the hourly
	 * sweep. The reason is kept in the marker for the debug header.
	 *
	 * The write is made at the very end of the request, not when the change
	 * is noticed. A member's form submission is spotted as the request
	 * starts, before the plugin handling it has saved anything; a page
	 * another tab of theirs began rendering in between would still show the
	 * old data, yet look newer than a marker touched at the start. Touched at
	 * shutdown, after everything is saved, the marker postdates every render
	 * that could have seen the old data.
	 *
	 * @since 2.3.2
	 * @param int    $user_id User ID.
	 * @param string $reason  Short label.
	 * @return bool Whether a reset was queued (or, at shutdown, written).
	 */
	public static function purge_member( $user_id, $reason = 'manual' ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || ! self::members_enabled() ) {
			return false;
		}
		if ( isset( self::$members_reset[ $user_id ] ) && ! self::$members_flushed ) {
			return true; // Already queued; the first reason is the useful one.
		}

		// Deliberately not limited to users who may have copies now: a member
		// just promoted to editor still has copies from before, and the
		// drop-in, which cannot see roles, would go on serving them.
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		$reason = substr( preg_replace( '/[^\x20-\x7E]/', '', (string) $reason ), 0, 100 );

		// Something changed during shutdown itself, after the queue was
		// written: write this one now.
		if ( self::$members_flushed ) {
			return self::write_member_marker( $user, $reason );
		}

		if ( ! self::$members_reset ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_member_resets' ), PHP_INT_MAX );
		}
		self::$members_reset[ $user_id ] = $reason;

		return true;
	}

	/**
	 * Write the reset markers queued during this request.
	 *
	 * @since 2.3.2
	 * @return void
	 */
	public static function flush_member_resets() {
		self::$members_flushed = true;
		foreach ( self::$members_reset as $user_id => $reason ) {
			$user = get_userdata( (int) $user_id );
			if ( $user ) {
				self::write_member_marker( $user, $reason );
			}
		}
	}

	/**
	 * Touch one member's reset marker.
	 *
	 * @since 2.3.2
	 * @param WP_User $user   User.
	 * @param string  $reason Short label.
	 * @return bool
	 */
	private static function write_member_marker( $user, $reason ) {
		$config = MBRPE_Page_Cache_Dropin::build_config();
		$secret = isset( $config['member_secret'] ) ? (string) $config['member_secret'] : '';
		if ( '' === $secret ) {
			return false;
		}

		$dir = self::cache_dir() . '/members';
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		self::protect_dir();

		$marker = self::member_marker( self::member_hash( 'u|' . $user->user_login, $secret ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$ok = false !== @file_put_contents( $marker, $reason, LOCK_EX );
		if ( $ok ) {
			// The mtime is the whole signal: make sure it moves even when the
			// contents are the same as last time.
			@touch( $marker ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		/**
		 * Fires after a member's cached copies have been retired.
		 *
		 * @since 2.3.2
		 * @param int    $user_id User ID.
		 * @param string $reason  Why.
		 */
		do_action( 'mbrpe_cache_purged_member', (int) $user->ID, $reason );

		return $ok;
	}

	// =====================================================================
	// Buffering & storing
	// =====================================================================

	/**
	 * Open the outermost output buffer.
	 *
	 * Note that no cacheability decision is made here beyond the very cheapest
	 * ones. The interesting questions — final HTTP status, whether a plugin set
	 * a cookie, whether the theme emitted a nocache header — can only be
	 * answered once the page has actually rendered. So we buffer optimistically
	 * and decide in the callback.
	 *
	 * @return void
	 */
	public function start_buffer() {
		if ( ! $this->is_cacheable_request() ) {
			// Anyone the drop-in has waiting on this request can stop now.
			self::release_lock( false );
			return;
		}

		if ( isset( $_SERVER['HTTP_X_MBR_PROBE'] ) && ! is_user_logged_in() ) {
			MBRPE_Cache_Probe::report( 'M' );
		}
		if ( $this->debug_header() ) {
			header( 'X-MBR-Cache: ' . ( is_user_logged_in() ? 'MISS-MEMBER' : 'MISS' ) );
		}

		// Ask the hosting layer to revalidate public HTML, without replacing
		// privacy directives from WordPress or other plugins. Also covers PHP hits.
		if ( ! empty( $this->options['proxy_revalidate'] ) && ! is_user_logged_in() && ! headers_sent() ) {
			header( 'Cache-Control: no-cache', false );
		}

		// WordPress already knows this is a 404, and a 404 is only stored when
		// Cache 404 Pages is on. Let anyone waiting render their own now
		// rather than after this one finishes.
		if ( is_404() && empty( $this->options['cache_404'] ) ) {
			self::release_lock( false );
		}

		$this->buffering = true;
		ob_start( array( $this, 'buffer_callback' ) );
	}

	/**
	 * Buffer callback — the last thing to touch the HTML before it goes out.
	 *
	 * Only a completed, successful write can add the optional signature.
	 * Cache-only filters never change the rendering visitor's page.
	 *
	 * @since 2.3.0 Releases the drop-in's stampede lock on the final call.
	 * @param string $buffer Finished page HTML.
	 * @param int    $phase  PHP_OUTPUT_HANDLER_* flags.
	 * @return string
	 */
	public function buffer_callback( $buffer, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		// Never turn a discarded buffer or the tail of a streamed response
		// into a complete page. A fallback hit also cleans our empty buffer.
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
			if ( '' !== $buffer || ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
				$this->buffering = false;
				self::release_lock( false );
			}
			return $buffer;
		}

		$signature = '';
		$stored    = $this->store( $buffer, $signature );
		self::release_lock( $stored );
		if ( ! $stored || '' === $signature || is_user_logged_in() || is_feed() ) {
			return $buffer;
		}
		// Do not change the byte count of a response that has been framed
		// by another component, or whose headers are already on the wire.
		if ( headers_sent() ) {
			return $buffer;
		}
		foreach ( headers_list() as $header ) {
			if ( preg_match( '/^(?:Content-Length|Content-Encoding|ETag|Content-MD5):/i', $header ) ) {
				return $buffer;
			}
		}
		return $buffer . $signature;
	}

	/**
	 * Write the finished page to the cache, if it may be stored.
	 *
	 * @since 2.3.0 Split out of buffer_callback().
	 * @param string $buffer Finished page HTML.
	 * @param string $signature Optional footer shared with the first response.
	 * @return bool Whether an entry was written.
	 */
	private function store( $buffer, &$signature ) {
		if ( ! $this->is_storable( $buffer ) ) {
			return false;
		}

		$file = self::current_file_path();
		if ( '' === $file ) {
			return false;
		}

		$member = is_user_logged_in() ? self::member() : false;
		if ( $member ) {
			$file = self::member_file( $file, $member );
		}

		/**
		 * Filter the HTML immediately before it is written to the cache.
		 *
		 * The returned value is stored but NOT sent to the current visitor, so
		 * this is the hook for cache-only footers such as a generation
		 * timestamp. Return an empty string to abandon the write.
		 *
		 * @since 2.0.0
		 * @param string $html Page HTML.
		 * @param string $file Target path.
		 */
		$html = (string) apply_filters( 'mbrpe_cache_pre_store', $buffer, $file );
		if ( '' === trim( $html ) ) {
			return false;
		}

		if ( ! empty( $this->options['signature'] ) ) {
			$signature = "\n<!-- Cached by MBR Performance on " . esc_html( gmdate( 'Y-m-d H:i:s' ) ) . ' UTC' . ( $member ? ' (member copy)' : '' ) . ' -->';
			$html .= $signature;
		}

		if ( $member ) {
			return self::write_member( $file, $html );
		}

		return self::write( $file, $html, ! empty( $this->options['gzip'] ) );
	}

	/**
	 * Release the drop-in's stampede lock for this request, if it holds one.
	 *
	 * While this request builds the page, the drop-in holds other visitors to
	 * the same URL in a short wait (see mbrpe_cache_lock_or_wait()). Once the
	 * page is stored the lock is removed and they are served the new copy.
	 * When it cannot be stored, the lock becomes a "skip" marker instead, so
	 * nobody waits for a copy that will never appear; the drop-in ignores the
	 * marker after a minute.
	 *
	 * Safe to call at any time and more than once.
	 *
	 * @since 2.3.0
	 * @param bool $stored Whether this request wrote the entry.
	 * @return void
	 */
	public static function release_lock( $stored ) {
		if ( empty( $GLOBALS['mbrpe_cache_lock']['lock'] ) || ! empty( $GLOBALS['mbrpe_cache_lock']['done'] ) ) {
			return;
		}
		$GLOBALS['mbrpe_cache_lock']['done'] = true;

		$lock = (string) $GLOBALS['mbrpe_cache_lock']['lock'];

		// Only ever a file the drop-in created inside the cache root.
		if ( 0 !== strpos( $lock, self::cache_dir() . '/locks/' ) ) {
			return;
		}

		if ( $stored ) {
			@unlink( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
			@file_put_contents( $lock, 'skip' );
		}
	}

	/**
	 * Ask the page cache not to store the current response.
	 *
	 * For modules whose first render of a page is deliberately not the final
	 * one. Used CSS (Mode A) serves a page untouched while it generates, and
	 * Mode B serves pages untouched while it learns; storing either would
	 * freeze the unoptimised page, and because a cache hit never reaches PHP,
	 * the optimisation would never get a chance to run again. The page is
	 * still served normally — it simply is not written — so the next request
	 * renders the optimised version and that is what gets cached.
	 *
	 * Safe to call whether or not page caching is enabled.
	 *
	 * @since 2.1.2
	 * @param string $reason Short key reported in X-MBR-Cache-Reason.
	 * @return void
	 */
	public static function defer( $reason ) {
		self::$deferred = sanitize_key( $reason );
		if ( '' === self::$deferred ) {
			self::$deferred = 'deferred';
		}

		if ( null !== self::$instance && self::$instance->buffering ) {
			self::$instance->skip( self::$deferred );
		}

		// This render will not be stored, so visitors waiting for it in the
		// drop-in can go ahead and render their own.
		self::release_lock( false );
	}

	/**
	 * Cheap, request-level cacheability checks.
	 *
	 * Everything here is knowable before the page renders. Anything that needs
	 * the rendered output belongs in is_storable() instead.
	 *
	 * @return bool
	 */
	private function is_cacheable_request() {
		// Logged-in visitors are only cached as members (2.3.2): the member
		// cache must be on, they must not be able to edit posts, and the
		// request must carry the login cookie WordPress verified for them.
		// Their copies are theirs alone — never a shared copy per role, which
		// is where every "logged-in caching" leak in every caching plugin
		// comes from.
		$member = false;
		if ( is_user_logged_in() ) {
			$member = self::member();
			if ( ! $member ) {
				return $this->skip( self::$member_reason );
			}
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return $this->skip( 'method:' . $method );
		}

		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return $this->skip( 'admin-context' );
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $this->skip( 'rest' );
		}

		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return $this->skip( 'xmlrpc' );
		}

		// Confirm a comparison control only for a query the cache already rejects.
		if ( 'mbrpe_ci_control=1' === ( $_SERVER['QUERY_STRING'] ?? '' )
			&& false === self::query_key( MBRPE_Page_Cache_Dropin::build_config() ) ) {
			return $this->skip( 'ci-control' );
		}

		// The de facto standard opt-out that themes and plugins set.
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return $this->skip( 'DONOTCACHEPAGE' );
		}

		// Another MBR module is serving a provisional render (see defer()).
		if ( '' !== self::$deferred ) {
			return $this->skip( self::$deferred );
		}

		if ( is_preview() || is_customize_preview() ) {
			return $this->skip( 'preview' );
		}

		if ( is_search() ) {
			return $this->skip( 'search' );
		}

		if ( is_trackback() ) {
			return $this->skip( 'trackback' );
		}

		if ( is_feed() && empty( $this->options['cache_feeds'] ) ) {
			return $this->skip( 'feed' );
		}

		if ( post_password_required() ) {
			return $this->skip( 'password-protected' );
		}

		// Page builder editors and previews — same guard the rest of the plugin
		// applies, restated here because this module hooks earlier than most.
		foreach ( array( 'elementor-preview', 'fl_builder', 'bricks', 'ct_builder', 'vc_editable' ) as $flag ) {
			if ( isset( $_GET[ $flag ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return $this->skip( 'builder:' . $flag );
			}
		}

		$config = MBRPE_Page_Cache_Dropin::build_config();

		$path = self::request_path();
		if ( false === $path ) {
			return $this->skip( 'unsafe-path' );
		}

		if ( self::path_is_excluded( $path, $config ) ) {
			return $this->skip( 'excluded-uri' );
		}

		if ( ! empty( $_COOKIE ) ) {
			foreach ( array_keys( $_COOKIE ) as $name ) {
				// A member's own login cookie is what makes this a member request.
				if ( $member && (string) $name === (string) $config['member_cookie'] ) {
					continue;
				}
				foreach ( (array) $config['exclude_cookies'] as $prefix ) {
					if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
						return $this->skip( 'excluded-cookie' );
					}
				}
			}
		}

		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' !== $agent ) {
			foreach ( (array) $config['exclude_agents'] as $needle ) {
				$needle = trim( (string) $needle );
				if ( '' !== $needle && false !== stripos( $agent, $needle ) ) {
					return $this->skip( 'excluded-agent' );
				}
			}
		}

		/**
		 * Final say on whether this request may be cached.
		 *
		 * @since 2.0.0
		 * @param bool $cacheable Current decision.
		 */
		if ( ! apply_filters( 'mbrpe_cache_is_cacheable', true ) ) {
			return $this->skip( 'filter' );
		}
		return true;
	}

	/**
	 * Output-level checks, run once the page has rendered.
	 *
	 * @param string $buffer Rendered HTML.
	 * @return bool
	 */
	private function is_storable( $buffer ) {
		if ( ! $this->buffering ) {
			return false;
		}

		// Re-run the request checks: is_user_logged_in() can flip mid-request
		// (a login form posting to itself), and DONOTCACHEPAGE is frequently set
		// late, from inside a shortcode or a template part.
		if ( ! $this->is_cacheable_request() ) {
			return false;
		}

		if ( function_exists( 'http_response_code' ) ) {
			$code = http_response_code();
			if ( $code && 200 !== (int) $code ) {
				// 404s are cacheable on request — they are cheap to serve and a
				// crawler hammering dead URLs is a real load source — but never
				// by default, because a misconfigured site would freeze its own
				// broken state in place.
				if ( 404 !== (int) $code || empty( $this->options['cache_404'] ) ) {
					return false;
				}
			}
		}

		if ( is_404() && empty( $this->options['cache_404'] ) ) {
			return false;
		}

		// A page that set a cookie is, by definition, personalised. Freezing it
		// would hand the next visitor somebody else's session state. This single
		// check prevents the majority of "the cache served me the wrong content"
		// reports.
		// WordPress sends its own no-store header on every logged-in page. On a
		// member page that one is expected, and the member copy is served with
		// it; any other no-store is a plugin asking for this page to be left
		// alone, and is respected.
		$member_nocache = '';
		if ( is_user_logged_in() && self::member() ) {
			$nocache        = wp_get_nocache_headers();
			$member_nocache = isset( $nocache['Cache-Control'] ) ? strtolower( trim( (string) $nocache['Cache-Control'] ) ) : '';
		}

		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'set-cookie:' ) ) {
				return false;
			}
			if ( 0 === stripos( $header, 'cache-control:' ) && preg_match( '/\b(?:private|no-store)\b/i', $header ) ) {
				if ( '' === $member_nocache || strtolower( trim( substr( $header, 14 ) ) ) !== $member_nocache ) {
					return false;
				}
			}
		}

		// Sanity: the buffer should look like a complete HTML document. A
		// truncated response (fatal error mid-render, upstream timeout) must
		// never be frozen into the cache.
		$trimmed = trim( $buffer );
		if ( strlen( $trimmed ) < 255 ) {
			return false;
		}
		if ( ! is_feed() && false === stripos( $trimmed, '</html>' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Record why this request was skipped, and expose it as a debug header.
	 *
	 * @param string $reason Short machine-ish reason.
	 * @return false Always false, so callers can `return $this->skip(...)`.
	 */
	private function skip( $reason ) {
		$this->skip_reason = $reason;
		if ( isset( $_SERVER['HTTP_X_MBR_PROBE'] ) && ! is_user_logged_in() ) {
			MBRPE_Cache_Probe::report( 'B' );
		}

		if ( $this->debug_header() && ! headers_sent() ) {
			header( 'X-MBR-Cache: BYPASS' );
			header( 'X-MBR-Cache-Reason: ' . $reason );
		}

		return false;
	}

	/**
	 * Should debug headers be emitted?
	 *
	 * @return bool
	 */
	private function debug_header() {
		return ! empty( $this->options['debug_header'] );
	}

	/**
	 * Effective TTL in seconds.
	 *
	 * @return int
	 */
	private function ttl() {
		return isset( $this->options['ttl'] ) ? max( 0, (int) $this->options['ttl'] ) : self::DEFAULT_TTL;
	}

	// =====================================================================
	// Filesystem
	// =====================================================================

	/**
	 * Write an entry, plus its gzip sibling.
	 *
	 * Writes go to a temporary file and are renamed into place. rename() is
	 * atomic within a filesystem, so a visitor can never read a half-written
	 * page — which matters much more than it sounds, because the window is
	 * exactly when traffic is highest.
	 *
	 * @param string $file Absolute target path.
	 * @param string $html Content.
	 * @param bool   $gzip Also write a .gz sibling.
	 * @return bool
	 */
	public static function write( $file, $html, $gzip = true ) {
		$dir = dirname( $file );

		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		self::protect_dir();

		$tmp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem is not available on front-end requests without loading admin includes on every page view.
		if ( false === @file_put_contents( $tmp, $html, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}

		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}

		@chmod( $file, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( $gzip && function_exists( 'gzencode' ) ) {
			$gz     = gzencode( $html, 6 );
			$gz_tmp = $file . '.gz.' . wp_generate_password( 8, false ) . '.tmp';
			if ( false !== $gz ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				if ( false !== @file_put_contents( $gz_tmp, $gz, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( ! @rename( $gz_tmp, $file . '.gz' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@unlink( $gz_tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					} else {
						@chmod( $file . '.gz', 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
				}
			}
		}

		/**
		 * Fires after a page has been written to the cache.
		 *
		 * @since 2.0.0
		 * @param string $file Absolute path.
		 */
		if ( false !== get_transient( 'mbrpe_cache_stats' ) ) {
			delete_transient( 'mbrpe_cache_stats' );
		}
		do_action( 'mbrpe_cache_stored', $file );

		return true;
	}

	/**
	 * Write a member copy.
	 *
	 * Stored gzip-compressed behind MEMBER_HEADER: a member copy is one of
	 * potentially thousands, so it is kept at about a fifth of the size, and
	 * the .php wrapper means a direct request for it runs the header and stops.
	 *
	 * The file's mtime is set to when this request started, not when it ended,
	 * so a page whose render overlapped a reset — the member saved something
	 * while it was being built — counts as older than the reset and is never
	 * served.
	 *
	 * @since 2.3.2
	 * @param string $file Member copy path.
	 * @param string $html Content.
	 * @return bool
	 */
	public static function write_member( $file, $html ) {
		if ( ! function_exists( 'gzencode' ) ) {
			return false;
		}

		$dir = dirname( $file );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		self::protect_dir();

		$gz = gzencode( $html, 6 );
		if ( false === $gz ) {
			return false;
		}

		$tmp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === @file_put_contents( $tmp, self::MEMBER_HEADER . $gz, LOCK_EX ) ) {
			return false;
		}

		$started = isset( $_SERVER['REQUEST_TIME'] ) ? (int) $_SERVER['REQUEST_TIME'] : time();
		@touch( $tmp, min( $started, time() ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			return false;
		}

		@chmod( $file, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		/**
		 * Fires after a member copy has been written.
		 *
		 * @since 2.3.2
		 * @param string $file Absolute path.
		 */
		do_action( 'mbrpe_cache_stored_member', $file );

		return true;
	}

	/**
	 * Drop index.php and .htaccess guards into the cache root.
	 *
	 * The cache holds fully rendered pages. On a misconfigured host a directory
	 * listing of it is a site map plus, potentially, draft content that briefly
	 * went public. Cheap to prevent, so prevent it.
	 *
	 * The guard is versioned. purge_all() deliberately preserves this file, so
	 * without the version check a faulty guard from an earlier release would
	 * never be replaced.
	 *
	 * @since 2.0.0
	 * @since 2.0.2 Versioned; no longer sets X-Robots-Tag; blocks direct access
	 *              with a 403 instead; declares UTF-8 for plain .html hits.
	 * @return void
	 */
	private static function protect_dir() {
		$dir = self::cache_dir();

		if ( ! is_dir( $dir ) ) {
			return;
		}

		if ( ! file_exists( $dir . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$recheck  = ! empty( mbrpe()->get_options( 'cache' )['proxy_revalidate'] );
		$marker   = '# MBRPE guard v' . self::GUARD_VERSION . ( $recheck ? ' proxy-revalidate' : '' );
		$htaccess = $dir . '/.htaccess';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$current = file_exists( $htaccess ) ? (string) @file_get_contents( $htaccess ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false !== strpos( $current, $marker . "\n" ) ) {
			return;
		}

		// Match direct requests for the cache path. THE_REQUEST is the original
		// request line, which the root rewrite serving a cache hit does not
		// change, so only a visitor asking for the cache path itself matches.
		// Prefer the exact document-root-relative path; when that cannot be
		// resolved (WP-CLI, an upgrade run without DOCUMENT_ROOT) fall back to
		// the last two path segments, which is all this directory's rules can
		// ever see anyway.
		$rel = class_exists( 'MBRPE_Page_Cache_Rules' ) ? MBRPE_Page_Cache_Rules::relative_cache_path() : '';
		if ( '' !== $rel ) {
			$pattern = '\\s/' . preg_quote( $rel ) . '/';
		} else {
			$tail    = basename( dirname( $dir ) ) . '/' . basename( $dir );
			$pattern = '\\s/[^?\\s]*' . preg_quote( $tail ) . '/';
		}

		// NB: never set X-Robots-Tag (or any header meant only for direct
		// access) in this file. Directory-level headers apply to every response
		// served from this folder — including every rewritten cache hit — which
		// in 2.0.0/2.0.1 marked the whole site noindex under static serving.
		$rules = "# Generated by MBR Performance. Cached pages are served via rewrite, never browsed directly.\n"
			. $marker . "\n"
			. "<IfModule mod_autoindex.c>\n    Options -Indexes\n</IfModule>\n\n"
			. "# Plain .html hits are read off disk with no charset; the .gz copies\n"
			. "# already get theirs from the root rules.\n"
			. "<IfModule mod_mime.c>\n    AddCharset UTF-8 .html\n</IfModule>\n\n"
			. "# Refuse direct requests for cache files. Rewritten cache hits pass.\n"
			. "<IfModule mod_rewrite.c>\n"
			. "    RewriteEngine On\n"
			. '    RewriteCond %{THE_REQUEST} ' . $pattern . " [NC]\n"
			. "    RewriteRule ^ - [F]\n"
			. "</IfModule>\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		// Scope this to MBR's own files. A root FilesMatch would affect
		// unrelated static index.html documents elsewhere on this site.
		if ( $recheck ) {
			$rules .= "\n<IfModule mod_headers.c>\n"
				. '    <FilesMatch "^index(-[A-Za-z0-9]+)*\.html(\.gz)?$">' . "\n"
				. "        Header merge Cache-Control \"no-cache\"\n"
				. "    </FilesMatch>\n</IfModule>\n";
		}
		@file_put_contents( $htaccess, $rules, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Rewrite the cache-root guard files if they are missing or out of date.
	 *
	 * Public entry point for upgrade migrations. A no-op when the cache
	 * directory does not exist.
	 *
	 * @since 2.0.2
	 * @return void
	 */
	public static function refresh_guard() {
		self::protect_dir();
	}

	/**
	 * Recursively delete a directory's contents.
	 *
	 * @param string $dir       Absolute path, must sit inside the cache root.
	 * @param bool   $self      Also remove $dir itself.
	 * @return int Number of files deleted.
	 */
	public static function rmdir_recursive( $dir, $self = true ) {
		$root = self::cache_dir();

		// Refuse to operate outside the cache root under any circumstances.
		$real      = realpath( $dir );
		$real_root = realpath( $root );
		if ( ! $real || ! $real_root || 0 !== strpos( $real, $real_root ) ) {
			return 0;
		}

		$count = 0;

		$items = @scandir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $items ) {
			return 0;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$target = $real . '/' . $item;
			if ( is_dir( $target ) && ! is_link( $target ) ) {
				$count += self::rmdir_recursive( $target, true );
			} else {
				if ( @unlink( $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					// Count HTML entries only, so "42 pages cleared" means pages.
					if ( '.html' === substr( $item, -5 ) ) {
						++$count;
					}
				}
			}
		}

		if ( $self && $real !== $real_root ) {
			@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		return $count;
	}

	/**
	 * Delete every entry whose mtime has passed the configured TTL.
	 *
	 * Runs hourly. Only relevant when a TTL is set; with TTL 0 the cache is
	 * purge-driven and this is a no-op.
	 *
	 * @return int Entries removed.
	 */
	public static function purge_expired() {
		$opts    = mbrpe()->get_options( 'cache' );
		$ttl     = isset( $opts['ttl'] ) ? (int) $opts['ttl'] : 0;
		$members = ! empty( $opts['members'] );
		if ( $ttl <= 0 && ! $members ) {
			return 0;
		}

		$root = self::cache_dir();
		if ( ! is_dir( $root ) ) {
			return 0;
		}

		$cutoff  = time() - $ttl;
		$removed = 0;

		// 2.3.2: member copies and reset markers past the member lifetime. A
		// marker that old can go too — every copy it was guarding is older
		// still, and expired.
		$member_cutoff = time() - self::member_ttl( $opts );

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
		} catch ( Exception $e ) {
			return 0;
		}

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$name = $item->getFilename();
			if ( self::is_member_copy( $name ) || ( 'members' === basename( $item->getPath() ) && preg_match( '/^[0-9a-f]{32}$/', $name ) ) ) {
				if ( $item->getMTime() < $member_cutoff ) {
					@unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				}
				continue;
			}
			if ( $ttl <= 0 ) {
				continue;
			}
			if ( '.html' !== substr( $name, -5 ) && '.gz' !== substr( $name, -3 ) ) {
				continue;
			}
			if ( $item->getMTime() < $cutoff ) {
				if ( @unlink( $item->getPathname() ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( '.html' === substr( $name, -5 ) ) {
						++$removed;
					}
				}
			}
		}

		if ( $removed > 0 ) {
			/**
			 * Fires after the hourly sweep has deleted expired entries.
			 *
			 * @since 2.3.0
			 * @param int $removed Entries removed.
			 */
			do_action( 'mbrpe_cache_expired', $removed );
		}

		return $removed;
	}

	/**
	 * Delete stampede-protection lock files that are no longer in use.
	 *
	 * Locks normally vanish as soon as their page is stored. What is left are
	 * "skip" markers for URLs that could not be cached (typically 404s probed
	 * by bots) and the odd lock from a request that died. The drop-in ignores
	 * both after a minute; this hourly sweep stops them piling up.
	 *
	 * @since 2.3.0
	 * @return int Files removed.
	 */
	public static function sweep_locks() {
		$dir = self::cache_dir() . '/locks';
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$cutoff  = time() - 5 * MINUTE_IN_SECONDS;
		$removed = 0;
		$entries = glob( $dir . '/*.lock' );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			$mtime = @filemtime( $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $mtime && $mtime < $cutoff && @unlink( $entry ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Cache size and entry count, cached in a transient so the admin tab does
	 * not walk the whole tree on every page load.
	 *
	 * How long the count is kept depends on how long it took. Before 2.3.0 it
	 * was always five minutes, and because a purge is usually followed at once
	 * by the Cache tab reloading, the tab counted an empty cache and then
	 * showed "0 pages" for five minutes however quickly the cache refilled. A
	 * count that takes under a quarter of a second — any ordinary site — is
	 * now kept for ten seconds; only a large cache that is slow to walk keeps
	 * the five-minute memo.
	 *
	 * @since 2.3.0 Adaptive lifetime.
	 * @param bool $fresh Force a recount.
	 * @return array{files:int,bytes:int,generated:int}
	 */
	public static function stats( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( 'mbrpe_cache_stats' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$started = microtime( true );
		$stats   = array(
			'files'     => 0,
			'members'   => 0,
			'bytes'     => 0,
			'generated' => time(),
		);

		$root = self::cache_dir();
		if ( ! is_dir( $root ) ) {
			set_transient( 'mbrpe_cache_stats', $stats, 10 );
			return $stats;
		}

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $item ) {
				if ( ! $item->isFile() ) {
					continue;
				}
				$stats['bytes'] += $item->getSize();
				if ( '.html' === substr( $item->getFilename(), -5 ) ) {
					++$stats['files'];
				} elseif ( self::is_member_copy( $item->getFilename() ) ) {
					++$stats['members'];
				}
			}
		} catch ( Exception $e ) {
			// A cache being purged underneath us is normal; report what we have.
			$stats['files'] = 0;
		}

		$took = microtime( true ) - $started;
		set_transient( 'mbrpe_cache_stats', $stats, $took < 0.25 ? 10 : 5 * MINUTE_IN_SECONDS );

		return $stats;
	}

	/**
	 * The Cached pages line on the Cache tab.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public static function stats_text() {
		$stats = self::stats();
		if ( ! empty( $stats['members'] ) ) {
			return sprintf(
				/* translators: 1: page count, 2: member copy count, 3: human-readable size */
				_n( '%1$s pages and %2$s member copy, %3$s on disk', '%1$s pages and %2$s member copies, %3$s on disk', (int) $stats['members'], 'mbr-performance' ),
				number_format_i18n( $stats['files'] ),
				number_format_i18n( $stats['members'] ),
				size_format( $stats['bytes'], 1 )
			);
		}
		return sprintf(
			/* translators: 1: page count, 2: human-readable size */
			__( '%1$s pages, %2$s on disk', 'mbr-performance' ),
			number_format_i18n( $stats['files'] ),
			size_format( $stats['bytes'], 1 )
		);
	}

	// =====================================================================
	// Admin bar
	// =====================================================================

	/**
	 * Add purge controls to the existing MBR Performance toolbar node.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Toolbar.
	 * @return void
	 */
	public function admin_bar_menu( $wp_admin_bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'parent' => 'mbr-performance-cache-actions',
				'id'     => 'mbr-performance-purge-all',
				'title'  => __( 'Purge Page Cache', 'mbr-performance' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=mbrpe_purge_cache&scope=all' ), 'mbrpe_purge_cache' ),
			)
		);

		// "Purge this page" only makes sense while looking at a front-end URL.
		if ( ! is_admin() && ! is_404() && isset( $_SERVER['REQUEST_URI'] ) ) {
			// REQUEST_URI already includes the site's subdirectory. The purge only needs the path.
			$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
			$base = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
			if ( ! is_string( $path ) || ( $path !== $base && 0 !== strpos( $path, $base . '/' ) ) ) {
				return;
			}
			$current = rtrim( home_url(), '/' ) . substr( $path, strlen( $base ) );
			$wp_admin_bar->add_node(
				array(
					'parent' => 'mbr-performance-cache-actions',
					'id'     => 'mbr-performance-purge-url',
					'title'  => __( 'Purge This Page', 'mbr-performance' ),
					'href'   => wp_nonce_url(
						admin_url( 'admin-post.php?action=mbrpe_purge_cache&scope=url&url=' . rawurlencode( $current ) ),
						'mbrpe_purge_cache'
					),
				)
			);
		}
	}
}

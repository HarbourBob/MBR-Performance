<?php
/**
 * MBR Performance — advanced-cache.php drop-in.
 *
 * Installed to wp-content/advanced-cache.php by MBRPE_Page_Cache_Dropin. Runs
 * from wp-settings.php as soon as WP_CACHE is true — before the database is
 * touched, before plugins load, before the theme exists. A cache hit here costs
 * roughly a config include, a stat() and a readfile(): single-digit milliseconds
 * against the 200-800ms a cold WordPress bootstrap typically costs.
 *
 * DESIGN NOTE — why this file is self-contained.
 *
 * It cannot call into the plugin. At this point in the boot there is no
 * autoloader, no plugin API, no options table, and the plugin directory may have
 * been renamed or removed entirely. So everything this file needs is written out
 * ahead of time by the plugin into a plain PHP config array, and this file reads
 * only that. If the config is missing, unreadable or stale, this file returns
 * silently and WordPress boots normally — a broken cache must never be a broken
 * site.
 *
 * That independence has a cost: the cache-key algorithm below is duplicated in
 * class-page-cache.php, and the two MUST stay byte-identical or the writer and
 * the reader will disagree about filenames and the cache will never hit. Both
 * copies carry the MBRPE_CACHE_KEY_ALGO version marker. Bump it in both places
 * whenever the algorithm changes; the plugin compares its own marker against the
 * installed drop-in's and nags in the admin if they drift.
 *
 * @package MBRPE
 * @since   2.0.0
 */

// This file is loaded by wp-settings.php, which has already defined ABSPATH.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Drop-in contract version. Compared against MBRPE_Page_Cache_Dropin::DROPIN_VERSION.
if ( ! defined( 'MBRPE_DROPIN_VERSION' ) ) {
	define( 'MBRPE_DROPIN_VERSION', '2.3.5' );
}

// Cache-key algorithm version. Must match MBRPE_Page_Cache::KEY_ALGO.
if ( ! defined( 'MBRPE_CACHE_KEY_ALGO' ) ) {
	define( 'MBRPE_CACHE_KEY_ALGO', 1 );
}

// Member-copy key algorithm version. Must match MBRPE_Page_Cache::MEMBER_ALGO.
if ( ! defined( 'MBRPE_CACHE_MEMBER_ALGO' ) ) {
	define( 'MBRPE_CACHE_MEMBER_ALGO', 1 );
}

// First bytes of every member copy. Must match MBRPE_Page_Cache::MEMBER_HEADER.
// Member copies are .php files so that a direct request for one runs this and
// stops, instead of handing a member's page to whoever guessed the path; the
// compiler never reads past __halt_compiler(), so the gzip data after it is
// never parsed either.
if ( ! defined( 'MBRPE_CACHE_MEMBER_HEADER' ) ) {
	define( 'MBRPE_CACHE_MEMBER_HEADER', '<?php exit; __halt_compiler();' );
}

/**
 * Entry point. Wrapped in a function so no variables leak into the global scope
 * that WordPress is about to populate — advanced-cache.php runs in global scope,
 * and a stray $path here would quietly clobber one in wp-settings.php.
 *
 * @return void
 */
function mbrpe_advanced_cache_boot() {

	// ---------------------------------------------------------------------
	// 1. Cheap disqualifiers, in ascending cost order.
	// ---------------------------------------------------------------------

	// Only GET and HEAD are ever cacheable. A POST must reach WordPress.
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return;
	}

	// WP-CLI and cron bootstrap through this file too. Serving them a cached
	// page would break `wp post list` in confusing ways.
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return;
	}
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return;
	}

	// An explicit bypass constant, for support debugging without deactivating.
	if ( defined( 'MBRPE_CACHE_DISABLE' ) && MBRPE_CACHE_DISABLE ) {
		return;
	}

	// ---------------------------------------------------------------------
	// 2. Config.
	// ---------------------------------------------------------------------

	$config_file = WP_CONTENT_DIR . '/cache/mbr-performance/config.php';
	if ( ! is_readable( $config_file ) ) {
		return;
	}

	$config = include $config_file;
	if ( ! is_array( $config ) || empty( $config['enabled'] ) ) {
		return;
	}

	// Refuse to act on a config written by a different key algorithm. Safer to
	// serve nothing than to serve the wrong page.
	if ( ! isset( $config['key_algo'] ) || (int) $config['key_algo'] !== (int) MBRPE_CACHE_KEY_ALGO ) {
		return;
	}

	$cache_dir = isset( $config['cache_dir'] ) ? (string) $config['cache_dir'] : '';
	if ( '' === $cache_dir || ! is_dir( $cache_dir ) ) {
		return;
	}

	// ---------------------------------------------------------------------
	// 3. Request analysis.
	// ---------------------------------------------------------------------

	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
	$path        = mbrpe_cache_request_path( $request_uri );
	if ( false === $path ) {
		return; // Unsafe or undecodable path.
	}

	// Trailing-slash canonicalisation. WordPress 301s the non-canonical form;
	// if we served it from cache we would silently swallow that redirect and
	// hand search engines two live URLs for one page.
	if ( ! mbrpe_cache_path_is_canonical( $path, $config ) ) {
		return;
	}

	// Logged-in members (2.3.2). With the member cache switched on, a valid
	// login cookie sends the request to that member's own copies instead of
	// bypassing the cache. Every check below still applies to them.
	$member = mbrpe_cache_member( $config );
	if ( false === $member ) {
		return; // A login cookie we cannot use: let WordPress decide.
	}

	// Cookie exclusions — logged in, commented, password-protected, has a cart.
	// A member's own login cookie is the one exception.
	if ( mbrpe_cache_cookie_excluded( $config, $member ? (string) $config['member_cookie'] : '' ) ) {
		return;
	}

	// URI exclusions.
	if ( mbrpe_cache_uri_excluded( $path, $config ) ) {
		return;
	}

	// User-agent exclusions.
	if ( mbrpe_cache_agent_excluded( $config ) ) {
		return;
	}

	// Query string. Marketing parameters are stripped so ?utm_source=... serves
	// the same cache entry as the bare URL; anything left over either keys its
	// own entry or disqualifies the request, depending on configuration.
	$qs_key = mbrpe_cache_query_key( $config );
	if ( false === $qs_key ) {
		return;
	}

	// ---------------------------------------------------------------------
	// 4. Locate the entry.
	// ---------------------------------------------------------------------

	$file = mbrpe_cache_file_path( $cache_dir, $path, $qs_key, $config );
	if ( '' === $file ) {
		return;
	}

	// Signal to the plugin (which loads much later) that this request was a miss
	// and is therefore a candidate for storing. Without this the module would
	// have to redo all of the above work.
	if ( ! defined( 'MBRPE_CACHE_CHECKED' ) ) {
		define( 'MBRPE_CACHE_CHECKED', true );
	}

	// A member is served their own copy or nothing. No stampede protection:
	// only this member's requests ever ask for this copy.
	if ( $member ) {
		mbrpe_cache_member_serve( mbrpe_cache_member_file( $file, $member ), $member, $config );
		return;
	}

	$mtime = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a racing purge is expected, not exceptional.

	// TTL. A TTL of 0 means "never expire on read" — entries then live until
	// something purges them, which is the right default for a content site
	// where every meaningful change fires a purge anyway.
	$ttl = isset( $config['ttl'] ) ? (int) $config['ttl'] : 0;

	// ---------------------------------------------------------------------
	// 5. Serve.
	// ---------------------------------------------------------------------

	if ( $mtime && ( $ttl <= 0 || ( $mtime + $ttl ) >= time() ) ) {
		mbrpe_cache_serve( $file, $mtime, $config );
	}

	// ---------------------------------------------------------------------
	// 6. Miss. Let one request rebuild the page while the rest wait for it.
	// ---------------------------------------------------------------------

	// HEAD requests never produce a storable page, so they neither lead nor
	// wait.
	if ( 'GET' === $method ) {
		mbrpe_cache_lock_or_wait( $file, $mtime ? $mtime : 0, $ttl, $config );
	}
}

/**
 * Stampede protection.
 *
 * Without it, a popular page that has just been cleared is rebuilt by every
 * visitor who asks for it before the first rebuild finishes: twenty visitors
 * in the same second means twenty full WordPress renders of the same page,
 * all competing for the same CPU and database, each slower than one would be.
 *
 * Instead, the first request to miss takes a lock (a file created with fopen
 * 'x', which is atomic) and renders normally. Anyone arriving while it holds
 * the lock waits, checking every tenth of a second, and is served the cached
 * copy the moment it lands — or, when the old copy only aged out under the
 * Cache Lifetime setting, is served that copy straight away.
 *
 * Old copies are never served after a purge: purged entries are deleted, so
 * there is nothing stale to serve. That is deliberate — a page purged because
 * the theme, a plugin or the CSS changed may point at files that no longer
 * exist.
 *
 * The plugin releases the lock as soon as the page is stored. When the
 * builder finds the page cannot be stored at all (a 404, a redirect, a page
 * that sets a cookie), it leaves a short-lived "skip" marker instead, so later
 * requests for that URL stop waiting for a copy that will never appear.
 *
 * Every failure falls back to rendering normally: an unwritable lock folder,
 * a builder that died (its lock goes stale after 30 seconds), or a builder
 * still going when the wait limit runs out.
 *
 * @since 2.3.0
 * @param string $file        Cache entry for this request.
 * @param int    $stale_mtime mtime of a copy that has passed its lifetime, or 0.
 * @param int    $ttl         Cache lifetime in seconds, 0 for none.
 * @param array  $config      Drop-in config.
 * @return void Returns to let WordPress render; exits when it serves.
 */
function mbrpe_cache_lock_or_wait( $file, $stale_mtime, $ttl, $config ) {
	$wait = isset( $config['lock_wait'] ) ? (float) $config['lock_wait'] : 15.0;
	if ( $wait <= 0 ) {
		return;
	}

	$dir = rtrim( (string) $config['cache_dir'], '/' ) . '/locks';
	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755 ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		return;
	}

	$lock     = $dir . '/' . md5( $file ) . '.lock';
	$start    = microtime( true );
	$deadline = $start + $wait;
	$vanished = 0;

	while ( microtime( true ) < $deadline ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $lock, 'x' );
		if ( $handle ) {
			fwrite( $handle, 'build' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$GLOBALS['mbrpe_cache_lock'] = array(
				'lock' => $lock,
				'file' => $file,
				'done' => false,
			);
			register_shutdown_function( 'mbrpe_cache_lock_shutdown' );
			return;
		}

		clearstatcache( true, $lock );
		$lock_mtime = @filemtime( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $lock_mtime ) {
			// Released between our fopen() and stat() — try again. If it
			// keeps "vanishing", the folder is not writable: stop trying.
			if ( ++$vanished > 3 ) {
				return;
			}
			continue;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$state = (string) @file_get_contents( $lock, false, null, 0, 8 );
		$age   = time() - $lock_mtime;

		if ( 0 === strpos( $state, 'skip' ) ) {
			if ( $age < 60 ) {
				return; // Known not to be storable: render without waiting.
			}
			@unlink( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			continue;
		}

		if ( $age > 30 ) {
			// The builder died without cleaning up. Take over.
			@unlink( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			continue;
		}

		// Someone else is rebuilding this page.
		if ( $stale_mtime && is_readable( $file ) ) {
			mbrpe_cache_serve( $file, $stale_mtime, $config, 'STALE' );
		}

		usleep( 100000 );

		clearstatcache( true, $file );
		$mtime = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $mtime && ( $ttl <= 0 || ( $mtime + $ttl ) >= time() ) ) {
			mbrpe_cache_serve( $file, $mtime, $config, 'HIT', microtime( true ) - $start );
		}
	}
}

/**
 * Shutdown, part one: queue the real release behind WordPress's own shutdown.
 *
 * The page is written to the cache inside WordPress's shutdown hook, which
 * wp-settings.php registers after this drop-in has run. Shutdown functions run
 * in the order they were registered, so registering again from here puts the
 * release after the write.
 *
 * @since 2.3.0
 * @return void
 */
function mbrpe_cache_lock_shutdown() {
	register_shutdown_function( 'mbrpe_cache_lock_release' );
}

/**
 * Shutdown, part two: release a lock the plugin did not release itself.
 *
 * The plugin normally releases the lock the moment the page is stored, or
 * marks it "skip" the moment it knows the page cannot be. This covers every
 * other ending — a fatal error, an exit before the plugin's buffer opened, the
 * plugin not running at all.
 *
 * @since 2.3.0
 * @return void
 */
function mbrpe_cache_lock_release() {
	if ( empty( $GLOBALS['mbrpe_cache_lock']['lock'] ) || ! empty( $GLOBALS['mbrpe_cache_lock']['done'] ) ) {
		return;
	}
	$GLOBALS['mbrpe_cache_lock']['done'] = true;

	$lock = $GLOBALS['mbrpe_cache_lock']['lock'];
	$file = $GLOBALS['mbrpe_cache_lock']['file'];

	clearstatcache();
	if ( ! file_exists( $lock ) ) {
		return;
	}

	if ( file_exists( $file ) ) {
		@unlink( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
	} else {
		@file_put_contents( $lock, 'skip' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}
}

/**
 * Normalise REQUEST_URI to a safe, cache-key-ready path.
 *
 * Returns false for anything that could escape the cache directory or that we
 * cannot represent as a filesystem path. Being conservative here is free: the
 * worst case is a cache miss and a normal WordPress render.
 *
 * @param string $request_uri Raw REQUEST_URI.
 * @return string|false Path with a leading slash, or false if unusable.
 */
function mbrpe_cache_request_path( $request_uri ) {
	// Deliberately NOT parse_url(). It reads a leading "//" as a
	// protocol-relative host, so "//evil.com/x/" parses to the path "/x/" — two
	// completely different URLs collapsing onto one cache key, which is a
	// poisoning vector. Cutting at the first ? or # is unambiguous.
	$cut  = strcspn( $request_uri, '?#' );
	$path = substr( (string) $request_uri, 0, $cut );
	if ( '' === $path ) {
		$path = '/';
	}

	// Decode once so %2e%2e style traversal is caught by the checks below.
	$decoded = rawurldecode( $path );

	// Reject traversal, null bytes, backslashes and control characters.
	if ( false !== strpos( $decoded, '..' ) ) {
		return false;
	}
	if ( false !== strpos( $decoded, "\0" ) || false !== strpos( $decoded, '\\' ) ) {
		return false;
	}
	if ( preg_match( '/[\x00-\x1F\x7F]/', $decoded ) ) {
		return false;
	}

	// Collapse duplicate slashes and normalise to a leading slash.
	$decoded = '/' . ltrim( preg_replace( '#/+#', '/', $decoded ), '/' );

	// Restrict to a conservative filename charset. Anything else (spaces,
	// unicode slugs, colons) is not rejected outright — it is percent-free by
	// now, so we hash the whole path instead of mirroring it as directories.
	if ( ! preg_match( '#^[A-Za-z0-9/_.~-]*$#', $decoded ) ) {
		return '/__h/' . md5( $decoded ) . '/';
	}

	return $decoded;
}

/**
 * Check the request path against the site's canonical trailing-slash style.
 *
 * @param string $path   Normalised path.
 * @param array  $config Drop-in config.
 * @return bool True if this path is the canonical form (or the site has no rule).
 */
function mbrpe_cache_path_is_canonical( $path, $config ) {
	if ( '/' === $path ) {
		return true;
	}

	// null = no permalink structure / unknown; do not enforce.
	if ( ! isset( $config['trailing_slash'] ) || null === $config['trailing_slash'] ) {
		return true;
	}

	// Paths that look like a real file (sitemap.xml, robots.txt) are exempt.
	if ( false !== strpos( basename( $path ), '.' ) ) {
		return true;
	}

	$has_slash = ( '/' === substr( $path, -1 ) );

	return $config['trailing_slash'] ? $has_slash : ! $has_slash;
}

/**
 * Is any cache-disqualifying cookie present?
 *
 * Matched as prefixes, because WordPress suffixes most of its cookies with a
 * site hash (wordpress_logged_in_a1b2c3...).
 *
 * @since 2.3.2 $allow, for a member's own login cookie.
 * @param array  $config Drop-in config.
 * @param string $allow  One cookie name to ignore, or ''.
 * @return bool
 */
function mbrpe_cache_cookie_excluded( $config, $allow = '' ) {
	if ( empty( $_COOKIE ) || empty( $config['exclude_cookies'] ) ) {
		return false;
	}

	foreach ( array_keys( $_COOKIE ) as $name ) {
		if ( '' !== $allow && (string) $name === $allow ) {
			continue;
		}
		foreach ( $config['exclude_cookies'] as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Is the path excluded by an admin-configured URI rule?
 *
 * Rules are plain paths, optionally ending in (*) for a prefix match.
 *
 * @param string $path   Normalised path.
 * @param array  $config Drop-in config.
 * @return bool
 */
function mbrpe_cache_uri_excluded( $path, $config ) {
	if ( empty( $config['exclude_uris'] ) ) {
		return false;
	}

	foreach ( $config['exclude_uris'] as $rule ) {
		$rule = trim( (string) $rule );
		if ( '' === $rule ) {
			continue;
		}

		if ( '(*)' === substr( $rule, -3 ) ) {
			$prefix = substr( $rule, 0, -3 );
			if ( 0 === strpos( $path, $prefix ) ) {
				return true;
			}
			continue;
		}

		// Exact match, slash-insensitive.
		if ( rtrim( $path, '/' ) === rtrim( $rule, '/' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Is the user agent excluded (or absent)?
 *
 * @param array $config Drop-in config.
 * @return bool
 */
function mbrpe_cache_agent_excluded( $config ) {
	if ( empty( $config['exclude_agents'] ) ) {
		return false;
	}

	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
	if ( '' === $agent ) {
		return false;
	}

	foreach ( $config['exclude_agents'] as $needle ) {
		$needle = trim( (string) $needle );
		if ( '' !== $needle && false !== stripos( $agent, $needle ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Build the query-string component of the cache key.
 *
 * Marketing and analytics parameters are dropped entirely, so a link shared with
 * ?utm_source=newsletter hits the same entry as the clean URL. That single
 * behaviour is usually the difference between a 90% hit rate and a 20% one.
 *
 * @param array $config Drop-in config.
 * @return string|false Key fragment ('' for no query string), or false to bypass.
 */
function mbrpe_cache_query_key( $config ) {
	$raw = isset( $_SERVER['QUERY_STRING'] ) ? (string) $_SERVER['QUERY_STRING'] : '';
	if ( '' === $raw ) {
		return '';
	}

	parse_str( $raw, $params );
	if ( empty( $params ) ) {
		return '';
	}

	// Strip ignored parameters.
	if ( ! empty( $config['ignored_qs'] ) ) {
		foreach ( array_keys( $params ) as $name ) {
			foreach ( $config['ignored_qs'] as $ignored ) {
				$ignored = trim( (string) $ignored );
				if ( '' === $ignored ) {
					continue;
				}
				// Support a trailing * for families like utm_*.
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

	// Something meaningful is left. Either it is on the allow-list and earns its
	// own cache entry, or the request bypasses the cache.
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

	// Sort so ?a=1&b=2 and ?b=2&a=1 share an entry.
	ksort( $params );

	return substr( md5( http_build_query( $params ) ), 0, 12 );
}

/**
 * Resolve the on-disk path for this request.
 *
 * Layout:
 *   {cache_dir}/{scheme}/{host}/{path}/{variant}.html
 *
 * Scheme and host are directories rather than filename parts so that a multisite
 * or multi-domain install can be purged per-domain with a single rmdir, and so
 * the .htaccess rules can address them with %{HTTP_HOST}.
 *
 * @param string $cache_dir Cache root.
 * @param string $path      Normalised request path.
 * @param string $qs_key    Query-string key fragment.
 * @param array  $config    Drop-in config.
 * @return string Absolute file path, or '' if it cannot be built.
 */
function mbrpe_cache_file_path( $cache_dir, $path, $qs_key, $config ) {
	$host = mbrpe_cache_resolve_host( $config );
	if ( '' === $host ) {
		return '';
	}

	$scheme = mbrpe_cache_resolve_scheme( $config );

	$variant = 'index';
	if ( ! empty( $config['vary_mobile'] ) && mbrpe_cache_is_mobile( $config ) ) {
		$variant .= '-mobile';
	}
	if ( '' !== $qs_key ) {
		$variant .= '-' . $qs_key;
	}

	return rtrim( $cache_dir, '/' ) . '/' . $scheme . '/' . $host . '/' . trim( $path, '/' ) . '/' . $variant . '.html';
}

/**
 * Resolve the scheme directory for this request.
 *
 * Mirror of MBRPE_Page_Cache::resolve_scheme(). Keep the two identical.
 *
 * The scheme is normally pinned by the plugin from home_url() and carried in
 * the config, which is what makes reader and writer agree by construction. The
 * previous version derived it here from the request — including forwarded
 * proxy headers — while the writer used is_ssl(), so on a site not behind a
 * proxy anyone could send X-Forwarded-Proto: https and steer this side to a
 * branch the writer never populated.
 *
 * Forwarded headers are therefore only consulted when the config says the site
 * is behind a proxy, and only when no pinned scheme is available at all.
 *
 * @since 2.0.1
 * @param array $config Drop-in config.
 * @return string 'https' or 'http'.
 */
function mbrpe_cache_resolve_scheme( $config ) {
	if ( isset( $config['scheme'] ) && in_array( $config['scheme'], array( 'http', 'https' ), true ) ) {
		return $config['scheme'];
	}

	if ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) {
		return 'https';
	}
	if ( isset( $_SERVER['SERVER_PORT'] ) && '443' === (string) $_SERVER['SERVER_PORT'] ) {
		return 'https';
	}

	if ( ! empty( $config['trust_proxy'] ) ) {
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
			return 'https';
		}
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_SSL'] ) && 'on' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_SSL'] ) ) {
			return 'https';
		}
	}

	return 'http';
}

/**
 * Resolve the host directory for this request.
 *
 * Mirror of MBRPE_Page_Cache::resolve_host(). Keep the two identical.
 *
 * Host is attacker-supplied on every request. The previous version stripped
 * disallowed characters from it and used whatever remained, so any value at
 * all produced a directory — an unauthenticated client could grow the cache
 * sideways indefinitely by varying the header alone.
 *
 * Now it must be a syntactically valid host, and on a single site it must also
 * be one the site actually answers to. On multisite the config is shared by
 * every blog on the network, so no single allow-list can be correct there and
 * the syntax check stands alone.
 *
 * @since 2.0.1
 * @param array $config Drop-in config.
 * @return string Host, or '' to bypass the cache.
 */
function mbrpe_cache_resolve_host( $config ) {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : '';
	if ( '' === $host || strlen( $host ) > 253 ) {
		return '';
	}

	// A hostname, optionally with a port. Rejects rather than strips, so no
	// value can be edited into something that looks like a path component.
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
 * Mobile detection, used only when the site opts into a separate mobile cache.
 *
 * Deliberately crude. A responsive theme needs no mobile variant at all, and the
 * sites that do need one are served fine by a broad regex — this is not a device
 * database and should not become one.
 *
 * @param array $config Drop-in config.
 * @return bool
 */
function mbrpe_cache_is_mobile( $config ) {
	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
	if ( '' === $agent ) {
		return false;
	}

	$pattern = ! empty( $config['mobile_agents'] )
		? (string) $config['mobile_agents']
		: 'Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi';

	return (bool) preg_match( '#' . str_replace( '#', '\#', $pattern ) . '#i', $agent );
}

/**
 * Work out whether this request is from a logged-in member with a usable
 * login cookie, and if so which copies are theirs.
 *
 * The drop-in runs before the database is connected, so it cannot check that a
 * login cookie is genuine. It does not need to. A member's copies are filed
 * under a keyed hash of their whole login cookie, which carries WordPress's own
 * HMAC and session token: only the exact cookie WordPress issued finds them,
 * and only the plugin — after WordPress has verified that cookie — ever
 * writes them. A forged cookie, or a real one from another session, hashes to
 * a file that does not exist, and the request renders normally.
 *
 * Copies are per session, not just per member, because WordPress ties nonces
 * to the session: a copy built for a member's phone would carry nonces their
 * laptop's session cannot use.
 *
 * @since 2.3.2
 * @param array $config Drop-in config.
 * @return array|null|false Member keys; null when this is not a member request
 *                          (the normal cookie rules then apply); false when a
 *                          login cookie is present but unusable — malformed or
 *                          expired — so the request must go to WordPress.
 */
function mbrpe_cache_member( $config ) {
	if ( empty( $config['member_cache'] ) || empty( $config['member_cookie'] ) || empty( $config['member_secret'] ) ) {
		return null;
	}
	if ( ! isset( $config['member_algo'] ) || (int) $config['member_algo'] !== (int) MBRPE_CACHE_MEMBER_ALGO ) {
		return null;
	}

	$name = (string) $config['member_cookie'];
	if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
		return null;
	}

	$value = $_COOKIE[ $name ];
	if ( strlen( $value ) > 4096 ) {
		return false;
	}

	// WordPress's format: login|expiration|token|hmac.
	$parts = explode( '|', $value );
	if ( 4 !== count( $parts ) || '' === $parts[0] || '' === $parts[2] || '' === $parts[3] ) {
		return false;
	}
	if ( ! ctype_digit( $parts[1] ) || (int) $parts[1] < time() ) {
		return false;
	}

	$secret = (string) $config['member_secret'];

	return array(
		'session' => mbrpe_cache_member_hash( 's|' . $value, $secret ),
		'user'    => mbrpe_cache_member_hash( 'u|' . $parts[0], $secret ),
	);
}

/**
 * Keyed hash used for member copies and reset markers.
 *
 * Mirror of MBRPE_Page_Cache::member_hash(). Keep the two identical.
 *
 * @since 2.3.2
 * @param string $data   Input.
 * @param string $secret Site secret from the config.
 * @return string 32 hex characters.
 */
function mbrpe_cache_member_hash( $data, $secret ) {
	return substr( hash_hmac( 'sha256', $data, $secret ), 0, 32 );
}

/**
 * A member's copy of a page sits next to the shared copy, so purging a URL
 * clears every member's copy of it too.
 *
 * Mirror of MBRPE_Page_Cache::member_file(). Keep the two identical.
 *
 * @since 2.3.2
 * @param string $file   Shared entry path (….html).
 * @param array  $member Keys from mbrpe_cache_member().
 * @return string
 */
function mbrpe_cache_member_file( $file, $member ) {
	return substr( $file, 0, -5 ) . '~' . $member['session'] . '.php';
}

/**
 * Serve a member's own copy of this page, if it is still good, and stop.
 *
 * A copy is good while it is younger than the member lifetime — kept shorter
 * than the life of a WordPress nonce, so every form and button on it still
 * works — and newer than the member's reset marker. The plugin touches that
 * marker whenever something about the member changes (they log in or out,
 * submit a form, their profile, role or membership changes), which retires
 * all of their copies at once.
 *
 * @since 2.3.2
 * @param string $copy   Member copy path.
 * @param array  $member Keys from mbrpe_cache_member().
 * @param array  $config Drop-in config.
 * @return void Returns to let WordPress render; exits when it serves.
 */
function mbrpe_cache_member_serve( $copy, $member, $config ) {
	$mtime = @filemtime( $copy ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( ! $mtime ) {
		return;
	}

	$ttl = isset( $config['member_ttl'] ) ? (int) $config['member_ttl'] : 0;
	if ( $ttl <= 0 || ( $mtime + $ttl ) < time() ) {
		return;
	}

	$debug  = ! empty( $config['debug_header'] );
	$marker = rtrim( (string) $config['cache_dir'], '/' ) . '/members/' . $member['user'];
	$reset  = @filemtime( $marker ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $reset && $mtime <= $reset ) {
		if ( $debug ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
			$why = (string) @file_get_contents( $marker, false, null, 0, 120 );
			$why = preg_replace( '/[^\x20-\x7E]/', '', $why );
			header( 'X-MBR-Cache-Note: member copies reset' . ( '' !== $why ? ' by ' . $why : '' ) );
		}
		return;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
	$handle = @fopen( $copy, 'rb' );
	if ( ! $handle ) {
		return;
	}

	$head_len = strlen( MBRPE_CACHE_MEMBER_HEADER );
	if ( fread( $handle, $head_len ) !== MBRPE_CACHE_MEMBER_HEADER ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return;
	}

	$size = (int) @filesize( $copy ) - $head_len; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $size <= 0 ) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return;
	}

	// Copies are stored compressed. Nearly every client takes them as they
	// are; for the rare one that does not, decompress before any header goes
	// out, so a bad copy can still fall back to a normal render.
	$accepts_gzip = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] )
		&& false !== stripos( (string) $_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip' );

	$body = null;
	if ( ! $accepts_gzip ) {
		$body = function_exists( 'gzdecode' ) ? @gzdecode( (string) stream_get_contents( $handle ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $body ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return;
		}
	}

	// The same no-store headers WordPress sends on every logged-in page, so no
	// browser or proxy keeps a member's page around after they log out.
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
	header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
	if ( $debug ) {
		header( 'X-MBR-Cache: HIT-MEMBER' );
		header( 'X-MBR-Cache-Age: ' . max( 0, time() - $mtime ) );
	}

	if ( null === $body ) {
		header( 'Content-Encoding: gzip' );
		header( 'Vary: Accept-Encoding' );
		header( 'Content-Length: ' . $size );
	} else {
		header( 'Content-Length: ' . strlen( $body ) );
	}

	if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) {
		exit;
	}

	if ( null === $body ) {
		fpassthru( $handle );
	} else {
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a stored page.
	}
	exit;
}

/** Mirror MBRPE_Cache_Probe::report() without loading WordPress or emitting a public header. */
function mbrpe_cache_probe_hit( $root, $label ) {
	$id = $_SERVER['HTTP_X_MBR_PROBE'] ?? '';
	if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! in_array( $label, array( 'HIT', 'STALE' ), true ) ) {
		return;
	}
	$file = $root . '/locks/probe-' . hash( 'sha256', $id . ( $_SERVER['REQUEST_URI'] ?? '' ) ) . '.lock';
	if ( is_link( $file ) || @filemtime( $file ) < time() - 15 ) {
		return;
	}
	$fp = @fopen( $file, 'r+b' );
	if ( $fp ) {
		@fwrite( $fp, 'HIT' === $label ? 'H' : 'S' );
		fclose( $fp );
	}
}

/**
 * Emit a cached entry and stop.
 *
 * Handles conditional requests, gzip negotiation and HEAD. Anything unexpected
 * falls through to a normal render rather than risking a corrupt response.
 *
 * @since 2.3.0 $label and $waited, for copies served by stampede protection.
 * @param string $file   Absolute path to the cached HTML.
 * @param int    $mtime  File mtime.
 * @param array  $config Drop-in config.
 * @param string $label  X-MBR-Cache value: HIT, or STALE for an aged-out copy.
 * @param float  $waited Seconds spent waiting for another request to build it.
 * @return void
 */
function mbrpe_cache_serve( $file, $mtime, $config, $label = 'HIT', $waited = 0.0 ) {
	if ( ! empty( $config['proxy_revalidate'] ) ) {
		header( 'Cache-Control: no-cache', false );
	}
	$debug = ! empty( $config['debug_header'] );

	// Conditional GET. Cheapest possible hit: 304 and no body at all.
	$ims = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? (string) $_SERVER['HTTP_IF_MODIFIED_SINCE'] : '';
	if ( '' !== $ims ) {
		$since = strtotime( $ims );
		if ( $since && $since >= $mtime ) {
			header( 'HTTP/1.1 304 Not Modified' );
			if ( $debug ) {
				header( 'X-MBR-Cache: HIT-304' );
			}
			exit;
		}
	}

	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
	header( 'Vary: Accept-Encoding' );
	if ( $debug ) {
		header( 'X-MBR-Cache: ' . $label );
		header( 'X-MBR-Cache-Age: ' . max( 0, time() - $mtime ) );
		if ( $waited > 0 ) {
			header( 'X-MBR-Cache-Waited: ' . (int) round( $waited * 1000 ) . 'ms' );
		}
	}

	// Serve the pre-compressed sibling when the client accepts it. This saves
	// the CPU cost of compressing the same bytes on every single request, which
	// on a busy shared host is the whole ballgame.
	$accepts_gzip = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] )
		&& false !== stripos( (string) $_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip' );

	if ( $accepts_gzip && ! empty( $config['gzip'] ) && is_readable( $file . '.gz' ) ) {
		header( 'Content-Encoding: gzip' );
		$serve = $file . '.gz';
	} else {
		$serve = $file;
	}

	$size = @filesize( $serve ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $size ) {
		header( 'Content-Length: ' . $size );
	}

	// HEAD gets the headers and nothing else.
	if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) {
		exit;
	}

	if ( isset( $_SERVER['HTTP_X_MBR_PROBE'] ) ) {
		mbrpe_cache_probe_hit( $config['cache_dir'], $label );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- WP_Filesystem does not exist yet.
	readfile( $serve );
	exit;
}

mbrpe_advanced_cache_boot();

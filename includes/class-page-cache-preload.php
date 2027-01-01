<?php
/**
 * Full Page Cache — preloading (cache warming).
 *
 * Without this, a cleared page is rebuilt by whoever asks for it first, so
 * that visitor — very often a search engine crawler — gets the slow, uncached
 * version. This class rebuilds pages in the background instead, by requesting
 * them from the site's own server exactly as a visitor would, so the page
 * cache's normal writer stores them.
 *
 * WHEN IT RUNS.
 *
 *   - A full pass whenever the whole cache is cleared: switching caching on,
 *     saving settings, a theme switch, an update, the Purge button. It starts
 *     20 seconds after the clear, so a burst of clears (an update that touches
 *     three plugins) produces one pass rather than three.
 *   - Changed pages: whenever a post is edited, a comment lands or stock
 *     moves, the pages that were cleared are rebuilt about 10 seconds later.
 *     The delay lets the rest of the save finish — page builders and meta
 *     boxes often write after the post itself.
 *   - Expired pages, when a Cache Lifetime is set.
 *   - By hand, from the Cache tab. That fills in missing pages only.
 *
 * Pages that are already cached are always skipped, so a pass over a warm
 * cache costs a file check per page and nothing more.
 *
 * WHERE THE LIST COMES FROM.
 *
 * The site's XML sitemap (a URL set on the tab, else the one from Yoast SEO,
 * Rank Math, All in One SEO, SEOPress, The SEO Framework or WordPress core),
 * so noindexed pages are left out the same way search engines leave them out.
 * With no sitemap, published content of every public post type, newest
 * changes first, then their archive and term pages. The home page always comes
 * first.
 *
 * HOW IT RUNS.
 *
 * In short batches, each in its own background request to admin-ajax.php that
 * hands over to the next when its 20 seconds are up — the same loopback
 * pattern WordPress uses to spawn cron. One page at a time, with a pause
 * between pages, so preloading never competes with visitors for more than one
 * PHP worker. A MySQL named lock stops two batches running at once. A cron
 * health check every two minutes restarts a stalled queue, and on hosts that
 * block loopback requests it does the batches itself.
 *
 * State lives in two non-autoloaded options, read and written directly with
 * SQL: the worker and the requests that clear the cache run in different
 * processes, and the options API's per-request memo would hand each of them a
 * stale copy of the other's writes.
 *
 * @package MBRPE
 * @since   2.3.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MBRPE_Page_Cache_Preload {

	const STATE_OPTION  = 'mbrpe_preload_state';
	const QUEUE_OPTION  = 'mbrpe_preload_queue';
	const KEY_OPTION    = 'mbrpe_preload_key';
	const STYLE_OPTION  = 'mbrpe_preload_style';
	const HEALTH_HOOK   = 'mbrpe_preload_healthcheck';
	const WORKER_ACTION = 'mbrpe_preload_worker';

	/** Seconds between a full clear and the start of the full pass. */
	const FULL_DELAY = 20;

	/** Seconds between a page being cleared after a change and its rebuild. */
	const CHANGED_DELAY = 10;

	/** Seconds each background request works before handing over. */
	const BATCH_SECONDS = 20;

	/** Most changed pages held waiting at once. */
	const MAX_CHANGED = 500;

	/** Most sitemap files read in one pass. */
	const MAX_SITEMAPS = 200;

	const DEFAULT_PAUSE = 500;
	const DEFAULT_MAX   = 5000;
	const LIMIT_MAX     = 50000;

	/**
	 * Pause choices offered on the Cache tab, in milliseconds.
	 */
	const PAUSES = array( 0, 250, 500, 1000, 2000 );

	/**
	 * Single instance.
	 *
	 * @var MBRPE_Page_Cache_Preload|null
	 */
	private static $instance = null;

	/**
	 * A full pass requested during this request: array( reason, delay ).
	 *
	 * @var array|null
	 */
	private static $want_full = null;

	/**
	 * Changed pages to rebuild, collected during this request.
	 *
	 * @var array<string,bool>
	 */
	private static $want_urls = array();

	/**
	 * Whether flush_requests() is hooked to shutdown yet.
	 *
	 * @var bool
	 */
	private static $flush_hooked = false;

	/**
	 * Set while the plugin is being deactivated.
	 *
	 * @var bool
	 */
	private static $switched_off = false;

	/**
	 * Which kind of lock this process holds: 'db', 'tick' or ''.
	 *
	 * @var string
	 */
	private static $lock_kind = '';

	/**
	 * Request style in use by this process (see styles()). Null until loaded.
	 *
	 * @var string|null
	 */
	private static $style = null;

	/**
	 * Whether this process has already tried the other request styles.
	 *
	 * @var bool
	 */
	private static $tried_styles = false;

	/**
	 * Get instance.
	 *
	 * @return MBRPE_Page_Cache_Preload
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Hooks are registered on every request: clears happen in
	 * wp-admin, in cron and on the front end alike.
	 */
	private function __construct() {
		add_action( 'mbrpe_cache_purged_all', array( __CLASS__, 'on_purged_all' ), 10, 2 );
		add_action( 'mbrpe_cache_purged_url', array( __CLASS__, 'on_purged_url' ), 10, 2 );
		add_action( 'mbrpe_cache_purged_post', array( __CLASS__, 'on_purged_post' ), 10, 1 );
		add_action( 'mbrpe_cache_expired', array( __CLASS__, 'on_expired' ) );

		// Used CSS and Mode B hold a page back from the cache while they
		// generate, then announce it. Rebuild it once they have.
		add_action( 'mbrpe_usedcss_purge_url', array( __CLASS__, 'on_generated' ), 20 );
		add_action( 'mbrpe_modeb_purge_url', array( __CLASS__, 'on_generated' ), 20 );

		add_action( 'wp_ajax_nopriv_' . self::WORKER_ACTION, array( __CLASS__, 'handle_worker' ) );
		add_action( 'wp_ajax_' . self::WORKER_ACTION, array( __CLASS__, 'handle_worker' ) );
		add_action( 'wp_ajax_mbrpe_preload_control', array( __CLASS__, 'ajax_control' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- two minutes is the point of the health check.
		add_action( self::HEALTH_HOOK, array( __CLASS__, 'healthcheck' ) );
	}

	// =====================================================================
	// Settings & status
	// =====================================================================

	/**
	 * Preload settings, with defaults for keys an older save never stored.
	 *
	 * @return array{enabled:bool,sitemap:string,pause:int,max:int}
	 */
	public static function settings() {
		$opts = mbrpe()->get_options( 'cache' );

		$pause = isset( $opts['preload_pause'] ) ? (int) $opts['preload_pause'] : self::DEFAULT_PAUSE;
		$max   = isset( $opts['preload_max'] ) ? (int) $opts['preload_max'] : self::DEFAULT_MAX;

		return array(
			'enabled' => ! empty( $opts['preload_enabled'] ),
			'sitemap' => isset( $opts['preload_sitemap'] ) ? (string) $opts['preload_sitemap'] : '',
			'pause'   => in_array( $pause, self::PAUSES, true ) ? $pause : self::DEFAULT_PAUSE,
			'max'     => max( 1, min( self::LIMIT_MAX, $max ) ),
		);
	}

	/**
	 * Is preloading switched on, with page caching running to store the pages?
	 *
	 * @return bool
	 */
	public static function is_active() {
		if ( self::$switched_off ) {
			return false;
		}
		$settings = self::settings();
		return $settings['enabled'] && MBRPE_Page_Cache::is_enabled();
	}

	/**
	 * Validate the sitemap URL typed on the Cache tab.
	 *
	 * Only a sitemap on this site is accepted: the server fetches it, and a
	 * settings field must not be a way to make it fetch arbitrary URLs.
	 *
	 * @param string $value Submitted value.
	 * @return string|WP_Error Clean URL, '' for automatic, or an error.
	 */
	public static function sanitize_sitemap( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		$url = esc_url_raw( $value, array( 'http', 'https' ) );
		if ( '' === $url || ! self::same_site( $url ) ) {
			return new WP_Error(
				'mbrpe_preload_sitemap',
				sprintf(
					/* translators: %s: the site's host name */
					__( 'The preload sitemap must be a full address on this site (%s), such as its sitemap_index.xml. The previous value has been kept.', 'mbr-performance' ),
					wp_parse_url( home_url(), PHP_URL_HOST )
				)
			);
		}

		return $url;
	}

	/**
	 * Everything the Cache tab shows about preloading.
	 *
	 * @return array
	 */
	public static function status() {
		$state    = self::read_state();
		$settings = self::settings();
		$now      = time();
		$counts   = $state['counts'];
		$percent  = null;
		$detail   = '';

		if ( ! MBRPE_Page_Cache::is_enabled() ) {
			$headline = __( 'Off — page caching is switched off, so there is nothing to preload.', 'mbr-performance' );
		} elseif ( ! $settings['enabled'] ) {
			$headline = __( 'Off', 'mbr-performance' );
		} else {
			switch ( $state['status'] ) {
				case 'pending':
					$wait     = (int) $state['not_before'] - $now;
					$headline = $wait > 0
						/* translators: %d: seconds */
						? sprintf( _n( 'Starting in %d second', 'Starting in %d seconds', $wait, 'mbr-performance' ), $wait )
						: __( 'Starting…', 'mbr-performance' );
					$detail   = self::reason_text( $state['reason'] );
					break;

				case 'running':
					$total    = max( 1, (int) $state['total'] );
					$done     = min( $total, (int) $state['offset'] );
					$percent  = (int) floor( $done * 100 / $total );
					$headline = sprintf(
						/* translators: 1: pages done, 2: total pages, 3: percentage */
						__( 'Preloading: %1$s of %2$s pages (%3$d%%)', 'mbr-performance' ),
						number_format_i18n( $done ),
						number_format_i18n( (int) $state['total'] ),
						$percent
					);
					$detail   = self::reason_text( $state['reason'] ) . ' ' . self::source_text( $state['source'] );
					break;

				case 'done':
					$headline = sprintf(
						/* translators: %s: human time difference, e.g. "5 mins" */
						__( 'Finished %s ago', 'mbr-performance' ),
						human_time_diff( (int) $state['finished'], $now )
					);
					$detail   = self::counts_text( $counts ) . ' ' . self::source_text( $state['source'] );
					break;

				case 'stopped':
					$headline = __( 'Stopped', 'mbr-performance' );
					$detail   = __( 'Pages are still cached on their first visit. Preloading starts again the next time the cache is cleared.', 'mbr-performance' );
					break;

				case 'error':
					$headline = __( 'Stopped — this server could not load its own pages', 'mbr-performance' );
					$detail   = sprintf(
						/* translators: %s: the error message from the last attempt */
						__( 'The last attempt failed with: %s', 'mbr-performance' ),
						rtrim( trim( (string) $state['message'] ), '.' ) . '.'
					) . ' ' . __( 'Preloading works by your server requesting its own pages, which some hosts block. Tools → Site Health → Status runs the same kind of request in its "loopback request" test. Page caching itself is unaffected: pages are still cached on their first visit. Test Preloading shows which kinds of request this server accepts.', 'mbr-performance' );
					break;

				default:
					$headline = __( 'Ready — preloading runs the next time the cache is cleared, or press Preload Now.', 'mbr-performance' );
			}
		}

		$changed = count( (array) $state['changed'] );
		$notes   = array();
		if ( $changed > 0 ) {
			$notes[] = sprintf(
				/* translators: %s: number of pages */
				_n( '%s recently changed page waiting to be rebuilt.', '%s recently changed pages waiting to be rebuilt.', $changed, 'mbr-performance' ),
				number_format_i18n( $changed )
			);
		}
		if ( (int) $state['changed_done'] > 0 && (int) $state['changed_last'] > 0 ) {
			$notes[] = sprintf(
				/* translators: 1: number of pages, 2: human time difference */
				__( 'Changed pages rebuilt automatically: %1$s, most recently %2$s ago.', 'mbr-performance' ),
				number_format_i18n( (int) $state['changed_done'] ),
				human_time_diff( (int) $state['changed_last'], $now )
			);
		}

		if ( 'browser' !== self::current_style() ) {
			$notes[] = sprintf(
				/* translators: %s: request style, e.g. "as WordPress (HTTP/1.1)" */
				__( 'Pages are requested %s, because this server refused requests that looked like a browser.', 'mbr-performance' ),
				self::style_label( self::current_style() )
			);
		}

		$errors = array();
		foreach ( (array) $state['errors'] as $error ) {
			if ( is_array( $error ) && isset( $error[0], $error[1] ) ) {
				$errors[] = array(
					'url'     => (string) $error[0],
					'message' => (string) $error[1],
				);
			}
		}

		return array(
			'active'      => self::is_active(),
			'cache_stats' => MBRPE_Page_Cache::stats_text(),
			'status'   => (string) $state['status'],
			'busy'     => self::is_active() && self::has_work( $state ),
			'headline' => $headline,
			'detail'   => trim( $detail ),
			'notes'    => $notes,
			'percent'  => $percent,
			'errors'   => $errors,
		);
	}

	/**
	 * Plain-English reason a pass started.
	 *
	 * @param string $reason Recorded reason.
	 * @return string
	 */
	private static function reason_text( $reason ) {
		if ( 'preload-now' === $reason ) {
			return __( 'Started with Preload Now.', 'mbr-performance' );
		}
		if ( 'manual' === $reason ) {
			return __( 'Rebuilding after the cache was purged by hand.', 'mbr-performance' );
		}
		if ( 'expired' === $reason ) {
			return __( 'Rebuilding pages that reached the end of their Cache Lifetime.', 'mbr-performance' );
		}
		if ( '' === $reason ) {
			return '';
		}
		/* translators: %s: short reason code, e.g. settings-saved */
		return sprintf( __( 'Rebuilding after the cache was cleared (%s).', 'mbr-performance' ), $reason );
	}

	/**
	 * Where the page list came from.
	 *
	 * @param string $source Recorded source.
	 * @return string
	 */
	private static function source_text( $source ) {
		/* translators: %s: e.g. "Yoast SEO sitemap" or "published content" */
		return '' === $source ? '' : sprintf( __( 'Pages from: %s.', 'mbr-performance' ), $source );
	}

	/**
	 * Summary of a finished pass.
	 *
	 * @param array $counts Outcome counts.
	 * @return string
	 */
	private static function counts_text( $counts ) {
		if ( 0 === (int) $counts['cached'] && 0 === (int) $counts['skipped'] && 0 === (int) $counts['failed'] ) {
			return 0 === (int) $counts['already']
				? __( 'There were no pages to preload.', 'mbr-performance' )
				/* translators: %s: number of pages */
				: sprintf( _n( 'The %s page was already cached.', 'All %s pages were already cached.', (int) $counts['already'], 'mbr-performance' ), number_format_i18n( (int) $counts['already'] ) );
		}

		$parts = array(
			/* translators: %s: number of pages */
			sprintf( _n( '%s page cached', '%s pages cached', (int) $counts['cached'], 'mbr-performance' ), number_format_i18n( (int) $counts['cached'] ) ),
		);
		if ( (int) $counts['already'] > 0 ) {
			/* translators: %s: number of pages */
			$parts[] = sprintf( _n( '%s already cached', '%s already cached', (int) $counts['already'], 'mbr-performance' ), number_format_i18n( (int) $counts['already'] ) );
		}
		if ( (int) $counts['skipped'] > 0 ) {
			/* translators: %s: number of pages */
			$parts[] = sprintf( _n( '%s not cacheable', '%s not cacheable', (int) $counts['skipped'], 'mbr-performance' ), number_format_i18n( (int) $counts['skipped'] ) );
		}
		if ( (int) $counts['failed'] > 0 ) {
			/* translators: %s: number of pages */
			$parts[] = sprintf( _n( '%s failed', '%s failed', (int) $counts['failed'], 'mbr-performance' ), number_format_i18n( (int) $counts['failed'] ) );
		}
		return implode( ', ', $parts ) . '.';
	}

	// =====================================================================
	// Triggers
	// =====================================================================

	/**
	 * The whole cache was cleared.
	 *
	 * @param int    $removed Entries removed.
	 * @param string $reason  Why.
	 * @return void
	 */
	public static function on_purged_all( $removed = 0, $reason = '' ) {
		if ( 'deactivation' === $reason ) {
			return;
		}
		self::$want_full = array( '' !== (string) $reason ? (string) $reason : 'cleared', self::FULL_DELAY );
		self::hook_flush();
	}

	/**
	 * One URL was cleared. Rebuild it if there was something there to clear —
	 * a page nobody had visited does not need warming because it changed.
	 *
	 * @param string $url     Absolute URL.
	 * @param int    $removed Entries removed.
	 * @return void
	 */
	public static function on_purged_url( $url, $removed = 0 ) {
		if ( (int) $removed > 0 && is_string( $url ) && '' !== $url ) {
			self::$want_urls[ $url ] = true;
			self::hook_flush();
		}
	}

	/**
	 * A post changed. Its own page is rebuilt even when it was never cached —
	 * a newly published post is exactly the page about to get traffic.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_purged_post( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return;
		}
		$link = get_permalink( $post );
		if ( $link ) {
			self::$want_urls[ $link ] = true;
			self::hook_flush();
		}
	}

	/**
	 * Used CSS or Mode B finished generating for a page.
	 *
	 * @param string $url Absolute URL.
	 * @return void
	 */
	public static function on_generated( $url ) {
		if ( is_string( $url ) && '' !== $url ) {
			self::$want_urls[ $url ] = true;
			self::hook_flush();
		}
	}

	/**
	 * The hourly sweep deleted entries past their Cache Lifetime.
	 *
	 * @param int $removed Entries removed.
	 * @return void
	 */
	public static function on_expired( $removed = 0 ) {
		if ( (int) $removed > 0 && null === self::$want_full ) {
			self::$want_full = array( 'expired', self::CHANGED_DELAY );
			self::hook_flush();
		}
	}

	/**
	 * Collect requests for the rest of this request and act on them once.
	 *
	 * A single post save can clear twenty URLs; this turns that into one
	 * state write and one background request.
	 *
	 * @return void
	 */
	private static function hook_flush() {
		if ( ! self::$flush_hooked ) {
			self::$flush_hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush_requests' ), 100 );
		}
	}

	/**
	 * Record what this request asked for and start a worker.
	 *
	 * @return void
	 */
	public static function flush_requests() {
		$full = self::$want_full;
		$urls = array_keys( self::$want_urls );

		self::$want_full = null;
		self::$want_urls = array();

		if ( ( null === $full && empty( $urls ) ) || ! self::is_active() ) {
			return;
		}

		$state = self::read_state();
		if ( null !== $full ) {
			$state = self::begin_full( $state, $full[0], $full[1] );
		}
		if ( $urls ) {
			$state = self::add_changed( $state, $urls );
		}
		self::write_state( $state );
		self::kick();
	}

	/**
	 * Reset the state for a new full pass.
	 *
	 * A pass already pending or running is replaced: the cache has just been
	 * cleared again, so its progress no longer means anything.
	 *
	 * @param array  $state  Current state.
	 * @param string $reason Why.
	 * @param int    $delay  Seconds before it starts.
	 * @return array
	 */
	private static function begin_full( $state, $reason, $delay ) {
		$state['status']     = 'pending';
		$state['run']        = wp_generate_password( 12, false );
		$state['reason']     = sanitize_key( $reason );
		$state['requested']  = time();
		$state['not_before'] = time() + max( 0, (int) $delay );
		$state['started']    = 0;
		$state['finished']   = 0;
		$state['total']      = 0;
		$state['offset']     = 0;
		$state['source']     = '';
		$state['counts']     = self::blank_counts();
		$state['errors']     = array();
		$state['message']    = '';
		return $state;
	}

	/**
	 * Queue changed pages.
	 *
	 * Each addition pushes the start back to CHANGED_DELAY from now, so a save
	 * that is still writing (meta boxes, page builders) finishes first.
	 *
	 * @param array $state Current state.
	 * @param array $urls  Absolute URLs.
	 * @return array
	 */
	private static function add_changed( $state, $urls ) {
		$now     = time();
		$changed = (array) $state['changed'];

		foreach ( $urls as $url ) {
			$url = self::normalise( $url );
			if ( '' === $url || self::too_often( $state, $url ) ) {
				continue;
			}
			unset( $changed[ $url ] );
			$changed[ $url ] = $now;
		}

		if ( count( $changed ) > self::MAX_CHANGED ) {
			$changed = array_slice( $changed, -self::MAX_CHANGED, null, true );
		}

		$state['changed']       = $changed;
		$state['changed_after'] = $now + self::CHANGED_DELAY;
		return $state;
	}

	/**
	 * Has this page been rebuilt three times in the last ten minutes?
	 *
	 * A guard against a page whose own render clears it again — a plugin that
	 * updates the post on view, say — turning preloading into a loop.
	 *
	 * @param array  $state State.
	 * @param string $url   URL.
	 * @return bool
	 */
	private static function too_often( $state, $url ) {
		$key = md5( $url );
		if ( empty( $state['recent'][ $key ] ) ) {
			return false;
		}
		list( $count, $since ) = $state['recent'][ $key ];
		return $count >= 3 && $since > time() - 10 * MINUTE_IN_SECONDS;
	}

	/**
	 * Count a rebuild of a changed page for too_often().
	 *
	 * @param array  $state State.
	 * @param string $url   URL.
	 * @return array
	 */
	private static function note_recent( $state, $url ) {
		$now    = time();
		$recent = array();
		foreach ( (array) $state['recent'] as $key => $entry ) {
			if ( is_array( $entry ) && isset( $entry[1] ) && $entry[1] > $now - 10 * MINUTE_IN_SECONDS ) {
				$recent[ $key ] = $entry;
			}
		}
		$key            = md5( $url );
		$recent[ $key ] = isset( $recent[ $key ] ) ? array( $recent[ $key ][0] + 1, $recent[ $key ][1] ) : array( 1, $now );

		$state['recent'] = $recent;
		return $state;
	}

	// =====================================================================
	// Running
	// =====================================================================

	/**
	 * Start a background worker, and make sure the health check is scheduled.
	 *
	 * @return void
	 */
	public static function kick() {
		self::dispatch();
		if ( ! wp_next_scheduled( self::HEALTH_HOOK ) ) {
			wp_schedule_event( time() + 120, 'mbrpe_two_minutes', self::HEALTH_HOOK );
		}
	}

	/**
	 * Fire-and-forget request to the worker endpoint.
	 *
	 * @return void
	 */
	private static function dispatch() {
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => array(
					'action' => self::WORKER_ACTION,
					'key'    => self::key(),
				),
			)
		);
	}

	/**
	 * Shared secret for the worker endpoint, so nobody else can set it off.
	 *
	 * @return string
	 */
	private static function key() {
		$key = get_option( self::KEY_OPTION );
		if ( is_string( $key ) && strlen( $key ) >= 32 ) {
			return $key;
		}

		$key = wp_generate_password( 40, false );
		if ( ! add_option( self::KEY_OPTION, $key, '', false ) ) {
			// Another request created it a moment ago; use theirs.
			wp_cache_delete( self::KEY_OPTION, 'options' );
			$stored = get_option( self::KEY_OPTION );
			if ( is_string( $stored ) && strlen( $stored ) >= 32 ) {
				return $stored;
			}
			update_option( self::KEY_OPTION, $key, false );
		}
		return $key;
	}

	/**
	 * admin-ajax.php endpoint for the background worker.
	 *
	 * Open to logged-out requests because the loopback carries no cookies;
	 * the shared key is what authorises it.
	 *
	 * @return void
	 */
	public static function handle_worker() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorised by the shared key; a loopback request has no session for a nonce.
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		if ( '' === $key || ! hash_equals( self::key(), $key ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- disabled on some hosts; the batch length allows for that.
		}

		self::run_batch( self::BATCH_SECONDS );

		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Cron health check: restart a stalled queue, or do the work itself where
	 * loopback requests are blocked.
	 *
	 * @return void
	 */
	public static function healthcheck() {
		$state = self::read_state();

		if ( ! self::is_active() || ! self::has_work( $state ) ) {
			wp_clear_scheduled_hook( self::HEALTH_HOOK );
			return;
		}

		// A live worker touches the state at least every few seconds.
		if ( time() - (int) $state['tick'] < 90 ) {
			return;
		}

		self::run_batch( self::BATCH_SECONDS );
	}

	/**
	 * Add the two-minute schedule the health check runs on.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules['mbrpe_two_minutes'] ) ) {
			$schedules['mbrpe_two_minutes'] = array(
				'interval' => 120,
				'display'  => __( 'Every two minutes (MBR Performance cache preloading)', 'mbr-performance' ),
			);
		}
		return $schedules;
	}

	/**
	 * Is there anything left to do?
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function has_work( $state ) {
		return in_array( $state['status'], array( 'pending', 'running' ), true ) || ! empty( $state['changed'] );
	}

	/**
	 * Work through the queue for up to $budget seconds.
	 *
	 * @param int $budget Seconds.
	 * @return void
	 */
	public static function run_batch( $budget ) {
		if ( ! self::is_active() || ! self::lock() ) {
			return;
		}

		$deadline  = microtime( true ) + max( 1, (int) $budget );
		$settings  = self::settings();
		$config    = MBRPE_Page_Cache_Dropin::build_config( true );
		$queue     = null;
		$queue_run = '';
		$fails     = 0;
		$progress  = false;

		try {
			while ( microtime( true ) < $deadline ) {
				$state = self::read_state();
				$now   = time();

				// 1. Pages that changed, once their short delay is up.
				if ( ! empty( $state['changed'] ) && $now >= (int) $state['changed_after'] ) {
					reset( $state['changed'] );
					$url    = (string) key( $state['changed'] );
					$started_at = microtime( true );
					$result = self::warm( $url, $config, true );
					$result['elapsed_ms'] = (int) round( 1000 * ( microtime( true ) - $started_at ) );

					self::update_state(
						function ( $s ) use ( $url, $result ) {
							unset( $s['changed'][ $url ] );
							$s = self::note_recent( $s, $url );
							if ( 'cached' === $result['outcome'] ) {
								$s['changed_done'] = (int) $s['changed_done'] + 1;
								$s['changed_last'] = time();
							} elseif ( '' !== $result['message'] ) {
								$s = self::note_error( $s, $url, $result['message'] );
							}
							$s['tick'] = time();
							return $s;
						}
					);

					$progress = true;
					self::pause( $result, $settings, $deadline );
					continue;
				}

				// 2. A full pass waiting to start.
				if ( 'pending' === $state['status'] ) {
					if ( $now < (int) $state['not_before'] ) {
						self::touch();
						sleep( 1 );
						$progress = true; // Due soon: the next batch must pick it up.
						continue;
					}

					$run    = (string) $state['run'];
					$source = '';
					$urls   = self::collect( $settings, $config, $source );

					$started = self::update_state(
						function ( $s ) use ( $run, $urls, $source ) {
							if ( $s['run'] !== $run || 'pending' !== $s['status'] ) {
								return null; // Superseded while we were collecting.
							}
							$s['status']  = 'running';
							$s['started'] = time();
							$s['total']   = count( $urls );
							$s['offset']  = 0;
							$s['source']  = $source;
							$s['tick']    = time();
							return $s;
						}
					);
					if ( $started ) {
						self::write_queue( $urls );
						$queue     = $urls;
						$queue_run = $run;
					}
					$progress = true;
					continue;
				}

				// 3. A full pass in progress.
				if ( 'running' === $state['status'] ) {
					if ( null === $queue || $queue_run !== $state['run'] ) {
						$queue     = self::read_queue();
						$queue_run = (string) $state['run'];
					}

					$run    = $queue_run;
					$offset = (int) $state['offset'];

					if ( $offset >= count( $queue ) ) {
						self::update_state(
							function ( $s ) use ( $run ) {
								if ( $s['run'] !== $run || 'running' !== $s['status'] ) {
									return null;
								}
								$s['status']   = 'done';
								$s['finished'] = time();
								$s['tick']     = time();
								return $s;
							}
						);
						self::write_queue( array() );
						delete_transient( 'mbrpe_cache_stats' ); // Show the new count straight away.
						$queue    = null;
						$progress = true;
						continue;
					}

					$url    = (string) $queue[ $offset ];
					$started_at = microtime( true );
					$result = self::warm( $url, $config, false );
					$result['elapsed_ms'] = (int) round( 1000 * ( microtime( true ) - $started_at ) );
					$fails  = $result['unreachable'] ? $fails + 1 : 0;
					$streak = $fails;

					self::update_state(
						function ( $s ) use ( $run, $offset, $url, $result, $streak ) {
							if ( $s['run'] !== $run || 'running' !== $s['status'] ) {
								return null;
							}
							$s['offset'] = max( (int) $s['offset'], $offset + 1 );
							$s['counts'][ $result['outcome'] ] = (int) $s['counts'][ $result['outcome'] ] + 1;
							if ( '' !== $result['message'] ) {
								$s = self::note_error( $s, $url, $result['message'] );
							}

							// Five unreachable pages in a row, and not one success:
							// the server cannot reach itself. Stop and say so
							// rather than grind through the rest.
							$good = (int) $s['counts']['cached'] + (int) $s['counts']['already'] + (int) $s['counts']['skipped'];
							if ( $streak >= 5 && 0 === $good ) {
								$s['status']   = 'error';
								$s['message']  = $result['message'];
								$s['finished'] = time();
							}

							$s['tick'] = time();
							return $s;
						}
					);

					$progress = true;
					self::pause( $result, $settings, $deadline );
					continue;
				}

				// 4. Nothing due. Changed pages due within this batch are
				// worth waiting for; anything later is the next worker's.
				if ( ! empty( $state['changed'] ) ) {
					$wait = (int) $state['changed_after'] - $now;
					if ( $wait > 0 && microtime( true ) + $wait < $deadline ) {
						self::touch();
						sleep( min( $wait, 2 ) );
						continue;
					}
				}

				break;
			}
		} finally {
			self::unlock();
		}

		// Hand over to a fresh request rather than run past the time limit. A
		// batch that achieved nothing leaves it to the health check, so a
		// fault can never become a tight loop of requests.
		if ( $progress && self::has_work( self::read_state() ) ) {
			self::dispatch();
		}
	}

	/**
	 * Sleep for the configured pause, after a page that was actually requested.
	 *
	 * @param array $result   Result of warm().
	 * @param array $settings Settings.
	 * @param float $deadline Batch deadline.
	 * @return void
	 */
	private static function pause( $result, $settings, $deadline ) {
		if ( empty( $result['requested'] ) ) {
			return;
		}
		$settings['pause'] = (int) apply_filters( 'mbrpe_preload_delay_ms', $settings['pause'], $result['elapsed_ms'] ?? 0 );
		if ( $settings['pause'] <= 0 ) {
			return;
		}
		$left = $deadline - microtime( true );
		if ( $left > 0 ) {
			usleep( (int) ( min( $settings['pause'] / 1000, $left ) * 1000000 ) );
		}
	}

	/**
	 * Request one page (and its mobile copy, with Separate Mobile Cache on),
	 * unless it is already cached.
	 *
	 * @param string $url     Absolute URL.
	 * @param array  $config  Compiled cache config.
	 * @param bool   $changed True for a changed page: a 404 or 410 then means
	 *                        it was deleted or unpublished, which is not a
	 *                        failure.
	 * @return array{outcome:string,message:string,unreachable:bool,requested:bool}
	 */
	private static function warm( $url, $config, $changed ) {
		$result = array(
			'outcome'     => 'already',
			'message'     => '',
			'unreachable' => false,
			'requested'   => false,
		);

		$variants = array( '' );
		if ( ! empty( $config['vary_mobile'] ) ) {
			$variants[] = '-mobile';
		}
		$ttl = isset( $config['ttl'] ) ? (int) $config['ttl'] : 0;

		foreach ( $variants as $variant ) {
			$file = self::file_for( $url, $variant );
			if ( '' === $file ) {
				$result['outcome'] = 'skipped';
				return $result;
			}
			if ( self::is_fresh( $file, $ttl ) ) {
				continue;
			}

			$result['requested'] = true;
			$mobile              = '-mobile' === $variant;

			$response = self::fetch( $url, $mobile, 25, 0 );

			// What counts is whether the page is now in the cache, not whether
			// the response reached us intact: a connection that fails after the
			// server has finished still leaves the page stored.
			if ( self::is_fresh( $file, $ttl ) ) {
				$result['outcome'] = 'cached';
				continue;
			}

			// Refused outright. Some hosts' bot protection drops a request that
			// claims to be a browser but comes from the server itself, while
			// letting WordPress's own requests through. Try the other styles
			// once, and keep whichever this server accepts.
			if ( is_wp_error( $response ) ) {
				$retry = self::try_other_styles( $url, $mobile, 25, 0 );
				if ( null !== $retry ) {
					$response = $retry;
					if ( self::is_fresh( $file, $ttl ) ) {
						$result['outcome'] = 'cached';
						continue;
					}
				}
			}

			// A hosting HIT may contain an old MBR MISS (or even a HIT for a
			// file removed since). Ask SiteGround for one direct render of the
			// same public page. Never replay visitor cookies or trust its HTML.
			if ( self::retry_proxy( $url, $response ) ) {
				$args = self::request_args( self::current_style(), $mobile, 25, 0 );
				$args['cookies'] = array( 'wpSGCacheBypass' => '1' );
				$args['headers']['Cache-Control'] = 'no-cache';
				$args['headers']['Pragma'] = 'no-cache';
				$response = wp_remote_get( $url, $args );
				if ( self::is_fresh( $file, $ttl ) ) {
					$result['outcome'] = 'cached';
					continue;
				}
			}

			if ( is_wp_error( $response ) ) {
				$result['outcome']     = 'failed';
				$result['message']     = $response->get_error_message();
				$result['unreachable'] = true;
				return $result;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( ( $code >= 300 && $code < 400 ) || ( $changed && in_array( $code, array( 404, 410 ), true ) ) ) {
				$result['outcome'] = 'skipped';
				return $result;
			}

			if ( 200 !== $code ) {
				$result['outcome'] = 'failed';
				/* translators: %d: HTTP status code */
				$result['message'] = sprintf( __( 'The page answered with HTTP %d.', 'mbr-performance' ), $code );
				return $result;
			}

			// A 200 alone never proves that the file was populated.
			$result['outcome'] = 'skipped';
			if ( MBRPE_Cache_Probe::proxy_hit( $response ) ) {
				$result['message'] = __( 'Hosting cache hit. No fresh MBR file. Clear the hosting page cache once and check Hosting Proxy Compatibility.', 'mbr-performance' );
			} elseif ( 'BYPASS' === strtoupper( (string) wp_remote_retrieve_header( $response, 'x-mbr-cache' ) ) ) {
				$reason = MBRPE_Cache_Probe::reason( wp_remote_retrieve_header( $response, 'x-mbr-cache-reason' ) );
				$result['message'] = __( 'MBR bypassed this response.', 'mbr-performance' ) . ( $reason ? ' ' . $reason : '' );
			} elseif ( wp_remote_retrieve_header( $response, 'set-cookie' ) || ! empty( $response['cookies'] ) || preg_match( '/\b(private|no-store)\b/i', (string) wp_remote_retrieve_header( $response, 'cache-control' ) ) ) {
				$result['message'] = __( 'The response sets a cookie or requests privacy. MBR did not store it.', 'mbr-performance' );
			} else {
				$result['message'] = __( 'HTTP 200 without a fresh MBR file. Check Cache Bypass Detective and cache folder permissions.', 'mbr-performance' );
			}
			return $result;
		}

		return $result;
	}

	/** Only retry a successful hosting HIT on our own origin, with no redirects. */
	private static function retry_proxy( $url, $response ) {
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$layer = wp_remote_retrieve_header( $response, 'x-proxy-cache' );
		if ( ! is_string( $layer ) || 'HIT' !== strtoupper( trim( $layer ) ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		return $parts && $home && self::same_site( $url ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& ! isset( $parts['query'] ) && ! isset( $parts['fragment'] )
			&& $parts['scheme'] === $home['scheme'] && ( $parts['port'] ?? null ) === ( $home['port'] ?? null );
	}

	/**
	 * The user agent preloading sends.
	 *
	 * A real browser's, with our name appended. Never a bot's: some themes and
	 * plugins leave things out for bots — a cookie banner, say — and the copy
	 * preloading stores is the one every visitor then gets.
	 *
	 * @param bool $mobile Mobile variant.
	 * @return string
	 */
	private static function user_agent( $mobile ) {
		$agent = $mobile
			? 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'
			: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

		/**
		 * Filter the user agent cache preloading requests pages with.
		 *
		 * @since 2.3.0
		 * @param string $agent  User agent.
		 * @param bool   $mobile Whether this is the mobile variant.
		 */
		return (string) apply_filters( 'mbrpe_preload_user_agent', $agent . ' MBR-Performance-Preload/' . MBRPE_VERSION, $mobile );
	}

	/**
	 * The ways preloading can ask for a page, most preferred first.
	 *
	 *   browser       A browser's user agent, so the stored copy is exactly the
	 *                 page a visitor gets. The default.
	 *   browser-full  The same, with the other headers a browser sends. Some
	 *                 bot protection refuses a browser user agent that arrives
	 *                 without them.
	 *   wordpress     WordPress's own user agent, as WP-Cron and Site Health
	 *                 use, over HTTP/1.1.
	 *   wordpress-1.0 Exactly what Site Health's loopback test sends: WordPress's
	 *                 user agent and defaults, HTTP/1.0.
	 *
	 * The WordPress styles are fallbacks only. Almost every site renders the
	 * same page for them, but a plugin that hides something from "bots" might
	 * treat that user agent as one.
	 *
	 * @return string[]
	 */
	private static function styles() {
		return array( 'browser', 'browser-full', 'wordpress', 'wordpress-1.0' );
	}

	/**
	 * Plain-English name of a request style.
	 *
	 * @param string $style Style.
	 * @return string
	 */
	private static function style_label( $style ) {
		$labels = array(
			'browser'       => __( 'as a browser', 'mbr-performance' ),
			'browser-full'  => __( 'as a browser, with full browser headers', 'mbr-performance' ),
			'wordpress'     => __( 'as WordPress (HTTP/1.1)', 'mbr-performance' ),
			'wordpress-1.0' => __( 'as WordPress, exactly like Site Health (HTTP/1.0)', 'mbr-performance' ),
		);
		return isset( $labels[ $style ] ) ? $labels[ $style ] : $style;
	}

	/**
	 * The request style this site last succeeded with.
	 *
	 * @return string
	 */
	private static function current_style() {
		if ( null === self::$style ) {
			$stored      = self::get_raw( self::STYLE_OPTION );
			self::$style = in_array( $stored, self::styles(), true ) ? $stored : 'browser';
		}
		return self::$style;
	}

	/**
	 * Remember a request style that works here.
	 *
	 * @param string $style Style.
	 * @return void
	 */
	private static function use_style( $style ) {
		self::$style = $style;
		self::put_raw( self::STYLE_OPTION, $style );
	}

	/**
	 * wp_remote_get() arguments for a request style.
	 *
	 * @param string $style       Style.
	 * @param bool   $mobile      Mobile variant.
	 * @param int    $timeout     Seconds.
	 * @param int    $redirection Redirects to follow.
	 * @return array
	 */
	private static function request_args( $style, $mobile, $timeout, $redirection ) {
		$args = array(
			'timeout'     => $timeout,
			'redirection' => $redirection,
			// HTTP/1.1 rather than WordPress's default 1.0 wherever possible. A
			// 1.0 response is framed only by the server closing the connection,
			// and some hosts' front ends close TLS without a close_notify alert,
			// which current cURL and OpenSSL report as "cURL error 56 …
			// unexpected eof while reading".
			'httpversion' => '1.1',
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			'cookies'     => array(),
			'user-agent'  => self::user_agent( $mobile ),
			'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' ),
		);

		if ( 'browser-full' === $style ) {
			$args['headers'] = array(
				'Accept'                    => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
				'Accept-Language'           => str_replace( '_', '-', get_locale() ) . ',en;q=0.8',
				'Cache-Control'             => 'no-cache',
				'Sec-Fetch-Dest'            => 'document',
				'Sec-Fetch-Mode'            => 'navigate',
				'Sec-Fetch-Site'            => 'none',
				'Sec-Fetch-User'            => '?1',
				'Upgrade-Insecure-Requests' => '1',
			);
		} elseif ( 'wordpress' === $style || 'wordpress-1.0' === $style ) {
			/** This filter is documented in wp-includes/class-wp-http.php */
			$agent = apply_filters( 'http_headers_useragent', 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ), '' );

			// The page cache files a request under its mobile variant by user
			// agent, so the mobile copy still needs a mobile marker.
			$args['user-agent'] = $mobile ? $agent . ' Mobile' : $agent;
			if ( 'wordpress-1.0' === $style ) {
				$args['httpversion'] = '1.0';
				$args['headers']     = array();
			}
		}

		return $args;
	}

	/**
	 * Request a URL in the current style.
	 *
	 * @param string $url         URL.
	 * @param bool   $mobile      Mobile variant.
	 * @param int    $timeout     Seconds.
	 * @param int    $redirection Redirects to follow.
	 * @return array|WP_Error
	 */
	private static function fetch( $url, $mobile, $timeout, $redirection ) {
		return wp_remote_get( $url, self::request_args( self::current_style(), $mobile, $timeout, $redirection ) );
	}

	/**
	 * After the current style was refused, try the others — once per process,
	 * so a server that refuses everything costs a handful of requests, not a
	 * handful per page. The first that gets an answer becomes the style used
	 * from then on, on this and later passes.
	 *
	 * @param string $url         URL.
	 * @param bool   $mobile      Mobile variant.
	 * @param int    $timeout     Seconds.
	 * @param int    $redirection Redirects to follow.
	 * @return array|null The response from the style that worked, or null.
	 */
	private static function try_other_styles( $url, $mobile, $timeout, $redirection ) {
		if ( self::$tried_styles ) {
			return null;
		}
		self::$tried_styles = true;

		$current = self::current_style();
		foreach ( self::styles() as $style ) {
			if ( $style === $current ) {
				continue;
			}
			$response = wp_remote_get( $url, self::request_args( $style, $mobile, $timeout, $redirection ) );
			if ( ! is_wp_error( $response ) ) {
				self::use_style( $style );
				return $response;
			}
		}
		return null;
	}

	/**
	 * Test Preloading: request the home page in every style and report.
	 *
	 * Adopts the most preferred style that works, so a site whose server
	 * refuses the default is fixed by pressing the button.
	 *
	 * @return array[] One row per style: style, label, ok, detail.
	 */
	public static function test_styles() {
		$url  = home_url( '/' );
		$rows = array();

		foreach ( self::styles() as $style ) {
			$start    = microtime( true );
			$response = wp_remote_get( $url, self::request_args( $style, false, 15, 0 ) );
			$elapsed  = microtime( true ) - $start;

			if ( is_wp_error( $response ) ) {
				$ok     = false;
				$detail = $response->get_error_message();
			} else {
				$code   = (int) wp_remote_retrieve_response_code( $response );
				$ok     = $code >= 200 && $code < 400 && 202 !== $code;
				$detail = sprintf(
					/* translators: 1: HTTP status, 2: size, 3: seconds */
					__( 'HTTP %1$d, %2$s in %3$s s', 'mbr-performance' ),
					$code,
					size_format( strlen( (string) wp_remote_retrieve_body( $response ) ) ),
					number_format_i18n( $elapsed, 2 )
				);
				if ( MBRPE_Cache_Probe::proxy_hit( $response ) ) {
					$detail .= ' ' . __( 'Hosting cache hit. This test did not reach the MBR writer.', 'mbr-performance' );
				}
			}

			$rows[] = array(
				'style'  => $style,
				'label'  => self::style_label( $style ),
				'ok'     => $ok,
				'detail' => $detail,
			);
		}

		foreach ( $rows as $row ) {
			if ( $row['ok'] ) {
				if ( $row['style'] !== self::current_style() ) {
					self::use_style( $row['style'] );
				}
				break;
			}
		}

		return $rows;
	}

	/**
	 * Cache file a URL is stored in. Mirrors MBRPE_Page_Cache::current_file_path().
	 *
	 * @param string $url     Absolute URL.
	 * @param string $variant '' or '-mobile'.
	 * @return string Path, or '' for a URL outside this site.
	 */
	private static function file_for( $url, $variant ) {
		$dir = MBRPE_Page_Cache_Purge::url_to_dir( $url );
		return '' === $dir ? '' : $dir . '/index' . $variant . '.html';
	}

	/**
	 * Is there a cached copy that has not passed its lifetime?
	 *
	 * @param string $file Path.
	 * @param int    $ttl  Lifetime in seconds, 0 for none.
	 * @return bool
	 */
	private static function is_fresh( $file, $ttl ) {
		clearstatcache( true, $file );
		$mtime = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $mtime && is_file( $file ) && is_readable( $file ) && @filesize( $file ) > 0 && ( $ttl <= 0 || ( $mtime + $ttl ) >= time() );
	}

	// =====================================================================
	// The page list
	// =====================================================================

	/**
	 * Build the list of pages for a full pass.
	 *
	 * @param array  $settings Settings.
	 * @param array  $config   Compiled cache config.
	 * @param string $source   Set to a description of where the list came from.
	 * @return string[]
	 */
	private static function collect( $settings, $config, &$source ) {
		$limit = (int) $settings['max'];
		$list  = array();

		$add = function ( $url ) use ( &$list, $config, $limit ) {
			if ( count( $list ) >= $limit ) {
				return;
			}
			$url = self::normalise( $url );
			if ( '' !== $url && ! isset( $list[ $url ] ) && ! self::excluded( $url, $config ) ) {
				$list[ $url ] = true;
			}
		};

		// The home page first, and the blog page when it is a separate page.
		$add( home_url( '/' ) );
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page && 'page' === get_option( 'show_on_front' ) ) {
			$add( get_permalink( $posts_page ) );
		}

		$found = array();
		foreach ( self::sitemap_candidates( $settings['sitemap'] ) as $candidate ) {
			$found = self::read_sitemap( $candidate['url'], $limit );
			if ( $found ) {
				$source = $candidate['label'];
				break;
			}
		}

		if ( $found ) {
			foreach ( $found as $url ) {
				$add( $url );
			}
		} else {
			$source = __( 'published content (no sitemap found)', 'mbr-performance' );
			foreach ( self::content_urls( $limit ) as $url ) {
				$add( $url );
			}
		}

		/**
		 * Filter the pages a full preload pass requests, in order.
		 *
		 * @since 2.3.0
		 * @param string[] $urls Absolute URLs.
		 */
		$urls = (array) apply_filters( 'mbrpe_preload_urls', array_keys( $list ) );

		$clean = array();
		foreach ( $urls as $url ) {
			$url = self::normalise( $url );
			if ( '' !== $url ) {
				$clean[ $url ] = true;
			}
		}

		return array_slice( array_keys( $clean ), 0, $limit );
	}

	/**
	 * Sitemaps to try, in order.
	 *
	 * @param string $custom Sitemap URL from the settings, or ''.
	 * @return array<int,array{url:string,label:string}>
	 */
	private static function sitemap_candidates( $custom ) {
		$candidates = array();

		if ( '' !== $custom ) {
			/* translators: %s: sitemap URL */
			$candidates[] = array( $custom, sprintf( __( 'the sitemap at %s', 'mbr-performance' ), $custom ) );
		}

		$known = array(
			'WPSEO_VERSION'              => array( '/sitemap_index.xml', __( 'the Yoast SEO sitemap', 'mbr-performance' ) ),
			'RANK_MATH_VERSION'          => array( '/sitemap_index.xml', __( 'the Rank Math sitemap', 'mbr-performance' ) ),
			'AIOSEO_VERSION'             => array( '/sitemap.xml', __( 'the All in One SEO sitemap', 'mbr-performance' ) ),
			'SEOPRESS_VERSION'           => array( '/sitemaps.xml', __( 'the SEOPress sitemap', 'mbr-performance' ) ),
			'THE_SEO_FRAMEWORK_VERSION'  => array( '/sitemap.xml', __( 'The SEO Framework sitemap', 'mbr-performance' ) ),
		);
		foreach ( $known as $constant => $sitemap ) {
			if ( defined( $constant ) ) {
				$candidates[] = array( home_url( $sitemap[0] ), $sitemap[1] );
			}
		}

		if ( function_exists( 'wp_sitemaps_get_server' ) && function_exists( 'get_sitemap_url' ) ) {
			$server = wp_sitemaps_get_server();
			if ( $server && method_exists( $server, 'sitemaps_enabled' ) && $server->sitemaps_enabled() ) {
				$core = get_sitemap_url( 'index' );
				if ( $core ) {
					$candidates[] = array( $core, __( 'the WordPress sitemap', 'mbr-performance' ) );
				}
			}
		}

		$out  = array();
		$seen = array();
		foreach ( $candidates as $candidate ) {
			if ( isset( $seen[ $candidate[0] ] ) ) {
				continue;
			}
			$seen[ $candidate[0] ] = true;
			$out[]                 = array(
				'url'   => $candidate[0],
				'label' => $candidate[1],
			);
		}
		return $out;
	}

	/**
	 * Read page URLs out of a sitemap or sitemap index.
	 *
	 * @param string $url   Sitemap URL.
	 * @param int    $limit Most pages wanted.
	 * @return string[]
	 */
	private static function read_sitemap( $url, $limit ) {
		$pages   = array();
		$todo    = array( $url );
		$seen    = array();
		$fetched = 0;

		while ( $todo && count( $pages ) < $limit && $fetched < self::MAX_SITEMAPS ) {
			$sitemap = array_shift( $todo );
			if ( isset( $seen[ $sitemap ] ) || ! self::same_site( $sitemap ) ) {
				continue;
			}
			$seen[ $sitemap ] = true;
			++$fetched;

			$response = self::fetch( $sitemap, false, 20, 3 );
			if ( is_wp_error( $response ) ) {
				$retry    = self::try_other_styles( $sitemap, false, 20, 3 );
				$response = null !== $retry ? $retry : $response;
			}
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue;
			}

			$body     = (string) wp_remote_retrieve_body( $response );
			$is_index = false !== stripos( $body, '<sitemapindex' );
			if ( ! $is_index && false === stripos( $body, '<urlset' ) ) {
				continue;
			}

			if ( ! preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>#is', $body, $matches ) ) {
				continue;
			}

			foreach ( $matches[1] as $loc ) {
				$loc = html_entity_decode( trim( $loc ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
				if ( $is_index ) {
					$todo[] = $loc;
				} else {
					$pages[] = $loc;
					if ( count( $pages ) >= $limit ) {
						break;
					}
				}
			}
		}

		return $pages;
	}

	/**
	 * Published content, for sites without a sitemap.
	 *
	 * @param int $limit Most pages wanted.
	 * @return string[]
	 */
	private static function content_urls( $limit ) {
		$urls  = array();
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );

		if ( $types ) {
			$per   = 500;
			$paged = 1;
			do {
				$query = new WP_Query(
					array(
						'post_type'              => $types,
						'post_status'            => 'publish',
						'has_password'           => false,
						'orderby'                => 'modified',
						'order'                  => 'DESC',
						'posts_per_page'         => $per,
						'paged'                  => $paged,
						'no_found_rows'          => true,
						'ignore_sticky_posts'    => true,
						'update_post_meta_cache' => false,
					)
				);
				foreach ( $query->posts as $post ) {
					$link = get_permalink( $post );
					if ( $link ) {
						$urls[] = $link;
					}
					if ( count( $urls ) >= $limit ) {
						return $urls;
					}
				}
				++$paged;
			} while ( count( $query->posts ) === $per );

			foreach ( $types as $type ) {
				$link = get_post_type_archive_link( $type );
				if ( $link ) {
					$urls[] = $link;
				}
			}
		}

		$taxonomies = array_values( array_diff( get_taxonomies( array( 'public' => true ) ), array( 'post_format' ) ) );
		$room       = $limit - count( $urls );
		if ( $taxonomies && $room > 0 ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'hide_empty' => true,
					'number'     => $room,
					'orderby'    => 'count',
					'order'      => 'DESC',
				)
			);
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$link = get_term_link( $term );
					if ( ! is_wp_error( $link ) ) {
						$urls[] = $link;
					}
				}
			}
		}

		return $urls;
	}

	/**
	 * Clean a URL for the queue: this site only, no query string or fragment.
	 *
	 * Query-string URLs are left out because by default the cache does not
	 * store them, and a sitemap never needs them.
	 *
	 * @param string $url URL.
	 * @return string Clean URL, or '' to leave it out.
	 */
	private static function normalise( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		if ( false !== strpos( $url, '?' ) ) {
			return '';
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! self::same_site( $url ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Is this URL on this site's host?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function same_site( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && is_string( $home ) && strtolower( $host ) === strtolower( $home );
	}

	/**
	 * Does a Never Cache rule cover this URL? Mirrors the URI check in
	 * MBRPE_Page_Cache::is_cacheable_request(), so the queue does not spend
	 * requests on pages that will never be stored.
	 *
	 * @param string $url    URL.
	 * @param array  $config Compiled cache config.
	 * @return bool
	 */
	private static function excluded( $url, $config ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '/' . ltrim( rawurldecode( '' === $path ? '/' : $path ), '/' );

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

	// =====================================================================
	// Control
	// =====================================================================

	/** Start a normal fill-gaps pass without replacing another administrator's work. */
	public static function start_if_idle() {
		if ( ! self::is_active() ) { return false; }
		$started = self::update_state( static function ( $state ) {
			return self::has_work( $state ) ? null : self::begin_full( $state, 'preload-now', 0 );
		} );
		if ( $started ) { self::kick(); }
		return (bool) $started;
	}

	/**
	 * AJAX: Preload Now, Stop, and the status poll on the Cache tab.
	 *
	 * @return void
	 */
	public static function ajax_control() {
		check_ajax_referer( 'mbrpe_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'mbr-performance' ) ), 403 );
		}

		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'status';

		if ( 'start' === $op ) {
			if ( ! self::is_active() ) {
				wp_send_json_error( array( 'message' => __( 'Switch on page caching and Preload the Cache, then save, before preloading.', 'mbr-performance' ) ) );
			}
			self::write_state( self::begin_full( self::read_state(), 'preload-now', 0 ) );
			self::kick();
		} elseif ( 'stop' === $op ) {
			self::stop();
		} elseif ( 'test' === $op ) {
			$tests = self::test_styles();
			wp_send_json_success( array_merge( self::status(), array( 'tests' => $tests ) ) );
		}

		wp_send_json_success( self::status() );
	}

	/**
	 * Abandon any pass in progress and anything waiting.
	 *
	 * @return void
	 */
	public static function stop() {
		$state = self::read_state();
		if ( self::has_work( $state ) ) {
			$state['status']   = 'stopped';
			$state['run']      = wp_generate_password( 12, false );
			$state['finished'] = time();
		}
		$state['changed'] = array();
		self::write_state( $state );
		self::write_queue( array() );
		wp_clear_scheduled_hook( self::HEALTH_HOOK );
	}

	/**
	 * Settings were saved: stop if preloading or caching has been switched off.
	 *
	 * Switching either on needs nothing here — saving clears the cache, and
	 * that starts a full pass.
	 *
	 * @return void
	 */
	public static function on_options_updated() {
		if ( ! self::is_active() && self::has_work( self::read_state() ) ) {
			self::stop();
		}
	}

	/**
	 * Plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::$switched_off = true;
		self::$want_full    = null;
		self::$want_urls    = array();
		self::stop();
	}

	// =====================================================================
	// State storage
	// =====================================================================

	/**
	 * Default state.
	 *
	 * @return array
	 */
	private static function blank_state() {
		return array(
			'status'        => 'idle',
			'run'           => '',
			'reason'        => '',
			'requested'     => 0,
			'not_before'    => 0,
			'started'       => 0,
			'finished'      => 0,
			'total'         => 0,
			'offset'        => 0,
			'source'        => '',
			'counts'        => self::blank_counts(),
			'errors'        => array(),
			'message'       => '',
			'changed'       => array(),
			'changed_after' => 0,
			'changed_done'  => 0,
			'changed_last'  => 0,
			'recent'        => array(),
			'tick'          => 0,
		);
	}

	/**
	 * Zeroed outcome counts.
	 *
	 * @return array
	 */
	private static function blank_counts() {
		return array(
			'cached'  => 0,
			'already' => 0,
			'skipped' => 0,
			'failed'  => 0,
		);
	}

	/**
	 * Keep the last ten failures for the Cache tab.
	 *
	 * @param array  $state   State.
	 * @param string $url     URL.
	 * @param string $message What went wrong.
	 * @return array
	 */
	private static function note_error( $state, $url, $message ) {
		$errors   = (array) $state['errors'];
		$errors[] = array( $url, $message );
		$state['errors'] = array_slice( $errors, -10 );
		return $state;
	}

	/**
	 * Current state, straight from the database.
	 *
	 * @return array
	 */
	public static function read_state() {
		$state  = self::get_raw( self::STATE_OPTION );
		$state  = is_array( $state ) ? array_merge( self::blank_state(), $state ) : self::blank_state();
		$state['counts'] = array_merge( self::blank_counts(), is_array( $state['counts'] ) ? $state['counts'] : array() );
		if ( ! is_array( $state['changed'] ) ) {
			$state['changed'] = array();
		}
		return $state;
	}

	/**
	 * Save the state.
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function write_state( $state ) {
		self::put_raw( self::STATE_OPTION, $state );
	}

	/**
	 * Read, change and save the state in one step.
	 *
	 * @param callable $change Receives the fresh state; returns the new state,
	 *                         or null to leave it alone.
	 * @return bool Whether anything was written.
	 */
	private static function update_state( $change ) {
		$next = call_user_func( $change, self::read_state() );
		if ( ! is_array( $next ) ) {
			return false;
		}
		self::write_state( $next );
		return true;
	}

	/**
	 * Record that the worker is alive.
	 *
	 * @return void
	 */
	private static function touch() {
		self::update_state(
			function ( $s ) {
				$s['tick'] = time();
				return $s;
			}
		);
	}

	/**
	 * The full pass's page list.
	 *
	 * @return string[]
	 */
	private static function read_queue() {
		$queue = self::get_raw( self::QUEUE_OPTION );
		return is_array( $queue ) ? array_values( $queue ) : array();
	}

	/**
	 * Save the full pass's page list.
	 *
	 * @param string[] $urls URLs.
	 * @return void
	 */
	private static function write_queue( $urls ) {
		self::put_raw( self::QUEUE_OPTION, array_values( $urls ) );
	}

	/**
	 * Read an option row directly, bypassing every cache.
	 *
	 * @param string $name Option name.
	 * @return mixed|null
	 */
	private static function get_raw( $name ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Write an option row directly, never autoloaded.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return void
	 */
	private static function put_raw( $name, $value ) {
		global $wpdb;
		$autoload = function_exists( 'wp_autoload_values_to_autoload' ) ? 'off' : 'no';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				$name,
				maybe_serialize( $value ),
				$autoload
			)
		);
		wp_cache_delete( $name, 'options' );
	}

	// =====================================================================
	// Locking
	// =====================================================================

	/**
	 * Take the worker lock, so only one batch runs at a time.
	 *
	 * A MySQL named lock: atomic, released automatically if the process dies.
	 * SQLite uses a site option. For other drivers without locks a tick in the
	 * last 30 seconds is taken to hold it.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;
		// SQLite integration can translate GET_LOCK into a literal expression.
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			$key = 'mbrpe_preload_worker_lock';
			$held = (int) get_option( $key );
			if ( $held && $held < time() - 180 ) { delete_option( $key ); }
			if ( ! add_option( $key, time(), '', false ) ) { return false; }
			self::$lock_kind = 'sqlite';
			return true;
		}

		$suppress = $wpdb->suppress_errors( true );
		$got      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );

		if ( null === $got ) {
			$state = self::read_state();
			if ( time() - (int) $state['tick'] < 30 ) {
				return false;
			}
			self::$lock_kind = 'tick';
			self::touch();
			return true;
		}

		if ( '1' !== (string) $got ) {
			return false;
		}
		self::$lock_kind = 'db';
		return true;
	}

	/**
	 * Release the worker lock.
	 *
	 * @return void
	 */
	private static function unlock() {
		global $wpdb;
		if ( 'sqlite' === self::$lock_kind ) {
			delete_option( 'mbrpe_preload_worker_lock' );
		}
		if ( 'db' === self::$lock_kind ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		self::$lock_kind = '';
	}

	/**
	 * Lock name: unique to this site's options table, since named locks are
	 * shared by every database on the server.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;
		return 'mbrpe_preload_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->options ), 0, 16 );
	}
}

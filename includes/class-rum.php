<?php
/**
 * MBR Performance — Real User Monitoring (RUM).
 *
 * Collects real-user Core Web Vitals (LCP, CLS, INP) entirely on-site: a tiny
 * front-end script sends one beacon per page view, when the page is hidden,
 * to a first-party REST route, which writes it to a local table in a single
 * INSERT. An hourly cron rolls the day's raw samples into per-template and
 * per-URL aggregates, in SQL, and purges raw beyond its retention window.
 * Nothing leaves the server; no cookies, no IP storage, no PII.
 *
 * WRITE COST (2.3.1). Rate-limit counters and the raw-row count live in the
 * object cache when there is one, otherwise in this module's own small
 * counters table — never in wp_options, where transients used to put them.
 * Sampling is automatic by default: busy sites measure a fraction of page
 * views, sized from their own traffic, so the raw table stays small.
 *
 * The field data this produces also feeds the Performance Doctor, letting it
 * prioritise against real numbers rather than a synthetic render.
 *
 * @package MBRPE
 * @since   1.21.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MBRPE_RUM {

    /**
     * Single instance.
     *
     * @var MBRPE_RUM
     */
    private static $instance = null;

    /**
     * Schema version — bump to trigger a dbDelta on upgrade.
     */
    const DB_VERSION = 3;

    // Fix the input set across count, percentile and histogram queries on busy sites.
    private $rollup_max_id = 0;

    /**
     * Aggregation cron hook.
     */
    const CRON_HOOK = 'mbrpe_rum_aggregate';

    /**
     * Option storing the unix timestamp of the last completed aggregation.
     * The separate raw ID watermark detects pending samples.
     */
    const LAST_AGG_OPTION = 'mbrpe_rum_last_agg';

    /**
     * Option storing the highest raw id already rolled up, so each run only
     * revisits the days that have received samples since.
     *
     * @since 2.3.1
     */
    const AGG_MAX_ID_OPTION = 'mbrpe_rum_agg_max_id';

    /**
     * Automatic sampling: the current rate (0.01–1) and the traffic estimate
     * it was worked out from.
     *
     * @since 2.3.1
     */
    const AUTO_RATE_OPTION    = 'mbrpe_rum_auto_rate';
    const TRAFFIC_OPTION      = 'mbrpe_rum_traffic_estimate';

    /**
     * Automatic sampling aims for about this many measured page views a day.
     * Enough for a steady p75 per template and device; small enough that the
     * raw table stays a few megabytes on any site.
     *
     * @since 2.3.1
     */
    const AUTO_TARGET = 5000;

    /**
     * Most poor-rated URLs kept per metric and device per day. The panel shows
     * the worst ten over 28 days; fifty a day is ample for that.
     *
     * @since 2.3.1
     */
    const URL_BUCKETS = 50;

    /**
     * Sample count below which a p75 is treated as provisional: still shown,
     * but the Doctor won't raise an actionable recommendation from it.
     */
    const MIN_SAMPLES = 10;

    /**
     * Metrics we accept. Anything else is rejected at ingest.
     *
     * @var string[]
     */
    private static $metrics = array( 'LCP', 'CLS', 'INP' );

    /**
     * Get instance.
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor. Wires the pieces that must always run (the REST route and the
     * cron callback), then the front-end capture only when enabled.
     */
    private function __construct() {
        // The aggregation cron callback must be registered unconditionally so a
        // scheduled event still fires even if the admin toggles collection off
        // (it will simply find no new raw and trim/purge as normal).
        add_action( self::CRON_HOOK, array( __CLASS__, 'run_aggregation' ) );

        // REST route is always registered; ingest() self-gates on the enabled
        // flag and returns 204 when collection is off, so the endpoint never
        // 404s mid-session if the toggle changes.
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );

        // Front-end capture only when enabled and only on the public site.
        if ( ! is_admin() && $this->enabled() ) {
            add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_capture' ), 99 );
        }

        // Schema and schedule upgrades, where a slow ALTER cannot hold up a
        // visitor (see maybe_upgrade_schema()). wp_loaded, because this
        // module is itself created late in init.
        if ( ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            add_action( 'wp_loaded', array( __CLASS__, 'maybe_upgrade_schema' ) );
        }

        // Admin-post handlers for the RUM tab buttons.
        if ( is_admin() ) {
            add_action( 'wp_ajax_mbrpe_rum_fix', array( 'MBRPE_RUM_Fixes', 'ajax' ) );
            add_action( 'admin_post_mbrpe_apply_rum_fix', array( 'MBRPE_RUM_Fixes', 'apply_post' ) );
            add_action( 'admin_post_mbrpe_rum_clear', array( $this, 'handle_clear' ) );
            add_action( 'admin_post_mbrpe_rum_aggregate_now', array( $this, 'handle_aggregate_now' ) );
        }
    }

    /**
     * Handle the "Run aggregation now" admin-post action.
     *
     * @return void
     */
    public function handle_aggregate_now() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'mbr-performance' ) );
        }
        check_admin_referer( 'mbrpe_rum_aggregate_now' );

        $completed = ! self::has_pending_raw() || self::maybe_aggregate( true );

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'    => 'mbr-performance',
                    'tab'     => 'rum',
                    'rum_agg' => $completed ? '1' : 'failed',
                ),
                admin_url( 'admin.php' )
            )
        );
        exit;
    }

    /**
     * Handle the "Clear RUM data" admin-post action.
     *
     * @return void
     */
    public function handle_clear() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'mbr-performance' ) );
        }
        check_admin_referer( 'mbrpe_rum_clear' );

        self::clear_data();

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'      => 'mbr-performance',
                    'tab'       => 'rum',
                    'rum_clear' => '1',
                ),
                admin_url( 'admin.php' )
            )
        );
        exit;
    }

    /* ---------------------------------------------------------------------
     * Options helpers
     * ------------------------------------------------------------------- */

    /**
     * Whether RUM collection is enabled.
     *
     * @return bool
     */
    private function enabled() {
        $opts = mbrpe()->get_options( 'rum' );
        return ! empty( $opts['enabled'] );
    }

    /**
     * Read a RUM option with a default.
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    private function opt( $key, $default = null ) {
        $opts = mbrpe()->get_options( 'rum' );
        return isset( $opts[ $key ] ) ? $opts[ $key ] : $default;
    }

    /* ---------------------------------------------------------------------
     * Table names
     * ------------------------------------------------------------------- */

    /**
     * Raw-samples table name for the current blog.
     *
     * @return string
     */
    public static function raw_table() {
        global $wpdb;
        return $wpdb->prefix . 'mbrpe_rum_raw';
    }

    /**
     * Aggregates table name for the current blog.
     *
     * @return string
     */
    public static function agg_table() {
        global $wpdb;
        return $wpdb->prefix . 'mbrpe_rum_agg';
    }

    /**
     * Counters table name for the current blog: rate-limit windows and the
     * cached raw-row count, on sites without a persistent object cache.
     *
     * @since 2.3.1
     * @return string
     */
    public static function limits_table() {
        global $wpdb;
        return $wpdb->prefix . 'mbrpe_rum_limits';
    }

    /* ---------------------------------------------------------------------
     * Schema
     * ------------------------------------------------------------------- */

    /**
     * Create both RUM tables. Idempotent (dbDelta).
     *
     * @return void
     */
    public static function create_tables() {
        global $wpdb;

        $charset = $wpdb->get_charset_collate();
        $raw     = self::raw_table();
        $agg     = self::agg_table();

        // dbDelta formatting rules: two spaces after PRIMARY KEY, no backticks
        // in the key clauses, KEY not INDEX, uppercase types.
        //
        // 2.3.1: bucket_value and url_value hold each bucket's values in order,
        // with the date alongside, so the roll-up's percentile query reads
        // straight to the 75th-percentile entry from the index — no sort and
        // no table reads. created_at serves the day ranges and the purge.
        $sql_raw = "CREATE TABLE {$raw} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            metric VARCHAR(8) NOT NULL,
            value FLOAT NOT NULL,
            rating TINYINT(1) NOT NULL DEFAULT 0,
            url_hash CHAR(32) NOT NULL,
            url_path VARCHAR(190) NOT NULL,
            template VARCHAR(32) NOT NULL,
            device TINYINT(1) NOT NULL DEFAULT 0,
            browser VARCHAR(16) NOT NULL DEFAULT '',
            target VARCHAR(255) NOT NULL DEFAULT '',
            detail VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY metric_created (metric, created_at),
            KEY template_metric (template, metric),
            KEY created_at (created_at),
            KEY bucket_value (template, metric, device, value, created_at),
            KEY url_value (url_hash, metric, device, rating, value, created_at)
        ) {$charset};";

        $sql_agg = "CREATE TABLE {$agg} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            day DATE NOT NULL,
            scope VARCHAR(8) NOT NULL,
            scope_key VARCHAR(190) NOT NULL,
            metric VARCHAR(8) NOT NULL,
            device TINYINT(1) NOT NULL DEFAULT 0,
            samples INT(10) UNSIGNED NOT NULL DEFAULT 0,
            p75 FLOAT NOT NULL DEFAULT 0,
            histogram MEDIUMTEXT NULL,
            good INT(10) UNSIGNED NOT NULL DEFAULT 0,
            ni INT(10) UNSIGNED NOT NULL DEFAULT 0,
            poor INT(10) UNSIGNED NOT NULL DEFAULT 0,
            worst_target VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_agg (day, scope, scope_key, metric, device),
            KEY template_lookup (scope, scope_key, metric)
        ) {$charset};";

        // 2.3.1: rate-limit windows and the cached raw-row count, for sites
        // without a persistent object cache. Rows expire within minutes and
        // are pruned as they go.
        $limits     = self::limits_table();
        $sql_limits = "CREATE TABLE {$limits} (
            k VARCHAR(40) NOT NULL,
            hits INT(10) UNSIGNED NOT NULL DEFAULT 0,
            expires INT(10) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (k),
            KEY expires (expires)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql_raw );
        dbDelta( $sql_agg );
        dbDelta( $sql_limits );

        // Before 2.3.1 the rate-limit counters were transients, which on a
        // site without an object cache meant rows in wp_options. Clear any
        // left behind.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '\\_transient\\_mbrpe\\_rum\\_rl\\_%'
                OR option_name LIKE '\\_transient\\_timeout\\_mbrpe\\_rum\\_rl\\_%'
                OR option_name LIKE '\\_transient\\_mbrpe\\_rum\\_cl\\_%'
                OR option_name LIKE '\\_transient\\_timeout\\_mbrpe\\_rum\\_cl\\_%'
                OR option_name IN ( '_transient_mbrpe_rum_raw_count', '_transient_timeout_mbrpe_rum_raw_count' )"
        );

        // Never advance the schema version after a failed ALTER. Replay retained
        // complete days once so existing installations benefit immediately.
        if ( $wpdb->get_var( "SHOW COLUMNS FROM {$agg} LIKE 'histogram'" ) ) {
            if ( (int) get_option( 'mbrpe_rum_db_version', 0 ) < self::DB_VERSION ) {
                delete_option( self::AGG_MAX_ID_OPTION );
            }
            update_option( 'mbrpe_rum_db_version', self::DB_VERSION );
        }
    }

    /**
     * Bring the tables and the schedule up to date after an update.
     *
     * Runs in wp-admin, cron and WP-CLI only — adding indexes to a large raw
     * table takes a moment, and a visitor's request is no place for that.
     * Until it has run, everything still works: the counters fall back to
     * allowing the write, and the old indexes still serve every query.
     *
     * @since 2.3.1
     * @return void
     */
    public static function maybe_upgrade_schema() {
        if ( (int) get_option( 'mbrpe_rum_db_version', 0 ) < self::DB_VERSION ) {
            self::create_tables();
        }
        self::schedule_cron();
    }

    /**
     * Drop both tables. Called on uninstall (not deactivation).
     *
     * @return void
     */
    public static function drop_tables() {
        global $wpdb;
        $raw = self::raw_table();
        $agg = self::agg_table();
        // Table identifiers cannot be parameterised; both are built from the
        // trusted $wpdb->prefix, so this is safe.
        $lim = self::limits_table();
        $wpdb->query( "DROP TABLE IF EXISTS {$raw}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query( "DROP TABLE IF EXISTS {$agg}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query( "DROP TABLE IF EXISTS {$lim}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        delete_option( 'mbrpe_rum_db_version' );
        delete_option( 'mbrpe_vitals_checks' );
        delete_option( MBRPE_RUM_Progress::OPTION );
        delete_option( MBRPE_Impact_Tracker::OPTION );
        MBRPE_Guardian::clear_rum();
        MBRPE_Command_Centre::clear_rum();
        delete_option( self::AGG_MAX_ID_OPTION );
    }

    /**
     * Ensure the aggregation cron is scheduled. Idempotent.
     *
     * @return void
     */
    public static function schedule_cron() {
        // Hourly since 2.3.1: each run only revisits days with new samples,
        // and automatic sampling adapts within the hour. An install still on
        // the old daily schedule is moved across.
        if ( wp_next_scheduled( self::CRON_HOOK ) && 'hourly' !== wp_get_schedule( self::CRON_HOOK ) ) {
            wp_clear_scheduled_hook( self::CRON_HOOK );
        }
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
        }
    }

    /**
     * Clear the aggregation cron.
     *
     * @return void
     */
    public static function unschedule_cron() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    /* ---------------------------------------------------------------------
     * REST — write path
     * ------------------------------------------------------------------- */

    /**
     * Register the beacon endpoint. POST-only so full-page caches never cache it.
     *
     * @return void
     */
    public function register_routes() {
        register_rest_route(
            'mbrpe/v1',
            '/rum',
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'ingest' ),
                'permission_callback' => '__return_true',
            )
        );
    }

    /**
     * Ingest a beacon. Deliberately dumb and fast: validate hard, one prepared
     * INSERT, return 204. Never reads options beyond the enabled gate, never
     * renders output.
     *
     * Since 2.3.1 the capture script sends one beacon per page view, when the
     * page is hidden, carrying every metric it has:
     *
     *   { template, path, device, browser, metrics: [ { metric, value, rating, target, detail }, … ] }
     *
     * Earlier versions sent one beacon per metric, with those fields at the top
     * level. Both are accepted, so pages cached before an update keep
     * reporting.
     *
     * @param WP_REST_Request $req
     * @return WP_REST_Response
     */
    public function ingest( $req ) {
        // Self-gate: if collection is off, accept-and-ignore rather than error.
        if ( ! $this->enabled() ) {
            return new WP_REST_Response( null, 204 );
        }

        $params = $req->get_json_params();
        if ( ! is_array( $params ) ) {
            return new WP_REST_Response( null, 204 );
        }

        $items = ( isset( $params['metrics'] ) && is_array( $params['metrics'] ) )
            ? array_slice( $params['metrics'], 0, count( self::$metrics ) )
            : array( $params );

        // Shared fields, once per beacon.
        // Template: validate against a known set; unknown → 'other'.
        $template = isset( $params['template'] ) ? sanitize_key( (string) $params['template'] ) : 'other';
        $template = $this->normalise_template( $template );

        // URL path: strip query/fragment, cap to 190, hash it.
        $path = $this->normalise_path( isset( $params['path'] ) ? (string) $params['path'] : $this->referer_path( $req ) );

        // Device + browser: prefer client hint, else derive from UA, then discard UA.
        $device  = $this->resolve_device( isset( $params['device'] ) ? (string) $params['device'] : '' );
        $browser = $this->resolve_browser( isset( $params['browser'] ) ? (string) $params['browser'] : '' );

        $now  = current_time( 'mysql' );
        $hash = md5( $path );
        $rows = array();
        $seen = array();

        global $wpdb;

        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }

            // Metric must be in the allowlist, enabled in settings, and once per beacon.
            $metric = isset( $item['metric'] ) ? strtoupper( sanitize_text_field( (string) $item['metric'] ) ) : '';
            if ( ! in_array( $metric, self::$metrics, true ) || ! $this->metric_enabled( $metric ) || isset( $seen[ $metric ] ) ) {
                continue;
            }

            // Value: float, bounded. Reject negatives and absurd values.
            $value = isset( $item['value'] ) && is_numeric( $item['value'] ) ? (float) $item['value'] : -1.0;
            if ( ! is_finite( $value ) || $value < 0 || $value > 3600000 ) { // hard ceiling: 1 hour in ms.
                continue;
            }
            $seen[ $metric ] = true;

            // Keep the chart and the reported percentile on the same thresholds,
            // even if an older capture script omitted the rating.
            $threshold = self::thresholds()[ $metric ];
            $rating = $value > $threshold['poor'] ? 2 : ( $value > $threshold['good'] ? 1 : 0 );

            // Attribution — truncate to column widths.
            $target = isset( $item['target'] ) ? substr( sanitize_text_field( (string) $item['target'] ), 0, 255 ) : '';
            $detail = isset( $item['detail'] ) ? substr( sanitize_text_field( (string) $item['detail'] ), 0, 255 ) : '';

            $rows[] = $wpdb->prepare(
                '(%s, %f, %d, %s, %s, %s, %d, %s, %s, %s, %s)',
                $metric,
                $value,
                $rating,
                $hash,
                $path,
                $template,
                $device,
                $browser,
                $target,
                $detail,
                $now
            );
        }

        if ( empty( $rows ) ) {
            return new WP_REST_Response( null, 204 );
        }

        // Per-page and per-client limits to blunt beacon spam, and a hard
        // ceiling on the table. Checked after validation, so junk never
        // counts against a real visitor's allowance.
        if ( $this->rate_limited( $path ) || $this->client_rate_limited() || $this->raw_table_full() ) {
            return new WP_REST_Response( null, 204 );
        }

        $raw = self::raw_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Each row tuple is prepared above; the table name comes from raw_table().
        $wpdb->query( "INSERT INTO {$raw} (metric, value, rating, url_hash, url_path, template, device, browser, target, detail, created_at) VALUES " . implode( ', ', $rows ) );

        return new WP_REST_Response( null, 204 );
    }

    /**
     * Whether a metric is enabled in settings (all on by default).
     *
     * @param string $metric
     * @return bool
     */
    private function metric_enabled( $metric ) {
        $enabled = $this->opt( 'metrics', self::$metrics );
        if ( ! is_array( $enabled ) || empty( $enabled ) ) {
            return true;
        }
        return in_array( $metric, $enabled, true );
    }

    /**
     * Short per-page rate limit: at most 60 beacons per page per 10 seconds.
     *
     * @since 2.3.1 Counted per page rather than per page and metric, now that
     *              a page view sends one beacon.
     * @param string $path
     * @return bool True if the request should be dropped.
     */
    private function rate_limited( $path ) {
        return self::hit( 'p|' . $path, 10 ) > 60;
    }

    /**
     * Per-client rate limit.
     *
     * The per-page limiter above is keyed on a value the caller chooses, so
     * rotating the path defeats it entirely and leaves an unauthenticated
     * endpoint writing a row per request. This limits by client instead.
     *
     * The address is hashed with the site's own salt and used only as a
     * counter key that expires within two minutes: nothing identifying is
     * kept, so the module's "no personal data at rest" property is unchanged.
     *
     * @since 2.0.1
     * @return bool True if the request should be dropped.
     */
    private function client_rate_limited() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : '';
        if ( '' === $ip ) {
            return false;
        }

        /**
         * Filter the per-client beacon ceiling, in writes per minute.
         *
         * A real page view sends one beacon, so this is generous for a browser
         * and restrictive for a script.
         *
         * @since 2.0.1
         * @param int $limit Writes allowed per client per minute.
         */
        $limit = (int) apply_filters( 'mbrpe_rum_client_limit', 60 );
        if ( $limit <= 0 ) {
            return false;
        }

        return self::hit( 'c|' . md5( $ip . '|' . wp_salt( 'nonce' ) ), MINUTE_IN_SECONDS ) > $limit;
    }

    /**
     * Count one hit against a fixed time window and return the new total.
     *
     * In the object cache when the site has one — an atomic increment, no
     * database at all. Otherwise one statement against this module's own
     * counters table: the upsert bumps the count and hands it back through
     * LAST_INSERT_ID(), so there is no separate read. Expired windows are
     * pruned as it goes. Before 2.3.1 this was two transients per beacon,
     * which on most sites meant writes — and rows — in wp_options.
     *
     * Fails open: if the counter cannot be read, the hit is allowed. The
     * row ceiling in raw_table_full() is the backstop.
     *
     * @since 2.3.1
     * @param string $name   What is being counted.
     * @param int    $window Window length in seconds.
     * @return int Hits in the current window, this one included.
     */
    private static function hit( $name, $window ) {
        $slot = (int) floor( time() / $window );
        $key  = substr( md5( $name ), 0, 24 ) . ':' . $slot;

        if ( wp_using_ext_object_cache() ) {
            wp_cache_add( $key, 0, 'mbrpe_rum', 2 * $window );
            $count = wp_cache_incr( $key, 1, 'mbrpe_rum' );
            if ( false !== $count ) {
                return (int) $count;
            }
        }

        global $wpdb;
        $table    = self::limits_table();
        $suppress = $wpdb->suppress_errors( true );

        // A fresh row reports 0 through insert_id (the table has no
        // AUTO_INCREMENT), which is read as the first hit.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ok    = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (k, hits, expires) VALUES (%s, 1, %d) ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)", $key, ( $slot + 2 ) * $window ) );
        $count = false === $ok ? 1 : max( 1, (int) $wpdb->insert_id );

        if ( 0 === wp_rand( 0, 49 ) ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires < %d AND k <> 'rawcount'", time() ) );
        }

        $wpdb->suppress_errors( $suppress );
        return $count;
    }

    /**
     * Refuse further writes once the raw table has reached its ceiling.
     *
     * A backstop rather than a rate limit: whatever gets past the limiters, the
     * table cannot grow without bound between aggregation runs. The count is
     * cached for a minute so the common path costs one small read, not a
     * COUNT(*).
     *
     * @since 2.0.1
     * @return bool True if the request should be dropped.
     */
    private function raw_table_full() {
        /**
         * Filter the maximum number of un-aggregated raw rows retained.
         *
         * @since 2.0.1
         * @param int $max Row ceiling.
         */
        $max = (int) apply_filters( 'mbrpe_rum_raw_max_rows', 200000 );
        if ( $max <= 0 ) {
            return false;
        }

        return self::raw_count() >= $max;
    }

    /**
     * Raw rows stored, counted at most once a minute.
     *
     * @since 2.3.1 Cached in the object cache or the counters table, rather
     *              than a transient.
     * @param bool $fresh Recount now.
     * @return int
     */
    public static function raw_count( $fresh = false ) {
        global $wpdb;
        $raw = self::raw_table();

        if ( wp_using_ext_object_cache() ) {
            $cached = $fresh ? false : wp_cache_get( 'rawcount', 'mbrpe_rum' );
            if ( false === $cached ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $cached = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$raw}" );
                wp_cache_set( 'rawcount', $cached, 'mbrpe_rum', MINUTE_IN_SECONDS );
            }
            return (int) $cached;
        }

        $table    = self::limits_table();
        $suppress = $wpdb->suppress_errors( true );
        $cached   = null;
        if ( ! $fresh ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $cached = $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$table} WHERE k = 'rawcount' AND expires >= %d", time() ) );
        }
        if ( null === $cached ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $cached = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$raw}" );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query( $wpdb->prepare( "REPLACE INTO {$table} (k, hits, expires) VALUES ('rawcount', %d, %d)", $cached, time() + MINUTE_IN_SECONDS ) );
        }
        $wpdb->suppress_errors( $suppress );

        return (int) $cached;
    }

    /* ---------------------------------------------------------------------
     * Normalisation helpers
     * ------------------------------------------------------------------- */

    /**
     * Normalise a URL/path to a stored path: strip scheme/host/query/fragment,
     * collapse to a leading-slash path, truncate to 190.
     *
     * @param string $url
     * @return string
     */
    private function normalise_path( $url ) {
        $url  = (string) $url;
        $path = (string) wp_parse_url( $url, PHP_URL_PATH );
        if ( '' === $path ) {
            $path = '/';
        }
        // Never store query params or fragments — they can carry tokens/PII.
        $path = '/' . ltrim( $path, '/' );
        if ( strlen( $path ) > 190 ) {
            $path = substr( $path, 0, 190 );
        }
        return $path;
    }

    /**
     * Fallback path from the request referer when the client didn't send one.
     *
     * @param WP_REST_Request $req
     * @return string
     */
    private function referer_path( $req ) {
        $ref = $req->get_header( 'referer' );
        return $ref ? $this->normalise_path( $ref ) : '/';
    }

    /**
     * Constrain a template key to the known set.
     *
     * @param string $template
     * @return string
     */
    private function normalise_template( $template ) {
        $known = array( 'home', 'blog', 'single', 'page', 'archive', 'search', 'product', 'shop', 'cart', 'checkout', 'other' );
        return in_array( $template, $known, true ) ? $template : 'other';
    }

    /**
     * Resolve device class (0 desktop, 1 tablet, 2 mobile) from a client hint or
     * the UA, then the UA is discarded by the caller.
     *
     * @param string $hint
     * @return int
     */
    private function resolve_device( $hint ) {
        $hint = strtolower( $hint );
        if ( 'mobile' === $hint ) {
            return 2;
        }
        if ( 'tablet' === $hint ) {
            return 1;
        }
        if ( 'desktop' === $hint ) {
            return 0;
        }
        // Derive from UA as a fallback.
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( '' === $ua ) {
            return 0;
        }
        if ( false !== strpos( $ua, 'tablet' ) || false !== strpos( $ua, 'ipad' ) ) {
            return 1;
        }
        if ( false !== strpos( $ua, 'mobi' ) || false !== strpos( $ua, 'android' ) ) {
            return 2;
        }
        return 0;
    }

    /**
     * Reduce to a coarse browser family. UA discarded afterwards.
     *
     * @param string $hint
     * @return string
     */
    private function resolve_browser( $hint ) {
        $hint  = strtolower( $hint );
        $known = array( 'chrome', 'safari', 'firefox', 'edge', 'other' );
        if ( in_array( $hint, $known, true ) ) {
            return $hint;
        }
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( false !== strpos( $ua, 'edg/' ) || false !== strpos( $ua, 'edge' ) ) {
            return 'edge';
        }
        if ( false !== strpos( $ua, 'firefox' ) ) {
            return 'firefox';
        }
        if ( false !== strpos( $ua, 'chrome' ) || false !== strpos( $ua, 'crios' ) ) {
            return 'chrome';
        }
        if ( false !== strpos( $ua, 'safari' ) ) {
            return 'safari';
        }
        return 'other';
    }

    /* ---------------------------------------------------------------------
     * Front-end capture
     * ------------------------------------------------------------------- */

    /**
     * Enqueue the vendored web-vitals build plus the capture wrapper.
     *
     * Kept out of combine/defer/delay so it is never mangled or deferred past
     * the visibilitychange/pagehide events LCP/CLS/INP finalise on.
     *
     * @return void
     */
    public function enqueue_capture() {
        // Skip page-builder editor/preview contexts.
        if ( $this->is_builder_preview() ) {
            return;
        }

        // Optionally keep logged-in sessions out of the field data.
        if ( $this->opt( 'exclude_logged_in', true ) && is_user_logged_in() ) {
            return;
        }

        $vendor_url = MBRPE_PLUGIN_URL . 'includes/vendor/web-vitals/web-vitals.attribution.iife.js';

        wp_register_script(
            'mbrpe-web-vitals',
            $vendor_url,
            array(),
            '4.2.4',
            true
        );

        wp_register_script(
            'mbrpe-rum',
            MBRPE_PLUGIN_URL . 'assets/js/rum.js',
            array( 'mbrpe-web-vitals' ),
            MBRPE_VERSION,
            true
        );

        $rate = self::sample_rate();

        wp_localize_script(
            'mbrpe-rum',
            'mbrpeRum',
            array(
                'endpoint'   => esc_url_raw( rest_url( 'mbrpe/v1/rum' ) ),
                'sampleRate' => $rate,
                'template'   => $this->current_template(),
                'path'       => $this->normalise_path( $this->current_path() ),
            )
        );

        wp_enqueue_script( 'mbrpe-web-vitals' );
        wp_enqueue_script( 'mbrpe-rum' );

        // Belt-and-braces: make sure our capture scripts are never combined,
        // deferred or delayed by this plugin's own passes.
        add_filter( 'mbrpe_footer_protected_handles', array( $this, 'protect_handles' ) );
    }

    /**
     * Keep the RUM handles out of move-to-footer / defer manipulation.
     *
     * @param array $handles
     * @return array
     */
    public function protect_handles( $handles ) {
        $handles[] = 'mbrpe-web-vitals';
        $handles[] = 'mbrpe-rum';
        return $handles;
    }

    /**
     * Detect page-builder editor/preview so we never measure the editor chrome.
     *
     * @return bool
     */
    private function is_builder_preview() {
        if ( isset( $_GET['mbrpe_smart'] ) || isset( $_GET['mbrpe_asset_scan'] ) || isset( $_GET['mbrpe_asset_preview'] ) ) {
            return true;
        }
        // WordPress core post preview.
        if ( function_exists( 'is_preview' ) && is_preview() ) {
            return true;
        }
        // Page-builder editor/preview query flags (read-only presence checks;
        // the values are never used, so no sanitisation is required).
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        foreach ( array( 'elementor-preview', 'preview', 'vcv-editable', 'fl_builder', 'ct_builder', 'bricks-is-builder' ) as $flag ) {
            if ( isset( $_GET[ $flag ] ) ) {
                return true;
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return false;
    }

    /**
     * Compute a template label for the current request.
     *
     * @return string
     */
    private function current_template() {
        if ( function_exists( 'is_front_page' ) && is_front_page() ) {
            return 'home';
        }
        if ( function_exists( 'is_home' ) && is_home() ) {
            return 'blog';
        }
        // WooCommerce templates, when active.
        if ( function_exists( 'is_product' ) && is_product() ) {
            return 'product';
        }
        if ( function_exists( 'is_shop' ) && is_shop() ) {
            return 'shop';
        }
        if ( function_exists( 'is_cart' ) && is_cart() ) {
            return 'cart';
        }
        if ( function_exists( 'is_checkout' ) && is_checkout() ) {
            return 'checkout';
        }
        if ( is_search() ) {
            return 'search';
        }
        if ( is_singular( 'page' ) ) {
            return 'page';
        }
        if ( is_single() ) {
            return 'single';
        }
        if ( is_archive() ) {
            return 'archive';
        }
        return 'other';
    }

    /**
     * Current request path (server-side), for hashing and storage.
     *
     * @return string
     */
    private function current_path() {
        if ( empty( $_SERVER['REQUEST_URI'] ) ) {
            return '/';
        }
        return (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
    }

    /* ---------------------------------------------------------------------
     * Aggregation cron
     * ------------------------------------------------------------------- */

    /* ---------------------------------------------------------------------
     * Sampling
     * ------------------------------------------------------------------- */

    /**
     * 'auto' or 'fixed'.
     *
     * Settings saved before 2.3.1 have no mode. A sample rate left at the old
     * default of 100% is read as automatic; any other rate was chosen on
     * purpose and stays fixed.
     *
     * @since 2.3.1
     * @return string
     */
    public static function sample_mode() {
        $opts = mbrpe()->get_options( 'rum' );
        if ( isset( $opts['sample_mode'] ) && in_array( $opts['sample_mode'], array( 'auto', 'fixed' ), true ) ) {
            return $opts['sample_mode'];
        }
        $rate = isset( $opts['sample_rate'] ) ? (int) $opts['sample_rate'] : 100;
        return 100 === $rate ? 'auto' : 'fixed';
    }

    /**
     * Share of page views that report, 0.01–1.
     *
     * @since 2.3.1
     * @return float
     */
    public static function sample_rate() {
        if ( 'auto' === self::sample_mode() ) {
            $rate = (float) get_option( self::AUTO_RATE_OPTION, 1 );
        } else {
            $opts = mbrpe()->get_options( 'rum' );
            $rate = ( isset( $opts['sample_rate'] ) ? (int) $opts['sample_rate'] : 100 ) / 100;
        }
        return max( 0.01, min( 1.0, $rate ) );
    }

    /**
     * Automatic sampling: size the rate from the site's own traffic.
     *
     * Aims for about AUTO_TARGET measured page views a day — every page view
     * on a quieter site, a fraction on a busy one. Page views are estimated
     * from the last 24 hours of samples (the most-reported metric, one per
     * page view) divided by the rate they were taken at, scaled up when there
     * is less than a day of data so a new or newly busy site adapts within the
     * hour. With too few samples to judge, the rate doubles back towards 100%.
     *
     * Pages already in the page cache keep the rate they were built with until
     * they are rebuilt, which is why the change is gradual rather than exact.
     *
     * @since 2.3.1
     * @return void
     */
    public static function update_auto_rate() {
        global $wpdb;
        $raw     = self::raw_table();
        $current = max( 0.01, min( 1.0, (float) get_option( self::AUTO_RATE_OPTION, 1 ) ) );
        $since   = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - DAY_IN_SECONDS );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS n, MIN(created_at) AS first FROM {$raw} WHERE created_at >= %s GROUP BY metric ORDER BY n DESC LIMIT 1",
                $since
            )
        );

        /**
         * Filter how many measured page views a day automatic sampling aims for.
         *
         * @since 2.3.1
         * @param int $target Default 5,000.
         */
        $target = max( 100, (int) apply_filters( 'mbrpe_rum_auto_target', self::AUTO_TARGET ) );

        $samples = $row ? (int) $row->n : 0;
        if ( $samples < 20 ) {
            $rate  = min( 1.0, $current * 2 );
            $views = 0;
        } else {
            $hours = ( strtotime( current_time( 'mysql' ) . ' UTC' ) - strtotime( $row->first . ' UTC' ) ) / HOUR_IN_SECONDS;
            $hours = max( 1, min( 24, $hours ) );
            $views = (int) round( $samples / $current * 24 / $hours );
            $rate  = $target / max( 1, $views );
        }

        // Whole percentages, 1% to 100%.
        $rate = max( 1, min( 100, (int) round( $rate * 100 ) ) ) / 100;

        update_option( self::AUTO_RATE_OPTION, $rate, true );
        update_option( self::TRAFFIC_OPTION, $views, false );
    }

    /**
     * Plain-English sampling status for the RUM tab.
     *
     * @since 2.3.1
     * @return string
     */
    public static function sampling_text() {
        $pct = (int) round( self::sample_rate() * 100 );
        if ( 'auto' !== self::sample_mode() ) {
            /* translators: %d: percentage */
            return sprintf( __( 'Measuring %d%% of page views.', 'mbr-performance' ), $pct );
        }
        $views = (int) get_option( self::TRAFFIC_OPTION, 0 );
        if ( $views <= 0 ) {
            /* translators: %d: percentage */
            return sprintf( __( 'Currently measuring %d%% of page views. The rate is set from your traffic once there are enough samples to judge it.', 'mbr-performance' ), $pct );
        }
        return sprintf(
            /* translators: 1: percentage, 2: number of page views */
            __( 'Currently measuring %1$d%% of page views, from an estimated %2$s page views a day.', 'mbr-performance' ),
            $pct,
            number_format_i18n( $views )
        );
    }

    /**
     * Cron callback: aggregate yesterday-and-today's raw into daily buckets,
     * purge raw beyond the retention window, then trim old aggregates.
     *
     * @return bool
     */
    public static function run_aggregation() {
        $self = self::instance();
        if ( (int) get_option( 'mbrpe_rum_db_version', 0 ) < self::DB_VERSION || ! $self->aggregate() ) {
            return false;
        }
        MBRPE_Impact_Tracker::refresh();
        $self->purge_raw();
        $self->trim_aggregates();
        MBRPE_RUM_Progress::prune();
        self::update_auto_rate();

        update_option( self::LAST_AGG_OPTION, time(), false );
        return true;
    }

    /**
     * Timestamp of the newest raw sample, or 0 when the table is empty.
     *
     * @return int
     */
    public static function newest_raw_time() {
        global $wpdb;
        $raw = self::raw_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $newest = $wpdb->get_var( "SELECT MAX(created_at) FROM {$raw}" );
        return $newest ? (int) strtotime( $newest ) : 0;
    }

    /**
     * Whether raw samples have arrived since the last completed aggregation.
     *
     * @return bool
     */
    public static function has_pending_raw() {
        global $wpdb;
        $raw = self::raw_table();
        return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$raw}" ) > (int) get_option( self::AGG_MAX_ID_OPTION, 0 );
    }

    /**
     * Aggregate on demand when there is new raw data, so field data is visible
     * immediately rather than after the next hourly cron.
     *
     * Without this there is a dead zone of up to an hour (a day before 2.3.1) after enabling RUM
     * where raw samples accumulate but the scorecard and the Doctor — both of
     * which read aggregates — stay empty, which reads as "broken".
     *
     * Throttled so repeated admin page loads cannot hammer the database.
     *
     * @param bool $force Bypass the throttle (used by the manual button).
     * @return bool True when an aggregation actually ran.
     */
    public static function maybe_aggregate( $force = false ) {
        if ( ! self::has_pending_raw() ) {
            return false;
        }

        if ( ! $force ) {
            // At most one automatic run per minute.
            if ( get_transient( 'mbrpe_rum_agg_lock' ) ) {
                return false;
            }
            set_transient( 'mbrpe_rum_agg_lock', 1, MINUTE_IN_SECONDS );
        }

        return self::run_aggregation();
    }

    /**
     * Roll raw samples into per-template and per-URL daily aggregates.
     *
     * Each day is aggregated fully from that day's raw (raw is retained long
     * enough that a day is always complete before its raw is purged), so each
     * daily p75 is exact. Reports pool compact histograms across days.
     *
     * Since 2.3.1 the work is done in SQL and only for days that have received
     * samples since the last run — normally just today. Before, every day still
     * in the raw table was re-read into PHP on every run, all of its rows at
     * once, which on a busy site meant tens of megabytes per run and a date
     * filter the indexes could not help with.
     *
     * @return bool
     */
    private function aggregate() {
        global $wpdb;
        $raw = self::raw_table();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $max = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$raw}" );
        if ( $wpdb->last_error ) {
            return false;
        }
        $this->rollup_max_id = $max;
        if ( ! $max ) {
            update_option( self::AGG_MAX_ID_OPTION, 0, false );
            return true;
        }

        $since = (int) get_option( self::AGG_MAX_ID_OPTION, 0 );
        if ( $since > $max ) {
            $since = 0; // The table was emptied or recreated since the last run.
        }
        if ( $since === $max ) {
            return true;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $days = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT DATE(created_at) FROM {$raw} WHERE id > %d AND id <= %d ORDER BY 1", $since, $max ) );
        if ( ! $days ) {
            return false;
        }
        foreach ( $days as $day ) {
            if ( ! $this->aggregate_day( (string) $day ) ) {
                return false;
            }
        }

        update_option( self::AGG_MAX_ID_OPTION, $max, false );
        return true;
    }

    /**
     * Aggregate one day: per-template buckets, then the worst URLs.
     *
     * @since 2.3.1
     * @param string $day Y-m-d, site time.
     * @return bool
     */
    private function aggregate_day( $day ) {
        global $wpdb;
        $raw  = self::raw_table();
        $from = $day . ' 00:00:00';
        $to   = gmdate( 'Y-m-d', strtotime( $day . ' 00:00:00 UTC' ) + DAY_IN_SECONDS ) . ' 00:00:00';

        // Per-template buckets: counts and the rating split straight from SQL.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $buckets = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT template, metric, device, COUNT(*) AS n,
                        SUM(rating = 0) AS good, SUM(rating = 1) AS ni, SUM(rating = 2) AS poor
                 FROM {$raw}
                 WHERE created_at >= %s AND created_at < %s AND id <= {$this->rollup_max_id}
                 GROUP BY template, metric, device",
                $from,
                $to
            ),
            ARRAY_A
        );

        if ( ! $buckets ) {
            return false;
        }
        // Raw retention can expire part of the oldest day. Never replace a
        // complete historical report with only the surviving hours on upgrade.
        $agg = self::agg_table();
        $stored = $wpdb->get_var( $wpdb->prepare(
            "SELECT SUM(samples) FROM {$agg} WHERE scope = 'template' AND day = %s", $day
        ) );
        if ( $wpdb->last_error ) {
            return false;
        }
        if ( (int) $stored > array_sum( array_column( $buckets, 'n' ) ) ) {
            return true;
        }
        foreach ( $buckets as $b ) {
            $where = array( 'template = %s AND metric = %s AND device = %d', array( $b['template'], $b['metric'], (int) $b['device'] ) );
            if ( ! $this->write_bucket(
                $day,
                'template',
                $b['template'],
                $b['metric'],
                (int) $b['device'],
                (int) $b['n'],
                $this->bucket_p75( $where, $from, $to, (int) $b['n'] ),
                (int) $b['good'],
                (int) $b['ni'],
                (int) $b['poor'],
                $this->bucket_worst_target( $where, $from, $to ),
                $this->bucket_histogram( $where, $from, $to, $b['metric'] )
            ) ) {
                return false;
            }
        }

        return $this->aggregate_urls( $day, $from, $to );
    }

    /**
     * The day's worst URLs: for each metric and device, the URLs with the most
     * poor-rated samples, built from those poor samples.
     *
     * Rewritten in full each run — the set changes as the day goes on, and a
     * URL that has dropped out must not linger with a stale count.
     *
     * @since 2.3.1 Capped at URL_BUCKETS per metric and device, in SQL.
     * @param string $day  Y-m-d.
     * @param string $from Range start, inclusive.
     * @param string $to   Range end, exclusive.
     * @return bool
     */
    private function aggregate_urls( $day, $from, $to ) {
        global $wpdb;
        $raw = self::raw_table();
        $agg = self::agg_table();

        /**
         * Filter how many poor-rated URLs are kept per metric and device per day.
         *
         * @since 2.3.1
         * @param int $limit Default 50.
         */
        $limit = max( 1, (int) apply_filters( 'mbrpe_rum_url_buckets', self::URL_BUCKETS ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$agg} WHERE day = %s AND scope = 'url'", $day ) ) ) {
            return false;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $groups = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DISTINCT metric, device FROM {$raw} WHERE created_at >= %s AND created_at < %s AND id <= {$this->rollup_max_id} AND rating = 2",
                $from,
                $to
            ),
            ARRAY_A
        );

        if ( $wpdb->last_error ) {
            return false;
        }
        foreach ( (array) $groups as $g ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $urls = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT url_hash, MIN(url_path) AS url_path, COUNT(*) AS n
                     FROM {$raw}
                     WHERE created_at >= %s AND created_at < %s AND id <= {$this->rollup_max_id} AND rating = 2 AND metric = %s AND device = %d
                     GROUP BY url_hash
                     ORDER BY n DESC, MIN(id) ASC
                     LIMIT %d",
                    $from,
                    $to,
                    $g['metric'],
                    (int) $g['device'],
                    $limit
                ),
                ARRAY_A
            );

            if ( $wpdb->last_error ) {
                return false;
            }
            foreach ( (array) $urls as $u ) {
                $where = array( 'url_hash = %s AND metric = %s AND device = %d AND rating = 2', array( $u['url_hash'], $g['metric'], (int) $g['device'] ) );
                $n     = (int) $u['n'];
                if ( ! $this->write_bucket(
                    $day,
                    'url',
                    substr( (string) $u['url_path'], 0, 190 ),
                    $g['metric'],
                    (int) $g['device'],
                    $n,
                    $this->bucket_p75( $where, $from, $to, $n ),
                    0,
                    0,
                    $n,
                    $this->bucket_worst_target( $where, $from, $to ),
                    $this->bucket_histogram( $where, $from, $to, $g['metric'] )
                ) ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Sparse distribution. Linear bins up to the poor threshold (10ms LCP,
     * 1ms INP, .001 CLS), then 1% bins for the long tail. Retain the largest
     * observed value in each bin so singleton values stay exact. SQL returns
     * bounded groups even if the whole raw table belongs to one template.
     */
    private function bucket_histogram( $where, $from, $to, $metric ) {
        global $wpdb;
        $raw   = self::raw_table();
        $limit = self::thresholds()[ $metric ]['poor'];
        $step  = array( 'LCP' => 10, 'INP' => 1, 'CLS' => 0.001 )[ $metric ];
        $args  = array_merge( array( $limit, $step, $limit ), $where[1], array( $from, $to ) );
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT CASE WHEN ROUND(value, 6) <= %f THEN CEIL(ROUND(value, 6) / %f)
                             ELSE 500 + CEIL(LN(ROUND(value, 6) / %f) / LN(1.01)) END AS bin_id,
                        COUNT(*) AS n, MAX(ROUND(value, 6)) AS peak
                 FROM {$raw} WHERE {$where[0]} AND created_at >= %s AND created_at < %s AND id <= {$this->rollup_max_id}
                 GROUP BY bin_id",
                $args
            ),
            ARRAY_A
        );
        $histogram = array();
        foreach ( (array) $rows as $row ) {
            $histogram[ (int) $row['bin_id'] ] = array( (int) $row['n'], (float) $row['peak'] );
        }
        return $histogram;
    }

    /**
     * Nearest-rank 75th percentile of a bucket, found by the database: sort
     * the bucket's values and take the one at rank ceil(0.75 n). Only that
     * value comes back to PHP.
     *
     * @since 2.3.1
     * @param array  $where [ SQL fragment with placeholders, its values ].
     * @param string $from  Range start.
     * @param string $to    Range end.
     * @param int    $n     Samples in the bucket.
     * @return float
     */
    private function bucket_p75( $where, $from, $to, $n ) {
        if ( $n < 1 ) {
            return 0.0;
        }
        global $wpdb;
        $raw  = self::raw_table();
        $rank = max( 1, min( $n, (int) ceil( 0.75 * $n ) ) );
        $args = array_merge( $where[1], array( $from, $to, $rank - 1 ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where[0] is one of this class's fixed fragments.
        return (float) $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$raw} WHERE {$where[0]} AND created_at >= %s AND created_at < %s AND id <= {$this->rollup_max_id} ORDER BY value ASC LIMIT 1 OFFSET %d", $args ) );
    }

    /**
     * The attribution target seen most often on poor-rated samples in a
     * bucket; ties go to the one seen first.
     *
     * @since 2.3.1
     * @param array  $where [ SQL fragment with placeholders, its values ].
     * @param string $from  Range start.
     * @param string $to    Range end.
     * @return string
     */
    private function bucket_worst_target( $where, $from, $to ) {
        global $wpdb;
        $raw  = self::raw_table();
        $args = array_merge( $where[1], array( $from, $to ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $where[0] is one of this class's fixed fragments.
        $target = $wpdb->get_var( $wpdb->prepare( "SELECT target FROM {$raw} WHERE {$where[0]} AND created_at >= %s AND created_at < %s AND id <= {$this->rollup_max_id} AND rating = 2 AND target <> '' GROUP BY target ORDER BY COUNT(*) DESC, MIN(id) ASC LIMIT 1", $args ) );

        return null === $target ? '' : (string) $target;
    }

    /**
     * Upsert one aggregate row.
     *
     * @since 2.3.1 Replaces write_buckets(), which took PHP arrays of values.
     * @return bool
     */
    private function write_bucket( $day, $scope, $scope_key, $metric, $device, $samples, $p75, $good, $ni, $poor, $worst_target, $histogram ) {
        if ( array_sum( array_column( $histogram, 0 ) ) !== $samples ) {
            return false;
        }
        global $wpdb;
        $agg = self::agg_table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return false !== $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$agg}
                    (day, scope, scope_key, metric, device, samples, p75, good, ni, poor, worst_target, histogram)
                 VALUES (%s, %s, %s, %s, %d, %d, %f, %d, %d, %d, %s, %s)
                 ON DUPLICATE KEY UPDATE
                    samples = VALUES(samples),
                    p75 = VALUES(p75),
                    good = VALUES(good),
                    ni = VALUES(ni),
                    poor = VALUES(poor),
                    worst_target = VALUES(worst_target),
                    histogram = VALUES(histogram)",
                $day,
                $scope,
                $scope_key,
                $metric,
                $device,
                $samples,
                $p75,
                $good,
                $ni,
                $poor,
                substr( (string) $worst_target, 0, 255 ),
                wp_json_encode( $histogram )
            )
        );
    }

    /**
     * Delete raw rows older than the configured retention window.
     *
     * @return void
     */
    private function purge_raw() {
        global $wpdb;
        $days = max( 1, (int) $this->opt( 'raw_retention_days', 3 ) );
        $raw  = self::raw_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$raw} WHERE created_at < ( %s - INTERVAL %d DAY )",
                current_time( 'mysql' ), $days
            )
        );
        self::raw_count( true );
    }

    /**
     * Trim aggregate rows older than the configured retention window.
     *
     * @return void
     */
    private function trim_aggregates() {
        global $wpdb;
        $days = max( 7, (int) $this->opt( 'agg_retention_days', 60 ) );
        $agg  = self::agg_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$agg} WHERE day < %s",
                self::start_day( $days )
            )
        );
    }

    /* ---------------------------------------------------------------------
     * Read helpers (admin panel + Doctor)
     * ------------------------------------------------------------------- */

    // Raw timestamps use site time. Include today and exactly days - 1 prior dates.
    private static function start_day( $days ) {
        return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' UTC' ) - ( max( 1, (int) $days ) - 1 ) * DAY_IN_SECONDS );
    }

    /**
     * Pool distributions across days and devices before selecting rank ceil(.75 n).
     * Old rows have no distribution. Keep their sample weight at their reported
     * p75, marking affected groups until those rows leave the reporting window.
     */
    private static function rollup( $rows, $scope ) {
        $groups = array();
        foreach ( $rows as $row ) {
            $key = $row['metric'];
            if ( 'template' === $scope ) {
                $key = $row['device'] . ':' . $row['scope_key'];
            } elseif ( 'url' === $scope ) {
                $key = $row['scope_key'];
            }
            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = array(
                    'samples' => 0, 'good' => 0, 'ni' => 0, 'poor' => 0,
                    'bins' => array(), 'legacy' => false,
                );
                if ( 'template' === $scope ) {
                    $groups[ $key ]['template'] = $row['scope_key'];
                    $groups[ $key ]['device']   = (int) $row['device'];
                } elseif ( 'url' === $scope ) {
                    $groups[ $key ]['url_path']     = $row['scope_key'];
                    $groups[ $key ]['worst_target'] = $row['worst_target'];
                }
            }
            $group = &$groups[ $key ];
            foreach ( array( 'samples', 'good', 'ni', 'poor' ) as $field ) {
                $group[ $field ] += (int) $row[ $field ];
            }
            $bins = json_decode( (string) ( $row['histogram'] ?? '' ), true );
            if ( ! is_array( $bins ) || ! $bins || array_sum( array_column( $bins, 0 ) ) !== (int) $row['samples'] ) {
                $group['legacy'] = true;
                $value = (float) $row['p75'];
                $bins = array( 'old:' . $value => array( (int) $row['samples'], $value ) );
            }
            foreach ( $bins as $id => $bin ) {
                if ( isset( $group['bins'][ $id ] ) ) {
                    $bin[0] += $group['bins'][ $id ][0];
                    $bin[1] = max( $bin[1], $group['bins'][ $id ][1] );
                }
                $group['bins'][ $id ] = $bin;
            }
            unset( $group );
        }
        foreach ( $groups as &$group ) {
            $rank = (int) ceil( 0.75 * $group['samples'] );
            usort( $group['bins'], static function ( $a, $b ) {
                return $a[1] <=> $b[1];
            } );
            foreach ( $group['bins'] as $bin ) {
                $rank -= $bin[0];
                if ( $rank <= 0 ) {
                    $group['p75'] = (float) $bin[1];
                    break;
                }
            }
            unset( $group['bins'] );
        }
        return $groups;
    }

    // The Doctor can run via AJAX before the first non-AJAX admin request
    // upgrades the schema. Read legacy aggregates safely in that interval.
    private static function distribution_column( $alias = '' ) {
        return (int) get_option( 'mbrpe_rum_db_version', 0 ) >= self::DB_VERSION
            ? $alias . 'histogram' : 'NULL AS histogram';
    }

    /** One pooled p75 per day and metric, with gaps for days without samples. */
    public static function daily_scores( $days ) {
        global $wpdb;
        $agg = self::agg_table();
        $column = self::distribution_column();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT day, metric, samples, good, ni, poor, p75, {$column}
             FROM {$agg} WHERE scope = 'template' AND day BETWEEN %s AND %s ORDER BY day",
            self::start_day( max( 1, min( 90, (int) $days ) ) ), current_time( 'Y-m-d' )
        ), ARRAY_A );
        $by_day = array();
        foreach ( (array) $rows as $row ) {
            $by_day[ $row['day'] ][] = $row;
        }
        foreach ( $by_day as $day => $buckets ) {
            $by_day[ $day ] = self::rollup( $buckets, 'site' );
        }
        return $by_day;
    }

    /** Pool the same template distributions separately for each device class. */
    public static function device_scores( $days ) {
        global $wpdb;
        $agg = self::agg_table();
        $column = self::distribution_column();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT device, metric, samples, good, ni, poor, p75, {$column}
             FROM {$agg} WHERE scope = 'template' AND day BETWEEN %s AND %s",
            self::start_day( max( 1, min( 90, (int) $days ) ) ), current_time( 'Y-m-d' )
        ), ARRAY_A );
        $devices = array();
        foreach ( (array) $rows as $row ) {
            $devices[ (int) $row['device'] ][] = $row;
        }
        foreach ( $devices as $id => $buckets ) {
            $devices[ $id ] = self::rollup( $buckets, 'site' );
        }
        return $devices;
    }

    public static function scorecard( $days = 28 ) {
        global $wpdb;
        $agg = self::agg_table();
        $column = self::distribution_column();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT metric, samples, good, ni, poor, p75, {$column}
             FROM {$agg} WHERE scope = 'template' AND day BETWEEN %s AND %s",
            self::start_day( $days ), current_time( 'Y-m-d' )
        ), ARRAY_A );
        return self::rollup( (array) $rows, 'site' );
    }

    public static function by_template( $metric, $days = 28 ) {
        global $wpdb;
        $agg = self::agg_table();
        $column = self::distribution_column();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT metric, scope_key, device, samples, good, ni, poor, p75, {$column}
             FROM {$agg} WHERE scope = 'template' AND metric = %s AND day BETWEEN %s AND %s",
            strtoupper( $metric ), self::start_day( $days ), current_time( 'Y-m-d' )
        ), ARRAY_A );
        $groups = self::rollup( (array) $rows, 'template' );
        usort( $groups, static function ( $a, $b ) {
            return $b['p75'] <=> $a['p75'];
        } );
        return $groups;
    }

    /** Match the attribution displayed in the URL table, without trusting client input. */
    public static function reported_target( $metric, $path ) {
        global $wpdb;
        $agg = self::agg_table();
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT worst_target FROM {$agg}
             WHERE scope = 'url' AND metric = %s AND scope_key = %s AND day BETWEEN %s AND %s
               AND worst_target <> '' ORDER BY poor DESC, day DESC, device ASC LIMIT 1",
            $metric, $path, self::start_day( 28 ), current_time( 'Y-m-d' )
        ) );
    }

    /** Retained interaction evidence for the displayed target. Never output beacon detail verbatim. */
    public static function interaction_note( $path, $target ) {
        if ( '' === $target ) {
            return '';
        }
        global $wpdb;
        $raw = self::raw_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT COUNT(*) AS total, SUM(detail LIKE %s) AS frames,
                    SUM(detail LIKE %s) AS keyboard, SUM(detail LIKE %s) AS pointer
             FROM {$raw} WHERE url_hash = %s AND metric = 'INP' AND rating = 2 AND target = %s AND created_at BETWEEN %s AND %s",
            '%(LoAF)', 'keyboard%', 'pointer%', md5( $path ), $target, self::start_day( 28 ) . ' 00:00:00', current_time( 'Y-m-d' ) . ' 23:59:59'
        ), ARRAY_A );
        if ( empty( $rows[0]['total'] ) ) {
            return '';
        }
        $row = $rows[0];
        return sprintf(
            __( 'Of %1$d retained poor interactions on this target, %2$d were reported as pointer, %3$d as keyboard and %4$d included a long animation frame. Some browsers omit these details.', 'mbr-performance' ),
            (int) $row['total'], (int) $row['pointer'], (int) $row['keyboard'], (int) $row['frames']
        );
    }

    /**
     * How often each phase was the slowest part of a retained poor sample.
     * LCP and INP beacons name their longest phase. CLS beacons carry the time
     * of the largest shift, split here at five seconds after navigation.
     * Beacon detail is only matched against these fixed patterns, never output.
     *
     * @return int[] Counts by phase. Empty when no sample carried the detail.
     */
    public static function phase_counts( $metric, $path, $target = '' ) {
        global $wpdb;
        if ( ! in_array( $metric, array( 'LCP', 'INP', 'CLS' ), true ) ) {
            return array();
        }
        $raw = self::raw_table();
        $args = array();
        $where = '';
        if ( 'CLS' === $metric ) {
            // A non-numeric string otherwise coerces to zero and looks like an early shift.
            $keys   = array( 'early', 'late' );
            $select = array( 'SUM(detail + 0 < 5000) AS p0', 'SUM(detail + 0 >= 5000) AS p1' );
            $where  = " AND detail REGEXP '^[0-9]{1,10}$'";
        } else {
            // Match whole beacon values. A single sample cannot vote for two phases.
            $lcp = 'LCP' === $metric;
            $keys = $lcp ? array( 'ttfb', 'delay', 'load', 'paint' ) : array( 'input', 'processing', 'presentation' );
            $select = array();
            foreach ( $keys as $i => $key ) {
                if ( $lcp ) {
                    $select[] = "SUM(detail IN (%s, %s)) AS p{$i}";
                    array_push( $args, 'resource ' . $key, 'render ' . $key );
                } else {
                    $select[] = "SUM(detail IN (%s, %s, %s, %s)) AS p{$i}";
                    foreach ( array( 'pointer ', 'keyboard ' ) as $type ) {
                        array_push( $args, $type . $key, $type . $key . ' (LoAF)' );
                    }
                }
            }
        }
        array_push( $args, md5( $path ), $metric, self::start_day( 28 ) . ' 00:00:00', current_time( 'Y-m-d' ) . ' 23:59:59' );
        if ( 'INP' === $metric && '' !== $target ) {
            $where = ' AND target = %s';
            $args[] = $target;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed SQL fragments, all values bound.
        $sql = $wpdb->prepare( 'SELECT ' . implode( ', ', $select ) . " FROM {$raw} WHERE url_hash = %s AND metric = %s AND rating = 2 AND created_at BETWEEN %s AND %s" . $where, $args );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
        $rows   = $wpdb->get_results( $sql, ARRAY_A );
        $counts = array();
        foreach ( $keys as $i => $key ) {
            $counts[ $key ] = isset( $rows[0][ 'p' . $i ] ) ? (int) $rows[0][ 'p' . $i ] : 0;
        }
        return array_sum( $counts ) ? $counts : array();
    }

    /** Only fetch distributions for the requested top URLs. URL rows contain poor samples only. */
    public static function worst_urls( $metric, $limit = 10, $days = 28 ) {
        global $wpdb;
        $agg    = self::agg_table();
        $metric = strtoupper( $metric );
        $from   = self::start_day( $days );
        $to     = current_time( 'Y-m-d' );
        $column = self::distribution_column( 'a.' );
        $rows   = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.metric, top_urls.scope_key, a.samples, a.good, a.ni, a.poor, a.p75, {$column}, a.worst_target
             FROM {$agg} a INNER JOIN (
                 SELECT scope_key, SUM(poor) AS total FROM {$agg}
                 WHERE scope = 'url' AND metric = %s AND day BETWEEN %s AND %s
                 GROUP BY scope_key ORDER BY total DESC, scope_key LIMIT %d
             ) top_urls ON a.scope_key = top_urls.scope_key
             WHERE a.scope = 'url' AND a.metric = %s AND a.day BETWEEN %s AND %s
             ORDER BY top_urls.total DESC, top_urls.scope_key, (a.worst_target <> '') DESC, a.poor DESC, a.day DESC, a.device ASC",
            $metric, $from, $to, max( 1, min( 100, (int) $limit ) ), $metric, $from, $to
        ), ARRAY_A );
        return array_values( self::rollup( (array) $rows, 'url' ) );
    }

    /**
     * Total raw + aggregate row counts, for the panel's data-health line.
     *
     * @return array [ raw => int, agg => int ]
     */
    public static function row_counts() {
        global $wpdb;
        $raw = self::raw_table();
        $agg = self::agg_table();
        return array(
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'raw' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$raw}" ),
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'agg' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$agg}" ),
        );
    }

    /**
     * The single most common poor-rated attribution target for a metric,
     * site-wide, over the look-back window. Used by the Doctor to name the
     * real culprit ("your INP is 380ms, most often on .menu-toggle").
     *
     * @param string $metric
     * @param int    $days
     * @return string Empty string if none recorded.
     */
    public static function worst_target( $metric, $days = 28 ) {
        global $wpdb;
        $agg    = self::agg_table();
        $metric = strtoupper( sanitize_text_field( $metric ) );
        $days   = max( 1, (int) $days );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $target = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT worst_target
                 FROM {$agg}
                 WHERE scope = 'template' AND metric = %s AND worst_target <> ''
                       AND day BETWEEN %s AND %s
                 GROUP BY worst_target
                 ORDER BY SUM(poor) DESC
                 LIMIT 1",
                $metric,
                self::start_day( $days ), current_time( 'Y-m-d' )
            )
        );

        return $target ? (string) $target : '';
    }

    /**
     * Truncate both tables (admin "Clear RUM data").
     *
     * @return void
     */
    public static function clear_data() {
        global $wpdb;
        $raw = self::raw_table();
        $agg = self::agg_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( "TRUNCATE TABLE {$raw}" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( "TRUNCATE TABLE {$agg}" );
        delete_option( self::AGG_MAX_ID_OPTION );
        delete_option( MBRPE_RUM_Progress::OPTION );
        delete_option( MBRPE_Impact_Tracker::OPTION );
        MBRPE_Guardian::clear_rum();
        MBRPE_Command_Centre::clear_rum();
        self::raw_count( true );
    }

    /**
     * Metric pass/fail thresholds (good ceiling), for panel and Doctor.
     *
     * @return array
     */
    public static function thresholds() {
        return array(
            'LCP' => array( 'good' => 2500, 'poor' => 4000, 'unit' => 'ms' ),
            'INP' => array( 'good' => 200,  'poor' => 500,  'unit' => 'ms' ),
            'CLS' => array( 'good' => 0.1,  'poor' => 0.25, 'unit' => '' ),
        );
    }
}

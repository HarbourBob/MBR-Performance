<?php
/**
 * MBR Performance XL — plugin bootstrap.
 *
 * Holds the plugin class (MBRPE) and helper functions. The main plugin file loads
 * this ONLY after its collision guard has confirmed no other MBR Performance copy
 * is already active.
 *
 * Why these live here rather than in the main file: PHP binds top-level functions
 * and classes while COMPILING a file — before any runtime guard can run. If these
 * declarations sat in the main file, activating XL while the standard plugin was
 * still active would throw a fatal "cannot redeclare" during the activation
 * sandbox, before the guard could stop it. Loading them from here, behind the
 * guard, lets the guard prevent the collision cleanly.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One-time migration of pre-1.15.0 option keys and scheduled hooks to the
 * unified "mbrpe_" prefix. Runs once per site; preserves all stored settings,
 * font caches and WebP/AVIF conversion registries.
 *
 * @return void
 */
function mbrpe_maybe_migrate_prefix() {
    if ( get_option( 'mbrpe_prefix_migrated' ) ) {
        return;
    }

    global $wpdb;

    // Single-site (and per-site on multisite) options.
    $old_names = $wpdb->get_col(
        "SELECT option_name FROM {$wpdb->options}
         WHERE option_name LIKE 'mbr\\_wp\\_performance\\_%'
            OR option_name LIKE 'mbr\\_webp\\_%'
            OR option_name LIKE 'mbr\\_avif\\_%'"
    );

    foreach ( (array) $old_names as $old ) {
        if ( 0 === strpos( $old, 'mbr_wp_performance_' ) ) {
            $new = 'mbrpe_' . substr( $old, 19 );
        } elseif ( 0 === strpos( $old, 'mbr_webp_' ) ) {
            $new = 'mbrpe_webp_' . substr( $old, 9 );
        } elseif ( 0 === strpos( $old, 'mbr_avif_' ) ) {
            $new = 'mbrpe_avif_' . substr( $old, 9 );
        } else {
            continue;
        }
        if ( false === get_option( $new, false ) ) {
            update_option( $new, get_option( $old ) );
        }
        delete_option( $old );
    }

    // Network (site) options on multisite.
    if ( is_multisite() ) {
        $site_map = array(
            'mbr_wp_performance_network_options'      => 'mbrpe_network_options',
            'mbr_wp_performance_allow_site_overrides' => 'mbrpe_allow_site_overrides',
            'mbr_wp_performance_network_version'      => 'mbrpe_network_version',
            'mbr_wp_performance_using_network_defaults' => 'mbrpe_using_network_defaults',
        );
        foreach ( $site_map as $old => $new ) {
            $val = get_site_option( $old, null );
            if ( null !== $val ) {
                if ( false === get_site_option( $new, false ) ) {
                    update_site_option( $new, $val );
                }
                delete_site_option( $old );
            }
        }
    }

    // Clear scheduled events registered under the old hook names; they are
    // re-scheduled under the new names by the plugin's normal init.
    foreach ( array( 'mbr_wp_performance_database_cleanup', 'mbr_wp_performance_orphan_purge' ) as $old_hook ) {
        $timestamp = wp_next_scheduled( $old_hook );
        while ( $timestamp ) {
            wp_unschedule_event( $timestamp, $old_hook );
            $timestamp = wp_next_scheduled( $old_hook );
        }
    }

    // The weekly database cleanup re-schedules itself on init; the daily
    // orphan purge has no init re-scheduler, so ensure it exists here.
    if ( ! wp_next_scheduled( 'mbrpe_orphan_purge' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mbrpe_orphan_purge' );
    }

    update_option( 'mbrpe_prefix_migrated', 1 );
}
add_action( 'plugins_loaded', 'mbrpe_maybe_migrate_prefix', 1 );

/**
 * Main plugin class
 */
class MBRPE {

    /**
     * Single instance of the class
     *
     * @var MBRPE
     */
    private static $instance = null;

    /**
     * Plugin options
     *
     * @var array
     */
    private $options = array();

    /**
     * Get single instance
     *
     * @return MBRPE
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->load_dependencies();
        $this->init_hooks();
    }

    /**
     * Load required files
     */
    private function load_dependencies() {
        // Admin functionality
        require_once MBRPE_PLUGIN_DIR . 'includes/class-admin.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-dashboard.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-impact-tracker.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-intelligence.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-guardian-scan.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-guardian.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-asset-manager.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-smart-analysis.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-smart-preview.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-smart.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-third-insights.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-asset-trial.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-db-audit.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-db-recovery.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-cache-probe.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-cache-intelligence.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-command-centre.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-command-analysis.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-command-report.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-db-manager.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-vitals.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-vitals-test.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-asset-lab.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-server.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-server-probe.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-server-database.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-server-cron.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-media.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-media-image.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-media-duplicates.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-media-queue.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-media-pages.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-third-party.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-third-front.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-lab.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-lab-history.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-audit-evidence.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-audit-store.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-audit-report.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-audit.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-guardian-report.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-settings-history.php';
        
        // Core optimizations
        require_once MBRPE_PLUGIN_DIR . 'includes/class-core-optimizations.php';
        
        // JavaScript optimizations
        require_once MBRPE_PLUGIN_DIR . 'includes/class-javascript-optimizations.php';
        
        // CSS optimizations
        require_once MBRPE_PLUGIN_DIR . 'includes/class-css-optimizations.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-asset-minifier.php';

        // Used CSS (Mode A) — depends on CSS optimisation helpers above.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-used-css.php';

        // Used CSS Mode B — per-template analysis that removes the unused
        // stylesheets outright. The engines themselves are loaded lazily, only
        // on a request that is actually learning a template, since parsing CSS
        // is the expensive part and most requests only ever serve a cached file.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-used-css-mode-b.php';

        // Critical CSS (XL) — pasted critical CSS with full-sheet async fallback.
        // Guarded by file_exists so the wp.org "lite" build, which omits this one
        // file, shares this exact bootstrap unchanged.
        if ( file_exists( MBRPE_PLUGIN_DIR . 'includes/class-critical-css.php' ) ) {
            require_once MBRPE_PLUGIN_DIR . 'includes/class-critical-css.php';
        }

        // Performance Doctor — diagnostic advisor.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-doctor-baselines.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-performance-doctor.php';
        
        // Font optimizations
        require_once MBRPE_PLUGIN_DIR . 'includes/class-font-optimizations.php';
        
        // Database optimizations
        require_once MBRPE_PLUGIN_DIR . 'includes/class-database-optimizations.php';
        
        // WebP Converter
        require_once MBRPE_PLUGIN_DIR . 'includes/class-webp-converter.php';

        // WooCommerce Optimizations
        require_once MBRPE_PLUGIN_DIR . 'includes/class-woocommerce-optimizations.php';

        // Image Dimensions & Sizing
        require_once MBRPE_PLUGIN_DIR . 'includes/class-image-dimensions.php';

        // Orphaned Images cleanup
        require_once MBRPE_PLUGIN_DIR . 'includes/class-orphaned-images.php';
        
        // Helper functions
        require_once MBRPE_PLUGIN_DIR . 'includes/functions.php';
        
        // Multisite support
        require_once MBRPE_PLUGIN_DIR . 'includes/class-multisite.php';

        // ====================================================================
        // v1.12.0 additions
        // ====================================================================

        // AVIF converter (sister to WebP).
        require_once MBRPE_PLUGIN_DIR . 'includes/class-avif-converter.php';

        // YouTube / Vimeo facade.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-video-facade.php';

        // Browser-cache and compression .htaccess rules.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-server-headers.php';

        // Autoloaded options audit.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-autoload-audit.php';

        // WP-Cron viewer.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-cron-viewer.php';

        // Image enhancements (decoding="async" + EXIF strip).
        require_once MBRPE_PLUGIN_DIR . 'includes/class-image-enhancements.php';

        // Hover prefetch (instant.page).
        require_once MBRPE_PLUGIN_DIR . 'includes/class-hover-prefetch.php';

        // Caching plugin conflict detector.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-conflict-detector.php';

        // ====================================================================
        // v1.21.0 additions
        // ====================================================================

        // Real User Monitoring (self-hosted Core Web Vitals).
        require_once MBRPE_PLUGIN_DIR . 'includes/class-rum.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-rum-fixes.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-rum-progress.php';

        // ====================================================================
        // v1.22.0 additions
        // ====================================================================

        // Script Modules / Interactivity API support (WP 6.5+).
        require_once MBRPE_PLUGIN_DIR . 'includes/class-module-scripts.php';

        // ====================================================================
        // v2.0.0 additions
        // ====================================================================

        // Full page cache. Order matters: the engine's competing_cache() is
        // consulted by the drop-in manager, and the purge engine calls into both.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-page-cache.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-page-cache-dropin.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-page-cache-rules.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-purge-source.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-page-cache-purge.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-page-cache-preload.php';

        // ====================================================================
        // v2.1.0 additions
        // ====================================================================

        // OPcache status, flushing and invalidation. Loaded unconditionally:
        // the page-cache drop-in manager calls its static invalidate() after
        // every PHP file it writes, whether or not anyone opens Diagnostics.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-opcache.php';

        // ====================================================================
        // v2.2.0 additions
        // ====================================================================

        // Persistent object cache (Memcached) — manages wp-content/object-cache.php.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-object-cache.php';

        // Font fallback metrics: font-file parser, then the module that measures
        // self-hosted families and points font-family stacks at the fallbacks.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-font-metrics.php';
        require_once MBRPE_PLUGIN_DIR . 'includes/class-font-fallback.php';

        // content-visibility: auto for long pages.
        require_once MBRPE_PLUGIN_DIR . 'includes/class-render-optimizations.php';
    }

    /**
     * Initialize hooks
     */
    private function init_hooks() {
        // Run the upgrade routine on plugins_loaded so it fires reliably on
        // plugin updates, not just on manual activation. The routine itself
        // is a fast no-op when nothing needs migrating.
        add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );

        // Initialize optimization modules on init hook
        // Priority 999 to run after most plugins, including page builders
        add_action( 'init', array( $this, 'init_optimizations' ), 999 );

        // Forget the memoised options the moment they are saved. Every module
        // reads them during init, which on an options.php save runs before the
        // new values are written — so without this, the save handlers below saw
        // the previous settings, and switching page caching on (or changing an
        // exclusion) only took effect on the second save.
        add_action( 'add_option_mbrpe_options', array( $this, 'forget_options' ), 0 );
        add_action( 'update_option_mbrpe_options', array( $this, 'forget_options' ), 0 );
        MBRPE_Guardian::register();
        MBRPE_Media::register();
        MBRPE_Cache_Intelligence::register();
        MBRPE_Command_Centre::register();
        MBRPE_DB_Manager::register();
        MBRPE_Vitals::register();
        MBRPE_Asset_Lab::register();
        MBRPE_Server::register();
        add_action( 'wp_ajax_mbrpe_third', array( 'MBRPE_Third_Party', 'ajax' ) );
        MBRPE_Audit::register();
        add_action( 'wp_ajax_mbrpe_lab', array( 'MBRPE_Lab', 'ajax' ) );
        add_action( 'admin_post_mbrpe_smart', array( 'MBRPE_Smart', 'handle' ) );
        if ( isset( $_GET['mbrpe_smart'] ) ) {
            add_action( 'init', array( 'MBRPE_Smart_Preview', 'activate' ), 1 );
        }
        add_action( 'admin_post_mbrpe_assets', array( 'MBRPE_Asset_Manager', 'handle' ) );
        add_action( 'upgrader_process_complete', array( 'MBRPE_Impact_Tracker', 'upgraded' ), 10, 2 );
        add_action( 'update_option_mbrpe_options', array( 'MBRPE_RUM_Progress', 'prune' ), 6, 2 );
        
        // The toolbar also appears on public pages. Register its parent before the cache actions.
        add_action( 'admin_bar_menu', array( 'MBRPE_Admin', 'add_toolbar_menu' ), 99 );
        add_action( 'admin_bar_init', array( 'MBRPE_Admin', 'toolbar_styles' ) );

        // Initialize admin
        if ( is_admin() ) {
            MBRPE_Admin::instance();
        }

        // OPcache: flush action, toolbar item and the pre-6.2 upgrade
        // fallback. Not tied to init_optimizations(), which returns early in
        // editor contexts — a flush should work from anywhere.
        MBRPE_OPcache::instance();

        // Object cache: flush routes, toolbar item and the Cache tab's AJAX.
        // Same reasoning as OPcache above.
        MBRPE_Object_Cache::instance();
        
        // Multisite: initialise network admin functionality
        if ( is_multisite() ) {
            MBRPE_Multisite::instance();

            // Activate plugin on newly-created sites (WP 5.1+).
            add_action( 'wp_initialize_site', array( 'MBRPE_Multisite', 'on_new_site' ), 900 );
        }
        
        // Activation/deactivation hooks.
        //
        // These deliberately do NOT use register_activation_hook( __FILE__ ).
        // That helper resolves to add_action( 'activate_' . plugin_basename( $file ) ),
        // and __FILE__ here is includes/mbrpe-bootstrap.php — so it would build
        // the hook name "activate_mbr-performance/includes/mbrpe-bootstrap.php",
        // which WordPress never fires. WordPress only ever fires the hook named
        // after the *main* plugin file, so activate() and deactivate() would
        // silently never run: no tables created on a fresh install, no crons
        // scheduled, and no .htaccess or cache cleanup on deactivation.
        //
        // MBRPE_PLUGIN_BASENAME is plugin_basename() of the real plugin file,
        // taken in mbr-performance.php itself, so these hook names match what
        // WordPress fires — and keep matching if the plugin folder or file is
        // ever renamed.
        // Page cache: config regeneration and the repair actions must be wired
        // even when the cache module itself declines to instantiate — that is
        // exactly the state the repair buttons exist to fix.
        add_action( 'update_option_mbrpe_options', array( 'MBRPE_Page_Cache_Dropin', 'on_options_updated' ), 20 );

        // Object cache: install, refresh or remove wp-content/object-cache.php
        // to match the saved settings.
        add_action( 'update_option_mbrpe_options', array( 'MBRPE_Object_Cache', 'on_options_updated' ), 21 );

        // Font fallback metrics: measure any newly self-hosted family once the
        // setting is on, and drop rewritten stylesheets that are now stale.
        add_action( 'update_option_mbrpe_options', array( 'MBRPE_Font_Fallback', 'on_options_updated' ), 22 );

        // Cache preloading: stop a pass in progress if caching or preloading
        // has just been switched off. Switching on needs nothing — the save
        // clears the cache, and that starts a pass.
        add_action( 'update_option_mbrpe_options', array( 'MBRPE_Page_Cache_Preload', 'on_options_updated' ), 23 );

        // WordPress 7.2 Random Content: the /random/ rewrite rules are stored,
        // so toggling the Core tab setting needs a rewrite flush. The flush is
        // deferred to the next request (the redirect after saving), where the
        // new setting is already in force when the rules are rebuilt.
        add_action( 'add_option_mbrpe_options', array( $this, 'maybe_flag_rewrite_flush_on_add' ), 24, 2 );
        add_action( 'update_option_mbrpe_options', array( $this, 'maybe_flag_rewrite_flush' ), 24, 2 );
        add_action( 'init', array( $this, 'maybe_flush_rewrite_rules' ), 1000 );
        if ( is_admin() ) {
            MBRPE_Page_Cache_Dropin::register_admin_actions();
        }

        add_action( 'activate_' . MBRPE_PLUGIN_BASENAME, array( $this, 'activate' ), 10, 1 );
        add_action( 'deactivate_' . MBRPE_PLUGIN_BASENAME, array( $this, 'deactivate' ), 10, 1 );
    }

    /**
     * Run version-keyed upgrade migrations.
     *
     * Compares the stored plugin version to MBRPE_VERSION and
     * runs any one-time migration steps for versions the user has just
     * crossed. Each step is idempotent so re-running is safe.
     */
    public function maybe_upgrade() {
        $stored = get_option( 'mbrpe_version', '0.0.0' );

        // Same version → nothing to do. Cheapest fast path.
        if ( version_compare( $stored, MBRPE_VERSION, '>=' ) ) {
            return;
        }

        // --- Migrations from < 1.9.2 ---
        // The CSS tab previously had a non-functional "Remove Global Styles"
        // checkbox that wrote to [css][remove_global_styles]. The working
        // toggle on the Core tab writes to [core][remove_global_styles].
        // To avoid silently losing the user's intent on update, copy any
        // truthy value from the orphaned CSS-tab key over to the Core tab,
        // then strip the orphan.
        if ( version_compare( $stored, '1.9.2', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) && ! empty( $opts['css']['remove_global_styles'] ) ) {
                if ( ! isset( $opts['core'] ) || ! is_array( $opts['core'] ) ) {
                    $opts['core'] = array();
                }
                // Only overwrite if the Core-tab value isn't already set, so
                // a deliberate Core-tab false doesn't get clobbered by an
                // orphan CSS-tab true.
                if ( empty( $opts['core']['remove_global_styles'] ) ) {
                    $opts['core']['remove_global_styles'] = true;
                }
                unset( $opts['css']['remove_global_styles'] );
                update_option( 'mbrpe_options', $opts );
            } elseif ( is_array( $opts ) && isset( $opts['css']['remove_global_styles'] ) ) {
                // The key existed but was falsy — just clean it up.
                unset( $opts['css']['remove_global_styles'] );
                update_option( 'mbrpe_options', $opts );
            }
        }

        // --- Migrations from < 1.10.0 ---
        // The Orphaned Images feature ships in 1.10.0. Create its staging
        // table on first encounter with this version, and ensure the daily
        // purge cron is scheduled. Both operations are idempotent.
        if ( version_compare( $stored, '1.10.0', '<' ) ) {
            if ( class_exists( 'MBRPE_Orphaned_Images' ) ) {
                MBRPE_Orphaned_Images::create_table();
            }
            if ( ! wp_next_scheduled( 'mbrpe_orphan_purge' ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mbrpe_orphan_purge' );
            }

            // Seed the orphaned_images options section if missing so the tab
            // doesn't blow up reading an undefined index.
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) && ! isset( $opts['orphaned_images'] ) ) {
                $opts['orphaned_images'] = array(
                    'restore_days'  => MBRPE_Orphaned_Images::DEFAULT_RESTORE_DAYS,
                    'enabled_types' => array( 'images' ),
                    'excluded_ids'  => array(),
                );
                update_option( 'mbrpe_options', $opts );
            }
        }

        // --- Migrations from < 1.11.0 ---
        // The Orphaned Media feature replaced the v1.10.0 Orphaned Images tab.
        // Seed enabled_types for sites that had v1.10.0 settings so behaviour
        // remains identical (images-only) until the user opts in to other types.
        if ( version_compare( $stored, '1.11.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) ) {
                if ( ! isset( $opts['orphaned_images'] ) || ! is_array( $opts['orphaned_images'] ) ) {
                    $opts['orphaned_images'] = array();
                }
                if ( ! isset( $opts['orphaned_images']['enabled_types'] )
                     || ! is_array( $opts['orphaned_images']['enabled_types'] ) ) {
                    $opts['orphaned_images']['enabled_types'] = array( 'images' );
                    update_option( 'mbrpe_options', $opts );
                }
            }
        }

        // --- Migrations from < 1.12.0 ---
        // v1.12.0 introduces new option sections (preloading, lazy_loading,
        // server_headers). Ensure they exist so admin tabs reading
        // them with $options['key'] don't trip undefined-index warnings.
        if ( version_compare( $stored, '1.12.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( ! is_array( $opts ) ) {
                $opts = array();
            }
            foreach ( array( 'preloading', 'lazy_loading', 'server_headers' ) as $section ) {
                if ( ! isset( $opts[ $section ] ) || ! is_array( $opts[ $section ] ) ) {
                    $opts[ $section ] = array();
                }
            }
            update_option( 'mbrpe_options', $opts );
        }

        // --- Migrations from < 1.13.5 ---
        // Three font-related fields were rendered on the Fonts tab but their
        // form inputs were scoped to mbrpe_options[css][...]
        // instead of [fonts][...]. Submitting the Fonts tab therefore POSTed
        // a partial css section, and sanitize_css_options — doing exactly
        // what it should do for the css tab — replaced the whole stored css
        // section, clearing every other CSS toggle.
        //
        // Fix: each tab posts under its own section, the keys move to
        // [fonts], and we migrate any existing [css][...] values across so
        // user intent is preserved. google_fonts_mode is dropped entirely
        // (the radio had no runtime consumer and was effectively dead UI);
        // font_display already had a canonical entry in [fonts] from the
        // legitimate select earlier on the same tab, so the [css] copy is
        // only adopted if [fonts] doesn't already have one.
        if ( version_compare( $stored, '1.13.5', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) ) {
                if ( ! isset( $opts['fonts'] ) || ! is_array( $opts['fonts'] ) ) {
                    $opts['fonts'] = array();
                }
                if ( isset( $opts['css'] ) && is_array( $opts['css'] ) ) {
                    // Move disable_elementor_fonts only if fonts doesn't already have a deliberate value.
                    if ( isset( $opts['css']['disable_elementor_fonts'] )
                         && ! isset( $opts['fonts']['disable_elementor_fonts'] ) ) {
                        $opts['fonts']['disable_elementor_fonts'] = (bool) $opts['css']['disable_elementor_fonts'];
                    }
                    unset( $opts['css']['disable_elementor_fonts'] );

                    // Same pattern for font_display.
                    if ( isset( $opts['css']['font_display'] )
                         && ! isset( $opts['fonts']['font_display'] ) ) {
                        $opts['fonts']['font_display'] = $opts['css']['font_display'];
                    }
                    unset( $opts['css']['font_display'] );

                    // google_fonts_mode is dropped — no UI, no consumer.
                    unset( $opts['css']['google_fonts_mode'] );
                }
                update_option( 'mbrpe_options', $opts );
            }
        }

        // --- Migrations from < 1.21.0 ---
        // Real User Monitoring: create the raw + aggregate tables, schedule the
        // nightly aggregation cron, and seed the rum options section so the tab
        // never reads an undefined index. All idempotent.
        if ( version_compare( $stored, '1.21.0', '<' ) ) {
            if ( class_exists( 'MBRPE_RUM' ) ) {
                MBRPE_RUM::create_tables();
                MBRPE_RUM::schedule_cron();
            }

            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) && ! isset( $opts['rum'] ) ) {
                $opts['rum'] = array(
                    'enabled'            => false,
                    'sample_rate'        => 100,
                    'exclude_logged_in'  => true,
                    'raw_retention_days' => 3,
                    'agg_retention_days' => 60,
                    'metrics'            => array( 'LCP', 'CLS', 'INP' ),
                );
                update_option( 'mbrpe_options', $opts );
            }
        }

        // --- Migrations from < 1.22.0 ---
        // Script Modules support: seed the options section so the tab never
        // reads an undefined index. The feature itself stays off by default.
        if ( version_compare( $stored, '1.22.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) && ! isset( $opts['modules'] ) ) {
                $opts['modules'] = array(
                    'preload_hoist'      => false,
                    'max_preloads'       => 10,
                    'fetchpriority_high' => '',
                    'exclude'            => '',
                );
                update_option( 'mbrpe_options', $opts );
            }
        }

        // --- Migrations from < 1.23.0 ---
        // Used CSS Mode B: seed its keys so the CSS tab never reads an
        // undefined index. The feature itself stays off — an update must never
        // start removing stylesheets from a site that did not ask for it.
        if ( version_compare( $stored, '1.23.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) ) {
                if ( ! isset( $opts['css'] ) || ! is_array( $opts['css'] ) ) {
                    $opts['css'] = array();
                }
                $defaults = array(
                    'modeb_enabled'     => false,
                    'modeb_samples'     => MBRPE_Used_CSS_Mode_B::DEFAULT_SAMPLES,
                    'modeb_safelist'    => '',
                    'modeb_keep_sheets' => '',
                );
                foreach ( $defaults as $key => $value ) {
                    if ( ! isset( $opts['css'][ $key ] ) ) {
                        $opts['css'][ $key ] = $value;
                    }
                }
                update_option( 'mbrpe_options', $opts );
            }
        }

        // --- Migrations from < 1.23.1 ---
        // Repair pass for the activation-hook defect fixed in this release.
        //
        // Until 1.23.1 the activation and deactivation hooks were registered
        // against includes/mbrpe-bootstrap.php rather than the main plugin
        // file, so WordPress never fired them. Fixing the registration only
        // helps from the *next* activation onwards — and worse, it cannot help
        // at all on an affected install, because maybe_upgrade() stamps
        // mbrpe_version on the first page load, which makes activate() take its
        // "this is an update" branch and skip table creation for good.
        //
        // So the repair happens here instead, where it will actually run. Every
        // call below is idempotent: dbDelta() no-ops when a table already
        // matches, and the schedulers check wp_next_scheduled() first. A
        // healthy install therefore passes through this untouched.
        if ( version_compare( $stored, '1.23.1', '<' ) ) {
            if ( class_exists( 'MBRPE_Orphaned_Images' ) ) {
                MBRPE_Orphaned_Images::create_table();
            }
            if ( class_exists( 'MBRPE_RUM' ) ) {
                MBRPE_RUM::create_tables();
                MBRPE_RUM::schedule_cron();
            }
            if ( ! wp_next_scheduled( 'mbrpe_database_cleanup' ) ) {
                wp_schedule_event( time(), 'weekly', 'mbrpe_database_cleanup' );
            }
            if ( ! wp_next_scheduled( 'mbrpe_orphan_purge' ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mbrpe_orphan_purge' );
            }
        }

        // --- Migrations from < 2.0.0 ---
        // Seed the cache section and schedule the TTL sweep. Caching itself
        // stays OFF: an update must never start rewriting how a site is served
        // without being asked, and on a site already running WP Rocket or
        // SG Optimizer it would be actively harmful.
        if ( version_compare( $stored, '2.0.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) && ! isset( $opts['cache'] ) ) {
                $defaults      = $this->default_options();
                $opts['cache'] = $defaults['cache'];
                update_option( 'mbrpe_options', $opts );
            }
            if ( ! wp_next_scheduled( 'mbrpe_cache_expire' ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'mbrpe_cache_expire' );
            }
        }

        // 2.0.1 changed how the cache key's scheme and host components are
        // derived, and those live in two places: the plugin, which updates with
        // this file, and the advanced-cache.php drop-in on disk, which does
        // not. Nothing refreshes the drop-in automatically, so without this the
        // new writer would pair with the old reader until somebody happened to
        // press a button on the Cache tab. Refresh both, then drop the existing
        // entries, which were keyed the old way.
        if ( version_compare( $stored, '2.0.1', '<' ) ) {
            if ( class_exists( 'MBRPE_Page_Cache_Dropin' ) ) {
                $state = MBRPE_Page_Cache_Dropin::dropin_state();

                // Only touch a drop-in we own. 'missing' means the site never
                // had one and an update is not the moment to start.
                if ( in_array( $state, array( 'ours-current', 'ours-stale' ), true ) ) {
                    MBRPE_Page_Cache_Dropin::install();
                }

                // The config carries the new scheme/hosts keys either way.
                MBRPE_Page_Cache_Dropin::write_config( true );
            }

            if ( class_exists( 'MBRPE_Page_Cache_Purge' ) ) {
                MBRPE_Page_Cache_Purge::purge_all( 'upgrade' );
            }
        }

        // 2.0.2 replaced the guard .htaccess in the page cache root. Earlier
        // guards set X-Robots-Tag: noindex, and because directory headers apply
        // to every response served from that folder, every static cache hit
        // (X-MBR-Cache: HIT-STATIC) went out marked noindex. purge_all() keeps
        // the guard by design, so rewrite it here rather than waiting for the
        // next cache miss. The header is added at serve time, so existing
        // cached pages are fixed the moment the file changes; no purge needed.
        if ( version_compare( $stored, '2.0.2', '<' ) ) {
            if ( class_exists( 'MBRPE_Page_Cache' ) ) {
                MBRPE_Page_Cache::refresh_guard();
            }
        }

        // 2.1.2: before this release, the page cache stored the provisional
        // render Used CSS and Mode B serve while generating or learning — the
        // page with its full, render-blocking stylesheets — and served it
        // from disk from then on, so the optimisation never reached visitors.
        // Clear the page cache once so every page is re-rendered through the
        // fixed path. Pages rebuild on their next visit, as after any purge.
        if ( version_compare( $stored, '2.1.2', '<' ) ) {
            if ( class_exists( 'MBRPE_Page_Cache_Purge' ) ) {
                MBRPE_Page_Cache_Purge::purge_all( 'upgrade' );
            }
        }

        // 2.1.3: Minify CSS/JS now minifies the files themselves, and the
        // shared CSS minifier no longer joins a descendant combinator onto a
        // following pseudo-class (".menu :hover" became ".menu:hover"). Rebuild
        // everything that was produced by the old minifier, then clear the
        // page cache so no stored page links to a removed bundle.
        if ( version_compare( $stored, '2.1.3', '<' ) ) {
            if ( class_exists( 'MBRPE_CSS_Optimizations' ) ) {
                MBRPE_CSS_Optimizations::purge_combine_cache();
            }
            if ( class_exists( 'MBRPE_Used_CSS' ) ) {
                MBRPE_Used_CSS::purge_all();
            }
            if ( class_exists( 'MBRPE_Used_CSS_Mode_B' ) ) {
                MBRPE_Used_CSS_Mode_B::purge_all();
            }
            if ( class_exists( 'MBRPE_Page_Cache_Purge' ) ) {
                MBRPE_Page_Cache_Purge::purge_all( 'upgrade' );
            }
        }

        // 2.2.0: seed the new keys — the Memcached object cache on the Cache
        // tab, font fallback metrics on the Fonts tab, and content-visibility
        // on the CSS tab. Everything stays off: none of these may start
        // changing how a site is served just because the plugin updated.
        if ( version_compare( $stored, '2.2.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) ) {
                $defaults = $this->default_options();
                foreach ( array( 'cache', 'fonts', 'css' ) as $section ) {
                    if ( ! isset( $opts[ $section ] ) || ! is_array( $opts[ $section ] ) ) {
                        $opts[ $section ] = array();
                    }
                    foreach ( $defaults[ $section ] as $key => $value ) {
                        if ( ! isset( $opts[ $section ][ $key ] ) ) {
                            $opts[ $section ][ $key ] = $value;
                        }
                    }
                }
                update_option( 'mbrpe_options', $opts );
            }

            // Combine CSS on block themes printed the first file of a bundle
            // in place of the bundle until this release, so cached pages may
            // be missing stylesheets. Rebuild them once.
            if ( class_exists( 'MBRPE_Page_Cache_Purge' ) ) {
                MBRPE_Page_Cache_Purge::purge_all( 'upgrade' );
            }
        }

        // 2.3.0: seed the cache preloading keys. Preloading stays off until
        // it is switched on. The advanced-cache.php refresh below picks up
        // the drop-in's new stampede protection.
        if ( version_compare( $stored, '2.3.0', '<' ) ) {
            $opts = get_option( 'mbrpe_options', array() );
            if ( is_array( $opts ) && isset( $opts['cache'] ) && is_array( $opts['cache'] ) ) {
                $defaults = $this->default_options();
                foreach ( array( 'preload_enabled', 'preload_sitemap', 'preload_pause', 'preload_max' ) as $key ) {
                    if ( ! isset( $opts['cache'][ $key ] ) ) {
                        $opts['cache'][ $key ] = $defaults['cache'][ $key ];
                    }
                }
                update_option( 'mbrpe_options', $opts );
            }
        }

        // Any release: an advanced-cache.php from an older copy of this plugin
        // is refreshed, so the reader on disk always matches the writer.
        if ( class_exists( 'MBRPE_Page_Cache_Dropin' ) && 'ours-stale' === MBRPE_Page_Cache_Dropin::dropin_state() && MBRPE_Page_Cache::is_enabled() ) {
            MBRPE_Page_Cache_Dropin::install();
        }

        // Any release: an object-cache.php from an older copy of this plugin is
        // refreshed from the bundled template. It keeps its key space, so a
        // warm cache survives the update.
        if ( class_exists( 'MBRPE_Object_Cache' ) && 'ours-stale' === MBRPE_Object_Cache::dropin_state() ) {
            $oc = MBRPE_Object_Cache::settings();
            if ( $oc['enabled'] ) {
                MBRPE_Object_Cache::install();
            } else {
                MBRPE_Object_Cache::uninstall();
            }
        }

        // Stamp the version once all migrations have completed.
        update_option( 'mbrpe_version', MBRPE_VERSION );
    }

    /**
     * Initialize optimization modules
     */
    public function init_optimizations() {
        // Upload-pipeline modules instantiate REGARDLESS of editor context.
        // When the Media Library is opened from inside a page builder editor
        // (Elementor's image picker, Bricks' media controls, etc.), uploads
        // route through standard WordPress filters — and we need to be
        // registered on those filters whether or not the request happens to
        // originate from an editor context.
        //
        // Each of these modules:
        //   * registers its upload-time hook (wp_handle_upload /
        //     wp_generate_attachment_metadata / big_image_size_threshold)
        //     unconditionally — these don't affect editor rendering.
        //   * gates any front-end / editor-sensitive filters internally,
        //     either at registration time (e.g. ! is_admin()) or via a
        //     skip-context check inside the callback.
        //
        // Before v1.13.1 these all sat below the early-return below, which
        // meant Elementor-side uploads silently bypassed WebP / AVIF
        // conversion, EXIF stripping, and resize-on-upload.
        MBRPE_WebP_Converter::instance();
        MBRPE_AVIF_Converter::instance();
        MBRPE_Image_Dimensions::instance();
        MBRPE_Image_Enhancements::instance();

        // RUM instantiates before the editor early-return below. Its front-end
        // capture gates itself on builder/preview context internally, and its
        // cron callback plus admin-post handlers must be registered on every
        // request — otherwise the nightly aggregation silently never fires in
        // some contexts.
        MBRPE_RUM::instance();

        // Script Modules support gates itself internally (WP version, context).
        MBRPE_Module_Scripts::instance();

        // Page cache. Instantiated ABOVE the page-builder early-return below,
        // because the purge engine must register its hooks on every request —
        // almost every purge trigger (save_post, comment_post, switch_theme)
        // fires in wp-admin, where the front-end modules never run. The engine
        // gates its own front-end buffering internally.
        MBRPE_Page_Cache::instance();
        MBRPE_Page_Cache_Purge::instance();
        MBRPE_Page_Cache_Preload::instance();

        // Front-end optimisations are skipped inside page builder editors
        // and previews so they can't interfere with the editing experience.
        if ( $this->is_elementor_editor() ) {
            return;
        }
        if ( $this->is_page_builder_editor() ) {
            return;
        }

        MBRPE_Core_Optimizations::instance();
        MBRPE_Asset_Manager::init();
        MBRPE_Media::frontend();
        add_action( 'wp', array( 'MBRPE_Third_Front', 'start' ), 5 );
        MBRPE_Used_CSS::instance();
        MBRPE_Used_CSS_Mode_B::instance();
        if ( class_exists( 'MBRPE_Critical_CSS' ) ) {
            MBRPE_Critical_CSS::instance();
        }
        MBRPE_Font_Optimizations::instance();
        MBRPE_Database_Optimizations::instance();
        MBRPE_WooCommerce_Optimizations::instance();
        MBRPE_Orphaned_Images::instance();

        // v1.12.0 modules (non-upload).
        MBRPE_Video_Facade::instance();
        MBRPE_Server_Headers::instance();
        MBRPE_Hover_Prefetch::instance();
        MBRPE_Conflict_Detector::instance();

        // v2.2.0 modules.
        MBRPE_Font_Fallback::instance();
        MBRPE_Render_Optimizations::instance();
    }

    /**
     * Drop the memoised options so the next read comes from the database.
     *
     * @since 2.2.0
     * @return void
     */
    public function forget_options() {
        $this->options = array();
    }

    /**
     * Flag a rewrite flush when the Random Content setting changes.
     *
     * Hooked to update_option_mbrpe_options. The flush itself runs on the next
     * request (see maybe_flush_rewrite_rules()), because in this request the
     * Core module was set up with the previous value, so its
     * wp_enable_random_content_redirect filter is in the old state.
     *
     * @since 2.3.3
     * @param mixed $old_value Previous mbrpe_options value.
     * @param mixed $new_value New mbrpe_options value.
     * @return void
     */
    public function maybe_flag_rewrite_flush( $old_value, $new_value ) {
        $was = is_array( $old_value ) && ! empty( $old_value['core']['disable_random_content'] );
        $now = is_array( $new_value ) && ! empty( $new_value['core']['disable_random_content'] );

        if ( $was !== $now ) {
            update_option( 'mbrpe_flush_rewrite_rules', 1, false );
        }
    }

    /**
     * Same as maybe_flag_rewrite_flush(), for the very first save.
     *
     * @since 2.3.3
     * @param string $option Option name.
     * @param mixed  $value  New mbrpe_options value.
     * @return void
     */
    public function maybe_flag_rewrite_flush_on_add( $option, $value ) {
        $this->maybe_flag_rewrite_flush( array(), $value );
    }

    /**
     * Run a flagged rewrite flush.
     *
     * Hooked to init at 1000, after init_optimizations() (999) has registered
     * the Core module's filters, so the rebuilt rules reflect the saved
     * settings. A soft flush: .htaccess is left untouched.
     *
     * @since 2.3.3
     * @return void
     */
    public function maybe_flush_rewrite_rules() {
        if ( ! get_option( 'mbrpe_flush_rewrite_rules' ) ) {
            return;
        }

        delete_option( 'mbrpe_flush_rewrite_rules' );

        // The Core module is skipped inside page-builder editors, so make sure
        // the filter is in place whichever request picks the flag up.
        $core = $this->get_options( 'core' );
        if ( ! empty( $core['disable_random_content'] ) ) {
            add_filter( 'wp_enable_random_content_redirect', '__return_false', PHP_INT_MAX );
        }

        flush_rewrite_rules( false );
    }
    
    /**
     * Check if we're in Elementor editor mode
     */
    private function is_elementor_editor() {
        // Check if Elementor is in edit mode
        if ( ! empty( $_GET['elementor-preview'] ) ) {
            return true;
        }
        
        // Check if in Elementor editor
        if ( ! empty( $_GET['action'] ) && $_GET['action'] === 'elementor' ) {
            return true;
        }
        
        // Check using Elementor's own function if available
        if ( defined( 'ELEMENTOR_VERSION' ) && class_exists( '\Elementor\Plugin' ) ) {
            if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
                return true;
            }
            if ( \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Check if we're in any page builder editor
     */
    private function is_page_builder_editor() {
        // Beaver Builder
        if ( isset( $_GET['fl_builder'] ) ) {
            return true;
        }
        
        // Divi Builder
        if ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() ) {
            return true;
        }
        
        // Oxygen Builder
        if ( defined( 'SHOW_CT_BUILDER' ) ) {
            return true;
        }
        
        // Bricks Builder
        if ( ! empty( $_GET['bricks'] ) && $_GET['bricks'] === 'run' ) {
            return true;
        }
        
        // WPBakery Page Builder
        if ( function_exists( 'vc_is_inline' ) && vc_is_inline() ) {
            return true;
        }
        
        return false;
    }

    /**
     * The default options structure used on first install and by the
     * "Reset to Defaults" action.
     *
     * Every section the admin tabs read is seeded so templates never trip an
     * undefined-index notice, and so a reset returns the plugin to a known
     * clean state.
     *
     * @return array
     */
    public function default_options() {
        return array(
            'core'             => array(),
            'javascript'       => array(),
            'css'              => array(
                // Used CSS Mode B — off by default, like everything that
                // rewrites output. See class-used-css-mode-b.php.
                'modeb_enabled'    => false,
                'modeb_samples'    => MBRPE_Used_CSS_Mode_B::DEFAULT_SAMPLES,
                'modeb_safelist'   => '',
                'modeb_keep_sheets' => '',
                // content-visibility: auto — off by default. See
                // class-render-optimizations.php.
                'cv_enabled'        => false,
                'cv_selectors'      => MBRPE_Render_Optimizations::default_selectors(),
                'cv_skip'           => MBRPE_Render_Optimizations::DEFAULT_SKIP,
                'cv_height'         => MBRPE_Render_Optimizations::DEFAULT_HEIGHT,
            ),
            'fonts'            => array(
                // Font fallback metrics — off by default. See
                // class-font-fallback.php.
                'fallback_metrics'   => false,
                'fallback_rewrite'   => true,
                'fallback_overrides' => array(),
            ),
            'database'         => array(),
            'webp'             => array(),
            'woocommerce'      => array(),
            'image_dimensions' => array(),
            'orphaned_images'  => array(
                'restore_days'  => MBRPE_Orphaned_Images::DEFAULT_RESTORE_DAYS,
                'enabled_types' => array( 'images' ),
                'excluded_ids'  => array(),
            ),
            // v1.12.0 sections.
            'preloading'     => array(),
            'lazy_loading'   => array(),
            'server_headers' => array(),
            'modules'        => array(
                'preload_hoist'      => false,
                'max_preloads'       => 10,
                'fetchpriority_high' => '',
                'exclude'            => '',
            ),
            'cache'          => array(
                'enabled'             => false,
                'ttl'                 => 0,
                'gzip'                => true,
                'vary_mobile'         => false,
                'cache_404'           => false,
                'cache_feeds'         => false,
                'purge_all_on_edit'   => false,
                'debug_header'        => true,
                'signature'           => false,
                'proxy_revalidate'    => false,
                'cache_query_strings' => false,
                // Per-member copies for logged-in members (2.3.2). Off by default.
                'members'             => false,
                'exclude_uris'        => '',
                'exclude_cookies'     => '',
                'exclude_agents'      => '',
                'ignored_qs'          => '',
                'allowed_qs'          => '',
                // Persistent object cache (Memcached). Off by default.
                'memcached_enabled'   => false,
                'memcached_host'      => MBRPE_Object_Cache::DEFAULT_HOST,
                'memcached_port'      => MBRPE_Object_Cache::DEFAULT_PORT,
                // Cache preloading. Off by default.
                'preload_enabled'     => false,
                'preload_sitemap'     => '',
                'preload_pause'       => MBRPE_Page_Cache_Preload::DEFAULT_PAUSE,
                'preload_max'         => MBRPE_Page_Cache_Preload::DEFAULT_MAX,
            ),
            'rum'            => array(
                'enabled'            => false,
                'sample_mode'        => 'auto',
                'sample_rate'        => 100,
                'exclude_logged_in'  => true,
                'raw_retention_days' => 3,
                'agg_retention_days' => 60,
                'metrics'            => array( 'LCP', 'CLS', 'INP' ),
            ),
        );
    }

    /**
     * Plugin activation
     *
     * @param bool $network_wide Whether the plugin is being activated network-wide.
     */
    public function activate( $network_wide = false ) {
        // Network-wide activation on multisite
        if ( is_multisite() && $network_wide ) {
            MBRPE_Multisite::network_activate();
            return;
        }

        // Single-site (or per-site on multisite) activation
        $installed_version = get_option( 'mbrpe_version', false );
        
        if ( false === $installed_version ) {
            // First time installation
            $default_options = $this->default_options();

            add_option( 'mbrpe_options', $default_options );
            update_option( 'mbrpe_version', MBRPE_VERSION );

            // Create the orphaned-images staging table on fresh install.
            MBRPE_Orphaned_Images::create_table();

            // Create the RUM tables on fresh install.
            if ( class_exists( 'MBRPE_RUM' ) ) {
                MBRPE_RUM::create_tables();
            }
        } else {
            // An interrupted deactivation may leave static pages with obsolete plugin URLs.
            MBRPE_Page_Cache_Purge::purge_on_reactivation();
            update_option( 'mbrpe_version', MBRPE_VERSION );
        }
        
        // Restore the optional report schedule following reactivation.
        $digest = get_option( 'mbrpe_command_brand', array() )['schedule'] ?? 'off';
        if ( in_array( $digest, array( 'daily', 'weekly' ), true ) && ! wp_next_scheduled( MBRPE_Command_Centre::CRON ) ) {
            wp_schedule_event( time() + ( 'daily' === $digest ? DAY_IN_SECONDS : WEEK_IN_SECONDS ), $digest, MBRPE_Command_Centre::CRON );
        }

        // Schedule database cleanup if needed
        if ( ! wp_next_scheduled( 'mbrpe_database_cleanup' ) ) {
            wp_schedule_event( time(), 'weekly', 'mbrpe_database_cleanup' );
        }

        // Schedule daily orphan purge (cleans up expired staging rows).
        if ( ! wp_next_scheduled( 'mbrpe_orphan_purge' ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mbrpe_orphan_purge' );
        }

        MBRPE_Guardian::schedule();
        MBRPE_Media_Queue::schedule_daily();
        MBRPE_Audit::schedule();
        // Schedule the daily RUM aggregation cron.
        if ( class_exists( 'MBRPE_RUM' ) ) {
            MBRPE_RUM::schedule_cron();
        }

        // Schedule the hourly page-cache TTL sweep.
        if ( ! wp_next_scheduled( 'mbrpe_cache_expire' ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'mbrpe_cache_expire' );
        }
        
        // Flush rewrite rules
        flush_rewrite_rules();
        
        // Write WebP .htaccess rules if enabled.
        $existing_opts = get_option( 'mbrpe_options', array() );
        if ( ! empty( $existing_opts['webp']['htaccess_rules'] ) ) {
            MBRPE_WebP_Converter::add_htaccess_rules();
        }
        // Write AVIF .htaccess rules if enabled.
        if ( ! empty( $existing_opts['webp']['avif_enabled'] ) && ! empty( $existing_opts['webp']['htaccess_rules'] ) ) {
            MBRPE_AVIF_Converter::add_htaccess_rules();
        }
        // Write Server Headers .htaccess rules if enabled.
        if ( ! empty( $existing_opts['server_headers']['browser_cache'] ) ) {
            MBRPE_Server_Headers::instance()->ensure_rules();
        }
    }

    /**
     * Plugin deactivation
     *
     * @param bool $network_wide Whether the plugin is being deactivated network-wide.
     */
    public function deactivate( $network_wide = false ) {
        // Network-wide deactivation on multisite
        if ( is_multisite() && $network_wide ) {
            MBRPE_Multisite::network_deactivate();
            return;
        }

        // Clear scheduled events
        MBRPE_Cache_Intelligence::stop();
        MBRPE_Command_Centre::stop();
        MBRPE_DB_Manager::stop();
        MBRPE_Guardian::stop();
        MBRPE_Media_Queue::stop();
        delete_option( MBRPE_Server_Cron::WINDOW );
        MBRPE_Audit::stop();
        wp_clear_scheduled_hook( 'mbrpe_database_cleanup' );
        wp_clear_scheduled_hook( 'mbrpe_orphan_purge' );
        wp_clear_scheduled_hook( 'mbrpe_third_party_refresh' );
        if ( class_exists( 'MBRPE_RUM' ) ) {
            MBRPE_RUM::unschedule_cron();
        }

        // Clean up WebP files and .htaccess rules.
        MBRPE_WebP_Converter::cleanup_on_deactivation();
        // Clean up AVIF.
        MBRPE_AVIF_Converter::cleanup_on_deactivation();
        // Clean up server-header rules.
        MBRPE_Server_Headers::cleanup_on_deactivation();

        // Clear any cached combined-CSS bundles.
        MBRPE_CSS_Optimizations::purge_combine_cache();

        // ...and the cached used-CSS files, which were previously left behind
        // and would be served again on reactivation even if the site's CSS had
        // changed in the meantime.
        if ( class_exists( 'MBRPE_Used_CSS' ) ) {
            MBRPE_Used_CSS::purge_all();
        }

        // ...and the per-template Mode B cache, for the same reason.
        if ( class_exists( 'MBRPE_Used_CSS_Mode_B' ) ) {
            MBRPE_Used_CSS_Mode_B::purge_all();
        }

        // Page cache teardown. Leaving a live advanced-cache.php behind would
        // keep serving stale pages with no plugin left to purge them — the worst
        // failure mode this module has. Remove the drop-in, the rewrite rules
        // and every cached file.
        wp_clear_scheduled_hook( 'mbrpe_cache_expire' );
        if ( class_exists( 'MBRPE_Page_Cache_Preload' ) ) {
            MBRPE_Page_Cache_Preload::deactivate();
        }
        if ( class_exists( 'MBRPE_Page_Cache_Purge' ) ) {
            MBRPE_Page_Cache_Purge::purge_all( 'deactivation' );
        }
        if ( class_exists( 'MBRPE_Page_Cache_Rules' ) ) {
            MBRPE_Page_Cache_Rules::cleanup_on_deactivation();
        }
        if ( class_exists( 'MBRPE_Page_Cache_Dropin' ) ) {
            MBRPE_Page_Cache_Dropin::uninstall();
        }

        // Object cache: the same reasoning applies. A drop-in left behind would
        // carry on caching with nothing left to explain or switch it off.
        // Settings are kept, so reactivating and saving the Cache tab puts it
        // back. Only the main site's deactivation removes it on multisite.
        if ( class_exists( 'MBRPE_Object_Cache' ) && ( ! is_multisite() || is_main_site() ) ) {
            MBRPE_Object_Cache::uninstall();
        }

        // Rewritten stylesheets for font fallbacks.
        if ( class_exists( 'MBRPE_Font_Fallback' ) ) {
            MBRPE_Font_Fallback::purge_rewritten();
        }
        
        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
     * Get plugin options
     *
     * On multisite, respects network defaults and per-site overrides.
     *
     * @param string $section Optional section to retrieve.
     * @return array|mixed
     */
    public function get_options( $section = '' ) {
        if ( empty( $this->options ) ) {
            if ( is_multisite() && class_exists( 'MBRPE_Multisite' ) ) {
                $this->options = MBRPE_Multisite::get_effective_options();
            } else {
                $this->options = get_option( 'mbrpe_options', array() );
            }
        }
        
        $effective = MBRPE_Smart_Preview::overlay( $this->options );
        if ( ! empty( $section ) && isset( $effective[ $section ] ) ) {
            return $effective[ $section ];
        }

        return $effective;
    }

    /**
     * Update plugin options
     *
     * On multisite, also marks the site as having its own overrides.
     *
     * @param array $options Options to save.
     * @return bool
     */
    public function update_options( $options ) {
        $this->options = $options;

        // When a site admin saves settings on multisite, mark the site
        // as no longer using network defaults (it now has its own).
        if ( is_multisite() && ! is_network_admin() ) {
            update_option( 'mbrpe_using_network_defaults', false );
        }

        return update_option( 'mbrpe_options', $options );
    }
}

/**
 * Get main plugin instance
 *
 * @return MBRPE
 */
function mbrpe() {
    return MBRPE::instance();
}

// Initialize plugin
mbrpe();

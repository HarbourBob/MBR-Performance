<?php
/** Exact-path front-end overrides and classic WordPress dependency inspection. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Asset_Manager {
    const OPTION = 'mbrpe_asset_rules';
    const TAB = '?page=mbr-performance&tab=assets';
    const LIMIT = 100;
    const MAX_ASSETS = 300;
    private static $rule = array();
    private static $probe = '';
    private static $found = array();
    private static $preview = false;

    public static function switches() {
        return array(
            'javascript' => array(
                'defer_javascript' => __( 'Defer JavaScript', 'mbr-performance' ),
                'delay_javascript' => __( 'Delay listed scripts', 'mbr-performance' ),
                'move_scripts_footer' => __( 'Move scripts to the footer', 'mbr-performance' ),
                'minify_javascript' => __( 'Minify JavaScript', 'mbr-performance' ),
                'combine_javascript' => __( 'Combine JavaScript', 'mbr-performance' ),
            ),
            'css' => array(
                'async_css' => __( 'Load CSS asynchronously', 'mbr-performance' ),
                'minify_css' => __( 'Minify CSS', 'mbr-performance' ),
                'combine_css' => __( 'Combine CSS', 'mbr-performance' ),
            ),
        );
    }

    public static function rules() {
        return (array) get_option( self::OPTION, array() );
    }

    public static function url( $path ) {
        return self::TAB . '&asset_page=' . rawurlencode( $path );
    }

    /** List public WordPress pages on the editor screen without fetching their HTML. */
    public static function page_choices() {
        $home = home_url( '/' );
        $choices = array( $home => __( 'Homepage', 'mbr-performance' ) );
        $pages = get_pages( array(
            'post_status'  => 'publish',
            'hierarchical' => false,
            'sort_column'  => 'post_title,ID',
            'sort_order'   => 'ASC',
        ) );
        foreach ( (array) $pages as $page ) {
            if ( 'publish' !== $page->post_status || '' !== $page->post_password ) {
                continue;
            }
            $url = get_permalink( $page );
            if ( ! $url || isset( $choices[ $url ] ) ) {
                continue;
            }
            $path = MBRPE_Guardian_Scan::path( $url );
            if ( ! $path ) {
                continue;
            }
            $title = trim( wp_strip_all_tags( $page->post_title ) );
            $choices[ $url ] = ( '' === $title ? __( 'Untitled', 'mbr-performance' ) : $title ) . ' · ' . $path;
        }
        return $choices;
    }

    /** Skip query-driven routes, previews and editors. Tracking parameters do not change the page. */
    public static function request_path() {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true )
            || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_customize_preview() ) {
            return '';
        }
        $params = $_GET;
        unset( $params['mbrpe_smart'], $params['mbrpe_asset_scan'], $params['mbrpe_asset_preview'], $params['mbrpe_doctor'] );
        if ( $params ) {
            // The shared cache treats tracking links as the canonical page. Apply the same rules.
            $ignored = MBRPE_Page_Cache_Dropin::ignored_qs( mbrpe()->get_options( 'cache' ) );
            if ( '' !== MBRPE_Page_Cache::query_key_for( http_build_query( $params ), array( 'ignored_qs' => $ignored ) ) ) {
                return '';
            }
        }
        $path = explode( '?', wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0];
        return MBRPE_RUM_Fixes::page_url( $path ) ? $path : '';
    }

    /** Called after the normal builder exclusions. Resolve conditional tags only after WP_Query. */
    public static function init() {
        $path = self::request_path();
        if ( $path && ( MBRPE_Asset_Trial::active() || isset( $_GET['mbrpe_asset_scan'] ) || isset( $_GET['mbrpe_asset_preview'] ) || isset( self::rules()[ $path ] ) ) ) {
            add_action( 'wp', array( __CLASS__, 'start' ), 0 );
        } else {
            self::modules();
        }
    }

    private static function modules() {
        MBRPE_JavaScript_Optimizations::instance();
        MBRPE_CSS_Optimizations::instance();
    }

    public static function start() {
        $path = self::request_path();
        if ( $path && ! is_404() && ! is_feed() && ! is_preview() && ! is_embed() && ! is_search() ) {
            $token = $_GET['mbrpe_asset_scan'] ?? $_GET['mbrpe_asset_preview'] ?? '';
            $ticket = is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/D', $token ) ? get_transient( 'mbrpe_asset_' . $token ) : false;
            $valid = $ticket && ( $ticket['path'] ?? '' ) === $path;
            if ( $valid && isset( $_GET['mbrpe_asset_scan'] ) && 'scan' === $ticket['type'] ) {
                self::$probe = $token;
                add_action( 'wp_footer', array( __CLASS__, 'finish' ), PHP_INT_MAX );
                add_action( 'shutdown', array( __CLASS__, 'finish' ), 0 );
            } elseif ( $valid && isset( $_GET['mbrpe_asset_preview'] ) && 'preview' === $ticket['type']
                && MBRPE_Settings_History::allowed() && $ticket['user'] === get_current_user_id() ) {
                self::$preview = true;
                self::$rule = $ticket['rule'];
                add_action( 'wp_footer', array( __CLASS__, 'preview_bar' ), 9999 );
            } else {
                self::$rule = self::rules()[ $path ]['rule'] ?? array();
            }
            if ( MBRPE_Asset_Trial::active() ) {
                self::$rule = MBRPE_Asset_Trial::overlay( self::$rule );
            }
            if ( ! self::$probe && ! empty( self::$rule['generated'] ) && ! MBRPE_Asset_Trial::sensitive() ) {
                MBRPE_Critical_CSS::instance()->use_generated( self::$rule['generated'] );
            }
            if ( self::$probe || self::$preview ) {
                if ( ! defined( 'DONOTCACHEPAGE' ) ) {
                    define( 'DONOTCACHEPAGE', true );
                }
                add_filter( 'mbrpe_cache_is_cacheable', '__return_false' );
                nocache_headers();
            }
            foreach ( array( 'scripts', 'styles' ) as $kind ) {
                if ( self::$probe || ! empty( self::$rule[ $kind ] ) ) {
                    add_filter( 'print_' . $kind . '_array', static function ( $handles ) use ( $kind ) {
                        $registry = 'scripts' === $kind ? wp_scripts() : wp_styles();
                        return self::filter( $kind, $handles, $registry );
                    }, 5 );
                }
            }
        }
        self::modules();
    }

    public static function preview_bar() {
        echo '<div role="status" style="position:fixed;bottom:12px;left:12px;background:#152335;color:#fff;padding:12px 18px;border:2px solid #7bdcff;border-radius:6px;z-index:2147483647">'
            . esc_html__( 'MBR Performance · Private preview. Close this tab to return to your changes.', 'mbr-performance' ) . '</div>';
    }

    /** No writes to site options. Bundles cannot be filtered by individual handle after combining. */
    public static function options( $section, $options ) {
        $options = array_replace( (array) $options, self::$rule['overrides'][ $section ] ?? array() );
        if ( 'javascript' === $section && ( self::$probe || ! empty( self::$rule['scripts'] ) ) ) {
            $options['combine_javascript'] = false;
        }
        if ( 'css' === $section && self::skip_used_css() ) {
            $options['combine_css'] = false;
            $options['remove_unused_css'] = false;
        }
        return $options;
    }

    public static function skip_used_css() {
        return self::$probe || ! empty( self::$rule['styles'] );
    }

    /** Store only source paths and dependency names. No inline code, credentials or URL parameters. */
    public static function describe( $handle, $asset, $registry, $kind, $required, $weigh = false ) {
        $src = (string) $asset->src;
        if ( $src && '/' !== $src[0] && ! preg_match( '~^[a-z][a-z0-9+.-]*:~i', $src ) ) {
            $src = rtrim( $registry->base_url ?? home_url(), '/' ) . '/' . $src;
        }
        $parts = wp_parse_url( $src );
        $path = $parts['path'] ?? '';
        $host = strtolower( $parts['host'] ?? '' );
        $external = $host && strtolower( wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host;
        $file = ( $external ? $host : '' ) . $path;
        $reason = '';
        $owner = __( 'Site', 'mbr-performance' );
        if ( $external ) {
            $owner = $host;
        } elseif ( preg_match( '~/(plugins|themes|mu-plugins)/([^/]+)/~i', $path, $match ) ) {
            $owner = ( 'themes' === $match[1] ? __( 'Theme', 'mbr-performance' ) : __( 'Plugin', 'mbr-performance' ) ) . ' · ' . $match[2];
        } elseif ( preg_match( '~/(?:wp-includes|wp-admin)/~', $path ) ) {
            $owner = 'WordPress';
        }
        if ( ! $path || strlen( $file ) > 500 || ! in_array( strtolower( $parts['scheme'] ?? 'https' ), array( 'https', 'http' ), true ) ) {
            $reason = __( 'Inline or alias', 'mbr-performance' );
            $file = '';
        } elseif ( 'WordPress' === $owner || preg_match( '~^(?:wp-|jquery(?:-|$)|admin-bar$|mbrpe[-_]|mbr-performance|heartbeat$|woocommerce$|wc-(?:cart|checkout|add-to-cart))~i', $handle )
            || false !== strpos( $path, '/mbr-performance/' ) ) {
            $reason = __( 'Protected', 'mbr-performance' );
        } elseif ( $required ) {
            $reason = __( 'Required by', 'mbr-performance' ) . ' ' . implode( ', ', array_slice( $required, 0, 5 ) );
        }
        $bytes = null;
        if ( ( self::$probe || $weigh ) && $file && ! $external ) {
            $origin = rtrim( home_url( '/' ), '/' );
            $origin = substr( $origin, 0, strlen( $origin ) - strlen( (string) wp_parse_url( $origin, PHP_URL_PATH ) ) );
            $local = MBRPE_CSS_Optimizations::url_to_path( $origin . $path, array( 'js', 'mjs', 'css' ) );
            if ( $local ) {
                $bytes = @filesize( $local );
            }
        }
        $extra = $asset->extra ?? array();
        return array(
            'file' => $file, 'owner' => $owner, 'bytes' => $bytes, 'reason' => $reason,
            'inline' => ! empty( $extra['before'] ) || ! empty( $extra['after'] ) || ! empty( $extra['data'] ),
            'deps' => array_slice( (array) $asset->deps, 0, 15 ),
            'signature' => hash( 'sha256', $kind . '|' . $handle . '|' . $file ),
        );
    }

    /** Use the resolved print list plus all queued roots, including pending footer dependencies. */
    public static function filter( $kind, $handles, $registry ) {
        $pending = array_merge( $handles, (array) $registry->queue );
        $seen = $required = array();
        while ( $pending ) {
            $name = explode( '?', (string) array_pop( $pending ), 2 )[0];
            if ( isset( $seen[ $name ] ) || ! isset( $registry->registered[ $name ] ) ) {
                continue;
            }
            $seen[ $name ] = true;
            foreach ( (array) $registry->registered[ $name ]->deps as $dep ) {
                $required[ $dep ][] = $name;
                $pending[] = $dep;
            }
        }
        $keep = array();
        foreach ( $handles as $handle ) {
            $expected = self::$rule[ $kind ][ $handle ] ?? '';
            if ( ( ! self::$probe && ! $expected ) || ! isset( $registry->registered[ $handle ] )
                || ! preg_match( '/^[a-zA-Z0-9_.:@\/-]{1,160}$/D', $handle ) ) {
                $keep[] = $handle;
                continue;
            }
            $item = self::describe( $handle, $registry->registered[ $handle ], $registry, $kind, $required[ $handle ] ?? array() );
            if ( self::$probe && count( self::$found[ $kind ] ?? array() ) < self::MAX_ASSETS ) {
                self::$found[ $kind ][ $handle ] = $item;
            }
            if ( self::$probe || $item['reason'] || $item['signature'] !== $expected
                || ( isset( self::$rule['guarded'][ $kind ][ $handle ] ) && MBRPE_Asset_Trial::blocked( $handle, $item ) ) ) {
                $keep[] = $handle;
            } elseif ( isset( self::$rule['guarded'][ $kind ][ $handle ] ) ) {
                MBRPE_Asset_Trial::record( $kind, $handle );
            }
        }
        return $keep;
    }

    public static function finish() {
        if ( self::$probe && did_action( 'wp_head' ) ) {
            set_transient( 'mbrpe_inventory_' . self::$probe, array( 'items' => self::$found ), 60 );
            self::$probe = '';
        }
    }

    private static function inventory_key( $path ) {
        return 'mbrpe_assets_' . get_current_user_id() . '_' . md5( $path );
    }

    /** Request the normal public template with a short-lived ticket. No admin cookies travel. */
    public static function scan( $path ) {
        $url = MBRPE_RUM_Fixes::page_url( $path );
        if ( ! $url || MBRPE_Guardian_Scan::path( $path ) !== $path ) {
            return 'invalid';
        }
        $token = str_replace( '-', '', wp_generate_uuid4() );
        $ticket = 'mbrpe_asset_' . $token;
        $result = 'mbrpe_inventory_' . $token;
        set_transient( $ticket, array( 'type' => 'scan', 'path' => $path ), 90 );
        $response = wp_safe_remote_get( add_query_arg( 'mbrpe_asset_scan', $token, $url ), array(
            'timeout' => 12, 'redirection' => 0, 'cookies' => array(), 'limit_response_size' => 2097152,
            'headers' => array( 'Cache-Control' => 'no-cache', 'Accept' => 'text/html' ),
        ) );
        $inventory = get_transient( $result );
        delete_transient( $ticket );
        delete_transient( $result );
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! isset( $inventory['items'] ) ) {
            delete_transient( self::inventory_key( $path ) );
            return 'failed';
        }
        $inventory['time'] = time();
        $inventory['id'] = $token;
        set_transient( self::inventory_key( $path ), $inventory, 20 * MINUTE_IN_SECONDS );
        return 'scanned';
    }

    /** Only accept handles from this user's scan or a rule already saved on this path. */
    public static function proposal( $input, $current, $inventory ) {
        $rule = array_intersect_key( (array) $current, array( 'generated' => true ) );
        foreach ( self::switches() as $section => $fields ) {
            foreach ( $fields as $key => $label ) {
                $value = $input['toggle'][ $key ] ?? null;
                if ( ! in_array( $value, array( 'inherit', 'on', 'off' ), true ) ) {
                    return false;
                }
                if ( 'inherit' !== $value ) {
                    $rule['overrides'][ $section ][ $key ] = 'on' === $value;
                }
            }
        }
        foreach ( array( 'scripts', 'styles' ) as $kind ) {
            $choices = $input[ $kind ] ?? array();
            if ( ! is_array( $choices ) || count( $choices ) > self::MAX_ASSETS ) {
                return false;
            }
            foreach ( $choices as $handle ) {
                if ( ! is_string( $handle ) ) {
                    return false;
                }
                $item = $inventory['items'][ $kind ][ $handle ] ?? null;
                if ( $item && ! $item['reason'] ) {
                    $rule[ $kind ][ $handle ] = $item['signature'];
                } elseif ( ! $item && isset( $current[ $kind ][ $handle ] ) ) {
                    $rule[ $kind ][ $handle ] = $current[ $kind ][ $handle ];
                } else {
                    return false;
                }
            }
        }
        foreach ( $current['guarded'] ?? array() as $kind => $handles ) {
            $keep = array_intersect_key( $handles, $rule[ $kind ] ?? array() );
            if ( $keep ) { $rule['guarded'][ $kind ] = $keep; }
        }
        return $rule;
    }

    private static function revision( $entry ) {
        return hash( 'sha256', serialize( $entry ) );
    }

    public static function handle() {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! MBRPE_Settings_History::allowed() ) {
            wp_die( esc_html__( 'You cannot edit page rules.', 'mbr-performance' ) );
        }
        check_admin_referer( 'mbrpe_assets_' . get_current_blog_id(), 'assets_nonce' );
        $input = wp_unslash( $_POST );
        $path = is_string( $input['path'] ?? null ) ? MBRPE_Guardian_Scan::path( $input['path'] ) : '';
        $job = $input['job'] ?? '';
        // The native dropdown also works without JavaScript. Never retarget a rule edit.
        if ( 'scan' === $job && ! empty( $input['chosen_page'] ) ) {
            $path = is_string( $input['chosen_page'] ) ? MBRPE_Guardian_Scan::path( $input['chosen_page'] ) : '';
        }
        $status = 'invalid';
        if ( $path && 'scan' === $job ) {
            $status = self::scan( $path );
        } elseif ( $path && in_array( $job, array( 'save', 'preview', 'reset', 'undo' ), true ) ) {
            $rules = self::rules();
            $entry = $rules[ $path ] ?? array();
            $current = $entry['rule'] ?? array();
            $inventory = get_transient( self::inventory_key( $path ) );
            if ( self::revision( $entry ) !== ( $input['revision'] ?? '' )
                || ( $input['inventory'] ?? '' ) !== ( $inventory['id'] ?? '' ) || empty( $input['complete'] ) ) {
                $status = 'expired';
            } else {
                if ( 'reset' === $job ) {
                    $rule = array();
                } elseif ( 'undo' === $job ) {
                    $rule = $entry['previous'] ?? false;
                } else {
                    $rule = self::proposal( $input, $current, $inventory );
                }
                if ( false === $rule ) {
                    $status = 'expired';
                } elseif ( 'preview' === $job ) {
                    $token = str_replace( '-', '', wp_generate_uuid4() );
                    set_transient( 'mbrpe_asset_' . $token, array(
                        'type' => 'preview', 'path' => $path, 'user' => get_current_user_id(), 'rule' => $rule,
                    ), 5 * MINUTE_IN_SECONDS );
                    wp_safe_redirect( add_query_arg( 'mbrpe_asset_preview', $token, MBRPE_RUM_Fixes::page_url( $path ) ) );
                    exit;
                } elseif ( $rule === $current ) {
                    $status = 'unchanged';
                } elseif ( ! $entry && count( $rules ) >= self::LIMIT ) {
                    $status = 'limit';
                } else {
                    if ( $rule ) {
                        $rules[ $path ] = array( 'rule' => $rule, 'previous' => $current, 'time' => time() );
                    } else {
                        unset( $rules[ $path ] );
                    }
                    if ( update_option( self::OPTION, $rules, false ) ) {
                        MBRPE_Page_Cache_Purge::purge_url( MBRPE_RUM_Fixes::page_url( $path ) );
                        $status = $rule ? 'saved' : 'cleared';
                    } else {
                        $status = 'error';
                    }
                }
            }
        }
        wp_safe_redirect( admin_url( 'admin.php' . ( $path ? self::url( $path ) : self::TAB ) . '&assets_status=' . $status ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You cannot view page rules.', 'mbr-performance' ) );
        }
        $editable = MBRPE_Settings_History::allowed();
        $rules = self::rules();
        $path = is_string( $_GET['asset_page'] ?? null ) ? MBRPE_Guardian_Scan::path( wp_unslash( $_GET['asset_page'] ) ) : '';
        $path = $path ?: MBRPE_Guardian_Scan::path( '/' );
        $entry = $rules[ $path ] ?? array();
        $current = $entry['rule'] ?? array();
        $inventory = get_transient( self::inventory_key( $path ) );
        $site = mbrpe()->get_options();
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/assets.php';
    }
}

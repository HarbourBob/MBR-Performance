<?php
/** Request-only overlay and WordPress evidence for the CSS & JavaScript tools. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Asset_Trial {
    private static $token = '';
    private static $ticket = array();
    private static $effects = array();

    public static function open( $token, $path ) {
        $ticket = get_transient( 'mbrpe_al_visit_' . $token );
        if ( ! $ticket || $ticket['path'] !== $path || $ticket['user'] !== get_current_user_id() ) { return; }
        self::$ticket = $ticket;
        self::$token = $token;
        add_action( 'wp_head', static function () {
            echo '<script>window.__mbrCounts={js:0,failed:0};addEventListener("error",function(e){window.__mbrCounts[e.target===window?"js":"failed"]++},true);addEventListener("unhandledrejection",function(){window.__mbrCounts.js++})</script>';
        }, -9999 );
    }

    public static function active() {
        return self::$token && MBRPE_Smart_Preview::active();
    }

    public static function overlay( $rule ) {
        add_action( 'wp_footer', array( __CLASS__, 'finish' ), PHP_INT_MAX );
        if ( 'css' === self::$ticket['mode'] ) { unset( $rule['generated'] ); }
        return self::$ticket['rule'] ?? $rule;
    }

    public static function record( $kind, $handle ) {
        if ( self::active() ) { self::$effects[ $kind ][ $handle ] = true; }
    }

    public static function sensitive() {
        return ( function_exists( 'is_checkout' ) && is_checkout() )
            || ( function_exists( 'is_cart' ) && is_cart() )
            || ( function_exists( 'is_account_page' ) && is_account_page() )
            || preg_match( '~/(cart|checkout|my-account|order-pay|order-received)(/|$)~i', MBRPE_Asset_Manager::request_path() );
    }

    /** Recheck even on subsequent live requests, including dynamic checkout routes. */
    public static function blocked( $handle, $item ) {
        return $item['inline'] || self::sensitive() || '/' !== substr( $item['file'], 0, 1 )
            || preg_match( '~woocommerce|(?:^|[/ ._-])(?:wc|woo|stripe|paypal|payment|cart|checkout|captcha|recaptcha|consent|cookie|login|nonce|elementor-frontend|elementor-pro-frontend)(?:[./ _-]|$)~i', $handle . ' ' . $item['file'] );
    }

    public static function stamp( $href ) {
        $path = wp_parse_url( $href, PHP_URL_PATH );
        $home = wp_parse_url( home_url() );
        $host = wp_parse_url( $href, PHP_URL_HOST );
        if ( ! $path || ( $host && $host !== $home['host'] ) ) { return ''; }
        $origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
        $file = MBRPE_CSS_Optimizations::url_to_path( $origin . $path, array( 'css' ) );
        return $file ? hash( 'sha256', $path . '|' . @filesize( $file ) . '|' . @filemtime( $file ) ) : '';
    }

    /** Include queued roots and their edges even when dependency resolution failed. */
    public static function inventory( $kind, $registry ) {
        $pending = array_merge( (array) $registry->queue, (array) $registry->done );
        $seen = $required = $items = array();
        while ( $pending && count( $seen ) < MBRPE_Asset_Manager::MAX_ASSETS ) {
            $name = explode( '?', (string) array_pop( $pending ), 2 )[0];
            if ( isset( $seen[ $name ] ) || ! isset( $registry->registered[ $name ] )
                || ! preg_match( '~^[a-zA-Z0-9_.:@/-]{1,160}$~D', $name ) ) { continue; }
            $seen[ $name ] = true;
            foreach ( (array) $registry->registered[ $name ]->deps as $dep ) {
                $required[ $dep ][] = $name;
                $pending[] = $dep;
            }
        }
        foreach ( $seen as $name => $_ ) {
            $asset = $registry->registered[ $name ];
            $item = MBRPE_Asset_Manager::describe( $name, $asset, $registry, $kind, $required[ $name ] ?? array(), true );
            $item['printed'] = in_array( $name, $registry->done, true );
            if ( ! $item['reason'] ) {
                if ( $pending || ! $item['printed'] ) {
                    $item['reason'] = 'Incomplete queue or not printed';
                } elseif ( self::blocked( $name, $item ) ) {
                    $item['reason'] = $item['inline'] ? 'Has inline code' : 'Protected feature, page or external file';
                }
            }
            if ( 'styles' === $kind && ! $item['reason'] ) {
                $item['stamp'] = self::stamp( $item['file'] );
            }
            $items[ $name ] = $item;
        }
        return $items;
    }

    public static function finish() {
        if ( ! self::active() || ! did_action( 'wp_head' ) || is_404() || is_preview() || is_search() || is_feed() || is_embed() ) { return; }
        if ( is_singular() ) {
            $post = get_queried_object();
            if ( ! $post || ! is_post_publicly_viewable( $post ) || $post->post_password ) { return; }
        }
        $proof = array( 'effects' => self::$effects );
        if ( in_array( self::$ticket['mode'], array( 'scan', 'css' ), true ) ) {
            $proof['scripts'] = self::inventory( 'scripts', wp_scripts() );
            $proof['styles'] = self::inventory( 'styles', wp_styles() );
        }
        set_transient( 'mbrpe_al_proof_' . self::$token, $proof, 600 );
    }
}


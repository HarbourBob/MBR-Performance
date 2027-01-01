<?php
/** Request-local rule application. Only private simulations can omit arbitrary static resources. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Third_Front {
    private static $draft = array();
    private static $token = '';
    private static $active = array();
    private static $hits = 0;

    public static function preview( $draft, $token ) {
        self::$draft = $draft;
        self::$token = $token;
    }

    public static function start() {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! class_exists( 'WP_HTML_Tag_Processor' )
            || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || is_feed() || is_embed() || is_preview() || is_404() || is_search()
            || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DONOTOPTIMIZE' ) && DONOTOPTIMIZE ) ) { return; }
        $path = explode( '?', wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0];
        if ( ! MBRPE_RUM_Fixes::page_url( $path ) || preg_match( '~/(?:cart|checkout|my-account|order-pay|order-received|account|login|payment|wp-admin)(?:/|$)~i', rawurldecode( $path ) )
            || isset( $_GET['wc-ajax'] ) || isset( $_GET['add-to-cart'] ) || isset( $_GET['customize_changeset_uuid'] )
            || is_customize_preview() || ( is_singular() && post_password_required() ) ) { return; }
        foreach ( array( 'is_cart','is_checkout','is_account_page','is_wc_endpoint_url' ) as $check ) {
            if ( function_exists( $check ) && $check() ) { return; }
        }
        if ( ! apply_filters( 'mbrpe_third_allow_page', true, $path ) ) { return; }
        $rules = self::$draft['rules'] ?? MBRPE_Third_Party::rules();
        foreach ( $rules as $kind=>$group ) {
            foreach ( $group as $key=>$rule ) {
                if ( MBRPE_Third_Party::applies( $rule, $path ) ) { self::$active[ $kind ][ $key ] = $rule; }
            }
        }
        if ( self::$active ) {
            add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 1 );
            if ( ! empty( self::$active['scripts'] ) ) { add_filter( 'script_loader_tag', array( __CLASS__, 'script' ), 999, 3 ); }
        }
        if ( ! empty( self::$active['embeds'] ) || ! empty( self::$draft['block'] ) ) {
            add_action( 'template_redirect', array( __CLASS__, 'buffer' ), 0 );
        }
    }

    public static function enqueue() {
        wp_enqueue_script( 'mbrpe-third-runtime', MBRPE_PLUGIN_URL . 'assets/js/third-runtime.js', array(), MBRPE_VERSION, false );
    }

    public static function buffer() {
        ob_start( array( __CLASS__, 'rewrite' ) );
    }

    private static function hit( $kind, $key ) {
        if ( ! self::$token ) { return; }
        if ( 'block' === $kind || ( $kind === self::$draft['kind'] && $key === self::$draft['key'] ) ) {
            ++self::$hits;
        }
    }

    public static function save_hits() {
        if ( self::$token && self::$hits ) {
            set_transient( 'mbrpe_third_hit_' . self::$token, self::$hits, 600 );
        }
    }

    private static function managed( $tags ) {
        foreach ( array( 'data-src','data-cookieconsent','data-cookieblock-src','data-consent','data-cmplz-src','data-category','data-service','data-mbr-src','data-mbr-frame','data-mbr-third-src','srcdoc','data-cfasync' ) as $attr ) {
            if ( null !== $tags->get_attribute( $attr ) ) { return true; }
        }
        return MBRPE_Third_Party::protected_url( $tags->get_attribute( 'id' ) . ' ' . $tags->get_attribute( 'class' ) );
    }

    /** Leave complex tags, dependency chains and inline initialisers in the hands of WordPress. */
    public static function script( $tag, $handle, $src ) {
        $r = MBRPE_Third_Insights::resource( $src );
        if ( ! $r || empty( self::$active['scripts'][ $r['url'] ] ) || MBRPE_Third_Party::protected_url( $handle . ' ' . $src )
            || ! preg_match( '~^\s*<script\b[^>]*>\s*</script>\s*$~iD', $tag ) ) { return $tag; }
        $scripts = wp_scripts();
        $item = $scripts->registered[ $handle ] ?? null;
        if ( ! $item || ! empty( $item->extra['before'] ) || ! empty( $item->extra['after'] ) || ! empty( $item->extra['data'] ) ) { return $tag; }
        foreach ( $scripts->registered as $other ) {
            if ( in_array( $handle, (array) $other->deps, true ) ) { return $tag; }
        }
        $p = new WP_HTML_Tag_Processor( $tag );
        if ( ! $p->next_tag( 'SCRIPT' ) || self::managed( $p ) || null !== $p->get_attribute( 'nomodule' )
            || ! in_array( strtolower( (string) $p->get_attribute( 'type' ) ), array( '','text/javascript','application/javascript' ), true ) ) { return $tag; }
        $actual = $p->get_attribute( 'src' );
        if ( MBRPE_Third_Insights::resource( $actual ) !== $r || MBRPE_Third_Party::protected_url( $actual )
            || ! apply_filters( 'mbrpe_third_allow_script', true, $handle, $actual ) ) { return $tag; }
        $rule = self::$active['scripts'][ $r['url'] ];
        self::hit( 'scripts', $r['url'] );
        if ( 'off' === $rule['mode'] ) { return ''; }
        $p->set_attribute( 'type', 'mbr-third' );
        $p->set_attribute( 'data-mbr-third-src', $actual );
        $p->set_attribute( 'data-mbr-trigger', $rule['mode'] );
        $p->set_attribute( 'data-mbr-seconds', (string) $rule['seconds'] );
        $p->remove_attribute( 'src' );
        return $p->get_updated_html();
    }

    public static function rewrite( $html ) {
        if ( false === stripos( $html, '<html' ) || false === stripos( $html, '</body' ) ) { return $html; }
        $blocked = self::$draft['block'] ?? array();
        $p = new WP_HTML_Tag_Processor( $html );
        while ( $p->next_tag() ) {
            $tag = $p->get_tag();
            if ( ! in_array( $tag, array( 'SCRIPT','LINK','IMG','SOURCE','VIDEO','AUDIO','IFRAME','EMBED','TRACK' ), true ) ) { continue; }
            if ( $blocked ) {
                foreach ( array( 'src','href','poster','data-mbr-third-src','data-mbr-src','data-src','data-mbr-frame' ) as $attr ) {
                    $r = MBRPE_Third_Insights::resource( $p->get_attribute( $attr ) );
                    if ( ! $r || ! in_array( $r['host'], $blocked, true ) ) { continue; }
                    $p->remove_attribute( $attr );
                    if ( 'SCRIPT' === $tag ) { $p->set_attribute( 'type','mbr-omitted' ); }
                    self::hit( 'block', $r['host'] );
                }
                foreach ( array( 'srcset','imagesrcset' ) as $attr ) {
                    $set = $p->get_attribute( $attr );
                    if ( ! is_string( $set ) ) { continue; }
                    foreach ( explode( ',', $set ) as $candidate ) {
                        $r = MBRPE_Third_Insights::resource( preg_split( '/\s+/', trim( $candidate ) )[0] );
                        if ( $r && in_array( $r['host'], $blocked, true ) ) {
                            $p->remove_attribute( $attr );
                            self::hit( 'block', $r['host'] );
                            break;
                        }
                    }
                }
            }
            if ( 'IFRAME' !== $tag || self::managed( $p ) ) { continue; }
            $src = $p->get_attribute( 'src' );
            $r = MBRPE_Third_Insights::resource( $src );
            if ( ! $r || empty( self::$active['embeds'][ $r['host'] ] ) || MBRPE_Third_Party::protected_url( $src )
                || ! apply_filters( 'mbrpe_third_allow_embed', true, $src ) ) { continue; }
            $rule = self::$active['embeds'][ $r['host'] ];
            $rule['image'] = $rule['thumbnail'] ? MBRPE_Third_Party::thumbnail( $rule['thumbnail'] ) : '';
            $p->set_attribute( 'data-mbr-frame', $src );
            $p->set_attribute( 'data-mbr-options', wp_json_encode( array_intersect_key( $rule, array_flip( array( 'button','color','message','image' ) ) ) ) );
            $p->remove_attribute( 'src' );
            $p->set_attribute( 'hidden', true );
            self::hit( 'embeds', $r['host'] );
        }
        self::save_hits();
        return $p->get_updated_html();
    }
}


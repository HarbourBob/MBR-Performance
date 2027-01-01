<?php
/** Temporary request-only options for anonymous measurements and private visual previews. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Smart_Preview {
    const LIFETIME = 600;
    private static $changes = array();
    private static $site = 0;

    public static function issue( $paths, $keys, $visual, $lab = '', $third = array() ) {
        $token = str_replace( '-', '', wp_generate_uuid4() );
        $value = array(
            'paths' => $paths, 'keys' => $keys, 'revision' => MBRPE_Smart::revision(),
            'user' => $visual ? get_current_user_id() : 0, 'lab' => $lab, 'third' => $third,
            'expires' => time() + ( $visual ? self::LIFETIME : 60 ),
        );
        return set_transient( 'mbrpe_trial_' . $token, $value, $visual ? self::LIFETIME : 60 ) ? $token : '';
    }

    public static function revoke( $token ) {
        if ( $token ) { delete_transient( 'mbrpe_trial_' . $token ); }
    }

    public static function measure( $path, $keys ) {
        $token = self::issue( array( $path ), $keys, false );
        if ( ! $token ) {
            return array( 'error' => __( 'Could not start a private test.', 'mbr-performance' ) );
        }
        try {
            return MBRPE_Smart_Analysis::measure( $path, $token );
        } finally {
            self::revoke( $token );
        }
    }

    public static function valid( $ticket, $token, $path ) {
        if ( ! $ticket || $ticket['expires'] <= time() || ! in_array( $path, $ticket['paths'], true )
            || $ticket['revision'] !== MBRPE_Smart::revision()
            || array_diff( $ticket['keys'], array_keys( MBRPE_Smart_Analysis::catalog() ) ) ) {
            return false;
        }
        if ( $ticket['user'] ) {
            if ( $ticket['user'] !== get_current_user_id() ) { return false; }
            if ( ! empty( $ticket['lab'] ) ) {
                return MBRPE_Lab::valid_preview( $ticket, $path );
            }
            return MBRPE_Smart::allowed();
        }
        return ! get_current_user_id() && hash_equals( $token, (string) ( $_SERVER['HTTP_X_MBR_TEST'] ?? '' ) );
    }

    public static function activate() {
        $token = $_GET['mbrpe_smart'] ?? '';
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET'
            || ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/D', $token ) || count( $_GET ) !== 1 ) {
            return;
        }
        $ticket = get_transient( 'mbrpe_trial_' . $token );
        $path = explode( '?', wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0];
        if ( ! self::valid( $ticket, $token, $path ) || headers_sent() ) {
            return;
        }
        if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
        add_filter( 'mbrpe_cache_is_cacheable', '__return_false' );
        self::$changes = $ticket['keys'];
        self::$site = get_current_blog_id();
        nocache_headers();
        header( 'Referrer-Policy: no-referrer' );
        header( 'X-Robots-Tag: noindex, nofollow' );
        if ( ! empty( $ticket['lab'] ) ) {
            if ( 'vitals' === $ticket['lab'] ) {
                MBRPE_Vitals_Test::observe( $token, $ticket );
            }
            if ( 'third' === $ticket['lab'] ) {
                MBRPE_Third_Front::preview( $ticket['third'], $token );
                add_action( 'shutdown', array( 'MBRPE_Third_Front', 'save_hits' ), 0 );
            }
            if ( 'current' === $ticket['lab'] ) {
                MBRPE_Asset_Trial::open( $token, $path );
            }
            if ( 'current' === $ticket['lab'] && isset( $_SERVER['HTTP_X_MBR_PROFILE'] ) ) {
                MBRPE_Server_Probe::begin( $token,$path );
            }
            add_filter( 'show_admin_bar', '__return_false' );
            add_action( 'wp_head', static function () use ( $token ) {
                if ( is_404() || is_preview() || is_search() || is_feed() || is_embed() ) { return; }
                if ( is_singular() ) {
                    $post = get_queried_object();
                    if ( ! $post || ! is_post_publicly_viewable( $post ) || $post->post_password ) { return; }
                }
                echo '<meta name="mbrpe-lab" content="' . esc_attr( $token ) . '">';
                echo '<script>if(window.performance && performance.setResourceTimingBufferSize){performance.setResourceTimingBufferSize(1500)}</script>';
            }, 0 );
        } elseif ( $ticket['user'] ) {
            add_action( 'wp_footer', array( __CLASS__, 'banner' ), 9999 );
        } else {
            header( 'X-MBR-Preview: ' . $token );
        }
    }

    public static function active() {
        return self::$site && self::$site === get_current_blog_id();
    }

    public static function overlay( $options ) {
        if ( self::$changes && self::active() ) {
            foreach ( self::$changes as $key ) {
                list( $section, $field ) = explode( '.', $key );
                $options[ $section ][ $field ] = true;
            }
        }
        return $options;
    }

    public static function banner() {
        echo '<div role="status" style="position:fixed;left:12px;bottom:12px;max-width:90%;padding:12px 16px;background:#132734;color:white;border:2px solid #79d7ff;border-radius:8px;z-index:2147483647">'
            . esc_html__( 'MBR · Private preview on this page only. Close this tab to return to your comparison.', 'mbr-performance' ) . '</div>';
    }
}

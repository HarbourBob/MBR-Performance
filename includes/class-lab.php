<?php
/** Signed-in browser measurements. No scan is started by rendering a screen. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Lab {
    const TABS = array( 'lab', 'lab-waterfall', 'lab-lcp', 'lab-shifts', 'lab-compare', 'lab-history' );

    public static function url( $path, $paired = false ) {
        return '?page=mbr-performance&tab=lab&lab_path=' . rawurlencode( $path ) . ( $paired ? '&paired=1' : '' );
    }

    public static function valid_preview( $ticket, $path ) {
        if ( ! current_user_can( 'manage_options' ) ) { return false; }
        if ( 'vitals' === $ticket['lab'] ) {
            return empty( $ticket['keys'] ) || ( MBRPE_Smart::allowed() && 1 === count( $ticket['keys'] )
                && in_array( $ticket['keys'][0], MBRPE_Vitals_Test::KEYS, true ) );
        }
        if ( 'third' === $ticket['lab'] ) {
            return empty( $ticket['keys'] ) && ! empty( $ticket['third'] )
                && ( ! empty( $ticket['third']['block'] ) || MBRPE_Smart::allowed() );
        }
        if ( 'current' === $ticket['lab'] ) { return empty( $ticket['keys'] ); }
        $state = MBRPE_Smart::state();
        return 'compare' === ( $state['step'] ?? '' ) && $ticket['lab'] === $state['id']
            && isset( $state['pages'][ $path ] ) && $state['keys'] === $ticket['keys']
            && MBRPE_Smart::live( $state );
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $state = MBRPE_Smart::state();
        $paired = 'compare' === ( $state['step'] ?? '' ) && MBRPE_Smart::live( $state );
        $paths = $paired ? array_keys( $state['pages'] ) : array();
        $selected = is_string( $_GET['lab_path'] ?? null ) ? MBRPE_Guardian_Scan::path( wp_unslash( $_GET['lab_path'] ) ) : '';
        $selected = $selected ?: ( $paths[0] ?? MBRPE_Guardian_Scan::path( '/' ) );
        $choices = MBRPE_Asset_Manager::page_choices();
        $config = array(
            'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'mbrpe_lab_' . get_current_blog_id() ),
            'tab' => $tab, 'paths' => $paths, 'session' => $paired ? $state['id'] : '',
            'history' => array_values( MBRPE_Lab_History::index() ),
        );
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/lab.php';
    }

    /** Store the names of enabled switches, never arbitrary option values or credentials. */
    private static function settings( $path, $changes ) {
        $options = mbrpe()->get_options();
        foreach ( $changes as $key ) {
            list( $section, $field ) = explode( '.', $key );
            $options[ $section ][ $field ] = true;
        }
        $rule = MBRPE_Asset_Manager::rules()[ $path ]['rule'] ?? array();
        foreach ( $rule['overrides'] ?? array() as $section => $overrides ) {
            $options[ $section ] = array_replace( $options[ $section ] ?? array(), $overrides );
        }
        if ( ! empty( $rule['scripts'] ) ) { $options['javascript']['combine_javascript'] = false; }
        if ( ! empty( $rule['styles'] ) ) {
            $options['css']['combine_css'] = false;
            $options['css']['remove_unused_css'] = false;
        }
        $enabled = array();
        foreach ( array( 'core','javascript','css','fonts','preloading','lazy_loading','image_dimensions','webp','cache','server_headers','woocommerce' ) as $section ) {
            foreach ( (array) ( $options[ $section ] ?? array() ) as $field => $value ) {
                if ( in_array( $value, array( true, 1, '1' ), true ) && preg_match( '/^[a-z0-9_]+$/i', $field ) ) {
                    $enabled[] = $section . '.' . $field;
                }
            }
        }
        foreach ( array( 'scripts', 'styles' ) as $kind ) {
            if ( ! empty( $rule[ $kind ] ) ) { $enabled[] = 'Page rule · ' . count( $rule[ $kind ] ) . ' ' . $kind . ' excluded'; }
        }
        sort( $enabled );
        return $enabled;
    }

    private static function begin( $input ) {
        $path = is_string( $input['path'] ?? null ) ? MBRPE_Guardian_Scan::path( $input['path'] ) : '';
        $view = $input['viewport'] ?? '';
        $runs = is_scalar( $input['runs'] ?? null ) && in_array( (string) $input['runs'], array( '1', '3', '5' ), true ) ? (int) $input['runs'] : 0;
        if ( ! $path || ! in_array( $view, array( 'desktop', 'mobile' ), true ) || ! $runs ) {
            throw new RuntimeException( __( 'Choose a viewport and a public page on this site without a query string.', 'mbr-performance' ) );
        }
        $variants = array( 'current' => array() );
        $third = array();
        if ( isset( $input['third'] ) ) {
            $third = MBRPE_Third_Party::draft( $input['third'], $path );
            $variants['third'] = array();
        } elseif ( ! empty( $input['paired'] ) ) {
            $state = MBRPE_Smart::state();
            if ( 'compare' !== ( $state['step'] ?? '' ) || $state['id'] !== ( $input['session'] ?? '' )
                || ! isset( $state['pages'][ $path ] ) || ! MBRPE_Smart::live( $state ) ) {
                throw new RuntimeException( __( 'Reopen Smart Optimisation and privately test the changes for this page first.', 'mbr-performance' ) );
            }
            $variants[ $state['id'] ] = $state['keys'];
        }
        $id = str_replace( '-', '', wp_generate_uuid4() );
        $job = array(
            'id' => $id, 'user' => get_current_user_id(), 'time' => time(), 'path' => $path, 'viewport' => $view,
            'runs' => $runs, 'tokens' => array(), 'settings' => array(), 'changes' => array(),
        );
        if ( $third ) {
            $job['third'] = $third;
            $job['revision'] = MBRPE_Smart::revision();
        }
        $urls = array();
        foreach ( $variants as $mode => $keys ) {
            $token = MBRPE_Smart_Preview::issue( array( $path ), $keys, true, $mode, 'third' === $mode ? $third : array() );
            if ( ! $token ) { self::clear( $job ); throw new RuntimeException( __( 'Unable to create the private test.', 'mbr-performance' ) ); }
            $job['tokens'][] = $token;
            $job['settings'][] = self::settings( $path, $keys );
            $job['changes'] = $third ? array( $third['label'] ) : $keys;
            $urls[] = add_query_arg( 'mbrpe_smart', $token, MBRPE_RUM_Fixes::page_url( $path ) );
        }
        if ( ! set_transient( 'mbrpe_lab_' . $id, $job, MBRPE_Smart_Preview::LIFETIME ) ) {
            self::clear( $job );
            throw new RuntimeException( __( 'Test storage is unavailable.', 'mbr-performance' ) );
        }
        return array( 'id' => $id, 'urls' => $urls, 'path' => $path );
    }

    private static function clear( $job ) {
        foreach ( $job['tokens'] as $token ) {
            MBRPE_Smart_Preview::revoke( $token );
            if ( isset( $job['third'] ) ) { delete_transient( 'mbrpe_third_hit_' . $token ); }
        }
        delete_transient( 'mbrpe_lab_' . $job['id'] );
    }

    private static function finish( $input, $id ) {
        $job = get_transient( 'mbrpe_lab_' . $id );
        if ( ! $job || $job['user'] !== get_current_user_id() ) { throw new RuntimeException( __( 'This browser test has expired.', 'mbr-performance' ) ); }
        try {
            if ( 'cancel' === $input['op'] ) { return array(); }
            foreach ( $job['tokens'] as $token ) {
                if ( ! MBRPE_Smart_Preview::valid( get_transient( 'mbrpe_trial_' . $token ), $token, $job['path'] ) ) {
                    throw new RuntimeException( __( 'The preview expired or settings changed. Start a fresh test.', 'mbr-performance' ) );
                }
            }
            $json = $input['data'] ?? '';
            $data = is_string( $json ) && strlen( $json ) <= 700000 ? json_decode( $json, true, 12 ) : null;
            $record = MBRPE_Lab_History::record( $job, $data, $input['name'] ?? '' );
            if ( isset( $job['third'] ) ) {
                MBRPE_Third_Insights::browser( $record );
                return array( 'test'=>$record ) + MBRPE_Third_Party::proof( $job );
            }
            if ( ! empty( $input['save'] ) ) {
                MBRPE_Lab_History::store( $record );
                MBRPE_Media_Pages::lab( $record );
                MBRPE_Third_Insights::browser( $record );
            }
            return array( 'test' => $record );
        } finally {
            self::clear( $job );
        }
    }

    public static function ajax() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_send_json_error( array( 'message' => __( 'Administrator access required.', 'mbr-performance' ) ), 403 );
        }
        check_ajax_referer( 'mbrpe_lab_' . get_current_blog_id(), 'nonce' );
        $input = wp_unslash( $_POST );
        $id = $input['id'] ?? '';
        $op = $input['op'] ?? '';
        try {
            if ( 'begin' === $op ) {
                $result = self::begin( $input );
            } elseif ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
                throw new RuntimeException( __( 'Invalid test reference.', 'mbr-performance' ) );
            } elseif ( in_array( $op, array( 'finish', 'cancel' ), true ) ) {
                $result = self::finish( $input, $id );
            } else {
                $result = MBRPE_Lab_History::manage( $id, $op, $input );
            }
        } catch ( RuntimeException $error ) {
            wp_send_json_error( array( 'message' => $error->getMessage() ) );
            return;
        }
        $result['history'] = array_values( MBRPE_Lab_History::index() );
        wp_send_json_success( $result );
    }
}

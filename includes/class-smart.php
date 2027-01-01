<?php
/** Site-local scan summary and per-administrator Smart Optimisation workflow. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Smart {
    const REPORT = 'mbrpe_smart_report';

    public static function allowed() {
        return MBRPE_Settings_History::allowed() && ! ( is_multisite() && MBRPE_Multisite::site_uses_network_defaults() );
    }

    public static function revision() {
        return hash( 'sha256', serialize( array(
            get_current_blog_id(), MBRPE_VERSION, get_option( 'mbrpe_options', array() ),
            MBRPE_Asset_Manager::rules(), MBRPE_Third_Party::rules(),
            get_option( MBRPE_Third_Party::OPTION, array() )['revision'] ?? '', get_option( 'active_plugins', array() ),
            get_site_option( 'active_sitewide_plugins', array() ), get_option( 'stylesheet', '' ), get_option( 'template', '' ),
        ) ) );
    }

    private static function key() {
        return 'mbrpe_smart_' . get_current_user_id();
    }

    public static function state() {
        return get_transient( self::key() ) ?: array();
    }

    private static function save( $state, $status ) {
        $state['id'] = wp_generate_uuid4();
        if ( ! set_transient( self::key(), $state, 30 * MINUTE_IN_SECONDS ) ) {
            MBRPE_Smart_Preview::revoke( $state['token'] ?? '' );
            return 'done' === $status ? 'done' : 'expired';
        }
        return $status;
    }

    public static function handle() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( esc_html__( 'Administrator access required.', 'mbr-performance' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'mbrpe_smart_' . get_current_blog_id(), 'smart_nonce' );
        $status = self::process( wp_unslash( $_POST ) );
        wp_safe_redirect( admin_url( 'admin.php?page=mbr-performance&tab=smart&smart_status=' . $status ) );
        exit;
    }

    /** Recheck audit samples using the ordinary workflow. Never apply from a report. */
    public static function from_audit( $paths, $keys, $session ) {
        $state = self::state();
        if ( ! current_user_can( 'manage_options' ) || ( $state['id'] ?? '' ) !== $session ) { return 'stale'; }
        return self::analyse( array( 'paths' => implode( "\n", $paths ) ), $state, $keys );
    }

    private static function analyse( $input, $state, $keys = array() ) {
        $raw = $input['paths'] ?? '';
        if ( ! is_string( $raw ) || strlen( $raw ) > 4096 || ! trim( $raw ) ) { return 'paths'; }
        $paths = array();
        foreach ( preg_split( '/[\r\n]+/', trim( $raw ) ) as $line ) {
            $path = MBRPE_Guardian_Scan::path( $line );
            if ( ! $path ) { return 'paths'; }
            $paths[ $path ] = true;
        }
        if ( count( $paths ) > 3 ) { return 'paths'; }
        $report = array( 'time' => time(), 'revision' => self::revision(), 'pages' => array() );
        $failed = false;
        foreach ( $paths as $path => $unused ) {
            $row = MBRPE_Smart_Analysis::measure( $path );
            $failed = $failed || ! empty( $row['error'] );
            $report['pages'][ $path ] = $row;
        }
        MBRPE_Smart_Preview::revoke( $state['token'] ?? '' );
        if ( ! $failed ) { update_option( self::REPORT, $report, false ); }
        return self::save( $report + array( 'step' => $failed ? 'start' : 'review', 'profile' => 'personal', 'audit_keys' => $keys ), $failed ? 'failed' : 'review' );
    }

    public static function process( $input ) {
        if ( ! current_user_can( 'manage_options' ) ) { return 'denied'; }
        $state = self::state();
        $op = $input['operation'] ?? '';
        if ( ( $input['session'] ?? '' ) !== ( $state['id'] ?? '' ) ) { return 'expired'; }
        if ( 'analyse' === $op ) { return self::analyse( $input, $state ); }
        if ( ! $state ) { return 'expired'; }
        if ( 'discard' === $op ) {
            MBRPE_Smart_Preview::revoke( $state['token'] ?? '' );
            delete_transient( self::key() );
            return 'discarded';
        }
        if ( ! in_array( $state['step'], array( 'review', 'compare' ), true ) || $state['revision'] !== self::revision() ) {
            return 'expired';
        }
        if ( 'profile' === $op && in_array( $input['profile'] ?? '', array_keys( MBRPE_Smart_Analysis::profiles() ), true ) ) {
            MBRPE_Smart_Preview::revoke( $state['token'] ?? '' );
            unset( $state['audit_keys'], $state['token'], $state['expires'], $state['keys'], $state['before'], $state['after'] );
            $state['profile'] = $input['profile'];
            $state['step'] = 'review';
            return self::save( $state, 'review' );
        }
        if ( ! self::allowed() ) { return 'denied'; }
        $test = 'test' === $op && 'review' === $state['step'];
        $apply = 'apply' === $op && 'compare' === $state['step'] && '1' === ( $input['confirm'] ?? '' );
        if ( ! $test && ! $apply ) { return 'invalid'; }
        $keys = $test ? ( $input['keys'] ?? array() ) : $state['keys'];
        if ( ! is_array( $keys ) || ! $keys || count( $keys ) > count( MBRPE_Smart_Analysis::catalog() ) ) { return 'invalid'; }
        $plan = MBRPE_Smart_Analysis::plan( $state['pages'], $state['profile'], mbrpe()->get_options(), MBRPE_Smart_Analysis::environment(), MBRPE_Smart_Analysis::vitals() );
        foreach ( $keys as $key ) {
            if ( ! is_string( $key ) || ! isset( $plan[ $key ] ) || $plan[ $key ]['blocked'] ) { return 'invalid'; }
        }
        $paths = array_keys( $state['pages'] );
        if ( $test ) {
            $state['keys'] = array_values( array_unique( $keys ) );
            foreach ( $paths as $path ) {
                foreach ( array( 'before' => array(), 'after' => $state['keys'] ) as $side => $changes ) {
                    $row = MBRPE_Smart_Preview::measure( $path, $changes );
                    if ( ! empty( $row['error'] ) ) {
                        $state['failure'] = $path . ' · ' . $row['error'];
                        unset( $state['before'], $state['after'], $state['keys'] );
                        return self::save( $state, 'failed' );
                    }
                    $state[ $side ][ $path ] = $row;
                }
            }
            unset( $state['failure'] );
            $state['token'] = MBRPE_Smart_Preview::issue( $paths, $state['keys'], true );
            if ( ! $state['token'] ) { return 'expired'; }
            $state['expires'] = time() + MBRPE_Smart_Preview::LIFETIME;
            $state['step'] = 'compare';
            return self::save( $state, 'compare' );
        }
        if ( ! self::live( $state ) ) { return 'expired'; }
        $id = self::commit( $keys );
        if ( ! $id ) { return 'unsaved'; }
        MBRPE_Smart_Preview::revoke( $state['token'] );
        unset( $state['token'], $state['expires'] );
        $state['history'] = $id;
        $state['step'] = 'done';
        return self::save( $state, 'done' );
    }

    public static function live( $state ) {
        $token = $state['token'] ?? '';
        $ticket = $token ? get_transient( 'mbrpe_trial_' . $token ) : false;
        return $ticket && $ticket['keys'] === $state['keys']
            && MBRPE_Smart_Preview::valid( $ticket, $token, array_key_first( $state['pages'] ) );
    }

    /** Shared by tested proposals only. Validate the catalogue again at the write boundary. */
    public static function commit( $keys ) {
        if ( ! self::allowed() || ! $keys || array_diff( $keys, array_keys( MBRPE_Smart_Analysis::catalog() ) ) ) { return ''; }
        $old = get_option( 'mbrpe_options', array() );
        $target = $old;
        $sections = array();
        foreach ( $keys as $key ) {
            list( $section, $field ) = explode( '.', $key );
            $target[ $section ][ $field ] = true;
            $sections[ $section ] = $target[ $section ];
        }
        $id = '';
        $guard = static function ( $clean, $current ) use ( $old, $target, $keys, &$id ) {
            if ( $old !== $current || get_settings_errors( 'mbrpe_options' ) ) { return $current; }
            foreach ( $keys as $key ) {
                list( $section, $field ) = explode( '.', $key );
                if ( empty( $clean[ $section ][ $field ] ) ) { return $current; }
            }
            $id = MBRPE_Settings_History::reserve( $current );
            return $id ? $target : $current;
        };
        add_filter( 'pre_update_option_mbrpe_options', $guard, 99, 2 );
        try {
            $saved = MBRPE_Impact_Tracker::with_source( 'smart', static function () use ( $sections ) {
                return update_option( 'mbrpe_options', $sections );
            } );
        } finally {
            remove_filter( 'pre_update_option_mbrpe_options', $guard, 99 );
            MBRPE_Settings_History::release();
        }
        return $saved ? $id : '';
    }

    public static function render( $tab ) {
        if ( 'smart' === $tab || 'conflicts' === $tab ) {
            $state = self::state();
            $env = MBRPE_Smart_Analysis::environment();
            $options = mbrpe()->get_options();
        }
        if ( 'smart' === $tab || ( 'conflicts' !== $tab && get_option( self::REPORT, false ) ) ) {
            $vitals = MBRPE_Smart_Analysis::vitals();
        }
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/smart.php';
    }
}

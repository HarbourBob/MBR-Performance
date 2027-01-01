<?php
/** Short-lived signed-in tests. Only numeric observations are retained in verification history. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Vitals_Test {
    const OPTION = 'mbrpe_vitals_checks';
    const KEYS = array(
        'image_dimensions.add_missing_dimensions', 'image_dimensions.decoding_async',
        'css.minify_css', 'javascript.defer_javascript', 'lazy_loading.video_facade',
    );

    private static function check( $ok, $why ) {
        if ( ! $ok ) { throw new RuntimeException( $why ); }
    }

    private static function job_key( $id ) {
        return 'mbrpe_cwv_' . get_current_user_id() . '_' . $id;
    }

    /** Called only after Smart Preview validates the logged-in account, page, expiry and revision. */
    public static function observe( $token, $ticket ) {
        add_action( 'wp_head', static function () {
            echo '<script>window.__mbrVitals={js:0,failed:0};addEventListener("error",function(e){window.__mbrVitals[e.target===window?"js":"failed"]++},true);addEventListener("unhandledrejection",function(){window.__mbrVitals.js++})</script>';
        }, -9999 );
        add_action( 'wp_footer', static function () use ( $token, $ticket ) {
            if ( ! MBRPE_Smart_Preview::active() || ! did_action( 'wp_head' ) || is_404() || is_search() || is_preview() || is_feed() || is_embed() ) { return; }
            if ( is_singular() ) {
                $post = get_queried_object();
                if ( ! $post || ! is_post_publicly_viewable( $post ) || $post->post_password ) { return; }
            }
            foreach ( $ticket['keys'] as $key ) {
                list( $section, $field ) = explode( '.', $key );
                if ( empty( mbrpe()->get_options( $section )[ $field ] ) ) { return; }
            }
            set_transient( 'mbrpe_cwv_seen_' . $token, true, 600 );
        }, PHP_INT_MAX );
    }

    public static function choices( $path ) {
        $options = mbrpe()->get_options();
        $env = MBRPE_Smart_Analysis::environment();
        $catalog = MBRPE_Smart_Analysis::catalog();
        $out = array();
        foreach ( self::KEYS as $key ) {
            list( $section, $field ) = explode( '.', $key );
            $reason = '';
            if ( ! MBRPE_Smart::allowed() ) { $reason = 'Local changes restricted'; }
            elseif ( ! empty( $options[ $section ][ $field ] ) ) { $reason = 'Already enabled'; }
            elseif ( ! empty( $env['conflicts'][ $key ] ) ) { $reason = 'Conflict with another plugin'; }
            elseif ( isset( MBRPE_Asset_Manager::rules()[ $path ]['rule']['overrides'][ $section ][ $field ] ) ) { $reason = 'Overridden on this page'; }
            elseif ( 'javascript.defer_javascript' === $key && preg_match( '~/(cart|checkout|my-account|order-pay)(/|$)~i', $path ) ) { $reason = 'Sensitive checkout or account page'; }
            $out[ $key ] = array( 'label'=>$catalog[ $key ][0], 'benefit'=>$catalog[ $key ][1], 'risk'=>$catalog[ $key ][2], 'blocked'=>$reason );
        }
        return $out;
    }

    public static function history() {
        MBRPE_Impact_Tracker::refresh();
        $impact = MBRPE_Impact_Tracker::entries();
        $checks = get_option( self::OPTION, array() );
        $revision = MBRPE_Smart::revision();
        foreach ( $checks as &$row ) {
            $id = $row['snapshot'] ?? '';
            if ( $id && $revision === $row['revision'] ) {
                $row['restore'] = MBRPE_Settings_History::restore_nonce( $id );
            }
            unset( $row['revision'] );
            if ( ! isset( $impact[ $id ] ) ) { continue; }
            $track = $impact[ $id ];
            $row['interrupted'] = ! empty( $track['interrupted'] ) || ! empty( $track['overlap'] );
            foreach ( MBRPE_RUM::thresholds() as $metric => $_ ) {
                $row['field'][ $metric ] = array(
                    'status' => MBRPE_Impact_Tracker::outcome( $track, $metric ),
                    'before' => $track['before'][ $metric ] ?? null, 'after' => $track['after'][ $metric ] ?? null,
                );
            }
        }
        unset( $row );
        return array_values( $checks );
    }

    private static function start( $path, $in ) {
        $key = $in['key'] ?? '';
        $view = $in['view'] ?? 'desktop';
        self::check( in_array( $view, array( 'desktop','mobile' ), true ), 'Choose a valid viewport.' );
        self::check( is_string( $key ) && ( '' === $key || in_array( $key, self::KEYS, true ) ), 'Choose a supported change.' );
        if ( $key ) { self::check( ! self::choices( $path )[ $key ]['blocked'], 'That setting is unavailable. Refresh the page.' ); }
        $compare = 'compare' === $in['op'];
        self::check( $compare || ! $key, 'Start a comparison for a proposed change.' );
        $id = str_replace( '-', '', wp_generate_uuid4() );
        $jobs = $tokens = array();
        foreach ( $compare ? array( 'desktop', 'mobile' ) : array( $view ) as $width ) {
            foreach ( $key ? array( 'current', 'proposed' ) : array( 'current' ) as $side ) {
                $keys = 'proposed' === $side ? array( $key ) : array();
                $token = MBRPE_Smart_Preview::issue( array( $path ), $keys, true, 'vitals' );
                self::check( $token, 'The private preview could not be issued.' );
                $tokens[ $width . '-' . $side ] = $token;
                $jobs[] = array( 'view'=>$width, 'side'=>$side, 'url'=>add_query_arg( 'mbrpe_smart', $token, MBRPE_RUM_Fixes::page_url( $path ) ) );
            }
        }
        $job = compact( 'path', 'key', 'tokens', 'compare' ) + array( 'revision'=>MBRPE_Smart::revision(), 'expires'=>time()+600 );
        self::check( set_transient( self::job_key( $id ), $job, 600 ), 'Could not save test session.' );
        return compact( 'id','jobs','path' );
    }

    public static function clean( $input ) {
        $out = array();
        foreach ( array( 'lcp'=>120000, 'cls'=>1000, 'interaction'=>120000, 'ttfb'=>120000, 'requests'=>100000, 'js'=>100000, 'failed'=>100000 ) as $name => $max ) {
            $n = $input[ $name ] ?? null;
            self::check( null === $n || ( ( is_int( $n ) || is_float( $n ) ) && $n >= 0 && $n <= $max ), 'Invalid browser reading.' );
            $out[ $name ] = null === $n ? null : round( $n, 4 );
        }
        self::check( $out['requests'] > 0 && null !== $out['ttfb'], 'Navigation data missing. Repeat the test.' );
        return $out;
    }

    public static function dispatch( $in ) {
        $path = is_string( $in['path'] ?? null ) ? MBRPE_Guardian_Scan::path( $in['path'] ) : '';
        self::check( $path && MBRPE_RUM_Fixes::page_url( $path ), 'Choose a public path on this site without query parameters.' );
        $op = $in['op'] ?? '';
        if ( 'select' === $op ) { return compact( 'path' ); }
        if ( 'history' === $op ) { return array( 'choices'=>self::choices( $path ), 'checks'=>self::history(), 'path'=>$path ); }
        if ( 'probe' === $op || 'compare' === $op ) { return self::start( $path, $in ); }
        $id = $in['id'] ?? '';
        self::check( is_string( $id ) && preg_match( '/^[a-f0-9]{32}$/D', $id ), 'Invalid test session.' );
        $job = get_transient( self::job_key( $id ) );
        self::check( $job && $job['path'] === $path && $job['expires'] > time() && $job['revision'] === MBRPE_Smart::revision(),
            'Test expired or configuration changed. Run a fresh test.' );
        $key = $job['key'];
        if ( isset( $in['command_key'] ) ) { self::check( $in['command_key'] === $key, 'Preview and selected setting differ. Retest.' ); }
        $metrics = array();
        foreach ( $job['tokens'] as $slot => $token ) {
            if ( 'cancel' !== $op ) {
                self::check( get_transient( 'mbrpe_cwv_seen_' . $token ), 'A preview was incomplete or the setting was overridden. Check your theme footer and try again.' );
                if ( $job['compare'] ) { $metrics[ $slot ] = self::clean( $in['readings'][ $slot ] ?? array() ); }
            }
        }
        $apply = 'apply' === $op;
        if ( 'cancel' !== $op ) {
            self::check( $job['compare'] ? ( $key ? $apply : 'save' === $op ) : 'finish' === $op, 'Unexpected test action.' );
        }
        if ( $apply ) {
            self::check( true === ( $in['confirmed'] ?? false ) && MBRPE_Smart::allowed() && ! self::choices( $path )[ $key ]['blocked'],
                'Review the site-wide change and both previews first.' );
            foreach ( array( 'desktop', 'mobile' ) as $view ) {
                foreach ( array( 'js', 'failed' ) as $counter ) {
                    $before = $metrics[ $view . '-current' ][ $counter ];
                    $after = $metrics[ $view . '-proposed' ][ $counter ];
                    self::check( null !== $before && null !== $after && $after <= $before, 'New errors or missing error counters. Resolve them and retest.' );
                }
            }
        }
        self::check( delete_transient( self::job_key( $id ) ), 'Test already closed.' );
        foreach ( $job['tokens'] as $token ) {
            MBRPE_Smart_Preview::revoke( $token );
            delete_transient( 'mbrpe_cwv_seen_' . $token );
        }
        if ( 'cancel' === $op || 'finish' === $op ) { return array(); }
        $snapshot = '';
        if ( $apply ) {
            $snapshot = MBRPE_Smart::commit( array( $key ) );
            self::check( $snapshot, 'No change saved. Check permissions, validation and Settings History.' );
        }
        $row = compact( 'path', 'key', 'metrics', 'snapshot' ) + array( 'time'=>time(), 'revision'=>MBRPE_Smart::revision() );
        $checks = array_slice( array_merge( array( $row ), (array) get_option( self::OPTION, array() ) ), 0, 12 );
        $saved = update_option( self::OPTION, $checks, false );
        return array( 'saved'=>$saved, 'applied'=>(bool) $snapshot );
    }
}


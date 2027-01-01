<?php
/** Site-local opt-in checks and alert lifecycle. No requests during report rendering. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Guardian {
    const TAB = '?page=mbr-performance&tab=guardian';
    const CONFIG = 'mbrpe_guardian_config';
    const RESULTS = 'mbrpe_guardian_results';
    const LOCK = 'mbrpe_guardian_lock';
    const CHECK = 'mbrpe_guardian_scan';
    const WEEKLY = 'mbrpe_guardian_weekly';
    const MAX_PAGES = 8;

    public static function register() {
        add_action( 'admin_post_mbrpe_guardian', array( __CLASS__, 'handle' ) );
        add_action( self::CHECK, array( __CLASS__, 'scheduled' ) );
        add_action( self::WEEKLY, array( __CLASS__, 'weekly' ) );
        add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
    }

    public static function defaults() {
        return array(
            'paths' => array( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/' ),
            'limits' => array( 'LCP' => 2500, 'INP' => 200, 'CLS' => 0.1, 'bytes' => 2000000, 'requests' => 50, 'response' => 800 ),
            'frequency' => 'manual', 'sensitivity' => 20, 'cooldown' => 24,
            'alerts' => false, 'weekly' => false,
        );
    }

    public static function config() {
        return get_option( self::CONFIG, array() ) + self::defaults();
    }

    public static function results() {
        $data = get_option( self::RESULTS, array() ) + array(
            'runs' => array(), 'issues' => array(), 'scheduled' => 0, 'mail' => array(),
        );
        $since = time() - 15 * DAY_IN_SECONDS;
        $data['runs'] = array_values( array_filter( $data['runs'], static function ( $run ) use ( $since ) {
            return $run['time'] >= $since;
        } ) );
        if ( ! $data['runs'] ) {
            $data['issues'] = array();
        }
        return $data;
    }

    /** Erase visitor-derived values without discarding the independent document checks. */
    public static function clear_rum() {
        if ( ! get_option( self::RESULTS ) ) {
            return;
        }
        $data = self::results();
        $vitals = MBRPE_RUM::thresholds();
        foreach ( $data['runs'] as &$run ) {
            unset( $run['breaches'], $run['count'] );
            foreach ( $run['pages'] as &$page ) {
                $page['samples'] = array();
                $page['metrics'] = array_diff_key( $page['metrics'], $vitals );
            }
            unset( $page );
        }
        unset( $run );
        foreach ( $data['issues'] as $id => $issue ) {
            if ( isset( $vitals[ $issue['metric'] ] ) ) {
                unset( $data['issues'][ $id ] );
            }
        }
        update_option( self::RESULTS, $data, false );
    }

    public static function validate( $input ) {
        $config = self::defaults();
        $paths = array();
        if ( ! is_string( $input['pages'] ?? null ) ) {
            return 'path';
        }
        foreach ( preg_split( '/\R/', $input['pages'] ) as $line ) {
            if ( '' === trim( $line ) ) {
                continue;
            }
            $path = MBRPE_Guardian_Scan::path( $line );
            if ( ! $path ) {
                return 'path';
            }
            $paths[ $path ] = true;
        }
        if ( ! $paths || count( $paths ) > self::MAX_PAGES ) {
            return 'path';
        }
        $config['paths'] = array_keys( $paths );
        foreach ( $config['limits'] as $key => $limit ) {
            $value = $input['limits'][ $key ] ?? null;
            if ( ! is_numeric( $value ) || $value <= 0 || $value > 1000000
                || ( 'CLS' === $key && $value > 10 )
                || ( 'bytes' === $key && $value > 1000 )
                || ( ! in_array( $key, array( 'CLS', 'bytes' ), true ) && (int) $value != $value ) ) {
                return 'invalid';
            }
            $config['limits'][ $key ] = 'bytes' === $key ? (int) round( $value * 1000000 ) : (float) $value;
            if ( ! $config['limits'][ $key ] ) {
                return 'invalid';
            }
        }
        $image_mb = $input['image_mb'] ?? '';
        if ( '' !== $image_mb ) {
            if ( ! is_numeric( $image_mb ) || $image_mb < 0.001 || $image_mb > 1000 ) { return 'invalid'; }
            $config['limits']['images'] = (int) round( $image_mb * 1000000 );
        }
        foreach ( array(
            'frequency' => array( 'manual', 'daily', 'twicedaily' ),
            'sensitivity' => array( '10', '20', '30' ),
            'cooldown' => array( '12', '24', '48', '168' ),
        ) as $key => $choices ) {
            if ( ! in_array( $input[ $key ] ?? '', $choices, true ) ) {
                return 'invalid';
            }
            $config[ $key ] = 'frequency' === $key ? $input[ $key ] : (int) $input[ $key ];
        }
        $config['alerts'] = ! empty( $input['alerts'] );
        $config['weekly'] = ! empty( $input['weekly'] );
        return $config;
    }

    public static function stop() {
        wp_clear_scheduled_hook( self::CHECK );
        wp_clear_scheduled_hook( self::WEEKLY );
    }

    public static function schedule() {
        $config = self::config();
        $jobs = array(
            self::CHECK => 'manual' === $config['frequency'] ? '' : $config['frequency'],
            self::WEEKLY => $config['weekly'] ? 'weekly' : '',
        );
        foreach ( $jobs as $hook => $period ) {
            $existing = wp_get_schedule( $hook );
            if ( $existing && $period !== $existing ) {
                wp_clear_scheduled_hook( $hook );
            }
            if ( $period && $period !== $existing ) {
                wp_schedule_event( time() + ( self::CHECK === $hook ? 60 : 7 * DAY_IN_SECONDS ), $period, $hook );
            }
        }
    }

    public static function scheduled() {
        if ( 'manual' !== self::config()['frequency'] ) {
            self::run( true );
        }
    }

    public static function weekly() {
        if ( self::config()['weekly'] && self::lock() ) {
            try {
                $data = self::results();
                self::send( $data, 'weekly', $data['issues'] );
                update_option( self::RESULTS, $data, false );
            } finally {
                delete_option( self::LOCK );
            }
        }
    }

    private static function lock() {
        $start = get_option( self::LOCK );
        if ( $start && $start < time() - 300 ) {
            delete_option( self::LOCK );
        }
        return add_option( self::LOCK, time(), '', false );
    }

    private static function send( &$data, $kind, $issues ) {
        $subject = 'weekly' === $kind ? __( 'Weekly performance report', 'mbr-performance' ) : __( 'Performance Guardian alerts', 'mbr-performance' );
        $body = MBRPE_Guardian_Report::email( $data, $kind, $issues );
        $ok = wp_mail( get_option( 'admin_email' ), $subject . ' · ' . wp_parse_url( home_url(), PHP_URL_HOST ), $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
        $data['mail'][ $kind ] = array( 'time' => time(), 'ok' => (bool) $ok );
        return $ok;
    }

    public static function run( $scheduled = false ) {
        if ( ! self::lock() ) {
            return 'busy';
        }
        try {
            $config = self::config();
            $now = time();
            $run = array( 'time' => $now, 'scheduled' => $scheduled, 'pages' => array() );
            foreach ( $config['paths'] as $path ) {
                $page = MBRPE_Guardian_Scan::check( $path, $now );
                if ( isset( $page['third'] ) ) {
                    MBRPE_Third_Insights::record( $path, $page['third'] );
                    unset( $page['third'] );
                }
                $run['pages'][ $path ] = $page;
            }
            $data = self::results();
            $previous = $data['runs'][0]['pages'] ?? array();
            $issues = self::detect( $run['pages'], $previous, $data['issues'], $config, $now );
            $pending = array();
            $prior_time = $data['runs'][0]['time'] ?? $now;
            $updates = array_filter( MBRPE_Impact_Tracker::entries( MBRPE_Impact_Tracker::UPDATES ), static function ( $event ) use ( $prior_time, $now ) {
                return ! empty( $event['name'] ) && $event['time'] > $prior_time && $event['time'] < $now;
            } );
            foreach ( $issues as $id => $issue ) {
                if ( ! isset( $data['issues'][ $id ] ) && $updates && isset( $previous[ $issue['path'] ] ) ) {
                    $issue['updates'] = array_slice( array_column( $updates, 'name', 'id' ), 0, 5, true );
                    $issues[ $id ] = $issue;
                }
                if ( ! $issue['dismissed'] && $now - $issue['sent'] >= $config['cooldown'] * HOUR_IN_SECONDS ) {
                    $pending[ $id ] = $issue;
                }
            }
            $run['breaches'] = count( array_filter( $issues, static function ( $issue ) { return 'budget' === $issue['type']; } ) );
            $run['count'] = count( $issues );
            array_unshift( $data['runs'], $run );
            $data['runs'] = array_slice( $data['runs'], 0, 64 );
            if ( $scheduled ) {
                $data['scheduled'] = $now;
            }
            $data['issues'] = $issues;
            if ( $pending && $config['alerts'] && self::send( $data, 'alerts', $pending ) ) {
                foreach ( $pending as $id => $issue ) {
                    $data['issues'][ $id ]['sent'] = $now;
                }
            }
            update_option( self::RESULTS, $data, false );
            do_action( 'mbrpe_guardian_checked', $run['pages'] );
            return 'checked';
        } finally {
            delete_option( self::LOCK );
        }
    }

    /** Keep the original baseline while an incident is active. Dismissal ends on recovery. */
    public static function detect( $pages, $previous, $old, $config, $now ) {
        $issues = array();
        $floors = array( 'LCP' => 100, 'INP' => 20, 'CLS' => 0.02, 'response' => 100, 'bytes' => 50000, 'images' => 30000, 'requests' => 3, 'js' => 10000, 'css' => 5000 );
        foreach ( $pages as $path => $page ) {
            $prior = $previous[ $path ] ?? array();
            $add = static function ( $type, $metric, $before = null ) use ( &$issues, $path, $page, $old, $now ) {
                $id = md5( $path . '|' . $type . '|' . $metric );
                $issues[ $id ] = array(
                    'path' => $path, 'type' => $type, 'metric' => $metric,
                    'before' => $before, 'value' => $page['metrics'][ $metric ] ?? null,
                    'since' => $old[ $id ]['since'] ?? $now,
                    'updates' => $old[ $id ]['updates'] ?? array(),
                    'sent' => $old[ $id ]['sent'] ?? 0,
                    'dismissed' => $old[ $id ]['dismissed'] ?? false,
                );
            };
            if ( $page['error'] ) {
                $add( 'failure', '' );
            }
            $cache = $page['cache'];
            $cache_id = md5( $path . '|cache|' );
            if ( ( 'BYPASS' === $cache && ( 'HIT' === ( $prior['cache'] ?? '' ) || isset( $old[ $cache_id ] ) ) )
                || ( 'MISS' === $cache && ( 'MISS' === ( $prior['cache'] ?? '' ) || isset( $old[ $cache_id ] ) ) ) ) {
                $add( 'cache', '' );
            }
            foreach ( $page['metrics'] as $key => $value ) {
                if ( isset( $config['limits'][ $key ] ) && $value > $config['limits'][ $key ] ) {
                    $add( 'budget', $key, $config['limits'][ $key ] );
                }
                $id = md5( $path . '|rise|' . $key );
                $base = $old[ $id ]['before'] ?? $prior['metrics'][ $key ] ?? null;
                if ( null !== $base && $value - $base >= max( $floors[ $key ], $base * $config['sensitivity'] / 100 ) ) {
                    $add( 'rise', $key, $base );
                }
            }
        }
        return $issues;
    }

    public static function handle() {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! MBRPE_Settings_History::allowed() ) {
            wp_die( esc_html__( 'You cannot change Guardian.', 'mbr-performance' ) );
        }
        check_admin_referer( 'mbrpe_guardian_' . get_current_blog_id(), 'guardian_nonce' );
        $input = wp_unslash( $_POST );
        $job = $input['job'] ?? '';
        $result = 'invalid';
        if ( 'check' === $job ) {
            $result = self::run();
        } elseif ( ! self::lock() ) {
            $result = 'busy';
        } else {
            try {
                $data = self::results();
                if ( 'save' === $job ) {
                    $config = self::validate( $input );
                    if ( is_array( $config ) ) {
                        $previous = self::config();
                        if ( array_diff( $previous['paths'], $config['paths'] ) || array_diff( $config['paths'], $previous['paths'] ) ) {
                            foreach ( $data['runs'] as &$run ) {
                                $run['pages'] = array_intersect_key( $run['pages'], array_flip( $config['paths'] ) );
                                unset( $run['breaches'], $run['count'] );
                            }
                            unset( $run );
                            $data['runs'] = array_values( array_filter( $data['runs'], static function ( $run ) { return ! empty( $run['pages'] ); } ) );
                        }
                        $data['issues'] = self::detect( $data['runs'][0]['pages'] ?? array(), $data['runs'][1]['pages'] ?? array(), $data['issues'], $config, time() );
                        update_option( self::CONFIG, $config, false );
                        update_option( self::RESULTS, $data, false );
                        self::schedule();
                        $result = 'saved';
                    } else {
                        $result = $config;
                    }
                } elseif ( 'dismiss' === $job && is_string( $input['id'] ?? null ) && isset( $data['issues'][ $input['id'] ] ) ) {
                    $data['issues'][ $input['id'] ]['dismissed'] = true;
                    update_option( self::RESULTS, $data, false );
                    $result = 'dismissed';
                } elseif ( 'clear' === $job && ! empty( $input['confirm'] ) ) {
                    delete_option( self::RESULTS );
                    $result = 'cleared';
                }
            } finally {
                delete_option( self::LOCK );
            }
        }
        wp_safe_redirect( admin_url( 'admin.php' . self::TAB . '&guardian_status=' . $result ) );
        exit;
    }

    public static function doctor_url() {
        $page = $_GET['guardian_page'] ?? '';
        return is_string( $page ) && in_array( $page, self::config()['paths'], true )
            ? MBRPE_RUM_Fixes::page_url( $page ) : home_url( '/' );
    }

    public static function summary() {
        $config = self::config();
        $data = self::results();
        $summary = MBRPE_Guardian_Report::summary( $config, $data );
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/guardian-summary.php';
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You cannot view this report.', 'mbr-performance' ) );
        }
        $allowed = MBRPE_Settings_History::allowed();
        $config = self::config();
        $data = self::results();
        $summary = MBRPE_Guardian_Report::summary( $config, $data );
        $updates = MBRPE_Impact_Tracker::entries( MBRPE_Impact_Tracker::UPDATES );
        $labels = MBRPE_Guardian_Report::labels();
        $rum = ! empty( mbrpe()->get_options( 'rum' )['enabled'] );
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/guardian.php';
    }
}

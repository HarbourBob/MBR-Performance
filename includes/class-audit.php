<?php
/** Site-wide audit controller. Only an explicit admin action or an enabled schedule starts work. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Audit {
    const STATE = 'mbrpe_audit_state';
    const CONFIG = 'mbrpe_audit_config';
    const LOCK = 'mbrpe_audit_lock';
    const CONTROL = 'mbrpe_audit_control';
    const BATCH = 'mbrpe_audit_batch';
    const SCHEDULED = 'mbrpe_audit_scheduled';
    const TAB = '?page=mbr-performance&tab=audit';

    public static function register() {
        add_action( 'admin_post_mbrpe_audit', array( __CLASS__, 'handle' ) );
        add_action( 'wp_ajax_mbrpe_audit_progress', array( __CLASS__, 'progress' ) );
        add_action( self::BATCH, array( __CLASS__, 'tick' ) );
        add_action( self::SCHEDULED, array( __CLASS__, 'scheduled' ) );
        add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
    }

    public static function config() {
        return get_option( self::CONFIG, array() ) + array( 'frequency' => 'off', 'summary' => false, 'alerts' => false );
    }

    public static function state() {
        return get_option( self::STATE, array() ) + array( 'latest' => array(), 'previous' => array(), 'job' => array() );
    }

    public static function stop() {
        wp_clear_scheduled_hook( self::BATCH );
        wp_clear_scheduled_hook( self::SCHEDULED );
    }

    private static function queue() {
        if ( ! wp_next_scheduled( self::BATCH ) ) {
            wp_schedule_single_event( time() + 10, self::BATCH );
        }
    }

    public static function schedule() {
        $period = self::config()['frequency'];
        if ( 'off' !== $period && ! wp_next_scheduled( self::SCHEDULED ) ) {
            $now = time();
            if ( 'monthly' === $period ) {
                $month = strtotime( 'first day of next month', $now );
                $days = min( (int) gmdate( 'j', $now ), (int) gmdate( 't', $month ) );
                $next = $month + ( $days - 1 ) * DAY_IN_SECONDS;
            } else {
                $next = $now + ( 'daily' === $period ? 1 : 7 ) * DAY_IN_SECONDS;
            }
            wp_schedule_single_event( $next, self::SCHEDULED );
        }
        if ( in_array( get_option( self::CONTROL, '' ), array( 'running', 'cancel' ), true ) ) { self::queue(); }
    }

    public static function scheduled() {
        if ( 'off' === self::config()['frequency'] ) { return; }
        self::schedule();
        self::start();
    }

    private static function lock() {
        $since = get_option( self::LOCK, 0 );
        if ( $since && $since < time() - 180 ) { delete_option( self::LOCK ); }
        return add_option( self::LOCK, time(), '', false );
    }

    public static function start() {
        if ( ! self::lock() ) { return 'busy'; }
        try {
            $state = self::state();
            if ( $state['job'] ) { return 'busy'; }
            if ( ! class_exists( 'DOMDocument' ) || ! MBRPE_Audit_Store::install() ) { return 'setup'; }
            $state['job'] = array(
                'id' => str_replace( '-', '', wp_generate_uuid4() ), 'started' => time(), 'phase' => 'start',
                'offset' => 0, 'cursor' => 0, 'total' => 0, 'processed' => 0, 'skipped' => 0, 'failed' => 0,
                'sum' => 0, 'matched' => 0, 'change' => 0, 'declines' => 0, 'new_errors' => 0,
                'images' => array(), 'saving' => 0, 'owners' => array(), 'fixes' => array(),
                'revision' => MBRPE_Smart::revision(),
            );
            update_option( self::CONTROL, 'running', false );
            if ( ! update_option( self::STATE, $state, false ) ) { return 'setup'; }
            self::queue();
            return 'started';
        } finally {
            delete_option( self::LOCK );
        }
    }

    private static function measure( &$job, $page, $env ) {
        $path = $page['path'];
        $row = MBRPE_Smart_Analysis::measure( $path, '', true );
        $old = $page['old_score'];
        if ( ! empty( $row['error'] ) ) {
            $job['failed']++;
            if ( null !== $old ) { $job['new_errors']++; }
        } else {
            $evidence = $row['audit'];
            $score = MBRPE_Smart_Analysis::score( array( $path => $row ), array() );
            $job['sum'] += $score['value'];
            $row['score'] = $score['value'];
            if ( null !== $old ) {
                $row['delta'] = $row['score'] - (int) $old;
                $job['matched']++;
                $job['change'] += $row['delta'];
                if ( $row['delta'] <= -5 ) { $job['declines']++; }
            }
            $row['issues'] = array_sum( $evidence['counts'] ) + $row['doctor']['js_count'] + $row['doctor']['css_count']
                + (int) ( $row['metrics']['response'] > 800 ) + (int) ( 'MISS' === $row['cache'] ) + $row['google'];
            foreach ( $evidence['owners'] as $name => $values ) {
                if ( count( $job['owners'] ) >= 200 && ! isset( $job['owners'][ $name ] ) ) { $name = __( 'Other sources', 'mbr-performance' ); }
                if ( ! isset( $job['owners'][ $name ] ) ) {
                    $job['owners'][ $name ] = array( 'pages' => 0, 'forms' => 0, 'plain' => 0 );
                }
                $item = &$job['owners'][ $name ];
                foreach ( $values as $key => $value ) { $item[ $key ] = ( $item[ $key ] ?? 0 ) + $value; }
                $item['pages']++;
                if ( $row['forms'] ) { $item['forms']++; } elseif ( ! $item['plain'] ) { $item['plain'] = $page['id']; }
                unset( $item );
            }
            $job['saving'] += $evidence['saving'];
            foreach ( $evidence['counts'] as $key => $count ) {
                $job['images'][ $key ] = ( $job['images'][ $key ] ?? 0 ) + $count;
            }
            $plan = MBRPE_Smart_Analysis::plan( array( $path => $row ), 'personal', mbrpe()->get_options(), $env, array() );
            foreach ( $plan as $key => $choice ) {
                if ( $choice['blocked'] ) { continue; }
                if ( ! isset( $job['fixes'][ $key ] ) ) { $job['fixes'][ $key ] = array( 'count' => 0, 'samples' => array() ); }
                $job['fixes'][ $key ]['count']++;
                if ( count( $job['fixes'][ $key ]['samples'] ) < 3 ) { $job['fixes'][ $key ]['samples'][] = $path; }
            }
        }
        MBRPE_Audit_Store::write( $page['id'], $row );
        $job['processed']++;
        $job['cursor'] = $page['id'];
    }

    public static function tick() {
        if ( ! self::lock() ) { self::queue(); return; }
        try {
            $state = self::state();
            $job = $state['job'];
            if ( ! $job || 'paused' === get_option( self::CONTROL ) ) { return; }
            unset( $job['error'] );
            self::queue(); // A retry is already scheduled if a request times out.
            if ( 'cancel' !== get_option( self::CONTROL ) && $job['processed'] < $job['total'] ) {
                $pages = MBRPE_Audit_Store::batch( $job, $state['latest']['id'] ?? '' );
                if ( ! $pages ) { throw new RuntimeException( 'read' ); }
                $env = MBRPE_Smart_Analysis::environment();
                foreach ( $pages as $page ) {
                    self::measure( $job, $page, $env );
                    wp_cache_delete( self::CONTROL, 'options' );
                    if ( 'running' !== get_option( self::CONTROL ) ) { break; }
                }
            } elseif ( 'cancel' !== get_option( self::CONTROL ) && 'scan' !== $job['phase'] ) {
                MBRPE_Audit_Store::discover( $job );
            }
            wp_cache_delete( self::CONTROL, 'options' );
            $control = get_option( self::CONTROL );
            $finish = 'running' === $control && $job['total'] && $job['processed'] === $job['total'];
            if ( 'cancel' === $control || $finish ) {
                if ( $finish ) {
                    $job['finished'] = time();
                    $count = $job['processed'] - $job['failed'];
                    $job['average'] = $count ? (int) round( $job['sum'] / $count ) : null;
                    $state['previous'] = $state['latest'];
                    $state['latest'] = $job;
                }
                $state['job'] = array();
                if ( ! update_option( self::STATE, $state, false ) ) { throw new RuntimeException( 'publish' ); }
                wp_clear_scheduled_hook( self::BATCH );
                delete_option( self::CONTROL );
                MBRPE_Audit_Store::prune( array_column( array( $state['latest'], $state['previous'] ), 'id' ) );
                if ( $finish ) { self::notify( $state ); }
            } else {
                $state['job'] = $job;
                if ( ! update_option( self::STATE, $state, false ) ) { throw new RuntimeException( 'save' ); }
            }
        } catch ( RuntimeException $error ) {
            update_option( self::CONTROL, 'paused', false );
            wp_clear_scheduled_hook( self::BATCH );
            $state = self::state();
            if ( $state['job'] ) {
                $state['job']['error'] = true;
                update_option( self::STATE, $state, false );
            }
        } finally {
            delete_option( self::LOCK );
        }
    }

    private static function notify( $state ) {
        $config = self::config();
        $run = $state['latest'];
        $alert = $config['alerts'] && ( $run['declines'] || $run['new_errors'] );
        if ( ! $alert && ! $config['summary'] ) { return; }
        $subject = $alert ? __( 'Performance audit · deterioration detected', 'mbr-performance' ) : __( 'Performance audit summary', 'mbr-performance' );
        $body = MBRPE_Audit_Report::summary( $run ) . "\n\n" . admin_url( 'admin.php' . self::TAB );
        $state['latest']['mail'] = (bool) wp_mail( get_option( 'admin_email' ), $subject . ' · ' . wp_parse_url( home_url(), PHP_URL_HOST ), $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
        update_option( self::STATE, $state, false );
    }

    private static function verify() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( esc_html__( 'Administrator access required.', 'mbr-performance' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'mbrpe_audit_' . get_current_blog_id(), 'audit_nonce' );
    }

    public static function progress() {
        self::verify();
        $id = $_POST['run'] ?? '';
        if ( $id && ( self::state()['job']['id'] ?? '' ) === $id ) { self::tick(); }
        $job = self::state()['job'];
        wp_send_json_success( array(
            'reload' => ! $job || $id !== $job['id'] || 'running' !== get_option( self::CONTROL ),
            'total' => $job['total'] ?? 0, 'processed' => $job['processed'] ?? 0,
        ) );
    }

    public static function handle() {
        self::verify();
        $input = wp_unslash( $_POST );
        $op = $input['op'] ?? '';
        $state = self::state();
        $latest = $state['latest'];
        $run = $input['run'] ?? '';
        $status = 'stale';
        if ( 'start' === $op ) {
            $status = self::start();
        } elseif ( 'configure' === $op && in_array( $input['frequency'] ?? '', array( 'off', 'daily', 'weekly', 'monthly' ), true ) ) {
            update_option( self::CONFIG, array(
                'frequency' => $input['frequency'], 'summary' => ! empty( $input['summary'] ), 'alerts' => ! empty( $input['alerts'] ),
            ), false );
            wp_clear_scheduled_hook( self::SCHEDULED );
            self::schedule();
            $status = 'configured';
        } elseif ( $state['job'] && $run === $state['job']['id'] && in_array( $op, array( 'pause', 'resume', 'cancel', 'step' ), true ) ) {
            if ( 'cancel' !== get_option( self::CONTROL ) ) {
                if ( 'pause' === $op ) {
                    update_option( self::CONTROL, 'paused', false );
                    wp_clear_scheduled_hook( self::BATCH );
                } elseif ( 'step' === $op ) {
                    self::tick();
                } else {
                    update_option( self::CONTROL, 'cancel' === $op ? 'cancel' : 'running', false );
                    self::queue();
                    if ( 'cancel' === $op ) { self::tick(); }
                }
                $status = $op;
            }
        } elseif ( $latest && $run === $latest['id'] ) {
            if ( in_array( $op, array( 'pdf', 'csv' ), true ) ) {
                MBRPE_Audit_Report::download( $latest, $op );
                exit;
            }
            if ( 'fix' === $op || 'bulk' === $op ) {
                $status = self::review( $latest, $input );
                if ( in_array( $status, array( 'review', 'failed' ), true ) ) {
                    wp_safe_redirect( admin_url( 'admin.php?page=mbr-performance&tab=smart&smart_status=' . $status ) );
                    exit;
                }
            }
        }
        wp_safe_redirect( admin_url( 'admin.php' . self::TAB . '&audit_status=' . $status ) );
        exit;
    }

    private static function review( $run, $input ) {
        $keys = array();
        if ( 'fix' === $input['op'] ) {
            $page = MBRPE_Audit_Store::find( $run['id'], absint( $input['page_id'] ?? 0 ) );
            if ( ! $page || null === $page['score'] ) { return 'stale'; }
            $paths = array( $page['path'] );
        } else {
            $keys = $input['keys'] ?? array();
            if ( ! is_array( $keys ) || ! $keys || count( $keys ) > count( $run['fixes'] ) ) { return 'select'; }
            $paths = $extras = array();
            foreach ( $keys as $key ) {
                if ( ! is_string( $key ) || empty( $run['fixes'][ $key ] ) ) { return 'select'; }
                $samples = $run['fixes'][ $key ]['samples'];
                if ( ! array_intersect( $samples, $paths ) ) { $paths[] = $samples[0]; }
                $extras = array_merge( $extras, $samples );
            }
            if ( count( $paths ) > 3 ) { return 'split'; }
            $paths = array_slice( array_unique( array_merge( $paths, $extras ) ), 0, 3 );
        }
        return MBRPE_Smart::from_audit( $paths, $keys, $input['session'] ?? '' );
    }

    public static function summary() {
        $state = self::state();
        $result = $state['latest'];
        $line = $state['job'] ? __( 'An audit is in progress.', 'mbr-performance' ) : __( 'Compare your public pages and find shared opportunities.', 'mbr-performance' );
        if ( $result && ! $state['job'] ) {
            $line = sprintf( __( '%1$d pages checked · %2$d failed · %3$d down five points or more', 'mbr-performance' ), $result['processed'], $result['failed'], $result['declines'] );
        }
        echo '<p class="mbr-audit-summary"><a href="' . esc_url( self::TAB ) . '">' . esc_html__( 'Site-wide Audit', 'mbr-performance' ) . ' →</a> ' . esc_html( $line ) . '</p>';
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $state = self::state();
        $job = $state['job'];
        $run = $state['latest'];
        $config = self::config();
        $control = get_option( self::CONTROL, '' );
        $args = array();
        foreach ( array( 'q', 'sort', 'order', 'filter', 'source', 'ap', 'inspect', 'audit_status' ) as $key ) {
            if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
                $args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
            }
        }
        $session = MBRPE_Smart::state();
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/audit.php';
    }
}

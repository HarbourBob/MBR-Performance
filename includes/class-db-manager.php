<?php
/** Database Performance Manager. All new monitoring and maintenance is opt-in. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_DB_Manager {
    const TABS = array( 'db-dashboard','db-plugins','db-autoload','db-orphans','db-recovery','db-doctor' );
    const INVENTORY = 'mbrpe_db_inventory';
    const HISTORY = 'mbrpe_db_snapshots';
    const MONITOR = 'mbrpe_db_monitor';
    const LOG = 'mbrpe_db_activity';
    const ALERT = 'mbrpe_db_alert';
    const LOCK = 'mbrpe_db_lock';

    const MAINTENANCE = array( 'clean_revisions','delete_post_meta','delete_comment_meta','delete_relationships','delete_term_meta',
        'delete_expired_transients','delete_all_transients','optimize_tables','convert_innodb','repair_tables','db_cleanup_run' );

    public static function register() {
        add_filter( 'pre_update_option_mbrpe_options', array( __CLASS__, 'save_backup' ) );
        add_action( 'wp_ajax_mbrpe_db_manager', array( __CLASS__,'ajax' ) );
        add_action( 'mbrpe_db_daily', array( __CLASS__,'daily' ) );
        add_action( 'mbrpe_db_expire', array( __CLASS__,'expiry' ) );
        add_action( 'admin_init', array( __CLASS__,'schedule' ) );
        foreach ( self::MAINTENANCE as $action ) {
            add_action( 'wp_ajax_mbrpe_' . $action, array( __CLASS__,'backup' ), 1 );
        }
    }

    private static function backup_key() {
        return 'mbrpe_db_backup_until_' . get_current_blog_id();
    }

    public static function backup_until() {
        $until = (int) get_user_meta( get_current_user_id(), self::backup_key(), true );
        return $until > time() ? $until : 0;
    }

    // Runs even when only the confirmation changes and WordPress skips the option write.
    // Keep personal confirmation out of shared settings, exports and rollback snapshots.
    public static function save_backup( $options ) {
        $choice = $_POST['mbrpe_db_backup'] ?? null;
        if ( ! in_array( $choice, array( '0', '1' ), true )
            || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
            || 'mbrpe_options' !== ( $_POST['option_page'] ?? '' )
            || 'update' !== ( $_POST['action'] ?? '' )
            || ! is_array( $_POST['mbrpe_options']['database'] ?? null )
            || ! MBRPE_Settings_History::allowed()
            || ! is_string( $_POST['_wpnonce'] ?? null )
            || ! wp_verify_nonce( $_POST['_wpnonce'], 'mbrpe_options-options' ) ) {
            return $options;
        }

        if ( '1' === $choice ) {
            update_user_meta( get_current_user_id(), self::backup_key(), time() + DAY_IN_SECONDS );
        } else {
            delete_user_meta( get_current_user_id(), self::backup_key() );
        }
        return $options;
    }

    public static function backup() {
        check_ajax_referer( 'mbrpe_nonce', 'nonce' );
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message'=>'Manual database maintenance requires an administrator and a POST request.' ) );
        }

        // Older admin scripts omit this field. Only a current confirmation for this
        // site and user can cover an omitted value. Never override an explicit off.
        $missing = ! array_key_exists( 'db_backup', $_POST );
        $choice = $missing ? null : $_POST['db_backup'];
        if ( '1' === $choice ) { return; }
        if ( '0' === $choice ) {
            wp_send_json_error( array( 'message'=>'The backup switch is off. Verify your current backup and turn on the switch at the top of Database settings.' ) );
        }
        if ( $missing || 'saved' === $choice ) {
            if ( self::backup_until() ) { return; }
            $message = $missing
                ? 'No backup confirmation was received. Verify your backup, turn on the switch and select Save Changes before trying again.'
                : 'Your saved backup confirmation has expired or was cleared. Reopen Database settings, verify your backup and save a new confirmation.';
            wp_send_json_error( array( 'message'=>$message ) );
        }
        wp_send_json_error( array( 'message'=>'Unrecognised backup confirmation. Check the installed plugin version and clear any cached admin scripts.' ) );
    }

    public static function check( $ok, $message ) {
        if ( ! $ok ) { throw new RuntimeException( $message ); }
    }

    public static function log( $action, $count, $bytes = 0, $details = array() ) {
        $rows = get_option( self::LOG, array() );
        array_unshift( $rows, array( 'time'=>time(), 'user'=>get_current_user_id(), 'action'=>$action,
            'count'=>(int) $count, 'bytes'=>(int) $bytes, 'details'=>$details ) );
        update_option( self::LOG, array_slice( $rows, 0, 200 ), false );
    }

    public static function config() {
        return (array) get_option( self::MONITOR, array() ) + array( 'daily'=>false,'alerts'=>false,'threshold'=>10 );
    }

    public static function schedule() {
        $jobs = array( 'mbrpe_db_daily'=>self::config()['daily'], 'mbrpe_db_expire'=>! empty( get_option( MBRPE_DB_Recovery::INDEX ) ) );
        foreach ( $jobs as $name=>$needed ) {
            $scheduled = wp_next_scheduled( $name );
            if ( $needed && ! $scheduled ) { wp_schedule_event( time()+DAY_IN_SECONDS, 'daily', $name ); }
            elseif ( ! $needed && $scheduled ) { wp_clear_scheduled_hook( $name ); }
        }
    }

    public static function stop() {
        wp_clear_scheduled_hook( 'mbrpe_db_daily' );
        wp_clear_scheduled_hook( 'mbrpe_db_expire' );
    }

    /** Serialize manager jobs per site, including cron. */
    private static function locked( $callback ) {
        $start = (int) get_option( self::LOCK, 0 );
        if ( $start && $start < time()-600 ) { delete_option( self::LOCK ); }
        $now = time();
        self::check( add_option( self::LOCK, $now, '', false ), 'Another database check is running. Try again shortly.' );
        try {
            return $callback();
        } finally {
            if ( $now === (int) get_option( self::LOCK ) ) { delete_option( self::LOCK ); }
        }
    }

    public static function expiry() {
        try { self::locked( array( 'MBRPE_DB_Recovery','expire' ) ); self::schedule(); }
        catch ( RuntimeException $e ) { /* Retry with the next scheduled check. */ }
    }

    public static function daily() {
        if ( ! self::config()['daily'] ) { return; }
        try { self::locked( array( __CLASS__,'scan' ) ); }
        catch ( RuntimeException $e ) { self::log( 'Daily scan unavailable', 0 ); }
    }

    public static function growth( $total, $prior ) {
        return null !== $total && $prior > 0 ? round( 100 * ( $total - $prior ) / $prior, 2 ) : null;
    }

    public static function scan() {
        global $wpdb;
        $previous = $wpdb->suppress_errors();
        try { $report = MBRPE_DB_Audit::scan(); }
        finally { $wpdb->suppress_errors( $previous ); }
        $config = self::config();
        $days = get_option( self::HISTORY, array() );
        $today = current_time( 'Y-m-d' );
        $cut = gmdate( 'Y-m-d', strtotime( $today . ' UTC' ) - 89*DAY_IN_SECONDS );
        $days = array_filter( $days, static function ( $day ) use ( $cut,$today ) { return $day >= $cut && $day <= $today; }, ARRAY_FILTER_USE_KEY );
        ksort( $days );
        $yesterday = $days;
        unset( $yesterday[ $today ] );
        $prior = end( $yesterday );
        $total = $report['total'];
        $growth = self::growth( $total, $prior['total'] ?? 0 );
        $breach = null !== $growth && $growth >= $config['threshold'];
        $report['growth'] = $growth;
        $report['since'] = $prior['time'] ?? null;
        $report['score'] = MBRPE_DB_Audit::score( $report['auto']['bytes'], array_sum( $report['queue']['counts'] ) - $report['queue']['counts']['expired'],
            $report['queue']['counts']['expired'], $breach );
        $report['id'] = wp_generate_uuid4();
        $point = array( 'time'=>$report['time'], 'total'=>$total, 'auto'=>$report['auto']['bytes'],
            'weight'=>array_column( array_slice( $report['owners'], 0, 60 ), 'bytes', 'id' ),
            'logs'=>array_column( array_slice( $report['logs'], 0, 30 ), 'bytes', 'name' ) );
        foreach ( $report['logs'] as &$log ) {
            $log['growth'] = self::growth( $log['bytes'], $prior['logs'][ $log['name'] ] ?? 0 );
        }
        unset( $log );
        $last = get_option( self::INVENTORY, array() );
        if ( $last ) {
            $report['before'] = array( 'time'=>$last['time'],'total'=>$last['total'],'auto'=>$last['auto']['bytes'],
                'bytes'=>$last['queue']['bytes'],'score'=>$last['score']['health'] );
        }
        $days[ $today ] = $point;
        self::check( update_option( self::INVENTORY, $report, false ), 'Unable to save the database report.' );
        update_option( self::HISTORY, $days, false );
        if ( $config['alerts'] && $breach ) {
            update_option( self::ALERT, array( 'time'=>time(),'growth'=>$growth,'since'=>$report['since'],'threshold'=>$config['threshold'] ), false );
        } elseif ( null !== $growth ) { delete_option( self::ALERT ); }
    }

    public static function guardian_notice() {
        $alert = get_option( self::ALERT );
        echo '<p><a href="?page=mbr-performance&amp;tab=db-dashboard">' . esc_html__( 'Database growth and monitoring', 'mbr-performance' ) . ' →</a>';
        if ( $alert ) {
            echo ' <strong>' . esc_html( sprintf( 'Database grew %.2f%% since %s. Alert threshold %d%%.', $alert['growth'],
                wp_date( 'j M Y', $alert['since'] ), $alert['threshold'] ) ) . '</strong>';
        }
        echo '</p>';
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $config = array(
            'tab'=>$tab,'tabs'=>array_intersect_key( MBRPE_Admin::get_tab_labels(), array_flip( self::TABS ) ),
            'url'=>admin_url( 'admin-ajax.php' ), 'nonce'=>wp_create_nonce( 'mbrpe_db_manager_' . get_current_blog_id() ),
            'editable'=>self::editable(), 'today'=>current_time( 'Y-m-d' ),
        );
        echo '<section id="mbr-db" class="mbr-performance-section mbr-smart" data-config="' . esc_attr( wp_json_encode( $config ) ) . '"><h2>'
            . esc_html( $config['tabs'][ $tab ] ) . '</h2><div id="db-app">Loading database tools…</div></section>';
    }

    private static function editable() {
        return MBRPE_Smart::allowed() && ( ! is_multisite() || current_user_can( 'manage_network_options' ) );
    }

    private static function state() {
        $undo = get_option( MBRPE_DB_Recovery::UNDO, array() );
        $vault = get_option( MBRPE_DB_Recovery::INDEX, array() );
        foreach ( $undo as &$entry ) { unset( $entry['digest'] ); }
        unset( $entry );
        foreach ( $vault as &$entry ) { unset( $entry['digest'] ); }
        unset( $entry );
        return array(
            'report'=>get_option( self::INVENTORY, null ), 'days'=>get_option( self::HISTORY, array() ),
            'undo'=>$undo,'vault'=>$vault,'config'=>self::config(),'alert'=>get_option( self::ALERT, null ),
            'history'=>get_option( self::LOG, array() ), 'next'=>wp_next_scheduled( 'mbrpe_db_daily' ),
        );
    }

    public static function dispatch( $in ) {
        $op = $in['op'] ?? '';
        if ( 'state' === $op ) { return self::state(); }
        return self::locked( static function () use ( $in,$op ) {
            if ( 'scan' === $op ) { self::scan(); return self::state(); }
            self::check( self::editable(), 'Site maintenance is restricted by network permissions.' );
            $report = get_option( self::INVENTORY, array() );
            if ( in_array( $op, array( 'preview','disable' ), true ) ) {
                self::check( ! empty( $report['id'] ) && $report['id'] === ( $in['scan'] ?? '' ) && $report['time'] > time()-1800, 'Run a fresh scan before reviewing these records.' );
            }
            if ( 'preview' === $op ) { return MBRPE_DB_Recovery::preview( $in, $report ); }
            self::check( true === ( $in['confirm'] ?? false ), 'Explicit confirmation required.' );
            if ( 'export' === $op ) { return MBRPE_DB_Recovery::export( $in ); }
            if ( 'configure' === $op ) {
                $limit = $in['threshold'] ?? null;
                self::check( is_int( $limit ) && $limit >= 1 && $limit <= 100, 'Choose a growth threshold between 1 and 100 percent.' );
                $config = array( 'daily'=>true === ( $in['daily'] ?? false ), 'alerts'=>true === ( $in['alerts'] ?? false ), 'threshold'=>$limit );
                update_option( self::MONITOR, $config, false );
                delete_option( self::ALERT );
                self::schedule();
                return self::state();
            }
            switch ( $op ) {
                case 'disable':
                case 'undo':
                    MBRPE_DB_Recovery::toggle( $in, $report, 'undo' === $op );
                    break;
                case 'move':
                    MBRPE_DB_Recovery::quarantine( $in );
                    self::schedule();
                    break;
                case 'restore':
                    MBRPE_DB_Recovery::restore( $in );
                    self::schedule();
                    break;
                default: throw new RuntimeException( 'Unknown database operation.' );
            }
            // Invalidate selectable rows even when a subsequent rescan fails.
            $report['id'] = '';
            $report['time'] = $report['time'] ?? 0;
            if ( isset( $report['score'] ) ) { update_option( self::INVENTORY, $report, false ); }
            try { self::scan(); }
            catch ( RuntimeException $e ) { return self::state() + array( 'warning'=>'Change saved. Run a new scan to refresh the report.' ); }
            return self::state();
        } );
    }

    public static function ajax() {
        check_ajax_referer( 'mbrpe_db_manager_' . get_current_blog_id(), 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_send_json_error( 'Administrator access required.', 403 );
        }
        try {
            $payload = $_POST['payload'] ?? null;
            $in = is_string( $payload ) && strlen( $payload ) <= 12000 ? json_decode( wp_unslash( $payload ), true, 8 ) : null;
            self::check( is_array( $in ), 'Invalid request.' );
            wp_send_json_success( self::dispatch( $in ) );
        } catch ( RuntimeException $e ) {
            wp_send_json_error( $e->getMessage() );
        }
    }
}


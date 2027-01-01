<?php
/** On-demand server profiling. Measurements and report history stay on the current site. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Server {
    const TABS = array( 'server','server-plugins','server-db','server-api','server-cron','server-doctor' );
    const HISTORY = 'mbrpe_server_reports';
    const AUDIT = 'mbrpe_server_audit';

    public static function register() {
        add_action( 'wp_ajax_mbrpe_server', array( __CLASS__,'ajax' ) );
        if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
            add_action( 'wp_loaded',array( 'MBRPE_Server_Cron','observe' ),PHP_INT_MAX );
        }
    }

    public static function history() {
        return array_values( (array) get_option( self::HISTORY,array() ) );
    }

    private static function summaries( $reports ) {
        return array_map( static function( $r ){
            return array_intersect_key( $r,array_flip( array( 'id','path','time','score','php','ttfb','total','peak','sql' ) ) );
        },$reports );
    }

    /** Penalties use only page metrics. Individual plugin attribution is deliberately excluded. */
    public static function score( $r ) {
        $milliseconds = $r['php'];
        $points = ( $milliseconds >= 1500 ? 35 : ( $milliseconds >= 800 ? 22 : ( $milliseconds >= 400 ? 10 : 0 ) ) );
        $points += $r['ttfb'] >= 1800 ? 25 : ( $r['ttfb'] >= 800 ? 15 : 0 );
        $points += $r['total'] >= 200 ? 15 : ( $r['total'] >= 100 ? 8 : 0 );
        $points += $r['sql'] >= 300 ? 15 : ( $r['sql'] >= 100 ? 8 : 0 );
        $points += $r['limit'] > 0 && $r['peak'] >= .8*$r['limit'] ? 10 : 0;
        return 100 - $points;
    }

    private static function report( $row ) {
        $result = array( 'report'=>$row,'guardian'=>null,'lab'=>null,'updates'=>array() );
        if ( $row ) {
            foreach ( MBRPE_Lab_History::index() as $id=>$entry ) {
                if ( $entry['path'] !== $row['path'] ) { continue; }
                $lab = get_option( 'mbrpe_lab_test_' . $id );
                $ttfb = $lab['variants'][0]['metrics']['ttfb'] ?? null;
                if ( is_numeric( $ttfb ) ) {
                    $result['lab'] = array( 'ttfb'=>$ttfb,'time'=>$lab['time'],'viewport'=>$lab['viewport'] );
                    break;
                }
            }
            $earlier = false;
            foreach ( self::history() as $other ) {
                if ( $other['path'] === $row['path'] && $other['time'] < $row['time'] ) { $earlier = $other; break; }
            }
            if ( $earlier ) {
                foreach ( MBRPE_Impact_Tracker::entries( MBRPE_Impact_Tracker::UPDATES ) as $event ) {
                    if ( $event['time'] > $earlier['time'] && $event['time'] <= $row['time'] ) {
                        $result['updates'][] = $event['name'] ?: $event['type'];
                    }
                }
                $result['updates'] = array_slice( array_unique( $result['updates'] ),0,8 );
            }
            foreach ( MBRPE_Guardian::results()['runs'] as $run ) {
                $response = $run['pages'][ $row['path'] ]['metrics']['response'] ?? null;
                if ( is_numeric( $response ) ) {
                    $result['guardian'] = array( 'ms'=>$response,'time'=>$run['time'] );
                    break;
                }
            }
        }
        return $result;
    }

    private static function start( $input ) {
        $path = is_string( $input['path'] ?? null ) ? MBRPE_Guardian_Scan::path( $input['path'] ) : '';
        if ( ! $path ) { throw new RuntimeException( 'Choose a public page on this site without a query string.' ); }
        $token = MBRPE_Smart_Preview::issue( array( $path ),array(),true,'current' );
        $job = array( 'user'=>get_current_user_id(),'expires'=>time()+120,'path'=>$path,'state'=>'ready' );
        if ( ! $token || ! set_transient( 'mbrpe_srv_' . $token,$job,120 ) ) {
            MBRPE_Smart_Preview::revoke( $token );
            throw new RuntimeException( 'Unable to prepare the private request.' );
        }
        return array( 'token'=>$token,'url'=>add_query_arg( 'mbrpe_smart',$token,MBRPE_RUM_Fixes::page_url( $path ) ) );
    }

    private static function collect( $input, $cancel ) {
        $key = $input['token'] ?? '';
        if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{32}$/D',$key ) ) { throw new RuntimeException( 'Invalid test reference.' ); }
        $job = get_transient( 'mbrpe_srv_' . $key );
        if ( ! $job || ! MBRPE_Server_Probe::valid( $job,$job['path'] ) ) { throw new RuntimeException( 'Test expired. Start a fresh profile.' ); }
        if ( ! $cancel && 'complete' !== $job['state'] ) { return array( 'pending'=>true ); }
        MBRPE_Smart_Preview::revoke( $key );
        delete_transient( 'mbrpe_srv_' . $key );
        if ( $cancel ) { return array(); }
        $row = $job['result'];
        $ttfb = $input['ttfb'] ?? '';
        $row['ttfb'] = is_numeric( $ttfb ) && $ttfb >= 0 && $ttfb <= 120000 ? round( (float) $ttfb,1 ) : null;
        $row['id'] = str_replace( '-', '', wp_generate_uuid4() );
        $row['score'] = self::score( $row );
        $rows = self::history();
        array_unshift( $rows,$row );
        $rows = array_slice( $rows,0,20 );
        if ( ! update_option( self::HISTORY,$rows,false ) ) { throw new RuntimeException( 'Cannot save profile.' ); }
        return self::report( $row ) + array( 'history'=>self::summaries( $rows ) );
    }

    public static function dispatch( $input ) {
        $op = $input['op'] ?? '';
        switch ( $op ) {
            case 'start': return self::start( $input );
            case 'cancel': case 'collect': return self::collect( $input,'cancel' === $op );
            case 'pages':
                $pages = array();
                foreach ( self::history() as $row ) {
                    foreach ( $row['plugins'] as $v ) {
                        if ( $v['name'] === ( $input['plugin'] ?? '' ) ) {
                            $pages[] = array( 'id'=>$row['id'],'path'=>$row['path'],'time'=>$row['time'],'ms'=>$v['ms'] );
                        }
                    }
                }
                return array( 'pages'=>$pages );
            case 'read':
                foreach ( self::history() as $row ) {
                    if ( $row['id'] === ( $input['id'] ?? '' ) ) { return self::report( $row ); }
                }
                throw new RuntimeException( 'Report no longer available. Refresh the page.' );
            case 'audit':
                $data = MBRPE_Server_Database::audit();
                update_option( self::AUDIT,$data,false );
                return array( 'audit'=>$data );
            case 'tasks': return array( 'cron'=>MBRPE_Server_Cron::inventory() );
            case 'observe': case 'stop': case 'run': case 'move':
                MBRPE_Server_Cron::manage( $op,$input );
                return array( 'cron'=>MBRPE_Server_Cron::inventory() );
            case 'clear':
                if ( '1' !== ( $input['confirm'] ?? '' ) || ! MBRPE_Smart::allowed() ) { throw new RuntimeException( 'Confirmation required.' ); }
                foreach ( array( self::HISTORY,self::AUDIT,MBRPE_Server_Cron::WINDOW,MBRPE_Server_Cron::SAMPLES ) as $name ) { delete_option( $name ); }
                return array();
        }
        throw new RuntimeException( 'Unknown profiler operation.' );
    }

    public static function ajax() {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message'=>'Administrator access required.' ),403 );
        }
        check_ajax_referer( 'mbrpe_server_' . get_current_blog_id(),'nonce' );
        try { $data = self::dispatch( wp_unslash( $_POST ) ); }
        catch ( RuntimeException $e ) { wp_send_json_error( array( 'message'=>$e->getMessage() ) ); return; }
        wp_send_json_success( $data );
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $rows = self::history();
        $row = $rows[0] ?? null;
        foreach ( $rows as $saved ) {
            if ( $saved['id'] === ( $_GET['profile'] ?? '' ) ) { $row = $saved; break; }
        }
        $path = is_string( $_GET['server_path'] ?? null ) ? MBRPE_Guardian_Scan::path( wp_unslash( $_GET['server_path'] ) ) : '';
        $paths = array();
        foreach ( MBRPE_Asset_Manager::page_choices() as $url=>$name ) {
            $key = MBRPE_Guardian_Scan::path( $url );
            if ( $key ) { $paths[ $key ] = $name; }
        }
        $config = self::report( $row ) + array(
            'ajax'=>admin_url( 'admin-ajax.php' ),'nonce'=>wp_create_nonce( 'mbrpe_server_' . get_current_blog_id() ),
            'tab'=>$tab,'paths'=>$paths,'path'=>$path ?: ( $row['path'] ?? MBRPE_Guardian_Scan::path( '/' ) ),
            'history'=>self::summaries( $rows ),'audit'=>get_option( self::AUDIT,null ),
            'cron'=>in_array( $tab,array( 'server-cron','server-doctor' ),true ) ? MBRPE_Server_Cron::inventory() : null,
            'allowed'=>MBRPE_Smart::allowed(),
        );
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/server.php';
    }
}


<?php
/** Local Command Centre. Only a completed run replaces the shared report. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Command_Centre {
    const REPORT = 'mbrpe_command';
    const LOCK = 'mbrpe_command_lock';
    const CRON = 'mbrpe_command_digest';
    const LIMIT = 12;

    public static function register() {
        add_action( 'wp_ajax_mbrpe_command', array( __CLASS__, 'ajax' ) );
        add_action( 'admin_post_mbrpe_command_export', array( 'MBRPE_Command_Report', 'download' ) );
        add_action( self::CRON, array( 'MBRPE_Command_Report', 'digest' ) );
    }

    public static function stop() {
        wp_clear_scheduled_hook( self::CRON );
    }

    public static function render( $tab ) {
        $config = array( 'tab'=>$tab, 'ajax'=>admin_url( 'admin-ajax.php' ), 'post'=>admin_url( 'admin-post.php' ),
            'nonce'=>wp_create_nonce( 'mbrpe_command_'.get_current_blog_id() ), 'limit'=>self::LIMIT,
            'store'=>'mbrpe.cc.'.get_current_blog_id().'.'.get_current_user_id() );
        ?>
        <div id="mbr-command" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
            <div id="cc-top"></div>
            <div id="cc-message" role="status" aria-live="polite">Opening Performance Command Centre…</div>
            <div id="cc-progress"></div>
            <div id="cc-main"></div>
            <noscript>Enable JavaScript for the Command Centre or open the <a href="?page=mbr-performance&amp;tab=overview">Classic Dashboard</a>.</noscript>
        </div>
        <?php
    }

    public static function ajax() {
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ||
            ! check_ajax_referer( 'mbrpe_command_'.get_current_blog_id(), 'nonce', false ) ) {
            wp_send_json_error( 'Refresh the page and check administrator access.',403 );
        }
        try {
            $raw = $_POST['payload'] ?? '';
            self::check( is_string( $raw ) && strlen( $raw ) < 48000, 'Invalid request size.' );
            $input = json_decode( wp_unslash( $raw ), true, 10 );
            self::check( is_array( $input ), 'Invalid request.' );
            $result = self::dispatch( $input );
        } catch ( RuntimeException $e ) {
            wp_send_json_error( $e->getMessage(),400 );
        } catch ( Throwable $e ) {
            wp_send_json_error( 'Check the site diagnostics and reload this tool.',500 );
        }
        wp_send_json_success( $result );
    }

    public static function check( $valid, $why ) {
        if ( ! $valid ) { throw new RuntimeException( $why ); }
    }

    // A visitor-derived aggregate cannot be reconstructed after RUM is cleared.
    public static function clear_rum() {
        $data = get_option( self::REPORT,array() );
        if ( ! empty( $data['latest']['vitals'] ) ) { delete_option( self::REPORT ); return; }
        if ( empty( $data['history'] ) ) { return; }
        $data['history'] = array_values( array_filter( $data['history'],static function ( $point ) {
            return ! isset( $point['values']['vitals'] );
        } ) );
        update_option( self::REPORT,$data,false );
    }

    private static function state() {
        $data = get_option( self::REPORT, array() );
        $latest = $data['latest'] ?? null;
        $history = array();
        foreach ( $data['history'] ?? array() as $point ) {
            if ( $point['time'] >= time() - 90*DAY_IN_SECONDS ) { unset( $point['issues'] ); $history[] = $point; }
        }
        $events = array();
        MBRPE_Impact_Tracker::refresh();
        foreach ( array_slice( MBRPE_Impact_Tracker::entries(),0,6,true ) as $id=>$change ) {
            $outcomes = array();
            foreach ( MBRPE_RUM::thresholds() as $metric=>$_ ) {
                $outcomes[ $metric ] = MBRPE_Impact_Tracker::outcome( $change,$metric );
            }
            $events[] = array( 'time'=>$change['time'], 'fields'=>array_values( $change['fields'] ), 'outcomes'=>$outcomes,
                'interrupted'=>! empty( $change['overlap'] ) || ! empty( $change['interrupted'] ) );
        }
        $stale = $latest && $latest['revision'] !== MBRPE_Smart::revision();
        $editable = MBRPE_Smart::allowed();
        if ( $latest && ! $stale ) {
            $choices = array();
            foreach ( $latest['actions'] as &$a ) {
                if ( ! $a['key'] ) { continue; }
                $usable = array();
                foreach ( $a['paths'] as $path ) {
                    if ( ! isset( $choices[ $path ] ) ) { $choices[ $path ] = MBRPE_Vitals_Test::choices( $path ); }
                    if ( ! $choices[ $path ][ $a['key'] ]['blocked'] ) { $usable[] = $path; }
                }
                if ( $usable ) { $a['paths'] = $usable; }
                else { $a['key'] = ''; }
            }
            unset( $a );
        }
        $checks = array();
        // Applying the same configuration twice can match two revisions.
        // Only the most recent settings change should offer a direct undo.
        $last = array_key_first( (array) get_option( MBRPE_Settings_History::OPTION,array() ) );
        foreach ( MBRPE_Vitals_Test::history() as $check ) {
            if ( empty( $check['snapshot'] ) ) { continue; }
            if ( $last !== $check['snapshot'] ) { unset( $check['restore'] ); }
            $check['label'] = MBRPE_Smart_Analysis::catalog()[ $check['key'] ][0] ?? $check['key'];
            $checks[] = $check;
        }
        $brand = MBRPE_Command_Report::brand();
        $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        return compact( 'latest','history','events','stale','editable','checks','brand','site' );
    }

    private static function page( $input ) {
        $entry = MBRPE_Cache_Probe::resolve( $input );
        self::check( ! MBRPE_Cache_Probe::excluded( $entry['path'],MBRPE_Page_Cache_Dropin::build_config() ),
            'This page is excluded or sensitive. Choose another public page.' );
        return array( 'id'=>$entry['id'], 'path'=>$entry['path'] );
    }

    private static function listing( $offset ) {
        $list = MBRPE_Cache_Probe::discover( $offset );
        $cfg = MBRPE_Page_Cache_Dropin::build_config();
        $list['pages'] = array_values( array_filter( $list['pages'], static function ( $p ) use ( $cfg ) {
            return ! MBRPE_Cache_Probe::excluded( $p['path'],$cfg );
        } ) );
        return $list;
    }

    private static function progress( $run ) {
        $step = count( $run['pages'] );
        return array( 'id'=>$run['id'], 'step'=>$step, 'total'=>count( $run['targets'] )+2,
            'label'=>array_keys( $run['targets'] )[ $step ] ?? 'Database inventory', 'database'=>array_key_exists( 'db',$run ) );
    }

    private static function step( $op, $in ) {
        $key = 'mbrpe_command_run_'.get_current_user_id();
        if ( 'begin' === $op ) {
            $targets = array();
            $items = $in['pages'] ?? null;
            if ( null === $items ) { $items = array_slice( self::listing(0)['pages'],0,3 ); }
            self::check( is_array( $items ) && $items && count( $items ) <= self::LIMIT, 'Choose 1 to 12 eligible public pages. Check permalink and cache exclusions.' );
            foreach ( $items as $item ) {
                $page = self::page( $item );
                $targets[ $page['path'] ] = $page;
            }
            $run = compact( 'targets' ) + array( 'id'=>wp_generate_uuid4(), 'pages'=>array(), 'revision'=>MBRPE_Smart::revision(),
                'previous'=>get_option( self::REPORT,array() )['latest']['id'] ?? '' );
        } else {
            $run = get_transient( $key );
            self::check( $run && $run['id'] === ( $in['id'] ?? null ), 'Scan expired or another scan started. Start again.' );
            if ( 'cancel' === $op ) { delete_transient( $key ); return array( 'cancelled'=>true ); }
            self::check( $run['revision'] === MBRPE_Smart::revision(), 'Settings changed. Start a new scan.' );
            $i = count( $run['pages'] );
            $db = array_key_exists( 'db',$run );
            self::check( ( $in['step'] ?? null ) === $i + (int) $db, 'Scan advanced in another tab. Reload the dashboard.' );
            if ( $i < count( $run['targets'] ) ) {
                $target = array_values( $run['targets'] )[ $i ];
                $path = $target['path'];
                try {
                    self::page( $target );
                    $r = MBRPE_Smart_Analysis::measure( $path,'',true,true );
                    if ( empty( $r['error'] ) ) { $r['audit'] = array( 'counts'=>$r['audit']['counts'] ); }
                } catch ( Throwable $e ) { $r = array( 'error'=>'Page unavailable or excluded. Check the final public URL.' ); }
                if ( empty( $r['error'] ) ) {
                    $disk = MBRPE_Dashboard::inspect( MBRPE_RUM_Fixes::page_url( $path ), MBRPE_Page_Cache_Dropin::build_config() );
                    $r['disk'] = $disk['copies'][0]['state'] ?? 'unavailable';
                    $r['expires'] = $disk['copies'][0]['expires'] ?? null;
                }
                $run['pages'][ $path ] = $r;
            } elseif ( ! $db ) {
                try { $run['db'] = MBRPE_Command_Analysis::database(); }
                catch ( Throwable $e ) { $run['db'] = null; }
            } else {
                $data = get_option( self::REPORT,array() );
                self::check( $run['previous'] === ( $data['latest']['id'] ?? '' ), 'A newer report is available. Refresh before rescanning.' );
                foreach ( $run['targets'] as $target ) { self::page( $target ); }
                $report = MBRPE_Command_Analysis::result( $run );
                self::check( update_option( self::REPORT,MBRPE_Command_Analysis::append( $data,$report ),false ), 'The report could not be saved.' );
                delete_transient( $key );
                return array( 'done'=>true );
            }
        }
        self::check( set_transient( $key,$run,15*MINUTE_IN_SECONDS ), 'Could not save scan progress.' );
        $p = self::progress( $run );
        if ( $p['database'] ) { ++$p['step']; $p['label'] = 'Scoring and recommendations'; }
        return $p;
    }

    public static function dispatch( $in ) {
        self::check( current_user_can( 'manage_options' ), 'Administrator access required.' );
        $op = $in['op'] ?? '';
        if ( 'state' === $op ) { return self::state(); }
        if ( 'pages' === $op ) { return self::listing( $in['offset'] ?? 0 ); }
        if ( 'cancel-test' === $op ) {
            return MBRPE_Vitals_Test::dispatch( array( 'op'=>'cancel', 'id'=>$in['id'] ?? '', 'path'=>$in['path'] ?? '' ) );
        }
        if ( in_array( $op,array( 'preview','apply' ),true ) ) {
            $report = get_option( self::REPORT,array() )['latest'] ?? null;
            self::check( $report && $report['id'] === ( $in['report'] ?? '' ) && $report['revision'] === MBRPE_Smart::revision() && MBRPE_Smart::allowed(),
                'Report or settings changed. Scan again and check permissions.' );
            $path = self::page( $in['page'] ?? array() )['path'];
            $action = array_column( $report['actions'],null,'id' )[ $in['key'] ?? '' ] ?? null;
            self::check( ! empty( $action['key'] ) && in_array( $path,$action['paths'],true ), 'Choose a recommended change and affected page.' );
            $in['path'] = $path;
            $in['command_key'] = $action['key'];
            $in['op'] = 'preview' === $op ? 'compare' : 'apply';
            return MBRPE_Vitals_Test::dispatch( $in );
        }
        self::check( in_array( $op,array( 'begin','step','cancel','settings','clear' ),true ), 'Unknown operation.' );
        $expiry = (int) get_option( self::LOCK,0 );
        if ( $expiry && $expiry < time() ) { delete_option( self::LOCK ); }
        self::check( add_option( self::LOCK,time()+120,'',false ), 'Another scan step is running. Try again shortly.' );
        try {
            if ( 'settings' === $op || 'clear' === $op ) {
                self::check( MBRPE_Smart::allowed(), 'Site changes are restricted.' );
                if ( 'settings' === $op ) { MBRPE_Command_Report::save( $in ); }
                else { delete_option( self::REPORT ); }
                return self::state();
            }
            return self::step( $op,$in );
        } finally { delete_option( self::LOCK ); }
    }
}

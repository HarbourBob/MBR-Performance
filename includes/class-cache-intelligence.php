<?php
/** Local cache measurements and opt-in scheduling. No requests on normal dashboard loads. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Cache_Intelligence {
    const TABS = array( 'cache-dashboard','cache-scan','cache-detective','cache-warming','cache-compare','cache-doctor' );
    const DATA = 'mbrpe_ci_data';
    const PREFS = 'mbrpe_ci_prefs';
    const CRON = 'mbrpe_ci_warm';
    const LOCK = 'mbrpe_ci_lock';
    const INTERVALS = array( 'manual','daily','twicedaily','hourly' );

    public static function register() {
        add_action( 'wp_ajax_mbrpe_cache_intelligence', array( __CLASS__, 'ajax' ) );
        add_action( self::CRON, array( __CLASS__, 'scheduled' ) );
        add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
        add_action( 'mbrpe_guardian_checked', array( __CLASS__, 'guardian' ) );
        add_filter( 'mbrpe_preload_urls', array( __CLASS__, 'prioritise' ), 90 );
        add_filter( 'mbrpe_preload_delay_ms', array( __CLASS__, 'delay' ), 10, 2 );
    }

    public static function prefs() {
        return get_option( self::PREFS, array() ) + array( 'schedule'=>'manual', 'priority'=>false, 'adaptive'=>false, 'guardian'=>false );
    }

    public static function stop() {
        wp_clear_scheduled_hook( self::CRON );
    }

    public static function schedule() {
        $interval = self::prefs()['schedule'];
        $due = wp_next_scheduled( self::CRON );
        if ( 'manual' === $interval ) {
            if ( $due ) { self::stop(); }
        } elseif ( ! $due && in_array( $interval, self::INTERVALS, true ) ) {
            $wait = array( 'hourly'=>3600, 'twicedaily'=>43200, 'daily'=>86400 );
            wp_schedule_event( time()+$wait[ $interval ], $interval, self::CRON );
        }
    }

    public static function scheduled() {
        if ( 'manual' !== self::prefs()['schedule'] ) { MBRPE_Page_Cache_Preload::start_if_idle(); }
    }

    /** A slow fetch adds a bounded pause. Never reduce an existing delay. */
    public static function delay( $pause, $ms ) {
        if ( ! self::prefs()['adaptive'] ) { return $pause; }
        return max( $pause, self::backoff( $ms ) );
    }

    public static function backoff( $ms ) {
        return $ms >= 2000 ? 4000 : ( $ms >= 1000 ? 2000 : ( $ms >= 500 ? 1000 : 0 ) );
    }

    public static function history() {
        $data = get_option( self::DATA, array() ) + array( 'days'=>array(), 'rows'=>array(), 'comparisons'=>array() );
        $today = current_time( 'Y-m-d' );
        $cutoff = gmdate( 'Y-m-d', strtotime( $today . ' UTC' ) - 89*DAY_IN_SECONDS );
        foreach ( $data['days'] as $key=>$day ) {
            if ( $key < $cutoff || $key > $today ) { unset( $data['days'][ $key ] ); }
        }
        foreach ( array( 'rows','comparisons' ) as $key ) {
            $data[ $key ] = array_filter( $data[ $key ], static function ( $row ) { return $row['time'] >= time()-90*DAY_IN_SECONDS; } );
        }
        return $data;
    }

    // Only lock the short read/modify/write, never a public HTTP request.
    private static function store( $change ) {
        $started = (int) get_option( self::LOCK );
        if ( $started && $started < time()-60 ) { delete_option( self::LOCK ); }
        MBRPE_Cache_Probe::check( add_option( self::LOCK, time(), '', false ), 'Another cache report is saving. Please retry.' );
        try {
            $data = self::history();
            $result = $change( $data );
            if ( ! update_option( self::DATA, $data, false ) && get_option( self::DATA ) !== $data ) {
                throw new RuntimeException( 'The report could not be saved.' );
            }
            return $result;
        } finally { delete_option( self::LOCK ); }
    }

    public static function record( $rows ) {
        return self::store( static function ( &$data ) use ( $rows ) {
            $today = current_time( 'Y-m-d' );
            $day = $data['days'][ $today ] ?? array( 'HIT'=>0,'MISS'=>0,'BYPASS'=>0,'UNKNOWN'=>0,'ERROR'=>0,'EXCLUDED'=>0,'STALE'=>0,'ms'=>0,'timed'=>0 );
            $last = null;
            foreach ( $rows as $row ) {
                $path = $row['path'];
                $old = $data['rows'][ $path ] ?? array();
                $row['misses'] = 'MISS' === $row['status'] ? 1 + (int) ( $old['misses'] ?? 0 ) : 0;
                $row['previous'] = $old['ms'] ?? null;
                $row['priorStatus'] = $old['status'] ?? '';
                $row['id'] = $row['id'] ?? ( $old['id'] ?? null );
                unset( $data['rows'][ $path ] );
                $data['rows'][ $path ] = $row;
                ++$day[ $row['status'] ];
                if ( null !== $row['ms'] ) { $day['ms'] += $row['ms']; ++$day['timed']; }
                $last = $row;
            }
            $data['rows'] = array_slice( $data['rows'], -500, null, true );
            $data['days'][ $today ] = $day;
            return $last;
        } );
    }

    /** Reuse only already-completed Guardian checks and its existing alert thresholds. */
    public static function guardian( $pages ) {
        if ( ! self::prefs()['guardian'] ) { return; }
        $cfg = MBRPE_Page_Cache_Dropin::build_config();
        $rows = array();
        foreach ( $pages as $path=>$page ) {
            if ( MBRPE_Guardian_Scan::path( $path ) !== $path ) { continue; }
            $excluded = MBRPE_Cache_Probe::excluded( $path, $cfg );
            $rows[] = array( 'path'=>$path,'time'=>$page['time'],'source'=>'Guardian',
                'status'=>$excluded ? 'EXCLUDED' : ( $page['error'] ? 'ERROR' : MBRPE_Cache_Probe::classify( $page['cache'] ) ),
                'reason'=>$excluded ? 'excluded-uri' : ( $page['error'] ? 'response' : '' ),
                'hints'=>array(), 'age'=>null, 'ms'=>$excluded ? null : ( $page['metrics']['response'] ?? null ) );
        }
        if ( $rows ) {
            try { self::record( $rows ); } catch ( RuntimeException $e ) { /* Guardian retains its independent report. */ }
        }
    }

    public static function score( $rows ) {
        $eligible = $hits = 0;
        foreach ( $rows as $row ) {
            if ( in_array( $row['status'], array( 'HIT','MISS','BYPASS','STALE' ), true ) ) {
                ++$eligible;
                if ( 'HIT' === $row['status'] ) { ++$hits; }
            }
        }
        return $eligible ? (int) round( 100*$hits/$eligible ) : null;
    }

    /** RUM counts are a popularity signal. Only reorder URLs already selected by the preloader. */
    private static function priorities() {
        global $wpdb;
        $rank = array();
        foreach ( MBRPE_Guardian::config()['paths'] as $path ) { $rank[ $path ] = 'Guardian'; }
        foreach ( array_reverse( self::history()['rows'] ) as $path=>$row ) {
            if ( $row['misses'] >= 2 && ! isset( $rank[ $path ] ) ) { $rank[ $path ] = 'Repeated misses'; }
        }
        if ( ! empty( mbrpe()->get_options( 'rum' )['enabled'] ) ) {
            $table = MBRPE_RUM::raw_table();
            $recent = $wpdb->get_results( $wpdb->prepare(
                "SELECT url_path, COUNT(*) AS samples FROM {$table} WHERE metric='LCP' AND created_at >= %s
                 GROUP BY url_path ORDER BY samples DESC, url_path ASC LIMIT 100",
                wp_date( 'Y-m-d H:i:s', time()-7*DAY_IN_SECONDS )
            ), ARRAY_A );
            foreach ( (array) $recent as $row ) {
                $path = $row['url_path'];
                if ( ! isset( $rank[ $path ] ) && MBRPE_RUM_Fixes::page_url( $path ) ) { $rank[ $path ] = (int) $row['samples'] . ' LCP samples'; }
            }
        }
        return $rank;
    }

    public static function prioritise( $urls ) {
        if ( ! self::prefs()['priority'] ) { return $urls; }
        $rank = self::priorities();
        $first = $rest = array();
        $cfg = MBRPE_Page_Cache_Dropin::build_config();
        foreach ( $urls as $url ) {
            if ( ! is_string( $url ) ) { continue; }
            $path = MBRPE_Guardian_Scan::path( $url );
            if ( $path && MBRPE_Cache_Probe::excluded( $path, $cfg ) ) { continue; }
            if ( isset( $rank[ $path ] ) && MBRPE_RUM_Fixes::page_url( $path ) === $url ) { $first[ $path ] = $url; }
            else { $rest[] = $url; }
        }
        $sorted = array();
        foreach ( $rank as $path=>$reason ) {
            if ( isset( $first[ $path ] ) ) { $sorted[] = $first[ $path ]; }
        }
        return array_merge( $sorted, $rest );
    }

    private static function progress() {
        $state = MBRPE_Page_Cache_Preload::read_state();
        $status = MBRPE_Page_Cache_Preload::status();
        $eta = null;
        if ( 'running' === $state['status'] && $state['offset'] > 0 ) {
            $eta = (int) ceil( max( 1, time()-$state['started'] ) / $state['offset'] * max( 0, $state['total']-$state['offset'] ) );
        }
        $errors = array();
        foreach ( $status['errors'] as $error ) {
            $path = MBRPE_Guardian_Scan::path( $error['url'] );
            if ( $path ) { $errors[] = array( 'path'=>$path,'message'=>wp_html_excerpt( wp_strip_all_tags( $error['message'] ), 160, '…' ) ); }
        }
        return array( 'errors'=>$errors, 'busy'=>$status['busy'], 'active'=>$status['active'], 'text'=>$status['headline'],
            'detail'=>$status['detail'], 'status'=>$status['status'], 'counts'=>$state['counts'], 'done'=>$state['offset'],
            'total'=>$state['total'], 'percent'=>$status['percent'], 'eta'=>$eta,'next'=>wp_next_scheduled( self::CRON ),
            'pause'=>MBRPE_Page_Cache_Preload::settings()['pause'] );
    }

    private static function environment() {
        $cfg = MBRPE_Page_Cache_Dropin::build_config();
        $stats = MBRPE_Page_Cache::stats();
        $dir = MBRPE_Page_Cache::cache_dir();
        $object = MBRPE_Object_Cache::is_connected();
        $issues = array();
        foreach ( MBRPE_Guardian::results()['issues'] as $issue ) {
            if ( ! $issue['dismissed'] && ( 'cache' === $issue['type'] || 'response' === $issue['metric'] || 'failure' === $issue['type'] ) ) {
                $issues[] = array( 'path'=>$issue['path'], 'type'=>$issue['type'], 'since'=>$issue['since'] );
            }
        }
        return array( 'enabled'=>$cfg['enabled'],'debug'=>$cfg['debug_header'],'ttl'=>$cfg['ttl'],
            'compare'=>$cfg['enabled'] && $cfg['debug_header'] && false === MBRPE_Page_Cache::query_key_for( MBRPE_Cache_Probe::CONTROL, $cfg ),
            'method'=>! $cfg['enabled'] ? 'Off' : ( MBRPE_Page_Cache_Rules::are_installed() ? 'Static rules' : ( MBRPE_Page_Cache_Dropin::is_active() ? 'PHP drop-in' : 'WordPress fallback' ) ),
            'writable'=>! is_dir( $dir ) ? null : wp_is_writable( $dir ), 'conflict'=>MBRPE_Page_Cache::competing_cache(),
            'object'=>$object ? 'Memcached connected' : ( wp_using_ext_object_cache() ? 'External drop-in' : 'Off' ),
            'objectFailed'=>! $object && ! empty( mbrpe()->get_options('cache')['memcached_enabled'] ),
            'stats'=>$stats, 'issues'=>$issues, 'watch'=>MBRPE_Guardian::config()['paths'], 'frequency'=>MBRPE_Guardian::config()['frequency'],
            'rum'=>! empty( mbrpe()->get_options('rum')['enabled'] ) );
    }

    private static function state() {
        $data = self::history();
        $data['today'] = current_time( 'Y-m-d' );
        $data['score'] = self::score( $data['rows'] );
        $data['rows'] = array_values( array_reverse( $data['rows'] ) );
        $data['comparisons'] = array_values( $data['comparisons'] );
        return $data + array( 'env'=>self::environment(), 'progress'=>self::progress(), 'prefs'=>self::prefs() );
    }

    /** Validate the pair structure before saving local browser measurements. */
    public static function comparison( $pairs ) {
        MBRPE_Cache_Probe::check( is_array( $pairs ) && in_array( count( $pairs ), array( 1,3,5 ), true ), 'Choose one, three or five pairs.' );
        $stats = array();
        foreach ( $pairs as $pair ) {
            foreach ( array( 'control','hit' ) as $key ) {
                $sample = $pair[ $key ] ?? null;
                MBRPE_Cache_Probe::check( is_array( $sample ) && is_string( $sample['status'] ?? null ) && ( 'control' === $key ? 'BYPASS' === ( $sample['status'] ?? '' ) : 'HIT' === MBRPE_Cache_Probe::classify( $sample['status'] ?? '' ) ), 'Unconfirmed cache comparison.' );
                foreach ( array( 'ttfb','total' ) as $metric ) {
                    $n = $sample[ $metric ] ?? null;
                    MBRPE_Cache_Probe::check( is_int( $n ) && $n > 0 && $n <= 60000, 'Missing or invalid browser timing.' );
                    $stats[ $key ][ $metric ][] = $n;
                }
                MBRPE_Cache_Probe::check( $sample['ttfb'] <= $sample['total'], 'Inconsistent timing.' );
            }
        }
        foreach ( $stats as &$values ) {
            foreach ( $values as &$list ) { sort( $list ); $list = $list[ intdiv( count( $list ), 2 ) ]; }
            unset( $list );
        }
        return array( 'time'=>time(),'count'=>count( $pairs ) ) + $stats;
    }

    public static function dispatch( $in ) {
        $op = $in['op'] ?? '';
        if ( 'state' === $op ) { return self::state(); }
        if ( 'progress' === $op ) { return self::progress(); }
        if ( 'discover' === $op ) { return MBRPE_Cache_Probe::discover( $in['offset'] ?? 0 ); }
        if ( 'rules' === $op ) { return MBRPE_Cache_Probe::rules( $in, MBRPE_Page_Cache_Dropin::build_config() ); }
        if ( 'scan' === $op ) {
            $page = MBRPE_Cache_Probe::resolve( $in );
            return self::record( array( MBRPE_Cache_Probe::scan( $page ) ) );
        }
        if ( 'prepare' === $op || 'compare' === $op ) {
            $page = MBRPE_Cache_Probe::resolve( $in );
            $cfg = MBRPE_Page_Cache_Dropin::build_config();
            MBRPE_Cache_Probe::check( $cfg['enabled'] && $cfg['debug_header'] && ! MBRPE_Cache_Probe::excluded( $page['path'], $cfg )
                && false === MBRPE_Page_Cache::query_key_for( MBRPE_Cache_Probe::CONTROL, $cfg ), 'Check exclusions, query rules and Send Debug Headers in Page Cache settings.' );
            if ( 'prepare' === $op ) { return array( 'url'=>$page['url'], 'control'=>MBRPE_Cache_Probe::CONTROL ); }
            $result = self::comparison( $in['pairs'] ?? null ) + array( 'path'=>$page['path'] );
            return self::store( static function ( &$data ) use ( $result ) {
                array_unshift( $data['comparisons'], $result );
                $data['comparisons'] = array_slice( $data['comparisons'], 0, 30 );
                return $result;
            } );
        }
        MBRPE_Cache_Probe::check( MBRPE_Smart::allowed() && true === ( $in['confirm'] ?? false ), 'Site settings permission and confirmation required.' );
        if ( 'configure' === $op ) {
            $schedule = $in['schedule'] ?? '';
            MBRPE_Cache_Probe::check( in_array( $schedule, self::INTERVALS, true ), 'Select a supported schedule.' );
            $prefs = array( 'schedule'=>$schedule );
            foreach ( array( 'priority','adaptive','guardian' ) as $name ) { $prefs[ $name ] = true === ( $in[ $name ] ?? false ); }
            $before = self::prefs();
            if ( $prefs !== $before ) {
                MBRPE_Cache_Probe::check( update_option( self::PREFS, $prefs, false ), 'Could not save preferences.' );
                if ( $schedule !== $before['schedule'] ) { self::stop(); }
            }
            self::schedule();
        } elseif ( 'start' === $op ) {
            MBRPE_Cache_Probe::check( MBRPE_Page_Cache_Preload::start_if_idle(), 'Enable page caching and preloading, or wait for the current pass to finish.' );
        } elseif ( 'stop' === $op ) {
            MBRPE_Page_Cache_Preload::stop();
        } elseif ( 'clear' === $op ) {
            self::store( static function ( &$data ) { $data = array( 'days'=>array(), 'rows'=>array(), 'comparisons'=>array() ); } );
        } else { throw new RuntimeException( 'Unknown action.' ); }
        return self::state();
    }

    public static function ajax() {
        check_ajax_referer( 'mbrpe_ci_' . get_current_blog_id(), 'nonce' );
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Administrator access required.', 403 );
        }
        try {
            $raw = $_POST['payload'] ?? null;
            $in = is_string( $raw ) && strlen( $raw ) <= 6000 ? json_decode( wp_unslash( $raw ), true, 8 ) : null;
            MBRPE_Cache_Probe::check( is_array( $in ), 'Invalid request.' );
            wp_send_json_success( self::dispatch( $in ) );
        } catch ( RuntimeException $error ) { wp_send_json_error( $error->getMessage() ); }
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $config = array( 'tab'=>$tab, 'tabs'=>array_intersect_key( MBRPE_Admin::get_tab_labels(), array_flip( self::TABS ) ),
            'url'=>admin_url( 'admin-ajax.php' ),'nonce'=>wp_create_nonce( 'mbrpe_ci_' . get_current_blog_id() ),
            'homePath'=>MBRPE_Guardian_Scan::path( home_url( '/' ) ),
            'editable'=>MBRPE_Smart::allowed(), 'today'=>current_time( 'Y-m-d' ) );
        echo '<section class="mbr-performance-section" id="mbr-ci" data-config="' . esc_attr( wp_json_encode( $config ) ) . '"><h2>'
            . esc_html( $config['tabs'][ $tab ] ) . '</h2><div id="ci-app">Loading cache tools…</div></section>';
    }
}


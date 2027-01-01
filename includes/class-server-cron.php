<?php
/** Inspect events without exposing their arguments. Only explicitly supported MBR jobs can be changed. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Server_Cron {
    const WINDOW = 'mbrpe_server_window';
    const SAMPLES = 'mbrpe_server_cron';
    const LOCK = 'mbrpe_server_job_lock';
    const SUPPORTED = array( 'mbrpe_guardian_scan', 'mbrpe_cache_expire' );

    private static function name( $hook ) {
        return preg_match( '/^[a-z0-9_.:\/-]{1,96}$/iD',$hook ) && ! preg_match( '/[a-z0-9]{24,}|[0-9]{8,}/i',$hook ) ? $hook : 'Private event';
    }

    private static function origin( $hook ) {
        global $wp_filter;
        $owners = array();
        foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $group ) {
            foreach ( $group as $entry ) {
                $ref = MBRPE_Server_Probe::reflect( $entry['function'] );
                if ( ! $ref ) { continue; }
                $file = $ref->getFileName();
                $owner = MBRPE_Server_Probe::owner( $file );
                if ( ! $owner && $file && 0 === strpos( wp_normalize_path( $file ),wp_normalize_path( ABSPATH . WPINC . '/' ) ) ) { $owner = 'WordPress'; }
                if ( $owner ) { $owners[ $owner ] = true; }
            }
        }
        return implode( ', ',array_slice( array_keys( $owners ),0,4 ) );
    }

    public static function inventory() {
        $samples = get_option( self::SAMPLES,array() );
        $rows = $owners = array();
        $now = time();
        $overdue = $frequent = $unknown = $total = 0;
        $allowed = MBRPE_Smart::allowed();
        foreach ( (array) _get_cron_array() as $time=>$events ) {
            foreach ( $events as $hook=>$list ) {
                foreach ( $list as $event ) {
                    ++$total;
                    $interval = (int) ( $event['interval'] ?? 0 );
                    $late = $time < $now - 300;
                    $often = $interval && $interval < 300;
                    $missing = ! has_action( $hook );
                    $overdue += (int) $late;
                    $frequent += (int) $often;
                    $unknown += (int) $missing;
                    if ( count( $rows ) >= 500 ) { continue; }
                    $owners[ $hook ] = $owners[ $hook ] ?? self::origin( $hook );
                    $managed = $allowed && ! $missing && $interval && empty( $event['args'] ) && in_array( $hook,self::SUPPORTED,true );
                    $rows[] = array( 'hook'=>self::name( $hook ),'time'=>(int) $time,'interval'=>$interval,'owner'=>$owners[ $hook ],
                        'late'=>$late,'often'=>(bool) $often,'missing'=>$missing,'managed'=>$managed,'sample'=>$samples[ md5( $hook ) ] ?? null );
                }
            }
        }
        return compact( 'rows','total','overdue','frequent','unknown','allowed' ) + array( 'until'=>(int) get_option( self::WINDOW,0 ) );
    }

    private static function record( $hook,$start ) {
        $samples = get_option( self::SAMPLES,array() );
        $samples = array( md5( $hook )=>array( 'time'=>time(),'ms'=>round( ( microtime( true ) - $start ) * 1000,2 ) ) ) + $samples;
        update_option( self::SAMPLES,array_slice( $samples,0,100,true ),false );
    }

    /** Only called in wp-cron.php. Attach timers to due hooks with callbacks, never to abandoned hooks. */
    public static function observe() {
        $until = (int) get_option( self::WINDOW,0 );
        if ( $until <= time() ) { return; }
        $due = array();
        foreach ( (array) _get_cron_array() as $timestamp=>$events ) {
            if ( $timestamp > time()+5 ) { break; }
            foreach ( array_keys( $events ) as $hook ) { $due[ $hook ] = true; }
        }
        foreach ( array_slice( array_keys( $due ),0,100 ) as $hook ) {
            if ( ! has_action( $hook ) || 'all' === $hook ) { continue; }
            $timer = (object) array( 'start'=>0 );
            add_action( $hook,static function() use ( $timer,$until ){
                if ( time() < $until ) { $timer->start = microtime( true ); }
            },PHP_INT_MIN,0 );
            add_action( $hook,static function() use ( $timer,$hook ){
                if ( $timer->start ) {
                    $start = $timer->start;
                    $timer->start = 0;
                    self::record( $hook,$start );
                }
            },PHP_INT_MAX,0 );
        }
    }

    public static function manage( $op,$input ) {
        if ( ! MBRPE_Smart::allowed() || '1' !== ( $input['confirm'] ?? '' ) ) { throw new RuntimeException( 'Confirm this operation first.' ); }
        if ( 'observe' === $op || 'stop' === $op ) {
            update_option( self::WINDOW,'observe' === $op ? time()+1800 : 0,false );
            return;
        }
        $hook = $input['hook'] ?? '';
        $when = absint( $input['time'] ?? 0 );
        if ( ! in_array( $hook,self::SUPPORTED,true ) || ! $when || ! has_action( $hook ) || ! in_array( $op,array( 'run','move' ),true ) ) {
            throw new RuntimeException( 'This task is read-only.' );
        }
        $stamp = get_option( self::LOCK,0 );
        if ( $stamp && $stamp < time()-600 ) { delete_option( self::LOCK ); }
        if ( ! add_option( self::LOCK,time(),'',false ) ) { throw new RuntimeException( 'A task is already running.' ); }
        try {
            $event = wp_get_scheduled_event( $hook,array(),$when );
            if ( ! $event || ! $event->schedule || ! empty( $event->args ) || wp_next_scheduled( $hook ) !== $when || get_transient( 'doing_cron' ) ) {
                throw new RuntimeException( 'Schedule changed or WP-Cron is busy. Refresh the list and try again.' );
            }
            if ( 'run' === $op ) {
                $start = microtime( true );
                do_action( $hook );
                self::record( $hook,$start );
                return;
            }
            $delay = absint( $input['delay'] ?? 0 );
            if ( ! in_array( $delay,array( 900,3600,86400 ),true ) ) { throw new RuntimeException( 'Choose a supported delay.' ); }
            $next = time()+$delay;
            if ( wp_get_scheduled_event( $hook,array(),$next ) || ! wp_schedule_event( $next,$event->schedule,$hook ) ) {
                throw new RuntimeException( 'Unable to add the new event. The original schedule was retained.' );
            }
            if ( ! wp_unschedule_event( $when,$hook ) ) {
                wp_unschedule_event( $next,$hook );
                throw new RuntimeException( 'Unable to move the original event. Recheck the schedule.' );
            }
        } finally { delete_option( self::LOCK ); }
    }
}


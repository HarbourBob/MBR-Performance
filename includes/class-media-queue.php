<?php
/** Bounded batches shared by the manual and scheduled workers. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Media_Queue {
    const JOB = 'mbrpe_media_job';
    const SETTINGS = 'mbrpe_media_config';
    const TICK = 'mbrpe_media_tick';
    const DAILY = 'mbrpe_media_daily';
    const NEW_FILE = 'mbrpe_media_upload';
    const CLEAN = 'mbrpe_media_expire';
    const LOCK = 'mbrpe_media_lock';

    public static function register() {
        add_action( self::TICK, array( __CLASS__,'worker' ) );
        add_action( self::DAILY, array( __CLASS__,'daily' ) );
        add_action( self::NEW_FILE, array( __CLASS__,'upload' ) );
        add_action( self::CLEAN, array( __CLASS__,'cleanup' ) );
        add_action( 'add_attachment', array( __CLASS__,'added' ) );
    }

    public static function schedule_daily() {
        if ( self::config()['daily'] && ! wp_next_scheduled( self::DAILY ) ) {
            wp_schedule_event( time()+DAY_IN_SECONDS,'daily',self::DAILY );
        }
    }

    private static function network_managed() {
        return is_multisite() && ( ! MBRPE_Multisite::allow_site_overrides() || MBRPE_Multisite::site_uses_network_defaults() );
    }

    public static function stop() {
        global $wpdb;
        $pending = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'mbrpe_media_preview_' ) . '%' ) );
        foreach ( (array) $pending as $name ) { self::expire( substr( $name, strlen( 'mbrpe_media_preview_' ) ) ); }
        foreach ( array( self::TICK,self::DAILY,self::NEW_FILE,self::CLEAN ) as $hook ) { wp_unschedule_hook( $hook ); }
        $job = self::job();
        if ( 'running' === $job['status'] ) { $job['status'] = 'paused'; update_option( self::JOB,$job,false ); }
        MBRPE_Media_Duplicates::restore_all();
    }

    public static function config() {
        return get_option( self::SETTINGS,array() ) + array(
            'profile'=>'balanced','format'=>'auto','quality'=>82,'width'=>2560,'height'=>2560,'minimum'=>10,'batch'=>3,'uploads'=>false,'daily'=>false,
        );
    }

    public static function clean( $input ) {
        $profile = $input['profile'] ?? '';
        $profiles = array( 'conservative'=>array( 92,3840 ),'balanced'=>array( 82,2560 ),'aggressive'=>array( 68,1920 ),'custom'=>array() );
        if ( ! is_string( $profile ) || ! isset( $profiles[ $profile ] ) || ! in_array( $input['format'] ?? null,array( 'auto','jpeg','webp','avif' ),true ) ) { throw new RuntimeException( 'Choose a profile and format.' ); }
        $out = array( 'profile'=>$profile,'format'=>$input['format'],'daily'=>! empty( $input['daily'] ),'uploads'=>! empty( $input['uploads'] ) );
        foreach ( array( 'quality'=>array( 30,100 ),'width'=>array( 160,8192 ),'height'=>array( 160,8192 ),'minimum'=>array( 1,90 ),'batch'=>array( 1,10 ) ) as $field=>$range ) {
            $n = filter_var( $input[ $field ] ?? '', FILTER_VALIDATE_INT );
            if ( false === $n || $n < $range[0] || $n > $range[1] ) { throw new RuntimeException( 'Enter a valid ' . $field . ' from ' . $range[0] . ' to ' . $range[1] . '.' ); }
            $out[ $field ] = $n;
        }
        if ( $profiles[ $profile ] ) {
            $out['quality'] = $profiles[ $profile ][0];
            $out['width'] = $out['height'] = $profiles[ $profile ][1];
        }
        return $out;
    }

    public static function configure( $input ) {
        $config = self::clean( $input );
        update_option( self::SETTINGS,$config,false );
        self::schedule_daily();
        if ( ! $config['daily'] ) { wp_clear_scheduled_hook( self::DAILY ); }
        if ( ! $config['uploads'] ) { wp_unschedule_hook( self::NEW_FILE ); }
    }

    public static function job() { return get_option( self::JOB,array( 'status'=>'idle' ) ); }

    public static function locked( $callback ) {
        $stamp = (int) get_option( self::LOCK,0 );
        if ( $stamp && $stamp < time()-600 ) { delete_option( self::LOCK ); }
        if ( ! add_option( self::LOCK,time(),'',false ) ) { throw new RuntimeException( 'A media batch is running. Try again in a moment.' ); }
        try { return $callback(); }
        finally { delete_option( self::LOCK ); }
    }

    private static function schedule() {
        if ( ! wp_next_scheduled( self::TICK ) ) { wp_schedule_single_event( time()+30,self::TICK ); }
    }

    public static function start( $type ) {
        global $wpdb;
        if ( in_array( self::job()['status'],array( 'running','paused' ),true ) ) { throw new RuntimeException( 'Finish or cancel the current job first.' ); }
        MBRPE_Media::install();
        $query = "SELECT MAX(ID) AS last_id,COUNT(*) AS total FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type LIKE 'image/%'";
        $counts = $wpdb->get_row( $query, ARRAY_A );
        if ( ! $counts ) { throw new RuntimeException( 'Cannot read the Media Library.' ); }
        $job = array( 'type'=>$type,'status'=>'running','started'=>time(),'last'=>(int) $counts['last_id'],'total'=>(int) $counts['total'],'cursor'=>0,
            'processed'=>0,'applied'=>0,'skipped'=>0,'saved'=>0,'notes'=>array(),'config'=>self::config() );
        update_option( self::JOB,$job,false );
        self::schedule();
    }

    public static function control( $action ) {
        $job = self::job();
        $states = array( 'pause'=>'paused','resume'=>'running','cancel'=>'cancelled' );
        if ( ! isset( $states[ $action ] ) || ! in_array( $job['status'],array( 'running','paused' ),true ) ) { throw new RuntimeException( 'No active job.' ); }
        $job['status'] = $states[ $action ];
        update_option( self::JOB,$job,false );
        if ( 'running' === $job['status'] ) { self::schedule(); }
        else { wp_clear_scheduled_hook( self::TICK ); }
    }

    private static function optimise( $id, $config ) {
        if ( get_post_meta( $id,MBRPE_Media_Image::META,true ) ) { throw new RuntimeException( 'Already optimised.' ); }
        $draft = MBRPE_Media_Image::generate( $id,$config['quality'],$config['width'],$config['height'],$config['format'] );
        $format = array_key_first( $draft['outputs'] );
        try {
            $saved = MBRPE_Media_Image::apply( $draft,$format,$config['minimum'] );
            unset( $draft['outputs'][ $format ] );
            MBRPE_Media::log( $id,'automatic',$saved );
            return $saved;
        } finally { MBRPE_Media_Image::remove( $draft['outputs'] ); }
    }

    public static function step() {
        global $wpdb;
        $job = self::job();
        if ( 'running' !== $job['status'] ) { return; }
        $scan = 'scan' === $job['type'];
        if ( ! $scan && self::network_managed() ) { self::control( 'pause' ); return; }
        $batch = $scan ? 12 : $job['config']['batch'];
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type LIKE 'image/%%' AND ID>%d AND ID<=%d ORDER BY ID LIMIT %d", $job['cursor'],$job['last'],$batch ) );
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Could not load the next batch.' ); }
        $start = microtime( true );
        $changed = 0;
        foreach ( $ids as $id ) {
            $id = (int) $id;
            try {
                if ( ! $scan ) {
                    $job['saved'] += self::optimise( $id,$job['config'] );
                    ++$job['applied'];
                    ++$changed;
                }
            } catch ( RuntimeException $e ) {
                ++$job['skipped'];
                array_unshift( $job['notes'], '#' . $id . ' · ' . $e->getMessage() );
                $job['notes'] = array_slice( $job['notes'],0,5 );
            }
            MBRPE_Media::index( $id );
            $job['cursor'] = $id;
            ++$job['processed'];
            update_option( self::JOB,$job,false );
            if ( microtime( true )-$start > 10 ) { break; }
        }
        if ( $changed ) { MBRPE_Media::changed( 'Automatic image optimisation' ); }
        if ( ! $ids || $job['cursor'] >= $job['last'] ) {
            $job['status'] = 'complete';
            $job['finished'] = time();
            $table = MBRPE_Media::table();
            $wpdb->query( "DELETE FROM $table WHERE id NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status='inherit')" );
            update_option( self::JOB,$job,false );
            wp_clear_scheduled_hook( self::TICK );
        } else { self::schedule(); }
    }

    public static function worker() {
        try { self::locked( array( __CLASS__,'step' ) ); }
        catch ( RuntimeException $e ) { if ( 'running' === self::job()['status'] ) { self::schedule(); } }
    }

    public static function daily() {
        if ( self::network_managed() || ! self::config()['daily'] || in_array( self::job()['status'],array( 'running','paused' ),true ) ) { return; }
        try { self::locked( static function(){ self::start( 'optimise' ); } ); }
        catch ( RuntimeException $e ) { return; }
    }

    public static function added( $id ) {
        if ( self::config()['uploads'] && wp_attachment_is_image( $id ) ) { wp_schedule_single_event( time()+60,self::NEW_FILE,array( $id ) ); }
    }

    public static function upload( $id ) {
        if ( self::network_managed() || ! self::config()['uploads'] ) { return; }
        try {
            self::locked( static function() use ( $id ) {
                try {
                    self::optimise( $id,self::config() );
                    MBRPE_Media::index( $id );
                    MBRPE_Media::changed( 'New upload optimised' );
                } catch ( RuntimeException $e ) { MBRPE_Media::log( $id,'skipped',0,array( 'reason'=>$e->getMessage() ) ); }
            } );
        } catch ( RuntimeException $e ) { wp_schedule_single_event( time()+120,self::NEW_FILE,array( $id ) ); }
    }

    public static function preview( $id, $input ) {
        $settings = self::clean( array( 'profile'=>'custom','batch'=>1,'minimum'=>1,'format'=>'auto' ) + $input );
        $draft = MBRPE_Media_Image::generate( $id,$settings['quality'],$settings['width'],$settings['height'] );
        $token = str_replace( '-', '', wp_generate_uuid4() );
        $draft['user'] = get_current_user_id();
        $draft['until'] = time()+900;
        if ( ! add_option( 'mbrpe_media_preview_' . $token,$draft,'',false ) || ! wp_schedule_single_event( $draft['until'],self::CLEAN,array( $token ) ) ) {
            MBRPE_Media_Image::remove( $draft['outputs'] );
            delete_option( 'mbrpe_media_preview_' . $token );
            throw new RuntimeException( 'Cannot schedule temporary file cleanup.' );
        }
        return array( 'token'=>$token,'outputs'=>$draft['outputs'],'source'=>$draft['source'] );
    }

    // Serialize cron cleanup with promotion so an expiring preview cannot vanish mid-apply.
    public static function cleanup( $token ) {
        try { self::locked( static function() use ( $token ){ self::expire( $token ); } ); }
        catch ( RuntimeException $e ) { wp_schedule_single_event( time()+120,self::CLEAN,array( $token ) ); }
    }

    public static function expire( $token ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/D',$token ) ) { return; }
        $draft = get_option( 'mbrpe_media_preview_' . $token );
        if ( ! $draft ) { return; }
        $active = get_post_meta( $draft['id'],MBRPE_Media_Image::META,true );
        foreach ( $draft['outputs'] as $key=>$f ) {
            if ( in_array( $f['name'],array_column( $active['files'] ?? array(),'name' ),true ) ) { unset( $draft['outputs'][ $key ] ); }
        }
        MBRPE_Media_Image::remove( $draft['outputs'] );
        delete_option( 'mbrpe_media_preview_' . $token );
    }

    public static function commit( $id, $input ) {
        $token = $input['token'] ?? '';
        $draft = is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/D',$token ) ? get_option( 'mbrpe_media_preview_' . $token ) : false;
        if ( ! $draft || $draft['user'] !== get_current_user_id() || $draft['id'] !== $id || $draft['until'] <= time() ) { throw new RuntimeException( 'Preview expired. Generate a fresh comparison.' ); }
        $saved = MBRPE_Media_Image::apply( $draft,sanitize_key( $input['format'] ?? '' ) );
        self::expire( $token );
        MBRPE_Media::log( $id,'applied',$saved );
    }
}


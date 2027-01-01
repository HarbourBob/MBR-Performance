<?php
/** Media Intelligence administration and indexed library inventory. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Media {
    const TABS = array( 'media','media-scan','media-visual','media-responsive','media-duplicates','media-auto' );
    const HISTORY = 'mbrpe_media_history';

    public static function register() {
        MBRPE_Media_Queue::register();
        add_action( 'wp_ajax_mbrpe_media', array( __CLASS__,'ajax' ) );
        add_action( 'delete_attachment', array( 'MBRPE_Media_Image','deleted' ) );
        add_action( 'init', static function(){
            register_post_status( 'mbrpe-hold',array( 'internal'=>true,'exclude_from_search'=>true,'label'=>'Media recovery' ) );
        } );
    }

    public static function frontend() {
        if ( ! get_option( 'mbrpe_media_enabled' ) ) { return; }
        add_filter( 'wp_get_attachment_image',array( 'MBRPE_Media_Image','picture' ),18,2 );
        foreach ( array( 'the_content','render_block','elementor/widget/render_content' ) as $hook ) {
            add_filter( $hook,array( 'MBRPE_Media_Image','picture' ),9,1 );
        }
    }

    public static function table() { global $wpdb; return $wpdb->prefix . 'mbrpe_media'; }

    public static function install() {
        if ( get_option( 'mbrpe_media_schema' ) ) { return; }
        global $wpdb;
        $t = self::table();
        $collation = $wpdb->get_charset_collate();
        if ( false === $wpdb->query( "CREATE TABLE IF NOT EXISTS $t (
            id bigint unsigned NOT NULL, filename varchar(255) NOT NULL,
            bytes bigint unsigned DEFAULT 0, storage bigint unsigned DEFAULT 0,
            width int unsigned DEFAULT 0, height int unsigned DEFAULT 0,
            checksum char(64) NOT NULL, visual varchar(48) NOT NULL,
            issues varchar(160) NOT NULL, estimate bigint unsigned DEFAULT 0,
            modern smallint DEFAULT 0, active bigint unsigned DEFAULT 0, extra bigint unsigned DEFAULT 0,
            PRIMARY KEY (id), KEY exact_image (checksum), KEY similar_image (visual), KEY weight (bytes)
        ) $collation" ) ) { throw new RuntimeException( 'Cannot initialise the local Media index.' ); }
        update_option( 'mbrpe_media_schema',1,false );
    }

    public static function index( $id ) {
        global $wpdb;
        self::install();
        if ( false === $wpdb->replace( self::table(),MBRPE_Media_Image::inspect( $id ) ) ) { throw new RuntimeException( 'Image index write failed.' ); }
    }

    public static function forget( $id ) {
        global $wpdb;
        if ( get_option( 'mbrpe_media_schema' ) ) { $wpdb->delete( self::table(),array( 'id'=>$id ) ); }
    }

    public static function item( $id, $row = null ) {
        $id = (int) $id;
        if ( ! $id || 'attachment' !== get_post_type( $id ) || 'inherit' !== get_post_field( 'post_status',$id ) ) { return null; }
        $row = $row ?: MBRPE_Media_Image::inspect( $id );
        unset( $row['checksum'],$row['visual'] );
        $row['thumb'] = wp_get_attachment_image_url( $id,'thumbnail' ) ?: '';
        $row['url'] = wp_get_attachment_url( $id ) ?: '';
        $row['edit'] = get_edit_post_link( $id,'raw' );
        $row['applied'] = (bool) get_post_meta( $id,MBRPE_Media_Image::META,true );
        return $row;
    }

    public static function summary() {
        global $wpdb;
        $t = self::table();
        $data = $wpdb->get_row( "SELECT COUNT(*) AS total,SUM(storage) AS storage,SUM(estimate) AS estimates,SUM(modern) AS modern,
            SUM(active) AS saved,SUM(extra) AS extra,SUM(CASE WHEN active>0 OR modern=1 THEN 1 ELSE 0 END) AS optimised,
            SUM(CASE WHEN issues LIKE '%large%' THEN 1 ELSE 0 END) AS large,
            SUM(CASE WHEN issues LIKE '%dimensions%' THEN 1 ELSE 0 END) AS dimensions,
            SUM(CASE WHEN issues LIKE '%broken%' OR issues LIKE '%thumbnail%' OR issues LIKE '%stale%' THEN 1 ELSE 0 END) AS broken,
            SUM(CASE WHEN checksum<>'' THEN 1 ELSE 0 END)-COUNT(DISTINCT NULLIF(checksum,'')) AS duplicates FROM $t",ARRAY_A );
        if ( ! $data ) { throw new RuntimeException( 'Media index unavailable.' ); }
        $data = array_map( 'intval',$data );
        $data['score'] = self::score( $data );
        $data['library'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type LIKE 'image/%'" );
        return $data;
    }

    public static function score( $data ) {
        if ( ! $data['total'] ) { return null; }
        $loss = 35*$data['broken'] + 20*$data['large'] + 15*$data['dimensions'] + 10*$data['duplicates'] + 20*( $data['total']-$data['optimised'] );
        return max( 0, (int) round( 100 - $loss/$data['total'] ) );
    }

    private static function listing( $in, $page ) {
        global $wpdb;
        $t = self::table();
        $where = '1=1';
        $issue = $in['issue'] ?? '';
        if ( 'active' === $issue ) { $where .= ' AND active>0'; }
        elseif ( in_array( $issue,array( 'large','dimensions','thumbnail','png','webp','avif','broken','stale' ),true ) ) {
            $where .= $wpdb->prepare( ' AND issues LIKE %s','%' . $issue . '%' );
        }
        if ( ! empty( $in['search'] ) && is_string( $in['search'] ) ) {
            $where .= $wpdb->prepare( ' AND (filename LIKE %s OR id=%d)','%' . $wpdb->esc_like( $in['search'] ) . '%',absint( $in['search'] ) );
        }
        $offset = 20*$page;
        $records = $wpdb->get_results( "SELECT * FROM $t WHERE $where ORDER BY bytes DESC,id LIMIT 21 OFFSET $offset", ARRAY_A );
        $items = array();
        foreach ( array_slice( $records,0,20 ) as $row ) {
            $item = self::item( $row['id'],$row );
            if ( $item ) { $items[] = $item; }
        }
        return array( 'items'=>$items,'more'=>count( $records )>20 );
    }

    public static function log( $id, $action, $bytes = 0, $extra = array() ) {
        $rows = get_option( self::HISTORY,array() );
        array_unshift( $rows, compact( 'id','action','bytes' ) + array( 'time'=>time(),'name'=>basename( (string) get_attached_file( $id ) ) ) + $extra );
        update_option( self::HISTORY,array_slice( $rows,0,100 ),false );
    }

    public static function changed( $label ) {
        $settings = mbrpe()->get_options();
        MBRPE_Impact_Tracker::with_source( 'media', static function() use ( $label,$settings ) {
            MBRPE_Impact_Tracker::record( wp_generate_uuid4(),time(),$settings,$settings,array( $label ) );
        } );
        MBRPE_Page_Cache_Purge::purge_all( 'media' );
    }

    private static function run( $in ) {
        $op = is_string( $in['op'] ?? null ) ? $in['op'] : '';
        $id = absint( $in['id'] ?? 0 );
        $page = min( 100000,absint( $in['page'] ?? 0 ) );
        if ( 'status' === $op ) { return self::status(); }
        if ( 'list' === $op ) { return self::listing( $in,$page ); }
        if ( 'groups' === $op ) { return MBRPE_Media_Duplicates::groups( $in['kind'] ?? 'exact',$page ); }
        if ( 'item' === $op ) {
            if ( ! $id && is_string( $in['file'] ?? null ) ) { $id = MBRPE_Media_Pages::resolve( $in['file'] ); }
            $item = self::item( $id );
            if ( ! $item ) { throw new RuntimeException( 'Could not match this image to a local attachment. Check it in the Media Library.' ); }
            return array( 'item'=>$item );
        }
        if ( 'usage' === $op ) { return array( 'refs'=>MBRPE_Media_Duplicates::references( $id ) ); }
        if ( 'page' === $op ) {
            $path = is_string( $in['path'] ?? null ) ? MBRPE_Guardian_Scan::path( $in['path'] ) : '';
            if ( ! $path ) { throw new RuntimeException( 'Enter a public path on this site.' ); }
            $row = MBRPE_Guardian_Scan::check( $path,time() );
            if ( ! empty( $row['error'] ) ) { throw new RuntimeException( $row['error'] ); }
            return array( 'pages'=>MBRPE_Media_Pages::observations() );
        }
        if ( ! MBRPE_Smart::allowed() && ! in_array( $op,array( 'scan','step' ),true ) ) { throw new RuntimeException( 'Site changes are managed by the network.' ); }
        if ( in_array( $op,array( 'preview','apply','rollback','replace','stage','purge','restore' ),true )
            && ( ! $id || ! current_user_can( 'edit_post',$id ) ) ) { throw new RuntimeException( 'Cannot edit this attachment.' ); }
        if ( in_array( $op,array( 'apply','optimise','replace','stage','purge','rollback' ),true ) && '1' !== ( $in['confirm'] ?? '' ) ) { throw new RuntimeException( 'Confirm the change first.' ); }
        return MBRPE_Media_Queue::locked( static function() use ( $op,$id,$in ) {
            switch ( $op ) {
                case 'scan': case 'optimise': MBRPE_Media_Queue::start( $op ); break;
                case 'pause': case 'resume': case 'cancel': MBRPE_Media_Queue::control( $op ); break;
                case 'step': MBRPE_Media_Queue::step(); break;
                case 'config': MBRPE_Media_Queue::configure( $in ); break;
                case 'preview': return MBRPE_Media_Queue::preview( $id,$in );
                case 'apply':
                    MBRPE_Media_Queue::commit( $id,$in );
                    self::index( $id );
                    self::changed( 'Image alternative applied' );
                    break;
                case 'rollback':
                    MBRPE_Media_Image::rollback( $id );
                    self::index( $id );
                    self::log( $id,'restored' );
                    self::changed( 'Original image restored' );
                    break;
                case 'replace': MBRPE_Media_Duplicates::replace( $id,absint( $in['keep'] ?? 0 ),absint( $in['post'] ?? 0 ) ); break;
                case 'stage': MBRPE_Media_Duplicates::stage( $id,absint( $in['keep'] ?? 0 ),absint( $in['days'] ?? 0 ) ); break;
                case 'restore': case 'purge': MBRPE_Media_Duplicates::release( $id,'purge' === $op ); break;
                case 'ignore':
                    $ignored = get_option( 'mbrpe_media_ignore',array() );
                    $key = md5( (string) ( $in['file'] ?? '' ) );
                    if ( isset( $ignored[ $key ] ) ) { unset( $ignored[ $key ] ); }
                    else { $ignored = array_slice( array( $key=>sanitize_text_field( $in['file'] ) ) + $ignored,0,100,true ); }
                    update_option( 'mbrpe_media_ignore',$ignored,false );
                    break;
                default: throw new RuntimeException( 'Unknown media operation.' );
            }
            return self::status();
        } );
    }

    public static function status() {
        return array( 'stats'=>self::summary(),'job'=>MBRPE_Media_Queue::job(),'history'=>get_option( self::HISTORY,array() ),
            'holds'=>get_option( MBRPE_Media_Duplicates::HOLDS,array() ),'settings'=>MBRPE_Media_Queue::config(),
            'ignored'=>array_values( get_option( 'mbrpe_media_ignore',array() ) ),'daily'=>wp_next_scheduled( MBRPE_Media_Queue::DAILY ) );
    }

    public static function ajax() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_send_json_error( array( 'message'=>'Administrator access required.' ),403 );
        }
        check_ajax_referer( 'mbrpe_media_' . get_current_blog_id(),'nonce' );
        try { self::install(); $result = self::run( wp_unslash( $_POST ) ); }
        catch ( RuntimeException $e ) { wp_send_json_error( array( 'message'=>$e->getMessage() ) ); return; }
        wp_send_json_success( $result );
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        try { self::install(); $config = self::status(); }
        catch ( RuntimeException $e ) { echo '<p>' . esc_html( $e->getMessage() ) . '</p>'; return; }
        $paths = array();
        foreach ( MBRPE_Asset_Manager::page_choices() as $url=>$label ) { $paths[ MBRPE_Guardian_Scan::path( $url ) ] = $label; }
        $config += compact( 'tab','paths' ) + array( 'ajax'=>admin_url( 'admin-ajax.php' ),'nonce'=>wp_create_nonce( 'mbrpe_media_' . get_current_blog_id() ),
            'pages'=>MBRPE_Media_Pages::observations(),'allowed'=>MBRPE_Smart::allowed(),'similar'=>function_exists( 'imagecreatetruecolor' ),
            'encoders'=>array_values( array_filter( array_keys( MBRPE_Media_Image::FORMATS ), static function( $format ){ return wp_image_editor_supports( array( 'mime_type'=>'image/' . $format ) ); } ) ) );
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/media.php';
    }
}


<?php
/** Review first. Only byte-identical files can be consolidated, never visual matches. */
defined( 'ABSPATH' ) || exit;
final class MBRPE_Media_Duplicates {
    const HOLDS = 'mbrpe_media_holds';

    public static function groups( $kind, $page ) {
        global $wpdb;
        $table = MBRPE_Media::table();
        $key = 'similar' === $kind ? 'visual' : 'checksum';
        $different = 'visual' === $key ? ' AND COUNT(DISTINCT checksum)>1' : '';
        $groups = $wpdb->get_results( $wpdb->prepare( "SELECT $key AS signature, COUNT(*) AS copies FROM $table WHERE $key<>'' GROUP BY $key HAVING COUNT(*)>1 $different ORDER BY copies DESC,$key LIMIT 9 OFFSET %d", 8*$page ), ARRAY_A );
        $result = array();
        foreach ( array_slice( (array) $groups, 0, 8 ) as $group ) {
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE $key=%s ORDER BY id LIMIT 30", $group['signature'] ) );
            $group['items'] = array_values( array_filter( array_map( array( 'MBRPE_Media','item' ), $ids ) ) );
            $result[] = $group;
        }
        return array( 'groups'=>$result,'more'=>count( $groups )>8 );
    }

    public static function references( $id ) {
        global $wpdb;
        $post = get_post( $id );
        if ( ! $post || 'attachment' !== $post->post_type ) { throw new RuntimeException( 'Choose an attachment.' ); }
        $items = array();
        $add = static function( $post_id, $kind ) use ( &$items ) {
            $post_id = (int) $post_id;
            $items[] = array( 'id'=>$post_id,'title'=>$post_id ? wp_strip_all_tags( get_the_title( $post_id ) ) : 'Site setting',
                'kind'=>$kind, 'edit'=>$post_id ? get_edit_post_link( $post_id, 'raw' ) : '' );
        };
        if ( $post->post_parent ) { $add( $post->post_parent, 'Attached to post' ); }
        $file = (string) get_post_meta( $id, '_wp_attached_file', true );
        $stem = preg_replace( '/-scaled$/', '', pathinfo( $file, PATHINFO_FILENAME ) );
        if ( ! $stem ) { $add( 0, 'Missing file metadata' ); return $items; }
        $like = '%' . $wpdb->esc_like( $stem ) . '%';
        $number = '%' . (int) $id . '%';
        $matches = static function( $s ) use ( $id,$stem ) {
            return false !== stripos( $s, $stem ) || preg_match( '/(?<![0-9])' . (int) $id . '(?![0-9])/', $s );
        };
        $posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID,post_content,post_excerpt FROM {$wpdb->posts}
            WHERE ID<>%d AND post_type NOT IN ('attachment','revision') AND (post_content LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s) LIMIT 101",
            $id,$like,$number,$like ) );
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Cannot verify post references.' ); }
        foreach ( $posts as $p ) {
            if ( $matches( $p->post_content . ' ' . $p->post_excerpt ) ) { $add( $p->ID, 'Content or gallery · manual review' ); }
        }
        $meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta}
            WHERE post_id<>%d AND meta_key NOT IN ('_edit_lock','_edit_last','_wp_old_slug','_mbrpe_media_variant')
            AND (meta_value LIKE %s OR (meta_key NOT IN ('_wp_attachment_metadata','_wp_attached_file') AND meta_value LIKE %s)) LIMIT 101",
            $id,$like,$number ) );
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Cannot verify metadata references.' ); }
        foreach ( $meta as $m ) {
            if ( ! $matches( $m->meta_value ) ) { continue; }
            $kind = '_thumbnail_id' === $m->meta_key && (string) $id === $m->meta_value ? 'Featured image' :
                ( '_elementor_data' === $m->meta_key ? 'Elementor · manual review' :
                ( '_product_image_gallery' === $m->meta_key ? 'WooCommerce gallery · manual review' : 'Metadata or shared file · manual review' ) );
            $add( $m->post_id, $kind );
        }
        if ( count( $meta ) >= 101 || count( $posts ) >= 101 ) { $add( 0, 'Reference limit reached · manual review' ); }
        $options = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE (option_name LIKE 'theme_mods_%%' OR option_name LIKE 'widget_%%' OR option_name IN ('site_icon','woocommerce_placeholder_image','mbrpe_third_rules')) AND (option_value LIKE %s OR option_value LIKE %s) LIMIT 101", $like,$number ) );
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Cannot verify site references.' ); }
        foreach ( $options as $value ) { if ( $matches( $value ) ) { $add( 0, 'Widget, theme or plugin setting' ); break; } }
        foreach ( array( $wpdb->termmeta,$wpdb->usermeta ) as $table ) {
            $hit = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $table WHERE meta_value=%s OR meta_value LIKE %s LIMIT 1", (string) $id,$like ) );
            if ( $wpdb->last_error ) { throw new RuntimeException( 'Cannot verify taxonomy and user references.' ); }
            if ( $hit ) { $add( 0, 'Term or user metadata' ); }
        }
        return $items;
    }

    private static function pair( $from, $to ) {
        $a = MBRPE_Media_Image::source( $from );
        $b = MBRPE_Media_Image::source( $to );
        if ( ! $a || ! $b || $a === $b || ! current_user_can( 'edit_post', $to ) || ! current_user_can( 'edit_post', $from )
            || hash_file( 'sha256', $a ) !== hash_file( 'sha256', $b ) ) { throw new RuntimeException( 'Select two distinct, readable, byte-identical attachments.' ); }
        return hash_file( 'sha256', $a );
    }

    public static function replace( $from, $to, $post ) {
        self::pair( $from, $to );
        if ( ! $post || ! current_user_can( 'edit_post', $post ) || ! in_array( get_post_type( $post ), array( 'post','page','product' ), true )
            || (int) get_post_meta( $post, '_thumbnail_id', true ) !== $from || ! update_post_meta( $post, '_thumbnail_id', $to, $from ) ) {
            throw new RuntimeException( 'Only an unchanged, editable featured image can be replaced.' );
        }
        clean_post_cache( $post );
        MBRPE_Media::log( $from,'featured',0,array( 'post'=>$post,'to'=>$to ) );
        MBRPE_Page_Cache_Purge::purge_all( 'media' );
    }

    private static function change_status( $id, $before, $after ) {
        global $wpdb;
        $ok = $wpdb->update( $wpdb->posts, array( 'post_status'=>$after ), array( 'ID'=>$id,'post_type'=>'attachment','post_status'=>$before ) );
        clean_post_cache( $id );
        return 1 === $ok;
    }

    public static function stage( $id, $keep, $days ) {
        $hash = self::pair( $id, $keep );
        if ( ! in_array( $days,array( 7,30,60,90 ),true ) || ! current_user_can( 'delete_post', $id ) || self::references( $id )
            || get_post_meta( $id, MBRPE_Media_Image::META, true ) || in_array( $id, MBRPE_Orphaned_Images::get_excluded_ids(), true ) ) {
            throw new RuntimeException( 'This file is referenced, protected or optimised. Review it manually.' );
        }
        $holds = get_option( self::HOLDS, array() );
        foreach ( $holds as $h ) { if ( $h['keep'] === $id ) { throw new RuntimeException( 'Keep the remaining copy until the earlier review is complete.' ); } }
        $holds[ $id ] = array( 'keep'=>$keep,'hash'=>$hash,'until'=>time()+DAY_IN_SECONDS*$days,'name'=>basename( get_attached_file( $id ) ) );
        if ( ! update_option( self::HOLDS,$holds,false ) ) { throw new RuntimeException( 'Cannot save recovery information.' ); }
        if ( ! self::change_status( $id,'inherit','mbrpe-hold' ) ) {
            unset( $holds[ $id ] );
            update_option( self::HOLDS,$holds,false );
            throw new RuntimeException( 'The attachment changed. No files were removed.' );
        }
        MBRPE_Media::forget( $id );
        MBRPE_Media::log( $id,'held' );
    }

    public static function release( $id, $delete ) {
        $holds = get_option( self::HOLDS, array() );
        $h = $holds[ $id ] ?? null;
        if ( ! $h || 'mbrpe-hold' !== get_post_field( 'post_status', $id ) ) { throw new RuntimeException( 'Recovery item unavailable.' ); }
        if ( $delete ) {
            $file = get_attached_file( $id, true );
            $keep = MBRPE_Media_Image::source( $h['keep'] );
            if ( time() < $h['until'] || in_array( $id, MBRPE_Orphaned_Images::get_excluded_ids(), true )
                || get_post_meta( $id, MBRPE_Media_Image::META, true ) || ! current_user_can( 'delete_post', $id ) || ! $file || ! $keep || ! is_file( $file )
                || ! MBRPE_Orphaned_Images::is_inside_uploads( $file ) || is_link( $file ) || wp_normalize_path( realpath( $file ) ) === $keep
                || hash_file( 'sha256',$file ) !== $h['hash'] || hash_file( 'sha256',$keep ) !== $h['hash'] || self::references( $id )
                || array_intersect( MBRPE_Orphaned_Images::collect_attachment_files( $id ), MBRPE_Orphaned_Images::collect_attachment_files( $h['keep'] ) )
                || ! wp_delete_attachment( $id, true ) ) { throw new RuntimeException( 'Retention, references, shared files or changed data prevent permanent deletion.' ); }
        } elseif ( ! self::change_status( $id, 'mbrpe-hold','inherit' ) ) { throw new RuntimeException( 'Restore failed.' ); }
        unset( $holds[ $id ] );
        update_option( self::HOLDS,$holds,false );
        if ( ! $delete ) { MBRPE_Media::index( $id ); }
        MBRPE_Media::log( $id, $delete ? 'deleted' : 'recovered' );
    }

    public static function restore_all() {
        foreach ( get_option( self::HOLDS, array() ) as $id=>$entry ) { self::change_status( (int) $id,'mbrpe-hold','inherit' ); }
        delete_option( self::HOLDS );
    }
}


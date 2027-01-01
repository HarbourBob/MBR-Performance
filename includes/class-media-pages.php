<?php
/** Keep markup checks distinct from observed browser dimensions. */
defined( 'ABSPATH' ) || exit;
final class MBRPE_Media_Pages {
    const OPTION = 'mbrpe_media_pages';

    public static function recommended( $display, $density, $width ) {
        if ( $display <= 0 || $width <= 0 ) { return 0; }
        return min( (int) $width, max( 160,(int) ceil( $display * max( 1, min( 4,$density ) ) / 16 ) * 16 ) );
    }

    public static function markup( $xpath, $page ) {
        if ( ! function_exists( 'wp_upload_dir' ) ) { return; }
        $rows = array();
        foreach ( $xpath->query( '//img[@src]' ) as $img ) {
            $url = trim( $img->getAttribute( 'src' ) );
            if ( ! $url || 0 === stripos( $url, 'data:' ) ) { continue; }
            if ( 0 === strpos( $url,'//' ) ) { $url = wp_parse_url( $page,PHP_URL_SCHEME ) . ':' . $url; }
            elseif ( '/' === $url[0] ) { $url = substr( $page,0,-strlen( wp_parse_url( $page,PHP_URL_PATH ) ) ) . $url; }
            $rows[] = array( 'url'=>$url,'dimensions'=>(int) $img->getAttribute( 'width' )>0 && (int) $img->getAttribute( 'height' )>0,
                'responsive'=>$img->hasAttribute( 'srcset' ) && $img->hasAttribute( 'sizes' ),'lcp'=>false );
            if ( count( $rows ) >= 60 ) { break; }
        }
        self::record( wp_parse_url( $page,PHP_URL_PATH ),'html',$rows );
    }

    public static function lab( $test ) {
        $v = $test['variants'][0];
        $rows = $v['images'] ?? array();
        if ( ! $rows && ! empty( $v['element']['image'] ) ) { $rows[] = array( 'url'=>$v['element']['url'],'display'=>$v['element']['display'],'lcp'=>true ); }
        if ( function_exists( 'wp_upload_dir' ) ) { self::record( $test['path'],$test['viewport'],$rows ); }
    }

    private static function record( $path, $source, $rows ) {
        $uploads = wp_upload_dir();
        $base = trailingslashit( $uploads['baseurl'] );
        $files = array();
        foreach ( $rows as $r ) {
            $url = preg_split( '/[?#]/',$r['url'] )[0];
            if ( 0 !== strpos( $url,$base ) ) { continue; }
            $name = rawurldecode( substr( $url,strlen( $base ) ) );
            if ( ! $name || strlen( $name )>240 || preg_match( '~(?:^|/)\.\.?(?:/|$)|[\x00-\x1f\\\\:]~',$name ) ) { continue; }
            $file = trailingslashit( $uploads['basedir'] ) . $name;
            $d = is_file( $file ) && ! is_link( $file ) && MBRPE_Orphaned_Images::is_inside_uploads( $file ) ? @getimagesize( $file ) : false;
            $width = (int) ( $d[0] ?? 0 );
            $display = $r['display'] ?? 0;
            $density = $r['density'] ?? 1;
            $target = self::recommended( $display,$density,$width );
            $issues = array();
            if ( ! $d ) { $issues[] = 'broken'; }
            if ( isset( $r['dimensions'] ) && ! $r['dimensions'] ) { $issues[] = 'dimensions'; }
            if ( isset( $r['responsive'] ) && ! $r['responsive'] && $width > 640 ) { $issues[] = 'responsive'; }
            if ( $target > 0 && $width > 1.2*$target ) { $issues[] = 'oversized'; }
            if ( $width > 2560 || ( $d && filesize( $file ) > 512000 ) ) { $issues[] = 'large'; }
            $files[] = compact( 'name','width','display','density','target','issues' ) + array( 'lcp'=>! empty( $r['lcp'] ),'bytes'=>$d ? filesize( $file ) : null );
        }
        $observations = get_option( self::OPTION,array() );
        $key = $source . ':' . $path;
        $observations = array( $key=>compact( 'path','source','files' ) + array( 'time'=>time() ) ) + $observations;
        update_option( self::OPTION,array_slice( $observations,0,40,true ),false );
    }

    public static function resolve( $name ) {
        if ( ! $name || false !== strpos( $name,'..' ) ) { return 0; }
        $base = trailingslashit( wp_upload_dir()['baseurl'] );
        if ( 0 === strpos( $name,MBRPE_Media_Image::DIR . '/' ) ) {
            global $wpdb;
            $id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value LIKE %s LIMIT 1", MBRPE_Media_Image::META, '%' . $wpdb->esc_like( basename( $name ) ) . '%' ) );
            return (int) $id;
        }
        $id = attachment_url_to_postid( $base . $name );
        if ( $id ) { return $id; }
        $full = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i','',$name );
        if ( $name === $full ) { return 0; }
        foreach ( array( $full,preg_replace( '/(\.[a-z0-9]+)$/i','-scaled$1',$full ) ) as $try ) {
            $id = attachment_url_to_postid( $base . $try );
            if ( $id && in_array( basename( $name ),array_column( wp_get_attachment_metadata( $id )['sizes'] ?? array(),'file' ), true ) ) { return $id; }
        }
        return 0;
    }

    public static function observations() {
        $pages = array_values( get_option( self::OPTION,array() ) );
        $paths = array();
        if ( ! empty( mbrpe()->get_options( 'rum' )['enabled'] ) && get_option( 'mbrpe_rum_db_version' ) ) {
            foreach ( MBRPE_RUM::worst_urls( 'LCP',20 ) as $row ) {
                if ( ! empty( $row['poor'] ) ) { $paths[] = $row['url_path'] ?? ''; }
            }
        }
        $watch = MBRPE_Guardian::config()['paths'];
        foreach ( $pages as &$page ) {
            $page['priority'] = in_array( $page['path'],$paths,true );
            $page['watched'] = in_array( $page['path'],$watch,true );
        }
        unset( $page );
        usort( $pages, static function( $a,$b ){ return ( $b['priority'] <=> $a['priority'] ) ?: ( $b['time'] <=> $a['time'] ); } );
        return $pages;
    }
}


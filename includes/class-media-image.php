<?php
/** Read local image metadata and generate isolated, reversible alternatives. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Media_Image {
    const META = '_mbrpe_media_variant';
    const DIR = 'mbrpe-media';
    const FORMATS = array( 'jpeg'=>'jpg', 'webp'=>'webp', 'avif'=>'avif' );

    public static function source( $id ) {
        if ( ! $id || 'attachment' !== get_post_type( $id ) || 'inherit' !== get_post_field( 'post_status', $id ) ) { return ''; }
        $file = get_attached_file( $id, true );
        if ( ! $file || is_link( $file ) || ! MBRPE_Orphaned_Images::is_inside_uploads( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) { return ''; }
        return wp_normalize_path( realpath( $file ) );
    }

    private static function dir() {
        $u = wp_upload_dir();
        $dir = trailingslashit( $u['basedir'] ) . self::DIR;
        if ( ! empty( $u['error'] ) || is_link( $dir ) || ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) )
            || ! MBRPE_Orphaned_Images::is_inside_uploads( $dir ) ) { throw new RuntimeException( 'Cannot create a safe image directory in uploads.' ); }
        return $dir;
    }

    public static function file( $name ) {
        if ( ! is_string( $name ) || ! preg_match( '/^mi-[a-f0-9]{32}\.(jpg|webp|avif)$/D', $name ) ) { return ''; }
        $uploads = wp_upload_dir( null, false );
        $dir = trailingslashit( $uploads['basedir'] ) . self::DIR;
        $path = $dir . '/' . $name;
        return ! is_link( $dir ) && ! is_link( $path ) && is_file( $path ) && MBRPE_Orphaned_Images::is_inside_uploads( $path ) ? $path : '';
    }

    public static function url( $name ) {
        return trailingslashit( wp_upload_dir()['baseurl'] ) . self::DIR . '/' . rawurlencode( $name );
    }

    private static function delete_output( $path ) {
        // The WP editor can inherit a read-only Windows directory attribute on save.
        if ( 'Windows' === PHP_OS_FAMILY && ! is_writable( $path ) ) { @chmod( $path, 0644 ); }
        wp_delete_file( $path );
    }

    public static function remove( $files ) {
        foreach ( $files as $f ) {
            $path = self::file( $f['name'] ?? '' );
            if ( $path && hash_equals( $f['hash'], hash_file( 'sha256', $path ) ) ) { self::delete_output( $path ); }
        }
    }

    private static function memory_ok( $pixels ) {
        $limit = ini_get( 'memory_limit' );
        if ( ! $limit || '-1' === $limit ) { return true; }
        return memory_get_usage( true ) + 8 * $pixels + 16777216 < wp_convert_hr_to_bytes( $limit );
    }

    /** Similarity is a review hint only. A colour bucket and aspect ratio limit false matches. */
    public static function signature( $file, $dim ) {
        if ( ! function_exists( 'imagecreatetruecolor' ) || $dim[0]*$dim[1] > 10000000 || ! self::memory_ok( $dim[0]*$dim[1] ) ) { return ''; }
        $load = array( 'image/jpeg'=>'imagecreatefromjpeg', 'image/png'=>'imagecreatefrompng', 'image/webp'=>'imagecreatefromwebp', 'image/avif'=>'imagecreatefromavif' )[ $dim['mime'] ] ?? '';
        if ( ! $load || ! function_exists( $load ) ) { return ''; }
        $image = @$load( $file );
        if ( ! $image ) { return ''; }
        $small = imagecreatetruecolor( 9, 8 );
        imagecopyresampled( $small, $image, 0, 0, 0, 0, 9, 8, $dim[0], $dim[1] );
        unset( $image );
        $bits = '';
        $red = $green = $blue = 0;
        for ( $y=0; $y<8; ++$y ) {
            $row = 0;
            for ( $x=0; $x<9; ++$x ) {
                $pixel = imagecolorat( $small, $x, $y );
                $r = ( $pixel >> 16 ) & 255;
                $g = ( $pixel >> 8 ) & 255;
                $b = $pixel & 255;
                $red += $r; $green += $g; $blue += $b;
                $value = 3*$r + 6*$g + $b;
                if ( $x ) { $row = ( $row << 1 ) | (int) ( $value > $last + 20 ); }
                $last = $value;
            }
            $bits .= sprintf( '%02x', $row );
        }
        return $bits . '-' . round( $dim[0]*10/$dim[1] ) . '-' . floor( $red/4608 ) . floor( $green/4608 ) . floor( $blue/4608 );
    }

    public static function inspect( $id ) {
        $file = self::source( $id );
        $name = basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
        $row = array( 'id'=>$id,'filename'=>$name,'bytes'=>0,'storage'=>0,'width'=>0,'height'=>0,'checksum'=>'','visual'=>'','issues'=>'','estimate'=>0,'modern'=>0,'active'=>0,'extra'=>0 );
        $d = $file ? @getimagesize( $file ) : false;
        if ( ! $d || ! $d[0] || ! $d[1] ) { $row['issues'] = 'broken'; return $row; }
        $issues = array();
        $row['width'] = $d[0]; $row['height'] = $d[1];
        $row['storage'] = $row['bytes'] = filesize( $file );
        $row['checksum'] = hash_file( 'sha256', $file );
        $row['visual'] = self::signature( $file, $d );
        $meta = wp_get_attachment_metadata( $id );
        if ( empty( $meta['width'] ) || empty( $meta['height'] ) || (int) $meta['width'] !== $d[0] || (int) $meta['height'] !== $d[1] ) { $issues[] = 'dimensions'; }
        $seen = array( basename( $file )=>true );
        $sizes = $meta['sizes'] ?? array();
        if ( ! empty( $meta['original_image'] ) ) { $sizes[] = array( 'file'=>$meta['original_image'] ); }
        foreach ( $sizes as $size ) {
            $child = basename( $size['file'] ?? '' );
            if ( ! $child || isset( $seen[ $child ] ) ) { continue; }
            $seen[ $child ] = true;
            $f = dirname( $file ) . '/' . $child;
            $dim = ! is_link( $f ) && is_file( $f ) ? @getimagesize( $f ) : false;
            if ( ! $dim || ( isset( $size['width'] ) && ( (int) $size['width'] !== $dim[0] || (int) $size['height'] !== $dim[1] ) ) ) { $issues[] = 'thumbnail'; }
            if ( $dim ) { $row['storage'] += filesize( $f ); }
        }
        if ( max( $d[0], $d[1] ) > 2560 || $row['bytes'] > 512000 ) { $issues[] = 'large'; }
        if ( 'image/png' === $d['mime'] && $row['bytes'] > 256000 ) { $issues[] = 'png'; }
        $modern = array();
        foreach ( array( 'webp','avif' ) as $format ) {
            if ( $d['mime'] === 'image/' . $format ) { $modern[] = $format; continue; }
            foreach ( array( $file . '.' . $format, preg_replace( '/\.[^.]+$/', '.' . $format, $file ) ) as $f ) {
                $dim = is_file( $f ) && ! is_link( $f ) ? @getimagesize( $f ) : false;
                if ( $dim && $dim[0] === $d[0] && $dim[1] === $d[1] && $dim['mime'] === 'image/' . $format ) {
                    $modern[] = $format;
                    $row['estimate'] = max( $row['estimate'], $row['bytes'] - filesize( $f ) );
                }
            }
        }
        $v = get_post_meta( $id, self::META, true );
        if ( $v ) {
            $row['extra'] = array_sum( array_column( $v['files'], 'bytes' ) );
            $row['storage'] += $row['extra'];
            if ( self::valid( $file, $v ) && $v['checksum'] === $row['checksum'] ) {
                $row['active'] = $row['bytes'] - $v['files'][0]['bytes'];
                $row['estimate'] = 0;
                $modern[] = $v['format'];
            } else { $issues[] = 'stale'; }
        }
        if ( in_array( $d['mime'], array( 'image/jpeg','image/png' ), true ) ) {
            foreach ( array( 'webp','avif' ) as $f ) { if ( ! in_array( $f, $modern, true ) ) { $issues[] = $f; } }
        }
        $row['modern'] = (int) (bool) array_intersect( $modern, array( 'webp','avif' ) );
        $row['issues'] = implode( ',', array_unique( $issues ) );
        return $row;
    }

    private static function valid( $file, $v ) {
        if ( ! $file || ! $v || filesize( $file ) !== $v['source'] || filemtime( $file ) !== $v['mtime'] ) { return false; }
        foreach ( $v['files'] as $variant ) {
            $out = self::file( $variant['name'] );
            if ( ! $out || filesize( $out ) !== $variant['bytes'] ) { return false; }
        }
        return true;
    }

    private static function encode( $file, $format, $quality, $width, $height ) {
        $mime = 'image/' . $format;
        $editor = wp_get_image_editor( $file );
        if ( is_wp_error( $editor ) ) { throw new RuntimeException( 'Cannot decode this image.' ); }
        $size = $editor->get_size();
        if ( $size['width'] > $width || $size['height'] > $height ) {
            if ( is_wp_error( $editor->resize( $width, $height, false ) ) ) { throw new RuntimeException( 'Cannot resize this image.' ); }
        }
        if ( is_wp_error( $editor->set_quality( $quality ) ) ) { throw new RuntimeException( 'This editor cannot set image quality.' ); }
        $name = 'mi-' . str_replace( '-', '', wp_generate_uuid4() ) . '.' . self::FORMATS[ $format ];
        $path = self::dir() . '/' . $name;
        if ( file_exists( $path ) || is_link( $path ) ) { throw new RuntimeException( 'Output already exists.' ); }
        $result = $editor->save( $path, $mime );
        $dim = is_file( $path ) ? @getimagesize( $path ) : false;
        if ( is_wp_error( $result ) || ! $dim || $dim['mime'] !== $mime || ! filesize( $path ) ) {
            if ( is_file( $path ) && ! is_link( $path ) ) { self::delete_output( $path ); }
            throw new RuntimeException( 'The server could not encode ' . strtoupper( $format ) . '.' );
        }
        return array( 'name'=>$name,'width'=>$dim[0],'height'=>$dim[1],'bytes'=>filesize( $path ),'url'=>self::url( $name ),'hash'=>hash_file( 'sha256', $path ) );
    }

    public static function generate( $id, $quality, $width, $height, $format = 'auto' ) {
        $file = self::source( $id );
        $dim = $file ? @getimagesize( $file ) : false;
        if ( ! $dim || ! in_array( $dim['mime'], array( 'image/jpeg','image/png' ), true ) || $dim[0]*$dim[1] > 32000000 ) {
            throw new RuntimeException( 'Choose a readable local JPEG or PNG of up to 32 megapixels.' );
        }
        wp_raise_memory_limit( 'image' );
        if ( ! self::memory_ok( $dim[0]*$dim[1] ) ) { throw new RuntimeException( 'Insufficient image processing memory. This file was skipped.' ); }
        $parent = (int) get_post_field( 'post_parent', $id );
        if ( $parent && ( 'publish' !== get_post_status( $parent ) || get_post_field( 'post_password', $parent ) ) ) {
            throw new RuntimeException( 'Files attached to non-public or password-protected posts are excluded.' );
        }
        if ( 'image/png' === $dim['mime'] && false !== strpos( file_get_contents( $file, false, null, 0, 65536 ), 'acTL' ) ) { throw new RuntimeException( 'Animated PNGs are excluded.' ); }
        if ( 'image/jpeg' === $dim['mime'] && function_exists( 'exif_read_data' ) && ( @exif_read_data( $file )['Orientation'] ?? 1 ) > 1 ) { throw new RuntimeException( 'Normalise the JPEG orientation before optimising.' ); }
        $results = array();
        $error = '';
        foreach ( self::FORMATS as $type=>$ext ) {
            if ( ( 'auto' !== $format && $type !== $format ) || ( 'jpeg' === $type && 'image/jpeg' !== $dim['mime'] )
                || ! wp_image_editor_supports( array( 'mime_type'=>'image/' . $type ) ) ) { continue; }
            try { $results[ $type ] = self::encode( $file, $type, $quality, $width, $height ); }
            catch ( RuntimeException $e ) { $error = $e->getMessage(); }
        }
        if ( ! $results ) { throw new RuntimeException( $error ?: 'No compatible encoder available for this image.' ); }
        uasort( $results, static function( $a,$b ) { return $a['bytes'] <=> $b['bytes']; } );
        return array( 'id'=>$id,'quality'=>$quality,'checksum'=>hash_file( 'sha256', $file ),'mtime'=>filemtime( $file ),'source'=>filesize( $file ),'outputs'=>$results );
    }

    public static function apply( $draft, $format, $min = 0 ) {
        $id = $draft['id'];
        $file = self::source( $id );
        $main = $draft['outputs'][ $format ] ?? null;
        if ( ! $main || ! $file || filemtime( $file ) !== $draft['mtime'] || $draft['checksum'] !== hash_file( 'sha256', $file ) || ! self::file( $main['name'] )
            || $main['hash'] !== hash_file( 'sha256', self::file( $main['name'] ) ) ) { throw new RuntimeException( 'Image changed or preview expired. Generate new previews.' ); }
        $saved = $draft['source'] - $main['bytes'];
        if ( $saved <= 0 || $saved * 100 < $min * $draft['source'] ) { throw new RuntimeException( 'The alternative does not meet the minimum saving.' ); }
        if ( get_post_meta( $id, self::META, true ) ) { throw new RuntimeException( 'Restore the original delivery before applying another version.' ); }
        $v = $draft;
        unset( $v['outputs'], $v['until'], $v['user'] );
        $v['format'] = $format;
        $v['files'] = array( $main );
        foreach ( array( 480, 960, 1440 ) as $w ) {
            if ( $w >= $main['width'] * .88 ) { continue; }
            try {
                $small = self::encode( $file, $format, $draft['quality'], $w, 32000 );
                if ( $small['bytes'] < $main['bytes'] ) { $v['files'][] = $small; }
                else { self::remove( array( $small ) ); }
            } catch ( RuntimeException $e ) { continue; }
        }
        if ( ! add_post_meta( $id, self::META, $v, true ) ) {
            self::remove( array_slice( $v['files'], 1 ) );
            throw new RuntimeException( 'Cannot activate this image.' );
        }
        update_option( 'mbrpe_media_enabled', true, false );
        return $saved;
    }

    public static function rollback( $id ) {
        $v = get_post_meta( $id, self::META, true );
        if ( ! $v || ! delete_post_meta( $id, self::META, $v ) ) { throw new RuntimeException( 'No active alternative to restore.' ); }
        self::remove( $v['files'] );
    }

    public static function deleted( $id ) {
        if ( get_post_meta( $id, self::META, true ) ) { self::rollback( $id ); }
        MBRPE_Media::forget( $id );
    }

    /** Preserve the original img as a fallback, including alt, dimensions, loading hints and links. */
    public static function picture( $html, $id = 0 ) {
        if ( ! is_string( $html ) || false === stripos( $html, '<img' ) || is_admin() || is_feed() || is_preview() ) { return $html; }
        return preg_replace_callback( '~<!--.*?-->|<(picture|script|style|textarea|noscript|template)\b[^>]*>.*?</\1\s*>|<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is', static function( $m ) use ( $id ) {
            $tag = $m[0];
            if ( 0 !== stripos( $tag, '<img' ) || ! preg_match( '~\ssrc\s*=\s*(["\'])([^"\']+)\1~i', $tag, $src ) || preg_match( '~\sdata-(src|lazy-src|srcset)=~i', $tag ) ) { return $tag; }
            $image = (int) $id;
            if ( ! $image && preg_match( '~\bwp-image-(\d+)\b~', $tag, $match ) ) { $image = (int) $match[1]; }
            $url = html_entity_decode( $src[2], ENT_QUOTES );
            if ( ! $image ) { return $tag; }
            $v = get_post_meta( $image, self::META, true );
            if ( ! $v || ! self::valid( self::source( $image ), $v ) ) { return $tag; }
            $base = wp_get_attachment_url( $image );
            if ( ! $base ) { return $tag; }
            $max = $v['files'][0]['width'];
            if ( $base !== $url ) {
                $sizes = wp_get_attachment_metadata( $image )['sizes'] ?? array();
                $match = false;
                foreach ( $sizes as $s ) {
                    if ( dirname( $base ) . '/' . $s['file'] !== $url || abs( $s['height'] - $s['width'] * $v['files'][0]['height'] / $max ) > 2 ) { continue; }
                    $max = $s['width'];
                    $match = true;
                    break;
                }
                if ( ! $match ) { return $tag; }
            }
            $set = array();
            foreach ( $v['files'] as $f ) {
                if ( $f['width'] <= $max ) { $set[ $f['width'] ] = self::url( $f['name'] ) . ' ' . $f['width'] . 'w'; }
            }
            if ( ! $set || max( array_keys( $set ) ) < .75 * $max ) { return $tag; }
            ksort( $set );
            $sizes = preg_match( '~\ssizes=(["\'])([^"\']+)\1~i', $tag, $s ) ? html_entity_decode( $s[2], ENT_QUOTES ) : '100vw';
            return '<picture class="mbrpe-media"><source type="image/' . esc_attr( $v['format'] ) . '" sizes="' . esc_attr( $sizes ) . '" srcset="' . esc_attr( implode( ', ', $set ) ) . '">' . $tag . '</picture>';
        }, $html ) ?? $html;
    }
}


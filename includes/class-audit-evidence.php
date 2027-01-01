<?php
/** Extra evidence collected during Guardian's existing markup walk. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Audit_Evidence {
    private $owners = array();
    private $images = array();
    private $seen = array();
    private $counts = array();
    private $saving = 0;
    private $position = 0;

    public static function labels() {
        return array(
            'large' => __( 'Large or oversized', 'mbr-performance' ),
            'dimensions' => __( 'Missing dimensions', 'mbr-performance' ),
            'modern' => __( 'Review WebP / AVIF', 'mbr-performance' ),
            'lazy' => __( 'Consider lazy loading', 'mbr-performance' ),
            'hero' => __( 'Lazy-loaded LCP candidate', 'mbr-performance' ),
            'repeat' => __( 'Repeated image URL', 'mbr-performance' ),
            'variant' => __( 'Possible duplicate request', 'mbr-performance' ),
        );
    }

    public function asset( $type, $src, $size, $local ) {
        if ( ! $src && ! $size ) { return; }
        $path = (string) wp_parse_url( $src, PHP_URL_PATH );
        $name = __( 'Other local files', 'mbr-performance' );
        if ( ! $src ) {
            $name = __( 'Inline code', 'mbr-performance' );
        } elseif ( ! $local ) {
            $name = __( 'External files', 'mbr-performance' );
        } elseif ( preg_match( '~/(plugins|mu-plugins|themes)/([a-z0-9_.-]{1,100})/~i', $path, $m ) ) {
            $name = ( 'themes' === strtolower( $m[1] ) ? __( 'Theme', 'mbr-performance' ) : __( 'Plugin', 'mbr-performance' ) ) . ' · ' . $m[2];
        } elseif ( false !== strpos( $path, '/wp-includes/' ) ) {
            $name = 'WordPress';
        }
        if ( count( $this->owners ) >= 100 && ! isset( $this->owners[ $name ] ) ) {
            $name = __( 'Other sources', 'mbr-performance' );
        }
        if ( ! isset( $this->owners[ $name ] ) ) {
            $this->owners[ $name ] = array( 'js' => 0, 'css' => 0, 'unknown' => 0, 'files' => 0 );
        }
        $this->owners[ $name ][ $type ] += (int) $size;
        $this->owners[ $name ]['unknown'] += (int) ( false === $size );
        $this->owners[ $name ]['files']++;
    }

    public function image( $node, $src, $file, $size ) {
        $issues = array();
        $path = explode( '?', $src, 2 )[0];
        $first = ! isset( $this->seen[ $path ] );
        if ( ! $first ) {
            $issues[] = isset( $this->seen[ $path ][ $src ] ) ? 'repeat' : 'variant';
        }
        $this->seen[ $path ][ $src ] = true;
        $w = (int) $node->getAttribute( 'width' );
        $h = (int) $node->getAttribute( 'height' );
        if ( $w <= 0 || $h <= 0 ) { $issues[] = 'dimensions'; }
        $priority = 'high' === strtolower( $node->getAttribute( 'fetchpriority' ) );
        $lazy = 'lazy' === strtolower( $node->getAttribute( 'loading' ) );
        $candidate = $priority || ( 0 === $this->position && ( ! $w || $w >= 400 ) );
        ++$this->position;
        if ( $candidate && $lazy ) { $issues[] = 'hero'; }
        if ( ! $candidate && ! $lazy && $this->position > 2 && ( ! $w || $w > 64 ) ) { $issues[] = 'lazy'; }

        $saving = 0;
        $pixels = 0;
        if ( $file && $first && $size && $this->position <= 100 && preg_match( '/\.(jpe?g|png|webp|avif|gif)$/i', $file ) ) {
            $dim = @getimagesize( $file );
            $pixels = (int) ( $dim[0] ?? 0 );
            if ( preg_match( '/\.(jpe?g|png)$/i', $file ) ) {
                foreach ( array( 'webp', 'avif' ) as $format ) {
                    foreach ( array( $file . '.' . $format, preg_replace( '/\.[^.]+$/', '.' . $format, $file ) ) as $other ) {
                        if ( ! is_file( $other ) || is_link( $other ) ) { continue; }
                        $alt = @getimagesize( $other );
                        $bytes = @filesize( $other );
                        if ( $bytes && $pixels && $alt && $alt[0] === $pixels && $alt[1] === $dim[1] && ( $alt['mime'] ?? '' ) === 'image/' . $format ) {
                            $saving = max( $saving, $size - $bytes );
                        }
                    }
                }
                $issues[] = 'modern';
            }
        }
        if ( $size > 300 * 1024 || ( $w && $pixels > 2 * $w ) ) { $issues[] = 'large'; }
        if ( ! $issues ) { return; }
        $this->saving += $saving;
        foreach ( $issues as $issue ) { $this->counts[ $issue ] = 1 + ( $this->counts[ $issue ] ?? 0 ); }
        if ( count( $this->images ) < 50 ) {
            $this->images[] = array(
                'name' => wp_html_excerpt( (string) wp_parse_url( $path, PHP_URL_PATH ), 220, '…' ),
                'size' => $size, 'pixels' => $pixels, 'width' => $w, 'issues' => $issues, 'saving' => $saving,
            );
        }
    }

    public function result() {
        return array( 'owners' => $this->owners, 'images' => $this->images, 'counts' => $this->counts, 'saving' => $this->saving );
    }
}

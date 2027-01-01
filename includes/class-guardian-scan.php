<?php
/** One anonymous document request. No browser simulation or remote asset downloads. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Guardian_Scan {
    const MAX_BODY = 2097152;

    /** Return the exact local path used in RUM, including any site subdirectory. */
    public static function path( $input ) {
        $input = trim( $input );
        if ( '' === $input || preg_match( '/[\x00-\x20\x7f]/', $input ) ) {
            return '';
        }
        $root = rtrim( home_url( '/' ), '/' );
        if ( $input === $root ) {
            $input = '/';
        }
        if ( '/' === $input[0] ) {
            $base = (string) wp_parse_url( $root, PHP_URL_PATH );
            $path = 0 === strpos( $input, $base . '/' ) ? $input : $base . $input;
        } elseif ( 0 === strpos( $input, $root . '/' ) ) {
            $path = (string) wp_parse_url( $input, PHP_URL_PATH );
            if ( $input !== $root . substr( $path, strlen( (string) wp_parse_url( $root, PHP_URL_PATH ) ) ) ) {
                return '';
            }
        } else {
            return '';
        }
        if ( preg_match( '~/(?:wp-login|wp-cron|wp-content|wp-includes|wp-signup|wp-activate)(?:[./]|$)~i', rawurldecode( $path ) ) ) {
            return '';
        }
        return MBRPE_RUM_Fixes::page_url( $path ) ? $path : '';
    }

    public static function check( $path, $now ) {
        $row = array( 'time' => $now, 'metrics' => array(), 'samples' => array(), 'cache' => '', 'error' => '', 'missing' => 0 );
        $url = MBRPE_RUM_Fixes::page_url( $path );
        if ( ! $url || self::path( $path ) !== $path ) {
            $row['error'] = __( 'Check the site address and watchlist.', 'mbr-performance' );
            return $row;
        }
        if ( ! empty( mbrpe()->get_options( 'rum' )['enabled'] ) ) {
            $scores = MBRPE_Impact_Tracker::page_scores( $path, $now );
            foreach ( (array) $scores as $metric => $score ) {
                $row['samples'][ $metric ] = $score['samples'];
                if ( $score['samples'] >= MBRPE_RUM::MIN_SAMPLES ) {
                    $row['metrics'][ $metric ] = $score['p75'];
                }
            }
        }
        $start = microtime( true );
        $response = wp_safe_remote_get( $url, array(
            'timeout' => 3, 'redirection' => 0, 'cookies' => array(),
            'limit_response_size' => self::MAX_BODY + 1,
            'headers' => array( 'Accept' => 'text/html', 'Accept-Encoding' => 'identity' ),
        ) );
        $ms = max( 1, (int) round( 1000 * ( microtime( true ) - $start ) ) );
        if ( is_wp_error( $response ) ) {
            $row['error'] = __( 'Request failed. Check loopback access and timeouts.', 'mbr-performance' );
            return $row;
        }
        $code = wp_remote_retrieve_response_code( $response );
        $html = wp_remote_retrieve_body( $response );
        $header = strtoupper( (string) wp_remote_retrieve_header( $response, 'x-mbr-cache' ) );
        if ( ! MBRPE_Cache_Probe::proxy_hit( $response ) && preg_match( '/^(HIT|MISS|BYPASS)(?:-|$)/', $header, $match ) ) {
            $row['cache'] = $match[1];
        }
        if ( 200 !== (int) $code ) {
            $row['error'] = sprintf( __( 'HTTP %d. Check the canonical URL. Redirects are not followed.', 'mbr-performance' ), $code );
        } elseif ( ! $html || strlen( $html ) > self::MAX_BODY || false === stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' ) ) {
            $row['error'] = __( 'Expected an HTML document of at most 2 MiB.', 'mbr-performance' );
        } else {
            $row['metrics']['response'] = $ms;
            if ( isset( MBRPE_Guardian::config()['limits']['images'] ) ) { $row['metrics']['images'] = 0; }
            self::assets( $row, $url, $html );
        }
        return $row;
    }

    public static function assets( &$row, $url, $html, $audit = false, $public = true ) {
        if ( ! class_exists( 'DOMDocument' ) ) {
            $row['error'] = __( 'Enable PHP DOM to inspect page assets.', 'mbr-performance' );
            return;
        }
        $dom = new DOMDocument();
        if ( ! @$dom->loadHTML( $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
            $row['error'] = __( 'Could not read the page markup.', 'mbr-performance' );
            return;
        }
        $xpath = new DOMXPath( $dom );
        if ( $public ) { MBRPE_Media_Pages::markup( $xpath,$url ); }
        $row['third'] = MBRPE_Third_Insights::html( $xpath );
        $assets = array();
        $evidence = $audit ? new MBRPE_Audit_Evidence() : null;
        $metrics = array( 'bytes' => strlen( $html ), 'js' => 0, 'css' => 0, 'requests' => 1 );
        $nodes = $xpath->query( '//script|//style|//link[@href]|//img[@src]|//iframe[@src]' );
        $origin = substr( $url, 0, -strlen( wp_parse_url( $url, PHP_URL_PATH ) ) );
        $base = substr( $url, 0, strrpos( $url, '/' ) + 1 );
        foreach ( $nodes as $node ) {
            $tag = $node->nodeName;
            $type = 'script' === $tag ? 'js' : ( in_array( $tag, array( 'link', 'style' ), true ) ? 'css' : '' );
            if ( 'link' === $tag && ! preg_match( '/\bstylesheet\b/i', $node->getAttribute( 'rel' ) ) ) {
                continue;
            }
            $src = trim( $node->getAttribute( 'link' === $tag ? 'href' : 'src' ) );
            if ( '' === $src && $type ) {
                $metrics[ $type ] += strlen( $node->textContent );
                if ( $audit ) { $evidence->asset( $type, '', strlen( $node->textContent ), true ); }
            }
            if ( '' === $src || '#' === $src[0] || preg_match( '~^(?!https?:)[a-z][a-z0-9+.-]*:~i', $src ) ) {
                continue;
            }
            if ( 0 === strpos( $src, '//' ) ) {
                $src = wp_parse_url( $url, PHP_URL_SCHEME ) . ':' . $src;
            } elseif ( '/' === $src[0] ) {
                $src = $origin . $src;
            } elseif ( ! preg_match( '~^https?://~i', $src ) ) {
                $src = $base . $src;
            }
            $src = explode( '#', $src, 2 )[0];
            if ( isset( $assets[ $src ] ) ) {
                if ( $audit && 'img' === $tag ) { $evidence->image( $node, $src, '', false ); }
                continue;
            }
            $assets[ $src ] = true;
            ++$metrics['requests'];
            $file = '';
            if ( count( $assets ) <= 400 && 'iframe' !== $tag && 0 === strpos( $src, $origin . '/' ) ) {
                $file = MBRPE_CSS_Optimizations::url_to_path( $src, array( 'js', 'mjs', 'css', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'ico' ) );
            }
            $size = $file ? @filesize( $file ) : false;
            if ( $audit && $type ) { $evidence->asset( $type, $src, $size, 0 === strpos( $src, $origin . '/' ) ); }
            if ( $audit && 'img' === $tag ) { $evidence->image( $node, $src, $file, $size ); }
            if ( false === $size ) {
                ++$row['missing'];
                continue;
            }
            if ( 'img' === $tag && isset( $row['metrics']['images'] ) ) { $row['metrics']['images'] += $size; }
            $metrics['bytes'] += $size;
            if ( $type ) {
                $metrics[ $type ] += $size;
            }
        }
        if ( $audit ) { $row['audit'] = $evidence->result(); }
        $row['metrics'] += $metrics;
    }
}

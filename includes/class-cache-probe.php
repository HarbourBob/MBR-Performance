<?php
/** Anonymous, same-site cache checks. Keep categories and timings, never response bodies or cookies. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Cache_Probe {
    const CONTROL = 'mbrpe_ci_control=1';
    const PAGE = 80;
    const LIMIT = 2097152;

    public static function check( $ok, $message ) {
        if ( ! $ok ) { throw new RuntimeException( $message ); }
    }

    private static function types() {
        $types = get_post_types( array( 'public'=>true ), 'objects' );
        unset( $types['attachment'] );
        return array_filter( $types, 'is_post_type_viewable' );
    }

    private static function entry( $post, $types ) {
        if ( $post && ( ! isset( $types[ $post->post_type ] ) || 'publish' !== $post->post_status || '' !== $post->post_password ) ) {
            return null;
        }
        $url = $post ? get_permalink( $post ) : home_url( '/' );
        $path = $url ? MBRPE_Guardian_Scan::path( $url ) : '';
        if ( ! $path || MBRPE_RUM_Fixes::page_url( $path ) !== $url ) { return null; }
        return array( 'id'=>$post ? (int) $post->ID : 0, 'path'=>$path, 'url'=>$url,
            'label'=>$post ? wp_html_excerpt( wp_strip_all_tags( $post->post_title ), 100, '…' ) : 'Homepage' );
    }

    // Discovery never requests a page. Each later request rechecks the published resource by ID.
    public static function discover( $offset ) {
        self::check( is_int( $offset ) && $offset >= 0, 'Invalid page offset.' );
        $types = self::types();
        $posts = $types ? get_posts( array(
            'post_type'=>array_keys( $types ), 'post_status'=>'publish','has_password'=>false,
            'numberposts'=>self::PAGE, 'offset'=>$offset, 'orderby'=>'ID', 'order'=>'ASC',
            'update_post_term_cache'=>false, 'suppress_filters'=>false,
        ) ) : array();
        $rows = $offset ? array() : array( self::entry( null, $types ) );
        foreach ( $posts as $post ) { $rows[] = self::entry( $post, $types ); }
        return array( 'pages'=>array_values( array_filter( $rows ) ), 'skipped'=>count( $rows )-count( array_filter( $rows ) ),
            'next'=>count( $posts ) === self::PAGE ? $offset + self::PAGE : null );
    }

    public static function resolve( $input ) {
        $id = $input['id'] ?? null;
        self::check( is_int( $id ) && $id >= 0, 'Choose a published page.' );
        $post = $id ? get_post( $id ) : null;
        $page = $id && ! $post ? null : self::entry( $post, self::types() );
        self::check( $page && $page['path'] === ( $input['path'] ?? '' ), 'This public address changed. Refresh the page list.' );
        return $page;
    }

    public static function excluded( $path, $cfg ) {
        $normal = MBRPE_Page_Cache::normalise_path( $path );
        if ( false === $normal || MBRPE_Page_Cache::path_is_excluded( $normal, $cfg ) ) { return true; }
        // Keep personalised commerce paths out of active tests even before WooCommerce loads.
        if ( preg_match( '~/(cart|basket|checkout|my-account|order-pay|order-received)(/|$)~i', rawurldecode( $path ) ) ) { return true; }
        if ( function_exists( 'wc_get_page_id' ) ) {
            foreach ( array( 'cart','checkout','myaccount' ) as $kind ) {
                $id = wc_get_page_id( $kind );
                if ( $id > 0 ) {
                    $route = wp_parse_url( get_permalink( $id ), PHP_URL_PATH );
                    if ( $route && 0 === strpos( rtrim( $path, '/' ) . '/', rtrim( $route, '/' ) . '/' ) ) { return true; }
                }
            }
        }
        return false;
    }

    public static function classify( $header ) {
        $header = strtoupper( trim( (string) $header ) );
        if ( preg_match( '/^HIT(?:-(?:PHP|STATIC))?$/D', $header ) ) { return 'HIT'; }
        return in_array( $header, array( 'MISS','BYPASS','STALE' ), true ) ? $header : 'UNKNOWN';
    }

    /** A proxy can replay a previous MBR header without contacting the site. */
    public static function proxy_hit( $response ) {
        foreach ( array( 'x-proxy-cache', 'cf-cache-status', 'x-cache' ) as $header ) {
            foreach ( (array) wp_remote_retrieve_header( $response, $header ) as $value ) {
                if ( is_string( $value ) && preg_match( '/(?:^|,\s*)(?:TCP_)?HIT(?:$|[ ,])/i', trim( $value ) ) ) { return true; }
            }
        }
        return false;
    }

    public static function reason( $value ) {
        $value = strtolower( trim( (string) $value ) );
        $allowed = array( 'excluded-cookie','excluded-agent','excluded-uri','donotcachepage','password-protected',
            'query-string','unsafe-path','feed','search','preview','used-css','used-css-generating','used-css-mode-b-learning','builder','filter','cache-control','set-cookie' );
        return in_array( $value, $allowed, true ) ? $value : '';
    }

    // A random, single-request lock lets the PHP reader report its decision
    // without putting debug information in a publicly cacheable response.
    private static function receipt_path( $root, $id, $path ) {
        return $root . '/locks/probe-' . hash( 'sha256', $id . $path ) . '.lock';
    }

    /** The standalone drop-in mirrors this protocol before WordPress loads. */
    public static function report( $code ) {
        $id = $_SERVER['HTTP_X_MBR_PROBE'] ?? '';
        if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! in_array( $code, array( 'P','M','B' ), true ) ) { return; }
        $file = self::receipt_path( MBRPE_Page_Cache::cache_dir(), $id, $_SERVER['REQUEST_URI'] ?? '' );
        // Only update a pending Inspector request. Never create a file on a public request.
        if ( is_link( $file ) || @filemtime( $file ) < time() - 15 ) { return; }
        $fp = @fopen( $file, 'r+b' );
        if ( $fp ) {
            // The WordPress fallback can replace the provisional MISS with a hit or bypass.
            @fwrite( $fp, $code );
            fclose( $fp );
        }
    }

    public static function scan( $page ) {
        $cfg = MBRPE_Page_Cache_Dropin::build_config();
        $row = array( 'id'=>$page['id'],'path'=>$page['path'],'time'=>time(),'status'=>'UNKNOWN','ms'=>null,
            'age'=>null,'layer'=>'','reason'=>'','hints'=>array(),'code'=>null,'source'=>'Inspector' );
        if ( self::excluded( $page['path'], $cfg ) ) {
            $row['status'] = 'EXCLUDED';
            $row['reason'] = 'excluded-uri';
            return $row;
        }
        // Static rewrites can answer before PHP runs. Snapshot the existing copy
        // before timing the request so a first fill cannot masquerade as a hit.
        $before = array();
        if ( $cfg['enabled'] && MBRPE_Page_Cache_Rules::are_installed() && false === strpos( $page['url'], '?' ) ) {
            clearstatcache( true );
            $before = MBRPE_Dashboard::inspect( $page['url'], $cfg, self::LIMIT )['copies'][0] ?? array();
        }
        $headers = array( 'Accept'=>'text/html', 'Accept-Encoding'=>'identity' );
        $fp = false;
        $local = '';
        if ( $cfg['enabled'] && ! $cfg['debug_header'] && is_dir( $cfg['cache_dir'] ) ) {
            $dir = $cfg['cache_dir'] . '/locks';
            if ( ! is_link( $dir ) && ( is_dir( $dir ) || @mkdir( $dir, 0755 ) ) ) {
                $id = bin2hex( random_bytes( 16 ) );
                $file = self::receipt_path( $cfg['cache_dir'], $id, wp_parse_url( $page['url'], PHP_URL_PATH ) );
                $fp = @fopen( $file, 'x+b' );
                if ( $fp ) { $headers['X-MBR-Probe'] = $id; }
            }
        }
        try {
            $start = microtime( true );
            $response = wp_safe_remote_get( $page['url'], array(
                'timeout'=>6, 'redirection'=>0, 'cookies'=>array(), 'limit_response_size'=>self::LIMIT+1,
                'headers'=>$headers,
            ) );
            $elapsed = max( 1, (int) round( 1000*( microtime(true)-$start ) ) );
            if ( $fp ) {
                $codes = array( 'H'=>'HIT', 'P'=>'HIT-PHP', 'S'=>'STALE', 'M'=>'MISS', 'B'=>'BYPASS' );
                $local = $codes[ fread( $fp, 2 ) ] ?? '';
            }
        } finally {
            if ( $fp ) {
                fclose( $fp );
                @unlink( $file ); // The existing lock sweep also covers interrupted requests.
            }
        }
        if ( is_wp_error( $response ) ) {
            $row['status'] = 'ERROR';
            $row['reason'] = 'loopback';
            return $row;
        }
        $read = static function ( $name ) use ( $response ) {
            $value = wp_remote_retrieve_header( $response, $name );
            return is_string( $value ) ? trim( $value ) : '';
        };
        $row['code'] = (int) wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $length = strlen( $body );
        if ( 200 !== $row['code'] || ! $length || false === stripos( $read('content-type'), 'text/html' ) ) {
            $row['status'] = 'ERROR';
            $row['reason'] = 'response';
            return $row;
        }
        if ( $length <= self::LIMIT ) { $row['ms'] = $elapsed; }
        else { $row['hints'][] = 'large'; }
        $header = strtoupper( $read( 'x-mbr-cache' ) );
        $proxy = self::proxy_hit( $response );
        if ( ! $proxy && '' !== $local && '' !== $header && self::classify( $header ) !== self::classify( $local ) ) {
            $header = ''; // Contradictory observations cannot establish an outcome.
        } elseif ( ! $proxy && '' === $header && '' !== $local ) {
            $header = $local;
            $row['evidence'] = 'local';
        }
        $row['status'] = $proxy ? 'UNKNOWN' : self::classify( $header );
        if ( 'UNKNOWN' !== $row['status'] ) { $row['layer'] = $header; }
        $row['reason'] = $proxy ? 'proxy-hit' : self::reason( $read('x-mbr-cache-reason') );
        if ( 'HIT' === $row['status'] && ctype_digit( $read('x-mbr-cache-age') ) ) {
            $row['age'] = (int) $read('x-mbr-cache-age');
        }
        if ( wp_remote_retrieve_header( $response, 'set-cookie' ) || ! empty( $response['cookies'] ) ) { $row['hints'][] = 'cookie'; }
        if ( preg_match( '/\b(private|no-store)\b/i', $read( 'cache-control' ) ) ) { $row['hints'][] = 'private'; }
        if ( ! $proxy && ( $read('x-cache') || $read('cf-cache-status') || $read('via') || $read('age') !== '' ) ) { $row['hints'][] = 'proxy'; }
        if ( false !== stripos( $read('vary'), 'cookie' ) ) { $row['hints'][] = 'vary'; }
        // Require a full, public response with the same modification time and
        // exact bytes as the fresh copy on both sides of this request. Do not
        // override proxy hits, explicit cache decisions or conflicting evidence.
        $candidate = isset( $before['digest'] ) && ! $proxy && '' === $local && '' === $header
            && ! wp_remote_retrieve_header( $response, 'x-mbr-cache' )
            && ! wp_remote_retrieve_header( $response, 'x-mbr-cache-reason' )
            && $length === $before['size']
            && ! array_intersect( array( 'cookie', 'private', 'vary' ), $row['hints'] )
            && in_array( $read('age'), array( '', '0' ), true )
            && ! preg_match( '/\b(?:STALE|REVALIDATED|UPDATING|REFRESH_HIT)\b/i', $read('x-cache') . ' ' . $read('cf-cache-status') . ' ' . $read('x-proxy-cache') )
            && ( gmdate( 'D, d M Y H:i:s', $before['time'] ) . ' GMT' ) === $read( 'last-modified' )
            && hash( 'sha256', $body ) === $before['digest'];
        clearstatcache( true );
        $disk = MBRPE_Dashboard::inspect( $page['url'], $cfg, $candidate ? self::LIMIT : 0 );
        $copy = $disk['copies'][0] ?? array();
        if ( $candidate && isset( $copy['digest'] ) && $before['time'] === $copy['time'] && $before['digest'] === $copy['digest'] ) {
            $row['status'] = 'HIT';
            $row['layer'] = 'HIT-STATIC';
            $row['evidence'] = 'static-match';
        }
        $row['disk'] = $copy['state'] ?? 'unavailable';
        $row['expires'] = $copy['expires'] ?? null;
        $row['fileAge'] = isset( $copy['time'] ) ? max( 0, time()-$copy['time'] ) : null;
        return $row;
    }

    /** Simulate names only, without contacting a URL or accepting cookie values. */
    public static function rules( $in, $cfg ) {
        $query = $in['query'] ?? '';
        $cookie = $in['cookie'] ?? '';
        foreach ( array( $query,$cookie ) as $name ) {
            self::check( is_string( $name ) && preg_match( '/^[a-zA-Z0-9_-]{0,90}$/D', $name ), 'Use parameter and cookie names only, without values.' );
        }
        $key = MBRPE_Page_Cache::query_key_for( '' !== $query ? $query . '=sample' : '', $cfg );
        $blocked = false;
        foreach ( $cfg['exclude_cookies'] as $prefix ) {
            if ( '' !== $prefix && 0 === strpos( $cookie, $prefix ) ) { $blocked = true; break; }
        }
        return array( 'query'=>'' === $query ? '' : ( false === $key ? 'Bypasses the page cache' : ( '' === $key ? 'Ignored, uses the base copy' : 'Separate cached variant' ) ),
            'cookie'=>'' === $cookie ? '' : ( $blocked ? 'Matches a cookie exclusion' : 'No configured prefix matches' ) );
    }
}


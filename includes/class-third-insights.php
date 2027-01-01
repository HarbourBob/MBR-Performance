<?php
/** Bounded, per-site evidence. Public HTML and browser observations have separate baselines. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Third_Insights {
    const OPTION = 'mbrpe_third_evidence';
    const PREFS = 'mbrpe_third_monitor';

    public static function prefs() {
        return get_option( self::PREFS, array() ) + array( 'requests' => 10, 'kib' => 300, 'growth' => 25, 'ignored' => array() );
    }

    /** HTTP(S) only. Never persist a query, fragment, credentials or an inline payload. */
    public static function resource( $src ) {
        if ( ! is_string( $src ) || strlen( $src ) > 8192 ) { return null; }
        $src = trim( $src );
        if ( 0 === strpos( $src, '//' ) ) { $src = wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) . ':' . $src; }
        $u = wp_parse_url( $src );
        $host = strtolower( rtrim( $u['host'] ?? '', '.' ) );
        if ( ! in_array( strtolower( $u['scheme'] ?? '' ), array( 'https','http' ), true ) || isset( $u['user'] )
            || ! self::external( $host ) || false !== strpos( $src, '\\' ) ) { return null; }
        $path = $u['path'] ?? '/';
        if ( strlen( $path ) > 240 || preg_match( '/[\x00-\x20<>"\x7f]/', $path ) ) { return null; }
        return array( 'host' => $host, 'url' => strtolower( $u['scheme'] ) . '://' . $host . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) . $path );
    }

    public static function external( $host ) {
        return is_string( $host ) && strlen( $host ) <= 200 && preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host )
            && $host !== strtolower( rtrim( wp_parse_url( home_url( '/' ), PHP_URL_HOST ), '.' ) );
    }

    public static function provider( $host ) {
        $names = array(
            'youtube.com'=>'YouTube','youtube-nocookie.com'=>'YouTube','ytimg.com'=>'YouTube','googlevideo.com'=>'YouTube',
            'vimeo.com'=>'Vimeo','vimeocdn.com'=>'Vimeo','maps.google.com'=>'Google Maps','maps.googleapis.com'=>'Google Maps',
            'maps.gstatic.com'=>'Google Maps','spotify.com'=>'Spotify','scdn.co'=>'Spotify','soundcloud.com'=>'SoundCloud','sndcdn.com'=>'SoundCloud',
            'fonts.googleapis.com'=>'Google Fonts','fonts.gstatic.com'=>'Google Fonts','googletagmanager.com'=>'Google Tag Manager',
            'google-analytics.com'=>'Google Analytics','facebook.net'=>'Meta','facebook.com'=>'Meta','doubleclick.net'=>'Google Ads',
            'googlesyndication.com'=>'Google Ads','cloudflare.com'=>'Cloudflare','jsdelivr.net'=>'jsDelivr','hotjar.com'=>'Hotjar',
        );
        foreach ( $names as $domain => $name ) {
            if ( $domain === $host || substr( $host, -strlen( $domain )-1 ) === '.' . $domain ) { return $name; }
        }
        return $host;
    }

    public static function html( $xpath ) {
        $items = array();
        foreach ( $xpath->query( '//script[@src or @data-mbr-third-src]|//link[@href]|//iframe[@src or @data-mbr-frame]|//img[@src]|//video[@src]|//audio[@src]|//source[@src]' ) as $node ) {
            $tag = $node->nodeName;
            if ( 'link' === $tag && ! preg_match( '/\b(stylesheet|preload|modulepreload|icon)\b/i', $node->getAttribute( 'rel' ) ) ) { continue; }
            $src = $node->getAttribute( 'link' === $tag ? 'href' : 'src' );
            $held = ! $src && ( $node->hasAttribute( 'data-mbr-third-src' ) || $node->hasAttribute( 'data-mbr-frame' ) );
            if ( $held ) { $src = $node->getAttribute( 'script' === $tag ? 'data-mbr-third-src' : 'data-mbr-frame' ); }
            $r = self::resource( $src );
            if ( ! $r ) { continue; }
            $type = array( 'script'=>'JS','iframe'=>'Embed','img'=>'Image','link'=>'Link' )[ $tag ] ?? 'Media';
            if ( 'link' === $tag && preg_match( '/stylesheet/i', $node->getAttribute( 'rel' ) ) ) { $type = 'CSS'; }
            $items[] = $r + array( 'type'=>$type, 'held'=>$held );
            if ( count( $items ) >= 100 ) { break; }
        }
        return $items;
    }

    public static function data() {
        return get_option( self::OPTION, array() ) + array( 'pages'=>array(), 'alerts'=>array() );
    }

    public static function browser( $test ) {
        $v = $test['variants'][0];
        $items = array();
        foreach ( $v['resources'] as $file ) {
            $r = self::resource( $file['url'] );
            if ( ! $r ) { continue; }
            $items[] = $r + array( 'load' => $v['samples'][ count( $v['samples'] ) - 1 ]['load'] ) + array_intersect_key( $file, array_flip( array( 'type','duration','bytes','start' ) ) );
        }
        self::record( $test['path'], $items, $test['viewport'], ! empty( $v['truncated'] ) );
    }

    public static function record( $path, $items, $source = 'html', $limited = false ) {
        $data = self::data();
        $prefs = self::prefs();
        $key = $source . ':' . $path;
        $last = $data['pages'][ $key ] ?? array();
        $now = time();
        $groups = array();
        $alerts = array();
        $rules = MBRPE_Third_Party::rules();
        foreach ( $items as $file ) {
            $host = $file['host'];
            if ( ! isset( $groups[ $host ] ) ) {
                $name = self::provider( $host );
                if ( 'www.google.com' === $host && false !== strpos( $file['url'], '/maps/' ) ) { $name = 'Google Maps'; }
                $groups[ $host ] = array( 'name'=>$name, 'requests'=>0, 'bytes'=>0, 'unknown'=>0, 'ms'=>0, 'held'=>0, 'files'=>array() );
            }
            $g = &$groups[ $host ];
            $g['files'][] = $file;
            if ( ! empty( $file['held'] ) ) { ++$g['held']; continue; }
            ++$g['requests'];
            if ( ! isset( $file['bytes'] ) ) { ++$g['unknown']; }
            $g['bytes'] += $file['bytes'] ?? 0;
            $g['ms'] += $file['duration'] ?? 0;
            $rule = $rules['scripts'][ $file['url'] ] ?? null;
            if ( $rule && 'JS' === $file['type'] && MBRPE_Third_Party::applies( $rule, $path ) ) {
                $early = 'html' === $source || 'off' === $rule['mode'] ||
                    ( 'timer' === $rule['mode'] && $file['start'] < $rule['seconds'] * 1000 ) ||
                    'interaction' === $rule['mode'] || ( 'load' === $rule['mode'] && isset( $file['load'] ) && $file['start'] < $file['load'] );
                if ( $early ) { $alerts[ $host ][] = 'Script appears outside its delay rule. Check dependencies, consent and cached HTML.'; }
            }
            unset( $g );
        }
        unset( $g );
        $limited = $limited || ( 'html' === $source && count( $items ) >= 100 );
        foreach ( $groups as $host => $group ) {
            $prev = $last['groups'][ $host ] ?? null;
            if ( $last && ! $prev && ! $last['limited'] ) { $alerts[ $host ][] = 'New external domain'; }
            $count = $group['requests'];
            $size = $group['bytes'];
            if ( $count > $prefs['requests'] ) { $alerts[ $host ][] = 'Request budget exceeded (' . $count . ')'; }
            if ( $size > $prefs['kib'] * 1024 ) { $alerts[ $host ][] = 'Size budget exceeded (' . ceil( $size / 1024 ) . ' KiB known)'; }
            if ( ! $prev || $last['limited'] || $limited ) { continue; }
            if ( $count > $prev['requests'] ) { $alerts[ $host ][] = 'Requests increased from ' . $prev['requests'] . ' to ' . $count; }
            if ( $prev['bytes'] && ! $group['unknown'] && ! $prev['unknown'] && $size >= $prev['bytes'] * ( 1 + $prefs['growth']/100 ) ) {
                $alerts[ $host ][] = 'Size increased by ' . round( 100 * ( $size / $prev['bytes'] - 1 ) ) . '%';
            }
        }
        $updates = array();
        if ( $alerts && $last ) {
            foreach ( MBRPE_Impact_Tracker::entries( MBRPE_Impact_Tracker::UPDATES ) as $event ) {
                if ( $event['time'] > $last['time'] && $event['time'] <= $now && ! empty( $event['name'] ) ) { $updates[] = $event['name']; }
            }
        }
        foreach ( $alerts as $host => $messages ) {
            $id = md5( $key . '|' . $host . '|' . implode( '|', $messages ) );
            $alert = compact( 'path','host','source' ) + array( 'time'=>$now, 'messages'=>array_values( array_unique( $messages ) ), 'updates'=>array_slice( $updates, 0, 4 ) );
            $data['alerts'] = array( $id=>$alert ) + $data['alerts'];
        }
        $data['alerts'] = array_slice( $data['alerts'], 0, 50, true );
        $entry = compact( 'path','source','groups','limited' ) + array( 'time'=>$now );
        $data['pages'] = array( $key=>$entry ) + $data['pages'];
        $data['pages'] = array_slice( $data['pages'], 0, 40, true );
        // Keep large traces from turning the admin data payload into a multi-megabyte option.
        $size = 0;
        foreach ( $data['pages'] as $index=>$page ) {
            $size += strlen( serialize( $page ) );
            if ( $size > 1500000 ) { unset( $data['pages'][ $index ] ); }
        }
        update_option( self::OPTION, $data, false );
    }
}


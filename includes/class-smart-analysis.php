<?php
/** Measured evidence, compatibility checks and the local MBR diagnostic score. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Smart_Analysis {
    public static function environment() {
        $plugins = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
        $theme = get_option( 'stylesheet', '' );
        $active = strtolower( implode( ' ', $plugins ) . ' ' . $theme . ' ' . get_option( 'template', '' ) );
        $contexts = array();
        foreach ( array(
            'WooCommerce' => '/woocommerce\//',
            'Elementor' => '/elementor/',
            'Divi' => '/divi|et-builder/',
            'Bricks' => '/bricks/',
            __( 'Membership', 'mbr-performance' ) => '/memberpress|paid-memberships|restrict-content|ultimate-member|woocommerce-memberships|simple-membership|s2member/',
        ) as $label => $pattern ) {
            if ( preg_match( $pattern, $active ) || ( 'WooCommerce' === $label && class_exists( 'WooCommerce' ) ) ) {
                $contexts[] = $label;
            }
        }
        $conflicts = array();
        foreach ( MBRPE_Conflict_Detector::get_active_conflicts() as $plugin ) {
            foreach ( $plugin['overlaps'] as $setting => $label ) {
                $conflicts[ $setting ][] = $plugin['label'];
            }
        }
        $other = MBRPE_Page_Cache::competing_cache();
        if ( $other ) {
            $conflicts['cache.enabled'][] = $other;
        }
        return array(
            'theme' => $theme, 'plugins' => count( array_unique( $plugins ) ), 'contexts' => $contexts,
            'conflicts' => $conflicts, 'php' => PHP_VERSION, 'dom' => class_exists( 'DOMDocument' ),
            'gzip' => function_exists( 'gzencode' ), 'memcached' => class_exists( 'Memcached' ),
            'server' => strtok( $_SERVER['SERVER_SOFTWARE'] ?? '—', '/ ' ),
        );
    }

    /** One bounded anonymous document per measurement. Never retain the HTML or inline JS. */
    public static function measure( $path, $ticket = '', $audit = false, $command = false ) {
        $url = MBRPE_RUM_Fixes::page_url( $path );
        if ( ! $url || MBRPE_Guardian_Scan::path( $path ) !== $path || ! class_exists( 'DOMDocument' ) ) {
            return array( 'error' => __( 'Use a public page on this site and enable PHP DOM.', 'mbr-performance' ) );
        }
        $request = $ticket ? add_query_arg( 'mbrpe_smart', $ticket, $url ) : $url;
        $headers = array( 'Accept' => 'text/html', 'Accept-Encoding' => 'identity' );
        if ( $ticket ) {
            $headers['Cache-Control'] = 'no-cache';
            $headers['X-MBR-Test'] = $ticket;
        }
        $start = microtime( true );
        $response = wp_safe_remote_get( $request, array(
            'timeout' => 4, 'redirection' => 0, 'cookies' => array(), 'headers' => $headers,
            'limit_response_size' => MBRPE_Guardian_Scan::MAX_BODY + 1,
        ) );
        $ms = max( 1, (int) round( ( microtime( true ) - $start ) * 1000 ) );
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
            return array( 'error' => __( 'Check loopback access and use the final page URL. Redirects are not followed.', 'mbr-performance' ) );
        }
        if ( $ticket && wp_remote_retrieve_header( $response, 'x-mbr-preview' ) !== $ticket ) {
            return array( 'error' => __( 'The private test could not be verified. Check caching and response headers.', 'mbr-performance' ) );
        }
        $html = wp_remote_retrieve_body( $response );
        if ( ! trim( $html ) || strlen( $html ) > MBRPE_Guardian_Scan::MAX_BODY
            || false === stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' ) ) {
            return array( 'error' => __( 'Expected an HTML page of at most 2 MiB.', 'mbr-performance' ) );
        }
        $row = array( 'metrics' => array( 'response' => $ms ), 'missing' => 0, 'cache' => '' );
        MBRPE_Guardian_Scan::assets( $row, $url, $html, $audit, '' === $ticket );
        if ( ! empty( $row['error'] ) ) {
            return array( 'error' => $row['error'] );
        }
        if ( '' === $ticket ) { MBRPE_Third_Insights::record( $path, $row['third'] ); }
        $proxy = MBRPE_Cache_Probe::proxy_hit( $response );
        if ( $command ) {
            $row['proxy'] = $proxy;
            $row['external'] = count( array_filter( $row['third'], static function ( $item ) { return ! $item['held']; } ) );
            $row['delivery'] = $proxy ? 'UNKNOWN' : MBRPE_Cache_Probe::classify( (string) wp_remote_retrieve_header( $response, 'x-mbr-cache' ) );
        }
        unset( $row['third'] );
        $header = strtoupper( (string) wp_remote_retrieve_header( $response, 'x-mbr-cache' ) );
        if ( ! $proxy && preg_match( '/^(HIT|MISS|BYPASS)(?:-|$)/', $header, $match ) ) {
            $row['cache'] = $command ? $row['delivery'] : $match[1];
        }
        $doctor = MBRPE_Performance_Doctor::instance()->analyse_html( $url, $html );
        $row['doctor'] = array_intersect_key( $doctor['summary'], array_flip( array( 'js_count', 'css_count', 'images', 'verdict' ) ) );
        $row['fonts'] = preg_match_all( '~<link\b[^>]*\b(?:href=["\'][^"\']*(?:fonts\.googleapis\.com|\.woff2?|\.ttf)|as=["\']font["\'])~i', $html );
        $row['google'] = preg_match_all( '~<link\b[^>]*href=["\'][^"\']*fonts\.googleapis\.com~i', $html );
        $row['awesome'] = (bool) preg_match( '~<link\b[^>]*font-?awesome~i', $html );
        $row['video'] = (bool) preg_match( '~<iframe\b[^>]*(?:youtube(?:-nocookie)?\.com/embed|player\.vimeo\.com/video)~i', $html );
        $row['forms'] = (bool) preg_match( '~<form\b~i', $html );
        $row['dependencies'] = substr_count( $html, '-js-before' ) + substr_count( $html, '-js-extra' );
        $row['emoji'] = false !== stripos( $html, 'wp-emoji' ) || false !== stripos( $html, '_wpemojiSettings' );
        return $row;
    }

    public static function vitals() {
        if ( empty( mbrpe()->get_options( 'rum' )['enabled'] ) ) {
            return array();
        }
        return array_filter( MBRPE_RUM::scorecard(), static function ( $row ) {
            return $row['samples'] >= MBRPE_RUM::MIN_SAMPLES;
        } );
    }

    public static function profiles() {
        return array(
            'personal' => __( 'Personalised', 'mbr-performance' ),
            'essential' => __( 'Essential', 'mbr-performance' ),
            'balanced' => __( 'Balanced', 'mbr-performance' ),
            'advanced' => __( 'Advanced', 'mbr-performance' ),
        );
    }

    /** Key, label, benefit, risk and minimum preset tier. Only opt-in output settings. */
    public static function catalog() {
        return array(
            'image_dimensions.add_missing_dimensions' => array( __( 'Add missing image dimensions', 'mbr-performance' ), __( 'Reserve space for local images before they load.', 'mbr-performance' ), __( 'Check responsive galleries.', 'mbr-performance' ), 1 ),
            'image_dimensions.decoding_async' => array( __( 'Decode images asynchronously', 'mbr-performance' ), __( 'Let the browser draw other content while images decode.', 'mbr-performance' ), __( 'Check the first visible image.', 'mbr-performance' ), 1 ),
            'core.disable_emojis' => array( __( 'Disable the WordPress emoji loader', 'mbr-performance' ), __( 'Remove the compatibility script on modern browsers.', 'mbr-performance' ), __( 'Older devices may show different emoji.', 'mbr-performance' ), 1 ),
            'css.minify_css' => array( __( 'Minify local CSS', 'mbr-performance' ), __( 'Shrink eligible stylesheets and inline CSS.', 'mbr-performance' ), __( 'Check spacing and responsive layouts.', 'mbr-performance' ), 2 ),
            'javascript.minify_javascript' => array( __( 'Minify local JavaScript', 'mbr-performance' ), __( 'Reduce the size of eligible scripts.', 'mbr-performance' ), __( 'Test forms, menus and payment buttons.', 'mbr-performance' ), 2 ),
            'fonts.async_font_awesome' => array( __( 'Load Font Awesome asynchronously', 'mbr-performance' ), __( 'Let text render before icon styles finish loading.', 'mbr-performance' ), __( 'Icons may appear late.', 'mbr-performance' ), 2 ),
            'javascript.defer_javascript' => array( __( 'Defer eligible JavaScript', 'mbr-performance' ), __( 'Allow HTML parsing to continue while scripts load.', 'mbr-performance' ), __( 'Inline dependencies may run too early. Test all interactions.', 'mbr-performance' ), 3 ),
            'css.async_css' => array( __( 'Load CSS asynchronously', 'mbr-performance' ), __( 'Reduce render blocking from non-critical styles.', 'mbr-performance' ), __( 'Check for flashes of unstyled content and layout shifts.', 'mbr-performance' ), 3 ),
            'lazy_loading.video_facade' => array( __( 'Use video facades', 'mbr-performance' ), __( 'Delay supported embedded players until interaction.', 'mbr-performance' ), __( 'Check playback, consent controls and captions.', 'mbr-performance' ), 3 ),
        );
    }

    public static function plan( $pages, $profile, $options, $env, $vitals ) {
        $facts = array();
        $sensitive = ! empty( $env['contexts'] );
        $rules = MBRPE_Asset_Manager::rules();
        foreach ( $pages as $path => $row ) {
            if ( ! empty( $row['error'] ) ) { continue; }
            $doc = $row['doctor'];
            $sensitive = $sensitive || $row['forms'] || $row['dependencies'];
            $evidence = array(
                'image_dimensions.add_missing_dimensions' => $doc['images']['missing_dimensions'],
                'image_dimensions.decoding_async' => $doc['images']['total'],
                'core.disable_emojis' => $row['emoji'],
                'css.minify_css' => $row['metrics']['css'],
                'javascript.minify_javascript' => $row['metrics']['js'],
                'fonts.async_font_awesome' => $row['awesome'],
                'javascript.defer_javascript' => $doc['js_count'],
                'css.async_css' => $doc['css_count'],
                'lazy_loading.video_facade' => $row['video'],
            );
            foreach ( $evidence as $key => $value ) {
                if ( $value ) {
                    $facts[ $key ][] = $path;
                }
            }
        }
        $tiers = array( 'essential' => 1, 'balanced' => 2, 'advanced' => 3 );
        $slow = ( $vitals['LCP']['p75'] ?? 0 ) > 2500 || ( $vitals['INP']['p75'] ?? 0 ) > 200;
        $unstable = ( $vitals['CLS']['p75'] ?? 0 ) > 0.1;
        $plan = array();
        foreach ( self::catalog() as $key => $item ) {
            list( $section, $field ) = explode( '.', $key );
            if ( empty( $facts[ $key ] ) || ! empty( $options[ $section ][ $field ] ) ) {
                continue;
            }
            $blocked = $env['conflicts'][ $key ] ?? array();
            if ( 'css.async_css' === $key && ( ! empty( $options['css']['remove_unused_css'] ) || ! empty( $options['css']['modeb_enabled'] ) ) ) {
                $blocked[] = __( 'Used CSS controls delivery', 'mbr-performance' );
            }
            if ( 'fonts.async_font_awesome' === $key && ! empty( $options['fonts']['disable_font_awesome'] ) ) {
                $blocked[] = __( 'Font Awesome is disabled', 'mbr-performance' );
            }
            $exceptions = array();
            foreach ( $facts[ $key ] as $path ) {
                if ( isset( $rules[ $path ]['rule']['overrides'][ $section ][ $field ] ) ) {
                    $exceptions[] = $path;
                }
            }
            if ( count( $exceptions ) === count( $facts[ $key ] ) ) {
                $blocked[] = __( 'Page overrides take priority', 'mbr-performance' );
            }
            $tier = $item[3];
            $pick = $tier <= ( $tiers[ $profile ] ?? 0 );
            if ( 'personal' === $profile ) {
                $pick = $tier <= 2 || ( 'javascript.defer_javascript' === $key && $slow && ! $sensitive )
                    || ( 'lazy_loading.video_facade' === $key && ! $sensitive );
                if ( $unstable && 'fonts.async_font_awesome' === $key ) { $pick = false; }
                if ( $sensitive && 'javascript.minify_javascript' === $key ) { $pick = false; }
            }
            $plan[ $key ] = array( 'pages' => $facts[ $key ], 'blocked' => $blocked, 'exceptions' => $exceptions, 'pick' => ! $blocked && $pick );
        }
        return $plan;
    }

    /** Worst observed page per category. Missing observations carry no weight. */
    public static function score( $pages, $vitals ) {
        $data = array(
            'cache' => array( __( 'Caching', 'mbr-performance' ), 'cache' ),
            'js' => array( 'JavaScript', 'javascript' ),
            'css' => array( 'CSS', 'css' ),
            'images' => array( __( 'Images', 'mbr-performance' ), 'webp' ),
            'fonts' => array( __( 'Fonts', 'mbr-performance' ), 'fonts' ),
            'response' => array( __( 'Server response', 'mbr-performance' ), 'guardian' ),
            'vitals' => array( __( 'Core Web Vitals', 'mbr-performance' ), 'rum' ),
        );
        $rows = array();
        foreach ( $data as $key => $info ) {
            $rows[ $key ] = array( 'name' => $info[0], 'tab' => $info[1], 'value' => null, 'reason' => __( 'No measurement', 'mbr-performance' ) );
        }
        $rate = static function ( $key, $value, $reason ) use ( &$rows ) {
            if ( null === $rows[ $key ]['value'] || $value < $rows[ $key ]['value'] ) {
                $rows[ $key ]['value'] = max( 0, (int) round( $value ) );
                $rows[ $key ]['reason'] = $reason;
            }
        };
        foreach ( $pages as $path => $row ) {
            if ( ! empty( $row['error'] ) ) { continue; }
            $doc = $row['doctor'];
            $img = $doc['images'];
            $where = $path . ' · ';
            if ( in_array( $row['cache'], array( 'MISS', 'HIT' ), true ) ) {
                $rate( 'cache', 'HIT' === $row['cache'] ? 100 : 50, $where . $row['cache'] . ' · ' . __( 'A miss costs 50 points. Repeat after warming.', 'mbr-performance' ) );
            }
            foreach ( array( 'js', 'css' ) as $key ) {
                $n = $doc[ $key . '_count' ];
                $rate( $key, 100 - $n * 10, $where . sprintf( __( '%d blocking files · 10 points each. Review in Doctor.', 'mbr-performance' ), $n ) );
            }
            if ( $img['total'] ) {
                $rate( 'images', 100 * ( 1 - $img['missing_dimensions'] / $img['total'] ), $where . sprintf( __( '%1$d of %2$d images lack dimensions. Score is the percentage with dimensions.', 'mbr-performance' ), $img['missing_dimensions'], $img['total'] ) );
            }
            if ( $row['fonts'] ) {
                $rate( 'fonts', 100 - 20 * $row['google'], $where . sprintf( __( '%d Google Fonts links · 20 points each. Review local hosting.', 'mbr-performance' ), $row['google'] ) );
            }
            $ms = $row['metrics']['response'];
            $rate( 'response', 100 - max( 0, ceil( ( $ms - 800 ) / 200 ) ) * 10, $where . sprintf( __( '%d ms for HTML · 10 points per started 200 ms over 800 ms. Check cache and hosting.', 'mbr-performance' ), $ms ) );
        }
        foreach ( MBRPE_RUM::thresholds() as $key => $threshold ) {
            if ( ! isset( $vitals[ $key ] ) || $vitals[ $key ]['samples'] < MBRPE_RUM::MIN_SAMPLES ) { continue; }
            $p = $vitals[ $key ]['p75'];
            $rate( 'vitals', $p <= $threshold['good'] ? 100 : ( $p > $threshold['poor'] ? 25 : 65 ),
                $key . ' ' . MBRPE_Intelligence::format( $key, $p ) . ' · ' . __( 'Worst site p75 over 28 days. Good 100, needs improvement 65, poor 25.', 'mbr-performance' ) );
        }
        $known = array_filter( array_column( $rows, 'value' ), 'is_numeric' );
        return array( 'rows' => $rows, 'count' => count( $known ), 'value' => $known ? (int) round( array_sum( $known ) / count( $known ) ) : null );
    }
}

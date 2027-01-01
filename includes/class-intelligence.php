<?php
/** Read-only Performance Intelligence reports and investigation links. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Intelligence {
    const TAB = '?page=mbr-performance&tab=intelligence';

    public static function format( $metric, $value ) {
        if ( 'CLS' === $metric ) {
            return number_format_i18n( $value, 3 );
        }
        return 'LCP' === $metric ? number_format_i18n( $value / 1000, 2 ) . ' s' : number_format_i18n( $value ) . ' ms';
    }

    public static function sources() {
        return array(
            'media'    => __( 'Media Intelligence', 'mbr-performance' ),
            'settings' => __( 'Settings saved', 'mbr-performance' ),
            'smart'    => __( 'Smart Optimisation', 'mbr-performance' ),
            'fix'      => __( 'RUM fix applied', 'mbr-performance' ),
            'restore'  => __( 'Settings restored', 'mbr-performance' ),
            'reset'    => __( 'Settings reset', 'mbr-performance' ),
            'plugin'   => __( 'Plugin update', 'mbr-performance' ),
            'theme'    => __( 'Theme update', 'mbr-performance' ),
            'core'     => __( 'WordPress update', 'mbr-performance' ),
        );
    }

    /** No additional raw sample scans on the dashboard. */
    public static function alerts( $tracked, $purges, $cards, $enabled ) {
        $alerts = array();
        $cache = '?page=mbr-performance&tab=cache';
        $full = 0;
        $callers = array();
        foreach ( $purges as $purge ) {
            if ( 'all' === $purge['scope'] && $purge['time'] >= time() - HOUR_IN_SECONDS ) {
                ++$full;
                $source = $purge['source'] ?? array();
                if ( in_array( $source['kind'] ?? '', array( 'direct', 'trace' ), true ) && ! empty( $source['id'] ) && is_string( $source['id'] ) ) {
                    $key = ( empty( $source['mu'] ) ? 'plugin:' : 'mu:' ) . $source['id'];
                    $callers[ $key ]['count'] = ( $callers[ $key ]['count'] ?? 0 ) + 1;
                    $callers[ $key ]['source'] = $source;
                }
            }
        }
        if ( $full >= 5 ) {
            $detail = __( 'Review recurring triggers before starting another preload.', 'mbr-performance' );
            $highest = 1;
            foreach ( $callers as $caller ) {
                if ( $caller['count'] <= $highest ) { continue; }
                $name = MBRPE_Purge_Source::caller( $caller['source'] );
                if ( $name ) {
                    $highest = $caller['count'];
                    $detail = sprintf( __( '%1$s appeared in %2$d of these purges. Check Purge history for direct requests and indirect involvement.', 'mbr-performance' ), $name, $highest );
                }
            }
            $alerts[] = array(
                sprintf( __( '%d full cache purges in the past hour', 'mbr-performance' ), $full ),
                $detail,
                '?page=mbr-performance&tab=overview#mbrpe-purges',
            );
        }
        $object = MBRPE_Object_Cache::settings();
        if ( $object['enabled'] && ! MBRPE_Object_Cache::is_connected() ) {
            $alerts[] = array(
                __( 'Memcached disconnected', 'mbr-performance' ),
                __( 'Run the connection test and check the configured host and port.', 'mbr-performance' ), $cache,
            );
        }
        if ( ! $enabled ) {
            return $alerts;
        }
        $latest = reset( $tracked );
        foreach ( MBRPE_RUM::thresholds() as $metric => $threshold ) {
            if ( $latest && $latest['time'] >= time() - 7 * DAY_IN_SECONDS
                && 'regressed' === MBRPE_Impact_Tracker::outcome( $latest, $metric ) ) {
                $alerts[] = array(
                    sprintf( __( '%s rose after the latest change', 'mbr-performance' ), $metric ),
                    sprintf( __( 'Site p75 moved from %1$s to %2$s. Check traffic and overlapping events before considering a restore.', 'mbr-performance' ),
                        self::format( $metric, $latest['before'][ $metric ]['p75'] ), self::format( $metric, $latest['after'][ $metric ]['p75'] ) ),
                    self::TAB . '#impact-' . key( $tracked ),
                );
            } elseif ( isset( $cards[ $metric ] ) && $cards[ $metric ]['samples'] >= MBRPE_RUM::MIN_SAMPLES && $cards[ $metric ]['p75'] > $threshold['poor'] ) {
                $alerts[] = array(
                    sprintf( __( 'Poor 28-day %s', 'mbr-performance' ), $metric ),
                    sprintf( __( 'Site p75 is %s. Look for affected pages in Worst offenders.', 'mbr-performance' ), self::format( $metric, $cards[ $metric ]['p75'] ) ),
                    '?page=mbr-performance&tab=rum#mbrpe-worst',
                );
            }
        }
        return $alerts;
    }

    /** All ratings are required for a URL's poor rate. Daily URL buckets contain poor samples only. */
    public static function recent_pages( $now ) {
        global $wpdb;
        $raw = MBRPE_RUM::raw_table();
        $cutoff = wp_date( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT metric, url_path, COUNT(*) AS total, SUM(rating = 2) AS poor,
                    SUM(created_at >= %s) AS recent, SUM(created_at >= %s AND rating = 2) AS bad
             FROM {$raw} WHERE created_at >= %s AND created_at <= %s
             GROUP BY metric, url_hash, url_path
             HAVING recent >= %d AND bad * 4 > recent
             ORDER BY bad DESC, recent DESC, url_path, metric LIMIT 12",
            $cutoff, $cutoff, wp_date( 'Y-m-d H:i:s', $now - 2 * DAY_IN_SECONDS ),
            wp_date( 'Y-m-d H:i:s', $now ), MBRPE_RUM::MIN_SAMPLES
        ), ARRAY_A );
        $results = array();
        foreach ( (array) $rows as $row ) {
            $path = $row['url_path'];
            $metric = $row['metric'];
            if ( ! isset( MBRPE_RUM::thresholds()[ $metric ] ) || ! MBRPE_RUM_Fixes::page_url( $path ) ) {
                continue;
            }
            $prior = $row['total'] - $row['recent'];
            $row['new'] = $prior >= MBRPE_RUM::MIN_SAMPLES && 4 * ( $row['poor'] - $row['bad'] ) <= $prior;
            $results[] = $row;
        }
        return $results;
    }

    /** Combine retained timing detail and local cache metadata without requesting any pages. */
    public static function recommend( $row ) {
        $path = $row['url_path'];
        $metric = $row['metric'];
        $target = 'INP' === $metric ? MBRPE_RUM::reported_target( $metric, $path ) : '';
        $counts = MBRPE_RUM::phase_counts( $metric, $path, $target );
        arsort( $counts );
        $total = array_sum( $counts );
        $phase = $total >= 3 && current( $counts ) * 2 > $total ? key( $counts ) : '';
        $hints = array(
            'ttfb'         => __( 'Server response took longest.', 'mbr-performance' ),
            'delay'        => __( 'Resource discovery took longest. Check hero image priority and lazy loading.', 'mbr-performance' ),
            'load'         => __( 'Download time dominated. Inspect the delivered file size, dimensions and format.', 'mbr-performance' ),
            'paint'        => __( 'Rendering took longest. Check blocking styles, scripts and fonts in Doctor.', 'mbr-performance' ),
            'input'        => __( 'Input delay dominated. Look for long tasks just before the interaction.', 'mbr-performance' ),
            'processing'   => __( 'Event processing took longest. Profile the handler on the reported control.', 'mbr-performance' ),
            'presentation' => __( 'Drawing took longest. Profile layout updates after the interaction.', 'mbr-performance' ),
            'early'        => __( 'Most shifts occurred in the first five seconds. Check image sizes and font swaps.', 'mbr-performance' ),
            'late'         => __( 'Most shifts occurred later. Check adverts, embeds and banners added above the target.', 'mbr-performance' ),
        );
        $advice = $phase ? sprintf( __( '%1$d of %2$d timed poor samples. %3$s', 'mbr-performance' ), current( $counts ), $total, $hints[ $phase ] )
            : __( 'Limited or mixed timing evidence. Review the affected element before changing settings.', 'mbr-performance' );
        $cache = '';
        if ( 'ttfb' === $phase ) {
            $result = MBRPE_Dashboard::inspect( MBRPE_RUM_Fixes::page_url( $path ), MBRPE_Page_Cache_Dropin::build_config() );
            if ( isset( $result['error'] ) ) {
                $cache = $result['error'];
            } else {
                $states = array_column( $result['copies'], 'state' );
                if ( in_array( 'missing', $states, true ) ) {
                    $cache = __( 'A shared copy is missing now. Check exclusions and preloading for this page.', 'mbr-performance' );
                } elseif ( in_array( 'expired', $states, true ) ) {
                    $cache = __( 'A shared copy has expired. Review cache lifetime and refresh behaviour.', 'mbr-performance' );
                } else {
                    $cache = __( 'Shared copies are fresh now. Check logged-out response headers and server logs for bypasses.', 'mbr-performance' );
                }
            }
        }
        $nonce = wp_create_nonce( MBRPE_RUM_Fixes::row_action( $metric, $path ) );
        return array( $advice, $cache, MBRPE_RUM_Fixes::review_url( $metric, $path, $nonce ) );
    }

    private static function timeline( $days, $tracked, $purges, $enabled ) {
        $daily = $enabled ? MBRPE_RUM::daily_scores( $days ) : array();
        $series = array();
        $today = strtotime( current_time( 'Y-m-d' ) . ' UTC' );
        for ( $i = $days - 1; $i >= 0; --$i ) {
            $date = gmdate( 'Y-m-d', $today - $i * DAY_IN_SECONDS );
            $series[ $date ] = array( 'scores' => $daily[ $date ] ?? array(), 'events' => array() );
        }
        $names = self::sources();
        $triggers = MBRPE_Page_Cache_Purge::triggers();
        $events = array();
        foreach ( $tracked as $id => $row ) {
            $events[] = array( $row['time'], $names[ $row['source'] ] . ' · ' . implode( ', ', $row['fields'] ), '#impact-' . $id );
        }
        foreach ( $purges as $row ) {
            $events[] = array( $row['time'], sprintf( __( 'Purge · %1$s · %2$d HTML copies', 'mbr-performance' ),
                $triggers[ $row['reason'] ] ?? $triggers['other'], $row['removed'] ) . ' · ' . MBRPE_Purge_Source::describe( $row ), '?page=mbr-performance&tab=overview#mbrpe-purges' );
        }
        foreach ( MBRPE_Impact_Tracker::entries( MBRPE_Impact_Tracker::UPDATES ) as $row ) {
            $label = $names[ $row['type'] ] . ( empty( $row['name'] ) ? '' : ' · ' . $row['name'] );
            $events[] = array( $row['time'], $label, empty( $row['id'] ) || 'core' === $row['type'] ? '' : MBRPE_Guardian::TAB . '#update-' . $row['id'] );
        }
        usort( $events, static function ( $a, $b ) { return $b[0] <=> $a[0]; } );
        foreach ( $events as $event ) {
            $day = wp_date( 'Y-m-d', $event[0] );
            if ( isset( $series[ $day ] ) ) {
                $series[ $day ]['events'][] = $event;
            }
        }
        return $series;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You cannot view this report.', 'mbr-performance' ) );
        }
        $days = in_array( $_GET['days'] ?? '', array( '7', '28', '90' ), true ) ? (int) $_GET['days'] : 28;
        $metric = in_array( $_GET['vital'] ?? '', array( 'LCP', 'INP', 'CLS' ), true ) ? $_GET['vital'] : 'LCP';
        $enabled = ! empty( mbrpe()->get_options( 'rum' )['enabled'] );
        if ( $enabled ) {
            MBRPE_RUM::maybe_aggregate();
            MBRPE_Impact_Tracker::refresh();
        }
        $tracked = MBRPE_Impact_Tracker::entries();
        $purges = MBRPE_Page_Cache_Purge::history();
        $cards = $enabled ? MBRPE_RUM::scorecard() : array();
        $alerts = self::alerts( $tracked, $purges, $cards, $enabled );
        $pages = $enabled ? self::recent_pages( time() ) : array();
        $series = self::timeline( $days, $tracked, $purges, $enabled );
        $history = get_option( MBRPE_Settings_History::OPTION, array() );
        $sources = self::sources();
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/intelligence.php';
    }
}


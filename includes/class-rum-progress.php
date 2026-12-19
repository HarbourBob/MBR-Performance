<?php
/** Compare all retained visits. The daily URL leaderboard contains poor visits only. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_RUM_Progress {
    const OPTION = 'mbrpe_rum_fix_baselines';

    private static function key( $metric, $path ) {
        return $metric . ':' . md5( $path );
    }

    /** Keep only counts, a sample boundary and the setting changed, never the URL or target. */
    public static function record( $metric, $path, $section, $field ) {
        global $wpdb;
        $raw = MBRPE_RUM::raw_table();
        $row = $wpdb->get_results( $wpdb->prepare(
            "SELECT MAX(id) AS last_id, COUNT(*) AS total, SUM(rating = 2) AS poor
             FROM {$raw} WHERE url_hash = %s AND metric = %s AND url_path = %s",
            md5( $path ), $metric, $path
        ), ARRAY_A );
        if ( empty( $row ) ) {
            return false;
        }
        $markers = get_option( self::OPTION, array() );
        $key = self::key( $metric, $path );
        $marker = array(
            'time'    => time(),
            'section' => $section,
            'field'   => $field,
            'last_id' => (int) $row[0]['last_id'],
            'total'   => (int) $row[0]['total'],
            'poor'    => (int) $row[0]['poor'],
        );
        return update_option( self::OPTION, array_slice( array( $key => $marker ) + $markers, 0, 100, true ), false );
    }

    /** End a comparison if History or a manual save reverses its setting. */
    public static function prune( $old = null, $new = null ) {
        $markers = get_option( self::OPTION, array() );
        $keep = array_filter( $markers, static function ( $marker ) use ( $new ) {
            return $marker['time'] >= time() - 28 * DAY_IN_SECONDS
                && ( null === $new || ! empty( $new[ $marker['section'] ][ $marker['field'] ] ) );
        } );
        if ( $keep !== $markers ) {
            update_option( self::OPTION, $keep, false );
        }
    }

    /** One grouped query per metric, including the same-second boundary for each tracked URL. */
    public static function report( $metric, $paths ) {
        global $wpdb;
        if ( ! $paths ) {
            return array();
        }
        $markers = get_option( self::OPTION, array() );
        $raw = MBRPE_RUM::raw_table();
        $hashes = array_map( 'md5', $paths );
        $cutoff = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' UTC' ) - DAY_IN_SECONDS );
        $cases = array();
        $args = array();
        foreach ( $paths as $path ) {
            $marker = $markers[ self::key( $metric, $path ) ] ?? null;
            if ( $marker ) {
                $cases[] = 'WHEN url_hash = %s THEN id > %d';
                $args[] = md5( $path );
                $args[] = $marker['last_id'];
            }
        }
        $flag = 'created_at >= %s';
        if ( $cases ) {
            $flag = 'CASE ' . implode( ' ', $cases ) . ' ELSE ' . $flag . ' END';
        }
        $args = array_merge( $args, array( $cutoff, $metric ), $hashes );
        $in = implode( ',', array_fill( 0, count( $paths ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT url_hash, ({$flag}) AS is_recent, COUNT(*) AS total, SUM(rating = 2) AS poor
             FROM {$raw} WHERE metric = %s AND url_hash IN ({$in}) GROUP BY url_hash, is_recent",
            $args
        ), ARRAY_A );
        $groups = array();
        foreach ( (array) $rows as $row ) {
            $groups[ $row['url_hash'] ][ (int) $row['is_recent'] ] = $row;
        }
        $out = array();
        foreach ( $paths as $path ) {
            $marker = $markers[ self::key( $metric, $path ) ] ?? null;
            $pair = $groups[ md5( $path ) ] ?? array();
            $out[ $path ] = self::describe( $pair[1] ?? array(), $marker ?? ( $pair[0] ?? array() ), $marker );
        }
        return $out;
    }

    private static function fraction( $row ) {
        $n = (int) ( $row['total'] ?? 0 );
        $p = (int) ( $row['poor'] ?? 0 );
        return $n ? sprintf( '%d/%d (%s%%)', $p, $n, round( 100 * $p / $n, 1 ) ) : __( 'no samples', 'mbr-performance' );
    }

    private static function describe( $recent, $before, $marker ) {
        $n = (int) ( $recent['total'] ?? 0 );
        $base = (int) ( $before['total'] ?? 0 );
        $state = 'monitoring';
        $label = __( 'Monitoring', 'mbr-performance' );
        if ( $n >= MBRPE_RUM::MIN_SAMPLES ) {
            $rate = $recent['poor'] / $n;
            if ( $rate > 0.25 ) {
                $state = 'poor';
                $label = __( 'Still failing', 'mbr-performance' );
            } elseif ( $base >= MBRPE_RUM::MIN_SAMPLES && $before['poor'] / $base >= $rate + 0.10 ) {
                $state = 'improving';
                $label = __( 'Improving', 'mbr-performance' );
            } else {
                $state = 'within';
                $label = __( 'Recent p75 outside poor range', 'mbr-performance' );
            }
        }
        $comparison = $marker
            ? __( 'Poor since fix %1$s · Before %2$s', 'mbr-performance' )
            : __( 'Poor in last 24h %1$s · Earlier %2$s', 'mbr-performance' );
        return array(
            'state' => $state,
            'label' => $label,
            'summary' => sprintf( $comparison, self::fraction( $recent ), self::fraction( $before ) ),
            'applied' => $marker ? sprintf( __( 'Fix applied %s', 'mbr-performance' ), wp_date( 'Y-m-d H:i:s', $marker['time'] ) ) : '',
        );
    }
}

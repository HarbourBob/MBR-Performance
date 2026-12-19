<?php
/**
 * Site-wide, observational comparisons for saved configurations.
 * No page identifiers, visitor records or setting values are copied here.
 *
 * @since 2.7.0
 */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Impact_Tracker {
    const OPTION = 'mbrpe_impact_tracker';
    const UPDATES = 'mbrpe_intelligence_updates';
    const LIMIT = 50;
    private static $source = 'settings';

    /** Label a trusted save path, without trusting the submitted action name. */
    public static function with_source( $source, $save ) {
        $previous = self::$source;
        self::$source = $source;
        try {
            return $save();
        } finally {
            self::$source = $previous;
        }
    }

    public static function entries( $option = self::OPTION ) {
        $since = time() - 90 * DAY_IN_SECONDS;
        return array_filter( (array) get_option( $option, array() ), static function ( $row ) use ( $since ) {
            return isset( $row['time'] ) && $row['time'] >= $since;
        } );
    }

    public static function upgraded( $upgrader, $context ) {
        $type = $context['type'] ?? '';
        if ( 'update' !== ( $context['action'] ?? '' ) || ! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ) {
            return;
        }
        $rows = self::entries( self::UPDATES );
        // WordPress sends a singular component or a list for a bulk update.
        $items = (array) ( $context[ $type . 's' ] ?? $context[ $type ] ?? array() );
        $now = time();
        $batch = wp_generate_uuid4();
        foreach ( array_slice( $items ?: array( '' ), 0, self::LIMIT ) as $item ) {
            $item = is_string( $item ) ? sanitize_text_field( $item ) : '';
            $name = 'plugin' === $type ? explode( '/', $item )[0] : $item;
            array_unshift( $rows, array(
                'time' => $now, 'type' => $type, 'name' => substr( $name, 0, 120 ),
                'batch' => $batch, 'id' => wp_generate_uuid4(),
            ) );
        }
        update_option( self::UPDATES, array_slice( $rows, 0, self::LIMIT ), false );
    }

    private static function boundary() {
        global $wpdb;
        $table = MBRPE_RUM::raw_table();
        $id = $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
        return $wpdb->last_error ? false : (int) $id;
    }

    public static function page_scores( $path, $now ) {
        $end = self::boundary();
        return $end ? self::measure( $now - DAY_IN_SECONDS, $now, 0, $end, $path ) : array();
    }

    /** Nearest-rank p75 for all device types. Bound the counts and ranks to the same rows. */
    private static function measure( $from, $to, $first_id, $last_id, $path = '' ) {
        global $wpdb;
        $table = MBRPE_RUM::raw_table();
        $date = 'Y-m-d H:i:s';
        $where = 'created_at >= %s AND created_at <= %s AND id > %d AND id <= %d';
        $args = array( wp_date( $date, $from ), wp_date( $date, $to ), $first_id, $last_id );
        if ( '' !== $path ) {
            $where .= ' AND url_hash = %s AND url_path = %s';
            $args[] = md5( $path );
            $args[] = $path;
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT metric, COUNT(*) AS total FROM {$table} WHERE {$where} GROUP BY metric", $args
        ), ARRAY_A );
        if ( $wpdb->last_error ) {
            return false;
        }
        $out = array();
        foreach ( (array) $rows as $row ) {
            $n = (int) $row['total'];
            if ( $n < 1 || ! isset( MBRPE_RUM::thresholds()[ $row['metric'] ] ) ) {
                continue;
            }
            $rank = (int) ceil( .75 * $n ) - 1;
            $value = $wpdb->get_var( $wpdb->prepare(
                "SELECT value FROM {$table} WHERE {$where} AND metric = %s ORDER BY value LIMIT 1 OFFSET %d",
                array_merge( $args, array( $row['metric'], $rank ) )
            ) );
            if ( null === $value || $wpdb->last_error ) {
                return false;
            }
            $out[ $row['metric'] ] = array( 'samples' => $n, 'p75' => (float) $value );
        }
        return $out;
    }

    /** Called once for each successful administrator write from Settings History. */
    public static function record( $id, $now, $old, $new, $labels ) {
        $rows = self::entries();
        $last = reset( $rows );
        $collect = ! empty( $old['rum']['enabled'] ) && ! empty( $new['rum']['enabled'] )
            && get_option( 'mbrpe_rum_db_version', 0 );
        $boundary = ( $collect || ! empty( $last['open'] ) ) ? self::boundary() : false;
        $overlap = $last && $last['time'] > $now - DAY_IN_SECONDS;
        if ( ! empty( $last['open'] ) ) {
            self::advance( $last, $now, $boundary );
            $last['open'] = false;
            $last['interrupted'] = $overlap;
            $rows[ key( $rows ) ] = $last;
        }
        $before = $collect && false !== $boundary ? self::measure( $now - DAY_IN_SECONDS, $now, 0, $boundary ) : false;
        $row = array(
            'time' => $now, 'source' => self::$source, 'count' => count( $labels ),
            'fields' => array_slice( $labels, 0, 12 ), 'overlap' => $overlap,
            'boundary' => $boundary, 'before' => $before, 'after' => array(),
            'open' => false !== $before, 'until' => $now,
        );
        $rows = array( $id => $row ) + $rows;
        update_option( self::OPTION, array_slice( $rows, 0, self::LIMIT, true ), false );
    }

    private static function advance( &$row, $now, $boundary ) {
        if ( false === $boundary ) {
            return;
        }
        $end = $row['time'] + DAY_IN_SECONDS;
        $until = min( $end - 1, $now );
        $after = self::measure( $row['time'], $until, $row['boundary'], $boundary );
        if ( false === $after ) {
            return;
        }
        $row['observed_id'] = $boundary;
        $row['after'] = $after;
        $row['until'] = $until;
        $row['open'] = $now < $end;
    }

    /** Refresh only the newest comparison, before the scheduled raw-data purge. */
    public static function refresh() {
        $rows = self::entries();
        $last = reset( $rows );
        if ( empty( $last['open'] ) ) {
            return;
        }
        $id = key( $rows );
        $boundary = self::boundary();
        if ( isset( $last['observed_id'] ) && $boundary === $last['observed_id'] && time() < $last['time'] + DAY_IN_SECONDS ) {
            return;
        }
        self::advance( $last, time(), $boundary );
        if ( $last !== $rows[ $id ] && $rows === self::entries() ) {
            $rows[ $id ] = $last;
            update_option( self::OPTION, $rows, false );
        }
    }

    /** Require both a relative change and a small absolute floor to avoid noise near zero. */
    public static function outcome( $row, $metric ) {
        $before = $row['before'][ $metric ] ?? null;
        $after = $row['after'][ $metric ] ?? null;
        if ( ! $before || ! $after || min( $before['samples'], $after['samples'] ) < MBRPE_RUM::MIN_SAMPLES ) {
            return $row['open'] ? 'monitoring' : 'insufficient';
        }
        $floor = array( 'LCP' => 100, 'INP' => 20, 'CLS' => .02 );
        $delta = $after['p75'] - $before['p75'];
        if ( abs( $delta ) + 1e-9 < max( $floor[ $metric ], .1 * $before['p75'] ) ) {
            return 'stable';
        }
        return $delta < 0 ? 'improved' : 'regressed';
    }
}


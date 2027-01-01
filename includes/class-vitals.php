<?php
/** Core Web Vitals. Keep the all-sample scorecard separate from the poor-only URL list. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Vitals {
    const TABS = array( 'vitals', 'vitals-lcp', 'vitals-inp', 'vitals-cls', 'vitals-fixes', 'vitals-verify' );

    public static function register() {
        add_action( 'wp_ajax_mbrpe_vitals', array( __CLASS__, 'ajax' ) );
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $pages = array();
        foreach ( MBRPE_Asset_Manager::page_choices() as $url => $title ) {
            $key = MBRPE_Guardian_Scan::path( $url );
            if ( $key ) { $pages[ $key ] = $title; }
        }
        $path = is_string( $_GET['vital_page'] ?? null ) ? MBRPE_Guardian_Scan::path( wp_unslash( $_GET['vital_page'] ) ) : '';
        $config = array(
            'tab' => $tab, 'pages' => $pages, 'path' => $path ?: MBRPE_Guardian_Scan::path( '/' ),
            'tabs' => array_intersect_key( MBRPE_Admin::get_tab_labels(), array_flip( self::TABS ) ),
            'enabled' => ! empty( mbrpe()->get_options( 'rum' )['enabled'] ),
            'min' => MBRPE_RUM::MIN_SAMPLES, 'thresholds' => MBRPE_RUM::thresholds(),
            'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'mbrpe_vitals_' . get_current_blog_id() ),
            'restore' => admin_url( 'admin-post.php' ),
        );
        echo '<section class="mbr-performance-section mbr-smart" id="mbr-vitals" data-config="' . esc_attr( wp_json_encode( $config ) ) . '"><h2>'
            . esc_html( $config['tabs'][ $tab ] ) . '</h2><div id="cv-app">Loading Core Web Vitals…</div></section>';
    }

    /** Rank by observed volume and distance above the poor threshold, never by traffic inferred from poor visits. */
    public static function finding( $metric, $row, $phases ) {
        $path = $row['url_path'];
        $total = array_sum( $phases );
        arsort( $phases );
        $phase = $total && reset( $phases ) > $total / 2 ? array_key_first( $phases ) : '';
        $poor = (int) $row['poor'];
        $ratio = $row['p75'] / MBRPE_RUM::thresholds()[ $metric ]['poor'];
        $rank = round( $poor * min( 3, max( 1, $ratio ) ), 2 );
        $review = MBRPE_RUM_Fixes::review_url( $metric, $path, wp_create_nonce( MBRPE_RUM_Fixes::row_action( $metric, $path ) ) );
        return array(
            'metric' => $metric, 'path' => $path, 'poor' => $poor, 'p75' => $row['p75'], 'legacy' => $row['legacy'],
            'target' => $row['worst_target'], 'phase' => $phase, 'phases' => $phases, 'review' => $review,
            'confidence' => ! $phase || $total < 3 ? 'Low' : ( $total >= MBRPE_RUM::MIN_SAMPLES ? 'Higher' : 'Moderate' ),
            'rank' => $rank, 'priority' => $rank >= 20 ? 'High' : ( $rank >= 5 ? 'Medium' : 'Low' ),
        );
    }

    /** One bounded result per phase and shortlisted path, even on busy sites. */
    public static function evidence( $rows, $days ) {
        global $wpdb;
        if ( ! $rows ) { return array(); }
        $raw = MBRPE_RUM::raw_table();
        $clauses = $out = array();
        $end = current_time( 'Y-m-d' );
        $start = gmdate( 'Y-m-d', strtotime( $end . ' UTC' ) - ( $days - 1 ) * DAY_IN_SECONDS );
        $args = array( $start . ' 00:00:00', $end . ' 23:59:59' );
        foreach ( $rows as $row ) {
            $match = 'url_hash = %s AND metric = %s';
            $args[] = md5( $row['url_path'] );
            $args[] = $row['metric'];
            if ( 'INP' === $row['metric'] && '' !== $row['worst_target'] ) {
                $match .= ' AND target = %s';
                $args[] = $row['worst_target'];
            }
            $clauses[] = '(' . $match . ')';
        }
        $where = implode( ' OR ', $clauses );
        $cases = array();
        $keys = array( 'LCP'=>array( 'ttfb','delay','load','paint' ), 'INP'=>array( 'input','processing','presentation' ) );
        foreach ( $keys as $metric => $phases ) {
            foreach ( $phases as $phase ) {
                $values = 'LCP' === $metric ? array( "resource $phase", "render $phase" )
                    : array( "pointer $phase", "keyboard $phase", "pointer $phase (LoAF)", "keyboard $phase (LoAF)" );
                // Only fixed beacon names from the lists above enter this expression.
                $cases[] = "WHEN metric = '$metric' AND detail IN ('" . implode( "','", $values ) . "') THEN '$phase'";
            }
        }
        $cases[] = "WHEN metric = 'CLS' AND detail REGEXP '^[0-9]{1,10}$' THEN CASE WHEN detail + 0 < 5000 THEN 'early' ELSE 'late' END";
        $case = implode( ' ', $cases );
        $result = $wpdb->get_results( $wpdb->prepare(
            "SELECT metric, url_hash, CASE {$case} END AS phase_key, COUNT(*) AS n
             FROM {$raw} WHERE rating = 2 AND created_at BETWEEN %s AND %s AND ({$where})
             GROUP BY metric, url_hash, phase_key", $args
        ), ARRAY_A );
        foreach ( (array) $result as $hit ) {
            if ( $hit['phase_key'] ) { $out[ $hit['metric'] ][ $hit['url_hash'] ][ $hit['phase_key'] ] = (int) $hit['n']; }
        }
        return $out;
    }

    public static function report( $days ) {
        $days = in_array( $days, array( 7, 28, 90 ), true ) ? $days : 28;
        $end = current_time( 'Y-m-d' );
        $issues = array();
        if ( empty( mbrpe()->get_options( 'rum' )['enabled'] ) || ! get_option( 'mbrpe_rum_db_version' ) ) {
            return compact( 'days', 'end', 'issues' ) + array( 'scores'=>array(), 'devices'=>array(), 'daily'=>array() );
        }
        MBRPE_RUM::maybe_aggregate();
        $rows = array();
        foreach ( MBRPE_RUM::thresholds() as $metric => $_ ) {
            foreach ( MBRPE_RUM::worst_urls( $metric, 12, $days ) as $row ) {
                $path = $row['url_path'];
                if ( ! $row['poor'] || MBRPE_Guardian_Scan::path( $path ) !== $path ) { continue; }
                $rows[] = array( 'metric'=>$metric ) + $row;
            }
        }
        $counts = self::evidence( $rows, $days );
        foreach ( $rows as $row ) {
            $issues[] = self::finding( $row['metric'], $row, $counts[ $row['metric'] ][ md5( $row['url_path'] ) ] ?? array() );
        }
        usort( $issues, static function ( $a, $b ) { return $b['rank'] <=> $a['rank']; } );
        return compact( 'days', 'end', 'issues' ) + array(
            'scores' => MBRPE_RUM::scorecard( $days ), 'devices' => MBRPE_RUM::device_scores( $days ),
            'daily' => MBRPE_RUM::daily_scores( $days ), 'pending' => MBRPE_RUM::has_pending_raw(),
        );
    }

    public static function ajax() {
        check_ajax_referer( 'mbrpe_vitals_' . get_current_blog_id(), 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_send_json_error( 'Administrator access required.', 403 );
        }
        try {
            $raw = $_POST['payload'] ?? '';
            $in = is_string( $raw ) && strlen( $raw ) < 16384 ? json_decode( wp_unslash( $raw ), true, 10 ) : null;
            if ( ! is_array( $in ) ) { throw new RuntimeException( 'Invalid request.' ); }
            if ( 'report' === ( $in['op'] ?? '' ) ) {
                wp_send_json_success( self::report( $in['days'] ?? 28 ) );
            }
            wp_send_json_success( MBRPE_Vitals_Test::dispatch( $in ) );
        } catch ( RuntimeException $e ) {
            wp_send_json_error( $e->getMessage() );
        }
    }
}


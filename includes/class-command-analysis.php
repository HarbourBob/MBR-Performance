<?php
/** Reduce the scan to counts, paths and suggested actions. No HTML, option values or request URLs. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Command_Analysis {
    public static function database() {
        global $wpdb;
        $old = $wpdb->suppress_errors();
        try {
            $r = MBRPE_DB_Audit::scan();
            $counts = $r['queue']['counts'];
            $auto = $r['auto']['bytes'];
            $expired = $counts['expired'];
            $orphans = array_sum( $counts ) - $expired;
            $health = MBRPE_DB_Audit::score( $auto, $orphans, $expired, false )['health'];
            return compact( 'auto', 'expired', 'orphans', 'health' ) + array( 'total'=>$r['total'] );
        } finally { $wpdb->suppress_errors( $old ); }
    }

    /** One finding per remedy, including all applicable sample paths. */
    private static function suggest( &$actions, $id, $title, $evidence, $tab, $paths, $benefit, $risk, $effort, $key = '', $confidence = 2 ) {
        $rank = 4*$benefit + $confidence + min( 2, count( $paths ) ) - $risk - $effort;
        $priority = $rank >= 11 ? 'High' : ( $rank >= 7 ? 'Medium' : 'Low' );
        $actions[ $id ] = compact( 'id', 'title', 'evidence', 'tab', 'paths', 'benefit', 'risk', 'effort', 'key', 'rank', 'priority', 'confidence' );
    }

    public static function result( $job ) {
        $pages = $job['pages'];
        $db = $job['db'];
        $vitals = MBRPE_Smart_Analysis::vitals();
        $env = MBRPE_Smart_Analysis::environment();
        $options = mbrpe()->get_options();
        $score = MBRPE_Smart_Analysis::score( $pages, $vitals );
        $plan = MBRPE_Smart_Analysis::plan( $pages, 'personal', $options, $env, $vitals );
        $cfg = MBRPE_Page_Cache_Dropin::build_config();
        $actions = $samples = $groups = $cache = array();
        $totals = array_fill_keys( array( 'js','css','images','large','dimensions','external' ), 0 );
        $slowest = null;
        foreach ( $pages as $path=>$r ) {
            $sample = $job['targets'][ $path ];
            if ( isset( $r['error'] ) ) {
                $samples[] = $sample + array( 'error'=>$r['error'] );
                $groups['failed'][] = $path;
                continue;
            }
            $doc = $r['doctor'];
            $ms = $r['metrics']['response'];
            $slowest = max( $slowest, $ms );
            $status = $r['delivery'];
            $cache[] = compact( 'status' );
            if ( 'HIT' !== $status ) { $groups[ ! empty( $r['proxy'] ) ? 'proxy' : $status ][] = $path; }
            if ( $ms > 800 ) { $groups['slow'][] = $path; }
            $counts = array( 'js'=>$doc['js_count'], 'css'=>$doc['css_count'], 'images'=>$doc['images']['total'],
                'dimensions'=>$doc['images']['missing_dimensions'], 'large'=>$r['audit']['counts']['large'] ?? 0, 'external'=>$r['external'] );
            foreach ( $counts as $k=>$n ) {
                $totals[ $k ] += $n;
                if ( $n ) { $groups[ $k ][] = $path; }
            }
            $samples[] = $sample + compact( 'status', 'ms' ) + $counts + array( 'disk'=>$r['disk'], 'expires'=>$r['expires'] );
            if ( 'expired' === $r['disk'] && 'STALE' !== $status ) { $groups['STALE'][] = $path; }
        }
        $n = count( $cache );
        $measured = array_filter( $cache, static function ( $c ) { return 'UNKNOWN' !== $c['status']; } );
        $hits = count( array_filter( $cache, static function ( $c ) { return 'HIT' === $c['status']; } ) );
        $pct = MBRPE_Cache_Intelligence::score( $cache );
        $blocked = $totals['js'] + $totals['css'];
        $conflicts = count( $env['conflicts'] );
        $cards = array(
            'vitals'=>array( 'Core Web Vitals', $score['rows']['vitals']['value'], '/100', count( $vitals ).' of 3 metrics · 28 days', 'vitals' ),
            'cache'=>array( 'Cache hits', $pct, '%', $hits.' of '.count( $measured ).' known responses · '.( $cfg['enabled'] ? 'TTL '.(int) $cfg['ttl'].' s' : 'Page cache off' ), 'cache-dashboard' ),
            'server'=>array( 'Server response', $slowest, ' ms', 'Slowest public HTML request', 'server' ),
            'database'=>array( 'Database health', $db['health'] ?? null, '/100', $db ? size_format( $db['auto'] ).' autoloaded · '.$db['expired'].' expired' : 'Inventory unavailable', 'db-dashboard' ),
            'media'=>array( 'Media', $n ? $totals['large'] : null, ' large', $totals['dimensions'].' missing dimensions · '.$totals['images'].' images', 'media' ),
            'assets'=>array( 'Blocking files', $n ? $blocked : null, '', $totals['js'].' scripts · '.$totals['css'].' stylesheets', 'asset-dashboard' ),
            'third'=>array( 'Third parties', $n ? $totals['external'] : null, '', 'External references in HTML', 'third' ),
            'config'=>array( 'Configuration', $conflicts, '', 'Settings with possible conflicts', 'conflicts' ),
        );
        if ( $conflicts ) {
            self::suggest( $actions,'conflicts','Review overlapping optimisations',implode( ', ', array_slice( array_keys( $env['conflicts'] ),0,6 ) ),'conflicts',array(),3,2,1 );
        }
        if ( ! $db ) { self::suggest( $actions,'db-check','Check database access','Inventory could not be completed.','db-dashboard',array(),2,1,1 ); }
        elseif ( $db['auto'] >= 800000 || $db['orphans'] || $db['expired'] ) {
            self::suggest( $actions,'db','Review database maintenance',size_format( $db['auto'] ).' autoloaded, '.$db['orphans'].' orphan candidates, '.$db['expired'].' expired. Check a backup before maintenance.','db-doctor',array(),$db['auto']>=800000?3:1,2,2 );
        }
        foreach ( MBRPE_RUM::thresholds() as $metric=>$limits ) {
            if ( ! isset( $vitals[ $metric ] ) ) { continue; }
            $row = $vitals[ $metric ];
            $p = $row['p75'];
            $vitals[ $metric ] = array( 'p75'=>$p, 'samples'=>$row['samples'] ) + $limits;
            if ( $p > $limits['good'] ) {
                self::suggest( $actions,$metric,'Investigate visitor '.$metric,MBRPE_Intelligence::format( $metric,$p ).' at p75 across '.$row['samples'].' readings. Review affected pages.','vitals-'.strtolower( $metric ),array(),$p > $limits['poor']?3:2,1,2 );
            }
        }
        foreach ( array(
            'failed'=>array( 'Recheck inaccessible pages','Check loopback access, redirects and exclusions.','audit',3 ),
            'slow'=>array( 'Profile slow responses','HTML took over 800 ms. Compare with an uncached server profile.','server',3 ),
            'proxy'=>array( 'Review hosting cache hits','A proxy served the page. Its MBR header may be old. Check Hosting Proxy Compatibility and clear the hosting cache once if needed.','cache#cache_proxy_revalidate',2 ),
            'BYPASS'=>array( 'Investigate cache bypasses','Verify whether these responses should be shared.','cache-detective',3 ),
            'STALE'=>array( 'Review expired copies','Stale response or expired local copy. Check warming and expiry.','cache-scan',2 ),
            'MISS'=>array( 'Recheck cache misses','A first request may fill the cache. Warm and check again.','cache-warming',2 ),
            'large'=>array( 'Right-size large images',$totals['large'].' large or oversized references in the sample.','media-responsive',2 ),
            'external'=>array( 'Review third-party requests',$totals['external'].' external references. Verify their cost in Performance Lab.','third',2 ),
        ) as $k=>$item ) {
            if ( isset( $groups[ $k ] ) ) {
                self::suggest( $actions,$k,$item[0],$item[1],$item[2],$groups[ $k ],$item[3],1,2,'','external' === $k ? 1 : 2 );
            }
        }
        if ( ! empty( $groups['UNKNOWN'] ) ) {
            self::suggest( $actions,'headers','Check cache visibility',$cfg['enabled'] ? 'No recognised cache status. Send Debug Headers exposes status publicly.' : 'Page caching is off. Check hosting and other caches first.','cache',$groups['UNKNOWN'],2,1,1 );
        }
        // Combine existing specialist alerts with fresh findings for the same remedy.
        foreach ( MBRPE_Guardian::results()['issues'] as $issue ) {
            $path = $issue['path'];
            if ( $issue['dismissed'] || ! isset( $pages[ $path ] ) ) { continue; }
            $metric = $issue['metric'];
            $id = 'cache' === $issue['type'] ? ( isset( $actions['BYPASS'] ) && in_array( $path,$actions['BYPASS']['paths'],true ) ? 'BYPASS' : 'MISS' ) : ( 'failure' === $issue['type'] ? 'failed' : ( 'response' === $metric ? 'slow' : $metric ) );
            if ( isset( $actions[ $id ] ) ) {
                $actions[ $id ]['paths'] = array_values( array_unique( array_merge( $actions[ $id ]['paths'],array( $path ) ) ) );
                if ( false === strpos( $actions[ $id ]['evidence'],'Guardian' ) ) { $actions[ $id ]['evidence'] .= ' Review the open Guardian alert.'; }
            } else {
                self::suggest( $actions,$id,'Review Guardian alert','Open watchlist alert · '.$metric.'. Confirm the budget and latest measurements.','guardian',array( $path ),3,1,1 );
            }
        }
        foreach ( MBRPE_Server::history() as $profile ) {
            $path = $profile['path'];
            if ( ! isset( $pages[ $path ] ) || $profile['time'] < time()-7*DAY_IN_SECONDS ) { continue; }
            if ( $profile['score'] < 80 ) {
                $detail = 'Private profile from '.wp_date( 'j M Y',$profile['time'] ).' · PHP '.$profile['php'].' ms, SQL '.$profile['sql'].' ms.';
                if ( isset( $actions['slow'] ) ) {
                    $actions['slow']['evidence'] .= ' '.$detail;
                    $actions['slow']['paths'] = array_values( array_unique( array_merge( $actions['slow']['paths'],array( $path ) ) ) );
                } else { self::suggest( $actions,'slow','Review server bottlenecks',$detail,'server-doctor',array( $path ),3,1,2 ); }
            }
            break;
        }
        $catalog = MBRPE_Smart_Analysis::catalog();
        $signals = array( 'image_dimensions.add_missing_dimensions'=>'dimensions', 'javascript.defer_javascript'=>'js', 'css.async_css'=>'css' );
        foreach ( $signals as $key=>$type ) {
            if ( empty( $groups[ $type ] ) || isset( $plan[ $key ] ) ) { continue; }
            self::suggest( $actions,$key,'Investigate remaining '.array( 'dimensions'=>'image layout issues','js'=>'blocking scripts','css'=>'blocking styles' )[ $type ],
                $catalog[ $key ][0].' is already enabled. Check page overrides and excluded resources.',$type === 'dimensions' ? 'media-responsive' : 'asset-profiler',$groups[ $type ],2,1,2 );
        }
        foreach ( $plan as $key=>$item ) {
            $c = $catalog[ $key ];
            $eligible = array_values( array_diff( $item['pages'], $item['exceptions'] ) );
            $reason = $item['blocked'] ? 'Blocked · '.implode( ', ', $item['blocked'] ) : $c[1].' '.$c[2];
            $direct = ! $item['blocked'] && $eligible && in_array( $key, MBRPE_Vitals_Test::KEYS, true );
            $benefit = isset( $signals[ $key ] ) ? 3 : ( $item['pick'] ? 2 : 1 );
            self::suggest( $actions,$key,$c[0],$reason,$item['blocked'] ? 'conflicts' : 'smart',$eligible ?: $item['pages'],$benefit,$c[3],$c[3],$direct ? $key : '',isset( $signals[ $key ] ) ? 2 : 1 );
        }
        uasort( $actions, static function ( $a,$b ) { return $b['rank'] <=> $a['rank'] ?: strcmp( $a['id'],$b['id'] ); } );
        $coverage = array_keys( array_filter( array_column( $score['rows'],'value','name' ),'is_numeric' ) );
        $paths = array_keys( array_filter( $pages, static function ( $r ) { return empty( $r['error'] ); } ) );
        sort( $paths );
        $scope = hash( 'sha256', serialize( array( $paths,$coverage,array_keys( $vitals ) ) ) );
        $actions = array_values( $actions );
        return compact( 'cards','samples','actions','vitals','score','scope','n','db' ) + array( 'time'=>time(), 'revision'=>$job['revision'], 'id'=>$job['id'] );
    }

    public static function append( $data, $run ) {
        $history = array_values( array_filter( $data['history'] ?? array(), static function ( $r ) use ( $run ) { return $r['time'] >= $run['time'] - 90*DAY_IN_SECONDS; } ) );
        $prior = null;
        foreach ( $history as $point ) {
            if ( $point['scope'] === $run['scope'] ) { $prior = $point; break; }
        }
        $summary = array_intersect_key( $run,array_flip( array( 'time','scope','id' ) ) ) + array(
            'score'=>$run['score']['value'], 'values'=>array_map( static function ( $c ) { return $c[1]; }, $run['cards'] ),
            'issues'=>array_column( $run['actions'],'title','id' ),
        );
        $run['prior'] = $prior;
        $run['cleared'] = $prior ? array_values( array_diff_key( $prior['issues'],$summary['issues'] ) ) : array();
        $run['new'] = $prior ? array_values( array_diff_key( $summary['issues'],$prior['issues'] ) ) : array();
        array_unshift( $history,$summary );
        return array( 'latest'=>$run, 'history'=>array_slice( $history,0,90 ) );
    }
}

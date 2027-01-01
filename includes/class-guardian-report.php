<?php
/** Shared dashboard, email and comparison calculations. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Guardian_Report {
    public static function labels() {
        return array(
            'LCP' => 'LCP', 'INP' => 'INP', 'CLS' => 'CLS',
            'images' => __( 'Image weight', 'mbr-performance' ),
            'bytes' => __( 'Page size', 'mbr-performance' ),
            'requests' => __( 'HTTP requests', 'mbr-performance' ),
            'response' => __( 'Response time', 'mbr-performance' ),
            'js' => 'JavaScript', 'css' => 'CSS',
        );
    }

    public static function format( $key, $value ) {
        if ( null === $value ) {
            return '—';
        }
        if ( in_array( $key, array( 'bytes', 'images', 'css', 'js' ), true ) ) {
            return $value >= 1000000 ? number_format_i18n( $value / 1000000, 2 ) . ' MB' : number_format_i18n( $value / 1000, 1 ) . ' kB';
        }
        return 'requests' === $key ? number_format_i18n( $value ) : MBRPE_Intelligence::format( $key, $value );
    }

    public static function critical( $issue ) {
        return 'failure' === $issue['type'] || ( 'budget' === $issue['type'] && $issue['value'] >= 1.5 * $issue['before'] );
    }

    public static function summary( $config, $data ) {
        $pages = $data['runs'][0]['pages'] ?? array();
        $summary = array( 'passed' => 0, 'failed' => 0, 'healthy' => 0, 'critical' => 0, 'active' => 0, 'rises' => 0, 'budgets' => array(), 'states' => array() );
        $affected = array();
        foreach ( $data['issues'] as $issue ) {
            $affected[ $issue['path'] ] = true;
            if ( ! $issue['dismissed'] ) {
                ++$summary['active'];
                if ( 'rise' === $issue['type'] ) {
                    ++$summary['rises'];
                }
                if ( self::critical( $issue ) ) {
                    ++$summary['critical'];
                }
            }
        }
        foreach ( $config['paths'] as $path ) {
            $page = $pages[ $path ] ?? null;
            if ( isset( $affected[ $path ] ) ) {
                $state = 'review';
            } elseif ( ! $page || $page['missing'] || array_diff_key( $config['limits'], $page['metrics'] ) ) {
                $state = 'pending';
            } else {
                $state = 'healthy';
                ++$summary['healthy'];
            }
            $summary['states'][ $path ] = $state;
        }
        foreach ( $config['limits'] as $key => $limit ) {
            $values = array();
            $partial = false;
            foreach ( $pages as $path => $page ) {
                if ( isset( $page['metrics'][ $key ] ) ) {
                    $values[ $path ] = $page['metrics'][ $key ];
                    $partial = $partial || ( in_array( $key, array( 'bytes', 'images' ), true ) && $page['missing'] );
                }
            }
            arsort( $values );
            $value = $values ? reset( $values ) : null;
            $state = $value > $limit ? 'failed' : ( $partial || count( $values ) < count( $config['paths'] ) ? 'pending' : 'passed' );
            if ( 'pending' !== $state ) {
                ++$summary[ $state ];
            }
            $summary['budgets'][ $key ] = array( 'value' => $value, 'path' => key( $values ), 'state' => $state, 'limit' => $limit );
        }
        return $summary;
    }

    public static function description( $issue ) {
        if ( 'failure' === $issue['type'] ) {
            return __( 'Page check failed', 'mbr-performance' );
        }
        if ( 'cache' === $issue['type'] ) {
            return __( 'Repeated cache misses or an unexpected bypass', 'mbr-performance' );
        }
        $key = $issue['metric'];
        $pattern = 'budget' === $issue['type']
            ? __( '%1$s over budget · %2$s target · %3$s measured', 'mbr-performance' )
            : __( '%1$s increased from %2$s to %3$s', 'mbr-performance' );
        return sprintf( $pattern, self::labels()[ $key ], self::format( $key, $issue['before'] ), self::format( $key, $issue['value'] ) );
    }

    public static function advice( $issue ) {
        if ( 'failure' === $issue['type'] ) {
            return __( 'Check the public address, redirects and loopback access.', 'mbr-performance' );
        }
        if ( 'images' === $issue['metric'] ) { return __( 'Compare local image widths and formats in Media Intelligence.', 'mbr-performance' ); }
        if ( 'cache' === $issue['type'] || 'response' === $issue['metric'] ) {
            return __( 'Check exclusions, recent purges and cache headers.', 'mbr-performance' );
        }
        if ( in_array( $issue['metric'], array( 'js', 'css', 'requests', 'INP' ), true ) ) {
            return __( 'Compare script and stylesheet changes in Doctor.', 'mbr-performance' );
        }
        return 'CLS' === $issue['metric'] ? __( 'Check image dimensions, banners and font swaps.', 'mbr-performance' )
            : __( 'Inspect large images and render-blocking files.', 'mbr-performance' );
    }

    /** Nearest retained checks on either side, with no interpolated values. */
    public static function around( $runs, $time ) {
        $before = $after = null;
        foreach ( $runs as $run ) {
            if ( $run['time'] > $time ) {
                $after = $run;
            } elseif ( $run['time'] < $time ) {
                $before = $run;
                break;
            }
        }
        return array( $before, $after );
    }

    public static function changes( $before, $after, $config ) {
        $lines = array();
        foreach ( $after['pages'] ?? array() as $path => $page ) {
            if ( empty( $before['pages'][ $path ] ) ) {
                continue;
            }
            $prior = $before['pages'][ $path ];
            $changes = array();
            $rises = array();
            foreach ( MBRPE_Guardian::detect( array( $path => $page ), array( $path => $prior ), array(), $config, $after['time'] ) as $issue ) {
                if ( 'rise' === $issue['type'] ) {
                    $rises[] = $issue['metric'];
                }
            }
            foreach ( array_intersect_key( $page['metrics'], $prior['metrics'] ) as $key => $value ) {
                $base = $prior['metrics'][ $key ];
                if ( $value != $base ) {
                    $changes[ $key ] = self::labels()[ $key ] . ' ' . self::format( $key, $base ) . ' → ' . self::format( $key, $value );
                }
            }
            $lines[ $path ] = array( 'rises' => $rises, 'changes' => $changes, 'failed' => $page['error'] || $prior['error'] );
        }
        return $lines;
    }

    /** Compare daily snapshots, so repeated manual checks cannot weight a day more heavily. */
    public static function weeks( $runs, $now ) {
        $weeks = array( array(), array() );
        $seen = array();
        foreach ( $runs as $run ) {
            $age = (int) floor( ( $now - $run['time'] ) / DAY_IN_SECONDS );
            if ( $age < 0 || $age >= 14 || isset( $seen[ $age ] ) ) {
                continue;
            }
            $seen[ $age ] = true;
            $week = (int) ( $age >= 7 );
            foreach ( self::labels() as $key => $label ) {
                $values = array_column( array_column( $run['pages'], 'metrics' ), $key );
                if ( $values ) {
                    $weeks[ $week ][ $key ][] = max( $values );
                }
            }
            foreach ( array( 'breaches', 'count' ) as $key ) {
                if ( isset( $run[ $key ] ) && ! isset( $weeks[ $week ][ $key ] ) ) {
                    $weeks[ $week ][ $key ] = array( $run[ $key ] );
                }
            }
        }
        foreach ( $weeks as &$week ) {
            foreach ( $week as $key => $values ) {
                sort( $values, SORT_NUMERIC );
                $mid = ( count( $values ) - 1 ) / 2;
                $week[ $key ] = ( $values[ (int) $mid ] + $values[ (int) ceil( $mid ) ] ) / 2;
            }
        }
        unset( $week );
        return $weeks;
    }

    public static function email( $data, $kind, $issues ) {
        $weekly = 'weekly' === $kind;
        $url = admin_url( 'admin.php' . MBRPE_Guardian::TAB );
        $html = '<div style="max-width:640px;margin:auto;font:15px/1.55 Arial,sans-serif;color:#233347;border:1px solid #cbd6e1">'
            . '<div style="background:#162331;color:#fff;padding:20px"><strong style="color:#7ddcff">MBR PERFORMANCE</strong><h2 style="color:white;margin:4px 0">'
            . esc_html( $weekly ? __( 'Weekly performance report', 'mbr-performance' ) : __( 'Performance alerts', 'mbr-performance' ) )
            . '</h2>' . esc_html( home_url( '/' ) . ' · ' . wp_date( 'j M Y', time() ) ) . '</div><div style="padding:20px">';
        if ( $weekly ) {
            list( $current, $previous ) = self::weeks( $data['runs'], time() );
            $html .= '<p>' . esc_html__( 'Median of the highest available watchlist reading in each 24-hour period. Counts use the last check of each week. A dash means no data.', 'mbr-performance' ) . '</p>';
            $html .= '<table cellpadding="8" style="border-collapse:collapse;width:100%;text-align:left"><tr style="background:#ebf3fa"><th>'
                . esc_html__( 'Metric', 'mbr-performance' ) . '</th><th>' . esc_html__( 'Last 7 days', 'mbr-performance' ) . '</th><th>'
                . esc_html__( 'Previous 7', 'mbr-performance' ) . '</th></tr>';
            $labels = self::labels() + array( 'breaches' => __( 'Budget breaches', 'mbr-performance' ), 'count' => __( 'Outstanding issues', 'mbr-performance' ) );
            foreach ( $labels as $key => $label ) {
                $a = $current[ $key ] ?? null;
                $b = $previous[ $key ] ?? null;
                $delta = null === $a || null === $b ? 0 : $a - $b;
                $unit = in_array( $key, array( 'breaches', 'count' ), true ) ? 'requests' : $key;
                $colour = $delta > 0 ? '#aa382d' : ( $delta < 0 ? '#006c4f' : '#233347' );
                $html .= '<tr style="border-bottom:1px solid #dce5ee"><td>' . esc_html( $label ) . '</td><td style="color:' . $colour . '"><b>'
                    . esc_html( self::format( $unit, $a ) . ( $delta < 0 ? ' ↓' : ( $delta > 0 ? ' ↑' : '' ) ) ) . '</b></td><td>'
                    . esc_html( self::format( $unit, $b ) ) . '</td></tr>';
            }
            $html .= '</table><p>' . esc_html__( 'Lower is better. Visitor p75 uses LCP, INP and CLS. Page weight and requests are markup estimates. External files can make the actual size larger.', 'mbr-performance' ) . '</p>';
        }
        $html .= '<h3>' . esc_html__( 'What to check', 'mbr-performance' ) . '</h3>';
        $groups = array();
        foreach ( $issues as $issue ) {
            if ( $issue['dismissed'] ) {
                continue;
            }
            $path = $issue['path'];
            $groups[ $path ]['items'][] = self::description( $issue );
            $groups[ $path ]['advice'][] = self::advice( $issue );
            $groups[ $path ]['updates'] = ( $groups[ $path ]['updates'] ?? array() ) + ( $issue['updates'] ?? array() );
        }
        foreach ( $groups as $path => $group ) {
            $html .= '<h4 style="margin-bottom:6px;overflow-wrap:anywhere">' . esc_html( $path ) . '</h4><ul style="margin-top:0">';
            foreach ( $group['items'] as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul><p>' . esc_html( implode( ' ', array_unique( $group['advice'] ) ) ) . '</p>';
            if ( $group['updates'] ) {
                $html .= '<p>' . esc_html( sprintf( __( 'Updated between checks (possible association only) · %s', 'mbr-performance' ), implode( ', ', $group['updates'] ) ) ) . '</p>';
            }
        }
        if ( ! $groups ) {
            $html .= '<p>' . esc_html( empty( $current ) ? __( 'No checks this week. Review the schedule.', 'mbr-performance' ) : __( 'No open alerts on the latest check.', 'mbr-performance' ) ) . '</p>';
        }
        return $html . '<p><a style="color:#005784" href="' . esc_url( $url ) . '">' . esc_html__( 'Review all results and manage emails in Guardian', 'mbr-performance' ) . '</a></p></div></div>';
    }
}

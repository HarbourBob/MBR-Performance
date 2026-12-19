<?php
/**
 * Guided fixes for individual rows of the Worst offenders report.
 * The path and attribution came from a public beacon. Never interpret them
 * as an option name, a CSS selector, a host or a command to change settings.
 */
defined( 'ABSPATH' ) || exit;

final class MBRPE_RUM_Fixes {
    private const SETTINGS = array(
        'dimensions' => array( 'image_dimensions', 'add_missing_dimensions', 'webp' ),
        'decode'     => array( 'image_dimensions', 'decoding_async', 'webp' ),
        'defer'      => array( 'javascript', 'defer_javascript', 'javascript' ),
        'video'      => array( 'lazy_loading', 'video_facade', 'lazy-loading' ),
        'fonts'      => array( 'fonts', 'fallback_metrics', 'fonts' ),
    );

    public static function row_action( $metric, $path ) {
        return 'mbrpe_rum_' . get_current_blog_id() . '_' . $metric . '_' . hash( 'sha256', $path );
    }

    // Stored paths already include the site's subdirectory. Preserve escapes
    // in the request, but check decoded segments and reject truncated paths.
    public static function page_url( $path ) {
        $base = rtrim( home_url( '/' ), '/' );
        $root = (string) wp_parse_url( $base, PHP_URL_PATH );
        $decoded = rawurldecode( $path );
        if ( strlen( $path ) >= 190 || 0 !== strpos( $path, $root . '/' )
            || false !== strpos( $decoded, '//' ) || false !== strpos( $decoded, '\\' )
            || preg_match( '~[\x00-\x1f\x7f?#%]|/(?:\.\.?|wp-admin|wp-json)(?:/|$)|\.php(?:/|$)~i', $decoded ) ) {
            return '';
        }
        return $base . substr( $path, strlen( $root ) );
    }

    private static function guidance( $metric ) {
        switch ( $metric ) {
            case 'CLS':
                return __( 'Check the reported element and the content above it. Reserve space for banners, embeds and late-loading images. The element that moved may not have caused the shift.', 'mbr-performance' );
            case 'INP':
                return __( 'Reproduce the reported interaction on a phone. Check the click handler and long JavaScript tasks in a browser performance recording. A page scan cannot time an interaction.', 'mbr-performance' );
            default:
                return __( 'Check whether the reported element is the main image. If so, exclude it from lazy loading and check its priority. For text, check font loading and blocking styles.', 'mbr-performance' );
        }
    }

    /**
     * What retained poor visits say about where the time went. A page scan
     * sees markup only, so this decides which of its findings matter.
     *
     * @return array Evidence notes, preferred tab, dominant phase and next step.
     */
    private static function field_evidence( $metric, $path, $target, $options ) {
        $notes = array();
        if ( 'INP' === $metric ) {
            $interaction = MBRPE_RUM::interaction_note( $path, $target );
            if ( $interaction ) {
                $notes[] = $interaction;
            }
        }
        $counts = MBRPE_RUM::phase_counts( $metric, $path, $target );
        if ( ! $counts ) {
            return array( $notes, '', '', '' );
        }
        arsort( $counts );
        $cached = ! empty( $options['cache']['enabled'] ) && ! MBRPE_Page_Cache::competing_cache();
        $phases = array(
            'ttfb'         => array(
                __( 'waiting for the server to respond', 'mbr-performance' ),
                $cached
                    ? __( 'Page caching is on. Use Cache inspector to check this URL for exclusions or a missing copy. Compare a logged-out request and check preloading.', 'mbr-performance' )
                    : __( 'Page caching is off or paused in MBR. Check for another active cache before enabling it. For a dynamic page, investigate the server response directly.', 'mbr-performance' ),
                'cache',
            ),
            'delay'        => array(
                __( 'a late start to the main resource request', 'mbr-performance' ),
                __( 'Check when the main resource is discovered. Avoid lazy loading a visible hero image and review its priority before adding a preload.', 'mbr-performance' ),
                'preloading',
            ),
            'load'         => array(
                __( 'downloading the main resource', 'mbr-performance' ),
                __( 'The file itself is slow to arrive. Check its size and format on the WebP / AVIF tab and serve it at the size it is displayed.', 'mbr-performance' ),
                'webp',
            ),
            'paint'        => array(
                __( 'a delay before the main content painted', 'mbr-performance' ),
                __( 'Check blocking scripts, styles and fonts. A render delay can also come from hidden content or a busy main thread.', 'mbr-performance' ),
                'javascript',
            ),
            'input'        => array(
                __( 'the page being busy when the visitor interacted', 'mbr-performance' ),
                __( 'Record the interaction and look for long tasks that ran before the event handler. Check whether any can run later.', 'mbr-performance' ),
                'javascript',
            ),
            'processing'   => array(
                __( 'the code that handles the interaction', 'mbr-performance' ),
                __( 'Profile the event handlers for this control. Look for long tasks and expensive work inside them.', 'mbr-performance' ),
                'javascript',
            ),
            'presentation' => array(
                __( 'the browser drawing the result', 'mbr-performance' ),
                __( 'Look for large page updates or layout work started by the interaction, such as opening a big menu or filtering a long list.', 'mbr-performance' ),
                'javascript',
            ),
            'early'        => array(
                __( 'the largest layout shift occurring within five seconds of navigation', 'mbr-performance' ),
                __( 'Images without dimensions, web fonts swapping in and banners inserted at the top are the usual causes.', 'mbr-performance' ),
                'webp',
            ),
            'late'         => array(
                __( 'the largest layout shift occurring at least five seconds after navigation', 'mbr-performance' ),
                __( 'Adverts, embeds, consent banners and content loaded on scroll are the usual causes. Image dimensions alone are unlikely to fix this.', 'mbr-performance' ),
                'lazy-loading',
            ),
        );
        $total = array_sum( $counts );
        $phase = key( $counts );
        $most  = current( $counts );
        if ( 2 * $most <= $total ) {
            $parts = array();
            foreach ( $counts as $key => $n ) {
                if ( $n ) {
                    $parts[] = sprintf( __( '%1$d for %2$s', 'mbr-performance' ), $n, $phases[ $key ][0] );
                }
            }
            $notes[] = sprintf( __( 'The timing evidence is mixed (%s).', 'mbr-performance' ), implode( ', ', $parts ) );
            return array( $notes, 'rum', 'mixed', __( 'No single pattern accounts for more than half the timed samples. Check more visits before changing settings site-wide.', 'mbr-performance' ) );
        }
        list( $label, $advice, $tab ) = $phases[ $phase ];
        $notes[] = sprintf(
            /* translators: 1: observed timing pattern, 2: matching samples, 3: all timed samples. */
            __( 'Most common pattern — %1$s (%2$d of %3$d retained poor samples with timing detail).', 'mbr-performance' ),
            $label, $most, $total
        );
        if ( $total < 3 ) {
            $notes[] = __( 'Fewer than three timed samples are available. Treat this as a clue and recheck after more visits.', 'mbr-performance' );
        }
        $notes[] = $advice;
        return array( $notes, $tab, $phase, '' );
    }

    // A proposal is only valid for this row and this configuration. A second
    // administrator changing any setting invalidates the pending confirmation.
    private static function proposal( $action, $options ) {
        return $action . '_apply_' . hash( 'sha256', serialize( $options ) );
    }

    public static function ajax() {
        check_ajax_referer( 'mbrpe_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'mbr-performance' ) ), 403 );
        }
        $result = self::process( $_POST, isset( $_POST['proposal'] ) );
        if ( isset( $result['error'] ) ) {
            wp_send_json_error( array( 'message' => $result['error'] ) );
        }
        wp_send_json_success( $result );
    }

    /** Real link so the scan works even without the admin JavaScript. */
    public static function review_url( $metric, $path, $row ) {
        return admin_url( 'admin.php?page=mbr-performance&tab=rum&rum_scan=1' )
            . '&metric=' . rawurlencode( $metric ) . '&path=' . rawurlencode( $path )
            . '&row=' . rawurlencode( $row ) . '#mbrpe-review';
    }

    /** Render outside the settings form. A GET can only request a preview. */
    public static function render_review() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $back = admin_url( 'admin.php?page=mbr-performance&tab=rum' );
        $result = self::process( $_GET, false );
        ?>
        <div id="mbrpe-review" class="mbr-performance-section">
            <h2><?php esc_html_e( 'RUM · Find a fix', 'mbr-performance' ); ?></h2>
            <?php if ( isset( $result['error'] ) ) : ?>
                <p><?php echo esc_html( $result['error'] ); ?></p>
            <?php else : ?>
                <p><strong><?php echo esc_html( $_GET['metric'] ); ?></strong>
                    <code><?php echo esc_html( wp_unslash( $_GET['path'] ) ); ?></code></p>
                <div class="mbr-rum-progress">
                    <strong data-state="<?php echo esc_attr( $result['progress']['state'] ); ?>"><?php echo esc_html( $result['progress']['label'] ); ?></strong>
                    <span><?php echo esc_html( $result['progress']['summary'] ); ?></span>
                    <small><?php echo esc_html( $result['progress']['applied'] ); ?></small>
                </div>
                <p><strong><?php echo esc_html( $result['message'] ); ?></strong></p>
                <?php
                $groups = array(
                    __( 'From real visits', 'mbr-performance' )   => $result['field'],
                    __( 'From the page scan', 'mbr-performance' ) => $result['notes'],
                );
                foreach ( array_filter( $groups ) as $heading => $items ) :
                    ?>
                    <h4><?php echo esc_html( $heading ); ?></h4>
                    <ul class="ul-disc">
                        <?php foreach ( $items as $note ) : ?>
                            <li><?php echo esc_html( $note ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
                <?php if ( $result['guide'] ) : ?>
                    <p><?php echo esc_html( $result['guide'] ); ?></p>
                <?php endif; ?>
                <?php if ( isset( $result['proposal'] ) ) : ?>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <input type="hidden" name="action" value="mbrpe_apply_rum_fix">
                        <?php foreach ( array( 'metric', 'path', 'row' ) as $key ) : ?>
                            <input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( wp_unslash( $_GET[ $key ] ) ); ?>">
                        <?php endforeach; ?>
                        <input type="hidden" name="proposal" value="<?php echo esc_attr( $result['proposal'] ); ?>">
                        <p><?php esc_html_e( 'This changes one setting across the whole site and clears cached pages. You can undo it in History.', 'mbr-performance' ); ?></p>
                        <button type="submit" class="button button-primary"><?php esc_html_e( 'Apply site-wide', 'mbr-performance' ); ?></button>
                    </form>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url( self::review_url( $_GET['metric'], wp_unslash( $_GET['path'] ), $_GET['row'] ) ); ?>"><?php esc_html_e( 'Recheck', 'mbr-performance' ); ?></a>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=mbr-performance&tab=' . $result['tab'] ) ); ?>"><?php esc_html_e( 'Review settings', 'mbr-performance' ); ?></a>
                <a class="button" href="<?php echo esc_url( $result['url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View page', 'mbr-performance' ); ?></a>
            <?php endif; ?>
            <a class="button" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back to RUM', 'mbr-performance' ); ?></a>
        </div>
        <?php
    }

    /** Native fallback. The proposal nonce covers the site, row and settings. */
    public static function apply_post() {
        if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'mbr-performance' ), '', array( 'response' => 403 ) );
        }
        $result = self::process( $_POST, true );
        if ( empty( $result['applied'] ) ) {
            wp_die( esc_html( $result['error'] ?? $result['message'] ), '', array( 'back_link' => true ) );
        }
        $status = empty( $result['warning'] ) ? 'saved' : 'warning';
        wp_safe_redirect( admin_url( 'admin.php?page=mbr-performance&tab=rum&rum_fix=' . $status ) );
        exit;
    }

    private static function process( $input, $apply ) {
        $metric = isset( $input['metric'] ) && is_string( $input['metric'] ) ? $input['metric'] : '';
        $path   = isset( $input['path'] ) && is_string( $input['path'] ) ? wp_unslash( $input['path'] ) : '';
        $action = self::row_action( $metric, $path );
        $url    = self::page_url( $path );
        if ( ! in_array( $metric, array( 'LCP', 'CLS', 'INP' ), true ) || ! $url || ! isset( $input['row'] ) || ! is_string( $input['row'] ) || ! wp_verify_nonce( $input['row'], $action ) ) {
            return array( 'error' => __( 'Cannot verify this page. Refresh RUM or check its public URL in Doctor.', 'mbr-performance' ) );
        }

        $options = get_option( 'mbrpe_options', array() );
        $valid = false;
        if ( $apply && isset( $input['proposal'] ) && is_string( $input['proposal'] ) ) {
            foreach ( array_keys( self::SETTINGS ) as $key ) {
                if ( wp_verify_nonce( $input['proposal'], self::proposal( $action . '_' . $key, $options ) ) ) {
                    $valid = true;
                    break;
                }
            }
        }
        if ( empty( $options['rum']['enabled'] ) || ( $apply && ! $valid ) ) {
            return array( 'error' => __( 'The settings or session changed. Refresh RUM and scan again.', 'mbr-performance' ) );
        }

        $target = MBRPE_RUM::reported_target( $metric, $path );
        $scan = MBRPE_Performance_Doctor::instance()->rum_finding( $url, $metric, $target );
        $progress = MBRPE_RUM_Progress::report( $metric, array( $path ) );
        $result = array(
            'guide'    => self::guidance( $metric ),
            'notes'    => is_wp_error( $scan ) ? array() : $scan['notes'],
            'progress' => $progress[ $path ],
            'tab'      => 'CLS' === $metric ? 'webp' : 'javascript',
            'url'      => $url,
        );
        list( $result['field'], $tab, $phase, $advice ) = self::field_evidence( $metric, $path, $target, $options );
        if ( $tab ) {
            $result['tab'] = $tab;
        }
        if ( $phase ) {
            // Specific guidance is already in the field notes. Do not append unrelated generic advice.
            $result['guide'] = $advice;
        }
        if ( in_array( $result['progress']['state'], array( 'within', 'improving' ), true ) ) {
            $result['field'][] = __( 'Recent p75 is outside the poor range. Earlier poor visits can keep this page in the list. Review the trend before changing another site-wide setting.', 'mbr-performance' );
        }
        if ( is_wp_error( $scan ) ) {
            if ( $apply ) {
                return array( 'error' => $scan->get_error_message() );
            }
            $result['message'] = $scan->get_error_message();
            return $result;
        }

        // A page-wide observation cannot explain a different measured bottleneck.
        // Retain the original scan-only workflow when phase data is unavailable.
        if ( $phase ) {
            $matching = array(
                'paint' => array( 'defer' ),
                'early' => array( 'dimensions', 'fonts', 'video' ),
                'input' => array( 'decode', 'video' ),
            );
            $scan['fixes'] = array_intersect_key( $scan['fixes'], array_flip( $matching[ $phase ] ?? array() ) );
            if ( ! $scan['fixes'] ) {
                if ( $apply ) {
                    return array( 'error' => __( 'The current evidence no longer supports that change. Recheck the page.', 'mbr-performance' ) );
                }
                $result['message'] = __( 'No site-wide change suggested for this timing pattern.', 'mbr-performance' );
                return $result;
            }
        }
        $names = array(
            'dimensions' => __( 'Add missing image dimensions', 'mbr-performance' ),
            'decode'     => __( 'Asynchronous image decoding', 'mbr-performance' ),
            'defer'      => __( 'Defer JavaScript', 'mbr-performance' ),
            'video'      => __( 'Video Facade', 'mbr-performance' ),
            'fonts'      => __( 'Fallback font metrics', 'mbr-performance' ),
        );
        $locked = ! MBRPE_Settings_History::allowed() || ( is_multisite() && MBRPE_Multisite::site_uses_network_defaults() );
        $conflicts = MBRPE_Conflict_Detector::get_active_conflicts();
        $candidate = '';
        foreach ( $scan['fixes'] as $id => $description ) {
            list( $section, $field ) = self::SETTINGS[ $id ];
            if ( ! empty( $options[ $section ][ $field ] ) ) {
                $result['notes'][] = sprintf( __( 'Already enabled — %s.', 'mbr-performance' ), $names[ $id ] );
                continue;
            }
            foreach ( $conflicts as $entry ) {
                if ( isset( $entry['overlaps'][ $section . '.' . $field ] ) ) {
                    $result['notes'][] = sprintf( __( 'Check Diagnostics before enabling %s. Another active plugin may overlap.', 'mbr-performance' ), $names[ $id ] );
                    $result['tab'] = 'diagnostics';
                    continue 2;
                }
            }
            if ( ! $candidate ) {
                $candidate = $id;
            } else {
                $result['notes'][] = sprintf( __( 'Another option to review — %s', 'mbr-performance' ), $description );
            }
        }
        if ( $locked || ! $candidate ) {
            if ( $locked ) {
                $result['message'] = __( 'Site settings are managed by the network. Share these findings with the network administrator.', 'mbr-performance' );
            } elseif ( 'poor' === $result['progress']['state'] ) {
                $result['message'] = __( 'Manual intervention required. Recent visits still fail and this scan found no further setting to apply.', 'mbr-performance' );
            } elseif ( 'monitoring' === $result['progress']['state'] ) {
                $result['message'] = __( 'Monitoring. There are too few recent samples to judge the result. No further automatic change was found.', 'mbr-performance' );
            } else {
                $result['message'] = __( 'No further automatic change suggested. Continue monitoring new visits.', 'mbr-performance' );
            }
            return $result;
        }
        list( $section, $field, $result['tab'] ) = self::SETTINGS[ $candidate ];
        $token = self::proposal( $action . '_' . $candidate, $options );
        if ( ! $apply ) {
            $result['message']  = __( 'Further optimisation available. ', 'mbr-performance' ) . $scan['fixes'][ $candidate ];
            $result['proposal'] = wp_create_nonce( $token );
            return $result;
        }
        if ( ! wp_verify_nonce( $input['proposal'], $token ) ) {
            return array( 'error' => __( 'The scan now suggests a different setting. Recheck this URL before applying.', 'mbr-performance' ) );
        }

        // The ordinary Settings API sanitiser expands sparse sections. Preserve
        // every other field exactly, including absent defaults and exclusions.
        $guard = static function ( $clean, $old ) use ( $options, $section, $field ) {
            if ( $old !== $options || empty( $clean[ $section ][ $field ] ) ) {
                return $old;
            }
            $old[ $section ][ $field ] = true;
            return $old;
        };
        $changes = $options[ $section ] ?? array();
        $changes[ $field ] = true;
        add_filter( 'pre_update_option_mbrpe_options', $guard, 99, 2 );
        try {
            $saved = MBRPE_Impact_Tracker::with_source( 'fix', static function () use ( $section, $changes ) {
                return update_option( 'mbrpe_options', array( $section => $changes ) );
            } );
        } finally {
            remove_filter( 'pre_update_option_mbrpe_options', $guard, 99 );
        }
        if ( ! $saved ) {
            return array( 'error' => __( 'Could not apply the change. Refresh RUM and try again.', 'mbr-performance' ) );
        }
        $recorded = MBRPE_RUM_Progress::record( $metric, $path, $section, $field );
        $progress = MBRPE_RUM_Progress::report( $metric, array( $path ) );
        $warning = '';
        if ( ! $recorded ) {
            $warning = __( 'The change was saved but the comparison baseline could not be recorded.', 'mbr-performance' );
        } elseif ( get_settings_errors( 'mbrpe_options' ) ) {
            $warning = __( 'The save reported a warning. Check History and the Cache tab.', 'mbr-performance' );
        }
        return array(
            'progress' => $progress[ $path ],
            'applied' => true,
            'url'     => $url,
            /* translators: %s: optimisation setting. */
            'message' => sprintf( __( 'Enabled “%s” site-wide. Check the page now and compare new visits over time. Past measurements are unchanged.', 'mbr-performance' ), $names[ $candidate ] ),
            'warning' => $warning,
        );
    }
}

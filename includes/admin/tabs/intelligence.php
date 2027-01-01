<?php
/** Read-only admin view. All measurements and events are site-local. */
defined( 'ABSPATH' ) || exit;
$labels = array(
    'monitoring'   => __( 'Monitoring', 'mbr-performance' ),
    'insufficient' => __( 'Too few samples', 'mbr-performance' ),
    'improved'     => __( 'Improved', 'mbr-performance' ),
    'regressed'    => __( 'Regressed', 'mbr-performance' ),
    'stable'       => __( 'Stable', 'mbr-performance' ),
);
$thresholds = MBRPE_RUM::thresholds();
$base = self::TAB;
?>
<div class="mbr-performance-tab-content mbr-pi">
    <section class="mbr-performance-section">
        <h2><?php esc_html_e( 'Performance Intelligence', 'mbr-performance' ); ?></h2>
        <div class="mbrpe-dash-actions">
            <?php $profile = MBRPE_Server::history()[0] ?? null; ?>
            <a class="button" href="?page=mbr-performance&amp;tab=server"><?php echo esc_html( __( 'Server Profiler', 'mbr-performance' ) . ( $profile ? ' · ' . $profile['score'] . '/100' : '' ) ); ?></a>
            <a class="button" href="<?php echo esc_url( MBRPE_Guardian::TAB ); ?>"><?php esc_html_e( 'Performance Guardian', 'mbr-performance' ); ?></a>
            <a class="button button-primary" href="#mbr-impact"><?php esc_html_e( 'Optimisation impact', 'mbr-performance' ); ?></a>
            <a class="button" href="#mbr-timeline"><?php esc_html_e( 'Timeline', 'mbr-performance' ); ?></a>
            <a class="button" href="#mbr-recommendations"><?php esc_html_e( 'Recommendations', 'mbr-performance' ); ?></a>
        </div>
        <?php if ( ! $enabled ) : ?>
            <p><?php esc_html_e( 'Real User Monitoring is off. You can still review recorded changes and cache events.', 'mbr-performance' ); ?>
                <a href="?page=mbr-performance&amp;tab=rum"><?php esc_html_e( 'Open RUM settings', 'mbr-performance' ); ?></a></p>
        <?php endif; ?>
        <h3><?php esc_html_e( 'Performance alerts', 'mbr-performance' ); ?></h3>
        <?php foreach ( $alerts as $alert ) : ?>
            <div class="mbr-pi-alert"><strong><?php echo esc_html( $alert[0] ); ?></strong>
                <p><?php echo esc_html( $alert[1] ); ?></p>
                <a href="<?php echo esc_url( $alert[2] ); ?>"><?php esc_html_e( 'Investigate', 'mbr-performance' ); ?></a>
            </div>
        <?php endforeach; ?>
        <?php foreach ( $pages as $page ) :
            if ( ! $page['new'] ) { continue; }
            ?>
            <p class="mbr-pi-alert">
                <strong><?php echo esc_html( sprintf( __( '%s entered the poor range', 'mbr-performance' ), $page['metric'] ) ); ?></strong>
                <?php echo esc_html( $page['url_path'] ); ?>
                <a href="#mbr-recommendations"><?php esc_html_e( 'Compare recent visits', 'mbr-performance' ); ?></a>
            </p>
        <?php endforeach; ?>
        <?php if ( ! $alerts && ! array_filter( array_column( $pages, 'new' ) ) ) : ?>
            <p><?php esc_html_e( 'No alerts from the available data. Low-traffic pages may still need more samples.', 'mbr-performance' ); ?></p>
        <?php endif; ?>
    </section>

    <section class="mbr-performance-section" id="mbr-impact">
        <h2><?php esc_html_e( 'Optimisation Impact Tracker', 'mbr-performance' ); ?></h2>
        <p><?php esc_html_e( 'Site-wide p75 before and after each save, using up to 24 hours on each side. The next save ends the comparison early. Traffic, page content and other updates can also affect the result.', 'mbr-performance' ); ?></p>
        <details class="mbr-pi-help"><summary><?php esc_html_e( 'How are changes judged?', 'mbr-performance' ); ?></summary>
            <p><?php esc_html_e( 'Each side needs at least 10 samples per metric. A change must reach 10% and at least 100 ms for LCP, 20 ms for INP or 0.02 for CLS. Lower is better. Results can change while the window is open. These rules help screen small fluctuations and do not establish causation.', 'mbr-performance' ); ?></p>
            <p><?php esc_html_e( 'Tracking starts with new administrator saves in 2.7.0. The last 50 saves are shown for up to 90 days. A restore replaces settings across all tabs. Compare the complete snapshot first.', 'mbr-performance' ); ?></p>
        </details>
        <?php if ( ! $tracked ) : ?>
            <p><?php esc_html_e( 'No tracked changes yet. Collect RUM readings before editing a setting to establish a baseline.', 'mbr-performance' ); ?></p>
        <?php endif; ?>
        <?php foreach ( $tracked as $id => $row ) :
            $summary = array();
            if ( false !== $row['before'] ) {
                foreach ( array_keys( $thresholds ) as $vital ) {
                    $state = MBRPE_Impact_Tracker::outcome( $row, $vital );
                    if ( in_array( $state, array( 'improved', 'regressed' ), true ) ) {
                        $summary[ $vital ] = $state;
                    }
                }
            }
            ?>
            <details class="mbr-pi-event" <?php if ( $id === array_key_first( $tracked ) ) { echo 'open'; } ?> id="impact-<?php echo esc_attr( $id ); ?>">
                <summary class="mbr-pi-title">
                    <strong><?php echo esc_html( $sources[ $row['source'] ] ); ?></strong>
                    <span><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $row['time'] ) ); ?></span>
                    <?php foreach ( $summary as $vital => $state ) : ?>
                        <strong class="mbr-pi-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $vital . ' · ' . $labels[ $state ] ); ?></strong>
                    <?php endforeach; ?>
                    <span><?php echo esc_html( $row['fields'][0] ?? '' ); ?><?php if ( $row['count'] > 1 ) { echo ' +' . (int) ( $row['count'] - 1 ); } ?></span>
                </summary>
                <div>
                    <?php if ( isset( $history[ $id ] ) && MBRPE_Settings_History::allowed() && ( ! is_multisite() || ! MBRPE_Multisite::site_uses_network_defaults() ) ) : ?>
                        <a href="?page=mbr-performance&amp;tab=history#mbrpe-history-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Review in History', 'mbr-performance' ); ?></a>
                    <?php endif; ?>
                </div>
                <p><?php echo esc_html( implode( ' · ', $row['fields'] ) ); ?>
                <?php if ( $row['count'] > count( $row['fields'] ) ) { echo esc_html( sprintf( __( 'and %d more', 'mbr-performance' ), $row['count'] - count( $row['fields'] ) ) ); } ?></p>
                <?php if ( false === $row['before'] ) : ?>
                    <p class="description"><?php esc_html_e( 'No comparison. RUM was off or measurement data was unavailable at this save.', 'mbr-performance' ); ?></p>
                <?php else : ?>
                    <?php if ( $row['overlap'] || $row['count'] > 1 || ! empty( $row['interrupted'] ) ) : ?>
                        <p class="mbr-pi-caution"><?php esc_html_e( 'Multiple changes in this window. The effect of one setting cannot be isolated.', 'mbr-performance' ); ?></p>
                    <?php endif; ?>
                    <p class="description"><?php echo esc_html( $row['open'] ? __( 'Collecting visits', 'mbr-performance' ) : ( ! empty( $row['interrupted'] ) ? __( 'Ended at the next save', 'mbr-performance' ) : __( 'Window closed', 'mbr-performance' ) ) ); ?>
                        &middot; <?php echo esc_html( sprintf( __( 'Measured through %s', 'mbr-performance' ), wp_date( 'Y-m-d H:i:s', $row['until'] ) ) ); ?></p>
                    <div class="mbr-pi-scroll" tabindex="0">
                        <table class="widefat striped">
                            <thead><tr>
                            <?php foreach ( array( __( 'Metric', 'mbr-performance' ), __( 'Before', 'mbr-performance' ), __( 'After', 'mbr-performance' ), __( 'Change', 'mbr-performance' ), __( 'Result', 'mbr-performance' ) ) as $heading ) : ?>
                                <th scope="col"><?php echo esc_html( $heading ); ?></th>
                            <?php endforeach; ?>
                            </tr></thead>
                            <tbody>
                            <?php foreach ( array_keys( $thresholds ) as $vital ) :
                                $outcome = MBRPE_Impact_Tracker::outcome( $row, $vital );
                                $delta = '—';
                                if ( isset( $row['before'][ $vital ], $row['after'][ $vital ] ) ) {
                                    $diff = $row['after'][ $vital ]['p75'] - $row['before'][ $vital ]['p75'];
                                    $delta = ( $diff > 0 ? '+' : '' ) . self::format( $vital, $diff );
                                }
                                ?>
                                <tr><th scope="row"><?php echo esc_html( $vital ); ?></th>
                                    <?php foreach ( array( 'before', 'after' ) as $side ) :
                                        $sample = $row[ $side ][ $vital ] ?? null; ?>
                                        <td><?php if ( $sample ) : ?>
                                            <?php echo esc_html( self::format( $vital, $sample['p75'] ) ); ?>
                                            <small><?php echo esc_html( sprintf( _n( '%s sample', '%s samples', $sample['samples'], 'mbr-performance' ), number_format_i18n( $sample['samples'] ) ) ); ?></small>
                                        <?php else : ?>&mdash;<?php endif; ?></td>
                                    <?php endforeach; ?>
                                    <td><?php echo esc_html( $delta ); ?></td>
                                    <td><strong class="mbr-pi-<?php echo esc_attr( $outcome ); ?>"><?php echo esc_html( $labels[ $outcome ] ); ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>

    <?php require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/intelligence-timeline.php'; ?>

    <section class="mbr-performance-section" id="mbr-recommendations">
        <h2><?php esc_html_e( 'Intelligent recommendations', 'mbr-performance' ); ?></h2>
        <p><?php esc_html_e( 'Up to 12 page and metric combinations with at least 10 samples and over 25% poor in the last 24 hours. Timing clues use retained poor samples within 28 days. Cache checks describe the files on this server now.', 'mbr-performance' ); ?></p>
        <?php if ( ! $pages ) : ?>
            <p><?php esc_html_e( 'No page meets these criteria yet. Run a public page scan for immediate guidance.', 'mbr-performance' ); ?> <a href="?page=mbr-performance&amp;tab=doctor"><?php esc_html_e( 'Open Doctor', 'mbr-performance' ); ?></a></p>
        <?php endif; ?>
        <div class="mbr-pi-grid">
            <?php foreach ( $pages as $page ) :
                list( $hint, $inspection, $review ) = self::recommend( $page );
                $previous = $page['total'] - $page['recent'];
                ?>
                <article class="mbr-pi-event">
                    <strong><?php echo esc_html( $page['metric'] . ' · ' . $page['url_path'] ); ?></strong>
                    <p><?php echo esc_html( sprintf( __( '%1$d of %2$d poor in the last 24 hours.', 'mbr-performance' ), $page['bad'], $page['recent'] ) ); ?>
                    <?php if ( $previous >= MBRPE_RUM::MIN_SAMPLES ) { echo esc_html( sprintf( __( '%1$d of %2$d poor in the previous 24 hours.', 'mbr-performance' ), $page['poor'] - $page['bad'], $previous ) ); } ?></p>
                    <p><?php echo esc_html( $hint ); ?></p>
                    <?php if ( $inspection ) : ?><p class="mbr-pi-caution"><?php echo esc_html( $inspection ); ?></p><?php endif; ?>
                    <a class="button" href="<?php echo esc_url( $review ); ?>"><?php esc_html_e( 'Find a fix', 'mbr-performance' ); ?></a>
                    <?php if ( $inspection ) : ?><a class="button" href="?page=mbr-performance&amp;tab=cache"><?php esc_html_e( 'Review cache', 'mbr-performance' ); ?></a><?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
</div>

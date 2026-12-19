<?php
/** Site-local dates are already filled in, including dates without measurements. */
defined( 'ABSPATH' ) || exit;
$limit = $thresholds[ $metric ];
// Keep the chart legible even with a cached copy of the admin stylesheet.
$guides = array(
    'good' => array( '#62e5b0', '5 5', __( 'Good ceiling', 'mbr-performance' ) ),
    'poor' => array( '#ff918d', '12 5', __( 'Poor threshold', 'mbr-performance' ) ),
);
$surface = '#151c27';
$peak = $limit['poor'];
$has_data = false;
foreach ( $series as $day ) {
    if ( isset( $day['scores'][ $metric ] ) ) {
        $has_data = true;
        $peak = max( $peak, $day['scores'][ $metric ]['p75'] );
    }
}
$scale = static function ( $value ) use ( $peak ) {
    return (int) round( 184 - 152 * $value / $peak );
};
?>
<section class="mbr-performance-section" id="mbr-timeline">
    <h2><?php esc_html_e( 'Performance timeline', 'mbr-performance' ); ?></h2>
    <div class="mbr-pi-title">
        <div class="mbrpe-dash-actions">
            <?php foreach ( array( 7, 28, 90 ) as $range ) : ?>
                <a class="button<?php echo $days === $range ? ' button-primary' : ''; ?>" <?php if ( $days === $range ) { echo 'aria-current="true"'; } ?>
                   href="<?php echo esc_url( $base . '&days=' . $range . '&vital=' . $metric . '#mbr-timeline' ); ?>"><?php echo esc_html( sprintf( __( '%d days', 'mbr-performance' ), $range ) ); ?></a>
            <?php endforeach; ?>
        </div>
        <div class="mbrpe-dash-actions">
            <?php foreach ( array_keys( $thresholds ) as $vital ) : ?>
                <a class="button<?php echo $metric === $vital ? ' button-primary' : ''; ?>" <?php if ( $metric === $vital ) { echo 'aria-current="true"'; } ?>
                   href="<?php echo esc_url( $base . '&days=' . $days . '&vital=' . $vital . '#mbr-timeline' ); ?>"><?php echo esc_html( $vital ); ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <p><?php esc_html_e( 'Daily site p75 estimates. Lower is better. Gaps mean no retained readings. Hollow points have fewer than 10 samples. Gold markers show days with events. Select a point or marker for details.', 'mbr-performance' ); ?></p>
    <?php if ( $has_data ) : ?>
        <div class="mbr-pi-scroll" tabindex="0">
            <svg class="mbr-pi-plot" viewBox="0 0 860 240" fill="#e2ebf7" color="#e2ebf7" role="group" aria-label="<?php echo esc_attr( sprintf( __( 'Daily %s timeline', 'mbr-performance' ), $metric ) ); ?>">
                <rect width="860" height="240" fill="<?php echo esc_attr( $surface ); ?>"/>
                <?php foreach ( $guides as $level => $guide ) :
                    $y = $scale( $limit[ $level ] ); ?>
                    <line x1="80" x2="836" y1="<?php echo $y; ?>" y2="<?php echo $y; ?>" stroke="<?php echo esc_attr( $guide[0] ); ?>" stroke-width="1.5" stroke-dasharray="<?php echo esc_attr( $guide[1] ); ?>"/>
                <?php endforeach; ?>
                <text x="70" y="36" text-anchor="end"><?php echo esc_html( self::format( $metric, $peak ) ); ?></text>
                <text x="70" y="188" text-anchor="end">0</text>
                <line x1="80" x2="836" y1="184" y2="184" stroke="#8495ae" stroke-width="1.25"/>
                <?php
                $index = 0;
                $prev = null;
                $points = array();
                foreach ( $series as $date => $day ) :
                    $x = (int) round( 80 + 756 * $index / ( $days - 1 ) );
                    $score = $day['scores'][ $metric ] ?? null;
                    $y = $score ? $scale( $score['p75'] ) : null;
                    if ( null !== $prev && $score ) : ?>
                        <line x1="<?php echo $prev[0]; ?>" y1="<?php echo $prev[1]; ?>" x2="<?php echo $x; ?>" y2="<?php echo $y; ?>" class="mbr-pi-line" stroke="#65caff" stroke-width="2.5"/>
                    <?php endif;
                    $prev = $score ? array( $x, $y ) : null;
                    $points[ $date ] = array( $x, $y );
                    ++$index;
                endforeach;
                // Draw points above all the lines so hollow markers stay hollow.
                $index = 0;
                foreach ( $series as $date => $day ) :
                    list( $x, $y ) = $points[ $date ];
                    $score = $day['scores'][ $metric ] ?? null;
                    if ( $score || $day['events'] ) :
                        $title = $date . ' · ' . ( $score ? self::format( $metric, $score['p75'] ) . ' · ' . sprintf( __( '%d samples', 'mbr-performance' ), $score['samples'] ) : '' );
                        if ( $day['events'] ) { $title .= ' · ' . sprintf( __( '%d events', 'mbr-performance' ), count( $day['events'] ) ); }
                        ?>
                        <a href="#pi-day-<?php echo esc_attr( $date ); ?>" aria-label="<?php echo esc_attr( $title ); ?>">
                            <title><?php echo esc_html( $title ); ?></title>
                            <?php if ( $score ) :
                                $thin = $score['samples'] < MBRPE_RUM::MIN_SAMPLES; ?>
                                <circle cx="<?php echo $x; ?>" cy="<?php echo $y; ?>" r="4" class="<?php echo $thin ? 'mbr-pi-thin' : 'mbr-pi-dot'; ?>"
                                    fill="<?php echo esc_attr( $thin ? $surface : '#ade9ff' ); ?>" stroke="<?php echo esc_attr( $thin ? '#83dfff' : $surface ); ?>" stroke-width="<?php echo $thin ? '2' : '1'; ?>"/>
                            <?php endif; ?>
                            <?php if ( $day['events'] ) : ?>
                                <rect x="<?php echo $x - 3; ?>" y="196" width="6" height="9" rx="2" class="mbr-pi-marker" fill="#ffce56"/>
                            <?php endif; ?>
                        </a>
                    <?php endif;
                    if ( in_array( $index, array( 0, (int) floor( $days / 2 ), $days - 1 ), true ) ) : ?>
                        <text x="<?php echo $x; ?>" y="226" text-anchor="<?php echo 0 === $index ? 'start' : ( $index === $days - 1 ? 'end' : 'middle' ); ?>"><?php echo esc_html( $date ); ?></text>
                    <?php endif;
                    ++$index;
                endforeach; ?>
            </svg>
        </div>
        <p class="mbr-pi-key">
            <?php foreach ( $guides as $level => $guide ) : ?>
                <span>
                    <svg width="34" height="8" aria-hidden="true"><line x2="34" y1="4" y2="4" stroke="<?php echo esc_attr( $guide[0] ); ?>" stroke-width="2" stroke-dasharray="<?php echo esc_attr( $guide[1] ); ?>"/></svg>
                    <?php echo esc_html( $guide[2] . ' ' . self::format( $metric, $limit[ $level ] ) ); ?>
                </span>
            <?php endforeach; ?>
        </p>
    <?php else : ?>
        <p><?php esc_html_e( 'No processed readings for this metric in the selected range.', 'mbr-performance' ); ?></p>
    <?php endif; ?>
    <p class="description"><?php esc_html_e( 'Events include recorded saves, restores, RUM fixes, updates and the latest 50 page cache purges. Times use the site clock. A dagger marks older estimates.', 'mbr-performance' ); ?></p>
    <div class="mbr-pi-scroll mbr-pi-days" tabindex="0">
        <table class="widefat striped">
            <thead><tr>
                <th scope="col"><?php esc_html_e( 'Day', 'mbr-performance' ); ?></th>
                <th scope="col"><?php echo esc_html( $metric ); ?> p75</th>
                <th scope="col"><?php esc_html_e( 'Samples', 'mbr-performance' ); ?></th>
                <th scope="col"><?php esc_html_e( 'Events', 'mbr-performance' ); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ( array_reverse( $series, true ) as $date => $day ) :
                $score = $day['scores'][ $metric ] ?? null;
                if ( ! $score && ! $day['events'] ) { continue; }
                ?>
                <tr id="pi-day-<?php echo esc_attr( $date ); ?>">
                    <th scope="row"><?php echo esc_html( $date ); ?></th>
                    <td><?php echo $score ? esc_html( self::format( $metric, $score['p75'] ) . ( $score['legacy'] ? ' †' : '' ) ) : '&mdash;'; ?></td>
                    <td><?php echo $score ? esc_html( number_format_i18n( $score['samples'] ) ) : '&mdash;'; ?></td>
                    <td>
                        <?php foreach ( $day['events'] as $event ) : ?>
                            <div><?php echo esc_html( wp_date( 'H:i:s', $event[0] ) ); ?>
                            <?php if ( $event[2] ) : ?><a href="<?php echo esc_url( $event[2] ); ?>"><?php echo esc_html( $event[1] ); ?></a>
                            <?php else : echo esc_html( $event[1] ); endif; ?></div>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

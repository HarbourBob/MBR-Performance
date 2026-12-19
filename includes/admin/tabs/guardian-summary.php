<?php
defined( 'ABSPATH' ) || exit;
?>
<section class="mbr-performance-section mbr-guardian">
    <h2><?php esc_html_e( 'Performance Guardian', 'mbr-performance' ); ?></h2>
    <?php if ( ! $data['runs'] ) : ?>
        <p><?php esc_html_e( 'Choose important pages and check them against six performance budgets. Scheduling and email are optional.', 'mbr-performance' ); ?></p>
    <?php else : ?>
        <div class="mbrpe-dash-grid">
            <?php foreach ( array(
                __( 'Budgets passed', 'mbr-performance' ) => $summary['passed'] . ' / 6',
                __( 'Healthy pages', 'mbr-performance' ) => $summary['healthy'] . ' / ' . count( $config['paths'] ),
                __( 'Active regressions', 'mbr-performance' ) => $summary['rises'],
                __( 'Critical alerts', 'mbr-performance' ) => $summary['critical'],
            ) as $label => $value ) : ?>
                <div><strong><?php echo esc_html( $label ); ?></strong><b><?php echo esc_html( $value ); ?></b></div>
            <?php endforeach; ?>
        </div>
        <p><a href="<?php echo esc_url( self::TAB . '#guardian-alerts' ); ?>"><?php echo esc_html( sprintf( __( '%d open alerts', 'mbr-performance' ), $summary['active'] ) ); ?></a> · <?php echo esc_html( sprintf( __( 'Last check %1$s · Last scheduled check %2$s · %3$d budgets awaiting data', 'mbr-performance' ),
            wp_date( 'j M H:i', $data['runs'][0]['time'] ), $data['scheduled'] ? wp_date( 'j M H:i', $data['scheduled'] ) : __( 'None', 'mbr-performance' ), 6 - $summary['failed'] - $summary['passed'] ) ); ?></p>
    <?php endif; ?>
    <a class="button" href="<?php echo esc_url( self::TAB ); ?>"><?php esc_html_e( 'Open Guardian', 'mbr-performance' ); ?></a>
</section>

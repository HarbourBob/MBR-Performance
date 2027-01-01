<?php
defined( 'ABSPATH' ) || exit;
$labels = MBRPE_Admin::get_tab_labels();
?>
<div id="mbr-third" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
    <section class="mbr-performance-section mbr-smart">
        <div class="mbr-smart-head">
            <h2><?php esc_html_e( 'Third-Party Performance Manager', 'mbr-performance' ); ?></h2>
            <a href="?page=mbr-performance&amp;tab=third-monitor"><?php echo esc_html( sprintf( __( '%d alerts', 'mbr-performance' ), count( $config['alerts'] ) ) ); ?></a>
        </div>
        <nav aria-label="<?php esc_attr_e( 'Third-Party Manager', 'mbr-performance' ); ?>">
        <?php foreach ( self::TABS as $slug ) : ?>
            <a href="?page=mbr-performance&amp;tab=<?php echo esc_attr( $slug ); ?>" <?php if ( $slug === $tab ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $labels[ $slug ] ); ?></a>
        <?php endforeach; ?>
        </nav>
        <div id="tp-status" role="status" aria-live="polite"></div>
        <noscript><?php esc_html_e( 'Enable JavaScript to inspect providers and test rules.', 'mbr-performance' ); ?></noscript>
        <div id="tp-main"></div>
    </section>
    <div id="tp-more"></div>
</div>

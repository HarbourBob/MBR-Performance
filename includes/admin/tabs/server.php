<?php
defined( 'ABSPATH' ) || exit;
$labels = MBRPE_Admin::get_tab_labels();
?>
<div id="mbr-server" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
    <section class="mbr-performance-section mbr-smart">
        <div class="mbr-smart-head">
            <h2><?php esc_html_e( 'Server Performance Profiler', 'mbr-performance' ); ?></h2>
            <span class="sp-tag"><?php esc_html_e( 'On demand', 'mbr-performance' ); ?></span>
        </div>
        <nav aria-label="<?php esc_attr_e( 'Server Performance', 'mbr-performance' ); ?>">
        <?php foreach ( MBRPE_Server::TABS as $slug ) : ?>
            <a data-slug="<?php echo esc_attr( $slug ); ?>" href="?page=mbr-performance&amp;tab=<?php echo esc_attr( $slug ); ?>" <?php if ( $tab === $slug ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $labels[ $slug ] ); ?></a>
        <?php endforeach; ?>
        </nav>
        <?php if ( 'server-db' === $tab ) : ?>
            <a href="?page=mbr-performance&amp;tab=db-dashboard">Database Performance Manager →</a>
        <?php endif; ?>
        <noscript><?php esc_html_e( 'Enable JavaScript to run a private server test.', 'mbr-performance' ); ?></noscript>
        <div id="sp-controls"></div>
        <div id="sp-status" role="status" aria-live="polite"></div>
    </section>
    <div id="sp-report"></div>
</div>

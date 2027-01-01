<?php
defined( 'ABSPATH' ) || exit;
$labels = MBRPE_Admin::get_tab_labels();
?>
<div id="mbr-media" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
    <section class="mbr-performance-section mbr-smart">
        <div class="mbr-smart-head">
            <h2><?php esc_html_e( 'Media Intelligence', 'mbr-performance' ); ?></h2>
            <a href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>"><?php esc_html_e( 'Media Library', 'mbr-performance' ); ?> →</a>
        </div>
        <nav aria-label="<?php esc_attr_e( 'Media Intelligence', 'mbr-performance' ); ?>">
            <?php foreach ( MBRPE_Media::TABS as $slug ) : ?>
                <a href="?page=mbr-performance&amp;tab=<?php echo esc_attr( $slug ); ?>" <?php if ( $slug === $tab ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $labels[ $slug ] ); ?></a>
            <?php endforeach; ?>
        </nav>
        <noscript><?php esc_html_e( 'Enable JavaScript to use Media Intelligence.', 'mbr-performance' ); ?></noscript>
        <div role="status" aria-live="polite" id="mi-status"></div>
        <div id="mi-progress"></div>
        <div id="mi-main"></div>
    </section>
    <div id="mi-more"></div>
</div>

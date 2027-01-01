<?php
defined( 'ABSPATH' ) || exit;
$record = json_decode( $detail['detail'], true );
?>
<section class="mbr-performance-section mbr-smart" id="audit-inspect">
    <div class="mbr-smart-head"><h2><?php echo esc_html( $detail['title'] ); ?></h2>
        <a href="<?php echo esc_url( self::TAB . '#audit-pages' ); ?>"><?php esc_html_e( 'Close inspection', 'mbr-performance' ); ?></a>
    </div>
    <div class="mbr-smart-row">
        <a target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( MBRPE_RUM_Fixes::page_url( $detail['path'] ) ); ?>"><?php echo esc_html( $detail['path'] ); ?> ↗</a>
        <a href="<?php echo esc_url( MBRPE_Lab::url( $detail['path'] ) ); ?>"><?php esc_html_e( 'Run browser test', 'mbr-performance' ); ?></a>
        <a href="<?php echo esc_url( $assets( $detail['path'] ) ); ?>"><?php esc_html_e( 'Asset Manager', 'mbr-performance' ); ?></a>
        <a href="<?php echo esc_url( '?page=mbr-performance&tab=third-scan&path=' . rawurlencode( $detail['path'] ) ); ?>"><?php esc_html_e( 'External providers', 'mbr-performance' ); ?></a>
        <a href="<?php echo esc_url( '?page=mbr-performance&tab=media-scan&path=' . rawurlencode( $detail['path'] ) ); ?>"><?php esc_html_e( 'Review images', 'mbr-performance' ); ?></a>
        <?php if ( empty( $record['error'] ) ) { $fix( $detail['id'] ); } ?>
    </div>
    <?php if ( ! empty( $record['error'] ) ) : ?>
        <p class="mbr-caution"><?php echo esc_html( $record['error'] ); ?></p>
    <?php else :
        $score = MBRPE_Smart_Analysis::score( array( $detail['path'] => $record ), array() ); ?>
        <p class="mbr-callout"><?php echo esc_html( $record['score'] . '/100 · ' . $record['doctor']['verdict'] ); ?></p>
        <?php foreach ( $score['rows'] as $category ) :
            if ( null === $category['value'] ) { continue; } ?>
            <p><strong><?php echo esc_html( $category['name'] . ' ' . $category['value'] . '/100' ); ?></strong> · <?php echo esc_html( $category['reason'] ); ?></p>
        <?php endforeach; ?>
        <?php if ( $record['audit']['images'] ) : ?>
            <h3><?php esc_html_e( 'Images to review', 'mbr-performance' ); ?></h3>
            <p><?php esc_html_e( 'Showing up to 50 examples. Large images exceed 300 KiB or twice the declared width. The first substantial or high-priority image is only a possible LCP candidate. Confirm in RUM before changing lazy loading.', 'mbr-performance' ); ?></p>
            <?php foreach ( $record['audit']['images'] as $img ) : ?>
            <div class="mbr-smart-item">
                <strong><?php echo esc_html( $img['name'] ); ?></strong>
                <p><?php echo esc_html( implode( ' · ', array_intersect_key( $labels, array_flip( $img['issues'] ) ) ) ); ?></p>
                <small><?php
                    if ( false !== $img['size'] ) { echo esc_html( $size( $img['size'] ) . ' ' ); }
                    if ( $img['pixels'] ) { echo esc_html( sprintf( __( 'Source %1$d px · Declared %2$s', 'mbr-performance' ), $img['pixels'], $img['width'] ? $img['width'] . ' px' : '—' ) ); }
                    if ( $img['saving'] ) { echo esc_html( ' · ' . sprintf( __( 'Potential saving %s', 'mbr-performance' ), $size( $img['saving'] ) ) ); }
                ?></small>
            </div>
            <?php endforeach; ?>
            <div class="mbr-smart-row">
                <a href="?page=mbr-performance&amp;tab=webp"><?php esc_html_e( 'Review image optimisation', 'mbr-performance' ); ?></a>
                <a href="?page=mbr-performance&amp;tab=lazy-loading"><?php esc_html_e( 'Lazy loading', 'mbr-performance' ); ?></a>
                <a href="?page=mbr-performance&amp;tab=rum#mbrpe-worst"><?php esc_html_e( 'Review visitor data', 'mbr-performance' ); ?></a>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php
if ( empty( $record['error'] ) ) {
    $aggregate = false;
    $owners = $record['audit']['owners'];
    $title = __( 'Sources on this page', 'mbr-performance' );
    require __DIR__ . '/audit-owners.php';
}

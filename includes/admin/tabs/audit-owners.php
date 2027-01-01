<?php
defined( 'ABSPATH' ) || exit;
uasort( $owners, static function ( $a, $b ) {
    return ( $b['js'] + $b['css'] ) <=> ( $a['js'] + $a['css'] );
} );
?>
<section class="mbr-performance-section mbr-smart" <?php if ( $aggregate ) { echo 'id="audit-sources"'; } ?>>
    <h2><?php echo esc_html( $title ); ?></h2>
    <p><?php esc_html_e( 'Source names come from file paths. Bundled or rewritten files can obscure ownership. Totals count known bytes per page load, including shared files on each page. Unknown sizes are excluded.', 'mbr-performance' ); ?></p>
    <?php if ( ! $owners ) : ?><p><?php esc_html_e( 'No script or stylesheet evidence recorded.', 'mbr-performance' ); ?></p><?php else : ?>
    <div class="mbr-smart-table"><table>
        <thead><tr><th><?php esc_html_e( 'Source', 'mbr-performance' ); ?></th>
        <?php if ( $aggregate ) : ?><th><?php esc_html_e( 'Pages', 'mbr-performance' ); ?></th><?php endif; ?>
        <th>JS</th><th>CSS</th><th><?php esc_html_e( 'Total', 'mbr-performance' ); ?></th><th><?php esc_html_e( 'Unknown sizes', 'mbr-performance' ); ?></th></tr></thead>
        <tbody><?php foreach ( $owners as $name => $item ) : ?>
            <tr><th scope="row"><?php if ( $aggregate ) : ?>
                <a href="<?php echo esc_url( self::TAB . '&source=' . rawurlencode( $name ) . '#audit-pages' ); ?>"><?php echo esc_html( $name ); ?></a>
                <?php if ( $item['plain'] && preg_match( '/contact-form|wpforms|gravityforms|ninja-forms|formidable|fluentform/i', $name ) ) : ?>
                    <small><?php echo esc_html( sprintf( __( 'Forms detected on %1$d of %2$d pages. Check for dynamic forms before unloading.', 'mbr-performance' ), $item['forms'], $item['pages'] ) ); ?>
                    <a href="<?php echo esc_url( $inspect( $item['plain'] ) ); ?>"><?php esc_html_e( 'Inspect an example', 'mbr-performance' ); ?></a></small>
                <?php endif; else : echo esc_html( $name ); endif; ?></th>
                <?php if ( $aggregate ) : ?><td><?php echo (int) $item['pages']; ?></td><?php endif; ?>
                <?php foreach ( array( $item['js'], $item['css'], $item['js'] + $item['css'] ) as $bytes ) : ?>
                <td><?php echo $item['unknown'] && ! $bytes ? '—' : esc_html( $size( $bytes ) ); ?></td>
                <?php endforeach; ?><td><?php echo (int) $item['unknown']; ?></td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>

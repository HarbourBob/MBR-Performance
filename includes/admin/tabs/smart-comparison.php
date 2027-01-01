<?php
defined( 'ABSPATH' ) || exit;
$live = 'compare' === $step && self::live( $state );
$measures = array(
    'bytes' => __( 'Known page size', 'mbr-performance' ),
    'requests' => __( 'Estimated requests', 'mbr-performance' ),
    'js' => 'JavaScript', 'css' => 'CSS',
    'response' => __( 'HTML response', 'mbr-performance' ),
);
$display = static function ( $key, $number ) {
    if ( 'requests' === $key ) { return (string) $number; }
    if ( 'response' === $key ) { return $number . ' ms'; }
    return abs( $number ) < 1024 ? $number . ' B' : number_format( $number / 1024, 2 ) . ' KiB';
};
?>
<h3><?php esc_html_e( 'Before and after · private test', 'mbr-performance' ); ?></h3>
<p><?php echo esc_html( implode( ' · ', array_map( static function ( $key ) use ( $catalog ) { return $catalog[ $key ][0]; }, $state['keys'] ) ) ); ?></p>
<p><?php esc_html_e( 'Two uncached anonymous page checks. Sizes include HTML and readable local files. Script and style totals include inline code. Timing varies and scripts are not executed. Negative changes mean less work or time.', 'mbr-performance' ); ?></p>
<?php if ( $live ) : ?>
    <p class="mbr-callout"><?php echo esc_html( sprintf( __( 'Private preview until %s, for this administrator only. Check each page for the preview banner, layout, forms and menus. Following another link leaves the preview.', 'mbr-performance' ), wp_date( 'H:i:s', $state['expires'] ) ) ); ?></p>
<?php elseif ( 'compare' === $step ) : ?>
    <p class="mbr-caution"><?php esc_html_e( 'Preview expired or settings changed. Test again before applying.', 'mbr-performance' ); ?></p>
<?php endif; ?>
<?php foreach ( $state['before'] as $path => $before ) :
    $after = $state['after'][ $path ]; ?>
    <div class="mbr-smart-head">
        <strong><?php echo esc_html( $path ); ?></strong>
        <?php if ( $live ) : ?>
        <a href="<?php echo esc_url( MBRPE_Lab::url( $path, true ) ); ?>"><?php esc_html_e( 'Compare in Performance Lab', 'mbr-performance' ); ?> →</a>
        <a href="<?php echo esc_url( add_query_arg( 'mbrpe_smart', $state['token'], MBRPE_RUM_Fixes::page_url( $path ) ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open private preview', 'mbr-performance' ); ?> ↗</a>
        <?php endif; ?>
    </div>
    <div class="mbr-smart-table"><table>
        <thead><tr><th><?php esc_html_e( 'Measurement', 'mbr-performance' ); ?></th><th><?php esc_html_e( 'Before', 'mbr-performance' ); ?></th><th><?php esc_html_e( 'After', 'mbr-performance' ); ?></th><th><?php esc_html_e( 'Change', 'mbr-performance' ); ?></th></tr></thead>
        <tbody><?php foreach ( $measures as $key => $label ) :
            $a = $before['metrics'][ $key ];
            $b = $after['metrics'][ $key ];
            $delta = $b - $a; ?>
            <tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( $display( $key, $a ) ); ?></td><td><?php echo esc_html( $display( $key, $b ) ); ?></td>
            <td class="<?php echo $delta > 0 ? 'mbr-caution' : ( $delta < 0 ? 'mbr-gain' : '' ); ?>"><?php echo esc_html( ( $delta > 0 ? '+' : '' ) . $display( $key, $delta ) ); ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php if ( $before['missing'] || $after['missing'] ) : ?>
        <p class="mbr-caution"><?php echo esc_html( sprintf( __( 'Partial sizes. Unmeasured assets before %1$d, after %2$d. A smaller total may reflect missing files.', 'mbr-performance' ), $before['missing'], $after['missing'] ) ); ?></p>
    <?php endif; ?>
<?php endforeach; ?>
<p><?php esc_html_e( 'For real visitor results, compare fresh Core Web Vitals in Intelligence after applying changes and collecting enough visits.', 'mbr-performance' ); ?></p>
<?php if ( 'done' === $step ) : ?>
    <p><?php esc_html_e( 'Purge any cached copies before checking the live site.', 'mbr-performance' ); ?></p>
    <div class="mbr-smart-row">
        <a class="button" href="<?php echo esc_url( $base . 'intelligence#impact-' . $state['history'] ); ?>"><?php esc_html_e( 'Track visitor impact', 'mbr-performance' ); ?></a>
        <a class="button" href="<?php echo esc_url( $base . 'history#mbrpe-history-' . $state['history'] ); ?>"><?php esc_html_e( 'Review restore point', 'mbr-performance' ); ?></a>
    </div>
<?php else : ?>
    <?php if ( $live ) : $start(); ?>
        <p><label><input name="confirm" value="1" type="checkbox" required> <?php esc_html_e( 'I have reviewed the preview and want to enable these settings site-wide. Per-page rules still take priority.', 'mbr-performance' ); ?></label></p>
        <button name="operation" value="apply" class="button button-primary"><?php esc_html_e( 'Save restore point and apply', 'mbr-performance' ); ?></button>
        </form>
    <?php endif; ?>
    <?php $start(); ?>
    <input type="hidden" name="profile" value="<?php echo esc_attr( $state['profile'] ); ?>">
    <button class="button" name="operation" value="profile"><?php esc_html_e( 'Return to recommendations', 'mbr-performance' ); ?></button></form>
<?php endif; ?>

<?php
/** The previous report stays available throughout the next scan. */
defined( 'ABSPATH' ) || exit;
$nonce = wp_create_nonce( 'mbrpe_audit_' . get_current_blog_id() );
$form = static function ( $id = '' ) use ( $nonce ) {
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    echo '<input type="hidden" name="action" value="mbrpe_audit"><input type="hidden" name="audit_nonce" value="' . esc_attr( $nonce ) . '">';
    echo '<input type="hidden" name="run" value="' . esc_attr( $id ) . '">';
};
$button = static function ( $op, $title, $primary = false ) {
    echo '<button type="submit" class="button' . ( $primary ? ' button-primary' : '' ) . '" name="op" value="' . esc_attr( $op ) . '">' . esc_html( $title ) . '</button>';
};
$messages = array(
    'setup' => __( 'Check PHP DOM and permission to create the audit table.', 'mbr-performance' ),
    'busy' => __( 'A scan is already running. Refresh for progress.', 'mbr-performance' ),
    'configured' => __( 'Schedule and email preferences saved.', 'mbr-performance' ),
    'stale' => __( 'The report or private session changed. Refresh and try again.', 'mbr-performance' ),
    'select' => __( 'Select available recommendations to review.', 'mbr-performance' ),
    'split' => __( 'These fixes need more than three different sample pages. Review them in smaller groups.', 'mbr-performance' ),
    'cancel' => __( 'Cancellation requested. Completed reports are kept.', 'mbr-performance' ),
);
$size = array( 'MBRPE_Audit_Report', 'size' );
$labels = MBRPE_Audit_Evidence::labels();
$assets = static function ( $path ) { return '?page=mbr-performance&tab=assets&asset_page=' . rawurlencode( $path ); };
$inspect = static function ( $id ) { return self::TAB . '&inspect=' . (int) $id . '#audit-inspect'; };
$fix = static function ( $id ) use ( $run, $form, $session, $button ) {
    $form( $run['id'] );
    echo '<input type="hidden" name="session" value="' . esc_attr( $session['id'] ?? '' ) . '">';
    echo '<input type="hidden" name="page_id" value="' . (int) $id . '">';
    $button( 'fix', __( 'Find a Fix', 'mbr-performance' ) );
    echo '</form>';
};
?>
<div class="mbr-audit">
<section class="mbr-performance-section mbr-smart">
    <div class="mbr-smart-head">
        <h2><?php esc_html_e( 'Site-wide Performance Audit', 'mbr-performance' ); ?></h2>
        <?php if ( ! $job ) : $form(); $button( 'start', __( 'Scan entire website', 'mbr-performance' ), true ); ?></form><?php endif; ?>
    </div>
    <?php if ( isset( $messages[ $args['audit_status'] ?? '' ] ) ) : ?>
        <p class="mbr-callout" role="status"><?php echo esc_html( $messages[ $args['audit_status'] ] ); ?></p>
    <?php endif; ?>
    <p><?php esc_html_e( 'Check the homepage, published pages, posts, products, other public content and archive URLs. Scans read public HTML in small batches without changing settings.', 'mbr-performance' ); ?></p>
    <?php if ( $job ) : ?>
    <div class="mbr-audit-job" data-run="<?php echo esc_attr( $job['id'] ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-active="<?php echo 'running' === $control ? '1' : '0'; ?>" data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
        <strong role="status"><?php echo esc_html( 'paused' === $control ? __( 'Paused', 'mbr-performance' ) : ( 'cancel' === $control ? __( 'Cancelling', 'mbr-performance' ) : __( 'Scanning', 'mbr-performance' ) ) ); ?>
        · <span data-count><?php echo $job['total'] ? (int) $job['processed'] . ' / ' . (int) $job['total'] : esc_html__( 'Discovering public URLs…', 'mbr-performance' ); ?></span></strong>
        <progress aria-label="<?php esc_attr_e( 'Page scan progress', 'mbr-performance' ); ?>" <?php if ( $job['total'] ) { echo 'max="' . (int) $job['total'] . '" value="' . (int) $job['processed'] . '"'; } ?>></progress>
        <p><?php esc_html_e( 'You can leave this screen. WP-Cron continues as site traffic permits. Pause and cancel take effect after the current request.', 'mbr-performance' ); ?></p>
        <p hidden data-retry class="mbr-caution"><?php esc_html_e( 'Live progress is unavailable. Refresh or run the next batch manually.', 'mbr-performance' ); ?></p>
        <?php if ( ! empty( $job['error'] ) && 'paused' === $control ) : ?><p class="mbr-caution"><?php esc_html_e( 'A batch could not be saved. Check database access and resume to retry.', 'mbr-performance' ); ?></p><?php endif; ?>
        <?php $form( $job['id'] );
        if ( 'paused' === $control ) { $button( 'resume', __( 'Resume', 'mbr-performance' ), true ); }
        elseif ( 'running' === $control ) {
            $button( 'pause', __( 'Pause', 'mbr-performance' ) );
            $button( 'step', __( 'Run next batch', 'mbr-performance' ) );
        }
        $button( 'cancel', __( 'Cancel scan', 'mbr-performance' ) ); ?></form>
    </div>
    <?php endif; ?>
    <details class="mbr-environment" id="audit-schedule">
        <summary><?php esc_html_e( 'Schedule and email reports', 'mbr-performance' ); ?> · <?php echo esc_html( ucfirst( $config['frequency'] ) ); ?></summary>
        <?php $form(); ?>
        <label for="audit-frequency"><?php esc_html_e( 'Automatic audit', 'mbr-performance' ); ?></label>
        <select name="frequency" id="audit-frequency">
        <?php foreach ( array( 'off' => __( 'Off', 'mbr-performance' ), 'daily' => __( 'Daily', 'mbr-performance' ), 'weekly' => __( 'Weekly', 'mbr-performance' ), 'monthly' => __( 'Monthly', 'mbr-performance' ) ) as $key => $label ) : ?>
            <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $config['frequency'], $key ); ?>><?php echo esc_html( $label ); ?></option>
        <?php endforeach; ?>
        </select>
        <?php if ( wp_next_scheduled( self::SCHEDULED ) ) { echo esc_html( ' · ' . __( 'Next run ', 'mbr-performance' ) . wp_date( 'j M Y, H:i', wp_next_scheduled( self::SCHEDULED ) ) ); } ?>
        <p><label><input type="checkbox" name="summary" value="1" <?php checked( $config['summary'] ); ?>> <?php esc_html_e( 'Email a summary after each completed scan', 'mbr-performance' ); ?></label></p>
        <p><label><input type="checkbox" name="alerts" value="1" <?php checked( $config['alerts'] ); ?>> <?php esc_html_e( 'Alert me when a matched page drops at least five points or becomes unreadable', 'mbr-performance' ); ?></label></p>
        <p><?php esc_html_e( 'One message per qualifying scan goes to the site administrator. Automatic scans skip a run if another is active or paused.', 'mbr-performance' ); ?></p>
        <?php $button( 'configure', __( 'Save schedule', 'mbr-performance' ) ); ?></form>
    </details>
    <?php if ( ! $run ) : ?>
        <p class="mbr-callout"><?php esc_html_e( 'The first completed scan sets your baseline. The next scan compares scores for the same paths. The two latest completed reports are kept on this site.', 'mbr-performance' ); ?></p>
    <?php endif; ?>
</section>
<?php if ( ! $run ) { echo '</div>'; return; } ?>
<section class="mbr-performance-section mbr-smart">
    <div class="mbr-smart-head">
        <h2><?php echo esc_html( wp_date( 'j M Y, H:i', $run['finished'] ) ); ?></h2>
        <?php $form( $run['id'] ); $button( 'csv', __( 'Download CSV', 'mbr-performance' ) ); $button( 'pdf', __( 'Download PDF', 'mbr-performance' ) ); ?></form>
    </div>
    <div class="mbr-audit-stats">
        <?php foreach ( array(
            __( 'Pages checked', 'mbr-performance' ) => $run['processed'],
            __( 'Average score', 'mbr-performance' ) => null === $run['average'] ? '—' : $run['average'] . '/100',
            __( 'Failed checks', 'mbr-performance' ) => $run['failed'],
            __( 'Down 5+ points', 'mbr-performance' ) => $run['declines'],
        ) as $label => $value ) : ?>
        <div><small><?php echo esc_html( $label ); ?></small><strong><?php echo esc_html( $value ); ?></strong></div>
        <?php endforeach; ?>
    </div>
    <?php if ( $state['previous'] ) : ?>
        <p><?php echo esc_html( sprintf( __( 'Since %1$s · %2$d matched pages · average change %3$s · %4$d newly unreadable', 'mbr-performance' ), wp_date( 'j M Y, H:i', $state['previous']['finished'] ), $run['matched'], $run['matched'] ? MBRPE_Audit_Report::delta( round( $run['change'] / $run['matched'], 1 ) ) : '—', $run['new_errors'] ) ); ?></p>
    <?php else : ?><p><?php esc_html_e( 'First baseline saved. Changes appear after the next scan.', 'mbr-performance' ); ?></p><?php endif; ?>
    <?php if ( $run['skipped'] ) { echo '<p>' . esc_html( sprintf( __( 'Skipped addresses · %d. Only public paths without query strings are supported.', 'mbr-performance' ), $run['skipped'] ) ) . '</p>'; } ?>
    <?php if ( isset( $run['mail'] ) && ! $run['mail'] ) : ?><p class="mbr-caution"><?php esc_html_e( 'WordPress could not send the last audit email.', 'mbr-performance' ); ?></p><?php endif; ?>
    <?php if ( $run['revision'] !== MBRPE_Smart::revision() ) : ?><p class="mbr-caution"><?php esc_html_e( 'Configuration has changed since this scan began. Scan again for current results.', 'mbr-performance' ); ?></p><?php endif; ?>
    <?php if ( in_array( $session['step'] ?? '', array( 'review', 'compare' ), true ) ) : ?>
        <p class="mbr-caution"><?php esc_html_e( 'Starting a fix review replaces your current Smart Optimisation session and closes its private preview.', 'mbr-performance' ); ?></p>
    <?php endif; ?>
    <div class="mbr-smart-row">
        <a href="#audit-pages"><?php esc_html_e( 'Pages', 'mbr-performance' ); ?></a>
        <a href="#audit-sources"><?php esc_html_e( 'Plugins and themes', 'mbr-performance' ); ?></a>
        <a href="#audit-images"><?php esc_html_e( 'Images', 'mbr-performance' ); ?></a>
        <a href="#audit-fixes"><?php esc_html_e( 'Bulk fixes', 'mbr-performance' ); ?></a>
    </div>
</section>
<?php
$detail = ! empty( $args['inspect'] ) ? MBRPE_Audit_Store::find( $run['id'], absint( $args['inspect'] ) ) : array();
if ( $detail ) { require __DIR__ . '/audit-inspect.php'; }
$list = MBRPE_Audit_Store::listing( $run['id'], $args );
$link = static function ( $changes ) use ( $args ) {
    $keep = array_intersect_key( $args, array_flip( array( 'sort', 'order', 'filter', 'q', 'source' ) ) );
    return self::TAB . '&' . http_build_query( $changes + $keep ) . '#audit-pages';
};
?>
<section class="mbr-performance-section mbr-smart" id="audit-pages">
    <h2><?php esc_html_e( 'Page performance league table', 'mbr-performance' ); ?></h2>
    <form class="mbr-smart-row" method="get" action="#audit-pages">
        <input type="hidden" name="page" value="mbr-performance"><input type="hidden" name="tab" value="audit">
        <?php if ( ! empty( $args['source'] ) ) : ?>
            <input type="hidden" name="source" value="<?php echo esc_attr( $args['source'] ); ?>">
            <strong><?php echo esc_html( $args['source'] ); ?></strong>
        <?php endif; ?>
        <input type="search" aria-label="<?php esc_attr_e( 'Page search', 'mbr-performance' ); ?>" placeholder="<?php esc_attr_e( 'Title, path or type', 'mbr-performance' ); ?>" name="q" value="<?php echo esc_attr( $list['search'] ); ?>">
        <select name="filter" aria-label="<?php esc_attr_e( 'Filter pages', 'mbr-performance' ); ?>">
        <?php foreach ( array( '' => __( 'All pages', 'mbr-performance' ), 'worse' => __( 'Lower score', 'mbr-performance' ), 'images' => __( 'Image findings', 'mbr-performance' ), 'failed' => __( 'Failed checks', 'mbr-performance' ) ) as $key => $text ) : ?>
            <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $args['filter'] ?? '', $key ); ?>><?php echo esc_html( $text ); ?></option>
        <?php endforeach; ?></select>
        <button class="button"><?php esc_html_e( 'Search', 'mbr-performance' ); ?></button>
        <a href="<?php echo esc_url( self::TAB . '#audit-pages' ); ?>"><?php esc_html_e( 'Clear', 'mbr-performance' ); ?></a>
    </form>
    <p><?php esc_html_e( 'Scores use MBR page checks without site-wide visitor data. Failed checks are excluded. Requests and file sizes are estimates. * Some files could not be measured.', 'mbr-performance' ); ?></p>
    <div class="mbr-smart-table"><table>
        <thead><tr>
        <?php foreach ( array( 'title' => __( 'Page', 'mbr-performance' ), 'score' => __( 'Score', 'mbr-performance' ), 'delta' => __( 'Change', 'mbr-performance' ), 'bytes' => __( 'Size', 'mbr-performance' ), 'requests' => __( 'Requests', 'mbr-performance' ), 'response' => 'ms', 'issues' => __( 'Issues', 'mbr-performance' ) ) as $key => $text ) :
            $active = $key === $list['sort'];
            $desc = 'DESC' === $list['order']; ?>
            <th scope="col"><a href="<?php echo esc_url( $link( array( 'sort' => $key, 'order' => $active && ! $desc ? 'desc' : 'asc' ) ) ); ?>"><?php echo esc_html( $text . ( $active ? ( $desc ? ' ↓' : ' ↑' ) : '' ) ); ?></a></th>
        <?php endforeach; ?>
        <th><?php esc_html_e( 'Actions', 'mbr-performance' ); ?></th></tr></thead>
        <tbody>
        <?php foreach ( $list['rows'] as $page ) :
            $row = json_decode( $page['detail'], true );
            $valid = null !== $page['score']; ?>
            <tr>
                <th scope="row"><a href="<?php echo esc_url( $inspect( $page['id'] ) ); ?>"><?php echo esc_html( $page['title'] ); ?></a>
                    <small><?php echo esc_html( $page['path'] ); ?></small></th>
                <?php if ( $valid ) : ?>
                <td><strong class="<?php echo $page['score'] >= 85 ? 'mbr-gain' : ( $page['score'] >= 60 ? 'mbr-caution' : 'mbr-audit-low' ); ?>"><?php echo (int) $page['score']; ?></strong></td>
                <td><?php echo esc_html( MBRPE_Audit_Report::delta( $page['delta'] ) ); ?></td>
                <td><?php echo esc_html( $size( $page['bytes'] ) . ( $row['missing'] ? '*' : '' ) ); ?></td>
                <td><?php echo (int) $page['requests']; ?></td><td><?php echo (int) $page['response']; ?></td><td><?php echo (int) $page['issues']; ?></td>
                <?php else : ?><td colspan="6" class="mbr-caution"><?php echo esc_html( $row['error'] ); ?></td><?php endif; ?>
                <td><a href="<?php echo esc_url( $inspect( $page['id'] ) ); ?>"><?php esc_html_e( 'Inspect', 'mbr-performance' ); ?></a>
                    <?php if ( $valid ) { $fix( $page['id'] ); } ?>
                    <a href="<?php echo esc_url( $assets( $page['path'] ) ); ?>"><?php esc_html_e( 'Asset Manager', 'mbr-performance' ); ?></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="mbr-smart-row">
        <?php if ( $list['page'] > 1 ) : ?><a href="<?php echo esc_url( $link( array( 'ap' => $list['page'] - 1 ) ) ); ?>">← <?php esc_html_e( 'Previous', 'mbr-performance' ); ?></a><?php endif; ?>
        <span><?php echo esc_html( sprintf( __( '%1$d results · Page %2$d of %3$d', 'mbr-performance' ), $list['total'], $list['page'], $list['pages'] ) ); ?></span>
        <?php if ( $list['page'] < $list['pages'] ) : ?><a href="<?php echo esc_url( $link( array( 'ap' => $list['page'] + 1 ) ) ); ?>"><?php esc_html_e( 'Next', 'mbr-performance' ); ?> →</a><?php endif; ?>
    </div>
</section>
<?php
$aggregate = true;
$owners = $run['owners'];
$title = __( 'Plugin and theme analysis', 'mbr-performance' );
require __DIR__ . '/audit-owners.php';
?>
<section class="mbr-performance-section mbr-smart" id="audit-images">
    <h2><?php esc_html_e( 'Image performance', 'mbr-performance' ); ?></h2>
    <p><?php esc_html_e( 'Counts refer to image references across the scan. One image can have several findings. Repeated URLs may be cached. Different query strings can trigger extra downloads.', 'mbr-performance' ); ?></p>
    <div class="mbr-audit-stats">
        <?php foreach ( $labels as $key => $label ) : ?><div><small><?php echo esc_html( $label ); ?></small><strong><?php echo (int) ( $run['images'][ $key ] ?? 0 ); ?></strong></div><?php endforeach; ?>
    </div>
    <p><?php echo esc_html( $run['saving'] ? sprintf( __( 'Potential saving across page loads %s. Based on smaller, same-dimension local alternatives. Check which format the browser already receives.', 'mbr-performance' ), $size( $run['saving'] ) ) : __( 'No measurable saving from matching local WebP or AVIF files yet.', 'mbr-performance' ) ); ?></p>
    <div class="mbr-smart-row">
        <a href="<?php echo esc_url( self::TAB . '&filter=images&sort=images&order=desc#audit-pages' ); ?>"><?php esc_html_e( 'See affected pages', 'mbr-performance' ); ?></a>
        <a href="?page=mbr-performance&amp;tab=webp"><?php esc_html_e( 'WebP / AVIF and dimensions', 'mbr-performance' ); ?></a>
        <a href="?page=mbr-performance&amp;tab=lazy-loading"><?php esc_html_e( 'Lazy loading', 'mbr-performance' ); ?></a>
        <a href="?page=mbr-performance&amp;tab=preloading"><?php esc_html_e( 'Image priority', 'mbr-performance' ); ?></a>
    </div>
</section>
<section class="mbr-performance-section mbr-smart" id="audit-fixes">
    <h2><?php esc_html_e( 'Smart bulk fixes', 'mbr-performance' ); ?></h2>
    <p><?php esc_html_e( 'These settings apply site-wide. Counts show where the audit found evidence. Choose changes to recheck on up to three sample pages, then preview and confirm in Smart Optimisation. Applying requires a History restore point.', 'mbr-performance' ); ?></p>
    <?php if ( ! $run['fixes'] ) : ?><p><?php esc_html_e( 'No additional eligible settings found. Review image and asset findings separately.', 'mbr-performance' ); ?></p>
    <?php elseif ( ! MBRPE_Smart::allowed() ) : ?><p><?php esc_html_e( 'Settings are managed by your network.', 'mbr-performance' ); ?></p>
    <?php else :
        $form( $run['id'] );
        $catalog = MBRPE_Smart_Analysis::catalog();
        $risks = array( 1 => __( 'Lower risk', 'mbr-performance' ), 2 => __( 'Moderate risk', 'mbr-performance' ), 3 => __( 'Higher risk', 'mbr-performance' ) ); ?>
        <input type="hidden" name="session" value="<?php echo esc_attr( $session['id'] ?? '' ); ?>">
        <?php foreach ( $run['fixes'] as $key => $item ) :
            if ( ! isset( $catalog[ $key ] ) ) { continue; }
            list( $name, $benefit, $risk, $tier ) = $catalog[ $key ]; ?>
            <div class="mbr-smart-item">
                <label><input type="checkbox" name="keys[]" value="<?php echo esc_attr( $key ); ?>"> <strong><?php echo esc_html( $name ); ?></strong>
                · <?php echo esc_html( sprintf( __( 'Pages affected %d', 'mbr-performance' ), $item['count'] ) . ' · ' . $risks[ $tier ] ); ?></label>
                <p><?php echo esc_html( $benefit . ' ' . $risk ); ?></p>
                <small><?php echo esc_html( implode( ' · ', $item['samples'] ) ); ?></small>
            </div>
        <?php endforeach; ?>
        <?php $button( 'bulk', __( 'Review selected fixes', 'mbr-performance' ), true ); ?></form>
    <?php endif; ?>
</section>
</div>

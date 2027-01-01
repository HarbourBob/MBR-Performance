<?php
/** Read-only reports and a separate, explicit POST for each wizard step. */
defined( 'ABSPATH' ) || exit;
$base = '?page=mbr-performance&tab=';
if ( 'summary' === $tab || 'score' === $tab ) :
    $report = get_option( self::REPORT, array() );
    $score = MBRPE_Smart_Analysis::score( $report['pages'] ?? array(), $report ? $vitals : array() );
    $value = $score['value'];
    ?>
    <section class="mbr-performance-section mbr-smart">
        <div class="mbr-smart-row">
            <div class="mbr-dial" style="--score:<?php echo (int) $value; ?>%"><strong><?php echo null === $value ? '—' : (int) $value; ?><small>/100</small></strong></div>
            <div>
                <h2><?php esc_html_e( 'MBR Performance Score', 'mbr-performance' ); ?></h2>
                <?php if ( $report ) : ?>
                <p><?php echo esc_html( wp_date( 'j M Y, H:i', $report['time'] ) . ' · ' . sprintf( __( '%d of 7 categories measured', 'mbr-performance' ), $score['count'] ) ); ?></p>
                <?php if ( $report['revision'] !== self::revision() ) : ?><p class="mbr-caution"><?php esc_html_e( 'Configuration changed since the scan. Analyse again to refresh.', 'mbr-performance' ); ?></p><?php endif; ?>
                <?php else : ?><p><?php esc_html_e( 'Run a Smart Optimisation scan to see your score.', 'mbr-performance' ); ?></p><?php endif; ?>
                <a href="?page=mbr-performance&amp;tab=smart"><?php esc_html_e( 'Smart Optimisation', 'mbr-performance' ); ?> →</a>
                <?php if ( 'summary' === $tab && $report ) : ?> · <a href="?page=mbr-performance&amp;tab=score"><?php esc_html_e( 'See breakdown', 'mbr-performance' ); ?></a><?php endif; ?>
            </div>
        </div>
        <?php if ( 'score' === $tab ) : ?>
        <p><?php esc_html_e( 'This local diagnostic uses the latest complete scan and current 28-day visitor data. Each measured category counts equally. We take its lowest result across the pages, with a floor of zero. Missing data is excluded. This is independent of Google PageSpeed.', 'mbr-performance' ); ?></p>
        <?php foreach ( $score['rows'] as $row ) : ?>
        <div class="mbr-smart-item">
            <strong><?php echo esc_html( $row['name'] . ' · ' . ( null === $row['value'] ? '—' : $row['value'] . '/100' ) ); ?></strong>
            <p><?php echo esc_html( $row['reason'] ); ?> <a href="<?php echo esc_url( $base . $row['tab'] ); ?>"><?php esc_html_e( 'Review', 'mbr-performance' ); ?> →</a></p>
        </div>
        <?php endforeach; endif; ?>
    </section>
    <?php return;
endif;

$guidance = array(
    'WooCommerce' => __( 'Keep basket, checkout and account pages dynamic. Test product variations and payment controls on staging.', 'mbr-performance' ),
    'Elementor' => __( 'Check navigation, responsive breakpoints, pop-ups and widget scripts before deferring JavaScript.', 'mbr-performance' ),
    'Divi' => __( 'Check Divi dynamic CSS and script deferral. Choose one tool for each task.', 'mbr-performance' ),
    'Bricks' => __( 'Check interaction triggers, layouts and generated styles after clearing builder caches.', 'mbr-performance' ),
    __( 'Membership', 'mbr-performance' ) => __( 'Exclude private content from shared caching. Test access as a member and as a visitor.', 'mbr-performance' ),
);
if ( 'conflicts' === $tab ) : ?>
<section class="mbr-performance-section mbr-smart">
    <h2><?php esc_html_e( 'Conflict Manager', 'mbr-performance' ); ?></h2>
    <p><?php esc_html_e( 'These active plugins may handle the same work. Check their settings before choosing which tool should handle each feature. The wizard skips potential overlaps and leaves other plugins alone.', 'mbr-performance' ); ?></p>
    <?php if ( ! $env['conflicts'] ) : ?><p><?php esc_html_e( 'No known plugin overlaps detected.', 'mbr-performance' ); ?></p><?php endif; ?>
    <?php foreach ( $env['conflicts'] as $key => $names ) :
        list( $section, $field ) = explode( '.', $key );
        $destination = str_replace( '_', '-', $section );
        $destination = isset( MBRPE_Admin::get_tab_labels()[ $destination ] ) ? $destination : 'diagnostics';
        ?>
        <div class="mbr-smart-item">
            <strong><?php echo esc_html( implode( ', ', array_unique( $names ) ) . ' · ' . ucwords( str_replace( '_', ' ', $field ) ) ); ?></strong>
            <p><?php echo ! empty( $options[ $section ][ $field ] ) ? esc_html__( 'Enabled in MBR. Check for duplicate processing.', 'mbr-performance' ) : esc_html__( 'Off in MBR. Leave off if handled elsewhere.', 'mbr-performance' ); ?>
            <a href="<?php echo esc_url( $base . $destination ); ?>"><?php esc_html_e( 'Review settings', 'mbr-performance' ); ?> →</a></p>
        </div>
    <?php endforeach; ?>
    <?php foreach ( $env['contexts'] as $context ) : ?>
        <p><strong><?php echo esc_html( $context ); ?></strong> · <?php echo esc_html( $guidance[ $context ] ); ?></p>
    <?php endforeach; ?>
    <a class="button" href="?page=mbr-performance&amp;tab=smart"><?php esc_html_e( 'Keep existing configuration', 'mbr-performance' ); ?></a>
</section>
<?php return; endif;

$step = $state['step'] ?? 'start';
$catalog = MBRPE_Smart_Analysis::catalog();
$start = static function () use ( $state ) {
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    wp_nonce_field( 'mbrpe_smart_' . get_current_blog_id(), 'smart_nonce' );
    echo '<input type="hidden" name="action" value="mbrpe_smart"><input type="hidden" name="session" value="' . esc_attr( $state['id'] ?? '' ) . '">';
};
$messages = array(
    'paths' => __( 'Use one to three public paths on this site, without queries or fragments.', 'mbr-performance' ),
    'failed' => __( 'A page could not be verified. Live settings are unchanged.', 'mbr-performance' ),
    'denied' => __( 'Site settings are managed by the network.', 'mbr-performance' ),
    'expired' => __( 'The session expired or the configuration changed. Start a fresh scan.', 'mbr-performance' ),
    'invalid' => __( 'Select at least one available change and confirm the tested selection before applying.', 'mbr-performance' ),
    'unsaved' => __( 'Validation or the restore point failed. No changes applied.', 'mbr-performance' ),
    'discarded' => __( 'Session closed. Your live settings are unchanged.', 'mbr-performance' ),
    'done' => __( 'Settings applied. Your previous configuration is saved in History.', 'mbr-performance' ),
);
$status = is_string( $_GET['smart_status'] ?? null ) ? sanitize_key( $_GET['smart_status'] ) : '';
$steps = array( 'start' => __( 'Analyse', 'mbr-performance' ), 'review' => __( 'Review', 'mbr-performance' ), 'compare' => __( 'Test & compare', 'mbr-performance' ), 'done' => __( 'Applied', 'mbr-performance' ) );
?>
<section class="mbr-performance-section mbr-smart">
    <div class="mbr-smart-head">
        <h2><?php esc_html_e( 'Smart Optimisation', 'mbr-performance' ); ?></h2>
        <a href="?page=mbr-performance&amp;tab=media"><?php esc_html_e( 'Image recommendations', 'mbr-performance' ); ?> →</a>
        <a href="?page=mbr-performance&amp;tab=third"><?php esc_html_e( 'Third-party recommendations', 'mbr-performance' ); ?> →</a>
        <a href="?page=mbr-performance&amp;tab=conflicts"><?php echo esc_html( sprintf( __( 'Conflict Manager (%d)', 'mbr-performance' ), count( $env['conflicts'] ) ) ); ?> →</a>
    </div>
    <ol class="mbr-steps"><?php foreach ( $steps as $id => $label ) : ?><li <?php if ( $id === $step ) { echo 'aria-current="step"'; } ?>><?php echo esc_html( $label ); ?></li><?php endforeach; ?></ol>
    <?php if ( isset( $messages[ $status ] ) ) : ?><p class="mbr-callout" role="status"><?php echo esc_html( $messages[ $status ] ); ?></p><?php endif; ?>
    <?php if ( in_array( $step, array( 'review', 'compare' ), true ) && $state['revision'] !== self::revision() && 'expired' !== $status ) : ?>
        <p class="mbr-caution"><?php echo esc_html( $messages['expired'] ); ?></p>
    <?php endif; ?>
    <?php if ( ! self::allowed() ) : ?><p><?php echo esc_html( $messages['denied'] ); ?></p><?php endif; ?>
    <?php if ( ! empty( $state['failure'] ) ) : ?><p class="mbr-caution"><?php echo esc_html( $state['failure'] ); ?></p><?php endif; ?>
    <?php if ( 'start' === $step ) :
        $defaults = $state ? array_keys( $state['pages'] ) : array_slice( array_unique( array_merge( MBRPE_Guardian::defaults()['paths'], MBRPE_Guardian::config()['paths'] ) ), 0, 3 );
        foreach ( $state['pages'] ?? array() as $path => $row ) {
            if ( ! empty( $row['error'] ) ) { echo '<p class="mbr-caution">' . esc_html( $path . ' · ' . $row['error'] ) . '</p>'; }
        }
        ?>
        <h3><?php esc_html_e( 'Which pages should we check?', 'mbr-performance' ); ?></h3>
        <p><?php esc_html_e( 'Start with the homepage and up to two important public pages. We’ve included available Guardian paths. This scan leaves your settings unchanged.', 'mbr-performance' ); ?></p>
        <?php $start(); ?>
        <div id="mbr-choose" hidden>
            <label for="mbr-add-page"><?php esc_html_e( 'Add a published page', 'mbr-performance' ); ?></label>
            <select id="mbr-add-page">
                <option value=""><?php esc_html_e( 'Choose a page…', 'mbr-performance' ); ?></option>
                <?php foreach ( MBRPE_Asset_Manager::page_choices() as $url => $name ) : ?>
                <option value="<?php echo esc_attr( MBRPE_Guardian_Scan::path( $url ) ); ?>"><?php echo esc_html( $name ); ?></option>
                <?php endforeach; ?>
            </select>
            <p role="status" hidden><?php esc_html_e( 'Remove a page below before adding another. You can test up to three.', 'mbr-performance' ); ?></p>
        </div>
        <label for="mbr-pages"><?php esc_html_e( 'Public URLs or paths, one per line', 'mbr-performance' ); ?></label>
        <textarea id="mbr-pages" name="paths" required rows="4" maxlength="4096"><?php echo esc_html( implode( "\n", $defaults ) ); ?></textarea>
        <button class="button button-primary" name="operation" value="analyse"><?php esc_html_e( 'Analyse my website', 'mbr-performance' ); ?> →</button>
        </form>
    <?php elseif ( 'review' === $step ) :
        $plan = MBRPE_Smart_Analysis::plan( $state['pages'], $state['profile'], $options, $env, $vitals );
        ?>
        <?php if ( ! empty( $state['audit_keys'] ) ) : ?>
            <p class="mbr-callout"><?php esc_html_e( 'Bulk review from Site-wide Audit. We rechecked sample pages and selected only requested changes that still apply. Choosing a preset resets this selection.', 'mbr-performance' ); ?></p>
        <?php endif; ?>
        <h3><?php esc_html_e( 'Choose a starting point', 'mbr-performance' ); ?></h3>
        <?php $start(); ?>
        <input type="hidden" name="operation" value="profile">
        <div class="mbr-smart-row"><?php foreach ( MBRPE_Smart_Analysis::profiles() as $slug => $label ) : ?>
            <button class="button" name="profile" value="<?php echo esc_attr( $slug ); ?>" aria-pressed="<?php echo empty( $state['audit_keys'] ) && $slug === $state['profile'] ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></button>
        <?php endforeach; ?></div></form>
        <p><?php esc_html_e( 'Essential covers low-risk changes. Balanced adds file optimisations. Advanced includes delivery changes. Personalised considers page features, dependencies and available visitor data.', 'mbr-performance' ); ?></p>
        <?php foreach ( $state['pages'] as $path => $row ) : ?>
        <p class="mbr-callout"><strong><?php echo esc_html( $path ); ?></strong> · <?php echo esc_html( $row['doctor']['verdict'] ); ?><br>
            <?php echo esc_html( sprintf( __( 'Images missing dimensions %1$d · Blocking scripts %2$d · Blocking styles %3$d · Inline dependencies %4$d · Font links %5$d', 'mbr-performance' ), $row['doctor']['images']['missing_dimensions'], $row['doctor']['js_count'], $row['doctor']['css_count'], $row['dependencies'], $row['fonts'] ) ); ?>
            <?php if ( $row['forms'] ) { esc_html_e( ' · Form detected', 'mbr-performance' ); } ?></p>
        <?php endforeach; ?>
        <h3><?php esc_html_e( 'Review proposed site-wide changes', 'mbr-performance' ); ?></h3>
        <?php if ( ! $plan ) : ?><p><?php esc_html_e( 'No additional changes suggested for these pages. Enabled settings are omitted.', 'mbr-performance' ); ?></p><?php endif; ?>
        <?php $start(); $available = false;
        foreach ( $plan as $key => $choice ) :
            list( $title, $benefit, $risk, $tier ) = $catalog[ $key ];
            $available = $available || ! $choice['blocked']; ?>
            <div class="mbr-smart-item">
                <label><input type="checkbox" name="keys[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( empty( $state['audit_keys'] ) ? $choice['pick'] : ( ! $choice['blocked'] && in_array( $key, $state['audit_keys'], true ) ) ); if ( $choice['blocked'] || ! self::allowed() ) { echo ' disabled'; } ?>>
                <strong><?php echo esc_html( $title ); ?></strong> · <?php echo esc_html( array( 1 => __( 'Low risk', 'mbr-performance' ), 2 => __( 'Moderate risk', 'mbr-performance' ), 3 => __( 'Higher risk', 'mbr-performance' ) )[ $tier ] ); ?></label>
                <p><?php echo esc_html( $benefit . ' ' . $risk ); ?></p>
                <small><?php echo esc_html( implode( ' · ', $choice['pages'] ) ); ?></small>
                <?php if ( $choice['exceptions'] ) : ?><p><?php echo esc_html( __( 'Page rules take priority on ', 'mbr-performance' ) . implode( ', ', $choice['exceptions'] ) ); ?></p><?php endif; ?>
                <?php if ( $choice['blocked'] ) : ?><p class="mbr-caution"><?php echo esc_html( __( 'Skipped · ', 'mbr-performance' ) . implode( ', ', $choice['blocked'] ) ); ?></p><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if ( $available && self::allowed() ) : ?><button class="button button-primary" name="operation" value="test"><?php esc_html_e( 'Test selected changes privately', 'mbr-performance' ); ?> →</button><?php endif; ?>
        </form>
    <?php else : ?>
        <?php require __DIR__ . '/smart-comparison.php'; ?>
    <?php endif; ?>
    <details class="mbr-environment" <?php if ( 'review' === $step ) { echo 'open'; } ?>>
        <summary><?php esc_html_e( 'Site and hosting checks', 'mbr-performance' ); ?></summary>
        <p><?php echo esc_html( implode( ' · ', array_filter( array(
            $env['theme'], sprintf( __( '%d active plugins', 'mbr-performance' ), $env['plugins'] ),
            $env['server'], 'PHP ' . $env['php'], implode( ' · ', $env['contexts'] ),
        ) ) ) ); ?></p>
        <p><?php foreach ( array( 'dom' => 'DOM', 'gzip' => 'Gzip', 'memcached' => 'Memcached' ) as $key => $label ) {
            echo esc_html( $label . ' ' . ( $env[ $key ] ? __( 'available', 'mbr-performance' ) : __( 'unavailable', 'mbr-performance' ) ) . '   ' );
        } ?></p>
        <p><?php esc_html_e( 'Visitor p75 over 28 days', 'mbr-performance' ); ?> · <?php
        if ( ! $vitals ) { esc_html_e( 'No eligible samples yet', 'mbr-performance' ); }
        foreach ( $vitals as $key => $value ) {
            echo esc_html( $key . ' ' . MBRPE_Intelligence::format( $key, $value['p75'] ) . ' (' . $value['samples'] . ') ' );
        } ?></p>
        <?php foreach ( $env['contexts'] as $context ) : ?><p><?php echo esc_html( $guidance[ $context ] ); ?></p><?php endforeach; ?>
    </details>
    <?php if ( 'start' !== $step ) : ?>
    <div class="mbr-smart-row">
        <?php $start(); ?>
        <input type="hidden" name="paths" value="<?php echo esc_attr( implode( "\n", array_keys( $state['pages'] ) ) ); ?>">
        <button class="button" name="operation" value="analyse"><?php esc_html_e( 'Scan again', 'mbr-performance' ); ?></button></form>
        <?php $start(); ?>
        <button class="button" name="operation" value="discard"><?php echo 'done' === $step ? esc_html__( 'Start over', 'mbr-performance' ) : esc_html__( 'Discard and start over', 'mbr-performance' ); ?></button>
        </form>
        <a href="?page=mbr-performance&amp;tab=score"><?php esc_html_e( 'Performance Score', 'mbr-performance' ); ?> →</a>
    </div>
    <?php endif; ?>
</section>

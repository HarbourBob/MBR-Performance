<?php
defined( 'ABSPATH' ) || exit;
$labels = MBRPE_Admin::get_tab_labels();
?>
<div id="mbr-lab" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
    <section class="mbr-performance-section mbr-smart lab-head">
        <div class="mbr-smart-head">
            <h2><?php esc_html_e( 'Performance Lab', 'mbr-performance' ); ?></h2>
            <a href="?page=mbr-performance&amp;tab=server&amp;server_path=<?php echo esc_attr( rawurlencode( $selected ) ); ?>" id="mbr-lab-server"><?php esc_html_e( 'Profile server', 'mbr-performance' ); ?> →</a>
            <a href="?page=mbr-performance&amp;tab=asset-dashboard&amp;asset_page=<?php echo esc_attr( rawurlencode( $selected ) ); ?>">Asset Dashboard →</a>
            <span class="lab-badge"><?php esc_html_e( 'Local browser test', 'mbr-performance' ); ?></span>
        </div>
        <nav class="lab-nav" aria-label="<?php esc_attr_e( 'Performance Lab', 'mbr-performance' ); ?>">
            <?php foreach ( self::TABS as $slug ) : ?>
            <a href="?page=mbr-performance&amp;tab=<?php echo esc_attr( $slug ); ?>" data-tab="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $labels[ $slug ] ); ?></a>
            <?php endforeach; ?>
        </nav>
        <noscript><?php esc_html_e( 'Enable JavaScript to run browser tests.', 'mbr-performance' ); ?></noscript>
        <div id="lab-run" data-pane="lab">
            <form id="lab-form">
                <fieldset>
                    <div class="lab-fields">
                        <label><?php esc_html_e( 'Published page', 'mbr-performance' ); ?>
                            <select id="lab-page">
                                <option value=""><?php esc_html_e( 'Custom URL or path', 'mbr-performance' ); ?></option>
                                <?php foreach ( $choices as $address => $title ) :
                                    $path = MBRPE_Guardian_Scan::path( $address ); ?>
                                    <option value="<?php echo esc_attr( $path ); ?>" <?php selected( $path, $selected ); ?>><?php echo esc_html( $title ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label><?php esc_html_e( 'Viewport', 'mbr-performance' ); ?>
                            <select id="lab-viewport">
                                <option value="desktop"><?php esc_html_e( 'Desktop · 1366 × 768', 'mbr-performance' ); ?></option>
                                <option value="mobile"><?php esc_html_e( 'Mobile · 390 × 844', 'mbr-performance' ); ?></option>
                            </select>
                        </label>
                        <label><?php esc_html_e( 'Repetitions', 'mbr-performance' ); ?>
                            <select id="lab-runs">
                                <option value="1"><?php esc_html_e( 'One run', 'mbr-performance' ); ?></option>
                                <option value="3" selected><?php esc_html_e( '3 runs · median', 'mbr-performance' ); ?></option>
                                <option value="5"><?php esc_html_e( '5 runs · median', 'mbr-performance' ); ?></option>
                            </select>
                        </label>
                    </div>
                    <label><?php esc_html_e( 'Public URL or path', 'mbr-performance' ); ?>
                        <input id="lab-path" type="text" value="<?php echo esc_attr( $selected ); ?>" maxlength="2048" required>
                    </label>
                    <div class="lab-fields lab-pair">
                        <label><?php esc_html_e( 'Test name (optional)', 'mbr-performance' ); ?>
                            <input id="lab-name" type="text" maxlength="70" placeholder="<?php esc_attr_e( 'Before theme update', 'mbr-performance' ); ?>">
                        </label>
                        <label class="lab-check"><input id="lab-save" type="checkbox" checked> <?php esc_html_e( 'Save to Test History', 'mbr-performance' ); ?></label>
                    </div>
                    <?php if ( $paired ) : ?>
                        <div class="lab-note">
                            <label><input type="checkbox" id="lab-paired" <?php checked( ! empty( $_GET['paired'] ) ); ?>> <?php esc_html_e( 'Compare with my private Smart Optimisation preview', 'mbr-performance' ); ?></label>
                            <p><?php echo esc_html( sprintf( __( 'Available until %s for these pages', 'mbr-performance' ), wp_date( 'H:i:s', $state['expires'] ) ) ); ?></p>
                            <div class="mbr-smart-row"><?php foreach ( $paths as $path ) : ?>
                                <button type="button" class="button" data-sample="<?php echo esc_attr( $path ); ?>"><?php echo esc_html( $path ); ?></button>
                            <?php endforeach; ?></div>
                        </div>
                    <?php else : ?>
                        <p><?php esc_html_e( 'To test changes side by side, start a private test in', 'mbr-performance' ); ?> <a href="?page=mbr-performance&amp;tab=smart"><?php esc_html_e( 'Smart Optimisation', 'mbr-performance' ); ?></a> <?php esc_html_e( 'and select Compare in Performance Lab.', 'mbr-performance' ); ?></p>
                    <?php endif; ?>
                    <button class="button button-primary" id="lab-start" type="submit"><?php esc_html_e( 'Run performance test', 'mbr-performance' ); ?> →</button>
                </fieldset>
            </form>
            <p><?php esc_html_e( 'Tests use your signed-in browser and normal page resources. Keep this tab visible. Mobile changes the viewport only. Browser caching can affect repeat runs.', 'mbr-performance' ); ?></p>
        </div>
        <div id="lab-notice" role="status" aria-live="polite"></div>
        <div id="lab-busy" hidden><progress></progress> <button class="button" type="button" id="lab-cancel"><?php esc_html_e( 'Cancel test', 'mbr-performance' ); ?></button></div>
        <div class="lab-summary" id="lab-current" hidden>
            <div id="lab-ident"></div>
            <div class="mbr-smart-row">
                <select id="lab-side" aria-label="<?php esc_attr_e( 'Result to inspect', 'mbr-performance' ); ?>" hidden></select>
                <button class="button" id="lab-csv" type="button"><?php esc_html_e( 'Download CSV', 'mbr-performance' ); ?></button>
                <button class="button" id="lab-pdf" type="button"><?php esc_html_e( 'Download PDF', 'mbr-performance' ); ?></button>
            </div>
        </div>
    </section>
    <section id="lab-view" class="mbr-performance-section mbr-smart" hidden>
        <div class="mbr-smart-head"><h2><?php esc_html_e( 'Private preview', 'mbr-performance' ); ?></h2><button id="lab-close" class="button" type="button"><?php esc_html_e( 'Close previews', 'mbr-performance' ); ?></button></div>
        <div id="lab-frames"></div>
        <p id="lab-legend"><?php esc_html_e( 'Preview only. Use the inspectors to highlight elements. To test interactions, use the full Smart Optimisation preview.', 'mbr-performance' ); ?></p>
    </section>
    <section id="lab-detail" class="mbr-performance-section mbr-smart" hidden></section>
    <section data-pane="lab-compare" class="mbr-performance-section mbr-smart">
        <h2><?php esc_html_e( 'Compare saved tests', 'mbr-performance' ); ?></h2>
        <div id="lab-compare-controls"></div><div id="lab-difference"></div>
    </section>
    <section data-pane="lab-history" class="mbr-performance-section mbr-smart">
        <h2><?php esc_html_e( 'Test History', 'mbr-performance' ); ?></h2>
        <p><?php esc_html_e( 'Up to 20 tests are stored on this site and shared with its administrators. Protect up to five named baselines. The oldest unprotected test is removed when space is needed.', 'mbr-performance' ); ?></p>
        <div id="lab-list"></div>
    </section>
    <?php if ( $paired ) : ?>
    <section class="mbr-performance-section mbr-smart" id="lab-commit" hidden>
        <h2><?php esc_html_e( 'Review the tested changes', 'mbr-performance' ); ?></h2>
        <p><?php echo esc_html( implode( ' · ', array_map( static function ( $key ) { return MBRPE_Smart_Analysis::catalog()[ $key ][0]; }, $state['keys'] ) ) ); ?></p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'mbrpe_smart_' . get_current_blog_id(), 'smart_nonce' ); ?>
            <input type="hidden" name="action" value="mbrpe_smart">
            <input type="hidden" name="session" value="<?php echo esc_attr( $state['id'] ); ?>">
            <p><label><input type="checkbox" name="confirm" value="1" required> <?php esc_html_e( 'I checked the preview and want to apply these settings site-wide. Save a restore point first.', 'mbr-performance' ); ?></label></p>
            <div class="mbr-smart-row">
                <button class="button button-primary" name="operation" value="apply"><?php esc_html_e( 'Apply changes', 'mbr-performance' ); ?></button>
                <button class="button" name="operation" value="discard" formnovalidate><?php esc_html_e( 'Discard changes', 'mbr-performance' ); ?></button>
                <a href="?page=mbr-performance&amp;tab=smart"><?php esc_html_e( 'Return to Smart Optimisation', 'mbr-performance' ); ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>
</div>

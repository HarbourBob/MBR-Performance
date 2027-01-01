<?php
/** Guardian uses separate admin-post forms, outside the plugin settings form. */
defined( 'ABSPATH' ) || exit;
echo '<p><a href="?page=mbr-performance&amp;tab=third-monitor">' . esc_html__( 'Third-party monitoring and alerts for these pages', 'mbr-performance' ) . ' →</a></p>';
MBRPE_DB_Manager::guardian_notice();
echo '<p><a href="?page=mbr-performance&amp;tab=cache-doctor">Cache Doctor →</a> Investigate repeated misses, unexpected bypasses and slower responses.</p>';
$messages = array(
    'saved' => __( 'Guardian settings saved. Run a check to refresh the readings.', 'mbr-performance' ),
    'checked' => __( 'Check complete. Review the results below.', 'mbr-performance' ),
    'busy' => __( 'Guardian is busy. Try again shortly.', 'mbr-performance' ),
    'path' => __( 'Enter one to eight local public page addresses without queries or fragments. Settings have not changed.', 'mbr-performance' ),
    'invalid' => __( 'Check your settings and try again.', 'mbr-performance' ),
    'dismissed' => __( 'Alert dismissed until recovery.', 'mbr-performance' ),
    'cleared' => __( 'Guardian results cleared.', 'mbr-performance' ),
);
$status = is_string( $_GET['guardian_status'] ?? null ) ? $_GET['guardian_status'] : '';
$start = static function ( $job ) {
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    echo '<input type="hidden" name="guardian_nonce" value="' . esc_attr( wp_create_nonce( 'mbrpe_guardian_' . get_current_blog_id() ) ) . '">';
    echo '<input type="hidden" name="action" value="mbrpe_guardian"><input type="hidden" name="job" value="' . esc_attr( $job ) . '">';
};
$states = array(
    'pending' => __( 'Awaiting data', 'mbr-performance' ), 'passed' => __( 'Within budget', 'mbr-performance' ),
    'failed' => __( 'Over budget', 'mbr-performance' ), 'review' => __( 'Needs review', 'mbr-performance' ),
    'healthy' => __( 'Healthy', 'mbr-performance' ),
);
$pages = $data['runs'][0]['pages'] ?? array();
$stamp = static function ( $time ) { return wp_date( 'j M Y H:i', $time ); };
$doctor = static function ( $path ) { return '?page=mbr-performance&tab=doctor&guardian_page=' . rawurlencode( $path ); };
$next = wp_next_scheduled( self::CHECK );
?>
<div class="mbr-performance-tab-content mbr-pi mbr-guardian">
    <section class="mbr-performance-section">
        <h2><?php esc_html_e( 'Performance Guardian', 'mbr-performance' ); ?></h2>
        <?php if ( isset( $messages[ $status ] ) ) : ?><p role="status" class="mbr-pi-alert"><?php echo esc_html( $messages[ $status ] ); ?></p><?php endif; ?>
        <div class="mbrpe-dash-actions">
            <?php if ( $allowed ) : $start( 'check' ); ?>
                <button type="submit" class="button button-primary"><?php esc_html_e( 'Check saved pages now', 'mbr-performance' ); ?></button></form>
                <a class="button" href="#guardian-settings"><?php esc_html_e( 'Watchlist & settings', 'mbr-performance' ); ?></a>
            <?php endif; ?>
            <a class="button" href="#guardian-alerts"><?php echo esc_html( sprintf( __( 'Alerts (%d)', 'mbr-performance' ), $summary['active'] ) ); ?></a>
            <a class="button" href="#guardian-updates"><?php esc_html_e( 'Update impact', 'mbr-performance' ); ?></a>
        </div>
        <p><?php echo esc_html( sprintf( __( 'Last check %1$s · Next scheduled check %2$s', 'mbr-performance' ),
            $data['runs'] ? $stamp( $data['runs'][0]['time'] ) : __( 'None', 'mbr-performance' ),
            $next ? $stamp( $next ) : ( 'manual' === $config['frequency'] ? __( 'Off', 'mbr-performance' ) : __( 'Schedule unavailable', 'mbr-performance' ) ) ) ); ?></p>
        <?php if ( $next && $next < time() - HOUR_IN_SECONDS ) : ?><p class="mbr-pi-alert"><?php esc_html_e( 'A scheduled check is overdue. Check WP-Cron.', 'mbr-performance' ); ?></p><?php endif; ?>
        <?php if ( ! $rum ) : ?><p><?php esc_html_e( 'Enable Real User Monitoring to add visitor measurements.', 'mbr-performance' ); ?> <a href="?page=mbr-performance&amp;tab=rum"><?php esc_html_e( 'Open RUM', 'mbr-performance' ); ?></a></p><?php endif; ?>
        <h3><?php esc_html_e( 'Performance budgets', 'mbr-performance' ); ?></h3>
        <p><?php esc_html_e( 'The highest available reading across saved pages is shown. A pass requires readings for every page.', 'mbr-performance' ); ?></p>
        <div class="mbr-g-budgets">
        <?php foreach ( $summary['budgets'] as $key => $item ) :
            $percent = (int) round( 100 * $item['value'] / $item['limit'] );
            $state = $item['state']; ?>
            <div class="mbr-g-box mbr-g-<?php echo esc_attr( $state ); ?>">
                <strong><?php echo esc_html( $labels[ $key ] ); ?></strong>
                <div><?php echo esc_html( MBRPE_Guardian_Report::format( $key, $item['value'] ) . ' / ' . MBRPE_Guardian_Report::format( $key, $item['limit'] ) ); ?></div>
                <div class="mbr-g-track" aria-hidden="true"><span style="width:<?php echo min( 100, $percent ); ?>%"></span></div>
                <b><?php echo esc_html( $states[ $state ] . ( null !== $item['value'] ? ' · ' . $percent . '%' : '' ) ); ?></b>
                <?php if ( $item['path'] ) : ?><a href="?page=mbr-performance&amp;tab=server&amp;server_path=<?php echo esc_attr( rawurlencode( $path ) ); ?>"><?php esc_html_e( 'Profile server', 'mbr-performance' ); ?></a>
                    <a href="#page-<?php echo esc_attr( md5( $item['path'] ) ); ?>"><?php echo esc_html( $item['path'] ); ?></a><?php endif; ?>
            </div>
        <?php endforeach; ?>
        </div>
        <p><?php esc_html_e( 'Visitor metrics use the last 24 hours of RUM at the time of each check, with at least 10 samples per page and metric. Response time covers the whole anonymous HTML request.', 'mbr-performance' ); ?></p>
        <p><?php esc_html_e( 'Size and requests are estimates from HTML and linked assets. Size includes available local files before compression. Dynamic loads, responsive alternatives and external file sizes may be missing.', 'mbr-performance' ); ?></p>
    </section>

    <section class="mbr-performance-section" id="guardian-alerts">
        <h2><?php esc_html_e( 'Regression alerts', 'mbr-performance' ); ?></h2>
        <p><?php echo esc_html( sprintf( __( '%1$d open · %2$d critical. Critical means a failed check or a reading at least 50%% above budget. Dismissal silences an alert until it clears.', 'mbr-performance' ), $summary['active'], $summary['critical'] ) ); ?></p>
        <?php foreach ( $data['issues'] as $id => $issue ) :
            if ( $issue['dismissed'] ) { continue; }
            $path = $issue['path']; ?>
            <div class="mbr-pi-alert">
                <?php if ( MBRPE_Guardian_Report::critical( $issue ) ) : ?><strong class="mbr-pi-regressed"><?php esc_html_e( 'Critical · ', 'mbr-performance' ); ?></strong><?php endif; ?>
                <strong><?php echo esc_html( $path . ' · ' . MBRPE_Guardian_Report::description( $issue ) ); ?></strong>
                <p><?php echo esc_html( $stamp( $issue['since'] ) . ' · ' . MBRPE_Guardian_Report::advice( $issue ) ); ?></p>
                <?php if ( ! empty( $issue['updates'] ) ) : ?>
                    <p><?php esc_html_e( 'Updated between checks (possible association only)', 'mbr-performance' ); ?>
                    <?php foreach ( $issue['updates'] as $event_id => $name ) : ?>
                        <a href="#update-<?php echo esc_attr( $event_id ); ?>"><?php echo esc_html( $name ); ?></a>
                    <?php endforeach; ?></p>
                <?php endif; ?>
                <div class="mbrpe-dash-actions">
                    <a href="#page-<?php echo esc_attr( md5( $path ) ); ?>"><?php esc_html_e( 'Compare checks', 'mbr-performance' ); ?></a>
                    <a href="<?php echo esc_url( 'cache' === $issue['type'] ? '?page=mbr-performance&tab=cache-detective&ci_path=' . rawurlencode( $path ) : $doctor( $path ) ); ?>"><?php esc_html_e( 'Investigate', 'mbr-performance' ); ?></a>
                    <?php if ( $allowed ) : $start( 'dismiss' ); ?><input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>">
                        <button class="button" type="submit"><?php esc_html_e( 'Dismiss', 'mbr-performance' ); ?></button></form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="mbr-performance-section">
        <h2><?php esc_html_e( 'Watched pages', 'mbr-performance' ); ?></h2>
        <?php foreach ( $summary['states'] as $path => $state ) :
            $page = $pages[ $path ] ?? array(); ?>
            <div class="mbr-pi-event" id="page-<?php echo esc_attr( md5( $path ) ); ?>">
                <h3 class="mbr-g-<?php echo esc_attr( $state ); ?>"><b><?php echo esc_html( $states[ $state ] ); ?></b> · <?php echo esc_html( $path ); ?></h3>
                <?php if ( ! empty( $page['error'] ) ) : ?><p><?php echo esc_html( $page['error'] ); ?></p><?php endif; ?>
                <?php if ( ! empty( $page['missing'] ) ) : ?><p><?php echo esc_html( sprintf( __( 'Partial size estimate. %d assets could not be sized.', 'mbr-performance' ), $page['missing'] ) ); ?></p><?php endif; ?>
                <?php if ( $page ) : ?>
                    <p><?php echo esc_html( sprintf( __( 'Samples · LCP %1$d · INP %2$d · CLS %3$d', 'mbr-performance' ), $page['samples']['LCP'] ?? 0, $page['samples']['INP'] ?? 0, $page['samples']['CLS'] ?? 0 ) ); ?></p>
                    <div class="mbr-pi-scroll mbr-pi-days" tabindex="0">
                    <table class="widefat striped">
                        <thead><tr><th scope="col"><?php esc_html_e( 'Check', 'mbr-performance' ); ?></th>
                        <?php foreach ( $labels as $label ) : ?><th scope="col"><?php echo esc_html( $label ); ?></th><?php endforeach; ?>
                        <th scope="col"><?php esc_html_e( 'Cache', 'mbr-performance' ); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ( $data['runs'] as $run ) :
                            if ( ! isset( $run['pages'][ $path ] ) ) { continue; }
                            $row = $run['pages'][ $path ]; ?>
                            <tr><th scope="row"><?php echo esc_html( $stamp( $run['time'] ) . ( $run['scheduled'] ? ' · WP-Cron' : '' ) ); ?></th>
                            <?php foreach ( $labels as $key => $label ) : ?>
                                <td><?php echo esc_html( MBRPE_Guardian_Report::format( $key, $row['metrics'][ $key ] ?? null ) . ( $row['missing'] && in_array( $key, array( 'bytes', 'css', 'js' ), true ) ? ' *' : '' ) ); ?></td>
                            <?php endforeach; ?>
                            <td><?php echo esc_html( $row['cache'] ?: '—' ); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>
                <div class="mbrpe-dash-actions">
                    <a class="button" href="<?php echo esc_url( $doctor( $path ) ); ?>"><?php esc_html_e( 'Open in Doctor', 'mbr-performance' ); ?></a>
                    <a class="button" href="<?php echo esc_url( MBRPE_Asset_Manager::url( $path ) ); ?>"><?php esc_html_e( 'Manage assets', 'mbr-performance' ); ?></a>
                    <?php foreach ( MBRPE_RUM::thresholds() as $key => $threshold ) :
                        if ( ! $rum || ( $page['metrics'][ $key ] ?? 0 ) <= min( $threshold['good'], $config['limits'][ $key ] ) ) { continue; }
                        $nonce = wp_create_nonce( MBRPE_RUM_Fixes::row_action( $key, $path ) ); ?>
                        <a class="button" href="<?php echo esc_url( MBRPE_RUM_Fixes::review_url( $key, $path, $nonce ) ); ?>"><?php echo esc_html( sprintf( __( 'Find a fix · %s', 'mbr-performance' ), $key ) ); ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p><?php esc_html_e( '* Partial estimate. A dash means no reading. Cache status needs X-MBR-Cache debug headers.', 'mbr-performance' ); ?></p>
    </section>

    <section class="mbr-performance-section" id="guardian-updates">
        <h2><?php esc_html_e( 'Plugin and theme impact', 'mbr-performance' ); ?></h2>
        <p><?php esc_html_e( 'Compare the nearest retained checks before and after each update. Bulk updates share a comparison. Visitor windows may overlap. Traffic, cache state and other changes can also affect the results.', 'mbr-performance' ); ?></p>
        <a href="<?php echo esc_url( MBRPE_Intelligence::TAB . '#mbr-timeline' ); ?>"><?php esc_html_e( 'View timeline', 'mbr-performance' ); ?></a>
        <?php foreach ( $updates as $event ) :
            if ( empty( $event['id'] ) || 'core' === $event['type'] ) { continue; }
            list( $before, $after ) = MBRPE_Guardian_Report::around( $data['runs'], $event['time'] );
            $rows = MBRPE_Guardian_Report::changes( $before, $after, $config );
            $flagged = array_filter( array_column( $rows, 'rises' ) ); ?>
            <details class="mbr-pi-event" id="update-<?php echo esc_attr( $event['id'] ); ?>">
                <summary><?php echo esc_html( MBRPE_Intelligence::sources()[ $event['type'] ] . ' · ' . $event['name'] . ' · ' . $stamp( $event['time'] ) ); ?>
                    <?php if ( $flagged ) : ?><strong class="mbr-pi-regressed"><?php esc_html_e( 'Potential regression', 'mbr-performance' ); ?></strong><?php endif; ?>
                </summary>
                <?php if ( ! $rows ) : ?>
                    <p><?php esc_html_e( 'A comparison needs the same page checked on both sides of the update.', 'mbr-performance' ); ?></p>
                <?php else : ?>
                    <p><?php echo esc_html( $stamp( $before['time'] ) . ' → ' . $stamp( $after['time'] ) ); ?></p>
                    <?php foreach ( $rows as $path => $diff ) : ?>
                        <p><a href="#page-<?php echo esc_attr( md5( $path ) ); ?>"><?php echo esc_html( $path ); ?></a>
                        <?php if ( $diff['failed'] ) : esc_html_e( 'Incomplete check. ', 'mbr-performance' ); endif; ?>
                        <?php echo esc_html( $diff['changes'] ? implode( ' · ', $diff['changes'] ) : __( 'No measured change', 'mbr-performance' ) ); ?></p>
                    <?php endforeach; ?>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>
    <?php if ( $allowed ) : ?>
    <section class="mbr-performance-section" id="guardian-settings">
        <h2><?php esc_html_e( 'Watchlist & settings', 'mbr-performance' ); ?></h2>
        <?php $start( 'save' ); ?>
        <label for="mbr-g-paths"><?php esc_html_e( 'Public pages on this site, one per line (up to eight)', 'mbr-performance' ); ?></label>
        <textarea rows="5" id="mbr-g-paths" name="pages" required><?php echo esc_html( implode( "\n", $config['paths'] ) ); ?></textarea>
        <p><?php esc_html_e( 'Use the final URL or a path such as /shop/. Leave out query strings and fragments. Removing a page deletes its check history.', 'mbr-performance' ); ?></p>
        <h3><?php esc_html_e( 'Budget limits', 'mbr-performance' ); ?></h3>
        <div class="mbr-g-budgets">
            <label><?php esc_html_e( 'Image weight (MB, optional)', 'mbr-performance' ); ?>
                <input type="number" min="0.001" step="0.001" max="1000" name="image_mb" placeholder="<?php esc_attr_e( 'Off', 'mbr-performance' ); ?>" value="<?php echo esc_attr( isset( $config['limits']['images'] ) ? $config['limits']['images'] / 1000000 : '' ); ?>">
            </label>
            <?php foreach ( $config['limits'] as $key => $value ) :
                if ( 'images' === $key ) { continue; }
                $unit = in_array( $key, array( 'LCP', 'INP', 'response' ), true ) ? ' (ms)' : ( 'bytes' === $key ? ' (MB)' : '' );
                $step = in_array( $key, array( 'CLS', 'bytes' ), true ) ? '0.001' : '1'; ?>
                <label><?php echo esc_html( $labels[ $key ] . $unit ); ?>
                    <input type="number" name="limits[<?php echo esc_attr( $key ); ?>]" min="<?php echo esc_attr( $step ); ?>" step="<?php echo esc_attr( $step ); ?>" value="<?php echo esc_attr( 'bytes' === $key ? $value / 1000000 : $value ); ?>" required>
                </label>
            <?php endforeach; ?>
        </div>
        <h3><?php esc_html_e( 'Monitoring and email', 'mbr-performance' ); ?></h3>
        <div class="mbr-g-budgets">
            <?php foreach ( array(
                'frequency' => array( __( 'Checks', 'mbr-performance' ), array( 'manual' => __( 'Manual only', 'mbr-performance' ), 'daily' => __( 'Daily', 'mbr-performance' ), 'twicedaily' => __( 'Twice daily', 'mbr-performance' ) ) ),
                'sensitivity' => array( __( 'Alert on increases of', 'mbr-performance' ), array( 10 => '10%', 20 => '20%', 30 => '30%' ) ),
                'cooldown' => array( __( 'Repeat email after', 'mbr-performance' ), array( 12 => '12 h', 24 => '24 h', 48 => '48 h', 168 => '168 h' ) ),
            ) as $key => $field ) : ?>
                <label><?php echo esc_html( $field[0] ); ?><select name="<?php echo esc_attr( $key ); ?>">
                    <?php foreach ( $field[1] as $id => $label ) : ?><option value="<?php echo esc_attr( $id ); ?>" <?php selected( $config[ $key ], $id ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
                </select></label>
            <?php endforeach; ?>
        </div>
        <p><?php esc_html_e( 'Small fluctuations are ignored. Budget breaches are always flagged. WP-Cron runs on site visits and can be delayed on quiet sites.', 'mbr-performance' ); ?></p>
        <p><?php echo esc_html( sprintf( __( 'Send optional emails to the site administrator at %s. Reports include watched paths and performance readings.', 'mbr-performance' ), get_option( 'admin_email' ) ) ); ?></p>
        <?php foreach ( array( 'alerts' => __( 'Email alerts after manual or scheduled checks', 'mbr-performance' ), 'weekly' => __( 'Email a weekly HTML comparison', 'mbr-performance' ) ) as $key => $label ) : ?>
            <p><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( $config[ $key ] ); ?>> <?php echo esc_html( $label ); ?></label>
            <?php if ( isset( $data['mail'][ $key ] ) ) :
                $mail = $data['mail'][ $key ]; ?>
                <small><?php echo esc_html( $stamp( $mail['time'] ) . ' · ' . ( $mail['ok'] ? __( 'Accepted by mailer', 'mbr-performance' ) : __( 'Mail failed', 'mbr-performance' ) ) ); ?></small>
            <?php endif; ?></p>
        <?php endforeach; ?>
        <button type="submit" class="button button-primary"><?php esc_html_e( 'Save Guardian settings', 'mbr-performance' ); ?></button>
        </form>
        <details class="mbr-pi-event"><summary><?php esc_html_e( 'Clear results', 'mbr-performance' ); ?></summary>
            <?php $start( 'clear' ); ?>
            <p><label><input type="checkbox" name="confirm" value="1" required> <?php esc_html_e( 'Delete all Guardian checks and alerts. Keep settings and schedules.', 'mbr-performance' ); ?></label></p>
            <button class="button" type="submit"><?php esc_html_e( 'Clear Guardian results', 'mbr-performance' ); ?></button></form>
        </details>
    </section>
    <?php endif; ?>
</div>

<?php
/** Performance overview. Rendered outside the settings form. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$format = get_option( 'date_format', 'Y-m-d' ) . ' H:i:s';
$states = array(
	'fresh'   => __( 'Fresh', 'mbr-performance' ),
	'expired' => __( 'Expired', 'mbr-performance' ),
	'missing' => __( 'No readable copy', 'mbr-performance' ),
);
?>
<div class="mbr-performance-tab-content mbrpe-dashboard">
    <?php MBRPE_Audit::summary(); ?>
    <?php if ( get_option( MBRPE_DB_Manager::ALERT ) ) { MBRPE_DB_Manager::guardian_notice(); } ?>
    <?php MBRPE_Smart::render( 'summary' ); ?>
    <?php MBRPE_Guardian::summary(); ?>
	<section class="mbr-performance-section">
		<h2><?php esc_html_e( 'Performance dashboard', 'mbr-performance' ); ?></h2>
        <p><a href="?page=mbr-performance&amp;tab=cache-dashboard">Cache Intelligence →</a> Check public responses, investigate bypasses and compare load times.</p>
		<div class="mbrpe-dash-grid">
			<div><strong><?php esc_html_e( 'Page cache', 'mbr-performance' ); ?></strong>
				<b><?php echo esc_html( $method ); ?></b>
				<a href="?page=mbr-performance&amp;tab=cache#mbrpe-purge-cache"><?php esc_html_e( 'Manage cache', 'mbr-performance' ); ?></a>
			</div>
			<div><strong><?php esc_html_e( 'Shared HTML copies', 'mbr-performance' ); ?></strong>
				<b><?php echo esc_html( number_format_i18n( $stats['files'] ) ); ?></b>
				<?php echo esc_html( sprintf( __( '%s on disk including compressed and member files', 'mbr-performance' ), size_format( $stats['bytes'] ) ) ); ?>
			</div>
			<div><strong><?php esc_html_e( 'Object cache', 'mbr-performance' ); ?></strong>
				<b><?php echo esc_html( $connection ); ?></b>
				<a href="?page=mbr-performance&amp;tab=cache"><?php esc_html_e( 'Cache settings', 'mbr-performance' ); ?></a>
			</div>
		</div>
		<p class="description"><?php echo esc_html( sprintf( __( 'Storage snapshot at %s. Copies include device and query variants.', 'mbr-performance' ), wp_date( $format, $stats['generated'] ) ) ); ?>
			<?php if ( is_multisite() ) { esc_html_e( 'Storage totals cover the shared network cache.', 'mbr-performance' ); } ?></p>
		<p><strong><?php esc_html_e( 'Preloading', 'mbr-performance' ); ?></strong> &nbsp;<?php echo esc_html( $preload['headline'] ); ?>
			<a href="?page=mbr-performance&amp;tab=cache#mbrpe-preload-status"><?php esc_html_e( 'Preload controls', 'mbr-performance' ); ?></a></p>
		<?php foreach ( $alerts as $alert ) : ?>
			<p class="mbrpe-dash-alert"><?php echo esc_html( $alert ); ?></p>
		<?php endforeach; ?>
		<?php foreach ( $signals as $signal ) : ?>
			<p class="mbrpe-dash-alert"><strong><?php echo esc_html( $signal[0] ); ?></strong>
				<?php echo esc_html( $signal[1] ); ?>
				<a href="<?php echo esc_url( $signal[2] ); ?>"><?php esc_html_e( 'Investigate', 'mbr-performance' ); ?></a></p>
		<?php endforeach; ?>
		<div class="mbrpe-dash-actions">
            <a class="button" href="?page=mbr-performance&amp;tab=server"><?php esc_html_e( 'Server Profiler', 'mbr-performance' ); ?></a>
			<a class="button" href="?page=mbr-performance&amp;tab=intelligence"><?php esc_html_e( 'Performance Intelligence', 'mbr-performance' ); ?></a>
			<a class="button button-primary" href="#mbrpe-inspector"><?php esc_html_e( 'Inspect a URL', 'mbr-performance' ); ?></a>
			<a class="button" href="#mbrpe-purges"><?php esc_html_e( 'Purge history', 'mbr-performance' ); ?></a>
			<a class="button" href="?page=mbr-performance&amp;tab=doctor"><?php esc_html_e( 'Open Doctor', 'mbr-performance' ); ?></a>
			<a class="button" href="?page=mbr-performance&amp;tab=history"><?php esc_html_e( 'Settings history', 'mbr-performance' ); ?></a>
		</div>
	</section>

	<section class="mbr-performance-section">
		<h2><?php esc_html_e( 'Core Web Vitals', 'mbr-performance' ); ?></h2>
		<?php if ( empty( $rum['enabled'] ) ) : ?>
			<p><?php esc_html_e( 'Real User Monitoring is off. Enable RUM to see how visitors experience your pages.', 'mbr-performance' ); ?></p>
		<?php elseif ( ! $cards ) : ?>
			<p><?php esc_html_e( 'Waiting for the first visitor measurements to be processed.', 'mbr-performance' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( '75th percentile estimates from real visits over the last 28 days. Small samples are provisional.', 'mbr-performance' ); ?></p>
			<div class="mbrpe-dash-grid">
				<?php foreach ( array( 'LCP' => __( 'Loading', 'mbr-performance' ), 'INP' => __( 'Responsiveness', 'mbr-performance' ), 'CLS' => __( 'Visual stability', 'mbr-performance' ) ) as $metric => $label ) :
					if ( ! isset( $cards[ $metric ], $thresholds[ $metric ] ) ) {
						continue;
					}
					$card  = $cards[ $metric ];
					$value = $card['p75'];
					$score = 'CLS' === $metric ? number_format_i18n( $value, 3 ) : ( 'LCP' === $metric ? number_format_i18n( $value / 1000, 2 ) . ' s' : number_format_i18n( $value ) . ' ms' );
					if ( $card['samples'] < MBRPE_RUM::MIN_SAMPLES ) {
						$state = 'pending';
						$text  = __( 'Provisional', 'mbr-performance' );
					} elseif ( $value <= $thresholds[ $metric ]['good'] ) {
						$state = 'fresh';
						$text  = __( 'Good', 'mbr-performance' );
					} elseif ( $value > $thresholds[ $metric ]['poor'] ) {
						$state = 'expired';
						$text  = __( 'Poor', 'mbr-performance' );
					} else {
						$state = 'improve';
						$text  = __( 'Needs improvement', 'mbr-performance' );
					}
					?>
					<div><strong><?php echo esc_html( $metric . ' · ' . $label ); ?></strong>
						<b><?php echo esc_html( $score ); ?></b>
						<span class="mbrpe-dash-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $text ); ?></span>
						&middot; <?php echo esc_html( sprintf( _n( '%s sample', '%s samples', $card['samples'], 'mbr-performance' ), number_format_i18n( $card['samples'] ) ) ); ?>
						<?php if ( ! empty( $card['legacy'] ) ) : ?><br><?php esc_html_e( 'Includes older daily estimates', 'mbr-performance' ); ?><?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<p><a href="?page=mbr-performance&amp;tab=rum"><?php esc_html_e( 'Open RUM and Worst Offenders', 'mbr-performance' ); ?></a></p>
	</section>

	<section class="mbr-performance-section" id="mbrpe-inspector">
		<h2><?php esc_html_e( 'Cache inspector', 'mbr-performance' ); ?></h2>
		<p><?php esc_html_e( 'Check shared files on this server without requesting the page. A fresh file can still be bypassed by cookies, browser rules or other caches.', 'mbr-performance' ); ?></p>
		<form method="post" action="?page=mbr-performance&amp;tab=overview#mbrpe-inspector">
			<?php wp_nonce_field( 'mbrpe_inspect', 'mbrpe_inspect_nonce' ); ?>
			<label for="mbrpe-url"><?php esc_html_e( 'Public URL on this site', 'mbr-performance' ); ?></label>
			<div class="mbrpe-dash-actions">
				<input id="mbrpe-url" name="mbrpe_inspect" type="url" maxlength="2048" required autocomplete="off" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>" value="<?php echo esc_attr( null === $result ? home_url( '/' ) : '' ); ?>">
				<button class="button button-primary" type="submit"><?php esc_html_e( 'Inspect URL', 'mbr-performance' ); ?></button>
			</div>
		</form>
		<?php if ( $result ) : ?>
			<?php if ( isset( $result['path'] ) ) : ?><p><code><?php echo esc_html( $result['path'] ); ?></code> <?php echo esc_html( $result['query'] ?? '' ); ?></p><?php endif; ?>
			<?php if ( isset( $result['error'] ) ) : ?>
				<p class="mbrpe-dash-alert" role="alert"><?php echo esc_html( $result['error'] ); ?></p>
			<?php else : ?>
				<div class="mbrpe-dash-table" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Cache inspection results', 'mbr-performance' ); ?>">
				<table class="widefat striped">
					<thead><tr>
					<?php foreach ( array( __( 'Device', 'mbr-performance' ), __( 'On disk', 'mbr-performance' ), __( 'Age', 'mbr-performance' ), __( 'Expires', 'mbr-performance' ), __( 'HTML', 'mbr-performance' ), __( 'Gzip', 'mbr-performance' ) ) as $heading ) : ?>
						<th scope="col"><?php echo esc_html( $heading ); ?></th>
					<?php endforeach; ?>
					</tr></thead>
					<tbody>
					<?php foreach ( $result['copies'] as $copy ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $copy['device'] ); ?></th>
							<td><strong class="mbrpe-dash-<?php echo esc_attr( $copy['state'] ); ?>"><?php echo esc_html( $states[ $copy['state'] ] ); ?></strong></td>
							<td><?php echo isset( $copy['time'] ) ? esc_html( human_time_diff( $copy['time'], time() ) ) : '&mdash;'; ?></td>
							<td><?php echo isset( $copy['expires'] ) ? esc_html( $copy['expires'] ? wp_date( $format, $copy['expires'] ) : __( 'Until purged', 'mbr-performance' ) ) : '&mdash;'; ?></td>
							<td><?php echo isset( $copy['size'] ) ? esc_html( size_format( $copy['size'] ) ) : '&mdash;'; ?></td>
							<td><?php echo esc_html( $copy['gzip'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<p class="description"><?php esc_html_e( 'Missing or expired copy? Visit the page while logged out or run preloading, then inspect it again. If it stays missing, check the exclusions and response headers.', 'mbr-performance' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</section>

	<section class="mbr-performance-section" id="mbrpe-purges">
		<h2><?php esc_html_e( 'Purge history', 'mbr-performance' ); ?></h2>
		<p><?php esc_html_e( 'Latest 50 page cache purges triggered on this site since 2.5.0, newest first. Counts cover shared HTML copies only. Zero means no shared HTML was removed. Expiry sweeps and individual member resets are excluded.', 'mbr-performance' ); ?></p>
		<?php if ( $events ) : ?>
			<p class="mbrpe-purge-help"><?php esc_html_e( '“Requested by” confirms a direct request. “In call chain” means a plugin was involved, but may not have requested the purge. “Affected” names the plugin that changed.', 'mbr-performance' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $events ) : ?>
			<p><?php esc_html_e( 'No page cache purges recorded yet.', 'mbr-performance' ); ?></p>
		<?php else : ?>
			<div class="mbrpe-dash-table" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Purge history', 'mbr-performance' ); ?>">
			<table class="widefat striped">
				<thead><tr>
				<?php foreach ( array( __( 'Site time', 'mbr-performance' ), __( 'Trigger', 'mbr-performance' ), __( 'Plugin or source', 'mbr-performance' ), __( 'Scope', 'mbr-performance' ), __( 'HTML removed', 'mbr-performance' ) ) as $heading ) : ?>
					<th scope="col"><?php echo esc_html( $heading ); ?></th>
				<?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php foreach ( $events as $event ) :
					$scope = $event['path'];
					if ( 'all' === $event['scope'] ) {
						$scope = is_multisite() ? __( 'Entire network cache', 'mbr-performance' ) : __( 'Entire page cache', 'mbr-performance' );
					} elseif ( 'related' === $event['scope'] ) {
						$scope .= ' ' . sprintf( _n( '(%d URL targeted)', '(%d URLs targeted)', $event['targets'], 'mbr-performance' ), $event['targets'] );
					}
					?>
					<tr><td><?php echo esc_html( wp_date( $format, $event['time'] ) ); ?></td>
						<td><?php echo esc_html( $triggers[ $event['reason'] ] ?? $triggers['other'] ); ?></td>
						<td class="mbrpe-purge-source"><?php echo esc_html( MBRPE_Purge_Source::describe( $event ) ); ?></td>
						<td><?php echo esc_html( $scope ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $event['removed'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>
	</section>
</div>

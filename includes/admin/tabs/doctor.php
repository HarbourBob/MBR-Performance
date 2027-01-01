<?php
/** Performance Doctor 2.0. This tab never submits plugin settings. */
defined( 'ABSPATH' ) || exit;
?>
<div class="mbr-performance-tab-content mbr-performance-doctor" id="mbr-doctor">
	<div class="mbr-performance-card">
		<h2><?php esc_html_e( 'Performance Doctor 2.0', 'mbr-performance' ); ?></h2>
		<p><?php esc_html_e( 'Scan a public page, save a baseline and try one recommendation. Return here to compare the same pages after your change.', 'mbr-performance' ); ?></p>
		<label for="mbr-doctor-url"><strong><?php esc_html_e( 'Page to analyse', 'mbr-performance' ); ?></strong></label>
		<div class="mbr-doc-actions">
            <a class="button" href="?page=mbr-performance&amp;tab=server-doctor"><?php esc_html_e( 'Server Doctor', 'mbr-performance' ); ?></a>
			<input type="url" id="mbr-doctor-url" class="regular-text code" maxlength="2048" value="<?php echo esc_attr( MBRPE_Guardian::doctor_url() ); ?>">
			<button type="button" class="button button-primary" id="mbr-run-doctor"><?php esc_html_e( 'Run analysis', 'mbr-performance' ); ?></button>
			<button type="button" class="button" id="mbr-run-doctor-site"><?php esc_html_e( 'Scan key templates', 'mbr-performance' ); ?></button>
		</div>
		<p class="description"><?php esc_html_e( 'A template scan samples the home page, blog, a post, a page and WooCommerce shop and product pages where available.', 'mbr-performance' ); ?></p>
	</div>
	<div class="mbr-performance-card" id="mbr-doc-library" data-baselines="<?php echo esc_attr( wp_json_encode( MBRPE_Doctor_Baselines::listing() ) ); ?>">
		<h3><?php esc_html_e( 'Saved baselines', 'mbr-performance' ); ?> <span id="mbr-doc-count"></span></h3>
		<p id="mbr-doc-empty"><?php esc_html_e( 'Run a scan to save your first baseline. Up to ten can be shared by administrators on this site.', 'mbr-performance' ); ?></p>
		<div id="mbr-doc-saved" hidden>
			<div class="mbr-doc-actions">
				<select id="mbr-doc-select" aria-label="<?php esc_attr_e( 'Choose a baseline', 'mbr-performance' ); ?>"></select>
				<button type="button" class="button button-primary" id="mbr-doc-compare"><?php esc_html_e( 'Re-scan and compare', 'mbr-performance' ); ?></button>
				<button type="button" class="button" id="mbr-doc-delete"><?php esc_html_e( 'Delete baseline', 'mbr-performance' ); ?></button>
			</div>
			<ul id="mbr-doc-urls"></ul>
		</div>
	</div>
	<p id="mbr-doc-status" role="status" aria-live="polite"></p>
	<noscript><?php esc_html_e( 'Enable JavaScript to scan pages and compare baselines.', 'mbr-performance' ); ?></noscript>
	<div id="mbr-doctor-results" class="mbr-performance-doctor-results" tabindex="-1" hidden></div>
</div>

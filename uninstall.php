<?php
/**
 * Uninstall routine for MBR Performance.
 *
 * Runs only when the plugin is deleted from Plugins → Delete, never on
 * deactivation. Deactivation is reversible and leaves settings alone so that
 * reactivating restores the site's configuration; deletion is the point at
 * which the user has said they are finished with the plugin, so everything it
 * created goes with it.
 *
 * What this removes: the plugin's own options and network options, its two RUM
 * tables and the orphan-media staging table, its scheduled events, its
 * transients, and the cache directories it created under wp-content/uploads.
 *
 * What this deliberately does NOT remove:
 *
 *   - Original media. Nothing in the Media Library is touched.
 *   - Generated WebP and AVIF files. These are derived from the user's own
 *     images and may still be referenced by a CDN, a cached page or a backup.
 *     Deactivation already offers to clean them up through the converters'
 *     own routines, which is the right place for that decision — silently
 *     deleting thousands of image files during an uninstall would be a
 *     surprise, and an expensive one to undo.
 *   - Self-hosted font files. Same reasoning: a theme may still reference
 *     them by URL after the plugin has gone, and losing them would break the
 *     site's typography rather than merely un-optimising it.
 *   - .htaccess marker blocks. Those are removed on deactivation, which
 *     always precedes deletion.
 *
 * On multisite this runs once per site, plus the network-level options, so a
 * network with many sites is cleaned completely rather than leaving per-site
 * rows behind.
 *
 * @package MBR_Performance
 */

// Only ever reached through WordPress's uninstall mechanism.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Options this plugin owns, on a single site.
 *
 * Listed explicitly rather than matched by prefix: a LIKE 'mbrpe_%' delete
 * would also catch options belonging to any other plugin that happened to
 * share the prefix, and would silently pick up anything a future version adds
 * without a maintainer noticing.
 *
 * @return string[]
 */
function mbrpe_uninstall_option_names() {
	return array(
		'mbrpe_options',
		'mbrpe_settings_history',
		'mbrpe_purge_history',
		'mbrpe_doctor_baselines',
		'mbrpe_impact_tracker',
		'mbrpe_intelligence_updates',
		'mbrpe_guardian_config',
		'mbrpe_asset_rules',
		'mbrpe_smart_report',
        'mbrpe_command', 'mbrpe_command_brand', 'mbrpe_command_mail', 'mbrpe_command_lock',
        'mbrpe_ci_data', 'mbrpe_ci_lock', 'mbrpe_ci_prefs',
        'mbrpe_db_inventory', 'mbrpe_db_snapshots', 'mbrpe_db_monitor', 'mbrpe_db_autoload_undo',
        'mbrpe_db_quarantine', 'mbrpe_db_activity', 'mbrpe_db_lock', 'mbrpe_db_alert', 'mbrpe_db_owners',
        'mbrpe_vitals_checks',
        'mbrpe_al_index', 'mbrpe_al_restore',
        'mbrpe_server_reports', 'mbrpe_server_audit', 'mbrpe_server_window', 'mbrpe_server_cron', 'mbrpe_server_job_lock',
        'mbrpe_media_history', 'mbrpe_media_schema', 'mbrpe_media_enabled', 'mbrpe_media_pages', 'mbrpe_media_job',
        'mbrpe_media_ignore', 'mbrpe_media_config', 'mbrpe_media_lock', 'mbrpe_media_holds',
        'mbrpe_third_evidence',
        'mbrpe_third_monitor',
        'mbrpe_third_rules',
        'mbrpe_third_lock',
        'mbrpe_lab_index',
        'mbrpe_lab_lock',
        'mbrpe_audit_config',
        'mbrpe_audit_state',
        'mbrpe_audit_lock',
        'mbrpe_audit_control',
		'mbrpe_guardian_results',
		'mbrpe_guardian_lock',
		'mbrpe_version',
		'mbrpe_css_scan',
		'mbrpe_db_last_cleanup',
		'mbrpe_flush_rewrite_rules',
		'mbrpe_fonts_dir',
		'mbrpe_local_fonts',
		'mbrpe_orphan_db_version',
		'mbrpe_orphan_scan_state',
		'mbrpe_prefix_migrated',
		'mbrpe_rum_db_version',
		'mbrpe_rum_fix_baselines',
		'mbrpe_using_network_defaults',
		'mbrpe_wc_migration_notice_shown',
		'mbrpe_webp_converted_images',
		'mbrpe_webp_registry',
		'mbrpe_webp_registry_migrated',
		'mbrpe_avif_converted_images',
		'mbrpe_avif_registry',
		// 2.2.0.
		'mbrpe_object_cache_state',
		'mbrpe_carried_settings_errors',
		'mbrpe_font_metrics',
		// 2.3.0.
		'mbrpe_preload_worker_lock',
		'mbrpe_preload_state',
		'mbrpe_preload_queue',
		'mbrpe_preload_key',
		'mbrpe_preload_style',
		// 2.3.1.
		'mbrpe_rum_agg_max_id',
		'mbrpe_rum_last_agg',
		'mbrpe_rum_auto_rate',
		'mbrpe_rum_traffic_estimate',
	);
}

/**
 * Scheduled events this plugin registers.
 *
 * @return string[]
 */
function mbrpe_uninstall_cron_hooks() {
	return array(
		'mbrpe_command_digest', 'mbrpe_ci_warm', 'mbrpe_db_daily', 'mbrpe_db_expire', 'mbrpe_database_cleanup',
		'mbrpe_orphan_purge',
		'mbrpe_rum_aggregate',
		'mbrpe_audit_batch',
        'mbrpe_audit_scheduled',
        'mbrpe_guardian_scan',
		'mbrpe_guardian_weekly',
		'mbrpe_third_party_refresh',
		'mbrpe_preload_healthcheck',
	);
}

/**
 * Upload-directory caches this plugin creates.
 *
 * Generated images and downloaded fonts are deliberately absent — see the file
 * header for why.
 *
 * @return string[]
 */
function mbrpe_uninstall_cache_dirs() {
	return array(
		'mbr-performance-combine',
		'mbr-performance-min',
		'mbr-performance-usedcss',
		'mbr-performance-usedcss-b',
		'mbr-performance-fontfallback',
	);
}

/**
 * Delete a directory the plugin created, and its contents.
 *
 * Refuses to act on anything that is not inside the uploads directory, is not
 * a real directory, or is a symlink — an uninstaller is exactly the wrong
 * place to follow a link out of the tree it was asked to clean.
 *
 * @param string $dir Absolute path of the directory to remove.
 * @return void
 */
function mbrpe_uninstall_rmdir( $dir ) {
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
		return;
	}

	$base = realpath( $uploads['basedir'] );
	$real = realpath( $dir );

	if ( false === $base || false === $real || ! is_dir( $real ) || is_link( $dir ) ) {
		return;
	}
	if ( 0 !== strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $base ) ) ) ) {
		return;
	}

	// The minified-asset and font-fallback caches mirror the source tree in
	// subdirectories; walk them without following links. Every other cache is
	// one level deep.
	if ( in_array( basename( $real ), array( 'mbr-performance-min', 'mbr-performance-fontfallback' ), true ) ) {
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $item ) {
				if ( $item->isLink() ) {
					continue;
				}
				if ( $item->isDir() ) {
					@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				} else {
					wp_delete_file( $item->getPathname() );
				}
			}
		} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Leave whatever could not be read.
		}
		@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return;
	}

	// One level of files is all these caches ever contain (.css, .json, .lock,
	// index.html), so a flat pass is enough and cannot recurse anywhere
	// unexpected.
	$entries = glob( trailingslashit( $real ) . '*' );
	if ( is_array( $entries ) ) {
		foreach ( $entries as $entry ) {
			if ( is_file( $entry ) && ! is_link( $entry ) ) {
				wp_delete_file( $entry );
			}
		}
	}

	// Leaves the directory in place if anything unexpected remains, rather
	// than forcing it.
	@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A non-empty directory is a deliberate no-op here.
}

/**
 * Remove everything this plugin owns on the current site.
 *
 * @return void
 */
function mbrpe_uninstall_site() {
    global $wpdb;
    $wpdb->query( "UPDATE {$wpdb->posts} SET post_status='inherit' WHERE post_type='attachment' AND post_status='mbrpe-hold'" );
    $wpdb->delete( $wpdb->postmeta, array( 'meta_key'=>'_mbrpe_media_variant' ) );
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'mbrpe_media_preview_' ) . '%' ) );
    foreach ( array( 'mbrpe_media_tick','mbrpe_media_expire','mbrpe_media_upload','mbrpe_media_daily' ) as $hook ) { wp_unschedule_hook( $hook ); }
    delete_metadata( 'user', 0, 'mbrpe_db_backup_until_' . get_current_blog_id(), '', true );
    foreach ( array_keys( (array) get_option( 'mbrpe_db_quarantine', array() ) ) as $key ) {
        if ( preg_match( '/^[a-f0-9]{32}$/D', $key ) ) { delete_option( 'mbrpe_db_vault_' . $key ); }
    }
    foreach ( array_keys( (array) get_option( 'mbrpe_al_index', array() ) ) as $path ) {
        delete_option( 'mbrpe_al_page_' . md5( $path ) );
    }
    foreach ( array_keys( (array) get_option( 'mbrpe_lab_index', array() ) ) as $key ) {
        if ( preg_match( '/^[a-f0-9]{32}$/D', $key ) ) { delete_option( 'mbrpe_lab_test_' . $key ); }
    }
	global $wpdb;

	foreach ( mbrpe_uninstall_option_names() as $option ) {
		delete_option( $option );
	}

	foreach ( mbrpe_uninstall_cron_hooks() as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Custom tables. Table names are built from $wpdb->prefix, never from
	// user input, so they are safe to interpolate — but they still cannot be
	// passed through prepare(), which does not support identifiers.
	$tables = array(
		$wpdb->prefix . 'mbrpe_media',
        $wpdb->prefix . 'mbrpe_audit',
        $wpdb->prefix . 'mbrpe_rum_raw',
		$wpdb->prefix . 'mbrpe_rum_agg',
		$wpdb->prefix . 'mbrpe_rum_limits',
		$wpdb->prefix . 'mbr_orphan_log',
	);
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Identifier from $wpdb->prefix; DROP TABLE cannot be prepared.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}

	// Transients the plugin sets. These are prefixed consistently and are
	// throwaway by nature, so a prefix match is appropriate here in a way it
	// is not for options.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup during uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_mbrpe_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_mbrpe_' ) . '%'
		)
	);

	$uploads = wp_upload_dir();
	if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
        $media = trailingslashit( $uploads['basedir'] ) . 'mbrpe-media';
        if ( is_dir( $media ) && ! is_link( $media ) ) {
            foreach ( (array) glob( $media . '/mi-*' ) as $path ) {
                if ( is_file( $path ) && ! is_link( $path ) && preg_match( '/^mi-[a-f0-9]{32}\.(jpg|webp|avif)$/D', basename( $path ) ) ) {
                    if ( 'Windows' === PHP_OS_FAMILY && ! is_writable( $path ) ) { @chmod( $path, 0644 ); }
                    wp_delete_file( $path );
                }
            }
            @rmdir( $media );
        }
		foreach ( mbrpe_uninstall_cache_dirs() as $dirname ) {
			mbrpe_uninstall_rmdir( trailingslashit( $uploads['basedir'] ) . $dirname );
		}
	}
}

if ( is_multisite() ) {
	// Clean every site on the network, in batches, so a large network does not
	// try to hold every blog ID in memory at once.
	$offset = 0;
	$limit  = 100;

	do {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => $limit,
				'offset' => $offset,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			mbrpe_uninstall_site();
			restore_current_blog();
		}

		$offset += $limit;
	} while ( count( $site_ids ) === $limit );

	delete_site_option( 'mbrpe_network_options' );
	delete_site_option( 'mbrpe_network_version' );
	delete_site_option( 'mbrpe_allow_site_overrides' );
} else {
	mbrpe_uninstall_site();
}

// The object-cache drop-in is removed on deactivation, which always precedes
// deletion. This is a second line of defence for an install where that did
// not happen: a drop-in with no plugin behind it would go on caching with
// nothing left to switch it off. Only ever our own file.
$mbrpe_oc_dropin = WP_CONTENT_DIR . '/object-cache.php';
if ( is_file( $mbrpe_oc_dropin ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the header of a local drop-in.
	$mbrpe_oc_head = @file_get_contents( $mbrpe_oc_dropin, false, null, 0, 8192 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( is_string( $mbrpe_oc_head ) && false !== strpos( $mbrpe_oc_head, 'MBRPE_OBJECT_CACHE_VERSION' ) ) {
		wp_delete_file( $mbrpe_oc_dropin );
	}
}
if ( is_file( WP_CONTENT_DIR . '/.mbrpe-object-cache-flush' ) ) {
	wp_delete_file( WP_CONTENT_DIR . '/.mbrpe-object-cache-flush' );
}

// OPcache last-flush record. A network option on multisite (OPcache is per
// server, not per site); delete_site_option() falls back to the options table
// on a single site.
delete_site_option( 'mbrpe_opcache_last_reset' );

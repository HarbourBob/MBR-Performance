<?php
/**
 * Explicit, site-local Doctor snapshots. Never store HTML, raw recommendations,
 * visitor data, arbitrary query parameters or a copy of the site's settings.
 *
 * @since 2.6.0
 */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Doctor_Baselines {
	const OPTION = 'mbrpe_doctor_baselines';
	const LIMIT  = 10;

	public static function all() {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}

	/** Only the identifiers needed for a rescan and the measured values. */
	private static function page( $result ) {
		$s = $result['summary'];
		$i = $s['images'];
		return array(
			'url'     => $result['url'],
			'label'   => $result['label'] ?? __( 'Page', 'mbr-performance' ),
			'metrics' => array(
				'css_count' => $s['css_count'],
				'js_count'  => $s['js_count'],
				'css_bytes' => $s['css_bytes'],
				'js_bytes'  => $s['js_bytes'],
				'missing'   => $i['missing_dimensions'],
				'eager'     => $i['not_lazy'],
				'legacy'    => $i['legacy_format'],
			),
		);
	}

	/** Match by exact URL. Failed pages never contribute zeroes to the totals. */
	private static function comparison( $before, $now ) {
		$matched = array();
		$skipped = array();
		$sum     = array();
		foreach ( $before['pages'] as $old ) {
			$url = $old['url'];
			if ( ! isset( $now[ $url ] ) ) {
				$skipped[] = $url;
				continue;
			}
			$metrics = array();
			foreach ( $old['metrics'] as $key => $value ) {
				$after = $now[ $url ]['metrics'][ $key ];
				$metrics[ $key ] = array( $value, $after );
				if ( ! isset( $sum[ $key ] ) ) {
					$sum[ $key ] = array( 0, 0 );
				}
				$sum[ $key ][0] += $value;
				$sum[ $key ][1] += $after;
			}
			$matched[] = array( 'url' => $url, 'metrics' => $metrics );
		}
		return array(
			'name'    => $before['name'],
			'date'    => self::date( $before ),
			'pages'   => $matched,
			'skipped' => $skipped,
			'totals'  => $sum,
		);
	}

	/** A short-lived, per-user receipt prevents saving edited client-side figures. */
	public static function prepare( $result, $before = null ) {
		$site  = isset( $result['templates'] );
		$rows  = $site ? $result['templates'] : array( $result );
		$pages = array();
		$safe  = true;
		foreach ( $rows as $row ) {
			if ( empty( $row['ok'] ) ) {
				continue;
			}
			$url = $row['url'];
			$pages[ $url ] = self::page( $row );
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			// Support plain WordPress permalinks without retaining tokens or search terms.
			if ( null !== $query && false !== $query && ! preg_match( '/^(?:p|page_id|attachment_id)=[0-9]+$/D', $query ) ) {
				$safe = false;
			}
		}
		if ( ! $pages ) {
			wp_send_json_error( array( 'message' => __( 'No pages could be analysed. Check the public URLs and loopback access, then try again. Saved baselines are unchanged.', 'mbr-performance' ) ) );
		}
		if ( $before ) {
			$result['comparison'] = self::comparison( $before, $pages );
		}
		if ( count( $rows ) !== count( $pages ) ) {
			$result['save_notice'] = __( 'Only complete scans can be saved. Check the failed or duplicate URLs and scan again.', 'mbr-performance' );
		} elseif ( ! $safe ) {
			$result['save_notice'] = __( 'To save a baseline, remove query parameters. Numeric WordPress post, page and attachment permalinks are supported.', 'mbr-performance' );
		} else {
			$id = wp_generate_uuid4();
			$snapshot = array(
				'time'  => time(),
				'site'  => $site,
				'pages' => array_values( $pages ),
			);
			if ( set_transient( self::key( $id ), $snapshot, 30 * MINUTE_IN_SECONDS ) ) {
				$result['receipt'] = $id;
			} else {
				$result['save_notice'] = __( 'Could not hold this scan for saving. Check the site cache and database.', 'mbr-performance' );
			}
		}
		return $result;
	}

	private static function key( $id ) {
		return 'mbrpe_doc_' . get_current_blog_id() . '_' . get_current_user_id() . '_' . $id;
	}

	private static function date( $row ) {
		return wp_date( get_option( 'date_format', 'Y-m-d' ) . ' H:i', $row['time'] );
	}

	public static function listing() {
		$list = array();
		foreach ( self::all() as $id => $row ) {
			$list[] = array(
				'id'   => $id,
				'name' => $row['name'],
				'date' => self::date( $row ),
				'urls' => array_column( $row['pages'], 'url' ),
			);
		}
		return $list;
	}

	public static function ajax_manage() {
		check_ajax_referer( 'mbrpe_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'mbr-performance' ) ) );
		}
		$id = isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$op = $_POST['operation'] ?? '';
		$rows = self::all();
		if ( 'save' === $op ) {
			$row  = get_transient( self::key( $id ) );
			$name = isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '';
			if ( ! $row || isset( $rows[ $id ] ) ) {
				wp_send_json_error( array( 'message' => __( 'This scan has expired or was already saved. Run another scan.', 'mbr-performance' ) ) );
			}
			if ( '' === $name || $name !== wp_html_excerpt( $name, 80 ) ) {
				wp_send_json_error( array( 'message' => __( 'Give the baseline a name of up to 80 characters.', 'mbr-performance' ) ) );
			}
			if ( count( $rows ) >= self::LIMIT ) {
				wp_send_json_error( array( 'message' => __( 'Ten baselines are saved. Delete one before saving another.', 'mbr-performance' ) ) );
			}
			$row['name'] = $name;
			$rows = array( $id => $row ) + $rows;
		} elseif ( 'delete' === $op && isset( $rows[ $id ] ) ) {
			unset( $rows[ $id ] );
		} else {
			wp_send_json_error( array( 'message' => __( 'Baseline unavailable. Reload Doctor to refresh the list.', 'mbr-performance' ) ) );
		}
		if ( ! update_option( self::OPTION, $rows, false ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not update the baselines. Reload Doctor and try again.', 'mbr-performance' ) ) );
		}
		if ( 'save' === $op ) {
			delete_transient( self::key( $id ) );
		}
		wp_send_json_success( array( 'baselines' => self::listing() ) );
	}
}


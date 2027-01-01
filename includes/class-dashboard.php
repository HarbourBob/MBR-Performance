<?php
/**
 * Admin overview and read-only inspection of shared page copies.
 *
 * @since 2.5.0
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MBRPE_Dashboard {
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot view this dashboard.', 'mbr-performance' ) );
		}

		$result = null;
		if ( isset( $_POST['mbrpe_inspect'] ) ) {
			check_admin_referer( 'mbrpe_inspect', 'mbrpe_inspect_nonce' );
			$url    = is_string( $_POST['mbrpe_inspect'] ) ? trim( wp_unslash( $_POST['mbrpe_inspect'] ) ) : '';
			$result = self::inspect( $url, MBRPE_Page_Cache_Dropin::build_config() );
		}

		$enabled = MBRPE_Page_Cache::is_enabled();
		$method  = __( 'Off', 'mbr-performance' );
		$alerts  = array();
		if ( $enabled ) {
			if ( MBRPE_Page_Cache_Rules::are_installed() ) {
				$method = __( 'Static rules', 'mbr-performance' );
			} elseif ( MBRPE_Page_Cache_Dropin::is_active() ) {
				$method = __( 'PHP drop-in', 'mbr-performance' );
			} else {
				$method   = __( 'WordPress fallback', 'mbr-performance' );
				$alerts[] = __( 'WordPress loads on cache hits. Check the drop-in on the Cache tab for faster serving.', 'mbr-performance' );
			}
			if ( is_dir( MBRPE_Page_Cache::cache_dir() ) && ! wp_is_writable( MBRPE_Page_Cache::cache_dir() ) ) {
				$alerts[] = __( 'MBR cannot write to the page cache directory. Check its permissions.', 'mbr-performance' );
			}
		} elseif ( MBRPE_Page_Cache::competing_cache() ) {
			$alerts[] = __( 'Another page cache is active. MBR page caching is paused.', 'mbr-performance' );
		}
		$stats   = MBRPE_Page_Cache::stats();
		$preload = MBRPE_Page_Cache_Preload::status();
		$connected = MBRPE_Object_Cache::is_connected();
		if ( $connected ) {
			$connection = __( 'Memcached connected', 'mbr-performance' );
		} elseif ( wp_using_ext_object_cache() ) {
			$connection = __( 'External drop-in loaded', 'mbr-performance' );
		} else {
			$connection = __( 'Off', 'mbr-performance' );
		}

		$rum        = mbrpe()->get_options( 'rum' );
		$cards      = ! empty( $rum['enabled'] ) ? MBRPE_RUM::scorecard() : array();
		$thresholds = MBRPE_RUM::thresholds();
		$events     = MBRPE_Page_Cache_Purge::history();
		$triggers   = MBRPE_Page_Cache_Purge::triggers();
		$signals    = MBRPE_Intelligence::alerts( MBRPE_Impact_Tracker::entries(), $events, $cards, ! empty( $rum['enabled'] ) );
		require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/dashboard.php';
	}

	/** Check an anonymous URL without an HTTP request or a change to the live request. */
	public static function inspect( $url, $config, $fingerprint_limit = 0 ) {
		$invalid = array( 'error' => __( 'Enter a full URL under this site’s home address, without credentials or a fragment.', 'mbr-performance' ) );
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return $invalid;
		}
		$home  = wp_parse_url( home_url( '/' ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| strtolower( $parts['scheme'] ) !== $home['scheme'] || strtolower( $parts['host'] ) !== strtolower( $home['host'] )
			|| ( $parts['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
			return $invalid;
		}
		$raw     = $parts['path'] ?? '/';
		$decoded = rawurldecode( $raw );
		$base    = rtrim( rawurldecode( $home['path'] ?? '/' ), '/' ) . '/';
		$path    = MBRPE_Page_Cache::normalise_path( $raw );
		if ( false === $path || 0 !== strpos( $decoded . '/', $base ) || preg_match( '#/(?:\.|__h)(?:/|$)|//#i', $decoded ) ) {
			return $invalid;
		}

		$host = strtolower( $home['host'] ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9.-]*(?::[0-9]{1,5})?$/', $host ) || false !== strpos( $host, '..' ) ) {
			return $invalid;
		}
		$result = array( 'path' => $raw );
		if ( empty( $config['enabled'] ) ) {
			return $result + array( 'error' => __( 'MBR page caching is off or paused. Check Cache settings.', 'mbr-performance' ) );
		}
		if ( ! empty( $config['hosts'] ) && ! in_array( $host, $config['hosts'], true ) ) {
			return $result + array( 'error' => __( 'This host is outside the cache allowlist.', 'mbr-performance' ) );
		}
		if ( ! MBRPE_Page_Cache::path_is_canonical( $path, $config ) ) {
			return $result + array( 'error' => __( 'Bypassed. Use the site’s permalink format for the trailing slash.', 'mbr-performance' ) );
		}
		if ( MBRPE_Page_Cache::path_is_excluded( $path, $config ) ) {
			return $result + array( 'error' => __( 'Bypassed by a URL exclusion. Review excluded paths on the Cache tab.', 'mbr-performance' ) );
		}
		$query = $parts['query'] ?? '';
		$key   = MBRPE_Page_Cache::query_key_for( $query, $config );
		if ( false === $key ) {
			return $result + array( 'error' => __( 'Bypassed. The query parameters are outside your cache rules.', 'mbr-performance' ) );
		}

		$result['query'] = '' === $query ? '' : ( '' === $key ? __( 'Tracking parameters ignored. Using the base copy.', 'mbr-performance' ) : __( 'Checking the matching query variant.', 'mbr-performance' ) );
		$scheme = in_array( $config['scheme'] ?? '', array( 'http', 'https' ), true ) ? $config['scheme'] : $home['scheme'];
		$root   = MBRPE_Page_Cache::cache_dir();
		$ttl    = (int) $config['ttl'];
		$types  = array( '' => __( 'All devices', 'mbr-performance' ) );
		if ( ! empty( $config['vary_mobile'] ) ) {
			$types = array( '' => __( 'Desktop', 'mbr-performance' ), '-mobile' => __( 'Mobile', 'mbr-performance' ) );
		}
		foreach ( $types as $suffix => $label ) {
			$file = MBRPE_Page_Cache::shared_file_path( $root, $scheme, $host, $path, $key, '-mobile' === $suffix );
			$info = self::metadata( $root, $file );
			$row  = array( 'device' => $label, 'state' => 'missing' );
			if ( $info ) {
				$expires = $ttl > 0 ? $info['mtime'] + $ttl : 0;
				$row['state']   = $expires && $expires < time() ? 'expired' : 'fresh';
				$row['size']    = $info['size'];
				$row['time']    = $info['mtime'];
				$row['expires'] = $expires;
				// Only the anonymous Inspector asks for a bounded fingerprint. Never
				// read a member copy, a mobile variant or a path rejected by metadata().
				if ( $fingerprint_limit > 0 && '' === $suffix && 'fresh' === $row['state']
					&& $info['size'] > 0 && $info['size'] <= $fingerprint_limit ) {
					$html = @file_get_contents( $file, false, null, 0, $info['size'] + 1 );
					if ( false !== $html && strlen( $html ) === $info['size'] ) {
						$row['digest'] = hash( 'sha256', $html );
					}
				}
			}
			$gzip = self::metadata( $root, $file . '.gz' );
			$row['gzip'] = $gzip ? size_format( $gzip['size'] ) : __( 'Missing', 'mbr-performance' );
			if ( empty( $config['gzip'] ) ) {
				$row['gzip'] = __( 'Off', 'mbr-performance' );
			}
			$result['copies'][] = $row;
		}
		return $result;
	}

	/** Never follow a variant or parent link outside its expected location. */
	private static function metadata( $root, $file ) {
		$file = wp_normalize_path( $file );
		$root = wp_normalize_path( $root );
		$base = realpath( $root );
		$real = realpath( $file );
		if ( ! $base || ! $real || wp_normalize_path( $real ) !== wp_normalize_path( $base ) . preg_replace( '#/+#', '/', substr( $file, strlen( $root ) ) ) || ! is_file( $real ) || ! is_readable( $real ) ) {
			return false;
		}
		// The cache can be purged concurrently.
		return @stat( $real );
	}
}

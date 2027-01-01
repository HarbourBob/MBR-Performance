<?php
/** Local evidence for page cache purges. No request parameters or stack frames are retained. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Purge_Source {
	const MAX_TARGETS = 10;

	/** Only a plugin directory or single-file plugin identifier can enter the log. */
	private static function identifier( $value ) {
		return is_string( $value ) && preg_match( '/^[a-z0-9_-][a-z0-9_.-]{0,119}$/iD', $value ) ? $value : '';
	}

	private static function target( $file ) {
		if ( ! is_string( $file ) || ! preg_match( '~^(?:[a-z0-9_-][a-z0-9_.-]{0,119}/)?[a-z0-9_-][a-z0-9_.-]{0,115}\.php$~iD', $file ) ) {
			return '';
		}
		return $file;
	}

	private static function inside( $file, $root ) {
		return '\\' === DIRECTORY_SEPARATOR
			? 0 === strncasecmp( $file, $root, strlen( $root ) )
			: 0 === strpos( $file, $root );
	}

	/** Called once per history entry, including grouped content changes. */
	public static function capture( $reason, $targets = array() ) {
		$source = array( 'kind' => 'unknown' );
		$valid  = array();
		foreach ( $targets as $file ) {
			$id = self::target( $file );
			if ( $id ) {
				$valid[ $id ] = true;
			}
		}
		if ( $valid ) {
			$source['affected'] = array_slice( array_keys( $valid ), 0, self::MAX_TARGETS );
			$source['extra']    = max( 0, count( $valid ) - self::MAX_TARGETS );
		}

		// Ignore the cache implementation itself. For an indirect trigger (e.g.
		// wp_update_post) a frame shows involvement, not proof of responsibility.
		$roots = array();
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots['mu'] = rtrim( wp_normalize_path( WPMU_PLUGIN_DIR ), '/' ) . '/';
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots['plugin'] = rtrim( wp_normalize_path( WP_PLUGIN_DIR ), '/' ) . '/';
		}
		$own = wp_normalize_path( MBRPE_PLUGIN_DIR );
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 32 ) as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = wp_normalize_path( $frame['file'] );
			if ( self::inside( $file, $own ) ) {
				continue;
			}
			foreach ( $roots as $type => $root ) {
				if ( ! self::inside( $file, $root ) ) {
					continue;
				}
				$id = self::identifier( explode( '/', substr( $file, strlen( $root ) ), 2 )[0] );
				if ( ! $id ) {
					return $source;
				}
				$direct = 'MBRPE_Page_Cache_Purge' === ( $frame['class'] ?? '' )
					&& in_array( $frame['function'] ?? '', array( 'purge_all', 'purge_url', 'purge_post', 'purge_front' ), true );
				$source['kind'] = $direct ? 'direct' : 'trace';
				$source['id']   = $id;
				$source['mu']   = 'mu' === $type;
				return $source;
			}
		}

		if ( in_array( $reason, array( 'admin', 'toolbar' ), true ) ) {
			$source['kind'] = 'manual';
		} elseif ( in_array( $reason, array( 'settings-saved', 'fonts-changed', 'fonts-measured', 'combine-cleared', 'upgrade', 'deactivation', 'generated', 'media', 'third-party' ), true ) ) {
			$source['kind'] = 'mbr';
		}
		return $source;
	}

	/** Resolve names on report screens only. Never load a plugin file from logged data. */
	private static function name( $id, $mu = false ) {
		static $names = array();
		$key = $mu ? 'mu' : 'plugins';
		if ( ! isset( $names[ $key ] ) ) {
			$names[ $key ] = array();
			$reader = $mu ? 'get_mu_plugins' : 'get_plugins';
			if ( ! function_exists( $reader ) && is_admin() && is_file( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$files = function_exists( $reader ) ? $reader() : array();
			foreach ( $files as $file => $info ) {
				$label = wp_html_excerpt( wp_strip_all_tags( $info['Name'] ?? '' ), 90, '…' );
				$names[ $key ][ $file ] = $label;
				if ( false !== strpos( $file, '/' ) ) {
					$folder = explode( '/', $file, 2 )[0];
					// A shared directory alone cannot identify one of multiple entries.
					$names[ $key ][ $folder ] = isset( $names[ $key ][ $folder ] ) ? '' : $label;
				}
			}
		}
		$name = $names[ $key ][ $id ] ?? '';
		return $name ?: explode( '/', $id, 2 )[0];
	}

	/** Affected plugins are intentionally excluded from caller counts. */
	public static function caller( $source ) {
		$id = self::identifier( $source['id'] ?? '' );
		if ( ! $id || ! in_array( $source['kind'] ?? '', array( 'direct', 'trace' ), true ) ) {
			return '';
		}
		$mu = ! empty( $source['mu'] );
		return self::name( $id, $mu ) . ( $mu ? __( ' (must-use)', 'mbr-performance' ) : '' );
	}

	public static function describe( $event ) {
		$source = $event['source'] ?? null;
		if ( ! is_array( $source ) ) {
			return __( 'Not recorded', 'mbr-performance' );
		}
		$parts = array();
		$name  = self::caller( $source );
		if ( $name ) {
			$parts[] = sprintf( 'direct' === $source['kind'] ? __( 'Requested by %s', 'mbr-performance' ) : __( 'In call chain · %s', 'mbr-performance' ), $name );
		} elseif ( 'manual' === ( $source['kind'] ?? '' ) ) {
			$parts[] = __( 'Manual action', 'mbr-performance' );
		} elseif ( 'mbr' === ( $source['kind'] ?? '' ) ) {
			$parts[] = 'MBR Performance';
		}
		$targets = array();
		foreach ( (array) ( $source['affected'] ?? array() ) as $file ) {
			if ( self::target( $file ) ) {
				$targets[] = self::name( $file );
			}
		}
		if ( $targets ) {
			$extra = empty( $source['extra'] ) ? '' : sprintf( __( ' and %d more', 'mbr-performance' ), (int) $source['extra'] );
			$parts[] = sprintf( __( 'Affected · %s', 'mbr-performance' ), implode( ', ', $targets ) . $extra );
		}
		return $parts ? implode( ' · ', $parts ) : __( 'No plugin identified', 'mbr-performance' );
	}
}

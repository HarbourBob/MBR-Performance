<?php
/** Site-local database inventory. No option or metadata contents in reports. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_DB_Audit {
    const CORE = 'WordPress';
    const OTHER = 'Unattributed';
    const ALIASES = array(
        'mbrpe'=>'mbr-performance', 'mbr_performance'=>'mbr-performance', 'wc'=>'woocommerce',
        'woocommerce'=>'woocommerce', 'elementor'=>'elementor', 'elementor_pro'=>'elementor-pro',
        'rank_math'=>'seo-by-rank-math', 'yoast'=>'wordpress-seo', 'wpseo'=>'wordpress-seo',
        'wpcf7'=>'contact-form-7', 'wpforms'=>'wpforms-lite', 'wordfence'=>'wordfence',
        'redirection'=>'redirection', 'jetpack'=>'jetpack', 'litespeed'=>'litespeed-cache',
        'wp_rocket'=>'wp-rocket', 'mailpoet'=>'mailpoet', 'edd'=>'easy-digital-downloads',
    );

    public static function sqlite() {
        return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
    }

    public static function autoloads() {
        $values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes','on','auto','auto-on' );
        return $values ?: array( 'yes' );
    }

    public static function directory( $remember = false ) {
        if ( ! function_exists( 'get_plugins' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
        $active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
        $seen = (array) get_option( 'mbrpe_db_owners', array() );
        $plugins = array();
        foreach ( get_plugins() as $file => $plugin ) {
            $slug = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file );
            if ( ! preg_match( '/^[a-z0-9_-]{2,90}$/iD', $slug ) ) { continue; }
            $seen[ $slug ] = substr( wp_strip_all_tags( $plugin['Name'] ), 0, 100 );
            $plugins[ $slug ] = array( 'label'=>$seen[ $slug ], 'status'=>in_array( $file, $active, true ) ? 'Active' : 'Inactive' );
        }
        if ( $remember ) { update_option( 'mbrpe_db_owners', array_slice( $seen, -400, null, true ), false ); }
        $prefixes = self::ALIASES;
        foreach ( array_unique( array_merge( array_values( self::ALIASES ), array_keys( $seen ) ) ) as $slug ) {
            if ( ! isset( $plugins[ $slug ] ) ) {
                $plugins[ $slug ] = array( 'label'=>$seen[ $slug ] ?? $slug, 'status'=>isset( $seen[ $slug ] ) ? 'Previously installed' : 'Not detected' );
            }
            if ( strlen( $slug ) >= 4 ) { $prefixes[ str_replace( '-', '_', strtolower( $slug ) ) ] = $slug; }
        }
        return compact( 'plugins', 'prefixes' );
    }

    public static function owner( $key, $directory ) {
        $key = str_replace( '-', '_', strtolower( ltrim( $key, '_' ) ) );
        if ( preg_match( '/^(actionscheduler|action_scheduler)_/', $key ) ) { return 'Shared · Action Scheduler'; }
        if ( preg_match( '/^(siteurl|home|blogname|blogdescription|admin_email|active_plugins|cron|rewrite_rules|stylesheet|template|sidebars_widgets|permalink_structure|default_role|timezone_string|upload_path|uninstall_plugins|wp_user_roles)$/', $key ) ) { return self::CORE; }
        if ( preg_match( '/^(transient_|site_transient_|widget_|theme_mods_|wp_attachment_|edit_lock|edit_last)/', $key ) ) { return 'WordPress / shared'; }
        if ( preg_match( '/^(order_|billing_|shipping_|customer_|payment_)/', $key ) ) { return 'Commerce / shared'; }
        // Check the longest matching prefix first, ending at a separator.
        $parts = explode( '_', $key );
        while ( $parts ) {
            $match = implode( '_', $parts );
            if ( isset( $directory['prefixes'][ $match ] ) ) { return $directory['prefixes'][ $match ]; }
            array_pop( $parts );
        }
        return self::OTHER;
    }

    public static function sensitive( $key ) {
        return ! preg_match( '/^[a-zA-Z0-9_.:-]{2,150}$/D', $key )
            || preg_match( '/token|secret|password|session|api.?key|credential|customer|woocommerce|elementor/i', $key )
            || preg_match( '~(?:^|[_.:-])(?:wp|wc|woocommerce|woo|edd|cart|session|order|customer|billing|shipping|payment|paypal|stripe|user|users|role|password|pass|secret|auth|token|key|api|private|nonce|license|licence|salt|cookie|login|admin|account|capabilities|email|address|phone|security|credential|avatar|elementor|mbrpe|backup|smtp|cron|action_scheduler|actionscheduler|transient|siteurl|home|theme|widget)(?:[_.:-]|$)|[a-f0-9]{24,}~i', $key );
    }

    public static function can_toggle( $key, $directory ) {
        $owner = self::owner( $key, $directory );
        return ! self::sensitive( $key ) && self::display_key( $key ) === $key && isset( $directory['plugins'][ $owner ] )
            && ! in_array( $owner, array( 'elementor','elementor-pro','woocommerce','mbr-performance','easy-digital-downloads','wordfence' ), true );
    }

    private static function account( &$owners, $dir, $owner, $type, $n, $bytes, $name ) {
        if ( ! isset( $owners[ $owner ] ) ) {
            $owners[ $owner ] = ( $dir['plugins'][ $owner ] ?? array( 'label'=>$owner,'status'=>'Shared or unknown' ) )
                + array( 'id'=>$owner, 'tables'=>0,'options'=>0,'metadata'=>0,'bytes'=>0,'examples'=>array() );
        }
        $o = &$owners[ $owner ];
        $o[ $type ] += (int) $n;
        // Core table sizes include the shared options and metadata rows already.
        if ( self::CORE !== $owner || 'tables' === $type ) { $o['bytes'] += $bytes; }
        if ( count( $o['examples'][ $type ] ?? array() ) < 12 ) {
            $o['examples'][ $type ][] = array( 'name'=>$name, 'bytes'=>$bytes, 'n'=>(int) $n );
        }
    }

    /** Never inspect rows in arbitrary plugin tables. Unknown sizes remain unavailable. */
    public static function tables() {
        global $wpdb;
        $prefix = $wpdb->prefix;
        if ( ! $prefix ) { return array(); }
        $site = $wpdb->tables( 'blog' );
        $all = $wpdb->tables( 'all' );
        $status = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $prefix ) . '%' ), ARRAY_A );
        if ( ! $status ) {
            $names = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
            $status = array_map( static function ( $name ) { return array( 'Name'=>$name ); }, (array) $names );
        }
        $tables = array();
        foreach ( (array) $status as $row ) {
            $name = $row['Name'] ?? '';
            if ( 0 !== strpos( $name, $prefix ) ) { continue; }
            $short = substr( $name, strlen( $prefix ) );
            if ( ! preg_match( '/^[a-z0-9_-]+$/iD', $short ) ) { continue; }
            if ( is_multisite() && ( preg_match( '/^\d+_/', $short ) ||
                ( ! in_array( $name, $site, true ) && ( in_array( $name, $all, true ) || is_main_site() ) ) ) ) { continue; }
            $bytes = ! self::sqlite() && isset( $row['Data_length'], $row['Index_length'] )
                ? (int) $row['Data_length'] + (int) $row['Index_length'] : null;
            $tables[] = array( 'name'=>$short, 'bytes'=>$bytes, 'core'=>in_array( $name, $all, true ) );
        }
        usort( $tables, static function( $a,$b ){ return $b['bytes'] <=> $a['bytes']; } );
        return $tables;
    }

    public static function score( $auto, $orphans, $expired, $growth ) {
        $autoload = max( 0, 100 - (int) floor( $auto / 65536 ) * 4 );
        $health = 100 - min( 40, 100 - $autoload ) - min( 25, (int) ceil( $orphans / 20 ) )
            - min( 15, (int) ceil( $expired / 50 ) ) - ( $growth ? 20 : 0 );
        return array( 'health'=>$health, 'autoload'=>$autoload );
    }

    public static function scan() {
        global $wpdb;
        $dir = self::directory( true );
        $owners = $logs = $warnings = $autoload = $missing = array();
        $tables = self::tables();
        $total = $tables ? 0 : null;
        foreach ( $tables as &$table ) {
            $table['owner'] = $table['core'] ? self::CORE : self::owner( $table['name'], $dir );
            $size = $table['bytes'];
            if ( null === $size ) { $total = null; }
            elseif ( null !== $total ) { $total += $size; }
            self::account( $owners, $dir, $table['owner'], 'tables', 1, $size, $table['name'] );
            if ( preg_match( '/(?:^|_)(log|logs|events|history|stats|analytics|actions)(?:_|$)/i', $table['name'] ) ) { $logs[] = $table; }
        }
        unset( $table );
        if ( null === $total ) { $warnings[] = 'The database driver did not report complete physical table sizes. Growth alerts need measured totals.'; }
        $values = self::autoloads();
        $where = implode( ',', array_fill( 0, count( $values ), '%s' ) );
        $auto = $wpdb->get_row( $wpdb->prepare(
            "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS bytes FROM {$wpdb->options} WHERE autoload IN ($where)", $values
        ), ARRAY_A );
        MBRPE_DB_Manager::check( $auto && ! $wpdb->last_error, 'Cannot read WordPress options.' );
        $auto = array_map( 'intval', $auto );
        $sql = "SELECT option_id, option_name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options}";
        $order = ' ORDER BY bytes DESC, option_id ASC';
        $rows = $wpdb->get_results( $sql . $order . ' LIMIT 5001', ARRAY_A );
        MBRPE_DB_Manager::check( ! $wpdb->last_error, 'Could not inspect options.' );
        if ( count( $rows ) > 5000 ) { $warnings[] = 'Ownership estimates cover the largest 5,000 options.'; }
        foreach ( array_slice( $rows, 0, 5000 ) as $row ) {
            $name = $row['option_name'];
            self::account( $owners, $dir, self::owner( $name, $dir ), 'options', 1, (int) $row['bytes'], self::display_key( $name ) );
        }
        $largest = $wpdb->get_results( $wpdb->prepare( $sql . " WHERE autoload IN ($where)" . $order . ' LIMIT 200', $values ), ARRAY_A );
        foreach ( (array) $largest as $row ) {
            $name = $row['option_name'];
            $owner = self::owner( $name, $dir );
            $allowed = self::can_toggle( $name, $dir ) && $row['bytes'] <= 1048576;
            $autoload[] = array( 'id'=>(int) $row['option_id'], 'name'=>self::display_key( $name ), 'bytes'=>(int) $row['bytes'],
                'owner'=>$owner,'allowed'=>$allowed,'signature'=>self::signature( $row ) );
        }
        foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
            $meta = $wpdb->get_results( "SELECT meta_key, COUNT(*) AS n, SUM(weight) AS bytes
                FROM (SELECT meta_key,LENGTH(meta_value) AS weight FROM {$table} ORDER BY meta_id DESC LIMIT 5000) sampled
                GROUP BY meta_key ORDER BY bytes DESC", ARRAY_A );
            if ( $wpdb->last_error ) { $warnings[] = 'Metadata sampling was incomplete.'; }
            foreach ( (array) $meta as $row ) {
                $name = (string) $row['meta_key'];
                self::account( $owners, $dir, self::owner( $name, $dir ), 'metadata', $row['n'], (int) $row['bytes'], self::display_key( $name ) );
            }
        }
        foreach ( $owners as $o ) {
            if ( in_array( $o['status'], array( 'Previously installed','Not detected','Inactive' ), true ) ) { $missing[] = $o['id']; }
        }
        uasort( $owners, static function( $a,$b ){ return $b['bytes'] <=> $a['bytes']; } );
        $queue = MBRPE_DB_Recovery::candidates();
        $keep = (int) ( mbrpe()->get_options( 'database' )['keep_revisions'] ?? 5 );
        $revisions = $keep > 0 ? $wpdb->get_var( $wpdb->prepare(
            "SELECT SUM(n - %d) FROM (SELECT COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type='revision' GROUP BY post_parent HAVING COUNT(*) > %d) revisions", $keep, $keep
        ) ) : 0;
        $hooks = array();
        foreach ( MBRPE_Server_Cron::inventory()['rows'] as $event ) {
            if ( $event['missing'] ) { $hooks[] = $event['hook']; }
        }
        $hooks = array_values( array_unique( $hooks ) );
        $time = time();
        $revisions = (int) $revisions;
        return compact( 'time','total','tables','auto','autoload','owners','missing','logs','hooks','queue','revisions','keep','warnings' );
    }

    public static function signature( $row ) {
        return hash( 'sha256', implode( '|', array( $row['option_id'], $row['option_name'], $row['autoload'], $row['bytes'] ) ) );
    }

    private static function display_key( $name ) {
        return preg_match( '/^[a-zA-Z0-9_.:-]{1,110}$/D', $name ) && ! preg_match( '/token|secret|password|session|api.?key|credential|[a-f0-9]{24,}/i', $name )
            ? $name : 'Private key name';
    }
}


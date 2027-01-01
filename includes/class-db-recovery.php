<?php
/** Exact-row maintenance. The browser supplies identifiers, never SQL, record values or table names. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_DB_Recovery {
    const INDEX = 'mbrpe_db_quarantine';
    const UNDO = 'mbrpe_db_autoload_undo';
    const LIMIT = 25;
    const MAX_BYTES = 524288;

    private static function sources() {
        global $wpdb;
        return array(
            'post'=>array( $wpdb->postmeta, 'post_id', $wpdb->posts, 'ID' ),
            'term'=>array( $wpdb->termmeta, 'term_id', $wpdb->terms, 'term_id' ),
            'comment'=>array( $wpdb->commentmeta, 'comment_id', $wpdb->comments, 'comment_ID' ),
        );
    }

    private static function check( $ok, $message ) {
        MBRPE_DB_Manager::check( $ok, $message );
    }

    /** List a bounded set without reading values. A missing plugin never makes a row eligible. */
    public static function candidates() {
        global $wpdb;
        $items = $counts = array();
        $bytes = 0;
        foreach ( self::sources() as $kind => $src ) {
            list( $table,$fk,$parent,$pk ) = $src;
            $from = "FROM {$table} m LEFT JOIN {$parent} p ON p.{$pk}=m.{$fk} WHERE p.{$pk} IS NULL AND m.{$fk}>0";
            $counts[ $kind ] = $wpdb->get_var( "SELECT COUNT(*) {$from}" );
            self::check( ! $wpdb->last_error, 'The database could not check metadata parents.' );
            $rows = $wpdb->get_results( "SELECT m.meta_id AS id,m.{$fk} AS parent,m.meta_key AS name,LENGTH(m.meta_value) AS bytes
                {$from} AND m.meta_value IS NOT NULL ORDER BY m.meta_id ASC LIMIT 250", ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $name = (string) $row['name'];
                if ( self::protected_meta( $name ) || $row['bytes'] > 131072 ) { continue; }
                $row['kind'] = $kind;
                $items[ $kind . '-' . $row['id'] ] = $row;
                $bytes += (int) $row['bytes'];
            }
        }
        $like = $wpdb->esc_like( '_transient_timeout_' ) . '%';
        $where = $wpdb->prepare( "option_name LIKE %s AND option_value REGEXP '^[0-9]{1,12}$' AND option_value + 0 < %d", $like, time() );
        $counts['expired'] = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE {$where}" );
        self::check( ! $wpdb->last_error, 'Could not inspect transient dates.' );
        if ( ! wp_using_ext_object_cache() ) {
            $timeouts = $wpdb->get_results( "SELECT option_id,option_name FROM {$wpdb->options} WHERE {$where} ORDER BY option_id LIMIT 250", ARRAY_A );
            $map = array();
            foreach ( (array) $timeouts as $timeout ) {
                $name = substr( $timeout['option_name'], strlen( '_transient_timeout_' ) );
                if ( ! MBRPE_DB_Audit::sensitive( $name ) && 0 !== strpos( $name, 'timeout_' ) ) {
                    $map[ '_transient_' . $name ] = $timeout['option_id'];
                }
            }
            if ( $map ) {
                $slots = implode( ',', array_fill( 0, count( $map ), '%s' ) );
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name IN ({$slots})", array_keys( $map )
                ), ARRAY_A );
                foreach ( (array) $rows as $row ) {
                    if ( ! isset( $map[ $row['option_name'] ] ) || $row['bytes'] > 131072 ) { continue; }
                    $id = $map[ $row['option_name'] ];
                    $items[ 'expired-' . $id ] = array( 'kind'=>'expired', 'id'=>$id, 'name'=>substr( $row['option_name'], 11 ), 'bytes'=>$row['bytes'] );
                    $bytes += (int) $row['bytes'];
                }
            }
        }
        return array( 'counts'=>array_map( 'intval', $counts ), 'items'=>$items, 'bytes'=>$bytes, 'external'=>wp_using_ext_object_cache() );
    }

    private static function protected_meta( $name ) {
        return MBRPE_DB_Audit::sensitive( $name ) || '_' === substr( $name, 0, 1 )
            || preg_match( '/woo|elementor|checkout|payment|customer|address|invoice|order|personal|layout|shipping|credit|billing|stripe|paypal|subscription|member|contact|password|secret|session|phone|email/i', $name );
    }

    private static function begin( $items ) {
        global $wpdb;
        $tables = array();
        foreach ( $items as $item ) {
            if ( 'expired' === $item['kind'] ) { $tables[] = $wpdb->options; }
            else {
                list( $table,,$parent ) = self::sources()[ $item['kind'] ];
                $tables[] = $table;
                $tables[] = $parent;
            }
        }
        if ( ! MBRPE_DB_Audit::sqlite() ) {
            foreach ( array_unique( $tables ) as $table ) {
                $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
                self::check( 'innodb' === strtolower( $status['Engine'] ?? '' ), 'Recovery requires transactional InnoDB tables. No change made.' );
            }
        }
        self::check( false !== $wpdb->query( 'START TRANSACTION' ), 'Could not start a transaction.' );
    }

    private static function locking() {
        return MBRPE_DB_Audit::sqlite() ? '' : ' FOR UPDATE';
    }

    /** Value bytes are encoded rather than interpreted, including serialized plugin data. */
    private static function read( $item, $lock ) {
        global $wpdb;
        $tail = $lock ? self::locking() : '';
        $id = (int) $item['id'];
        $stale = 'Record changed, protected or no longer orphaned. Scan and review again.';
        if ( 'expired' === $item['kind'] ) {
            self::check( ! wp_using_ext_object_cache() && ! MBRPE_DB_Audit::sensitive( $item['name'] ), $stale );
            $names = array( '_transient_timeout_' . $item['name'], '_transient_' . $item['name'] );
            $rows = array();
            foreach ( $names as $name ) {
                $r = $wpdb->get_row( $wpdb->prepare( "SELECT option_id,option_name,autoload,option_value FROM {$wpdb->options}
                    WHERE option_name=%s AND LENGTH(option_value)<=131072" . $tail, $name ), ARRAY_A );
                self::check( $r && $name === $r['option_name'], $stale );
                $rows[] = $r;
            }
            self::check( $id === (int) $rows[0]['option_id'] && ctype_digit( (string) $rows[0]['option_value'] ) && (int) $rows[0]['option_value'] < time(), $stale );
            $value = 'option_value';
        } else {
            list( $table,$fk,$parent,$pk ) = self::sources()[ $item['kind'] ];
            $r = $wpdb->get_row( $wpdb->prepare( "SELECT meta_id,{$fk},meta_key,meta_value FROM {$table} WHERE meta_id=%d AND LENGTH(meta_value)<=131072" . $tail, $id ), ARRAY_A );
            self::check( $r && $r['meta_key'] === $item['name'] && ! self::protected_meta( $r['meta_key'] )
                && (int) $r[ $fk ] === (int) $item['parent'] && $r[ $fk ] > 0, $stale );
            $found = $wpdb->get_var( $wpdb->prepare( "SELECT {$pk} FROM {$parent} WHERE {$pk}=%d" . $tail, $r[ $fk ] ) );
            self::check( ! $wpdb->last_error && null === $found, $stale );
            $duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$table} WHERE {$fk}=%d AND meta_key=%s AND meta_id<>%d LIMIT 1" . $tail, $r[ $fk ], $r['meta_key'], $id ) );
            self::check( ! $wpdb->last_error && null === $duplicate, 'Multiple records share this key and parent. Exclude this item and review it manually.' );
            $rows = array( $r );
            $value = 'meta_value';
        }
        $bytes = 0;
        foreach ( $rows as &$r ) {
            $bytes += strlen( $r[ $value ] );
            $r[ $value ] = base64_encode( $r[ $value ] );
        }
        return array( 'item'=>$item, 'rows'=>$rows, 'bytes'=>$bytes );
    }

    private static function collect( $items, $lock = false ) {
        $records = array();
        $bytes = 0;
        foreach ( $items as $item ) {
            $record = self::read( $item, $lock );
            $bytes += $record['bytes'];
            self::check( $bytes <= self::MAX_BYTES, 'Select a smaller batch. The recovery limit is 512 KB.' );
            $records[] = $record;
        }
        return $records;
    }

    private static function preview_key( $id ) {
        return 'mbrpe_db_review_' . get_current_user_id() . '_' . $id;
    }

    public static function preview( $in, $inventory ) {
        $ids = $in['ids'] ?? array();
        self::check( is_array( $ids ) && count( $ids ) && count( $ids ) <= self::LIMIT, 'Choose between 1 and 25 records.' );
        $items = array();
        foreach ( $ids as $key ) {
            self::check( is_string( $key ) && isset( $inventory['queue']['items'][ $key ] ), 'Scan again. Unknown record.' );
            $items[ $key ] = $inventory['queue']['items'][ $key ];
        }
        $records = self::collect( $items );
        $id = str_replace( '-', '', wp_generate_uuid4() );
        $review = array( 'items'=>$items,'site'=>get_current_blog_id(),'digest'=>hash( 'sha256', serialize( $records ) ),'until'=>time()+600 );
        self::check( set_transient( self::preview_key( $id ), $review, 600 ), 'Unable to save this preview.' );
        return array( 'ticket'=>$id,'items'=>$items,'bytes'=>array_sum( array_column( $records, 'bytes' ) ) );
    }

    private static function ticket( $in ) {
        $id = $in['ticket'] ?? '';
        self::check( is_string( $id ) && preg_match( '/^[a-f0-9]{32}$/D', $id ), 'Preview required.' );
        $key = self::preview_key( $id );
        $review = get_transient( $key );
        self::check( $review && $review['site'] === get_current_blog_id() && $review['until'] > time(), 'Preview expired. Select your records again.' );
        $records = self::collect( $review['items'] );
        self::check( hash_equals( $review['digest'], hash( 'sha256', serialize( $records ) ) ), 'Data changed since preview. No records moved.' );
        return array( $key,$review,$records );
    }

    public static function export( $in ) {
        list( ,,$records ) = self::ticket( $in );
        MBRPE_DB_Manager::log( 'Exported selection', count( $records ), array_sum( array_column( $records,'bytes' ) ) );
        return array( 'format'=>'MBR Database Export 1','encoding'=>'Base64 value fields','time'=>time(),'records'=>$records );
    }

    private static function remove( $records ) {
        global $wpdb;
        foreach ( $records as $record ) {
            $kind = $record['item']['kind'];
            $transient = 'expired' === $kind;
            $table = $transient ? $wpdb->options : self::sources()[ $kind ][0];
            $pk = $transient ? 'option_id' : 'meta_id';
            foreach ( $record['rows'] as $r ) {
                self::check( 1 === $wpdb->delete( $table, array( $pk=>$r[ $pk ] ), array( '%d' ) ), 'Could not move every selected row.' );
            }
        }
    }

    private static function put_back( $records ) {
        global $wpdb;
        $conflict = 'A parent, key or ID is now in use. Restore stopped without overwriting the new data.';
        $tail = self::locking();
        foreach ( $records as $record ) {
            $kind = $record['item']['kind'];
            foreach ( $record['rows'] as $r ) {
                if ( 'expired' === $kind ) {
                    self::check( ! wp_using_ext_object_cache(), 'External object caching is active. Restore is paused.' );
                    $table = $wpdb->options;
                    $column = 'option_value';
                    $sql = $wpdb->prepare( "SELECT option_id FROM {$table} WHERE option_id=%d OR option_name=%s", $r['option_id'], $r['option_name'] );
                } else {
                    list( $table,$fk,$parent,$pk ) = self::sources()[ $kind ];
                    $column = 'meta_value';
                    $found = $wpdb->get_var( $wpdb->prepare( "SELECT {$pk} FROM {$parent} WHERE {$pk}=%d" . $tail, $r[ $fk ] ) );
                    self::check( ! $wpdb->last_error && null === $found, $conflict );
                    $sql = $wpdb->prepare( "SELECT meta_id FROM {$table} WHERE meta_id=%d OR ({$fk}=%d AND meta_key=%s)", $r['meta_id'], $r[ $fk ], $r['meta_key'] );
                }
                $found = $wpdb->get_var( $sql . $tail );
                self::check( ! $wpdb->last_error && null === $found, $conflict );
                $r[ $column ] = base64_decode( $r[ $column ], true );
                self::check( false !== $r[ $column ] && 1 === $wpdb->insert( $table, $r ), 'Could not restore every selected row.' );
            }
        }
    }

    private static function invalidate( $items ) {
        foreach ( $items as $item ) {
            if ( 'expired' === $item['kind'] ) {
                wp_cache_delete( '_transient_timeout_' . $item['name'], 'options' );
                wp_cache_delete( '_transient_' . $item['name'], 'options' );
                wp_cache_delete( 'notoptions', 'options' );
                wp_cache_delete( 'alloptions', 'options' );
            } else {
                wp_cache_delete( (int) $item['parent'], $item['kind'] . '_meta' );
            }
        }
    }

    private static function vault( $id ) {
        return 'mbrpe_db_vault_' . $id;
    }

    private static function forget( $id ) {
        $index = get_option( self::INDEX, array() );
        if ( ! delete_option( self::vault( $id ) ) && false !== get_option( self::vault( $id ), false ) ) { return false; }
        unset( $index[ $id ] );
        update_option( self::INDEX, $index, false );
        return true;
    }

    public static function expire() {
        foreach ( get_option( self::INDEX, array() ) as $id=>$entry ) {
            if ( time() >= $entry['expires'] && self::forget( $id ) ) {
                MBRPE_DB_Manager::log( 'Quarantine expired', $entry['count'], $entry['bytes'] );
            }
        }
    }

    public static function quarantine( $in ) {
        global $wpdb;
        list( $key,$review,$records ) = self::ticket( $in );
        $days = $in['days'] ?? 0;
        self::check( in_array( $days, array( 7,14,30 ), true ), 'Choose 7, 14 or 30 days.' );
        $index = get_option( self::INDEX, array() );
        self::check( count( $index ) < 20, 'Twenty recovery batches are already retained. Restore a batch or wait for expiry.' );
        $id = str_replace( '-', '', wp_generate_uuid4() );
        $bytes = array_sum( array_column( $records,'bytes' ) );
        $entry = array( 'time'=>time(), 'expires'=>time()+$days*DAY_IN_SECONDS, 'count'=>count( $records ),
            'bytes'=>$bytes,'items'=>array_values( $review['items'] ), 'digest'=>$review['digest'] );
        // Persist a non-autoloaded recovery copy before touching a source row.
        self::check( update_option( self::INDEX, array( $id=>$entry ) + $index, false ), 'Recovery index unavailable.' );
        if ( ! add_option( self::vault( $id ), $records, '', false ) || $records !== get_option( self::vault( $id ) ) ) {
            self::forget( $id );
            throw new RuntimeException( 'Recovery copy failed verification. No records removed.' );
        }
        $started = false;
        try {
            self::begin( $review['items'] );
            $started = true;
            self::check( self::collect( $review['items'], true ) === $records, 'Record changed during review. Scan again.' );
            self::remove( $records );
        } catch ( Throwable $e ) {
            if ( ! $started || false !== $wpdb->query( 'ROLLBACK' ) ) { self::forget( $id ); }
            throw $e;
        }
        self::check( false !== $wpdb->query( 'COMMIT' ), 'Commit could not be verified. Recovery copy retained. Check the database.' );
        delete_transient( $key );
        self::invalidate( $review['items'] );
        MBRPE_DB_Manager::log( 'Quarantined for ' . $days . ' days', count( $records ), $bytes );
    }

    public static function restore( $in ) {
        global $wpdb;
        $id = $in['id'] ?? '';
        $entry = is_string( $id ) ? ( get_option( self::INDEX, array() )[ $id ] ?? null ) : null;
        self::check( $entry && $entry['expires'] > time(), 'Recovery batch expired or unavailable.' );
        $records = get_option( self::vault( $id ) );
        self::check( is_array( $records ) && hash_equals( $entry['digest'], hash( 'sha256', serialize( $records ) ) ), 'The recovery copy is unavailable or incomplete.' );
        self::begin( $entry['items'] );
        try {
            self::put_back( $records );
            self::check( self::collect( $entry['items'], true ) === $records, 'The database did not restore the original bytes.' );
        } catch ( Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            throw $e;
        }
        self::check( false !== $wpdb->query( 'COMMIT' ), 'Restore commit could not be verified. Check the database.' );
        self::invalidate( $entry['items'] );
        self::forget( $id );
        MBRPE_DB_Manager::log( 'Restored from quarantine', $entry['count'], $entry['bytes'] );
    }

    /** Update only the autoload flag. Never pass plugin values through unserialization or save filters. */
    public static function toggle( $in, $inventory, $restore ) {
        global $wpdb;
        $id = $in['id'] ?? 0;
        self::check( is_int( $id ) && $id > 0, 'Unknown option.' );
        $undos = get_option( self::UNDO, array() );
        $old = $undos[ $id ] ?? null;
        $list = array_column( $inventory['autoload'] ?? array(), null, 'id' );
        $dir = MBRPE_DB_Audit::directory();
        $fail = 'Option changed or protected. Scan again before making a change.';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT option_id,option_name,autoload,LENGTH(option_value) AS bytes,option_value FROM {$wpdb->options}
            WHERE option_id=%d AND LENGTH(option_value)<=1048576", $id ), ARRAY_A );
        self::check( $row && MBRPE_DB_Audit::can_toggle( $row['option_name'], $dir ), $fail );
        $name = $row['option_name'];
        $from = $row['autoload'];
        $digest = hash( 'sha256', $row['option_value'] );
        if ( $restore ) {
            self::check( $old && $name === $old['name'] && $old['digest'] === $digest && $from === $old['off'], $fail );
            $to = $old['prior'];
        } else {
            self::check( ! empty( $list[ $id ]['allowed'] ) && $list[ $id ]['signature'] === MBRPE_DB_Audit::signature( $row )
                && in_array( $from, MBRPE_DB_Audit::autoloads(), true ), $fail );
            self::check( $old || count( $undos ) < 100, 'Restore an existing change before adding more restore points.' );
            $to = function_exists( 'wp_autoload_values_to_autoload' ) ? 'off' : 'no';
            $undos[ $id ] = array( 'name'=>$name,'prior'=>$from,'off'=>$to,'time'=>time(),'digest'=>$digest );
            self::check( update_option( self::UNDO, $undos, false ), 'Could not reserve a restore point.' );
        }
        $comparison = MBRPE_DB_Audit::sqlite() ? 'HEX(option_value)' : 'SHA2(option_value,256)';
        $expected = MBRPE_DB_Audit::sqlite() ? strtoupper( bin2hex( $row['option_value'] ) ) : $digest;
        $changed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->options} SET autoload=%s WHERE option_id=%d AND option_name=%s AND autoload=%s AND {$comparison}=%s",
            $to, $id, $name, $from, $expected
        ) );
        if ( 1 !== $changed && ! $restore ) {
            if ( $old ) { $undos[ $id ] = $old; } else { unset( $undos[ $id ] ); }
            update_option( self::UNDO, $undos, false );
        }
        self::check( 1 === $changed, $fail );
        if ( $restore ) { unset( $undos[ $id ] ); update_option( self::UNDO, $undos, false ); }
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        MBRPE_DB_Manager::log( ( $restore ? 'Restored autoload · ' : 'Disabled autoload · ' ) . $name, 1, $row['bytes'] );
    }
}


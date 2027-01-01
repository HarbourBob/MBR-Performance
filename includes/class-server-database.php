<?php
/** On-demand, read-only inventory. No option or metadata values leave the database. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Server_Database {
    public static function audit() {
        global $wpdb;
        $previous = $wpdb->suppress_errors();
        try {
            $tables = array();
            $status = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s',$wpdb->esc_like( $wpdb->prefix ) . '%' ),ARRAY_A );
            foreach ( (array) $status as $row ) {
                $name = $row['Name'] ?? '';
                if ( 0 !== strpos( $name,$wpdb->prefix ) || ! isset( $row['Data_length'],$row['Index_length'] ) ) { continue; }
                $short = substr( $name,strlen( $wpdb->prefix ) );
                if ( is_multisite() && preg_match( '/^\d+_/',$short ) ) { continue; }
                if ( is_multisite() && ! is_super_admin() && ! in_array( $name,$wpdb->tables( 'blog' ),true ) ) { continue; }
                $tables[] = array( 'table'=>$short,'bytes'=>(int) $row['Data_length'] + (int) $row['Index_length'] );
            }
            usort( $tables,static function( $a,$b ){ return $b['bytes'] <=> $a['bytes']; } );
            $tables = array_slice( $tables,0,12 );
            $meta = array();
            foreach ( array( 'post','term' ) as $type ) {
                $posts = 'post' === $type ? $wpdb->posts : $wpdb->terms;
                $primary = 'post' === $type ? 'ID' : 'term_id';
                $table = 'post' === $type ? $wpdb->postmeta : $wpdb->termmeta;
                $key = $type . '_id';
                // Limit the scan before joining. Only compare the newest 5,000 entries per table.
                $results = $wpdb->get_results( "SELECT m.family,COUNT(*) AS n,SUM(m.bytes) AS bytes,
                    SUM(CASE WHEN p.$primary IS NULL THEN 1 ELSE 0 END) AS orphaned
                    FROM (SELECT $key AS parent_id,LENGTH(meta_value) AS bytes,
                    CASE WHEN meta_key='_elementor_css' THEN 'Elementor CSS'
                    WHEN meta_key='_elementor_data' THEN 'Elementor layouts'
                    WHEN LEFT(meta_key,8)='_oembed_' THEN 'Embed cache'
                    WHEN meta_key='_wp_attachment_metadata' THEN 'Attachment metadata'
                    ELSE 'Other' END AS family FROM $table ORDER BY meta_id DESC LIMIT 5000) m
                    LEFT JOIN $posts p ON p.$primary=m.parent_id GROUP BY m.family ORDER BY bytes DESC",ARRAY_A );
                $meta[ $type ] = $wpdb->last_error ? null : (array) $results;
            }
            $values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes','on','auto','auto-on' );
            $values = $values ?: array( 'yes' );
            $where = implode( ',',array_fill( 0,count( $values ),'%s' ) );
            $autoload = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS bytes,
                COALESCE(SUM(CASE WHEN LENGTH(option_value)>100000 THEN 1 ELSE 0 END),0) AS large
                FROM {$wpdb->options} WHERE autoload IN ($where)",$values ),ARRAY_A );
            return compact( 'tables','meta','autoload' ) + array( 'time'=>time() );
        } finally { $wpdb->suppress_errors( $previous ); }
    }
}


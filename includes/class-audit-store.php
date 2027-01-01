<?php
/** Site-local, indexed queue. Only two completed generations plus active work are retained. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Audit_Store {
    const PAGE = 25;
    const DISCOVER = 80;

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'mbrpe_audit';
    }

    public static function install() {
        global $wpdb;
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        return false !== $wpdb->query( "CREATE TABLE IF NOT EXISTS $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            run_id char(32) NOT NULL,
            fingerprint char(32) NOT NULL,
            path varchar(190) NOT NULL,
            title varchar(220) NOT NULL,
            kind varchar(80) NOT NULL,
            score smallint DEFAULT NULL,
            delta smallint DEFAULT NULL,
            bytes bigint unsigned DEFAULT 0,
            requests int unsigned DEFAULT 0,
            issues int unsigned DEFAULT 0,
            images int unsigned DEFAULT 0,
            response int unsigned DEFAULT 0,
            sources text,
            detail mediumtext,
            PRIMARY KEY (id),
            UNIQUE KEY page_key (run_id,fingerprint),
            KEY queue (run_id,id),
            KEY ranking (run_id,score)
        ) $collation" );
    }

    public static function prune( $keep ) {
        global $wpdb;
        $table = self::table();
        $ids = array_pad( array_values( $keep ), 2, '' );
        return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE run_id NOT IN (%s,%s)", $ids[0], $ids[1] ) );
    }

    private static function enqueue( &$job, $url, $title, $kind ) {
        global $wpdb;
        $path = is_string( $url ) ? MBRPE_Guardian_Scan::path( $url ) : '';
        if ( ! $path ) { $job['skipped']++; return; }
        $label = wp_html_excerpt( wp_strip_all_tags( $title ), 210, '…' );
        $table = self::table();
        $ok = $wpdb->query( $wpdb->prepare(
            "INSERT INTO $table (run_id,fingerprint,path,title,kind) VALUES (%s,%s,%s,%s,%s)
             ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint)",
            $job['id'], md5( $path ), $path, $label ?: $path, $kind
        ) );
        if ( false === $ok ) { throw new RuntimeException( 'queue' ); }
    }

    public static function discover( &$job ) {
        $types = get_post_types( array( 'public' => true ), 'objects' );
        unset( $types['attachment'] );
        $types = array_filter( $types, 'is_post_type_viewable' );
        if ( 'start' === $job['phase'] ) {
            self::enqueue( $job, home_url( '/' ), __( 'Homepage', 'mbr-performance' ), 'home' );
            foreach ( $types as $type ) {
                if ( $type->has_archive ) {
                    self::enqueue( $job, get_post_type_archive_link( $type->name ), $type->label, 'archive' );
                }
            }
            $job['phase'] = 'posts';
        }
        if ( 'posts' === $job['phase'] ) {
            $posts = $types ? get_posts( array(
                'post_type' => array_keys( $types ), 'post_status' => 'publish', 'has_password' => false,
                'numberposts' => self::DISCOVER, 'offset' => $job['offset'], 'orderby' => 'ID', 'order' => 'ASC',
                'suppress_filters' => false, 'update_post_meta_cache' => false, 'update_post_term_cache' => false,
            ) ) : array();
            $archives = array();
            foreach ( $posts as $post ) {
                if ( ! isset( $types[ $post->post_type ] ) || 'publish' !== $post->post_status || '' !== $post->post_password ) { continue; }
                self::enqueue( $job, get_permalink( $post ), $post->post_title, $post->post_type );
                if ( 'post' === $post->post_type && ! empty( $post->post_date ) ) {
                    $date = substr( $post->post_date, 0, 10 );
                    list( $year, $month, $day ) = array_map( 'intval', explode( '-', $date ) );
                    if ( ! isset( $archives[ $year ] ) ) {
                        $archives[ $year ] = true;
                        self::enqueue( $job, get_year_link( $year ), (string) $year, 'archive' );
                    }
                    $label = substr( $date, 0, 7 );
                    if ( ! isset( $archives[ $label ] ) ) {
                        $archives[ $label ] = true;
                        self::enqueue( $job, get_month_link( $year, $month ), $label, 'archive' );
                    }
                    if ( ! isset( $archives[ $date ] ) ) {
                        $archives[ $date ] = true;
                        self::enqueue( $job, get_day_link( $year, $month, $day ), $date, 'archive' );
                    }
                    if ( $post->post_author && ! isset( $archives[ 'a' . $post->post_author ] ) ) {
                        $archives[ 'a' . $post->post_author ] = true;
                        self::enqueue( $job, get_author_posts_url( $post->post_author ), __( 'Author archive', 'mbr-performance' ), 'archive' );
                    }
                }
            }
            $job['offset'] += count( $posts );
            if ( count( $posts ) < self::DISCOVER ) {
                $job['phase'] = 'terms';
                $job['offset'] = 0;
            }
            return;
        }
        $taxes = array_filter( get_taxonomies( array( 'public' => true ), 'objects' ), 'is_taxonomy_viewable' );
        $terms = $taxes ? get_terms( array(
            'taxonomy' => array_keys( $taxes ), 'hide_empty' => true, 'hierarchical' => false,
            'number' => self::DISCOVER, 'offset' => $job['offset'], 'orderby' => 'term_id', 'order' => 'ASC',
        ) ) : array();
        if ( is_wp_error( $terms ) ) { throw new RuntimeException( 'taxonomy' ); }
        foreach ( $terms as $term ) {
            self::enqueue( $job, get_term_link( $term ), $term->name, $term->taxonomy );
        }
        $job['offset'] += count( $terms );
        if ( count( $terms ) < self::DISCOVER ) {
            global $wpdb;
            $table = self::table();
            $job['total'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE run_id=%s", $job['id'] ) );
            if ( ! $job['total'] ) { throw new RuntimeException( 'empty' ); }
            $job['phase'] = 'scan';
        }
    }

    public static function batch( $job, $previous ) {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT a.id,a.path,b.score AS old_score FROM $table a LEFT JOIN $table b
             ON b.fingerprint=a.fingerprint AND b.run_id=%s
             WHERE a.run_id=%s AND a.id>%d ORDER BY a.id ASC LIMIT 3",
            $previous, $job['id'], $job['cursor']
        ), ARRAY_A );
    }

    public static function write( $id, $row ) {
        global $wpdb;
        $table = self::table();
        $json = wp_json_encode( $row );
        if ( ! $json ) { throw new RuntimeException( 'encode' ); }
        $metrics = $row['metrics'] ?? array();
        $sources = implode( ',', array_map( 'md5', array_keys( $row['audit']['owners'] ?? array() ) ) );
        $ok = $wpdb->query( $wpdb->prepare(
            "UPDATE $table SET score=NULLIF(%d,-1),delta=NULLIF(%d,-999),bytes=%d,requests=%d,issues=%d,
             images=%d,response=%d,sources=%s,detail=%s WHERE id=%d",
            $row['score'] ?? -1, $row['delta'] ?? -999, $metrics['bytes'] ?? 0, $metrics['requests'] ?? 0,
            $row['issues'] ?? 0, array_sum( $row['audit']['counts'] ?? array() ), $metrics['response'] ?? 0, $sources, $json, $id
        ) );
        if ( false === $ok ) { throw new RuntimeException( 'result' ); }
    }

    public static function find( $run, $id ) {
        global $wpdb;
        $table = self::table();
        $found = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE run_id=%s AND id=%d", $run, $id ), ARRAY_A );
        return $found[0] ?? array();
    }

    public static function listing( $run, $args ) {
        global $wpdb;
        $table = self::table();
        $sort = in_array( $args['sort'] ?? '', array( 'score', 'bytes', 'requests', 'issues', 'title', 'response', 'delta', 'images' ), true ) ? $args['sort'] : 'score';
        $order = 'desc' === ( $args['order'] ?? '' ) ? 'DESC' : 'ASC';
        $search = is_string( $args['q'] ?? null ) ? sanitize_text_field( $args['q'] ) : '';
        $page = max( 1, (int) ( $args['ap'] ?? 1 ) );
        $where = 'run_id=%s';
        $params = array( $run );
        if ( '' !== $search ) {
            $where .= ' AND (path LIKE %s OR title LIKE %s OR kind LIKE %s)';
            $pattern = '%' . $wpdb->esc_like( $search ) . '%';
            array_push( $params, $pattern, $pattern, $pattern );
        }
        if ( ! empty( $args['source'] ) ) {
            $where .= ' AND sources LIKE %s';
            $params[] = '%' . md5( $args['source'] ) . '%';
        }
        $filters = array( 'images' => 'images>0', 'worse' => 'delta<0', 'failed' => 'score IS NULL' );
        if ( isset( $filters[ $args['filter'] ?? '' ] ) ) { $where .= ' AND ' . $filters[ $args['filter'] ]; }
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE $where", $params ) );
        $pages = max( 1, (int) ceil( $total / self::PAGE ) );
        $page = min( $page, $pages );
        $params[] = self::PAGE;
        $params[] = ( $page - 1 ) * self::PAGE;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id,path,title,kind,score,delta,bytes,requests,issues,images,response,detail FROM $table WHERE $where
             ORDER BY $sort IS NULL, $sort $order, id ASC LIMIT %d OFFSET %d", $params
        ), ARRAY_A );
        return compact( 'rows', 'total', 'pages', 'page', 'sort', 'order', 'search' );
    }

    public static function export( $run ) {
        global $wpdb;
        $table = self::table();
        $cursor = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM $table WHERE run_id=%s AND id>%d ORDER BY id ASC LIMIT 50", $run, $cursor
            ), ARRAY_A );
            foreach ( $rows as $row ) {
                $cursor = $row['id'];
                yield $row;
            }
        } while ( 50 === count( $rows ) );
    }
}

<?php
/** Bounded, site-local browser reports. Only whitelisted timing fields reach storage. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Lab_History {
    const INDEX = 'mbrpe_lab_index';
    const LOCK = 'mbrpe_lab_lock';
    const LIMIT = 20;
    const METRICS = array( 'ttfb', 'fcp', 'lcp', 'cls', 'dom', 'load', 'requests', 'bytes', 'longCount', 'longTime' );

    public static function index() {
        return (array) get_option( self::INDEX, array() );
    }

    private static function text( $s, $max = 90 ) {
        return is_string( $s ) ? wp_html_excerpt( sanitize_text_field( $s ), $max ) : '';
    }

    private static function url( $url ) {
        if ( ! is_string( $url ) ) { return ''; }
        $parts = wp_parse_url( $url );
        if ( empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) { return ''; }
        $result = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
        return wp_html_excerpt( $result, 300, '…' );
    }

    private static function number( $n ) {
        return is_numeric( $n ) && is_finite( (float) $n ) && $n >= 0 && $n <= 1e11 ? round( (float) $n, 5 ) : null;
    }

    private static function invalid() {
        throw new RuntimeException( __( 'Incomplete browser data. Please run a fresh test.', 'mbr-performance' ) );
    }

    private static function variant( $data, $runs, $settings ) {
        if ( ! is_array( $data ) || ! is_array( $data['samples'] ?? null ) || $runs !== count( $data['samples'] ) ) { self::invalid(); }
        $out = array( 'settings' => $settings, 'metrics' => array(), 'samples' => array(), 'resources' => array(), 'shifts' => array(), 'tasks' => array(), 'element' => null );
        foreach ( $data['samples'] as $sample ) {
            if ( ! is_array( $sample ) ) { self::invalid(); }
            $values = array();
            foreach ( self::METRICS as $key ) { $values[ $key ] = self::number( $sample[ $key ] ?? null ); }
            if ( ! $values['load'] || ! $values['requests'] ) { self::invalid(); }
            $out['samples'][] = $values;
        }
        foreach ( self::METRICS as $key ) {
            $set = array_column( $out['samples'], $key );
            sort( $set, SORT_NUMERIC );
            $out['metrics'][ $key ] = in_array( null, $set, true ) ? null : $set[ (int) floor( $runs / 2 ) ];
        }
        $out['unknown'] = min( 100000, (int) self::number( $data['unknown'] ?? 0 ) );
        $out['truncated'] = ! empty( $data['truncated'] );
        foreach ( array_slice( (array) ( $data['resources'] ?? array() ), 0, 300 ) as $file ) {
            if ( ! is_array( $file ) ) { continue; }
            $type = $file['type'] ?? '';
            $item = array(
                'url' => self::url( $file['url'] ?? '' ),
                'type' => in_array( $type, array( 'HTML','JS','CSS','Image','Font','Fetch','Embed','Media' ), true ) ? $type : 'Other',
            );
            foreach ( array( 'start', 'duration', 'wait', 'bytes', 'transfer' ) as $key ) {
                $item[ $key ] = self::number( $file[ $key ] ?? null );
            }
            $out['resources'][] = $item;
        }
        if ( ! $out['resources'] ) { self::invalid(); }
        $el = $data['element'] ?? null;
        if ( is_array( $el ) ) {
            $out['element'] = array(
                'node' => self::text( $el['node'] ?? '' ), 'url' => self::url( $el['url'] ?? '' ),
                'loading' => self::text( $el['loading'] ?? '', 12 ), 'priority' => self::text( $el['priority'] ?? '', 12 ),
                'preload' => ! empty( $el['preload'] ), 'image' => ! empty( $el['image'] ),
            );
            foreach ( array( 'width', 'display', 'bytes', 'at' ) as $key ) {
                $out['element'][ $key ] = self::number( $el[ $key ] ?? null );
            }
        }
        foreach ( array_slice( (array) ( $data['shifts'] ?? array() ), 0, 50 ) as $shift ) {
            if ( ! is_array( $shift ) ) { continue; }
            $out['shifts'][] = array(
                'at' => self::number( $shift['at'] ?? null ), 'value' => self::number( $shift['value'] ?? null ),
                'target' => self::text( $shift['target'] ?? '', 170 ), 'cause' => self::text( $shift['cause'] ?? '', 45 ),
            );
        }
        foreach ( array_slice( (array) ( $data['tasks'] ?? array() ), 0, 50 ) as $task ) {
            if ( is_array( $task ) ) {
                $out['tasks'][] = array( 'at' => self::number( $task['at'] ?? null ), 'duration' => self::number( $task['duration'] ?? null ) );
            }
        }
        $out['images'] = array();
        foreach ( array_slice( (array) ( $data['images'] ?? array() ),0,60 ) as $image ) {
            if ( ! is_array( $image ) ) { continue; }
            $out['images'][] = array(
                'url'=>self::url( $image['url'] ?? '' ),'display'=>min( 50000,(int) self::number( $image['display'] ?? 0 ) ),
                'density'=>min( 10,self::number( $image['density'] ?? 1 ) ?? 1 ),
                'dimensions'=>! empty( $image['dimensions'] ),'responsive'=>! empty( $image['responsive'] ),'lcp'=>! empty( $image['lcp'] ),
            );
        }
        return $out;
    }

    public static function record( $job, $data, $name ) {
        if ( ! is_array( $data ) || count( $data ) !== count( $job['settings'] ) ) { self::invalid(); }
        $record = array_intersect_key( $job, array_flip( array( 'id','time','path','viewport','runs','changes' ) ) );
        $record['version'] = MBRPE_VERSION;
        $record['date'] = wp_date( 'j M Y, H:i:s', $record['time'] );
        $record['name'] = self::text( $name, 70 ) ?: $record['path'];
        $record['pinned'] = false;
        $record['variants'] = array();
        foreach ( $job['settings'] as $index => $settings ) {
            $record['variants'][] = self::variant( $data[ $index ] ?? null, $job['runs'], $settings );
        }
        return $record;
    }

    private static function lock() {
        $stamp = get_option( self::LOCK );
        if ( $stamp && $stamp < time() - 60 ) { delete_option( self::LOCK ); }
        if ( ! add_option( self::LOCK, time(), '', false ) ) {
            throw new RuntimeException( __( 'Another administrator is updating Test History. Try again shortly.', 'mbr-performance' ) );
        }
    }

    public static function store( $record ) {
        self::lock();
        try {
            $id = $record['id'];
            $index = self::index();
            $meta = array_intersect_key( $record, array_flip( array( 'id','path','date','name','runs','viewport','pinned' ) ) );
            $meta['paired'] = count( $record['variants'] ) === 2;
            $index = array( $id => $meta ) + $index;
            $remove = '';
            if ( count( $index ) > self::LIMIT ) {
                foreach ( array_reverse( $index, true ) as $key => $entry ) {
                    if ( ! $entry['pinned'] ) { $remove = $key; unset( $index[ $key ] ); break; }
                }
            }
            if ( ! add_option( 'mbrpe_lab_test_' . $id, $record, '', false ) ) {
                throw new RuntimeException( __( 'The browser report could not be saved.', 'mbr-performance' ) );
            }
            if ( ! update_option( self::INDEX, $index, false ) ) {
                delete_option( 'mbrpe_lab_test_' . $id );
                throw new RuntimeException( __( 'Test History could not be updated.', 'mbr-performance' ) );
            }
            if ( $remove ) { delete_option( 'mbrpe_lab_test_' . $remove ); }
        } finally {
            delete_option( self::LOCK );
        }
    }

    public static function manage( $id, $op, $input ) {
        if ( 'read' === $op ) {
            $meta = self::index()[ $id ] ?? null;
            $test = $meta ? get_option( 'mbrpe_lab_test_' . $id ) : false;
            if ( ! $test ) { self::invalid(); }
            return array( 'test' => $meta + $test );
        }
        self::lock();
        try {
            $index = self::index();
            if ( ! isset( $index[ $id ] ) ) { self::invalid(); }
            if ( 'delete' === $op ) {
                unset( $index[ $id ] );
            } elseif ( 'label' === $op ) {
                $name = self::text( $input['name'] ?? '', 70 );
                $pinned = ! empty( $input['pinned'] );
                if ( ! $name ) { throw new RuntimeException( __( 'Enter a name for this test.', 'mbr-performance' ) ); }
                if ( $pinned && ! $index[ $id ]['pinned'] && count( array_filter( array_column( $index, 'pinned' ) ) ) >= 5 ) {
                    throw new RuntimeException( __( 'Unpin a baseline first. You can protect five at a time.', 'mbr-performance' ) );
                }
                $index[ $id ]['pinned'] = $pinned;
                $index[ $id ]['name'] = $name;
            } else { self::invalid(); }
            if ( $index !== self::index() && ! update_option( self::INDEX, $index, false ) ) {
                throw new RuntimeException( __( 'Could not update the test.', 'mbr-performance' ) );
            }
            if ( 'delete' === $op ) { delete_option( 'mbrpe_lab_test_' . $id ); }
            return array();
        } finally {
            delete_option( self::LOCK );
        }
    }
}

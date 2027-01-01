<?php
/** Local exports. CSV retains Unicode. The portable PDF uses built-in fonts and URL paths. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Audit_Report {
    public static function size( $bytes ) {
        if ( $bytes < 1024 ) { return (int) $bytes . ' B'; }
        return $bytes < 1048576 ? number_format( $bytes / 1024, 1 ) . ' KiB' : number_format( $bytes / 1048576, 2 ) . ' MiB';
    }

    public static function delta( $delta ) {
        if ( null === $delta ) { return '—'; }
        return ( $delta > 0 ? '+' : '' ) . $delta;
    }

    public static function summary( $run ) {
        return sprintf(
            __( '%1$d pages checked. %2$d failed. Average page score %3$s. Compared with the previous scan, %4$d matched pages dropped at least five points and %5$d previously readable pages failed.', 'mbr-performance' ),
            $run['processed'], $run['failed'], $run['average'] ?? '—', $run['declines'], $run['new_errors']
        );
    }

    public static function download( $run, $format ) {
        nocache_headers();
        header( 'Content-Type: ' . ( 'csv' === $format ? 'text/csv; charset=UTF-8' : 'application/pdf' ) );
        header( 'Content-Disposition: attachment; filename="mbr-audit-' . gmdate( 'Ymd-His', $run['finished'] ) . '.' . $format . '"' );
        $stream = fopen( 'php://output', 'wb' );
        if ( 'csv' === $format ) {
            self::csv( $run, $stream );
        } else {
            self::pdf( $run, $stream );
        }
        fclose( $stream );
    }

    private static function safe( $text ) {
        $value = (string) $text;
        return preg_match( '/^[\s\x{FEFF}]*[=+\-@]|^[\t\r\n]/u', $value ) ? "'" . $value : $value;
    }

    public static function csv( $run, $stream ) {
        fwrite( $stream, "\xEF\xBB\xBF" );
        fputcsv( $stream, array( 'Scanned UTC', 'Page', 'Path', 'Type', 'Score', 'Change', 'Known bytes', 'Estimated requests', 'Response ms', 'Issues', 'JS bytes', 'CSS bytes', 'Unmeasured files', 'Image findings', 'Potential image savings (bytes)', 'Sources', 'Error' ), ',', '"', '' );
        foreach ( MBRPE_Audit_Store::export( $run['id'] ) as $page ) {
            $data = json_decode( $page['detail'], true );
            $metrics = $data['metrics'] ?? array();
            $owners = array();
            foreach ( $data['audit']['owners'] ?? array() as $name => $assets ) {
                $owners[] = $name . ' (JS ' . $assets['js'] . ', CSS ' . $assets['css'] . ')';
            }
            fputcsv( $stream, array(
                gmdate( 'Y-m-d H:i:s', $run['finished'] ), self::safe( $page['title'] ), self::safe( $page['path'] ),
                self::safe( $page['kind'] ), $page['score'], $page['delta'], $metrics['bytes'] ?? '', $metrics['requests'] ?? '',
                $metrics['response'] ?? '', $data['issues'] ?? '', $metrics['js'] ?? '', $metrics['css'] ?? '', $data['missing'] ?? '',
                wp_json_encode( $data['audit']['counts'] ?? array() ), $data['audit']['saving'] ?? '',
                self::safe( implode( ' | ', $owners ) ), self::safe( $data['error'] ?? '' ),
            ), ',', '"', '' );
        }
    }

    /** Emit each A4 page as it fills. Only object offsets and page references grow with page count. */
    public static function pdf( $run, $stream ) {
        $at = 0;
        $offsets = array();
        $pages = array();
        $emit = static function ( $text ) use ( $stream, &$at ) {
            $at += fwrite( $stream, $text );
        };
        $object = static function ( $num, $text ) use ( &$offsets, &$at, $emit ) {
            $offsets[ $num ] = $at;
            $emit( "$num 0 obj\n$text\nendobj\n" );
        };
        $emit( "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n" );
        $object( 1, '<< /Type /Catalog /Pages 2 0 R >>' );
        $object( 3, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>' );
        $object( 4, '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>' );
        $text = static function ( $x, $y, $s, $size = 9, $font = 2, $colour = '0.13 0.21 0.29' ) {
            $safe = addcslashes( preg_replace( '/[^\x20-\x7e]/', '?', (string) $s ), '\\()' );
            return "BT $colour rg /F$font $size Tf $x $y Td ($safe) Tj ET\n";
        };
        $flush = static function ( $content ) use ( &$pages, $object, $text ) {
            $id = 5 + count( $pages ) * 2;
            $pages[] = "$id 0 R";
            $content .= $text( 40, 30, 'MBR Performance   /   Site-wide audit' ) . $text( 495, 30, 'Page ' . count( $pages ) );
            $object( $id, '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /MediaBox [0 0 595 842] /Contents ' . ( $id + 1 ) . ' 0 R >>' );
            $object( $id + 1, '<< /Length ' . strlen( $content ) . " >>\nstream\n" . $content . "endstream" );
        };
        $banner = "0.08 0.21 0.27 rg 0 749 595 93 re f\n" . $text( 40, 795, 'Site-wide performance audit', 19, 1, '1 1 1' )
            . $text( 40, 771, substr( wp_parse_url( home_url(), PHP_URL_HOST ), 0, 55 ) . '  /  ' . gmdate( 'Y-m-d H:i', $run['finished'] ) . ' UTC', 10, 2, '0.58 0.96 0.83' );
        $header = $text( 40, 721, sprintf( 'Pages %d    Failed %d    Average %s/100    Matched %d', $run['processed'], $run['failed'], $run['average'] ?? '-', $run['matched'] ), 11, 1 )
            . $text( 40, 700, sprintf( 'Down 5+ points %d    New failures %d    Potential image saving %s', $run['declines'], $run['new_errors'], self::size( $run['saving'] ) ) )
            . $text( 40, 681, 'Scores exclude visitor data. Sizes and requests are estimates. * Partial file sizes.' );
        $columns = "0.89 0.94 0.96 rg 36 637 523 26 re f\n" . $text( 42, 647, sprintf( '%-41s %5s %6s %11s %6s %6s %6s', 'Path', 'Score', 'Change', 'Size', 'Req', 'ms', 'Issues' ) );
        $content = $banner . $header . $columns;
        $y = 618;
        foreach ( MBRPE_Audit_Store::export( $run['id'] ) as $page ) {
            $data = json_decode( $page['detail'], true );
            $path = preg_replace_callback( '/[^\x21-\x7e]+/', static function ( $m ) { return rawurlencode( $m[0] ); }, $page['path'] );
            $lines = str_split( $path, 41 );
            if ( $y - 12 * count( $lines ) < 50 ) { $flush( $content ); $content = $banner . $header . $columns; $y = 618; }
            $values = null === $page['score'] ? '  Failed' : sprintf(
                '%5s %6s %11s %6s %6s %6s', $page['score'], null === $page['delta'] ? '-' : self::delta( $page['delta'] ),
                self::size( $page['bytes'] ) . ( $data['missing'] ? '*' : '' ), $page['requests'], $page['response'], $page['issues']
            );
            $content .= $text( 42, $y, sprintf( '%-41s ', array_shift( $lines ) ) . $values );
            foreach ( $lines as $line ) { $y -= 12; $content .= $text( 42, $y, $line ); }
            $y -= 20;
        }
        $flush( $content );
        $object( 2, '<< /Type /Pages /Kids [' . implode( ' ', $pages ) . '] /Count ' . count( $pages ) . ' >>' );
        $xref = $at;
        $count = count( $offsets ) + 1;
        $emit( "xref\n0 $count\n0000000000 65535 f \n" );
        ksort( $offsets );
        foreach ( $offsets as $offset ) { $emit( sprintf( "%010d 00000 n \n", $offset ) ); }
        $emit( "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n" );
    }
}

<?php
/** Local, administrator-only exports. Scheduled messages never initiate a scan. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Command_Report {
    const BRAND = 'mbrpe_command_brand';
    const MAIL = 'mbrpe_command_mail';

    public static function brand() {
        $b = get_option( self::BRAND,array() ) + array( 'name'=>wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 'logo'=>0, 'schedule'=>'off' );
        $b['image'] = $b['logo'] ? wp_get_attachment_image_url( $b['logo'],'medium' ) : '';
        $b['next'] = wp_next_scheduled( MBRPE_Command_Centre::CRON );
        $b['last'] = get_option( self::MAIL,null );
        return $b;
    }

    private static function logo( $id ) {
        if ( ! $id || ! wp_attachment_is_image( $id ) || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) { return null; }
        $file = get_attached_file( $id,true );
        $uploads = wp_get_upload_dir();
        $base = realpath( $uploads['basedir'] );
        $file = $file && wp_is_stream( $file ) === false ? realpath( $file ) : false;
        if ( ! $base || ! $file || 0 !== strpos( $file,$base.DIRECTORY_SEPARATOR ) || ! is_readable( $file ) || filesize( $file ) > 5242880 ) { return null; }
        $size = @getimagesize( $file );
        if ( ! $size || ! in_array( $size[2],array( IMAGETYPE_JPEG,IMAGETYPE_PNG ),true ) || $size[0]*$size[1] > 6000000 ) { return null; }
        $src = @imagecreatefromstring( file_get_contents( $file ) );
        if ( ! $src ) { return null; }
        $ratio = min( 1,400/$size[0],140/$size[1] );
        $w = max( 1,(int) round( $size[0]*$ratio ) );
        $h = max( 1,(int) round( $size[1]*$ratio ) );
        $image = imagecreatetruecolor( $w,$h );
        imagefill( $image,0,0,imagecolorallocate( $image,255,255,255 ) );
        imagecopyresampled( $image,$src,0,0,0,0,$w,$h,$size[0],$size[1] );
        ob_start();
        imagejpeg( $image,null,90 );
        $bytes = ob_get_clean();
        return $bytes ? compact( 'bytes','w','h' ) : null;
    }

    public static function save( $in ) {
        $schedule = $in['schedule'] ?? '';
        $id = $in['logo'] ?? 0;
        $name = is_string( $in['name'] ?? null ) ? wp_html_excerpt( sanitize_text_field( $in['name'] ),70,'' ) : '';
        MBRPE_Command_Centre::check( $name && is_int( $id ) && $id >= 0 && in_array( $schedule,array( 'off','daily','weekly' ),true ), 'Choose a report name and schedule.' );
        $current = self::brand();
        if ( $id && $id !== $current['logo'] ) {
            MBRPE_Command_Centre::check( current_user_can( 'edit_post',$id ) && self::logo( $id ), 'Use a local PNG or JPEG up to 5 MB and 6 megapixels. PHP GD is required.' );
        }
        $hook = MBRPE_Command_Centre::CRON;
        if ( 'off' !== $schedule && wp_get_schedule( $hook ) !== $schedule ) {
            $time = time() + ( 'daily' === $schedule ? DAY_IN_SECONDS : WEEK_IN_SECONDS );
            MBRPE_Command_Centre::check( wp_schedule_event( $time,$schedule,$hook ), 'Could not schedule reports.' );
        }
        $settings = array( 'name'=>$name,'logo'=>$id,'schedule'=>$schedule );
        update_option( self::BRAND,$settings,false );
        MBRPE_Command_Centre::check( get_option( self::BRAND ) === $settings, 'Report preferences could not be saved.' );
        if ( 'off' === $schedule ) { MBRPE_Command_Centre::stop(); }
        elseif ( isset( $time ) && $current['next'] && $current['next'] !== $time ) { wp_unschedule_event( $current['next'],$hook ); }
    }

    public static function title( $r ) {
        $score = $r['score']['value'];
        return ( null === $score ? 'Score unavailable' : 'Performance '.$score.'/100' ).' · '.$r['n'].' of '.count( $r['samples'] ).' pages measured · '.count( $r['actions'] ).' findings';
    }

    public static function digest() {
        $b = self::brand();
        $r = get_option( MBRPE_Command_Centre::REPORT,array() )['latest'] ?? null;
        if ( 'off' === $b['schedule'] || ! $r || ! is_email( get_option( 'admin_email' ) ) ) { return; }
        $html = '<div style="max-width:650px;margin:auto;font:15px/1.6 Arial;color:#18364a">';
        if ( $b['image'] ) { $html .= '<img alt="" style="max-width:150px;max-height:65px" src="'.esc_url( $b['image'] ).'">'; }
        $html .= '<h2>'.esc_html( $b['name'] ).'</h2><p>Last scan · '.esc_html( wp_date( 'j M Y H:i',$r['time'] ) ).'</p><h3>'.esc_html( self::title( $r ) ).'</h3>';
        foreach ( $r['cards'] as $c ) {
            $html .= '<div>'.esc_html( $c[0].' — '.( null === $c[1] ? 'Unavailable' : $c[1].$c[2] ) ).'</div>';
        }
        $html .= '<h3>Recommended actions</h3>';
        foreach ( array_slice( $r['actions'],0,6 ) as $a ) { $html .= '<p>'.esc_html( $a['priority'].' · '.$a['title'].' — '.$a['evidence'] ).'</p>'; }
        $html .= '<p>'.count( $r['cleared'] ).' findings no longer observed. Based on the last completed sample.</p><a href="'.esc_url( admin_url( 'admin.php?page=mbr-performance&tab=reports' ) ).'">View full report</a></div>';
        $sent = wp_mail( get_option( 'admin_email' ),sanitize_text_field( $b['name'] ).' | Performance report',$html,array( 'Content-Type: text/html; charset=UTF-8' ) );
        update_option( self::MAIL,array( 'time'=>time(),'sent'=>(bool) $sent ),false );
    }

    public static function download() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { wp_die( 'Administrator access required.' ); }
        check_admin_referer( 'mbrpe_command_'.get_current_blog_id(),'nonce' );
        $data = get_option( MBRPE_Command_Centre::REPORT,array() );
        $r = $data['latest'] ?? null;
        $format = $_POST['format'] ?? '';
        if ( ! $r || $r['id'] !== ( $_POST['report'] ?? '' ) || ! in_array( $format,array( 'csv','pdf' ),true ) ) { wp_die( 'Refresh the report before downloading.' ); }
        nocache_headers();
        header( 'Content-Disposition: attachment; filename="performance-'.wp_date( 'Y-m-d',$r['time'] ).'.'.$format.'"' );
        header( 'Content-Type: '.( 'pdf' === $format ? 'application/pdf' : 'text/csv; charset=UTF-8' ) );
        if ( 'csv' === $format ) { self::csv( $data,self::brand(),fopen( 'php://output','wb' ) ); }
        else { echo self::pdf( $data,self::brand() ); }
        exit;
    }

    public static function csv( $data,$brand,$stream ) {
        $r = $data['latest'];
        $emit = static function ( $cells ) use ( $stream ) {
            foreach ( $cells as &$cell ) {
                $cell = (string) $cell;
                if ( preg_match( '/^\s*[=+\-@]|^[\t\r\n]/u',$cell ) ) { $cell = "'".$cell; }
            }
            fputcsv( $stream,$cells,',','"','' );
        };
        fwrite( $stream,"\xEF\xBB\xBF" );
        $emit( array( 'Site','Scan','Summary' ) );
        $emit( array( $brand['name'],wp_date( 'c',$r['time'] ),self::title( $r ) ) );
        $emit( array( 'Measure','Current','Previous comparable','Unit','Details' ) );
        foreach ( $r['cards'] as $k=>$c ) { $emit( array( $c[0],$c[1],$r['prior']['values'][ $k ] ?? '',$c[2],$c[3] ) ); }
        foreach ( $r['vitals'] as $k=>$v ) { $emit( array( $k.' p75',$v['p75'],'',$v['unit'],$v['samples'].' readings' ) ); }
        $emit( array( 'Page','Delivery','HTML ms','Blocking scripts','Blocking styles','Images','Large','External','Local copy','Expires','Error' ) );
        foreach ( $r['samples'] as $s ) {
            $emit( array( $s['path'],$s['status'] ?? '',$s['ms'] ?? '',$s['js'] ?? '',$s['css'] ?? '',$s['images'] ?? '',$s['large'] ?? '',$s['external'] ?? '',$s['disk'] ?? '',empty( $s['expires'] ) ? '' : wp_date( 'c',$s['expires'] ),$s['error'] ?? '' ) );
        }
        $emit( array( 'Priority','Recommendation','Evidence','Affected pages' ) );
        foreach ( $r['actions'] as $a ) { $emit( array( $a['priority'],$a['title'],$a['evidence'],implode( ' | ',$a['paths'] ) ) ); }
        foreach ( $r['cleared'] as $title ) { $emit( array( 'No longer observed',$title ) ); }
        $emit( array( 'Comparable scan','Score' ) );
        foreach ( $data['history'] as $point ) { if ( $point['scope'] === $r['scope'] ) { $emit( array( wp_date( 'c',$point['time'] ),$point['score'] ) ); } }
    }

    /** Small A4 vector report with standard fonts and an optional locally re-encoded logo. */
    public static function pdf( $data,$brand ) {
        $r = $data['latest'];
        $logo = self::logo( $brand['logo'] );
        $objects = array( 1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'',
            3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>' );
        if ( $logo ) { $objects[5] = '<< /Type /XObject /Subtype /Image /Width '.$logo['w'].' /Height '.$logo['h'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen( $logo['bytes'] )." >>\nstream\n".$logo['bytes']."\nendstream"; }
        $content = '';
        $pages = array();
        $ink = '0.08 0.17 0.25';
        $blue = '0.02 0.39 0.42';
        $text = static function ( $x,$y,$size,$s,$bold=false,$colour='0.08 0.17 0.25' ) use ( &$content ) {
            $s = preg_replace( '/[\x00-\x1F]/',' ',(string) $s );
            $s = function_exists( 'iconv' ) ? @iconv( 'UTF-8','Windows-1252//TRANSLIT//IGNORE',$s ) : preg_replace( '/[^\x20-\x7E]/','?',remove_accents( $s ) );
            $s = strtr( (string) $s,array( '\\'=>'\\\\','('=>'\(',')'=>'\)' ) );
            $content .= 'BT '.$colour.' rg /F'.( $bold ? 2 : 1 )." $size Tf $x ".(842-$y)." Td ($s) Tj ET\n";
        };
        $header = static function ( $name ) use ( &$content,&$pages,$brand,$r,$text,$ink,$blue,$logo ) {
            if ( $content ) { $pages[] = $content; }
            $content = "$blue rg 0 835 595 7 re f\n";
            $text(42,42,12,wp_html_excerpt( $brand['name'],48,'…' ),true,$blue);
            $text(42,78,23,$name,true);
            if ( $logo ) {
                $scale = min( 105/$logo['w'],48/$logo['h'] );
                $w = (int) ceil( $scale*$logo['w'] );
                $h = (int) ceil( $scale*$logo['h'] );
                $content .= "q $w 0 0 $h ".(552-$w)." 768 cm /Logo Do Q\n";
            }
            $text(42,809,9,'MBR Performance    /    '.wp_date( 'j M Y H:i',$r['time'] ).'    /    '.wp_html_excerpt( home_url('/'),60,'…' ));
            $text(530,809,9,count( $pages )+1,true);
        };
        $header( 'Performance overview' );
        $content .= "$ink rg 42 674 511 68 re f\n";
        $text(56,126,14,self::title( $r ),true,'1 1 1');
        $change = $r['prior'] ? count( $r['cleared'] ).' findings cleared  /  '.count( $r['new'] ).' new since a matching scan' : 'No previous matching scan';
        $text(56,149,10,$r['score']['count'].' measured categories  /  '.$change,false,'1 1 1');
        $text(42,198,11,'Measure',true,$blue);
        $text(185,198,11,'Now',true,$blue);
        $text(255,198,11,'Prior',true,$blue);
        $text(323,198,11,'Evidence',true,$blue);
        $y = 225;
        foreach ( $r['cards'] as $k=>$c ) {
            $text(42,$y,10,$c[0],true);
            $text(185,$y,10,null === $c[1] ? '—' : $c[1].$c[2]);
            $text(255,$y,10,$r['prior']['values'][ $k ] ?? '—');
            $text(323,$y,9,wp_html_excerpt( $c[3],49,'…' ));
            $y += 27;
        }
        $text(42,465,14,'Score history',true);
        $series = array_reverse( array_slice( array_values( array_filter( $data['history'],static function ( $p ) use ( $r ) {
            return $p['scope'] === $r['scope'] && is_numeric( $p['score'] );
        } ) ),0,15 ) );
        if ( ! $series ) { $text(42,506,11,'No measured score available.'); }
        foreach ( $series as $i=>$point ) {
            $x = 44+34*$i;
            $v = (int) $point['score'];
            $content .= "$blue rg $x 246 21 $v re f\n";
            $text($x,590-$v,9,$v,true);
            $text($x,614,8,wp_date('d/m',$point['time']));
        }
        $text(42,645,10,'Up to 15 matching scans. Scores average the measured MBR categories. Missing values are excluded.');
        $text(42,684,14,'Executive summary',true);
        $text(42,711,10,isset( $r['actions'][0] ) ? 'First priority  /  '.wp_html_excerpt( $r['actions'][0]['title'],72,'…' ) : 'No open findings for this sample.');
        $text(42,734,10,'Cache percentages cover confirmed sample responses. Server times include the HTML download.');
        $text(42,755,10,'Comparisons use the same measured pages and categories. A change alone cannot establish a cause.');
        $header( 'Pages and recommendations' );
        $y = 114;
        $line = static function ( $title,$body ) use ( &$y,$header,$text,$blue ) {
            $lines = array();
            $line = '';
            foreach ( preg_split( '//u',wp_html_excerpt( $body,650,'…' ),-1,PREG_SPLIT_NO_EMPTY ) as $ch ) {
                $line .= $ch;
                if ( strlen( $line ) >= 87 || ( ' ' === $ch && strlen( $line ) >= 74 ) ) {
                    $lines[] = $line;
                    $line = '';
                }
            }
            if ( $line ) { $lines[] = $line; }
            if ( $y + 28 + count( $lines )*15 > 780 ) { $header( 'Report continued' ); $y = 114; }
            $text(42,$y,11,wp_html_excerpt( $title,74,'…' ),true,$blue);
            $y += 18;
            foreach ( $lines as $l ) { $text(42,$y,10,$l); $y += 15; }
            $y += 12;
        };
        foreach ( $r['vitals'] as $k=>$v ) { $line( $k.' at p75',$v['p75'].$v['unit'].' across '.$v['samples'].' visitor readings in 28 days' ); }
        foreach ( $r['samples'] as $s ) { $line( $s['path'],$s['error'] ?? ( $s['status'].' / '.$s['ms'].' ms / '.$s['js'].' scripts and '.$s['css'].' styles blocking / '.$s['external'].' external references / local copy '.( $s['disk'] ?? 'unavailable' ) ) ); }
        foreach ( $r['actions'] as $a ) { $line( $a['priority'].'  /  '.$a['title'],$a['evidence'] ); }
        foreach ( $r['cleared'] as $t ) { $line( 'No longer observed',$t ); }
        $pages[] = $content;
        $refs = array();
        foreach ( $pages as $body ) {
            $i = count($objects)+1;
            $refs[] = "$i 0 R";
            $objects[$i] = '<< /Type /Page /MediaBox [0 0 595 842] /Parent 2 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> '.( $logo ? '/XObject << /Logo 5 0 R >>' : '' ).' >> /Contents '.($i+1).' 0 R >>';
            $objects[$i+1] = '<< /Length '.strlen($body)." >>\nstream\n".$body."endstream";
        }
        $objects[2] = '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ',$refs).'] >>';
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $xref = "xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        foreach ( $objects as $i=>$obj ) {
            $xref .= sprintf( "%010d 00000 n \n",strlen($pdf) );
            $pdf .= "$i 0 obj\n$obj\nendobj\n";
        }
        return $pdf.$xref.'trailer << /Root 1 0 R /Size '.(count($objects)+1)." >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }
}

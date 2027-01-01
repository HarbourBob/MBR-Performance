<?php
/** Third-party controls have a separate history so restoring one never changes other settings. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Third_Party {
    const TABS = array( 'third','third-scan','third-sim','third-scripts','third-embeds','third-monitor' );
    const OPTION = 'mbrpe_third_rules';
    const LOCK = 'mbrpe_third_lock';

    public static function rules() {
        return get_option( self::OPTION, array() )['rules'] ?? array( 'scripts'=>array(), 'embeds'=>array() );
    }

    public static function applies( $rule, $path ) {
        return 'all' === $rule['scope'] || ( ( 'only' === $rule['scope'] ) === in_array( $path, $rule['paths'], true ) );
    }

    public static function protected_url( $value ) {
        return (bool) preg_match( '~checkout|payment|payments|paywall|stripe|paypal|braintree|klarna|squareup|adyen|authorize\.net|mollie|razorpay|woocommerce|wc[-_]|captcha|turnstile|challenge|security|auth0|consent|cookies?|complianz|cmplz|onetrust|trustarc|didomi|iubenda|usercentrics|quantcast|privacy|(?:^|[./_-])cmp[./_-]|captcha|recaptcha|hcaptcha|login~i', $value );
    }

    private static function fail( $message ) { throw new RuntimeException( $message ); }

    private static function value( $input, $key ) {
        return is_string( $input[ $key ] ?? null ) ? trim( $input[ $key ] ) : '';
    }

    private static function number( $input, $key, $min, $max ) {
        $n = filter_var( $input[ $key ] ?? '', FILTER_VALIDATE_INT );
        if ( false === $n || $n < $min || $n > $max ) { self::fail( 'Enter a whole number from ' . $min . ' to ' . $max . ' for ' . $key . '.' ); }
        return $n;
    }

    /** Build one server-validated change. No client-supplied ruleset can be committed. */
    public static function draft( $raw, $path ) {
        if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) { self::fail( 'Update to WordPress 6.2 or later for private blocking and live rules.' ); }
        $input = is_string( $raw ) && strlen( $raw ) <= 8000 ? json_decode( $raw, true, 5 ) : null;
        if ( ! is_array( $input ) ) { self::fail( 'Invalid preview request.' ); }
        $kind = self::value( $input, 'kind' );
        $rules = self::rules();
        if ( 'block' === $kind ) {
            $hosts = $input['hosts'] ?? null;
            if ( ! is_array( $hosts ) || ! $hosts || count( $hosts ) > 20 ) { self::fail( 'Select one to twenty external hosts.' ); }
            foreach ( $hosts as $host ) {
                if ( ! MBRPE_Third_Insights::external( $host ) ) { self::fail( 'Invalid external host.' ); }
            }
            return array( 'block'=>array_values( $hosts ), 'label'=>'Omit ' . implode( ', ', $hosts ) );
        }
        if ( ! MBRPE_Smart::allowed() || ! in_array( $kind, array( 'scripts','embeds' ), true ) ) { self::fail( 'Site rule changes are unavailable.' ); }
        $key = self::value( $input, 'key' );
        if ( 'scripts' === $kind ) {
            $url = MBRPE_Third_Insights::resource( $key );
            if ( ! $url ) { self::fail( 'Select an external script URL.' ); }
            $key = $url['url'];
        } elseif ( ! MBRPE_Third_Insights::external( $key ) ) { self::fail( 'Choose an external iframe host.' ); }
        if ( self::protected_url( $key ) ) { self::fail( 'This looks like a payment, security or consent resource. Leave it unchanged.' ); }
        $scope = self::value( $input, 'scope' );
        $mode = self::value( $input, 'mode' );
        $paths = array();
        if ( ! in_array( $scope, array( 'only','except','all' ), true ) ) { self::fail( 'Select a page scope.' ); }
        if ( 'all' !== $scope ) {
            foreach ( preg_split( '/\R/', self::value( $input, 'paths' ) ) as $url ) {
                if ( '' === trim( $url ) ) { continue; }
                $p = MBRPE_Guardian_Scan::path( $url );
                if ( ! $p ) { self::fail( 'Use public paths on this site, one per line.' ); }
                $paths[] = $p;
            }
            $paths = array_values( array_unique( $paths ) );
            if ( ! $paths || count( $paths ) > 30 ) { self::fail( 'Enter 1 to 30 paths.' ); }
        }
        $rule = compact( 'scope','paths','mode' );
        if ( ! self::applies( $rule, $path ) ) { self::fail( 'Choose a test page inside this rule’s scope.' ); }
        if ( 'scripts' === $kind ) {
            if ( ! in_array( $mode, array( 'interaction','load','timer','off' ), true ) ) { self::fail( 'Choose a script action.' ); }
            if ( 'off' === $mode && 'only' !== $scope ) { self::fail( 'Disable scripts only on selected pages.' ); }
            $rule['seconds'] = 'timer' === $mode ? self::number( $input, 'seconds', 1, 60 ) : 0;
        } else {
            $rule['mode'] = 'click';
            foreach ( array( 'button'=>44,'message'=>160 ) as $field=>$limit ) {
                $rule[ $field ] = wp_html_excerpt( sanitize_text_field( self::value( $input, $field ) ), $limit );
            }
            $rule['color'] = self::value( $input, 'color' );
            if ( ! $rule['button'] || ! preg_match( '/^#[a-f0-9]{6}$/iD', $rule['color'] ) ) { self::fail( 'Choose a button label and colour.' ); }
            $rule['thumbnail'] = self::number( $input, 'thumbnail', 0, PHP_INT_MAX );
            if ( $rule['thumbnail'] && ! self::thumbnail( $rule['thumbnail'] ) ) { self::fail( 'Choose a local image attachment ID or enter 0.' ); }
        }
        if ( ( $rules[ $kind ][ $key ] ?? null ) === $rule ) { self::fail( 'This rule is already active.' ); }
        $rules[ $kind ][ $key ] = $rule;
        if ( count( $rules[ $kind ] ) > 40 ) { self::fail( 'Remove a rule before adding another.' ); }
        return compact( 'rules','kind','key' ) + array( 'label'=>$key . ' · ' . $rule['mode'] );
    }

    public static function thumbnail( $id ) {
        $url = wp_get_attachment_image_url( $id, 'large' );
        return $url && wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ? $url : '';
    }

    public static function proof( $job ) {
        $draft = $job['third'];
        $token = $job['tokens'][1];
        $hits = (int) get_transient( 'mbrpe_third_hit_' . $token );
        $proof = '';
        if ( $hits && isset( $draft['rules'] ) ) {
            $id = str_replace( '-', '', wp_generate_uuid4() );
            $value = array( 'revision'=>$job['revision'], 'user'=>$job['user'], 'draft'=>$draft );
            if ( set_transient( 'mbrpe_third_proof_' . $id, $value, 600 ) ) { $proof = $id; }
        }
        return compact( 'proof','hits' );
    }

    private static function change( $op, $input ) {
        if ( ! MBRPE_Smart::allowed() ) { self::fail( 'These controls are managed by the network.' ); }
        if ( get_option( self::LOCK ) && get_option( self::LOCK ) < time()-60 ) { delete_option( self::LOCK ); }
        if ( ! add_option( self::LOCK, time(), '', false ) ) { self::fail( 'Another rule change is in progress.' ); }
        try {
            $revision = MBRPE_Smart::revision();
            $old = self::rules();
            $rules = $old;
            $history = get_option( self::OPTION, array() )['history'] ?? array();
            if ( 'apply' === $op ) {
                $id = self::value( $input, 'proof' );
                $proof = preg_match( '/^[a-f0-9]{32}$/D', $id ) ? get_transient( 'mbrpe_third_proof_' . $id ) : false;
                if ( ! $proof || get_current_user_id() !== $proof['user'] || $proof['revision'] !== $revision || '1' !== ( $input['confirm'] ?? '' ) ) {
                    self::fail( 'The private test expired or settings changed. Test again and confirm.' );
                }
                $rules = $proof['draft']['rules'];
                $label = $proof['draft']['label'];
            } else {
                if ( $revision !== self::value( $input, 'revision' ) ) { self::fail( 'Settings changed. Refresh this page.' ); }
                if ( 'restore' === $op ) {
                    $entry = $history[ self::value( $input, 'id' ) ] ?? null;
                    if ( ! $entry ) { self::fail( 'Restore point unavailable.' ); }
                    $rules = $entry['rules'];
                    $label = 'Restore previous rules';
                } elseif ( 'remove' === $op ) {
                    $kind = self::value( $input, 'kind' );
                    $key = self::value( $input, 'key' );
                    if ( ! isset( $rules[ $kind ][ $key ] ) ) { self::fail( 'Rule unavailable.' ); }
                    unset( $rules[ $kind ][ $key ] );
                    $label = 'Load normally · ' . $key;
                } else { self::fail( 'Unknown action.' ); }
            }
            if ( $old === $rules ) { self::fail( 'Those rules are already active.' ); }
            // Store the restore point and the corresponding rules in a single option write.
            $snapshot = array( 'time'=>time(), 'label'=>$label, 'rules'=>$old );
            $history = array_slice( array( wp_generate_uuid4()=>$snapshot ) + $history, 0, 8, true );
            $revision = wp_generate_uuid4();
            if ( ! update_option( self::OPTION, compact( 'rules','history','revision' ), false ) ) { self::fail( 'The rules and restore point could not be saved.' ); }
            if ( 'apply' === $op ) { delete_transient( 'mbrpe_third_proof_' . $id ); }
        } finally {
            delete_option( self::LOCK );
        }
        MBRPE_Page_Cache_Purge::purge_all( 'third-party' );
    }

    public static function process( $input ) {
        $op = self::value( $input, 'op' );
        if ( 'discard' === $op ) {
            $id = self::value( $input, 'proof' );
            $proof = preg_match( '/^[a-f0-9]{32}$/D', $id ) ? get_transient( 'mbrpe_third_proof_' . $id ) : false;
            if ( $proof && get_current_user_id() === $proof['user'] ) { delete_transient( 'mbrpe_third_proof_' . $id ); }
        } elseif ( 'scan' === $op ) {
            $path = MBRPE_Guardian_Scan::path( self::value( $input, 'path' ) );
            if ( ! $path ) { self::fail( 'Enter a public page on this site without a query string.' ); }
            $row = MBRPE_Guardian_Scan::check( $path, time() );
            if ( ! empty( $row['error'] ) ) { self::fail( $row['error'] ); }
            MBRPE_Third_Insights::record( $path, $row['third'] );
        } elseif ( 'limits' === $op || 'ignore' === $op ) {
            $prefs = MBRPE_Third_Insights::prefs();
            if ( 'limits' === $op ) {
                foreach ( array( 'requests'=>500,'kib'=>100000,'growth'=>1000 ) as $key=>$max ) {
                    $prefs[ $key ] = self::number( $input, $key, 1, $max );
                }
            } else {
                $host = self::value( $input, 'host' );
                if ( ! MBRPE_Third_Insights::external( $host ) ) { self::fail( 'Invalid domain.' ); }
                if ( isset( $prefs['ignored'][ $host ] ) ) { unset( $prefs['ignored'][ $host ] ); }
                else { $prefs['ignored'] = array_slice( array( $host=>true ) + $prefs['ignored'], 0, 100, true ); }
            }
            update_option( MBRPE_Third_Insights::PREFS, $prefs, false );
        } elseif ( 'dismiss' === $op || 'clear' === $op ) {
            $data = MBRPE_Third_Insights::data();
            if ( 'clear' === $op ) { delete_option( MBRPE_Third_Insights::OPTION ); }
            else {
                unset( $data['alerts'][ self::value( $input, 'id' ) ] );
                update_option( MBRPE_Third_Insights::OPTION, $data, false );
            }
        } else { self::change( $op, $input ); }
    }

    public static function ajax() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_send_json_error( array( 'message'=>'Administrator access required.' ), 403 );
        }
        check_ajax_referer( 'mbrpe_third_' . get_current_blog_id(), 'nonce' );
        try { self::process( wp_unslash( $_POST ) ); }
        catch ( RuntimeException $e ) { wp_send_json_error( array( 'message'=>$e->getMessage() ) ); return; }
        wp_send_json_success( array() );
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $rules = self::rules();
        $history = get_option( self::OPTION, array() )['history'] ?? array();
        foreach ( $history as &$h ) { unset( $h['rules'] ); }
        unset( $h );
        $paths = array();
        foreach ( MBRPE_Asset_Manager::page_choices() as $url=>$name ) {
            $paths[ MBRPE_Guardian_Scan::path( $url ) ] = $name;
        }
        $guardian = MBRPE_Guardian::config();
        foreach ( $guardian['paths'] as $path ) { $paths[ $path ] = $paths[ $path ] ?? $path; }
        $config = compact( 'tab','rules','history','paths' ) + array(
            'ajax'=>admin_url( 'admin-ajax.php' ), 'nonce'=>wp_create_nonce( 'mbrpe_third_' . get_current_blog_id() ),
            'lab'=>wp_create_nonce( 'mbrpe_lab_' . get_current_blog_id() ), 'revision'=>MBRPE_Smart::revision(),
            'prefs'=>MBRPE_Third_Insights::prefs(), 'frequency'=>$guardian['frequency'], 'watch'=>$guardian['paths'],
            'allowed'=>MBRPE_Smart::allowed(), 'processor'=>class_exists( 'WP_HTML_Tag_Processor' ),
        ) + MBRPE_Third_Insights::data();
        require MBRPE_PLUGIN_DIR . 'includes/admin/tabs/third.php';
    }
}


<?php
/** Browser-assisted asset reports, per-user changes and exact-page restore points. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Asset_Lab {
    const TABS = array( 'asset-dashboard', 'asset-profiler', 'asset-unused', 'asset-critical', 'asset-deps', 'asset-sandbox' );
    const INDEX = 'mbrpe_al_index';
    const RESTORE = 'mbrpe_al_restore';
    const VIEWS = array( 'desktop', 'mobile' );

    public static function register() {
        add_action( 'wp_ajax_mbrpe_asset_lab', array( __CLASS__, 'ajax' ) );
    }

    public static function render( $tab ) {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $pages = array();
        foreach ( MBRPE_Asset_Manager::page_choices() as $url => $label ) {
            $key = MBRPE_Guardian_Scan::path( $url );
            if ( $key ) { $pages[ $key ] = $label; }
        }
        $index = get_option( self::INDEX, array() );
        $path = is_string( $_GET['asset_page'] ?? null ) ? MBRPE_Guardian_Scan::path( wp_unslash( $_GET['asset_page'] ) ) : '';
        $config = array(
            'tab' => $tab, 'pages' => $pages, 'tabs' => array_intersect_key( MBRPE_Admin::get_tab_labels(), array_flip( self::TABS ) ),
            'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'mbrpe_al_' . get_current_blog_id() ),
            'path' => $path ?: ( array_key_first( $index ) ?: MBRPE_Guardian_Scan::path( '/' ) ),
            'edit' => MBRPE_Smart::allowed(), 'css' => current_user_can( 'unfiltered_html' ),
        );
        echo '<div class="mbr-performance-section mbr-smart" id="mbr-asset-lab" data-config="' . esc_attr( wp_json_encode( $config ) ) . '"><h2>'
            . esc_html( $config['tabs'][ $tab ] ) . '</h2><div id="al-app">Loading asset tools…</div></div>';
    }

    public static function ajax() {
        check_ajax_referer( 'mbrpe_al_' . get_current_blog_id(), 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_send_json_error( 'Administrator access required.', 403 );
        }
        try {
            $raw = $_POST['payload'] ?? '';
            self::check( is_string( $raw ) && strlen( $raw ) <= 450000, 'Request too large. Try fewer stylesheets.' );
            $in = json_decode( wp_unslash( $raw ), true, 16 );
            self::check( is_array( $in ) && is_string( $in['path'] ?? null ), 'Choose a page.' );
            wp_send_json_success( self::dispatch( $in ) );
        } catch ( RuntimeException $e ) {
            wp_send_json_error( $e->getMessage() );
        }
    }

    private static function check( $ok, $message ) {
        if ( ! $ok ) { throw new RuntimeException( $message ); }
    }

    private static function key( $path ) {
        return 'mbrpe_al_d_' . get_current_user_id() . '_' . md5( $path );
    }

    private static function state( $path, $draft, $revision ) {
        $index = get_option( self::INDEX, array() );
        $report = isset( $index[ $path ] ) ? get_option( 'mbrpe_al_page_' . md5( $path ), null ) : null;
        $rules = MBRPE_Asset_Manager::rules();
        $entry = $rules[ $path ] ?? array();
        $restore = get_option( self::RESTORE, array() )[ $path ] ?? array();
        return array(
            'path' => $path, 'report' => $report, 'index' => $index,
            'fresh' => $report && $report['revision'] === $revision,
            'draft' => $draft ?: null, 'current' => $entry['rule']['generated'] ?? array(),
            'rollback' => $restore && $restore['hash'] === hash( 'sha256', serialize( $entry ) ) ? $restore['id'] : '',
        );
    }

    private static function issue( $path, $op, $draft, $revision ) {
        $steps = 'scan' === $op ? array( 'scan' ) : ( 'css' === $op ? array( 'css' ) : array( 'before', 'after' ) );
        $jobs = array();
        $group = wp_generate_uuid4();
        foreach ( 'scan' === $op ? array( 'desktop' ) : self::VIEWS as $view ) {
            foreach ( $steps as $mode ) {
                $token = MBRPE_Smart_Preview::issue( array( $path ), array(), true, 'current' );
                $job = compact( 'mode', 'view', 'path', 'revision', 'group' );
                $job['user'] = get_current_user_id();
                $job['draft'] = $draft['id'] ?? '';
                if ( 'after' === $mode ) { $job['rule'] = $draft['rule']; }
                self::check( $token && set_transient( 'mbrpe_al_visit_' . $token, $job, 600 ), 'Could not prepare the preview.' );
                $url = add_query_arg( 'mbrpe_smart', $token, MBRPE_RUM_Fixes::page_url( $path ) );
                $jobs[] = compact( 'url', 'token', 'mode', 'view' );
            }
        }
        return $jobs;
    }

    private static function collect( $in, $path, $revision, $draft, $op ) {
        $tokens = $in['tokens'] ?? array();
        $wanted = array( 'report' => array( 'desktop-scan' ), 'generate' => array( 'desktop-css', 'mobile-css' ),
            'seal' => array( 'desktop-before', 'desktop-after', 'mobile-before', 'mobile-after' ) );
        self::check( is_array( $tokens ) && count( $tokens ) === count( $wanted[ $op ] ), 'Run the full test.' );
        $out = array();
        foreach ( $tokens as $i => $token ) {
            self::check( is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/D', $token ), 'Invalid preview.' );
            $key = 'mbrpe_al_visit_' . $token;
            $job = get_transient( $key );
            $proof = get_transient( 'mbrpe_al_proof_' . $token );
            $group = $group ?? ( $job['group'] ?? '' );
            self::check( $proof && $job && $job['revision'] === $revision && $job['path'] === $path
                && $job['user'] === get_current_user_id() && $group === $job['group']
                && $job['draft'] === ( $draft['id'] ?? '' )
                && ( $wanted[ $op ][ $i ] ?? '' ) === $job['view'] . '-' . $job['mode'],
                'Incomplete or expired preview. Check the page footer and start a new test.' );
            $out[] = $proof;
            delete_transient( $key );
            delete_transient( 'mbrpe_al_proof_' . $token );
            MBRPE_Smart_Preview::revoke( $token );
        }
        return $out;
    }

    private static function report( $path, $revision, $proof, $in ) {
        $signals = array_values( array_intersect( array( 'contact','form','slider','gallery','map','shop','widget' ),
            array_filter( (array) ( $in['signals'] ?? array() ), 'is_string' ) ) );
        $items = array();
        $bytes = array( 'scripts' => 0, 'styles' => 0 );
        $time = time();
        $files = array();
        $blocked = array_slice( array_filter( (array) ( $in['blockers'] ?? array() ), 'is_string' ), 0, 300 );
        foreach ( array( 'scripts', 'styles' ) as $kind ) {
            foreach ( $proof[ $kind ] as $handle => $item ) {
                $item['handle'] = (string) $handle;
                $item['kind'] = $kind;
                $item['blocking'] = $item['file'] && in_array( $item['file'], $blocked, true );
                $items[] = $item;
                if ( $item['printed'] && $item['file'] ) {
                    $files[] = $item['signature'];
                    $bytes[ $kind ] += (int) $item['bytes'];
                }
            }
        }
        $blocking = max( 0, min( 1500, (int) ( $in['blocking'] ?? 0 ) ) );
        $estimated = ! empty( $in['estimated'] );
        $id = wp_generate_uuid4();
        $data = compact( 'items', 'signals', 'revision', 'blocking', 'estimated', 'time', 'id' );
        $index = get_option( self::INDEX, array() );
        $history = $index[ $path ]['history'] ?? array();
        array_unshift( $history, compact( 'time', 'bytes', 'blocking' ) );
        $index = array( $path => array( 'history' => array_slice( $history, 0, 12 ), 'files' => $files ) ) + $index;
        self::check( update_option( 'mbrpe_al_page_' . md5( $path ), $data, false ), 'Could not save the asset inventory.' );
        update_option( self::INDEX, array_slice( $index, 0, 30, true ), false );
        foreach ( array_keys( array_slice( $index, 30, null, true ) ) as $old ) { delete_option( 'mbrpe_al_page_' . md5( $old ) ); }
    }

    /** Only accept CSS for eligible local styles present at both viewport widths. */
    public static function candidates( $proofs, $views, $rule ) {
        $result = array();
        $size = 0;
        foreach ( $proofs[0]['styles'] as $handle => $item ) {
            $other = $proofs[1]['styles'][ $handle ] ?? null;
            if ( empty( $item['stamp'] ) || $item['reason'] || ! $other || $other['reason'] || $item['stamp'] !== ( $other['stamp'] ?? '' )
                || isset( $rule['styles'][ $handle ] ) ) { continue; }
            $css = '';
            foreach ( self::VIEWS as $view ) {
                $sheet = $views[ $view ][ $handle ] ?? null;
                if ( ! is_array( $sheet ) || ( $sheet['path'] ?? null ) !== $item['file'] || ! is_string( $sheet['css'] ?? null ) ) { continue 2; }
                $part = trim( $sheet['css'] );
                if ( ! $part || preg_match( '~<|\\\\|/\*|url\s*\(|@import|expression\s*\(|javascript:|image-set\s*\(~i', $part )
                    || MBRPE_Critical_CSS::sanitise_css( $part ) !== $part ) { continue 2; }
                $css .= ( 'mobile' === $view ? '@media (max-width:782px)' : '@media (min-width:783px)' ) . '{' . $part . "}\n";
            }
            $size += strlen( $css );
            self::check( $size <= 49152, 'The candidate exceeds 48 KB. Choose fewer sheets or use manual Critical CSS.' );
            $result[ $handle ] = array( 'stamp' => $item['stamp'], 'css' => $css );
        }
        self::check( $result, 'No safe local sheet had matching visible rules at both widths. Full styles are unchanged.' );
        return $result;
    }

    private static function save( $path, $rules, $in, $draft ) {
        $restore = get_option( self::RESTORE, array() );
        $entry = $rules[ $path ] ?? array();
        $previous = $restore[ $path ] ?? null;
        $apply = 'apply' === $in['op'];
        if ( $apply ) {
            self::check( ! empty( $draft['sealed'] ) && $draft['sealed'] > time() && true === ( $in['reviewed'] ?? false ),
                'Compare and review both sizes before applying.' );
            self::check( $entry || count( $rules ) < MBRPE_Asset_Manager::LIMIT, 'Asset Manager page limit reached.' );
            $rules[ $path ] = array( 'rule' => $draft['rule'], 'previous' => $entry['rule'] ?? array(), 'time' => time() );
            $restore[ $path ] = array( 'entry' => $entry, 'hash' => hash( 'sha256', serialize( $rules[ $path ] ) ), 'id' => wp_generate_uuid4() );
            self::check( update_option( self::RESTORE, $restore, false ), 'Could not create a restore point.' );
        } else {
            self::check( $previous && $previous['id'] === ( $in['restore'] ?? '' ) && $previous['hash'] === hash( 'sha256', serialize( $entry ) ),
                'This page has changed since the last test. Review its current rules.' );
            if ( $previous['entry'] ) { $rules[ $path ] = $previous['entry']; }
            else { unset( $rules[ $path ] ); }
        }
        if ( ! update_option( MBRPE_Asset_Manager::OPTION, $rules, false ) ) {
            if ( $apply ) {
                if ( $previous ) { $restore[ $path ] = $previous; } else { unset( $restore[ $path ] ); }
                update_option( self::RESTORE, $restore, false );
            }
            throw new RuntimeException( 'Page rules could not be saved.' );
        }
        if ( ! $apply ) {
            unset( $restore[ $path ] );
            update_option( self::RESTORE, $restore, false );
        }
        delete_transient( self::key( $path ) );
        MBRPE_Page_Cache_Purge::purge_url( MBRPE_RUM_Fixes::page_url( $path ) );
    }

    public static function dispatch( $in ) {
        $op = $in['op'] ?? '';
        $path = MBRPE_Guardian_Scan::path( $in['path'] );
        self::check( $path && MBRPE_RUM_Fixes::page_url( $path ), 'Use a public path on this site without query parameters.' );
        $revision = MBRPE_Smart::revision();
        $key = self::key( $path );
        $draft = get_transient( $key );
        if ( $draft && $draft['revision'] !== $revision ) { $draft = false; }
        if ( 'state' === $op ) { return self::state( $path, $draft, $revision ); }
        if ( 'scan' === $op ) { return self::issue( $path, $op, $draft, $revision ); }
        if ( 'report' === $op ) {
            self::report( $path, $revision, self::collect( $in, $path, $revision, $draft, $op )[0], $in );
            return self::state( $path, $draft, $revision );
        }
        self::check( MBRPE_Smart::allowed(), 'Local changes are unavailable on this site.' );
        self::check( ( $in['draft'] ?? '' ) === ( $draft['id'] ?? '' ), 'Draft expired or changed. Refresh and review the page again.' );
        $rules = MBRPE_Asset_Manager::rules();
        $live = $rules[ $path ]['rule'] ?? array();
        $rule = $draft['rule'] ?? $live;
        $changes = $draft['changes'] ?? array();
        if ( in_array( $op, array( 'css', 'generate' ), true ) || isset( $changes['generated'] )
            || ( 'rollback' === $op && isset( get_option( self::RESTORE, array() )[ $path ]['entry']['rule']['generated'] ) ) ) {
            self::check( current_user_can( 'unfiltered_html' ), 'Critical CSS requires permission to save unfiltered HTML.' );
        }
        if ( 'discard' === $op ) {
            delete_transient( $key );
            return self::state( $path, false, $revision );
        }
        if ( 'css' === $op ) { return self::issue( $path, $op, $draft, $revision ); }
        if ( 'stage' === $op ) {
            $report = get_option( 'mbrpe_al_page_' . md5( $path ) );
            self::check( $report && $report['revision'] === $revision && $report['time'] >= time() - 1800
                && $report['id'] === ( $in['report'] ?? '' ), 'Run a fresh scan before testing this file.' );
            $match = false;
            foreach ( $report['items'] as $item ) {
                if ( $item['signature'] !== ( $in['file'] ?? '' ) || $item['reason'] ) { continue; }
                $kind = $item['kind'];
                $name = $item['handle'];
                self::check( 'styles' !== $kind || ! isset( $rule['generated'][ $name ] ), 'This sheet has Critical CSS. Keep its full fallback.' );
                $changes[ $kind ][ $name ] = $rule['guarded'][ $kind ][ $name ] = true;
                $rule[ $kind ][ $name ] = $item['signature'];
                $match = true;
                break;
            }
            self::check( $match, 'This asset is protected or absent.' );
        } elseif ( 'generate' === $op ) {
            $proofs = self::collect( $in, $path, $revision, $draft, $op );
            $rule['generated'] = self::candidates( $proofs, $in['views'] ?? array(), $rule );
            $changes['generated'] = array_fill_keys( array_keys( $rule['generated'] ), true );
        } elseif ( 'rollback' === $op || ( 'apply' === $op && $draft ) ) {
            self::save( $path, $rules, $in, $draft );
            return self::state( $path, false, MBRPE_Smart::revision() );
        } elseif ( 'compare' === $op && $draft ) {
            // Invalidate older approvals and tickets, including tests running in another tab.
            $draft['id'] = wp_generate_uuid4();
            unset( $draft['sealed'] );
            self::check( set_transient( $key, $draft, 1200 ), 'Could not start a new comparison.' );
            return array( 'jobs' => self::issue( $path, $op, $draft, $revision ), 'id' => $draft['id'] );
        } elseif ( 'seal' === $op && $draft ) {
            $proofs = self::collect( $in, $path, $revision, $draft, $op );
            foreach ( array( 1, 3 ) as $i ) {
                foreach ( $changes as $kind => $names ) {
                    self::check( ! array_diff_key( $names, $proofs[ $i ]['effects'][ $kind ] ?? array() ),
                        'A requested change did not run at both widths. Check dependencies, CSS exclusions and page rules.' );
                }
            }
            self::check( true === ( $in['clean'] ?? false ), 'New errors or missing error counters. Review both views and retest.' );
            $draft['sealed'] = time() + 600;
        } else {
            throw new RuntimeException( 'Choose a change first or refresh this page.' );
        }
        if ( 'seal' !== $op ) {
            self::check( $rule !== $live, 'These rules already match the live version.' );
            $draft = compact( 'rule', 'changes', 'revision' ) + array( 'id' => wp_generate_uuid4() );
        }
        self::check( set_transient( $key, $draft, 1200 ), 'Could not store your private draft.' );
        return self::state( $path, $draft, $revision );
    }
}


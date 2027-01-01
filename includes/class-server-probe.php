<?php
/** Request-local measurements for a single authenticated, uncached public-page preview. */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Server_Probe {
    private $token;
    private $site;
    private $active = false;
    private $plugins = array();
    private $stack = array();
    private $wrapped = array();
    private $sql = array();
    private $sql_ms = 0;
    private $timed = 0;
    private $requests = array();
    private $pending = array();
    private $limited = false;
    private $public_page = false;
    const HOOKS = array(
        'after_setup_theme','init','wp_loaded','parse_request','pre_get_posts','posts_results',
        'the_posts','wp','template_redirect','template_include','wp_enqueue_scripts','wp_head',
        'wp_body_open','the_content','the_title','render_block','do_shortcode_tag','wp_footer',
        'wp_print_scripts','wp_print_styles','wp_print_footer_scripts','get_header','get_footer',
    );

    /** Called only after Smart Preview has checked the path, user, capability and settings revision. */
    public static function begin( $token, $path ) {
        $job = get_transient( 'mbrpe_srv_' . $token );
        if ( ! $job || 'ready' !== $job['state'] || ! self::valid( $job, $path )
            || ! hash_equals( $token, (string) ( $_SERVER['HTTP_X_MBR_PROFILE'] ?? '' ) ) ) { return; }
        MBRPE_Smart_Preview::revoke( $token );
        $job['state'] = 'running';
        if ( ! set_transient( 'mbrpe_srv_' . $token, $job, 120 ) ) { return; }
        $probe = new self();
        $probe->token = $token;
        $probe->site = get_current_blog_id();
        $probe->active = true;
        if ( ! defined( 'SAVEQUERIES' ) ) { define( 'SAVEQUERIES', true ); }
        add_filter( 'log_query_custom_data', array( $probe,'query' ), 10, 3 );
        add_filter( 'pre_http_request', array( $probe,'http_start' ), PHP_INT_MAX, 3 );
        add_action( 'http_api_debug', array( $probe,'http_end' ), 10, 5 );
        add_action( 'all', array( $probe,'instrument' ), PHP_INT_MAX, 1 );
        add_action( 'wp', array( $probe,'check_page' ), 1 );
        add_action( 'shutdown', array( $probe,'finish' ), 0 );
    }

    public static function valid( $job, $path ) {
        return $job && $job['expires'] > time() && $job['user'] === get_current_user_id()
            && $job['path'] === $path && current_user_can( 'manage_options' );
    }

    public function check_page() {
        if ( is_404() || is_preview() || is_search() || is_feed() || is_embed() || is_trackback() ) { return; }
        if ( is_singular() ) {
            $post = get_queried_object();
            if ( ! $post || ! is_post_publicly_viewable( $post ) || $post->post_password ) { return; }
        }
        $this->public_page = true;
    }

    public static function owner( $file ) {
        if ( ! $file ) { return ''; }
        $file = str_replace( '\\', '/', $file );
        foreach ( array( 'WP_PLUGIN_DIR','WPMU_PLUGIN_DIR' ) as $constant ) {
            if ( ! defined( $constant ) ) { continue; }
            $base = rtrim( str_replace( '\\','/', constant( $constant ) ), '/' ) . '/';
            if ( 0 !== strpos( $file, $base ) ) { continue; }
            $name = explode( '/', substr( $file, strlen( $base ) ) )[0];
            return preg_match( '/^[a-z0-9_.-]{1,90}$/iD', $name ) ? preg_replace( '/\.php$/i', '', $name ) : '';
        }
        return '';
    }

    public static function reflect( $fn ) {
        try {
            if ( is_string( $fn ) && false !== strpos( $fn, '::' ) ) { $fn = explode( '::', $fn, 2 ); }
            if ( is_array( $fn ) ) { return new ReflectionMethod( $fn[0], $fn[1] ); }
            if ( is_object( $fn ) && ! ( $fn instanceof Closure ) ) { return new ReflectionMethod( $fn, '__invoke' ); }
            return new ReflectionFunction( $fn );
        } catch ( Throwable $e ) { return null; }
    }

    private function caller() {
        foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 24 ) as $frame ) {
            if ( empty( $frame['file'] ) || __FILE__ === $frame['file'] ) { continue; }
            $plugin = self::owner( $frame['file'] );
            if ( $plugin && 'sqlite-database-integration' !== $plugin ) { return $plugin; }
        }
        return '';
    }

    private function init_plugin( $name ) {
        if ( ! isset( $this->plugins[ $name ] ) ) {
            $this->plugins[ $name ] = array( 'name'=>$name, 'ms'=>0, 'calls'=>0, 'queries'=>0, 'hooks'=>array() );
        }
    }

    /** Wrap only selected callbacks for this request. Retain WP's keys, priorities and argument counts. */
    public function instrument( $hook ) {
        global $wp_filter;
        if ( ! $this->active || ! in_array( $hook, self::HOOKS, true ) || empty( $wp_filter[ $hook ]->callbacks ) ) { return; }
        foreach ( $wp_filter[ $hook ]->callbacks as $priority=>$callbacks ) {
            foreach ( $callbacks as $key=>$entry ) {
                $fn = $entry['function'];
                if ( isset( $this->wrapped[ $hook ][ $priority ][ $key ] ) ) { continue; }
                $this->wrapped[ $hook ][ $priority ][ $key ] = true;
                $ref = self::reflect( $fn );
                if ( ! $ref || $ref->returnsReference() || __FILE__ === $ref->getFileName() ) { continue; }
                $plugin = self::owner( $ref->getFileName() );
                if ( ! $plugin ) { continue; }
                foreach ( $ref->getParameters() as $param ) { if ( $param->isPassedByReference() ) { continue 2; } }
                $wp_filter[ $hook ]->callbacks[ $priority ][ $key ]['function'] = function( ...$args ) use ( $fn, $plugin, $hook ) {
                    if ( ! $this->active ) { return $fn( ...$args ); }
                    $this->stack[] = 0;
                    $start = microtime( true );
                    try { return $fn( ...$args ); }
                    finally {
                        $elapsed = ( microtime( true ) - $start ) * 1000;
                        $own = max( 0, $elapsed - array_pop( $this->stack ) );
                        if ( $this->stack ) { $this->stack[ count( $this->stack ) - 1 ] += $elapsed; }
                        $this->init_plugin( $plugin );
                        $p = &$this->plugins[ $plugin ];
                        ++$p['calls'];
                        $p['ms'] += $own;
                        $p['hooks'][ $hook ] = ( $p['hooks'][ $hook ] ?? 0 ) + $own;
                    }
                };
            }
        }
    }

    /** SQL stays in memory. Group exact repeats and retain only an operation and a known table family. */
    public static function operation( $sql ) {
        $verb = preg_match( '/^\s*(SELECT|UPDATE|INSERT|REPLACE|DELETE|SHOW|DESCRIBE)\b/i', $sql, $m ) ? strtoupper( $m[1] ) : 'Other';
        if ( preg_match( '/\b(?:FROM|UPDATE|INTO|JOIN)\s+' . chr(96) . '?[a-z0-9_]*_(postmeta|posts|options|termmeta|terms|comments|usermeta|users|commentmeta|term_relationships|term_taxonomy)\b/i', $sql, $m ) ) {
            return $verb . ' · ' . strtolower( $m[1] );
        }
        return $verb . ' · other table';
    }

    public function query( $data, $sql, $seconds ) {
        if ( ! $this->active ) { return $data; }
        $ms = max( 0, $seconds * 1000 );
        ++$this->timed;
        $this->sql_ms += $ms;
        $owner = $this->caller();
        if ( $owner ) { $this->init_plugin( $owner ); ++$this->plugins[ $owner ]['queries']; }
        $key = md5( $owner . "\0" . $sql );
        if ( ! isset( $this->sql[ $key ] ) ) {
            if ( count( $this->sql ) >= 1500 ) { $this->limited = true; return $data; }
            $this->sql[ $key ] = array( 'operation'=>self::operation( $sql ),'plugin'=>$owner,'count'=>0,'ms'=>0,'max'=>0 );
        }
        $r = &$this->sql[ $key ];
        ++$r['count'];
        $r['ms'] += $ms;
        $r['max'] = max( $ms, $r['max'] );
        return $data;
    }

    public function http_start( $result, $args, $url ) {
        if ( $this->active && false === $result ) {
            $this->pending[ md5( $url ) ][] = array( $this->caller(), microtime( true ) );
        }
        return $result;
    }

    public function http_end( $response, $context, $transport, $args, $url ) {
        $key = md5( $url );
        if ( ! $this->active || 'response' !== $context || empty( $this->pending[ $key ] ) ) { return; }
        list( $plugin, $start ) = array_pop( $this->pending[ $key ] );
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        if ( ! $host || $host === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) { return; }
        if ( ! preg_match( '/^[a-z0-9.-]{1,253}$/D', $host ) || filter_var( $host, FILTER_VALIDATE_IP ) ) { $host = 'Hidden host'; }
        $host = preg_replace( '/[a-z0-9_-]{28,}(?=\.|$)/','redacted',$host );
        $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
        $state = is_wp_error( $response ) ? 'Error' : ( $code ? (string) $code : 'No status' );
        $key = $host . '|' . $plugin . '|' . $state;
        if ( ! isset( $this->requests[ $key ] ) ) {
            if ( count( $this->requests ) >= 100 ) { $this->limited = true; return; }
            $this->requests[ $key ] = array( 'host'=>$host,'plugin'=>$plugin,'status'=>$state,'bad'=>is_wp_error( $response ) || $code>=400,'count'=>0,'ms'=>0,'max'=>0,'repeat'=>0,'seen'=>array() );
        }
        $r = &$this->requests[ $key ];
        $endpoint = md5( ( $args['method'] ?? 'GET' ) . $url );
        if ( isset( $r['seen'][ $endpoint ] ) ) { ++$r['repeat']; }
        $r['seen'][ $endpoint ] = true;
        ++$r['count'];
        $ms = ( microtime( true ) - $start ) * 1000;
        $r['ms'] += $ms;
        $r['max'] = max( $ms, $r['max'] );
    }

    private static function ranked( $rows, $limit ) {
        usort( $rows, static function( $a,$b ){ return $b['ms'] <=> $a['ms']; } );
        $rows = array_slice( $rows,0,$limit );
        foreach ( $rows as &$row ) {
            unset( $row['seen'] );
            $row['ms'] = round( $row['ms'],2 );
            if ( isset( $row['max'] ) ) { $row['max'] = round( $row['max'],2 ); }
            if ( isset( $row['hooks'] ) ) {
                arsort( $row['hooks'] );
                $row['hooks'] = array_map( static function( $v ){ return round( $v,2 ); }, $row['hooks'] );
            }
        }
        return $rows;
    }

    public function finish() {
        global $wpdb;
        $this->active = false;
        $elapsed = ( microtime( true ) - $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000;
        $peak = memory_get_peak_usage( true );
        $total = (int) $wpdb->num_queries;
        $status = http_response_code();
        if ( ! $this->public_page || ( $status && 200 !== $status ) || $this->site !== get_current_blog_id() ) { return; }
        $job = get_transient( 'mbrpe_srv_' . $this->token );
        if ( ! $job || 'running' !== $job['state'] || $job['expires'] <= time() ) { return; }
        $findings = array_filter( $this->sql, static function( $r ){ return $r['count'] > 1 || $r['max'] >= 50; } );
        $job['state'] = 'complete';
        $job['result'] = array(
            'path'=>$job['path'],'time'=>time(),'php'=>round( $elapsed,1 ),'peak'=>$peak,
            'limit'=>wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ),'total'=>$total,
            'timed'=>$this->timed,'sql'=>$this->timed ? round( $this->sql_ms,2 ) : null,
            'plugins'=>self::ranked( $this->plugins,50 ),'http'=>self::ranked( $this->requests,100 ),
            'queries'=>self::ranked( $findings,30 ),
            'limited'=>$this->limited || count( $findings ) > 30 || count( $this->plugins ) > 50,
        );
        set_transient( 'mbrpe_srv_' . $this->token, $job, 120 );
    }
}


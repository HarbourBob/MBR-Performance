<?php
defined( 'ABSPATH' ) || exit;
$labels = MBRPE_Admin::get_tab_labels();
$labels['cache'] = __( 'Page Cache', 'mbr-performance' );
$labels['object'] = __( 'Object Cache', 'mbr-performance' );
$labels['inspector'] = __( 'Inspect a URL on Disk', 'mbr-performance' );
$labels['purges'] = __( 'Purge History', 'mbr-performance' );
$labels['guide'] = __( 'User Guide (PDF)', 'mbr-performance' );
$groups = array(
    __( 'Overview', 'mbr-performance' ) => array( 'dashboard', 'actions', 'assistant', 'reports', 'audit', 'smart', 'score', 'conflicts', 'overview' ),
    __( 'Core Web Vitals', 'mbr-performance' ) => MBRPE_Vitals::TABS,
    __( 'Performance Lab', 'mbr-performance' ) => MBRPE_Lab::TABS,
    __( 'CSS & JavaScript', 'mbr-performance' ) => MBRPE_Asset_Lab::TABS,
    __( 'Database Performance', 'mbr-performance' ) => array_merge( MBRPE_DB_Manager::TABS, array( 'database' ) ),
    __( 'Server Performance', 'mbr-performance' ) => MBRPE_Server::TABS,
    __( 'Third-Party Manager', 'mbr-performance' ) => MBRPE_Third_Party::TABS,
    __( 'Intelligence', 'mbr-performance' ) => array( 'intelligence', 'doctor', 'guardian', 'rum' ),
    __( 'Optimisation', 'mbr-performance' ) => array( 'core', 'javascript', 'css', 'fonts', 'preloading' ),
    __( 'Caching', 'mbr-performance' ) => array_merge( MBRPE_Cache_Intelligence::TABS, array( 'cache', 'object', 'inspector', 'purges' ) ),
    __( 'Media', 'mbr-performance' ) => array_merge( MBRPE_Media::TABS, array( 'lazy-loading', 'webp', 'orphaned-media' ) ),
    __( 'Advanced', 'mbr-performance' ) => array( 'assets', 'server-headers', 'woocommerce' ),
    __( 'Management', 'mbr-performance' ) => array( 'diagnostics', 'history', 'guide' ),
);
$base = '?page=mbr-performance&tab=';
$links = array(
    'object' => $base . 'cache#cache_memcached_enabled',
    'inspector' => $base . 'overview#mbrpe-inspector',
    'purges' => $base . 'overview#mbrpe-purges',
    'guide' => MBRPE_PLUGIN_URL . 'MBR-Performance-User-Guide-v' . MBRPE_VERSION . '.pdf',
);
$index = require __DIR__ . '/settings-index.php';
?>
<nav class="mbr-tools" aria-label="<?php esc_attr_e( 'Performance tools', 'mbr-performance' ); ?>" data-store="mbrpe.tools.<?php echo (int) get_current_blog_id() . '.' . (int) get_current_user_id(); ?>">
    <div class="mbr-tool-search" hidden>
        <label for="mbr-find"><?php esc_html_e( 'Find a setting', 'mbr-performance' ); ?></label>
        <input type="search" autocomplete="off" id="mbr-find" placeholder="<?php esc_attr_e( 'Search tools and settings', 'mbr-performance' ); ?>">
        <div class="mbr-matches" aria-live="polite" data-empty="<?php esc_attr_e( 'No matching settings', 'mbr-performance' ); ?>"></div>
    </div>
    <button class="mbr-browse" type="button" hidden aria-expanded="false"><?php esc_html_e( 'Browse tools', 'mbr-performance' ); ?></button>
    <div class="mbr-pins" hidden><strong><?php esc_html_e( 'Favourites', 'mbr-performance' ); ?></strong></div>
    <?php foreach ( $groups as $name => $items ) : ?>
    <details <?php if ( in_array( $active, $items, true ) || 'dashboard' === $items[0] ) { echo 'open'; } ?>>
        <summary><?php echo esc_html( $name ); ?></summary>
        <?php foreach ( $items as $slug ) : ?>
        <div class="mbr-tool" data-tool="<?php echo esc_attr( $slug ); ?>" data-index="<?php echo esc_attr( wp_json_encode( $index[ $slug ] ?? array() ) ); ?>">
            <a href="<?php echo esc_url( $links[ $slug ] ?? $base . $slug ); ?>" <?php if ( $active === $slug ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $labels[ $slug ] ); ?></a>
            <button type="button" hidden aria-pressed="false" aria-label="<?php echo esc_attr( sprintf( __( 'Favourite %s', 'mbr-performance' ), $labels[ $slug ] ) ); ?>">☆</button>
        </div>
        <?php endforeach; ?>
    </details>
    <?php endforeach; ?>
</nav>

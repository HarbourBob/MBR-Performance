<?php
/** Asset Manager lives outside the site settings form. */
defined( 'ABSPATH' ) || exit;
$messages = array(
    'invalid'   => __( 'Enter the final public address on this site without a query or fragment.', 'mbr-performance' ),
    'failed'    => __( 'No inventory returned. Check the final URL, loopback access and any upstream cache. Saved rules are unchanged.', 'mbr-performance' ),
    'scanned'   => __( 'Scan complete. Review each file before unloading it.', 'mbr-performance' ),
    'saved'     => __( 'Page rules saved. MBR cleared the page cache for this URL.', 'mbr-performance' ),
    'cleared'   => __( 'Page rules removed. This page follows site settings again.', 'mbr-performance' ),
    'unchanged' => __( 'No changes to save.', 'mbr-performance' ),
    'expired'   => __( 'The scan or saved rules changed. Scan again and review your choices.', 'mbr-performance' ),
    'limit'     => __( 'The limit is 100 pages. Remove a page rule before adding another.', 'mbr-performance' ),
    'error'     => __( 'Could not save the page rules. Try again.', 'mbr-performance' ),
);
$status = is_string( $_GET['assets_status'] ?? null ) ? $_GET['assets_status'] : '';
$nonce = wp_create_nonce( 'mbrpe_assets_' . get_current_blog_id() );
$kinds = array( 'scripts' => __( 'Scripts', 'mbr-performance' ), 'styles' => __( 'Styles', 'mbr-performance' ) );
$items = $inventory['items'] ?? array();
$all = array_merge( array_values( $items['scripts'] ?? array() ), array_values( $items['styles'] ?? array() ) );
$sizes = array_filter( array_column( $all, 'bytes' ), 'is_int' );
$owners = array_unique( array_column( $all, 'owner' ) );
natcasesort( $owners );
$paths = array_unique( array_merge( array_keys( $rules ), MBRPE_Guardian::config()['paths'] ) );
$target = MBRPE_RUM_Fixes::page_url( $path );
?>
<div class="mbr-performance-tab-content mbr-assets" id="mbr-assets">
    <section class="mbr-performance-section">
        <h2><?php esc_html_e( 'Asset Manager', 'mbr-performance' ); ?></h2>
        <a href="?page=mbr-performance&amp;tab=asset-dashboard&amp;asset_page=<?php echo esc_attr( rawurlencode( $path ) ); ?>">CSS &amp; JavaScript Intelligence →</a>
        <?php if ( isset( $messages[ $status ] ) ) : ?><p class="mbr-a-message" role="status"><?php echo esc_html( $messages[ $status ] ); ?></p><?php endif; ?>
        <?php if ( $editable ) : ?>
            <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
                <input type="hidden" name="action" value="mbrpe_assets">
                <input type="hidden" name="assets_nonce" value="<?php echo esc_attr( $nonce ); ?>">
                <label for="mbr-a-page"><?php esc_html_e( 'Choose a published page', 'mbr-performance' ); ?></label>
                <select id="mbr-a-page" name="chosen_page" style="display:block;width:100%;max-width:none">
                    <option value=""><?php esc_html_e( 'Use a custom URL', 'mbr-performance' ); ?></option>
                    <?php foreach ( self::page_choices() as $address => $title ) : ?>
                        <option value="<?php echo esc_attr( $address ); ?>"><?php echo esc_html( $title ); ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="mbr-a-path"><?php esc_html_e( 'Page URL or path', 'mbr-performance' ); ?></label>
                <input type="text" id="mbr-a-path" name="path" value="<?php echo esc_attr( $target ); ?>" style="display:block;width:100%;max-width:none" required>
                <button class="button button-primary" name="job" value="scan" type="submit"><?php esc_html_e( 'Scan page', 'mbr-performance' ); ?></button>
            </form>
        <?php endif; ?>
        <details class="mbr-a-pages" <?php if ( count( $paths ) < 7 ) { echo 'open'; } ?>>
            <summary><?php echo esc_html( sprintf( __( 'Saved rules (%d) and Guardian pages', 'mbr-performance' ), count( $rules ) ) ); ?></summary>
            <div class="mbr-a-actions">
                <?php foreach ( $paths as $link ) : ?>
                    <a href="<?php echo esc_url( self::url( $link ) ); ?>" <?php if ( $path === $link ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $link . ( isset( $rules[ $link ] ) ? ' · ' . __( 'Custom', 'mbr-performance' ) : '' ) ); ?></a>
                <?php endforeach; ?>
            </div>
        </details>
    </section>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="mbr-a-editor">
        <input type="hidden" name="action" value="mbrpe_assets">
        <input type="hidden" name="assets_nonce" value="<?php echo esc_attr( $nonce ); ?>">
        <input type="hidden" name="path" value="<?php echo esc_attr( $path ); ?>">
        <input type="hidden" name="inventory" value="<?php echo esc_attr( $inventory['id'] ?? '' ); ?>">
        <input type="hidden" name="revision" value="<?php echo esc_attr( self::revision( $entry ) ); ?>">
        <section class="mbr-performance-section">
            <h2><?php echo esc_html( sprintf( __( 'Page assets · %s', 'mbr-performance' ), $path ) ); ?></h2>
            <?php if ( $inventory ) : ?>
                <div class="mbr-a-stats">
                    <?php foreach ( $kinds as $kind => $label ) : ?>
                        <div><strong><?php echo esc_html( number_format_i18n( count( $items[ $kind ] ?? array() ) ) ); ?></strong> <?php echo esc_html( $label ); ?></div>
                    <?php endforeach; ?>
                    <div><strong><?php echo esc_html( $sizes ? size_format( array_sum( $sizes ), 1 ) : '—' ); ?></strong> <?php echo esc_html( sprintf( __( 'Local size · %1$d of %2$d files', 'mbr-performance' ), count( $sizes ), count( $all ) ) ); ?></div>
                </div>
                <p><?php echo esc_html( sprintf( __( 'Scanned at %s as a logged-out visitor, before page rules and combining. The list expires after 20 minutes.', 'mbr-performance' ), wp_date( 'H:i', $inventory['time'] ) ) ); ?></p>
                <p><?php esc_html_e( 'Each handle is a name WordPress uses for a script or stylesheet. Unloading it also removes its attached code. Hard-coded tags, script modules and dynamic downloads may be absent. A dash means the file size is unknown.', 'mbr-performance' ); ?></p>
                <?php if ( ! $all ) : ?><p><?php esc_html_e( 'No classic enqueued assets found.', 'mbr-performance' ); ?></p><?php endif; ?>
                <?php if ( max( count( $items['scripts'] ?? array() ), count( $items['styles'] ?? array() ) ) >= self::MAX_ASSETS ) : ?>
                    <p><?php esc_html_e( 'The list is limited to 300 handles of each type.', 'mbr-performance' ); ?></p>
                <?php endif; ?>
                <div id="mbr-a-tools" hidden>
                    <div class="mbr-a-actions">
                        <input type="search" id="mbr-a-search" placeholder="<?php esc_attr_e( 'Search handles or files', 'mbr-performance' ); ?>" aria-label="<?php esc_attr_e( 'Search assets', 'mbr-performance' ); ?>">
                        <select id="mbr-a-owner" aria-label="<?php esc_attr_e( 'Source', 'mbr-performance' ); ?>">
                            <option value=""><?php esc_html_e( 'All sources', 'mbr-performance' ); ?></option>
                            <?php foreach ( $owners as $owner ) : ?><option><?php echo esc_html( $owner ); ?></option><?php endforeach; ?>
                        </select>
                        <label><input type="checkbox" id="mbr-a-only"> <?php esc_html_e( 'Selected only', 'mbr-performance' ); ?></label>
                    </div>
                    <p aria-live="polite"><span id="mbr-a-visible"></span> <?php esc_html_e( 'visible', 'mbr-performance' ); ?> · <span id="mbr-a-count"></span> <?php esc_html_e( 'selected for unloading', 'mbr-performance' ); ?></p>
                </div>
            <?php else : ?>
                <p><?php esc_html_e( 'Scan to see the current queues. You can edit page settings or remove saved exclusions without a scan.', 'mbr-performance' ); ?></p>
            <?php endif; ?>
            <?php foreach ( $kinds as $kind => $label ) :
                $list = $items[ $kind ] ?? array();
                $saved = $current[ $kind ] ?? array();
                foreach ( array_diff_key( $saved, $list ) as $handle => $sig ) {
                    $list[ $handle ] = array( 'owner' => '', 'file' => '', 'signature' => $sig, 'reason' => '', 'bytes' => null, 'deps' => array(), 'inline' => false );
                }
                if ( ! $list ) { continue; } ?>
                <h3><?php echo esc_html( $label ); ?></h3>
                <div class="mbr-a-scroll" tabindex="0">
                    <table>
                        <thead><tr>
                            <th scope="col"><?php esc_html_e( 'Handle and source', 'mbr-performance' ); ?></th>
                            <th scope="col"><?php esc_html_e( 'Size', 'mbr-performance' ); ?></th>
                            <th scope="col"><?php esc_html_e( 'Unload here', 'mbr-performance' ); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ( $list as $handle => $item ) :
                            $selected = isset( $saved[ $handle ] ) && $saved[ $handle ] === $item['signature'] && ! $item['reason']; ?>
                            <tr data-owner="<?php echo esc_attr( $item['owner'] ); ?>">
                                <td><strong><?php echo esc_html( $handle ); ?></strong>
                                    <span><?php echo esc_html( $item['owner'] ?: __( 'Saved rule only', 'mbr-performance' ) ); ?></span>
                                    <small><?php echo esc_html( $item['file'] ); ?></small>
                                    <?php if ( $item['deps'] ) : ?><small><?php echo esc_html( sprintf( __( 'Uses %s', 'mbr-performance' ), implode( ', ', $item['deps'] ) ) ); ?></small><?php endif; ?>
                                    <?php if ( $item['inline'] ) : ?><small class="mbr-a-warn"><?php esc_html_e( 'Includes attached inline code', 'mbr-performance' ); ?></small><?php endif; ?>
                                    <?php if ( isset( $saved[ $handle ] ) && ! $selected ) : ?><small class="mbr-a-warn"><?php esc_html_e( 'Source or dependencies changed. The previous exclusion is inactive.', 'mbr-performance' ); ?></small><?php endif; ?>
                                </td>
                                <td><?php echo esc_html( is_int( $item['bytes'] ) ? size_format( $item['bytes'], 1 ) : '—' ); ?></td>
                                <td><?php if ( $item['reason'] ) : ?>
                                    <span><?php echo esc_html( $item['reason'] ); ?></span>
                                <?php else : ?>
                                    <label><input type="checkbox" name="<?php echo esc_attr( $kind ); ?>[]" value="<?php echo esc_attr( $handle ); ?>" <?php checked( $selected ); ?> <?php if ( ! $editable ) { echo 'disabled'; } ?>>
                                        <?php esc_html_e( 'Unload', 'mbr-performance' ); ?><span class="screen-reader-text"> <?php echo esc_html( $handle ); ?></span>
                                    </label>
                                <?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="mbr-performance-section">
            <h2><?php echo esc_html( sprintf( __( 'Per-page optimisation · %s', 'mbr-performance' ), $path ) ); ?></h2>
            <p><?php esc_html_e( 'Use site settings unless you need an exception on this exact path. Changing a site setting later also changes every page that inherits it.', 'mbr-performance' ); ?></p>
            <div class="mbr-a-options">
                <?php foreach ( self::switches() as $section => $fields ) : ?>
                    <div><h3><?php echo 'css' === $section ? 'CSS' : 'JavaScript'; ?></h3>
                        <?php foreach ( $fields as $key => $label ) :
                            $value = $current['overrides'][ $section ][ $key ] ?? null;
                            $mode = null === $value ? 'inherit' : ( $value ? 'on' : 'off' ); ?>
                            <label><?php echo esc_html( $label ); ?>
                                <select name="toggle[<?php echo esc_attr( $key ); ?>]" <?php if ( ! $editable ) { echo 'disabled'; } ?>>
                                    <option value="inherit" <?php selected( $mode, 'inherit' ); ?>><?php echo esc_html( empty( $site[ $section ][ $key ] ) ? __( 'Site · Off', 'mbr-performance' ) : __( 'Site · On', 'mbr-performance' ) ); ?></option>
                                    <option value="on" <?php selected( $mode, 'on' ); ?>><?php esc_html_e( 'On here', 'mbr-performance' ); ?></option>
                                    <option value="off" <?php selected( $mode, 'off' ); ?>><?php esc_html_e( 'Off here', 'mbr-performance' ); ?></option>
                                </select>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <p><?php esc_html_e( 'Delay uses the script list on the JavaScript tab. Unloading a file suspends combining for its type on this page. Unloading a stylesheet also suspends Used CSS here. Otherwise Used CSS takes priority over async and combined CSS.', 'mbr-performance' ); ?></p>
            <?php if ( $editable ) : ?>
                <p class="mbr-a-message"><?php esc_html_e( 'Preview one change at a time. Test menus, forms and checkout. A private preview uses your signed-in session. Verify the public page after saving.', 'mbr-performance' ); ?></p>
                <input type="hidden" name="complete" value="1">
                <div class="mbr-a-actions">
                    <button class="button" name="job" value="preview" type="submit" formtarget="_blank"><?php esc_html_e( 'Preview changes', 'mbr-performance' ); ?></button>
                    <button class="button button-primary" name="job" value="save" type="submit"><?php esc_html_e( 'Save page rules', 'mbr-performance' ); ?></button>
                    <?php if ( $entry ) : ?>
                        <button class="button" name="job" value="undo" type="submit"><?php esc_html_e( 'Undo last save', 'mbr-performance' ); ?></button>
                    <?php endif; ?>
                </div>
                <?php if ( $entry ) : ?>
                    <details class="mbr-a-pages"><summary><?php esc_html_e( 'Remove all rules for this page', 'mbr-performance' ); ?></summary>
                        <p><?php esc_html_e( 'This removes the page overrides, the unload list and its undo copy.', 'mbr-performance' ); ?></p>
                        <button class="button" name="job" value="reset" type="submit"><?php esc_html_e( 'Remove page rules', 'mbr-performance' ); ?></button>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </form>
</div>

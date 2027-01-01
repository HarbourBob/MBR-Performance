<?php
/**
 * Site-local snapshots of the settings replaced by successful admin writes.
 */
defined( 'ABSPATH' ) || exit;

final class MBRPE_Settings_History {
    const OPTION = 'mbrpe_settings_history';
    const LIMIT  = 20;

    public static function register() {
        add_filter( 'pre_update_option_mbrpe_options', array( __CLASS__, 'check_site_save' ), 10, 2 );
        add_action( 'update_option_mbrpe_options', array( __CLASS__, 'record' ), 5, 2 );
        add_action( 'admin_post_mbrpe_restore_settings', array( __CLASS__, 'handle_restore' ) );
    }

    // options.php submits the standard settings form directly. Network pushes
    // and background writes have separate ownership and must keep their flags.
    private static function site_form() {
        return is_multisite() && ! is_network_admin() && isset( $_POST['option_page'] )
            && 'mbrpe_options' === $_POST['option_page'];
    }

    public static function check_site_save( $value, $old ) {
        if ( self::site_form() && ! self::allowed() ) {
            add_settings_error( 'mbrpe_options', 'network', __( 'Site settings are managed by the network.', 'mbr-performance' ) );
            return $old;
        }
        return $value;
    }

    public static function allowed() {
        return current_user_can( 'manage_options' )
            && ( ! is_multisite() || MBRPE_Multisite::allow_site_overrides() );
    }

    private static function entries() {
        $entries = get_option( self::OPTION, array() );
        return is_array( $entries ) ? $entries : array();
    }

    private static $reserved = '';

    // Smart Optimisation requires a durable restore point before committing changes.
    public static function reserve( $settings ) {
        if ( ! self::allowed() || ! is_array( $settings ) || ! $settings ) { return ''; }
        $id = wp_generate_uuid4();
        $entries = array( $id => array(
            'time' => time(), 'user' => get_current_user_id(), 'version' => MBRPE_VERSION, 'settings' => $settings,
        ) ) + self::entries();
        if ( ! update_option( self::OPTION, array_slice( $entries, 0, self::LIMIT, true ), false ) ) { return ''; }
        self::$reserved = $id;
        return $id;
    }

    public static function release() {
        self::$reserved = '';
    }

    public static function record( $old, $new ) {
        if ( ! is_array( $old ) || ! is_array( $new ) || $old == $new || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( self::site_form() ) {
            update_option( 'mbrpe_using_network_defaults', false );
        }
        $entries = self::entries();
        $id = self::$reserved;
        if ( $id && isset( $entries[ $id ] ) && $entries[ $id ]['settings'] === $old ) {
            MBRPE_Impact_Tracker::record( $id, $entries[ $id ]['time'], $old, $new, self::differences( $old, $new ) );
            self::release();
            return;
        }
        $entry   = array(
            'time'     => time(),
            'user'     => get_current_user_id(),
            'version'  => MBRPE_VERSION,
            'settings' => $old,
        );
        $id = wp_generate_uuid4();
        MBRPE_Impact_Tracker::record( $id, $entry['time'], $old, $new, self::differences( $old, $new ) );
        $entries = array( $id => $entry ) + $entries;
        if ( ! update_option( self::OPTION, array_slice( $entries, 0, self::LIMIT, true ), false ) ) {
            add_settings_error( 'mbrpe_options', 'history', __( 'Settings changed, but the previous configuration could not be saved to History.', 'mbr-performance' ), 'warning' );
        }
    }

    // Bind the confirmation to the exact site, snapshot and current configuration.
    private static function action( $id, $current ) {
        return 'mbrpe_restore_' . get_current_blog_id() . '_' . $id . '_' . hash( 'sha256', serialize( $current ) );
    }

    /** Reuse the original restore handler and its site, snapshot and settings-bound nonce. */
    public static function restore_nonce( $id ) {
        return self::allowed() && isset( self::entries()[ $id ] )
            ? wp_create_nonce( self::action( $id, get_option( 'mbrpe_options', array() ) ) ) : '';
    }

    public static function handle_restore() {
        if ( ! self::allowed() || ( is_multisite() && MBRPE_Multisite::site_uses_network_defaults() ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_die( esc_html__( 'You cannot restore settings on this site.', 'mbr-performance' ), '', array( 'response' => 403 ) );
        }
        $id = isset( $_POST['snapshot'] ) && is_string( $_POST['snapshot'] ) ? sanitize_key( wp_unslash( $_POST['snapshot'] ) ) : '';
        check_admin_referer( self::action( $id, get_option( 'mbrpe_options', array() ) ), 'restore_' . $id );
        $entries = self::entries();
        if ( empty( $entries[ $id ]['settings'] ) || ! is_array( $entries[ $id ]['settings'] ) ) {
            wp_die( esc_html__( 'Snapshot unavailable. Refresh History and try again.', 'mbr-performance' ) );
        }

        // Use the registered settings sanitiser, including live Memcached checks.
        // Untouched tabs can be sparse. Do not introduce form defaults on restore
        // or accept a partial restore if validation or permissions changed.
        $target = $entries[ $id ]['settings'];
        $guard  = static function ( $clean, $old ) use ( $target ) {
            foreach ( $target as $section => $fields ) {
                if ( is_array( $fields ) && isset( $clean[ $section ] ) && is_array( $clean[ $section ] ) ) {
                    $clean[ $section ] = array_intersect_key( $clean[ $section ], $fields );
                }
            }
            return $clean == $target && ! get_settings_errors( 'mbrpe_options' ) ? $clean : $old;
        };
        add_filter( 'pre_update_option_mbrpe_options', $guard, 99, 2 );
        try {
            $saved = MBRPE_Impact_Tracker::with_source( 'restore', static function () use ( $target ) {
                return update_option( 'mbrpe_options', $target );
            } );
        } finally {
            remove_filter( 'pre_update_option_mbrpe_options', $guard, 99 );
        }
        if ( ! $saved ) {
            wp_die( esc_html__( 'Restore failed or nothing changed. Check the current settings, cache connection and permissions before retrying.', 'mbr-performance' ) );
        }
        $status = get_settings_errors( 'mbrpe_options' ) ? 'warning' : '1';
        wp_safe_redirect( admin_url( 'admin.php?page=mbr-performance&tab=history&restored=' . $status ) );
        exit;
    }

    private static function differences( $current, $previous ) {
        $changes = array();
        foreach ( array_unique( array_merge( array_keys( $current ), array_keys( $previous ) ) ) as $section ) {
            $a = (array) ( $current[ $section ] ?? array() );
            $b = (array) ( $previous[ $section ] ?? array() );
            foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $field ) {
                if ( ! array_key_exists( $field, $a ) || ! array_key_exists( $field, $b ) || $a[ $field ] != $b[ $field ] ) {
                    $label = str_replace( '_', ' ', $section . ' / ' . $field );
                    if ( isset( $b[ $field ] ) && is_bool( $b[ $field ] ) ) {
                        $label .= $b[ $field ] ? __( ' → On', 'mbr-performance' ) : __( ' → Off', 'mbr-performance' );
                    }
                    $changes[] = $label;
                }
            }
        }
        return $changes;
    }

    public static function render() {
        if ( ! self::allowed() || ( is_multisite() && MBRPE_Multisite::site_uses_network_defaults() ) ) {
            echo '<p>' . esc_html__( 'History is available for sites using their own settings.', 'mbr-performance' ) . '</p>';
            return;
        }
        $entries = self::entries();
        $current = get_option( 'mbrpe_options', array() );
        ?>
        <div class="mbr-performance-section">
            <h2><?php esc_html_e( 'Settings history', 'mbr-performance' ); ?></h2>
            <?php if ( isset( $_GET['restored'] ) && 'warning' === $_GET['restored'] ) : ?>
                <div class="notice notice-warning"><p><?php esc_html_e( 'Settings saved with a warning. Check History and the Cache tab before continuing.', 'mbr-performance' ); ?></p></div>
            <?php elseif ( isset( $_GET['restored'] ) && '1' === $_GET['restored'] ) : ?>
                <div class="notice notice-success"><p><?php esc_html_e( 'Settings restored. The previous configuration is now first in History.', 'mbr-performance' ); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e( 'The last 20 configurations are kept on this site. Restore replaces settings across all tabs and clears cached pages. It cannot undo media or database cleanup.', 'mbr-performance' ); ?></p>
            <?php if ( ! $entries ) : ?>
                <p><?php esc_html_e( 'Your first snapshot will appear after you change a setting.', 'mbr-performance' ); ?></p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr>
                        <th><?php esc_html_e( 'Replaced on', 'mbr-performance' ); ?></th>
                        <th><?php esc_html_e( 'Changed by', 'mbr-performance' ); ?></th>
                        <th><?php esc_html_e( 'Differences from current settings', 'mbr-performance' ); ?></th>
                        <th><?php esc_html_e( 'Action', 'mbr-performance' ); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ( $entries as $id => $entry ) :
                        $user    = get_userdata( $entry['user'] );
                        $changes = self::differences( $current, $entry['settings'] );
                        ?>
                        <tr id="mbrpe-history-<?php echo esc_attr( $id ); ?>">
                            <td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $entry['time'] ) ); ?><br>v<?php echo esc_html( $entry['version'] ); ?></td>
                            <td><?php echo esc_html( $user ? $user->display_name : '#' . $entry['user'] ); ?></td>
                            <td>
                                <?php if ( $changes ) : ?>
                                    <details><summary><?php echo esc_html( sprintf( __( 'Changed fields (%d)', 'mbr-performance' ), count( $changes ) ) ); ?></summary>
                                        <ul><?php foreach ( $changes as $change ) : ?>
                                            <li><?php echo esc_html( $change ); ?></li>
                                        <?php endforeach; ?></ul>
                                    </details>
                                <?php else : ?>
                                    <?php esc_html_e( 'Matches current settings', 'mbr-performance' ); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ( $changes ) : ?>
                                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                        <input type="hidden" name="action" value="mbrpe_restore_settings">
                                        <input type="hidden" name="snapshot" value="<?php echo esc_attr( $id ); ?>">
                                        <?php wp_nonce_field( self::action( $id, $current ), 'restore_' . $id, false ); ?>
                                        <button class="button" type="submit" onclick="return confirm(this.dataset.confirm)" data-confirm="<?php esc_attr_e( 'Replace all current settings with this snapshot and clear cached pages?', 'mbr-performance' ); ?>"><?php esc_html_e( 'Restore', 'mbr-performance' ); ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
}

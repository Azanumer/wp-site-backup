<?php
/**
 * Plugin Name:       WP Site Backup
 * Plugin URI:        https://github.com/Azanumer/wp-site-backup
 * Description:       Full site backups (database + wp-content) as a single ZIP, on demand or on a schedule, with retention pruning. No external service, no mysqldump needed.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Azan Umer
 * Author URI:        https://github.com/Azanumer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-site-backup
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WSB_VERSION', '1.0.0' );
define( 'WSB_OPTION', 'wsb_settings' );
define( 'WSB_LOG_OPTION', 'wsb_last_runs' );
define( 'WSB_CRON_HOOK', 'wsb_scheduled_backup' );

/**
 * Default settings.
 *
 * @return array
 */
function wsb_default_settings() {
    return array(
        'schedule'  => 'daily', // never | daily | weekly.
        'retention' => 7,       // How many backups to keep.
    );
}

/**
 * Get a setting value.
 *
 * @param string $key Setting key.
 * @return mixed
 */
function wsb_get_setting( $key ) {
    $settings = get_option( WSB_OPTION, array() );
    $defaults = wsb_default_settings();
    if ( isset( $settings[ $key ] ) ) {
        return $settings[ $key ];
    }
    return isset( $defaults[ $key ] ) ? $defaults[ $key ] : null;
}

/**
 * Backups directory (inside wp-content, protected from web access).
 *
 * @return string Absolute path, created on demand.
 */
function wsb_backup_dir() {
    $dir = WP_CONTENT_DIR . '/wsb-backups';
    if ( ! is_dir( $dir ) ) {
        wp_mkdir_p( $dir );
        // Block direct web access: Apache + a silent index for the rest.
        @file_put_contents( $dir . '/.htaccess', "deny from all\n" );
        @file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
    }
    return $dir;
}

/**
 * Escape one value for an INSERT statement.
 *
 * @param mixed $value Raw value from the database.
 * @return string SQL literal.
 */
function wsb_sql_value( $value ) {
    global $wpdb;
    if ( null === $value ) {
        return 'NULL';
    }
    if ( is_int( $value ) || is_float( $value ) ) {
        return (string) $value;
    }
    $value = (string) $value;
    if ( method_exists( $wpdb, '_real_escape' ) ) {
        $value = $wpdb->_real_escape( $value );
    } else {
        $value = addslashes( $value );
    }
    return "'" . $value . "'";
}

/**
 * Dump the whole database to a .sql string, table by table, in chunks
 * of 500 rows so a big site does not blow the memory limit.
 *
 * @return string SQL dump.
 */
function wsb_dump_database() {
    global $wpdb;
    $out   = array();
    $out[] = '-- WP Site Backup database dump';
    $out[] = '-- Site: ' . get_bloginfo( 'url' );
    $out[] = '-- Date: ' . current_time( 'mysql' );
    $out[] = 'SET FOREIGN_KEY_CHECKS=0;';
    $out[] = '';

    $tables = $wpdb->get_col( 'SHOW TABLES' );
    foreach ( (array) $tables as $table ) {
        $out[] = '';
        $out[] = '-- Table: ' . $table;
        $create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
        if ( $create ) {
            $out[] = 'DROP TABLE IF EXISTS `' . $table . '`;';
            $out[] = $create[1] . ';';
        }
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
        if ( 0 === $total ) {
            continue;
        }
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        $col_list = '`' . implode( '`, `', $columns ) . '`';
        for ( $offset = 0; $offset < $total; $offset += 500 ) {
            $rows = $wpdb->get_results(
                "SELECT * FROM `{$table}` LIMIT {$offset}, 500",
                ARRAY_N
            );
            foreach ( (array) $rows as $row ) {
                $values = array_map( 'wsb_sql_value', $row );
                $out[]  = "INSERT INTO `{$table}` ({$col_list}) VALUES (" . implode( ', ', $values ) . ');';
            }
        }
    }
    $out[] = '';
    $out[] = 'SET FOREIGN_KEY_CHECKS=1;';
    return implode( "\n", $out );
}

/**
 * Add a directory tree to a ZipArchive, skipping the backups folder
 * itself, caches and VCS data.
 *
 * @param ZipArchive $zip  Open archive.
 * @param string     $dir  Absolute directory to add.
 * @param string     $base Path prefix inside the zip.
 * @return int Files added.
 */
function wsb_add_dir_to_zip( $zip, $dir, $base ) {
    $added  = 0;
    $skip   = array( 'wsb-backups', 'cache', 'upgrade', '.git', 'node_modules' );
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ( $iterator as $file ) {
        $path = $file->getPathname();
        $rel  = $base . substr( $path, strlen( $dir ) + 1 );
        $parts = explode( '/', str_replace( '\\', '/', $rel ) );
        if ( count( array_intersect( $parts, $skip ) ) > 0 ) {
            continue;
        }
        if ( $file->isDir() ) {
            $zip->addEmptyDir( $rel );
        } else {
            if ( $zip->addFile( $path, $rel ) ) {
                $added++;
            }
        }
    }
    return $added;
}

/**
 * Run a full backup: database dump + wp-content into one ZIP.
 *
 * @return string|WP_Error Backup filename on success.
 */
function wsb_run_backup() {
    if ( ! class_exists( 'ZipArchive' ) ) {
        return new WP_Error( 'wsb_no_zip', __( 'ZipArchive is not available on this server.', 'wp-site-backup' ) );
    }
    @set_time_limit( 0 );
    $dir      = wsb_backup_dir();
    $stamp    = current_time( 'Y-m-d-His' );
    $filename = 'backup-' . $stamp . '.zip';
    $zip_path = $dir . '/' . $filename;

    $zip = new ZipArchive();
    if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
        return new WP_Error( 'wsb_zip_open', __( 'Could not create the backup ZIP file.', 'wp-site-backup' ) );
    }
    $zip->addFromString( 'database.sql', wsb_dump_database() );
    $files = wsb_add_dir_to_zip( $zip, WP_CONTENT_DIR, 'wp-content/' );
    $zip->setArchiveComment( 'WP Site Backup ' . $stamp . ' — ' . get_bloginfo( 'url' ) );
    $zip->close();

    if ( ! file_exists( $zip_path ) ) {
        return new WP_Error( 'wsb_zip_missing', __( 'Backup ZIP was not created.', 'wp-site-backup' ) );
    }

    wsb_log_run( $filename, filesize( $zip_path ), $files );
    wsb_prune_old();
    return $filename;
}

/**
 * Record a backup run (keeps the last 10).
 *
 * @param string $filename Backup file name.
 * @param int    $size     ZIP size in bytes.
 * @param int    $files    Files included.
 */
function wsb_log_run( $filename, $size, $files ) {
    $log   = get_option( WSB_LOG_OPTION, array() );
    $log[] = array(
        'file'  => $filename,
        'size'  => (int) $size,
        'files' => (int) $files,
        'time'  => current_time( 'mysql' ),
    );
    update_option( WSB_LOG_OPTION, array_slice( $log, -10 ) );
}

/**
 * Delete backups older than the retention count (newest first).
 */
function wsb_prune_old() {
    $keep  = max( 1, (int) wsb_get_setting( 'retention' ) );
    $files = glob( wsb_backup_dir() . '/backup-*.zip' );
    if ( ! $files ) {
        return;
    }
    rsort( $files ); // Newest first (timestamped names sort correctly).
    foreach ( array_slice( $files, $keep ) as $old ) {
        @unlink( $old );
    }
}

/**
 * List existing backups, newest first.
 *
 * @return array[] Each: file, size, time.
 */
function wsb_list_backups() {
    $dir   = wsb_backup_dir();
    $files = glob( $dir . '/backup-*.zip' );
    if ( ! $files ) {
        return array();
    }
    rsort( $files );
    $list = array();
    foreach ( $files as $path ) {
        $list[] = array(
            'file' => basename( $path ),
            'size' => filesize( $path ),
            'time' => filemtime( $path ),
        );
    }
    return $list;
}

/**
 * Scheduled backup handler (WP-Cron).
 */
function wsb_cron_backup() {
    if ( 'never' === wsb_get_setting( 'schedule' ) ) {
        return;
    }
    wsb_run_backup();
}
add_action( WSB_CRON_HOOK, 'wsb_cron_backup' );

/**
 * (Re)schedule the cron event from the current setting.
 */
function wsb_reschedule() {
    $next = wp_next_scheduled( WSB_CRON_HOOK );
    if ( $next ) {
        wp_unschedule_event( $next, WSB_CRON_HOOK );
    }
    $schedule = wsb_get_setting( 'schedule' );
    if ( 'daily' === $schedule ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', WSB_CRON_HOOK );
    } elseif ( 'weekly' === $schedule ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', WSB_CRON_HOOK );
    }
}

register_activation_hook( __FILE__, 'wsb_reschedule' );
register_deactivation_hook( __FILE__, function () {
    $next = wp_next_scheduled( WSB_CRON_HOOK );
    if ( $next ) {
        wp_unschedule_event( $next, WSB_CRON_HOOK );
    }
} );

/**
 * Tools menu.
 */
function wsb_tools_menu() {
    add_management_page(
        __( 'Site Backups', 'wp-site-backup' ),
        __( 'Site Backups', 'wp-site-backup' ),
        'manage_options',
        'wp-site-backup',
        'wsb_tools_page'
    );
}
add_action( 'admin_menu', 'wsb_tools_menu' );

/**
 * Handle backup actions: create / download / delete.
 */
function wsb_handle_actions() {
    if ( ! isset( $_GET['page'] ) || 'wp-site-backup' !== $_GET['page'] ) {
        return;
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $action = isset( $_GET['wsb_action'] ) ? sanitize_key( $_GET['wsb_action'] ) : '';
    if ( 'create' === $action ) {
        check_admin_referer( 'wsb_create' );
        $result = wsb_run_backup();
        if ( is_wp_error( $result ) ) {
            wp_die( esc_html( $result->get_error_message() ) );
        }
        wp_safe_redirect( add_query_arg( 'wsb_created', '1', menu_page_url( 'wp-site-backup', false ) ) );
        exit;
    }
    if ( 'download' === $action && isset( $_GET['file'] ) ) {
        check_admin_referer( 'wsb_download' );
        $file = basename( sanitize_text_field( wp_unslash( $_GET['file'] ) ) );
        $path = wsb_backup_dir() . '/' . $file;
        if ( 0 !== strpos( $file, 'backup-' ) || '.zip' !== substr( $file, -4 ) || ! file_exists( $path ) ) {
            wp_die( esc_html__( 'Backup not found.', 'wp-site-backup' ) );
        }
        nocache_headers();
        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename="' . $file . '"' );
        header( 'Content-Length: ' . filesize( $path ) );
        readfile( $path );
        exit;
    }
    if ( 'delete' === $action && isset( $_GET['file'] ) ) {
        check_admin_referer( 'wsb_delete' );
        $file = basename( sanitize_text_field( wp_unslash( $_GET['file'] ) ) );
        $path = wsb_backup_dir() . '/' . $file;
        if ( 0 === strpos( $file, 'backup-' ) && '.zip' === substr( $file, -4 ) && file_exists( $path ) ) {
            @unlink( $path );
        }
        wp_safe_redirect( add_query_arg( 'wsb_deleted', '1', menu_page_url( 'wp-site-backup', false ) ) );
        exit;
    }
}
add_action( 'admin_init', 'wsb_handle_actions' );

/**
 * Render the Tools page.
 */
function wsb_tools_page() {
    $backups = wsb_list_backups();
    $log     = array_reverse( (array) get_option( WSB_LOG_OPTION, array() ) );
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Site Backups', 'wp-site-backup' ); ?></h1>
        <?php if ( isset( $_GET['wsb_created'] ) ) : ?>
            <div class="notice notice-success"><p><?php esc_html_e( 'Backup created.', 'wp-site-backup' ); ?></p></div>
        <?php endif; ?>
        <?php if ( isset( $_GET['wsb_deleted'] ) ) : ?>
            <div class="notice notice-success"><p><?php esc_html_e( 'Backup deleted.', 'wp-site-backup' ); ?></p></div>
        <?php endif; ?>
        <p>
            <a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'wsb_action', 'create' ), 'wsb_create' ) ); ?>">
                <?php esc_html_e( 'Create backup now', 'wp-site-backup' ); ?>
            </a>
        </p>
        <p class="description">
            <?php esc_html_e( 'A backup is one ZIP with a full database dump (database.sql) plus wp-content. Backups live in wp-content/wsb-backups/, blocked from direct web access. Keep at most the retention count — older ones are pruned automatically.', 'wp-site-backup' ); ?>
            <?php esc_html_e( 'Very large sites may hit PHP time or memory limits; for those, use a server-level backup instead.', 'wp-site-backup' ); ?>
        </p>
        <h2><?php esc_html_e( 'Existing backups', 'wp-site-backup' ); ?></h2>
        <?php if ( empty( $backups ) ) : ?>
            <p><?php esc_html_e( 'No backups yet.', 'wp-site-backup' ); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr>
                    <th><?php esc_html_e( 'File', 'wp-site-backup' ); ?></th>
                    <th><?php esc_html_e( 'Created', 'wp-site-backup' ); ?></th>
                    <th><?php esc_html_e( 'Size', 'wp-site-backup' ); ?></th>
                    <th><?php esc_html_e( 'Actions', 'wp-site-backup' ); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( $backups as $b ) : ?>
                    <tr>
                        <td><code><?php echo esc_html( $b['file'] ); ?></code></td>
                        <td><?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $b['time'] ) ); ?></td>
                        <td><?php echo esc_html( size_format( $b['size'] ) ); ?></td>
                        <td>
                            <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'wsb_action' => 'download', 'file' => $b['file'] ) ), 'wsb_download' ) ); ?>"><?php esc_html_e( 'Download', 'wp-site-backup' ); ?></a>
                            |
                            <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'wsb_action' => 'delete', 'file' => $b['file'] ) ), 'wsb_delete' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this backup?', 'wp-site-backup' ) ); ?>');"><?php esc_html_e( 'Delete', 'wp-site-backup' ); ?></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php if ( ! empty( $log ) ) : ?>
            <h2><?php esc_html_e( 'Recent runs', 'wp-site-backup' ); ?></h2>
            <ul>
            <?php foreach ( array_slice( $log, 0, 5 ) as $run ) : ?>
                <li><?php echo esc_html( $run['time'] . ' — ' . $run['file'] . ' (' . size_format( (int) $run['size'] ) . ', ' . (int) $run['files'] . ' files)' ); ?></li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * Settings page under Settings menu.
 */
function wsb_settings_menu() {
    add_options_page(
        __( 'Site Backup', 'wp-site-backup' ),
        __( 'Site Backup', 'wp-site-backup' ),
        'manage_options',
        'wp-site-backup',
        'wsb_settings_page'
    );
}
add_action( 'admin_menu', 'wsb_settings_menu' );

/**
 * Register settings; reschedule cron when the schedule changes.
 */
function wsb_admin_init() {
    register_setting( 'wsb_settings_group', WSB_OPTION, array( 'sanitize_callback' => 'wsb_sanitize_settings' ) );
    add_settings_section( 'wsb_main', __( 'Backup Schedule', 'wp-site-backup' ), '__return_false', 'wp-site-backup' );
    add_settings_field( 'wsb_schedule', __( 'Automatic backups', 'wp-site-backup' ), 'wsb_field_schedule', 'wp-site-backup', 'wsb_main' );
    add_settings_field( 'wsb_retention', __( 'Backups to keep', 'wp-site-backup' ), 'wsb_field_retention', 'wp-site-backup', 'wsb_main' );
}
add_action( 'admin_init', 'wsb_admin_init' );

/**
 * Sanitize settings input.
 *
 * @param array $input Raw input.
 * @return array
 */
function wsb_sanitize_settings( $input ) {
    $out               = wsb_default_settings();
    $out['schedule']   = isset( $input['schedule'] ) && in_array( $input['schedule'], array( 'never', 'daily', 'weekly' ), true )
        ? $input['schedule']
        : 'daily';
    $out['retention']  = isset( $input['retention'] ) ? max( 1, min( 30, (int) $input['retention'] ) ) : 7;
    return $out;
}

/**
 * Re-schedule the cron event after settings are saved.
 *
 * @param array $old_value Old option value.
 * @param array $value     New option value.
 */
function wsb_after_settings_saved( $old_value, $value ) {
    if ( ! is_array( $old_value ) || ! is_array( $value ) ) {
        return;
    }
    if ( ( isset( $old_value['schedule'] ) ? $old_value['schedule'] : '' ) !== ( isset( $value['schedule'] ) ? $value['schedule'] : '' ) ) {
        wsb_reschedule();
    }
}
add_action( 'update_option_' . WSB_OPTION, 'wsb_after_settings_saved', 10, 2 );

function wsb_field_schedule() {
    $schedule = wsb_get_setting( 'schedule' );
    foreach ( array( 'never' => __( 'Never (manual only)', 'wp-site-backup' ), 'daily' => __( 'Daily', 'wp-site-backup' ), 'weekly' => __( 'Weekly', 'wp-site-backup' ) ) as $value => $label ) {
        printf(
            '<label><input type="radio" name="%s[schedule]" value="%s" %s /> %s</label><br />',
            esc_attr( WSB_OPTION ),
            esc_attr( $value ),
            checked( $schedule, $value, false ),
            esc_html( $label )
        );
    }
}

function wsb_field_retention() {
    printf(
        '<input type="number" min="1" max="30" name="%s[retention]" value="%d" class="small-text" />',
        esc_attr( WSB_OPTION ),
        (int) wsb_get_setting( 'retention' )
    );
    echo '<p class="description">' . esc_html__( 'Older backups beyond this count are deleted automatically after each run.', 'wp-site-backup' ) . '</p>';
}

/**
 * Render the settings page.
 */
function wsb_settings_page() {
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Site Backup', 'wp-site-backup' ); ?></h1>
        <form method="post" action="options.php">
            <?php
            settings_fields( 'wsb_settings_group' );
            do_settings_sections( 'wp-site-backup' );
            submit_button();
            ?>
        </form>
    </div>
    <?php
}

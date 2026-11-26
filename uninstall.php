<?php
/**
 * Uninstall WP Site Backup.
 *
 * Removes settings, the run log and the scheduled cron event.
 * Existing backup ZIPs in wp-content/wsb-backups/ are KEPT — they are
 * your data; delete the folder yourself if you no longer need them.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'wsb_settings' );
delete_option( 'wsb_last_runs' );

$next = wp_next_scheduled( 'wsb_scheduled_backup' );
if ( $next ) {
    wp_unschedule_event( $next, 'wsb_scheduled_backup' );
}

<?php
/**
 * Uninstall handler for DadsFam Backups.
 *
 * Removes the plugin's own options, scheduled events and temporary working
 * files. It deliberately DOES NOT delete your actual backup archives — those
 * are your data and stay in wp-content/uploads/dadsfam-backups/ so a future
 * reinstall can still find them. Delete that folder manually if you want them
 * gone for good.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Best-effort removal of the plugin's own temp directory on uninstall; a missing file is not an error and WP_Filesystem is not loaded during uninstall.

// 1. Remove plugin options.
$dadsfam_backups_options = array(
	'dadsfam_backups_settings',
	'dadsfam_backups_active_job',
	'dadsfam_backups_index',
	'dadsfam_backups_history',
	'dadsfam_backups_restore_job',
	'dadsfam_backups_log',
	'dadsfam_backups_last_result',
	'dadsfam_backups_dl_tokens',
	'dadsfam_backups_tick_lock',
	'dadsfam_backups_hb_lock',
	'dadsfam_backups_finished_ids',
	'dadsfam_backups_data_version',
	'dadsfam_backups_privacy',
	'dadsfam_backups_foreign_dismissed',
	'dadsfam_backups_fetch_job',
	'dadsfam_backups_updraft_job',
	'dadsfam_backups_putback_job',
	'dadsfam_backups_putback_undo',
	'dadsfam_backups_kinds',
	// Keys used before 1.8.0, cleared too in case an upgrade never ran.
	'dfb_settings',
	'dfb_active_job',
	'dfb_backups_index',
	'dfb_backup_history',
	'dfb_restore_job',
	'dfb_log',
	'dfb_last_result',
	'dfb_dl_tokens',
	'dfb_tick_lock',
	'dfb_hb_lock',
);
foreach ( $dadsfam_backups_options as $dadsfam_backups_opt ) {
	delete_option( $dadsfam_backups_opt );
}

// 1b. One marker per backup records that it was finished and reported. They
// are normally cleared when their backup is deleted, so this only mops up
// any left behind by archives removed outside the plugin.
global $wpdb;
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( 'dadsfam_backups_finished_' ) . '%'
	)
);
delete_transient( 'dadsfam_backups_foreign_scan' );

// 2. Clear any scheduled events.
foreach ( array( 'dadsfam_backups_scheduled_backup', 'dadsfam_backups_continue_backup', 'dadsfam_backups_scheduled_db_backup', 'dadsfam_backups_weekly_report', 'dfb_scheduled_backup', 'dfb_continue_backup' ) as $dadsfam_backups_hook ) {
	$dadsfam_backups_ts = wp_next_scheduled( $dadsfam_backups_hook );
	while ( $dadsfam_backups_ts ) {
		wp_unschedule_event( $dadsfam_backups_ts, $dadsfam_backups_hook );
		$dadsfam_backups_ts = wp_next_scheduled( $dadsfam_backups_hook );
	}
	wp_clear_scheduled_hook( $dadsfam_backups_hook );
}

// 3. Remove only the temporary working directory (keep real backups).
$dadsfam_backups_uploads = wp_get_upload_dir();
$dadsfam_backups_base    = isset( $dadsfam_backups_uploads['basedir'] ) ? $dadsfam_backups_uploads['basedir'] : '';
if ( $dadsfam_backups_base ) {
	$dadsfam_backups_tmp = trailingslashit( $dadsfam_backups_base ) . 'dadsfam-backups/_tmp';
	if ( is_dir( $dadsfam_backups_tmp ) ) {
		$dadsfam_backups_rrmdir = static function ( $path ) use ( &$dadsfam_backups_rrmdir ) {
			if ( ! is_dir( $path ) ) {
				if ( file_exists( $path ) ) {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
				return;
			}
			$items = scandir( $path );
			if ( false !== $items ) {
				foreach ( $items as $item ) {
					if ( '.' === $item || '..' === $item ) {
						continue;
					}
					$full = $path . '/' . $item;
					if ( is_dir( $full ) ) {
						$dadsfam_backups_rrmdir( $full );
					} else {
						@unlink( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
				}
			}
			@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		};
		$dadsfam_backups_rrmdir( $dadsfam_backups_tmp );
	}
}

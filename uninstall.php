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
	'dadsfam_backups_brain',
	'dadsfam_backups_autopilot',
	'dadsfam_backups_data_version',
	'dadsfam_backups_privacy',
	'dadsfam_backups_foreign_dismissed',
	'dadsfam_backups_fetch_job',
	'dadsfam_backups_updraft_job',
	'dadsfam_backups_putback_job',
	'dadsfam_backups_putback_undo',
	'dadsfam_backups_kinds',
	// 2.0.0.
	'dadsfam_backups_stream_off',
	'dadsfam_backups_drive_secret',
	'dadsfam_backups_drive_chain',
	'dadsfam_backups_whats_new',
	'dadsfam_backups_live',
	// Off-site storage. These were left behind until 2.0.0 — including the
	// saved Google Drive and OneDrive connections, which have no business
	// staying in the database of a site the plugin has been deleted from.
	'dadsfam_backups_offsite',
	'dadsfam_backups_offsite_queue',
	'dadsfam_backups_offsite_progress',
	'dadsfam_backups_offsite_last_upload',
	'dadsfam_backups_offsite_inventory_time',
	'dadsfam_backups_offsite_sweep_time',
	'dadsfam_backups_offsite_worker_secret',
	'dadsfam_backups_offsite_run_lock',
	'dadsfam_backups_cloud_pull',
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
	'dadsfam_backups_start_lock',
	'dfb_hb_lock',
);
foreach ( $dadsfam_backups_options as $dadsfam_backups_opt ) {
	delete_option( $dadsfam_backups_opt );
}

// 1a. Each person's choice of the dark or the light look for the plugin's screens.
delete_metadata( 'user', 0, 'dadsfam_backups_theme', '', true );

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
// Short-lived entries. They lapse on their own; this just leaves nothing waiting to.
$dadsfam_backups_transients = array(
	'dadsfam_backups_foreign_scan',
	'dadsfam_backups_drive_spawn',
	'dadsfam_backups_space_scan_m',
	'dadsfam_backups_space_scan_a',
	'dadsfam_backups_rest_start_cooldown',
	'dadsfam_backups_offsite_inventory',
	'dadsfam_backups_offsite_worker_lock',
	'dadsfam_backups_offsite_worker_spawn',
	'dadsfam_backups_offsite_upload_lock',
	'dadsfam_backups_offsite_nudge_lock',
	'dadsfam_backups_offsite_watchdog_last',
	'dadsfam_backups_offsite_hb_slice',
	'dadsfam_backups_offsite_cancel',
	'dadsfam_backups_cloud_pull_lock',
	'dadsfam_backups_cloud_tok_gdrive',
	'dadsfam_backups_cloud_tok_onedrive',
	'dadsfam_backups_cloud_state_gdrive',
	'dadsfam_backups_cloud_state_onedrive',
);
foreach ( $dadsfam_backups_transients as $dadsfam_backups_transient ) {
	delete_transient( $dadsfam_backups_transient );
}

// Short-lived entries whose names end in a hash: one per upload in progress,
// per Google Drive folder looked up, per backup checked over the REST API.
$dadsfam_backups_families = array(
	'dadsfam_backups_cloud_sess_',
	'dadsfam_backups_gdrive_folder_',
	'dadsfam_backups_rest_verify_',
);
foreach ( $dadsfam_backups_families as $dadsfam_backups_family ) {
	foreach ( array( '_transient_', '_transient_timeout_' ) as $dadsfam_backups_lead ) {
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $dadsfam_backups_lead . $dadsfam_backups_family ) . '%'
			)
		);
	}
}

// 2. Clear any scheduled events.
foreach ( array( 'dadsfam_backups_autopilot_retry', 'dadsfam_backups_scheduled_backup', 'dadsfam_backups_continue_backup', 'dadsfam_backups_scheduled_db_backup', 'dadsfam_backups_weekly_report', 'dadsfam_backups_offsite_upload', 'dadsfam_backups_offsite_watchdog', 'dadsfam_backups_cloud_pull_tick', 'dfb_scheduled_backup', 'dfb_continue_backup' ) as $dadsfam_backups_hook ) {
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

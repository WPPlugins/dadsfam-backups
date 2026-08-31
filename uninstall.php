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
$dfb_options = array(
	'dfb_settings',
	'dfb_active_job',
	'dfb_backups_index',
	'dfb_restore_job',
	'dfb_log',
	'dfb_last_result',
	'dfb_dl_tokens',
);
foreach ( $dfb_options as $dfb_opt ) {
	delete_option( $dfb_opt );
}

// 2. Clear any scheduled events.
foreach ( array( 'dfb_scheduled_backup', 'dfb_continue_backup' ) as $dfb_hook ) {
	$dfb_ts = wp_next_scheduled( $dfb_hook );
	while ( $dfb_ts ) {
		wp_unschedule_event( $dfb_ts, $dfb_hook );
		$dfb_ts = wp_next_scheduled( $dfb_hook );
	}
	wp_clear_scheduled_hook( $dfb_hook );
}

// 3. Remove only the temporary working directory (keep real backups).
$dfb_uploads = wp_get_upload_dir();
$dfb_base    = isset( $dfb_uploads['basedir'] ) ? $dfb_uploads['basedir'] : '';
if ( $dfb_base ) {
	$dfb_tmp = trailingslashit( $dfb_base ) . 'dadsfam-backups/_tmp';
	if ( is_dir( $dfb_tmp ) ) {
		$dfb_rrmdir = static function ( $path ) use ( &$dfb_rrmdir ) {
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
						$dfb_rrmdir( $full );
					} else {
						@unlink( $full ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
				}
			}
			@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		};
		$dfb_rrmdir( $dfb_tmp );
	}
}

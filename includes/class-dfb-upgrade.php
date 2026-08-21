<?php
/**
 * One-time upgrade routines.
 *
 * Version 1.8.0 gave every option, hook and cron event a full-length,
 * unique prefix. Sites upgrading from an earlier version still hold their
 * settings, backup index, history and schedule under the old keys, so this
 * moves them across once, quietly, before anything else reads them. Nothing
 * is lost and no backup archive is touched — only the small records that
 * point at them.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Upgrade {

	/**
	 * Where the completed data version is recorded.
	 */
	const OPTION = 'dadsfam_backups_data_version';

	/**
	 * Current data version.
	 */
	const VERSION = 2;

	/**
	 * Old option key => new option key.
	 *
	 * @return array
	 */
	public static function option_map() {
		return array(
			'dfb_settings'       => 'dadsfam_backups_settings',
			'dfb_active_job'     => 'dadsfam_backups_active_job',
			'dfb_backups_index'  => 'dadsfam_backups_index',
			'dfb_dl_tokens'      => 'dadsfam_backups_dl_tokens',
			'dfb_backup_history' => 'dadsfam_backups_history',
			'dfb_log'            => 'dadsfam_backups_log',
			'dfb_restore_job'    => 'dadsfam_backups_restore_job',
			'dfb_last_result'    => 'dadsfam_backups_last_result',
			'dfb_tick_lock'      => 'dadsfam_backups_tick_lock',
			'dfb_hb_lock'        => 'dadsfam_backups_hb_lock',
		);
	}

	/**
	 * Run any pending upgrade. Cheap no-op once done.
	 *
	 * Must run after the scheduler has registered its cron intervals, so the
	 * schedule can be rebuilt under the new names.
	 */
	public static function maybe_upgrade() {
		$done = (int) get_option( self::OPTION, 0 );
		if ( $done >= self::VERSION ) {
			return;
		}

		if ( $done < 2 ) {
			self::to_2();
		}

		update_option( self::OPTION, self::VERSION );
	}

	/**
	 * v2 — move renamed options and rebuild the schedule.
	 */
	private static function to_2() {
		$missing = '__dadsfam_backups_absent__';

		foreach ( self::option_map() as $old => $new ) {
			$value = get_option( $old, $missing );
			if ( $missing === $value ) {
				continue;
			}
			// Never clobber a value already living under the new name.
			if ( $missing === get_option( $new, $missing ) ) {
				add_option( $new, $value, '', false );
			}
			delete_option( $old );
		}

		// The schedule is stored in cron against the old hook and interval
		// names, so drop it and build a fresh one from the migrated settings.
		$was_scheduled = (bool) wp_next_scheduled( 'dfb_scheduled_backup' );

		foreach ( array( 'dfb_scheduled_backup', 'dfb_continue_backup' ) as $hook ) {
			$timestamp = wp_next_scheduled( $hook );
			while ( $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
				$timestamp = wp_next_scheduled( $hook );
			}
			wp_clear_scheduled_hook( $hook );
		}

		if ( $was_scheduled && class_exists( 'DadsFam_Backups_Scheduler' ) ) {
			DadsFam_Backups_Scheduler::instance()->reschedule();
		}

		// A backup caught mid-flight by the upgrade keeps going.
		$job = get_option( 'dadsfam_backups_active_job', false );
		if ( is_array( $job ) && ! empty( $job['id'] ) && ! wp_next_scheduled( 'dadsfam_backups_continue_backup' ) ) {
			wp_schedule_single_event( time() + 30, 'dadsfam_backups_continue_backup' );
		}
	}
}

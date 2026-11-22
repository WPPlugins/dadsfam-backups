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
	const VERSION = 6;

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
		if ( $done < 3 ) {
			self::to_3();
		}
		if ( $done < 4 ) {
			self::to_4();
		}
		if ( $done < 5 ) {
			self::to_5();
		}
		if ( $done < 6 ) {
			self::to_6();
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

	/**
	 * Version 3: take over Google Drive and OneDrive from the Pro add-on.
	 *
	 * These two destinations used to live in Pro. Their connections are held
	 * as refresh tokens inside Pro's settings, so those are copied across
	 * before anything reads the new location — otherwise a site that was
	 * happily uploading to Drive would silently look disconnected and stop.
	 *
	 * Pro's own copy is left exactly as it is: nothing is deleted, so an older
	 * Pro keeps working until it is updated, and rolling back loses nothing.
	 *
	 * @return void
	 */
	private static function to_3() {
		$pro = get_option( 'dfbp_settings', array() );
		if ( ! is_array( $pro ) || empty( $pro['destinations'] ) ) {
			return;
		}

		$raw  = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
		$raw  = is_array( $raw ) ? $raw : array();
		$mine = wp_parse_args( $raw, dadsfam_backups_offsite_defaults() );

		$moved = array();
		foreach ( array( 'gdrive', 'onedrive' ) as $key ) {
			if ( empty( $pro['destinations'][ $key ] ) || ! is_array( $pro['destinations'][ $key ] ) ) {
				continue;
			}
			$from = $pro['destinations'][ $key ];

			// Only take over a destination that was actually connected. An
			// empty one would just overwrite this plugin's defaults.
			if ( empty( $from['refresh_token'] ) ) {
				continue;
			}
			// Never overwrite a connection already made here.
			if ( ! empty( $mine['destinations'][ $key ]['refresh_token'] ) ) {
				continue;
			}

			$mine['destinations'][ $key ] = wp_parse_args( $from, $mine['destinations'][ $key ] );
			$moved[]                      = $key;
		}

		// "Delete the local copy after upload" applied to every destination, so
		// it comes across with them — but only when nothing has been chosen
		// here yet. The merged array above always carries the default, so the
		// raw stored option is what decides.
		if ( isset( $pro['delete_local_after_upload'] ) && ! isset( $raw['delete_local_after_upload'] ) ) {
			$mine['delete_local_after_upload'] = (int) $pro['delete_local_after_upload'];
		}

		if ( empty( $moved ) ) {
			return;
		}

		update_option( DADSFAM_BACKUPS_OPT_OFFSITE, $mine, false );

		// Carry over anything still waiting to go off-site.
		$queue = get_option( 'dfbp_upload_queue', array() );
		if ( is_array( $queue ) && ! empty( $queue ) && ! get_option( DadsFam_Backups_Offsite::OPT_QUEUE, false ) ) {
			update_option( DadsFam_Backups_Offsite::OPT_QUEUE, $queue, false );
		}

		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: %s: comma-separated destination names */
					__( 'Off-site storage for %s is now handled by DadsFam Backups itself. Your existing connections were carried over unchanged.', 'dadsfam-backups' ),
					implode( ', ', $moved )
				),
				'info'
			);
		}
	}

	/**
	 * v4 (1.14.0) — sites updating from an earlier version keep looking the
	 * same: the new admin bar status starts switched off for them (new
	 * installs get it on). Nothing else changes on update.
	 */
	private static function to_4() {
		$settings = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, null );
		if ( ! is_array( $settings ) || array_key_exists( 'admin_bar', $settings ) ) {
			return; // A fresh install, or already decided.
		}
		$settings['admin_bar'] = 0;
		update_option( DADSFAM_BACKUPS_OPT_SETTINGS, $settings, false );
	}

	/**
	 * v5 (1.15.1) — remember which backups already here are database-only, so
	 * off-site retention can count them apart from full backups.
	 */
	private static function to_5() {
		DadsFam_Backups_Retention::seed();
	}

	/**
	 * Version 6 (2.0.0) — a site whose step sizes were changed by hand keeps exactly
	 * those sizes: it starts on "Custom" instead of the new self-tuning mode.
	 * Everyone still on the defaults gets self-tuning. An older version that is
	 * put back simply ignores the extra setting.
	 */
	private static function to_6() {
		$settings = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, null );
		if ( ! is_array( $settings ) ) {
			return; // A fresh install: nothing moved, nothing to explain.
		}
		// A site that was updated is shown, once, where everything went.
		update_option( 'dadsfam_backups_whats_new', '2.0.0', false );
		if ( array_key_exists( 'perf_mode', $settings ) ) {
			return; // Already decided.
		}
		$defaults = dadsfam_backups_default_settings();
		foreach ( array( 'tick_seconds', 'tick_files', 'tick_bytes', 'db_batch' ) as $key ) {
			if ( isset( $settings[ $key ] ) && (int) $settings[ $key ] !== (int) $defaults[ $key ] ) {
				$settings['perf_mode'] = 'custom';
				update_option( DADSFAM_BACKUPS_OPT_SETTINGS, $settings, false );
				return;
			}
		}
	}
}

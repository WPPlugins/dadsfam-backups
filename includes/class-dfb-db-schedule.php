<?php
/**
 * Extra database-only backups on their own schedule.
 *
 * A shop's database changes all day (orders, customers, stock); its files
 * barely change. So the full backup can stay weekly while the database is
 * also backed up daily in between. It runs on its own cron event, alongside
 * the main schedule, and is off until someone switches it on.
 *
 * Retention counts database-only backups separately from full ones (see
 * DadsFam_Backups_Engine::retention_group()), so daily database backups can
 * never push the last full backup out.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schedule and run database-only backups.
 */
class DadsFam_Backups_DB_Schedule {

	/**
	 * Cron hook.
	 */
	const HOOK = 'dadsfam_backups_scheduled_db_backup';

	/**
	 * Settings that affect this schedule.
	 */
	const KEYS = array( 'schedule_db_enabled', 'schedule_db_freq', 'schedule_db_time' );

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_heal' ) );
		add_action( 'update_option_' . DADSFAM_BACKUPS_OPT_SETTINGS, array( __CLASS__, 'on_settings_change' ), 10, 2 );
		add_action( 'add_option_' . DADSFAM_BACKUPS_OPT_SETTINGS, array( __CLASS__, 'reschedule' ), 10, 0 );
	}

	/**
	 * Whether the extra schedule is on.
	 *
	 * @param array|null $settings Settings, or null to read them.
	 * @return bool
	 */
	public static function enabled( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : dadsfam_backups_get_settings();
		return ! empty( $settings['schedule_db_enabled'] );
	}

	/**
	 * Settings saved: rebuild the event if anything about it moved.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function on_settings_change( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		foreach ( self::KEYS as $key ) {
			if ( ( isset( $old[ $key ] ) ? $old[ $key ] : null ) !== ( isset( $new[ $key ] ) ? $new[ $key ] : null ) ) {
				self::reschedule();
				return;
			}
		}
	}

	/**
	 * Clear and, when switched on, re-create the event.
	 */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$settings = dadsfam_backups_get_settings();
		if ( ! self::enabled( $settings ) ) {
			return;
		}
		wp_schedule_event( self::next_timestamp( (string) $settings['schedule_db_time'] ), self::interval( $settings ), self::HOOK );
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: frequency, 2: time */
				__( 'Extra database backups enabled (%1$s at %2$s).', 'dadsfam-backups' ),
				(string) $settings['schedule_db_freq'],
				(string) $settings['schedule_db_time']
			),
			'info'
		);
	}

	/**
	 * Re-create the event if it went missing; remove it if it should not exist.
	 */
	public static function maybe_heal() {
		$on  = self::enabled();
		$has = (bool) wp_next_scheduled( self::HOOK );
		if ( $on && ! $has ) {
			$settings = dadsfam_backups_get_settings();
			wp_schedule_event( self::next_timestamp( (string) $settings['schedule_db_time'] ), self::interval( $settings ), self::HOOK );
		} elseif ( ! $on && $has ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Cron schedule key.
	 *
	 * @param array $settings Settings.
	 * @return string
	 */
	private static function interval( array $settings ) {
		return ( isset( $settings['schedule_db_freq'] ) && 'weekly' === $settings['schedule_db_freq'] ) ? 'dadsfam_backups_weekly' : 'daily';
	}

	/**
	 * Next occurrence of a HH:MM time in the site's timezone.
	 *
	 * @param string $time HH:MM.
	 * @return int
	 */
	private static function next_timestamp( $time ) {
		$parts = explode( ':', $time );
		$hour  = isset( $parts[0] ) ? max( 0, min( 23, (int) $parts[0] ) ) : 12;
		$min   = isset( $parts[1] ) ? max( 0, min( 59, (int) $parts[1] ) ) : 0;
		$tz    = wp_timezone();
		$now   = new DateTime( 'now', $tz );
		$run   = new DateTime( 'now', $tz );
		$run->setTime( $hour, $min, 0 );
		if ( $run <= $now ) {
			$run->modify( '+1 day' );
		}
		return $run->getTimestamp();
	}

	/**
	 * Human next-run for the UI.
	 *
	 * @return string
	 */
	public static function next_run_human() {
		$ts = wp_next_scheduled( self::HOOK );
		if ( ! $ts ) {
			return __( 'Not scheduled', 'dadsfam-backups' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/**
	 * Cron entry point.
	 */
	public static function run() {
		$engine = DadsFam_Backups_Engine::instance();
		if ( $engine->is_running() ) {
			// A full backup already includes the database; nothing is lost.
			DadsFam_Backups_Logger::log( __( 'Extra database backup skipped — another backup was already running.', 'dadsfam-backups' ), 'info' );
			return;
		}
		if ( DadsFam_Backups_Restore::instance()->is_running() ) {
			DadsFam_Backups_Logger::log( __( 'Extra database backup skipped — a restore is running.', 'dadsfam-backups' ), 'info' );
			return;
		}
		$result = $engine->start( 'scheduled', array( 'database' => true ), array( 'schedule' => 'database' ) );
		if ( is_wp_error( $result ) ) {
			if ( 'dadsfam_backups_busy' === $result->get_error_code() ) {
				// Another backup began in the same instant; it includes the database.
				DadsFam_Backups_Logger::log( __( 'Extra database backup skipped — another backup was already running.', 'dadsfam-backups' ), 'info' );
				return;
			}
			DadsFam_Backups_Logger::log( __( 'Extra database backup could not start: ', 'dadsfam-backups' ) . $result->get_error_message(), 'error' );
			return;
		}
		DadsFam_Backups_Scheduler::instance()->drive();
	}
}

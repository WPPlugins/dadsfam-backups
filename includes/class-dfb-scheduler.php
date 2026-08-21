<?php
/**
 * Scheduling: custom cron intervals, a self-healing schedule, and a cron
 * driver that ticks the engine across multiple cron invocations so even very
 * large scheduled backups complete without any manual server cron setup.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Scheduler {

	const HOOK_RUN      = 'dadsfam_backups_scheduled_backup';
	const HOOK_CONTINUE = 'dadsfam_backups_continue_backup';

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Scheduler
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Scheduler
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'cron_schedules', array( $this, 'add_intervals' ) );
		add_action( self::HOOK_RUN, array( $this, 'run_scheduled' ) );
		add_action( self::HOOK_CONTINUE, array( $this, 'drive' ) );
		// Self-heal the schedule on every admin load.
		add_action( 'admin_init', array( $this, 'maybe_heal' ) );
	}

	/**
	 * Register weekly / monthly intervals.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function add_intervals( $schedules ) {
		if ( ! isset( $schedules['dadsfam_backups_weekly'] ) ) {
			$schedules['dadsfam_backups_weekly'] = array(
				'interval' => 7 * DAY_IN_SECONDS,
				'display'  => __( 'Once Weekly (DadsFam Backups)', 'dadsfam-backups' ),
			);
		}
		if ( ! isset( $schedules['dadsfam_backups_monthly'] ) ) {
			$schedules['dadsfam_backups_monthly'] = array(
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => __( 'Once Monthly (DadsFam Backups)', 'dadsfam-backups' ),
			);
		}
		return $schedules;
	}

	/**
	 * Map a frequency setting to a cron schedule key.
	 *
	 * @param string $freq daily|weekly|monthly.
	 * @return string
	 */
	private function interval_key( $freq ) {
		switch ( $freq ) {
			case 'daily':
				return 'daily';
			case 'monthly':
				return 'dadsfam_backups_monthly';
			case 'weekly':
			default:
				return 'dadsfam_backups_weekly';
		}
	}

	/**
	 * Compute the next run timestamp from the configured time-of-day.
	 *
	 * @return int Unix timestamp.
	 */
	private function next_timestamp() {
		$settings = dadsfam_backups_get_settings();
		$time     = isset( $settings['schedule_time'] ) ? $settings['schedule_time'] : '03:00';
		$parts    = explode( ':', $time );
		$hour     = isset( $parts[0] ) ? max( 0, min( 23, (int) $parts[0] ) ) : 3;
		$min      = isset( $parts[1] ) ? max( 0, min( 59, (int) $parts[1] ) ) : 0;

		$tz  = wp_timezone();
		$now = new DateTime( 'now', $tz );
		$run = new DateTime( 'now', $tz );
		$run->setTime( $hour, $min, 0 );
		if ( $run <= $now ) {
			$run->modify( '+1 day' );
		}
		return $run->getTimestamp();
	}

	/**
	 * Clear the recurring schedule and any pending continuation.
	 */
	public function clear_schedule() {
		$ts = wp_next_scheduled( self::HOOK_RUN );
		while ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK_RUN );
			$ts = wp_next_scheduled( self::HOOK_RUN );
		}
		wp_clear_scheduled_hook( self::HOOK_RUN );
		wp_clear_scheduled_hook( self::HOOK_CONTINUE );
	}

	/**
	 * (Re)schedule based on current settings.
	 */
	public function reschedule() {
		$this->clear_schedule();
		$settings = dadsfam_backups_get_settings();
		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}
		$key = $this->interval_key( $settings['schedule_freq'] );
		wp_schedule_event( $this->next_timestamp(), $key, self::HOOK_RUN );
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: frequency, 2: time */
				__( 'Scheduled backups enabled (%1$s at %2$s).', 'dadsfam-backups' ),
				$settings['schedule_freq'],
				$settings['schedule_time']
			),
			'info'
		);
	}

	/**
	 * Re-create the schedule if it has gone missing (self-healing).
	 */
	public function maybe_heal() {
		$settings = dadsfam_backups_get_settings();
		if ( empty( $settings['schedule_enabled'] ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_RUN ) ) {
			$key = $this->interval_key( $settings['schedule_freq'] );
			wp_schedule_event( $this->next_timestamp(), $key, self::HOOK_RUN );
		}
		// If a job is mid-flight but no continuation is queued, queue one.
		if ( DadsFam_Backups_Engine::instance()->is_running() && ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK_CONTINUE );
		}
	}

	/**
	 * Human-readable next-run string for the UI.
	 *
	 * @return string
	 */
	public function next_run_human() {
		$ts = wp_next_scheduled( self::HOOK_RUN );
		if ( ! $ts ) {
			return __( 'Not scheduled', 'dadsfam-backups' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/**
	 * Cron entry point for a scheduled backup.
	 */
	public function run_scheduled() {
		if ( ! DadsFam_Backups_Engine::instance()->is_running() ) {
			$result = DadsFam_Backups_Engine::instance()->start( 'scheduled' );
			if ( is_wp_error( $result ) ) {
				DadsFam_Backups_Logger::log( __( 'Scheduled backup could not start: ', 'dadsfam-backups' ) . $result->get_error_message(), 'error' );
				return;
			}
		}
		$this->drive();
	}

	/**
	 * Drive the engine through ticks within a safe time budget; queue a
	 * continuation if the backup is not yet finished.
	 */
	public function drive() {
		$engine   = DadsFam_Backups_Engine::instance();
		$settings = dadsfam_backups_get_settings();
		$budget   = max( 10, (int) $settings['tick_seconds'] ) + 10;
		$deadline = microtime( true ) + $budget;

		do {
			$status = $engine->tick();
			if ( ! empty( $status['done'] ) ) {
				wp_clear_scheduled_hook( self::HOOK_CONTINUE );
				return;
			}
		} while ( microtime( true ) < $deadline );

		// Not finished — continue shortly.
		if ( ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
			wp_schedule_single_event( time() + 20, self::HOOK_CONTINUE );
		}
	}
}

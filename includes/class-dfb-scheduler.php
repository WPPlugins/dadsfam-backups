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
	 * Secret that authorises the background driver's loopback request.
	 */
	const OPT_SECRET = 'dadsfam_backups_drive_secret';

	/**
	 * How many hand-overs in a row made no progress.
	 */
	const OPT_CHAIN = 'dadsfam_backups_drive_chain';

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
		// 2.0.0: the background driver. It is reached by a loopback request that
		// carries no cookies, so it cannot use a nonce or a capability check — a
		// server-held secret is what authorises it.
		add_action( 'wp_ajax_dadsfam_backups_drive', array( $this, 'ajax_drive' ) );
		add_action( 'wp_ajax_nopriv_dadsfam_backups_drive', array( $this, 'ajax_drive' ) );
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
			// "Already in progress" here means another request began this very
			// backup a moment ago. That is not a failure: help it along instead.
			if ( is_wp_error( $result ) && 'dadsfam_backups_busy' !== $result->get_error_code() ) {
				DadsFam_Backups_Logger::log( __( 'Scheduled backup could not start: ', 'dadsfam-backups' ) . $result->get_error_message(), 'error' );
				return;
			}
		}
		$this->drive();
	}

	/**
	 * Drive the engine through steps until the backup is finished or this
	 * request has done its share, then hand over.
	 *
	 * How long "its share" is depends on where it is running:
	 *
	 *  - From the command line (a real server cron running wp-cron.php, or
	 *    WP-CLI) nothing is waiting on the request and PHP has no time limit,
	 *    so it keeps going — up to ten minutes — and an ordinary backup is done
	 *    in a single run. Until 2.0.0 every run did about 25 seconds of work
	 *    and then waited for the next cron run, so on a 15-minute server cron a
	 *    backup of twenty steps took five hours.
	 *  - Inside a web request it does one short slice, exactly as before, and
	 *    then asks the site to call itself straight away to do the next one,
	 *    instead of waiting for the next visitor or cron run.
	 *
	 * The continuation event is still queued either way: it is the fallback
	 * when a host blocks a site from calling itself.
	 */
	public function drive() {
		$engine   = DadsFam_Backups_Engine::instance();
		$settings = dadsfam_backups_get_settings();
		$cli      = self::is_cli();
		$gentle   = ( isset( $settings['perf_mode'] ) && 'gentle' === $settings['perf_mode'] );
		$budget   = $cli ? 600 : max( 10, (int) $settings['tick_seconds'] ) + 10;

		/**
		 * Filter how many seconds one run may spend driving a backup.
		 *
		 * @since 2.0.0
		 *
		 * @param int  $budget Seconds.
		 * @param bool $cli    Whether this is a command-line run (server cron, WP-CLI).
		 */
		$budget     = max( 5, (int) apply_filters( 'dadsfam_backups_drive_budget', $budget, $cli ) );
		$deadline   = microtime( true ) + $budget;
		$waited     = false;
		$busy_since = 0.0;

		do {
			if ( $gentle ) {
				$this->breathe( $cli );
			}
			$status = $engine->tick();
			if ( ! empty( $status['done'] ) ) {
				DadsFam_Backups_Mutex::forget( 'cron' );
				if ( wp_next_scheduled( self::HOOK_CONTINUE ) ) {
					wp_clear_scheduled_hook( self::HOOK_CONTINUE );
				}
				delete_option( self::OPT_CHAIN );
				return;
			}
			if ( ! empty( $status['busy'] ) ) {
				// Another request is doing this step right now. A web request
				// leaves it to that one. A command-line run waits its turn for
				// up to 50 seconds: the other is usually a short web slice — or
				// a step that died, whose lock lapses after 45 seconds — and
				// this run can then carry the backup all the way to the end. If
				// it is still busy after that, the other is a long run too.
				if ( 0.0 === $busy_since ) {
					$busy_since = microtime( true );
				}
				if ( ! $cli || microtime( true ) - $busy_since > 50 ) {
					$waited = true;
					break;
				}
				sleep( 2 );
			} else {
				$busy_since = 0.0;
			}
		} while ( microtime( true ) < $deadline );

		if ( $waited ) {
			// Another request has this backup. If it is alive it sees to its
			// own next step. If it died mid-step — a host timeout, a restart —
			// its lock expires within 45 seconds, and nothing else would ever
			// come back for the backup. So one continuation is left queued for
			// just after that, and this request does not chain: it has done
			// nothing to hand over.
			//
			// The list of scheduled events is read from the database first,
			// never from what this request remembered at its start: writing an
			// old copy back is what could re-queue an event another request
			// had just run.
			DadsFam_Backups_Mutex::forget( 'cron' );
			if ( ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
				wp_schedule_single_event( time() + 50, self::HOOK_CONTINUE );
			}
			return;
		}

		// Not finished — continue shortly. This request may have been running
		// for minutes, so the list of scheduled events is read again from the
		// database first, not from what this request remembered at its start.
		DadsFam_Backups_Mutex::forget( 'cron' );
		if ( ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
			wp_schedule_single_event( time() + 20, self::HOOK_CONTINUE );
		}
		if ( ! $cli ) {
			$this->chain();
		}
	}

	/**
	 * Ask the site to call itself and carry on with the running backup.
	 *
	 * Non-blocking: this request does not wait for an answer. If the call never
	 * arrives (some hosts block it), the continuation event and the page-view
	 * heartbeat carry the backup on exactly as they always have.
	 *
	 * @since 2.0.0
	 */
	public function chain() {
		/**
		 * Filter whether a running backup may be carried on by loopback requests.
		 *
		 * @since 2.0.0
		 *
		 * @param bool $allow Default true.
		 */
		if ( ! apply_filters( 'dadsfam_backups_drive_chain', true ) ) {
			return;
		}
		$job = DadsFam_Backups_Engine::instance()->get_job();
		if ( ! is_array( $job ) || empty( $job['stage'] ) || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return;
		}
		if ( get_transient( 'dadsfam_backups_drive_spawn' ) ) {
			return; // One was sent a moment ago.
		}

		// Never chain round and round on a backup that is not getting anywhere:
		// after six hand-overs in a row with nothing to show, stop and leave it
		// to cron, which tries far less often.
		$sig  = md5(
			(string) wp_json_encode(
				array(
					$job['stage'],
					isset( $job['progress'] ) ? $job['progress'] : 0,
					isset( $job['message'] ) ? $job['message'] : '',
					isset( $job['db']['rows_done'] ) ? $job['db']['rows_done'] : 0,
					isset( $job['files']['offset'] ) ? $job['files']['offset'] : 0,
					isset( $job['fin'] ) ? $job['fin'] : '',
				)
			)
		);
		$seen = get_option( self::OPT_CHAIN, array() );
		$same = ( is_array( $seen ) && isset( $seen['sig'], $seen['n'] ) && $seen['sig'] === $sig ) ? (int) $seen['n'] + 1 : 0;
		update_option(
			self::OPT_CHAIN,
			array(
				'sig' => $sig,
				'n'   => $same,
			),
			false
		);
		if ( $same >= 6 ) {
			return;
		}

		set_transient( 'dadsfam_backups_drive_spawn', 1, 3 );
		$secret = get_option( self::OPT_SECRET );
		if ( ! $secret ) {
			$secret = wp_generate_password( 32, false, false );
			update_option( self::OPT_SECRET, $secret, false );
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, applied exactly as core applies it to loopback requests.
				'headers'   => array( 'Cache-Control' => 'no-cache' ),
				'body'      => array(
					'action' => 'dadsfam_backups_drive',
					'secret' => $secret,
				),
			)
		);
	}

	/**
	 * The loopback endpoint behind chain().
	 *
	 * @since 2.0.0
	 */
	public function ajax_drive() {
		$secret = isset( $_POST['secret'] ) ? (string) wp_unslash( $_POST['secret'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with the stored secret in constant time, never stored or printed; a loopback carries no nonce.
		$stored = get_option( self::OPT_SECRET );
		if ( ! $stored || '' === $secret || ! hash_equals( (string) $stored, $secret ) ) {
			status_header( 403 );
			wp_die( '', '', array( 'response' => 403 ) );
		}
		// The caller does not wait for an answer, so carry on after it hangs up,
		// and let the web server close the connection straight away where it
		// can — the same steps, in the same order, as WordPress's own wp-cron.php.
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			echo 'ok'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal.
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			echo 'ok'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal.
			litespeed_finish_request();
		}
		if ( DadsFam_Backups_Engine::instance()->is_running() ) {
			$this->drive();
		}
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Is this a command-line run (a real server cron running wp-cron.php, or WP-CLI)?
	 *
	 * @since 2.0.0
	 *
	 * @return bool
	 */
	public static function is_cli() {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || 'cli' === PHP_SAPI;
	}

	/**
	 * "Gentle" mode: let the server catch its breath before the next step.
	 *
	 * From the command line the whole run also drops to a low CPU priority, so
	 * a visitor's page always wins. (Only there: a web worker goes on to serve
	 * other requests and has to keep its normal priority.)
	 *
	 * @since 2.0.0
	 *
	 * @param bool $cli Whether this is a command-line run.
	 */
	private function breathe( $cli ) {
		static $niced = false;
		if ( $cli && ! $niced ) {
			$niced = true;
			if ( function_exists( 'proc_nice' ) ) {
				@proc_nice( 10 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not allowed on every host; the backup runs either way.
			}
		}
		$load  = function_exists( 'sys_getloadavg' ) ? sys_getloadavg() : false;
		$cores = self::cores();
		$waits = 0;
		while ( $waits < 3 && is_array( $load ) && isset( $load[0] ) && (float) $load[0] > ( 1.5 * $cores ) ) {
			sleep( 2 );
			$load = sys_getloadavg();
			++$waits;
		}
		usleep( 300000 );
	}

	/**
	 * How many processor cores the server reports (2 when it will not say).
	 *
	 * @since 2.0.0
	 *
	 * @return int
	 */
	public static function cores() {
		static $cores = null;
		if ( null === $cores ) {
			$cores = 2;
			$info  = @is_readable( '/proc/cpuinfo' ) ? @file_get_contents( '/proc/cpuinfo' ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local system file, not a URL; hidden on some hosts, where the default stands.
			if ( is_string( $info ) && '' !== $info ) {
				$found = preg_match_all( '/^processor\s*:/m', $info );
				if ( $found > 0 ) {
					$cores = (int) $found;
				}
			}
		}
		return $cores;
	}
}

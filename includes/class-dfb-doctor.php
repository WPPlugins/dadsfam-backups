<?php
/**
 * Autopilot — the part that puts things right by itself.
 *
 * Once an hour, and whenever a backup fails, it goes through a short list of
 * things that are known to go wrong on real hosting, and repairs the ones
 * that can be repaired safely. The rules it keeps to:
 *
 * - It only ever restores what the settings already say should be there
 *   (a schedule that has lost its booking, a backup that was missed), tidies
 *   what is certainly rubbish, or tries a failed backup one more time.
 * - It never deletes a backup, never changes where copies go, and never
 *   restores anything.
 * - Every repair is written to the activity log in plain English.
 * - It remembers what it tried. A repair that did not work twice running is
 *   not tried a third time: it is handed to the site's owner instead.
 * - One switch turns all of it off.
 *
 * @package DadsFam_Backups
 * @since   2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Self-repair.
 */
class DadsFam_Backups_Doctor {

	const CRON_RETRY = 'dadsfam_backups_autopilot_retry';

	/** Seconds between two automatic second tries of a failed backup. */
	const RETRY_EVERY = 21600;

	/** Seconds to wait before the second try. */
	const RETRY_AFTER = 600;

	/**
	 * Guard against a check starting a check.
	 *
	 * @var bool
	 */
	private static $busy = false;

	/**
	 * Hook in.
	 */
	public static function hooks() {
		add_action( DADSFAM_BACKUPS_CRON_WATCHDOG, array( __CLASS__, 'hourly' ), 60, 0 );
		add_action( self::CRON_RETRY, array( __CLASS__, 'second_try' ), 10, 0 );
		add_action( 'dadsfam_backups_backup_failed', array( __CLASS__, 'on_fail' ), 40, 2 );
		add_action( 'dadsfam_backups_backup_complete', array( __CLASS__, 'on_backup' ), 40, 1 );
	}

	/**
	 * Whether it is allowed to repair things.
	 *
	 * @return bool
	 */
	public static function may_fix() {
		$prefs = DadsFam_Backups_Brain::prefs();
		return ! empty( $prefs['fix'] );
	}

	/**
	 * The hourly look-over.
	 */
	public static function hourly() {
		try {
			self::run( 'hourly' );
		} catch ( \Throwable $e ) {
			DadsFam_Backups_Logger::log(
				/* translators: %s: error message */
				sprintf( __( 'Autopilot could not finish its check: %s', 'dadsfam-backups' ), $e->getMessage() ),
				'warning'
			);
		}
	}

	/* ----------------------------------------------------------------- */
	/* Memory of what was tried                                          */
	/* ----------------------------------------------------------------- */

	/**
	 * What is remembered about one kind of repair.
	 *
	 * @param string $key Repair.
	 * @return array { tries, worked, failed_running, last, quiet_until }
	 */
	private static function memory( $key ) {
		$all = DadsFam_Backups_Brain::instance()->get( 'fixes' );
		$one = ( isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) ? $all[ $key ] : array();
		return array_merge(
			array(
				'tries'          => 0,
				'worked'         => 0,
				'failed_running' => 0,
				'last'           => 0,
				'quiet_until'    => 0,
			),
			$one
		);
	}

	/**
	 * Remember how a repair went, and write it to the list shown on screen.
	 *
	 * @param string $key    Repair.
	 * @param bool   $worked Whether it worked.
	 * @param string $text   What was done, in plain English.
	 */
	private static function remember( $key, $worked, $text ) {
		$brain = DadsFam_Backups_Brain::instance();
		$mem   = self::memory( $key );
		++$mem['tries'];
		$mem['last'] = time();
		if ( $worked ) {
			++$mem['worked'];
			$mem['failed_running'] = 0;
		} else {
			++$mem['failed_running'];
			if ( $mem['failed_running'] >= 2 ) {
				// Twice running: stop trying for a day and say so.
				$mem['quiet_until'] = time() + DAY_IN_SECONDS;
			}
		}
		$all         = $brain->get( 'fixes' );
		$all[ $key ] = $mem;
		$brain->set( 'fixes', $all );

		$log   = $brain->get( 'fixlog' );
		$log[] = array(
			't' => time(),
			'k' => $key,
			'w' => $worked ? 1 : 0,
			'm' => $text,
		);
		$brain->set( 'fixlog', array_slice( $log, -30 ) );
		/* translators: %s: what Autopilot did */
		DadsFam_Backups_Logger::log( sprintf( __( 'Autopilot: %s', 'dadsfam-backups' ), $text ), $worked ? 'success' : 'warning' );
	}

	/**
	 * Note when a fault was first seen, or clear the note once it has gone.
	 *
	 * @param string $key  Repair.
	 * @param int    $when When it was first seen; 0 to clear.
	 */
	private static function sighting( $key, $when ) {
		$brain = DadsFam_Backups_Brain::instance();
		$all   = $brain->get( 'fixes' );
		$one   = ( isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) ? $all[ $key ] : array();
		if ( $when > 0 ) {
			$one['seen'] = (int) $when;
		} else {
			unset( $one['seen'] );
		}
		$all[ $key ] = $one;
		$brain->set( 'fixes', $all );
	}

	/**
	 * Whether a repair has been stood down for now.
	 *
	 * @param string $key Repair.
	 * @return bool
	 */
	private static function quiet( $key ) {
		$mem = self::memory( $key );
		return $mem['quiet_until'] > time();
	}

	/**
	 * One line of a check's result.
	 *
	 * @param string $key   Check.
	 * @param string $state ok|fixed|needs_you|note.
	 * @param string $title Short name.
	 * @param string $text  What was found or done.
	 * @return array
	 */
	private static function line( $key, $state, $title, $text ) {
		return array(
			'key'   => $key,
			'state' => $state,
			'title' => $title,
			'text'  => $text,
		);
	}

	/* ----------------------------------------------------------------- */
	/* The look-over                                                     */
	/* ----------------------------------------------------------------- */

	/**
	 * Go through the list.
	 *
	 * @param string $why hourly|asked.
	 * @return array List of result lines.
	 */
	public static function run( $why = 'hourly' ) {
		if ( self::$busy ) {
			return array();
		}
		self::$busy = true;
		$fix        = self::may_fix();
		$results    = array();
		$checks     = array( 'check_schedule', 'check_overdue', 'check_private', 'check_leftovers', 'check_room', 'check_newest' );
		foreach ( $checks as $check ) {
			try {
				$line = self::$check( $fix );
				if ( is_array( $line ) ) {
					$results[] = $line;
				}
			} catch ( \Throwable $e ) {
				$results[] = self::line( $check, 'note', __( 'A check could not run', 'dadsfam-backups' ), $e->getMessage() );
			}
		}
		$results = array_merge( $results, self::check_destinations() );

		/**
		 * Add to, or change, what Autopilot checks.
		 *
		 * @since 2.1.0
		 *
		 * @param array $results Result lines: key, state (ok|fixed|needs_you|note), title, text.
		 * @param bool  $fix     Whether repairs are allowed.
		 */
		$results = (array) apply_filters( 'dadsfam_backups_autopilot_checks', $results, $fix );

		DadsFam_Backups_Brain::instance()->set(
			'doctor',
			array(
				't'       => time(),
				'why'     => sanitize_key( $why ),
				'results' => array_values( $results ),
			)
		);
		self::$busy = false;
		return $results;
	}

	/**
	 * The last look-over, without running a new one.
	 *
	 * @return array { t, results }
	 */
	public static function last() {
		$last = DadsFam_Backups_Brain::instance()->get( 'doctor' );
		return array(
			't'       => isset( $last['t'] ) ? (int) $last['t'] : 0,
			'results' => ( isset( $last['results'] ) && is_array( $last['results'] ) ) ? $last['results'] : array(),
		);
	}

	/**
	 * A schedule that is switched on must have its next run booked.
	 *
	 * @param bool $fix Whether repairs are allowed.
	 * @return array|null
	 */
	private static function check_schedule( $fix ) {
		$sched = DadsFam_Backups_Operations::get_schedule();
		if ( ! is_array( $sched ) || empty( $sched['enabled'] ) ) {
			return null;
		}
		$title = __( 'Automatic backups are booked', 'dadsfam-backups' );
		if ( ! empty( $sched['cron_ok'] ) ) {
			return self::line( 'schedule', 'ok', $title, __( 'The next automatic backup is booked.', 'dadsfam-backups' ) );
		}
		if ( ! $fix || self::quiet( 'schedule' ) ) {
			return self::line( 'schedule', 'needs_you', __( 'Automatic backups have lost their booking', 'dadsfam-backups' ), __( 'The schedule is on, but the next run is not booked, so no automatic backup would happen. Open Schedule and press Save to book it again.', 'dadsfam-backups' ) );
		}
		DadsFam_Backups_Operations::fix_schedule();
		$after  = DadsFam_Backups_Operations::get_schedule();
		$worked = is_array( $after ) && ! empty( $after['cron_ok'] );
		self::remember( 'schedule', $worked, $worked ? __( 'the automatic backup had lost its booking, so it was booked again.', 'dadsfam-backups' ) : __( 'the automatic backup has lost its booking and could not be booked again.', 'dadsfam-backups' ) );
		return $worked
			? self::line( 'schedule', 'fixed', $title, __( 'The next run had lost its booking. It has been booked again.', 'dadsfam-backups' ) )
			: self::line( 'schedule', 'needs_you', __( 'Automatic backups have lost their booking', 'dadsfam-backups' ), __( 'The next run is not booked and booking it again did not work. This usually means WordPress\'s own scheduler is switched off on this hosting: ask your host to run wp-cron.php every 15 minutes.', 'dadsfam-backups' ) );
	}

	/**
	 * A backup that should have run by now, going by this site's own rhythm
	 * or by a booking that is long past, is made now.
	 *
	 * @param bool $fix Whether repairs are allowed.
	 * @return array|null
	 */
	private static function check_overdue( $fix ) {
		$health = DadsFam_Backups_Operations::get_health();
		if ( ! is_array( $health ) ) {
			return null;
		}
		$model  = DadsFam_Backups_Brain::instance()->model();
		$now    = time();
		$next   = isset( $health['next_scheduled_at'] ) ? (int) $health['next_scheduled_at'] : 0;
		$last   = max( $model['last'], isset( $health['last_backup_at'] ) ? (int) $health['last_backup_at'] : 0 );
		$booked = $next > 0;
		if ( ! $booked || ! empty( $health['running'] ) ) {
			return null; // Nothing is scheduled, or one is running right now.
		}
		$late_by_booking = ( $now - $next ) > 2 * HOUR_IN_SECONDS;
		$late_by_rhythm  = $model['steady'] && $last > 0 && ( $now - $last ) > max( 2.2 * $model['gap'], $model['gap'] + 2 * HOUR_IN_SECONDS );
		$title           = __( 'Backups are running on time', 'dadsfam-backups' );
		$mem             = self::memory( 'overdue' );
		$seen            = isset( $mem['seen'] ) ? (int) $mem['seen'] : 0;
		if ( ! $late_by_booking && ! $late_by_rhythm ) {
			if ( $seen ) {
				self::sighting( 'overdue', 0 );
			}
			if ( $model['steady'] ) {
				/* translators: %s: length of time between backups */
				return self::line( 'overdue', 'ok', $title, sprintf( __( 'Backups here run about every %s, and the last one was on time.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( $model['gap'] ) ) );
			}
			return self::line( 'overdue', 'ok', $title, __( 'The next automatic backup is not yet due.', 'dadsfam-backups' ) );
		}
		if ( ! $seen ) {
			self::sighting( 'overdue', $now );
		}
		$late = $last > 0
			/* translators: %s: length of time since the last backup */
			? sprintf( __( 'The last backup was %s ago, and one should have run since.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( $now - $last ) )
			: __( 'An automatic backup should have run by now and has not.', 'dadsfam-backups' );
		if ( ! $fix || self::quiet( 'overdue' ) || ( $now - $mem['last'] ) < 12 * HOUR_IN_SECONDS ) {
			return self::line( 'overdue', 'needs_you', __( 'A backup is overdue', 'dadsfam-backups' ), $late . ' ' . __( 'Press Back Up Now on the Home screen. If it keeps happening, WordPress\'s scheduler is not running on this hosting: ask your host to run wp-cron.php every 15 minutes.', 'dadsfam-backups' ) );
		}
		// The site's own scheduler gets the first go. A late backup is very
		// often about to run in this same pass of the scheduler, so one is only
		// made up when an earlier look, most of an hour ago, already found it
		// late and it is still missing now.
		if ( ! $seen || ( $now - $seen ) < 50 * MINUTE_IN_SECONDS ) {
			return self::line( 'overdue', 'note', __( 'A backup is due', 'dadsfam-backups' ), $late . ' ' . __( 'The site\'s scheduler is being given the chance to run it first. If it is still missing at the next look, one will be started. Press Back Up Now on the Home screen if you would rather not wait.', 'dadsfam-backups' ) );
		}
		$started = DadsFam_Backups_Operations::start_backup();
		$worked  = ! is_wp_error( $started );
		self::sighting( 'overdue', 0 );
		self::remember( 'overdue', $worked, $worked ? __( 'a backup was overdue, so one was started.', 'dadsfam-backups' ) : __( 'a backup is overdue and starting one did not work.', 'dadsfam-backups' ) );
		return $worked
			? self::line( 'overdue', 'fixed', __( 'A missed backup was made up', 'dadsfam-backups' ), $late . ' ' . __( 'One has been started.', 'dadsfam-backups' ) )
			: self::line( 'overdue', 'needs_you', __( 'A backup is overdue', 'dadsfam-backups' ), $late . ' ' . __( 'Starting one did not work — press Back Up Now on the Home screen to see why.', 'dadsfam-backups' ) );
	}

	/**
	 * The backups folder must not be downloadable. This cannot be repaired
	 * from inside WordPress when the server ignores the protection file, so
	 * the owner is told exactly what to send the host.
	 *
	 * @return array|null
	 */
	private static function check_private() {
		$result = DadsFam_Backups_Privacy::result();
		if ( empty( $result['status'] ) || ! in_array( $result['status'], array( 'private', 'exposed' ), true ) ) {
			return null; // Not tested yet: say nothing rather than guess.
		}
		if ( 'private' === $result['status'] ) {
			return self::line( 'private', 'ok', __( 'The backups folder is private', 'dadsfam-backups' ), __( 'Nobody can download a backup by guessing its address.', 'dadsfam-backups' ) );
		}
		$advice = DadsFam_Backups_Privacy::fix( $result );
		return self::line( 'private', 'needs_you', __( 'The backups folder can be reached from the internet', 'dadsfam-backups' ), isset( $advice['text'] ) ? (string) $advice['text'] : '' );
	}

	/**
	 * Leftovers from interrupted work are cleared once they add up.
	 *
	 * @param bool $fix Whether repairs are allowed.
	 * @return array|null
	 */
	private static function check_leftovers( $fix ) {
		$scan  = DadsFam_Backups_Housekeeping::scan( false, true );
		$bytes = isset( $scan['removable_bytes'] ) ? (int) $scan['removable_bytes'] : 0;
		$title = __( 'No leftovers taking up room', 'dadsfam-backups' );
		if ( $bytes < 50 * MB_IN_BYTES ) {
			return self::line( 'leftovers', 'ok', $title, __( 'Nothing is left behind from interrupted backups.', 'dadsfam-backups' ) );
		}
		if ( ! $fix || self::quiet( 'leftovers' ) ) {
			/* translators: %s: size */
			return self::line( 'leftovers', 'needs_you', __( 'Leftovers are taking up room', 'dadsfam-backups' ), sprintf( __( '%s of working files from interrupted backups can be cleared. Open Help & tools → Health check and press the clean-up button.', 'dadsfam-backups' ), size_format( $bytes, 1 ) ) );
		}
		$done = DadsFam_Backups_Housekeeping::clean( false );
		if ( empty( $done['ran'] ) ) {
			// The plugin's own hourly tidy-up has already had its turn this hour.
			/* translators: %s: size */
			return self::line( 'leftovers', 'note', __( 'Leftovers are waiting to be cleared', 'dadsfam-backups' ), sprintf( __( '%s of working files from interrupted backups will be cleared at the next hourly tidy-up. No backup is affected.', 'dadsfam-backups' ), size_format( $bytes, 1 ) ) );
		}
		$freed  = isset( $done['bytes'] ) ? (int) $done['bytes'] : 0;
		$worked = $freed > 0;
		/* translators: %s: size */
		self::remember( 'leftovers', $worked, $worked ? sprintf( __( 'cleared %s of working files left behind by interrupted backups.', 'dadsfam-backups' ), size_format( $freed, 1 ) ) : __( 'working files from interrupted backups could not be cleared.', 'dadsfam-backups' ) );
		return $worked
			/* translators: %s: size */
			? self::line( 'leftovers', 'fixed', __( 'Leftovers cleared', 'dadsfam-backups' ), sprintf( __( '%s of working files from interrupted backups were cleared. No backup was touched.', 'dadsfam-backups' ), size_format( $freed, 1 ) ) )
			: self::line( 'leftovers', 'needs_you', __( 'Leftovers are taking up room', 'dadsfam-backups' ), __( 'Working files from interrupted backups could not be cleared. Open Help & tools → Health check to see them.', 'dadsfam-backups' ) );
	}

	/**
	 * Is there room for the next backup, now and soon?
	 *
	 * @return array|null
	 */
	private static function check_room() {
		$health = DadsFam_Backups_Operations::get_health();
		$model  = DadsFam_Backups_Brain::instance()->model();
		if ( is_array( $health ) && isset( $health['space_for_next'] ) && ! $health['space_for_next'] ) {
			return self::line( 'room', 'needs_you', __( 'Not enough room for the next backup', 'dadsfam-backups' ), __( 'The server does not have enough free space to make another backup. Ask your host for more space, or clear out old files.', 'dadsfam-backups' ) );
		}
		if ( null !== $model['days_left'] && $model['days_left'] < 14 ) {
			/* translators: %s: length of time */
			return self::line( 'room', 'needs_you', __( 'The server is running out of room', 'dadsfam-backups' ), sprintf( __( 'Free space has been shrinking at every backup. At this rate there is room for about %s more.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( $model['days_left'] * DAY_IN_SECONDS ) ) );
		}
		return self::line( 'room', 'ok', __( 'There is room for the next backup', 'dadsfam-backups' ), __( 'The server has the space the next backup needs.', 'dadsfam-backups' ) );
	}

	/**
	 * Was the newest backup normal for this site?
	 *
	 * @return array|null
	 */
	private static function check_newest() {
		$brain = DadsFam_Backups_Brain::instance();
		$model = $brain->model();
		if ( ! $model['ready'] ) {
			return null;
		}
		$odd = $brain->verdict();
		if ( empty( $odd ) ) {
			return self::line( 'newest', 'ok', __( 'The newest backup looks normal', 'dadsfam-backups' ), __( 'Its size, file count and database rows match what this site usually produces.', 'dadsfam-backups' ) );
		}
		$warn = false;
		$text = array();
		foreach ( $odd as $o ) {
			$warn   = $warn || 'warn' === $o[1];
			$text[] = $o[2];
		}
		return self::line( 'newest', $warn ? 'needs_you' : 'note', __( 'The newest backup is not like the others', 'dadsfam-backups' ), implode( ' ', $text ) );
	}

	/**
	 * Each off-site destination.
	 *
	 * @return array
	 */
	private static function check_destinations() {
		$model = DadsFam_Backups_Brain::instance()->model();
		$out   = array();
		foreach ( $model['dests'] as $key => $d ) {
			$name = DadsFam_Backups_Brain::dest_name( $key );
			if ( $d['streak'] >= 2 ) {
				/* translators: %s: destination name */
				$title = sprintf( __( '%s is not taking copies', 'dadsfam-backups' ), $name );
				/* translators: 1: destination name, 2: number of uploads */
				$text  = sprintf( __( 'The last %2$d copies sent to %1$s did not arrive. Open Off-site and press “Test it” for %1$s.', 'dadsfam-backups' ), $name, (int) $d['streak'] );
				$out[] = self::line( 'dest_' . $key, 'needs_you', $title, $text );
			} elseif ( $d['slower'] >= 2.5 ) {
				/* translators: %s: destination name */
				$title = sprintf( __( '%s has slowed down', 'dadsfam-backups' ), $name );
				/* translators: %s: a number, e.g. 2.8 */
				$text  = sprintf( __( 'Recent copies took about %s times as long as they used to. They still arrive.', 'dadsfam-backups' ), number_format_i18n( $d['slower'], 1 ) );
				$out[] = self::line( 'dest_' . $key, 'note', $title, $text );
			} elseif ( $d['n'] > 0 ) {
				/* translators: %s: destination name */
				$title = sprintf( __( '%s is taking copies', 'dadsfam-backups' ), $name );
				$text  = __( 'The last copy arrived.', 'dadsfam-backups' );
				if ( $d['secs'] > 0 ) {
					/* translators: %s: length of time */
					$text = sprintf( __( 'A copy usually takes about %s.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( $d['secs'] ) );
				}
				$out[] = self::line( 'dest_' . $key, 'ok', $title, $text );
			}
		}
		return $out;
	}

	/* ----------------------------------------------------------------- */
	/* When a backup fails                                               */
	/* ----------------------------------------------------------------- */

	/**
	 * Work out why, do what can be done about it, and try once more.
	 *
	 * @param string $message What the server said.
	 * @param array  $work    Details from the engine.
	 */
	public static function on_fail( $message, $work = array() ) {
		try {
			self::treat_failure( (string) $message );
		} catch ( \Throwable $e ) {
			unset( $e ); // A failed repair must never make a failed backup worse.
		}
		unset( $work );
	}

	/**
	 * The treatment itself.
	 *
	 * @param string $message What the server said.
	 */
	private static function treat_failure( $message ) {
		if ( ! self::may_fix() ) {
			return;
		}
		$kind = DadsFam_Backups_Brain::classify( $message );
		if ( 'cancel' === $kind || 'zip' === $kind ) {
			return; // Stopped on purpose, or something a second try cannot change.
		}
		$mem = self::memory( 'second_try' );
		if ( ( time() - $mem['last'] ) < self::RETRY_EVERY || self::quiet( 'second_try' ) ) {
			DadsFam_Backups_Logger::log( __( 'Autopilot: this backup failed too, and one second try was already made in the last six hours, so it is being left for you to look at.', 'dadsfam-backups' ), 'warning' );
			return;
		}
		$did = '';
		if ( 'memory' === $kind || 'time' === $kind ) {
			$settings = dadsfam_backups_get_settings();
			if ( isset( $settings['perf_mode'] ) && 'auto' === $settings['perf_mode'] ) {
				// Saved directly: this runs from the site's scheduler, where no
				// user is signed in, and only this one value is touched.
				$saved              = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, array() );
				$saved              = is_array( $saved ) ? $saved : array();
				$saved['perf_mode'] = 'gentle';
				update_option( DADSFAM_BACKUPS_OPT_SETTINGS, $saved, false );
				$did           = __( 'The server ran out of memory or time, so backups were switched to gentle mode, which does the same work in smaller steps.', 'dadsfam-backups' );
				$all           = DadsFam_Backups_Brain::instance()->get( 'fixes' );
				$all['gentle'] = array(
					'from' => 'auto',
					't'    => time(),
				);
				DadsFam_Backups_Brain::instance()->set( 'fixes', $all );
			}
		} elseif ( 'disk' === $kind ) {
			$done = DadsFam_Backups_Housekeeping::clean( true );
			if ( ! empty( $done['bytes'] ) ) {
				/* translators: %s: size */
				$did = sprintf( __( 'The server ran out of room, so %s of leftover working files were cleared.', 'dadsfam-backups' ), size_format( (int) $done['bytes'], 1 ) );
			}
		}
		if ( ! wp_next_scheduled( self::CRON_RETRY ) ) {
			wp_schedule_single_event( time() + self::RETRY_AFTER, self::CRON_RETRY );
		}
		$all               = DadsFam_Backups_Brain::instance()->get( 'fixes' );
		$mem['last']       = time();
		$mem['pending']    = time();
		$all['second_try'] = $mem;
		DadsFam_Backups_Brain::instance()->set( 'fixes', $all );
		DadsFam_Backups_Logger::log(
			trim(
				sprintf(
					/* translators: 1: what was changed, may be empty, 2: time of day */
					__( 'Autopilot: a backup failed. %1$s It will be tried once more at %2$s.', 'dadsfam-backups' ),
					$did,
					wp_date( (string) get_option( 'time_format', 'H:i' ), time() + self::RETRY_AFTER )
				)
			),
			'info'
		);
	}

	/**
	 * The one second try.
	 */
	public static function second_try() {
		try {
			self::try_again();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Start the failed backup once more, unless one has been made since.
	 */
	private static function try_again() {
		if ( ! self::may_fix() ) {
			return;
		}
		$health = DadsFam_Backups_Operations::get_health();
		$mem    = self::memory( 'second_try' );
		if ( ( is_array( $health ) && ! empty( $health['running'] ) ) || empty( $mem['pending'] ) ) {
			return;
		}
		if ( is_array( $health ) && ! empty( $health['last_backup_at'] ) && (int) $health['last_backup_at'] > (int) $mem['pending'] ) {
			return; // One has succeeded since: nothing to make up.
		}
		$started = DadsFam_Backups_Operations::start_backup();
		if ( is_wp_error( $started ) ) {
			self::remember( 'second_try', false, __( 'the second try of the failed backup could not be started.', 'dadsfam-backups' ) );
			return;
		}
		DadsFam_Backups_Logger::log( __( 'Autopilot: trying the failed backup once more.', 'dadsfam-backups' ), 'info' );
	}

	/**
	 * A backup finished: if it was the second try, remember that it worked.
	 *
	 * @param array $meta Backup record.
	 */
	public static function on_backup( $meta ) {
		unset( $meta );
		try {
			self::after_backup();
		} catch ( \Throwable $e ) {
			unset( $e ); // Bookkeeping must never get in the way of a backup.
		}
	}

	/**
	 * Note that a second try worked, if this backup was one.
	 */
	private static function after_backup() {
		$brain = DadsFam_Backups_Brain::instance();
		$all   = $brain->get( 'fixes' );
		if ( empty( $all['second_try']['pending'] ) ) {
			return;
		}
		unset( $all['second_try']['pending'] );
		$brain->set( 'fixes', $all );
		$gentle = ! empty( $all['gentle']['t'] ) && ( time() - (int) $all['gentle']['t'] ) < DAY_IN_SECONDS;
		self::remember(
			'second_try',
			true,
			$gentle
				? __( 'the backup that failed has now been made. Gentle mode is what made the difference on this server, so it has been kept.', 'dadsfam-backups' )
				: __( 'the backup that failed has now been made on the second try.', 'dadsfam-backups' )
		);
	}

	/**
	 * What it has repaired, newest first.
	 *
	 * @param int $limit How many.
	 * @return array
	 */
	public static function log( $limit = 8 ) {
		$log = DadsFam_Backups_Brain::instance()->get( 'fixlog' );
		return array_slice( array_reverse( is_array( $log ) ? $log : array() ), 0, max( 1, (int) $limit ) );
	}
}

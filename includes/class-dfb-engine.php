<?php
/**
 * The resumable backup engine.
 *
 * A backup runs as a small state machine driven by repeated ticks (via AJAX
 * for manual runs, or WP-Cron for scheduled runs). Each tick performs a
 * bounded amount of work and persists its progress, so very large sites can
 * be backed up without ever hitting PHP's time or memory limits.
 *
 * Stages: init -> database -> scan -> files -> finalize -> complete
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are translated strings, escaped where they are displayed to the user.

class DadsFam_Backups_Engine {

	/**
	 * A job whose heartbeat is older than this (seconds) is treated as dead,
	 * so a crashed run — or a stale marker restored from a backup — can never
	 * block new backups forever.
	 */
	const STALE_AFTER = 1800;

	/**
	 * The lock that lets only one request work on the backup at a time.
	 */
	const LOCK = 'dadsfam_backups_tick_lock';
	/** Held only while a start is being decided and saved. */
	const START_LOCK = 'dadsfam_backups_start_lock';

	/**
	 * Seconds a hold on the lock lasts without a sign of life. A working
	 * slice renews it at least every 10 seconds (see time_left()); a request
	 * the host killed stops renewing, and the next driver takes over after
	 * this long.
	 */
	const LOCK_TTL = 45;

	/**
	 * The ids of the most recently finished backups (see already_finished()).
	 */
	const OPT_FINISHED = 'dadsfam_backups_finished_ids';

	/**
	 * How many finished ids to remember.
	 */
	const FINISHED_KEEP = 20;

	/**
	 * Token for the lock this request holds, or '' when it holds none.
	 *
	 * @var string
	 */
	private $lock_token = '';

	/**
	 * Set when another request took the job over (or a cancel cleared the
	 * lock) while this one was still working. This request must then stop
	 * and save nothing.
	 *
	 * @var bool
	 */
	private $lock_lost = false;

	/**
	 * Work that may only run once the tick's result is saved and the lock
	 * released: the finishing work for a completed backup, or the failure
	 * report for a failed one. See run_after_commit().
	 *
	 * @var array|null
	 */
	private $after_commit = null;

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Engine
	 */
	private static $instance = null;

	/**
	 * Tick deadline (unix microtime).
	 *
	 * @var float
	 */
	private $deadline = 0.0;

	/**
	 * ID of the job currently being ticked (set while a tick is in progress so
	 * the fatal-error watchdog knows which job to flag). Empty when idle.
	 *
	 * @var string
	 */
	private $watchdog_job_id = '';

	/**
	 * Whether the shutdown watchdog has been registered.
	 *
	 * @var bool
	 */
	private $watchdog_registered = false;

	/**
	 * Progress signature captured when a tick starts, so the watchdog can tell a
	 * recoverable (made-progress) death from a truly stuck one.
	 *
	 * @var string
	 */
	private $watchdog_sig = '';

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Engine
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Page-view heartbeat: keeps a RUNNING backup moving even when nothing
	 * else is driving it. The engine's ticks were only ever driven by the
	 * dashboard tab's poller — navigate away (or let the browser throttle a
	 * background tab) and a backup froze mid-stage forever. Now the shutdown
	 * of ANY request notices a stalled job (no tick for 20s+) and runs one
	 * tick after detaching from the visitor's request, guarded by an atomic
	 * lock so overlapping page views can never run two ticks at once. A lock
	 * left behind by a host-killed tick is taken over after LOCK_TTL seconds.
	 */
	public function heartbeat() {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return; // AJAX polls (live console, ticks) must never be drivers.
		}
		// This runs at the END of a request, which may have taken minutes:
		// judge the job by what the database says now, not by what this
		// request saw when it started.
		$job = $this->get_job();
		if ( ! is_array( $job ) || empty( $job['id'] ) || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return;
		}
		$updated = isset( $job['updated'] ) ? (int) $job['updated'] : 0;
		if ( $updated > 0 && ( time() - $updated ) < 35 ) {
			// A tick slice can itself run ~20s and only stamps the job when it
			// finishes, so anything fresher than 35s means a driver is active.
			return;
		}
		@ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			@fastcgi_finish_request(); // The visitor gets their page instantly.
		}
		try {
			// tick() itself is guarded by the atomic tick mutex, so this can
			// never run concurrently with the dashboard poller or another
			// heartbeat — worst case it just reports status and does nothing.
			$this->tick();
		} catch ( \Throwable $e ) { // tick() catches its own; belt and braces.
			DadsFam_Backups_Logger::log( __( 'Heartbeat tick failed: ', 'dadsfam-backups' ) . $e->getMessage(), 'error' );
		}
	}

	/**
	 * Current job (or false).
	 *
	 * @return array|false
	 */
	public function get_job() {
		// What the database says NOW. get_option() on its own answers from
		// this request's first look, so a long request — the cron run that
		// also does the off-site upload, or a slow page's shutdown heartbeat —
		// went on acting on the job as it was then. That is how a backup that
		// had already finished and gone off-site was "finalised" a second
		// time and reported as failed (fixed in 1.15.6).
		$job = DadsFam_Backups_Mutex::fresh_option( DADSFAM_BACKUPS_OPT_JOB, false );
		return is_array( $job ) ? $job : false;
	}

	/**
	 * Persist the job.
	 *
	 * @param array $job Job data.
	 */
	private function save_job( $job ) {
		$job['updated'] = time();
		update_option( DADSFAM_BACKUPS_OPT_JOB, $job, false );
	}

	/**
	 * Is a backup currently running?
	 *
	 * @return bool
	 */
	public function is_running() {
		$job = $this->get_job();
		if ( ! $job || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return false;
		}
		// No heartbeat for a long time means the job is dead (a crash, or a
		// stale marker restored from a backup). Don't let it block forever.
		$beat = isset( $job['updated'] ) ? (int) $job['updated'] : ( isset( $job['created'] ) ? (int) $job['created'] : 0 );
		if ( $beat > 0 && ( time() - $beat ) > self::STALE_AFTER ) {
			return false;
		}
		return true;
	}

	/**
	 * Start a new backup.
	 *
	 * Two requests can ask for a backup in the same instant: two server-cron
	 * processes on a due slot, or a cron run and a visitor's nudge. Checking for
	 * a running backup and saving the new one used to be two separate moments,
	 * so now and then both were told "started" and the second replaced the
	 * first before it had done anything — one backup was still made, but the
	 * activity log named a backup that never finished. The check and the save
	 * now happen under one short lock; whoever comes second is told a backup
	 * is already in progress, which is true.
	 *
	 * @since 2.0.0 The start is claimed under a lock.
	 *
	 * @param string     $type       manual|scheduled.
	 * @param array|null $components Optional component override.
	 * @param array      $extra      Extra keys to carry in the job.
	 * @return array|WP_Error
	 */
	public function start( $type = 'manual', $components = null, $extra = array() ) {
		$claim = DadsFam_Backups_Mutex::acquire( self::START_LOCK, 15 );
		if ( '' === $claim ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A backup is already in progress.', 'dadsfam-backups' ) );
		}
		try {
			return $this->begin( $type, $components, $extra );
		} finally {
			DadsFam_Backups_Mutex::release( self::START_LOCK, $claim );
		}
	}

	/**
	 * The start itself. Only ever called by start(), which holds the lock.
	 *
	 * @param string     $type       manual|scheduled.
	 * @param array|null $components Optional component override.
	 * @param array      $extra      Extra keys to carry in the job.
	 * @return array|WP_Error
	 */
	private function begin( $type, $components, $extra ) {
		if ( $this->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A backup is already in progress.', 'dadsfam-backups' ) );
		}
		if ( ! DadsFam_Backups_Archiver::available() ) {
			return new WP_Error( 'dadsfam_backups_nozip', __( 'PHP ZipArchive is not available on this server. Please ask your host to enable the PHP zip extension.', 'dadsfam-backups' ) );
		}

		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$settings = dadsfam_backups_get_settings();
		$comp     = is_array( $components ) ? $components : $settings['components'];

		$id      = $fs->new_backup_id( $type );
		$archive = $fs->archive_path( $id );
		$sql     = $fs->tmp_dir() . '/' . $id . '.sql';
		$man     = $fs->tmp_dir() . '/' . $id . '.manifest';
		$fs->ensure_backup_dir();
		@unlink( $sql );
		@unlink( $man );

		$job = array(
			'id'         => $id,
			'type'       => $type,
			'created'    => time(),
			'stage'      => 'init',
			'progress'   => 0,
			'message'    => __( 'Preparing backup…', 'dadsfam-backups' ),
			'components' => array(
				'database' => ! empty( $comp['database'] ),
				'plugins'  => ! empty( $comp['plugins'] ),
				'themes'   => ! empty( $comp['themes'] ),
				'uploads'  => ! empty( $comp['uploads'] ),
				'content'  => ! empty( $comp['content'] ),
				'core'     => ! empty( $comp['core'] ),
			),
			'archive'    => $archive,
			'sql'        => $sql,
			'db'         => array(),
			'files'      => array(),
			'error'      => '',
			// Extra fields recorded in the backup's metadata (1.14.0: safety_for, schedule).
			'extra'      => is_array( $extra ) ? $extra : array(),
			// 2.0.0: which archive builder this backup uses. Fixed for the life
			// of the job, so a plugin update mid-backup never swaps it over.
			'zip'        => array( 'mode' => self::zip_mode() ),
		);

		// At least one component must be selected.
		$has_files = $job['components']['plugins'] || $job['components']['themes'] || $job['components']['uploads'] || $job['components']['content'] || $job['components']['core'];
		if ( ! $job['components']['database'] && ! $has_files ) {
			return new WP_Error( 'dadsfam_backups_empty', __( 'Select at least one thing to back up (database or files).', 'dadsfam-backups' ) );
		}

		$this->save_job( $job );
		// From here on page views keep an eye on this backup (see dadsfam_backups_live()).
		dadsfam_backups_wake();
		$start_label = self::type_label( $type );
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: run type label, 2: backup id */
				__( '%1$s started (%2$s).', 'dadsfam-backups' ),
				$start_label,
				$id
			),
			'info'
		);
		return $job;
	}

	/**
	 * Advance the current backup by one tick.
	 *
	 * @return array Status payload for the UI.
	 */
	public function tick() {
		$job = $this->get_job();
		if ( ! $job ) {
			return array(
				'done'     => true,
				'error'    => true,
				'message'  => __( 'No active backup.', 'dadsfam-backups' ),
				'progress' => 0,
			);
		}
		if ( 'complete' === $job['stage'] || 'error' === $job['stage'] ) {
			return $this->status( $job );
		}

		// SERIALIZE all drivers. The engine was only ever driven by one
		// dashboard poller, so its stages assume a single writer. The page-view
		// heartbeat added a second driver, and two concurrent ticks on the same
		// job archive the same files twice into one zip — the backup grows
		// forever ("N / N files" climbing). A caller that cannot take the lock
		// just reports current status.
		//
		// Until 1.15.6 this lock was add_option(), which is NOT exclusive:
		// WordPress runs it as INSERT … ON DUPLICATE KEY UPDATE and skips its
		// "does it exist?" check once the request has deleted the option — so
		// after its first step, a run driving several steps took the lock every
		// time, even while another request held it. The database now decides.
		if ( ! $this->take_lock() ) {
			// Another driver is mid-slice. Say so (2.0.0), so a caller can tell
			// "nothing for me to do right now" from "that step did some work".
			$waiting         = $this->status( $job );
			$waiting['busy'] = true;
			return $waiting;
		}

		// Re-read the job now that we hold the lock.
		//
		// The copy above was read BEFORE queuing for the lock, so by the time
		// we get here it may describe a job that has since finished. A driver
		// that queued while the last slice was finalising would otherwise run
		// the finish step a second time on its stale copy: another retention
		// sweep, another "backup complete" email. That is exactly what caused
		// the same backup to be reported four times over.
		//
		// Checking the stage before taking the lock is still worth doing — it
		// saves the lock round-trip in the common case — but the check that
		// decides whether to work has to happen on state read INSIDE the lock,
		// and read from the database (get_job() does), not from this request's
		// memory.
		$fresh = $this->get_job();
		if ( ! $fresh ) {
			$this->drop_lock();
			return array(
				'done'     => true,
				'error'    => true,
				'message'  => __( 'No active backup.', 'dadsfam-backups' ),
				'progress' => 0,
			);
		}
		$job = $fresh;
		if ( 'complete' === $job['stage'] || 'error' === $job['stage'] ) {
			$this->drop_lock();
			return $this->status( $job ); // Finished while we waited.
		}

		// Belt and braces for the "anything going on?" marker (2.0.0): a backup
		// that is being worked on says so, as the database has it now. One
		// small read per step, against the four per page view it replaced.
		if ( '0' === (string) DadsFam_Backups_Mutex::fresh_option( DADSFAM_BACKUPS_OPT_LIVE, '1' ) ) {
			dadsfam_backups_wake();
		}

		// A backup that has finished can never be finished again. If an old
		// copy of its job ever comes back — written by a request that was
		// still running the previous version while this one went in, say —
		// running the final steps on it would rebuild an empty archive where
		// the real one was (it has usually gone off-site and been removed from
		// this server by now), fail the check on it and email "Backup FAILED"
		// about a backup that worked. Put it back to complete, quietly.
		if ( $this->already_finished( $job['id'] ) ) {
			$job = $this->settle_finished( $job );
			$this->save_job( $job );
			$this->drop_lock();
			return $this->status( $job );
		}

		$settings     = dadsfam_backups_get_settings();
		$tick_seconds = max( 5, (int) $settings['tick_seconds'] );
		// Never let one slice's work budget flirt with the host's request kill
		// wall: archive close/flush overhead comes ON TOP of the budget, and a
		// killed slice used to leak the lock. 40% of the wall leaves room.
		$wall = (int) ini_get( 'max_execution_time' );
		if ( $wall <= 0 ) {
			$wall = 30;
		}
		$tick_seconds = min( $tick_seconds, max( 8, (int) floor( $wall * 0.4 ) ) );
		if ( isset( $settings['perf_mode'] ) && 'gentle' === $settings['perf_mode'] ) {
			$tick_seconds = min( $tick_seconds, 8 ); // Gentle (2.0.0): shorter bursts of work.
		}
		$this->deadline = microtime( true ) + $tick_seconds;

		// Arm a watchdog so an uncatchable fatal (out of memory / max execution
		// time) becomes a clear error the UI can show, instead of a silent hang.
		$this->arm_watchdog( $job );

		try {
			switch ( $job['stage'] ) {
				case 'init':
					$job = $this->stage_init( $job, $settings );
					break;
				case 'database':
					$job = $this->stage_database( $job, $settings );
					break;
				case 'scan':
					$job = $this->stage_scan( $job, $settings );
					break;
				case 'files':
					$job = $this->stage_files( $job, $settings );
					break;
				case 'finalize':
					$job = $this->stage_finalize( $job, $settings );
					break;
			}
		} catch ( \Throwable $e ) {
			$job['stage']   = 'error';
			$job['error']   = $e->getMessage();
			$job['message'] = __( 'Backup failed: ', 'dadsfam-backups' ) . $e->getMessage();
			// Logged and emailed only once this result is saved (see
			// run_after_commit()): a request that lost the job to another one
			// must not report on a backup that is still going.
			$this->after_commit = array(
				'failed' => $e->getMessage(),
				'log'    => $job['message'],
				// A failed safety copy is reported on screen, where the restore
				// that needed it was stopped; it is not a failed site backup.
				'safety' => ( isset( $job['type'] ) && 'safety' === $job['type'] ),
				'type'   => isset( $job['type'] ) ? (string) $job['type'] : '',
			);
		}

		// Still ours? A cancel clears the lock, and a slice that went quiet for
		// too long can be taken over. Either way another request now decides
		// what this backup looks like, and writing our copy would undo it.
		if ( ! $this->hold_lock() ) {
			$this->disarm_watchdog();
			$this->lock_token   = '';
			$this->after_commit = null;
			return $this->status( $job );
		}

		$this->save_job( $job );
		$this->disarm_watchdog();
		$this->drop_lock();

		// Only now — saved, and the lock free — the work that follows a
		// finished (or failed) backup: retention, the email, the off-site
		// upload and the other completion hooks. The off-site upload can take
		// minutes; it used to run with the job still showing "Finalising 97%"
		// and the lock held, and an error in it could turn a finished backup
		// into a failed one.
		$this->run_after_commit();
		return $this->status( $job );
	}

	/* ----------------------------------------------------------------- */
	/* The lock, and the finishing work                                  */
	/* ----------------------------------------------------------------- */

	/**
	 * Take the lock for one tick.
	 *
	 * @return bool
	 */
	private function take_lock() {
		$this->lock_lost    = false;
		$this->after_commit = null;
		$this->lock_token   = DadsFam_Backups_Mutex::acquire( self::LOCK, self::LOCK_TTL );
		return '' !== $this->lock_token;
	}

	/**
	 * Let go of the lock (only if it is still ours).
	 */
	private function drop_lock() {
		if ( '' !== $this->lock_token ) {
			DadsFam_Backups_Mutex::release( self::LOCK, $this->lock_token );
		}
		$this->lock_token = '';
	}

	/**
	 * Tell other drivers this slice is alive for at least $seconds more.
	 *
	 * @param int $seconds How long to hold the lock from now.
	 * @return bool False once another request has the job (or a cancel
	 *              cleared the lock): the caller must stop and save nothing.
	 */
	private function hold_lock( $seconds = self::LOCK_TTL ) {
		if ( '' === $this->lock_token || $this->lock_lost ) {
			return false;
		}
		if ( ! DadsFam_Backups_Mutex::refresh( self::LOCK, $this->lock_token, max( self::LOCK_TTL, (int) $seconds ) ) ) {
			$this->lock_lost = true;
			return false;
		}
		return true;
	}

	/**
	 * Has this backup already finished? Checked against a short record of
	 * finished ids that — unlike the backup's own files and marker — is still
	 * there after the local copy has been removed once it is safely off-site.
	 *
	 * @param string $id Backup id.
	 * @return bool
	 */
	private function already_finished( $id ) {
		$id   = (string) $id;
		$done = DadsFam_Backups_Mutex::fresh_option( self::OPT_FINISHED, array() );
		if ( is_array( $done ) && in_array( $id, $done, true ) ) {
			return true;
		}
		// The last backup 1.15.5 or earlier finished is not in that record
		// yet; the last result names it.
		$last = DadsFam_Backups_Mutex::fresh_option( 'dadsfam_backups_last_result', array() );
		return is_array( $last ) && isset( $last['id'] ) && $id === (string) $last['id'];
	}

	/**
	 * Add a backup to the record of finished ids.
	 *
	 * @param string $id Backup id.
	 */
	private function remember_finished( $id ) {
		$done = DadsFam_Backups_Mutex::fresh_option( self::OPT_FINISHED, array() );
		$done = is_array( $done ) ? $done : array();
		if ( in_array( (string) $id, $done, true ) ) {
			return;
		}
		$done[] = (string) $id;
		update_option( self::OPT_FINISHED, array_values( array_slice( $done, -self::FINISHED_KEEP ) ), false );
	}

	/**
	 * Put a stale copy of a finished backup's job back to "complete" without
	 * doing any of the finishing work again.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function settle_finished( $job ) {
		$job['stage']    = 'complete';
		$job['progress'] = 100;
		$job['error']    = '';
		$job['message']  = __( 'Backup complete.', 'dadsfam-backups' );
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: backup id */
				__( 'An out-of-date copy of backup %s tried to finish it a second time. That backup had already finished, so nothing was done again and no email was sent.', 'dadsfam-backups' ),
				$job['id']
			),
			'info'
		);
		return $job;
	}

	/**
	 * The work that follows a tick's saved result: retention, the email, the
	 * off-site upload and the other completion hooks for a finished backup,
	 * or the log line and email for a failed one.
	 *
	 * It runs once per backup however many requests get here (the claim is
	 * decided by the database), and nothing in it can change the result: a
	 * backup that finished stays finished even if the upload after it fails.
	 */
	private function run_after_commit() {
		$work               = $this->after_commit;
		$this->after_commit = null;
		if ( ! is_array( $work ) ) {
			return;
		}

		if ( isset( $work['failed'] ) ) {
			DadsFam_Backups_Logger::log( $work['log'], 'error' );
			if ( empty( $work['safety'] ) ) {
				DadsFam_Backups_Notifications::backup_failed( $work['failed'] );
			}
			if ( empty( $work['safety'] ) ) {
				$this->say_failed( $work );
			}
			return;
		}

		$meta = $work['meta'];
		// Recorded only now, once it is saved: already_finished() goes by
		// these, and a request that died between finishing and saving must
		// leave the next driver free to finish the backup properly — upload
		// and all — rather than wave it through as done.
		// A safety copy is not "the last backup": it may hold only part of the
		// site, and exists only to undo a restore.
		if ( empty( $work['safety'] ) ) {
			update_option( 'dadsfam_backups_last_result', $meta, false );
		}
		$this->remember_finished( $meta['id'] );
		if ( ! DadsFam_Backups_Mutex::claim_once( 'dadsfam_backups_finished_' . $meta['id'] ) ) {
			return; // This backup's finishing work has already been done.
		}

		if ( ! empty( $work['safety'] ) ) {
			/**
			 * Fires when a safety copy (taken just before a restore) is
			 * finished. Deliberately not dadsfam_backups_backup_complete:
			 * a safety copy is not uploaded off-site, recorded in the
			 * history or emailed about.
			 *
			 * @since 1.14.0
			 *
			 * @param array $meta Backup metadata (includes 'id').
			 */
			$this->after_finish( 'dadsfam_backups_safety_complete', $meta );
			return;
		}

		$retention = (int) $work['retention'];
		$this->after_finish(
			function () use ( $retention, $meta ) {
				$this->apply_retention( $retention, $meta['id'] );
			},
			$meta
		);
		$this->after_finish( array( 'DadsFam_Backups_Notifications', 'backup_complete' ), $meta );

		/**
		 * Fires when a backup finishes successfully.
		 *
		 * Pro hooks here to upload the finished archive to remote storage.
		 *
		 * @param array $meta Backup metadata (includes 'id').
		 */
		$this->after_finish( 'dadsfam_backups_backup_complete', $meta );
	}

	/**
	 * Tell whoever is listening that a backup of the site failed. A listener
	 * that stops with an error must not make a failed backup any worse.
	 *
	 * @since 2.1.0
	 *
	 * @param array $work failed (what the server said), log (the line written to the activity log), type (manual, scheduled…).
	 */
	private function say_failed( array $work ) {
		try {
			/**
			 * Fires when a backup of the site fails.
			 *
			 * @since 2.1.0
			 *
			 * @param string $message What the server said.
			 * @param array  $work    Details: log, type.
			 */
			do_action( 'dadsfam_backups_backup_failed', isset( $work['failed'] ) ? (string) $work['failed'] : '', $work );
		} catch ( \Throwable $e ) {
			DadsFam_Backups_Logger::log(
				/* translators: %s: error message */
				sprintf( __( 'A step that runs after a failed backup stopped with an error of its own: %s', 'dadsfam-backups' ), $e->getMessage() ),
				'warning'
			);
		}
	}

	/**
	 * Run one piece of finishing work. An error in it is logged, never
	 * allowed to stop the pieces after it, and never turns the finished
	 * backup into a failed one.
	 *
	 * @param callable|string $work A callable, or the name of an action to fire with $meta.
	 * @param array           $meta Backup metadata.
	 */
	private function after_finish( $work, $meta ) {
		try {
			if ( is_string( $work ) ) {
				do_action( $work, $meta ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Only ever this plugin's own two completion hooks, named in run_after_commit().
			} else {
				call_user_func( $work, $meta );
			}
		} catch ( \Throwable $e ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: 1: backup id, 2: error message */
					__( 'Backup %1$s is complete and saved, but a step after it stopped with an error: %2$s', 'dadsfam-backups' ),
					isset( $meta['id'] ) ? $meta['id'] : '',
					$e->getMessage()
				),
				'warning'
			);
		}
	}

	/* ----------------------------------------------------------------- */
	/* Fatal-error watchdog                                              */
	/* ----------------------------------------------------------------- */

	/**
	 * Mark the active tick so the shutdown watchdog can flag a fatal.
	 *
	 * @param array $job Job.
	 */
	private function arm_watchdog( $job ) {
		$this->watchdog_job_id = (string) $job['id'];
		$this->watchdog_sig    = $this->job_sig( $job );
		if ( ! $this->watchdog_registered ) {
			register_shutdown_function( array( $this, 'on_shutdown_watchdog' ) );
			$this->watchdog_registered = true;
		}
	}

	/**
	 * Disarm the watchdog after a tick completes normally.
	 */
	private function disarm_watchdog() {
		$this->watchdog_job_id = '';
	}

	/**
	 * A compact signature of how far the job has progressed (to tell a
	 * resumable death from a genuinely stuck one).
	 *
	 * @param array $job Job.
	 * @return string
	 */
	private function job_sig( $job ) {
		$db = isset( $job['db'] ) ? $job['db'] : array();
		$fl = isset( $job['files'] ) ? $job['files'] : array();
		return implode(
			'|',
			array(
				isset( $job['stage'] ) ? $job['stage'] : '',
				isset( $db['ti'] ) ? $db['ti'] : 0,
				isset( $db['rows_done'] ) ? $db['rows_done'] : 0,
				isset( $fl['offset'] ) ? $fl['offset'] : 0,
				isset( $fl['added'] ) ? $fl['added'] : 0,
				isset( $fl['total'] ) ? $fl['total'] : 0,
				isset( $fl['sj'] ) ? $fl['sj'] : 0,
			)
		);
	}

	/**
	 * The real size of a file this request is writing to.
	 *
	 * PHP remembers the answer to filesize() for the last file it looked at,
	 * and appending to that file does not make it forget. So inside one step,
	 * "how big is the database file now?" kept getting the size from the
	 * FIRST time it was asked. The next step took that stale number as the
	 * safe length, trimmed the file back to it, and so threw away everything
	 * the step before had written. On a site whose database took more than
	 * one step to copy, the backup ended up holding only the last step's
	 * share of the database. Clearing that memory first makes every answer
	 * the real one (1.15.7).
	 *
	 * @param string $path File.
	 * @return int Bytes, 0 when missing.
	 */
	private function real_size( $path ) {
		clearstatcache( true, $path );
		return (int) @filesize( $path );
	}

	/**
	 * Names of the tables the database copy was planned to hold.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function planned_tables( $job ) {
		$out = array();
		if ( empty( $job['components']['database'] ) || empty( $job['db']['tables'] ) ) {
			return $out;
		}
		foreach ( (array) $job['db']['tables'] as $t ) {
			if ( is_array( $t ) && isset( $t['name'] ) ) {
				$out[] = (string) $t['name'];
			}
		}
		return $out;
	}

	/**
	 * Check the database file is whole before it goes into the archive.
	 *
	 * Every table in the plan must have its structure in the file, and the
	 * file must end with the closing line every dump writes. A backup whose
	 * database is not whole is stopped here and reported as failed, instead
	 * of being filed as good — a backup that cannot bring the site back is
	 * worse than a failed one, because nobody finds out until they need it.
	 *
	 * @param array $job Job.
	 * @throws Exception When the file is not whole.
	 */
	private function assert_dump_complete( $job ) {
		$want = array_fill_keys( $this->planned_tables( $job ), true );
		$fh   = @fopen( $job['sql'], 'rb' );
		if ( ! $fh ) {
			throw new Exception( __( 'The database copy could not be read back to check it. The backup was stopped; the next one will try again.', 'dadsfam-backups' ) );
		}
		$carry = '';
		$tail  = '';
		while ( ! feof( $fh ) ) {
			$buf = fread( $fh, 1048576 );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			$chunk = $carry . $buf;
			if ( preg_match_all( '/^-- Table structure for (\S+)$/m', $chunk, $m ) ) {
				foreach ( $m[1] as $name ) {
					unset( $want[ $name ] );
				}
			}
			$carry = substr( $chunk, -1024 );
			$tail  = substr( $tail . $buf, -512 );
		}
		fclose( $fh );
		$problems = array();
		if ( ! empty( $want ) ) {
			$problems[] = sprintf(
				/* translators: %s: comma-separated table names */
				__( 'these tables are missing from it: %s', 'dadsfam-backups' ),
				implode( ', ', array_slice( array_keys( $want ), 0, 8 ) ) . ( count( $want ) > 8 ? ' …' : '' )
			);
		}
		if ( 'SET FOREIGN_KEY_CHECKS=1;' !== substr( rtrim( $tail ), -25 ) ) {
			$problems[] = __( 'it stops before the end', 'dadsfam-backups' );
		}
		if ( ! empty( $problems ) ) {
			throw new Exception(
				sprintf(
					/* translators: %s: what is wrong with the database copy */
					__( 'The database copy came out incomplete (%s), so this backup was stopped rather than kept as a good one. The next backup will try again.', 'dadsfam-backups' ),
					implode( '; ', $problems )
				)
			);
		}
	}

	/**
	 * Truncate a file to a given byte length (used to discard partial writes
	 * from a tick that was killed by a server limit).
	 *
	 * @param string $path Path.
	 * @param int    $size Length to keep.
	 */
	private function truncate_file( $path, $size ) {
		$fh = @fopen( $path, 'r+' );
		if ( $fh ) {
			@ftruncate( $fh, max( 0, (int) $size ) );
			@fclose( $fh );
		}
	}

	/**
	 * Is this directory the document root of a SEPARATE WordPress install
	 * nested inside the current site (subdomain/addon-domain layout)?
	 *
	 * @param string $dir Absolute directory path (no trailing slash needed).
	 * @return bool
	 */
	private function is_nested_wp( $dir ) {
		$dir = rtrim( $dir, '/\\' );
		return is_file( $dir . '/wp-load.php' )
			|| is_file( $dir . '/wp-settings.php' )
			|| is_file( $dir . '/wp-config.php' );
	}

	/**
	 * Open the file manifest for appending, recreating the working folder if a
	 * file restore (or anything else) removed or replaced it. Returns a handle
	 * or false.
	 *
	 * @param string $path Manifest path.
	 * @return resource|false
	 */
	private function open_manifest_append( $path ) {
		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		wp_mkdir_p( dirname( $path ) );

		$fh = @fopen( $path, 'a' );
		if ( false !== $fh ) {
			return $fh;
		}

		// A file may be sitting where the folder should be — clear and retry.
		$dir = dirname( $path );
		if ( file_exists( $dir ) && ! is_dir( $dir ) ) {
			@unlink( $dir );
		}
		wp_mkdir_p( $dir );
		$fs->ensure_backup_dir();
		return @fopen( $path, 'a' );
	}

	/**
	 * Shutdown handler: if the request died on a fatal error mid-tick, decide
	 * whether the backup can simply resume (it made progress this tick) or is
	 * genuinely stuck (no progress across retries) and should be failed cleanly,
	 * so the browser never hangs forever.
	 */
	public function on_shutdown_watchdog() {
		if ( '' === $this->watchdog_job_id ) {
			return; // Tick finished normally.
		}
		$err         = error_get_last();
		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
		if ( empty( $err ) || ! in_array( (int) $err['type'], $fatal_types, true ) ) {
			return; // Not a fatal.
		}

		$job = $this->get_job();
		if ( ! $job || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return;
		}

		// Did this tick make forward progress (saved mid-stage)? If so, let the
		// next tick resume — this is normal for big sites hitting the per-request
		// time limit, and is not a failure.
		$progressed = $this->job_sig( $job ) !== $this->watchdog_sig;
		$stall      = isset( $job['stall'] ) ? (int) $job['stall'] : 0;

		if ( $progressed ) {
			if ( 0 !== $stall ) {
				$job['stall'] = 0;
				$this->save_job( $job );
			}
			$this->watchdog_job_id = '';
			return;
		}

		// No progress this tick. Allow a couple of retries before failing hard,
		// in case the limit was transient.
		$stall++;
		if ( $stall < 3 ) {
			$job['stall'] = $stall;
			$this->save_job( $job );
			$this->watchdog_job_id = '';
			return;
		}

		$raw = isset( $err['message'] ) ? $err['message'] : '';
		if ( false !== stripos( $raw, 'memory' ) ) {
			$hint = __( 'the server ran out of memory on this step. Open Settings and lower “Rows per DB batch” and the “per step” limits, or ask your host to raise PHP memory_limit — then try again.', 'dadsfam-backups' );
		} elseif ( false !== stripos( $raw, 'maximum execution' ) || false !== stripos( $raw, 'exceeded' ) || false !== stripos( $raw, 'timeout' ) ) {
			$hint = __( 'a step keeps hitting the server time limit. Open Settings and lower “Seconds per step”, “Files per step” and “Rows per DB batch” so each step is smaller — then try again.', 'dadsfam-backups' );
		} else {
			$hint = $raw;
		}

		$job['stage']   = 'error';
		$job['error']   = $raw;
		$job['message'] = __( 'Backup stopped: ', 'dadsfam-backups' ) . $hint;
		$this->save_job( $job );
		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( __( 'Backup stopped by a server limit: ', 'dadsfam-backups' ) . $raw, 'error' );
		}
		if ( ! isset( $job['type'] ) || 'safety' !== $job['type'] ) {
			$work = array(
				'failed' => $raw,
				'log'    => $job['message'],
				'type'   => isset( $job['type'] ) ? (string) $job['type'] : '',
			);
			$this->say_failed( $work );
		}
		$this->watchdog_job_id = '';
	}

	/**
	 * Build the UI status payload from a job.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private function status( $job ) {
		return array(
			'done'     => in_array( $job['stage'], array( 'complete', 'error' ), true ),
			'error'    => 'error' === $job['stage'],
			'stage'    => $job['stage'],
			'progress' => (int) $job['progress'],
			'message'  => $job['message'],
			'id'       => $job['id'],
		);
	}

	/* ----------------------------------------------------------------- */
	/* Stages                                                            */
	/* ----------------------------------------------------------------- */

	/**
	 * INIT — gather table list/row counts and build the list of scan jobs.
	 */
	private function stage_init( $job, $settings ) {
		// Database planning.
		if ( $job['components']['database'] ) {
			$db     = new DadsFam_Backups_Database();
			$tables = $db->get_tables();
			$plan   = array();
			$total  = 0;
			foreach ( $tables as $t ) {
				$rows   = $db->count_rows( $t );
				$plan[] = array(
					'name' => $t,
					'rows' => $rows,
				);
				$total += $rows;
			}
			$job['db'] = array(
				'tables'      => $plan,
				'ti'          => 0,
				'offset'      => 0,
				'header_done' => false,
				'footer_done' => false,
				'rows_total'  => $total,
				'rows_done'   => 0,
			);
		}

		// File planning — non-overlapping roots, each with a local prefix + skip dirs.
		$scan_jobs    = $this->build_scan_jobs( $job['components'] );
		$job['files'] = array(
			'scan_jobs'      => $scan_jobs,
			'sj'             => 0,
			'queue'          => empty( $scan_jobs ) ? array() : array( $scan_jobs[0]['root'] ),
			'manifest'       => DadsFam_Backups_Filesystem::instance()->tmp_dir() . '/' . $job['id'] . '.manifest',
			'scanned'        => empty( $scan_jobs ),
			'total'          => 0,
			'bytes_total'    => 0,
			'offset'         => 0, // byte offset within manifest while adding.
			'added'          => 0,
			'bytes_done'     => 0,
			'skipped'        => 0,
			'skipped_logged' => 0,
		);
		if ( file_exists( $job['files']['manifest'] ) ) {
			@unlink( $job['files']['manifest'] );
		}
		@touch( $job['files']['manifest'] );

		$job['stage']    = $job['components']['database'] ? 'database' : ( empty( $scan_jobs ) ? 'finalize' : 'scan' );
		$job['progress'] = 3;
		$job['message']  = __( 'Backup plan ready. Working…', 'dadsfam-backups' );
		return $job;
	}

	/**
	 * Build the ordered, non-overlapping scan jobs from component flags.
	 *
	 * @param array $components Component flags.
	 * @return array
	 */
	private function build_scan_jobs( $components ) {
		$fs          = DadsFam_Backups_Filesystem::instance();
		$backup_dir  = trailingslashit( $fs->dir() );
		$plugins_dir = DadsFam_Backups_Paths::plugins_dir();
		$themes_dir  = DadsFam_Backups_Paths::themes_dir();
		$uploads_dir = DadsFam_Backups_Paths::uploads_dir();
		$content_dir = DadsFam_Backups_Paths::content_dir();

		$jobs = array();

		if ( ! empty( $components['plugins'] ) ) {
			$jobs[] = array(
				'root'   => $plugins_dir,
				'prefix' => $this->rel_to_abspath( $plugins_dir ),
				'skip'   => array( $backup_dir ),
			);
		}
		if ( ! empty( $components['themes'] ) ) {
			$jobs[] = array(
				'root'   => $themes_dir,
				'prefix' => $this->rel_to_abspath( $themes_dir ),
				'skip'   => array( $backup_dir ),
			);
		}
		if ( ! empty( $components['uploads'] ) ) {
			$jobs[] = array(
				'root'   => $uploads_dir,
				'prefix' => $this->rel_to_abspath( $uploads_dir ),
				'skip'   => array( $backup_dir ), // backup dir lives inside uploads.
			);
		}
		if ( ! empty( $components['content'] ) ) {
			// Everything else in wp-content (mu-plugins, languages, dropins, custom dirs).
			$jobs[] = array(
				'root'   => $content_dir,
				'prefix' => $this->rel_to_abspath( $content_dir ),
				'skip'   => array( $plugins_dir, $themes_dir, $uploads_dir, $backup_dir ),
			);
		}
		if ( ! empty( $components['core'] ) ) {
			// WordPress core + root files; wp-content handled above.
			$jobs[] = array(
				'root'   => DadsFam_Backups_Paths::site_root(),
				'prefix' => '',
				'skip'   => array( $content_dir, $backup_dir ),
			);
		}
		return $jobs;
	}

	/**
	 * Relative path of an absolute dir to ABSPATH (no leading/trailing slash).
	 *
	 * @param string $abs Absolute dir (trailing slash).
	 * @return string
	 */
	private function rel_to_abspath( $abs ) {
		return DadsFam_Backups_Paths::relative_to_root( $abs );
	}

	/**
	 * DATABASE — write structure + rows in batches.
	 */
	private function stage_database( $job, $settings ) {
		$db    = new DadsFam_Backups_Database();
		$batch = max( 50, (int) $settings['db_batch'] );
		// "Custom" keeps the batch size exactly as set; otherwise it tunes itself.
		$tune = ! ( isset( $settings['perf_mode'] ) && 'custom' === $settings['perf_mode'] );
		DadsFam_Backups_Filesystem::instance()->ensure_backup_dir();

		if ( ! isset( $job['db']['sql_bytes'] ) ) {
			$job['db']['sql_bytes'] = 0;
		}

		if ( ! $job['db']['header_done'] ) {
			$db->write_header( $job['sql'] );
			$job['db']['header_done'] = true;
			$job['db']['sql_bytes']   = $this->real_size( $job['sql'] );
		}

		// Crash-safety: if a previous tick was killed mid-write (e.g. by a server
		// time/memory limit), the SQL file may hold partial or duplicate data past
		// the last committed point. Trim it back so we resume cleanly.
		$cur_size = $this->real_size( $job['sql'] );
		if ( $cur_size > $job['db']['sql_bytes'] ) {
			$this->truncate_file( $job['sql'], $job['db']['sql_bytes'] );
		}

		$tables    = $job['db']['tables'];
		$count     = count( $tables );
		$last_save = microtime( true );

		while ( $this->time_left() && $job['db']['ti'] < $count ) {
			$ti    = $job['db']['ti'];
			$table = $tables[ $ti ]['name'];

			if ( 0 === $job['db']['offset'] ) {
				$db->write_structure( $job['sql'], $table );
				// 2.0.0: read this table in key order where it has a usable key,
				// starting at the configured batch size.
				$job['db']['keys']  = $db->key_columns( $table );
				$job['db']['bits']  = $db->bit_columns( $table );
				$job['db']['last']  = null;
				$job['db']['batch'] = $batch;
			}

			// A backup that was already part-way through a table when the plugin
			// was updated has none of these and carries on exactly as it began.
			$keys  = ( isset( $job['db']['keys'] ) && is_array( $job['db']['keys'] ) ) ? $job['db']['keys'] : array();
			$last  = ( isset( $job['db']['last'] ) && is_array( $job['db']['last'] ) ) ? $job['db']['last'] : null;
			$limit = isset( $job['db']['batch'] ) ? max( 50, (int) $job['db']['batch'] ) : $batch;

			$bits = ( isset( $job['db']['bits'] ) && is_array( $job['db']['bits'] ) ) ? $job['db']['bits'] : array();

			$res                     = $db->write_rows_fast( $job['sql'], $table, $keys, $last, $job['db']['offset'], $limit, $bits );
			$written                 = (int) $res['rows'];
			$job['db']['last']       = $res['last'];
			$job['db']['offset']    += $written;
			$job['db']['rows_done'] += $written;
			$job['db']['sql_bytes']  = $this->real_size( $job['sql'] ); // Committed length (see real_size()).

			if ( $written < $limit ) {
				// Table finished.
				$job['db']['ti']++;
				$job['db']['offset'] = 0;
				unset( $job['db']['keys'], $job['db']['bits'], $job['db']['last'], $job['db']['batch'] );
			} elseif ( $tune ) {
				// Self-tuning: small rows are read in bigger batches (far fewer
				// round trips), big rows in smaller ones (memory stays flat).
				if ( (int) $res['bytes'] > 4194304 || $this->memory_tight() ) {
					$job['db']['batch'] = max( 50, (int) floor( $limit / 2 ) );
				} elseif ( (int) $res['bytes'] < 262144 ) {
					$job['db']['batch'] = min( 5000, $limit * 2 );
				}
			}

			// Persist progress every couple of seconds so a killed tick resumes
			// from here instead of re-running (and re-dying on) the same batch.
			if ( microtime( true ) - $last_save > 2.0 ) {
				$this->save_job( $job );
				$last_save = microtime( true );
			}
		}

		if ( $job['db']['ti'] >= $count ) {
			if ( ! $job['db']['footer_done'] ) {
				$db->write_footer( $job['sql'] );
				$job['db']['footer_done'] = true;
				$job['db']['sql_bytes']   = $this->real_size( $job['sql'] );
			}
			$has_files    = ! empty( $job['files']['scan_jobs'] );
			$job['stage'] = $has_files ? 'scan' : 'finalize';
		}

		$rt              = max( 1, (int) $job['db']['rows_total'] );
		$frac            = min( 1, $job['db']['rows_done'] / $rt );
		$job['progress'] = (int) round( 3 + ( $frac * 37 ) ); // 3 -> 40.
		$job['message']  = sprintf(
			/* translators: 1: rows done, 2: rows total */
			__( 'Backing up database… %1$s / %2$s rows', 'dadsfam-backups' ),
			number_format_i18n( $job['db']['rows_done'] ),
			number_format_i18n( $job['db']['rows_total'] )
		);
		return $job;
	}

	/**
	 * SCAN — walk the file roots and build the manifest (resumable).
	 */
	private function stage_scan( $job, $settings ) {
		$fs        = DadsFam_Backups_Filesystem::instance();
		$scan_jobs = $job['files']['scan_jobs'];

		$fh = $this->open_manifest_append( $job['files']['manifest'] );
		if ( false === $fh ) {
			throw new Exception(
				sprintf(
					/* translators: manifest path */
					__( 'Could not create the backup working folder for writing (%s). Please check that wp-content/uploads is writable by the server.', 'dadsfam-backups' ),
					$job['files']['manifest']
				)
			);
		}

		while ( $this->time_left() ) {
			$sj = $job['files']['sj'];
			if ( $sj >= count( $scan_jobs ) ) {
				$job['files']['scanned'] = true;
				break;
			}

			if ( empty( $job['files']['queue'] ) ) {
				// Move to next scan job.
				$job['files']['sj']++;
				$sj = $job['files']['sj'];
				if ( $sj < count( $scan_jobs ) ) {
					$job['files']['queue'] = array( $scan_jobs[ $sj ]['root'] );
				}
				continue;
			}

			$current = $scan_jobs[ $sj ];
			$root    = trailingslashit( $current['root'] );
			$prefix  = $current['prefix'];
			$skip    = $current['skip'];

			$dir   = array_pop( $job['files']['queue'] );
			$items = @scandir( $dir );
			if ( false === $items ) {
				continue;
			}

			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$full   = trailingslashit( $dir ) . $item;
				$full_n = str_replace( '\\', '/', $full );

				// Skip directories that belong to other components / the backup store.
				$skip_it = false;
				foreach ( $skip as $s ) {
					$s = str_replace( '\\', '/', trailingslashit( $s ) );
					if ( 0 === strpos( $full_n . '/', $s ) || trailingslashit( $full_n ) === $s ) {
						$skip_it = true;
						break;
					}
				}
				if ( $skip_it ) {
					continue;
				}

				// User exclusions (relative to the WordPress root).
				$rel_abs = ltrim( str_replace( DadsFam_Backups_Paths::site_root(), '', $full_n ), '/' );
				if ( $fs->is_excluded( $rel_abs ) ) {
					continue;
				}

				if ( is_dir( $full ) ) {
					if ( is_link( $full ) ) {
						continue; // Don't follow symlinked directories.
					}
					// NEVER descend into a NESTED WordPress installation — e.g. a
					// subdomain or addon domain whose document root cPanel placed
					// inside this site's folder. Backing it up here bloats this
					// site's archive with an entire other website; that site runs
					// its own copy of the plugin and backs itself up.
					if ( $this->is_nested_wp( $full ) ) {
						DadsFam_Backups_Logger::log( sprintf( /* translators: %s: folder name */ __( 'Skipped a nested WordPress installation inside this site (%s) — it backs itself up with its own copy of DadsFam Backups.', 'dadsfam-backups' ), $item ), 'info' );
						continue;
					}
					$job['files']['queue'][] = $full;
				} elseif ( is_file( $full ) && is_readable( $full ) ) {
					$rel_root = ltrim( substr( $full_n, strlen( str_replace( '\\', '/', $root ) ) ), '/' );
					$local    = 'files/' . ( '' !== $prefix ? $prefix . '/' : '' ) . $rel_root;
					$size     = (int) @filesize( $full );
					fwrite( $fh, wp_json_encode( array( 'r' => $full, 'l' => $local ) ) . "\n" );
					$job['files']['total']++;
					$job['files']['bytes_total'] += $size;
				}
			}
		}

		fclose( $fh );

		if ( $job['files']['scanned'] ) {
			$job['stage']    = 'files';
			$job['progress'] = 50;
		} else {
			$job['progress'] = min( 49, 40 + (int) min( 9, floor( $job['files']['total'] / 2000 ) ) );
		}
		$job['message'] = sprintf(
			/* translators: file count */
			__( 'Scanning files… %s found', 'dadsfam-backups' ),
			number_format_i18n( $job['files']['total'] )
		);
		return $job;
	}

	/**
	 * FILES — add files from the manifest to the archive in bounded batches.
	 */
	private function stage_files( $job, $settings ) {
		if ( $this->is_stream( $job ) ) {
			return $this->stage_files_stream( $job );
		}
		$archiver  = new DadsFam_Backups_Archiver();
		$max_files = max( 25, (int) $settings['tick_files'] );
		$max_bytes = max( 1048576, (int) $settings['tick_bytes'] );

		$fh = fopen( $job['files']['manifest'], 'r' );
		if ( false === $fh ) {
			// No files to add.
			$job['stage'] = 'finalize';
			return $job;
		}
		fseek( $fh, (int) $job['files']['offset'] );

		$batch       = array();
		$batch_bytes = 0;
		$count       = 0;

		while ( $this->time_left() ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				$job['files']['scanned'] = true; // Reached EOF.
				$eof                     = true;
				break;
			}
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$entry = json_decode( $line, true );
			if ( ! is_array( $entry ) || empty( $entry['r'] ) ) {
				continue;
			}
			$size         = (int) @filesize( $entry['r'] );
			$batch[]      = array(
				'real'  => $entry['r'],
				'local' => $entry['l'],
			);
			$batch_bytes += $size;
			$count++;

			if ( $count >= $max_files || $batch_bytes >= $max_bytes ) {
				break;
			}
		}

		$job['files']['offset'] = ftell( $fh );
		$eof_now                = feof( $fh );
		fclose( $fh );

		if ( ! empty( $batch ) ) {
			$res                         = $archiver->add_files( $job['archive'], $batch );
			$job['files']['added']      += $res['added'];
			$job['files']['bytes_done'] += $batch_bytes;

			if ( ! empty( $res['skipped'] ) ) {
				$job['files']['skipped'] += count( $res['skipped'] );
				foreach ( $res['skipped'] as $sp ) {
					if ( $job['files']['skipped_logged'] >= 10 ) {
						break;
					}
					DadsFam_Backups_Logger::log(
						sprintf(
							/* translators: file path */
							__( 'Backup: a file could not be read and was skipped (%s).', 'dadsfam-backups' ),
							$sp
						),
						'warning'
					);
					$job['files']['skipped_logged']++;
				}
			}

			if ( empty( $res['ok'] ) ) {
				throw new Exception( __( 'Could not write to the backup archive — the disk may be full or the backups folder is not writable.', 'dadsfam-backups' ) );
			}
		}

		return $this->files_progress( $job, ( $eof_now || empty( $batch ) ) );
	}

	/**
	 * FILES, the append-only way (2.0.0): one file at a time straight onto the
	 * end of the archive, saving the place every couple of seconds. Nothing is
	 * ever rewritten, so there are no per-step file or size limits to respect —
	 * only the clock.
	 *
	 * @param array $job Job.
	 * @return array
	 * @throws Exception When the archive cannot be written.
	 */
	private function stage_files_stream( $job ) {
		$fh = fopen( $job['files']['manifest'], 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- line-by-line read of this backup's own file list.
		if ( false === $fh ) {
			$job['stage'] = 'finalize';
			return $job;
		}
		$zip = $this->open_stream( $job );
		if ( null === $zip ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened above.
			return $job; // Another request is writing right now; it has the backup.
		}
		fseek( $fh, (int) $job['files']['offset'] );

		$eof       = false;
		$last_save = microtime( true );
		$keepalive = function () {
			return $this->hold_lock();
		};

		while ( $this->time_left() ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				$job['files']['scanned'] = true; // Reached EOF.
				$eof                     = true;
				break;
			}
			$line  = trim( $line );
			$entry = ( '' !== $line ) ? json_decode( $line, true ) : null;
			if ( is_array( $entry ) && ! empty( $entry['r'] ) && isset( $entry['l'] ) ) {
				$size = (int) @filesize( $entry['r'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that vanishes mid-backup is skipped, not a warning.
				$res  = $zip->add_path( $entry['r'], $entry['l'], $keepalive );
				if ( -1 === $res ) {
					// Another request took this backup over part-way through a
					// long file. Stop here and write nothing: it decides now.
					$zip->close();
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened above.
					$this->lock_lost = true;
					return $job;
				}
				if ( 1 === $res ) {
					++$job['files']['added'];
				} else {
					++$job['files']['skipped'];
					if ( $job['files']['skipped_logged'] < 10 ) {
						DadsFam_Backups_Logger::log(
							sprintf(
								/* translators: file path */
								__( 'Backup: a file could not be read and was skipped (%s).', 'dadsfam-backups' ),
								$entry['r']
							),
							'warning'
						);
						++$job['files']['skipped_logged'];
					}
				}
				$job['files']['bytes_done'] += $size;
			}
			$job['files']['offset'] = ftell( $fh );

			// Save the place every couple of seconds, so a step that is killed
			// loses seconds of work and the screen keeps moving.
			if ( microtime( true ) - $last_save > 2.0 && ! $this->lock_lost ) {
				$job['zip'] = array_merge( $job['zip'], $zip->commit() );
				$job        = $this->files_progress( $job, false );
				$this->save_job( $job );
				$last_save = microtime( true );
			}
		}

		$job['zip'] = array_merge( $job['zip'], $zip->commit() );
		$zip->close();
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened above.
		return $this->files_progress( $job, $eof );
	}

	/**
	 * Where the file stage has got to: the bar, the line under it, and the
	 * move to the last stage once every file is in.
	 *
	 * @param array $job  Job.
	 * @param bool  $done Whether the end of the file list was reached.
	 * @return array
	 */
	private function files_progress( $job, $done ) {
		if ( $done ) {
			$job['stage']    = 'finalize';
			$job['progress'] = 95;
			// Reached the end of the manifest: the number of files we actually
			// added IS the true total, so the final line reads cleanly (never
			// "26,137 / 17,296" when a live site changed under us mid-scan).
			$job['files']['total'] = max( (int) $job['files']['total'], (int) $job['files']['added'] );
		} else {
			$bt              = max( 1, (int) $job['files']['bytes_total'] );
			$frac            = min( 1, $job['files']['bytes_done'] / $bt );
			$job['progress'] = (int) round( 50 + ( $frac * 45 ) ); // 50 -> 95.
		}
		// Guard the on-screen fraction: added can briefly overtake the total
		// counted at scan time on a busy site, and "greater than 100%" looks
		// broken. Show the larger of the two as the denominator.
		$disp_total     = max( (int) $job['files']['total'], (int) $job['files']['added'] );
		$job['message'] = sprintf(
			/* translators: 1: files added, 2: files total, 3: data done */
			__( 'Archiving files… %1$s / %2$s files (%3$s)', 'dadsfam-backups' ),
			number_format_i18n( $job['files']['added'] ),
			number_format_i18n( $disp_total ),
			DadsFam_Backups_Filesystem::human_size( $job['files']['bytes_done'] )
		);
		return $job;
	}


	/**
	 * Does this job use the append-only builder?
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private function is_stream( $job ) {
		return isset( $job['zip']['mode'] ) && 'stream' === $job['zip']['mode'];
	}

	/**
	 * Which builder a new backup should use.
	 *
	 * Append-only wherever the server can do it, unless it has been switched
	 * off in Settings or failed its own check on this server with this version.
	 *
	 * @since 2.0.0
	 *
	 * @return string stream|classic
	 */
	public static function zip_mode() {
		$settings = dadsfam_backups_get_settings();
		$want     = empty( $settings['engine_classic'] ) && DadsFam_Backups_Stream_Zip::available();
		if ( $want ) {
			$off = get_option( 'dadsfam_backups_stream_off', array() );
			if ( is_array( $off ) && isset( $off['version'] ) && DADSFAM_BACKUPS_VERSION === $off['version'] ) {
				$want = false;
			}
		}
		/**
		 * Filter whether new backups use the append-only archive builder.
		 *
		 * @since 2.0.0
		 *
		 * @param bool $want True for the append-only builder, false for ZipArchive.
		 */
		return apply_filters( 'dadsfam_backups_stream_archiver', $want ) ? 'stream' : 'classic';
	}

	/**
	 * Open this job's archive for appending, at the last saved point.
	 *
	 * @param array $job Job.
	 * @return DadsFam_Backups_Stream_Zip|null Null when another request holds it.
	 * @throws Exception When it cannot be opened.
	 */
	private function open_stream( $job ) {
		$zip = new DadsFam_Backups_Stream_Zip();
		$cd  = DadsFam_Backups_Stream_Zip::sidecar_path( DadsFam_Backups_Filesystem::instance()->tmp_dir(), $job['id'] );
		if ( $zip->open( $job['archive'], $cd, $job['zip'] ) ) {
			return $zip;
		}
		if ( 'busy' === $zip->why() ) {
			return null;
		}
		if ( 'short' === $zip->why() ) {
			throw new Exception( esc_html__( 'Part of this backup was removed from the server while it was being made. Please run it again.', 'dadsfam-backups' ) );
		}
		throw new Exception( esc_html__( 'Could not write to the backup archive — the disk may be full or the backups folder is not writable.', 'dadsfam-backups' ) );
	}

	/**
	 * The append-only archive did not pass its check: throw it away and build
	 * this backup again the classic way, from the file list and database dump
	 * that are still here. This server then stays on the classic builder until
	 * the plugin is next updated.
	 *
	 * @param array  $job Job.
	 * @param string $why Short reason, for the log.
	 * @return array
	 */
	private function stream_fallback( $job, $why ) {
		wp_delete_file( $job['archive'] );
		$this->drop_sidecar( $job );
		update_option(
			'dadsfam_backups_stream_off',
			array(
				'time'    => time(),
				'version' => DADSFAM_BACKUPS_VERSION,
				'why'     => (string) $why,
			),
			false
		);
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: short technical reason */
				__( 'The fast archive builder did not pass its own check on this server (%s), so this backup is being built again the classic way. Nothing is lost, and later backups use the classic builder too.', 'dadsfam-backups' ),
				$why
			),
			'warning'
		);
		$job['zip'] = array( 'mode' => 'classic' );
		$job['fin'] = array();
		if ( ! empty( $job['files']['scan_jobs'] ) ) {
			$job['files']['offset']         = 0;
			$job['files']['added']          = 0;
			$job['files']['bytes_done']     = 0;
			$job['files']['skipped']        = 0;
			$job['files']['skipped_logged'] = 0;
			$job['stage']                   = 'files';
			$job['progress']                = 50;
		} else {
			$job['stage'] = 'finalize';
		}
		$job['message'] = __( 'Building the archive again the classic way…', 'dadsfam-backups' );
		return $job;
	}

	/**
	 * FINALIZE — add the SQL dump + metadata, record the backup, run retention.
	 */
	private function stage_finalize( $job, $settings ) {
		// Finalise runs as small PERSISTED SUB-STEPS. Previously the whole
		// stage (fold DB in, verify, SHA-256 the entire archive) ran in one
		// request; on hosts that hard-kill long requests, a big archive made
		// that request die mid-hash and the next tick started the stage over —
		// an invisible repeat-forever loop stuck on "fingerprinting". Now each
		// step runs exactly once, and the fingerprint itself is chunked and
		// resumes across requests, so a kill costs seconds, never the stage.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- One backup slice may run longer than the default limit on large sites.
		}
		@ignore_user_abort( true );

		$archiver = new DadsFam_Backups_Archiver();
		$fs       = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();

		if ( ! isset( $job['fin'] ) || ! is_array( $job['fin'] ) || empty( $job['fin']['step'] ) ) {
			$job['fin'] = array( 'step' => 'db' );
		}
		$say = function ( $msg, $pct ) use ( &$job ) {
			$job['message']  = $msg;
			$job['progress'] = (int) $pct;
			update_option( DADSFAM_BACKUPS_OPT_JOB, $job, false );
		};

		switch ( $job['fin']['step'] ) {

			case 'db':
				if ( $job['components']['database'] && file_exists( $job['sql'] ) ) {
					// Folding the database into the archive is one long call that
					// cannot report in part-way, so hold the job for long enough
					// that nobody takes it over mid-fold (reckoned at 5 MB a
					// second, slow for any host).
					if ( ! $this->hold_lock( self::LOCK_TTL + (int) ceil( $this->real_size( $job['sql'] ) / 5242880 ) ) ) {
						return $job; // Another request has this backup now.
					}
					// Never file a backup whose database is not whole (1.15.7).
					$this->assert_dump_complete( $job );
					$say( __( 'Finalising archive — folding the database in…', 'dadsfam-backups' ), 96 );
					DadsFam_Backups_Logger::log( __( 'Finalising: folding the database into the archive…', 'dadsfam-backups' ), 'info' );
					if ( $this->is_stream( $job ) ) {
						$zip = $this->open_stream( $job );
						if ( null === $zip ) {
							return $job; // Another request is writing right now.
						}
						$res = $zip->add_path(
							$job['sql'],
							'database/db.sql',
							function () {
								return $this->hold_lock();
							}
						);
						if ( -1 === $res ) {
							$zip->close();
							$this->lock_lost = true;
							return $job;
						}
						if ( 1 !== $res ) {
							$zip->close();
							throw new Exception( esc_html__( 'The database file could not be added to the backup.', 'dadsfam-backups' ) );
						}
						$job['zip'] = array_merge( $job['zip'], $zip->commit() );
						$zip->close();
					} else {
						$archiver->add_file( $job['archive'], $job['sql'], 'database/db.sql' );
					}
				}
				$job['fin']['step'] = 'meta';
				return $job;

			case 'meta':
				global $wp_version, $wpdb;
				$meta = array(
					'id'           => $job['id'],
					'created'      => $job['created'],
					'completed'    => time(),
					'type'         => $job['type'],
					'plugin'       => 'DadsFam Backups',
					'version'      => DADSFAM_BACKUPS_VERSION,
					'components'   => $job['components'],
					'site_url'     => site_url(),
					'home_url'     => home_url(),
					'abspath'      => DadsFam_Backups_Paths::site_root(),
					'table_prefix' => $wpdb->prefix,
					'db_charset'   => ( isset( $wpdb->charset ) && '' !== $wpdb->charset ) ? $wpdb->charset : 'utf8mb4',
					'wp_version'   => isset( $wp_version ) ? $wp_version : '',
					'php_version'  => PHP_VERSION,
					'multisite'    => is_multisite() ? 1 : 0,
					'db_rows'      => isset( $job['db']['rows_total'] ) ? (int) $job['db']['rows_total'] : 0,
					// 1.15.7: the tables the database file holds, so a restore can check it is all there.
					'db_tables'    => $this->planned_tables( $job ),
					'file_count'   => isset( $job['files']['added'] ) ? (int) $job['files']['added'] : 0,
					// 1.14.0: what software the site ran, so a later restore can say what it changes.
					'manifest'     => DadsFam_Backups_Impact::manifest(),
				);
				// Extra fields never override the ones above.
				if ( ! empty( $job['extra'] ) && is_array( $job['extra'] ) ) {
					$meta += $job['extra'];
				}
				if ( $this->is_stream( $job ) ) {
					$zip = $this->open_stream( $job );
					if ( null === $zip ) {
						return $job; // Another request is writing right now.
					}
					$zip->add_data( 'dadsfam-backup.json', wp_json_encode( $meta ) );
					// The saved point stays where it was before this file: if the
					// request dies before the job is saved, this step runs again
					// from there. Only the count moves on, for the check below.
					$zip_now               = $zip->state();
					$job['zip']['entries'] = (int) $zip_now['n'];
					$zip->finish();
				} else {
					$archiver->add_string( $job['archive'], 'dadsfam-backup.json', wp_json_encode( $meta ) );
				}
				$job['fin']['meta'] = $meta;
				$job['fin']['step'] = 'verify';
				return $job;

			case 'verify':
				$say( __( 'Finalising archive — verifying integrity…', 'dadsfam-backups' ), 97 );
				DadsFam_Backups_Logger::log( __( 'Finalising: verifying archive integrity…', 'dadsfam-backups' ), 'info' );
				// Integrity check: the finished archive must open and contain
				// what we expect. Never present a corrupt or truncated backup
				// as successful.
				if ( class_exists( 'ZipArchive' ) ) {
					$stream = $this->is_stream( $job );
					$verify = new ZipArchive();
					// An archive this plugin wrote byte by byte is held to the
					// strictest check the zip library has, with the same library
					// every restore reads it with.
					$vok = $stream ? $verify->open( $job['archive'], ZipArchive::CHECKCONS ) : $verify->open( $job['archive'] );
					if ( true !== $vok ) {
						if ( $stream ) {
							return $this->stream_fallback( $job, 'open ' . (string) $vok );
						}
						@unlink( $job['archive'] );
						throw new Exception( __( 'The finished backup could not be opened for verification — it may be corrupted. Please try again.', 'dadsfam-backups' ) );
					}
					$num_files = $verify->numFiles;
					$has_meta  = false !== $verify->locateName( 'dadsfam-backup.json' );
					$has_db    = empty( $job['components']['database'] ) || false !== $verify->locateName( 'database/db.sql' );
					$verify->close();
					if ( $stream && ( ! isset( $job['zip']['entries'] ) || (int) $job['zip']['entries'] !== (int) $num_files || ! $has_meta || ! $has_db ) ) {
						return $this->stream_fallback( $job, 'count ' . (int) $num_files );
					}
					if ( $num_files < 1 || ! $has_meta || ! $has_db ) {
						@unlink( $job['archive'] );
						throw new Exception( __( 'The finished backup failed its integrity check (expected contents were missing). Please try again.', 'dadsfam-backups' ) );
					}
				}
				$job['fin']['step'] = 'hash';
				$job['fin']['h']    = array(
					'off' => 0,
					'ctx' => '',
				);
				DadsFam_Backups_Logger::log( __( 'Finalising: fingerprinting the archive (SHA-256)…', 'dadsfam-backups' ), 'info' );
				return $job;

			case 'hash':
				// Chunked, RESUMABLE SHA-256 — hardened three ways so it can
				// NEVER wedge a backup, no matter how brutally the host kills
				// requests:
				//   1. mid-call checkpoints every 32 MB (a kill loses at most
				//      32 MB of hashing, never the whole call);
				//   2. a per-call cap (time AND bytes) so every call is short;
				//   3. a stall-breaker — three consecutive calls with zero
				//      forward progress and the backup COMPLETES anyway with
				//      the fingerprint marked unavailable. A finished backup
				//      always beats a perfect hash.
				clearstatcache( true, $job['archive'] );
				$size = @filesize( $job['archive'] );
				if ( false === $size || $size < 1 ) {
					@unlink( $job['archive'] );
					throw new Exception( __( 'The finished backup went missing before it could be fingerprinted. Please try again.', 'dadsfam-backups' ) );
				}
				$h         = ( isset( $job['fin']['h'] ) && is_array( $job['fin']['h'] ) ) ? $job['fin']['h'] : array( 'off' => 0, 'ctx' => '' );
				$entry_off = (int) $h['off'];

				// Stall-breaker: count calls that begin exactly where the last
				// one began (i.e. the previous call persisted no progress at
				// all — it was killed before its first checkpoint).
				if ( isset( $h['leo'] ) && (int) $h['leo'] === $entry_off && $entry_off < $size ) {
					$h['stalls'] = isset( $h['stalls'] ) ? (int) $h['stalls'] + 1 : 1;
				} else {
					$h['stalls'] = 0;
				}
				$h['leo'] = $entry_off;
				if ( $h['stalls'] >= 3 ) {
					DadsFam_Backups_Logger::log( __( 'Fingerprinting kept being interrupted by the server and was skipped — the backup itself is complete, verified and fully restorable; only the optional integrity fingerprint is unavailable.', 'dadsfam-backups' ), 'warning' );
					$job['fin']['checksum'] = '';
					unset( $job['fin']['h'] );
					$job['fin']['step'] = 'record';
					return $job;
				}
				// Persist the stall bookkeeping BEFORE the heavy work, so even
				// a call the host kills instantly still counts as an attempt.
				$job['fin']['h'] = $h;
				update_option( DADSFAM_BACKUPS_OPT_JOB, $job, false );

				$ctx = null;
				if ( '' !== (string) $h['ctx'] ) {
					$maybe = @unserialize( base64_decode( (string) $h['ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore
					if ( $maybe instanceof HashContext ) {
						$ctx = $maybe;
					}
				}
				if ( ! $ctx instanceof HashContext ) {
					$ctx      = hash_init( 'sha256' );
					$h['off'] = 0;
				}
				$fp = @fopen( $job['archive'], 'rb' );
				if ( ! $fp ) {
					throw new Exception( __( 'The finished backup could not be read for fingerprinting. Please try again.', 'dadsfam-backups' ) );
				}
				if ( $h['off'] > 0 ) {
					fseek( $fp, (int) $h['off'] );
				}
				/**
				 * Seconds of hashing per call before yielding (resumable).
				 *
				 * @param int $secs Default 18.
				 */
				$budget = (int) apply_filters( 'dadsfam_backups_finalize_hash_budget', 18 );
				/**
				 * Max bytes hashed per call regardless of time (resumable).
				 *
				 * @param int $bytes Default 96 MB.
				 */
				$call_cap  = (int) apply_filters( 'dadsfam_backups_finalize_hash_call_cap', 100663296 );
				$deadline  = time() + max( 1, $budget );
				$call_done = 0;
				$last_ck   = 0;
				$can_pack  = true; // HashContext serializable (PHP 8.1+)?
				while ( ! feof( $fp ) ) {
					$buf = fread( $fp, 4194304 );
					if ( false === $buf ) {
						break;
					}
					if ( '' !== $buf ) {
						hash_update( $ctx, $buf );
						$h['off']  += strlen( $buf );
						$call_done += strlen( $buf );
					}
					// Mid-call checkpoint every 32 MB: persist position + hash
					// state WITHOUT returning, so a host kill mid-call loses at
					// most 32 MB of work instead of the whole call.
					if ( $can_pack && $h['off'] < $size && ( $call_done - $last_ck ) >= 33554432 ) {
						$last_ck = $call_done;
						if ( ! $this->hold_lock() ) {
							fclose( $fp );
							return $job; // Another request has this backup now: write nothing.
						}
						try {
							$h['ctx']        = base64_encode( serialize( $ctx ) );
							$job['fin']['h'] = $h;
							update_option( DADSFAM_BACKUPS_OPT_JOB, $job, false );
						} catch ( \Throwable $e ) {
							$can_pack = false; // PHP < 8.1: no persistable state.
						}
					}
					if ( $h['off'] < $size && ( time() >= $deadline || $call_done >= $call_cap ) ) {
						// Yield: persist the position AND the hash state.
						$packed = '';
						if ( $can_pack ) {
							try {
								$packed = base64_encode( serialize( $ctx ) );
							} catch ( \Throwable $e ) {
								$packed = '';
							}
						}
						if ( '' !== $packed ) {
							fclose( $fp );
							$h['ctx']        = $packed;
							$job['fin']['h'] = $h;
							$pct             = (int) floor( $h['off'] * 100 / $size );
							$say(
								sprintf(
									/* translators: %d: percent hashed */
									__( 'Finalising archive — fingerprinting (SHA-256)… %d%%', 'dadsfam-backups' ),
									$pct
								),
								98
							);
							return $job;
						}
						// Cannot persist state: run to the end in this call.
						$deadline = PHP_INT_MAX;
						$call_cap = PHP_INT_MAX;
					}
				}
				fclose( $fp );
				$job['fin']['checksum'] = hash_final( $ctx );
				unset( $job['fin']['h'] );
				$job['fin']['step'] = 'record';
				return $job;

			case 'record':
			default:
				clearstatcache( true, $job['archive'] );
				$meta             = isset( $job['fin']['meta'] ) ? (array) $job['fin']['meta'] : array( 'id' => $job['id'] );
				$meta['size']     = file_exists( $job['archive'] ) ? filesize( $job['archive'] ) : 0;
				$meta['checksum'] = isset( $job['fin']['checksum'] ) ? (string) $job['fin']['checksum'] : '';
				$meta['exists']   = true;
				$fs->save_meta( $meta );

				// Clean up temp working files.
				@unlink( $job['sql'] );
				if ( isset( $job['files']['manifest'] ) ) {
					@unlink( $job['files']['manifest'] );
				}
				$this->drop_sidecar( $job );

				$is_safety = ( isset( $job['type'] ) && DadsFam_Backups_Safety::TYPE === $job['type'] );

				$job['stage']    = 'complete';
				$job['progress'] = 100;
				$job['message']  = sprintf(
					/* translators: archive size */
					__( 'Backup complete (%s).', 'dadsfam-backups' ),
					DadsFam_Backups_Filesystem::human_size( $meta['size'] )
				);
				$done_label = self::type_label( isset( $job['type'] ) ? $job['type'] : 'manual' );
				$skipped    = isset( $job['files']['skipped'] ) ? (int) $job['files']['skipped'] : 0;
				$extra      = $skipped > 0 ? sprintf(
					/* translators: number of skipped files */
					_n( ', %s file skipped', ', %s files skipped', $skipped, 'dadsfam-backups' ),
					number_format_i18n( $skipped )
				) : '';
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: 1: run type, 2: size, 3: file count, 4: skipped suffix */
						__( '%1$s complete (%2$s, %3$s files%4$s).', 'dadsfam-backups' ),
						$done_label,
						DadsFam_Backups_Filesystem::human_size( $meta['size'] ),
						number_format_i18n( isset( $job['files']['added'] ) ? (int) $job['files']['added'] : 0 ),
						$extra
					),
					'success'
				);

				/*
				 * Retention, the "backup complete" email and the completion hooks
				 * (the off-site upload among them) run once tick() has SAVED this
				 * backup as complete and let go of the lock — see
				 * run_after_commit(), which also makes sure they run once per
				 * backup. Until 1.15.6 they ran here, first, so the whole off-site
				 * upload happened with the job still saved as "Finalising 97%" and
				 * the lock held, and an error in any of them turned this finished
				 * backup into a failed one.
				 */
				$this->after_commit = array(
					'meta'      => $meta,
					'safety'    => $is_safety,
					'retention' => (int) $settings['retention'],
				);

				return $job;
		}
	}

	/**
	 * Delete backups beyond the retention limit (keeps newest N).
	 *
	 * @param int    $keep   Number to keep (0 = unlimited).
	 * @param string $keepid ID that must never be deleted (the new one).
	 */
	private function apply_retention( $keep, $keepid ) {
		if ( ! DadsFam_Backups_Retention::active( $keep ) ) {
			return;
		}
		$fs     = DadsFam_Backups_Filesystem::instance();
		$keepid = $fs->sanitize_id( $keepid );
		$items  = array();
		// Newest first. Safety copies are not listed, pinned backups are kept
		// and do not take a place, and database-only backups are counted
		// separately from full ones so frequent database backups can never
		// push the last full backup out (1.14.0). The count itself is decided
		// by DadsFam_Backups_Retention, shared with off-site copies (1.15.1).
		foreach ( $fs->list_backups() as $id => $meta ) {
			if ( ! empty( $meta['pinned'] ) ) {
				continue;
			}
			$items[] = array(
				'ref'  => (string) $id,
				'id'   => (string) $id,
				'time' => ! empty( $meta['created'] ) ? (int) $meta['created'] : DadsFam_Backups_Retention::time_of( $id ),
				'kind' => self::retention_group( $meta ),
			);
		}
		foreach ( DadsFam_Backups_Retention::plan( $items, $keep, 'local' ) as $id ) {
			if ( $id === $keepid ) {
				continue;
			}
			$fs->delete_backup( $id );
			DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Retention: removed old backup %s.', 'dadsfam-backups' ), $id ), 'info' );
		}
	}

	/**
	 * Which retention count a backup belongs to: database-only backups are
	 * counted apart from everything else.
	 *
	 * @since 1.14.0
	 *
	 * @param array $meta Backup metadata.
	 * @return string database|site
	 */
	public static function retention_group( $meta ) {
		$on = ( isset( $meta['components'] ) && is_array( $meta['components'] ) ) ? array_keys( array_filter( $meta['components'] ) ) : array();
		return ( array( 'database' ) === array_values( $on ) ) ? 'database' : 'site';
	}

	/**
	 * Log label for a backup type.
	 *
	 * @since 1.14.0
	 *
	 * @param string $type Backup type.
	 * @return string
	 */
	public static function type_label( $type ) {
		switch ( $type ) {
			case 'scheduled':
				return __( 'Scheduled backup', 'dadsfam-backups' );
			case 'safety':
				return __( 'Safety copy', 'dadsfam-backups' );
			default:
				return __( 'Manual backup', 'dadsfam-backups' );
		}
	}

	/**
	 * Cancel the active backup and clean up.
	 */
	public function cancel() {
		$job = $this->get_job();
		if ( $job ) {
			@unlink( $job['archive'] );
			if ( isset( $job['sql'] ) ) {
				@unlink( $job['sql'] );
			}
			if ( isset( $job['files']['manifest'] ) ) {
				@unlink( $job['files']['manifest'] );
			}
			$this->drop_sidecar( $job );
			DadsFam_Backups_Logger::log( __( 'Backup cancelled by user.', 'dadsfam-backups' ), 'warning' );
		}
		delete_option( DADSFAM_BACKUPS_OPT_JOB );
		// Cleared whoever holds it: a slice still running for this job finds
		// the lock gone at its next check and stops without saving, so the
		// cancelled job cannot come back.
		delete_option( self::LOCK );
		delete_option( self::START_LOCK );
		delete_option( 'dadsfam_backups_hb_lock' );
	}

	/**
	 * Is this request using more than 60% of the memory it is allowed?
	 *
	 * @return bool
	 */
	private function memory_tight() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage() > ( 0.6 * $limit );
	}

	/**
	 * Remove the append-only builder's index file for a job, if it has one.
	 *
	 * @param array $job Job.
	 */
	private function drop_sidecar( $job ) {
		if ( empty( $job['id'] ) ) {
			return;
		}
		$path = DadsFam_Backups_Stream_Zip::sidecar_path( DadsFam_Backups_Filesystem::instance()->tmp_dir(), $job['id'] );
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Whether the current tick still has time budget.
	 *
	 * @return bool
	 */
	private function time_left() {
		static $lock_bump = 0;
		if ( time() - $lock_bump >= 10 ) {
			$lock_bump = time();
			$this->hold_lock(); // Keepalive: this slice is ALIVE.
		}
		// A slice that has lost the job to another request stops at once.
		return ! $this->lock_lost && microtime( true ) < $this->deadline;
	}
}

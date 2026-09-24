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
	 * left behind by a host-killed tick self-heals in 90 seconds.
	 */
	public function heartbeat() {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return; // AJAX polls (live console, ticks) must never be drivers.
		}
		$job = get_option( DADSFAM_BACKUPS_OPT_JOB, false );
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
		$job = get_option( DADSFAM_BACKUPS_OPT_JOB, false );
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
	 * @param string     $type       manual|scheduled.
	 * @param array|null $components Optional component override.
	 * @return array|WP_Error
	 */
	public function start( $type = 'manual', $components = null, $extra = array() ) {
		if ( $this->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A backup is already in progress.', 'dadsfam-backups' ) );
		}
		if ( ! DadsFam_Backups_Archiver::available() ) {
			return new WP_Error( 'dadsfam_backups_nozip', __( 'PHP ZipArchive is not available on this server. Please ask your host to enable the PHP zip extension.', 'dadsfam-backups' ) );
		}

		$fs       = DadsFam_Backups_Filesystem::instance();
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
		);

		// At least one component must be selected.
		$has_files = $job['components']['plugins'] || $job['components']['themes'] || $job['components']['uploads'] || $job['components']['content'] || $job['components']['core'];
		if ( ! $job['components']['database'] && ! $has_files ) {
			return new WP_Error( 'dadsfam_backups_empty', __( 'Select at least one thing to back up (database or files).', 'dadsfam-backups' ) );
		}

		$this->save_job( $job );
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
		// forever ("N / N files" climbing). This atomic mutex makes ticks
		// mutually exclusive no matter who calls: a caller that cannot acquire
		// just reports current status. A lock left by a host-killed request
		// self-heals in 90 seconds.
		if ( false === add_option( 'dadsfam_backups_tick_lock', time(), '', 'no' ) ) {
			$ts = (int) get_option( 'dadsfam_backups_tick_lock', 0 );
			// A LIVE slice keeps this timestamp fresh (see time_left()), so a
			// 45s-old lock belongs to a host-killed request.
			if ( ( time() - $ts ) < 45 ) {
				return $this->status( $job ); // Another driver is mid-slice.
			}
			// ATOMIC steal: several waiting requests may all see the dead lock
			// in the same second. delete + re-add makes the takeover an INSERT
			// race that exactly ONE request can win — the losers report status.
			// (The old non-atomic steal let multiple winners run concurrent
			// slices, which archived the same files twice and made the backup
			// grow forever.)
			delete_option( 'dadsfam_backups_tick_lock' );
			if ( false === add_option( 'dadsfam_backups_tick_lock', time(), '', 'no' ) ) {
				return $this->status( $job ); // Someone else won the steal.
			}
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
		// decides whether to work has to happen on state read INSIDE the lock.
		$fresh = $this->get_job();
		if ( ! $fresh ) {
			delete_option( 'dadsfam_backups_tick_lock' );
			return array(
				'done'     => true,
				'error'    => true,
				'message'  => __( 'No active backup.', 'dadsfam-backups' ),
				'progress' => 0,
			);
		}
		$job = $fresh;
		if ( 'complete' === $job['stage'] || 'error' === $job['stage'] ) {
			delete_option( 'dadsfam_backups_tick_lock' );
			return $this->status( $job ); // Finished while we waited.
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
		$tick_seconds   = min( $tick_seconds, max( 8, (int) floor( $wall * 0.4 ) ) );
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
			DadsFam_Backups_Logger::log( $job['message'], 'error' );
			// A failed safety copy is reported on screen, where the restore
			// that needed it was stopped; it is not a failed site backup.
			if ( ! ( isset( $job['type'] ) && 'safety' === $job['type'] ) ) {
				DadsFam_Backups_Notifications::backup_failed( $e->getMessage() );
			}
		}

		$this->save_job( $job );
		$this->disarm_watchdog();
		delete_option( 'dadsfam_backups_tick_lock' );
		return $this->status( $job );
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
				$rows    = $db->count_rows( $t );
				$plan[]  = array(
					'name' => $t,
					'rows' => $rows,
				);
				$total  += $rows;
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
		$scan_jobs = $this->build_scan_jobs( $job['components'] );
		$job['files'] = array(
			'scan_jobs'   => $scan_jobs,
			'sj'          => 0,
			'queue'       => empty( $scan_jobs ) ? array() : array( $scan_jobs[0]['root'] ),
			'manifest'    => DadsFam_Backups_Filesystem::instance()->tmp_dir() . '/' . $job['id'] . '.manifest',
			'scanned'     => empty( $scan_jobs ),
			'total'       => 0,
			'bytes_total' => 0,
			'offset'      => 0, // byte offset within manifest while adding.
			'added'       => 0,
			'bytes_done'  => 0,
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
		DadsFam_Backups_Filesystem::instance()->ensure_backup_dir();

		if ( ! isset( $job['db']['sql_bytes'] ) ) {
			$job['db']['sql_bytes'] = 0;
		}

		if ( ! $job['db']['header_done'] ) {
			$db->write_header( $job['sql'] );
			$job['db']['header_done'] = true;
			$job['db']['sql_bytes']   = (int) @filesize( $job['sql'] );
		}

		// Crash-safety: if a previous tick was killed mid-write (e.g. by a server
		// time/memory limit), the SQL file may hold partial or duplicate data past
		// the last committed point. Trim it back so we resume cleanly.
		$cur_size = (int) @filesize( $job['sql'] );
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
			}

			$written                 = $db->write_rows( $job['sql'], $table, $job['db']['offset'], $batch );
			$job['db']['offset']    += $written;
			$job['db']['rows_done'] += $written;
			$job['db']['sql_bytes']  = (int) @filesize( $job['sql'] ); // Committed length.

			if ( $written < $batch ) {
				// Table finished.
				$job['db']['ti']++;
				$job['db']['offset'] = 0;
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
		$archiver   = new DadsFam_Backups_Archiver();
		$max_files  = max( 25, (int) $settings['tick_files'] );
		$max_bytes  = max( 1048576, (int) $settings['tick_bytes'] );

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
				$eof = true;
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
			$size = (int) @filesize( $entry['r'] );
			$batch[] = array(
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

		if ( $eof_now || empty( $batch ) ) {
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
		$disp_total = max( (int) $job['files']['total'], (int) $job['files']['added'] );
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
					$say( __( 'Finalising archive — folding the database in…', 'dadsfam-backups' ), 96 );
					DadsFam_Backups_Logger::log( __( 'Finalising: folding the database into the archive…', 'dadsfam-backups' ), 'info' );
					$archiver->add_file( $job['archive'], $job['sql'], 'database/db.sql' );
				}
				$job['fin']['step'] = 'meta';
				return $job;

			case 'meta':
				global $wp_version, $wpdb;
				$meta = array(
					'id'          => $job['id'],
					'created'     => $job['created'],
					'completed'   => time(),
					'type'        => $job['type'],
					'plugin'      => 'DadsFam Backups',
					'version'     => DADSFAM_BACKUPS_VERSION,
					'components'  => $job['components'],
					'site_url'    => site_url(),
					'home_url'    => home_url(),
					'abspath'     => DadsFam_Backups_Paths::site_root(),
					'table_prefix'=> $wpdb->prefix,
					'db_charset'  => ( isset( $wpdb->charset ) && '' !== $wpdb->charset ) ? $wpdb->charset : 'utf8mb4',
					'wp_version'  => isset( $wp_version ) ? $wp_version : '',
					'php_version' => PHP_VERSION,
					'multisite'   => is_multisite() ? 1 : 0,
					'db_rows'     => isset( $job['db']['rows_total'] ) ? (int) $job['db']['rows_total'] : 0,
					'file_count'  => isset( $job['files']['added'] ) ? (int) $job['files']['added'] : 0,
					// 1.14.0: what software the site ran, so a later restore can say what it changes.
					'manifest'    => DadsFam_Backups_Impact::manifest(),
				);
				// Extra fields never override the ones above.
				if ( ! empty( $job['extra'] ) && is_array( $job['extra'] ) ) {
					$meta += $job['extra'];
				}
				$archiver->add_string( $job['archive'], 'dadsfam-backup.json', wp_json_encode( $meta ) );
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
					$verify = new ZipArchive();
					$vok    = $verify->open( $job['archive'] );
					if ( true !== $vok ) {
						@unlink( $job['archive'] );
						throw new Exception( __( 'The finished backup could not be opened for verification — it may be corrupted. Please try again.', 'dadsfam-backups' ) );
					}
					$num_files = $verify->numFiles;
					$has_meta  = false !== $verify->locateName( 'dadsfam-backup.json' );
					$has_db    = empty( $job['components']['database'] ) || false !== $verify->locateName( 'database/db.sql' );
					$verify->close();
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

				/*
				 * Everything below happens exactly once per backup.
				 *
				 * Re-reading the job under the lock (see tick()) is what stops
				 * a stale driver arriving here twice, and that is the real
				 * fix. This claim is the belt to that pair of braces: whatever
				 * route reaches this step, the first caller to claim the id
				 * does the finishing work and any other is waved through. A
				 * second retention sweep is wasted effort; a second "backup
				 * complete" email is the owner's inbox filling up with the
				 * same message, which is how this was noticed.
				 */
				$claim     = 'dadsfam_backups_finished_' . $job['id'];
				$is_safety = ( isset( $job['type'] ) && DadsFam_Backups_Safety::TYPE === $job['type'] );
				if ( false !== add_option( $claim, time(), '', 'no' ) && ! $is_safety ) {
					// Retention.
					$this->apply_retention( (int) $settings['retention'], $job['id'] );

					// Notify.
					DadsFam_Backups_Notifications::backup_complete( $meta );
				}

				$job['stage']    = 'complete';
				$job['progress'] = 100;
				$job['message']  = sprintf(
					/* translators: archive size */
					__( 'Backup complete (%s).', 'dadsfam-backups' ),
					DadsFam_Backups_Filesystem::human_size( $meta['size'] )
				);
				// A safety copy is not "the last backup": it may hold only part
				// of the site, and exists only to undo a restore.
				if ( ! $is_safety ) {
					update_option( 'dadsfam_backups_last_result', $meta, false );
				}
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

				if ( $is_safety ) {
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
					do_action( 'dadsfam_backups_safety_complete', $meta );
					return $job;
				}

				/**
				 * Fires when a backup finishes successfully.
				 *
				 * Pro hooks here to upload the finished archive to remote storage.
				 *
				 * @param array $meta Backup metadata (includes 'id').
				 */
				do_action( 'dadsfam_backups_backup_complete', $meta );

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
			DadsFam_Backups_Logger::log( __( 'Backup cancelled by user.', 'dadsfam-backups' ), 'warning' );
		}
		delete_option( DADSFAM_BACKUPS_OPT_JOB );
		delete_option( 'dadsfam_backups_tick_lock' );
		delete_option( 'dadsfam_backups_hb_lock' );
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
			update_option( 'dadsfam_backups_tick_lock', time(), false ); // Keepalive: this slice is ALIVE.
		}
		return microtime( true ) < $this->deadline;
	}
}

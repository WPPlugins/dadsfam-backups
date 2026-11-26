<?php
/**
 * Resumable restore engine.
 *
 * Restores a backup created by this plugin. Like the backup engine it runs in
 * bounded ticks so large archives can be restored without timeouts.
 *
 * Stages: prepare -> extract -> database -> files -> cleanup -> complete
 *
 * SAFETY: by default wp-config.php is never overwritten. Restoring a backup
 * from another site is supported: the table prefix is remapped automatically,
 * prefix-keyed roles are preserved, and the site URLs are reset to this install
 * so it loads here. Content URLs across all tables — including serialized data and
 * JSON (escaped slashes), the bare scheme+host and protocol-relative refs — are
 * rewritten from the backup's address to this site automatically, so a backup
 * restored onto a different domain becomes a fully working clone with no extra steps.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This class restores a database dump: statements read from the user's own backup are replayed and table names are interpolated (they cannot be bound). Exception messages are translated strings, escaped where they are displayed.

class DadsFam_Backups_Restore {

	const OPTION = 'dadsfam_backups_restore_job';

	/**
	 * The restore's own progress record, kept in a file (1.15.7).
	 *
	 * A restore replaces this site's database while it runs, and the options
	 * table goes early on. The record used to live only in that table, so it
	 * vanished partway through: the next step found "no active restore" and
	 * the site was left half put back. The option above is kept as a copy.
	 */
	const STATE_FILE = 'restore-job.php';

	/**
	 * Lock file: one step of a restore at a time.
	 */
	const LOCK_FILE = 'restore.lock';

	/**
	 * A restore that has not moved for this long counts as abandoned, so it
	 * no longer holds up backups or the site's scheduled tasks.
	 */
	const STALE_AFTER = 10800;

	/**
	 * Tables put back in one go, never left half-done between two steps:
	 * without its address WordPress thinks it is not installed at all, and
	 * without the users tables nobody's login can be checked.
	 *
	 * @var string[]
	 */
	private static $whole_tables = array( 'options', 'users', 'usermeta' );

	/**
	 * Open lock file while this request holds the restore.
	 *
	 * @var resource|null
	 */
	private $lock_handle = null;

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Restore
	 */
	private static $instance = null;

	/**
	 * Tick deadline.
	 *
	 * @var float
	 */
	private $deadline = 0.0;

	/**
	 * Active job id while a tick runs (for the fatal watchdog).
	 *
	 * @var string
	 */
	private $watchdog_job_id = '';

	/**
	 * Whether the shutdown watchdog is registered.
	 *
	 * @var bool
	 */
	private $watchdog_registered = false;

	/**
	 * Progress signature captured at tick start.
	 *
	 * @var string
	 */
	private $watchdog_sig = '';

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Restore
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Current restore job.
	 *
	 * @return array|false
	 */
	public function get_job() {
		$job = self::read_state();
		if ( is_array( $job ) ) {
			return $job;
		}
		// Restores started before 1.15.7 were only ever in the option.
		DadsFam_Backups_Mutex::forget( self::OPTION );
		$job = get_option( self::OPTION, false );
		return is_array( $job ) ? $job : false;
	}

	/**
	 * Persist the job.
	 *
	 * The file is the record that counts. The option is a copy for anything
	 * that still reads it there, and is left alone while the database is
	 * being put back: writing into a table the restore is refilling could
	 * collide with one of its rows.
	 *
	 * @param array $job Job.
	 */
	private function save_job( $job ) {
		$job['updated'] = time();
		self::write_state( $job );
		if ( ! isset( $job['stage'] ) || 'database' !== $job['stage'] ) {
			DadsFam_Backups_Mutex::forget( self::OPTION );
			update_option( self::OPTION, $job, false );
		}
	}

	/**
	 * Is a restore running?
	 *
	 * @return bool
	 */
	public function is_running() {
		$job = $this->get_job();
		if ( ! $job || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return false;
		}
		$beat = isset( $job['updated'] ) ? (int) $job['updated'] : 0;
		return ! ( $beat > 0 && ( time() - $beat ) > self::STALE_AFTER );
	}

	/**
	 * Hooks that only matter while a restore is running.
	 */
	public static function hooks() {
		add_filter( 'pre_get_ready_cron_jobs', array( __CLASS__, 'hold_cron' ) );
	}

	/**
	 * Hold the site's scheduled tasks while a restore replaces it.
	 *
	 * Halfway through, the site runs on the restored settings, whose task
	 * list can include jobs (a backup, an update check, a clean-up) that
	 * must not start while its database and files are being swapped.
	 *
	 * @param null|array $pre Value from an earlier filter.
	 * @return null|array
	 */
	public static function hold_cron( $pre ) {
		if ( null !== $pre ) {
			return $pre;
		}
		return self::instance()->is_running() ? array() : $pre;
	}

	/**
	 * Is this the key handed out when the current restore started?
	 *
	 * Partway through, a restore replaces the users and the settings a login
	 * is checked against, so the person who pressed Restore is signed out
	 * mid-job — and every step after that was refused. When a restore starts,
	 * the browser is given a long random key; only its hash is kept, in the
	 * restore's own record, and it does nothing but move this one restore on.
	 * It stays valid for an hour after the end so the browser can still
	 * collect the final answer if a reply went missing.
	 *
	 * @param string $key Key from the browser.
	 * @return bool
	 */
	public function key_ok( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) < 32 ) {
			return false;
		}
		$job = $this->get_job();
		if ( ! $job || empty( $job['key_hash'] ) ) {
			return false;
		}
		if ( ! $this->is_running() && ( time() - ( isset( $job['updated'] ) ? (int) $job['updated'] : 0 ) ) > HOUR_IN_SECONDS ) {
			return false;
		}
		return hash_equals( (string) $job['key_hash'], hash( 'sha256', $key ) );
	}

	/**
	 * Folder the restore record lives in.
	 *
	 * Worked out from WP_CONTENT_DIR on purpose, never from the uploads
	 * setting: that setting sits in the options table the restore replaces,
	 * so the answer could change halfway through.
	 *
	 * @return string No trailing slash.
	 */
	public static function state_dir() {
		return DadsFam_Backups_Paths::content_dir() . 'uploads/dadsfam-backups/_tmp';
	}

	/**
	 * Full path of the restore record.
	 *
	 * @return string
	 */
	private static function state_path() {
		return self::state_dir() . '/' . self::STATE_FILE;
	}

	/**
	 * Read the restore record.
	 *
	 * @return array|false
	 */
	private static function read_state() {
		$path = self::state_path();
		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			return false;
		}
		$raw = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- local file; a race reads as missing.
		$nl  = is_string( $raw ) ? strpos( $raw, "\n" ) : false;
		if ( false === $nl ) {
			return false;
		}
		$job = @unserialize( substr( $raw, $nl + 1 ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- this plugin's own record, read with objects disallowed.
		return is_array( $job ) ? $job : false;
	}

	/**
	 * Write the restore record in one piece (a whole new file, then a rename).
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private static function write_state( $job ) {
		$dir = self::state_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- directory guard.
		}
		$path = self::state_path();
		$tmp  = $path . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
		$body = "<?php exit; // DadsFam Backups: progress of a restore. ?>\n" . serialize( $job ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- any byte in a file name survives, which JSON cannot promise.
		if ( false === @file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- written whole, then renamed into place.
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- atomic replace.
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	/**
	 * Take the one-step-at-a-time lock.
	 *
	 * @return bool False when another step of this restore is running now.
	 */
	private function take_lock() {
		$dir = self::state_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$fh = @fopen( $dir . '/' . self::LOCK_FILE, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- lock file.
		if ( ! $fh ) {
			return true; // No lock file possible here: carry on as before.
		}
		$busy = false;
		if ( ! @flock( $fh, LOCK_EX | LOCK_NB, $busy ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- some filesystems refuse locks.
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- lock file.
			// Held by another step: wait for it. A filesystem that cannot lock
			// at all (some network drives) must not stop the restore forever.
			return ! $busy;
		}
		$this->lock_handle = $fh;
		return true;
	}

	/**
	 * Release the lock.
	 */
	private function drop_lock() {
		if ( $this->lock_handle ) {
			@flock( $this->lock_handle, LOCK_UN ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort.
			fclose( $this->lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- lock file.
			$this->lock_handle = null;
		}
	}

	/**
	 * Keep a log line for later. While the database is being put back the
	 * log (an option) is not written, for the same reason as the job copy.
	 *
	 * @param array  $job     Job.
	 * @param string $message Line.
	 * @param string $level   Level.
	 * @return array Job.
	 */
	private function note( $job, $message, $level = 'info' ) {
		if ( ! isset( $job['pending_log'] ) || ! is_array( $job['pending_log'] ) ) {
			$job['pending_log'] = array();
		}
		if ( count( $job['pending_log'] ) < 40 ) {
			$job['pending_log'][] = array( (string) $message, (string) $level );
		}
		return $job;
	}

	/**
	 * Write out the log lines kept back while the database was being put back.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private function flush_notes( $job ) {
		if ( ! empty( $job['pending_log'] ) && class_exists( 'DadsFam_Backups_Logger' ) ) {
			foreach ( (array) $job['pending_log'] as $line ) {
				if ( is_array( $line ) && isset( $line[0], $line[1] ) ) {
					DadsFam_Backups_Logger::log( $line[0], $line[1] );
				}
			}
		}
		$job['pending_log'] = array();
		return $job;
	}

	/**
	 * Start a restore.
	 *
	 * @param string $id   Backup ID.
	 * @param array  $opts array( 'database' => bool, 'files' => bool, 'overwrite_config' => bool ).
	 * @return array|WP_Error
	 */
	public function start( $id, $opts = array() ) {
		if ( $this->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A restore is already in progress.', 'dadsfam-backups' ) );
		}
		if ( DadsFam_Backups_Engine::instance()->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A backup is currently running. Please wait for it to finish.', 'dadsfam-backups' ) );
		}

		$fs      = DadsFam_Backups_Filesystem::instance();
		$id      = $fs->sanitize_id( $id );
		$archive = $fs->archive_path( $id );
		if ( ! file_exists( $archive ) ) {
			return new WP_Error( 'dadsfam_backups_missing', __( 'That backup file could not be found.', 'dadsfam-backups' ) );
		}
		if ( ! DadsFam_Backups_Archiver::available() ) {
			return new WP_Error( 'dadsfam_backups_nozip', __( 'PHP ZipArchive is not available on this server.', 'dadsfam-backups' ) );
		}

		// Per-component selection. Back-compat: a bare 'files' flag maps to all file parts.
		$has_comp_keys = isset( $opts['plugins'] ) || isset( $opts['themes'] ) || isset( $opts['uploads'] ) || isset( $opts['content'] ) || isset( $opts['core'] );
		if ( ! $has_comp_keys && isset( $opts['files'] ) ) {
			$f = ! empty( $opts['files'] );
			$opts['plugins'] = $f;
			$opts['themes']  = $f;
			$opts['uploads'] = $f;
			$opts['content'] = $f;
			$opts['core']    = $f;
		}
		$opts = wp_parse_args(
			$opts,
			array(
				'database'         => true,
				'plugins'          => true,
				'themes'           => true,
				'uploads'          => true,
				'content'          => true,
				'core'             => true,
				'overwrite_config' => false,
				'rewrite_urls'     => true,
			)
		);
		// The file-restore stage runs if any file component is wanted.
		$opts['files'] = ! empty( $opts['plugins'] ) || ! empty( $opts['themes'] ) || ! empty( $opts['uploads'] ) || ! empty( $opts['content'] ) || ! empty( $opts['core'] );

		$extract = $fs->tmp_dir() . '/restore_' . $id;
		$fs->rrmdir( $extract );
		wp_mkdir_p( $extract );

		$job = array(
			'id'            => $id,
			'archive'       => $archive,
			'extract'       => $extract,
			'opts'          => $opts,
			'stage'         => 'prepare',
			'progress'      => 0,
			'message'       => __( 'Preparing restore…', 'dadsfam-backups' ),
			'error'         => '',
			'extract_index' => 0,
			'extract_total' => 0,
			'file_total'    => 0,
			'db_offset'     => 0,
			'db_size'       => 0,
			'copy_queue'    => array(),
			'copied'        => 0,
			'skipped'       => array(),
			'copy_failed'   => array(),
			'extract_stuck' => 0,
			'copy_dir'      => '',
			'copy_pos'      => 0,
			'copy_stuck'    => 0,
		);
		// The browser gets the key once; only its hash is kept (see key_ok()).
		$key             = wp_generate_password( 48, false, false );
		$job['key_hash'] = hash( 'sha256', $key );
		$this->save_job( $job );
		DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Restore started from %s.', 'dadsfam-backups' ), $id ), 'warning' );
		$job['key'] = $key;
		return $job;
	}

	/**
	 * Advance the restore by one tick.
	 *
	 * @return array
	 */
	public function tick() {
		$job = $this->get_job();
		if ( ! $job ) {
			return array(
				'done'     => true,
				'error'    => true,
				'message'  => __( 'No active restore.', 'dadsfam-backups' ),
				'progress' => 0,
			);
		}
		if ( in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return $this->status( $job );
		}

		// One step at a time. A second browser tab, or a reply that arrived
		// late and was retried, must never run the same step twice at once.
		if ( ! $this->take_lock() ) {
			return $this->status( $job );
		}
		$job = $this->get_job(); // Read again now that this request holds it.
		if ( ! $job || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			$this->drop_lock();
			return $job ? $this->status( $job ) : array(
				'done'     => true,
				'error'    => true,
				'message'  => __( 'No active restore.', 'dadsfam-backups' ),
				'progress' => 0,
			);
		}

		$settings       = dadsfam_backups_get_settings();
		$this->deadline = microtime( true ) + max( 5, (int) $settings['tick_seconds'] );

		// Catch uncatchable fatals (memory / time) so a restore reports or
		// resumes instead of hanging.
		$this->arm_watchdog( $job );

		try {
			switch ( $job['stage'] ) {
				case 'prepare':
					$job = $this->stage_prepare( $job );
					break;
				case 'extract':
					$job = $this->stage_extract( $job );
					break;
				case 'dbcheck':
					$job = $this->stage_dbcheck( $job );
					break;
				case 'database':
					$job = $this->stage_database( $job );
					break;
				case 'dburls':
					$job = $this->stage_db_urls( $job );
					break;
				case 'files':
					$job = $this->stage_files( $job );
					break;
				case 'cleanup':
					$job = $this->stage_cleanup( $job );
					break;
			}
		} catch ( \Throwable $e ) {
			$job['stage']   = 'error';
			$job['error']   = $e->getMessage();
			$job['message'] = __( 'Restore failed: ', 'dadsfam-backups' ) . $e->getMessage();
			$job            = $this->flush_notes( $job );
			DadsFam_Backups_Logger::log( $job['message'], 'error' );
		}

		if ( 'database' !== $job['stage'] ) {
			$job = $this->flush_notes( $job );
		}
		$this->save_job( $job );
		$this->disarm_watchdog();
		$this->drop_lock();
		return $this->status( $job );
	}

	/* ----------------------------------------------------------------- */
	/* Fatal-error watchdog                                              */
	/* ----------------------------------------------------------------- */

	/**
	 * Arm the watchdog for the current tick.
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
	 * Disarm after a normal tick.
	 */
	private function disarm_watchdog() {
		$this->watchdog_job_id = '';
	}

	/**
	 * Progress signature so the watchdog can resume vs. fail.
	 *
	 * @param array $job Job.
	 * @return string
	 */
	private function job_sig( $job ) {
		return implode(
			'|',
			array(
				isset( $job['stage'] ) ? $job['stage'] : '',
				isset( $job['extract_index'] ) ? $job['extract_index'] : 0,
				isset( $job['db_offset'] ) ? $job['db_offset'] : 0,
				isset( $job['sr_ti'] ) ? $job['sr_ti'] : 0,
				isset( $job['sr_offset'] ) ? $job['sr_offset'] : 0,
				isset( $job['copied'] ) ? $job['copied'] : 0,
			)
		);
	}

	/**
	 * Shutdown handler: turn a fatal mid-tick into a clean resume or error.
	 */
	public function on_shutdown_watchdog() {
		if ( '' === $this->watchdog_job_id ) {
			return;
		}
		$err         = error_get_last();
		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
		if ( empty( $err ) || ! in_array( (int) $err['type'], $fatal_types, true ) ) {
			return;
		}
		$job = $this->get_job();
		if ( ! $job || in_array( $job['stage'], array( 'complete', 'error' ), true ) ) {
			return;
		}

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

		$stall++;
		if ( $stall < 3 ) {
			$job['stall'] = $stall;
			$this->save_job( $job );
			$this->watchdog_job_id = '';
			return;
		}

		$raw = isset( $err['message'] ) ? $err['message'] : '';
		if ( false !== stripos( $raw, 'memory' ) ) {
			$hint = __( 'the server ran out of memory during restore. Lower “Rows per DB batch” / the per-step limits in Settings, or ask your host to raise PHP memory_limit, then run the restore again.', 'dadsfam-backups' );
		} elseif ( false !== stripos( $raw, 'maximum execution' ) || false !== stripos( $raw, 'exceeded' ) || false !== stripos( $raw, 'timeout' ) ) {
			$hint = __( 'a step kept hitting the server time limit. Lower “Seconds per step” in Settings, then run the restore again.', 'dadsfam-backups' );
		} else {
			$hint = $raw;
		}

		$job['stage']   = 'error';
		$job['error']   = $raw;
		$job['message'] = __( 'Restore stopped: ', 'dadsfam-backups' ) . $hint;
		$this->save_job( $job );
		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( __( 'Restore stopped by a server limit: ', 'dadsfam-backups' ) . $raw, 'error' );
		}
		$this->watchdog_job_id = '';
	}

	/**
	 * Status payload.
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
		);
	}

	/* ----------------------------------------------------------------- */

	/**
	 * PREPARE — read metadata, validate, count entries.
	 */
	private function stage_prepare( $job ) {
		$archiver = new DadsFam_Backups_Archiver();
		$metaRaw  = $archiver->read_entry( $job['archive'], 'dadsfam-backup.json' );
		$meta     = $metaRaw ? json_decode( $metaRaw, true ) : array();

		// Capture source vs. target prefix and URLs so the database import can
		// migrate the backup onto THIS site (different prefix is fully supported).
		if ( ! empty( $job['opts']['database'] ) ) {
			global $wpdb;
			$job['prefix_from'] = isset( $meta['table_prefix'] ) ? (string) $meta['table_prefix'] : '';
			$job['prefix_to']   = (string) $wpdb->prefix;
			$job['to_home']     = home_url();
			$job['to_site']     = site_url();
			$job['from_home']   = isset( $meta['home_url'] ) ? (string) $meta['home_url'] : '';
			$job['from_site']   = isset( $meta['site_url'] ) ? (string) $meta['site_url'] : '';
			$job['db_fixed']    = false;
		}
		$job['backup_php'] = isset( $meta['php_version'] ) ? (string) $meta['php_version'] : '';
		// 1.15.8: made on a different site? Decided whatever parts are restored.
		$job['from_other'] = self::other_site( isset( $meta['home_url'] ) ? (string) $meta['home_url'] : '', home_url() );
		$job['db_tables']  = ( isset( $meta['db_tables'] ) && is_array( $meta['db_tables'] ) ) ? array_values( array_map( 'strval', $meta['db_tables'] ) ) : array();
		$job['db_charset'] = isset( $meta['db_charset'] ) && '' !== $meta['db_charset'] ? (string) $meta['db_charset'] : 'utf8mb4';

		// Count entries (and number of "files/" entries) for progress + copy planning.
		$zip = new ZipArchive();
		if ( true !== $zip->open( $job['archive'] ) ) {
			throw new Exception( __( 'Could not open the backup archive.', 'dadsfam-backups' ) );
		}
		// Check there is room BEFORE anything is unpacked. Running out of disk
		// space midway is one of the ways a file ends up half-written, and a
		// half-written PHP file takes the site down. Far better to refuse to
		// start than to stop somewhere in the middle.
		$needed = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$st = $zip->statIndex( $i );
			if ( is_array( $st ) && isset( $st['size'] ) ) {
				$needed += (int) $st['size'];
			}
		}
		if ( $needed > 0 ) {
			$fs = DadsFam_Backups_Filesystem::instance();
			$fs->ensure_backup_dir(); // The folder has to exist to be measured.
			$free = @disk_free_space( $fs->tmp_dir() );

			// What is actually consumed is the unpacked copy, plus one file at
			// a time while it is moved into place, plus a little headroom.
			// Files copied onto the site replace what is already there, so
			// asking for two full copies would turn away restores that would
			// have finished perfectly well.
			$want = (int) ( $needed * 1.1 ) + 67108864; // +64 MB headroom.
			if ( false !== $free && $free < $want ) {
				$zip->close();
				throw new Exception(
					sprintf(
						/* translators: 1: space needed, 2: space free */
						__( 'Not enough disk space to restore safely: about %1$s is needed and only %2$s is free. Nothing has been changed. Free up space (old backups are a good place to start) and try again.', 'dadsfam-backups' ),
						size_format( $want ),
						size_format( (float) $free )
					)
				);
			}
		}

		$num   = $zip->numFiles;
		$files = 0;
		for ( $i = 0; $i < $num; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( 0 === strpos( $name, 'files/' ) && '/' !== substr( $name, -1 ) ) {
				$files++;
			}
		}
		$zip->close();

		$job['extract_total'] = $num;
		$job['file_total']    = $files;
		$job['stage']         = 'extract';
		$job['progress']      = 5;
		$job['message']       = __( 'Extracting backup…', 'dadsfam-backups' );
		return $job;
	}

	/**
	 * EXTRACT — stream entries to the temp directory (resumable by index).
	 */
	private function stage_extract( $job ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $job['archive'] ) ) {
			throw new Exception( __( 'Could not open the backup archive.', 'dadsfam-backups' ) );
		}

		// A file is only counted once it is fully written, which means an
		// interrupted step retries it. If a single file is too big to finish
		// inside one step it would otherwise be retried forever, so notice that
		// and stop with something the owner can actually act on.
		if ( isset( $job['extract_last_index'] ) && (int) $job['extract_last_index'] === (int) $job['extract_index'] ) {
			$job['extract_stuck'] = isset( $job['extract_stuck'] ) ? (int) $job['extract_stuck'] + 1 : 1;
		} else {
			$job['extract_stuck'] = 0;
		}
		$job['extract_last_index'] = (int) $job['extract_index'];

		// Written out straight away, on purpose. If this request is killed
		// outright - a gateway timeout, the browser giving up - nothing else
		// gets saved, so a marker left until the end of the step would never
		// record the attempt and the same file would be retried forever.
		$this->save_job( $job );

		if ( $job['extract_stuck'] >= 4 ) {
			$stuck_name = $zip->getNameIndex( (int) $job['extract_index'] );
			$zip->close();
			throw new Exception(
				sprintf(
					/* translators: %s: file name inside the backup */
					__( 'Restore stopped: %s is too large to unpack within this server\'s time limit, so it was never finishing. Nothing on your site has been changed. Raise "Seconds per step" in Settings, or ask your host to raise PHP max_execution_time, then run the restore again.', 'dadsfam-backups' ),
					false === $stuck_name ? __( 'a file in the backup', 'dadsfam-backups' ) : $stuck_name
				)
			);
		}

		$total = $job['extract_total'];
		while ( $this->time_left() && $job['extract_index'] < $total ) {
			$i    = $job['extract_index'];
			$name = $zip->getNameIndex( $i );

			// NOTE: the counter is only moved on once a file is completely and
			// verifiably written (at the bottom of this loop). Moving it first
			// meant that if the step ran out of time midway through writing a
			// file, the next step carried on from the FOLLOWING file - leaving a
			// half-written one behind for good. A half-written PHP file is a
			// parse error, which is how a restore could finish and leave the
			// site showing nothing but a critical error.
			if ( false === $name || '' === $name ) {
				$job['extract_index']++;
				continue;
			}
			// Guard against path traversal.
			if ( false !== strpos( $name, '..' ) ) {
				$job['extract_index']++;
				continue;
			}

			$dest = $job['extract'] . '/' . $name;
			if ( '/' === substr( $name, -1 ) ) {
				wp_mkdir_p( $dest );
				$job['extract_index']++;
				continue;
			}
			wp_mkdir_p( dirname( $dest ) );

			$stat     = $zip->statIndex( $i );
			$expected = ( is_array( $stat ) && isset( $stat['size'] ) ) ? (int) $stat['size'] : -1;

			$stream = $zip->getStream( $name );
			if ( ! $stream ) {
				$zip->close();
				throw new Exception(
					sprintf(
						/* translators: %s: file name inside the backup */
						__( 'The backup could not be unpacked: %s could not be read from the archive. Nothing on your site has been changed. The backup file may be damaged or incomplete.', 'dadsfam-backups' ),
						$name
					)
				);
			}

			// Write to a working name first, then move it into place in one go.
			// That way an interrupted step can never leave a partial file where
			// a complete one is expected.
			$part = $dest . '.dfbpart';
			$out  = fopen( $part, 'wb' );
			if ( ! $out ) {
				fclose( $stream );
				$zip->close();
				throw new Exception(
					sprintf(
						/* translators: %s: file name inside the backup */
						__( 'The backup could not be unpacked: could not write %s. Nothing on your site has been changed. Check free disk space and folder permissions.', 'dadsfam-backups' ),
						$name
					)
				);
			}

			$written = 0;
			$broken  = false;
			while ( ! feof( $stream ) ) {
				$buf = fread( $stream, 262144 ); // 256KB chunks.
				if ( false === $buf ) {
					$broken = true;
					break;
				}
				if ( '' === $buf ) {
					continue;
				}
				$put = fwrite( $out, $buf );
				if ( false === $put || $put < strlen( $buf ) ) {
					$broken = true; // Out of disk space, almost always.
					break;
				}
				$written += $put;
			}
			fclose( $out );
			fclose( $stream );

			if ( $broken || ( $expected >= 0 && $written !== $expected ) ) {
				@unlink( $part );
				$zip->close();
				throw new Exception(
					sprintf(
						/* translators: 1: file name, 2: bytes written, 3: bytes expected */
						__( 'The backup could not be unpacked completely: %1$s came out as %2$s bytes instead of %3$s. Nothing on your site has been changed. This usually means the server ran out of disk space, or the backup file is damaged.', 'dadsfam-backups' ),
						$name,
						number_format_i18n( $written ),
						number_format_i18n( $expected )
					)
				);
			}

			if ( ! @rename( $part, $dest ) ) {
				@unlink( $dest );
				if ( ! @rename( $part, $dest ) ) {
					@unlink( $part );
					$zip->close();
					throw new Exception(
						sprintf(
							/* translators: %s: file name inside the backup */
							__( 'The backup could not be unpacked: %s could not be put into place. Nothing on your site has been changed.', 'dadsfam-backups' ),
							$name
						)
					);
				}
			}

			$job['extract_index']++;
		}
		$zip->close();

		if ( $job['extract_index'] >= $total ) {
			$job['stage']     = ! empty( $job['opts']['database'] ) ? 'dbcheck' : 'files';
			$job['progress']  = 50;
			$job['db_size']   = file_exists( $job['extract'] . '/database/db.sql' ) ? filesize( $job['extract'] . '/database/db.sql' ) : 0;
		} else {
			$frac            = $total ? ( $job['extract_index'] / $total ) : 1;
			$job['progress'] = (int) round( 5 + ( $frac * 45 ) );
		}
		$job['message'] = sprintf(
			/* translators: 1: extracted, 2: total */
			__( 'Extracting… %1$s / %2$s items', 'dadsfam-backups' ),
			number_format_i18n( $job['extract_index'] ),
			number_format_i18n( $total )
		);
		return $job;
	}

	/**
	 * DATABASE — import db.sql one statement at a time (resumable by byte offset).
	 */
	private function stage_database( $job ) {
		global $wpdb;
		$sql_file = $job['extract'] . '/database/db.sql';
		if ( ! file_exists( $sql_file ) ) {
			$job['stage'] = 'files';
			return $job;
		}

		// If the backup didn't record which table prefix it used, work it out
		// from the dump itself. Getting this wrong is what leaves a restored
		// site staring at the WordPress installer: the tables land under the
		// old prefix, so WordPress genuinely cannot find its own data.
		if ( '' === (string) $job['prefix_from'] ) {
			$sniffed = $this->detect_dump_prefix( $sql_file );
			if ( '' !== $sniffed ) {
				$job['prefix_from'] = $sniffed;
				$job                = $this->note(
					$job,
					sprintf(
						/* translators: %s: table prefix */
						__( 'Restore: the backup did not record its table prefix, so it was read from the backup itself (%s).', 'dadsfam-backups' ),
						$sniffed
					),
					'info'
				);
			}
		}

		$fh = fopen( $sql_file, 'r' );
		if ( false === $fh ) {
			throw new Exception( __( 'Could not read the database dump.', 'dadsfam-backups' ) );
		}
		fseek( $fh, (int) $job['db_offset'] );

		$buffer      = '';
		$safe_offset = (int) $job['db_offset']; // Position of the last COMPLETED statement.
		$last_save   = microtime( true );
		$migrate     = ! empty( $job['prefix_from'] ) && $job['prefix_from'] !== $job['prefix_to'];
		if ( ! isset( $job['db_errors'] ) ) {
			$job['db_errors'] = 0;
		}
		$wpdb->hide_errors();

		// Force the connection to the charset the dump's data is encoded in
		// (the source site's $wpdb->charset, captured in meta — utf8mb4 for any
		// modern site). Without this, a "SET NAMES utf8" carried in the dump can
		// downgrade the connection to 3-byte utf8mb3 and turn emoji / 4-byte
		// characters into "?" on insert. Re-applied every tick (each tick is a
		// fresh request/connection).
		$charset = isset( $job['db_charset'] ) && '' !== $job['db_charset'] ? $job['db_charset'] : 'utf8mb4';
		if ( preg_match( '/^[a-zA-Z0-9_]+$/', $charset ) ) {
			$wpdb->query( 'SET NAMES ' . esc_sql( $charset ) );
		}

		// The settings and users tables are always finished in the step that
		// starts them (see $whole_tables), whatever the clock says.
		while ( $this->time_left() || $this->holding_whole_table( $job ) ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			$trim = rtrim( $line );

			// Skip comment / blank lines only when not mid-statement.
			if ( '' === $buffer ) {
				$lt = ltrim( $trim );
				if ( '' === $lt || 0 === strpos( $lt, '-- ' ) || '--' === $lt ) {
					$safe_offset = ftell( $fh );
					continue;
				}
			}

			$buffer .= $line;

			if ( ';' === substr( $trim, -1 ) ) {
				$stmt   = trim( $buffer );
				$buffer = '';
				if ( '' !== $stmt ) {
					// Ignore any charset-setting statement carried in the dump —
					// the restore controls the connection charset itself (above),
					// so a stale "SET NAMES utf8" can't corrupt 4-byte characters.
					$probe = ltrim( $stmt, "/*! \t0123456789" );
					if ( 0 === stripos( $probe, 'SET NAMES' ) || 0 === stripos( $probe, 'SET CHARACTER SET' ) ) {
						$safe_offset = ftell( $fh );
						continue;
					}
					if ( $migrate ) {
						$stmt = $this->rewrite_prefix( $stmt, $job['prefix_from'], $job['prefix_to'] );
					}
					$job  = $this->track_table( $job, $stmt );
					$stmt = $this->as_replace( $stmt );
					$ok   = $wpdb->query( $stmt ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- replaying the site's own backup: each statement runs exactly as the backup recorded it.
					if ( false === $ok && '' !== $wpdb->last_error ) {
						$job['db_errors']++;
						if ( $job['db_errors'] <= 10 ) {
							$job = $this->note(
								$job,
								sprintf(
									/* translators: db error */
									__( 'Restore: a statement was skipped (%s).', 'dadsfam-backups' ),
									$wpdb->last_error
								),
								'warning'
							);
						}
					}
					$wpdb->flush(); // Free the result set so long imports stay within memory.
				}
				// We just finished a statement — this is a safe resume point.
				$safe_offset = ftell( $fh );

				// Persist progress periodically so a killed tick resumes from the
				// last completed statement, never mid-statement.
				if ( microtime( true ) - $last_save > 2.0 ) {
					$job['db_offset'] = $safe_offset;
					$this->save_job( $job );
					$last_save = microtime( true );
				}
			}
		}

		// Flush a trailing statement that wasn't ';'-terminated (defensive).
		if ( feof( $fh ) && '' !== trim( $buffer ) ) {
			$stmt = trim( $buffer );
			if ( $migrate ) {
				$stmt = $this->rewrite_prefix( $stmt, $job['prefix_from'], $job['prefix_to'] );
			}
			$wpdb->query( $stmt ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- replaying the site's own backup: each statement runs exactly as the backup recorded it.
			$wpdb->flush();
			$buffer      = '';
			$safe_offset = ftell( $fh );
		}

		// Resume from the last COMPLETED statement, re-reading any partial one.
		$job['db_offset'] = $safe_offset;
		$eof              = feof( $fh ) && '' === $buffer;
		fclose( $fh );

		if ( $eof ) {
			if ( ! empty( $job['db_errors'] ) ) {
				$job = $this->note(
					$job,
					sprintf(
						/* translators: number of skipped statements */
						_n( 'Restore finished the database with %d skipped statement (see warnings above).', 'Restore finished the database with %d skipped statements (see warnings above).', (int) $job['db_errors'], 'dadsfam-backups' ),
						(int) $job['db_errors']
					),
					'warning'
				);
			}
			if ( empty( $job['db_fixed'] ) ) {
				$job             = $this->db_fixups( $job );
				$job['db_fixed'] = true;
			}
			$job['stage']    = 'dburls';
			$job['progress'] = 80;
		} else {
			$frac            = $job['db_size'] ? ( $job['db_offset'] / $job['db_size'] ) : 1;
			$job['progress'] = (int) round( 50 + ( $frac * 30 ) );
		}
		$job['message'] = __( 'Restoring database…', 'dadsfam-backups' );
		return $job;
	}

	/**
	 * Work out the table prefix a dump was written with.
	 *
	 * Reads only the opening portion of the file and looks for one of the
	 * tables every WordPress site has. Used when a backup carries no prefix of
	 * its own, so the restore can still land the data where this site expects
	 * it rather than under a prefix WordPress will never look for.
	 *
	 * @param string $sql_file Path to the dump.
	 * @return string Prefix, or an empty string if it could not be determined.
	 */
	private function detect_dump_prefix( $sql_file ) {
		$fh = @fopen( $sql_file, 'r' );
		if ( false === $fh ) {
			return '';
		}
		$head = (string) fread( $fh, 512000 );
		fclose( $fh );

		// options/users/posts exist on every install, single or multisite.
		foreach ( array( 'options', 'users', 'posts' ) as $core ) {
			if ( preg_match( '/CREATE TABLE `([A-Za-z0-9_]*?)' . $core . '`/i', $head, $m ) ) {
				return (string) $m[1];
			}
		}
		return '';
	}

	/**
	 * Rewrite the table prefix in a single SQL statement, only at the table-name
	 * position (right after a table keyword) so row data is never touched.
	 *
	 * @param string $stmt SQL statement.
	 * @param string $from Source prefix.
	 * @param string $to   Target prefix.
	 * @return string
	 */
	private function rewrite_prefix( $stmt, $from, $to ) {
		$pattern = '/((?:CREATE TABLE|DROP TABLE IF EXISTS|DROP TABLE|INSERT INTO|REPLACE INTO|ALTER TABLE|LOCK TABLES)\s+`)' . preg_quote( $from, '/' ) . '/i';
		$out     = preg_replace_callback(
			$pattern,
			function ( $m ) use ( $to ) {
				return $m[1] . $to;
			},
			$stmt
		);
		return ( null === $out ) ? $stmt : $out;
	}

	/**
	 * After the database import, make the restored data usable on THIS site:
	 * remap prefix-dependent keys (so roles/capabilities survive a prefix change)
	 * and point the site URLs at this install so it loads here.
	 *
	 * @param array $job Job.
	 */
	private function db_fixups( $job ) {
		global $wpdb;
		$to   = isset( $job['prefix_to'] ) ? (string) $job['prefix_to'] : $wpdb->prefix;
		$from = isset( $job['prefix_from'] ) ? (string) $job['prefix_from'] : '';

		// Both have normally run already, straight after their own table went
		// in (see table_done()). Running them again here is harmless and
		// covers a backup whose dump did not include one of those tables.
		$job                   = $this->fix_options( $job );
		$job                   = $this->fix_usermeta( $job );
		$job['fixed_options']  = 1;
		$job['fixed_usermeta'] = 1;
		wp_cache_flush();

		$note = ( '' !== $from && $from !== $to )
			? sprintf(
				/* translators: 1: source prefix, 2: target prefix */
				__( 'Database migrated: table prefix %1$s → %2$s, roles remapped, site URLs reset for this site.', 'dadsfam-backups' ),
				$from,
				$to
			)
			: __( 'Database restored; site URLs reset for this site.', 'dadsfam-backups' );
		return $this->note( $job, $note, 'info' );
	}

	/**
	 * Note which table the dump has moved on to, and finish off the one it left.
	 *
	 * @param array  $job  Job.
	 * @param string $stmt Statement about to run (prefix already rewritten).
	 * @return array Job.
	 */
	private function track_table( $job, $stmt ) {
		if ( ! preg_match( '/^(?:DROP TABLE(?: IF EXISTS)?|CREATE TABLE(?: IF NOT EXISTS)?)\s+`([^`]+)`/i', $stmt, $m ) ) {
			return $job;
		}
		$table = (string) $m[1];
		$prev  = isset( $job['cur_table'] ) ? (string) $job['cur_table'] : '';
		if ( $table === $prev ) {
			return $job;
		}
		$job              = $this->table_done( $job, $prev );
		$job['cur_table'] = $table;
		if ( $this->holding_whole_table( $job ) && function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- this table is finished in one go (see $whole_tables).
		}
		return $job;
	}

	/**
	 * Is the dump in the middle of a table that must go in whole?
	 *
	 * @param array $job Job.
	 * @return bool
	 */
	private function holding_whole_table( $job ) {
		$cur = isset( $job['cur_table'] ) ? (string) $job['cur_table'] : '';
		$to  = isset( $job['prefix_to'] ) ? (string) $job['prefix_to'] : '';
		if ( '' === $cur || '' === $to || 0 !== strpos( $cur, $to ) ) {
			return false;
		}
		return in_array( substr( $cur, strlen( $to ) ), self::$whole_tables, true );
	}

	/**
	 * A table has just gone in: make it usable on this site straight away,
	 * so the site is never left unusable between two steps.
	 *
	 * @param array  $job   Job.
	 * @param string $table Finished table ('' for none).
	 * @return array Job.
	 */
	private function table_done( $job, $table ) {
		$to = isset( $job['prefix_to'] ) ? (string) $job['prefix_to'] : '';
		if ( '' === $table || '' === $to ) {
			return $job;
		}
		if ( $to . 'options' === $table && empty( $job['fixed_options'] ) ) {
			$job                  = $this->fix_options( $job );
			$job['fixed_options'] = 1;
		} elseif ( $to . 'usermeta' === $table && empty( $job['fixed_usermeta'] ) ) {
			$job                   = $this->fix_usermeta( $job );
			$job['fixed_usermeta'] = 1;
		}
		return $job;
	}

	/**
	 * Make the restored settings work on THIS site.
	 *
	 * Renames the one core setting keyed on the table prefix (user roles),
	 * points the site address here, keeps this plugin switched on so it can
	 * finish the job, and clears in-progress markers the snapshot carried.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private function fix_options( $job ) {
		global $wpdb;
		$to   = isset( $job['prefix_to'] ) ? (string) $job['prefix_to'] : $wpdb->prefix;
		$from = isset( $job['prefix_from'] ) ? (string) $job['prefix_from'] : '';
		$opt  = esc_sql( $to . 'options' );

		if ( '' !== $from && $from !== $to ) {
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM `{$opt}` WHERE option_name LIKE %s", $wpdb->esc_like( $from ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- restoring: the table was just written with direct SQL; its name comes from $wpdb.
			foreach ( (array) $names as $name ) {
				$rest = substr( (string) $name, strlen( $from ) );
				// From a wp_ site, only user_roles is really keyed on the
				// prefix. WordPress also has settings that simply begin with
				// "wp_" (the privacy policy page, among others) which must
				// keep their names.
				if ( 'wp_' === $from && 'user_roles' !== $rest ) {
					continue;
				}
				// A stale copy under the new name would block the rename.
				$wpdb->delete( $opt, array( 'option_name' => $to . $rest ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
				$wpdb->update( $opt, array( 'option_name' => $to . $rest ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			}
		}

		// Point home / siteurl at this site so it loads here instead of
		// redirecting to the source site.
		if ( ! empty( $job['to_home'] ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE `{$opt}` SET option_value = %s WHERE option_name = 'home'", $job['to_home'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
		}
		if ( ! empty( $job['to_site'] ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE `{$opt}` SET option_value = %s WHERE option_name = 'siteurl'", $job['to_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
		}

		// Keep this plugin switched on: the rest of the restore runs through
		// it, and a backup converted from another tool may not list it.
		$self   = plugin_basename( DADSFAM_BACKUPS_FILE );
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$opt}` WHERE option_name = %s", 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
		$list   = is_string( $active ) ? maybe_unserialize( $active ) : false;
		if ( is_array( $list ) && ! in_array( $self, $list, true ) ) {
			$list[] = $self;
			$wpdb->update( $opt, array( 'option_value' => maybe_serialize( array_values( $list ) ) ), array( 'option_name' => 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		}

		// A backup dumps the options table while it is still running, so the
		// snapshot holds this plugin's own "backup in progress" marker — and
		// possibly an old restore record. Neither may survive into this site.
		$marker = defined( 'DADSFAM_BACKUPS_OPT_JOB' ) ? DADSFAM_BACKUPS_OPT_JOB : 'dadsfam_backups_active_job';
		$wpdb->delete( $opt, array( 'option_name' => $marker ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		// The same snapshot holds the lock that backup was working under
		// (2.0.0). It belongs to a step that finished long ago; left in place
		// it would make the next backup wait out its 45 seconds for nobody.
		$wpdb->delete( $opt, array( 'option_name' => 'dadsfam_backups_tick_lock' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$wpdb->delete( $opt, array( 'option_name' => 'dadsfam_backups_start_lock' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$wpdb->delete( $opt, array( 'option_name' => self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the file holds the live record.

		wp_cache_flush();
		return $job;
	}

	/**
	 * Rename the per-user settings keyed on the table prefix (capabilities,
	 * user level and the like), so everyone keeps their role.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 */
	private function fix_usermeta( $job ) {
		global $wpdb;
		$to   = isset( $job['prefix_to'] ) ? (string) $job['prefix_to'] : $wpdb->prefix;
		$from = isset( $job['prefix_from'] ) ? (string) $job['prefix_from'] : '';
		if ( '' === $from || $from === $to ) {
			return $job;
		}
		$um = esc_sql( $to . 'usermeta' );
		// Stale copies under the new prefix, for people who also carry the
		// old one, would sit beside the real value after the rename.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restoring: the table was just written with direct SQL.
			$wpdb->prepare(
				"DELETE t FROM `{$um}` t JOIN `{$um}` s ON s.user_id = t.user_id AND s.meta_key = CONCAT(%s, SUBSTRING(t.meta_key, %d)) WHERE t.meta_key LIKE %s AND s.meta_key LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb.
				$from,
				strlen( $to ) + 1,
				$wpdb->esc_like( $to ) . '%',
				$wpdb->esc_like( $from ) . '%'
			)
		);
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			$wpdb->prepare(
				"UPDATE `{$um}` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb.
				$to,
				strlen( $from ) + 1,
				$wpdb->esc_like( $from ) . '%'
			)
		);
		wp_cache_flush();
		return $job;
	}

	/**
	 * Let a restored row win over anything written in the moment since its
	 * table was re-created: without this, one clashing row (a visitor's
	 * request saving a setting at just the wrong time) made the whole
	 * hundred-row statement fail, and those hundred rows were lost.
	 *
	 * @param string $stmt Statement.
	 * @return string
	 */
	private function as_replace( $stmt ) {
		if ( 0 === strncasecmp( $stmt, 'INSERT INTO ', 12 ) ) {
			return 'REPLACE INTO ' . substr( $stmt, 12 );
		}
		return $stmt;
	}

	/**
	 * DBCHECK — read the whole database file before anything is replaced.
	 *
	 * A backup made before 1.15.7 on a site whose database took more than one
	 * step to copy can be missing part of its database (see the engine).
	 * Restoring one would drop and never re-create the tables it lacks. So
	 * the file is read end to end first: rows for a table the file never
	 * creates, a table the backup says it holds but the file lacks, or a file
	 * that stops short — any of these stops the restore here, with nothing
	 * changed. Only this plugin's own dumps are checked; their shape is known.
	 *
	 * @param array $job Job.
	 * @return array Job.
	 * @throws Exception When the database in the backup is not whole.
	 */
	private function stage_dbcheck( $job ) {
		$sql_file = $job['extract'] . '/database/db.sql';
		if ( ! file_exists( $sql_file ) ) {
			$job['stage'] = 'database';
			return $job;
		}
		$chk = ( isset( $job['chk'] ) && is_array( $job['chk'] ) ) ? $job['chk'] : array(
			'off'  => 0,
			'ours' => null,
			'made' => array(),
			'last' => '',
		);
		$fh  = fopen( $sql_file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large local file.
		if ( false === $fh ) {
			throw new Exception( __( 'Could not read the database dump.', 'dadsfam-backups' ) );
		}
		if ( null === $chk['ours'] ) {
			$chk['ours'] = ( 0 === strpos( (string) fgets( $fh ), '-- DadsFam Backups SQL dump' ) );
		}
		if ( ! $chk['ours'] ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
			unset( $job['chk'] );
			$job['stage'] = 'database';
			return $job;
		}
		fseek( $fh, (int) $chk['off'] );
		$orphan = '';
		while ( $this->time_left() ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			if ( preg_match( '/^CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/', $line, $m ) ) {
				$chk['made'][ $m[1] ] = 1;
			} elseif ( preg_match( '/^(?:INSERT|REPLACE) INTO `([^`]+)`/', $line, $m ) && ! isset( $chk['made'][ $m[1] ] ) ) {
				$orphan = $m[1];
				break;
			}
			$t = rtrim( $line );
			if ( '' !== $t ) {
				$chk['last'] = substr( $t, -40 );
			}
		}
		$eof        = feof( $fh );
		$chk['off'] = ftell( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.

		$problem = '';
		if ( '' !== $orphan ) {
			/* translators: %s: database table name */
			$problem = sprintf( __( 'it holds rows for the table %s but not the table itself', 'dadsfam-backups' ), $orphan );
		} elseif ( $eof ) {
			$missing = array_diff( isset( $job['db_tables'] ) ? (array) $job['db_tables'] : array(), array_keys( $chk['made'] ) );
			if ( 'SET FOREIGN_KEY_CHECKS=1;' !== $chk['last'] ) {
				$problem = __( 'it stops before the end', 'dadsfam-backups' );
			} elseif ( ! empty( $missing ) ) {
				/* translators: %s: comma-separated table names */
				$problem = sprintf( __( 'these tables are missing from it: %s', 'dadsfam-backups' ), implode( ', ', array_slice( $missing, 0, 8 ) ) );
			}
		}
		if ( '' !== $problem ) {
			throw new Exception(
				sprintf(
					/* translators: %s: what is wrong with the database in the backup */
					__( 'The database in this backup is incomplete (%s), so nothing was restored and nothing on your site has been changed. Backups of bigger sites made before version 1.15.7 can be like this. Choose a newer backup, or make a new one on the site it came from, and try again.', 'dadsfam-backups' ),
					$problem
				)
			);
		}

		if ( $eof ) {
			unset( $job['chk'] );
			$job['stage']   = 'database';
			$job['message'] = __( 'Restoring database…', 'dadsfam-backups' );
		} else {
			$job['chk']     = $chk;
			$job['message'] = __( 'Checking the database in the backup…', 'dadsfam-backups' );
		}
		$job['progress'] = 50;
		return $job;
	}

	/**
	 * DB URLS — rewrite the source site's URLs to this site's URLs across all
	 * tables, safely handling serialized data. Resumable by table + row offset.
	 */
	private function stage_db_urls( $job ) {
		global $wpdb;

		// Rewriting is optional. When it is switched off the database is left
		// exactly as it was dumped, still referring to the old address. The
		// home/siteurl pair is NOT part of this — db_fixups() always points
		// those at this install, because without that WordPress would redirect
		// every request to the source site and lock you out of your own copy.
		if ( empty( $job['opts']['rewrite_urls'] ) ) {
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log(
					__( 'Web addresses left as they were, at your request. The database still refers to the site this backup came from; only the site address itself was pointed here so you can reach this copy.', 'dadsfam-backups' ),
					'info'
				);
			}
			$job['stage']    = 'files';
			$job['progress'] = 88;
			$job['message']  = __( 'Skipping address rewrite…', 'dadsfam-backups' );
			return $job;
		}

		// Build the search/replace pairs and table list once.
		if ( ! isset( $job['sr_pairs'] ) ) {
			$pairs = array();
			$add   = function ( $from, $to ) use ( &$pairs ) {
				$from = untrailingslashit( (string) $from );
				$to   = untrailingslashit( (string) $to );
				if ( '' !== $from && $from !== $to ) {
					$pairs[ $from ] = $to;
					// JSON / escaped-slash variant (e.g. http:\/\/site).
					$ef = str_replace( '/', '\\/', $from );
					$et = str_replace( '/', '\\/', $to );
					if ( $ef !== $from ) {
						$pairs[ $ef ] = $et;
					}
				}
			};
			$add( isset( $job['from_home'] ) ? $job['from_home'] : '', isset( $job['to_home'] ) ? $job['to_home'] : '' );
			$add( isset( $job['from_site'] ) ? $job['from_site'] : '', isset( $job['to_site'] ) ? $job['to_site'] : '' );

			// Also rewrite the bare scheme+host (origin) and protocol-relative
			// host. This catches subdirectory installs and any content that
			// hardcodes the domain (e.g. http://old.com/wp-content/...). These
			// are added AFTER the full URLs above so the more specific paths are
			// replaced first and the bare host only mops up what's left.
			$origin = function ( $url ) {
				$p = wp_parse_url( (string) $url );
				if ( empty( $p['host'] ) ) {
					return '';
				}
				$scheme = ! empty( $p['scheme'] ) ? $p['scheme'] : 'http';
				$o      = $scheme . '://' . $p['host'];
				if ( ! empty( $p['port'] ) ) {
					$o .= ':' . $p['port'];
				}
				return $o;
			};
			$host_only = function ( $url ) {
				$p = wp_parse_url( (string) $url );
				if ( empty( $p['host'] ) ) {
					return '';
				}
				$h = $p['host'];
				if ( ! empty( $p['port'] ) ) {
					$h .= ':' . $p['port'];
				}
				return $h;
			};
			$from_origin = $origin( isset( $job['from_home'] ) ? $job['from_home'] : '' );
			$to_origin   = $origin( isset( $job['to_home'] ) ? $job['to_home'] : '' );
			$add( $from_origin, $to_origin );

			// Protocol-relative (//host) — runs last so it only affects refs the
			// scheme+host pass didn't already convert (e.g. https or //host).
			$fh = $host_only( isset( $job['from_home'] ) ? $job['from_home'] : '' );
			$th = $host_only( isset( $job['to_home'] ) ? $job['to_home'] : '' );
			if ( '' !== $fh && '' !== $th && $fh !== $th ) {
				$pairs[ '//' . $fh ] = '//' . $th;
				$pairs[ str_replace( '/', '\\/', '//' . $fh ) ] = str_replace( '/', '\\/', '//' . $th );
			}

			$job['sr_pairs'] = $pairs;
			if ( empty( $pairs ) ) {
				$job['stage']    = 'files';
				$job['progress'] = 82;
				return $job;
			}

			$like             = $wpdb->esc_like( $job['prefix_to'] ) . '%';
			$tables           = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
			$job['sr_tables'] = array_values( (array) $tables );
			$job['sr_ti']     = 0;
			$job['sr_offset'] = 0;
		}

		if ( empty( $job['sr_pairs'] ) ) {
			$job['stage'] = 'files';
			return $job;
		}

		$search = array_keys( $job['sr_pairs'] );
		$replace = array_values( $job['sr_pairs'] );
		$tables = $job['sr_tables'];
		$count  = count( $tables );
		$batch  = 200;

		while ( $this->time_left() && $job['sr_ti'] < $count ) {
			$table = esc_sql( $tables[ $job['sr_ti'] ] );
			$pk    = $this->primary_key( $table );
			if ( '' === $pk ) {
				// No single-column primary key (e.g. term_relationships) — its
				// columns hold no URLs, so it's safe to skip.
				$job['sr_ti']++;
				$job['sr_offset'] = 0;
				continue;
			}

			$rows = $wpdb->get_results( "SELECT * FROM `{$table}` LIMIT " . (int) $job['sr_offset'] . ', ' . (int) $batch, ARRAY_A );
			if ( empty( $rows ) ) {
				$job['sr_ti']++;
				$job['sr_offset'] = 0;
				continue;
			}

			foreach ( $rows as $row ) {
				if ( ! isset( $row[ $pk ] ) ) {
					continue;
				}
				$changed = array();
				foreach ( $row as $col => $val ) {
					if ( $col === $pk || ! is_string( $val ) || '' === $val ) {
						continue;
					}
					$hit = false;
					foreach ( $search as $s ) {
						if ( false !== strpos( $val, $s ) ) {
							$hit = true;
							break;
						}
					}
					if ( ! $hit ) {
						continue;
					}
					$newval = $this->deep_replace( $search, $replace, $val );
					if ( $newval !== $val ) {
						$changed[ $col ] = $newval;
					}
				}
				if ( ! empty( $changed ) ) {
					$wpdb->update( $table, $changed, array( $pk => $row[ $pk ] ) );
				}
			}

			$got               = count( $rows );
			$job['sr_offset'] += $got;
			if ( $got < $batch ) {
				$job['sr_ti']++;
				$job['sr_offset'] = 0;
			}
			$this->save_job( $job ); // Each batch is a clean resume point.
		}

		if ( $job['sr_ti'] >= $count ) {
			$job['stage']    = 'files';
			$job['progress'] = 82;
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log( __( 'Rewrote all site URLs throughout the database for this site.', 'dadsfam-backups' ), 'info' );
			}
		} else {
			$job['progress'] = 81;
		}
		$job['message'] = __( 'Updating links and URLs…', 'dadsfam-backups' );
		return $job;
	}

	/**
	 * Single-column primary key for a table, or '' if none/composite.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	private function primary_key( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( 'SHOW KEYS FROM `' . esc_sql( $table ) . "` WHERE Key_name = 'PRIMARY'", ARRAY_A );
		if ( is_array( $keys ) && 1 === count( $keys ) && isset( $keys[0]['Column_name'] ) ) {
			return (string) $keys[0]['Column_name'];
		}
		return '';
	}

	/**
	 * Serialization-safe search/replace. Recurses arrays and plain objects and
	 * re-serializes (so PHP string lengths stay correct); custom/incomplete
	 * class objects are left untouched to avoid corrupting them.
	 *
	 * @param array $search  Needles.
	 * @param array $replace Replacements.
	 * @param mixed $data    Value.
	 * @return mixed
	 */
	private function deep_replace( $search, $replace, $data ) {
		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[ $k ] = $this->deep_replace( $search, $replace, $v );
			}
			return $out;
		}
		if ( is_object( $data ) ) {
			if ( $data instanceof __PHP_Incomplete_Class ) {
				return $data;
			}
			if ( $data instanceof stdClass ) {
				$out = new stdClass();
				foreach ( get_object_vars( $data ) as $k => $v ) {
					$out->$k = $this->deep_replace( $search, $replace, $v );
				}
				return $out;
			}
			return $data; // Unknown class — don't risk it.
		}
		if ( is_string( $data ) && '' !== $data ) {
			$unser = @unserialize( $data ); // phpcs:ignore
			if ( false !== $unser || 'b:0;' === $data ) {
				$reser = @serialize( $this->deep_replace( $search, $replace, $unser ) );
				return is_string( $reser ) ? $reser : $data;
			}
			return str_replace( $search, $replace, $data );
		}
		return $data;
	}

	/**
	 * FILES — copy extracted files/* back over the WordPress root.
	 */
	/**
	 * Classify an ABSPATH-relative path into a file component.
	 *
	 * @param string $rel Path relative to ABSPATH (any slashes).
	 * @return string One of plugins|themes|uploads|content|core.
	 */
	/**
	 * Files that must never be copied in from a backup.
	 *
	 * These are the files that break a site the moment they land, which is why
	 * a restore could previously finish "successfully" and still leave a white
	 * screen that only a WordPress reinstall would clear:
	 *
	 * - Drop-ins (object-cache.php, advanced-cache.php, db.php, sunrise.php and
	 *   friends) are loaded by WordPress on EVERY request, before plugins and
	 *   before the admin. One belonging to a caching plugin that isn't present
	 *   on this site - or to a Redis/Memcached service this server doesn't have
	 *   - is an instant fatal error with no way into wp-admin to undo it.
	 * - Server config files (.htaccess, web.config, .user.ini) belong to the
	 *   machine, not the site. One from another host commonly means a blank
	 *   500 error. WordPress rebuilds .htaccess from your permalink settings.
	 * - This plugin's own folder must not be swapped underneath a restore that
	 *   is still running, or the next step loads different code than the one
	 *   that started.
	 *
	 * @param string $rel Path relative to the WordPress root.
	 * @return string|false Reason it was skipped, or false to allow the copy.
	 */
	public function risky_rel( $rel ) {
		$rel  = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
		$base = basename( $rel );

		// Drop-ins: only the ones sitting directly inside wp-content.
		$dropins = array(
			'object-cache.php',
			'advanced-cache.php',
			'db.php',
			'db-error.php',
			'sunrise.php',
			'maintenance.php',
			'fatal-error-handler.php',
			'php-error.php',
			'install.php',
		);
		if ( 'wp-content/' . $base === $rel && in_array( $base, $dropins, true ) ) {
			return __( 'drop-in loaded on every request', 'dadsfam-backups' );
		}

		// Server configuration, wherever it appears.
		$server_files = array( '.htaccess', 'web.config', '.user.ini', 'php.ini', '.htpasswd' );
		if ( in_array( $base, $server_files, true ) ) {
			return __( 'server configuration file', 'dadsfam-backups' );
		}

		// Only THIS plugin is held back - it is the code running the restore, and
		// swapping it underneath a job still in progress means the next step
		// loads different code than the one that started. The PRO add-on is a
		// separate plugin that does not run the restore, so it is copied across
		// like anything else; holding it back only meant a cloned site arrived
		// without it.
		$self = defined( 'DADSFAM_BACKUPS_SLUG' ) ? DADSFAM_BACKUPS_SLUG : 'dadsfam-backups';
		if ( 'wp-content/plugins/' . $self === $rel || 0 === strpos( $rel, 'wp-content/plugins/' . $self . '/' ) ) {
			return __( 'the backup plugin itself, which is running this restore', 'dadsfam-backups' );
		}

		return false;
	}

	private function component_for_rel( $rel ) {
		$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
		if ( 'wp-content/plugins' === $rel || 0 === strpos( $rel, 'wp-content/plugins/' ) ) {
			return 'plugins';
		}
		if ( 'wp-content/themes' === $rel || 0 === strpos( $rel, 'wp-content/themes/' ) ) {
			return 'themes';
		}
		if ( 'wp-content/uploads' === $rel || 0 === strpos( $rel, 'wp-content/uploads/' ) ) {
			return 'uploads';
		}
		if ( 'wp-content' === $rel || 0 === strpos( $rel, 'wp-content/' ) ) {
			return 'content';
		}
		return 'core';
	}

	private function stage_files( $job ) {
		if ( empty( $job['opts']['files'] ) ) {
			$job['stage'] = 'cleanup';
			return $job;
		}

		$src_root = $job['extract'] . '/files';
		if ( ! is_dir( $src_root ) ) {
			$job['stage'] = 'cleanup';
			return $job;
		}

		// A restore that was already running when the plugin was updated will
		// not have these, so never assume they are there.
		if ( ! isset( $job['skipped'] ) || ! is_array( $job['skipped'] ) ) {
			$job['skipped'] = array();
		}
		if ( ! isset( $job['copy_failed'] ) || ! is_array( $job['copy_failed'] ) ) {
			$job['copy_failed'] = array();
		}

		// Initialise the copy queue once.
		if ( empty( $job['copy_queue'] ) && 0 === (int) $job['copied'] ) {
			$job['copy_queue'] = array( $src_root );
		}

		$overwrite_config = ! empty( $job['opts']['overwrite_config'] );

		// wp-config.php from ANOTHER site holds that site's database login, so
		// copying it would quietly point this site at the other site's live
		// database. Only a site's own backup may put its wp-config.php back.
		if ( $overwrite_config && ! empty( $job['from_other'] ) ) {
			$overwrite_config = false;
			if ( empty( $job['config_kept'] ) ) {
				$job['config_kept'] = 1;
				DadsFam_Backups_Logger::log( __( 'Restore: wp-config.php was left as it is. This backup came from another site, and its wp-config.php holds that site\'s database login.', 'dadsfam-backups' ), 'info' );
			}
		}

		// Only restore the file components the user selected.
		$want = array(
			'plugins' => ! empty( $job['opts']['plugins'] ),
			'themes'  => ! empty( $job['opts']['themes'] ),
			'uploads' => ! empty( $job['opts']['uploads'] ),
			'content' => ! empty( $job['opts']['content'] ),
			'core'    => ! empty( $job['opts']['core'] ),
		);

		// Never overwrite this site's own backup library / working folder.
		$backup_rel = '';
		if ( class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			$bdir = DadsFam_Backups_Paths::normalize( DadsFam_Backups_Filesystem::instance()->dir() );
			$root = DadsFam_Backups_Paths::site_root();
			if ( 0 === strpos( $bdir, $root ) ) {
				$backup_rel = trim( substr( $bdir, strlen( $root ) ), '/' );
			}
		}

		// Resumable WITHIN a folder, and the clock is checked for every single
		// file. Previously the time budget was only checked between folders, so
		// one folder holding thousands of files - any uploads month - was worked
		// through in a single step. That runs straight past the server's time
		// limit, the step is killed before anything can be written down, and the
		// next attempt starts that same folder again from the beginning. The
		// restore could never get past it, which is what "Restore stalled" was
		// reporting.
		if ( ! isset( $job['copy_dir'] ) ) {
			$job['copy_dir'] = '';
		}
		if ( ! isset( $job['copy_pos'] ) ) {
			$job['copy_pos'] = 0;
		}

		// Record the attempt before doing the work, so a step that is cut off
		// without warning still leaves evidence that it tried.
		$sig = $job['copy_dir'] . '#' . $job['copy_pos'];
		if ( isset( $job['copy_sig'] ) && $job['copy_sig'] === $sig ) {
			$job['copy_stuck'] = isset( $job['copy_stuck'] ) ? (int) $job['copy_stuck'] + 1 : 1;
		} else {
			$job['copy_stuck'] = 0;
		}
		$job['copy_sig'] = $sig;
		$this->save_job( $job );

		if ( $job['copy_stuck'] >= 4 ) {
			throw new Exception(
				__( 'Restore stopped: a single file is too large to copy within this server\'s time limit, so the restore was not getting any further. Raise "Seconds per step" in Settings, or ask your host to raise PHP max_execution_time, then run the restore again.', 'dadsfam-backups' )
			);
		}

		while ( $this->time_left() ) {
			// Take the next folder when the current one is finished.
			if ( '' === $job['copy_dir'] ) {
				if ( empty( $job['copy_queue'] ) ) {
					break;
				}
				$job['copy_dir'] = (string) array_pop( $job['copy_queue'] );
				$job['copy_pos'] = 0;
			}

			$dir   = $job['copy_dir'];
			$items = @scandir( $dir ); // Alphabetical, so the position is stable.
			if ( false === $items ) {
				$job['copy_dir'] = '';
				continue;
			}

			$count = count( $items );
			while ( $job['copy_pos'] < $count ) {
				if ( ! $this->time_left() ) {
					break 2; // Stop cleanly; this exact spot is saved.
				}
				$item = $items[ $job['copy_pos'] ];
				$job['copy_pos']++;

				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$full = $dir . '/' . $item;
				$rel  = ltrim( substr( $full, strlen( $src_root ) ), '/' );
				$dest = DadsFam_Backups_Paths::site_root() . $rel;

				// Skip the live backup folder so a restore never wipes your backups.
				if ( ( '' !== $backup_rel && ( $rel === $backup_rel || 0 === strpos( $rel, $backup_rel . '/' ) ) ) || 0 === strpos( $rel . '/', 'wp-content/uploads/dadsfam-backups/' ) ) {
					continue;
				}

				if ( is_dir( $full ) ) {
					// Prune whole component subtrees that weren't selected.
					$comp = $this->component_for_rel( $rel );
					if ( in_array( $comp, array( 'plugins', 'themes', 'uploads' ), true ) && empty( $want[ $comp ] ) ) {
						continue;
					}
					$why = $this->risky_rel( $rel );
					if ( false !== $why ) {
						$job['skipped'][ $rel ] = $why;
						continue;
					}
					$job['copy_queue'][] = $full;
				} elseif ( is_file( $full ) ) {
					if ( ! $overwrite_config && 'wp-config.php' === $rel ) {
						continue; // Never clobber config by default.
					}
					$comp = $this->component_for_rel( $rel );
					if ( empty( $want[ $comp ] ) ) {
						continue; // Component not selected for restore.
					}
					$why = $this->risky_rel( $rel );
					if ( false !== $why ) {
						// Bounded: the job record is saved on every step, so a
						// site with hundreds of these must not grow it forever.
						if ( count( $job['skipped'] ) < 200 ) {
							$job['skipped'][ $rel ] = $why;
						}
						continue; // Would break the site the moment it landed.
					}
					// Leftover working files from an interrupted unpack are never
					// copied into the live site.
					if ( '.dfbpart' === substr( $rel, -8 ) || '.dfbnew' === substr( $rel, -7 ) ) {
						continue;
					}

					wp_mkdir_p( dirname( $dest ) );

					// Copy beside the target, check it arrived whole, and only
					// then move it into place. Copying straight over the live
					// file means an interrupted step can leave that file
					// half-written - and a half-written PHP file takes the whole
					// site down.
					$expected = (int) @filesize( $full );
					$staged   = $dest . '.dfbnew';
					if ( @copy( $full, $staged ) ) {
						clearstatcache( true, $staged );
						if ( (int) @filesize( $staged ) === $expected ) {
							// Move it into place in one go. If that cannot be
							// done, the file already on the site is left exactly
							// as it was and the failure is reported - deleting it
							// first to "make room" risks losing it altogether.
							if ( ! @rename( $staged, $dest ) ) {
								@unlink( $staged );
								$job['copy_failed'][ $rel ] = 1;
							}
						} else {
							@unlink( $staged );
							$job['copy_failed'][ $rel ] = 1;
						}
					} else {
						$job['copy_failed'][ $rel ] = 1;
					}
					$job['copied']++;
				}
			}

			// Folder finished — pick up the next one.
			$job['copy_dir'] = '';
			$job['copy_pos'] = 0;
		}

		if ( empty( $job['copy_queue'] ) && '' === $job['copy_dir'] ) {
			$job['stage']    = 'cleanup';
			$job['progress'] = 98;
		} else {
			$ft              = max( 1, (int) $job['file_total'] );
			$frac            = min( 1, $job['copied'] / $ft );
			$job['progress'] = (int) round( 80 + ( $frac * 18 ) );
		}
		$job['message'] = sprintf(
			/* translators: 1: copied, 2: total */
			__( 'Restoring files… %1$s / %2$s', 'dadsfam-backups' ),
			number_format_i18n( $job['copied'] ),
			number_format_i18n( $job['file_total'] )
		);
		return $job;
	}

	/**
	 * CLEANUP — remove temp files and flush caches.
	 */
	private function stage_cleanup( $job ) {
		DadsFam_Backups_Filesystem::instance()->rrmdir( $job['extract'] );

		// Clear the cache FIRST. The database was written with direct SQL, which
		// WordPress's own option cache knows nothing about - so without this,
		// the checks below would be reading the settings from before the
		// restore and would draw the wrong conclusions entirely.
		wp_cache_flush();

		$this->make_site_bootable( $job );

		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}

		$this->post_restore_report( $job );

		// Visitors must see the restored site, not pages the cache saved from
		// before it — after a move, that would be the old site.
		$this->purge_page_caches();

		$job['stage']    = 'complete';
		$job['progress'] = 100;
		$job['message']  = __( 'Restore complete. Please review your site.', 'dadsfam-backups' );
		DadsFam_Backups_Logger::log( $job['message'], 'success' );

		/**
		 * Fires after a successful restore.
		 *
		 * @param array $job Restore job.
		 */
		do_action( 'dadsfam_backups_restore_complete', $job );
		return $job;
	}

	/**
	 * Was a backup made on a different site from this one?
	 *
	 * Compares address and folder, ignoring http/https and a leading "www.",
	 * so a site's own backup still counts as its own after those change.
	 *
	 * @param string $from The backup's home address ('' when not recorded).
	 * @param string $to   This site's home address.
	 * @return bool False when the backup does not say where it came from.
	 */
	private static function other_site( $from, $to ) {
		if ( '' === $from || '' === $to ) {
			return false;
		}
		$key = function ( $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$host = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : $host;
			$port = (string) wp_parse_url( $url, PHP_URL_PORT );
			return $host . ( '' !== $port ? ':' . $port : '' ) . untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		};
		return $key( $from ) !== $key( $to );
	}

	/**
	 * Clear page caches (DadsFam Cache first, then other common ones).
	 */
	private function purge_page_caches() {
		$done = array();
		if ( class_exists( 'DadsFam_Cache_Manager' ) ) {
			if ( method_exists( 'DadsFam_Cache_Manager', 'purge_everything' ) ) {
				DadsFam_Cache_Manager::purge_everything();
				$done[] = 'DadsFam Cache';
			} elseif ( method_exists( 'DadsFam_Cache_Manager', 'purge_all' ) ) {
				DadsFam_Cache_Manager::purge_all();
				$done[] = 'DadsFam Cache';
			}
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$done[] = 'WP Rocket';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$done[] = 'W3 Total Cache';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$done[] = 'WP Super Cache';
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
			$done[] = 'LiteSpeed Cache';
		}
		wp_cache_flush();
		if ( ! empty( $done ) && class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: %s: cache plugin names */
					__( 'Restore: page cache cleared (%s) so visitors see the restored site.', 'dadsfam-backups' ),
					implode( ', ', $done )
				),
				'info'
			);
		}
	}

	/**
	 * Leave the site in a state that can actually load.
	 *
	 * A restored database can point at plugins or a theme that are not on this
	 * site - the classic cause of a restore that "finished" and then showed
	 * nothing but a critical error. Rather than let the site fall over where
	 * the owner has no way into wp-admin to fix it, anything that is not really
	 * there is stood down and written to the log so it is obvious what changed.
	 *
	 * @param array $job Job.
	 */
	private function make_site_bootable( $job ) {
		if ( empty( $job['opts']['database'] ) ) {
			return;
		}

		// --- Plugins that are no longer present -------------------------
		$active  = get_option( 'active_plugins' );
		$missing = array();
		if ( is_array( $active ) ) {
			$keep = array();
			foreach ( $active as $plugin ) {
				$file = DadsFam_Backups_Paths::plugins_dir() . $plugin;
				if ( file_exists( $file ) ) {
					$keep[] = $plugin;
				} else {
					$missing[] = $plugin;
				}
			}
			if ( ! empty( $missing ) ) {
				update_option( 'active_plugins', array_values( $keep ) );
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: %s: comma separated plugin files */
						__( 'Restore safety: these plugins were switched on in the backup but their files are not on this site, so they have been left off to keep the site loading: %s', 'dadsfam-backups' ),
						implode( ', ', $missing )
					),
					'warning'
				);
			}
		}

		// --- A theme that is no longer present ---------------------------
		$theme = wp_get_theme();
		if ( ! $theme->exists() ) {
			$fallback = wp_get_theme( WP_DEFAULT_THEME );
			if ( ! $fallback->exists() ) {
				// The default theme isn't installed either - take whatever is.
				$available = wp_get_themes();
				if ( ! empty( $available ) ) {
					$fallback = reset( $available );
				}
			}
			if ( $fallback && $fallback->exists() ) {
				switch_theme( $fallback->get_stylesheet() );
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: %s: theme name */
						__( 'Restore safety: the theme in the backup is not installed here, so the site was switched to %s. Install the original theme and switch back when you are ready.', 'dadsfam-backups' ),
						$fallback->get( 'Name' )
					),
					'warning'
				);
			}
		}

		// --- Files that could not be put back ----------------------------
		// Silence here is what leaves someone with a broken site and no idea
		// why, so this is reported as an error rather than a note.
		if ( ! empty( $job['copy_failed'] ) && is_array( $job['copy_failed'] ) ) {
			$paths = array_keys( $job['copy_failed'] );
			$shown = array_slice( $paths, 0, 10 );
			$extra = count( $paths ) - count( $shown );
			$list  = implode( ', ', $shown );
			if ( $extra > 0 ) {
				/* translators: %d: number of further files */
				$list .= ' ' . sprintf( _n( 'and %d other', 'and %d others', $extra, 'dadsfam-backups' ), $extra );
			}
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: %s: list of files */
					__( 'Restore: these files could not be written and were left as they were - %s. Check free disk space and folder permissions, then run the restore again.', 'dadsfam-backups' ),
					$list
				),
				'error'
			);
		}

		// --- Anything deliberately not copied ----------------------------
		// Summarised rather than one line per file: a site can easily have
		// dozens of .htaccess files and the log should stay readable.
		if ( ! empty( $job['skipped'] ) && is_array( $job['skipped'] ) ) {
			$by_reason = array();
			foreach ( $job['skipped'] as $rel => $why ) {
				if ( ! isset( $by_reason[ $why ] ) ) {
					$by_reason[ $why ] = array();
				}
				$by_reason[ $why ][] = $rel;
			}
			foreach ( $by_reason as $why => $paths ) {
				$shown = array_slice( $paths, 0, 5 );
				$extra = count( $paths ) - count( $shown );
				$list  = implode( ', ', $shown );
				if ( $extra > 0 ) {
					/* translators: %d: number of further files */
					$list .= ' ' . sprintf( _n( 'and %d other', 'and %d others', $extra, 'dadsfam-backups' ), $extra );
				}
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: 1: reason, 2: file list */
						__( 'Restore safety: left alone because each is a %1$s - %2$s. This is deliberate; copying these is what breaks a restored site.', 'dadsfam-backups' ),
						$why,
						$list
					),
					'info'
				);
			}
		}
	}

	/**
	 * After the restore finishes, log a clear diagnostic so any problem with the
	 * migrated site (missing theme, missing plugin files, URL change, PHP gap)
	 * is obvious instead of a mystery "WordPress error".
	 *
	 * @param array $job Job.
	 */
	private function post_restore_report( $job ) {
		if ( ! class_exists( 'DadsFam_Backups_Logger' ) ) {
			return;
		}
		global $wpdb;
		$opt = esc_sql( $wpdb->prefix . 'options' );

		if ( ! empty( $job['from_home'] ) && ! empty( $job['to_home'] ) && $job['from_home'] !== $job['to_home'] ) {
			DadsFam_Backups_Logger::log(
				empty( $job['opts']['rewrite_urls'] )
					? sprintf(
						/* translators: 1: old url, 2: new url */
						__( 'Migration: this site now loads at %2$s, but the restored content was left referring to %1$s because the address rewrite was switched off. Links and images in your content still point at the old site.', 'dadsfam-backups' ),
						$job['from_home'],
						$job['to_home']
					)
					: sprintf(
						/* translators: 1: old url, 2: new url */
						__( 'Migration: site address changed from %1$s to %2$s.', 'dadsfam-backups' ),
						$job['from_home'],
						$job['to_home']
					),
				'info'
			);
		}

		if ( empty( $job['opts']['database'] ) ) {
			return;
		}

		$stylesheet = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$opt}` WHERE option_name = %s", 'stylesheet' ) );
		$template   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$opt}` WHERE option_name = %s", 'template' ) );
		$theme_root = get_theme_root();

		if ( $stylesheet ) {
			if ( is_dir( $theme_root . '/' . $stylesheet ) ) {
				DadsFam_Backups_Logger::log(
					sprintf( /* translators: theme */ __( 'Active theme after restore: %s (files present).', 'dadsfam-backups' ), $stylesheet ),
					'info'
				);
			} else {
				DadsFam_Backups_Logger::log(
					sprintf( /* translators: theme */ __( 'IMPORTANT: the site’s active theme “%s” is not in wp-content/themes, so it will look unstyled or show a theme error. Re-create the backup with Themes (and “Other wp-content”) ticked, then restore again.', 'dadsfam-backups' ), $stylesheet ),
					'error'
				);
			}
			if ( $template && $template !== $stylesheet && ! is_dir( $theme_root . '/' . $template ) ) {
				DadsFam_Backups_Logger::log(
					sprintf( /* translators: parent theme */ __( 'IMPORTANT: the parent theme “%s” is missing — the active child theme needs it. Include Themes in the backup.', 'dadsfam-backups' ), $template ),
					'error'
				);
			}
		}

		$active = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$opt}` WHERE option_name = %s", 'active_plugins' ) );
		$list   = $active ? @unserialize( $active, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore
		if ( is_array( $list ) && ! empty( $list ) ) {
			$missing = 0;
			foreach ( $list as $plugin ) {
				if ( is_string( $plugin ) && ! file_exists( DadsFam_Backups_Paths::plugins_dir() . $plugin ) ) {
					$missing++;
				}
			}
			if ( $missing > 0 ) {
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: number of plugins */
						_n( 'Note: %d active plugin is missing its files and could cause an error. Include Plugins in the backup.', 'Note: %d active plugins are missing their files and could cause errors. Include Plugins in the backup.', $missing, 'dadsfam-backups' ),
						$missing
					),
					'warning'
				);
			}
		}

		if ( ! empty( $job['backup_php'] ) ) {
			$from_major = implode( '.', array_slice( explode( '.', $job['backup_php'] ), 0, 2 ) );
			$to_major   = implode( '.', array_slice( explode( '.', PHP_VERSION ), 0, 2 ) );
			if ( $from_major !== $to_major ) {
				DadsFam_Backups_Logger::log(
					sprintf(
						/* translators: 1: source php, 2: this php */
						__( 'Note: the source site ran PHP %1$s but this server runs PHP %2$s. A large gap can cause plugin/theme errors — match the PHP version if the site misbehaves.', 'dadsfam-backups' ),
						$job['backup_php'],
						PHP_VERSION
					),
					'warning'
				);
			}
		}
	}

	/**
	 * Cancel and clean up.
	 */
	public function cancel() {
		$job = $this->get_job();
		if ( $job && isset( $job['extract'] ) ) {
			DadsFam_Backups_Filesystem::instance()->rrmdir( $job['extract'] );
		}
		wp_delete_file( self::state_path() );
		delete_option( self::OPTION );
		DadsFam_Backups_Logger::log( __( 'Restore cancelled.', 'dadsfam-backups' ), 'warning' );
	}

	/**
	 * Time budget remaining.
	 *
	 * @return bool
	 */
	private function time_left() {
		return microtime( true ) < $this->deadline;
	}
}

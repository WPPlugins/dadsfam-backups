<?php
/**
 * Storage orchestrator.
 *
 * Hooks the free engine's `dadsfam_backups_backup_complete` action and sends the finished
 * archive to every enabled remote destination (encrypting first if enabled),
 * then applies per-destination remote retention.
 *
 * RELIABILITY (v1.1.0) — the old design handed the upload to a WP-Cron single
 * event scheduled 5 seconds in the future and called spawn_cron(). That spawn
 * was always a no-op (spawn_cron only fires for events that are already due),
 * and when the backup finished inside a cron/loopback request — which is
 * exactly how Pro scheduled backups run — the doing_cron lock blocked a spawn
 * too. On cached or quiet sites the event could then sit forever, so the
 * upload silently never started and nothing was logged. This class now uses
 * the same philosophy as the scheduler:
 *
 *   • Finished backups go into a persistent queue (an option, not just cron).
 *   • In a background context (wp-cron / WP-CLI) the queue is processed
 *     immediately, inline — no second hand-off.
 *   • In a user-facing context a *due-now* cron event is scheduled, cron is
 *     spawned, and a non-blocking loopback nudges wp-cron.php (works even
 *     with DISABLE_WP_CRON).
 *   • A pulse on every request drains the queue in background contexts and
 *     keeps nudging otherwise, so a queued upload can never be forgotten.
 *   • Failed uploads are retried up to 3 times (10-minute back-off).
 *   • Every step is written to the activity log: queued, starting, uploaded,
 *     failed, retrying, skipped — no more silent dead-ends.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Offsite {

	const OPT_QUEUE    = 'dadsfam_backups_offsite_queue';
	const T_INVENTORY  = 'dadsfam_backups_offsite_inventory';
	const OPT_INV_TIME = 'dadsfam_backups_offsite_inventory_time';
	const OPT_PROGRESS = 'dadsfam_backups_offsite_progress';
	const OPT_RUN_LOCK = 'dadsfam_backups_offsite_run_lock'; // Atomic mutex for the upload worker.

	/**
	 * Whether this request already ran an upload slice (guards the shutdown
	 * heartbeat from stacking a second slice on top and blowing the host's
	 * request time limit).
	 *
	 * @var bool
	 */
	private static $ran_slice_this_request = false;
	const MAX_ATTEMPTS                     = 4;

	/**
	 * Token for the upload lock this request holds, or '' when it holds none.
	 *
	 * @var string
	 */
	private $upload_lock_token = '';

	/**
	 * When keepalive() last kept the upload lock alive.
	 *
	 * @var int
	 */
	private $kept_alive = 0;

	/**
	 * Set once this request finds that the upload lock it took now belongs to
	 * another worker. From then on it leaves the lock alone and records
	 * nothing: whoever holds the lock owns the outcome.
	 *
	 * @var bool
	 */
	private $displaced = false;

	/**
	 * Whether this request is inside run_upload() — the only time a transfer
	 * may touch the upload lock.
	 *
	 * @var bool
	 */
	private $in_upload = false;

	/**
	 * When should_stop() last looked for a cancel.
	 *
	 * @var int
	 */
	private $stop_checked = 0;

	/**
	 * What should_stop() found when it last looked.
	 *
	 * @var bool
	 */
	private $stop_now = false;

	// Self-chaining background worker (uploads continue after the browser closes).
	const T_WORKER_LOCK       = 'dadsfam_backups_offsite_worker_lock';
	const T_WORKER_SPAWN_LOCK = 'dadsfam_backups_offsite_worker_spawn';
	const OPT_WORKER_SECRET   = 'dadsfam_backups_offsite_worker_secret';

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Offsite
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Offsite
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Queue an off-site upload when a backup finishes (any path:
		// dashboard "Back Up Now", free schedule, Pro advanced schedule).
		add_action( 'dadsfam_backups_backup_complete', array( $this, 'on_backup_complete' ), 10, 1 );
		// The background worker (also accepts the legacy per-ID events from v1.0.x).
		add_action( DADSFAM_BACKUPS_CRON_OFFSITE, array( $this, 'cron_worker' ), 10, 1 );
		// Safety net: drain the queue in background contexts, nudge otherwise.
		add_action( 'init', array( $this, 'pulse' ), 100 );
		add_action( 'shutdown', array( $this, 'heartbeat' ) );
		// Housekeeping: sweep stale temp files so the server doesn't fill up.
		add_action( 'dadsfam_backups_backup_complete', array( 'DadsFam_Backups_Housekeeping', 'forget_scan' ), 98, 0 );
		add_action( 'dadsfam_backups_backup_complete', array( $this, 'sweep_tmp' ), 99, 0 );
		add_action( DADSFAM_BACKUPS_CRON_OFFSITE, array( $this, 'sweep_tmp' ), 99, 0 );
		// The two hooks above only fire when a backup finishes or when off-site
		// is in use. A site with off-site switched off would therefore never
		// sweep, and an interrupted restore or abandoned upload could sit in
		// the staging folder indefinitely. The watchdog is scheduled hourly on
		// activation regardless of settings, so hook it there too.
		add_action( DADSFAM_BACKUPS_CRON_WATCHDOG, array( $this, 'sweep_tmp' ), 99, 0 );
		// Watchdog: if an upload queue has stalled (a loopback chain broke, e.g.
		// a shared host blocked self-requests overnight), restart it. Hooked to
		// the always-on hourly event AND admin page loads, so an unattended
		// backup resumes on the next system-cron tick or the next time an admin
		// opens wp-admin — no dependence on a single fragile loopback.
		add_action( DADSFAM_BACKUPS_CRON_WATCHDOG, array( $this, 'watchdog_resume' ), 5 );
		add_action( 'admin_init', array( $this, 'watchdog_resume' ) );

		// When "delete local copy after off-site upload" is on, the completion
		// email's local download link would soon break (the file is about to be
		// removed). Replace it with a note that the backup is stored off-site.
		add_filter( 'dadsfam_backups_email_download_override', array( $this, 'email_download_override' ), 10, 3 );
	}

	/* ----------------------------------------------------------------- */
	/* Destinations                                                       */
	/* ----------------------------------------------------------------- */

	/**
	 * The class that performs off-site encryption, if one is available.
	 *
	 * Encryption of off-site copies is provided by an add-on. When none is
	 * installed this returns an empty string and backups upload unencrypted,
	 * which is exactly what this plugin does on its own.
	 *
	 * @return string Class name, or '' when nothing provides encryption.
	 */
	public function crypto() {
		/**
		 * Name of the class providing off-site encryption.
		 *
		 * @param string $class Fully-qualified class name, or ''.
		 */
		$class = (string) apply_filters( 'dadsfam_backups_offsite_crypto_class', '' );
		return ( '' !== $class && class_exists( $class ) ) ? $class : '';
	}

	/**
	 * What to call a destination in plain words.
	 *
	 * "Amazon S3" is only true of Amazon. The same destination also talks to any
	 * storage that speaks S3 (Wasabi, Backblaze, MinIO, a host's own), and
	 * there the honest name is "S3 storage".
	 *
	 * @since 2.1.1
	 *
	 * @param string $key   Destination key.
	 * @param string $label The name its driver gives it.
	 * @return string
	 */
	public static function place_label( $key, $label = '' ) {
		$key = (string) $key;
		if ( 's3' === $key ) {
			$settings = dadsfam_backups_offsite_settings();
			$endpoint = isset( $settings['destinations']['s3']['endpoint'] ) ? strtolower( trim( (string) $settings['destinations']['s3']['endpoint'] ) ) : '';
			if ( '' !== $endpoint ) {
				$host = (string) preg_replace( '#^[a-z][a-z0-9+.\-]*://#', '', $endpoint );
				$host = (string) preg_replace( '#[/:?\#].*$#', '', $host );
				if ( 'amazonaws.com' !== $host && '.amazonaws.com' !== substr( $host, -14 ) && '.amazonaws.com.cn' !== substr( $host, -17 ) ) {
					return __( 'S3 storage', 'dadsfam-backups' );
				}
			}
		}
		return '' !== (string) $label ? (string) $label : $key;
	}

	/**
	 * Every off-site destination this site can use.
	 *
	 * Google Drive and OneDrive ship with the free plugin. Add-ons register
	 * further destinations on the filter below, so the queue, retention,
	 * inventory and cloud-restore all work with them without knowing what
	 * they are.
	 *
	 * Each entry: array( 'class' => string, 'label' => string ).
	 *
	 * @return array key => info.
	 */
	public function drivers() {
		$drivers = array(
			'gdrive'   => array(
				'class' => 'DadsFam_Backups_Destination_GDrive',
				'label' => __( 'Google Drive', 'dadsfam-backups' ),
			),
			'onedrive' => array(
				'class' => 'DadsFam_Backups_Destination_OneDrive',
				'label' => __( 'OneDrive', 'dadsfam-backups' ),
			),
		);

		/**
		 * Register an extra off-site destination.
		 *
		 * @param array $drivers key => array( 'class' => string, 'label' => string ).
		 */
		$drivers = (array) apply_filters( 'dadsfam_backups_offsite_drivers', $drivers );

		foreach ( $drivers as $key => $info ) {
			if ( empty( $info['class'] ) || ! class_exists( $info['class'] ) ) {
				unset( $drivers[ $key ] );
			}
		}
		return $drivers;
	}

	/**
	 * Build a destination object by key.
	 *
	 * @param string $key  Destination key (gdrive, onedrive, or one added by an add-on).
	 * @param array  $dcfg Destination config.
	 * @return object|null
	 */
	public function make( $key, $dcfg ) {
		$drivers = $this->drivers();
		if ( ! isset( $drivers[ $key ]['class'] ) ) {
			return null;
		}
		$class = $drivers[ $key ]['class'];
		return new $class( $dcfg );
	}

	/**
	 * May this destination be used right now?
	 *
	 * Always true for the destinations the free plugin owns. An add-on that
	 * supplies its own destinations decides for itself whether they are
	 * currently usable, so that judgement never lives in this plugin.
	 *
	 * @param string $key  Destination key.
	 * @param array  $dcfg Destination config.
	 * @return bool
	 */
	public function destination_available( $key, $dcfg ) {
		/**
		 * Whether a destination may be used for uploads and listings.
		 *
		 * @param bool   $available Currently usable.
		 * @param string $key       Destination key.
		 * @param array  $dcfg      Destination config.
		 */
		return (bool) apply_filters( 'dadsfam_backups_offsite_destination_available', true, $key, $dcfg );
	}

	/**
	 * The destinations that are switched on AND usable, as key => config.
	 *
	 * @return array
	 */
	public function enabled_destinations() {
		$settings = dadsfam_backups_offsite_settings();
		$drivers  = $this->drivers();
		$out      = array();

		foreach ( (array) $settings['destinations'] as $key => $dcfg ) {
			if ( empty( $dcfg['enabled'] ) || ! isset( $drivers[ $key ] ) ) {
				continue;
			}
			if ( ! $this->destination_available( $key, $dcfg ) ) {
				continue;
			}
			$out[ $key ] = $dcfg;
		}
		return $out;
	}

	/**
	 * Are any destinations switched on?
	 *
	 * @return bool
	 */
	public function has_enabled_destinations() {
		return array() !== $this->enabled_destinations();
	}

	/* ----------------------------------------------------------------- */
	/* Queue                                                              */
	/* ----------------------------------------------------------------- */

	/**
	 * A cheap picture of off-site state, for the dashboard widget.
	 *
	 * By default this reads only what is already stored — the cached inventory
	 * and the record of the last upload — so a dashboard load never waits on
	 * the network.
	 *
	 * The inventory cache lives for fifteen minutes and is cleared whenever an
	 * upload succeeds, so it is often cold. A cold cache is not the same as
	 * "nothing off-site": `known` says whether the copy count was actually
	 * read. Callers that answer a direct question (an assistant asking how many
	 * copies are off-site, or the note after a backup is deleted) pass
	 * $refresh so a cold cache is filled from the destinations instead of
	 * being reported as zero.
	 *
	 * @param bool $refresh Ask the destinations when the cache is cold.
	 * @return array {
	 *     @type bool  $configured  A destination is switched on and usable.
	 *     @type int   $newest      Unix time of the newest backup known off-site (0 if none).
	 *     @type int   $last_upload Unix time of the last upload attempt (0 if never).
	 *     @type int   $uploaded    Destinations the last upload reached.
	 *     @type int   $failed      Destinations the last upload could not reach.
	 *     @type int   $pending     Backups still queued to go off-site.
	 *     @type int   $copies      Distinct backups currently held off-site.
	 *     @type bool  $known       The copy count was read from an inventory at least one destination answered.
	 *     @type int   $checked     Unix time the inventory was last read from the destinations (0 if never).
	 *     @type array $errors      Destination label => error, for destinations that could not be read.
	 * }
	 */
	public function summary( $refresh = false ) {
		$out = array(
			'configured'  => $this->has_enabled_destinations(),
			'newest'      => 0,
			'last_upload' => 0,
			'uploaded'    => 0,
			'failed'      => 0,
			'pending'     => $this->pending_count(),
			'copies'      => 0,
			'known'       => false,
			'checked'     => 0,
			'errors'      => array(),
		);

		$last = get_option( 'dadsfam_backups_offsite_last_upload', array() );
		if ( is_array( $last ) && ! empty( $last['time'] ) ) {
			$out['last_upload'] = (int) $last['time'];
			$out['uploaded']    = isset( $last['uploaded'] ) ? (int) $last['uploaded'] : 0;
			$out['failed']      = isset( $last['failed'] ) ? (int) $last['failed'] : 0;
		}

		// The cached inventory tells us what is actually sitting off-site,
		// which is the honest answer to "is this site protected".
		$inventory = $this->remote_inventory_cached();
		if ( null === $inventory && $refresh && $out['configured'] ) {
			$inventory = $this->remote_inventory( true );
		}
		if ( is_array( $inventory ) ) {
			$seen     = array();
			$answered = 0;
			foreach ( $inventory as $key => $info ) {
				if ( ! empty( $info['error'] ) ) {
					$label                   = ! empty( $info['label'] ) ? (string) $info['label'] : (string) $key;
					$out['errors'][ $label ] = (string) $info['error'];
					continue;
				}
				++$answered;
				foreach ( (array) ( $info['files'] ?? array() ) as $file ) {
					$name = isset( $file['name'] ) ? (string) $file['name'] : '';
					if ( '' === $name ) {
						continue;
					}
					$seen[ preg_replace( '/\.zip(\.enc)?$/', '', $name ) ] = true;
					$mtime                                                   = isset( $file['mtime'] ) ? (int) $file['mtime'] : 0;
					if ( $mtime > $out['newest'] ) {
						$out['newest'] = $mtime;
					}
				}
			}
			$out['copies']  = count( $seen );
			$out['known']   = $answered > 0;
			$out['checked'] = $this->inventory_time();
		}

		// No inventory cached yet? A successful upload still proves a copy
		// exists, so fall back to when that happened.
		if ( 0 === $out['newest'] && $out['uploaded'] > 0 ) {
			$out['newest'] = $out['last_upload'];
		}

		return $out;
	}

	/**
	 * The pending-upload queue.
	 *
	 * @return array id => array( 'queued' => ts, 'attempts' => int, 'next_try' => ts ).
	 */
	public function queue() {
		// As the database has it now. Several requests add to and take from
		// this queue; one working from the copy it loaded when it started
		// could write back a queue that had lost a newer backup (1.15.6).
		$q = DadsFam_Backups_Mutex::fresh_option( self::OPT_QUEUE, array() );
		return is_array( $q ) ? $q : array();
	}

	/**
	 * Number of backups waiting to upload.
	 *
	 * @return int
	 */
	public function pending_count() {
		return count( $this->queue() );
	}

	/**
	 * Add a backup ID to the queue.
	 *
	 * @param string $id Backup ID.
	 */
	private function enqueue_id( $id ) {
		$id = (string) $id;
		if ( '' === $id ) {
			return;
		}
		$q = $this->queue();
		if ( ! isset( $q[ $id ] ) ) {
			$q[ $id ] = array(
				'queued'   => time(),
				'attempts' => 0,
				'next_try' => 0,
			);
			update_option( self::OPT_QUEUE, $q, false );
			// From here on page views keep an eye on this upload (see dadsfam_backups_live()).
			dadsfam_backups_wake();
		}
	}

	/**
	 * Publicly queue a specific backup for off-site upload (used by the Pro Tools
	 * "Upload now" button). Validates the backup exists and destinations are set,
	 * clears any stale progress/offsets so it re-uploads cleanly, and enqueues it.
	 * The browser engine then drives it — no synchronous long upload here.
	 *
	 * Since 2.0.1 a manual send never sends a copy a destination already holds:
	 * every destination is asked afresh, and only the ones without this backup
	 * get it. (Before, it sent everything everywhere again — and, because it
	 * also started each destination from the beginning on every slice of work,
	 * a large backup sent by hand never arrived at all.)
	 *
	 * @param string $id    Backup ID.
	 * @param bool   $fresh Look again at what each destination holds rather than
	 *                      trusting what an earlier try found. On for every
	 *                      caller; kept as a parameter so older callers still fit.
	 * @return true|WP_Error
	 */
	public function queue_backup( $id, $fresh = true ) {
		$id = (string) $id;
		if ( '' === $id ) {
			return new WP_Error( 'dadsfam_backups_no_id', __( 'No backup was selected.', 'dadsfam-backups' ) );
		}
		if ( ! class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			return new WP_Error( 'dadsfam_backups_no_free', __( 'The free DadsFam Backups plugin is not available.', 'dadsfam-backups' ) );
		}
		if ( ! $this->has_enabled_destinations() ) {
			return new WP_Error( 'dadsfam_backups_no_dest', __( 'No off-site destinations are enabled. Add one in Settings first.', 'dadsfam-backups' ) );
		}
		$fs   = DadsFam_Backups_Filesystem::instance();
		$path = $fs->archive_path( $fs->sanitize_id( $id ) );
		if ( ! is_file( $path ) ) {
			return new WP_Error( 'dadsfam_backups_no_file', __( 'That backup file could not be found on the server.', 'dadsfam-backups' ) );
		}

		$q = $this->queue();
		if ( isset( $q[ $id ] ) && is_array( $q[ $id ] ) ) {
			// Already waiting — most likely for its next try after a destination
			// did not answer. Go now, with a full set of tries, and keep what is
			// already done: which destinations have it, the encrypted copy, and
			// how far a resumable upload got (2.0.1).
			$q[ $id ]['attempts'] = 0;
			$q[ $id ]['next_try'] = 0;
			$q[ $id ]['force']    = 0;
			if ( $fresh ) {
				unset( $q[ $id ]['probe'] );
			}
			update_option( self::OPT_QUEUE, $q, false );
			dadsfam_backups_wake();
		} else {
			$q[ $id ] = array(
				'queued'   => time(),
				'attempts' => 0,
				'next_try' => 0,
				'force'    => 0,
			);
			update_option( self::OPT_QUEUE, $q, false );
			dadsfam_backups_wake();
			$this->clear_progress();

			// Drop any partial temp .enc so encryption restarts cleanly.
			$tmp = $fs->tmp_dir();
			foreach ( (array) glob( $tmp . '/' . $id . '*.enc' ) as $f ) {
				@unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
			}
		}

		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Backup %s queued for off-site upload (manual).', 'dadsfam-backups' ), $id ), 'info' );
		}
		return true;
	}

	/**
	 * Whether this request is a background one (safe to do long work in).
	 *
	 * @return bool
	 */
	private function is_background() {
		return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/* ----------------------------------------------------------------- */
	/* Upload progress + work budget                                      */
	/* ----------------------------------------------------------------- */

	/**
	 * Current upload progress (for the dashboard panel), or null.
	 *
	 * @return array|null array( id, file, dest, dest_label, sent, total, enc_size, updated ).
	 */
	public function progress() {
		$p = get_option( self::OPT_PROGRESS, null );
		return is_array( $p ) ? $p : null;
	}

	/**
	 * Record upload progress (throttled to every ~2 seconds) and keep the
	 * upload lock alive while real work is happening.
	 *
	 * @param array $data Progress fields (merged over the previous state).
	 * @param bool  $now  Write immediately, ignoring the throttle.
	 */
	public function write_progress( $data, $now = false ) {
		static $last = 0;
		if ( ! $now && time() - $last < 2 ) {
			return;
		}
		$last = time();
		$prev = $this->progress();
		$data = array_merge( is_array( $prev ) ? $prev : array(), $data, array( 'updated' => time() ) );
		update_option( self::OPT_PROGRESS, $data, false );
		$this->refresh_lock();
	}

	/** Clear the progress record. */
	public function clear_progress() {
		delete_option( self::OPT_PROGRESS );
	}

	/**
	 * Cancel all pending/in-flight off-site uploads: empty the queue, clear the
	 * progress record and any resume offsets, drop the locks, and remove any
	 * scheduled background event. A slice that is physically mid-transfer in
	 * another PHP request can't be interrupted, so we also set a short-lived
	 * cancel flag that the next tick/queue run checks and bails on.
	 *
	 * @return int Number of backups that were waiting when cancelled.
	 */
	public function cancel_uploads() {
		$pending = $this->pending_count();

		// Flag first, so any concurrent slice stops at its next checkpoint.
		set_transient( 'dadsfam_backups_offsite_cancel', 1, 5 * MINUTE_IN_SECONDS );

		// Remove any partial encrypted temp files from interrupted encryption.
		if ( class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			$tmp = DadsFam_Backups_Filesystem::instance()->tmp_dir();
			foreach ( (array) glob( $tmp . '/*.enc' ) as $f ) {
				@unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
			}
		}

		update_option( self::OPT_QUEUE, array(), false );
		$this->clear_progress();
		delete_option( self::OPT_RUN_LOCK );
		delete_transient( 'dadsfam_backups_offsite_upload_lock' );
		delete_transient( 'dadsfam_backups_offsite_nudge_lock' );
		delete_transient( self::T_WORKER_LOCK );
		delete_transient( self::T_WORKER_SPAWN_LOCK );

		// Remove any scheduled background upload event.
		$ts = wp_next_scheduled( DADSFAM_BACKUPS_CRON_OFFSITE );
		while ( $ts ) {
			wp_unschedule_event( $ts, DADSFAM_BACKUPS_CRON_OFFSITE );
			$ts = wp_next_scheduled( DADSFAM_BACKUPS_CRON_OFFSITE );
		}

		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: %d: number of backups */
					_n( 'Off-site upload cancelled — %d queued backup was cleared.', 'Off-site upload cancelled — %d queued backups were cleared.', max( 1, $pending ), 'dadsfam-backups' ),
					$pending
				),
				'warning'
			);
		}
		return $pending;
	}

	/** Whether a cancel has been requested (checked mid-run to bail cleanly). */
	public function is_cancelled() {
		return (bool) get_transient( 'dadsfam_backups_offsite_cancel' );
	}

	/** Clear the cancel flag (once a new upload is deliberately started). */
	public function clear_cancel() {
		delete_transient( 'dadsfam_backups_offsite_cancel' );
	}

	/**
	 * Keep the short upload lock alive. The lock is deliberately short (5
	 * minutes) so a killed process frees it quickly, and it is refreshed
	 * continuously while an upload is genuinely moving.
	 */
	public function refresh_lock() {
		// A worker that has been replaced leaves the lock to its new owner (2.0.1).
		if ( $this->displaced ) {
			return;
		}
		// Keep the atomic option lock's heartbeat fresh too (throttled), so a
		// LIVE worker is never mistaken for a dead one, while a worker the host
		// hard-killed stops refreshing and frees quickly.
		static $bumped = 0;
		if ( '' !== $this->upload_lock_token && time() - $bumped >= 15 ) {
			$bumped = time();
			if ( ! DadsFam_Backups_Mutex::refresh( self::OPT_RUN_LOCK, $this->upload_lock_token, $this->upload_lock_ttl() ) ) {
				$this->displaced = true;
				return;
			}
		}
		set_transient( 'dadsfam_backups_offsite_upload_lock', time(), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Keep the upload lock alive from inside a long request or a wait (2.0.1).
	 *
	 * One request to a storage server can outlast the lock: a proxy in front of
	 * the storage may sit on a reply for 100 seconds before giving up, and a
	 * busy provider can ask for a two-minute pause. Until 2.0.1 the lock was
	 * only refreshed between requests, so it ran out during one like that and
	 * a second worker started the same upload alongside the first.
	 *
	 * Does nothing outside an upload, and writes at most once in ten seconds,
	 * so a transfer can call it as often as it likes.
	 */
	public function keepalive() {
		if ( ! $this->in_upload && '' === $this->upload_lock_token ) {
			return;
		}
		$now = time();
		if ( $now - $this->kept_alive < 10 ) {
			return;
		}
		$this->kept_alive = $now;
		$this->refresh_lock();
	}

	/**
	 * Have a cURL transfer keep the upload lock alive for as long as it runs.
	 *
	 * @since 2.0.1
	 *
	 * @param resource|CurlHandle $ch cURL handle, before it is run.
	 */
	public static function curl_keepalive( $ch ) {
		$self   = self::instance();
		$option = defined( 'CURLOPT_XFERINFOFUNCTION' ) ? constant( 'CURLOPT_XFERINFOFUNCTION' ) : CURLOPT_PROGRESSFUNCTION;
		curl_setopt( $ch, CURLOPT_NOPROGRESS, false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			$option,
			static function () use ( $self ) {
				$self->keepalive();
				return 0;
			}
		);
	}

	/**
	 * Wait without letting the upload lock run out, and stop waiting early if
	 * the upload has been cancelled or this worker has been replaced.
	 *
	 * @since 2.0.1
	 *
	 * @param int $seconds How long to wait.
	 * @return bool False when the wait was cut short and the caller should stop.
	 */
	public function nap( $seconds ) {
		$left = max( 0, (int) $seconds );
		while ( $left > 0 ) {
			$step = min( 5, $left );
			sleep( $step );
			$left -= $step;
			$this->keepalive();
			if ( $this->should_stop() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the upload in hand should stop at the next safe point: someone
	 * pressed Cancel, or another worker holds the lock now. A destination asks
	 * between parts; the database is looked at no more than once in three
	 * seconds.
	 *
	 * @since 2.0.1
	 *
	 * @return bool
	 */
	public function should_stop() {
		if ( ! $this->in_upload ) {
			return false; // Only an upload run is ever stopped: a "Test it" is not.
		}
		if ( $this->displaced ) {
			return true;
		}
		$now = time();
		if ( $now - $this->stop_checked >= 3 ) {
			$this->stop_checked = $now;
			// A cancel raises a flag AND takes the lock away. The lock is read
			// straight from the database, so the second sign is seen even where
			// an object cache is slow to show the first.
			$this->stop_now = $this->cancel_requested() || ! $this->owns_lock();
		}
		return $this->stop_now;
	}

	/**
	 * Whether a cancel has been asked for, as the database has it this second.
	 *
	 * Asking is_cancelled() is right at the start of a request. A worker that
	 * is minutes into one would be answered from what it read when it began,
	 * so this looks again.
	 *
	 * @return bool
	 */
	private function cancel_requested() {
		if ( wp_using_ext_object_cache() ) {
			return $this->is_cancelled();
		}
		if ( ! DadsFam_Backups_Mutex::fresh_option( '_transient_dadsfam_backups_offsite_cancel', false ) ) {
			return false;
		}
		$until = (int) DadsFam_Backups_Mutex::fresh_option( '_transient_timeout_dadsfam_backups_offsite_cancel', 0 );
		return 0 === $until || $until > time();
	}

	/**
	 * Why the upload in hand has to stop here, if it does.
	 *
	 * Unlike should_stop() this always looks, so it is for the few moments
	 * that matter: before a destination is started and after one comes back.
	 *
	 * A backup that was in the queue when the run began and is not any more
	 * has been dealt with elsewhere — cancelled (the next request to look in
	 * may have used up the cancel flag before this busy worker saw it), or
	 * finished by a worker that took over. Either way it is no longer this
	 * run's to finish or to report on.
	 *
	 * @param string $id         Backup being uploaded.
	 * @param bool   $was_queued Whether it was in the queue when the run began.
	 * @return string 'cancelled', 'displaced' or ''.
	 */
	private function halt_reason( $id = '', $was_queued = false ) {
		if ( $this->cancel_requested() ) {
			$this->stop_checked = time();
			$this->stop_now     = true;
			return 'cancelled';
		}
		if ( $was_queued && '' !== (string) $id ) {
			$queue = $this->queue();
			if ( ! isset( $queue[ $id ] ) ) {
				$this->stop_checked = time();
				$this->stop_now     = true;
				return 'displaced';
			}
		}
		return $this->owns_lock() ? '' : 'displaced';
	}

	/**
	 * Whether the upload lock this request took is still its own. A request
	 * that never took the lock (a direct run from the command line) has
	 * nothing to lose.
	 *
	 * @return bool
	 */
	private function owns_lock() {
		if ( $this->displaced ) {
			return false;
		}
		if ( '' === $this->upload_lock_token ) {
			return true;
		}
		if ( ! DadsFam_Backups_Mutex::refresh( self::OPT_RUN_LOCK, $this->upload_lock_token, $this->upload_lock_ttl() ) ) {
			$this->displaced = true;
			return false;
		}
		return true;
	}

	/**
	 * Seconds without a refresh after which the upload lock counts as
	 * abandoned.
	 *
	 * @return int
	 */
	private function upload_lock_ttl() {
		// A LIVE worker refreshes the lock at least every ~15s (see
		// refresh_lock), so 90s without a refresh means the process is dead —
		// typically hard-killed by the host mid-request, where no cleanup runs.
		// Healing in 90s (instead of minutes) keeps uploads moving instead of
		// leaving everything locked out after every kill.
		return max( 1, (int) apply_filters( 'dadsfam_backups_offsite_lock_ttl', 90 ) );
	}

	/**
	 * Atomically acquire the upload lock. Returns true only for the ONE caller
	 * that wins; concurrent callers get false.
	 *
	 * A plain get_transient()+set_transient() check is NOT atomic — two requests
	 * arriving together (e.g. a browser tick and the background worker) can both
	 * pass the check before either writes, then run the same upload at once and
	 * corrupt the shared encrypted temp file. Nor, it turned out, is add_option():
	 * WordPress runs it as INSERT … ON DUPLICATE KEY UPDATE, and skips its
	 * "does it exist?" check once the request has deleted the option — so a cron
	 * run that had uploaded once took the lock again while a worker it had just
	 * started held it. Until 1.15.6 this relied on add_option(); the database
	 * now decides (see DadsFam_Backups_Mutex). A stale lock (from a killed
	 * process) is taken over after upload_lock_ttl() seconds.
	 *
	 * @return bool True if this process acquired the lock.
	 */
	private function acquire_upload_lock() {
		$ttl = $this->upload_lock_ttl();

		// Fast path: honour a live transient lock (cheap, covers the common case).
		$t = get_transient( 'dadsfam_backups_offsite_upload_lock' );
		if ( $t && ( time() - (int) $t ) < $ttl ) {
			return false;
		}

		$token = DadsFam_Backups_Mutex::acquire( self::OPT_RUN_LOCK, $ttl );
		if ( '' === $token ) {
			return false; // Held by a live worker, or another request won the takeover.
		}

		// We own it — mirror to the transient the rest of the code refreshes.
		$this->upload_lock_token = $token;
		$this->displaced         = false;
		$this->refresh_lock();
		return true;
	}

	/**
	 * Release the upload lock (both the lock itself and the transient).
	 *
	 * @param bool $force Clear it whoever holds it — only for a cancel. Otherwise
	 *                    only a lock this request holds is released, so a worker
	 *                    that was taken over can never free the new owner's lock.
	 */
	private function release_upload_lock( $force = false ) {
		if ( $force ) {
			delete_option( self::OPT_RUN_LOCK );
			delete_transient( 'dadsfam_backups_offsite_upload_lock' );
		} elseif ( '' !== $this->upload_lock_token && DadsFam_Backups_Mutex::release( self::OPT_RUN_LOCK, $this->upload_lock_token ) ) {
			delete_transient( 'dadsfam_backups_offsite_upload_lock' );
		}
		$this->upload_lock_token = '';
	}

	/**
	 * How long this request may spend uploading before handing off to a fresh
	 * background request. Kept safely under PHP's own max_execution_time so the
	 * process is never killed mid-transfer (a kill loses the current slice and
	 * looks like it "restarted"). Background requests (cron/CLI) get a much
	 * bigger budget than user-facing ones, so large files finish in a handful
	 * of slices instead of dozens.
	 *
	 * @return int Unix timestamp deadline, or 0 for unlimited.
	 */
	private function budget_deadline() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 0;
		}

		// Try to extend PHP's execution limit for this request; note what we
		// can actually rely on.
		$max = (int) ini_get( 'max_execution_time' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- 0 = unlimited where the host allows it; this lifts the limit for one slice of a long backup, and the work is still bounded by its own deadline.
			// If the host ignored that, max_execution_time still reflects the cap.
		}

		$is_bg = $this->is_background();

		/**
		 * Seconds of upload work per background request.
		 *
		 * @param int  $seconds Default: 240s for cron/background, 30s for a
		 *                      user-facing request.
		 * @param bool $is_bg   Whether this is a background (cron/CLI) request.
		 */
		$budget = (int) apply_filters( 'dadsfam_backups_offsite_time_budget', $is_bg ? 240 : 30, $is_bg );

		// Never run closer than a 10s safety margin to a real PHP limit.
		if ( $max > 0 ) {
			$budget = min( $budget, max( 10, $max - 10 ) );
		}
		return ( $budget > 0 ) ? time() + $budget : 0;
	}

	/**
	 * Fired when the free engine completes a backup (manual, dashboard,
	 * free schedule or Pro schedule — the engine fires this for all of them).
	 *
	 * @param array $meta Backup metadata (contains 'id').
	 */
	public function on_backup_complete( $meta ) {
		if ( empty( $meta['id'] ) ) {
			return;
		}
		if ( ! $this->has_enabled_destinations() ) {
			return; // Off-site not configured — nothing to do, stay quiet.
		}
		// A brand-new backup is a fresh intent to upload — clear any leftover
		// cancel flag from a previously cancelled run.
		$this->clear_cancel();
		$this->enqueue_id( $meta['id'] );
		DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Backup %s queued for off-site upload.', 'dadsfam-backups' ), $meta['id'] ), 'info' );

		if ( $this->is_background() ) {
			// We're already in a background process (this is how Pro scheduled
			// backups finish) — upload right now, no second hand-off.
			$this->process_queue();
			return;
		}

		// User-facing request: hand off to our self-chaining background worker,
		// which continues the upload even after the browser is closed and does
		// NOT depend on WP-Cron. kick_background() also arms the cron event and
		// nudges cron as secondary paths in case loopbacks are blocked.
		$this->kick_background();
	}

	/**
	 * WP-Cron worker. Accepts the legacy per-ID events scheduled by v1.0.x
	 * (args: backup ID) as well as the new bare events.
	 *
	 * @param string $id Optional backup ID from a legacy event.
	 */
	public function cron_worker( $id = '' ) {
		if ( '' !== (string) $id ) {
			$this->enqueue_id( $id );
		}
		$this->process_queue();
	}

	/**
	 * Runs on every request: if uploads are waiting, drain the queue in
	 * background contexts, otherwise nudge a background request into being.
	 */
	public function pulse() {
		// An ordinary page view on a site with nothing going on does not ask
		// the database at all (2.0.0). A background request — cron, WP-CLI —
		// always looks for real, and raises the marker again if it ever finds
		// an upload the marker had missed.
		$live = dadsfam_backups_live();
		if ( ! $live && ! $this->is_background() ) {
			return;
		}
		if ( 0 === $this->pending_count() ) {
			return;
		}
		if ( ! $live ) {
			dadsfam_backups_wake();
		}
		if ( $this->is_background() ) {
			$this->process_queue();
			return;
		}
		if ( ! wp_next_scheduled( DADSFAM_BACKUPS_CRON_OFFSITE ) ) {
			wp_schedule_single_event( time() - 1, DADSFAM_BACKUPS_CRON_OFFSITE );
		}
		$this->nudge();
	}

	/**
	 * Sweep leftover temp files.
	 *
	 * Since 1.13.0 the real work lives in DadsFam_Backups_Housekeeping, which
	 * knows every artefact the plugin can leave behind (not just the top of
	 * the staging folder) and can tell an interrupted backup from a finished
	 * one. This wrapper keeps the hook signature and Pro's alias working.
	 *
	 * @param bool $manual True when a person asked for it: bypasses the hourly
	 *                     throttle and uses the shorter age threshold.
	 * @return array The housekeeping report.
	 */
	public function sweep_tmp( $manual = false ) {
		return DadsFam_Backups_Housekeeping::clean( (bool) $manual );
	}

	/**
	 * Filter: replace the completion email's download link with an informational
	 * note when "delete local copy after off-site upload" is enabled and at least
	 * one off-site destination is active.
	 *
	 * In that mode the local backup file is removed shortly after the email is
	 * sent (once the off-site upload finishes), so a local download link would
	 * quickly stop working. Rather than send a link that breaks, we tell the
	 * recipient the backup is safely stored off-site and where to get it.
	 *
	 * @param array|null $override Current override (null by default).
	 * @param array      $meta     Backup meta.
	 * @param bool       $file_ok  Whether the local file currently exists.
	 * @return array|null array( 'note' => string ) to override, else unchanged.
	 */
	public function email_download_override( $override, $meta, $file_ok ) {
		$settings = dadsfam_backups_offsite_settings();

		// Only intervene when the delete-local option is on and we actually have
		// somewhere off-site to store it.
		if ( empty( $settings['delete_local_after_upload'] ) || ! $this->has_enabled_destinations() ) {
			return $override;
		}

		// Name the destinations so the note is concrete (e.g. "OneDrive").
		$labels = array();
		foreach ( (array) $settings['destinations'] as $key => $dcfg ) {
			if ( empty( $dcfg['enabled'] ) ) {
				continue;
			}
			switch ( $key ) {
				case 's3':
					$labels[] = self::place_label( 's3', __( 'Amazon S3', 'dadsfam-backups' ) );
					break;
				case 'ftp':
					$labels[] = __( 'FTP', 'dadsfam-backups' );
					break;
				case 'sftp':
					$labels[] = __( 'SFTP', 'dadsfam-backups' );
					break;
				case 'gdrive':
					$labels[] = __( 'Google Drive', 'dadsfam-backups' );
					break;
				case 'onedrive':
					$labels[] = __( 'OneDrive', 'dadsfam-backups' );
					break;
			}
		}

		if ( empty( $labels ) ) {
			$where = __( 'your off-site storage', 'dadsfam-backups' );
		} elseif ( 1 === count( $labels ) ) {
			$where = $labels[0];
		} else {
			$last  = array_pop( $labels );
			$where = implode( ', ', $labels ) . ' ' . __( 'and', 'dadsfam-backups' ) . ' ' . $last;
		}

		return array(
			'note' => sprintf(
				/* translators: %s: destination name(s), e.g. "OneDrive" */
				__( 'Saved to %s. The local copy on the server is removed automatically to save space, so no download link is included — retrieve this backup from your off-site storage when needed.', 'dadsfam-backups' ),
				$where
			),
		);
	}

	/**
	 * Record that a backup has fully reached a destination, so later slices
	 * skip it instantly without a network probe.
	 *
	 * @param string $id       Backup id.
	 * @param string $dest_key Destination key (e.g. 'onedrive', 's3').
	 */
	private function mark_dest_done( $id, $dest_key ) {
		$q = $this->queue();
		if ( isset( $q[ $id ] ) ) {
			if ( ! isset( $q[ $id ]['dest_done'] ) || ! is_array( $q[ $id ]['dest_done'] ) ) {
				$q[ $id ]['dest_done'] = array();
			}
			$q[ $id ]['dest_done'][ $dest_key ] = 1;
			update_option( self::OPT_QUEUE, $q, false );

			/**
			 * Fires when a backup has been fully uploaded to one destination.
			 *
			 * @since 1.4.0
			 *
			 * @param string $id       Backup ID.
			 * @param string $dest_key Destination key (s3, ftp, sftp, gdrive, onedrive).
			 */
			do_action( 'dadsfam_backups_offsite_uploaded', $id, $dest_key );
		}
	}

	/**
	 * Recursively remove a directory (used for abandoned restore staging).
	 *
	 * @param string $dir Directory path.
	 */
	private function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) ) {
				$this->rrmdir( $path );
			} else {
				@unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes an empty temp directory this plugin created itself.
	}

	/**
	 * Watchdog: detect and restart a STALLED upload queue.
	 *
	 * The self-chaining background worker continues uploads via loopback
	 * requests, but on some shared hosts a site can't reliably call itself
	 * (loopbacks blocked/throttled), so a chain can break mid-run with no error
	 * — the queue just sits there. This runs on the always-on hourly event and
	 * on admin page loads: if there's pending work but no upload progress for a
	 * few minutes, it kicks the worker again. Because it's driven by the system
	 * cron and by any admin visit (not a single fragile loopback), an unattended
	 * overnight backup resumes on the next tick instead of stalling forever.
	 *
	 * Safe: it never starts a second concurrent slice (the worker lock guards
	 * that), respects per-item retry backoff, and is throttled.
	 */
	public function watchdog_resume() {
		// Nothing queued -> nothing to do. Since 2.0.0 an admin page on an idle
		// site does not ask the database to find that out; the hourly cron run
		// always looks for real, and raises the "something going on" marker
		// again if it ever finds work the marker had missed.
		$live = dadsfam_backups_live();
		if ( ! $live && ! wp_doing_cron() ) {
			return;
		}
		if ( 0 === $this->pending_count() ) {
			return;
		}
		if ( ! $live ) {
			dadsfam_backups_wake();
		}
		// Don't fight an actively running slice.
		if ( get_transient( self::T_WORKER_LOCK ) || get_transient( 'dadsfam_backups_offsite_upload_lock' ) ) {
			return;
		}
		// Throttle the watchdog itself to once a minute.
		$last_run = (int) get_transient( 'dadsfam_backups_offsite_watchdog_last' );
		if ( $last_run && ( time() - $last_run ) < MINUTE_IN_SECONDS ) {
			return;
		}
		set_transient( 'dadsfam_backups_offsite_watchdog_last', time(), MINUTE_IN_SECONDS );

		// How long since the queue last made visible progress?
		$progress = $this->progress();
		$updated  = is_array( $progress ) && isset( $progress['updated'] ) ? (int) $progress['updated'] : 0;

		/**
		 * Seconds of no progress before the queue is considered stalled. A slice
		 * runs ~25s, so a few minutes with no update means the chain broke.
		 *
		 * @param int $secs Default 180 (3 minutes).
		 */
		$stall_after = (int) apply_filters( 'dadsfam_backups_offsite_stall_after', 3 * MINUTE_IN_SECONDS );

		// A backup that has only just joined the queue has made no progress
		// because it has not started yet, not because anything is stuck. Count
		// the moment an item was queued as a sign of life too; otherwise every
		// fresh upload was reported as stalled (and kicked again) a second or
		// two after it was queued, before the first slice had a chance to run.
		$queue     = $this->queue();
		$last_seen = $updated;
		foreach ( (array) $queue as $item ) {
			$last_seen = max( $last_seen, isset( $item['queued'] ) ? (int) $item['queued'] : 0 );
		}

		// If the worker moved recently, or the work is brand new, leave it be.
		if ( $last_seen > 0 && ( time() - $last_seen ) < $stall_after ) {
			return;
		}

		// Also respect per-item retry backoff: if every queued item is waiting on
		// a future next_try, let it wait rather than hammering.
		$now   = time();
		$ready = false;
		foreach ( (array) $queue as $item ) {
			$next_try = isset( $item['next_try'] ) ? (int) $item['next_try'] : 0;
			if ( $next_try <= $now ) {
				$ready = true;
				break;
			}
		}
		if ( ! $ready ) {
			return;
		}

		// Looks stalled and something is ready — restart the worker.
		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( __( 'Watchdog: an off-site upload looked stalled, restarting it.', 'dadsfam-backups' ), 'info' );
		}

		// In a background/cron context we can run a slice right here; otherwise
		// kick the self-chaining worker (loopback + cron arm).
		if ( $this->is_background() ) {
			$this->process_queue();
		} else {
			$this->kick_background();
		}
	}

	/**
	 * After the response is sent, nudge again if uploads are still waiting
	 * (rate-limited).
	 */
	public function heartbeat() {
		if ( wp_doing_cron() ) {
			return;
		}
		// Nothing going on anywhere in the plugin: do not ask the database (2.0.0).
		if ( ! dadsfam_backups_live() || $this->pending_count() < 1 ) {
			return;
		}

		// Normal case: nudge the self-chaining worker (fast, non-blocking).
		$this->nudge();

		// Robustness net for hosts where loopbacks are blocked/throttled: if the
		// queue looks STALLED (no progress for a few minutes) and nothing is
		// actively running, advance one upload slice right here. We do this on
		// 'shutdown', AFTER the visitor's page has been sent — and, where the
		// server supports it, we explicitly flush/close the request first so the
		// visitor never waits for it. Net effect: on a host where the site can't
		// call itself, ordinary page views still push the backup forward until it
		// completes, with no cron and no loopback required.
		if ( get_transient( self::T_WORKER_LOCK ) || get_transient( 'dadsfam_backups_offsite_upload_lock' ) ) {
			return; // A slice is already running; don't pile on.
		}

		// Never stack a second slice onto a request that already ran one (an
		// AJAX tick + a shutdown slice on the same request adds up past the
		// host's kill limit — and a killed request leaks the lock).
		if ( self::$ran_slice_this_request ) {
			return;
		}

		// NEVER drive from AJAX polling requests. The dashboard fires frequent
		// AJAX polls (upload tick, live console); their shutdowns racing the
		// dashboard's own tick for the upload lock ran slices in the DETACHED
		// post-response context, which some hosts (LiteSpeed) kill early —
		// losing the chunk AND leaking the lock for its 90s heal. That turned
		// a watched upload into one chunk per lockout. Real page views (front
		// end or admin page loads) are the heartbeat's job; AJAX is not.
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}

		// Stand down while ANYTHING is actively progressing: the working slice
		// updates the progress record at least every couple of seconds, so a
		// fresh record means a live driver owns the pipe — including the
		// between-slice gaps the dashboard poller refills within ~250ms.
		$prog_hb = $this->progress();
		if ( is_array( $prog_hb ) && isset( $prog_hb['updated'] ) && ( time() - (int) $prog_hb['updated'] ) < 15 ) {
			return;
		}

		// Anti-hammer: at most one shutdown-driven slice every few seconds, so a
		// burst of page views doesn't spin acquire attempts. (The atomic upload
		// lock already guarantees only ONE slice ever runs at a time, so unlike
		// before there is NO multi-minute stall wait here — any page view may
		// advance pending work immediately. That wait was making encrypted
		// uploads crawl: ~20s of work, then idle until the stall timer passed.)
		if ( get_transient( 'dadsfam_backups_offsite_hb_slice' ) ) {
			return;
		}

		// Respect per-item retry backoff.
		$ready = false;
		$now   = time();
		foreach ( (array) $this->queue() as $item ) {
			if ( ( isset( $item['next_try'] ) ? (int) $item['next_try'] : 0 ) <= $now ) {
				$ready = true;
				break;
			}
		}
		if ( ! $ready ) {
			return;
		}

		// Detach from the visitor's request if we can, then run a short slice.
		set_transient( 'dadsfam_backups_offsite_hb_slice', 1, 3 );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			@fastcgi_finish_request();
		}
		@ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- lifts the time limit for one slice of a long backup; the work is still bounded by its own deadline.
		}
		try {
			$this->tick_upload( 25 );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log( sprintf( /* translators: %s: error */ __( 'Heartbeat upload slice error: %s', 'dadsfam-backups' ), $e->getMessage() ), 'error' );
			}
		}
	}

	/**
	 * SELF-CHAINING BACKGROUND WORKER. This is what makes off-site uploads
	 * continue after the browser is closed, WITHOUT depending on WP-Cron (which
	 * is unreliable on many hosts). It runs one time-boxed slice, and if there's
	 * still work, fires a non-blocking loopback request to itself to run the next
	 * slice — chaining server-side until the whole upload is done. It shares the
	 * queue/offsets/lock with the browser engine, so the two cooperate safely:
	 * whoever holds the lock runs the slice, the other waits.
	 *
	 * Kicked off by starting a backup or a manual upload, and re-armed by the
	 * browser engine each tick as a safety net (so if the chain ever drops, the
	 * next browser tick relaunches it).
	 *
	 * @return void
	 */
	public function run_background_worker() {
		// Give the worker request room to run one slice comfortably.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- lifts the time limit for one slice of a long backup; the work is still bounded by its own deadline.
		}
		@ignore_user_abort( true );

		if ( $this->is_cancelled() ) {
			$this->clear_cancel();
			return;
		}
		if ( 0 === $this->pending_count() ) {
			return;
		}

		// Only one worker at a time. If a slice is already running (browser or a
		// prior worker), don't pile on — just re-arm a follow-up and exit.
		if ( get_transient( self::T_WORKER_LOCK ) ) {
			return;
		}
		set_transient( self::T_WORKER_LOCK, 1, 2 * MINUTE_IN_SECONDS );

		// Run one slice using a self-computed safe deadline (same logic the tick
		// uses). tick_upload() honours the host time limit and the lock.
		$state = array( 'state' => 'idle' );
		try {
			$state = $this->tick_upload( 25 );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log( sprintf( /* translators: %s: error */ __( 'Background upload worker error: %s', 'dadsfam-backups' ), $e->getMessage() ), 'error' );
			}
		}

		delete_transient( self::T_WORKER_LOCK );

		// If there's more to do (and no cancel), chain the next slice immediately
		// via a fresh non-blocking loopback to ourselves.
		if ( ! $this->is_cancelled() && $this->pending_count() > 0 && 'error' !== $state['state'] ) {
			$this->spawn_background_worker( true );
		}
	}

	/**
	 * Fire a non-blocking loopback that triggers run_background_worker() on the
	 * server. Uses admin-ajax with a rotating shared secret so it needs no login
	 * (it's a server-to-server call). Rate-limited unless $force.
	 *
	 * @param bool $force Bypass the short rate limit (used to chain slices).
	 * @return void
	 */
	public function spawn_background_worker( $force = false ) {
		if ( 0 === $this->pending_count() ) {
			return;
		}
		if ( ! $force && get_transient( self::T_WORKER_SPAWN_LOCK ) ) {
			return;
		}
		set_transient( self::T_WORKER_SPAWN_LOCK, 1, 20 ); // brief anti-stampede

		// Rotating secret so only we can trigger the worker.
		$secret = get_option( self::OPT_WORKER_SECRET );
		if ( ! $secret ) {
			$secret = wp_generate_password( 32, false, false );
			update_option( self::OPT_WORKER_SECRET, $secret, false );
		}

		$url = admin_url( 'admin-ajax.php' );
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, applied exactly as core applies it to loopback requests.
				'headers'   => array( 'Cache-Control' => 'no-cache' ),
				'body'      => array(
					'action' => 'dadsfam_backups_offsite_worker',
					'secret' => $secret,
				),
			)
		);

		// Belt-and-braces: also nudge wp-cron as a secondary path.
		$this->nudge( $force );
	}

	/**
	 * Verify the worker secret from an incoming loopback.
	 *
	 * @param string $secret Provided secret.
	 * @return bool
	 */
	public function verify_worker_secret( $secret ) {
		$stored = get_option( self::OPT_WORKER_SECRET );
		return $stored && is_string( $secret ) && hash_equals( (string) $stored, (string) $secret );
	}

	/**
	 * Force an immediate background run of the queue (used after a manual
	 * "Upload now" hands a large file off, and any time we want the next slice
	 * to start within seconds rather than waiting for organic traffic).
	 */
	public function kick_background() {
		if ( 0 === $this->pending_count() ) {
			return;
		}
		// Primary path: our own self-chaining worker (independent of WP-Cron).
		$this->spawn_background_worker( true );
		// Secondary path: the WP-Cron event, in case loopbacks are blocked.
		if ( ! wp_next_scheduled( DADSFAM_BACKUPS_CRON_OFFSITE ) ) {
			wp_schedule_single_event( time() - 1, DADSFAM_BACKUPS_CRON_OFFSITE );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Fire a non-blocking loopback to wp-cron.php (and ask WP to spawn cron)
	 * so the due upload event runs now. wp-cron.php processes events even when
	 * DISABLE_WP_CRON is set. Rate-limited to once per minute unless $force
	 * (used to chain the next slice of a resumable upload immediately).
	 *
	 * @param bool $force Bypass the rate limit.
	 */
	private function nudge( $force = false ) {
		if ( ! $force && get_transient( 'dadsfam_backups_offsite_nudge_lock' ) ) {
			return;
		}
		set_transient( 'dadsfam_backups_offsite_nudge_lock', 1, MINUTE_IN_SECONDS );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		$url = site_url( 'wp-cron.php?doing_wp_cron=' . sprintf( '%.22F', microtime( true ) ) );
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, applied exactly as core applies it to loopback requests.
				'headers'   => array( 'Cache-Control' => 'no-cache' ),
			)
		);
	}

	/**
	 * ONE browser-driven upload slice. The dashboard calls this repeatedly over
	 * AJAX (exactly like the free backup engine's tick loop), so uploads run to
	 * completion driven by the open page — no reliance on WP-Cron or loopbacks,
	 * which are unreliable on quiet/shared hosts. Each call is time-boxed so the
	 * request returns quickly and the progress bar stays responsive.
	 *
	 * @param int  $seconds Seconds this slice may run (default 20).
	 * @param bool $modern  Whether the caller understands the 'waiting' state
	 *                      (2.0.1). Callers that do not are told 'error' with
	 *                      the same message, so an older page stops asking
	 *                      instead of asking four times a second for the whole
	 *                      wait, and the background worker stops chaining.
	 * @return array {
	 *     @type string $state    'working' | 'waiting' | 'done' | 'error' | 'cancelled' | 'idle'.
	 *     @type bool   $waiting  True while every queued upload is waiting for its next try.
	 *     @type int    $retry_at Unix time of the next try (with $waiting).
	 *     @type int    $retry_in Seconds until then (with $waiting).
	 *     @type int    $pending  Backups still queued.
	 *     @type int    $sent     Bytes sent for the current file.
	 *     @type int    $total    Total bytes of the current file.
	 *     @type int    $pct      Percentage complete for the current file.
	 *     @type string $file     Current remote file name.
	 *     @type string $dest     Current destination label.
	 *     @type string $message  Human status/error message.
	 * }
	 */
	public function tick_upload( $seconds = 20, $modern = false ) {
		self::$ran_slice_this_request = true;
		$out                          = array(
			'state'   => 'idle',
			'pending' => 0,
			'sent'    => 0,
			'total'   => 0,
			'pct'     => 0,
			'file'    => '',
			'dest'    => '',
			'message' => '',
		);

		if ( ! class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			$out['state']   = 'error';
			$out['message'] = __( 'Off-site uploads are unavailable right now.', 'dadsfam-backups' );
			return $out;
		}

		// Honour a cancel request straight away.
		if ( $this->is_cancelled() ) {
			$this->clear_cancel();
			$out['state']   = 'cancelled';
			$out['message'] = __( 'Upload cancelled.', 'dadsfam-backups' );
			return $out;
		}

		if ( ! $this->has_enabled_destinations() ) {
			update_option( self::OPT_QUEUE, array(), false );
			$out['state']   = 'idle';
			$out['message'] = __( 'No off-site destinations are enabled.', 'dadsfam-backups' );
			return $out;
		}

		$queue = $this->queue();
		if ( empty( $queue ) ) {
			$this->clear_progress();
			$out['state'] = 'done';
			return $out;
		}

		// Belt and braces for the "anything going on?" marker (2.0.0): an
		// upload that is being worked on says so, as the database has it now.
		if ( '0' === (string) DadsFam_Backups_Mutex::fresh_option( DADSFAM_BACKUPS_OPT_LIVE, '1' ) ) {
			dadsfam_backups_wake();
		}

		// Pick the first item that isn't waiting for its next try.
		$now = time();
		$id  = '';
		foreach ( $queue as $qid => $item ) {
			$next_try = isset( $item['next_try'] ) ? (int) $item['next_try'] : 0;
			if ( $next_try <= $now ) {
				$id = $qid;
				break;
			}
		}
		if ( '' === $id ) {
			// Everything is waiting out the pause after a try that failed. Say
			// when it goes again. Nothing is started and no worker is spawned
			// meanwhile (2.0.1 — the worker used to be re-spawned on every
			// call for the whole of the wait).
			return $this->waiting_state( $out, $modern );
		}

		// Safety net: make sure the self-chaining background worker is alive, so
		// if the browser is later closed the upload keeps going. Only spawns when
		// no worker is currently running and none was spawned in the last few
		// seconds — so this can't cause a stampede.
		if ( ! get_transient( self::T_WORKER_LOCK ) && ! get_transient( self::T_WORKER_SPAWN_LOCK ) ) {
			$this->spawn_background_worker( false );
		}

		// Compute a slice deadline that finishes SAFELY inside the host's real
		// request limit. Many shared hosts (like this one, 45s) enforce a hard
		// max_execution_time and ignore set_time_limit(), so we must not rely on
		// raising it — we bound the slice to a safe fraction of whatever the host
		// actually allows, leaving headroom for connect + the final size check.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- tries to lift the limit for one slice of a long backup; if the host refuses, the budget below still protects us.
		}
		$host_limit = (int) ini_get( 'max_execution_time' );
		if ( $host_limit <= 0 ) {
			$host_limit = 30; // 0 = unlimited (CLI) or unknown — assume a modest wall.
		}
		// Use ~55% of the wall, capped to the requested seconds, floored at 8,
		// and never within 12s of the wall. For a 45s host this yields ~24s.
		$budget   = (int) floor( $host_limit * 0.55 );
		$budget   = min( $budget, max( 8, (int) $seconds ) );
		$budget   = min( $budget, $host_limit - 12 );
		$budget   = max( 8, $budget );
		$deadline = time() + $budget;

		// A per-item force flag asks for every destination to be sent to again,
		// whatever it holds. Nothing in the plugin sets it since 2.0.1; an item
		// queued by an older version may still carry it, and run_upload() now
		// honours it once for the whole upload rather than on every slice.
		$queue_now = $this->queue();
		$force     = ! empty( $queue_now[ $id ]['force'] );

		// Acquire the SAME atomic lock the background worker uses, so a browser
		// tick and the self-chaining worker can never run run_upload() for the
		// same backup at the same time (which would corrupt the shared encrypted
		// temp file). If another process holds it, report "working" and let the
		// browser poll again — the other worker is making progress.
		if ( ! $this->acquire_upload_lock() ) {
			$out['state']   = 'working';
			$out['pending'] = $this->pending_count();
			$p              = $this->progress();
			if ( is_array( $p ) && isset( $p['sent'], $p['total'] ) && (int) $p['total'] > 0 ) {
				$out['sent']  = (int) $p['sent'];
				$out['total'] = (int) $p['total'];
				$out['pct']   = (int) floor( $out['sent'] * 100 / $out['total'] );
				$out['file']  = isset( $p['file'] ) ? (string) $p['file'] : '';
				$out['dest']  = isset( $p['dest_label'] ) ? (string) $p['dest_label'] : '';
			}
			return $out;
		}

		$mine = true;
		try {
			$res  = $this->run_upload( $id, $force, $deadline );
			$mine = $this->owns_lock();
		} finally {
			// run_upload has persisted all progress/queue state; free the lock so
			// the next slice (browser or worker) can pick up immediately.
			$this->release_upload_lock();
		}

		// Stopped part-way because Cancel was pressed: nothing to record, and
		// nothing went wrong (2.0.1).
		if ( isset( $res['halted'] ) && 'cancelled' === $res['halted'] ) {
			$out['state']   = 'cancelled';
			$out['message'] = __( 'Upload cancelled.', 'dadsfam-backups' );
			return $out;
		}

		// Another worker took the lock while this one was held up by a storage
		// server. The upload is in its hands now, and so is the count of tries:
		// recording this one's result as well would count one failure twice
		// (2.0.1 — that is how three tries were once used up in four minutes).
		if ( ! $mine || ! empty( $res['halted'] ) ) {
			$out['state']   = 'working';
			$out['pending'] = $this->pending_count();
			return $out;
		}

		// Report where we are from the progress record (run_upload keeps it fresh).
		$p = $this->progress();
		if ( is_array( $p ) && isset( $p['id'] ) && $p['id'] === $id ) {
			$out['sent']  = isset( $p['sent'] ) ? (int) $p['sent'] : 0;
			$out['total'] = isset( $p['total'] ) ? (int) $p['total'] : 0;
			$out['file']  = isset( $p['file'] ) ? (string) $p['file'] : '';
			$out['dest']  = isset( $p['dest_label'] ) ? (string) $p['dest_label'] : '';
			$out['pct']   = ( $out['total'] > 0 ) ? (int) floor( $out['sent'] * 100 / $out['total'] ) : 0;
		}

		if ( ! empty( $res['in_progress'] ) ) {
			// More slices needed for this file — the browser will call again.
			$out['state']   = 'working';
			$out['pending'] = $this->pending_count();
			return $out;
		}

		// This file finished, was skipped, or failed: settle it exactly as the
		// background queue does, then report what is left.
		$outcome = $this->settle( $id, $res );
		$queue   = $this->queue();

		if ( 'gave_up' === $outcome ) {
			$out['state']   = 'error';
			$out['pending'] = count( $queue );
			$out['message'] = ! empty( $res['messages'] ) ? implode( '; ', $res['messages'] ) : __( 'The upload failed.', 'dadsfam-backups' );
			return $out;
		}

		$out['pending'] = count( $queue );
		if ( 0 === $out['pending'] ) {
			$out['state'] = 'done';
			return $out;
		}
		if ( 0 === $this->next_retry() ) {
			$out['state'] = 'working'; // Something else is ready; the browser asks again.
			return $out;
		}
		return $this->waiting_state( $out, $modern );
	}

	/**
	 * When the queue next has something to do, if all of it is waiting.
	 *
	 * @since 2.0.1
	 *
	 * @return int Unix time of the soonest next try when EVERY queued upload is
	 *             waiting for one; 0 when the queue is empty or something is
	 *             ready now.
	 */
	public function next_retry() {
		$now     = time();
		$soonest = 0;
		foreach ( (array) $this->queue() as $item ) {
			$next_try = isset( $item['next_try'] ) ? (int) $item['next_try'] : 0;
			if ( $next_try <= $now ) {
				return 0;
			}
			$soonest = ( 0 === $soonest ) ? $next_try : min( $soonest, $next_try );
		}
		return $soonest;
	}

	/**
	 * Shape a tick result for a queue that is waiting for its next try.
	 *
	 * @param array $out    The tick result so far.
	 * @param bool  $modern Whether the caller understands 'waiting'.
	 * @return array
	 */
	private function waiting_state( $out, $modern ) {
		$retry_at        = $this->next_retry();
		$retry_at        = $retry_at > 0 ? $retry_at : time() + 5;
		$out['pending']  = $this->pending_count();
		$out['waiting']  = true;
		$out['retry_at'] = $retry_at;
		$out['retry_in'] = max( 1, $retry_at - time() );
		$out['message']  = sprintf(
			/* translators: %s: a time of day, e.g. 5:02 pm */
			__( 'A destination did not answer. It will be tried again at %s — that happens by itself, so you can leave this page.', 'dadsfam-backups' ),
			wp_date( (string) get_option( 'time_format', 'H:i' ), $retry_at )
		);
		$out['state'] = $modern ? 'waiting' : 'error';
		return $out;
	}

	/**
	 * How long to wait before the next try, after a try that failed.
	 *
	 * Two minutes, then ten, then thirty: long enough apart to outlast a
	 * network wobble or a storage server restarting, which three tries half a
	 * minute apart never were.
	 *
	 * @param int $attempts Tries used so far (1 or more).
	 * @return int Seconds.
	 */
	private function retry_wait( $attempts ) {
		$steps = array(
			1 => 2 * MINUTE_IN_SECONDS,
			2 => 10 * MINUTE_IN_SECONDS,
			3 => 30 * MINUTE_IN_SECONDS,
		);
		$wait  = isset( $steps[ (int) $attempts ] ) ? $steps[ (int) $attempts ] : 30 * MINUTE_IN_SECONDS;

		/**
		 * Seconds to wait before the next try of a failed off-site upload.
		 *
		 * @since 2.0.1
		 *
		 * @param int $wait     Seconds.
		 * @param int $attempts Tries used so far.
		 */
		return max( 5, (int) apply_filters( 'dadsfam_backups_offsite_retry_wait', $wait, (int) $attempts ) );
	}

	/**
	 * Record how one upload run ended. The one place a try is counted, used by
	 * the browser-driven slices and the background queue alike (2.0.1).
	 *
	 * Any destination that failed puts the backup back in the queue for another
	 * try — including when another destination took it in the same run, which
	 * until 2.0.1 was called a success and the failed destination was never
	 * tried again. Destinations that already hold the backup are skipped on the
	 * next try; nothing is sent twice.
	 *
	 * @param string $id  Backup ID.
	 * @param array  $res Result of run_upload().
	 * @return string 'done', 'retry', 'gave_up', or 'gone' when the backup is no
	 *                longer queued (cancelled meanwhile).
	 */
	private function settle( $id, $res ) {
		// Re-read fresh: run_upload updates the queue item as it goes, and a
		// stale copy must not be written back over it.
		$queue = $this->queue();
		if ( ! isset( $queue[ $id ] ) ) {
			return 'gone';
		}

		if ( empty( $res['failed'] ) ) {
			// Sent, already there, or the archive no longer exists: done with it.
			unset( $queue[ $id ] );
			update_option( self::OPT_QUEUE, $queue, false );
			$this->clear_progress();
			return 'done';
		}

		$attempts = isset( $queue[ $id ]['attempts'] ) ? (int) $queue[ $id ]['attempts'] + 1 : 1;
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			unset( $queue[ $id ] );
			update_option( self::OPT_QUEUE, $queue, false );
			$this->clear_progress();

			// The encrypted working copy is of no further use, and it is as big
			// as the backup: do not leave it for the daily tidy-up.
			if ( class_exists( 'DadsFam_Backups_Filesystem' ) ) {
				$tmp = DadsFam_Backups_Filesystem::instance()->tmp_dir();
				foreach ( (array) glob( $tmp . '/' . $id . '*.enc' ) as $f ) {
					if ( is_file( $f ) ) {
						wp_delete_file( $f );
					}
				}
			}
			DadsFam_Backups_Logger::log( sprintf( /* translators: 1: backup id, 2: attempts */ __( 'Off-site upload of %1$s failed %2$d times — giving up. Fix the destination, then use “Send a backup off-site now” on the Off-site screen.', 'dadsfam-backups' ), $id, self::MAX_ATTEMPTS ), 'error' );
			return 'gave_up';
		}

		$wait                     = $this->retry_wait( $attempts );
		$queue[ $id ]['attempts'] = $attempts;
		$queue[ $id ]['next_try'] = time() + $wait;
		// A hard failure invalidates the byte offset this side kept. A
		// destination that can ask its server how far an upload got (S3, Google
		// Drive, OneDrive) picks up from there by itself on the next try. What
		// each destination holds is asked afresh as well: an upload whose last
		// reply was lost may turn out to be there, whole.
		unset( $queue[ $id ]['offsets'], $queue[ $id ]['probe'] );
		update_option( self::OPT_QUEUE, $queue, false );

		// Make sure something wakes the queue when the wait is over, with or
		// without a page open. Any cron run looks at the queue as well.
		wp_schedule_single_event( time() + $wait + 5, DADSFAM_BACKUPS_CRON_OFFSITE );

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: backup id, 2: time of day, 3: tries used, 4: tries allowed */
				__( 'Off-site upload of %1$s will be tried again at %2$s (try %3$d of %4$d used). What already arrived is not sent again.', 'dadsfam-backups' ),
				$id,
				wp_date( (string) get_option( 'time_format', 'H:i' ), time() + $wait ),
				$attempts,
				self::MAX_ATTEMPTS
			),
			'warning'
		);
		return 'retry';
	}

	/**
	 * Process everything in the queue (guarded against concurrent runs).
	 */
	public function process_queue() {
		if ( ! class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			return;
		}
		if ( $this->is_cancelled() ) {
			// A cancel was requested — clear everything and stop.
			$this->clear_cancel();
			update_option( self::OPT_QUEUE, array(), false );
			$this->clear_progress();
			$this->release_upload_lock( true );
			return;
		}
		if ( ! $this->has_enabled_destinations() ) {
			// Destinations were switched off after queueing — nothing to send.
			update_option( self::OPT_QUEUE, array(), false );
			return;
		}
		$queue = $this->queue();
		if ( empty( $queue ) ) {
			$this->clear_progress();
			return;
		}
		if ( ! $this->acquire_upload_lock() ) {
			return; // Another request is already uploading (atomic mutex; a killed process's lock auto-expires).
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- lifts the time limit for one slice of a long backup; the work is still bounded by its own deadline.
		}

		$now = time();
		foreach ( $queue as $id => $item ) {
			$next_try = isset( $item['next_try'] ) ? (int) $item['next_try'] : 0;
			if ( $next_try > $now ) {
				continue; // Waiting for its next try after a recent failure.
			}

			$res = $this->run_upload( $id );

			// Stopped part-way because Cancel was pressed, or because another
			// worker holds the lock now (this one was held up by a storage
			// server for longer than the lock lasts). Either way there is
			// nothing for this request to record (2.0.1).
			if ( ! empty( $res['halted'] ) || ! $this->owns_lock() ) {
				$this->release_upload_lock();
				return;
			}

			if ( ! empty( $res['in_progress'] ) ) {
				// The time budget for this request ran out mid-file. run_upload
				// has already saved the per-destination resume offset, so re-read
				// the queue fresh (don't write back our stale copy and wipe it),
				// then chain a background request to carry on immediately.
				$fresh = $this->queue();
				if ( isset( $fresh[ $id ] ) ) {
					$fresh[ $id ]['next_try'] = 0;
					update_option( self::OPT_QUEUE, $fresh, false );
				}
				$this->release_upload_lock(); // Let the follow-up in.
				if ( ! wp_next_scheduled( DADSFAM_BACKUPS_CRON_OFFSITE ) ) {
					wp_schedule_single_event( time() - 1, DADSFAM_BACKUPS_CRON_OFFSITE );
				}
				if ( function_exists( 'spawn_cron' ) ) {
					spawn_cron();
				}
				$this->nudge( true );
				return;
			}

			$this->settle( $id, $res );
			$this->refresh_lock();
		}

		$this->release_upload_lock();
	}

	/* ----------------------------------------------------------------- */
	/* Upload                                                             */
	/* ----------------------------------------------------------------- */

	/**
	 * Upload a backup now (used by the queue and by the manual "Upload now"
	 * button, which calls it synchronously).
	 *
	 * @param string   $id       Backup ID.
	 * @param bool     $force    Skip the "already off-site" check (explicit manual upload).
	 * @param int|null $deadline Explicit deadline (Unix ts) to stop a slice at; null = auto budget.
	 * @return array Result summary array( 'uploaded' => int, 'failed' => int, 'skipped' => int, 'in_progress' => bool, 'messages' => array ).
	 */
	public function run_upload( $id, $force = false, $deadline = null ) {
		// Transfers keep the upload lock alive only while an upload is in hand
		// (see keepalive()): a "Test it" or a listing must never touch it.
		$was             = $this->in_upload;
		$this->in_upload = true;
		try {
			return $this->do_upload( $id, $force, $deadline );
		} finally {
			$this->in_upload = $was;
		}
	}

	/**
	 * The work of run_upload().
	 *
	 * @param string   $id       Backup ID.
	 * @param bool     $force    Send to every destination again, whatever it holds.
	 * @param int|null $deadline Explicit deadline (Unix ts) to stop a slice at; null = auto budget.
	 * @return array As run_upload(), plus 'halted' => 'cancelled' | 'displaced'
	 *               when the run stopped part-way for one of those reasons and
	 *               there is nothing for the caller to record.
	 */
	private function do_upload( $id, $force, $deadline ) {
		$result = array(
			'uploaded'    => 0,
			'failed'      => 0,
			'skipped'     => 0,
			'in_progress' => false,
			'messages'    => array(),
		);

		if ( ! class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log( __( 'Off-site upload skipped: the free DadsFam Backups plugin is not available.', 'dadsfam-backups' ), 'error' );
			}
			return $result;
		}
		$fs      = DadsFam_Backups_Filesystem::instance();
		$id      = $fs->sanitize_id( $id );
		$archive = $fs->archive_path( $id );
		if ( ! is_file( $archive ) ) {
			DadsFam_Backups_Logger::log( sprintf( /* translators: id */ __( 'Off-site upload skipped: backup %s not found.', 'dadsfam-backups' ), $id ), 'warning' );
			return $result;
		}

		$settings    = dadsfam_backups_offsite_settings();
		$local_size  = (int) filesize( $archive );
		$remote_name = basename( $archive );
		$temp_enc    = '';

		// Will this upload go out encrypted? (Determines the remote file name.)
		$crypto        = $this->crypto();
		$will_encrypt  = ! empty( $settings['encryption']['enabled'] )
			&& '' !== $crypto && $crypto::available()
			&& '' !== (string) $settings['encryption']['passphrase'];
		$expected_name = $will_encrypt ? $remote_name . '.enc' : $remote_name;

		// Build the enabled destinations.
		$dests = array();
		foreach ( $settings['destinations'] as $key => $dcfg ) {
			if ( empty( $dcfg['enabled'] ) ) {
				continue;
			}
			$dest = $this->make( $key, $dcfg );
			if ( $dest ) {
				$dests[ $key ] = array( $dest, $dcfg );
			}
		}
		if ( empty( $dests ) ) {
			return $result;
		}

		// Per-destination state cached on the queue item, so repeated slices do
		// NOT re-probe every destination over the network each time (those HEAD
		// probes were consuming the entire time budget of every slice on slow
		// endpoints, starving encryption/upload to a crawl):
		//   dest_done — destinations this backup has fully reached already;
		//   probe     — the one-time "is it already there?" remote size result.
		$queue_now  = $this->queue();
		$was_queued = isset( $queue_now[ $id ] );
		$done_map   = ( isset( $queue_now[ $id ]['dest_done'] ) ) ? (array) $queue_now[ $id ]['dest_done'] : array();
		$probe_map  = ( isset( $queue_now[ $id ]['probe'] ) ) ? (array) $queue_now[ $id ]['probe'] : array();

		// Is this a fresh start or a chained/recovered slice of an upload
		// already underway? Only log the big announcements once.
		$prog     = $this->progress();
		$is_slice = is_array( $prog ) && isset( $prog['id'] ) && $prog['id'] === $id;

		// A forced upload (--force on the command line) sends to every
		// destination again, whatever it holds — once. It begins by forgetting
		// what an earlier run recorded; from then on the later slices of the
		// same forced upload keep their place like any other. Until 2.0.1 force
		// was applied afresh on every slice, so each one began every destination
		// from the first byte and a large forced upload could never arrive.
		if ( $force && ! $is_slice ) {
			$done_map  = array();
			$probe_map = array();
			$qq        = $this->queue();
			if ( isset( $qq[ $id ] ) ) {
				unset( $qq[ $id ]['dest_done'], $qq[ $id ]['probe'], $qq[ $id ]['offsets'] );
				update_option( self::OPT_QUEUE, $qq, false );
			}
		}

		$upload_path = $archive;
		$temp_enc    = '';

		// Resolve the slice deadline BEFORE any staging work. Background runs
		// used to reach encryption with a null deadline, so encryption ran
		// unbounded — and on hosts with a hard request kill limit the worker
		// was killed mid-file, losing that call's entire progress and starting
		// encryption over from zero on every attempt (the "progress climbs then
		// resets" crawl). Bounded slices always return and save their offset.
		$deadline = ( null !== $deadline ) ? (int) $deadline : $this->budget_deadline();

		// Idempotency: ask each destination whether it already holds this exact
		// backup (same name, matching size) and skip those — checked ONCE per
		// backup per destination, then cached on the queue item. A failed size
		// probe means "unknown": we upload.
		$todo  = array();
		$probe = array(); // Remote size per destination (reused as the resume point).
		foreach ( $dests as $key => $pair ) {
			list( $dest, ) = $pair;
			$this->keepalive(); // The checks below go out over the network, one destination after another.
			if ( ! empty( $done_map[ $key ] ) ) {
				++$result['skipped']; // Completed by an earlier slice/run.
				continue;
			}
			if ( ! $force && method_exists( $dest, 'remote_size' ) ) {
				if ( array_key_exists( $key, $probe_map ) ) {
					if ( -2 === (int) $probe_map[ $key ] ) {
						// A previous probe attempt DIED mid-request (the endpoint
						// hung and the host killed us). Never probe this endpoint
						// again for this backup — treat as unknown and upload.
						// One hanging endpoint may cost at most ONE slice, ever,
						// instead of wedging every slice in a kill/retry loop.
						$rs                = false;
						$probe_map[ $key ] = -1;
						$qq                = $this->queue();
						if ( isset( $qq[ $id ] ) ) {
							$qq[ $id ]['probe'] = $probe_map;
							update_option( self::OPT_QUEUE, $qq, false );
						}
					} else {
						$rs = ( -1 === (int) $probe_map[ $key ] ) ? false : (int) $probe_map[ $key ];
					}
				} else {
					// Persist an "attempt started" marker BEFORE the network call,
					// so if this request is killed while the probe hangs, the next
					// slice knows not to try again.
					$probe_map[ $key ] = -2;
					$qq                = $this->queue();
					if ( isset( $qq[ $id ] ) ) {
						$qq[ $id ]['probe'] = $probe_map;
						update_option( self::OPT_QUEUE, $qq, false );
					}
					$rs                = $dest->remote_size( $expected_name );
					$probe_map[ $key ] = ( false === $rs ) ? -1 : (int) $rs;
					$qq                = $this->queue();
					if ( isset( $qq[ $id ] ) ) {
						$qq[ $id ]['probe'] = $probe_map;
						update_option( self::OPT_QUEUE, $qq, false );
					}
				}
				$probe[ $key ] = $rs;
				$already       = false;
				if ( false !== $rs ) {
					// Encrypted output is always >= the plain archive; plain must match exactly.
					$already = $will_encrypt ? ( (int) $rs >= $local_size ) : ( (int) $rs === $local_size );
				}
				if ( $already ) {
					++$result['skipped'];
					DadsFam_Backups_Logger::log( sprintf( /* translators: 1: file 2: destination */ __( '%1$s is already at %2$s — nothing to upload.', 'dadsfam-backups' ), $expected_name, $dest->label() ), 'info' );
					$this->mark_dest_done( $id, $key );
					continue;
				}
			}
			$todo[ $key ] = $pair;
		}

		if ( ! empty( $todo ) ) {
			// Only log the big announcement once per backup.
			if ( ! $is_slice ) {
				DadsFam_Backups_Logger::log( sprintf( /* translators: 1: filename 2: size */ __( 'Starting off-site upload of %1$s (%2$s)…', 'dadsfam-backups' ), $remote_name, DadsFam_Backups_Filesystem::human_size( $local_size ) ), 'info' );
			}

			// Stage the payload. Encryption is local CPU work with the slice's
			// whole remaining budget — and because the destination probes above
			// are cached after the first slice, every later slice reaches this
			// point with zero network calls spent, so encryption runs at full
			// speed instead of one segment per slice.
			// Encrypt to a temp .enc file if enabled — RESUMABLY, so a large file
			// on a host with a hard request-time limit is encrypted across several
			// slices instead of timing out. We reuse the partial .enc between
			// slices and continue from the plaintext offset we reached.
			if ( ! empty( $settings['encryption']['enabled'] ) ) {
				if ( '' === $crypto || ! $crypto::available() ) {
					DadsFam_Backups_Logger::log( __( 'Off-site encryption is on but PHP libsodium is missing — uploading unencrypted.', 'dadsfam-backups' ), 'warning' );
				} elseif ( '' === (string) $settings['encryption']['passphrase'] ) {
					DadsFam_Backups_Logger::log( __( 'Off-site encryption is on but no passphrase is set — uploading unencrypted.', 'dadsfam-backups' ), 'warning' );
				} else {
					$temp_enc = $fs->tmp_dir() . '/' . $remote_name . '.enc';
					wp_mkdir_p( dirname( $temp_enc ) );

					// How far into the plaintext have we encrypted so far?
					$enc_offset = 0;
					$queue_now  = $this->queue();
					if ( isset( $queue_now[ $id ]['enc_offset'] ) ) {
						$enc_offset = (int) $queue_now[ $id ]['enc_offset'];
					}
					$enc_bytes = 0;
					if ( isset( $queue_now[ $id ]['enc_bytes'] ) ) {
						$enc_bytes = (int) $queue_now[ $id ]['enc_bytes'];
					}
					// If the partial file went missing, or offset is stale, restart.
					if ( $enc_offset > 0 && ! is_file( $temp_enc ) ) {
						$enc_offset = 0;
					}

					if ( $enc_offset < $local_size ) {
						// If this partial .enc was started by the slow pure-PHP
						// fallback (v2 header, no native sodium) and the fast
						// OpenSSL engine is available, throw the partial away and
						// re-encrypt fresh: seconds of OpenSSL work beat resuming
						// at ~0.3 MB/s for the rest of the file.
						if ( $enc_offset > 0 && is_file( $temp_enc )
							&& 'openssl' === $crypto::engine()
							&& ! extension_loaded( 'sodium' )
							&& (string) file_get_contents( $temp_enc, false, null, 0, 8 ) === $crypto::MAGIC_V2 ) {
							DadsFam_Backups_Logger::log( __( 'Discarding a partial encrypted file from the slow fallback engine — re-encrypting fresh with OpenSSL AES-256-GCM.', 'dadsfam-backups' ), 'info' );
							$enc_offset = 0;
							$enc_bytes  = 0;
						}
						if ( 0 === $enc_offset ) {
							$eng = $crypto::engine();
							if ( 'openssl' === $eng ) {
								DadsFam_Backups_Logger::log( __( 'Encrypting with OpenSSL AES-256-GCM (native libsodium is not enabled on this server — OpenSSL is just as fast).', 'dadsfam-backups' ), 'info' );
							} elseif ( 'sodium' === $eng && ! extension_loaded( 'sodium' ) ) {
								DadsFam_Backups_Logger::log( __( 'Warning: native libsodium AND OpenSSL AES-GCM are unavailable — encryption will use a very slow PHP fallback. Ask your host to enable the sodium or openssl PHP extension.', 'dadsfam-backups' ), 'warning' );
							}
						}
						// This resume-repair applies ONLY while encryption is
						// genuinely incomplete — a finished .enc must never be
						// touched here.
						clearstatcache();
						// If a previous call was KILLED mid-segment, the file has a
						// half-written trailing segment past the last checkpoint. Cut
						// it back to the checkpointed byte length (the end of a
						// complete segment) so appending resumes on a clean boundary.
						// Without a usable checkpoint, restart from scratch — never
						// append to an unverified partial file.
						if ( $enc_offset > 0 && is_file( $temp_enc ) ) {
							$cur_bytes = (int) filesize( $temp_enc );
							if ( $enc_bytes > 0 && $cur_bytes > $enc_bytes ) {
								$fh_fix = @fopen( $temp_enc, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- chunked read/write of a backup archive; WP_Filesystem only handles whole files and would exhaust memory.
								if ( $fh_fix && @ftruncate( $fh_fix, $enc_bytes ) ) {
									fclose( $fh_fix ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the chunked handle opened above.
								} else {
									if ( $fh_fix ) {
										fclose( $fh_fix ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the chunked handle opened above.
									}
									$enc_offset = 0;
								}
							} elseif ( $enc_bytes <= 0 || $cur_bytes < $enc_bytes ) {
								$enc_offset = 0;
							}
						}
						if ( 0 === $enc_offset && is_file( $temp_enc ) ) {
							@unlink( $temp_enc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a partial temp file this plugin created inside its own folder; a fresh start writes a fresh file.
						}

						// Encrypt within the SAME time budget as the upload slice.
						$enc_cb = function ( $done, $total, $enc_tell = 0 ) use ( $id, $remote_name ) {
							$this->write_progress(
								array(
									'id'         => $id,
									'file'       => $remote_name,
									'dest_label' => __( 'encrypting…', 'dadsfam-backups' ),
									'sent'       => (int) $done,
									'total'      => (int) $total,
									'phase'      => 'encrypt',
								),
								true
							);
							// Checkpoint DURING the call (throttled) so even a
							// process the host hard-kills loses only seconds of
							// encryption work, never the whole call's progress.
							static $last_ck = 0;
							if ( $enc_tell > 0 && time() - $last_ck >= 8 ) {
								$last_ck = time();
								$qc      = $this->queue();
								if ( isset( $qc[ $id ] ) ) {
									$qc[ $id ]['enc_offset'] = (int) $done;
									$qc[ $id ]['enc_bytes']  = (int) $enc_tell;
									update_option( self::OPT_QUEUE, $qc, false );
								}
							}
						};
						$enc    = $crypto::encrypt_file_resumable( $archive, $temp_enc, $settings['encryption']['passphrase'], $enc_offset, $deadline, $enc_cb );

						// Cancel pressed while this was encrypting: the working file
						// has been cleared away, and that is not a failure to report
						// (still less a reason to send the backup unencrypted).
						$halt = $this->halt_reason( $id, $was_queued );
						if ( '' !== $halt ) {
							$result['halted'] = $halt;
							return $result;
						}

						if ( is_wp_error( $enc ) ) {
							DadsFam_Backups_Logger::log( __( 'Encryption failed, uploading unencrypted: ', 'dadsfam-backups' ) . $enc->get_error_message(), 'warning' );
							@unlink( $temp_enc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
							$temp_enc = '';
							// Clear any saved enc offset so a retry starts clean.
							$queue_now = $this->queue();
							if ( isset( $queue_now[ $id ]['enc_offset'] ) || isset( $queue_now[ $id ]['enc_bytes'] ) ) {
								unset( $queue_now[ $id ]['enc_offset'], $queue_now[ $id ]['enc_bytes'] );
								update_option( self::OPT_QUEUE, $queue_now, false );
							}
						} elseif ( empty( $enc['done'] ) ) {
							// Ran out of time mid-encryption — save where we got to
							// and yield; the browser calls the next slice to continue.
							$queue_now = $this->queue();
							if ( isset( $queue_now[ $id ] ) ) {
								$queue_now[ $id ]['enc_offset'] = (int) $enc['offset'];
								$queue_now[ $id ]['enc_bytes']  = isset( $enc['bytes'] ) ? (int) $enc['bytes'] : 0;
								update_option( self::OPT_QUEUE, $queue_now, false );
							}
							$result['in_progress'] = true;
							return $result; // Same file, next slice continues encrypting.
						} else {
							// Encryption finished. Sanity-check the result before we
							// ever upload it: a correct v2 file is always LARGER than
							// the plaintext (magic + per-segment headers + per-chunk
							// auth tags). If it's implausibly small, something went
							// wrong (e.g. a killed/raced write) — discard and restart
							// encryption from scratch rather than upload a corrupt,
							// undecryptable file.
							clearstatcache();
							$enc_size = is_file( $temp_enc ) ? (int) filesize( $temp_enc ) : 0;
							$min_ok   = ( $local_size > 0 ) ? max( 41, (int) floor( $local_size * 0.5 ) ) : 41;
							if ( $enc_size < $min_ok ) {
								DadsFam_Backups_Logger::log(
									sprintf(
										/* translators: 1: encrypted size 2: source size */
										__( 'Encrypted file looked corrupt (%1$s from a %2$s backup) — discarding and re-encrypting.', 'dadsfam-backups' ),
										DadsFam_Backups_Filesystem::human_size( $enc_size ),
										DadsFam_Backups_Filesystem::human_size( $local_size )
									),
									'warning'
								);
								@unlink( $temp_enc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
								$temp_enc  = '';
								$queue_now = $this->queue();
								if ( isset( $queue_now[ $id ]['enc_offset'] ) ) {
									unset( $queue_now[ $id ]['enc_offset'] );
									update_option( self::OPT_QUEUE, $queue_now, false );
								}
								$result['in_progress'] = true;
								return $result; // Retry from a clean slate next slice.
							}

							// Looks good — record completion so we don't redo it.
							$queue_now = $this->queue();
							if ( isset( $queue_now[ $id ] ) ) {
								$queue_now[ $id ]['enc_offset'] = $local_size;
								$queue_now[ $id ]['enc_bytes']  = $enc_size;
								update_option( self::OPT_QUEUE, $queue_now, false );
							}
						}
					}

					if ( '' !== $temp_enc && is_file( $temp_enc ) ) {
						$upload_path = $temp_enc;
						$remote_name = $remote_name . '.enc';
					}
				}
			}

			$up_size = (int) filesize( $upload_path );
			$queue   = $this->queue(); // For reading any per-destination resume offsets.

			foreach ( $todo as $key => $pair ) {
				// Cancel pressed, or another worker holds the lock now: do not
				// start on the next destination (2.0.1).
				$halt = $this->halt_reason( $id, $was_queued );
				if ( '' !== $halt ) {
					$result['halted'] = $halt;
					break;
				}
				$this->keepalive();

				list( $dest, $dcfg ) = $pair;
				$label               = $dest->label();

				// Progress reporting keeps the dashboard bar moving and the
				// short upload lock alive.
				$cb = function ( $sent, $total ) use ( $id, $key, $label, $remote_name ) {
					$this->write_progress(
						array(
							'id'         => $id,
							'file'       => $remote_name,
							'dest'       => $key,
							'dest_label' => $label,
							'sent'       => (int) $sent,
							'total'      => (int) $total,
						)
					);
				};

				if ( method_exists( $dest, 'upload_resume' ) ) {
					// Where to resume from, in order of trust:
					//   1. the offset our own last slice recorded for THIS
					//      destination (authoritative — it's what we actually sent);
					//   2. otherwise the live remote size from the skip-check probe.
					// The destination's upload_resume() does the one real check
					// against the server and restarts itself if they disagree, so
					// we do NOT re-verify here — re-verifying broke uploads to
					// servers that can't stat a partially-written file.
					$start        = 0;
					$saved_offset = ( isset( $queue[ $id ]['offsets'][ $key ] ) ) ? (int) $queue[ $id ]['offsets'][ $key ] : 0;

					if ( $saved_offset > 0 && $saved_offset < $up_size ) {
						$start = $saved_offset;
					} elseif ( ! $force && isset( $probe[ $key ] ) && false !== $probe[ $key ] ) {
						$rs = (int) $probe[ $key ];
						if ( $rs > 0 && $rs < $up_size ) {
							$start = $rs;
						}
					}

					if ( $start > 0 && ! $is_slice ) {
						DadsFam_Backups_Logger::log( sprintf( /* translators: 1: file 2: dest 3: done 4: total */ __( 'Resuming off-site upload of %1$s to %2$s from %3$s of %4$s.', 'dadsfam-backups' ), $remote_name, $label, DadsFam_Backups_Filesystem::human_size( $start ), DadsFam_Backups_Filesystem::human_size( $up_size ) ), 'info' );
					}

					$res = $dest->upload_resume( $upload_path, $remote_name, $start, $deadline, $cb );

					// The destination stopped because it was asked to, or Cancel
					// arrived while it worked. Leave everything as it stands: a
					// cancel has already cleared the queue and the working files
					// (so an error from here would only be noise in the log), and
					// a replaced worker's upload belongs to its replacement.
					$halt = $this->halt_reason( $id, $was_queued );
					if ( '' !== $halt ) {
						$result['halted'] = $halt;
						break;
					}

					if ( is_array( $res ) && empty( $res['done'] ) ) {
						// Time budget exhausted mid-file — record exactly how far
						// we got for THIS destination so the next slice verifies
						// and continues from there, then chain immediately.
						$new_offset = (int) $res['offset'];

						// Safety net: if a slice made no forward progress at all
						// (the server keeps forcing a restart, or the transfer is
						// wedged), don't loop forever — count stalls and bail out
						// with a real error after a few, so the user sees it.
						$queue     = $this->queue();
						$prev_off  = isset( $queue[ $id ]['offsets'][ $key ] ) ? (int) $queue[ $id ]['offsets'][ $key ] : 0;
						$stall_key = $key . '_stall';
						$stalls    = isset( $queue[ $id ]['offsets'][ $stall_key ] ) ? (int) $queue[ $id ]['offsets'][ $stall_key ] : 0;

						if ( $new_offset <= $prev_off ) {
							++$stalls;
						} else {
							$stalls = 0; // Made progress — reset the stall counter.
						}

						if ( $stalls >= 3 ) {
							// Give up on this file cleanly rather than loop.
							++$result['failed'];
							$result['messages'][] = $label . ': ' . __( 'upload could not make progress', 'dadsfam-backups' );
							/**
							 * Fires when a copy does not reach a destination.
							 *
							 * @since 2.1.0
							 *
							 * @param string $id  Backup ID.
							 * @param string $key Destination key (s3, ftp, sftp, gdrive, onedrive).
							 */
							do_action( 'dadsfam_backups_offsite_trouble', $id, $key );
							DadsFam_Backups_Logger::log( sprintf( /* translators: 1: file 2: dest */ __( 'Off-site upload of %1$s to %2$s got no further in three goes in a row, so it was stopped for now.', 'dadsfam-backups' ), $remote_name, $label ), 'error' );
							if ( isset( $queue[ $id ]['offsets'] ) ) {
								unset( $queue[ $id ]['offsets'][ $key ], $queue[ $id ]['offsets'][ $stall_key ] );
								update_option( self::OPT_QUEUE, $queue, false );
							}
							continue; // Move on; this destination is marked failed.
						}

						$result['in_progress'] = true;
						if ( isset( $queue[ $id ] ) ) {
							if ( ! isset( $queue[ $id ]['offsets'] ) || ! is_array( $queue[ $id ]['offsets'] ) ) {
								$queue[ $id ]['offsets'] = array();
							}
							$queue[ $id ]['offsets'][ $key ]       = $new_offset;
							$queue[ $id ]['offsets'][ $stall_key ] = $stalls;
							update_option( self::OPT_QUEUE, $queue, false );
						}
						$this->write_progress(
							array(
								'id'         => $id,
								'file'       => $remote_name,
								'dest'       => $key,
								'dest_label' => $label,
								'sent'       => $new_offset,
								'total'      => $up_size,
							),
							true
						);
						break;
					}

					// This destination finished (or errored) — clear its saved offset.
					$queue = $this->queue();
					if ( isset( $queue[ $id ]['offsets'] ) ) {
						unset( $queue[ $id ]['offsets'][ $key ], $queue[ $id ]['offsets'][ $key . '_stall' ] );
						update_option( self::OPT_QUEUE, $queue, false );
					}
				} else {
					$res  = $dest->upload( $upload_path, $remote_name, $cb );
					$halt = $this->halt_reason( $id, $was_queued );
					if ( '' !== $halt ) {
						$result['halted'] = $halt;
						break;
					}
				}

				if ( is_wp_error( $res ) ) {
					++$result['failed'];
					$result['messages'][] = $label . ': ' . $res->get_error_message();
					/** This action is documented in includes/class-dfb-offsite.php */
					do_action( 'dadsfam_backups_offsite_trouble', $id, $key );
					DadsFam_Backups_Logger::log( sprintf( /* translators: 1: dest 2: error */ __( 'Off-site upload to %1$s failed: %2$s', 'dadsfam-backups' ), $label, $res->get_error_message() ), 'error' );
					continue;
				}
				++$result['uploaded'];
				$this->mark_dest_done( $id, $key );
				DadsFam_Backups_Logger::log( sprintf( /* translators: 1: dest 2: file */ __( 'Backup uploaded to %1$s (%2$s).', 'dadsfam-backups' ), $label, $remote_name ), 'success' );

				// Remote retention for this destination.
				$keep = isset( $dcfg['retention'] ) ? (int) $dcfg['retention'] : 0;
				if ( DadsFam_Backups_Retention::active( $keep ) ) {
					$this->keepalive();
					$ret = $dest->apply_retention( $keep );
					if ( is_wp_error( $ret ) ) {
						DadsFam_Backups_Logger::log( sprintf( /* translators: dest */ __( 'Remote retention on %s could not run.', 'dadsfam-backups' ), $label ), 'warning' );
					}
				}
			}

			// Clean up the temp encrypted copy — but NOT mid-upload (the next
			// slice must reuse the exact same ciphertext) and NOT when a
			// destination failed with retries pending (the retry reuses it
			// instead of re-encrypting the whole file). The janitor protects
			// queued .enc files and sweeps any that end up abandoned.
			if ( '' !== $temp_enc && file_exists( $temp_enc ) && empty( $result['in_progress'] ) && empty( $result['halted'] ) && 0 === $result['failed'] ) {
				@unlink( $temp_enc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
			}
		}

		// Halted part-way (Cancel, or replaced by another worker): nothing to
		// tidy, delete or record from here.
		if ( ! empty( $result['halted'] ) ) {
			return $result;
		}

		// Nothing below applies while a resumable upload is mid-file — the
		// next slice finishes the job and lands here properly.
		if ( ! empty( $result['in_progress'] ) ) {
			return $result;
		}

		// Optionally remove the local archive once it's confirmed off-site
		// everywhere (freshly uploaded or verified already there). Two layers:
		// the counting rule (no failures, something confirmed, nothing mid-
		// flight), AND an explicit roll-call — EVERY enabled destination must
		// be recorded as holding this backup. With several off-sites enabled
		// (e.g. OneDrive + S3), the local copy is only removed after the LAST
		// one is confirmed.
		if ( ! empty( $settings['delete_local_after_upload'] ) && 0 === $result['failed'] && ( $result['uploaded'] + $result['skipped'] ) > 0 ) {
			$final_q    = $this->queue();
			$final_done = ( isset( $final_q[ $id ]['dest_done'] ) ) ? (array) $final_q[ $id ]['dest_done'] : array();
			$all_done   = ! empty( $dests );
			foreach ( $dests as $dcheck => $dpair ) {
				if ( empty( $final_done[ $dcheck ] ) ) {
					$all_done = false;
					break;
				}
			}
			if ( $all_done && class_exists( 'DadsFam_Backups_Pins' ) && DadsFam_Backups_Pins::is_pinned( $id ) ) {
				// Pinned (1.14.0): someone asked for this one to stay on the server.
				DadsFam_Backups_Logger::log( sprintf( /* translators: id */ __( 'Local copy of %s kept after upload because it is pinned.', 'dadsfam-backups' ), $id ), 'info' );
			} elseif ( $all_done ) {
				$fs->delete_backup( $id );
				DadsFam_Backups_Logger::log( sprintf( /* translators: id */ __( 'Local copy of %s removed after successful off-site upload.', 'dadsfam-backups' ), $id ), 'info' );
			}
		}

		if ( $result['uploaded'] > 0 ) {
			// The remote picture changed — refresh the dashboard panel's cache
			// next time it is viewed.
			delete_transient( self::T_INVENTORY );
		}

		// This backup's upload is over (one way or another) — drop its progress.
		$p = $this->progress();
		if ( is_array( $p ) && isset( $p['id'] ) && $p['id'] === $id ) {
			$this->clear_progress();
		}

		// Only record a "last upload" when something was actually attempted —
		// a pure already-there skip should not overwrite real history.
		if ( ( $result['uploaded'] + $result['failed'] ) > 0 ) {
			update_option(
				'dadsfam_backups_offsite_last_upload',
				array(
					'id'       => $id,
					'time'     => time(),
					'uploaded' => $result['uploaded'],
					'failed'   => $result['failed'],
					'messages' => $result['messages'],
				),
				false
			);
		}

		return $result;
	}

	/* ----------------------------------------------------------------- */
	/* Remote inventory (for the dashboard off-site panel)                */
	/* ----------------------------------------------------------------- */

	/**
	 * List the backups sitting at every enabled destination.
	 *
	 * @param bool $force Skip the 15-minute cache and query live.
	 * @return array dest_key => array( 'label' => string, 'error' => string, 'files' => array of array( name, size, mtime ) ).
	 */
	public function remote_inventory( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::T_INVENTORY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$settings = dadsfam_backups_offsite_settings();
		$out      = array();
		foreach ( $settings['destinations'] as $key => $dcfg ) {
			if ( empty( $dcfg['enabled'] ) ) {
				continue;
			}
			$dest = $this->make( $key, $dcfg );
			if ( ! $dest || ! method_exists( $dest, 'list_remote' ) ) {
				continue;
			}
			$files       = $dest->list_remote();
			$out[ $key ] = array(
				'label' => $dest->label(),
				'error' => is_wp_error( $files ) ? $files->get_error_message() : '',
				'files' => is_wp_error( $files ) ? array() : $files,
			);
		}

		set_transient( self::T_INVENTORY, $out, 15 * MINUTE_IN_SECONDS );
		update_option( self::OPT_INV_TIME, time(), false );

		// A fresh, complete picture of every destination is the perfect moment
		// to drop queue entries whose file is verifiably already off-site.
		$this->reconcile_queue( $out );

		return $out;
	}

	/**
	 * Remove queued backups that are already present (with a sane size) at
	 * EVERY enabled destination — e.g. stale entries replayed from pre-1.1.0
	 * cron events for backups that were uploaded manually long ago.
	 *
	 * Plays safe: if any destination could not be read, nothing is removed.
	 *
	 * @param array $inventory Fresh output of remote_inventory().
	 */
	private function reconcile_queue( $inventory ) {
		$queue = $this->queue();
		if ( empty( $queue ) || empty( $inventory ) || ! is_array( $inventory ) ) {
			return;
		}
		foreach ( $inventory as $info ) {
			if ( ! empty( $info['error'] ) ) {
				return; // Can't verify everywhere — don't touch the queue.
			}
		}

		$fs      = class_exists( 'DadsFam_Backups_Filesystem' ) ? DadsFam_Backups_Filesystem::instance() : null;
		$changed = false;

		foreach ( $queue as $id => $item ) {
			$local      = ( $fs && is_file( $fs->archive_path( $id ) ) ) ? (int) filesize( $fs->archive_path( $id ) ) : 0;
			$everywhere = true;

			foreach ( $inventory as $info ) {
				$found = false;
				foreach ( (array) $info['files'] as $f ) {
					$name = isset( $f['name'] ) ? (string) $f['name'] : '';
					if ( $name !== $id . '.zip' && $name !== $id . '.zip.enc' ) {
						continue;
					}
					$size = isset( $f['size'] ) ? (int) $f['size'] : 0;
					if ( $local > 0 ) {
						// Plain must match exactly; encrypted is always >= the plain archive.
						$found = ( $name === $id . '.zip' ) ? ( $size === $local ) : ( $size >= $local );
					} else {
						// Local copy is gone (e.g. delete-after-upload) — presence with content is enough.
						$found = ( $size > 0 );
					}
					if ( $found ) {
						break;
					}
				}
				if ( ! $found ) {
					$everywhere = false;
					break;
				}
			}

			if ( $everywhere ) {
				unset( $queue[ $id ] );
				$changed = true;
				DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Backup %s is already at every off-site destination — removed from the upload queue.', 'dadsfam-backups' ), $id ), 'info' );
			}
		}

		if ( $changed ) {
			update_option( self::OPT_QUEUE, $queue, false );
		}
	}

	/**
	 * The cached inventory only (never touches the network).
	 *
	 * @return array|null Null when no cache exists.
	 */
	public function remote_inventory_cached() {
		$cached = get_transient( self::T_INVENTORY );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * When the cached inventory was last refreshed (0 if never).
	 *
	 * @return int Unix timestamp.
	 */
	public function inventory_time() {
		return (int) get_option( self::OPT_INV_TIME, 0 );
	}
}

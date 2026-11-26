<?php
/**
 * REST API — drive backups from an AI assistant, a monitor, or another site.
 *
 * Namespace: dadsfam-backups/v1
 *
 * WHAT IS DELIBERATELY *NOT* HERE, AND WHY
 * ----------------------------------------
 * This surface is intentionally small. Every route below is either a read, or
 * an action whose worst case is "you wasted some disk". Anything whose worst
 * case is "the site is gone" or "the attacker has your data" stays out:
 *
 *  - RESTORE. A restore overwrites a live site. Behind an API key that is one
 *    call from flattening a client's business. It stays in wp-admin, behind a
 *    human who had to log in and click. There is no safe version of this route.
 *  - DOWNLOAD. The archive is the whole site plus the whole database. An API
 *    caller that can download it does not need to hack anything else. The
 *    existing signed-token download (DadsFam_Backups_Download) already covers humans.
 *  - SETTINGS WRITE. Settings hold off-site credentials (S3 keys, FTP, SFTP).
 *    Writing them via API is a credential-injection path — point the backups
 *    at an attacker's bucket and the site exfiltrates itself, nightly.
 *  - DELETE. An attacker who can delete backups can destroy the safety net
 *    first and the site second. Retention already prunes; a human can delete.
 *  - TICK. The engine is single-writer by design (see the mutex in
 *    DadsFam_Backups_Engine::tick() and the 1.2.6–1.2.10 changelog). It drives itself from
 *    the shutdown heartbeat and cron. Another driver adds no speed and invites
 *    exactly the concurrency class of bug those releases closed.
 *
 * Every route declares a real permission_callback. None of them is
 * __return_true. If you are reading this while adding a route: don't.
 *
 * @package DadsFam_Backups
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

class DadsFam_Backups_REST {

	/**
	 * REST namespace.
	 */
	const NS = 'dadsfam-backups/v1';

	/**
	 * Minimum seconds between API-initiated backup starts.
	 */
	const START_COOLDOWN = 30;

	/**
	 * Minimum seconds between verifies of the same archive. Verification
	 * SHA-256s the whole file; on a multi-GB archive that is real CPU. The
	 * cooldown stops a loop of calls pinning the box.
	 */
	const VERIFY_COOLDOWN = 20;

	/**
	 * Singleton instance.
	 *
	 * @var DadsFam_Backups_REST
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_REST
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Permissions                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Capability required to read backup state.
	 *
	 * Defaults to the same capability the admin UI uses. Filter it if you want
	 * a read-only monitoring account:
	 *
	 *     add_filter( 'dadsfam_backups_rest_capability_read', function () { return 'edit_posts'; } );
	 *
	 * @return string
	 */
	private function cap_read() {
		return (string) apply_filters( 'dadsfam_backups_rest_capability_read', apply_filters( 'dadsfam_backups_capability', 'manage_options' ) );
	}

	/**
	 * Capability required to start or verify a backup.
	 *
	 * @return string
	 */
	private function cap_write() {
		return (string) apply_filters( 'dadsfam_backups_rest_capability_write', apply_filters( 'dadsfam_backups_capability', 'manage_options' ) );
	}

	/**
	 * Permission callback: read routes.
	 *
	 * @return true|WP_Error
	 */
	public function can_read() {
		return current_user_can( $this->cap_read() ) ? true : $this->denied();
	}

	/**
	 * Permission callback: write routes.
	 *
	 * @return true|WP_Error
	 */
	public function can_write() {
		return current_user_can( $this->cap_write() ) ? true : $this->denied();
	}

	/**
	 * Build a permission error. 401 when nobody is authenticated (the caller
	 * can fix it by sending credentials), 403 when they are but lack the
	 * capability (sending credentials again will not help).
	 *
	 * @return WP_Error
	 */
	private function denied() {
		$logged_in = is_user_logged_in();
		return new WP_Error(
			'dadsfam_backups_forbidden',
			$logged_in
				? __( 'Your account is not allowed to manage backups.', 'dadsfam-backups' )
				: __( 'You must be authenticated to manage backups.', 'dadsfam-backups' ),
			array( 'status' => $logged_in ? 403 : 401 )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Routes                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Register all routes.
	 */
	public function register_routes() {

		$id_arg = array(
			'id' => array(
				'description'       => __( 'Backup ID, e.g. dadsfam_backups_20260717_132351_ab299e4d.', 'dadsfam-backups' ),
				'type'              => 'string',
				'required'          => true,
				'validate_callback' => array( $this, 'validate_id' ),
				'sanitize_callback' => array( $this, 'sanitize_id_arg' ),
			),
		);

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_status' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);

		register_rest_route(
			self::NS,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_health' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);

		register_rest_route(
			self::NS,
			'/backups',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_backups' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => array(
					'limit' => array(
						'description'       => __( 'Maximum number of backups to return.', 'dadsfam-backups' ),
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 200,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/backups/(?P<id>[A-Za-z0-9_\-]{1,64})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_backup_get' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => $id_arg,
			)
		);

		register_rest_route(
			self::NS,
			'/backup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_backup_start' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'components' => array(
						'description' => __( 'Optional component override. Omit to use the saved settings.', 'dadsfam-backups' ),
						'type'        => 'object',
						'required'    => false,
						'properties'  => array(
							'database' => array( 'type' => 'boolean' ),
							'plugins'  => array( 'type' => 'boolean' ),
							'themes'   => array( 'type' => 'boolean' ),
							'uploads'  => array( 'type' => 'boolean' ),
							'content'  => array( 'type' => 'boolean' ),
							'core'     => array( 'type' => 'boolean' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/backup/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_backup_cancel' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		register_rest_route(
			self::NS,
			'/verify/(?P<id>[A-Za-z0-9_\-]{1,64})',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_verify' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => $id_arg,
			)
		);

		register_rest_route(
			self::NS,
			'/history',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_history' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => array(
					'limit' => array(
						'description'       => __( 'Maximum number of history entries to return (newest first).', 'dadsfam-backups' ),
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 50,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/log',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_log' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => array(
					'limit' => array(
						'description'       => __( 'Maximum number of log entries to return (newest first).', 'dadsfam-backups' ),
						'type'              => 'integer',
						'default'           => 25,
						'minimum'           => 1,
						'maximum'           => 300,
						'sanitize_callback' => 'absint',
					),
					'level' => array(
						'description'       => __( 'Only return entries at this level.', 'dadsfam-backups' ),
						'type'              => 'string',
						'required'          => false,
						'enum'              => array( 'info', 'success', 'warning', 'error' ),
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Arg validation                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Validate a backup ID. Belt and braces: the route regex already
	 * constrains it, but args can also arrive via the query string.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	public function validate_id( $value ) {
		return is_string( $value ) && (bool) preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $value );
	}

	/**
	 * Sanitise a backup ID through the filesystem class, which is the same
	 * path-traversal guard the rest of the plugin uses.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function sanitize_id_arg( $value ) {
		return DadsFam_Backups_Filesystem::instance()->sanitize_id( (string) $value );
	}

	/* ------------------------------------------------------------------ */
	/* Route handlers                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * GET /status — what the engine is doing right now.
	 *
	 * Read-only: this never advances the job. The engine drives itself.
	 *
	 * @return WP_REST_Response
	 */
	public function route_status() {
		$engine  = DadsFam_Backups_Engine::instance();
		$running = $engine->is_running();
		$job     = get_option( DADSFAM_BACKUPS_OPT_JOB, false );

		$out = array(
			'running' => (bool) $running,
			'job'     => null,
			'last'    => null,
		);

		if ( is_array( $job ) && ! empty( $job['id'] ) ) {
			$out['job'] = array(
				'id'         => (string) $job['id'],
				'type'       => isset( $job['type'] ) ? (string) $job['type'] : '',
				'stage'      => isset( $job['stage'] ) ? (string) $job['stage'] : '',
				'progress'   => isset( $job['progress'] ) ? (int) $job['progress'] : 0,
				'message'    => isset( $job['message'] ) ? (string) $job['message'] : '',
				'created'    => isset( $job['created'] ) ? (int) $job['created'] : 0,
				'updated'    => isset( $job['updated'] ) ? (int) $job['updated'] : 0,
				'components' => isset( $job['components'] ) ? array_map( 'boolval', (array) $job['components'] ) : array(),
				'error'      => ! empty( $job['error'] ) ? (string) $job['error'] : '',
				'stale'      => ( ! $running && ! in_array( isset( $job['stage'] ) ? $job['stage'] : '', array( 'complete', 'error' ), true ) ),
			);
		}

		$last = get_option( 'dadsfam_backups_last_result', false );
		if ( is_array( $last ) && ! empty( $last['id'] ) ) {
			$out['last'] = $this->shape_meta( $last['id'], $last );
		}

		return rest_ensure_response( $out );
	}

	/**
	 * GET /health — is this site actually able to take a backup right now?
	 *
	 * Answers the question you want answered BEFORE you trust a schedule.
	 * Returns booleans and counts only — never credentials, never paths that
	 * would help an attacker map the filesystem.
	 *
	 * @return WP_REST_Response
	 */
	public function route_health() {
		$fs       = DadsFam_Backups_Filesystem::instance();
		$dir      = $fs->dir();
		$settings = dadsfam_backups_get_settings();

		$zip_ok      = class_exists( 'ZipArchive' );
		$dir_ok      = is_dir( $dir ) && is_writable( $dir );
		$htaccess_ok = is_file( $dir . '/.htaccess' );
		$free        = @disk_free_space( $dir );
		$free        = ( false === $free ) ? null : (int) $free;

		$backups   = $fs->list_backups();
		$total     = 0;
		$largest   = 0;
		foreach ( $backups as $meta ) {
			$size     = isset( $meta['size'] ) ? (int) $meta['size'] : 0;
			$total   += $size;
			$largest  = max( $largest, $size );
		}

		// Enough room for another one like the last one, plus 20% headroom?
		$space_ok = ( null === $free ) ? null : ( $free > (int) ( $largest * 1.2 ) );

		$issues = array();
		if ( ! $zip_ok ) {
			$issues[] = __( 'PHP ZipArchive is missing — backups cannot run. Ask your host to enable the PHP zip extension.', 'dadsfam-backups' );
		}
		if ( ! $dir_ok ) {
			$issues[] = __( 'The backup directory is missing or not writable.', 'dadsfam-backups' );
		}
		if ( ! $htaccess_ok ) {
			$issues[] = __( 'The backup directory has no .htaccess deny rule. Deactivate and reactivate the plugin to recreate it.', 'dadsfam-backups' );
		}
		if ( false === $space_ok ) {
			$issues[] = __( 'Free disk space is low relative to the size of your last backup.', 'dadsfam-backups' );
		}
		$history      = DadsFam_Backups_History::instance()->all();
		$offsite_only = empty( $backups ) && $this->kept_offsite_by_choice( $history );
		if ( empty( $backups ) && ! $offsite_only ) {
			$issues[] = __( 'There are no backups stored on this server.', 'dadsfam-backups' );
		}

		$last_done = 0;
		foreach ( $history as $entry ) {
			$last_done = max( $last_done, isset( $entry['completed'] ) ? (int) $entry['completed'] : 0 );
		}

		$next_free = (int) wp_next_scheduled( 'dadsfam_backups_scheduled_backup' );

		/**
		 * Next scheduled run contributed by an add-on (the Pro schedule, for
		 * example). Add-ons return their own timestamp rather than this plugin
		 * reaching into their internals by name.
		 *
		 * @param int $timestamp Unix timestamp, or 0 when nothing is scheduled.
		 */
		$next_addon = (int) apply_filters( 'dadsfam_backups_addon_next_scheduled', 0 );

		$next_runs = array_filter( array( $next_free, $next_addon ) );
		$next_run  = $next_runs ? min( $next_runs ) : 0;

		return rest_ensure_response(
			array(
				'ready'                 => ( $zip_ok && $dir_ok ),
				'zip_available'         => $zip_ok,
				'dir_writable'          => $dir_ok,
				'dir_protected'         => $htaccess_ok,
				'disk_free_bytes'       => $free,
				'disk_free_human'       => ( null === $free ) ? null : DadsFam_Backups_Filesystem::human_size( $free ),
				'space_for_next'        => $space_ok,
				'backup_count'          => count( $backups ),
				// 1.15.5: true when the server holds none because each backup
				// is removed once it is safely off-site, as set up to do.
				'kept_offsite_only'     => $offsite_only,
				'backups_total_size'    => DadsFam_Backups_Filesystem::human_size( $total ),
				'history_count'         => count( $history ),
				'last_backup_at'        => $last_done,
				'last_backup_age_hours' => $last_done ? round( ( time() - $last_done ) / HOUR_IN_SECONDS, 1 ) : null,
				'next_scheduled_at'     => $next_run,
				'next_scheduled_date'   => $next_run ? gmdate( 'c', $next_run ) : '',
				'running'               => DadsFam_Backups_Engine::instance()->is_running(),
				'schedule_enabled'      => ! empty( $settings['schedule_enabled'] ),
				'schedule_freq'         => isset( $settings['schedule_freq'] ) ? (string) $settings['schedule_freq'] : '',
				'retention'             => isset( $settings['retention'] ) ? (int) $settings['retention'] : 0,
				'components'            => isset( $settings['components'] ) ? array_map( 'boolval', (array) $settings['components'] ) : array(),
				'plugin_version'        => defined( 'DADSFAM_BACKUPS_VERSION' ) ? DADSFAM_BACKUPS_VERSION : '',
				'pro_active'            => ( class_exists( 'DFBP_License' ) && method_exists( 'DFBP_License', 'instance' ) )
					? (bool) DFBP_License::instance()->is_active()
					: false,
				'issues'                => $issues,
			)
		);
	}

	/**
	 * GET /backups — list what actually exists on disk.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function route_backups( $request ) {
		$limit = self::limit( $request, 20, 200 );
		$out   = array();

		foreach ( DadsFam_Backups_Filesystem::instance()->list_backups() as $id => $meta ) {
			$out[] = $this->shape_meta( $id, $meta );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return rest_ensure_response(
			array(
				'count'   => count( $out ),
				'backups' => $out,
			)
		);
	}

	/**
	 * GET /backups/{id} — one backup's metadata.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_backup_get( $request ) {
		$id   = (string) $request->get_param( 'id' );
		$meta = DadsFam_Backups_Filesystem::instance()->get_meta( $id );

		if ( empty( $meta ) ) {
			return new WP_Error(
				'dadsfam_backups_not_found',
				__( 'No backup with that ID.', 'dadsfam-backups' ),
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response( $this->shape_meta( $id, $meta ) );
	}

	/**
	 * POST /backup — start one.
	 *
	 * Returns immediately with the job ID. The engine finishes the work on its
	 * own; poll /status. Do not expect a completed backup when this returns.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_backup_start( $request ) {
		$cooldown = get_transient( 'dadsfam_backups_rest_start_cooldown' );
		if ( false !== $cooldown ) {
			return new WP_Error(
				'dadsfam_backups_cooldown',
				__( 'A backup was started through the API moments ago. Wait a few seconds and check /status first.', 'dadsfam-backups' ),
				array( 'status' => 429 )
			);
		}

		$components = $request->get_param( 'components' );
		$components = is_array( $components ) ? array_map( 'boolval', $components ) : null;

		$result = DadsFam_Backups_Engine::instance()->start( 'manual', $components );
		if ( is_wp_error( $result ) ) {
			$code = ( 'dadsfam_backups_busy' === $result->get_error_code() ) ? 409 : 500;
			$result->add_data( array( 'status' => $code ) );
			return $result;
		}

		set_transient( 'dadsfam_backups_rest_start_cooldown', 1, self::START_COOLDOWN );

		// Audit trail. On a client site you want to know a backup was started
		// by an API caller and which account did it, not just that it happened.
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: WordPress username */
				__( 'Backup started via the REST API (by %s).', 'dadsfam-backups' ),
				$this->actor()
			),
			'info'
		);

		$job = get_option( DADSFAM_BACKUPS_OPT_JOB, array() );

		return rest_ensure_response(
			array(
				'started' => true,
				'id'      => is_array( $job ) && isset( $job['id'] ) ? (string) $job['id'] : '',
				'message' => __( 'Backup started. Poll /dadsfam-backups/v1/status for progress — the engine finishes on its own.', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * POST /backup/cancel — stop the running backup.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_backup_cancel( $request ) {
		if ( ! DadsFam_Backups_Engine::instance()->is_running() ) {
			return new WP_Error(
				'dadsfam_backups_not_running',
				__( 'No backup is currently running.', 'dadsfam-backups' ),
				array( 'status' => 409 )
			);
		}

		DadsFam_Backups_Engine::instance()->cancel();
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: WordPress username */
				__( 'Backup cancelled via the REST API (by %s).', 'dadsfam-backups' ),
				$this->actor()
			),
			'warning'
		);

		return rest_ensure_response(
			array(
				'cancelled' => true,
				'message'   => __( 'Backup cancelled.', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * POST /verify/{id} — open the archive and check it is actually intact.
	 *
	 * This is the route that matters. "The plugin said it succeeded" is not
	 * the same claim as "the file has been opened, its structure checked, and
	 * its fingerprint matched". A backup you have never verified is a hope.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_verify( $request ) {
		$id = (string) $request->get_param( 'id' );

		$key = 'dadsfam_backups_rest_verify_' . md5( $id );
		if ( false !== get_transient( $key ) ) {
			return new WP_Error(
				'dadsfam_backups_cooldown',
				__( 'That backup was verified moments ago. Verification hashes the whole archive — give it a few seconds.', 'dadsfam-backups' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $key, 1, self::VERIFY_COOLDOWN );

		$result = DadsFam_Backups_Filesystem::instance()->verify_backup( $id );

		$checks = array();
		foreach ( (array) $result['checks'] as $c ) {
			$checks[] = array(
				'label' => isset( $c['label'] ) ? (string) $c['label'] : '',
				'pass'  => ! empty( $c['pass'] ),
				'note'  => isset( $c['note'] ) ? (string) $c['note'] : '',
			);
		}

		if ( ! empty( $result['ok'] ) ) {
			/* translators: 1: backup id, 2: username */
			$message = __( 'Backup %1$s passed verification via the REST API (by %2$s).', 'dadsfam-backups' );
		} else {
			/* translators: 1: backup id, 2: username */
			$message = __( 'Backup %1$s FAILED verification via the REST API (by %2$s).', 'dadsfam-backups' );
		}
		DadsFam_Backups_Logger::log(
			sprintf( $message, $id, $this->actor() ),
			! empty( $result['ok'] ) ? 'success' : 'error'
		);

		return rest_ensure_response(
			array(
				'id'     => $id,
				'ok'     => ! empty( $result['ok'] ),
				'checks' => $checks,
			)
		);
	}

	/**
	 * GET /log — recent activity, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function route_log( $request ) {
		$limit = self::limit( $request, 25, 300 );
		$level = $request->get_param( 'level' );
		$out   = array();

		foreach ( DadsFam_Backups_Logger::get() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$entry_level = isset( $entry['level'] ) ? (string) $entry['level'] : 'info';
			if ( $level && $entry_level !== $level ) {
				continue;
			}
			$out[] = array(
				'time'    => isset( $entry['time'] ) ? (int) $entry['time'] : 0,
				'date'    => isset( $entry['time'] ) ? gmdate( 'c', (int) $entry['time'] ) : '',
				'level'   => $entry_level,
				'message' => isset( $entry['message'] ) ? (string) $entry['message'] : '',
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return rest_ensure_response(
			array(
				'count'   => count( $out ),
				'entries' => $out,
			)
		);
	}

	/**
	 * GET /history — every backup this site has ever completed, whether or
	 * not the file still exists locally.
	 *
	 * This answers the question /backups cannot on sites that upload
	 * off-site and delete the local copy: "what backups have I actually
	 * made, and where did they go?" The archive may live in a bucket; the
	 * receipt lives here.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function route_history( $request ) {
		$limit = self::limit( $request, 20, 50 );
		$fs    = DadsFam_Backups_Filesystem::instance();
		$out   = array();

		foreach ( DadsFam_Backups_History::instance()->all() as $id => $entry ) {
			$out[] = array(
				'id'             => (string) $entry['id'],
				'created'        => (int) $entry['created'],
				'completed'      => (int) $entry['completed'],
				'completed_date' => $entry['completed'] ? gmdate( 'c', (int) $entry['completed'] ) : '',
				'type'           => (string) $entry['type'],
				'size'           => (int) $entry['size'],
				'size_human'     => DadsFam_Backups_Filesystem::human_size( (int) $entry['size'] ),
				'file_count'     => (int) $entry['file_count'],
				'db_rows'        => (int) $entry['db_rows'],
				'components'     => (array) $entry['components'],
				'has_checksum'   => ! empty( $entry['checksum'] ),
				'uploads'        => (array) $entry['uploads'],
				'still_local'    => is_file( $fs->archive_path( (string) $entry['id'] ) ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return rest_ensure_response(
			array(
				'count'   => count( $out ),
				'entries' => $out,
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Whether an empty backups folder is the plan rather than a problem.
	 *
	 * With "delete the local copy once it is safely off-site" switched on,
	 * the folder empties after every upload; that is working as intended.
	 * It only counts as intended while the newest backup did reach off-site
	 * storage, so a site whose uploads have stopped is still flagged.
	 *
	 * @param array $history History entries, newest first.
	 * @return bool
	 */
	private function kept_offsite_by_choice( array $history ) {
		if ( ! function_exists( 'dadsfam_backups_offsite_settings' ) ) {
			return false;
		}
		$settings = dadsfam_backups_offsite_settings();
		if ( empty( $settings['delete_local_after_upload'] ) ) {
			return false;
		}
		$newest = reset( $history );
		return is_array( $newest ) && ! empty( $newest['uploads'] );
	}

	/**
	 * The `limit` a list route should use.
	 *
	 * The default and maximum declared with each route are only applied by
	 * the REST server. The AI abilities call these handlers directly, so the
	 * handler has to apply them itself: a missing limit used to arrive as 0
	 * and stop every list after its first entry.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param int             $fallback The route's declared default.
	 * @param int             $max      The route's declared maximum.
	 * @return int
	 */
	private static function limit( $request, $fallback, $max ) {
		$limit = (int) $request->get_param( 'limit' );
		if ( $limit < 1 ) {
			$limit = (int) $fallback;
		}
		return min( (int) $max, $limit );
	}

	/**
	 * Shape a backup's stored metadata into a stable, safe API response.
	 *
	 * Whitelist, not blacklist: we name the fields we return rather than
	 * dumping the stored array. Stored metadata includes absolute server
	 * paths, and future versions may add more. A whitelist cannot leak a
	 * field that did not exist when it was written.
	 *
	 * @param string $id   Backup ID.
	 * @param array  $meta Stored metadata.
	 * @return array
	 */
	private function shape_meta( $id, $meta ) {
		$size = isset( $meta['size'] ) ? (int) $meta['size'] : 0;

		return array(
			'id'                   => (string) $id,
			'created'              => isset( $meta['created'] ) ? (int) $meta['created'] : 0,
			'created_date'         => isset( $meta['created'] ) ? gmdate( 'c', (int) $meta['created'] ) : '',
			'completed'            => isset( $meta['completed'] ) ? (int) $meta['completed'] : 0,
			'duration'             => ( isset( $meta['completed'], $meta['created'] ) && $meta['completed'] > $meta['created'] )
				? (int) $meta['completed'] - (int) $meta['created']
				: 0,
			'type'                 => isset( $meta['type'] ) ? (string) $meta['type'] : '',
			'size'                 => $size,
			'size_human'           => DadsFam_Backups_Filesystem::human_size( $size ),
			'file_count'           => isset( $meta['file_count'] ) ? (int) $meta['file_count'] : 0,
			'db_rows'              => isset( $meta['db_rows'] ) ? (int) $meta['db_rows'] : 0,
			'components'           => isset( $meta['components'] ) ? array_map( 'boolval', (array) $meta['components'] ) : array(),
			'has_checksum'         => ! empty( $meta['checksum'] ),
			// Since 1.2.10 the engine opens and structurally checks every
			// archive during finalise, and destroys any that fail — so a
			// completed backup from 1.2.10+ has, as a matter of fact, passed
			// verification at creation time. This exposes that fact.
			'verified_at_creation' => (
				! empty( $meta['completed'] )
				&& ! empty( $meta['version'] )
				&& version_compare( (string) $meta['version'], '1.2.10', '>=' )
			),
			'exists'               => ! empty( $meta['exists'] ) || is_file( DadsFam_Backups_Filesystem::instance()->archive_path( $id ) ),
			'plugin'               => isset( $meta['plugin'] ) ? (string) $meta['plugin'] : '',
			'version'              => isset( $meta['version'] ) ? (string) $meta['version'] : '',
		);
	}

	/**
	 * Describe the current caller for the audit log.
	 *
	 * @return string
	 */
	private function actor() {
		$user = wp_get_current_user();
		if ( $user && $user->exists() ) {
			return $user->user_login;
		}
		return __( 'an unknown account', 'dadsfam-backups' );
	}
}

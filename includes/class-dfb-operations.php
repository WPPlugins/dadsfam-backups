<?php
/**
 * DadsFam Backups — Operations layer.
 *
 * A thin, UI-independent façade over the plugin. Every method takes a plain
 * array and returns a plain array (or WP_Error), with no echoing, no nonces and
 * no wp_die(), so it is safe to call from a machine context — in particular the
 * WordPress Abilities API, which is how an AI assistant connected through an MCP
 * plugin (such as WPVibe) discovers and runs these actions on the site.
 *
 * Where the plugin already exposes an operation through its REST controller,
 * this class delegates to that controller rather than duplicating the logic, so
 * the REST API and the AI interface can never drift apart. Cooldowns, audit
 * logging and busy-checks therefore apply identically to both.
 *
 * Security model: the ability layer gates every call behind a permission
 * callback using the plugin's own capability filters, so only administrators
 * (or whatever `dadsfam_backups_capability` is filtered to) reach this class. Read methods
 * never return stored credentials.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stateless operations façade. All methods are static.
 */
class DadsFam_Backups_Operations {

	/**
	 * Unwrap whatever a REST route handler returned into a plain array.
	 *
	 * @param mixed $result WP_REST_Response, WP_Error or array.
	 * @return array|WP_Error
	 */
	private static function unwrap( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result instanceof WP_REST_Response ) {
			return (array) $result->get_data();
		}
		return (array) $result;
	}

	/**
	 * Build a WP_REST_Request carrying the given parameters, so the existing
	 * route handlers can be reused unchanged.
	 *
	 * @param array $params Key/value parameters.
	 * @return WP_REST_Request
	 */
	private static function request( array $params = array() ) {
		$req = new WP_REST_Request( 'GET', '/' . DadsFam_Backups_REST::NS );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return $req;
	}

	/**
	 * Is a backup running right now, and what was the last one?
	 *
	 * @return array|WP_Error
	 */
	public static function get_status() {
		return self::unwrap( DadsFam_Backups_REST::instance()->route_status() );
	}

	/**
	 * Environment health checks: writable backup directory, archive support,
	 * disk space, cron, and so on.
	 *
	 * @return array|WP_Error
	 */
	public static function get_health() {
		return self::unwrap( DadsFam_Backups_REST::instance()->route_health() );
	}

	/**
	 * List the backups stored on this site, newest first.
	 *
	 * @param array $input { @type int $per_page @type int $page }
	 * @return array|WP_Error
	 */
	public static function list_backups( array $input = array() ) {
		$params = array();
		if ( isset( $input['per_page'] ) ) {
			$params['per_page'] = min( 100, max( 1, absint( $input['per_page'] ) ) );
		}
		if ( isset( $input['page'] ) ) {
			$params['page'] = max( 1, absint( $input['page'] ) );
		}
		return self::unwrap( DadsFam_Backups_REST::instance()->route_backups( self::request( $params ) ) );
	}

	/**
	 * Details of one backup by its id.
	 *
	 * @param array $input { @type string $id }
	 * @return array|WP_Error
	 */
	public static function get_backup( array $input ) {
		$id = isset( $input['id'] ) ? sanitize_text_field( (string) $input['id'] ) : '';
		if ( '' === $id ) {
			return new WP_Error( 'dadsfam_backups_bad_id', 'A backup id is required.', array( 'status' => 400 ) );
		}
		return self::unwrap( DadsFam_Backups_REST::instance()->route_backup_get( self::request( array( 'id' => $id ) ) ) );
	}

	/**
	 * Start a backup now.
	 *
	 * @param array $input { @type array $components Optional component toggles. }
	 * @return array|WP_Error
	 */
	public static function start_backup( array $input = array() ) {
		$params = array();
		if ( isset( $input['components'] ) && is_array( $input['components'] ) ) {
			$allowed = array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' );
			$comp    = array();
			foreach ( $input['components'] as $k => $v ) {
				$k = sanitize_key( (string) $k );
				if ( in_array( $k, $allowed, true ) ) {
					$comp[ $k ] = (bool) $v;
				}
			}
			if ( ! empty( $comp ) ) {
				$params['components'] = $comp;
			}
		}
		return self::unwrap( DadsFam_Backups_REST::instance()->route_backup_start( self::request( $params ) ) );
	}

	/**
	 * Cancel the backup that is currently running.
	 *
	 * @return array|WP_Error
	 */
	public static function cancel_backup() {
		return self::unwrap( DadsFam_Backups_REST::instance()->route_backup_cancel( self::request() ) );
	}

	/**
	 * Verify a stored backup archive is readable and intact.
	 *
	 * @param array $input { @type string $id }
	 * @return array|WP_Error
	 */
	public static function verify_backup( array $input ) {
		$id = isset( $input['id'] ) ? sanitize_text_field( (string) $input['id'] ) : '';
		if ( '' === $id ) {
			return new WP_Error( 'dadsfam_backups_bad_id', 'A backup id is required.', array( 'status' => 400 ) );
		}
		return self::unwrap( DadsFam_Backups_REST::instance()->route_verify( self::request( array( 'id' => $id ) ) ) );
	}

	/**
	 * Recent backup history entries.
	 *
	 * @param array $input { @type int $per_page @type int $page }
	 * @return array|WP_Error
	 */
	public static function get_history( array $input = array() ) {
		$params = array();
		if ( isset( $input['per_page'] ) ) {
			$params['per_page'] = min( 100, max( 1, absint( $input['per_page'] ) ) );
		}
		if ( isset( $input['page'] ) ) {
			$params['page'] = max( 1, absint( $input['page'] ) );
		}
		return self::unwrap( DadsFam_Backups_REST::instance()->route_history( self::request( $params ) ) );
	}

	/**
	 * Recent lines from the plugin's own activity log.
	 *
	 * @param array $input { @type int $lines }
	 * @return array|WP_Error
	 */
	public static function get_log( array $input = array() ) {
		$params = array();
		if ( isset( $input['lines'] ) ) {
			$params['lines'] = min( 500, max( 1, absint( $input['lines'] ) ) );
		}
		return self::unwrap( DadsFam_Backups_REST::instance()->route_log( self::request( $params ) ) );
	}

	/**
	 * Fields the operations layer may read or write, with their sanitisers.
	 * Mirrors the plugin's own settings screen. Performance-tuning fields
	 * (tick_seconds, tick_files, tick_bytes, db_batch) are deliberately
	 * writable so an assistant can throttle a struggling site.
	 *
	 * @return array<string,callable>
	 */
	private static function writable_fields(): array {
		return array(
			'schedule_enabled'    => static fn( $v ) => $v ? 1 : 0,
			'schedule_freq'       => static function ( $v ) {
				$v = sanitize_key( (string) $v );
				return in_array( $v, array( 'daily', 'weekly', 'monthly' ), true ) ? $v : 'weekly';
			},
			'schedule_time'       => static function ( $v ) {
				$v = trim( (string) $v );
				return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : '03:00';
			},
			'retention'           => static fn( $v ) => max( 0, min( 500, absint( $v ) ) ),
			'exclusions'          => static fn( $v ) => sanitize_textarea_field( (string) $v ),
			'email_enabled'       => static fn( $v ) => $v ? 1 : 0,
			'email_to'            => static fn( $v ) => sanitize_email( (string) $v ),
			'email_on'            => static function ( $v ) {
				$v = sanitize_key( (string) $v );
				return in_array( $v, array( 'all', 'fail' ), true ) ? $v : 'fail';
			},
			'email_download_link' => static fn( $v ) => $v ? 1 : 0,
			'dl_link_hours'       => static fn( $v ) => max( 1, min( 720, absint( $v ) ) ),
			'dl_link_single_use'  => static fn( $v ) => $v ? 1 : 0,
			'tick_seconds'        => static fn( $v ) => max( 5, min( 120, absint( $v ) ) ),
			'tick_files'          => static fn( $v ) => max( 10, min( 5000, absint( $v ) ) ),
			'tick_bytes'          => static fn( $v ) => max( 1048576, absint( $v ) ),
			'db_batch'            => static fn( $v ) => max( 10, min( 5000, absint( $v ) ) ),
		);
	}

	/**
	 * Current settings, plus the next scheduled run in human form.
	 *
	 * @return array
	 */
	public static function get_settings(): array {
		$s = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, array() );
		$s = is_array( $s ) ? wp_parse_args( $s, dadsfam_backups_default_settings() ) : dadsfam_backups_default_settings();

		return array(
			'settings'   => $s,
			'next_run'   => DadsFam_Backups_Scheduler::instance()->next_run_human(),
			'components' => isset( $s['components'] ) ? array_map( 'intval', (array) $s['components'] ) : array(),
		);
	}

	/**
	 * Update one or more settings. Only the keys supplied are changed. When a
	 * schedule field changes the cron event is rebuilt, exactly as the settings
	 * screen does.
	 *
	 * @param array $input Partial settings.
	 * @return array|WP_Error
	 */
	public static function update_settings( array $input ) {
		if ( ! current_user_can( self::capability() ) ) {
			return new WP_Error( 'dadsfam_backups_forbidden', 'You do not have permission to change backup settings.', array( 'status' => 403 ) );
		}

		$existing = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, array() );
		$existing = is_array( $existing ) ? wp_parse_args( $existing, dadsfam_backups_default_settings() ) : dadsfam_backups_default_settings();
		$merged   = $existing;
		$changed  = array();

		foreach ( self::writable_fields() as $key => $sanitize ) {
			if ( array_key_exists( $key, $input ) ) {
				$merged[ $key ] = $sanitize( $input[ $key ] );
				$changed[]      = $key;
			}
		}

		// Components are a nested map of on/off switches.
		if ( isset( $input['components'] ) && is_array( $input['components'] ) ) {
			$allowed = array_keys( dadsfam_backups_default_settings()['components'] );
			foreach ( $input['components'] as $k => $v ) {
				$k = sanitize_key( (string) $k );
				if ( in_array( $k, $allowed, true ) ) {
					$merged['components'][ $k ] = $v ? 1 : 0;
				}
			}
			$changed[] = 'components';
		}

		if ( empty( $changed ) ) {
			return new WP_Error( 'dadsfam_backups_no_changes', 'No recognised settings were supplied to update.', array( 'status' => 400 ) );
		}

		update_option( DADSFAM_BACKUPS_OPT_SETTINGS, $merged, false );

		// Rebuild the cron event if anything about the schedule moved.
		if ( array_intersect( $changed, array( 'schedule_enabled', 'schedule_freq', 'schedule_time' ) ) ) {
			DadsFam_Backups_Scheduler::instance()->reschedule();
		}

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: comma-separated list of setting names */
				__( 'Backup settings updated via the AI interface (%s).', 'dadsfam-backups' ),
				implode( ', ', $changed )
			),
			'info'
		);

		return array(
			'updated'  => $changed,
			'settings' => $merged,
			'next_run' => DadsFam_Backups_Scheduler::instance()->next_run_human(),
		);
	}

	/**
	 * The capability required to operate the plugin, honouring the plugin's own
	 * filter so a site that has re-mapped it stays consistent.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' );
	}

	/* --------------------------------------------------------------------- */
	/* Off-site storage                                                      */
	/* --------------------------------------------------------------------- */

	/**
	 * Which off-site destinations exist, and whether each is connected.
	 *
	 * Connection tokens and secrets are never returned — only whether a
	 * destination is set up.
	 *
	 * @return array
	 */
	public static function list_destinations(): array {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return array( 'destinations' => array() );
		}
		$offsite  = DadsFam_Backups_Offsite::instance();
		$settings = dadsfam_backups_offsite_settings();
		$out      = array();

		foreach ( $offsite->drivers() as $key => $info ) {
			$cfg         = isset( $settings['destinations'][ $key ] ) ? (array) $settings['destinations'][ $key ] : array();
			$out[ $key ] = array(
				'key'       => $key,
				'label'     => isset( $info['label'] ) ? $info['label'] : $key,
				'connected' => ! empty( $cfg['refresh_token'] ) || ! empty( $cfg['host'] ) || ! empty( $cfg['bucket'] ),
				'enabled'   => ! empty( $cfg['enabled'] ),
				'folder'    => isset( $cfg['folder'] ) ? (string) $cfg['folder'] : '',
				'retention' => isset( $cfg['retention'] ) ? (int) $cfg['retention'] : 0,
			);
		}
		return array(
			'destinations' => array_values( $out ),
			'pending'      => $offsite->pending_count(),
		);
	}

	/**
	 * Send a backup off-site.
	 *
	 * Queues it and starts the background worker; the upload then continues on
	 * its own. Use get-offsite-status to follow it.
	 *
	 * @param array $input id.
	 * @return array|WP_Error
	 */
	public static function upload_backup( array $input ) {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$id = isset( $input['id'] ) ? sanitize_text_field( (string) $input['id'] ) : '';
		if ( '' === $id ) {
			return new WP_Error( 'dadsfam_backups_no_id', __( 'Which backup should be sent off-site?', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$offsite = DadsFam_Backups_Offsite::instance();
		$offsite->clear_cancel();
		$queued = $offsite->queue_backup( $id, true );
		if ( is_wp_error( $queued ) ) {
			return $queued;
		}
		$offsite->kick_background();

		return array(
			'queued'  => true,
			'id'      => $id,
			'pending' => $offsite->pending_count(),
			'message' => __( 'Queued and uploading in the background.', 'dadsfam-backups' ),
		);
	}

	/**
	 * How the off-site upload is going.
	 *
	 * @return array
	 */
	public static function offsite_status(): array {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return array( 'available' => false );
		}
		$offsite  = DadsFam_Backups_Offsite::instance();
		$progress = $offsite->progress();

		return array(
			'available' => true,
			'pending'   => $offsite->pending_count(),
			'progress'  => is_array( $progress ) ? $progress : array(),
		);
	}

	/**
	 * Every backup that could be restored — on this site and off-site.
	 *
	 * @param array $input refresh.
	 * @return array|WP_Error
	 */
	public static function list_restore_points( array $input = array() ) {
		if ( ! class_exists( 'DadsFam_Backups_Cloud_Restore' ) || ! dadsfam_backups_offsite_active() ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$refresh = ! empty( $input['refresh'] );
		return array( 'restore_points' => DadsFam_Backups_Cloud_Restore::instance()->list_restore_points( $refresh ) );
	}

	/**
	 * Start pulling an off-site backup back onto this site.
	 *
	 * This only downloads. Restoring stays a separate, deliberate step that a
	 * person takes themselves.
	 *
	 * @param array $input destination, file, passphrase.
	 * @return array|WP_Error
	 */
	public static function pull_from_cloud( array $input ) {
		if ( ! class_exists( 'DadsFam_Backups_Cloud_Restore' ) || ! dadsfam_backups_offsite_active() ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( self::capability() ) ) {
			return new WP_Error( 'dadsfam_backups_forbidden', __( 'You do not have permission to download backups.', 'dadsfam-backups' ), array( 'status' => 403 ) );
		}

		$engine = DadsFam_Backups_Cloud_Restore::instance();
		$res    = $engine->start(
			isset( $input['destination'] ) ? (string) $input['destination'] : '',
			isset( $input['file'] ) ? (string) $input['file'] : '',
			isset( $input['passphrase'] ) ? (string) $input['passphrase'] : ''
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Move it along once so the first call shows real progress.
		$engine->tick( 10 );
		return array( 'state' => $engine->get_state() );
	}

	/**
	 * Report on a cloud download, advancing it by one slice.
	 *
	 * @return array|WP_Error
	 */
	public static function cloud_pull_status() {
		if ( ! class_exists( 'DadsFam_Backups_Cloud_Restore' ) || ! dadsfam_backups_offsite_active() ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$engine = DadsFam_Backups_Cloud_Restore::instance();
		if ( $engine->is_running() ) {
			$engine->tick( 10 );
		}
		return array( 'state' => $engine->get_state() );
	}

	/* --------------------------------------------------------------------- */
	/* Managing what is stored                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Delete one backup from this server.
	 *
	 * @param array $input id, confirm.
	 * @return array|WP_Error
	 */
	public static function delete_backup( array $input ) {
		$id = isset( $input['id'] ) ? (string) $input['id'] : '';
		if ( '' === $id ) {
			return new WP_Error( 'dadsfam_backups_no_id', __( 'Which backup should be deleted?', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		// Deleting a backup cannot be undone, so it takes a deliberate yes.
		if ( empty( $input['confirm'] ) ) {
			return new WP_Error(
				'dadsfam_backups_confirm',
				__( 'Deleting a backup cannot be undone. Check with the person which backup they mean, then call this again with confirm set to true.', 'dadsfam-backups' ),
				array( 'status' => 400 )
			);
		}

		$fs   = DadsFam_Backups_Filesystem::instance();
		$meta = $fs->get_meta( $id );
		if ( ! $meta ) {
			return new WP_Error( 'dadsfam_backups_not_found', __( 'No backup with that ID is stored on this site.', 'dadsfam-backups' ), array( 'status' => 404 ) );
		}

		$offsite = self::offsite();
		$copies  = 0;
		if ( $offsite ) {
			$summary = $offsite->summary();
			$copies  = (int) $summary['copies'];
		}

		$fs->delete_backup( $id );
		DadsFam_Backups_Logger::log(
			sprintf( /* translators: %s: backup id */ __( 'Backup %s deleted.', 'dadsfam-backups' ), $id ),
			'info'
		);

		return array(
			'deleted'        => true,
			'id'             => $id,
			'remaining'      => count( $fs->list_backups() ),
			'offsite_copies' => $copies,
		);
	}

	/**
	 * A private, time-limited link for downloading a backup.
	 *
	 * @param array $input id, hours.
	 * @return array|WP_Error
	 */
	public static function get_download_link( array $input ) {
		$id = isset( $input['id'] ) ? (string) $input['id'] : '';
		if ( '' === $id ) {
			return new WP_Error( 'dadsfam_backups_no_id', __( 'Which backup should the link be for?', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		if ( ! DadsFam_Backups_Filesystem::instance()->get_meta( $id ) ) {
			return new WP_Error( 'dadsfam_backups_not_found', __( 'No backup with that ID is stored on this site.', 'dadsfam-backups' ), array( 'status' => 404 ) );
		}

		$hours = isset( $input['hours'] ) ? max( 1, (int) $input['hours'] ) : null;
		$url   = DadsFam_Backups_Download::create_link( $id, null === $hours ? null : $hours * HOUR_IN_SECONDS );
		if ( '' === $url ) {
			return new WP_Error( 'dadsfam_backups_no_link', __( 'A download link could not be created for that backup.', 'dadsfam-backups' ), array( 'status' => 500 ) );
		}

		return array(
			'url'           => $url,
			'id'            => $id,
			'expires_hours' => null === $hours ? (int) dadsfam_backups_get_settings()['dl_link_hours'] : $hours,
			'note'          => __( 'Anyone with this link can download the backup until it expires. Share it the way you would share the backup itself.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Look on the server for backup files that are not in the list yet.
	 *
	 * @return array
	 */
	public static function scan_for_backups() {
		$res = DadsFam_Backups_Import::instance()->scan_server();
		$n   = isset( $res['found'] ) ? (int) $res['found'] : 0;
		return array(
			'found'   => $n,
			'total'   => count( DadsFam_Backups_Filesystem::instance()->list_backups() ),
			'message' => $n > 0
				? sprintf(
					/* translators: %s: number of backups */
					_n( 'Found %s backup on the server and added it to the list.', 'Found %s backups on the server and added them to the list.', $n, 'dadsfam-backups' ),
					number_format_i18n( $n )
				)
				: __( 'Nothing new. Any DadsFam backup .zip sitting in the backups folder is already listed.', 'dadsfam-backups' ),
		);
	}

	/**
	 * How much room the backups are taking up.
	 *
	 * @return array
	 */
	public static function get_storage_usage(): array {
		$fs      = DadsFam_Backups_Filesystem::instance();
		$backups = $fs->list_backups();
		$bytes   = 0;
		foreach ( $backups as $meta ) {
			$bytes += isset( $meta['size'] ) ? (int) $meta['size'] : 0;
		}

		$free = @disk_free_space( $fs->dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable on some hosts; false is handled.
		$out  = array(
			'count'      => count( $backups ),
			'bytes'      => $bytes,
			'human'      => DadsFam_Backups_Filesystem::human_size( $bytes ),
			'folder'     => $fs->dir(),
			'retention'  => (int) dadsfam_backups_get_settings()['retention'],
			'free_bytes' => false === $free ? null : (int) $free,
			'free_human' => false === $free ? null : DadsFam_Backups_Filesystem::human_size( (int) $free ),
		);

		$offsite = self::offsite();
		if ( $offsite ) {
			$summary                = $offsite->summary();
			$out['offsite_copies']  = (int) $summary['copies'];
			$out['offsite_pending'] = (int) $summary['pending'];
		}
		return $out;
	}

	/* --------------------------------------------------------------------- */
	/* Schedule                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * When the next automatic backup is due.
	 *
	 * @return array
	 */
	public static function get_schedule(): array {
		$settings = dadsfam_backups_get_settings();
		$next     = wp_next_scheduled( DadsFam_Backups_Scheduler::HOOK_RUN );

		return array(
			'enabled'    => ! empty( $settings['schedule_enabled'] ),
			'frequency'  => (string) $settings['schedule_freq'],
			'time'       => (string) $settings['schedule_time'],
			'next_run'   => $next ? (int) $next : null,
			'next_run_h' => DadsFam_Backups_Scheduler::instance()->next_run_human(),
			'retention'  => (int) $settings['retention'],
			'cron_ok'    => (bool) $next || empty( $settings['schedule_enabled'] ),
		);
	}

	/**
	 * Rebuild the schedule when its cron event has gone missing.
	 *
	 * @return array
	 */
	public static function fix_schedule(): array {
		DadsFam_Backups_Scheduler::instance()->reschedule();
		$next = wp_next_scheduled( DadsFam_Backups_Scheduler::HOOK_RUN );
		return array(
			'rescheduled' => true,
			'next_run'    => $next ? (int) $next : null,
			'next_run_h'  => DadsFam_Backups_Scheduler::instance()->next_run_human(),
			'message'     => $next
				? __( 'The schedule was rebuilt and the next run is booked.', 'dadsfam-backups' )
				: __( 'The schedule is switched off, so nothing was booked. Turn scheduled backups on first.', 'dadsfam-backups' ),
		);
	}

	/* --------------------------------------------------------------------- */
	/* Housekeeping                                                          */
	/* --------------------------------------------------------------------- */

	/**
	 * Empty the activity log.
	 *
	 * @return array
	 */
	public static function clear_log(): array {
		DadsFam_Backups_Logger::clear();
		DadsFam_Backups_Logger::log( __( 'Activity log cleared.', 'dadsfam-backups' ), 'info' );
		return array( 'cleared' => true );
	}

	/**
	 * Send the notification test email.
	 *
	 * @return array|WP_Error
	 */
	public static function send_test_email() {
		$to   = DadsFam_Backups_Notifications::recipients( dadsfam_backups_get_settings() );
		$sent = DadsFam_Backups_Notifications::send_test();
		if ( ! $sent ) {
			return new WP_Error(
				'dadsfam_backups_mail_failed',
				__( 'WordPress could not send the email. If an SMTP plugin is installed, check its settings; otherwise the host is blocking outgoing mail.', 'dadsfam-backups' ),
				array( 'status' => 500 )
			);
		}
		return array(
			'sent'       => true,
			'recipients' => $to,
		);
	}

	/* --------------------------------------------------------------------- */
	/* Off-site                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * The off-site engine, when it is this plugin running it.
	 *
	 * @return DadsFam_Backups_Offsite|null
	 */
	private static function offsite() {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return null;
		}
		return DadsFam_Backups_Offsite::instance();
	}

	/**
	 * Check that a destination is reachable with its saved settings.
	 *
	 * @param array $input destination.
	 * @return array|WP_Error
	 */
	public static function test_destination( array $input ) {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$key = isset( $input['destination'] ) ? sanitize_key( (string) $input['destination'] ) : '';
		if ( ! isset( $offsite->drivers()[ $key ] ) ) {
			return new WP_Error(
				'dadsfam_backups_dest_unknown',
				__( 'That is not a destination this site knows about. Use list-destinations to see the options.', 'dadsfam-backups' ),
				array( 'status' => 400 )
			);
		}

		$settings = dadsfam_backups_offsite_settings();
		$dest     = $offsite->make( $key, isset( $settings['destinations'][ $key ] ) ? (array) $settings['destinations'][ $key ] : array() );
		if ( ! $dest ) {
			return new WP_Error( 'dadsfam_backups_dest_build', __( 'That destination could not be built.', 'dadsfam-backups' ), array( 'status' => 500 ) );
		}

		$res = $dest->test();
		if ( is_wp_error( $res ) ) {
			return array(
				'destination' => $key,
				'ok'          => false,
				'message'     => $res->get_error_message(),
			);
		}
		return array(
			'destination' => $key,
			'ok'          => true,
			'message'     => __( 'Connected and working.', 'dadsfam-backups' ),
		);
	}

	/**
	 * What is actually sitting at each off-site destination.
	 *
	 * @param array $input refresh.
	 * @return array|WP_Error
	 */
	public static function list_remote_backups( array $input = array() ) {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$refresh   = ! empty( $input['refresh'] );
		$inventory = $refresh ? $offsite->remote_inventory( true ) : $offsite->remote_inventory_cached();

		if ( null === $inventory ) {
			return array(
				'checked'      => 0,
				'destinations' => array(),
				'message'      => __( 'Nothing has been checked yet. Call this again with refresh set to true to contact each destination.', 'dadsfam-backups' ),
			);
		}

		$out = array();
		foreach ( (array) $inventory as $key => $info ) {
			$out[] = array(
				'destination' => $key,
				'label'       => isset( $info['label'] ) ? $info['label'] : $key,
				'error'       => isset( $info['error'] ) ? $info['error'] : '',
				'files'       => array_map(
					static function ( $file ) {
						return array(
							'name'  => isset( $file['name'] ) ? $file['name'] : '',
							'size'  => isset( $file['size'] ) ? (int) $file['size'] : 0,
							'mtime' => isset( $file['mtime'] ) ? (int) $file['mtime'] : 0,
						);
					},
					(array) ( $info['files'] ?? array() )
				),
			);
		}
		return array(
			'checked'      => $offsite->inventory_time(),
			'destinations' => $out,
		);
	}

	/**
	 * The queue of backups still waiting to go off-site.
	 *
	 * @return array|WP_Error
	 */
	public static function get_upload_queue() {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$queue = $offsite->queue();
		$items = array();
		foreach ( $queue as $id => $item ) {
			$items[] = array(
				'id'       => (string) $id,
				'queued'   => isset( $item['queued'] ) ? (int) $item['queued'] : 0,
				'attempts' => isset( $item['attempts'] ) ? (int) $item['attempts'] : 0,
				'next_try' => isset( $item['next_try'] ) ? (int) $item['next_try'] : 0,
			);
		}
		return array(
			'pending'  => $offsite->pending_count(),
			'items'    => $items,
			'progress' => $offsite->progress(),
		);
	}

	/**
	 * Stop the off-site upload and clear anything queued.
	 *
	 * @return array|WP_Error
	 */
	public static function cancel_offsite_upload() {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		$cleared = $offsite->cancel_uploads();
		return array(
			'cancelled' => true,
			'cleared'   => (int) $cleared,
			'message'   => __( 'Off-site uploading stopped and the queue cleared. The backups themselves are untouched.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Stop a running cloud download.
	 *
	 * @return array|WP_Error
	 */
	public static function cancel_cloud_pull() {
		if ( ! class_exists( 'DadsFam_Backups_Cloud_Restore' ) || ! dadsfam_backups_offsite_active() ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		return array( 'state' => DadsFam_Backups_Cloud_Restore::instance()->cancel() );
	}
}

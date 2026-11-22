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
		list( $per_page, $page ) = self::paging( $input, 20, 200 );
		$result                  = self::unwrap( DadsFam_Backups_REST::instance()->route_backups( self::request( array( 'limit' => min( 200, $per_page * $page ) ) ) ) );
		return self::page_of( $result, 'backups', $per_page, $page, count( DadsFam_Backups_Filesystem::instance()->list_backups() ) );
	}

	/**
	 * Read per_page and page from an ability's input.
	 *
	 * The REST routes these abilities sit on take a single `limit` and rely
	 * on the default declared with the route. WordPress only fills in those
	 * defaults for a request that goes through the REST server; the abilities
	 * call the handlers directly, so a missing or differently named argument
	 * reached them as 0 and every list stopped after its first entry.
	 *
	 * @param array $input    Ability input (per_page, page; `limit` is accepted as per_page).
	 * @param int   $fallback Page size when none is given.
	 * @param int   $max      Largest page size allowed.
	 * @return int[] array( per_page, page ).
	 */
	private static function paging( array $input, $fallback, $max ) {
		$per_page = $fallback;
		if ( isset( $input['per_page'] ) ) {
			$per_page = absint( $input['per_page'] );
		} elseif ( isset( $input['limit'] ) ) {
			$per_page = absint( $input['limit'] );
		}
		$per_page = min( (int) $max, max( 1, (int) $per_page ) );
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		return array( $per_page, $page );
	}

	/**
	 * Cut one page out of a route's newest-first list, and say how many there
	 * are in all so a caller knows whether to ask for the next page.
	 *
	 * @param array|WP_Error $result   Unwrapped route result.
	 * @param string         $key      Key holding the list.
	 * @param int            $per_page Page size.
	 * @param int            $page     Page number, from 1.
	 * @param int            $total    How many exist in all.
	 * @return array|WP_Error
	 */
	private static function page_of( $result, $key, $per_page, $page, $total ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$rows               = isset( $result[ $key ] ) ? array_values( (array) $result[ $key ] ) : array();
		$rows               = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );
		$result[ $key ]     = $rows;
		$result['count']    = count( $rows );
		$result['total']    = (int) $total;
		$result['page']     = (int) $page;
		$result['per_page'] = (int) $per_page;
		return $result;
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
		list( $per_page, $page ) = self::paging( $input, 20, DadsFam_Backups_History::MAX );
		$result                  = self::unwrap( DadsFam_Backups_REST::instance()->route_history( self::request( array( 'limit' => min( DadsFam_Backups_History::MAX, $per_page * $page ) ) ) ) );
		return self::page_of( $result, 'entries', $per_page, $page, count( DadsFam_Backups_History::instance()->all() ) );
	}

	/**
	 * Recent lines from the plugin's own activity log.
	 *
	 * @param array $input { @type int $lines }
	 * @return array|WP_Error
	 */
	public static function get_log( array $input = array() ) {
		$lines  = isset( $input['lines'] ) ? $input['lines'] : ( isset( $input['limit'] ) ? $input['limit'] : 25 );
		$lines  = min( DadsFam_Backups_Logger::MAX, max( 1, absint( $lines ) ) );
		$result = self::unwrap( DadsFam_Backups_REST::instance()->route_log( self::request( array( 'limit' => $lines ) ) ) );
		if ( ! is_wp_error( $result ) ) {
			$result['total'] = count( DadsFam_Backups_Logger::get() );
		}
		return $result;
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
			// 1.14.0.
			'schedule_db_enabled' => static fn( $v ) => $v ? 1 : 0,
			'schedule_db_freq'    => static function ( $v ) {
				$v = sanitize_key( (string) $v );
				return in_array( $v, array( 'daily', 'weekly' ), true ) ? $v : 'daily';
			},
			'schedule_db_time'    => static function ( $v ) {
				$v = trim( (string) $v );
				return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : '12:00';
			},
			'admin_bar'           => static fn( $v ) => $v ? 1 : 0,
			'email_weekly'        => static fn( $v ) => $v ? 1 : 0,
			// 2.0.0.
			'perf_mode'           => static fn( $v ) => in_array( $v, array( 'auto', 'gentle', 'custom' ), true ) ? $v : 'auto',
			'engine_classic'      => static fn( $v ) => $v ? 1 : 0,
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

		$rule = DadsFam_Backups_Retention::rule_note( 'local' );

		return array(
			'settings'         => $s,
			'next_run'         => DadsFam_Backups_Scheduler::instance()->next_run_human(),
			'components'       => isset( $s['components'] ) ? array_map( 'intval', (array) $s['components'] ) : array(),
			// 1.15.5: whether "retention" decides what this server keeps.
			'retention_in_use' => '' === $rule,
			'retention_rule'   => $rule,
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
			$rule        = DadsFam_Backups_Retention::rule_note( $key );
			$out[ $key ] = array(
				'key'              => $key,
				'label'            => isset( $info['label'] ) ? $info['label'] : $key,
				'connected'        => ! empty( $cfg['refresh_token'] ) || ! empty( $cfg['host'] ) || ! empty( $cfg['bucket'] ),
				'enabled'          => ! empty( $cfg['enabled'] ),
				'folder'           => isset( $cfg['folder'] ) ? (string) $cfg['folder'] : '',
				'retention'        => isset( $cfg['retention'] ) ? (int) $cfg['retention'] : 0,
				// 1.15.5: false when another rule decides what is kept here,
				// in which case retention_rule says what that rule is.
				'retention_in_use' => '' === $rule,
				'retention_rule'   => $rule,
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

		// Read the off-site count before deleting, from the destinations if the
		// cache is cold: this figure is what reassures someone that deleting
		// the local copy is safe, so a cold cache must not read as zero.
		$offsite = self::offsite();
		$copies  = 0;
		if ( $offsite ) {
			$summary = $offsite->summary( true );
			$copies  = $summary['known'] ? (int) $summary['copies'] : null;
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
	 * How much room the backups are taking up, here and off-site.
	 *
	 * @param array $input refresh (default true): when the off-site inventory
	 *                     cache has expired, ask the destinations rather than
	 *                     report no copies. Pass false for a network-free read.
	 * @return array
	 */
	public static function get_storage_usage( array $input = array() ): array {
		// wp_validate_boolean() so a "false" arriving as a query-string value
		// switches it off rather than reading as a non-empty string.
		$refresh = ! array_key_exists( 'refresh', $input ) || wp_validate_boolean( $input['refresh'] );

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
			$summary = $offsite->summary( $refresh );

			// Null, never zero, when the count could not be read: zero would
			// tell someone with good off-site backups that they have none.
			$out['offsite_copies']  = $summary['known'] ? (int) $summary['copies'] : null;
			$out['offsite_pending'] = (int) $summary['pending'];
			$out['offsite_checked'] = $summary['checked'] ? gmdate( 'c', (int) $summary['checked'] ) : null;
			if ( ! empty( $summary['errors'] ) ) {
				$out['offsite_errors'] = $summary['errors'];
			}
			if ( ! $summary['known'] ) {
				if ( ! $summary['configured'] ) {
					$out['offsite_note'] = __( 'No off-site destination is switched on.', 'dadsfam-backups' );
				} elseif ( ! empty( $summary['errors'] ) ) {
					$out['offsite_note'] = __( 'The off-site destinations could not be reached just now, so the number of copies there is unknown. See offsite_errors.', 'dadsfam-backups' );
				} else {
					$out['offsite_note'] = __( 'The off-site destinations have not been checked recently. Ask again with refresh set to true to count the copies there.', 'dadsfam-backups' );
				}
			}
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

	/* --------------------------------------------------------------------- */
	/* Off-site configuration                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Which fields of a destination may be changed here, and how each is cleaned.
	 *
	 * Credentials are deliberately absent. Connecting a destination is an
	 * authorisation step the owner performs, not a value to be written.
	 *
	 * @return array
	 */
	private static function writable_destination_fields(): array {
		return array(
			'enabled'   => static fn( $v ) => $v ? 1 : 0,
			'retention' => static fn( $v ) => max( 0, min( 500, absint( $v ) ) ),
			'folder'    => static fn( $v ) => sanitize_text_field( (string) $v ),
			'prefix'    => static fn( $v ) => ltrim( sanitize_text_field( (string) $v ), '/' ),
			'path'      => static fn( $v ) => sanitize_text_field( (string) $v ),
		);
	}

	/**
	 * Change the settings of one off-site destination.
	 *
	 * @param array $input destination, plus any of enabled/retention/folder/prefix/path.
	 * @return array|WP_Error
	 */
	public static function update_destination( array $input ) {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$key     = isset( $input['destination'] ) ? sanitize_key( (string) $input['destination'] ) : '';
		$drivers = $offsite->drivers();
		if ( ! isset( $drivers[ $key ] ) ) {
			return new WP_Error(
				'dadsfam_backups_bad_destination',
				sprintf(
					/* translators: %s: comma-separated list of destination keys */
					__( 'Unknown destination. This site has: %s.', 'dadsfam-backups' ),
					implode( ', ', array_keys( $drivers ) )
				),
				array( 'status' => 400 )
			);
		}

		$changes = array();
		foreach ( self::writable_destination_fields() as $field => $sanitize ) {
			if ( array_key_exists( $field, $input ) ) {
				$changes[ $field ] = $sanitize( $input[ $field ] );
			}
		}
		if ( empty( $changes ) ) {
			return new WP_Error( 'dadsfam_backups_no_changes', __( 'Nothing to change. Supply at least one of: enabled, retention, folder, prefix, path.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$settings = dadsfam_backups_offsite_settings();
		$before   = isset( $settings['destinations'][ $key ] ) ? (array) $settings['destinations'][ $key ] : array();

		// Switching a destination on that was never connected would silently
		// queue uploads that can never land, so say so instead.
		if ( ! empty( $changes['enabled'] ) ) {
			$connected = ! empty( $before['refresh_token'] ) || ! empty( $before['host'] ) || ! empty( $before['bucket'] );
			if ( ! $connected ) {
				return new WP_Error(
					'dadsfam_backups_not_connected',
					sprintf(
						/* translators: %s: destination label */
						__( '%s is not connected yet, so switching it on would send backups nowhere. Connect it on the Off-site screen first.', 'dadsfam-backups' ),
						isset( $drivers[ $key ]['label'] ) ? $drivers[ $key ]['label'] : $key
					),
					array( 'status' => 400 )
				);
			}
		}

		if ( ! dadsfam_backups_offsite_save_destination( $key, $changes ) ) {
			return new WP_Error( 'dadsfam_backups_save_failed', __( 'That destination belongs to an add-on that cannot save changes yet. Update the add-on and try again.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: destination key, 2: comma-separated list of field names */
				__( 'Off-site destination %1$s updated via the AI interface (%2$s).', 'dadsfam-backups' ),
				$key,
				implode( ', ', array_keys( $changes ) )
			),
			'info'
		);

		$after = dadsfam_backups_offsite_settings();
		$now   = isset( $after['destinations'][ $key ] ) ? (array) $after['destinations'][ $key ] : array();

		$out = array(
			'destination' => $key,
			'updated'     => array_keys( $changes ),
			'settings'    => array(
				'enabled'   => ! empty( $now['enabled'] ),
				'retention' => isset( $now['retention'] ) ? (int) $now['retention'] : 0,
				'folder'    => isset( $now['folder'] ) ? (string) $now['folder'] : '',
				'prefix'    => isset( $now['prefix'] ) ? (string) $now['prefix'] : '',
				'path'      => isset( $now['path'] ) ? (string) $now['path'] : '',
			),
		);

		// The number is saved either way, but say so plainly when it will not
		// be used, rather than let it look as if it now decides what is kept.
		$rule = DadsFam_Backups_Retention::rule_note( $key );
		if ( array_key_exists( 'retention', $changes ) && '' !== $rule ) {
			$out['note'] = sprintf(
				/* translators: %s: the rule that decides what is kept, in plain words */
				__( 'Saved, but this number is not used at the moment. %s', 'dadsfam-backups' ),
				$rule
			);
		}
		return $out;
	}

	/**
	 * Apply a destination's retention right now instead of waiting for the next
	 * upload to do it.
	 *
	 * @param array $input destination, optional keep, confirm.
	 * @return array|WP_Error
	 */
	public static function prune_destination( array $input ) {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		if ( empty( $input['confirm'] ) ) {
			return new WP_Error( 'dadsfam_backups_confirm', __( 'This deletes old copies from the destination and cannot be undone. Call again with confirm set to true.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$key      = isset( $input['destination'] ) ? sanitize_key( (string) $input['destination'] ) : '';
		$settings = dadsfam_backups_offsite_settings();
		$dcfg     = isset( $settings['destinations'][ $key ] ) ? (array) $settings['destinations'][ $key ] : array();
		$dest     = $offsite->make( $key, $dcfg );

		if ( ! $dest || ! method_exists( $dest, 'apply_retention' ) ) {
			return new WP_Error( 'dadsfam_backups_bad_destination', __( 'That destination is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$keep = isset( $input['keep'] ) ? max( 1, min( 500, absint( $input['keep'] ) ) ) : ( isset( $dcfg['retention'] ) ? (int) $dcfg['retention'] : 0 );

		// When another rule decides what is kept here (1.15.5), that rule is
		// what pruning applies, whatever the number says, so say so rather
		// than claim "the newest N" were kept.
		$rule = DadsFam_Backups_Retention::rule_note( $key );
		if ( $keep <= 0 && '' === $rule ) {
			return new WP_Error( 'dadsfam_backups_no_retention', __( 'This destination keeps everything (retention is 0), so there is nothing to prune. Set a retention first, or pass keep.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$result = $dest->apply_retention( $keep );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( '' !== $rule ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: 1: destination key, 2: the rule that decided, in plain words */
					__( 'Retention applied to %1$s on request. %2$s', 'dadsfam-backups' ),
					$key,
					$rule
				),
				'info'
			);
			return array(
				'destination' => $key,
				'kept'        => null,
				'rule'        => $rule,
				'pruned'      => true,
			);
		}

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: destination key, 2: number of backups kept */
				__( 'Retention applied to %1$s on request, keeping the newest %2$d.', 'dadsfam-backups' ),
				$key,
				$keep
			),
			'info'
		);

		return array(
			'destination' => $key,
			'kept'        => $keep,
			'pruned'      => true,
		);
	}

	/**
	 * Forget a destination's stored connection, leaving everything already
	 * uploaded exactly where it is.
	 *
	 * @param array $input destination, confirm.
	 * @return array|WP_Error
	 */
	public static function disconnect_destination( array $input ) {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		if ( empty( $input['confirm'] ) ) {
			return new WP_Error( 'dadsfam_backups_confirm', __( 'This forgets the connection and the destination must be authorised again by hand. Call again with confirm set to true.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$key = isset( $input['destination'] ) ? sanitize_key( (string) $input['destination'] ) : '';
		if ( ! isset( $offsite->drivers()[ $key ] ) ) {
			return new WP_Error( 'dadsfam_backups_bad_destination', __( 'That destination is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$cleared = array(
			'enabled'       => 0,
			'refresh_token' => '',
			'access_key'    => '',
			'secret_key'    => '',
			'bucket'        => '',
			'host'          => '',
			'user'          => '',
			'pass'          => '',
		);

		/**
		 * Whoever owns the destination clears its own stored connection.
		 *
		 * @param bool   $handled Whether an add-on has cleared this itself.
		 * @param string $key     Destination key.
		 */
		$handled = (bool) apply_filters( 'dadsfam_backups_offsite_disconnect_destination', false, $key );

		if ( ! $handled ) {
			$settings = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
			$settings = is_array( $settings ) ? $settings : array();
			if ( ! isset( $settings['destinations'][ $key ] ) || ! is_array( $settings['destinations'][ $key ] ) ) {
				return new WP_Error( 'dadsfam_backups_not_connected', __( 'There is no stored connection for that destination.', 'dadsfam-backups' ), array( 'status' => 400 ) );
			}
			foreach ( $cleared as $field => $value ) {
				if ( array_key_exists( $field, $settings['destinations'][ $key ] ) ) {
					$settings['destinations'][ $key ][ $field ] = $value;
				}
			}
			dadsfam_backups_offsite_save( $settings );
		}

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: destination key */
				__( 'Off-site destination %s disconnected via the AI interface. Copies already uploaded were left alone.', 'dadsfam-backups' ),
				$key
			),
			'warning'
		);

		return array(
			'destination'  => $key,
			'disconnected' => true,
			'message'      => __( 'Connection forgotten. Everything already uploaded is still there.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Read or change the off-site settings that are not tied to one destination.
	 *
	 * @param array $input delete_local_after_upload.
	 * @return array|WP_Error
	 */
	public static function update_offsite_settings( array $input ) {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		if ( ! array_key_exists( 'delete_local_after_upload', $input ) ) {
			return new WP_Error( 'dadsfam_backups_no_changes', __( 'Nothing to change. Supply delete_local_after_upload.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$settings = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$keep     = empty( $input['delete_local_after_upload'] ) ? 0 : 1;

		$settings['delete_local_after_upload'] = $keep;
		dadsfam_backups_offsite_save( $settings );

		return array(
			'delete_local_after_upload' => (bool) $keep,
			'message'                   => $keep
				? __( 'Archives are now removed from this server once they are safely off-site.', 'dadsfam-backups' )
				: __( 'Archives now stay on this server after uploading.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Give every queued upload another go straight away, instead of waiting out
	 * the back-off after a failed attempt.
	 *
	 * @return array|WP_Error
	 */
	public static function retry_failed_uploads() {
		$offsite = self::offsite();
		if ( ! $offsite ) {
			return new WP_Error( 'dadsfam_backups_no_offsite', __( 'Off-site storage is not available on this site.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$queue = $offsite->queue();
		if ( empty( $queue ) ) {
			return array(
				'retrying' => 0,
				'message'  => __( 'Nothing is waiting to upload.', 'dadsfam-backups' ),
			);
		}

		$reset = 0;
		foreach ( $queue as $id => $item ) {
			$item             = is_array( $item ) ? $item : array();
			$item['attempts'] = 0;
			$item['next_try'] = 0;
			$queue[ $id ]     = $item;
			++$reset;
		}
		update_option( 'dadsfam_backups_offsite_queue', $queue, false );

		$offsite->clear_cancel();
		$offsite->kick_background();

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %d: number of queued backups */
				__( 'Off-site uploads retried on request (%d waiting).', 'dadsfam-backups' ),
				$reset
			),
			'info'
		);

		return array(
			'retrying' => $reset,
			'message'  => __( 'Back-off cleared and the uploader started again.', 'dadsfam-backups' ),
		);
	}

	/* --------------------------------------------------------------------- */
	/* Housekeeping and portability                                          */
	/* --------------------------------------------------------------------- */

	/**
	 * Apply the local retention limit now, rather than waiting for the next
	 * backup to finish and do it.
	 *
	 * @param array $input confirm, optional keep.
	 * @return array|WP_Error
	 */
	public static function prune_local_backups( array $input ) {
		if ( empty( $input['confirm'] ) ) {
			return new WP_Error( 'dadsfam_backups_confirm', __( 'This permanently deletes older backups from this server. Call again with confirm set to true.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		$settings = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, array() );
		$settings = is_array( $settings ) ? wp_parse_args( $settings, dadsfam_backups_default_settings() ) : dadsfam_backups_default_settings();
		$keep     = isset( $input['keep'] ) ? absint( $input['keep'] ) : (int) $settings['retention'];
		$keep     = max( 1, min( 500, $keep ) );

		$fs      = DadsFam_Backups_Filesystem::instance();
		$backups = $fs->list_backups(); // Newest first.
		$total   = count( $backups );
		if ( $total <= $keep ) {
			return array(
				'deleted' => array(),
				'kept'    => $total,
				'message' => __( 'Nothing to remove — there are no more backups than the limit allows.', 'dadsfam-backups' ),
			);
		}

		// Same rules as automatic retention (1.14.0): pinned backups are kept
		// and not counted, database-only backups are counted separately.
		$counts  = array();
		$deleted = array();
		foreach ( $backups as $id => $meta ) {
			if ( ! empty( $meta['pinned'] ) ) {
				continue;
			}
			$group            = DadsFam_Backups_Engine::retention_group( $meta );
			$counts[ $group ] = isset( $counts[ $group ] ) ? $counts[ $group ] + 1 : 1;
			if ( $counts[ $group ] > $keep ) {
				$fs->delete_backup( $id );
				$deleted[] = (string) $id;
			}
		}

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: number deleted, 2: number kept */
				__( 'Retention applied on request: %1$d removed, newest %2$d kept.', 'dadsfam-backups' ),
				count( $deleted ),
				$keep
			),
			'info'
		);

		return array(
			'deleted' => $deleted,
			'kept'    => $keep,
		);
	}

	/**
	 * The plugin's configuration in a form that can be read now and applied to
	 * another site later.
	 *
	 * Credentials, tokens and the encryption passphrase are never included, so
	 * what comes back is safe to pass around. Applying it elsewhere sets that
	 * site up the same way; each site still connects its own storage.
	 *
	 * @return array
	 */
	public static function export_settings(): array {
		$settings = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, array() );
		$settings = is_array( $settings ) ? wp_parse_args( $settings, dadsfam_backups_default_settings() ) : dadsfam_backups_default_settings();

		$portable = array();
		foreach ( array_keys( self::writable_fields() ) as $field ) {
			if ( isset( $settings[ $field ] ) ) {
				$portable[ $field ] = $settings[ $field ];
			}
		}
		$portable['components'] = isset( $settings['components'] ) ? array_map( 'intval', (array) $settings['components'] ) : array();

		$destinations = array();
		$offsite      = self::offsite();
		if ( $offsite ) {
			$offsite_settings = dadsfam_backups_offsite_settings();
			foreach ( array_keys( $offsite->drivers() ) as $key ) {
				$dcfg                 = isset( $offsite_settings['destinations'][ $key ] ) ? (array) $offsite_settings['destinations'][ $key ] : array();
				$destinations[ $key ] = array(
					'enabled'   => ! empty( $dcfg['enabled'] ) ? 1 : 0,
					'retention' => isset( $dcfg['retention'] ) ? (int) $dcfg['retention'] : 0,
					'folder'    => isset( $dcfg['folder'] ) ? (string) $dcfg['folder'] : '',
					'prefix'    => isset( $dcfg['prefix'] ) ? (string) $dcfg['prefix'] : '',
				);
			}
		}

		return array(
			'version'      => DADSFAM_BACKUPS_VERSION,
			'exported'     => gmdate( 'c' ),
			'settings'     => $portable,
			'destinations' => $destinations,
			'note'         => __( 'No credentials, tokens or passphrases are included. Each site connects its own storage.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Apply a configuration produced by export-settings.
	 *
	 * A destination is only reconfigured if this site already has it connected;
	 * a bundle can never switch on storage that was never authorised here.
	 *
	 * @param array $input settings, destinations.
	 * @return array|WP_Error
	 */
	public static function import_settings( array $input ) {
		$applied = array(
			'settings'     => array(),
			'destinations' => array(),
			'skipped'      => array(),
		);

		if ( isset( $input['settings'] ) && is_array( $input['settings'] ) ) {
			$result = self::update_settings( $input['settings'] );
			if ( is_wp_error( $result ) && 'dadsfam_backups_no_changes' !== $result->get_error_code() ) {
				return $result;
			}
			if ( ! is_wp_error( $result ) ) {
				$applied['settings'] = $result['updated'];
			}
		}

		if ( isset( $input['destinations'] ) && is_array( $input['destinations'] ) ) {
			foreach ( $input['destinations'] as $key => $dcfg ) {
				if ( ! is_array( $dcfg ) ) {
					continue;
				}
				$key                 = sanitize_key( (string) $key );
				$dcfg['destination'] = $key;
				$result              = self::update_destination( $dcfg );
				if ( is_wp_error( $result ) ) {
					$applied['skipped'][ $key ] = $result->get_error_message();
					continue;
				}
				$applied['destinations'][ $key ] = $result['updated'];
			}
		}

		if ( empty( $applied['settings'] ) && empty( $applied['destinations'] ) ) {
			return new WP_Error(
				'dadsfam_backups_no_changes',
				__( 'Nothing in that configuration could be applied to this site.', 'dadsfam-backups' ),
				array(
					'status'  => 400,
					'skipped' => $applied['skipped'],
				)
			);
		}

		return $applied;
	}

	/**
	 * The one-line environment summary the Support tab shows, plus the facts
	 * that usually settle a support question.
	 *
	 * @return array
	 */
	public static function get_system_report(): array {
		$report = array(
			'environment'   => class_exists( 'DadsFam_Backups_Support' )
				? DadsFam_Backups_Support::instance()->environment_line()
				: 'DadsFam Backups ' . DADSFAM_BACKUPS_VERSION,
			'free_version'  => DADSFAM_BACKUPS_VERSION,
			'pro_version'   => defined( 'DFBP_VERSION' ) ? DFBP_VERSION : null,
			'wp_version'    => get_bloginfo( 'version' ),
			'php_version'   => PHP_VERSION,
			'offsite_owner' => dadsfam_backups_offsite_active() ? 'free' : 'pro',
			'abilities_api' => function_exists( 'wp_register_ability' ),
			'health'        => self::get_health(),
			'schedule'      => self::get_schedule(),
			'storage'       => self::get_storage_usage( array( 'refresh' => false ) ),
		);

		if ( defined( 'DFBP_VERSION' ) && defined( 'DFBP_REQUIRES_FREE' ) ) {
			$report['pro_free_requirement_met'] = version_compare( DADSFAM_BACKUPS_VERSION, DFBP_REQUIRES_FREE, '>=' );
		}

		return $report;
	}

	/* --------------------------------------------------------------------- */
	/* 1.14.0: restore preview, pins and notes, privacy                      */
	/* --------------------------------------------------------------------- */

	/**
	 * What a restore would remove or change, in plain English. Read-only.
	 *
	 * @param array $input id, and optionally database/plugins/themes/uploads/content/core.
	 * @return array|WP_Error
	 */
	public static function preview_restore( array $input ) {
		$id   = isset( $input['id'] ) ? (string) $input['id'] : '';
		$opts = array();
		foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			if ( array_key_exists( $c, $input ) ) {
				$opts[ $c ] = wp_validate_boolean( $input[ $c ] );
			}
		}
		$out = DadsFam_Backups_Impact::preview( $id, $opts );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		unset( $out['safety'] );
		return $out;
	}

	/**
	 * Pin/unpin a backup or change its note.
	 *
	 * @param array $input id, pinned, note.
	 * @return array|WP_Error
	 */
	public static function update_backup( array $input ) {
		if ( ! current_user_can( self::capability() ) ) {
			return new WP_Error( 'dadsfam_backups_forbidden', __( 'You do not have permission to change backups.', 'dadsfam-backups' ), array( 'status' => 403 ) );
		}
		$changes = array();
		if ( array_key_exists( 'pinned', $input ) ) {
			$changes['pinned'] = $input['pinned'];
		}
		if ( array_key_exists( 'note', $input ) ) {
			$changes['note'] = $input['note'];
		}
		return DadsFam_Backups_Pins::update( isset( $input['id'] ) ? (string) $input['id'] : '', $changes );
	}

	/**
	 * Whether the backups folder can be reached from the internet.
	 *
	 * @param array $input refresh (bool): test now instead of using the last result.
	 * @return array
	 */
	public static function check_privacy( array $input = array() ) {
		$fresh  = ! empty( $input['refresh'] ) && wp_validate_boolean( $input['refresh'] );
		$result = $fresh ? DadsFam_Backups_Privacy::check() : DadsFam_Backups_Privacy::status( true );
		if ( isset( $result['status'] ) && 'exposed' === $result['status'] ) {
			$result['fix'] = DadsFam_Backups_Privacy::fix( $result );
		}
		if ( ! empty( $result['checked'] ) ) {
			$result['checked'] = gmdate( 'c', (int) $result['checked'] );
		}
		return $result;
	}

	/**
	 * What is in one folder of a backup. Read-only (1.15.0).
	 *
	 * @param array $input id, path.
	 * @return array|WP_Error
	 */
	public static function browse_backup( array $input ) {
		$path = DadsFam_Backups_Browse::clean_path( isset( $input['path'] ) ? (string) $input['path'] : '' );
		if ( false === $path ) {
			return new WP_Error( 'dadsfam_backups_path', __( 'That is not a valid folder.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}
		return DadsFam_Backups_Browse::listing( isset( $input['id'] ) ? (string) $input['id'] : '', $path );
	}
}

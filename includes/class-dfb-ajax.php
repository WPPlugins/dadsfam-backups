<?php
/**
 * AJAX endpoints (all guarded by nonce + capability checks).
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

// phpcs:disable WordPress.Security.NonceVerification.Missing -- Every AJAX handler calls guard() first, which runs check_ajax_referer( 'dadsfam_backups_admin' ) before any request data is read.

class DadsFam_Backups_Ajax {

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Ajax
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Ajax
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$map = array(
			'dadsfam_backups_start_backup'    => 'start_backup',
			'dadsfam_backups_tick'            => 'tick',
			'dadsfam_backups_cancel_backup'   => 'cancel_backup',
			'dadsfam_backups_delete_backup'   => 'delete_backup',
			'dadsfam_backups_download'        => 'download',
			'dadsfam_backups_start_restore'   => 'start_restore',
			'dadsfam_backups_restore_tick'    => 'restore_tick',
			'dadsfam_backups_cancel_restore'  => 'cancel_restore',
			'dadsfam_backups_clear_log'       => 'clear_log',
			'dadsfam_backups_save_settings'   => 'save_settings',
			'dadsfam_backups_verify'          => 'verify_backup',
			'dadsfam_backups_test_email'      => 'test_email',
			'dadsfam_backups_import_chunk'    => 'import_chunk',
			'dadsfam_backups_import_status'   => 'import_status',
			'dadsfam_backups_import_finalize' => 'import_finalize',
			'dadsfam_backups_import_abort'    => 'import_abort',
			'dadsfam_backups_scan_server'     => 'scan_server',
			'dadsfam_backups_space_scan'      => 'space_scan',
			'dadsfam_backups_space_clean'     => 'space_clean',
		);
		// A restore signs the person out partway through (it replaces the
		// users), so its steps are also accepted from a signed-out browser —
		// but only with the key that browser was given when it started.
		add_action( 'wp_ajax_nopriv_dadsfam_backups_restore_tick', array( $this, 'restore_tick_by_key' ) );
		foreach ( $map as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( $this, $method ) );
		}
	}

	/**
	 * Capability required to manage backups.
	 *
	 * @return string
	 */
	private function cap() {
		return apply_filters( 'dadsfam_backups_capability', 'manage_options' );
	}

	/**
	 * Shared guard: verify nonce + capability or die with JSON error.
	 */
	private function guard() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'dadsfam-backups' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'dadsfam-backups' ) ), 400 );
		}
	}

	/* ---------------------------------------------------------------- */

	/**
	 * Start a manual backup.
	 */
	public function start_backup() {
		$this->guard();

		// Optional per-run component selection from the dashboard.
		$components = null;
		if ( isset( $_POST['components'] ) && is_array( $_POST['components'] ) ) {
			$c          = wp_unslash( $_POST['components'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array is read only as booleans below
			$components = array(
				'database' => ! empty( $c['database'] ),
				'plugins'  => ! empty( $c['plugins'] ),
				'themes'   => ! empty( $c['themes'] ),
				'uploads'  => ! empty( $c['uploads'] ),
				'content'  => ! empty( $c['content'] ),
				'core'     => ! empty( $c['core'] ),
			);
		}

		$result = DadsFam_Backups_Engine::instance()->start( 'manual', $components );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'message'  => __( 'Backup started.', 'dadsfam-backups' ),
				'progress' => 0,
			)
		);
	}

	/**
	 * Tick the backup engine.
	 */
	public function tick() {
		$this->guard();
		$status = DadsFam_Backups_Engine::instance()->tick();
		wp_send_json_success( $status );
	}

	/**
	 * Cancel the running backup.
	 */
	public function cancel_backup() {
		$this->guard();
		DadsFam_Backups_Housekeeping::forget_scan();
		DadsFam_Backups_Engine::instance()->cancel();
		wp_send_json_success( array( 'message' => __( 'Backup cancelled.', 'dadsfam-backups' ) ) );
	}

	/**
	 * Delete a backup.
	 */
	public function delete_backup() {
		$this->guard();
		DadsFam_Backups_Housekeeping::forget_scan();
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Missing backup ID.', 'dadsfam-backups' ) ) );
		}
		DadsFam_Backups_Filesystem::instance()->delete_backup( $id );
		DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Backup deleted (%s).', 'dadsfam-backups' ), $id ), 'info' );
		wp_send_json_success( array( 'message' => __( 'Backup deleted.', 'dadsfam-backups' ) ) );
	}

	/**
	 * Stream a backup archive to the browser.
	 */
	public function download() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to download backups.', 'dadsfam-backups' ), 403 );
		}
		check_admin_referer( 'dadsfam_backups_download' );

		$fs   = DadsFam_Backups_Filesystem::instance();
		$id   = isset( $_GET['id'] ) ? $fs->sanitize_id( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by DadsFam_Backups_Filesystem::sanitize_id()
		$path = $fs->archive_path( $id );

		// Path containment check.
		$real_path = realpath( $path );
		$real_dir  = realpath( $fs->dir() );
		if ( ! $real_path || ! $real_dir || 0 !== strpos( $real_path, $real_dir ) || ! is_file( $real_path ) ) {
			wp_die( esc_html__( 'Backup not found.', 'dadsfam-backups' ), 404 );
		}

		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			$dadsfam_backups_user = wp_get_current_user();
			$dadsfam_backups_who  = ( $dadsfam_backups_user && $dadsfam_backups_user->user_login ) ? $dadsfam_backups_user->user_login : ( 'user #' . get_current_user_id() );
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: 1: backup id, 2: username */
					__( 'Backup %1$s downloaded by %2$s (dashboard).', 'dadsfam-backups' ),
					$id,
					$dadsfam_backups_who
				),
				'success'
			);
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . basename( $real_path ) . '"' );
		header( 'Content-Length: ' . filesize( $real_path ) );
		header( 'X-Content-Type-Options: nosniff' );

		if ( ob_get_level() ) {
			@ob_end_clean();
		}
		$fh = fopen( $real_path, 'rb' );
		if ( $fh ) {
			while ( ! feof( $fh ) ) {
				echo fread( $fh, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput
				flush();
			}
			fclose( $fh );
		}
		exit;
	}

	/**
	 * Start a restore.
	 */
	public function start_restore() {
		$this->guard();
		$id     = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$opts   = array(
			'database'         => ! empty( $_POST['database'] ),
			'plugins'          => ! empty( $_POST['plugins'] ),
			'themes'           => ! empty( $_POST['themes'] ),
			'uploads'          => ! empty( $_POST['uploads'] ),
			'content'          => ! empty( $_POST['content'] ),
			'core'             => ! empty( $_POST['core'] ),
			'overwrite_config' => ! empty( $_POST['overwrite_config'] ),
			'rewrite_urls'     => ! empty( $_POST['rewrite_urls'] ),
		);
		$result = DadsFam_Backups_Restore::instance()->start( $id, $opts );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'message' => __( 'Restore started.', 'dadsfam-backups' ),
				'key'     => isset( $result['key'] ) ? (string) $result['key'] : '',
			)
		);
	}

	/**
	 * Tick the restore engine.
	 */
	public function restore_tick() {
		$restore = DadsFam_Backups_Restore::instance();
		if ( ! $this->restore_key_ok( $restore ) ) {
			$this->guard();
		}
		$this->send_restore_status( $restore );
	}

	/**
	 * Tick the restore for a browser that has been signed out by it.
	 */
	public function restore_tick_by_key() {
		$restore = DadsFam_Backups_Restore::instance();
		if ( ! $this->restore_key_ok( $restore ) ) {
			wp_send_json_error( array( 'message' => __( 'This restore can only be continued from the browser that started it. Log in and open DadsFam Backups to see how it is doing.', 'dadsfam-backups' ) ), 403 );
		}
		$this->send_restore_status( $restore );
	}

	/**
	 * Did the browser send the key for the restore that is running?
	 *
	 * @param DadsFam_Backups_Restore $restore Restore.
	 * @return bool
	 */
	private function restore_key_ok( $restore ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the key IS the check: a 48-character secret handed only to the browser that started this restore. A nonce cannot work here, because the restore replaces the users and settings a nonce is checked against.
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		return '' !== $key && $restore->key_ok( $key );
	}

	/**
	 * Run one restore step and answer with its status.
	 *
	 * @param DadsFam_Backups_Restore $restore Restore.
	 */
	private function send_restore_status( $restore ) {
		$status              = $restore->tick();
		$status['signed_in'] = is_user_logged_in() && current_user_can( $this->cap() );
		wp_send_json_success( $status );
	}

	/**
	 * Cancel a restore.
	 */
	public function cancel_restore() {
		$this->guard();
		DadsFam_Backups_Housekeeping::forget_scan();
		DadsFam_Backups_Restore::instance()->cancel();
		wp_send_json_success( array( 'message' => __( 'Restore cancelled.', 'dadsfam-backups' ) ) );
	}

	/**
	 * Clear the activity log.
	 */
	public function clear_log() {
		$this->guard();
		DadsFam_Backups_Logger::clear();
		wp_send_json_success( array( 'message' => __( 'Log cleared.', 'dadsfam-backups' ) ) );
	}

	/**
	 * What is this plugin using on the server, and how much of it is leftover
	 * that housekeeping can remove? Read-only; drives the Server space card so
	 * the button is never a mystery.
	 */
	public function space_scan() {
		$this->guard();
		// "Check again" means look at the disk, not the memoised figures.
		DadsFam_Backups_Housekeeping::forget_scan();
		wp_send_json_success( self::space_report() );
	}

	/**
	 * Clean up leftovers now (Server space → "Clean up now").
	 *
	 * Runs housekeeping in manual mode: the hourly throttle is bypassed (the
	 * automatic sweep and this button used to share it, which is why the
	 * button so often reported 0 files / 0 B) and anything abandoned for
	 * more than ten minutes is fair game, not only things older than a day.
	 * Real backups are never touched, and a complete archive that had lost
	 * its sidecar is put back in the list rather than deleted.
	 */
	public function space_clean() {
		$this->guard();
		$result = DadsFam_Backups_Housekeeping::clean( true );

		$fs  = DadsFam_Backups_Filesystem::instance();
		$msg = '';
		if ( $result['removed'] > 0 ) {
			$msg = sprintf(
				/* translators: 1: human size, 2: file count */
				_n( 'Cleared %1$s — %2$d leftover removed.', 'Cleared %1$s — %2$d leftovers removed.', $result['removed'], 'dadsfam-backups' ),
				DadsFam_Backups_Filesystem::human_size( $result['bytes'] ),
				$result['removed']
			);
		} else {
			$msg = __( 'Nothing to clear — no leftovers found. Your backups are untouched.', 'dadsfam-backups' );
		}
		if ( $result['recovered'] > 0 ) {
			$msg .= ' ' . sprintf(
				/* translators: %d: number of archives */
				_n( '%d complete backup that was missing from your list has been put back.', '%d complete backups that were missing from your list have been put back.', $result['recovered'], 'dadsfam-backups' ),
				$result['recovered']
			);
		}
		if ( ! empty( $result['kept'] ) ) {
			$msg .= ' ' . sprintf(
				/* translators: %d: number of items */
				_n( '%d item was left alone because it is still in use.', '%d items were left alone because they are still in use.', count( $result['kept'] ), 'dadsfam-backups' ),
				count( $result['kept'] )
			);
		}

		wp_send_json_success(
			array(
				'message' => $msg,
				'result'  => $result,
				'report'  => self::space_report(),
			)
		);
	}

	/**
	 * The figures behind the Server space card.
	 *
	 * @return array
	 */
	public static function space_report() {
		$fs      = DadsFam_Backups_Filesystem::instance();
		$backups = $fs->list_backups();
		$bk_n    = 0;
		$bk_b    = 0;
		foreach ( $backups as $b ) {
			if ( ! empty( $b['exists'] ) ) {
				++$bk_n;
				$bk_b += (int) ( $b['size'] ?? 0 );
			}
		}
		$scan = DadsFam_Backups_Housekeeping::scan( true );
		$free = @disk_free_space( $fs->dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable on some hosts; false is handled.

		return array(
			'backups'         => array(
				'count' => $bk_n,
				'bytes' => $bk_b,
				'human' => DadsFam_Backups_Filesystem::human_size( $bk_b ),
			),
			'removable'       => array(
				'count' => (int) $scan['removable_count'],
				'bytes' => (int) $scan['removable_bytes'],
				'human' => DadsFam_Backups_Filesystem::human_size( (int) $scan['removable_bytes'] ),
			),
			'in_use'          => array(
				'count' => (int) $scan['kept_count'],
				'bytes' => (int) $scan['kept_bytes'],
				'human' => DadsFam_Backups_Filesystem::human_size( (int) $scan['kept_bytes'] ),
			),
			'recoverable'     => (int) $scan['recoverable'],
			'items'           => array_map(
				static function ( $it ) {
					return array(
						'name'      => $it['name'],
						'label'     => $it['label'],
						'human'     => DadsFam_Backups_Filesystem::human_size( (int) $it['bytes'] ),
						'age'       => $it['age'] > 0 ? human_time_diff( time() - $it['age'], time() ) : '',
						'removable' => (bool) $it['removable'],
						'recover'   => 'recover' === $it['kind'],
						'why'       => $it['why'],
					);
				},
				$scan['items']
			),
			'disk_free'       => false === $free ? null : (int) $free,
			'disk_free_human' => false === $free ? '' : DadsFam_Backups_Filesystem::human_size( (int) $free ),
		);
	}

	/**
	 * Save settings.
	 */
	/**
	 * Verify a backup's integrity (structure + checksum) and log the result.
	 */
	public function verify_backup() {
		$this->guard();
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'No backup selected.', 'dadsfam-backups' ) ) );
		}
		$result = DadsFam_Backups_Filesystem::instance()->verify_backup( $id );
		if ( $result['ok'] ) {
			DadsFam_Backups_Logger::log(
				sprintf( /* translators: %s: backup id */ __( 'Backup %s passed verification (archive intact).', 'dadsfam-backups' ), $id ),
				'success'
			);
		} else {
			$why = '';
			foreach ( $result['checks'] as $c ) {
				if ( empty( $c['pass'] ) ) {
					$why = $c['label'] . ' — ' . $c['note'];
					break;
				}
			}
			DadsFam_Backups_Logger::log(
				sprintf( /* translators: 1: backup id, 2: reason */ __( 'Backup %1$s FAILED verification: %2$s', 'dadsfam-backups' ), $id, $why ),
				'error'
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Send a test notification email to the configured recipients.
	 */
	public function test_email() {
		$this->guard();
		$to   = DadsFam_Backups_Notifications::recipients( dadsfam_backups_get_settings() );
		$sent = DadsFam_Backups_Notifications::send_test();
		if ( $sent ) {
			DadsFam_Backups_Logger::log(
				sprintf( /* translators: %s: recipients */ __( 'Test email sent to %s.', 'dadsfam-backups' ), implode( ', ', $to ) ),
				'info'
			);
			wp_send_json_success(
				array(
					/* translators: %s: recipients */
					'message' => sprintf( __( 'Test email sent to %s — check the inbox (and the spam folder, just in case).', 'dadsfam-backups' ), implode( ', ', $to ) ),
				)
			);
		}
		DadsFam_Backups_Logger::log( __( 'Test email could not be sent — WordPress wp_mail() reported a failure.', 'dadsfam-backups' ), 'error' );
		wp_send_json_error( array( 'message' => __( 'WordPress could not send the email. If you use an SMTP plugin, check its settings; otherwise ask your host about outgoing mail.', 'dadsfam-backups' ) ) );
	}

	public function save_settings() {
		$this->guard();
		$raw = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field sanitized in the save routine before use
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		// Overlay the submitted fields on top of the current settings so a
		// partial save (e.g. just the Schedule tab) never wipes other fields.
		$merged   = array_merge( dadsfam_backups_get_settings(), $raw );
		$settings = $this->sanitize_settings( $merged );
		update_option( DADSFAM_BACKUPS_OPT_SETTINGS, $settings, false );
		DadsFam_Backups_Scheduler::instance()->reschedule();
		wp_send_json_success(
			array(
				'message'  => __( 'Settings saved.', 'dadsfam-backups' ),
				'next_run' => DadsFam_Backups_Scheduler::instance()->next_run_human(),
			)
		);
	}

	/**
	 * Sanitise incoming settings.
	 *
	 * @param array $raw Raw input.
	 * @return array
	 */
	/**
	 * Receive one chunk of an imported backup upload.
	 */
	public function import_chunk() {
		$this->guard();
		$uid   = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		$index = isset( $_POST['index'] ) ? (int) $_POST['index'] : 0;

		if ( empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- upload validated with is_uploaded_file(); tmp_name is a server path
			wp_send_json_error( array( 'message' => __( 'No data received for this piece. Please try again.', 'dadsfam-backups' ) ) );
		}
		$tmp    = $_FILES['chunk']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated with is_uploaded_file() above; this is a server-side path
		$offset = isset( $_POST['offset'] ) ? max( 0, (int) $_POST['offset'] ) : null;

		if ( null !== $offset ) {
			// Stream straight from the uploaded temp file so a large piece never
			// has to sit in memory in one go.
			$res = DadsFam_Backups_Import::instance()->append_chunk_file( $uid, $offset, $tmp );
		} else {
			$bytes = @file_get_contents( $tmp );
			if ( false === $bytes ) {
				wp_send_json_error( array( 'message' => __( 'Could not read the uploaded piece.', 'dadsfam-backups' ) ) );
			}
			$res = DadsFam_Backups_Import::instance()->append_chunk( $uid, $index, $bytes, null );
		}
		if ( is_wp_error( $res ) ) {
			// If the pieces got out of step, hand back how many bytes are really
			// stored so the browser can pick up from exactly there.
			$data = $res->get_error_data();
			wp_send_json_error(
				array(
					'message' => $res->get_error_message(),
					'have'    => isset( $data['have'] ) ? (int) $data['have'] : null,
				)
			);
		}
		wp_send_json_success( array( 'received' => $res ) );
	}

	/**
	 * Report how much of an interrupted upload the server already holds, so the
	 * browser can carry on instead of starting the file again.
	 */
	public function import_status() {
		$this->guard();
		$uid = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';

		// Good moment to sweep away part files nobody came back for.
		DadsFam_Backups_Import::instance()->purge_stale_parts();

		wp_send_json_success( array( 'received' => DadsFam_Backups_Import::instance()->bytes_received( $uid ) ) );
	}

	/**
	 * Validate a completed upload and add it to the Backups library.
	 */
	public function import_finalize() {
		$this->guard();
		DadsFam_Backups_Housekeeping::forget_scan();
		$uid = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		$res = DadsFam_Backups_Import::instance()->finalize( $uid );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$msg = __( 'Backup imported. It is now in your Backups list, ready to restore.', 'dadsfam-backups' );
		if ( ! empty( $res['foreign'] ) ) {
			$msg .= ' ' . __( 'Heads up: this backup came from a different site, so restoring it is a migration — your URLs/paths may need adjusting afterwards.', 'dadsfam-backups' );
		}
		wp_send_json_success( array_merge( $res, array( 'message' => $msg ) ) );
	}

	/**
	 * Scan the server for backups that aren't listed yet, and adopt them.
	 */
	public function scan_server() {
		$this->guard();
		$res = DadsFam_Backups_Import::instance()->scan_server();
		$n   = isset( $res['found'] ) ? (int) $res['found'] : 0;
		if ( $n > 0 ) {
			$msg = sprintf(
				/* translators: %s: number of backups */
				_n( 'Found %s backup on the server and added it to your list below.', 'Found %s backups on the server and added them to your list below.', $n, 'dadsfam-backups' ),
				number_format_i18n( $n )
			);
		} else {
			$msg = __( 'No new backups found. Make sure the file is a DadsFam backup .zip and sits in the folder shown above, then scan again.', 'dadsfam-backups' );
		}
		wp_send_json_success( array( 'found' => $n, 'message' => $msg ) );
	}

	/**
	 * Discard an abandoned / failed upload.
	 */
	public function import_abort() {
		$this->guard();
		$uid = isset( $_POST['upload_id'] ) ? sanitize_text_field( wp_unslash( $_POST['upload_id'] ) ) : '';
		DadsFam_Backups_Import::instance()->abort( $uid );
		wp_send_json_success();
	}

	/**
	 * Sanitise settings posted from the admin UI.
	 *
	 * @param array $raw Raw input.
	 * @return array
	 */
	private function sanitize_settings( $raw ) {
		$defaults = dadsfam_backups_default_settings();
		$comp_in  = isset( $raw['components'] ) && is_array( $raw['components'] ) ? $raw['components'] : array();
		$out      = array(
			'components'          => array(
				'database' => ! empty( $comp_in['database'] ) ? 1 : 0,
				'plugins'  => ! empty( $comp_in['plugins'] ) ? 1 : 0,
				'themes'   => ! empty( $comp_in['themes'] ) ? 1 : 0,
				'uploads'  => ! empty( $comp_in['uploads'] ) ? 1 : 0,
				'content'  => ! empty( $comp_in['content'] ) ? 1 : 0,
				'core'     => ! empty( $comp_in['core'] ) ? 1 : 0,
			),
			'schedule_enabled'    => ! empty( $raw['schedule_enabled'] ) ? 1 : 0,
			'schedule_freq'       => in_array( ( $raw['schedule_freq'] ?? '' ), array( 'daily', 'weekly', 'monthly' ), true ) ? $raw['schedule_freq'] : 'weekly',
			'schedule_time'       => preg_match( '/^\d{1,2}:\d{2}$/', ( $raw['schedule_time'] ?? '' ) ) ? $raw['schedule_time'] : '03:00',
			'retention'           => max( 0, (int) ( $raw['retention'] ?? 5 ) ),
			'exclusions'          => sanitize_textarea_field( $raw['exclusions'] ?? $defaults['exclusions'] ),
			'email_enabled'       => ! empty( $raw['email_enabled'] ) ? 1 : 0,
			'email_to'            => sanitize_text_field( $raw['email_to'] ?? get_option( 'admin_email' ) ),
			'email_on'            => in_array( ( $raw['email_on'] ?? '' ), array( 'all', 'fail' ), true ) ? $raw['email_on'] : 'fail',
			'email_download_link' => ! empty( $raw['email_download_link'] ) ? 1 : 0,
			'dl_link_hours'       => max( 1, min( 168, (int) ( $raw['dl_link_hours'] ?? 24 ) ) ),
			'dl_link_single_use'  => ! empty( $raw['dl_link_single_use'] ) ? 1 : 0,
			'tick_seconds'        => max( 5, min( 120, (int) ( $raw['tick_seconds'] ?? 15 ) ) ),
			'tick_files'          => max( 25, min( 5000, (int) ( $raw['tick_files'] ?? 250 ) ) ),
			'tick_bytes'          => max( 1048576, (int) ( $raw['tick_bytes'] ?? 26214400 ) ),
			'db_batch'            => max( 50, min( 20000, (int) ( $raw['db_batch'] ?? 500 ) ) ),
			// 1.14.0.
			'schedule_db_enabled' => ! empty( $raw['schedule_db_enabled'] ) ? 1 : 0,
			'schedule_db_freq'    => in_array( ( $raw['schedule_db_freq'] ?? '' ), array( 'daily', 'weekly' ), true ) ? $raw['schedule_db_freq'] : 'daily',
			'schedule_db_time'    => preg_match( '/^\d{1,2}:\d{2}$/', ( $raw['schedule_db_time'] ?? '' ) ) ? $raw['schedule_db_time'] : '12:00',
			'admin_bar'           => ! empty( $raw['admin_bar'] ) ? 1 : 0,
			'email_weekly'        => ! empty( $raw['email_weekly'] ) ? 1 : 0,
			// 2.0.0.
			'perf_mode'           => in_array( ( $raw['perf_mode'] ?? '' ), array( 'auto', 'gentle', 'custom' ), true ) ? $raw['perf_mode'] : 'auto',
			'engine_classic'      => ! empty( $raw['engine_classic'] ) ? 1 : 0,
		);
		return $out;
	}
}

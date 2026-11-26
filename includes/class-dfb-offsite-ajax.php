<?php
/**
 * Browser calls for off-site storage and cloud restore.
 *
 * Kept apart from the main Ajax class so the off-site feature is easy to read
 * on its own: connecting Google Drive or OneDrive, sending a backup off-site,
 * and pulling one back down again.
 *
 * @package DadsFam_Backups
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles every off-site AJAX action.
 */
class DadsFam_Backups_Offsite_Ajax {

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register every action.
	 */
	private function __construct() {
		$actions = array(
			'dadsfam_backups_offsite_save'     => 'save_settings',
			'dadsfam_backups_offsite_test'     => 'test_destination',
			'dadsfam_backups_offsite_upload'   => 'upload_now',
			'dadsfam_backups_offsite_progress' => 'upload_progress',
			'dadsfam_backups_offsite_tick'     => 'upload_tick',
			'dadsfam_backups_offsite_cancel'   => 'upload_cancel',
			'dadsfam_backups_offsite_list'     => 'remote_list',
			// Cloud restore.
			'dadsfam_backups_cloud_points'     => 'cloud_points',
			'dadsfam_backups_cloud_start'      => 'cloud_pull_start',
			'dadsfam_backups_cloud_tick'       => 'cloud_pull_tick',
			'dadsfam_backups_cloud_cancel'     => 'cloud_pull_cancel',
			'dadsfam_backups_cloud_retry'      => 'cloud_pull_retry',
			'dadsfam_backups_cloud_dismiss'    => 'cloud_pull_dismiss',
		);
		foreach ( $actions as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( $this, $method ) );
		}

		// The self-chaining background worker. It is reached by a loopback
		// request that carries no cookies, so it cannot use a nonce or a
		// capability check — a server-held secret is what authorises it.
		add_action( 'wp_ajax_dadsfam_backups_offsite_worker', array( $this, 'background_worker' ) );
		add_action( 'wp_ajax_nopriv_dadsfam_backups_offsite_worker', array( $this, 'background_worker' ) );
	}

	/**
	 * Capability required for every off-site action.
	 *
	 * @return string
	 */
	private function cap() {
		return (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' );
	}

	/**
	 * Permission and nonce, plus a clean response body.
	 */
	private function guard() {
		// A stray PHP warning printed during a network transfer corrupts the
		// JSON body, and the browser can then only say "something went wrong".
		// Warnings still reach the error log.
		@ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.display_errors_Disallowed, Squiz.PHP.DiscouragedFunctions -- keeps the JSON response intact. lifts the time limit for one slice of a long backup; the work is still bounded by its own deadline.
		if ( ! current_user_can( $this->cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'dadsfam-backups' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'dadsfam-backups' ) ), 400 );
		}
	}

	/**
	 * Sanitise a flat array of posted values.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	private function clean( $in ) {
		$out = array();
		foreach ( (array) $in as $k => $v ) {
			$out[ sanitize_key( $k ) ] = is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
		}
		return $out;
	}

	/**
	 * The destination keys this plugin owns (an add-on manages its own).
	 *
	 * @return array
	 */
	private function own_destinations() {
		return array_keys( dadsfam_backups_offsite_defaults()['destinations'] );
	}


	/**
	 * The loopback endpoint that keeps an upload going with the page closed.
	 *
	 * Called by the plugin itself over a cookie-less request, so a nonce is not
	 * available; a secret held only on this server is what proves the call is
	 * genuine.
	 */
	public function background_worker() {
		$secret = isset( $_POST['secret'] ) ? (string) wp_unslash( $_POST['secret'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with hash_equals against a server-held secret.
		if ( ! DadsFam_Backups_Offsite::instance()->verify_worker_secret( $secret ) ) {
			status_header( 403 );
			wp_die( '', '', array( 'response' => 403 ) );
		}
		// Answer the loopback straight away so the caller's non-blocking request
		// returns, then carry on working after the connection closes.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			echo 'ok'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal.
			fastcgi_finish_request();
		}
		DadsFam_Backups_Offsite::instance()->run_background_worker();
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/* --------------------------------------------------------------------- */
	/* Settings                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Save the off-site settings shown on the tab.
	 *
	 * Connection tokens are held on the server and are never accepted from the
	 * browser, so a saved form can never blank one out.
	 */
	public function save_settings() {
		$this->guard();

		$posted   = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- sanitised field by field below; nonce verified in guard().
		$saved    = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$defaults = dadsfam_backups_offsite_defaults();
		$out      = wp_parse_args( $saved, $defaults );

		foreach ( $this->own_destinations() as $key ) {
			$current = isset( $out['destinations'][ $key ] ) && is_array( $out['destinations'][ $key ] ) ? $out['destinations'][ $key ] : $defaults['destinations'][ $key ];
			$in      = isset( $posted['destinations'][ $key ] ) && is_array( $posted['destinations'][ $key ] ) ? $this->clean( $posted['destinations'][ $key ] ) : array();

			$current['enabled']   = ! empty( $in['enabled'] ) ? 1 : 0;
			$current['folder']    = isset( $in['folder'] ) ? sanitize_text_field( $in['folder'] ) : $current['folder'];
			$current['retention'] = isset( $in['retention'] ) ? max( 0, (int) $in['retention'] ) : (int) $current['retention'];

			// Without a connection there is nothing to switch on.
			if ( empty( $current['refresh_token'] ) ) {
				$current['enabled'] = 0;
			}
			$out['destinations'][ $key ] = $current;
		}

		$out['delete_local_after_upload'] = ! empty( $posted['delete_local_after_upload'] ) ? 1 : 0;

		dadsfam_backups_offsite_save( $out );
		wp_send_json_success( array( 'message' => __( 'Saved.', 'dadsfam-backups' ) ) );
	}

	/**
	 * Test one destination with what is currently on screen.
	 */
	public function test_destination() {
		$this->guard();

		$which = isset( $_POST['which'] ) ? sanitize_key( wp_unslash( $_POST['which'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		if ( ! in_array( $which, $this->own_destinations(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown destination.', 'dadsfam-backups' ) ) );
		}

		// Start from what is stored, then layer the on-screen values over it.
		// The connection token lives on the server and is never sent to the
		// browser, so testing from the form alone would always look
		// disconnected even when the account is linked.
		$settings = dadsfam_backups_offsite_settings();
		$base     = isset( $settings['destinations'][ $which ] ) ? (array) $settings['destinations'][ $which ] : array();
		$posted   = isset( $_POST['config'] ) && is_array( $_POST['config'] ) ? $this->clean( wp_unslash( $_POST['config'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- sanitised by clean(); nonce verified in guard().
		unset( $posted['refresh_token'], $posted['client_secret'] );

		$dest = DadsFam_Backups_Offsite::instance()->make( $which, wp_parse_args( $posted, $base ) );
		if ( ! $dest ) {
			wp_send_json_error( array( 'message' => __( 'Could not build that destination.', 'dadsfam-backups' ) ) );
		}
		$res = $dest->test();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Connected and working.', 'dadsfam-backups' ) ) );
	}

	/* --------------------------------------------------------------------- */
	/* Sending a backup off-site                                             */
	/* --------------------------------------------------------------------- */

	/**
	 * Queue a backup and start the upload.
	 *
	 * The upload is never done in this request: a large archive would run past
	 * the host's time limit. It is queued, the background worker is started so
	 * it finishes even with the page closed, and the browser drives the same
	 * work in slices while it stays open.
	 */
	public function upload_now() {
		$this->guard();
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Missing backup ID.', 'dadsfam-backups' ) ) );
		}

		$offsite = DadsFam_Backups_Offsite::instance();
		$offsite->clear_cancel(); // An explicit request overrides an earlier cancel.

		$queued = $offsite->queue_backup( $id, true );
		if ( is_wp_error( $queued ) ) {
			wp_send_json_error( array( 'message' => $queued->get_error_message() ) );
		}
		$offsite->kick_background();

		wp_send_json_success(
			array(
				'message' => __( 'Queued — uploading now. This carries on in the background even if you close the page; keep it open to watch it.', 'dadsfam-backups' ),
				'engage'  => true,
				'pending' => $offsite->pending_count(),
			)
		);
	}

	/**
	 * How the current upload is going.
	 */
	public function upload_progress() {
		$this->guard();
		$offsite = DadsFam_Backups_Offsite::instance();
		$p       = $offsite->progress();
		$pending = $offsite->pending_count();
		$active  = is_array( $p )
			&& ! empty( $p['total'] )
			&& isset( $p['updated'] )
			&& ( time() - (int) $p['updated'] ) < 3 * MINUTE_IN_SECONDS
			&& $pending > 0;

		$sent  = ( $active && isset( $p['sent'] ) ) ? (int) $p['sent'] : 0;
		$total = $active ? (int) $p['total'] : 0;

		wp_send_json_success(
			array(
				'active'  => $active,
				'label'   => $active ? sprintf(
					/* translators: 1: file name, 2: destination name */
					__( 'Sending %1$s to %2$s…', 'dadsfam-backups' ),
					isset( $p['file'] ) ? $p['file'] : '',
					isset( $p['dest_label'] ) ? $p['dest_label'] : ''
				) : '',
				'pct'     => ( $active && $total > 0 ) ? (int) floor( $sent * 100 / $total ) : 0,
				'human'   => $active ? sprintf(
					/* translators: 1: amount sent, 2: total size */
					__( '%1$s of %2$s', 'dadsfam-backups' ),
					DadsFam_Backups_Filesystem::human_size( $sent ),
					DadsFam_Backups_Filesystem::human_size( $total )
				) : '',
				'pending' => $pending,
			)
		);
	}

	/**
	 * Advance the upload by one slice.
	 */
	public function upload_tick() {
		$this->guard();
		$seconds = isset( $_POST['seconds'] ) ? (int) $_POST['seconds'] : 20; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		// A page from 2.0.1 on says so, and is told when an upload is waiting for
		// its next try; an older page is told to stop asking instead.
		$modern = isset( $_POST['v'] ) && (int) $_POST['v'] >= 2; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().

		$state = null;
		$error = '';
		try {
			$state = DadsFam_Backups_Offsite::instance()->tick_upload( $seconds, $modern );
		} catch ( Throwable $t ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: 1: error message, 2: file, 3: line */
					__( 'Off-site upload threw: %1$s (%2$s line %3$d).', 'dadsfam-backups' ),
					$t->getMessage(),
					$t->getFile(),
					$t->getLine()
				),
				'error'
			);
			$error = $t->getMessage();
		}

		// Exactly one response, and outside the try/catch: wp_send_json_*
		// exits through wp_die(), which must not be caught or the response is
		// written twice and the JSON is corrupted.
		if ( '' !== $error ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: error message */
						__( 'The upload stopped with an error: %s. Help & tools → Activity has the detail.', 'dadsfam-backups' ),
						$error
					),
				)
			);
		}
		wp_send_json_success( $state );
	}

	/**
	 * Stop uploading and clear the queue.
	 */
	public function upload_cancel() {
		$this->guard();
		$cleared = DadsFam_Backups_Offsite::instance()->cancel_uploads();
		wp_send_json_success(
			array(
				'message' => __( 'Stopped. Anything still queued was cleared — your local backups are untouched.', 'dadsfam-backups' ),
				'cleared' => (int) $cleared,
				'pending' => 0,
			)
		);
	}

	/**
	 * What is currently stored at each destination.
	 */
	public function remote_list() {
		$this->guard();
		$refresh = ! empty( $_POST['refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		wp_send_json_success(
			array(
				'inventory' => DadsFam_Backups_Offsite::instance()->remote_inventory( $refresh ),
				'checked'   => DadsFam_Backups_Offsite::instance()->inventory_time(),
			)
		);
	}

	/* --------------------------------------------------------------------- */
	/* Cloud restore — resumable pull of an off-site backup onto the server  */
	/* --------------------------------------------------------------------- */

	/**
	 * Guard shared by the cloud-restore handlers: permission and nonce.
	 *
	 * @return bool True when all checks pass (otherwise the response is sent).
	 */
	private function cloud_guard(): bool {
		$this->guard();
		if ( ! dadsfam_backups_offsite_active() ) {
			wp_send_json_error( array( 'message' => __( 'Off-site storage is currently being handled by an older DadsFam Backups Pro. Update Pro to use this.', 'dadsfam-backups' ) ), 400 );
		}
		return true;
	}


	/**
	 * Run a cloud-restore action and always answer with JSON.
	 *
	 * Without this a PHP error anywhere in the download path returns a 500 with
	 * no body, which the dashboard can only report as "Something went wrong" —
	 * useless to the person trying to get their site back. Any failure is now
	 * caught, written to the log, and returned as a message they can act on.
	 *
	 * @param callable $action Action returning an array or WP_Error.
	 */
	private function cloud_respond( callable $action ): void {
		try {
			$res = $action();
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
			}
			wp_send_json_success( $res );
		} catch ( Throwable $e ) {
			$msg = sprintf(
				/* translators: 1: error message, 2: file, 3: line */
				__( 'The download could not start: %1$s (%2$s line %3$d)', 'dadsfam-backups' ),
				$e->getMessage(),
				basename( $e->getFile() ),
				$e->getLine()
			);
			if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
				DadsFam_Backups_Logger::log( 'Cloud restore error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'error' );
			}
			wp_send_json_error( array( 'message' => $msg ), 500 );
		}
	}

	/**
	 * List the restore points available across every off-site destination,
	 * folded together with what is already on the server.
	 */
	public function cloud_points(): void {
		$this->cloud_guard();
		$refresh = ! empty( $_POST['refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in cloud_guard().
		$points  = DadsFam_Backups_Cloud_Restore::instance()->list_restore_points( $refresh );
		wp_send_json_success(
			array(
				'points' => $points,
				'state'  => DadsFam_Backups_Cloud_Restore::instance()->get_state(),
			)
		);
	}

	/**
	 * Begin pulling a chosen backup down from a destination.
	 */
	public function cloud_pull_start(): void {
		$this->cloud_guard();
		$dest = isset( $_POST['dest'] ) ? sanitize_key( wp_unslash( $_POST['dest'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in cloud_guard().
		$file = isset( $_POST['file'] ) ? basename( sanitize_text_field( wp_unslash( $_POST['file'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in cloud_guard().

		$pass = isset( $_POST['passphrase'] ) ? (string) wp_unslash( $_POST['passphrase'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in cloud_guard(). an encryption passphrase must reach the decrypter byte for byte; sanitising it would corrupt it. It is never echoed, never stored in the browser-facing state, and goes straight to the decrypter.

		$this->cloud_respond(
			static function () use ( $dest, $file, $pass ) {
				$res = DadsFam_Backups_Cloud_Restore::instance()->start( $dest, $file, $pass );
				return is_wp_error( $res ) ? $res : array( 'state' => $res );
			}
		);
	}

	/**
	 * Advance the current download by one time-boxed slice and report progress.
	 */
	public function cloud_pull_tick(): void {
		$this->cloud_guard();
		$this->cloud_respond(
			static function () {
				return array( 'state' => DadsFam_Backups_Cloud_Restore::instance()->tick( 15 ) );
			}
		);
	}

	/**
	 * Cancel the running download.
	 */
	public function cloud_pull_cancel(): void {
		$this->cloud_guard();
		wp_send_json_success( DadsFam_Backups_Cloud_Restore::instance()->cancel() );
	}

	/**
	 * Retry a failed download, resuming from where it stopped.
	 */
	public function cloud_pull_retry(): void {
		$this->cloud_guard();
		$this->cloud_respond(
			static function () {
				$res = DadsFam_Backups_Cloud_Restore::instance()->retry();
				return is_wp_error( $res ) ? $res : array( 'state' => $res );
			}
		);
	}

	/**
	 * Clear a finished or errored download so the panel resets.
	 */
	public function cloud_pull_dismiss(): void {
		$this->cloud_guard();
		wp_send_json_success( DadsFam_Backups_Cloud_Restore::instance()->dismiss() );
	}
}

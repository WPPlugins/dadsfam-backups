<?php
/**
 * AJAX endpoints for the 1.14.0 protections: restore preview, safety copies
 * and undo, pins and notes, the privacy check, other plugins' backups and the
 * weekly report. Each one checks the capability and nonce the rest of the
 * plugin uses, then hands off to the class that does the work.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX handlers.
 */
class DadsFam_Backups_Protect_Ajax {

	/**
	 * Register the handlers.
	 */
	public static function hooks() {
		$map = array(
			'dadsfam_backups_restore_preview' => 'restore_preview',
			'dadsfam_backups_safety_start'    => 'safety_start',
			'dadsfam_backups_safety_used'     => 'safety_used',
			'dadsfam_backups_backup_update'   => 'backup_update',
			'dadsfam_backups_privacy_check'   => 'privacy_check',
			'dadsfam_backups_foreign_scan'    => 'foreign_scan',
			'dadsfam_backups_foreign_exclude' => 'foreign_exclude',
			'dadsfam_backups_foreign_dismiss' => 'foreign_dismiss',
			'dadsfam_backups_weekly_test'     => 'weekly_test',
		);
		foreach ( $map as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Capability + nonce, or stop with a JSON error.
	 */
	private static function guard() {
		if ( ! current_user_can( apply_filters( 'dadsfam_backups_capability', 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'dadsfam-backups' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'dadsfam-backups' ) ), 400 );
		}
	}

	/**
	 * Restore parts from the request.
	 *
	 * @return array
	 */
	private static function parts() {
		$out = array();
		foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
			$out[ $c ] = ! empty( $_POST[ $c ] );
		}
		return $out;
	}

	/**
	 * A string field from the request.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function field( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * A list of strings from the request.
	 *
	 * @param string $key Field.
	 * @return array
	 */
	private static function list_field( $key ) {
		$raw = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); each item sanitised below.
		$out = array();
		foreach ( (array) $raw as $v ) {
			if ( is_scalar( $v ) ) {
				$out[] = sanitize_text_field( (string) $v );
			}
		}
		return $out;
	}

	/**
	 * Send a result, turning a WP_Error into a JSON error.
	 *
	 * @param mixed $result Result.
	 */
	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * What would this restore remove or change?
	 */
	public static function restore_preview() {
		self::guard();
		self::respond( DadsFam_Backups_Impact::preview( self::field( 'id' ), self::parts() ) );
	}

	/**
	 * Start a safety copy ahead of a restore. The browser then drives it with
	 * the normal backup tick, exactly like a manual backup.
	 */
	public static function safety_start() {
		self::guard();
		$result = DadsFam_Backups_Safety::start( self::field( 'id' ), self::parts() );
		if ( is_wp_error( $result ) ) {
			self::respond( $result );
		}
		wp_send_json_success(
			array(
				'id'      => isset( $result['id'] ) ? (string) $result['id'] : '',
				'message' => __( 'Taking a safety copy first…', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * A safety copy is being restored (the undo): stop offering it.
	 */
	public static function safety_used() {
		self::guard();
		wp_send_json_success( array( 'marked' => DadsFam_Backups_Safety::mark_used( self::field( 'id' ) ) ) );
	}

	/**
	 * Pin/unpin a backup or change its note.
	 */
	public static function backup_update() {
		self::guard();
		$changes = array();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( isset( $_POST['pinned'] ) ) {
			$changes['pinned'] = self::field( 'pinned' );
		}
		if ( isset( $_POST['note'] ) ) {
			$changes['note'] = self::field( 'note' );
		}
		// phpcs:enable
		self::respond( DadsFam_Backups_Pins::update( self::field( 'id' ), $changes ) );
	}

	/**
	 * Run the privacy check now.
	 */
	public static function privacy_check() {
		self::guard();
		$result = DadsFam_Backups_Privacy::check();
		if ( 'exposed' === $result['status'] ) {
			$result['fix'] = DadsFam_Backups_Privacy::fix( $result );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Other plugins' backup folders inside this site.
	 */
	public static function foreign_scan() {
		self::guard();
		$fresh = '1' === self::field( 'fresh' );
		wp_send_json_success( array( 'found' => DadsFam_Backups_Foreign::detect( $fresh ) ) );
	}

	/**
	 * Skip those folders in future backups.
	 */
	public static function foreign_exclude() {
		self::guard();
		$added = DadsFam_Backups_Foreign::exclude( self::list_field( 'paths' ) );
		if ( is_wp_error( $added ) ) {
			self::respond( $added );
		}
		wp_send_json_success(
			array(
				'added'   => $added,
				'message' => __( 'Done — those folders are skipped from the next backup onwards. Nothing was deleted.', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * Keep backing those folders up; stop suggesting it.
	 */
	public static function foreign_dismiss() {
		self::guard();
		DadsFam_Backups_Foreign::dismiss( self::list_field( 'paths' ) );
		wp_send_json_success( array( 'message' => __( 'Fine — they will keep being backed up.', 'dadsfam-backups' ) ) );
	}

	/**
	 * Send the weekly report now.
	 */
	public static function weekly_test() {
		self::guard();
		if ( DadsFam_Backups_Health::send_weekly( true ) ) {
			wp_send_json_success( array( 'message' => __( 'Sent. Check your inbox (and spam folder).', 'dadsfam-backups' ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'WordPress could not send the email. Check that this site can send mail (an SMTP plugin usually fixes this).', 'dadsfam-backups' ) ) );
	}
}

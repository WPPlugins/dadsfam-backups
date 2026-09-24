<?php
/**
 * AJAX endpoints for the 1.15.0 tools: transfer links and copying a backup
 * from another site, converting UpdraftPlus backups, and browsing a backup to
 * download or put back single files. Every endpoint checks the same
 * capability and nonce as the rest of the plugin.
 *
 * @package DadsFam_Backups
 * @since   1.15.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX handlers for the tools.
 */
class DadsFam_Backups_Tools_Ajax {

	/**
	 * Register the handlers.
	 */
	public static function hooks() {
		$map = array(
			'dadsfam_backups_transfer_link'   => 'transfer_link',
			'dadsfam_backups_transfer_revoke' => 'transfer_revoke',
			'dadsfam_backups_fetch_start'     => 'fetch_start',
			'dadsfam_backups_fetch_tick'      => 'fetch_tick',
			'dadsfam_backups_fetch_cancel'    => 'fetch_cancel',
			'dadsfam_backups_updraft_start'   => 'updraft_start',
			'dadsfam_backups_updraft_tick'    => 'updraft_tick',
			'dadsfam_backups_updraft_cancel'  => 'updraft_cancel',
			'dadsfam_backups_browse'          => 'browse',
			'dadsfam_backups_putback_start'   => 'putback_start',
			'dadsfam_backups_putback_tick'    => 'putback_tick',
			'dadsfam_backups_putback_undo'    => 'putback_undo',
		);
		foreach ( $map as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
		add_action( 'admin_post_dadsfam_backups_file', array( 'DadsFam_Backups_Browse', 'download' ) );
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
	 * A text field from the request.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function field( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * A path from the request, checked by DadsFam_Backups_Browse::clean_path()
	 * (file names can legitimately contain characters a text sanitiser strips).
	 *
	 * @param string $key Field.
	 * @return string|false
	 */
	private static function path_field( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); validated by clean_path().
		$raw = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		return DadsFam_Backups_Browse::clean_path( is_string( $raw ) ? wp_check_invalid_utf8( $raw ) : '' );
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
	 * Create a transfer link.
	 */
	public static function transfer_link() {
		self::guard();
		self::respond( DadsFam_Backups_Transfer::create_link( self::field( 'id' ), (int) self::field( 'hours' ) ) );
	}

	/**
	 * Switch a transfer link off.
	 */
	public static function transfer_revoke() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		wp_send_json_success(
			array(
				'revoked' => DadsFam_Backups_Transfer::revoke( $url ),
				'message' => __( 'Link switched off. It no longer works anywhere.', 'dadsfam-backups' ),
			)
		);
	}

	/**
	 * Start copying a backup from another site.
	 */
	public static function fetch_start() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		self::respond( DadsFam_Backups_Transfer::start( $url ) );
	}

	/**
	 * Copy the next pieces.
	 */
	public static function fetch_tick() {
		self::guard();
		wp_send_json_success( DadsFam_Backups_Transfer::tick() );
	}

	/**
	 * Stop copying.
	 */
	public static function fetch_cancel() {
		self::guard();
		DadsFam_Backups_Transfer::cancel();
		wp_send_json_success( array( 'message' => __( 'Copy cancelled. Nothing was added.', 'dadsfam-backups' ) ) );
	}

	/**
	 * Start converting an UpdraftPlus backup.
	 */
	public static function updraft_start() {
		self::guard();
		self::respond( DadsFam_Backups_Updraft::start( self::field( 'set' ) ) );
	}

	/**
	 * Convert the next part.
	 */
	public static function updraft_tick() {
		self::guard();
		wp_send_json_success( DadsFam_Backups_Updraft::tick() );
	}

	/**
	 * Stop converting.
	 */
	public static function updraft_cancel() {
		self::guard();
		DadsFam_Backups_Updraft::cancel();
		wp_send_json_success( array( 'message' => __( 'Conversion cancelled. Nothing was added, and the UpdraftPlus files are untouched.', 'dadsfam-backups' ) ) );
	}

	/**
	 * List one folder of a backup.
	 */
	public static function browse() {
		self::guard();
		$path = self::path_field( 'path' );
		if ( false === $path ) {
			wp_send_json_error( array( 'message' => __( 'That is not a valid folder.', 'dadsfam-backups' ) ) );
		}
		self::respond( DadsFam_Backups_Browse::listing( self::field( 'id' ), $path ) );
	}

	/**
	 * Start putting back a file or folder.
	 */
	public static function putback_start() {
		self::guard();
		$path = self::path_field( 'path' );
		if ( false === $path ) {
			wp_send_json_error( array( 'message' => __( 'That is not a valid file or folder.', 'dadsfam-backups' ) ) );
		}
		self::respond( DadsFam_Backups_Browse::start( self::field( 'id' ), $path, self::field( 'mode' ) ) );
	}

	/**
	 * Put back the next files.
	 */
	public static function putback_tick() {
		self::guard();
		wp_send_json_success( DadsFam_Backups_Browse::tick() );
	}

	/**
	 * Undo the last put-back.
	 */
	public static function putback_undo() {
		self::guard();
		self::respond( DadsFam_Backups_Browse::undo() );
	}
}

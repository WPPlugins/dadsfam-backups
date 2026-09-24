<?php
/**
 * "Are my backups actually private?" — a self-test of the backups folder.
 *
 * The folder is protected with .htaccess (Apache/LiteSpeed) and web.config
 * (IIS). Nginx ignores both, so on an Nginx server a backup archive can be
 * downloadable by anyone who guesses its name. Rather than assume, this test
 * puts a harmless text file with a random name and random contents in the
 * folder, asks this server to fetch it over the web, and deletes it again.
 * If the random contents come back, the folder is open.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Check and report whether the backups folder can be reached from the web.
 */
class DadsFam_Backups_Privacy {

	/**
	 * Option holding the last result.
	 */
	const OPT = 'dadsfam_backups_privacy';

	/**
	 * Re-test when the stored result is older than this.
	 */
	const MAX_AGE = WEEK_IN_SECONDS;

	/**
	 * Last stored result, without testing.
	 *
	 * @return array status (private|exposed|unknown), checked, code, detail, server, nginx.
	 */
	public static function result() {
		$r = get_option( self::OPT, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * Last result, re-testing first if it is missing or stale and $allow_check.
	 *
	 * @param bool $allow_check Whether a network test may run now.
	 * @return array
	 */
	public static function status( $allow_check = false ) {
		$r = self::result();
		if ( $allow_check && ( empty( $r['checked'] ) || time() - (int) $r['checked'] > self::MAX_AGE ) ) {
			$r = self::check();
		}
		return $r;
	}

	/**
	 * Web address of the backups folder, or '' when it is outside the site.
	 *
	 * @return string
	 */
	public static function folder_url() {
		$dir = trailingslashit( wp_normalize_path( DadsFam_Backups_Filesystem::instance()->dir() ) );

		$up = wp_get_upload_dir();
		if ( empty( $up['error'] ) && ! empty( $up['basedir'] ) ) {
			$base = trailingslashit( wp_normalize_path( $up['basedir'] ) );
			if ( 0 === strpos( $dir, $base ) ) {
				return trailingslashit( $up['baseurl'] ) . substr( $dir, strlen( $base ) );
			}
		}
		$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		if ( 0 === strpos( $dir, $content ) ) {
			return trailingslashit( content_url() ) . substr( $dir, strlen( $content ) );
		}
		$root = trailingslashit( wp_normalize_path( ABSPATH ) );
		if ( 0 === strpos( $dir, $root ) ) {
			return trailingslashit( site_url() ) . substr( $dir, strlen( $root ) );
		}
		return '';
	}

	/**
	 * Run the test now and store the result.
	 *
	 * @return array
	 */
	public static function check() {
		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();

		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$result = array(
			'checked' => time(),
			'status'  => 'unknown',
			'code'    => 0,
			'detail'  => '',
			'server'  => $server,
			'nginx'   => false !== stripos( $server, 'nginx' ),
			'path'    => '',
		);

		$url = self::folder_url();
		if ( '' === $url ) {
			$result['status'] = 'private';
			$result['detail'] = __( 'Your backups are kept outside the website\'s folders, so they cannot be reached from the internet at all.', 'dadsfam-backups' );
			update_option( self::OPT, $result, false );
			return $result;
		}
		$result['path'] = (string) wp_parse_url( $url, PHP_URL_PATH );

		$token = wp_generate_password( 32, false );
		$name  = 'dfb-privacy-check-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
		$file  = trailingslashit( $fs->dir() ) . $name;

		if ( false === @file_put_contents( $file, $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- throwaway test file in the plugin's own folder; failure is reported below.
			$result['detail'] = __( 'The test file could not be written to the backups folder, so privacy could not be checked.', 'dadsfam-backups' );
			update_option( self::OPT, $result, false );
			return $result;
		}

		$response = wp_remote_get(
			$url . $name,
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter.
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		wp_delete_file( $file );

		if ( is_wp_error( $response ) ) {
			$result['detail'] = __( 'This server could not reach itself over the web to run the test. Some hosts block that; it does not mean anything is wrong.', 'dadsfam-backups' );
		} else {
			$code           = (int) wp_remote_retrieve_response_code( $response );
			$body           = (string) wp_remote_retrieve_body( $response );
			$result['code'] = $code;
			if ( 200 === $code && false !== strpos( $body, $token ) ) {
				$result['status'] = 'exposed';
				$result['detail'] = __( 'A test file placed in your backups folder could be downloaded from the internet. Anyone who guesses a backup\'s name could download your whole site.', 'dadsfam-backups' );
			} elseif ( $code >= 200 && $code < 500 ) {
				$result['status'] = 'private';
				$result['detail'] = __( 'A test file in your backups folder could not be downloaded from the internet. Your backups are private.', 'dadsfam-backups' );
			} else {
				$result['detail'] = sprintf(
					/* translators: %d: HTTP status code */
					__( 'The server answered the test with an error (%d), so the result is not certain. Try again later.', 'dadsfam-backups' ),
					$code
				);
			}
		}

		update_option( self::OPT, $result, false );
		if ( 'exposed' === $result['status'] ) {
			DadsFam_Backups_Logger::log( __( 'Privacy check: the backups folder can be reached from the internet. See Settings → Privacy for the fix.', 'dadsfam-backups' ), 'error' );
		}
		return $result;
	}

	/**
	 * Plain-English fix for an exposed folder, with a copy-paste rule.
	 *
	 * @param array $result A check result.
	 * @return array text, snippet.
	 */
	public static function fix( array $result ) {
		$path = ! empty( $result['path'] ) ? untrailingslashit( (string) $result['path'] ) : '/wp-content/uploads/dadsfam-backups';
		if ( ! empty( $result['nginx'] ) ) {
			return array(
				'text'    => __( 'Your site runs on Nginx, which ignores the protection file this plugin puts in the folder. Send your host this message: "Please block all web access to this folder for my WordPress site", with the rule below. Most hosts add it in a few minutes.', 'dadsfam-backups' ),
				'snippet' => 'location ^~ ' . $path . '/ { deny all; return 403; }',
			);
		}
		return array(
			'text'    => __( 'Your server is not obeying the protection file (.htaccess) in the backups folder. Ask your host to allow .htaccess files, or to block all web access to this folder:', 'dadsfam-backups' ),
			'snippet' => $path . '/',
		);
	}
}

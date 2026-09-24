<?php
/**
 * Secure, self-expiring download links for backups.
 *
 * A link is a one-off URL carrying a random 64-character token. Only a SHA-256
 * hash of the token is stored, so a database leak never exposes a usable link.
 * Links stop working automatically after a configurable lifetime (default 24h)
 * whether they were used or not, and can optionally be single-use.
 *
 * The public endpoint runs through admin-post.php (works with or without a
 * logged-in user) and streams the file in chunks with HTTP range support so
 * large backups download reliably and can be resumed.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

class DadsFam_Backups_Download {

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Download
	 */
	private static $instance = null;

	/**
	 * Token hash to consume after a completed single-use download.
	 *
	 * @var string
	 */
	private $consume_hash = '';

	/**
	 * Backup ID for the current request (for logging).
	 *
	 * @var string
	 */
	private $current_id = '';

	/**
	 * Boot.
	 *
	 * @return DadsFam_Backups_Download
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Primary: a clean single-parameter front-end link (?dadsfam_backups_download=TOKEN)
		// so there is no "&" for email apps or scanners to entity-encode and break.
		add_action( 'init', array( $this, 'maybe_handle' ) );
		// Legacy / belt-and-braces path via admin-post.php (older emails).
		add_action( 'admin_post_dadsfam_backups_dl', array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_dadsfam_backups_dl', array( $this, 'handle' ) );
	}

	/**
	 * Front-end entry point. Fires on every request but only acts when the
	 * download parameter is present.
	 */
	public function maybe_handle() {
		if ( isset( $_GET['dadsfam_backups_download'] ) && '' !== (string) $_GET['dadsfam_backups_download'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- presence check only; token is unslashed and hex-filtered in handle()
			$this->handle();
		}
	}

	/* -------------------------------------------------------------------- */
	/* Link creation                                                        */
	/* -------------------------------------------------------------------- */

	/**
	 * Create a one-off download link for a backup.
	 *
	 * @param string   $backup_id Backup ID.
	 * @param int|null $ttl       Lifetime in seconds. Null = use the setting.
	 * @return string Full URL, or '' if the backup ID is invalid.
	 */
	public static function create_link( $backup_id, $ttl = null ) {
		$fs = DadsFam_Backups_Filesystem::instance();
		$id = $fs->sanitize_id( $backup_id );
		if ( '' === $id ) {
			return '';
		}

		$settings = dadsfam_backups_get_settings();
		if ( null === $ttl ) {
			$hours = isset( $settings['dl_link_hours'] ) ? (int) $settings['dl_link_hours'] : 24;
			$ttl   = max( 1, $hours ) * HOUR_IN_SECONDS;
		}
		$ttl = max( 60, (int) $ttl );

		$token = bin2hex( random_bytes( 32 ) );
		$hash  = hash( 'sha256', $token );

		$store = self::all();
		self::prune( $store );
		$store[ $hash ] = array(
			'backup'  => $id,
			'expires' => time() + $ttl,
			'single'  => ! empty( $settings['dl_link_single_use'] ) ? 1 : 0,
		);
		update_option( DADSFAM_BACKUPS_OPT_DLTOKENS, $store, false );

		self::slog(
			sprintf(
				/* translators: 1: backup id, 2: lifetime label, 3: one-time note */
				__( 'Secure download link created for %1$s (expires in %2$s%3$s).', 'dadsfam-backups' ),
				$id,
				self::lifetime_label( $ttl ),
				! empty( $store[ $hash ]['single'] ) ? __( ', one-time', 'dadsfam-backups' ) : ''
			),
			'info'
		);

		// Single-parameter, front-end URL: no "&" for email clients to
		// entity-encode and break, so the token always arrives intact.
		return add_query_arg( 'dadsfam_backups_download', $token, home_url( '/' ) );
	}

	/**
	 * Switch a link off before it expires (1.15.0: "Switch this link off now").
	 *
	 * @since 1.15.0
	 *
	 * @param string $token Raw token from the link.
	 * @return bool Whether a live link was found and removed.
	 */
	public static function revoke( $token ) {
		$token = preg_replace( '/[^a-f0-9]/', '', (string) $token );
		if ( 64 !== strlen( $token ) ) {
			return false;
		}
		$hash  = hash( 'sha256', $token );
		$store = self::all();
		if ( ! isset( $store[ $hash ] ) ) {
			return false;
		}
		self::consume( $hash );
		return true;
	}

	/**
	 * Human sentence describing how long a link lasts (for email copy).
	 *
	 * @param int|null $ttl Seconds, or null for the configured lifetime.
	 * @return string
	 */
	public static function lifetime_label( $ttl = null ) {
		if ( null === $ttl ) {
			$settings = dadsfam_backups_get_settings();
			$hours    = isset( $settings['dl_link_hours'] ) ? (int) $settings['dl_link_hours'] : 24;
		} else {
			$hours = (int) round( $ttl / HOUR_IN_SECONDS );
		}
		$hours = max( 1, $hours );
		if ( $hours < 48 ) {
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $hours, 'dadsfam-backups' ), $hours );
		}
		$days = (int) round( $hours / 24 );
		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $days, 'dadsfam-backups' ), $days );
	}

	/* -------------------------------------------------------------------- */
	/* Endpoint                                                             */
	/* -------------------------------------------------------------------- */

	/**
	 * Handle a download request from an email link.
	 */
	public function handle() {
		// The token arrives as ?dadsfam_backups_download=TOKEN (email links) or the legacy
		// k= parameter. Both are accepted.
		$raw = '';
		if ( isset( $_GET['dadsfam_backups_download'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = (string) wp_unslash( $_GET['dadsfam_backups_download'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- token is hex-filtered (preg_replace) on the next line
		} elseif ( isset( $_GET['k'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = (string) wp_unslash( $_GET['k'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- token is hex-filtered (preg_replace) on the next line
		}
		$token = preg_replace( '/[^a-f0-9]/', '', $raw );

		// Ask caching layers not to cache this response.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the standard constant caching plugins read; it only works under this exact name.
		}

		if ( '' === $token ) {
			$this->deny( __( 'This download link looks incomplete — your email app may have altered it. Try copying the whole link into your browser address bar.', 'dadsfam-backups' ), 400 );
		}

		$rec = self::peek( $token );
		if ( false === $rec ) {
			// Only log genuine-looking tokens (full length) so random bot noise
			// on the front-end doesn't flood the activity log.
			if ( 64 === strlen( $token ) ) {
				self::slog(
					sprintf(
						/* translators: %s: IP address */
						__( 'A download link was used after it expired or had already been used (IP %s).', 'dadsfam-backups' ),
						self::client_ip()
					),
					'warning'
				);
			}
			$this->deny( __( 'This download link has expired or is no longer valid.', 'dadsfam-backups' ), 410 );
		}

		$fs   = DadsFam_Backups_Filesystem::instance();
		$path = $fs->archive_path( $rec['backup'] );
		$real = realpath( $path );
		$dir  = realpath( $fs->dir() );
		if ( ! $real || ! $dir || 0 !== strpos( $real, $dir ) || ! is_file( $real ) ) {
			self::slog(
				sprintf(
					/* translators: 1: backup id, 2: IP */
					__( 'A download link for %1$s was used, but the backup file is missing (IP %2$s).', 'dadsfam-backups' ),
					$rec['backup'],
					self::client_ip()
				),
				'warning'
			);
			$this->deny( __( 'That backup file is no longer available on the server.', 'dadsfam-backups' ), 404 );
		}

		// Log the download once, on the opening request. Range requests are
		// continuations/segments of the same download, so they are not logged.
		if ( empty( $_SERVER['HTTP_RANGE'] ) ) {
			self::slog(
				sprintf(
					/* translators: 1: backup id, 2: who, 3: IP */
					__( 'Backup %1$s downloaded via secure link (%2$s, IP %3$s).', 'dadsfam-backups' ),
					$rec['backup'],
					self::requester_label(),
					self::client_ip()
				),
				'success'
			);
		}

		$this->consume_hash = ! empty( $rec['single'] ) ? $rec['hash'] : '';
		$this->current_id   = $rec['backup'];
		$this->stream( $real );
	}

	/**
	 * Look up a token. Returns its record (plus 'hash') or false when missing
	 * or expired. Expired tokens are pruned as a side effect.
	 *
	 * @param string $token Raw token.
	 * @return array|false
	 */
	public static function peek( $token ) {
		$token = preg_replace( '/[^a-f0-9]/', '', (string) $token );
		if ( '' === $token || strlen( $token ) < 32 ) {
			return false;
		}
		$hash    = hash( 'sha256', $token );
		$store   = self::all();
		$changed = self::prune( $store );
		if ( $changed ) {
			update_option( DADSFAM_BACKUPS_OPT_DLTOKENS, $store, false );
		}
		if ( empty( $store[ $hash ] ) || ! is_array( $store[ $hash ] ) ) {
			return false;
		}
		$rec         = $store[ $hash ];
		$rec['hash'] = $hash;
		return $rec;
	}

	/**
	 * Stream a file to the browser with range support.
	 *
	 * @param string $path Absolute file path (already contained + verified).
	 */
	private function stream( $path ) {
		$size  = (int) filesize( $path );
		$name  = basename( $path );
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		$r     = self::compute_range( $size, $range );

		// Nothing must contaminate the binary stream.
		while ( ob_get_level() ) {
			@ob_end_clean();
		}
		if ( function_exists( 'session_write_close' ) ) {
			@session_write_close();
		}
		@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Must turn PHP output compression off before streaming a backup file, or the download is corrupted.
		if ( ! headers_sent() ) {
			@header_remove( 'Content-Encoding' );
		}
		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A large backup download must not time out mid-stream.
		ignore_user_abort( true );

		if ( 416 === $r['status'] ) {
			status_header( 416 );
			header( 'Content-Range: bytes */' . $size );
			exit;
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Accept-Ranges: bytes' );
		if ( 206 === $r['status'] ) {
			status_header( 206 );
			header( 'Content-Range: bytes ' . $r['start'] . '-' . $r['end'] . '/' . $size );
		}
		header( 'Content-Length: ' . $r['length'] );

		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			exit;
		}
		if ( $r['start'] > 0 ) {
			fseek( $fh, $r['start'] );
		}
		$remaining = (int) $r['length'];
		$chunk     = 1048576; // 1 MB.
		while ( $remaining > 0 && ! feof( $fh ) ) {
			if ( connection_aborted() ) {
				break;
			}
			$read = ( $remaining > $chunk ) ? $chunk : $remaining;
			$buf  = fread( $fh, $read );
			if ( false === $buf ) {
				break;
			}
			echo $buf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			flush();
			$remaining -= strlen( $buf );
		}
		fclose( $fh );

		// Consume a single-use link only after a full (non-range) download that
		// actually completed — never on a partial/range request, which browsers
		// and download managers issue many of for one file.
		if ( 200 === $r['status'] && $remaining <= 0 && '' !== $this->consume_hash ) {
			self::consume( $this->consume_hash );
			self::slog(
				sprintf(
					/* translators: %s: backup id */
					__( 'One-time download link for %s has now been used and closed.', 'dadsfam-backups' ),
					$this->current_id
				),
				'info'
			);
		}
		exit;
	}

	/**
	 * Work out which byte range to serve.
	 *
	 * Pure function (no I/O) so it can be unit-tested. Honours a single range;
	 * multi-range requests fall back to the first range. Returns an array with
	 * start, end, length and status (200 whole, 206 partial, 416 unsatisfiable).
	 *
	 * @param int    $size  File size in bytes.
	 * @param string $range Raw HTTP Range header value.
	 * @return array
	 */
	public static function compute_range( $size, $range ) {
		$size = (int) $size;
		$whole = array(
			'start'  => 0,
			'end'    => $size > 0 ? $size - 1 : 0,
			'length' => $size,
			'status' => 200,
		);
		$range = trim( (string) $range );
		if ( '' === $range || 0 !== stripos( $range, 'bytes=' ) || $size <= 0 ) {
			return $whole;
		}

		$spec = substr( $range, 6 );
		if ( false !== strpos( $spec, ',' ) ) {
			$spec = substr( $spec, 0, strpos( $spec, ',' ) ); // First range only.
		}
		$spec = trim( $spec );
		if ( '' === $spec || false === strpos( $spec, '-' ) ) {
			return $whole;
		}

		$parts = explode( '-', $spec, 2 );
		$s     = trim( $parts[0] );
		$e     = isset( $parts[1] ) ? trim( $parts[1] ) : '';

		if ( '' === $s ) {
			// Suffix range: last N bytes.
			$n = (int) $e;
			if ( $n <= 0 ) {
				return array_merge( $whole, array( 'status' => 416 ) );
			}
			if ( $n > $size ) {
				$n = $size;
			}
			$start = $size - $n;
			$end   = $size - 1;
		} else {
			if ( ! ctype_digit( $s ) ) {
				return $whole;
			}
			$start = (int) $s;
			$end   = ( '' === $e ) ? ( $size - 1 ) : (int) $e;
			if ( $end >= $size ) {
				$end = $size - 1;
			}
		}

		if ( $start < 0 || $start > $end || $start >= $size ) {
			return array_merge( $whole, array( 'status' => 416 ) );
		}

		return array(
			'start'  => $start,
			'end'    => $end,
			'length' => $end - $start + 1,
			'status' => 206,
		);
	}

	/* -------------------------------------------------------------------- */
	/* Storage helpers                                                      */
	/* -------------------------------------------------------------------- */

	/**
	 * All stored tokens.
	 *
	 * @return array
	 */
	private static function all() {
		$store = get_option( DADSFAM_BACKUPS_OPT_DLTOKENS, array() );
		return is_array( $store ) ? $store : array();
	}

	/**
	 * Drop expired tokens from a store (by reference).
	 *
	 * @param array $store Token store.
	 * @return bool Whether anything was removed.
	 */
	private static function prune( &$store ) {
		$now     = time();
		$changed = false;
		foreach ( $store as $hash => $rec ) {
			if ( ! is_array( $rec ) || empty( $rec['expires'] ) || (int) $rec['expires'] < $now ) {
				unset( $store[ $hash ] );
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * Remove a single token (single-use consumption or manual revoke).
	 *
	 * @param string $hash Token hash.
	 */
	private static function consume( $hash ) {
		$store = self::all();
		if ( isset( $store[ $hash ] ) ) {
			unset( $store[ $hash ] );
			update_option( DADSFAM_BACKUPS_OPT_DLTOKENS, $store, false );
		}
	}

	/**
	 * Write a line to the activity log (if the logger is available).
	 *
	 * @param string $message Message.
	 * @param string $level   info|success|warning|error.
	 */
	private static function slog( $message, $level = 'info' ) {
		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( $message, $level );
		}
	}

	/**
	 * Requester IP for the current request.
	 *
	 * @return string
	 */
	private static function client_ip() {
		if ( empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return 'unknown';
		}
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		return '' !== $ip ? $ip : 'unknown';
	}

	/**
	 * Human label for who is making the request.
	 *
	 * @return string
	 */
	private static function requester_label() {
		if ( is_user_logged_in() ) {
			$u = wp_get_current_user();
			$who = ( $u && $u->user_login ) ? $u->user_login : ( 'user #' . get_current_user_id() );
			/* translators: %s: username */
			return sprintf( __( 'logged in as %s', 'dadsfam-backups' ), $who );
		}
		return __( 'not logged in', 'dadsfam-backups' );
	}

	/**
	 * Show a friendly error page and stop.
	 *
	 * @param string $message Message.
	 * @param int    $code    HTTP status.
	 */
	private function deny( $message, $code = 410 ) {
		status_header( (int) $code );
		nocache_headers();
		wp_die(
			esc_html( $message ),
			esc_html__( 'Download unavailable', 'dadsfam-backups' ),
			array( 'response' => (int) $code )
		);
	}
}

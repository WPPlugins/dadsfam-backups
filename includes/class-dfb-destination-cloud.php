<?php
/**
 * Shared base for OAuth cloud destinations (Google Drive, OneDrive).
 *
 * Both providers use OAuth2 with refresh tokens and offer resumable/chunked
 * uploads that map cleanly onto the plugin's slice-based engine. This base
 * centralises the parts they share:
 *
 *   - Access-token caching + refresh. To keep the app's client secret OUT of
 *     every install (a hard requirement of a "shared app" model), the token
 *     exchange/refresh is done through a small OAuth broker that the site owner
 *     hosts on a domain they control (default: the DadsFam broker). The plugin
 *     sends the refresh token to the broker and gets back a fresh access token;
 *     the secret never touches the plugin. Advanced users can point the plugin
 *     at their OWN broker, or supply their own client credentials directly.
 *   - A generic authenticated JSON/HTTP helper over cURL.
 *   - Book-keeping for the resumable upload session URL + byte offset so an
 *     upload survives being sliced across many short requests (and the browser
 *     closing), exactly like the FTP/S3 path.
 *
 * Concrete subclasses implement the provider-specific bits: begin_session(),
 * upload_chunk(), list_remote(), remote_size(), download_to(), delete_remote().
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class DadsFam_Backups_Destination_Cloud {

	/**
	 * Destination config sub-array.
	 *
	 * @var array
	 */
	protected $cfg;

	/**
	 * Provider key: 'gdrive' | 'onedrive'. Set by subclass.
	 *
	 * @var string
	 */
	protected $provider = '';

	/**
	 * Default OAuth broker base URL (site owner can override per-provider in cfg
	 * via 'broker'). The broker holds the app client secret and performs token
	 * exchange/refresh so the secret is never shipped in the plugin.
	 *
	 * @var string
	 */
	protected $default_broker = 'https://connect.dadsfam.co.za';

	/**
	 * Constructor.
	 *
	 * @param array $cfg Destination config.
	 */
	public function __construct( $cfg ) {
		$this->cfg = is_array( $cfg ) ? $cfg : array();
	}

	/**
	 * cURL is required for all cloud transfers.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'curl_init' );
	}

	/**
	 * Whether this destination has been connected (has a refresh token).
	 *
	 * @return bool
	 */
	public function is_connected() {
		return ! empty( $this->cfg['refresh_token'] );
	}

	/**
	 * The broker base URL in effect (owner override or default).
	 *
	 * @return string
	 */
	protected function broker() {
		$b = isset( $this->cfg['broker'] ) ? trim( (string) $this->cfg['broker'] ) : '';
		return '' !== $b ? untrailingslashit( $b ) : untrailingslashit( $this->default_broker );
	}

	/**
	 * Folder/path where backups live at the destination (provider-interpreted).
	 * Empty means the provider's app-root or default folder.
	 *
	 * @return string
	 */
	protected function folder() {
		return trim( (string) ( isset( $this->cfg['folder'] ) ? $this->cfg['folder'] : '' ), '/' );
	}

	/**
	 * A filesystem-safe slug for THIS site, derived from its home URL host, used
	 * as a per-site subfolder so one cloud account can hold many sites' backups
	 * neatly separated. E.g. "https://www.dadsfam.co.za" -> "dadsfam-co-za".
	 *
	 * @return string
	 */
	protected function site_slug() {
		$host = '';
		if ( function_exists( 'home_url' ) ) {
			$host = wp_parse_url( home_url(), PHP_URL_HOST );
		}
		if ( ! $host ) {
			$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : 'site';
		}
		$host = preg_replace( '/^www\./i', '', (string) $host ); // drop leading www.
		$slug = strtolower( preg_replace( '/[^a-zA-Z0-9]+/', '-', $host ) );
		$slug = trim( $slug, '-' );
		return '' !== $slug ? $slug : 'site';
	}

	/**
	 * The full backup folder path for this site: "<base folder>/<site slug>".
	 * This gives per-site subfolders inside the account's main backup folder,
	 * so multiple sites (and the plugin author's own) stay tidy and separate.
	 *
	 * @return string
	 */
	protected function site_folder() {
		$base = $this->folder();
		if ( '' === $base ) {
			$base = 'DadsFam Backups';
		}
		return $base . '/' . $this->site_slug();
	}

	/* ----------------------------------------------------------------- */
	/* Access token                                                      */
	/* ----------------------------------------------------------------- */

	/**
	 * Get a currently-valid access token, refreshing through the broker if the
	 * cached one is missing or about to expire. The refreshed token + expiry are
	 * cached in a transient keyed by provider so we don't refresh every slice.
	 *
	 * @return string|WP_Error Access token, or error.
	 */
	protected function access_token() {
		$cache_key = 'dadsfam_backups_cloud_tok_' . $this->provider;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached['token'] ) && isset( $cached['exp'] ) && $cached['exp'] > ( time() + 120 ) ) {
			return $cached['token'];
		}

		if ( empty( $this->cfg['refresh_token'] ) ) {
			return new WP_Error( 'dadsfam_backups_cloud_noauth', $this->not_connected_message() );
		}

		$refreshed = $this->refresh_access_token( $this->cfg['refresh_token'] );
		if ( is_wp_error( $refreshed ) ) {
			return $refreshed;
		}

		$ttl = isset( $refreshed['expires_in'] ) ? (int) $refreshed['expires_in'] : 3600;
		set_transient(
			$cache_key,
			array(
				'token' => $refreshed['access_token'],
				'exp'   => time() + max( 300, $ttl ),
			),
			max( 300, $ttl )
		);

		// A provider may hand back a rotated refresh token — persist it so the
		// next refresh keeps working. Subclasses read cfg from saved settings, so
		// we surface it via a filterable hook the storage layer can persist.
		if ( ! empty( $refreshed['refresh_token'] ) && $refreshed['refresh_token'] !== $this->cfg['refresh_token'] ) {
			do_action( 'dadsfam_backups_cloud_token_rotated', $this->provider, $refreshed['refresh_token'] );
			$this->cfg['refresh_token'] = $refreshed['refresh_token'];
		}

		return $refreshed['access_token'];
	}

	/**
	 * Exchange a refresh token for a fresh access token via the broker (default)
	 * or directly against the provider when the owner supplied their own client
	 * credentials in cfg ('client_id' + 'client_secret').
	 *
	 * @param string $refresh_token Refresh token.
	 * @return array|WP_Error array with access_token, expires_in, [refresh_token].
	 */
	protected function refresh_access_token( $refresh_token ) {
		// Direct mode: owner provided their own client credentials.
		if ( ! empty( $this->cfg['client_id'] ) && ! empty( $this->cfg['client_secret'] ) ) {
			return $this->refresh_direct( $refresh_token );
		}

		// Broker mode (default, shared app): POST the refresh token to the broker.
		$url  = $this->broker() . '/refresh';
		$resp = $this->http_post_form(
			$url,
			array(
				'provider'      => $this->provider,
				'refresh_token' => $refresh_token,
			)
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$data = json_decode( $resp['body'], true );
		if ( $resp['code'] < 200 || $resp['code'] >= 300 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$msg = is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : ( 'HTTP ' . $resp['code'] );
			return new WP_Error( 'dadsfam_backups_cloud_refresh', sprintf( /* translators: %s: detail */ __( 'Could not refresh the cloud connection: %s. Try reconnecting.', 'dadsfam-backups' ), $msg ) );
		}
		return $data;
	}

	/**
	 * Direct token refresh against the provider token endpoint (used only when
	 * the owner supplied their own client_id/client_secret).
	 *
	 * @param string $refresh_token Refresh token.
	 * @return array|WP_Error
	 */
	protected function refresh_direct( $refresh_token ) {
		$resp = $this->http_post_form(
			$this->token_endpoint(),
			array(
				'client_id'     => $this->cfg['client_id'],
				'client_secret' => $this->cfg['client_secret'],
				'refresh_token' => $refresh_token,
				'grant_type'    => 'refresh_token',
			)
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$data = json_decode( $resp['body'], true );
		if ( $resp['code'] < 200 || $resp['code'] >= 300 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$msg = is_array( $data ) && ! empty( $data['error_description'] ) ? $data['error_description'] : ( is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : 'HTTP ' . $resp['code'] );
			return new WP_Error( 'dadsfam_backups_cloud_refresh', sprintf( /* translators: %s: detail */ __( 'Token refresh failed: %s', 'dadsfam-backups' ), $msg ) );
		}
		return $data;
	}

	/* ----------------------------------------------------------------- */
	/* HTTP helpers (cURL)                                               */
	/* ----------------------------------------------------------------- */

	/**
	 * POST an application/x-www-form-urlencoded body.
	 *
	 * @param string $url  URL.
	 * @param array  $body Fields.
	 * @return array|WP_Error array( 'code' => int, 'body' => string ).
	 */
	protected function http_post_form( $url, $body ) {
		$ch = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => http_build_query( $body ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT        => 40,
				CURLOPT_HTTPHEADER     => array( 'Content-Type: application/x-www-form-urlencoded' ),
			)
		);
		$out  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
		$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- reports why the ranged transfer failed, so the user gets a real reason.
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.
		if ( false === $out && '' !== $err ) {
			return new WP_Error( 'dadsfam_backups_cloud_net', sprintf( /* translators: %s: error */ __( 'Network error contacting the cloud service: %s', 'dadsfam-backups' ), $err ) );
		}
		return array(
			'code' => $code,
			'body' => (string) $out,
		);
	}

	/**
	 * Authenticated request to the provider API. Method + headers + optional
	 * body. Returns decoded JSON (or raw string) with the HTTP code.
	 *
	 * @param string       $method  HTTP method.
	 * @param string       $url     URL.
	 * @param array        $headers Extra headers (name: value strings NOT needed; pass assoc).
	 * @param string|null  $body    Raw body or null.
	 * @param bool         $expect_json Decode the body as JSON.
	 * @return array|WP_Error array( 'code' => int, 'body' => mixed, 'headers' => array ).
	 */
	protected function api( $method, $url, $headers = array(), $body = null, $expect_json = true ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$hdrs   = array( 'Authorization: Bearer ' . $token );
		foreach ( $headers as $k => $v ) {
			$hdrs[] = $k . ': ' . $v;
		}

		$resp_headers = array();
		$ch           = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_HTTPHEADER     => $hdrs,
				CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$resp_headers ) {
					$p = strpos( $line, ':' );
					if ( false !== $p ) {
						$resp_headers[ strtolower( trim( substr( $line, 0, $p ) ) ) ] = trim( substr( $line, $p + 1 ) );
					}
					return strlen( $line );
				},
			)
		);
		if ( null !== $body ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		}
		$out  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
		$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- reports why the ranged transfer failed, so the user gets a real reason.
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.

		if ( false === $out && '' !== $err ) {
			return new WP_Error( 'dadsfam_backups_cloud_net', sprintf( /* translators: %s: error */ __( 'Network error: %s', 'dadsfam-backups' ), $err ) );
		}
		$decoded = $expect_json ? json_decode( (string) $out, true ) : (string) $out;
		return array(
			'code'    => $code,
			'body'    => $decoded,
			'raw'     => (string) $out,
			'headers' => $resp_headers,
		);
	}

	/* ----------------------------------------------------------------- */
	/* Resumable upload — mapped onto the slice engine                   */
	/* ----------------------------------------------------------------- */

	/**
	 * Resume-capable upload used by the storage engine. Mirrors the FTP/SFTP
	 * signature so the engine can drive cloud uploads identically:
	 *
	 *   - On the first slice (offset 0) we ask the provider to open a resumable
	 *     upload session and remember its session URL (in a transient keyed by
	 *     provider + remote name).
	 *   - Each slice PUTs the next chunk (provider-specific min chunk sizing) up
	 *     to the time budget, then returns done/offset so the engine can stop and
	 *     resume on the next slice.
	 *
	 * @param string        $file        Local file path.
	 * @param string        $remote_name Remote file name.
	 * @param int           $offset      Byte offset to resume from.
	 * @param int           $deadline    Unix ts to stop at (0 = no limit).
	 * @param callable|null $cb          Progress fn( sent, total ).
	 * @return array|WP_Error array( 'done' => bool, 'offset' => int ).
	 */
	public function upload_resume( $file, $remote_name, $offset, $deadline, $cb = null ) {
		if ( ! self::available() ) {
			return new WP_Error( 'dadsfam_backups_no_curl', __( 'cURL is required for cloud uploads.', 'dadsfam-backups' ) );
		}
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'dadsfam_backups_cloud_noauth', $this->not_connected_message() );
		}
		if ( ! is_file( $file ) ) {
			return new WP_Error( 'dadsfam_backups_cloud_file', __( 'The file to upload does not exist.', 'dadsfam-backups' ) );
		}

		$size   = (int) filesize( $file );
		$offset = max( 0, min( (int) $offset, $size ) );

		$sess_key = 'dadsfam_backups_cloud_sess_' . $this->provider . '_' . md5( $remote_name );
		$session  = get_transient( $sess_key );
		$print    = $this->fingerprint( $file, $size );
		$offsite  = class_exists( 'DadsFam_Backups_Offsite' ) ? DadsFam_Backups_Offsite::instance() : null;

		// 2.0.1: handed no starting point, yet a session for these exact bytes is
		// still open — the last try stopped part-way. Ask the provider how much
		// of the file it holds and carry on from there, rather than sending the
		// whole backup again from the first byte. Anything short of a clear
		// answer falls through to a fresh session, exactly as before.
		if ( 0 === $offset && is_array( $session ) && ! empty( $session['url'] ) && isset( $session['print'], $session['size'] )
			&& $session['print'] === $print && (int) $session['size'] === $size ) {
			$held = $this->session_offset( $session['url'], $size );
			if ( 'complete' === $held ) {
				delete_transient( $sess_key );
				if ( $cb ) {
					call_user_func( $cb, $size, $size );
				}
				return array(
					'done'   => true,
					'offset' => $size,
				);
			}
			if ( is_int( $held ) && $held > 0 && $held < $size ) {
				$offset = $held;
			}
		}

		if ( 0 === $offset || empty( $session ) || empty( $session['url'] ) ) {
			// (Re)open a resumable session for this file.
			$begin = $this->begin_session( $remote_name, $size );
			if ( is_wp_error( $begin ) ) {
				return $begin;
			}
			$session = array(
				'url'   => $begin['url'],
				'size'  => $size,
				'print' => $print,
			);
			set_transient( $sess_key, $session, DAY_IN_SECONDS );
			$offset = 0;
		}

		// Push chunks until done or the time budget is hit.
		$chunk = $this->chunk_size();
		$sent  = $offset;
		while ( $sent < $size ) {
			$len   = (int) min( $chunk, $size - $sent );
			$piece = $this->read_slice( $file, $sent, $len );
			if ( false === $piece ) {
				return new WP_Error( 'dadsfam_backups_cloud_read', __( 'Could not read the backup file for upload.', 'dadsfam-backups' ) );
			}

			$res = $this->upload_chunk( $session['url'], $piece, $sent, $len, $size );
			if ( is_wp_error( $res ) ) {
				// If the provider says the resumable session no longer exists,
				// drop the cached one so the next attempt opens a fresh session
				// instead of retrying against a dead URL forever.
				if ( false !== strpos( $res->get_error_code(), '_session_gone' ) ) {
					delete_transient( $sess_key );
				}
				return $res;
			}

			// Provider may report the authoritative next-expected offset.
			if ( isset( $res['next_offset'] ) && (int) $res['next_offset'] >= 0 ) {
				$sent = (int) $res['next_offset'];
			} else {
				$sent += $len;
			}

			if ( $cb ) {
				call_user_func( $cb, min( $sent, $size ), $size );
			}

			if ( ! empty( $res['complete'] ) || $sent >= $size ) {
				delete_transient( $sess_key );
				if ( $cb ) {
					call_user_func( $cb, $size, $size );
				}
				return array(
					'done'   => true,
					'offset' => $size,
				);
			}

			// Out of time for this slice — or asked to stop here (2.0.1: Cancel
			// was pressed, or another worker holds the upload lock now).
			if ( ( $deadline > 0 && time() >= $deadline ) || ( $offsite && $offsite->should_stop() ) ) {
				// Persist progress and yield to the next slice.
				$session['offset'] = $sent;
				set_transient( $sess_key, $session, DAY_IN_SECONDS );
				return array(
					'done'   => false,
					'offset' => $sent,
				);
			}
		}

		delete_transient( $sess_key );
		return array(
			'done'   => true,
			'offset' => $size,
		);
	}

	/**
	 * Simple whole-file upload (used by manual paths that don't slice). Defers
	 * to upload_resume with no deadline.
	 *
	 * @param string        $file        Local path.
	 * @param string        $remote_name Remote name.
	 * @param callable|null $cb          Progress.
	 * @return true|WP_Error
	 */
	public function upload( $file, $remote_name, $cb = null ) {
		$res = $this->upload_resume( $file, $remote_name, 0, 0, $cb );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( is_array( $res ) && empty( $res['done'] ) ) {
			return new WP_Error( 'dadsfam_backups_offsite_stopped', __( 'The upload was stopped.', 'dadsfam-backups' ) );
		}
		return true;
	}

	/**
	 * A short fingerprint of the exact bytes being sent: the size plus the
	 * first and last 64 KB. An upload session is only ever picked up again for
	 * the same bytes — an encrypted copy made afresh has the same name and
	 * very nearly the same size, but a different beginning and end.
	 *
	 * @since 2.0.1
	 *
	 * @param string $file Path.
	 * @param int    $size Its size.
	 * @return string
	 */
	protected function fingerprint( $file, $size ) {
		$head = (string) $this->read_slice( $file, 0, (int) min( 65536, $size ) );
		$tail = $size > 65536 ? (string) $this->read_slice( $file, max( 0, $size - 65536 ), 65536 ) : '';
		return md5( $size . '|' . $head . '|' . $tail );
	}

	/**
	 * Ask the provider how much of the file an open upload session holds.
	 *
	 * @since 2.0.1
	 *
	 * @param string $session_url Upload session URL.
	 * @param int    $total       Size of the whole file.
	 * @return int|string Next byte the provider expects; 'complete' when it has
	 *                    the whole file; 'gone' when the session no longer
	 *                    exists; -1 when it could not be found out.
	 */
	protected function session_offset( $session_url, $total ) {
		unset( $session_url, $total ); // Each provider answers this in its own way; with nothing to ask, nothing is known.
		return -1;
	}

	/**
	 * Read a byte slice from a file.
	 *
	 * @param string $file   Path.
	 * @param int    $offset Start.
	 * @param int    $len    Length.
	 * @return string|false
	 */
	protected function read_slice( $file, $offset, $len ) {
		$fh = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- chunked read/write of a backup archive; WP_Filesystem only handles whole files and would exhaust memory.
		if ( ! $fh ) {
			return false;
		}
		if ( $offset > 0 ) {
			fseek( $fh, $offset );
		}
		$buf  = '';
		$need = $len;
		while ( $need > 0 && ! feof( $fh ) ) {
			$part = fread( $fh, $need ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- chunked read of a backup archive; WP_Filesystem only handles whole files and would exhaust memory.
			if ( false === $part ) {
				break;
			}
			$buf  .= $part;
			$need -= strlen( $part );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the chunked handle opened above.
		return $buf;
	}

	/**
	 * Retention: keep newest N remote backups.
	 *
	 * @param int $keep Number to keep (0 = unlimited).
	 * @return void
	 */
	public function apply_retention( $keep ) {
		$keep = (int) $keep;
		if ( ! DadsFam_Backups_Retention::active( $keep ) ) {
			return;
		}
		$list = $this->list_remote();
		if ( is_wp_error( $list ) || empty( $list ) ) {
			return;
		}
		// list_remote() returns newest-first. Database-only and full backups
		// are counted apart, as they are on this server (1.15.1).
		$items = array();
		foreach ( $list as $item ) {
			if ( empty( $item['id'] ) ) {
				continue;
			}
			$bid     = DadsFam_Backups_Retention::id_from_name( isset( $item['name'] ) ? $item['name'] : '' );
			$items[] = array(
				'ref'  => (string) $item['id'],
				'id'   => $bid,
				'time' => '' !== $bid ? DadsFam_Backups_Retention::time_of( $bid ) : ( isset( $item['mtime'] ) ? (int) $item['mtime'] : 0 ),
				'kind' => DadsFam_Backups_Retention::kind_of( $bid ),
			);
		}
		$where = strtolower( str_replace( 'DadsFam_Backups_Destination_', '', get_class( $this ) ) );
		foreach ( DadsFam_Backups_Retention::plan( $items, $keep, $where ) as $ref ) {
			$this->delete_remote( $ref );
		}
	}

	/**
	 * Connection test — list the backup folder (cheap, read-only).
	 *
	 * @return true|WP_Error
	 */
	public function test() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'dadsfam_backups_cloud_noauth', $this->not_connected_message() );
		}
		$list = $this->list_remote();
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		return true;
	}

	/**
	 * "Not connected" message.
	 *
	 * @return string
	 */
	protected function not_connected_message() {
		return sprintf(
			/* translators: %s: provider label */
			__( '%s is not connected yet. Click Connect in the destination settings.', 'dadsfam-backups' ),
			$this->label()
		);
	}

	/* ----------------------------------------------------------------- */
	/* Abstract, provider-specific                                       */
	/* ----------------------------------------------------------------- */

	/** Human label. @return string */
	abstract public function label();

	/** Provider token endpoint (for direct-credential mode). @return string */
	abstract protected function token_endpoint();

	/**
	 * Open a resumable upload session.
	 *
	 * @param string $remote_name File name.
	 * @param int    $size        Total bytes.
	 * @return array|WP_Error array( 'url' => string ).
	 */
	abstract protected function begin_session( $remote_name, $size );

	/**
	 * Upload one chunk to an open session.
	 *
	 * @param string $session_url Session URL.
	 * @param string $bytes       Chunk bytes.
	 * @param int    $offset      Byte offset of this chunk.
	 * @param int    $len         Chunk length.
	 * @param int    $total       Total file size.
	 * @return array|WP_Error array( 'complete' => bool, [ 'next_offset' => int ] ).
	 */
	abstract protected function upload_chunk( $session_url, $bytes, $offset, $len, $total );

	/**
	 * Preferred chunk size in bytes (provider quantisation rules apply).
	 *
	 * @return int
	 */
	abstract protected function chunk_size();

	/**
	 * List our backups at the destination, newest first.
	 *
	 * @return array|WP_Error Array of array( 'name', 'size', 'mtime', 'id' ).
	 */
	abstract public function list_remote();

	/**
	 * Size of a remote backup by name, or false if absent.
	 *
	 * @param string $remote_name Name.
	 * @return int|false
	 */
	abstract public function remote_size( $remote_name );

	/**
	 * Download a remote backup by name to a local path.
	 *
	 * @param string $remote_name Name.
	 * @param string $local_path  Local path.
	 * @return true|WP_Error
	 */
	abstract public function download_to( $remote_name, $local_path );

	/**
	 * Resolve a backup file name to a direct download URL for this provider.
	 *
	 * Returns array( 'url' => string, 'headers' => string[] ) — the headers
	 * include the bearer token. Used by download_slice() below so the resumable
	 * ranged download can be shared across cloud providers.
	 *
	 * @param string $remote_name Backup file name.
	 * @return array|WP_Error
	 */
	abstract protected function media_url( $remote_name );

	/**
	 * Download one resumable slice of a remote backup into a local part file,
	 * using an HTTP Range request so a large archive can be pulled across many
	 * short requests without timing out.
	 *
	 * Shared by all bearer-token cloud providers (Google Drive, OneDrive). S3,
	 * FTP and SFTP provide their own download_slice().
	 *
	 * @param string $remote_name Backup file name at the destination.
	 * @param string $local_part  Local .part file to append to.
	 * @param int    $offset      Byte offset to resume from.
	 * @param int    $deadline    Unix timestamp to stop at.
	 * @return array|WP_Error array( 'offset' => int, 'done' => bool ).
	 */
	public function download_slice( $remote_name, $local_part, $offset, $deadline ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return new WP_Error( 'dadsfam_backups_no_curl', __( 'cURL is required to download backups.', 'dadsfam-backups' ) );
		}

		$ref = $this->media_url( $remote_name );
		if ( is_wp_error( $ref ) ) {
			return $ref;
		}

		$offset  = max( 0, (int) $offset );
		$budget  = max( 5, (int) $deadline - time() );
		// Cap a single request so we always return control to the tick loop.
		$want    = 24 * 1024 * 1024; // 24 MiB per request.
		$end     = $offset + $want - 1;

		$fh = fopen( $local_part, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large binary to disk.
		if ( ! $fh ) {
			return new WP_Error( 'dadsfam_backups_local_open', __( 'Could not open a local file to download into.', 'dadsfam-backups' ) );
		}
		// Make sure we append exactly at the resume offset.
		fseek( $fh, 0, SEEK_END );
		if ( ftell( $fh ) !== $offset ) {
			// The part file and our idea of the offset disagree; trust the file.
			$offset = ftell( $fh );
			$end    = $offset + $want - 1;
		}

		$headers   = $ref['headers'];
		$headers[] = 'Range: bytes=' . $offset . '-' . $end;

		$ch = curl_init( $ref['url'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			array(
				CURLOPT_HTTPHEADER      => $headers,
				CURLOPT_FILE            => $fh,
				CURLOPT_FOLLOWLOCATION  => true,
				CURLOPT_CONNECTTIMEOUT  => 20,
				CURLOPT_TIMEOUT         => $budget,
				CURLOPT_LOW_SPEED_LIMIT => 1024,
				CURLOPT_LOW_SPEED_TIME  => 60,
			)
		);
		curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
		$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- reports why the ranged transfer failed, so the user gets a real reason.
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the chunked handle opened above.

		clearstatcache( true, $local_part );
		$new_offset = (int) ( file_exists( $local_part ) ? filesize( $local_part ) : $offset );

		// 206 = partial (more to come), 200 = whole file returned, 416 = we asked
		// past the end because it is already complete.
		if ( 416 === $code ) {
			return array(
				'offset' => $new_offset,
				'done'   => true,
			);
		}
		if ( 200 !== $code && 206 !== $code ) {
			if ( '' !== $err ) {
				return new WP_Error( 'dadsfam_backups_slice_net', __( 'Download slice failed: ', 'dadsfam-backups' ) . $err );
			}
			return new WP_Error(
				'dadsfam_backups_slice_http',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'The destination rejected the download (HTTP %d).', 'dadsfam-backups' ),
					$code
				)
			);
		}

		// No progress on a 206 means a stalled/again-empty response — surface it
		// as a retryable error rather than looping forever.
		if ( 206 === $code && $new_offset <= $offset ) {
			return new WP_Error( 'dadsfam_backups_slice_stalled', __( 'The download did not advance. Will retry.', 'dadsfam-backups' ) );
		}

		return array(
			'offset' => $new_offset,
			'done'   => ( 200 === $code ),
		);
	}


	/**
	 * Delete a remote backup by its provider file id.
	 *
	 * @param string $id Provider file id.
	 * @return bool
	 */

	/**
	 * Delete a remote backup by its provider file id.
	 *
	 * @param string $id Provider file id.
	 * @return bool
	 */
	abstract protected function delete_remote( $id );
}

<?php
/**
 * OneDrive destination (Microsoft Graph API).
 *
 * Uses Graph's large-file upload sessions, which map onto the slice engine:
 *   - begin_session(): POST createUploadSession for the target path; Graph
 *     returns an uploadUrl.
 *   - upload_chunk(): PUT each fragment to that uploadUrl with a Content-Range
 *     header. Fragment sizes SHOULD be a multiple of 320 KiB. Graph replies 202
 *     (Accepted, more expected) with a nextExpectedRanges array, and 200/201
 *     when the file is complete.
 *
 * Backups live under a folder path (created implicitly by the upload path).
 * OAuth is handled by the shared base via the DadsFam broker.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Destination_OneDrive extends DadsFam_Backups_Destination_Cloud {

	const CHUNK = 10485760; // 10 MiB (multiple of 320 KiB: 320*1024*32). Microsoft recommends 5-10 MiB. A 30 MiB fragment needs ~2.1 Mbps sustained just to be SENT inside a 120s budget, before Graph has even replied — too tight on ordinary upstream links, which is what caused "timed out with 0 bytes received".

	/** Overall ceiling for one fragment. Generous: the low-speed guard below is what actually catches a dead connection. */
	const CHUNK_TIMEOUT = 600;

	/** Treat the connection as dead only if it moves less than this many bytes/sec... */
	const SLOW_BYTES = 1024;

	/** ...for this many consecutive seconds. A slow-but-moving upload is never killed. */
	const SLOW_SECONDS = 90;

	/** How many times one fragment is retried before giving up. */
	const MAX_TRIES = 4;

	/**
	 * Constructor.
	 *
	 * @param array $cfg Config.
	 */
	public function __construct( $cfg ) {
		parent::__construct( $cfg );
		$this->provider = 'onedrive';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'OneDrive', 'dadsfam-backups' );
	}

	/**
	 * Token endpoint (direct-credential mode).
	 *
	 * @return string
	 */
	protected function token_endpoint() {
		return 'https://login.microsoftonline.com/common/oauth2/v2.0/token';
	}

	/**
	 * Chunk size.
	 *
	 * @return int
	 */
	protected function chunk_size() {
		return self::CHUNK;
	}

	/**
	 * Folder path segment for the item path: "<base>/<site slug>", giving each
	 * site its own subfolder inside the base backup folder (default
	 * "DadsFam Backups"). Each segment is URL-encoded for Graph :/path: use.
	 *
	 * @return string
	 */
	private function folder_path() {
		$full  = $this->site_folder(); // e.g. "DadsFam Backups/dadsfam-co-za"
		$parts = array_map( 'rawurlencode', explode( '/', $full ) );
		return implode( '/', $parts );
	}

	/* ----------------------------------------------------------------- */
	/* Resumable upload                                                  */
	/* ----------------------------------------------------------------- */

	/**
	 * Create an upload session; return its uploadUrl.
	 *
	 * @param string $remote_name File name.
	 * @param int    $size        Total bytes.
	 * @return array|WP_Error array( 'url' => string ).
	 */
	protected function begin_session( $remote_name, $size ) {
		$path = $this->folder_path() . '/' . rawurlencode( $remote_name );
		$url  = 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $path . ':/createUploadSession';

		$body = wp_json_encode(
			array(
				'item' => array(
					'@microsoft.graph.conflictBehavior' => 'replace',
					'name'                              => $remote_name,
				),
			)
		);
		$resp = $this->api( 'POST', $url, array( 'Content-Type' => 'application/json' ), $body );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( $resp['code'] < 200 || $resp['code'] >= 300 || empty( $resp['body']['uploadUrl'] ) ) {
			return new WP_Error( 'dadsfam_backups_od_begin', sprintf( /* translators: %d: HTTP code */ __( 'OneDrive did not start the upload (HTTP %d).', 'dadsfam-backups' ), $resp['code'] ) );
		}
		return array( 'url' => $resp['body']['uploadUrl'] );
	}

	/**
	 * PUT one fragment to the upload session. The uploadUrl is pre-authenticated
	 * by Graph (no bearer needed, and sending one can cause errors), so we do NOT
	 * attach the Authorization header here.
	 *
	 * @param string $session_url Upload URL.
	 * @param string $bytes       Fragment bytes.
	 * @param int    $offset      Byte offset.
	 * @param int    $len         Fragment length.
	 * @param int    $total       Total size.
	 * @return array|WP_Error array( 'complete' => bool, [ 'next_offset' => int ] ).
	 */
	protected function upload_chunk( $session_url, $bytes, $offset, $len, $total ) {
		$start = $offset;
		$end   = $offset + $len - 1;
		$range = 'bytes ' . $start . '-' . $end . '/' . $total;
		$last  = ( $offset + $len ) >= $total;

		$delay = 5;

		for ( $attempt = 1; $attempt <= self::MAX_TRIES; $attempt++ ) {
			$retry_after = 0;
			$ch          = curl_init( $session_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
				$ch,
				array(
					CURLOPT_CUSTOMREQUEST   => 'PUT',
					CURLOPT_POSTFIELDS      => $bytes,
					CURLOPT_RETURNTRANSFER  => true,
					CURLOPT_CONNECTTIMEOUT  => 20,
					// A generous ceiling plus a low-speed guard. The old hard
					// 120s cap killed uploads that were progressing perfectly
					// well, just not quickly - and it also had to cover the
					// wait for Graph's reply, which lands after the last byte.
					CURLOPT_TIMEOUT         => self::CHUNK_TIMEOUT,
					CURLOPT_LOW_SPEED_LIMIT => self::SLOW_BYTES,
					CURLOPT_LOW_SPEED_TIME  => self::SLOW_SECONDS,
					CURLOPT_HTTPHEADER      => array(
						'Content-Length: ' . $len,
						'Content-Range: ' . $range,
					),
					CURLOPT_HEADERFUNCTION  => function ( $curl, $line ) use ( &$retry_after ) {
						if ( 0 === stripos( $line, 'Retry-After:' ) ) {
							$retry_after = (int) trim( substr( $line, 12 ) );
						}
						return strlen( $line );
					},
				)
			);
			// 2.0.1: keep the upload lock alive however long this fragment takes.
			DadsFam_Backups_Offsite::curl_keepalive( $ch );
			$out  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
			$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- reports why the ranged transfer failed, so the user gets a real reason.
			curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.

			// ---- Success -------------------------------------------------
			if ( 200 === $code || 201 === $code ) {
				return array( 'complete' => true );
			}
			if ( 202 === $code ) {
				$next = $offset + $len;
				$data = json_decode( (string) $out, true );
				if ( is_array( $data ) && ! empty( $data['nextExpectedRanges'][0] ) ) {
					$parts = explode( '-', $data['nextExpectedRanges'][0] );
					if ( isset( $parts[0] ) && is_numeric( $parts[0] ) ) {
						$next = (int) $parts[0];
					}
				}
				return array(
					'complete'    => false,
					'next_offset' => $next,
				);
			}

			// ---- Network error or timeout --------------------------------
			// Graph may well have received the fragment and only the reply was
			// lost. Ask the session how far it actually got before deciding
			// anything - this is what turns most timeouts into a no-op.
			if ( false === $out || '' !== $err ) {
				$probe = $this->probe_session( $session_url );

				if ( 'gone' === $probe ) {
					// Graph deletes the session once the file is committed, so
					// a vanished session on the final fragment means it landed.
					if ( $last ) {
						return array( 'complete' => true );
					}
					return new WP_Error(
						'dadsfam_backups_od_session_gone',
						__( 'The OneDrive upload session expired. The upload will start again from the beginning on the next attempt.', 'dadsfam-backups' )
					);
				}

				if ( is_int( $probe ) && $probe > $offset ) {
					// It really did arrive (wholly or partly). Carry on.
					return array(
						'complete'    => $probe >= $total,
						'next_offset' => $probe,
					);
				}

				if ( $attempt < self::MAX_TRIES ) {
					// 2.0.1: the wait keeps the upload lock alive, and ends early if the upload is cancelled.
					if ( ! DadsFam_Backups_Offsite::instance()->nap( $delay ) ) {
						return new WP_Error( 'dadsfam_backups_offsite_stopped', __( 'The upload was stopped.', 'dadsfam-backups' ) );
					}
					$delay = min( 60, $delay * 2 );
					continue;
				}

				return new WP_Error(
					'dadsfam_backups_od_net',
					sprintf(
						/* translators: %s: error message from the connection */
						__( 'OneDrive upload error: %s', 'dadsfam-backups' ),
						'' !== $err ? $err : __( 'no response', 'dadsfam-backups' )
					)
				);
			}

			// ---- Already there (2.0.1) -----------------------------------
			// A gateway can answer 502 or 504 for a fragment Graph did store, and
			// Graph answers 416 when a fragment it already holds is sent again.
			// Either way the session knows where it is up to: ask it, and carry
			// on from there rather than sending the fragment once more or
			// writing the whole upload off.
			if ( 416 === $code || 500 === $code || 502 === $code || 503 === $code || 504 === $code ) {
				$probe = $this->probe_session( $session_url );
				if ( 'gone' === $probe && $last ) {
					return array( 'complete' => true );
				}
				if ( is_int( $probe ) && $probe >= 0 && $probe !== $offset && ( $probe > $offset || 416 === $code ) ) {
					return array(
						'complete'    => $probe >= $total,
						'next_offset' => $probe,
					);
				}
			}

			// ---- Throttling / transient server errors --------------------
			if ( 429 === $code || 500 === $code || 502 === $code || 503 === $code || 504 === $code ) {
				if ( $attempt < self::MAX_TRIES ) {
					if ( ! DadsFam_Backups_Offsite::instance()->nap( $retry_after > 0 ? min( 120, $retry_after ) : $delay ) ) {
						return new WP_Error( 'dadsfam_backups_offsite_stopped', __( 'The upload was stopped.', 'dadsfam-backups' ) );
					}
					$delay = min( 60, $delay * 2 );
					continue;
				}
			}

			// ---- Session gone (expired or already completed) -------------
			if ( 404 === $code || 410 === $code ) {
				if ( $last ) {
					return array( 'complete' => true );
				}
				return new WP_Error(
					'dadsfam_backups_od_session_gone',
					__( 'The OneDrive upload session expired. The upload will start again from the beginning on the next attempt.', 'dadsfam-backups' )
				);
			}

			return new WP_Error(
				'dadsfam_backups_od_chunk',
				sprintf( /* translators: %d: HTTP code */ __( 'OneDrive rejected a fragment (HTTP %d).', 'dadsfam-backups' ), $code )
			);
		}

		return new WP_Error( 'dadsfam_backups_od_chunk', __( 'OneDrive did not accept the fragment after several attempts.', 'dadsfam-backups' ) );
	}

	/**
	 * How much of the file an open upload session holds (see the parent).
	 *
	 * @since 2.0.1
	 *
	 * @param string $session_url Upload session URL.
	 * @param int    $total       Size of the whole file (not needed by Graph).
	 * @return int|string Next expected byte offset, 'gone', or -1 if unknown.
	 */
	protected function session_offset( $session_url, $total ) {
		return $this->probe_session( $session_url );
	}

	/**
	 * Ask an upload session how many bytes it has actually stored.
	 *
	 * The upload URL is pre-authenticated, so this deliberately sends no
	 * Authorization header.
	 *
	 * @param string $session_url Upload session URL.
	 * @return int|string Next expected byte offset, or 'gone' if the session no
	 *                    longer exists, or -1 when it could not be determined.
	 */
	private function probe_session( $session_url ) {
		$ch = curl_init( $session_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT        => 60,
			)
		);
		$out  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.

		if ( 404 === $code || 410 === $code ) {
			return 'gone';
		}
		if ( 200 === $code ) {
			$data = json_decode( (string) $out, true );
			if ( is_array( $data ) && ! empty( $data['nextExpectedRanges'][0] ) ) {
				$parts = explode( '-', $data['nextExpectedRanges'][0] );
				if ( isset( $parts[0] ) && is_numeric( $parts[0] ) ) {
					return (int) $parts[0];
				}
			}
		}
		return -1;
	}

	private function children_url() {
		return 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $this->folder_path() . ':/children?$select=id,name,size,lastModifiedDateTime&$top=1000';
	}

	/**
	 * List our backups in the folder, newest first.
	 *
	 * @return array|WP_Error
	 */
	public function list_remote() {
		$resp = $this->api( 'GET', $this->children_url() );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		// A missing folder (404) just means nothing uploaded yet.
		if ( 404 === $resp['code'] ) {
			return array();
		}
		if ( $resp['code'] < 200 || $resp['code'] >= 300 ) {
			return new WP_Error( 'dadsfam_backups_od_list', sprintf( /* translators: %d: HTTP code */ __( 'Could not list OneDrive backups (HTTP %d).', 'dadsfam-backups' ), $resp['code'] ) );
		}
		$out = array();
		if ( ! empty( $resp['body']['value'] ) ) {
			foreach ( $resp['body']['value'] as $f ) {
				$name = isset( $f['name'] ) ? $f['name'] : '';
				if ( 0 !== strpos( $name, 'dfb_' ) ) {
					continue;
				}
				$out[] = array(
					'name'  => $name,
					'size'  => isset( $f['size'] ) ? (int) $f['size'] : 0,
					'mtime' => isset( $f['lastModifiedDateTime'] ) ? (int) strtotime( $f['lastModifiedDateTime'] ) : 0,
					'id'    => isset( $f['id'] ) ? $f['id'] : '',
				);
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['mtime'] <=> $a['mtime'];
			}
		);
		return $out;
	}

	/**
	 * Get a file's metadata by name via the item path.
	 *
	 * @param string $remote_name Name.
	 * @return array|null|WP_Error
	 */
	private function item_by_name( $remote_name ) {
		$path = $this->folder_path() . '/' . rawurlencode( basename( $remote_name ) );
		$url  = 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $path . ':/?$select=id,name,size';
		$resp = $this->api( 'GET', $url );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( 404 === $resp['code'] ) {
			return null;
		}
		if ( $resp['code'] >= 200 && $resp['code'] < 300 && ! empty( $resp['body']['id'] ) ) {
			return $resp['body'];
		}
		return null;
	}

	/**
	 * Size of a remote backup by name, or false.
	 *
	 * @param string $remote_name Name.
	 * @return int|false
	 */
	public function remote_size( $remote_name ) {
		$row = $this->item_by_name( $remote_name );
		if ( is_wp_error( $row ) || null === $row ) {
			return false;
		}
		return isset( $row['size'] ) ? (int) $row['size'] : 0;
	}

	/**
	 * Direct download URL + auth headers for a backup, for ranged downloads.
	 * OneDrive's :/content endpoint honours HTTP Range.
	 *
	 * @param string $remote_name Backup file name.
	 * @return array|WP_Error
	 */
	protected function media_url( $remote_name ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$path = $this->folder_path() . '/' . rawurlencode( basename( $remote_name ) );
		return array(
			'url'     => 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $path . ':/content',
			'headers' => array( 'Authorization: Bearer ' . $token ),
		);
	}

	/**
	 * Download a remote backup by name to a local path.
	 *
	 * @param string $remote_name Name.
	 * @param string $local_path  Local path.
	 * @return true|WP_Error
	 */
	public function download_to( $remote_name, $local_path ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$path = $this->folder_path() . '/' . rawurlencode( basename( $remote_name ) );
		$url  = 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $path . ':/content';

		$fh = @fopen( $local_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- chunked read/write of a backup archive; WP_Filesystem only handles whole files and would exhaust memory.
		if ( ! $fh ) {
			return new WP_Error( 'dadsfam_backups_od_local', __( 'Could not open a local file to download into.', 'dadsfam-backups' ) );
		}
		$ch = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			array(
				CURLOPT_HTTPHEADER      => array( 'Authorization: Bearer ' . $token ),
				CURLOPT_FILE            => $fh,
				CURLOPT_CONNECTTIMEOUT  => 20,
				// No overall cap: a large backup can legitimately take a long
				// time to pull down. The low-speed guard below is what ends a
				// download that has genuinely stalled, so a slow-but-moving
				// transfer is never cut off (a flat 120s cap needed ~57 Mbps
				// to fetch an 857 MB backup, which is why these failed).
				CURLOPT_TIMEOUT         => 0,
				CURLOPT_LOW_SPEED_LIMIT => 1024,
				CURLOPT_LOW_SPEED_TIME  => 90,
				CURLOPT_FOLLOWLOCATION  => true,
			)
		);
		curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
		$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- reports why the ranged transfer failed, so the user gets a real reason.
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the chunked handle opened above.
		if ( $code < 200 || $code >= 300 ) {
			@unlink( $local_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes a temp/partial file this plugin created inside its own folder.
			return new WP_Error( 'dadsfam_backups_od_get', sprintf( /* translators: 1: code 2: error */ __( 'OneDrive download failed (HTTP %1$d). %2$s', 'dadsfam-backups' ), $code, $err ) );
		}
		return true;
	}

	/**
	 * Delete a file by its Graph item ID.
	 *
	 * @param string $id Item ID.
	 * @return bool
	 */
	protected function delete_remote( $id ) {
		$resp = $this->api( 'DELETE', 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode( $id ) );
		if ( is_wp_error( $resp ) ) {
			return false;
		}
		$ok = ( $resp['code'] >= 200 && $resp['code'] < 300 ) || 404 === $resp['code'];
		if ( $ok && class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( __( 'Remote retention: removed a OneDrive backup.', 'dadsfam-backups' ), 'info' );
		}
		return $ok;
	}
}

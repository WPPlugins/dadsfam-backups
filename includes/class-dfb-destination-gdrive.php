<?php
/**
 * Google Drive destination.
 *
 * Uses the Google Drive API v3 with resumable uploads, which map perfectly onto
 * the plugin's slice engine:
 *   - begin_session(): POST to the resumable upload endpoint with the file
 *     metadata; Google returns a session URL in the Location header.
 *   - upload_chunk(): PUT each chunk to that session URL with a Content-Range
 *     header. Chunk sizes MUST be a multiple of 256 KB (except the final chunk).
 *     Google replies 308 while more is expected (with a Range header telling us
 *     the last byte it stored) and 200/201 when the whole file is received.
 *
 * Backups are stored in a folder (created on demand) so listing/retention only
 * see our files. OAuth is handled by the shared base via the DadsFam broker.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Destination_GDrive extends DadsFam_Backups_Destination_Cloud {

	const CHUNK = 10485760; // 10 MiB (multiple of 256 KiB: 256*1024*40). A 30 MiB chunk needed ~2.1 Mbps sustained just to be SENT inside a 120s budget, before Google had even replied - too tight on ordinary upstream links.

	/** Overall ceiling for one chunk. The low-speed guard below is what actually catches a dead connection. */
	const CHUNK_TIMEOUT = 600;

	/** Treat the connection as dead only below this many bytes/sec... */
	const SLOW_BYTES = 1024;

	/** ...for this many consecutive seconds. A slow-but-moving upload is never killed. */
	const SLOW_SECONDS = 90;

	/** How many times one chunk is retried before giving up. */
	const MAX_TRIES = 4;

	/**
	 * Constructor.
	 *
	 * @param array $cfg Config.
	 */
	public function __construct( $cfg ) {
		parent::__construct( $cfg );
		$this->provider = 'gdrive';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Google Drive', 'dadsfam-backups' );
	}

	/**
	 * Token endpoint (direct-credential mode).
	 *
	 * @return string
	 */
	protected function token_endpoint() {
		return 'https://oauth2.googleapis.com/token';
	}

	/**
	 * Chunk size.
	 *
	 * @return int
	 */
	protected function chunk_size() {
		return self::CHUNK;
	}

	/* ----------------------------------------------------------------- */
	/* Folder handling                                                   */
	/* ----------------------------------------------------------------- */

	/**
	 * Resolve (creating if needed) the Drive folder ID where THIS site's backups
	 * live: a per-site subfolder inside the base folder, e.g.
	 * "DadsFam Backups / dadsfam-co-za". Cached in a transient.
	 *
	 * @return string|WP_Error Folder ID.
	 */
	private function folder_id() {
		$base = $this->folder();
		if ( '' === $base ) {
			$base = 'DadsFam Backups';
		}
		$site = $this->site_slug();

		$cache_key = 'dadsfam_backups_gdrive_folder_' . md5( $base . '/' . $site );
		$cached    = get_transient( $cache_key );
		if ( $cached ) {
			return $cached;
		}

		// Resolve the base folder (parent = root), then the site subfolder.
		$base_id = $this->find_or_create_folder( $base, 'root' );
		if ( is_wp_error( $base_id ) ) {
			return $base_id;
		}
		$site_id = $this->find_or_create_folder( $site, $base_id );
		if ( is_wp_error( $site_id ) ) {
			return $site_id;
		}

		set_transient( $cache_key, $site_id, DAY_IN_SECONDS );
		return $site_id;
	}

	/**
	 * Find (or create) a folder by name under a given parent folder ID.
	 *
	 * @param string $name   Folder name.
	 * @param string $parent Parent folder ID ('root' for the drive root).
	 * @return string|WP_Error Folder ID.
	 */
	private function find_or_create_folder( $name, $parent ) {
		$safe = str_replace( "'", "\\'", $name );
		$q    = sprintf( "mimeType='application/vnd.google-apps.folder' and name='%s' and '%s' in parents and trashed=false", $safe, $parent );
		$url  = 'https://www.googleapis.com/drive/v3/files?' . http_build_query(
			array(
				'q'      => $q,
				'fields' => 'files(id,name)',
				'spaces' => 'drive',
			)
		);
		$resp = $this->api( 'GET', $url );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( $resp['code'] >= 200 && $resp['code'] < 300 && ! empty( $resp['body']['files'][0]['id'] ) ) {
			return $resp['body']['files'][0]['id'];
		}

		// Create it under the parent.
		$meta = wp_json_encode(
			array(
				'name'     => $name,
				'mimeType' => 'application/vnd.google-apps.folder',
				'parents'  => array( $parent ),
			)
		);
		$create = $this->api( 'POST', 'https://www.googleapis.com/drive/v3/files?fields=id', array( 'Content-Type' => 'application/json; charset=UTF-8' ), $meta );
		if ( is_wp_error( $create ) ) {
			return $create;
		}
		if ( $create['code'] >= 200 && $create['code'] < 300 && ! empty( $create['body']['id'] ) ) {
			return $create['body']['id'];
		}
		return new WP_Error( 'dadsfam_backups_gdrive_folder', __( 'Could not find or create a Google Drive backup folder.', 'dadsfam-backups' ) );
	}

	/* ----------------------------------------------------------------- */
	/* Resumable upload                                                  */
	/* ----------------------------------------------------------------- */

	/**
	 * Open a resumable upload session; return the session URL.
	 *
	 * @param string $remote_name File name.
	 * @param int    $size        Total bytes.
	 * @return array|WP_Error array( 'url' => string ).
	 */
	protected function begin_session( $remote_name, $size ) {
		$folder = $this->folder_id();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		$meta = wp_json_encode(
			array(
				'name'    => $remote_name,
				'parents' => array( $folder ),
			)
		);

		// Initiate resumable session. Google returns the session URL in Location.
		$resp = $this->api(
			'POST',
			'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable',
			array(
				'Content-Type'            => 'application/json; charset=UTF-8',
				'X-Upload-Content-Type'   => 'application/octet-stream',
				'X-Upload-Content-Length' => (string) $size,
			),
			$meta
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( $resp['code'] < 200 || $resp['code'] >= 300 || empty( $resp['headers']['location'] ) ) {
			return new WP_Error( 'dadsfam_backups_gdrive_begin', sprintf( /* translators: %d: HTTP code */ __( 'Google Drive did not start the upload (HTTP %d).', 'dadsfam-backups' ), $resp['code'] ) );
		}
		return array( 'url' => $resp['headers']['location'] );
	}

	/**
	 * PUT one chunk to the session URL with a Content-Range header. Handles
	 * Google's 308 "Resume Incomplete" (more expected) vs 200/201 (done). The
	 * session URL already carries auth via the upload token, but we also send
	 * the bearer token for safety.
	 *
	 * @param string $session_url Session URL.
	 * @param string $bytes       Chunk bytes.
	 * @param int    $offset      Byte offset.
	 * @param int    $len         Chunk length.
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
			$token = $this->access_token();
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$resp_headers = array();
			$ch           = curl_init( $session_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
				$ch,
				array(
					CURLOPT_CUSTOMREQUEST   => 'PUT',
					CURLOPT_POSTFIELDS      => $bytes,
					CURLOPT_RETURNTRANSFER  => true,
					CURLOPT_CONNECTTIMEOUT  => 20,
					// A generous ceiling plus a low-speed guard, rather than a
					// flat cap that also had to cover the wait for Google's
					// reply. A slow but moving upload is left to finish.
					CURLOPT_TIMEOUT         => self::CHUNK_TIMEOUT,
					CURLOPT_LOW_SPEED_LIMIT => self::SLOW_BYTES,
					CURLOPT_LOW_SPEED_TIME  => self::SLOW_SECONDS,
					CURLOPT_HTTPHEADER      => array(
						'Authorization: Bearer ' . $token,
						'Content-Length: ' . $len,
						'Content-Range: ' . $range,
					),
					CURLOPT_HEADERFUNCTION  => function ( $c, $line ) use ( &$resp_headers ) {
						$p = strpos( $line, ':' );
						if ( false !== $p ) {
							$resp_headers[ strtolower( trim( substr( $line, 0, $p ) ) ) ] = trim( substr( $line, $p + 1 ) );
						}
						return strlen( $line );
					},
				)
			);
			// 2.0.1: keep the upload lock alive however long this chunk takes.
			DadsFam_Backups_Offsite::curl_keepalive( $ch );
			$out  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
			$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- reports why the ranged transfer failed, so the user gets a real reason.
			curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.

			// ---- Success -------------------------------------------------
			if ( 200 === $code || 201 === $code ) {
				return array( 'complete' => true );
			}
			if ( 308 === $code ) {
				$next = $offset + $len;
				if ( ! empty( $resp_headers['range'] ) && preg_match( '/bytes=\d+-(\d+)/', $resp_headers['range'], $m ) ) {
					$next = (int) $m[1] + 1;
				}
				return array(
					'complete'    => false,
					'next_offset' => $next,
				);
			}

			// ---- Network error or timeout --------------------------------
			// Google may have stored the chunk and only the reply was lost, so
			// ask the session how far it actually got before deciding.
			if ( false === $out || '' !== $err ) {
				$probe = $this->probe_session( $session_url, $total );

				if ( 'gone' === $probe ) {
					if ( $last ) {
						return array( 'complete' => true );
					}
					return new WP_Error(
						'dadsfam_backups_gdrive_session_gone',
						__( 'The Google Drive upload session expired. The upload will start again from the beginning on the next attempt.', 'dadsfam-backups' )
					);
				}

				if ( 'complete' === $probe ) {
					return array( 'complete' => true );
				}

				if ( is_int( $probe ) && $probe > $offset ) {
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
					'dadsfam_backups_gdrive_net',
					sprintf(
						/* translators: %s: error message from the connection */
						__( 'Google Drive upload error: %s', 'dadsfam-backups' ),
						'' !== $err ? $err : __( 'no response', 'dadsfam-backups' )
					)
				);
			}

			// ---- Throttling / transient server errors --------------------
			if ( 429 === $code || 500 === $code || 502 === $code || 503 === $code || 504 === $code ) {
				if ( $attempt < self::MAX_TRIES ) {
					$retry_after = isset( $resp_headers['retry-after'] ) ? (int) $resp_headers['retry-after'] : 0;
					if ( ! DadsFam_Backups_Offsite::instance()->nap( $retry_after > 0 ? min( 120, $retry_after ) : $delay ) ) {
						return new WP_Error( 'dadsfam_backups_offsite_stopped', __( 'The upload was stopped.', 'dadsfam-backups' ) );
					}
					$delay = min( 60, $delay * 2 );
					continue;
				}
			}

			// ---- Session gone --------------------------------------------
			if ( 404 === $code || 410 === $code ) {
				if ( $last ) {
					return array( 'complete' => true );
				}
				return new WP_Error(
					'dadsfam_backups_gdrive_session_gone',
					__( 'The Google Drive upload session expired. The upload will start again from the beginning on the next attempt.', 'dadsfam-backups' )
				);
			}

			return new WP_Error(
				'dadsfam_backups_gdrive_chunk',
				sprintf( /* translators: %d: HTTP code */ __( 'Google Drive rejected a chunk (HTTP %d).', 'dadsfam-backups' ), $code )
			);
		}

		return new WP_Error( 'dadsfam_backups_gdrive_chunk', __( 'Google Drive did not accept the chunk after several attempts.', 'dadsfam-backups' ) );
	}

	/**
	 * How much of the file an open upload session holds (see the parent).
	 *
	 * @since 2.0.1
	 *
	 * @param string $session_url Upload session URL.
	 * @param int    $total       Size of the whole file.
	 * @return int|string Next expected byte offset, 'complete', 'gone', or -1 if unknown.
	 */
	protected function session_offset( $session_url, $total ) {
		return $this->probe_session( $session_url, $total );
	}

	/**
	 * Ask a resumable session how many bytes Google has actually stored.
	 *
	 * Google's protocol: PUT with an empty body and Content-Range "bytes * /total".
	 * A 308 carries a Range header describing what is already held.
	 *
	 * @param string $session_url Upload session URL.
	 * @param int    $total       Total file size.
	 * @return int|string Next expected byte offset, 'complete', 'gone', or -1 if unknown.
	 */
	private function probe_session( $session_url, $total ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return -1;
		}

		$resp_headers = array();
		$ch           = curl_init( $session_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => 'PUT',
				CURLOPT_POSTFIELDS     => '',
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_HTTPHEADER     => array(
					'Authorization: Bearer ' . $token,
					'Content-Length: 0',
					'Content-Range: bytes */' . $total,
				),
				CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$resp_headers ) {
					$p = strpos( $line, ':' );
					if ( false !== $p ) {
						$resp_headers[ strtolower( trim( substr( $line, 0, $p ) ) ) ] = trim( substr( $line, $p + 1 ) );
					}
					return strlen( $line );
				},
			)
		);
		curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the status of the ranged transfer above.
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- closes the handle opened above.

		if ( 404 === $code || 410 === $code ) {
			return 'gone';
		}
		if ( 200 === $code || 201 === $code ) {
			return 'complete';
		}
		if ( 308 === $code ) {
			if ( ! empty( $resp_headers['range'] ) && preg_match( '/bytes=\d+-(\d+)/', $resp_headers['range'], $m ) ) {
				return (int) $m[1] + 1;
			}
			return 0; // Session alive but nothing stored yet.
		}
		return -1;
	}

	/**
	 * List our backups in the folder, newest first.
	 *
	 * @return array|WP_Error
	 */
	public function list_remote() {
		$folder = $this->folder_id();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$q   = sprintf( "'%s' in parents and trashed=false", $folder );
		$url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query(
			array(
				'q'        => $q,
				'fields'   => 'files(id,name,size,modifiedTime)',
				'orderBy'  => 'modifiedTime desc',
				'pageSize' => 1000,
				'spaces'   => 'drive',
			)
		);
		$resp = $this->api( 'GET', $url );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( $resp['code'] < 200 || $resp['code'] >= 300 ) {
			return new WP_Error( 'dadsfam_backups_gdrive_list', sprintf( /* translators: %d: HTTP code */ __( 'Could not list Google Drive backups (HTTP %d).', 'dadsfam-backups' ), $resp['code'] ) );
		}
		$out = array();
		if ( ! empty( $resp['body']['files'] ) ) {
			foreach ( $resp['body']['files'] as $f ) {
				$name = isset( $f['name'] ) ? $f['name'] : '';
				if ( 0 !== strpos( $name, 'dfb_' ) ) {
					continue;
				}
				$out[] = array(
					'name'  => $name,
					'size'  => isset( $f['size'] ) ? (int) $f['size'] : 0,
					'mtime' => isset( $f['modifiedTime'] ) ? (int) strtotime( $f['modifiedTime'] ) : 0,
					'id'    => isset( $f['id'] ) ? $f['id'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Find a file by name in the folder; return its metadata row or null.
	 *
	 * @param string $remote_name Name.
	 * @return array|null|WP_Error
	 */
	private function find_by_name( $remote_name ) {
		$folder = $this->folder_id();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$q   = sprintf( "'%s' in parents and name='%s' and trashed=false", $folder, str_replace( "'", "\\'", basename( $remote_name ) ) );
		$url = 'https://www.googleapis.com/drive/v3/files?' . http_build_query(
			array(
				'q'      => $q,
				'fields' => 'files(id,name,size)',
				'spaces' => 'drive',
			)
		);
		$resp = $this->api( 'GET', $url );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( ! empty( $resp['body']['files'][0] ) ) {
			return $resp['body']['files'][0];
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
		$row = $this->find_by_name( $remote_name );
		if ( is_wp_error( $row ) || null === $row ) {
			return false;
		}
		return isset( $row['size'] ) ? (int) $row['size'] : 0;
	}

	/**
	 * Direct download URL + auth headers for a backup, for ranged downloads.
	 *
	 * @param string $remote_name Backup file name.
	 * @return array|WP_Error
	 */
	protected function media_url( $remote_name ) {
		$row = $this->find_by_name( $remote_name );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row || empty( $row['id'] ) ) {
			return new WP_Error( 'dadsfam_backups_gdrive_missing', __( 'That backup was not found in Google Drive.', 'dadsfam-backups' ) );
		}
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		return array(
			'url'     => 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $row['id'] ) . '?alt=media',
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
		$row = $this->find_by_name( $remote_name );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row || empty( $row['id'] ) ) {
			return new WP_Error( 'dadsfam_backups_gdrive_missing', __( 'That backup was not found in Google Drive.', 'dadsfam-backups' ) );
		}
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$fh = @fopen( $local_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- chunked read/write of a backup archive; WP_Filesystem only handles whole files and would exhaust memory.
		if ( ! $fh ) {
			return new WP_Error( 'dadsfam_backups_gdrive_local', __( 'Could not open a local file to download into.', 'dadsfam-backups' ) );
		}
		$url = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $row['id'] ) . '?alt=media';
		$ch  = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- ranged, resumable transfer; wp_remote_* cannot stream to disk or resume from an offset.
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
			return new WP_Error( 'dadsfam_backups_gdrive_get', sprintf( /* translators: 1: code 2: error */ __( 'Google Drive download failed (HTTP %1$d). %2$s', 'dadsfam-backups' ), $code, $err ) );
		}
		return true;
	}

	/**
	 * Delete a file by ID.
	 *
	 * @param string $id File ID.
	 * @return bool
	 */
	protected function delete_remote( $id ) {
		$resp = $this->api( 'DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $id ) );
		if ( is_wp_error( $resp ) ) {
			return false;
		}
		$ok = ( $resp['code'] >= 200 && $resp['code'] < 300 ) || 404 === $resp['code'];
		if ( $ok && class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log( __( 'Remote retention: removed a Google Drive backup.', 'dadsfam-backups' ), 'info' );
		}
		return $ok;
	}
}

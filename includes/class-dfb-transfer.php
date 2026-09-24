<?php
/**
 * Move a site by link.
 *
 * On the old site: a transfer link for one backup — the same secure,
 * expiring download link the emails use, so nothing new is exposed.
 * On the new site: paste the link and this site copies the backup across in
 * pieces (HTTP byte ranges), straight into the importer. No downloading to a
 * laptop and uploading again, no upload size limits. The finished copy lands
 * in the backups list, where "Clone here" moves the old site onto this one.
 *
 * Each piece is appended through DadsFam_Backups_Import::append_chunk_file(),
 * so a copy survives a closed tab or a timed-out request: it carries on from
 * the last complete piece.
 *
 * @package DadsFam_Backups
 * @since   1.15.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Transfer links and copying a backup from another site.
 */
class DadsFam_Backups_Transfer {

	/**
	 * Option holding the copy in progress.
	 */
	const JOB = 'dadsfam_backups_fetch_job';

	/**
	 * Starting piece size (bytes); it adapts to the connection.
	 */
	const CHUNK = 8388608;

	/**
	 * Something else that must not overlap a copy.
	 *
	 * @return WP_Error|null
	 */
	public static function busy() {
		if ( DadsFam_Backups_Engine::instance()->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A backup is running. Try again when it has finished.', 'dadsfam-backups' ) );
		}
		if ( DadsFam_Backups_Restore::instance()->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A restore is running. Try again when it has finished.', 'dadsfam-backups' ) );
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Old site: the link                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Create a transfer link for a backup.
	 *
	 * @param string $id    Backup ID.
	 * @param int    $hours How long the link works.
	 * @return array|WP_Error url, expires, expires_label, size.
	 */
	public static function create_link( $id, $hours ) {
		$fs = DadsFam_Backups_Filesystem::instance();
		$id = $fs->sanitize_id( $id );
		if ( '' === $id || ! file_exists( $fs->archive_path( $id ) ) ) {
			return new WP_Error( 'dadsfam_backups_not_found', __( 'No backup with that ID is stored on this site.', 'dadsfam-backups' ) );
		}
		$hours = max( 1, min( 168, (int) $hours ) );
		$url   = DadsFam_Backups_Download::create_link( $id, $hours * HOUR_IN_SECONDS );
		if ( '' === $url ) {
			return new WP_Error( 'dadsfam_backups_link', __( 'The link could not be created.', 'dadsfam-backups' ) );
		}
		$expires = time() + $hours * HOUR_IN_SECONDS;
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: backup id, 2: number of hours */
				__( 'Transfer link created for %1$s (works for %2$d hours).', 'dadsfam-backups' ),
				$id,
				$hours
			),
			'info'
		);
		return array(
			'url'           => $url,
			'expires'       => $expires,
			'expires_label' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires ),
			'size'          => DadsFam_Backups_Filesystem::human_size( (int) @filesize( $fs->archive_path( $id ) ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked above; a race reads as 0.
		);
	}

	/**
	 * Switch a transfer link off early.
	 *
	 * @param string $url The link.
	 * @return bool
	 */
	public static function revoke( $url ) {
		$token = self::token_from( $url );
		if ( '' === $token ) {
			return false;
		}
		$done = DadsFam_Backups_Download::revoke( $token );
		if ( $done ) {
			DadsFam_Backups_Logger::log( __( 'A transfer link was switched off.', 'dadsfam-backups' ), 'info' );
		}
		return $done;
	}

	/**
	 * The token inside a DadsFam download or transfer link.
	 *
	 * @param string $url Link.
	 * @return string 64 hex characters, or ''.
	 */
	public static function token_from( $url ) {
		$query = wp_parse_url( (string) $url, PHP_URL_QUERY );
		if ( ! $query ) {
			return '';
		}
		$args = array();
		parse_str( $query, $args );
		$raw = '';
		if ( isset( $args['dadsfam_backups_download'] ) ) {
			$raw = $args['dadsfam_backups_download'];
		} elseif ( isset( $args['k'] ) ) {
			$raw = $args['k'];
		}
		$token = preg_replace( '/[^a-f0-9]/', '', is_string( $raw ) ? $raw : '' );
		return 64 === strlen( $token ) ? $token : '';
	}

	/* ------------------------------------------------------------------ */
	/* New site: the copy                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * The copy in progress, if any.
	 *
	 * @return array
	 */
	public static function job() {
		$job = get_option( self::JOB, array() );
		return is_array( $job ) ? $job : array();
	}

	/**
	 * Check a link and start copying.
	 *
	 * @param string $url Transfer link from the other site.
	 * @return array|WP_Error State for the screen.
	 */
	public static function start( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'That does not look like a web address this site can reach. Copy the whole link from the other site and paste it again.', 'dadsfam-backups' ) );
		}
		if ( '' === self::token_from( $url ) ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'That is not a DadsFam transfer link. On the other site, open DadsFam Backups → Backups → "Move this site" and create one.', 'dadsfam-backups' ) );
		}
		if ( 0 === strpos( untrailingslashit( $url ), untrailingslashit( home_url() ) . '/' ) ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'That link belongs to this same site, so there is nothing to copy. Paste it on the site you are moving to.', 'dadsfam-backups' ) );
		}
		$busy = self::busy();
		if ( $busy ) {
			return $busy;
		}
		if ( ! empty( self::job() ) ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'A copy is already in progress. Carry on with it or cancel it first.', 'dadsfam-backups' ) );
		}

		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$probe_file = $fs->tmp_dir() . '/fetch-probe-' . strtolower( wp_generate_password( 8, false ) ) . '.bin';
		$probe      = self::request( $url, 0, 0, $probe_file );
		wp_delete_file( $probe_file );
		if ( is_wp_error( $probe ) ) {
			return $probe;
		}
		$total = (int) $probe['total'];
		if ( $total < 1 ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'The other site did not say how big the backup is, so it cannot be copied safely.', 'dadsfam-backups' ) );
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $fs->dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable on some hosts; false is handled.
		$need = (int) ( $total * 1.1 ) + 50 * MB_IN_BYTES;
		if ( false !== $free && (float) $free < $need ) {
			return new WP_Error(
				'dadsfam_backups_fetch',
				sprintf(
					/* translators: 1: backup size, 2: free space */
					__( 'Not enough room on this server: the backup is %1$s and only %2$s is free.', 'dadsfam-backups' ),
					DadsFam_Backups_Filesystem::human_size( $total ),
					DadsFam_Backups_Filesystem::human_size( (int) $free )
				)
			);
		}

		$job = array(
			'url'      => $url,
			'uid'      => 'fetch_' . strtolower( wp_generate_password( 16, false ) ),
			'total'    => $total,
			'received' => 0,
			'chunk'    => self::CHUNK,
			'fails'    => 0,
			'started'  => time(),
			'host'     => (string) wp_parse_url( $url, PHP_URL_HOST ),
		);
		update_option( self::JOB, $job, false );
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: other site, 2: size */
				__( 'Copying a backup from %1$s (%2$s).', 'dadsfam-backups' ),
				$job['host'],
				DadsFam_Backups_Filesystem::human_size( $total )
			),
			'info'
		);
		return self::state( $job );
	}

	/**
	 * Fetch one byte range into a file.
	 *
	 * @param string $url  Link.
	 * @param int    $from First byte.
	 * @param int    $to   Last byte.
	 * @param string $file Where to write the piece.
	 * @return array|WP_Error from, to, total.
	 */
	private static function request( $url, $from, $to, $file ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 60,
				'redirection' => 3,
				'decompress'  => false,
				'stream'      => true,
				'filename'    => $file,
				'user-agent'  => 'DadsFam Backups/' . DADSFAM_BACKUPS_VERSION . '; ' . home_url( '/' ),
				'headers'     => array(
					'Range'           => 'bytes=' . (int) $from . '-' . (int) $to,
					'Accept-Encoding' => 'identity',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'dadsfam_backups_fetch',
				sprintf(
					/* translators: %s: error message */
					__( 'Could not reach the other site: %s', 'dadsfam-backups' ),
					$response->get_error_message()
				)
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 410 === $code ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'That link has expired or was switched off. Create a new one on the other site.', 'dadsfam-backups' ) );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'The other site no longer has that backup.', 'dadsfam-backups' ) );
		}
		if ( 400 === $code ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'The link looks incomplete. Copy the whole link and try again.', 'dadsfam-backups' ) );
		}
		if ( 206 !== $code ) {
			return new WP_Error(
				'dadsfam_backups_fetch',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'The other site answered in a way this cannot use (code %d). Update DadsFam Backups there and create a new link.', 'dadsfam-backups' ),
					$code
				)
			);
		}
		$range = wp_remote_retrieve_header( $response, 'content-range' );
		$range = is_array( $range ) ? (string) reset( $range ) : (string) $range;
		if ( ! preg_match( '#bytes\s+(\d+)-(\d+)/(\d+)#i', $range, $m ) || (int) $m[1] !== (int) $from ) {
			return new WP_Error( 'dadsfam_backups_fetch', __( 'The other site sent the wrong piece of the backup. Try again in a moment.', 'dadsfam-backups' ) );
		}
		return array(
			'from'  => (int) $m[1],
			'to'    => (int) $m[2],
			'total' => (int) $m[3],
		);
	}

	/**
	 * Copy as many pieces as fit in this request.
	 *
	 * @return array State for the screen; done + result when finished.
	 */
	public static function tick() {
		$job = self::job();
		if ( empty( $job['uid'] ) ) {
			return array(
				'done'    => true,
				'error'   => true,
				'message' => __( 'There is no copy in progress.', 'dadsfam-backups' ),
			);
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- one transfer slice may need longer than the default; some hosts refuse, and the budget below still holds.
		}
		$wall     = (int) ini_get( 'max_execution_time' );
		$budget   = $wall > 0 ? max( 8, min( 20, (int) floor( $wall * 0.45 ) ) ) : 20;
		$deadline = microtime( true ) + $budget;

		$import = DadsFam_Backups_Import::instance();
		$fs     = DadsFam_Backups_Filesystem::instance();
		$have   = $import->bytes_received( $job['uid'] );
		$piece  = $fs->tmp_dir() . '/' . $job['uid'] . '.piece';
		$last   = 0.0;

		while ( $have < (int) $job['total'] && ( microtime( true ) + 2 * $last ) < $deadline ) {
			$chunk = max( MB_IN_BYTES, min( 32 * MB_IN_BYTES, (int) $job['chunk'] ) );
			$to    = min( (int) $job['total'], $have + $chunk ) - 1;
			$began = microtime( true );
			$got   = self::request( $job['url'], $have, $to, $piece );
			$last  = microtime( true ) - $began;

			$size = is_wp_error( $got ) ? 0 : (int) @filesize( $piece ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing piece reads as 0.
			if ( is_wp_error( $got ) || $size !== $to - $have + 1 ) {
				wp_delete_file( $piece );
				$job['fails'] = (int) $job['fails'] + 1;
				$job['chunk'] = max( MB_IN_BYTES, (int) floor( $chunk / 2 ) );
				$message      = is_wp_error( $got ) ? $got->get_error_message() : __( 'A piece arrived incomplete.', 'dadsfam-backups' );
				if ( $job['fails'] >= 6 ) {
					self::cancel();
					return array(
						'done'    => true,
						'error'   => true,
						'message' => $message . ' ' . __( 'The copy was stopped and nothing was added.', 'dadsfam-backups' ),
					);
				}
				update_option( self::JOB, $job, false );
				$state            = self::state( $job, $have );
				$state['message'] = $message . ' ' . __( 'Trying again…', 'dadsfam-backups' );
				return $state;
			}

			$new = $import->append_chunk_file( $job['uid'], $have, $piece );
			wp_delete_file( $piece );
			if ( is_wp_error( $new ) ) {
				$data = $new->get_error_data();
				if ( is_array( $data ) && isset( $data['have'] ) ) {
					$have = (int) $data['have']; // Resume from what is really on disk.
					continue;
				}
				self::cancel();
				return array(
					'done'    => true,
					'error'   => true,
					'message' => $new->get_error_message(),
				);
			}
			$have          = (int) $new;
			$job['fails']  = 0;
			$job['chunk']  = $last < 6 ? min( 32 * MB_IN_BYTES, $chunk * 2 ) : ( $last > 15 ? max( MB_IN_BYTES, (int) floor( $chunk / 2 ) ) : $chunk );
			$job['received'] = $have;
			$job['updated']  = time();
			update_option( self::JOB, $job, false );
		}

		if ( $have < (int) $job['total'] ) {
			return self::state( $job, $have );
		}

		$result = $import->finalize( $job['uid'] );
		delete_option( self::JOB );
		if ( is_wp_error( $result ) ) {
			return array(
				'done'    => true,
				'error'   => true,
				'message' => $result->get_error_message(),
			);
		}
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: backup id, 2: other site */
				__( 'Backup copied from %2$s and added as %1$s.', 'dadsfam-backups' ),
				$result['id'],
				$job['host']
			),
			'success'
		);
		return array(
			'done'     => true,
			'error'    => false,
			'progress' => 100,
			'result'   => $result,
			'message'  => ! empty( $result['foreign'] )
				? __( 'Copied. It is at the top of your backups list — click "Clone here" on it to move that site onto this one.', 'dadsfam-backups' )
				: __( 'Copied. It is at the top of your backups list.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array    $job  Job.
	 * @param int|null $have Bytes on disk, if known.
	 * @return array
	 */
	public static function state( array $job, $have = null ) {
		$have  = null === $have ? (int) $job['received'] : (int) $have;
		$total = max( 1, (int) $job['total'] );
		return array(
			'done'     => false,
			'error'    => false,
			'active'   => true,
			'progress' => min( 99, (int) floor( $have * 100 / $total ) ),
			'message'  => sprintf(
				/* translators: 1: other site, 2: copied so far, 3: total size */
				__( 'Copying from %1$s: %2$s of %3$s', 'dadsfam-backups' ),
				$job['host'],
				DadsFam_Backups_Filesystem::human_size( $have ),
				DadsFam_Backups_Filesystem::human_size( $total )
			),
		);
	}

	/**
	 * Stop a copy and throw away what arrived.
	 */
	public static function cancel() {
		$job = self::job();
		if ( ! empty( $job['uid'] ) ) {
			DadsFam_Backups_Import::instance()->abort( $job['uid'] );
			wp_delete_file( DadsFam_Backups_Filesystem::instance()->tmp_dir() . '/' . $job['uid'] . '.piece' );
		}
		delete_option( self::JOB );
	}
}

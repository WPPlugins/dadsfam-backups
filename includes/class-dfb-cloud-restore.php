<?php
/**
 * DadsFam Backups Pro — Cloud restore download engine.
 *
 * Pulls a backup that lives at an off-site destination (S3, FTP, SFTP, Google
 * Drive, OneDrive) back down to this server so it can be restored, exactly as if
 * it had been made here.
 *
 * The whole point is that restoring from the cloud should be no harder than
 * restoring a local backup. The free plugin's restore engine already works from
 * a local archive at DadsFam_Backups_Filesystem::archive_path( $id ). So all this engine has
 * to do is land the cloud file at that path and write its metadata sidecar; the
 * backup then appears in the normal backups list and the normal one-click
 * Restore works on it, untouched.
 *
 * Large archives cannot be downloaded in one PHP request without hitting a
 * timeout, so the download runs in short, resumable ticks driven by AJAX (with a
 * cron fallback), each fetching the next slice via an HTTP Range request and
 * appending it to the local file. If the connection drops or the page is closed,
 * the next tick resumes from the exact byte it reached.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orchestrates a resumable download from a destination into the local backup dir.
 */
class DadsFam_Backups_Cloud_Restore {

	const STATE_OPTION   = 'dadsfam_backups_cloud_pull';
	const LOCK_TRANSIENT = 'dadsfam_backups_cloud_pull_lock';
	const CRON_HOOK      = 'dadsfam_backups_cloud_pull_tick';

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Cloud_Restore|null
	 */
	private static $instance = null;

	/**
	 * Get the shared instance.
	 *
	 * @return DadsFam_Backups_Cloud_Restore
	 */
	public static function instance(): DadsFam_Backups_Cloud_Restore {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire hooks.
	 */
	public function hooks(): void {
		add_action( self::CRON_HOOK, array( $this, 'cron_tick' ) );
	}

	/* --------------------------------------------------------------------- */
	/* Public state                                                          */
	/* --------------------------------------------------------------------- */

	/**
	 * Current download job, or an empty array when nothing is running.
	 *
	 * @return array
	 */
	public function get_state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		// The passphrase is kept internally so a resumed tick can still unlock the
		// file, but it must never travel to the browser or an AI assistant.
		unset( $state['passphrase'] );
		return $state;
	}

	/**
	 * The state as it should be handed to the browser or an assistant — never
	 * including the passphrase.
	 *
	 * @param array $state Internal state.
	 * @return array
	 */
	private function public_state( array $state ): array {
		unset( $state['passphrase'] );
		return $state;
	}

	/**
	 * Internal state, including the passphrase. For use inside this class only.
	 *
	 * @return array
	 */
	private function raw_state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Is a cloud download in progress (not finished, not errored)?
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		$state = $this->get_state();
		return ! empty( $state ) && empty( $state['done'] ) && empty( $state['error'] );
	}

	/* --------------------------------------------------------------------- */
	/* Listing what can be pulled                                            */
	/* --------------------------------------------------------------------- */

	/**
	 * List every backup available across all enabled destinations, folded
	 * together with what is already on this server, so the dashboard can show
	 * one clear list of "restore points" and where each lives.
	 *
	 * @param bool $refresh Re-query the destinations instead of the cache.
	 * @return array
	 */
	public function list_restore_points( bool $refresh = false ): array {
		$storage   = DadsFam_Backups_Offsite::instance();
		$inventory = $refresh ? $storage->remote_inventory( true ) : $storage->remote_inventory_cached();
		if ( null === $inventory && ! $refresh && ! empty( $storage->enabled_destinations() ) ) {
			// Nothing is remembered about the destinations right now: that
			// memory lasts fifteen minutes and is cleared after every upload.
			// Go and look, rather than answer "no backups" about storage that
			// was simply not asked.
			$inventory = $storage->remote_inventory( true );
		}
		$inventory = is_array( $inventory ) ? $inventory : array();

		$fs        = DadsFam_Backups_Filesystem::instance();
		$local_ids = array();
		foreach ( (array) $fs->list_backups() as $id => $meta ) {
			$local_ids[ $id ] = true;
		}

		$points = array();
		foreach ( $inventory as $dest_key => $info ) {
			// The inventory is keyed by destination and each entry carries
			// label / error / files — the file list lives under 'files', not at
			// the top level.
			if ( ! is_array( $info ) ) {
				continue;
			}
			$files = isset( $info['files'] ) && is_array( $info['files'] ) ? $info['files'] : array();

			foreach ( $files as $file ) {
				$name = isset( $file['name'] ) ? (string) $file['name'] : '';
				if ( '' === $name || 0 !== strpos( basename( $name ), 'dfb_' ) ) {
					continue;
				}
				// Both plain and encrypted archives are restorable; an encrypted
				// one just needs the passphrase after it lands.
				$encrypted = ( '.enc' === substr( $name, -4 ) );
				$id        = $this->id_from_name( $name );

				if ( ! isset( $points[ $id ] ) ) {
					$points[ $id ] = array(
						'id'           => $id,
						'name'         => $name,
						'encrypted'    => $encrypted,
						'size'         => isset( $file['size'] ) ? (int) $file['size'] : 0,
						'mtime'        => isset( $file['mtime'] ) ? (int) $file['mtime'] : 0,
						'on_server'    => isset( $local_ids[ $id ] ),
						'destinations' => array(),
					);
				}
				$points[ $id ]['destinations'][] = $dest_key;
				if ( empty( $points[ $id ]['size'] ) && ! empty( $file['size'] ) ) {
					$points[ $id ]['size'] = (int) $file['size'];
				}
			}
		}

		// Newest first.
		uasort(
			$points,
			static function ( $a, $b ) {
				return $b['mtime'] <=> $a['mtime'];
			}
		);

		// The date as the rest of the plugin shows it: on the site's clock, not
		// the clock of whichever computer happens to be looking at the page.
		foreach ( $points as $id => $point ) {
			$points[ $id ]['when'] = $point['mtime'] > 0 ? wp_date( 'j M Y, H:i', $point['mtime'] ) : '';
		}

		return array_values( $points );
	}

	/* --------------------------------------------------------------------- */
	/* Starting a download                                                   */
	/* --------------------------------------------------------------------- */

	/**
	 * Begin pulling a backup from a destination down to this server.
	 *
	 * @param string $dest_key    Destination key (s3, ftp, sftp, gdrive, onedrive).
	 * @param string $remote_name The backup file name at the destination.
	 * @return array|WP_Error State on success.
	 */
	public function start( string $dest_key, string $remote_name, string $passphrase = '' ) {
		if ( $this->is_running() ) {
			return new WP_Error( 'dadsfam_backups_pull_busy', __( 'A cloud download is already in progress. Let it finish first.', 'dadsfam-backups' ) );
		}
		if ( class_exists( 'DadsFam_Backups_Restore' ) && DadsFam_Backups_Restore::instance()->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A restore is currently running. Please wait for it to finish.', 'dadsfam-backups' ) );
		}
		if ( class_exists( 'DadsFam_Backups_Engine' ) && DadsFam_Backups_Engine::instance()->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A backup is currently running. Please wait for it to finish.', 'dadsfam-backups' ) );
		}

		$dest = $this->make_destination( $dest_key );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		$remote_name = basename( $remote_name );
		if ( 0 !== strpos( $remote_name, 'dfb_' ) || ! preg_match( '/\.zip(\.enc)?$/', $remote_name ) ) {
			return new WP_Error( 'dadsfam_backups_bad_name', __( 'That does not look like a DadsFam backup file.', 'dadsfam-backups' ) );
		}

		$encrypted = ( '.enc' === substr( $remote_name, -4 ) );
		if ( $encrypted && '' === trim( $passphrase ) ) {
			return new WP_Error(
				'dadsfam_backups_need_pass',
				__( 'That backup is encrypted. Enter the passphrase you used for off-site encryption so it can be unlocked once it lands.', 'dadsfam-backups' )
			);
		}
		if ( $encrypted ) {
			$crypto = DadsFam_Backups_Offsite::instance()->crypto();
			if ( '' === $crypto ) {
				return new WP_Error(
					'dadsfam_backups_no_crypto',
					__( 'That backup is encrypted, and the add-on that encrypted it is not active on this site. Activate it and try again — the backup itself is fine.', 'dadsfam-backups' )
				);
			}
			if ( ! $crypto::available() ) {
				return new WP_Error( 'dadsfam_backups_no_crypto_ext', __( 'This server cannot unlock encrypted backups (PHP needs the sodium or openssl extension).', 'dadsfam-backups' ) );
			}
		}

		$id = $this->id_from_name( $remote_name );
		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$archive = $fs->archive_path( $id );

		// Already here and intact? Nothing to download — go straight to ready.
		if ( file_exists( $archive ) && filesize( $archive ) > 0 ) {
			$this->ensure_sidecar( $id, $archive, $dest_key );
			return array(
				'id'      => $id,
				'stage'   => 'ready',
				'done'    => true,
				'already' => true,
				'percent' => 100,
				'message' => __( 'That backup is already on this server and ready to restore.', 'dadsfam-backups' ),
			);
		}

		$size = $dest->remote_size( $remote_name );
		if ( is_wp_error( $size ) ) {
			return $size;
		}
		if ( false === $size || null === $size ) {
			return new WP_Error(
				'dadsfam_backups_pull_nosize',
				sprintf(
					/* translators: 1: file name, 2: destination key */
					__( '%1$s could not be read at %2$s. The destination may have disconnected — reconnect it on the Off-site screen and try again.', 'dadsfam-backups' ),
					$remote_name,
					$dest_key
				)
			);
		}
		$size = (int) $size;
		if ( $size <= 0 ) {
			return new WP_Error( 'dadsfam_backups_pull_missing', __( 'That backup could not be found at the destination, or its size could not be read.', 'dadsfam-backups' ) );
		}

		// Encrypted downloads land beside the archive as <id>.zip.enc, then get
		// unlocked into <id>.zip when the transfer finishes.
		$target = $encrypted ? $archive . '.enc' : $archive;
		$part   = $target . '.part';
		if ( file_exists( $part ) ) {
			wp_delete_file( $part );
		}

		$state = array(
			'id'          => $id,
			'dest'        => $dest_key,
			'remote_name' => $remote_name,
			'archive'     => $archive,
			'target'      => $target,
			'encrypted'   => $encrypted,
			'passphrase'  => $encrypted ? $passphrase : '',
			'part'        => $part,
			'size'        => $size,
			'received'    => 0,
			'stage'       => 'downloading',
			'percent'     => 0,
			'attempts'    => 0,
			'started'     => time(),
			'updated'     => time(),
			'done'        => false,
			'error'       => '',
			'message'     => __( 'Starting download…', 'dadsfam-backups' ),
		);
		update_option( self::STATE_OPTION, $state, false );

		DadsFam_Backups_Logger::log( sprintf( 'Cloud restore: started pulling %1$s from %2$s (%3$s).', $remote_name, $dest_key, size_format( $size ) ), 'info' );

		// Kick a background tick so it keeps moving even if the browser goes away.
		$this->schedule_tick();

		return $this->public_state( $state );
	}

	/* --------------------------------------------------------------------- */
	/* Ticking the download along                                            */
	/* --------------------------------------------------------------------- */

	/**
	 * Do a slice of work, up to a time budget, then return the updated state.
	 * Safe to call repeatedly (from AJAX polling or cron).
	 *
	 * @param int $budget_seconds Wall-clock seconds to spend this tick.
	 * @return array
	 */
	public function tick( int $budget_seconds = 15 ): array {
		$state = $this->raw_state();
		if ( empty( $state ) || ! empty( $state['done'] ) || ! empty( $state['error'] ) ) {
			return $state;
		}

		// One tick at a time.
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			return $state;
		}
		set_transient( self::LOCK_TRANSIENT, 1, max( 30, $budget_seconds + 15 ) );

		try {
			$dest = $this->make_destination( $state['dest'] );
			if ( is_wp_error( $dest ) ) {
				return $this->fail( $state, $dest->get_error_message() );
			}

			$deadline = time() + max( 5, $budget_seconds );
			$part     = $state['part'];

			while ( time() < $deadline && $state['received'] < $state['size'] ) {
				$slice = $dest->download_slice( $state['remote_name'], $part, (int) $state['received'], $deadline );

				if ( is_wp_error( $slice ) ) {
					$state['attempts'] = (int) $state['attempts'] + 1;
					$state['updated']  = time();
					// Give up only after several consecutive failures; transient
					// network blips are expected on long transfers.
					if ( $state['attempts'] >= 5 ) {
						return $this->fail( $state, $slice->get_error_message() );
					}
					update_option( self::STATE_OPTION, $state, false );
					break;
				}

				$state['attempts'] = 0;
				$state['received'] = (int) $slice['offset'];
				$state['percent']  = $state['size'] > 0 ? (int) floor( ( $state['received'] / $state['size'] ) * 100 ) : 0;
				$state['updated']  = time();
				$state['message']  = sprintf(
					/* translators: 1: downloaded size, 2: total size */
					__( 'Downloading… %1$s of %2$s', 'dadsfam-backups' ),
					size_format( $state['received'] ),
					size_format( $state['size'] )
				);
				update_option( self::STATE_OPTION, $state, false );

				if ( ! empty( $slice['done'] ) ) {
					break;
				}
			}

			// Finished?
			if ( $state['received'] >= $state['size'] ) {
				return $this->finalise( $state );
			}

			// More to do — keep a background tick queued.
			$this->schedule_tick();
			return $this->public_state( $state );
		} finally {
			delete_transient( self::LOCK_TRANSIENT );
		}
	}

	/**
	 * Cron entry point.
	 */
	public function cron_tick(): void {
		if ( $this->is_running() ) {
			$this->tick( 20 );
		}
	}

	/**
	 * Move the completed part file into place, verify it, and register it so it
	 * shows up as a normal, restorable backup.
	 *
	 * @param array $state Download state.
	 * @return array
	 */
	private function finalise( array $state ): array {
		$part    = $state['part'];
		$archive = $state['archive'];

		if ( ! file_exists( $part ) ) {
			return $this->fail( $state, __( 'The downloaded file went missing before it could be finished.', 'dadsfam-backups' ) );
		}
		if ( filesize( $part ) !== (int) $state['size'] ) {
			// Size mismatch — treat as corrupt, force a clean restart next time.
			wp_delete_file( $part );
			return $this->fail( $state, __( 'The download finished at the wrong size and was discarded. Please try again.', 'dadsfam-backups' ) );
		}

		$encrypted = ! empty( $state['encrypted'] );
		$target    = ! empty( $state['target'] ) ? $state['target'] : $archive;

		// A plain backup is a ZIP, so a quick structural check catches a truncated
		// or wrong file before anyone tries to restore from it. An encrypted file
		// is opaque until it is unlocked, so it is checked after decryption.
		if ( ! $encrypted && class_exists( 'DadsFam_Backups_Archiver' ) && DadsFam_Backups_Archiver::available() ) {
			$zip = new ZipArchive();
			$ok  = $zip->open( $part, ZipArchive::CHECKCONS );
			if ( true === $ok ) {
				$zip->close();
			} else {
				wp_delete_file( $part );
				return $this->fail( $state, __( 'The downloaded file is not a valid backup archive. Please try again.', 'dadsfam-backups' ) );
			}
		}

		if ( file_exists( $target ) ) {
			wp_delete_file( $target );
		}
		if ( ! @rename( $part, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- atomic same-dir move; copy fallback handled below.
			// Cross-device or permission issue — fall back to a copy.
			if ( ! @copy( $part, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return $this->fail( $state, __( 'The backup downloaded but could not be saved into the backups folder. Check folder permissions.', 'dadsfam-backups' ) );
			}
			wp_delete_file( $part );
		}

		// Encrypted? Unlock it here so the user never has to think about .enc
		// files, passphrases at the filesystem level, or FTP.
		if ( $encrypted ) {
			$state['stage']   = 'decrypting';
			$state['message'] = __( 'Unlocking the encrypted backup…', 'dadsfam-backups' );
			update_option( self::STATE_OPTION, $state, false );

			$crypto = DadsFam_Backups_Offsite::instance()->crypto();
			if ( '' === $crypto ) {
				return $this->fail( $state, __( 'Downloaded, but this backup is encrypted and the add-on that unlocks it is not active.', 'dadsfam-backups' ) );
			}
			$res = $crypto::decrypt_file( $target, $archive, (string) $state['passphrase'] );
			if ( is_wp_error( $res ) ) {
				// Keep the encrypted file so a corrected passphrase can retry without
				// downloading the whole thing again.
				return $this->fail(
					$state,
					sprintf(
						/* translators: %s: reason the backup could not be unlocked */
						__( 'Downloaded, but it could not be unlocked: %s Check the passphrase and try again — the download is kept, so retrying is quick.', 'dadsfam-backups' ),
						$res->get_error_message()
					)
				);
			}
			// Unlocked cleanly — the .enc copy is no longer needed.
			wp_delete_file( $target );
		}

		$this->ensure_sidecar( $state['id'], $archive, $state['dest'] );

		$state['stage']    = 'ready';
		$state['done']     = true;
		$state['percent']  = 100;
		$state['received'] = (int) $state['size'];
		$state['updated']  = time();
		$state['message']  = $encrypted
			? __( 'Downloaded and unlocked. This backup is now on your server and ready to restore.', 'dadsfam-backups' )
			: __( 'Download complete. This backup is now on your server and ready to restore.', 'dadsfam-backups' );
		update_option( self::STATE_OPTION, $state, false );

		DadsFam_Backups_Logger::log( sprintf( 'Cloud restore: %1$s is downloaded and ready to restore.', $state['remote_name'] ), 'success' );

		return $this->public_state( $state );
	}

	/**
	 * Abandon the current download.
	 *
	 * @return array
	 */
	public function cancel(): array {
		$state = $this->raw_state();
		if ( ! empty( $state['part'] ) && file_exists( $state['part'] ) ) {
			wp_delete_file( $state['part'] );
		}
		$this->clear_cron();
		delete_option( self::STATE_OPTION );
		delete_transient( self::LOCK_TRANSIENT );
		if ( ! empty( $state['remote_name'] ) ) {
			DadsFam_Backups_Logger::log( sprintf( 'Cloud restore: download of %s cancelled.', $state['remote_name'] ), 'info' );
		}
		return array( 'cancelled' => true );
	}

	/**
	 * Clear a finished/errored job so the panel resets.
	 *
	 * @return array
	 */
	public function dismiss(): array {
		$state = $this->raw_state();
		// Only clear a terminal job; never wipe a running one by accident.
		if ( ! empty( $state ) && ( ! empty( $state['done'] ) || ! empty( $state['error'] ) ) ) {
			if ( ! empty( $state['part'] ) && file_exists( $state['part'] ) && empty( $state['done'] ) ) {
				wp_delete_file( $state['part'] );
			}
			delete_option( self::STATE_OPTION );
		}
		return array( 'cleared' => true );
	}

	/* --------------------------------------------------------------------- */
	/* Helpers                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Mark the job failed but keep any partial file so a retry can resume.
	 *
	 * @param array  $state Current state.
	 * @param string $msg   Human message.
	 * @return array
	 */
	private function fail( array $state, string $msg ): array {
		$state['error']   = $msg;
		$state['stage']   = 'error';
		$state['updated'] = time();
		$state['message'] = $msg;
		update_option( self::STATE_OPTION, $state, false );
		$this->clear_cron();
		DadsFam_Backups_Logger::log( 'Cloud restore failed: ' . $msg, 'error' );
		return $this->public_state( $state );
	}

	/**
	 * Retry a failed download, resuming from whatever was already fetched.
	 *
	 * @return array|WP_Error
	 */
	public function retry() {
		$state = $this->raw_state();
		if ( empty( $state ) ) {
			return new WP_Error( 'dadsfam_backups_pull_none', __( 'There is no download to retry.', 'dadsfam-backups' ) );
		}
		// Recompute received from the part file so we resume from the true byte.
		$state['received'] = ( ! empty( $state['part'] ) && file_exists( $state['part'] ) ) ? (int) filesize( $state['part'] ) : 0;
		$state['error']    = '';
		$state['attempts'] = 0;
		$state['stage']    = 'downloading';
		$state['done']     = false;
		$state['updated']  = time();
		$state['message']  = __( 'Resuming download…', 'dadsfam-backups' );
		update_option( self::STATE_OPTION, $state, false );
		$this->schedule_tick();
		return $this->public_state( $state );
	}

	/**
	 * Build a connected destination driver for a key, or a friendly error.
	 *
	 * @param string $dest_key Destination key.
	 * @return object|WP_Error
	 */
	private function make_destination( string $dest_key ) {
		$settings = function_exists( 'dadsfam_backups_offsite_settings' ) ? dadsfam_backups_offsite_settings() : array();
		$dcfg     = isset( $settings['destinations'][ $dest_key ] ) ? $settings['destinations'][ $dest_key ] : null;
		if ( empty( $dcfg ) || empty( $dcfg['enabled'] ) ) {
			return new WP_Error( 'dadsfam_backups_dest_off', __( 'That destination is not switched on.', 'dadsfam-backups' ) );
		}
		$dest = DadsFam_Backups_Offsite::instance()->make( $dest_key, $dcfg );
		if ( ! $dest ) {
			return new WP_Error( 'dadsfam_backups_dest_unknown', __( 'That destination type is not recognised.', 'dadsfam-backups' ) );
		}
		if ( method_exists( $dest, 'is_connected' ) && ! $dest->is_connected() ) {
			return new WP_Error( 'dadsfam_backups_dest_disconnected', __( 'That destination is not connected. Reconnect it on the Destinations screen and try again.', 'dadsfam-backups' ) );
		}
		if ( ! method_exists( $dest, 'download_slice' ) ) {
			return new WP_Error( 'dadsfam_backups_dest_no_download', __( 'This destination does not support downloading yet.', 'dadsfam-backups' ) );
		}
		return $dest;
	}

	/**
	 * Derive a backup id from a file name (strip the .zip).
	 *
	 * @param string $name File name.
	 * @return string
	 */
	private function id_from_name( string $name ): string {
		$base = basename( $name );
		// Backups may arrive as <id>.zip or, when off-site encryption is on,
		// <id>.zip.enc. Strip both suffixes so a plain and an encrypted copy of
		// the same backup resolve to one restore point.
		$base = preg_replace( '/\.enc$/', '', $base );
		$base = preg_replace( '/\.zip$/', '', $base );
		return DadsFam_Backups_Filesystem::instance()->sanitize_id( $base );
	}

	/**
	 * Make sure a metadata sidecar exists for a downloaded archive, so the
	 * normal backups list and restore treat it as a first-class backup. If the
	 * destination happens to hold the original .json alongside the .zip we could
	 * fetch it, but a minimal locally-built sidecar is enough for restore.
	 *
	 * @param string $id      Backup id.
	 * @param string $archive Local archive path.
	 * @param string $dest    Destination key it came from.
	 */
	private function ensure_sidecar( string $id, string $archive, string $dest ): void {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$json = $fs->dir() . '/' . $id . '.json';

		if ( file_exists( $json ) ) {
			// Refresh the size in case it was a stale sidecar.
			$meta = json_decode( (string) file_get_contents( $json ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local JSON sidecar.
			if ( is_array( $meta ) ) {
				$meta['size'] = filesize( $archive );
				$fs->save_meta( $meta );
				return;
			}
		}

		// Prefer the backup's own manifest inside the archive — it carries the
		// real creation time and exactly which components it holds, so the entry
		// in the Backups list is accurate and the restore screen can offer the
		// right tick boxes. This is the same source the manual decrypt flow uses.
		if ( class_exists( 'DadsFam_Backups_Archiver' ) ) {
			$archiver = new DadsFam_Backups_Archiver();
			$meta_raw = $archiver->read_entry( $archive, 'dadsfam-backup.json' );
			if ( $meta_raw ) {
				$meta = json_decode( $meta_raw, true );
				if ( is_array( $meta ) ) {
					$meta['id']     = $id;
					$meta['size']   = filesize( $archive );
					$meta['exists'] = true;
					$meta['source'] = 'cloud:' . $dest;
					$fs->save_meta( $meta );
					return;
				}
			}
		}

		// No manifest (very old archive): fall back to reading the timestamp out
		// of the id. Backup ids look like dfb_YYYYMMDD_HHMMSS_<rand>.
		$created = time();
		if ( preg_match( '/dfb_(\d{8})_(\d{6})/', $id, $m ) ) {
			$ts = strtotime( $m[1] . 'T' . substr( $m[2], 0, 2 ) . ':' . substr( $m[2], 2, 2 ) . ':' . substr( $m[2], 4, 2 ) );
			if ( $ts ) {
				$created = $ts;
			}
		} elseif ( preg_match( '/dfb_(\d{9,})/', $id, $m ) ) {
			$created = (int) $m[1];
		}

		$meta = array(
			'id'         => $id,
			'created'    => $created,
			'size'       => filesize( $archive ),
			'components' => array(),
			'source'     => 'cloud:' . $dest,
			'note'       => __( 'Downloaded from off-site storage', 'dadsfam-backups' ),
			'exists'     => true,
		);
		$fs->save_meta( $meta );
	}

	/**
	 * Queue a near-immediate background tick (cron) so progress continues even
	 * if the browser tab is closed mid-download.
	 */
	private function schedule_tick(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 20, self::CRON_HOOK );
		}
		// Also nudge WP-Cron so it fires soon on low-traffic sites. Guarded:
		// some hosts and security plugins remove this function.
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Clear any queued background tick.
	 */
	private function clear_cron(): void {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		while ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
			$ts = wp_next_scheduled( self::CRON_HOOK );
		}
	}
}

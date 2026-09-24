<?php
/**
 * Import an external DadsFam backup (.zip) via resumable chunked upload, so it
 * appears in the Backups list and can be restored — even when the file is far
 * larger than the host's upload_max_filesize / post_max_size limits.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

class DadsFam_Backups_Import {

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Import
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Import
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Sanitise an upload token.
	 *
	 * @param string $uid Raw token.
	 * @return string
	 */
	private function sanitize_uid( $uid ) {
		return preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $uid );
	}

	/**
	 * Path to the in-progress upload's part file.
	 *
	 * @param string $uid Sanitised token.
	 * @return string
	 */
	private function part_path( $uid ) {
		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		return $fs->tmp_dir() . '/import_' . $uid . '.part';
	}

	/**
	 * Where an import in progress is being assembled. Used by the 1.15.0
	 * transfer and UpdraftPlus tools, which build an archive here and then
	 * hand it to finalize() like any upload.
	 *
	 * @since 1.15.0
	 *
	 * @param string $upload_id Import reference.
	 * @return string
	 */
	public function part_file( $upload_id ) {
		return $this->part_path( $this->sanitize_uid( $upload_id ) );
	}

	/**
	 * Convert a php.ini size string (8M, 512K, 1G) into bytes.
	 *
	 * @param string $val Raw ini value.
	 * @return int Bytes (0 when unlimited or unset).
	 */
	private static function ini_bytes( $val ) {
		$val = trim( (string) $val );
		if ( '' === $val ) {
			return 0;
		}
		$unit = strtolower( substr( $val, -1 ) );
		$num  = (float) $val;
		switch ( $unit ) {
			case 'g':
				$num *= 1024;
				// Fall through.
			case 'm':
				$num *= 1024;
				// Fall through.
			case 'k':
				$num *= 1024;
				break;
		}
		return (int) max( 0, $num );
	}

	/**
	 * The largest upload piece this server can actually accept.
	 *
	 * Bigger pieces mean far fewer requests, and each request has to load the
	 * whole of WordPress before it writes a byte - so on a capable server this
	 * is the difference between a few minutes and well under one. The size is
	 * measured from the server's own limits rather than guessed, so a host with
	 * tight settings quietly gets smaller pieces instead of failed uploads.
	 *
	 * @return int Bytes.
	 */
	public static function max_chunk_bytes() {
		$floor = 1048576;        // 1 MB - works essentially everywhere.
		$cap   = 16777216;       // 16 MB - past this the gains taper off.

		$upload = self::ini_bytes( ini_get( 'upload_max_filesize' ) );
		$post   = self::ini_bytes( ini_get( 'post_max_size' ) );
		$memory = self::ini_bytes( ini_get( 'memory_limit' ) );

		$limits = array( $cap );

		if ( $upload > 0 ) {
			$limits[] = $upload;
		}
		if ( $post > 0 ) {
			// Leave room for the other form fields and multipart overhead.
			$limits[] = $post - 524288;
		}
		if ( $memory > 0 ) {
			// Never let one piece dominate the memory the script is allowed.
			$limits[] = (int) ( $memory / 4 );
		}

		$size = (int) min( $limits );

		// Round down to a whole megabyte for tidy, predictable pieces.
		$size = (int) floor( $size / 1048576 ) * 1048576;

		if ( $size < $floor ) {
			$size = $floor;
		}

		/**
		 * Filter the upload piece size used by the backup importer.
		 *
		 * @param int $size Size in bytes.
		 */
		return (int) apply_filters( 'dadsfam_backups_import_chunk_bytes', $size );
	}

	/**
	 * Append one uploaded chunk to the part file.
	 *
	 * @param string $upload_id Token.
	 * @param int    $index     Zero-based chunk index (0 starts a fresh file).
	 * @param string $bytes     Raw chunk bytes.
	 * @return int|WP_Error Bytes on disk so far, or error.
	 */
	public function append_chunk( $upload_id, $index, $bytes, $offset = null ) {
		$uid = $this->sanitize_uid( $upload_id );
		if ( '' === $uid ) {
			return new WP_Error( 'dadsfam_backups_import', __( 'Invalid upload reference.', 'dadsfam-backups' ) );
		}
		$path = $this->part_path( $uid );

		// PHP caches file sizes, so measure fresh - a stale size would make a
		// perfectly good piece look like it left a gap.
		clearstatcache( true, $path );
		$have = file_exists( $path ) ? (int) @filesize( $path ) : 0;

		// Offset-addressed writes make this idempotent: the browser says where
		// a piece belongs, so a piece that is retried after a dropped
		// connection cannot be written twice or land in the wrong place.
		if ( null !== $offset ) {
			$offset = max( 0, (int) $offset );

			// Already have this piece (a reply was lost, not the data). Nothing
			// to do - tell the browser where we really are so it moves on.
			if ( $offset + strlen( $bytes ) <= $have ) {
				return $have;
			}

			// A gap would corrupt the file. Refuse and report the true size so
			// the browser can resume from exactly the right place.
			if ( $offset > $have ) {
				return new WP_Error(
					'dadsfam_backups_import_offset',
					sprintf(
						/* translators: %d: number of bytes already stored */
						__( 'That piece does not follow on from what is already uploaded (%d bytes stored). Resuming from the right place.', 'dadsfam-backups' ),
						$have
					),
					array( 'have' => $have )
				);
			}

			$flags = ( 0 === $offset ) ? 0 : FILE_APPEND;
		} else {
			// Older callers still address pieces by index.
			$flags = ( 0 === (int) $index ) ? 0 : FILE_APPEND;
		}

		$written = @file_put_contents( $path, $bytes, $flags );
		if ( false === $written ) {
			return new WP_Error( 'dadsfam_backups_import', __( 'Could not save the uploaded piece. Check that the backups folder is writable.', 'dadsfam-backups' ) );
		}
		clearstatcache( true, $path );
		return (int) @filesize( $path );
	}

	/**
	 * Append an uploaded piece straight from its temporary file.
	 *
	 * Streaming avoids pulling the whole piece into memory, which matters once
	 * pieces are measured in tens of megabytes.
	 *
	 * @param string $upload_id Token.
	 * @param int    $offset    Byte position this piece belongs at.
	 * @param string $tmp_path  Path to the uploaded temporary file.
	 * @return int|WP_Error Bytes stored so far, or error.
	 */
	public function append_chunk_file( $upload_id, $offset, $tmp_path ) {
		$uid = $this->sanitize_uid( $upload_id );
		if ( '' === $uid ) {
			return new WP_Error( 'dadsfam_backups_import', __( 'Invalid upload reference.', 'dadsfam-backups' ) );
		}

		$path = $this->part_path( $uid );
		clearstatcache( true, $path );
		$have = file_exists( $path ) ? (int) @filesize( $path ) : 0;

		clearstatcache( true, $tmp_path );
		$len    = (int) @filesize( $tmp_path );
		$offset = max( 0, (int) $offset );

		// Already stored (a reply went missing, not the data).
		if ( $offset + $len <= $have && $have > 0 ) {
			return $have;
		}

		// A gap would corrupt the file - report the true size instead.
		if ( $offset > $have ) {
			return new WP_Error(
				'dadsfam_backups_import_offset',
				sprintf(
					/* translators: %d: number of bytes already stored */
					__( 'That piece does not follow on from what is already uploaded (%d bytes stored). Resuming from the right place.', 'dadsfam-backups' ),
					$have
				),
				array( 'have' => $have )
			);
		}

		$in = @fopen( $tmp_path, 'rb' );
		if ( ! $in ) {
			return new WP_Error( 'dadsfam_backups_import', __( 'Could not read the uploaded piece.', 'dadsfam-backups' ) );
		}
		$out = @fopen( $path, 0 === $offset ? 'wb' : 'ab' );
		if ( ! $out ) {
			fclose( $in );
			return new WP_Error( 'dadsfam_backups_import', __( 'Could not save the uploaded piece. Check that the backups folder is writable.', 'dadsfam-backups' ) );
		}

		while ( ! feof( $in ) ) {
			$buf = fread( $in, 1048576 );
			if ( false === $buf ) {
				break;
			}
			if ( '' !== $buf && false === fwrite( $out, $buf ) ) {
				fclose( $in );
				fclose( $out );
				return new WP_Error( 'dadsfam_backups_import', __( 'Could not save the uploaded piece. The disk may be full.', 'dadsfam-backups' ) );
			}
		}
		fclose( $in );
		fclose( $out );

		clearstatcache( true, $path );
		return (int) @filesize( $path );
	}

	/**
	 * How many bytes of an in-progress upload are already on the server.
	 *
	 * This is what lets an interrupted upload carry on instead of starting over.
	 *
	 * @param string $upload_id Token.
	 * @return int Bytes stored so far (0 if nothing).
	 */
	public function bytes_received( $upload_id ) {
		$uid = $this->sanitize_uid( $upload_id );
		if ( '' === $uid ) {
			return 0;
		}
		$path = $this->part_path( $uid );
		clearstatcache( true, $path );
		return file_exists( $path ) ? (int) @filesize( $path ) : 0;
	}

	/**
	 * Remove half-finished uploads that were abandoned days ago.
	 *
	 * Part files are deliberately kept so an upload can be resumed later, so
	 * they need a long stop rather than being cleared straight away.
	 *
	 * @param int $max_age_days Age in days beyond which a part file is dropped.
	 * @return int Number of files removed.
	 */
	public function purge_stale_parts( $max_age_days = 3 ) {
		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$cutoff  = time() - ( (int) $max_age_days * DAY_IN_SECONDS );
		$removed = 0;
		foreach ( (array) glob( $fs->tmp_dir() . '/import_*.part' ) as $file ) {
			if ( is_file( $file ) && (int) @filemtime( $file ) < $cutoff ) {
				if ( @unlink( $file ) ) {
					$removed++;
				}
			}
		}
		return $removed;
	}

	/**
	 * Validate the completed upload and move it into the backups library.
	 *
	 * @param string $upload_id Token.
	 * @return array|WP_Error Result info or error.
	 */
	/**
	 * Whether a file begins with one of the DadsFam encryption magic headers.
	 *
	 * Detected by content rather than by file extension, because people
	 * rename downloads and a .zip that is really encrypted should still be
	 * recognised — and a .enc that is really a plain zip should still import.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private function looks_encrypted( $path ) {
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		$head = (string) fread( $fh, 8 );
		fclose( $fh );

		foreach ( array( 'DFBPENC1', 'DFBPENC2', 'DFBPENC3' ) as $magic ) {
			if ( 0 === strncmp( $head, $magic, 8 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Unlock an uploaded backup in place when it is encrypted.
	 *
	 * Replaces the uploaded file with its decrypted contents so the rest of
	 * the import is unchanged. A plain zip passes straight through.
	 *
	 * @param string $part Absolute path to the assembled upload.
	 * @return true|WP_Error
	 */
	private function maybe_decrypt( $part ) {
		if ( ! $this->looks_encrypted( $part ) ) {
			return true;
		}

		$crypto = DadsFam_Backups_Offsite::instance()->crypto();
		if ( '' === $crypto ) {
			return new WP_Error(
				'dadsfam_backups_import',
				__( 'This is an encrypted backup, and the add-on that unlocks it is not active on this site. Activate DadsFam Backups PRO here, then upload it again.', 'dadsfam-backups' )
			);
		}

		$settings   = dadsfam_backups_offsite_settings();
		$passphrase = isset( $settings['encryption']['passphrase'] ) ? (string) $settings['encryption']['passphrase'] : '';
		if ( '' === $passphrase ) {
			return new WP_Error(
				'dadsfam_backups_import',
				__( 'This backup is encrypted, but no passphrase is set on this site. Enter the same passphrase used when the backup was made under Off-site → Encryption, then upload it again.', 'dadsfam-backups' )
			);
		}

		$plain = $part . '.dec';
		$res   = $crypto::decrypt_file( $part, $plain, $passphrase );
		if ( is_wp_error( $res ) ) {
			@unlink( $plain );
			return new WP_Error(
				'dadsfam_backups_import',
				sprintf(
					/* translators: %s: reason the backup could not be unlocked */
					__( 'That backup could not be unlocked: %s The passphrase on this site has to match the one used when the backup was made.', 'dadsfam-backups' ),
					$res->get_error_message()
				)
			);
		}

		if ( ! @rename( $plain, $part ) ) {
			if ( ! @copy( $plain, $part ) ) {
				@unlink( $plain );
				return new WP_Error( 'dadsfam_backups_import', __( 'The backup was unlocked but could not be saved. Check the folder permissions on your uploads directory.', 'dadsfam-backups' ) );
			}
			@unlink( $plain );
		}

		return true;
	}

	public function finalize( $upload_id ) {
		$uid  = $this->sanitize_uid( $upload_id );
		$part = $this->part_path( $uid );

		if ( '' === $uid || ! file_exists( $part ) ) {
			return new WP_Error( 'dadsfam_backups_import', __( 'The upload was not found or has expired. Please try again.', 'dadsfam-backups' ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			@unlink( $part );
			return new WP_Error( 'dadsfam_backups_import', __( 'ZipArchive is not available on this server, so backups cannot be imported here.', 'dadsfam-backups' ) );
		}

		// An encrypted off-site copy (.zip.enc) is not a readable zip until it
		// has been unlocked, so unlock it here rather than making somebody
		// find a command line. Same seam the cloud restore already uses.
		$decrypted = $this->maybe_decrypt( $part );
		if ( is_wp_error( $decrypted ) ) {
			@unlink( $part );
			return $decrypted;
		}

		// Must be a readable zip that carries the DadsFam identity file.
		$archiver = new DadsFam_Backups_Archiver();
		$meta_raw = $archiver->read_entry( $part, 'dadsfam-backup.json' );
		if ( false === $meta_raw ) {
			@unlink( $part );
			return new WP_Error( 'dadsfam_backups_import', __( 'This file is not a DadsFam backup (its identity file is missing). Please upload a .zip created by DadsFam Backups.', 'dadsfam-backups' ) );
		}
		$meta = json_decode( $meta_raw, true );
		if ( ! is_array( $meta ) || empty( $meta['components'] ) ) {
			@unlink( $part );
			return new WP_Error( 'dadsfam_backups_import', __( 'This backup looks corrupted or incomplete (its identity file could not be read).', 'dadsfam-backups' ) );
		}

		$fs    = DadsFam_Backups_Filesystem::instance();
		$newid = $fs->new_backup_id( 'imported' );
		$dest  = $fs->archive_path( $newid );

		if ( ! @rename( $part, $dest ) ) {
			if ( ! @copy( $part, $dest ) ) {
				@unlink( $part );
				return new WP_Error( 'dadsfam_backups_import', __( 'Could not move the imported backup into place. Check folder permissions.', 'dadsfam-backups' ) );
			}
			@unlink( $part );
		}

		$origin_site = isset( $meta['site_url'] ) ? $meta['site_url'] : '';
		$foreign     = '' !== $origin_site && untrailingslashit( $origin_site ) !== untrailingslashit( site_url() );

		// Build the sidecar that drives the Backups list. Keep original details
		// for display, but give it a fresh local ID and an "imported" type.
		$meta['id']          = $newid;
		$meta['type']        = 'imported';
		$meta['imported']    = time();
		$meta['origin_site'] = $origin_site;
		$meta['foreign']     = $foreign ? 1 : 0;
		$meta['size']        = (int) @filesize( $dest );
		$meta['exists']      = true;
		if ( empty( $meta['created'] ) ) {
			$meta['created'] = time();
		}
		$fs->save_meta( $meta );

		if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: 1: backup id, 2: size */
					__( 'Imported backup %1$s (%2$s).', 'dadsfam-backups' ),
					$newid,
					DadsFam_Backups_Filesystem::human_size( $meta['size'] )
				),
				'info'
			);
		}

		return array(
			'id'      => $newid,
			'size'    => DadsFam_Backups_Filesystem::human_size( $meta['size'] ),
			'foreign' => $foreign,
			'origin'  => $origin_site,
			'has_db'  => ! empty( $meta['components']['database'] ),
		);
	}

	/**
	 * Discard an in-progress / abandoned upload.
	 *
	 * @param string $upload_id Token.
	 */
	public function abort( $upload_id ) {
		$uid = $this->sanitize_uid( $upload_id );
		if ( '' === $uid ) {
			return;
		}
		$part = $this->part_path( $uid );
		if ( file_exists( $part ) ) {
			@unlink( $part );
		}
	}

	/**
	 * Scan common server folders for DadsFam backup .zip files that aren't
	 * listed yet (e.g. dropped in via cPanel File Manager / FTP, or copied
	 * from off-site) and adopt them so they can be restored or cloned. Files
	 * found outside the managed backup folder are copied in; files already
	 * inside are moved to a managed name. Non-DadsFam zips are ignored.
	 *
	 * @return array { found:int, names:array }
	 */
	public function scan_server() {
		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$backup_dir = untrailingslashit( $fs->dir() );

		// Folders people commonly drop files into.
		$dirs   = array( $backup_dir );
		$dirs[] = untrailingslashit( DadsFam_Backups_Paths::site_root() );
		$dirs[] = untrailingslashit( DadsFam_Backups_Paths::content_dir() );
		$dirs[] = untrailingslashit( DadsFam_Backups_Paths::uploads_dir() );
		$dirs = array_values( array_unique( array_filter( $dirs ) ) );

		// Archives we already track — skip these.
		$known = array();
		foreach ( $fs->list_backups() as $meta ) {
			if ( empty( $meta['id'] ) ) {
				continue;
			}
			$p = realpath( $fs->archive_path( $meta['id'] ) );
			if ( $p ) {
				$known[ $p ] = true;
			}
		}

		$archiver = new DadsFam_Backups_Archiver();
		$found    = array();

		foreach ( $dirs as $dir ) {
			foreach ( (array) glob( $dir . '/*.zip' ) as $zip ) {
				$real = realpath( $zip );
				if ( ! $real || is_dir( $real ) || isset( $known[ $real ] ) ) {
					continue;
				}

				// Must carry the DadsFam identity file to be a real backup.
				$meta_raw = $archiver->read_entry( $real, 'dadsfam-backup.json' );
				if ( false === $meta_raw ) {
					continue;
				}
				$meta = json_decode( $meta_raw, true );
				if ( ! is_array( $meta ) || empty( $meta['components'] ) ) {
					continue;
				}

				// Adopt it under a fresh managed id inside the backup folder.
				$newid         = $fs->new_backup_id( 'imported' );
				$dest          = $fs->archive_path( $newid );
				$in_backup_dir = ( dirname( $real ) === $backup_dir );
				$ok            = $in_backup_dir ? @rename( $real, $dest ) : @copy( $real, $dest );
				if ( ! $ok ) {
					continue;
				}

				$origin_site         = isset( $meta['site_url'] ) ? $meta['site_url'] : '';
				$meta['id']          = $newid;
				$meta['type']        = 'imported';
				$meta['imported']    = time();
				$meta['origin_site'] = $origin_site;
				$meta['foreign']     = ( '' !== $origin_site && untrailingslashit( $origin_site ) !== untrailingslashit( site_url() ) ) ? 1 : 0;
				$meta['size']        = (int) @filesize( $dest );
				$meta['exists']      = true;
				if ( empty( $meta['created'] ) ) {
					$mtime           = @filemtime( $dest );
					$meta['created'] = $mtime ? (int) $mtime : time();
				}
				$fs->save_meta( $meta );

				$p = realpath( $dest );
				if ( $p ) {
					$known[ $p ] = true;
				}
				$found[] = basename( $zip );

				if ( class_exists( 'DadsFam_Backups_Logger' ) ) {
					DadsFam_Backups_Logger::log(
						sprintf(
							/* translators: 1: filename, 2: new backup id */
							__( 'Adopted a backup found on the server: %1$s → %2$s.', 'dadsfam-backups' ),
							basename( $zip ),
							$newid
						),
						'info'
					);
				}
			}
		}

		return array(
			'found' => count( $found ),
			'names' => $found,
		);
	}
}

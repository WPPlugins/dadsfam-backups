<?php
/**
 * Look inside a backup, download one file, or put back just a file or folder.
 *
 * "I deleted one photo" should not mean restoring the whole site. This lists
 * a backup's files folder by folder, streams any single file to the browser,
 * and puts back a chosen file or folder — by default only the ones that are
 * missing, optionally replacing the current copies. Replaced files are kept in
 * an undo copy for 24 hours.
 *
 * The same files a full restore holds back are held back here (server
 * configuration, drop-ins, this plugin itself, wp-config.php and the backups
 * folder); they can still be downloaded.
 *
 * @package DadsFam_Backups
 * @since   1.15.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Browse backups and put back single files.
 */
class DadsFam_Backups_Browse {

	/**
	 * Option holding the put-back in progress.
	 */
	const JOB = 'dadsfam_backups_putback_job';

	/**
	 * Option describing the last put-back that can be undone.
	 */
	const UNDO = 'dadsfam_backups_putback_undo';

	/**
	 * Most entries listed per folder.
	 */
	const LIMIT = 2000;

	/**
	 * How long the undo stays available.
	 */
	const UNDO_TTL = DAY_IN_SECONDS;

	/**
	 * Tidy a path from the screen; false if it tries to climb out.
	 *
	 * @param string $path Path relative to the site root.
	 * @return string|false
	 */
	public static function clean_path( $path ) {
		$p = trim( str_replace( '\\', '/', (string) $path ), '/' );
		if ( preg_match( '#(^|/)\.\.(/|$)#', $p ) || preg_match( '/[\x00-\x1f]/', $p ) ) {
			return false;
		}
		return $p;
	}

	/**
	 * Open a backup read-only.
	 *
	 * @param string $id Backup ID.
	 * @return ZipArchive|WP_Error
	 */
	private static function open( $id ) {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$id   = $fs->sanitize_id( $id );
		$path = $fs->archive_path( $id );
		if ( '' === $id || ! is_file( $path ) ) {
			return new WP_Error( 'dadsfam_backups_not_found', __( 'No backup with that ID is stored on this site.', 'dadsfam-backups' ), array( 'status' => 404 ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'dadsfam_backups_nozip', __( 'PHP ZipArchive is not available on this server.', 'dadsfam-backups' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, defined( 'ZipArchive::RDONLY' ) ? ZipArchive::RDONLY : 0 ) ) {
			return new WP_Error( 'dadsfam_backups_open', __( 'That backup could not be opened. It may be damaged.', 'dadsfam-backups' ) );
		}
		return $zip;
	}

	/**
	 * What is in one folder of a backup.
	 *
	 * @param string $id   Backup ID.
	 * @param string $path Folder, relative to the site root ('' for the top).
	 * @return array|WP_Error
	 */
	public static function listing( $id, $path = '' ) {
		$path = self::clean_path( $path );
		if ( false === $path ) {
			return new WP_Error( 'dadsfam_backups_path', __( 'That is not a valid folder.', 'dadsfam-backups' ) );
		}
		$zip = self::open( $id );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}
		$prefix = 'files/' . ( '' === $path ? '' : $path . '/' );
		$plen   = strlen( $prefix );
		$dirs   = array();
		$files  = array();
		$found  = false;
		$has_db = false;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$st = $zip->statIndex( $i );
			if ( ! $st ) {
				continue;
			}
			$name = (string) $st['name'];
			if ( 'database/db.sql' === $name ) {
				$has_db = true;
			}
			if ( 0 !== strncmp( $name, $prefix, $plen ) ) {
				continue;
			}
			$found = true;
			$rest  = substr( $name, $plen );
			if ( '' === $rest ) {
				continue;
			}
			$slash = strpos( $rest, '/' );
			if ( false === $slash ) {
				$files[ $rest ] = array(
					'name'  => $rest,
					'bytes' => (int) $st['size'],
					'mtime' => (int) $st['mtime'],
				);
				continue;
			}
			$d = substr( $rest, 0, $slash );
			if ( ! isset( $dirs[ $d ] ) ) {
				$dirs[ $d ] = array(
					'name'  => $d,
					'files' => 0,
					'bytes' => 0,
				);
			}
			if ( '/' !== substr( $name, -1 ) ) {
				++$dirs[ $d ]['files'];
				$dirs[ $d ]['bytes'] += (int) $st['size'];
			}
		}
		$zip->close();
		if ( ! $found && '' !== $path ) {
			return new WP_Error( 'dadsfam_backups_path', __( 'That folder is not in this backup.', 'dadsfam-backups' ) );
		}
		uksort( $dirs, 'strnatcasecmp' );
		uksort( $files, 'strnatcasecmp' );
		$more  = count( $dirs ) + count( $files ) > self::LIMIT;
		$dirs  = array_slice( array_values( $dirs ), 0, self::LIMIT );
		$files = array_slice( array_values( $files ), 0, max( 0, self::LIMIT - count( $dirs ) ) );
		foreach ( $dirs as &$d ) {
			$d['size'] = DadsFam_Backups_Filesystem::human_size( $d['bytes'] );
		}
		unset( $d );
		foreach ( $files as &$f ) {
			$f['size'] = DadsFam_Backups_Filesystem::human_size( $f['bytes'] );
			$f['date'] = $f['mtime'] ? wp_date( get_option( 'date_format' ), $f['mtime'] ) : '';
		}
		unset( $f );
		return array(
			'id'     => DadsFam_Backups_Filesystem::instance()->sanitize_id( $id ),
			'path'   => $path,
			'dirs'   => $dirs,
			'files'  => $files,
			'more'   => $more,
			'has_db' => $has_db,
		);
	}

	/**
	 * Stream one file from a backup to the browser (admin-post handler).
	 */
	public static function download() {
		if ( ! current_user_can( apply_filters( 'dadsfam_backups_capability', 'manage_options' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'dadsfam-backups' ), 403 );
		}
		check_admin_referer( 'dadsfam_backups_file' );
		$id   = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked above; validated by clean_path() (file names can hold characters a text sanitiser strips).
		$path = self::clean_path( isset( $_GET['path'] ) ? wp_check_invalid_utf8( (string) wp_unslash( $_GET['path'] ) ) : '' );
		if ( false === $path || '' === $path ) {
			wp_die( esc_html__( 'That is not a valid file.', 'dadsfam-backups' ), 400 );
		}
		$zip = self::open( $id );
		if ( is_wp_error( $zip ) ) {
			wp_die( esc_html( $zip->get_error_message() ), 404 );
		}
		$st = $zip->statName( 'files/' . $path );
		$in = $st ? $zip->getStream( 'files/' . $path ) : false;
		if ( ! $in ) {
			$zip->close();
			wp_die( esc_html__( 'That file is not in this backup.', 'dadsfam-backups' ), 404 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( basename( $path ) ) . '"' );
		header( 'Content-Length: ' . (int) $st['size'] );
		header( 'X-Content-Type-Options: nosniff' );
		fpassthru( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming a file from the archive.
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream from the archive.
		$zip->close();
		exit;
	}

	/**
	 * Why a path must not be written by a put-back, or false if it may be.
	 *
	 * @param string $rel Path relative to the site root.
	 * @return string|false
	 */
	private static function held_back( $rel ) {
		if ( 'wp-config.php' === $rel ) {
			return __( 'site settings file — download it instead if you need it', 'dadsfam-backups' );
		}
		$bdir = DadsFam_Backups_Paths::normalize( DadsFam_Backups_Filesystem::instance()->dir() );
		$root = DadsFam_Backups_Paths::site_root();
		if ( 0 === strpos( $bdir, $root ) ) {
			$brel = trim( substr( $bdir, strlen( $root ) ), '/' );
			if ( '' !== $brel && ( $rel === $brel || 0 === strpos( $rel, $brel . '/' ) ) ) {
				return __( 'the backups folder', 'dadsfam-backups' );
			}
		}
		return DadsFam_Backups_Restore::instance()->risky_rel( $rel );
	}

	/**
	 * The put-back in progress, if any.
	 *
	 * @return array
	 */
	public static function job() {
		$job = get_option( self::JOB, array() );
		return is_array( $job ) ? $job : array();
	}

	/**
	 * The put-back that can still be undone, if any.
	 *
	 * @return array
	 */
	public static function undo_info() {
		$u = get_option( self::UNDO, array() );
		if ( ! is_array( $u ) || empty( $u['time'] ) ) {
			return array();
		}
		if ( time() - (int) $u['time'] > self::UNDO_TTL ) {
			self::drop_undo();
			return array();
		}
		return $u;
	}

	/**
	 * Start putting back a file or folder.
	 *
	 * @param string $id   Backup ID.
	 * @param string $path File or folder, relative to the site root.
	 * @param string $mode missing (only files that are not there) or replace.
	 * @return array|WP_Error State for the screen.
	 */
	public static function start( $id, $path, $mode ) {
		$path = self::clean_path( $path );
		if ( false === $path || '' === $path ) {
			return new WP_Error( 'dadsfam_backups_path', __( 'Choose a file or folder. To put back the whole site, use Restore.', 'dadsfam-backups' ) );
		}
		$busy = DadsFam_Backups_Transfer::busy();
		if ( $busy ) {
			return $busy;
		}
		if ( ! empty( self::job() ) ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'Files are already being put back. Wait for that to finish.', 'dadsfam-backups' ) );
		}
		$zip = self::open( $id );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}
		$exists = false !== $zip->locateName( 'files/' . $path );
		for ( $i = 0; ! $exists && $i < $zip->numFiles; $i++ ) {
			$exists = 0 === strpos( (string) $zip->getNameIndex( $i ), 'files/' . $path . '/' );
		}
		$total = $zip->numFiles;
		$zip->close();
		if ( ! $exists ) {
			return new WP_Error( 'dadsfam_backups_path', __( 'That file or folder is not in this backup.', 'dadsfam-backups' ) );
		}

		self::drop_undo(); // Only the latest put-back can be undone.
		$fs  = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$uid = gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 6, false ) );
		$job = array(
			'id'       => $fs->sanitize_id( $id ),
			'path'     => $path,
			'mode'     => 'replace' === $mode ? 'replace' : 'missing',
			'uid'      => $uid,
			'i'        => 0,
			'total'    => (int) $total,
			'restored' => 0,
			'existing' => 0,
			'replaced' => 0,
			'held'     => array(),
			'held_n'   => 0,
			'created'  => $fs->tmp_dir() . '/putback-' . $uid . '.created',
			'undo_zip' => $fs->tmp_dir() . '/putback-' . $uid . '-undo.zip',
			'started'  => time(),
		);
		update_option( self::JOB, $job, false );
		return self::state( $job );
	}

	/**
	 * Put back as many files as fit in this request.
	 *
	 * @return array State; done + summary when finished.
	 */
	public static function tick() {
		$job = self::job();
		if ( empty( $job['uid'] ) ) {
			return array(
				'done'    => true,
				'error'   => true,
				'message' => __( 'Nothing is being put back.', 'dadsfam-backups' ),
			);
		}
		$zip = self::open( $job['id'] );
		if ( is_wp_error( $zip ) ) {
			delete_option( self::JOB );
			return array(
				'done'    => true,
				'error'   => true,
				'message' => $zip->get_error_message(),
			);
		}
		$fs       = DadsFam_Backups_Filesystem::instance();
		$root     = trailingslashit( DadsFam_Backups_Paths::site_root() );
		$want     = 'files/' . $job['path'];
		$deadline = microtime( true ) + 10;
		$saves    = array();
		$stash    = $fs->tmp_dir() . '/putback-' . $job['uid'] . '-orig';
		$n        = $zip->numFiles;
		$i        = (int) $job['i'];

		while ( $i < $n && microtime( true ) < $deadline ) {
			$name = (string) $zip->getNameIndex( $i );
			++$i;
			if ( ( $name !== $want && 0 !== strpos( $name, $want . '/' ) ) || '/' === substr( $name, -1 ) ) {
				continue;
			}
			$rel = substr( $name, 6 );
			if ( false === self::clean_path( $rel ) ) {
				continue;
			}
			$why = self::held_back( $rel );
			if ( $why ) {
				++$job['held_n'];
				if ( count( $job['held'] ) < 20 ) {
					$job['held'][] = $rel . ' (' . $why . ')';
				}
				continue;
			}
			$dest   = $root . $rel;
			$exists = file_exists( $dest );
			if ( $exists && 'missing' === $job['mode'] ) {
				++$job['existing'];
				continue;
			}
			if ( $exists ) {
				// Keep the current copy for undo before replacing it.
				$keep = $stash . '/' . count( $saves ) . '.bin';
				wp_mkdir_p( $stash );
				if ( ! @copy( $dest, $keep ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure handled: the file is left alone.
					++$job['held_n'];
					continue;
				}
				$saves[] = array(
					'real'  => $keep,
					'local' => $rel,
				);
			}
			if ( ! self::extract_to( $zip, $name, $dest ) ) {
				++$job['held_n'];
				if ( count( $job['held'] ) < 20 ) {
					$job['held'][] = $rel . ' (' . __( 'could not be written', 'dadsfam-backups' ) . ')';
				}
				continue;
			}
			if ( $exists ) {
				++$job['replaced'];
			} else {
				file_put_contents( $job['created'], $rel . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- undo list in the plugin's own folder.
			}
			++$job['restored'];
		}
		$zip->close();

		if ( ! empty( $saves ) ) {
			$archiver = new DadsFam_Backups_Archiver();
			$archiver->add_files( $job['undo_zip'], $saves );
			foreach ( $saves as $s ) {
				wp_delete_file( $s['real'] );
			}
		}
		if ( is_dir( $stash ) ) {
			@rmdir( $stash ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty temporary folder.
		}
		$job['i'] = $i;

		if ( $i < $n ) {
			update_option( self::JOB, $job, false );
			return self::state( $job );
		}

		delete_option( self::JOB );
		if ( $job['restored'] > 0 ) {
			update_option(
				self::UNDO,
				array(
					'time'     => time(),
					'id'       => $job['id'],
					'path'     => $job['path'],
					'restored' => (int) $job['restored'],
					'replaced' => (int) $job['replaced'],
					'created'  => $job['created'],
					'undo_zip' => $job['undo_zip'],
				),
				false
			);
		}
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: number of files, 2: path, 3: backup id */
				__( 'Put back %1$s file(s) from %3$s: %2$s.', 'dadsfam-backups' ),
				number_format_i18n( (int) $job['restored'] ),
				$job['path'],
				$job['id']
			),
			'success'
		);
		return array(
			'done'     => true,
			'error'    => false,
			'progress' => 100,
			'restored' => (int) $job['restored'],
			'can_undo' => $job['restored'] > 0,
			'held'     => $job['held'],
			'message'  => self::summary( $job ),
		);
	}

	/**
	 * Write one entry to its place, via a temporary file so a half-written
	 * file never replaces a good one.
	 *
	 * @param ZipArchive $zip  Open backup.
	 * @param string     $name Entry.
	 * @param string     $dest Destination path.
	 * @return bool
	 */
	private static function extract_to( $zip, $name, $dest ) {
		if ( ! wp_mkdir_p( dirname( $dest ) ) ) {
			return false;
		}
		$in = $zip->getStream( $name );
		if ( ! $in ) {
			return false;
		}
		$tmp = $dest . '.dfb-' . strtolower( wp_generate_password( 6, false ) );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.rename_rename -- streaming a file into place.
		$out = @fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure handled below.
		if ( ! $out ) {
			fclose( $in );
			return false;
		}
		$ok = false !== stream_copy_to_stream( $in, $out );
		fclose( $in );
		$ok = fclose( $out ) && $ok;
		if ( ! $ok || ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure handled below.
			wp_delete_file( $tmp );
			return false;
		}
		// phpcs:enable
		return true;
	}

	/**
	 * Plain-English result.
	 *
	 * @param array $job Finished job.
	 * @return string
	 */
	private static function summary( array $job ) {
		$parts = array(
			sprintf(
				/* translators: %s: number of files */
				_n( '%s file put back.', '%s files put back.', (int) $job['restored'], 'dadsfam-backups' ),
				number_format_i18n( (int) $job['restored'] )
			),
		);
		if ( $job['existing'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of files */
				_n( '%s was already there and was left as it is.', '%s were already there and were left as they are.', (int) $job['existing'], 'dadsfam-backups' ),
				number_format_i18n( (int) $job['existing'] )
			);
		}
		if ( $job['held_n'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of files */
				_n( '%s was held back for safety (listed below).', '%s were held back for safety (listed below).', (int) $job['held_n'], 'dadsfam-backups' ),
				number_format_i18n( (int) $job['held_n'] )
			);
		}
		return implode( ' ', $parts );
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	public static function state( array $job ) {
		return array(
			'done'     => false,
			'error'    => false,
			'progress' => min( 99, (int) floor( (int) $job['i'] * 100 / max( 1, (int) $job['total'] ) ) ),
			'message'  => sprintf(
				/* translators: %s: number of files */
				__( 'Putting back files… %s so far', 'dadsfam-backups' ),
				number_format_i18n( (int) $job['restored'] )
			),
		);
	}

	/**
	 * Undo the last put-back: remove files it added and return replaced files
	 * to how they were.
	 *
	 * @return array|WP_Error
	 */
	public static function undo() {
		$u = self::undo_info();
		if ( empty( $u ) ) {
			return new WP_Error( 'dadsfam_backups_undo', __( 'There is nothing to undo (undo lasts 24 hours).', 'dadsfam-backups' ) );
		}
		if ( $u['replaced'] > 0 && ! is_file( $u['undo_zip'] ) ) {
			self::drop_undo();
			return new WP_Error( 'dadsfam_backups_undo', __( 'The copies needed to undo this have already been cleaned up, so it cannot be undone.', 'dadsfam-backups' ) );
		}
		$root    = trailingslashit( DadsFam_Backups_Paths::site_root() );
		$removed = 0;
		$back    = 0;
		if ( is_file( $u['created'] ) ) {
			$lines = file( $u['created'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
			foreach ( (array) $lines as $rel ) {
				$rel = self::clean_path( $rel );
				if ( $rel && is_file( $root . $rel ) ) {
					wp_delete_file( $root . $rel );
					++$removed;
				}
			}
		}
		if ( $u['replaced'] > 0 ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $u['undo_zip'], defined( 'ZipArchive::RDONLY' ) ? ZipArchive::RDONLY : 0 ) ) {
				for ( $i = 0; $i < $zip->numFiles; $i++ ) {
					$name = (string) $zip->getNameIndex( $i );
					$rel  = self::clean_path( $name );
					if ( $rel && '/' !== substr( $name, -1 ) && self::extract_to( $zip, $name, $root . $rel ) ) {
						++$back;
					}
				}
				$zip->close();
			}
		}
		self::drop_undo();
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: files removed, 2: files returned to how they were */
				__( 'Put-back undone: %1$s added file(s) removed, %2$s file(s) returned to how they were.', 'dadsfam-backups' ),
				number_format_i18n( $removed ),
				number_format_i18n( $back )
			),
			'info'
		);
		return array(
			'removed'  => $removed,
			'restored' => $back,
			'message'  => __( 'Undone. Those files are back to how they were before.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Forget the undo and delete its files.
	 */
	public static function drop_undo() {
		$u = get_option( self::UNDO, array() );
		if ( is_array( $u ) ) {
			foreach ( array( 'created', 'undo_zip' ) as $k ) {
				if ( ! empty( $u[ $k ] ) && is_file( $u[ $k ] ) ) {
					wp_delete_file( $u[ $k ] );
				}
			}
		}
		delete_option( self::UNDO );
	}
}

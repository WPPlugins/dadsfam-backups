<?php
/**
 * Turn UpdraftPlus backups into DadsFam backups.
 *
 * UpdraftPlus keeps each backup as a set of files in wp-content/updraft:
 * a gzipped database dump plus separate zips for plugins, themes, uploads and
 * everything else. This finds those sets and rebuilds one as a normal DadsFam
 * archive (files/… plus database/db.sql plus dadsfam-backup.json), then hands
 * it to the importer. From then on it is an ordinary backup: restore it here,
 * or move it to another site by link. The UpdraftPlus files are never changed
 * or deleted.
 *
 * The work runs in short, resumable steps, so a large set survives
 * time limits and closed tabs.
 *
 * @package DadsFam_Backups
 * @since   1.15.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Find and convert UpdraftPlus backup sets.
 */
class DadsFam_Backups_Updraft {

	/**
	 * Option holding the conversion in progress.
	 */
	const JOB = 'dadsfam_backups_updraft_job';

	/**
	 * UpdraftPlus file names: backup_<date>_<site>_<nonce>-<part><n>.<ext>.
	 */
	const PATTERN = '/^backup_(\d{4}-\d{2}-\d{2}-\d{4})_(.*)_([0-9a-f]{12})-(db|plugins|themes|uploads|mu-plugins|others|wpcore)(\d*)\.(gz|zip)$/';

	/**
	 * Order the parts are converted in.
	 */
	const ORDER = array( 'db', 'plugins', 'themes', 'mu-plugins', 'uploads', 'others', 'wpcore' );

	/**
	 * UpdraftPlus's folder.
	 *
	 * @return string
	 */
	public static function folder() {
		return trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . 'updraft';
	}

	/**
	 * Backup sets found, newest first.
	 *
	 * @return array List of array( nonce, created, created_label, parts, size, files ).
	 */
	public static function sets() {
		$dir = self::folder();
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$sets = array();
		foreach ( (array) glob( $dir . '/backup_*' ) as $path ) {
			$name = basename( (string) $path );
			if ( ! is_file( $path ) || ! preg_match( self::PATTERN, $name, $m ) ) {
				continue;
			}
			if ( 'db' === $m[4] && '' !== $m[5] ) {
				continue; // Extra databases: not part of the WordPress site itself.
			}
			$nonce = $m[3];
			if ( ! isset( $sets[ $nonce ] ) ) {
				$sets[ $nonce ] = array(
					'nonce'   => $nonce,
					'created' => self::stamp_time( $m[1], (int) @filemtime( $path ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a fallback only.
					'parts'   => array(),
					'bytes'   => 0,
					'files'   => array(),
				);
			}
			$sets[ $nonce ]['files'][]           = array(
				'name'   => $name,
				'entity' => $m[4],
				'n'      => '' === $m[5] ? 1 : (int) $m[5],
			);
			$sets[ $nonce ]['parts'][ $m[4] ]    = true;
			$sets[ $nonce ]['bytes']            += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a race reads as 0.
		}
		foreach ( $sets as &$set ) {
			usort(
				$set['files'],
				static function ( $a, $b ) {
					$oa = array_search( $a['entity'], self::ORDER, true );
					$ob = array_search( $b['entity'], self::ORDER, true );
					return $oa === $ob ? $a['n'] <=> $b['n'] : $oa <=> $ob;
				}
			);
			$set['size']          = DadsFam_Backups_Filesystem::human_size( $set['bytes'] );
			$set['created_label'] = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $set['created'] );
			$set['parts']         = array_values( array_intersect( self::ORDER, array_keys( $set['parts'] ) ) );
		}
		unset( $set );
		usort(
			$sets,
			static function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);
		return $sets;
	}

	/**
	 * Time from UpdraftPlus's "2026-09-20-0300" stamp (site time).
	 *
	 * @param string $stamp    Stamp.
	 * @param int    $fallback Timestamp to use if it cannot be read.
	 * @return int
	 */
	private static function stamp_time( $stamp, $fallback ) {
		$dt = DateTime::createFromFormat( 'Y-m-d-Hi', $stamp, wp_timezone() );
		return $dt ? $dt->getTimestamp() : ( $fallback > 0 ? $fallback : time() );
	}

	/**
	 * The conversion in progress, if any.
	 *
	 * @return array
	 */
	public static function job() {
		$job = get_option( self::JOB, array() );
		return is_array( $job ) ? $job : array();
	}

	/**
	 * UpdraftPlus sets that already have a DadsFam copy here, by set id. A set
	 * whose copy has been deleted can be converted again (1.15.3).
	 *
	 * @return array Set id => DadsFam backup id.
	 */
	public static function converted_sets() {
		$out = array();
		foreach ( DadsFam_Backups_Filesystem::instance()->list_backups() as $id => $meta ) {
			if ( ! empty( $meta['source_set'] ) && isset( $meta['converted_from'] ) && 'UpdraftPlus' === $meta['converted_from'] ) {
				$out[ (string) $meta['source_set'] ] = (string) $id;
			}
		}
		return $out;
	}

	/**
	 * Start converting a set.
	 *
	 * @param string $nonce The set's 12-character id.
	 * @return array|WP_Error State for the screen.
	 */
	public static function start( $nonce ) {
		$nonce = strtolower( preg_replace( '/[^0-9a-f]/i', '', (string) $nonce ) );
		$set   = null;
		foreach ( self::sets() as $s ) {
			if ( $s['nonce'] === $nonce ) {
				$set = $s;
				break;
			}
		}
		if ( ! $set ) {
			return new WP_Error( 'dadsfam_backups_updraft', __( 'That UpdraftPlus backup could not be found in wp-content/updraft.', 'dadsfam-backups' ) );
		}
		// A second copy of the same backup only uses up disk space (1.15.3).
		$converted = self::converted_sets();
		if ( isset( $converted[ $nonce ] ) ) {
			return new WP_Error( 'dadsfam_backups_updraft', __( 'This UpdraftPlus backup has already been converted: it is in Your backups. To convert it again, delete that copy first.', 'dadsfam-backups' ) );
		}
		$busy = DadsFam_Backups_Transfer::busy();
		if ( $busy ) {
			return $busy;
		}
		if ( ! empty( self::job() ) ) {
			return new WP_Error( 'dadsfam_backups_updraft', __( 'A conversion is already in progress. Carry on with it or cancel it first.', 'dadsfam-backups' ) );
		}
		if ( ! class_exists( 'ZipArchive' ) || ! function_exists( 'gzopen' ) ) {
			return new WP_Error( 'dadsfam_backups_updraft', __( 'This server is missing the PHP zip or zlib extension, which converting needs.', 'dadsfam-backups' ) );
		}

		$fs = DadsFam_Backups_Filesystem::instance();
		$fs->ensure_backup_dir();
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $fs->dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable on some hosts; false is handled.
		$db   = 0;
		foreach ( $set['files'] as $f ) {
			if ( 'db' === $f['entity'] ) {
				$db += (int) @filesize( self::folder() . '/' . $f['name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a race reads as 0.
			}
		}
		$need = (int) ( ( $set['bytes'] - $db ) * 1.1 + $db * 9 ) + 50 * MB_IN_BYTES;
		if ( false !== $free && (float) $free < $need ) {
			return new WP_Error(
				'dadsfam_backups_updraft',
				sprintf(
					/* translators: 1: space needed, 2: space free */
					__( 'Not enough room on the server to convert this backup (about %1$s needed, %2$s free).', 'dadsfam-backups' ),
					DadsFam_Backups_Filesystem::human_size( $need ),
					DadsFam_Backups_Filesystem::human_size( (int) $free )
				)
			);
		}

		$uid = 'updraft_' . $nonce . '_' . strtolower( wp_generate_password( 6, false ) );
		$job = array(
			'nonce'   => $nonce,
			'uid'     => $uid,
			'created' => (int) $set['created'],
			'files'   => $set['files'],
			'fi'      => 0,
			'ei'      => 0,
			'map'     => '',
			'sql'     => $fs->tmp_dir() . '/' . $uid . '.sql',
			'db_off'  => 0,
			'db_len'  => 0,
			'in_stmt' => false,
			'header'  => array(),
			'charset' => '',
			'added'   => 0,
			'skipped' => 0,
			'comp'    => array(),
			'stage'   => 'convert',
			'bytes'   => (int) $set['bytes'],
			'started' => time(),
		);
		wp_delete_file( DadsFam_Backups_Import::instance()->part_file( $uid ) );
		update_option( self::JOB, $job, false );
		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: date, 2: size */
				__( 'Converting the UpdraftPlus backup from %1$s (%2$s).', 'dadsfam-backups' ),
				$set['created_label'],
				$set['size']
			),
			'info'
		);
		return self::state( $job );
	}

	/**
	 * Do as much as fits in this request.
	 *
	 * @return array State for the screen; done + result when finished.
	 */
	public static function tick() {
		$job = self::job();
		if ( empty( $job['uid'] ) ) {
			return array(
				'done'    => true,
				'error'   => true,
				'message' => __( 'There is no conversion in progress.', 'dadsfam-backups' ),
			);
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- one conversion slice may need longer than the default; some hosts refuse, and the budget below still holds.
		}
		$wall     = (int) ini_get( 'max_execution_time' );
		$deadline = microtime( true ) + ( $wall > 0 ? max( 8, min( 20, (int) floor( $wall * 0.45 ) ) ) : 20 );

		try {
			while ( 'convert' === $job['stage'] && microtime( true ) < $deadline ) {
				if ( $job['fi'] >= count( $job['files'] ) ) {
					$job['stage'] = 'finish';
					break;
				}
				$file = $job['files'][ $job['fi'] ];
				$src  = self::folder() . '/' . $file['name'];
				if ( ! is_file( $src ) ) {
					throw new Exception( esc_html( sprintf( /* translators: %s: file name */ __( '%s has disappeared from wp-content/updraft.', 'dadsfam-backups' ), $file['name'] ) ) );
				}
				$finished = 'db' === $file['entity'] ? self::step_db( $job, $src, $deadline ) : self::step_zip( $job, $src, $file['entity'], $deadline );
				if ( $finished ) {
					++$job['fi'];
					$job['ei']  = 0;
					$job['map'] = '';
				}
				update_option( self::JOB, $job, false );
			}
			if ( 'finish' === $job['stage'] ) {
				return self::finish( $job );
			}
		} catch ( \Throwable $e ) {
			self::cancel();
			// Messages are escaped where they are thrown; the log and the screen
			// both show plain text, so turn entities back into characters here.
			$reason = wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
			DadsFam_Backups_Logger::log( __( 'UpdraftPlus conversion stopped: ', 'dadsfam-backups' ) . $reason, 'error' );
			return array(
				'done'    => true,
				'error'   => true,
				'message' => $reason . ' ' . __( 'Nothing was added, and the UpdraftPlus files are untouched.', 'dadsfam-backups' ),
			);
		}
		update_option( self::JOB, $job, false );
		return self::state( $job );
	}

	/**
	 * Decompress the database dump into db.sql, dropping UpdraftPlus's "#"
	 * comment lines (the restore reads plain SQL) and reading its header.
	 *
	 * @param array  $job      Job (by reference).
	 * @param string $src      db.gz path.
	 * @param float  $deadline microtime() to stop at.
	 * @return bool Whether the dump is finished.
	 */
	private static function step_db( array &$job, $src, $deadline ) {
		$gz = gzopen( $src, 'rb' );
		if ( ! $gz ) {
			throw new Exception( esc_html__( 'The UpdraftPlus database file could not be opened. It may be encrypted, which cannot be converted.', 'dadsfam-backups' ) );
		}
		if ( $job['db_off'] > 0 && 0 !== gzseek( $gz, (int) $job['db_off'] ) ) {
			gzclose( $gz );
			throw new Exception( esc_html__( 'The UpdraftPlus database file could not be read back to where the conversion stopped.', 'dadsfam-backups' ) );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming a large file in pieces.
		$out = fopen( $job['sql'], 'cb' );
		if ( ! $out ) {
			gzclose( $gz );
			throw new Exception( esc_html__( 'Could not write to the backups folder.', 'dadsfam-backups' ) );
		}
		// Drop anything written after the last saved point, then carry on.
		ftruncate( $out, (int) $job['db_len'] );
		fseek( $out, (int) $job['db_len'] );

		$header = empty( $job['header'] );
		$lines  = 0;
		while ( ! gzeof( $gz ) ) {
			$line = gzgets( $gz );
			if ( false === $line ) {
				break;
			}
			if ( ! $job['in_stmt'] ) {
				$t = ltrim( $line );
				if ( '' === trim( $line ) ) {
					continue;
				}
				if ( '#' === $t[0] ) {
					if ( $header ) {
						self::read_header_line( $job, $t );
					}
					continue;
				}
				$header = false;
				if ( '' === $job['charset'] && preg_match( '/SET NAMES\s+([a-zA-Z0-9_]+)/i', $t, $cm ) ) {
					$job['charset'] = $cm[1];
				}
			}
			if ( false === fwrite( $out, $line ) ) {
				fclose( $out );
				gzclose( $gz );
				throw new Exception( esc_html__( 'Could not write the database. The disk may be full.', 'dadsfam-backups' ) );
			}
			$job['in_stmt'] = ';' !== substr( rtrim( $line ), -1 );
			if ( 0 === ( ++$lines % 500 ) ) {
				$job['db_off'] = (int) gztell( $gz );
				$job['db_len'] = (int) ftell( $out );
				if ( microtime( true ) > $deadline ) {
					break;
				}
			}
		}
		$done          = gzeof( $gz );
		$job['db_off'] = (int) gztell( $gz );
		$job['db_len'] = (int) ftell( $out );
		fclose( $out );
		gzclose( $gz );
		// phpcs:enable

		if ( ! empty( $job['header']['multisite'] ) ) {
			throw new Exception( esc_html__( 'This is a multisite UpdraftPlus backup, which cannot be converted.', 'dadsfam-backups' ) );
		}
		if ( ! $done ) {
			return false;
		}

		$archiver = new DadsFam_Backups_Archiver();
		if ( ! $archiver->add_file( DadsFam_Backups_Import::instance()->part_file( $job['uid'] ), $job['sql'], 'database/db.sql' ) ) {
			throw new Exception( esc_html__( 'Could not add the database to the new backup.', 'dadsfam-backups' ) );
		}
		wp_delete_file( $job['sql'] );
		$job['comp']['database'] = true;
		return true;
	}

	/**
	 * Pick up the site details UpdraftPlus writes at the top of its dump.
	 *
	 * @param array  $job  Job (by reference).
	 * @param string $line A "# Key: value" line.
	 */
	private static function read_header_line( array &$job, $line ) {
		if ( ! preg_match( '/^#\s*([A-Za-z][A-Za-z ]+?):\s*(.*)$/', trim( $line ), $m ) ) {
			return;
		}
		$key = strtolower( $m[1] );
		$val = trim( $m[2] );
		$map = array(
			'backup of'         => 'site_url',
			'home url'          => 'home_url',
			'table prefix'      => 'table_prefix',
			'abspath'           => 'abspath',
			'wordpress version' => 'wp_version',
		);
		if ( isset( $map[ $key ] ) && ! isset( $job['header'][ $map[ $key ] ] ) ) {
			$job['header'][ $map[ $key ] ] = 'wp_version' === $map[ $key ] ? strtok( $val, ', ' ) : $val;
		}
		if ( 'site info' === $key && preg_match( '/^multisite=(\d)/', $val, $mm ) ) {
			$job['header']['multisite'] = (int) $mm[1];
		}
	}

	/**
	 * Where a part's entries belong in a DadsFam archive.
	 *
	 * @param string     $entity Part name.
	 * @param ZipArchive $zip    Open part.
	 * @return string Prefix to put in front of each entry.
	 */
	private static function prefix_for( $entity, $zip ) {
		$first = '';
		for ( $i = 0, $n = min( 50, $zip->numFiles ); $i < $n; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( '' !== $name && '/' !== substr( $name, -1 ) ) {
				$first = $name;
				break;
			}
		}
		if ( in_array( $entity, array( 'plugins', 'themes', 'uploads', 'mu-plugins' ), true ) ) {
			return 0 === strpos( $first, $entity . '/' ) ? 'files/wp-content/' : 'files/wp-content/' . $entity . '/';
		}
		if ( 'wpcore' === $entity ) {
			return 0 === strpos( $first, 'wpcore/' ) ? 'strip:wpcore/' : 'files/';
		}
		return 0 === strpos( $first, 'wp-content/' ) ? 'files/' : 'files/wp-content/';
	}

	/**
	 * Copy one UpdraftPlus zip's files into the new archive.
	 *
	 * @param array  $job      Job (by reference).
	 * @param string $src      Zip path.
	 * @param string $entity   Part name.
	 * @param float  $deadline microtime() to stop at.
	 * @return bool Whether this zip is finished.
	 */
	private static function step_zip( array &$job, $src, $entity, $deadline ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $src, defined( 'ZipArchive::RDONLY' ) ? ZipArchive::RDONLY : 0 ) ) {
			throw new Exception( esc_html( sprintf( /* translators: %s: file name */ __( '%s could not be opened. It may be damaged or encrypted.', 'dadsfam-backups' ), basename( $src ) ) ) );
		}
		if ( '' === $job['map'] ) {
			$job['map'] = self::prefix_for( $entity, $zip );
		}
		$fs      = DadsFam_Backups_Filesystem::instance();
		$stage   = $fs->tmp_dir() . '/' . $job['uid'] . '-files';
		$part    = DadsFam_Backups_Import::instance()->part_file( $job['uid'] );
		$batch   = array();
		$bytes   = 0;
		$n       = $zip->numFiles;
		$i       = (int) $job['ei'];
		$skip_to = array( 'files/wp-content/updraft/', 'files/wp-content/uploads/dadsfam-backups/' );
		wp_mkdir_p( $stage );

		while ( $i < $n ) {
			$name = (string) $zip->getNameIndex( $i );
			++$i;
			if ( '' === $name || '/' === substr( $name, -1 ) ) {
				continue;
			}
			$clean = str_replace( '\\', '/', $name );
			if ( 0 === strpos( $clean, '/' ) || preg_match( '#(^|/)\.\.(/|$)#', $clean ) || false !== strpos( $clean, ':' ) ) {
				++$job['skipped'];
				continue;
			}
			if ( 0 === strpos( $job['map'], 'strip:' ) ) {
				$strip = substr( $job['map'], 6 );
				$local = 'files/' . ( 0 === strpos( $clean, $strip ) ? substr( $clean, strlen( $strip ) ) : $clean );
			} else {
				$local = $job['map'] . $clean;
			}
			$blocked = false;
			foreach ( $skip_to as $s ) {
				if ( 0 === strpos( $local, $s ) ) {
					$blocked = true;
				}
			}
			if ( $blocked ) {
				continue;
			}
			$in = $zip->getStream( $name );
			if ( ! $in ) {
				++$job['skipped'];
				continue;
			}
			$tmp = $stage . '/' . count( $batch ) . '.bin';
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming one entry out of the zip.
			$out = fopen( $tmp, 'wb' );
			if ( ! $out ) {
				fclose( $in );
				$zip->close();
				throw new Exception( esc_html__( 'Could not write to the backups folder.', 'dadsfam-backups' ) );
			}
			$copied = stream_copy_to_stream( $in, $out );
			fclose( $in );
			fclose( $out );
			// phpcs:enable
			if ( false === $copied ) {
				++$job['skipped'];
				wp_delete_file( $tmp );
				continue;
			}
			$batch[] = array(
				'real'  => $tmp,
				'local' => $local,
			);
			$bytes  += (int) $copied;
			if ( count( $batch ) >= 250 || $bytes >= 64 * MB_IN_BYTES || microtime( true ) > $deadline ) {
				self::flush( $job, $part, $batch, $stage, $entity );
				$job['ei'] = $i;
				$batch     = array();
				$bytes     = 0;
				if ( microtime( true ) > $deadline ) {
					break;
				}
			}
		}
		if ( ! empty( $batch ) ) {
			self::flush( $job, $part, $batch, $stage, $entity );
		}
		$job['ei'] = $i;
		$zip->close();
		return $i >= $n;
	}

	/**
	 * Add a batch of extracted files to the new archive.
	 *
	 * @param array  $job    Job (by reference).
	 * @param string $part   New archive.
	 * @param array  $batch  Files: real, local.
	 * @param string $stage  Temporary folder.
	 * @param string $entity Part name.
	 */
	private static function flush( array &$job, $part, array $batch, $stage, $entity ) {
		$archiver = new DadsFam_Backups_Archiver();
		$result   = $archiver->add_files( $part, $batch );
		foreach ( $batch as $f ) {
			wp_delete_file( $f['real'] );
		}
		if ( empty( $result['ok'] ) ) {
			throw new Exception( esc_html__( 'Could not write the new backup. The disk may be full.', 'dadsfam-backups' ) );
		}
		$job['added']  += (int) $result['added'];
		$job['skipped'] += count( (array) $result['skipped'] );
		$components     = array(
			'plugins'    => 'plugins',
			'themes'     => 'themes',
			'uploads'    => 'uploads',
			'mu-plugins' => 'content',
			'others'     => 'content',
			'wpcore'     => 'core',
		);
		if ( isset( $components[ $entity ] ) && $result['added'] > 0 ) {
			$job['comp'][ $components[ $entity ] ] = true;
		}
		unset( $stage );
	}

	/**
	 * Write the identity file and hand the archive to the importer.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private static function finish( array $job ) {
		$h          = $job['header'];
		$components = array();
		foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			$components[ $c ] = ! empty( $job['comp'][ $c ] );
		}
		if ( ! in_array( true, $components, true ) ) {
			self::cancel();
			return array(
				'done'    => true,
				'error'   => true,
				'message' => __( 'Nothing usable was found in that UpdraftPlus backup.', 'dadsfam-backups' ),
			);
		}
		$meta = array(
			'id'             => $job['uid'],
			'created'        => (int) $job['created'],
			'completed'      => time(),
			'type'           => 'imported',
			'plugin'         => 'DadsFam Backups',
			'version'        => DADSFAM_BACKUPS_VERSION,
			'components'     => $components,
			'site_url'       => isset( $h['site_url'] ) ? esc_url_raw( $h['site_url'] ) : '',
			'home_url'       => isset( $h['home_url'] ) ? esc_url_raw( $h['home_url'] ) : ( isset( $h['site_url'] ) ? esc_url_raw( $h['site_url'] ) : '' ),
			'abspath'        => isset( $h['abspath'] ) ? (string) $h['abspath'] : '',
			'table_prefix'   => isset( $h['table_prefix'] ) ? preg_replace( '/[^A-Za-z0-9_]/', '', $h['table_prefix'] ) : '',
			'db_charset'     => '' !== $job['charset'] ? $job['charset'] : 'utf8mb4',
			'wp_version'     => isset( $h['wp_version'] ) ? (string) $h['wp_version'] : '',
			'php_version'    => '',
			'multisite'      => 0,
			'db_rows'        => 0,
			'file_count'     => (int) $job['added'],
			'converted_from' => 'UpdraftPlus',
			'source_set'     => $job['nonce'],
		);
		$archiver = new DadsFam_Backups_Archiver();
		$import   = DadsFam_Backups_Import::instance();
		if ( ! $archiver->add_string( $import->part_file( $job['uid'] ), 'dadsfam-backup.json', wp_json_encode( $meta ) ) ) {
			self::cancel();
			return array(
				'done'    => true,
				'error'   => true,
				'message' => __( 'Could not finish the new backup.', 'dadsfam-backups' ),
			);
		}
		$result = $import->finalize( $job['uid'] );
		self::cleanup( $job );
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
				/* translators: 1: backup id, 2: number of files, 3: number skipped */
				__( 'UpdraftPlus backup converted into %1$s (%2$s files, %3$s skipped).', 'dadsfam-backups' ),
				$result['id'],
				number_format_i18n( (int) $job['added'] ),
				number_format_i18n( (int) $job['skipped'] )
			),
			'success'
		);
		return array(
			'done'     => true,
			'error'    => false,
			'progress' => 100,
			'result'   => $result,
			'message'  => __( 'Converted. It is at the top of your backups list and restores like any other backup. The UpdraftPlus files have not been touched.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	public static function state( array $job ) {
		$count = max( 1, count( $job['files'] ) );
		$pct   = (int) floor( ( (int) $job['fi'] * 100 ) / $count );
		return array(
			'done'     => false,
			'error'    => false,
			'active'   => true,
			'nonce'    => $job['nonce'],
			'progress' => min( 99, max( 1, $pct ) ),
			'message'  => sprintf(
				/* translators: 1: part number, 2: number of parts, 3: files copied so far */
				__( 'Converting part %1$d of %2$d — %3$s files so far…', 'dadsfam-backups' ),
				min( $count, (int) $job['fi'] + 1 ),
				$count,
				number_format_i18n( (int) $job['added'] )
			),
		);
	}

	/**
	 * Remove this conversion's temporary files.
	 *
	 * @param array $job Job.
	 */
	private static function cleanup( array $job ) {
		if ( ! empty( $job['sql'] ) ) {
			wp_delete_file( $job['sql'] );
		}
		$stage = DadsFam_Backups_Filesystem::instance()->tmp_dir() . '/' . $job['uid'] . '-files';
		if ( is_dir( $stage ) ) {
			foreach ( (array) glob( $stage . '/*.bin' ) as $f ) {
				wp_delete_file( $f );
			}
			@rmdir( $stage ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty temporary folder.
		}
	}

	/**
	 * Stop a conversion and throw away the half-built archive.
	 */
	public static function cancel() {
		$job = self::job();
		if ( ! empty( $job['uid'] ) ) {
			self::cleanup( $job );
			DadsFam_Backups_Import::instance()->abort( $job['uid'] );
		}
		delete_option( self::JOB );
	}
}

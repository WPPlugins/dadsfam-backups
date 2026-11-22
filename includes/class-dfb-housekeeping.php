<?php
/**
 * Housekeeping — everything this plugin can leave behind on disk, in one place.
 *
 * A backup is built in a working folder and, when off-site is on, encrypted
 * into a staging copy before it leaves the server. Restores extract into a
 * staging folder. Imports and cloud restores arrive as .part files. All of
 * that is cleaned up on success — but a backup that was interrupted (the host
 * killed the process, a cron chain broke overnight, the tab was closed) leaves
 * its pieces behind, and until 1.13.0 the plugin only ever swept the
 * top level of the staging folder, once an hour, for things older than a day.
 *
 * The worst case was invisible: a backup that dies mid-archive leaves a
 * multi-gigabyte .zip with no sidecar. The history screen only lists archives
 * that have one, so that zip did not appear anywhere, was not counted in any
 * figure, and was never removed.
 *
 * This class knows every artefact, where it lives, and what "in use" means for
 * each. It never touches a real backup: a listed archive is off limits, and a
 * stray archive that still contains its own metadata is ADOPTED back into the
 * library rather than deleted.
 *
 * @package DadsFam_Backups
 * @since 1.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- This class exists to remove files this plugin created inside its own folder; the @ silences races where a worker removed a file first.

class DadsFam_Backups_Housekeeping {

	/** Automatic sweeps only touch things this old. A day is conservative. */
	const AUTO_MIN_AGE = DAY_IN_SECONDS;

	/**
	 * A person pressing the button is expressing intent, so the bar is lower —
	 * but not zero: a backup that started nine minutes ago is still writing.
	 */
	const MANUAL_MIN_AGE = 10 * MINUTE_IN_SECONDS;

	const THROTTLE_OPT = 'dadsfam_backups_offsite_sweep_time';

	/** The Dashboard reads the scan on every load; memoise it briefly. */
	const SCAN_TRANSIENT = 'dadsfam_backups_space_scan';
	const SCAN_TTL       = 2 * MINUTE_IN_SECONDS;

	// ─── What is on disk ─────────────────────────────────────────────────────

	/**
	 * Everything that could be cleaned, categorised, without deleting anything.
	 *
	 * @param bool $manual Use the manual age threshold.
	 * @return array{
	 *   items: array<int,array{path:string,name:string,bytes:int,age:int,kind:string,label:string,removable:bool,why:string}>,
	 *   removable_bytes:int, removable_count:int,
	 *   kept_bytes:int, kept_count:int,
	 *   recoverable:int
	 * }
	 */
	public static function scan( $manual = false, $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( self::SCAN_TRANSIENT . ( $manual ? '_m' : '_a' ) );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$scan = self::scan_disk( $manual );
		set_transient( self::SCAN_TRANSIENT . ( $manual ? '_m' : '_a' ), $scan, self::SCAN_TTL );
		return $scan;
	}

	/**
	 * Drop the memoised scan. Called after any clean-up and by anything that
	 * changes what is on disk (a backup finishing, a restore, an upload).
	 *
	 * @return void
	 */
	public static function forget_scan() {
		delete_transient( self::SCAN_TRANSIENT . '_m' );
		delete_transient( self::SCAN_TRANSIENT . '_a' );
	}

	/**
	 * The real walk. See scan().
	 *
	 * @param bool $manual Use the manual age threshold.
	 * @return array
	 */
	private static function scan_disk( $manual ) {
		$fs      = DadsFam_Backups_Filesystem::instance();
		$dir     = $fs->dir();
		$tmp     = $fs->tmp_dir();
		if ( $manual ) {
			$min_age = (int) apply_filters( 'dadsfam_backups_housekeeping_manual_age', self::MANUAL_MIN_AGE );
		} else {
			$min_age = (int) apply_filters( 'dadsfam_backups_offsite_tmp_max_age', self::AUTO_MIN_AGE );
		}
		$now     = time();
		$active  = self::active_ids();
		$items   = array();

		$add = static function ( $path, $kind, $label, $removable, $why ) use ( &$items, $now ) {
			$bytes   = 0;
			$mtime   = (int) @filemtime( $path );
			if ( is_dir( $path ) ) {
				$bytes = self::dir_size( $path );
				$mtime = max( $mtime, self::dir_newest( $path ) );
			} else {
				$bytes = (int) @filesize( $path );
			}
			$items[] = array(
				'path'      => $path,
				'name'      => basename( $path ),
				'bytes'     => $bytes,
				'age'       => $mtime > 0 ? max( 0, $now - $mtime ) : 0,
				'kind'      => $kind,
				'label'     => $label,
				'removable' => (bool) $removable,
				'why'       => (string) $why,
			);
		};

		$too_new = static function ( $path, $mtime_override = 0 ) use ( $now, $min_age ) {
			$mtime = $mtime_override > 0 ? $mtime_override : (int) @filemtime( $path );
			return $mtime > 0 && ( $now - $mtime ) < $min_age;
		};

		// ── Staging folder (_tmp), recursively ──────────────────────────────
		if ( is_dir( $tmp ) ) {
			// Restore staging directories.
			foreach ( (array) glob( $tmp . '/restore_*', GLOB_ONLYDIR ) as $rdir ) {
				$rid = substr( basename( $rdir ), 8 );
				if ( isset( $active['restore'][ $rid ] ) ) {
					$add( $rdir, 'restore', __( 'Restore in progress', 'dadsfam-backups' ), false, __( 'a restore is using it right now', 'dadsfam-backups' ) );
				} elseif ( $too_new( $rdir, self::dir_newest( $rdir ) ) ) {
					$add( $rdir, 'restore', __( 'Restore staging folder', 'dadsfam-backups' ), false, __( 'still being written to', 'dadsfam-backups' ) );
				} else {
					$add( $rdir, 'restore', __( 'Abandoned restore staging folder', 'dadsfam-backups' ), true, '' );
				}
			}

			// Loose files at the top level.
			foreach ( (array) glob( $tmp . '/*' ) as $path ) {
				if ( ! is_file( $path ) ) {
					continue;
				}
				$name = basename( $path );
				$kind = 'other';
				$id   = '';

				// Part of the furniture, never a leftover: the folder's own
				// guard file, and the lock that keeps a restore to one step at
				// a time (removing it mid-restore would let two steps run at once).
				if ( 'index.php' === $name || ( class_exists( 'DadsFam_Backups_Restore' ) && DadsFam_Backups_Restore::LOCK_FILE === $name ) ) {
					continue;
				}
				// A restore's own record belongs to it while it runs, and for
				// the hour afterwards in which the browser may still ask how it ended.
				if ( class_exists( 'DadsFam_Backups_Restore' ) && DadsFam_Backups_Restore::STATE_FILE === $name
					&& ( DadsFam_Backups_Restore::instance()->is_running() || ( $now - (int) @filemtime( $path ) ) < HOUR_IN_SECONDS ) ) {
					continue;
				}

				if ( preg_match( '/^(.+)\.(sql|manifest)$/', $name, $m ) ) {
					$kind = 'working';
					$id   = $m[1];
				} elseif ( '.enc' === substr( $name, -4 ) ) {
					$kind = 'staging';
					$id   = preg_replace( '/\.zip\.enc$|\.enc$/', '', $name );
				} elseif ( preg_match( '/^import_.+\.part$/', $name ) ) {
					$kind = 'import';
				} elseif ( '.part' === substr( $name, -5 ) ) {
					$kind = 'download';
				}

				if ( 'working' === $kind && '' !== $active['backup'] && 0 === strpos( $id, $active['backup'] ) ) {
					$add( $path, $kind, __( 'Backup in progress', 'dadsfam-backups' ), false, __( 'the running backup is using it', 'dadsfam-backups' ) );
					continue;
				}
				if ( 'staging' === $kind ) {
					$queued = false;
					foreach ( array_keys( $active['queue'] ) as $qid ) {
						if ( '' !== $qid && 0 === strpos( $name, $qid ) ) {
							$queued = true;
							break;
						}
					}
					if ( $queued ) {
						$add( $path, $kind, __( 'Off-site upload in progress', 'dadsfam-backups' ), false, __( 'still queued to upload', 'dadsfam-backups' ) );
						continue;
					}
				}
				if ( $too_new( $path ) ) {
					$add( $path, $kind, self::kind_label( $kind ), false, __( 'still being written to', 'dadsfam-backups' ) );
					continue;
				}
				$add( $path, $kind, self::kind_label( $kind, true ), true, '' );
			}

			// Anything nested that is not a restore folder (unexpected, but a
			// crashed extraction can leave one) — report the folder as a unit.
			foreach ( (array) glob( $tmp . '/*', GLOB_ONLYDIR ) as $sub ) {
				if ( 0 === strpos( basename( $sub ), 'restore_' ) ) {
					continue;
				}
				if ( $too_new( $sub, self::dir_newest( $sub ) ) ) {
					$add( $sub, 'other', __( 'Working folder', 'dadsfam-backups' ), false, __( 'still being written to', 'dadsfam-backups' ) );
				} else {
					$add( $sub, 'other', __( 'Leftover working folder', 'dadsfam-backups' ), true, '' );
				}
			}
		}

		// ── The backup folder itself: .part downloads and orphaned archives ──
		if ( is_dir( $dir ) ) {
			foreach ( (array) glob( $dir . '/*.part' ) as $path ) {
				if ( isset( $active['cloud_restore'] ) && $active['cloud_restore'] && 0 === strpos( basename( $path ), (string) $active['cloud_restore'] ) ) {
					$add( $path, 'download', __( 'Cloud download in progress', 'dadsfam-backups' ), false, __( 'a cloud restore is downloading it', 'dadsfam-backups' ) );
				} elseif ( $too_new( $path ) ) {
					$add( $path, 'download', __( 'Partial download', 'dadsfam-backups' ), false, __( 'still being written to', 'dadsfam-backups' ) );
				} else {
					$add( $path, 'download', __( 'Abandoned partial download', 'dadsfam-backups' ), true, '' );
				}
			}

			$known = self::known_ids( $fs );
			foreach ( (array) glob( $dir . '/*.zip' ) as $path ) {
				$id = $fs->sanitize_id( basename( $path, '.zip' ) );
				if ( isset( $known[ $id ] ) ) {
					continue; // A real, listed backup. Never ours to touch.
				}
				if ( '' !== $active['backup'] && $id === $active['backup'] ) {
					$add( $path, 'archive', __( 'Backup in progress', 'dadsfam-backups' ), false, __( 'the running backup is writing it', 'dadsfam-backups' ) );
					continue;
				}
				if ( $too_new( $path ) ) {
					$add( $path, 'archive', __( 'Archive being written', 'dadsfam-backups' ), false, __( 'still being written to', 'dadsfam-backups' ) );
					continue;
				}
				// No sidecar, not running, not new. Either an interrupted
				// backup (worthless) or a complete one whose sidecar went
				// missing (worth keeping). The archive knows which: a finished
				// backup carries its own metadata inside.
				if ( self::archive_has_meta( $path ) ) {
					$add( $path, 'recover', __( 'Complete backup missing from the list', 'dadsfam-backups' ), true, __( 'will be added back to your backups, not deleted', 'dadsfam-backups' ) );
				} else {
					$add( $path, 'archive', __( 'Interrupted backup (unusable)', 'dadsfam-backups' ), true, '' );
				}
			}
		}

		$removable_bytes = 0;
		$removable_count = 0;
		$kept_bytes      = 0;
		$kept_count      = 0;
		$recoverable     = 0;
		foreach ( $items as $it ) {
			if ( 'recover' === $it['kind'] ) {
				++$recoverable;
				continue;
			}
			if ( $it['removable'] ) {
				$removable_bytes += $it['bytes'];
				++$removable_count;
			} else {
				$kept_bytes += $it['bytes'];
				++$kept_count;
			}
		}

		return array(
			'items'           => $items,
			'removable_bytes' => $removable_bytes,
			'removable_count' => $removable_count,
			'kept_bytes'      => $kept_bytes,
			'kept_count'      => $kept_count,
			'recoverable'     => $recoverable,
			'min_age'         => $min_age,
		);
	}

	// ─── Doing it ────────────────────────────────────────────────────────────

	/**
	 * Remove what the scan says is removable, adopt what is recoverable, and
	 * report exactly what happened.
	 *
	 * @param bool $manual True when a person pressed the button: bypasses the
	 *                     hourly throttle and uses the shorter age threshold.
	 * @return array{
	 *   ran:bool, removed:int, bytes:int, recovered:int,
	 *   details:array<int,array{label:string,name:string,bytes:int}>,
	 *   kept:array<int,array{label:string,name:string,bytes:int,why:string}>,
	 *   remaining:array{files:int,bytes:int}
	 * }
	 */
	public static function clean( $manual = false ) {
		if ( ! class_exists( 'DadsFam_Backups_Filesystem' ) ) {
			return self::report( false );
		}
		if ( ! $manual ) {
			$last = (int) get_option( self::THROTTLE_OPT, 0 );
			if ( ( time() - $last ) < HOUR_IN_SECONDS ) {
				return self::report( false );
			}
		}
		update_option( self::THROTTLE_OPT, time(), false );

		$fs   = DadsFam_Backups_Filesystem::instance();
		$scan = self::scan( $manual, true );

		$removed   = 0;
		$bytes     = 0;
		$recovered = 0;
		$details   = array();
		$kept      = array();

		foreach ( $scan['items'] as $it ) {
			if ( 'recover' === $it['kind'] ) {
				if ( self::adopt_archive( $fs, $it['path'] ) ) {
					++$recovered;
					$details[] = array(
						'label' => __( 'Added back to your backups', 'dadsfam-backups' ),
						'name'  => $it['name'],
						'bytes' => 0,
					);
				}
				continue;
			}
			if ( ! $it['removable'] ) {
				$kept[] = array(
					'label' => $it['label'],
					'name'  => $it['name'],
					'bytes' => $it['bytes'],
					'why'   => $it['why'],
				);
				continue;
			}
			$ok = is_dir( $it['path'] ) ? self::rrmdir( $it['path'] ) : (bool) @unlink( $it['path'] );
			if ( $ok ) {
				++$removed;
				$bytes    += $it['bytes'];
				$details[] = array(
					'label' => $it['label'],
					'name'  => $it['name'],
					'bytes' => $it['bytes'],
				);
			}
		}

		if ( ( $removed > 0 || $recovered > 0 ) && class_exists( 'DadsFam_Backups_Logger' ) ) {
			DadsFam_Backups_Logger::log(
				sprintf(
					/* translators: 1: file count, 2: human size, 3: recovered count */
					__( 'Housekeeping: removed %1$d leftover file(s), freeing %2$s; recovered %3$d archive(s).', 'dadsfam-backups' ),
					$removed,
					DadsFam_Backups_Filesystem::human_size( $bytes ),
					$recovered
				),
				'info'
			);
		}

		self::forget_scan();
		$after = self::usage();

		return array(
			'ran'       => true,
			'removed'   => $removed,
			'bytes'     => $bytes,
			'recovered' => $recovered,
			'details'   => $details,
			'kept'      => $kept,
			'remaining' => $after,
		);
	}

	/**
	 * Size and count of everything in the staging folder plus any .part or
	 * orphan archive in the backup folder — i.e. the space housekeeping is
	 * responsible for. Listed backups are not counted here.
	 *
	 * @return array{files:int,bytes:int}
	 */
	public static function usage() {
		$scan  = self::scan( true );
		$files = 0;
		$bytes = 0;
		foreach ( $scan['items'] as $it ) {
			if ( 'recover' === $it['kind'] ) {
				continue;
			}
			++$files;
			$bytes += $it['bytes'];
		}
		return array(
			'files' => $files,
			'bytes' => $bytes,
		);
	}

	// ─── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * Which work is in flight right now, by id.
	 *
	 * @return array{backup:string,queue:array<string,bool>,restore:array<string,bool>,cloud_restore:string}
	 */
	private static function active_ids() {
		$out = array(
			'backup'        => '',
			'queue'         => array(),
			'restore'       => array(),
			'cloud_restore' => '',
		);
		$job = get_option( DADSFAM_BACKUPS_OPT_JOB, false );
		if ( is_array( $job ) && ! empty( $job['id'] ) ) {
			$out['backup'] = (string) $job['id'];
		}
		if ( class_exists( 'DadsFam_Backups_Offsite' ) ) {
			foreach ( (array) DadsFam_Backups_Offsite::instance()->queue() as $qid => $qdata ) {
				$out['queue'][ (string) $qid ] = true;
			}
		}
		if ( class_exists( 'DadsFam_Backups_Restore' ) && defined( 'DadsFam_Backups_Restore::OPTION' ) ) {
			$rjob = DadsFam_Backups_Restore::instance()->get_job();
			if ( is_array( $rjob ) && ! empty( $rjob['id'] ) ) {
				$out['restore'][ (string) $rjob['id'] ] = true;
			}
		}
		if ( class_exists( 'DadsFam_Backups_Cloud_Restore' ) && defined( 'DadsFam_Backups_Cloud_Restore::STATE_OPTION' ) ) {
			$state = get_option( DadsFam_Backups_Cloud_Restore::STATE_OPTION, array() );
			if ( is_array( $state ) && ! empty( $state['id'] ) && empty( $state['done'] ) ) {
				$out['cloud_restore'] = (string) $state['id'];
			}
		}
		return $out;
	}

	/**
	 * Ids the plugin considers real backups: the index plus every sidecar.
	 *
	 * @param DadsFam_Backups_Filesystem $fs Filesystem.
	 * @return array<string,bool>
	 */
	private static function known_ids( $fs ) {
		$known = array();
		$index = get_option( DADSFAM_BACKUPS_OPT_INDEX, array() );
		foreach ( is_array( $index ) ? array_keys( $index ) : array() as $id ) {
			$known[ (string) $id ] = true;
		}
		foreach ( (array) glob( $fs->dir() . '/*.json' ) as $json ) {
			$known[ $fs->sanitize_id( basename( $json, '.json' ) ) ] = true;
		}
		return $known;
	}

	/**
	 * Does this archive carry its own metadata (i.e. was it finished)?
	 *
	 * @param string $path Archive path.
	 * @return bool
	 */
	private static function archive_has_meta( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return false;
		}
		// A plain open reads only the central directory at the tail of the
		// file, which is all this question needs. CHECKCONS would walk every
		// local header — seconds of I/O on a multi-gigabyte archive, and this
		// runs from the Dashboard. A truncated archive has no central
		// directory, so open() fails on it anyway.
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			return false;
		}
		$has = ( false !== $zip->locateName( 'dadsfam-backup.json' ) );
		$zip->close();
		return $has;
	}

	/**
	 * Put a complete-but-unlisted archive back into the library by rebuilding
	 * its sidecar from the metadata inside it.
	 *
	 * @param DadsFam_Backups_Filesystem $fs   Filesystem.
	 * @param string                     $path Archive path.
	 * @return bool
	 */
	private static function adopt_archive( $fs, $path ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return false;
		}
		$raw = $zip->getFromName( 'dadsfam-backup.json' );
		$zip->close();
		$meta = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $meta ) ) {
			return false;
		}
		$id             = $fs->sanitize_id( basename( $path, '.zip' ) );
		$meta['id']     = $id;
		$meta['size']   = (int) @filesize( $path );
		$meta['exists'] = true;
		if ( empty( $meta['created'] ) ) {
			$meta['created'] = (int) @filemtime( $path );
		}
		$meta['recovered'] = time();
		$fs->save_meta( $meta );
		return true;
	}

	/**
	 * Plain label for a kind of leftover.
	 */
	private static function kind_label( $kind, $abandoned = false ) {
		switch ( $kind ) {
			case 'working':
				return $abandoned ? __( 'Leftover backup working file', 'dadsfam-backups' ) : __( 'Backup working file', 'dadsfam-backups' );
			case 'staging':
				return $abandoned ? __( 'Leftover off-site staging copy', 'dadsfam-backups' ) : __( 'Off-site staging copy', 'dadsfam-backups' );
			case 'import':
				return $abandoned ? __( 'Abandoned import upload', 'dadsfam-backups' ) : __( 'Import upload', 'dadsfam-backups' );
			case 'download':
				return $abandoned ? __( 'Abandoned partial download', 'dadsfam-backups' ) : __( 'Partial download', 'dadsfam-backups' );
			default:
				return $abandoned ? __( 'Leftover temporary file', 'dadsfam-backups' ) : __( 'Temporary file', 'dadsfam-backups' );
		}
	}

	private static function dir_size( $dir ) {
		$bytes = 0;
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					$bytes += (int) $f->getSize();
				}
			}
		} catch ( Exception $e ) {
			return $bytes;
		}
		return $bytes;
	}

	private static function dir_newest( $dir ) {
		$newest = (int) @filemtime( $dir );
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$newest = max( $newest, (int) $f->getMTime() );
			}
		} catch ( Exception $e ) {
			return $newest;
		}
		return $newest;
	}

	private static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return false;
		}
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				if ( $f->isDir() ) {
					@rmdir( $f->getPathname() );
				} else {
					@unlink( $f->getPathname() );
				}
			}
		} catch ( Exception $e ) {
			return false;
		}
		return (bool) @rmdir( $dir );
	}

	private static function report( $ran ) {
		return array(
			'ran'       => $ran,
			'removed'   => 0,
			'bytes'     => 0,
			'recovered' => 0,
			'details'   => array(),
			'kept'      => array(),
			'remaining' => array(
				'files' => 0,
				'bytes' => 0,
			),
		);
	}
}

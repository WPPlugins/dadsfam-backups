<?php
/**
 * Append-only zip writer (2.0.0).
 *
 * The classic builder (PHP ZipArchive) has to rewrite the whole archive every
 * time it is closed, so a backup made in fifty steps copies its own growing
 * file fifty times: a 700 MB backup costs well over 10 GB of disk writes and
 * briefly needs twice its own size in free space. This writer only ever adds
 * to the end of the file. Every byte is written once, a step can stop after
 * any file, and a step that is killed part-way is simply cut back to the last
 * point that was saved.
 *
 * What comes out is an ordinary zip (ZIP64 when it has to be), read by
 * ZipArchive, unzip, 7-Zip and every earlier version of this plugin.
 *
 * @package DadsFam_Backups
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DadsFam_Backups_Stream_Zip
 */
class DadsFam_Backups_Stream_Zip {

	/**
	 * Files up to this size are read in one go; bigger ones are streamed.
	 */
	const SMALL = 2097152;

	/**
	 * Read size while streaming a big file.
	 */
	const CHUNK = 1048576;

	/**
	 * Sizes from here up are written with ZIP64 fields.
	 */
	const BIG = 0xFFF00000;

	/**
	 * Archive handle.
	 *
	 * @var resource|null
	 */
	private $fh = null;

	/**
	 * Central-directory sidecar handle.
	 *
	 * @var resource|null
	 */
	private $cd = null;

	/**
	 * Sidecar path.
	 *
	 * @var string
	 */
	private $cd_path = '';

	/**
	 * Bytes in the archive so far.
	 *
	 * @var int
	 */
	private $pos = 0;

	/**
	 * Bytes in the sidecar so far.
	 *
	 * @var int
	 */
	private $cd_len = 0;

	/**
	 * Entries written so far.
	 *
	 * @var int
	 */
	private $count = 0;

	/**
	 * Deflate level.
	 *
	 * @var int
	 */
	private $level = 6;

	/**
	 * Extensions stored without compression (flipped list), or null when unset.
	 *
	 * @var array|null
	 */
	private $store = null;

	/**
	 * Why open() failed: '', 'busy', 'short' or 'io'.
	 *
	 * @var string
	 */
	private $why = '';

	/**
	 * Can this server use the append-only writer?
	 *
	 * @return bool
	 */
	public static function available() {
		return PHP_INT_SIZE >= 8
			&& function_exists( 'deflate_init' )
			&& function_exists( 'deflate_add' )
			&& function_exists( 'gzdeflate' )
			&& function_exists( 'hash_init' )
			&& in_array( 'crc32b', hash_algos(), true );
	}

	/**
	 * Where the sidecar for a backup lives.
	 *
	 * Named so the tidy-up that already protects a running backup's working
	 * files (and clears abandoned ones) treats it the same way.
	 *
	 * @param string $tmp_dir Working folder.
	 * @param string $id      Backup ID.
	 * @return string
	 */
	public static function sidecar_path( $tmp_dir, $id ) {
		return rtrim( $tmp_dir, '/\\' ) . '/' . $id . '.cd.manifest';
	}

	/**
	 * Open (or carry on) an archive at a saved point.
	 *
	 * Anything past the saved lengths was written by a step that never got to
	 * save, so it is cut off before more is added.
	 *
	 * @param string $archive Archive path.
	 * @param string $cd_path Sidecar path.
	 * @param array  $state   Saved point: len, cd_len, n.
	 * @return bool
	 */
	public function open( $archive, $cd_path, $state ) {
		$this->why    = '';
		$this->pos    = isset( $state['len'] ) ? max( 0, (int) $state['len'] ) : 0;
		$this->cd_len = isset( $state['cd_len'] ) ? max( 0, (int) $state['cd_len'] ) : 0;
		$this->count  = isset( $state['n'] ) ? max( 0, (int) $state['n'] ) : 0;
		$this->level  = max( 1, min( 9, (int) apply_filters( 'dadsfam_backups_zip_level', 6 ) ) );

		$this->cd_path = $cd_path;
		$this->fh      = @fopen( $archive, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- streamed, seekable write of a backup archive; WP_Filesystem only handles whole files in memory.
		if ( ! $this->fh ) {
			$this->why = 'io';
			return false;
		}

		// One writer at a time, whatever else is going on. Where the disk cannot
		// lock at all, the step lock in the database is still in charge.
		$would_block = 0;
		if ( ! flock( $this->fh, LOCK_EX | LOCK_NB, $would_block ) && $would_block ) {
			$this->close();
			$this->why = 'busy';
			return false;
		}

		$this->cd = @fopen( $cd_path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- streamed write of the archive's index beside it; WP_Filesystem only handles whole files in memory.
		if ( ! $this->cd ) {
			$this->close();
			$this->why = 'io';
			return false;
		}

		clearstatcache( true, $archive );
		clearstatcache( true, $cd_path );
		$have    = fstat( $this->fh );
		$have_cd = fstat( $this->cd );
		if ( ! $have || ! $have_cd || (int) $have['size'] < $this->pos || (int) $have_cd['size'] < $this->cd_len ) {
			// Less on disk than was saved: something removed part of the backup.
			$this->close();
			$this->why = 'short';
			return false;
		}

		if ( ! ftruncate( $this->fh, $this->pos ) || ! ftruncate( $this->cd, $this->cd_len ) ) {
			$this->close();
			$this->why = 'io';
			return false;
		}
		fseek( $this->fh, $this->pos );
		fseek( $this->cd, $this->cd_len );
		return true;
	}

	/**
	 * Why the last open() failed.
	 *
	 * @return string '', 'busy', 'short' or 'io'.
	 */
	public function why() {
		return $this->why;
	}

	/**
	 * The point reached so far. Only safe to save after commit().
	 *
	 * @return array
	 */
	public function state() {
		return array(
			'len'    => $this->pos,
			'cd_len' => $this->cd_len,
			'n'      => $this->count,
		);
	}

	/**
	 * Push everything written so far to disk and return the point to save.
	 *
	 * @return array
	 */
	public function commit() {
		if ( $this->fh ) {
			fflush( $this->fh );
		}
		if ( $this->cd ) {
			fflush( $this->cd );
		}
		return $this->state();
	}

	/**
	 * Close the handles (the archive is left as it is).
	 */
	public function close() {
		if ( $this->fh ) {
			fflush( $this->fh );
			flock( $this->fh, LOCK_UN );
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the streamed handle opened in open().
			$this->fh = null;
		}
		if ( $this->cd ) {
			fflush( $this->cd );
			fclose( $this->cd ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the streamed handle opened in open().
			$this->cd = null;
		}
	}

	/**
	 * Add one file from disk.
	 *
	 * @param string        $real      Absolute path on disk.
	 * @param string        $local     Path inside the archive.
	 * @param callable|null $keepalive Called every few seconds on a long file; return false to stop.
	 * @return int 1 added, 0 skipped (could not be read), -1 stopped by $keepalive.
	 * @throws RuntimeException When the archive itself cannot be written.
	 */
	public function add_path( $real, $local, $keepalive = null ) {
		if ( ! $this->fh || ! is_file( $real ) || ! is_readable( $real ) ) {
			return 0;
		}
		$size = @filesize( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that vanishes mid-backup is skipped, not a warning.
		if ( false === $size ) {
			return 0;
		}
		$size  = (int) $size;
		$mtime = (int) @filemtime( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		$perms = (int) @fileperms( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		$in    = @fopen( $real, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- chunked read of a site file into the backup; WP_Filesystem would load it whole.
		if ( ! $in ) {
			return 0;
		}
		$local  = $this->clean_name( $local );
		$method = $this->method_for( $local );
		$mode   = ( $perms & 0777 ) | 0100000;

		if ( $size <= self::SMALL ) {
			$data = stream_get_contents( $in );
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read handle opened above.
			if ( false === $data ) {
				return 0;
			}
			$this->write_whole( $local, $data, $method, $mtime, $mode );
			return 1;
		}

		$result = $this->write_stream( $in, $local, $method, $mtime, $mode, $size >= self::BIG, $keepalive );
		if ( -2 === $result ) {
			// The file grew past 4 GB while it was being read: once more, with room for it.
			rewind( $in );
			$result = $this->write_stream( $in, $local, $method, $mtime, $mode, true, $keepalive );
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read handle opened above.
		return ( $result < 0 ) ? -1 : 1;
	}

	/**
	 * Add a string as a file.
	 *
	 * @param string $local Path inside the archive.
	 * @param string $data  Contents.
	 * @return bool
	 * @throws RuntimeException When the archive itself cannot be written.
	 */
	public function add_data( $local, $data ) {
		if ( ! $this->fh ) {
			return false;
		}
		$this->write_whole( $this->clean_name( $local ), (string) $data, 8, time(), 0100644 );
		return true;
	}

	/**
	 * Write the index and the end records: after this the file is a zip.
	 *
	 * @return bool
	 * @throws RuntimeException When the archive itself cannot be written.
	 */
	public function finish() {
		if ( ! $this->fh || ! $this->cd ) {
			return false;
		}
		fflush( $this->cd );
		$cd_offset = $this->pos;
		$cd_size   = $this->cd_len;

		rewind( $this->cd );
		$left = $cd_size;
		while ( $left > 0 ) {
			$buf = fread( $this->cd, (int) min( self::CHUNK, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- copies the archive's index into it in chunks.
			if ( false === $buf || '' === $buf ) {
				throw new RuntimeException( esc_html__( 'The backup’s index could not be read back from the working folder.', 'dadsfam-backups' ) );
			}
			$this->put( $buf );
			$left -= strlen( $buf );
		}

		$need64 = ( $this->count >= 0xFFFF || $cd_size >= 0xFFFFFFFF || $cd_offset >= 0xFFFFFFFF );
		if ( $need64 ) {
			$end64 = $this->pos;
			$this->put( "PK\x06\x06" . pack( 'PvvVVPPPP', 44, 0x032D, 45, 0, 0, $this->count, $this->count, $cd_size, $cd_offset ) );
			$this->put( "PK\x06\x07" . pack( 'VPV', 0, $end64, 1 ) );
		}
		$n16 = (int) min( 0xFFFF, $this->count );
		$this->put(
			"PK\x05\x06" . pack(
				'vvvvVVv',
				0,
				0,
				$n16,
				$n16,
				(int) min( 0xFFFFFFFF, $cd_size ),
				(int) min( 0xFFFFFFFF, $cd_offset ),
				0
			)
		);

		// The index file is left where it is: if this request dies before the
		// backup records that it got here, the step is simply run again from
		// the last saved point. The engine removes it once the backup is filed.
		$this->close();
		return true;
	}

	// -----------------------------------------------------------------
	// Internals.
	// -----------------------------------------------------------------

	/**
	 * Write to the archive, all of it or not at all.
	 *
	 * @param string $bytes What to write.
	 * @throws RuntimeException When the disk will not take it.
	 */
	private function put( $bytes ) {
		$len  = strlen( $bytes );
		$done = 0;
		while ( $done < $len ) {
			$n = fwrite( $this->fh, 0 === $done ? $bytes : substr( $bytes, $done ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streamed write of a backup archive; WP_Filesystem only handles whole files in memory.
			if ( false === $n || 0 === $n ) {
				throw new RuntimeException( esc_html__( 'Could not write to the backup archive — the disk may be full or the backups folder is not writable.', 'dadsfam-backups' ) );
			}
			$done += $n;
		}
		$this->pos += $len;
	}

	/**
	 * Record an entry in the index.
	 *
	 * @param string $name   Entry name.
	 * @param int    $flags  General-purpose flags.
	 * @param int    $method 0 stored, 8 deflated.
	 * @param array  $stamp  DOS time and date.
	 * @param int    $crc    CRC-32.
	 * @param int    $csize  Compressed size.
	 * @param int    $usize  Original size.
	 * @param int    $offset Where its local header starts.
	 * @param int    $mode   Unix file mode.
	 * @param bool   $zip64  Whether the local header was written with ZIP64 sizes.
	 * @throws RuntimeException When the index cannot be written.
	 */
	private function index( $name, $flags, $method, $stamp, $crc, $csize, $usize, $offset, $mode, $zip64 ) {
		$extra = '';
		$big   = ( $zip64 || $usize >= 0xFFFFFFFF || $csize >= 0xFFFFFFFF );
		if ( $big ) {
			$extra .= pack( 'PP', $usize, $csize );
		}
		$far = ( $offset >= 0xFFFFFFFF );
		if ( $far ) {
			$extra .= pack( 'P', $offset );
		}
		if ( '' !== $extra ) {
			$extra = pack( 'vv', 0x0001, strlen( $extra ) ) . $extra;
		}
		$need = ( $big || $far ) ? 45 : 20;
		$rec  = "PK\x01\x02" . pack(
			'vvvvvvVVVvvvvvVV',
			0x0300 | $need,
			$need,
			$flags,
			$method,
			$stamp[0],
			$stamp[1],
			$crc,
			$big ? 0xFFFFFFFF : $csize,
			$big ? 0xFFFFFFFF : $usize,
			strlen( $name ),
			strlen( $extra ),
			0,
			0,
			0,
			( $mode & 0xFFFF ) << 16,
			$far ? 0xFFFFFFFF : $offset
		) . $name . $extra;

		$len = strlen( $rec );
		$n   = fwrite( $this->cd, $rec ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streamed write of the archive's index; WP_Filesystem only handles whole files in memory.
		if ( $n !== $len ) {
			throw new RuntimeException( esc_html__( 'Could not write to the backup archive — the disk may be full or the backups folder is not writable.', 'dadsfam-backups' ) );
		}
		$this->cd_len += $len;
		++$this->count;
	}

	/**
	 * Local header for an entry.
	 *
	 * @param string $name   Entry name.
	 * @param int    $flags  General-purpose flags.
	 * @param int    $method 0 stored, 8 deflated.
	 * @param array  $stamp  DOS time and date.
	 * @param int    $crc    CRC-32.
	 * @param int    $csize  Compressed size.
	 * @param int    $usize  Original size.
	 * @param bool   $zip64  Write the sizes as ZIP64.
	 * @return string
	 */
	private function local_header( $name, $flags, $method, $stamp, $crc, $csize, $usize, $zip64 ) {
		$extra = $zip64 ? pack( 'vvPP', 0x0001, 16, $usize, $csize ) : '';
		return "PK\x03\x04" . pack(
			'vvvvvVVVvv',
			$zip64 ? 45 : 20,
			$flags,
			$method,
			$stamp[0],
			$stamp[1],
			$crc,
			$zip64 ? 0xFFFFFFFF : $csize,
			$zip64 ? 0xFFFFFFFF : $usize,
			strlen( $name ),
			strlen( $extra )
		) . $name . $extra;
	}

	/**
	 * Write a small entry in one go.
	 *
	 * @param string $name   Entry name.
	 * @param string $data   Contents.
	 * @param int    $method Preferred method.
	 * @param int    $mtime  Modified time.
	 * @param int    $mode   Unix file mode.
	 * @throws RuntimeException When the archive cannot be written.
	 */
	private function write_whole( $name, $data, $method, $mtime, $mode ) {
		$usize = strlen( $data );
		$crc   = crc32( $data );
		$body  = $data;
		if ( 8 === $method && $usize > 0 ) {
			$packed = gzdeflate( $data, $this->level );
			if ( false !== $packed && strlen( $packed ) < $usize ) {
				$body = $packed;
			} else {
				$method = 0;
			}
		} else {
			$method = 0;
		}
		$flags  = $this->flags_for( $name );
		$stamp  = $this->dos_stamp( $mtime );
		$offset = $this->pos;
		$this->put( $this->local_header( $name, $flags, $method, $stamp, $crc, strlen( $body ), $usize, false ) . $body );
		$this->index( $name, $flags, $method, $stamp, $crc, strlen( $body ), $usize, $offset, $mode, false );
	}

	/**
	 * Stream a big entry: header first, data in chunks, then the header is
	 * filled in with what was actually written.
	 *
	 * @param resource      $in        Open read handle, at the start.
	 * @param string        $name      Entry name.
	 * @param int           $method    Preferred method.
	 * @param int           $mtime     Modified time.
	 * @param int           $mode      Unix file mode.
	 * @param bool          $zip64     Write the sizes as ZIP64.
	 * @param callable|null $keepalive Called every few seconds; false stops the entry.
	 * @return int 1 written, -1 stopped, -2 needs ZIP64 after all.
	 * @throws RuntimeException When the archive cannot be written.
	 */
	private function write_stream( $in, $name, $method, $mtime, $mode, $zip64, $keepalive ) {
		$first = fread( $in, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- chunked read of a site file into the backup.
		if ( false === $first ) {
			$first = '';
		}
		// No point squeezing what is already squeezed: try a sample first.
		if ( 8 === $method && strlen( $first ) > 65536 ) {
			$sample = gzdeflate( substr( $first, 0, 65536 ), 1 );
			if ( false === $sample || strlen( $sample ) > 63570 ) {
				$method = 0;
			}
		}

		$flags = $this->flags_for( $name );
		$stamp = $this->dos_stamp( $mtime );
		$start = $this->pos;
		$this->put( $this->local_header( $name, $flags, $method, $stamp, 0, 0, 0, $zip64 ) );

		$crc_ctx = hash_init( 'crc32b' );
		$zctx    = ( 8 === $method ) ? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => $this->level ) ) : null;
		if ( 8 === $method && ! $zctx ) {
			$method = 0; // Cannot happen where available() is true; store rather than fail.
			$this->rewind_to( $start );
			$this->put( $this->local_header( $name, $flags, 0, $stamp, 0, 0, 0, $zip64 ) );
		}

		$usize = 0;
		$csize = 0;
		$beat  = microtime( true );
		$buf   = $first;
		while ( '' !== $buf && false !== $buf ) {
			hash_update( $crc_ctx, $buf );
			$usize += strlen( $buf );
			$out    = ( 8 === $method ) ? deflate_add( $zctx, $buf, ZLIB_NO_FLUSH ) : $buf;
			if ( false === $out ) {
				throw new RuntimeException( esc_html__( 'A file could not be compressed into the backup.', 'dadsfam-backups' ) );
			}
			if ( '' !== $out ) {
				$this->put( $out );
				$csize += strlen( $out );
			}
			if ( $keepalive && microtime( true ) - $beat >= 3.0 ) {
				$beat = microtime( true );
				if ( false === call_user_func( $keepalive ) ) {
					$this->rewind_to( $start );
					return -1;
				}
			}
			$buf = fread( $in, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- chunked read of a site file into the backup.
		}
		if ( 8 === $method ) {
			$out = deflate_add( $zctx, '', ZLIB_FINISH );
			if ( false === $out ) {
				throw new RuntimeException( esc_html__( 'A file could not be compressed into the backup.', 'dadsfam-backups' ) );
			}
			$this->put( $out );
			$csize += strlen( $out );
		}

		if ( ! $zip64 && ( $usize >= 0xFFFFFFFF || $csize >= 0xFFFFFFFF ) ) {
			$this->rewind_to( $start );
			return -2;
		}

		$sum = unpack( 'N', hash_final( $crc_ctx, true ) );
		$crc = (int) $sum[1];
		$end = $this->pos;

		// Fill in the header now the real numbers are known.
		fseek( $this->fh, $start + 14 );
		$patch = $zip64 ? pack( 'VVV', $crc, 0xFFFFFFFF, 0xFFFFFFFF ) : pack( 'VVV', $crc, $csize, $usize );
		$this->patch( $patch );
		if ( $zip64 ) {
			fseek( $this->fh, $start + 30 + strlen( $name ) + 4 );
			$this->patch( pack( 'PP', $usize, $csize ) );
		}
		fseek( $this->fh, $end );
		$this->pos = $end;

		$this->index( $name, $flags, $method, $stamp, $crc, $csize, $usize, $start, $mode, $zip64 );
		return 1;
	}

	/**
	 * Overwrite bytes in place (the length of the archive does not change).
	 *
	 * @param string $bytes Bytes to write at the current position.
	 * @throws RuntimeException When the archive cannot be written.
	 */
	private function patch( $bytes ) {
		$n = fwrite( $this->fh, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- fills in a zip header in place; WP_Filesystem cannot seek.
		if ( strlen( $bytes ) !== $n ) {
			throw new RuntimeException( esc_html__( 'Could not write to the backup archive — the disk may be full or the backups folder is not writable.', 'dadsfam-backups' ) );
		}
	}

	/**
	 * Drop a half-written entry.
	 *
	 * @param int $offset Where the entry began.
	 * @throws RuntimeException When the archive cannot be cut back.
	 */
	private function rewind_to( $offset ) {
		fflush( $this->fh );
		if ( ! ftruncate( $this->fh, $offset ) ) {
			throw new RuntimeException( esc_html__( 'Could not write to the backup archive — the disk may be full or the backups folder is not writable.', 'dadsfam-backups' ) );
		}
		fseek( $this->fh, $offset );
		$this->pos = $offset;
	}

	/**
	 * Entry names always use forward slashes and never start with one.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private function clean_name( $name ) {
		$name = ltrim( str_replace( '\\', '/', (string) $name ), '/' );
		if ( strlen( $name ) > 0xFFFF ) {
			$name = substr( $name, 0, 0xFFFF );
		}
		return $name;
	}

	/**
	 * Mark a name as UTF-8 when it is, so every unzipper reads it the same way.
	 *
	 * @param string $name Entry name.
	 * @return int
	 */
	private function flags_for( $name ) {
		if ( preg_match( '/[^\x20-\x7E]/', $name ) && 1 === preg_match( '//u', $name ) ) {
			return 0x0800;
		}
		return 0;
	}

	/**
	 * Store what is already compressed; deflate the rest.
	 *
	 * @param string $name Entry name.
	 * @return int 0 or 8.
	 */
	private function method_for( $name ) {
		if ( null === $this->store ) {
			$this->store = array();
			/** This filter is documented in includes/class-dfb-archiver.php */
			if ( apply_filters( 'dadsfam_backups_store_compressed', true ) ) {
				$this->store = array_flip( array_map( 'strtolower', DadsFam_Backups_Archiver::stored_extensions() ) );
			}
		}
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		return ( '' !== $ext && isset( $this->store[ $ext ] ) ) ? 0 : 8;
	}

	/**
	 * DOS time and date for a Unix timestamp.
	 *
	 * @param int $time Unix timestamp.
	 * @return array Time word, date word.
	 */
	private function dos_stamp( $time ) {
		$d    = getdate( $time > 0 ? $time : time() );
		$year = (int) $d['year'];
		if ( $year < 1980 ) {
			return array( 0, 0x0021 );
		}
		if ( $year > 2107 ) {
			$year = 2107;
		}
		return array(
			( (int) $d['hours'] << 11 ) | ( (int) $d['minutes'] << 5 ) | ( (int) $d['seconds'] >> 1 ),
			( ( $year - 1980 ) << 9 ) | ( (int) $d['mon'] << 5 ) | (int) $d['mday'],
		);
	}
}

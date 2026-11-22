<?php
/**
 * Filesystem helpers: secure backup directory, path resolution,
 * exclusion matching and the on-disk backup index.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Direct file I/O is required to stream backup archives that can be multiple GB (WP_Filesystem loads whole files into memory); the @ silences best-effort temp cleanup where a missing file is not an error.

class DadsFam_Backups_Filesystem {

	/**
	 * The reconciled list of backups, remembered briefly (see list_backups()).
	 *
	 * @var array|null
	 */
	private $list_cache = null;

	/**
	 * When that list was built.
	 *
	 * @var float
	 */
	private $list_time = 0.0;

	/**
	 * Singleton instance.
	 *
	 * @var DadsFam_Backups_Filesystem
	 */
	private static $instance = null;

	/**
	 * Absolute path to the backup directory (no trailing slash).
	 *
	 * @var string
	 */
	private $dir = '';

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Filesystem
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Backups live in their own folder inside the uploads directory,
		// named after the plugin slug.
		$this->dir = DadsFam_Backups_Paths::uploads_dir() . 'dadsfam-backups';
	}

	/**
	 * Backup directory path.
	 *
	 * @return string
	 */
	public function dir() {
		return $this->dir;
	}

	/**
	 * Temp working directory (for restores / staging).
	 *
	 * @return string
	 */
	public function tmp_dir() {
		return $this->dir . '/_tmp';
	}

	/**
	 * Create and protect the backup directory.
	 *
	 * @return bool True on success.
	 */
	public function ensure_backup_dir() {
		if ( ! wp_mkdir_p( $this->dir ) ) {
			return false;
		}
		wp_mkdir_p( $this->tmp_dir() );

		// Deny web access (Apache).
		$htaccess = $this->dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules  = "# DadsFam Backups - deny all direct web access\n";
			$rules .= "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n";
			@file_put_contents( $htaccess, $rules );
		}

		// Silence directory listing, in the working folder too.
		foreach ( array( $this->dir, $this->tmp_dir() ) as $folder ) {
			$index = $folder . '/index.php';
			if ( ! file_exists( $index ) ) {
				@file_put_contents( $index, "<?php // Silence is golden." );
			}
		}

		// Web.config for IIS/NGINX-fronted Windows hosts.
		$webconfig = $this->dir . '/web.config';
		if ( ! file_exists( $webconfig ) ) {
			$wc  = "<configuration>\n  <system.webServer>\n";
			$wc .= "    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n";
			$wc .= "  </system.webServer>\n</configuration>\n";
			@file_put_contents( $webconfig, $wc );
		}

		return true;
	}

	/**
	 * Generate a unique backup ID.
	 *
	 * @param string $type manual|scheduled.
	 * @return string
	 */
	public function new_backup_id( $type = 'manual' ) {
		$stamp = gmdate( 'Ymd_His' );
		$rand  = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 8 );
		return 'dfb_' . $stamp . '_' . $rand;
	}

	/**
	 * Path to a backup archive given its ID.
	 *
	 * @param string $id Backup ID.
	 * @return string
	 */
	public function archive_path( $id ) {
		return $this->dir . '/' . $this->sanitize_id( $id ) . '.zip';
	}

	/**
	 * Sanitise a backup ID to prevent path traversal.
	 *
	 * @param string $id Raw ID.
	 * @return string
	 */
	public function sanitize_id( $id ) {
		return preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $id );
	}

	/**
	 * Parse the user-defined exclusion list into patterns.
	 *
	 * @return array
	 */
	public function exclusion_patterns() {
		$settings = dadsfam_backups_get_settings();
		$raw      = isset( $settings['exclusions'] ) ? $settings['exclusions'] : '';
		$lines    = preg_split( '/\r\n|\r|\n/', (string) $raw );
		$out      = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' !== $line && 0 !== strpos( $line, '#' ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Whether a path (relative to ABSPATH) should be excluded.
	 *
	 * @param string $relative Forward-slash relative path.
	 * @return bool
	 */
	public function is_excluded( $relative ) {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );

		// Always exclude our own backup directory.
		$self_rel = DadsFam_Backups_Paths::relative_to_root( $this->dir );
		$self_rel = ( '' !== $self_rel ) ? trailingslashit( $self_rel ) : '';
		if ( '' !== $self_rel && ( $relative === rtrim( $self_rel, '/' ) || 0 === strpos( $relative, $self_rel ) ) ) {
			return true;
		}

		foreach ( $this->exclusion_patterns() as $pattern ) {
			$pattern = str_replace( '\\', '/', $pattern );
			$base    = basename( $relative );
			if ( fnmatch( $pattern, $relative ) || fnmatch( $pattern, $base ) ) {
				return true;
			}
			// Directory-style match: pattern matches any path segment.
			if ( false === strpos( $pattern, '/' ) && false === strpos( $pattern, '*' ) ) {
				$segments = explode( '/', $relative );
				if ( in_array( $pattern, $segments, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Human-readable byte size.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	public static function human_size( $bytes ) {
		$bytes = (float) $bytes;
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;
		while ( $bytes >= 1024 && $i < count( $units ) - 1 ) {
			$bytes /= 1024;
			$i++;
		}
		return round( $bytes, 2 ) . ' ' . $units[ $i ];
	}

	/**
	 * Save a backup's metadata sidecar (JSON) and refresh the index.
	 *
	 * @param array $meta Backup metadata.
	 */
	public function save_meta( $meta ) {
		$id   = $this->sanitize_id( $meta['id'] );
		$file = $this->dir . '/' . $id . '.json';
		@file_put_contents( $file, wp_json_encode( $meta ) );

		$index = get_option( DADSFAM_BACKUPS_OPT_INDEX, array() );
		if ( ! is_array( $index ) ) {
			$index = array();
		}
		$index[ $id ] = $meta;
		update_option( DADSFAM_BACKUPS_OPT_INDEX, $index, false );
		$this->forget_list();
	}

	/**
	 * Return all backups, newest first. Rebuilds the index from disk if needed.
	 *
	 * Safety copies (taken just before a restore) are left out unless asked
	 * for: they are not backups of the site in their own right, and nothing
	 * that counts, rotates or uploads backups should see them (1.14.0).
	 *
	 * @param bool $include_safety Include safety copies.
	 * @return array
	 */
	public function list_backups( $include_safety = false ) {
		// 2.0.0: one screen asks for this list a dozen times, and every ask
		// used to walk the backups folder and read every backup's details
		// again. The answer is now kept for two seconds and dropped the moment
		// a backup is added, changed or removed.
		if ( null !== $this->list_cache && ( microtime( true ) - $this->list_time ) < 2.0 ) {
			return $include_safety ? $this->list_cache : $this->without_safety( $this->list_cache );
		}

		$index = get_option( DADSFAM_BACKUPS_OPT_INDEX, array() );
		if ( ! is_array( $index ) ) {
			$index = array();
		}

		// Reconcile with disk: drop entries whose archive is gone, add orphans.
		$reconciled = array();
		foreach ( $index as $id => $meta ) {
			$archive = $this->archive_path( $id );
			if ( file_exists( $archive ) ) {
				$meta['size']      = filesize( $archive );
				$meta['exists']    = true;
				$reconciled[ $id ] = $this->with_sidecar_flags( $id, (array) $meta );
			}
		}

		// Pick up any .json sidecars not in the index (e.g. after a migration).
		foreach ( (array) glob( $this->dir . '/*.json' ) as $json ) {
			$id = $this->sanitize_id( basename( $json, '.json' ) );
			if ( isset( $reconciled[ $id ] ) ) {
				continue;
			}
			if ( ! file_exists( $this->archive_path( $id ) ) ) {
				continue;
			}
			$meta = json_decode( (string) file_get_contents( $json ), true );
			if ( is_array( $meta ) ) {
				$meta['size']      = filesize( $this->archive_path( $id ) );
				$meta['exists']    = true;
				$reconciled[ $id ] = $meta;
			}
		}

		update_option( DADSFAM_BACKUPS_OPT_INDEX, $reconciled, false );

		uasort(
			$reconciled,
			function ( $a, $b ) {
				$at = isset( $a['created'] ) ? (int) $a['created'] : 0;
				$bt = isset( $b['created'] ) ? (int) $b['created'] : 0;
				return $bt <=> $at;
			}
		);
		$this->list_cache = $reconciled;
		$this->list_time  = microtime( true );

		return $include_safety ? $reconciled : $this->without_safety( $reconciled );
	}

	/**
	 * A list of backups without the safety copies made before a restore.
	 *
	 * @since 2.0.0
	 *
	 * @param array $backups Backups keyed by id.
	 * @return array
	 */
	private function without_safety( $backups ) {
		return array_filter(
			$backups,
			static function ( $m ) {
				return ! ( isset( $m['type'] ) && 'safety' === $m['type'] );
			}
		);
	}

	/**
	 * Drop the remembered list of backups (something was added, changed or removed).
	 *
	 * @since 2.0.0
	 */
	public function forget_list() {
		$this->list_cache = null;
	}

	/**
	 * A backup's sidecar, read straight from disk.
	 *
	 * @since 1.14.0
	 *
	 * @param string $id Backup ID.
	 * @return array Empty when there is none.
	 */
	public function read_sidecar( $id ) {
		$json = $this->dir . '/' . $this->sanitize_id( $id ) . '.json';
		if ( ! is_file( $json ) ) {
			return array();
		}
		$meta = json_decode( (string) file_get_contents( $json ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local sidecar file.
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Take the pin, note and undo state from the sidecar rather than the index.
	 *
	 * Restoring a database puts back an old copy of the index option, which
	 * knows nothing of a pin or note added since. The sidecar sits next to
	 * the archive and is never touched by a restore, so it is the record that
	 * counts (1.14.0).
	 *
	 * @param string $id   Backup ID.
	 * @param array  $meta Metadata from the index.
	 * @return array
	 */
	private function with_sidecar_flags( $id, array $meta ) {
		$side = $this->read_sidecar( $id );
		if ( empty( $side ) ) {
			return $meta;
		}
		foreach ( array( 'pinned', 'note', 'safety_used' ) as $key ) {
			if ( array_key_exists( $key, $side ) ) {
				$meta[ $key ] = $side[ $key ];
			} else {
				unset( $meta[ $key ] );
			}
		}
		return $meta;
	}

	/**
	 * Read a backup's metadata (index first, sidecar as fallback).
	 *
	 * @param string $id Backup ID.
	 * @return array
	 */
	public function get_meta( $id ) {
		$id    = $this->sanitize_id( $id );
		$index = get_option( DADSFAM_BACKUPS_OPT_INDEX, array() );
		if ( is_array( $index ) && isset( $index[ $id ] ) && is_array( $index[ $id ] ) ) {
			return $index[ $id ];
		}
		$json = $this->dir . '/' . $id . '.json';
		if ( is_file( $json ) ) {
			$meta = json_decode( (string) file_get_contents( $json ), true );
			if ( is_array( $meta ) ) {
				return $meta;
			}
		}
		return array();
	}

	/**
	 * Verify a backup: file present, zip structure consistent, expected
	 * contents inside, and (when recorded) the SHA-256 checksum matches.
	 *
	 * @param string $id Backup ID.
	 * @return array { ok: bool, checks: array of {label, pass, note} }
	 */
	public function verify_backup( $id ) {
		$id     = $this->sanitize_id( $id );
		$checks = array();
		$path   = $this->archive_path( $id );

		if ( '' === $id || ! is_file( $path ) ) {
			return array(
				'ok'     => false,
				'checks' => array(
					array(
						'label' => __( 'Backup file exists', 'dadsfam-backups' ),
						'pass'  => false,
						'note'  => __( 'the archive is missing from the server', 'dadsfam-backups' ),
					),
				),
			);
		}
		$checks[] = array(
			'label' => __( 'Backup file exists', 'dadsfam-backups' ),
			'pass'  => true,
			'note'  => self::human_size( filesize( $path ) ),
		);

		// Structural check: every local file header + central directory must agree.
		$structure = false;
		$num       = 0;
		$has_meta  = false;
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			$res = $zip->open( $path, ZipArchive::CHECKCONS );
			if ( true === $res ) {
				$structure = true;
				$num       = (int) $zip->numFiles;
				$has_meta  = ( false !== $zip->locateName( 'dadsfam-backup.json' ) );
				$zip->close();
			}
		}
		$checks[] = array(
			'label' => __( 'Archive structure', 'dadsfam-backups' ),
			'pass'  => $structure,
			'note'  => $structure
				/* translators: %s: number of files */
				? sprintf( __( 'consistent, %s files inside', 'dadsfam-backups' ), number_format_i18n( $num ) )
				: __( 'the zip is damaged or truncated', 'dadsfam-backups' ),
		);
		if ( $structure ) {
			$checks[] = array(
				'label' => __( 'Backup manifest present', 'dadsfam-backups' ),
				'pass'  => $has_meta,
				'note'  => $has_meta ? __( 'dadsfam-backup.json found', 'dadsfam-backups' ) : __( 'manifest missing', 'dadsfam-backups' ),
			);
		}

		// Checksum check (recorded from v1.1.0 onwards).
		$meta = $this->get_meta( $id );
		if ( ! empty( $meta['checksum'] ) ) {
			$hash     = (string) @hash_file( 'sha256', $path );
			$match    = ( '' !== $hash && hash_equals( (string) $meta['checksum'], $hash ) );
			$checks[] = array(
				'label' => __( 'Checksum (SHA-256)', 'dadsfam-backups' ),
				'pass'  => $match,
				'note'  => $match
					? __( 'matches the fingerprint recorded when the backup was made', 'dadsfam-backups' )
					: __( 'does NOT match — the file has changed since it was created', 'dadsfam-backups' ),
			);
		} else {
			$checks[] = array(
				'label' => __( 'Checksum (SHA-256)', 'dadsfam-backups' ),
				'pass'  => true,
				'note'  => __( 'not recorded (backup made by an older version) — structure checks only', 'dadsfam-backups' ),
			);
		}

		$ok = true;
		foreach ( $checks as $c ) {
			if ( empty( $c['pass'] ) ) {
				$ok = false;
				break;
			}
		}
		return array(
			'ok'     => $ok,
			'checks' => $checks,
		);
	}

	/**
	 * Delete a backup (archive + sidecar) by ID.
	 *
	 * @param string $id Backup ID.
	 * @return bool
	 */
	public function delete_backup( $id ) {
		$this->forget_list();
		$id      = $this->sanitize_id( $id );
		$archive = $this->archive_path( $id );
		$json    = $this->dir . '/' . $id . '.json';
		if ( file_exists( $archive ) ) {
			@unlink( $archive );
		}
		if ( file_exists( $json ) ) {
			@unlink( $json );
		}
		$index = get_option( DADSFAM_BACKUPS_OPT_INDEX, array() );
		if ( is_array( $index ) && isset( $index[ $id ] ) ) {
			unset( $index[ $id ] );
			update_option( DADSFAM_BACKUPS_OPT_INDEX, $index, false );
		}
		// The marker saying "this one has already been finished and reported"
		// is only meaningful while the backup exists. Clearing it here keeps
		// one option per backup from piling up in the database forever.
		delete_option( 'dadsfam_backups_finished_' . $id );
		return true;
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $path Directory path.
	 */
	public function rrmdir( $path ) {
		if ( ! is_dir( $path ) ) {
			if ( file_exists( $path ) ) {
				@unlink( $path );
			}
			return;
		}
		$items = scandir( $path );
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$full = $path . '/' . $item;
			if ( is_dir( $full ) ) {
				$this->rrmdir( $full );
			} else {
				@unlink( $full );
			}
		}
		@rmdir( $path );
	}
}

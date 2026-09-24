<?php
/**
 * Other plugins' backups inside this site.
 *
 * UpdraftPlus, All-in-One WP Migration, Duplicator and friends keep their
 * archives inside wp-content. A site that ever used one usually still has
 * gigabytes of them, and a full DadsFam backup copies every one — a backup of
 * backups, which makes each archive slower, bigger and more likely to hit a
 * hosting limit. This finds those folders and, when asked, adds them to the
 * exclusions. It never deletes anything and never changes a setting by itself.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Find and skip other backup plugins' storage folders.
 */
class DadsFam_Backups_Foreign {

	/**
	 * Cache of the last scan.
	 */
	const CACHE = 'dadsfam_backups_foreign_scan';

	/**
	 * Folders someone chose to keep backing up.
	 */
	const DISMISSED = 'dadsfam_backups_foreign_dismissed';

	/**
	 * Known storage folders, relative to the WordPress root. Entries ending in
	 * "*" are matched with glob().
	 *
	 * @return array key => array( label, paths ).
	 */
	public static function known() {
		return (array) apply_filters(
			'dadsfam_backups_foreign_folders',
			array(
				'updraftplus' => array(
					'label' => 'UpdraftPlus',
					'paths' => array( 'wp-content/updraft' ),
				),
				'ai1wm'       => array(
					'label' => 'All-in-One WP Migration',
					'paths' => array( 'wp-content/ai1wm-backups' ),
				),
				'duplicator'  => array(
					'label' => 'Duplicator',
					'paths' => array( 'wp-content/backups-dup-lite', 'wp-content/backups-dup-pro', 'wp-snapshots' ),
				),
				'backwpup'    => array(
					'label' => 'BackWPup',
					'paths' => array( 'wp-content/uploads/backwpup-*-backups' ),
				),
				'wpvivid'     => array(
					'label' => 'WPvivid',
					'paths' => array( 'wp-content/wpvividbackups' ),
				),
				'backupbuddy' => array(
					'label' => 'Solid Backups / BackupBuddy',
					'paths' => array( 'wp-content/uploads/backupbuddy_backups' ),
				),
				'backuply'    => array(
					'label' => 'Backuply',
					'paths' => array( 'wp-content/backuply' ),
				),
				'wpstaging'   => array(
					'label' => 'WP Staging',
					'paths' => array( 'wp-content/uploads/wp-staging/backups' ),
				),
			)
		);
	}

	/**
	 * Folders found, with their size.
	 *
	 * @param bool $fresh Ignore the cache.
	 * @return array List of array( key, label, path, bytes, human, files, partial ).
	 */
	public static function detect( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( self::CACHE );
			if ( is_array( $cached ) ) {
				return self::without_dismissed( $cached );
			}
		}

		$fs       = DadsFam_Backups_Filesystem::instance();
		$root     = trailingslashit( wp_normalize_path( DadsFam_Backups_Paths::site_root() ) );
		$deadline = microtime( true ) + 2.0;
		$found    = array();

		foreach ( self::known() as $key => $def ) {
			foreach ( self::resolve( $root, (array) $def['paths'] ) as $rel ) {
				if ( $fs->is_excluded( $rel ) ) {
					continue; // Already skipped.
				}
				list( $bytes, $files, $partial ) = self::measure( $root . $rel, $deadline );
				if ( $files < 1 ) {
					continue;
				}
				$found[] = array(
					'key'     => sanitize_key( $key ),
					'label'   => (string) $def['label'],
					'path'    => $rel,
					'bytes'   => $bytes,
					'human'   => DadsFam_Backups_Filesystem::human_size( $bytes ),
					'files'   => $files,
					'partial' => $partial,
				);
			}
		}

		set_transient( self::CACHE, $found, 6 * HOUR_IN_SECONDS );
		return self::without_dismissed( $found );
	}

	/**
	 * Drop folders someone chose to keep.
	 *
	 * @param array $found Scan result.
	 * @return array
	 */
	private static function without_dismissed( array $found ) {
		$dismissed = get_option( self::DISMISSED, array() );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();
		return array_values(
			array_filter(
				$found,
				static function ( $f ) use ( $dismissed ) {
					return ! in_array( $f['path'], $dismissed, true );
				}
			)
		);
	}

	/**
	 * Existing folders for a list of relative paths and globs.
	 *
	 * @param string $root  Site root with trailing slash.
	 * @param array  $paths Relative paths.
	 * @return array Relative paths that exist as folders.
	 */
	private static function resolve( $root, array $paths ) {
		$out = array();
		foreach ( $paths as $rel ) {
			$rel = trim( str_replace( '\\', '/', (string) $rel ), '/' );
			if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
				continue;
			}
			if ( false !== strpos( $rel, '*' ) ) {
				foreach ( (array) glob( $root . $rel, GLOB_ONLYDIR ) as $dir ) {
					$out[] = ltrim( substr( wp_normalize_path( $dir ), strlen( $root ) ), '/' );
				}
			} elseif ( is_dir( $root . $rel ) && ! is_link( $root . $rel ) ) {
				$out[] = $rel;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Size of a folder, within a shared time budget.
	 *
	 * @param string $dir      Absolute path.
	 * @param float  $deadline microtime() to stop at.
	 * @return array bytes, files, partial.
	 */
	private static function measure( $dir, $deadline ) {
		$bytes   = 0;
		$files   = 0;
		$partial = false;
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					$bytes += (int) $f->getSize();
					++$files;
				}
				if ( 0 === $files % 200 && microtime( true ) > $deadline ) {
					$partial = true;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$partial = true;
		}
		return array( $bytes, $files, $partial );
	}

	/**
	 * Add folders to the exclusions.
	 *
	 * @param array $paths Relative paths, as returned by detect().
	 * @return array|WP_Error Paths added.
	 */
	public static function exclude( array $paths ) {
		$known = array();
		foreach ( self::detect( true ) as $f ) {
			$known[] = $f['path'];
		}
		$paths = array_values( array_intersect( array_map( 'strval', $paths ), $known ) );
		if ( empty( $paths ) ) {
			return new WP_Error( 'dadsfam_backups_nothing', __( 'Those folders were not found, or are already skipped.', 'dadsfam-backups' ) );
		}

		$settings = dadsfam_backups_get_settings();
		$lines    = preg_split( '/\r\n|\r|\n/', (string) $settings['exclusions'] );
		$lines    = array_map( 'trim', (array) $lines );
		$added    = array();
		foreach ( $paths as $p ) {
			if ( ! in_array( $p, $lines, true ) ) {
				$lines[] = $p;
				$added[] = $p;
			}
		}
		$settings['exclusions'] = sanitize_textarea_field( implode( "\n", array_filter( $lines, 'strlen' ) ) );
		update_option( DADSFAM_BACKUPS_OPT_SETTINGS, $settings, false );
		delete_transient( self::CACHE );

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: %s: list of folders */
				__( 'Other plugins\' backup folders will be skipped from now on: %s.', 'dadsfam-backups' ),
				implode( ', ', $added )
			),
			'info'
		);
		return $added;
	}

	/**
	 * Keep backing up these folders and stop suggesting they be skipped.
	 *
	 * @param array $paths Relative paths.
	 * @return bool
	 */
	public static function dismiss( array $paths ) {
		$dismissed = get_option( self::DISMISSED, array() );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();
		foreach ( $paths as $p ) {
			$p = trim( str_replace( '\\', '/', sanitize_text_field( (string) $p ) ), '/' );
			if ( '' !== $p && ! in_array( $p, $dismissed, true ) ) {
				$dismissed[] = $p;
			}
		}
		return update_option( self::DISMISSED, array_slice( $dismissed, -50 ), false );
	}
}

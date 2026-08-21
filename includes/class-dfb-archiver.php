<?php
/**
 * ZipArchive wrapper used by the backup engine.
 *
 * The archive is opened and closed on every tick. Closing flushes buffered
 * entries to disk and releases memory, which is what makes very large file
 * backups survive PHP's memory and time limits.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Archiver {

	/**
	 * Whether ZipArchive is available on this host.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Add a single file to an archive (open/close around the operation).
	 *
	 * @param string $archive   Archive path.
	 * @param string $real_path Absolute path on disk.
	 * @param string $local     Path inside the archive.
	 * @return bool
	 */
	public function add_file( $archive, $real_path, $local ) {
		$zip = new ZipArchive();
		$ok  = $zip->open( $archive, ZipArchive::CREATE );
		if ( true !== $ok ) {
			return false;
		}
		$added = $zip->addFile( $real_path, $local );
		$zip->close();
		return $added;
	}

	/**
	 * Add many files to an archive in a single open/close cycle.
	 *
	 * @param string $archive Archive path.
	 * @param array  $files   List of array( 'real' => abs, 'local' => rel ).
	 * @return int Number of files added.
	 */
	public function add_files( $archive, $files ) {
		if ( empty( $files ) ) {
			return array(
				'added'   => 0,
				'skipped' => array(),
				'ok'      => true,
			);
		}
		$zip = new ZipArchive();
		$ok  = $zip->open( $archive, ZipArchive::CREATE );
		if ( true !== $ok ) {
			$skipped = array();
			foreach ( $files as $f ) {
				$skipped[] = $f['real'];
			}
			return array(
				'added'   => 0,
				'skipped' => $skipped,
				'ok'      => false,
			);
		}
		$count   = 0;
		$skipped = array();
		foreach ( $files as $f ) {
			if ( is_readable( $f['real'] ) && is_file( $f['real'] ) && $zip->addFile( $f['real'], $f['local'] ) ) {
				$count++;
			} else {
				$skipped[] = $f['real'];
			}
		}
		$closed = $zip->close();
		return array(
			'added'   => $count,
			'skipped' => $skipped,
			'ok'      => (bool) $closed,
		);
	}

	/**
	 * Add a string as a file entry inside the archive.
	 *
	 * @param string $archive Archive path.
	 * @param string $local   Entry name.
	 * @param string $content Raw content.
	 * @return bool
	 */
	public function add_string( $archive, $local, $content ) {
		$zip = new ZipArchive();
		$ok  = $zip->open( $archive, ZipArchive::CREATE );
		if ( true !== $ok ) {
			return false;
		}
		$added = $zip->addFromString( $local, $content );
		$zip->close();
		return $added;
	}

	/**
	 * Extract an archive to a destination directory.
	 *
	 * @param string $archive Archive path.
	 * @param string $dest    Destination directory.
	 * @return bool
	 */
	public function extract( $archive, $dest ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			return false;
		}
		wp_mkdir_p( $dest );
		$ok = $zip->extractTo( $dest );
		$zip->close();
		return $ok;
	}

	/**
	 * Read a single entry's contents without full extraction.
	 *
	 * @param string $archive Archive path.
	 * @param string $entry   Entry name.
	 * @return string|false
	 */
	public function read_entry( $archive, $entry ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			return false;
		}
		$contents = $zip->getFromName( $entry );
		$zip->close();
		return $contents;
	}
}

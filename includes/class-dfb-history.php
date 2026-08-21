<?php
/**
 * Backup history — a permanent record of every backup ever completed.
 *
 * WHY THIS EXISTS
 * ---------------
 * The backups *index* tracks archives that exist on disk. On sites that
 * upload off-site and then delete the local copy (Pro's
 * delete_local_after_upload), the index empties as fast as it fills — and
 * the site loses all memory of its own backups. You are left proving a
 * negative from an S3 bucket listing.
 *
 * History is different: it records the FACT that a backup completed —
 * when, how big, what was in it, its fingerprint, and (with Pro) where it
 * was uploaded — and that record survives the local file being deleted.
 * The file may live in a bucket; the receipt lives here.
 *
 * It is written by hooks only. The engine does not know this class exists,
 * which is exactly how it should be.
 *
 * @package DadsFam_Backups
 * @since   1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_History {

	/**
	 * Option name.
	 */
	const OPT = 'dadsfam_backups_history';

	/**
	 * Maximum entries kept (newest first).
	 */
	const MAX = 50;

	/**
	 * Singleton instance.
	 *
	 * @var DadsFam_Backups_History
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_History
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'dadsfam_backups_backup_complete', array( $this, 'record' ), 10, 1 );
		// Fired by Pro (1.4.0+) when a backup lands on a destination. Free
		// simply never hears it when Pro is absent — no coupling either way.
		add_action( 'dadsfam_backups_offsite_uploaded', array( $this, 'record_upload' ), 10, 2 );
	}

	/**
	 * Record a completed backup.
	 *
	 * @param array $meta Backup metadata from the engine.
	 */
	public function record( $meta ) {
		if ( ! is_array( $meta ) || empty( $meta['id'] ) ) {
			return;
		}

		$history = $this->all();

		// Whitelist. History persists for a long time and is exposed over the
		// API; it must never inherit a sensitive field by accident.
		$history[ (string) $meta['id'] ] = array(
			'id'         => (string) $meta['id'],
			'created'    => isset( $meta['created'] ) ? (int) $meta['created'] : 0,
			'completed'  => isset( $meta['completed'] ) ? (int) $meta['completed'] : time(),
			'type'       => isset( $meta['type'] ) ? (string) $meta['type'] : '',
			'size'       => isset( $meta['size'] ) ? (int) $meta['size'] : 0,
			'file_count' => isset( $meta['file_count'] ) ? (int) $meta['file_count'] : 0,
			'db_rows'    => isset( $meta['db_rows'] ) ? (int) $meta['db_rows'] : 0,
			'components' => isset( $meta['components'] ) ? array_map( 'boolval', (array) $meta['components'] ) : array(),
			'checksum'   => isset( $meta['checksum'] ) ? (string) $meta['checksum'] : '',
			'version'    => isset( $meta['version'] ) ? (string) $meta['version'] : '',
			'uploads'    => array(), // destination key => timestamp, filled by Pro.
		);

		$this->save( $history );
	}

	/**
	 * Record a successful off-site upload against its backup.
	 *
	 * @param string $id       Backup ID.
	 * @param string $dest_key Destination key (s3, ftp, gdrive, ...).
	 */
	public function record_upload( $id, $dest_key ) {
		$id       = (string) $id;
		$dest_key = sanitize_key( (string) $dest_key );
		if ( '' === $id || '' === $dest_key ) {
			return;
		}

		$history = $this->all();
		if ( ! isset( $history[ $id ] ) ) {
			return; // Upload for a backup we never saw complete — ignore.
		}
		$history[ $id ]['uploads'][ $dest_key ] = time();
		$this->save( $history );
	}

	/**
	 * All history entries, newest first.
	 *
	 * @return array
	 */
	public function all() {
		$h = get_option( self::OPT, array() );
		return is_array( $h ) ? $h : array();
	}

	/**
	 * Persist, capped to the newest MAX entries.
	 *
	 * @param array $history Entries keyed by backup ID.
	 */
	private function save( $history ) {
		uasort(
			$history,
			function ( $a, $b ) {
				$ac = isset( $a['completed'] ) ? (int) $a['completed'] : 0;
				$bc = isset( $b['completed'] ) ? (int) $b['completed'] : 0;
				return $bc <=> $ac;
			}
		);
		if ( count( $history ) > self::MAX ) {
			$history = array_slice( $history, 0, self::MAX, true );
		}
		update_option( self::OPT, $history, false );
	}
}

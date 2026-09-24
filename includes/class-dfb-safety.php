<?php
/**
 * Safety copies: a backup of whatever a restore is about to overwrite, taken
 * just before the restore starts, so the restore can be undone.
 *
 * A safety copy is an ordinary DadsFam archive with type "safety". It is kept
 * out of the normal backup list, retention, off-site uploads, history and the
 * "backup completed" email: it exists for one job, which is putting the site
 * back if the restore was not what was wanted. The newest two are kept.
 *
 * The undo offer is worked out from the safety copies on disk, never from an
 * option: restoring a database replaces the options table, so anything stored
 * there before the restore would be gone by the time it was needed.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Take, list, prune and offer safety copies.
 */
class DadsFam_Backups_Safety {

	/**
	 * Backup type used for safety copies.
	 */
	const TYPE = 'safety';

	/**
	 * How many safety copies to keep.
	 */
	const KEEP = 2;

	/**
	 * How long the undo offer stays up, in days.
	 */
	const UNDO_DAYS = 7;

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'dadsfam_backups_safety_complete', array( __CLASS__, 'on_complete' ), 10, 1 );
	}

	/**
	 * Backup components that cover everything a restore with these options
	 * will overwrite.
	 *
	 * @param array $opts Restore options (database, plugins, themes, uploads, content, core).
	 * @return array
	 */
	public static function components_for( array $opts ) {
		$out = array();
		foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			$out[ $c ] = ! empty( $opts[ $c ] );
		}
		return $out;
	}

	/**
	 * Start a safety copy ahead of restoring $target_id.
	 *
	 * @param string $target_id Backup that is about to be restored.
	 * @param array  $opts      Restore options.
	 * @return array|WP_Error The started backup job.
	 */
	public static function start( $target_id, array $opts ) {
		$fs        = DadsFam_Backups_Filesystem::instance();
		$target_id = $fs->sanitize_id( $target_id );
		if ( '' === $target_id || ! file_exists( $fs->archive_path( $target_id ) ) ) {
			return new WP_Error( 'dadsfam_backups_missing', __( 'That backup file could not be found.', 'dadsfam-backups' ) );
		}
		if ( DadsFam_Backups_Restore::instance()->is_running() ) {
			return new WP_Error( 'dadsfam_backups_busy', __( 'A restore is already in progress.', 'dadsfam-backups' ) );
		}

		$components = self::components_for( $opts );
		if ( ! in_array( true, $components, true ) ) {
			return new WP_Error( 'dadsfam_backups_empty', __( 'Choose at least one part to restore.', 'dadsfam-backups' ) );
		}

		$space = self::space_check( $target_id, $components );
		if ( ! $space['ok'] ) {
			return new WP_Error( 'dadsfam_backups_no_space', $space['message'] );
		}

		return DadsFam_Backups_Engine::instance()->start( self::TYPE, $components, array( 'safety_for' => $target_id ) );
	}

	/**
	 * Is there room on the server for a safety copy AND the restore after it?
	 *
	 * The estimate is deliberately rough: the database's size on disk, plus
	 * the size of the backup being restored as a stand-in for the files it
	 * will replace. Unknown free space is treated as enough, as the restore
	 * does, rather than blocking people on hosts that hide it.
	 *
	 * @param string $target_id  Backup that is about to be restored.
	 * @param array  $components Components the safety copy will contain.
	 * @return array ok, need, free, message.
	 */
	public static function space_check( $target_id, array $components ) {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $fs->dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unavailable on some hosts; false is handled.
		$need = self::estimate( $target_id, $components );

		$out = array(
			'ok'      => true,
			'need'    => $need,
			'free'    => false === $free ? null : (int) $free,
			'message' => '',
		);
		if ( false === $free ) {
			return $out;
		}

		// The restore unpacks the target archive too, so both must fit.
		$target_size = (int) @filesize( $fs->archive_path( $target_id ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file reads as 0.
		$required    = (int) ( ( $need + $target_size ) * 1.15 ) + 50 * MB_IN_BYTES;
		if ( (float) $free < $required ) {
			$out['ok']      = false;
			$out['message'] = sprintf(
				/* translators: 1: space needed, 2: space free */
				__( 'There is not enough room on the server for a safety copy as well as the restore (about %1$s needed, %2$s free). Free up some space, or untick "Take a safety copy first" to restore without one.', 'dadsfam-backups' ),
				DadsFam_Backups_Filesystem::human_size( $required ),
				DadsFam_Backups_Filesystem::human_size( (int) $free )
			);
		}
		return $out;
	}

	/**
	 * Rough size of a safety copy, in bytes.
	 *
	 * @param string $target_id  Backup that is about to be restored.
	 * @param array  $components Components the safety copy will contain.
	 * @return int
	 */
	public static function estimate( $target_id, array $components ) {
		global $wpdb;
		$bytes = 0;

		if ( ! empty( $components['database'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off size estimate; nothing to cache.
			$db = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
					DB_NAME,
					$wpdb->esc_like( $wpdb->prefix ) . '%'
				)
			);
			$bytes += (int) $db;
		}

		$files = false;
		foreach ( array( 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			if ( ! empty( $components[ $c ] ) ) {
				$files = true;
				break;
			}
		}
		if ( $files ) {
			$meta   = DadsFam_Backups_Filesystem::instance()->get_meta( $target_id );
			$bytes += isset( $meta['size'] ) ? (int) $meta['size'] : 0;
		}
		return $bytes;
	}

	/**
	 * Safety copies on disk, newest first.
	 *
	 * @return array id => meta.
	 */
	public static function all() {
		$out = array();
		foreach ( DadsFam_Backups_Filesystem::instance()->list_backups( true ) as $id => $meta ) {
			if ( isset( $meta['type'] ) && self::TYPE === $meta['type'] ) {
				$out[ $id ] = $meta;
			}
		}
		return $out;
	}

	/**
	 * The safety copy to offer as "undo", if any: the newest one, if it is
	 * recent and has not been used yet.
	 *
	 * @return array|null Meta, or null.
	 */
	public static function undo_candidate() {
		foreach ( self::all() as $meta ) {
			$created = isset( $meta['created'] ) ? (int) $meta['created'] : 0;
			if ( ! empty( $meta['safety_used'] ) || $created < time() - self::UNDO_DAYS * DAY_IN_SECONDS ) {
				return null; // Only ever the newest one.
			}
			return $meta;
		}
		return null;
	}

	/**
	 * Record that a safety copy has been used to undo a restore, so the offer
	 * is not made again.
	 *
	 * @param string $id Safety copy ID.
	 * @return bool
	 */
	public static function mark_used( $id ) {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$meta = $fs->read_sidecar( $id );
		if ( empty( $meta ) ) {
			$meta = $fs->get_meta( $id );
		}
		if ( empty( $meta ) || ! isset( $meta['type'] ) || self::TYPE !== $meta['type'] ) {
			return false;
		}
		$meta['safety_used'] = time();
		$fs->save_meta( $meta );
		return true;
	}

	/**
	 * A safety copy finished: keep the newest KEEP, remove older ones.
	 *
	 * @param array $meta The finished safety copy.
	 */
	public static function on_complete( $meta ) {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$keep = (int) apply_filters( 'dadsfam_backups_safety_keep', self::KEEP );
		$keep = max( 1, $keep );
		$new  = isset( $meta['id'] ) ? $fs->sanitize_id( $meta['id'] ) : '';

		$i = 0;
		foreach ( self::all() as $id => $m ) {
			++$i;
			if ( $i > $keep && $id !== $new ) {
				$fs->delete_backup( $id );
				DadsFam_Backups_Logger::log( sprintf( /* translators: backup id */ __( 'Removed an older safety copy (%s).', 'dadsfam-backups' ), $id ), 'info' );
			}
		}

		if ( class_exists( 'DadsFam_Backups_Housekeeping' ) ) {
			DadsFam_Backups_Housekeeping::forget_scan();
		}
	}
}

<?php
/**
 * Pinned backups and notes.
 *
 * A pinned backup stays on this server until someone unpins it. Retention,
 * "delete the local copy after upload" and the prune ability all step round
 * it, and it does not use up a place in the "keep this many" count. A note is
 * a short label ("Before the redesign") shown next to the backup in the list.
 *
 * Both are stored in the backup's own sidecar, which the list is rebuilt from,
 * so they survive a database restore that replaces the index option.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pin and note a backup.
 */
class DadsFam_Backups_Pins {

	/**
	 * Longest note kept, in characters.
	 */
	const NOTE_MAX = 120;

	/**
	 * Whether a backup is pinned.
	 *
	 * @param string $id Backup ID.
	 * @return bool
	 */
	public static function is_pinned( $id ) {
		$fs   = DadsFam_Backups_Filesystem::instance();
		$meta = $fs->read_sidecar( $id );
		if ( empty( $meta ) ) {
			$meta = $fs->get_meta( $id );
		}
		return ! empty( $meta['pinned'] );
	}

	/**
	 * Change a backup's pin and/or note. Only the keys supplied are changed.
	 *
	 * @param string $id      Backup ID.
	 * @param array  $changes pinned (bool) and/or note (string).
	 * @return array|WP_Error The backup's pin and note after the change.
	 */
	public static function update( $id, array $changes ) {
		$fs = DadsFam_Backups_Filesystem::instance();
		$id = $fs->sanitize_id( $id );
		if ( '' === $id || ! file_exists( $fs->archive_path( $id ) ) ) {
			return new WP_Error( 'dadsfam_backups_not_found', __( 'No backup with that ID is stored on this site.', 'dadsfam-backups' ), array( 'status' => 404 ) );
		}
		if ( ! array_key_exists( 'pinned', $changes ) && ! array_key_exists( 'note', $changes ) ) {
			return new WP_Error( 'dadsfam_backups_no_changes', __( 'Nothing to change. Supply pinned and/or note.', 'dadsfam-backups' ), array( 'status' => 400 ) );
		}

		// The sidecar is the record that counts; the index can be stale
		// after a database restore.
		$meta = $fs->read_sidecar( $id );
		if ( empty( $meta ) ) {
			$meta = $fs->get_meta( $id );
		}
		if ( empty( $meta ) ) {
			return new WP_Error( 'dadsfam_backups_no_meta', __( 'That backup has no record yet. Run "Scan for backups" first, then try again.', 'dadsfam-backups' ), array( 'status' => 409 ) );
		}

		if ( array_key_exists( 'pinned', $changes ) ) {
			$meta['pinned'] = wp_validate_boolean( $changes['pinned'] ) ? 1 : 0;
		}
		if ( array_key_exists( 'note', $changes ) ) {
			$note         = sanitize_text_field( (string) $changes['note'] );
			$meta['note'] = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, self::NOTE_MAX ) : substr( $note, 0, self::NOTE_MAX );
		}
		$meta['id'] = $id;
		$fs->save_meta( $meta );

		DadsFam_Backups_Logger::log(
			sprintf(
				/* translators: 1: backup id, 2: pinned or not pinned */
				__( 'Backup %1$s updated (%2$s).', 'dadsfam-backups' ),
				$id,
				! empty( $meta['pinned'] ) ? __( 'pinned — kept until unpinned', 'dadsfam-backups' ) : __( 'not pinned', 'dadsfam-backups' )
			),
			'info'
		);

		return array(
			'id'     => $id,
			'pinned' => ! empty( $meta['pinned'] ),
			'note'   => isset( $meta['note'] ) ? (string) $meta['note'] : '',
		);
	}
}

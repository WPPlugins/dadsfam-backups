<?php
/**
 * One place that decides which backups retention removes, here and off-site.
 *
 * Retention keeps a set number of backups. Since 1.14.0 database-only backups
 * are counted apart from full ones, so a daily database schedule cannot push
 * the last full backup out. That was only true on this server: off-site
 * copies were counted all together, and a week of database backups could
 * delete the only full backup from Google Drive or S3. Now both use this.
 *
 * Off-site, the local copy (and with it the backup's details) may already be
 * gone, so the kind of every finished backup is remembered here, by ID.
 * Anything unknown counts with the full backups, which is the safe side.
 *
 * Pro's "keep a history" rule (7 daily, 4 weekly, 12 monthly) replaces the
 * plain count through the dadsfam_backups_retention_plan filter.
 *
 * @package DadsFam_Backups
 * @since   1.15.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retention planning shared by local and off-site copies.
 */
class DadsFam_Backups_Retention {

	/**
	 * Option: backup ID => 'd' (database only) or 's' (site).
	 */
	const KINDS = 'dadsfam_backups_kinds';

	/**
	 * How many backups' kinds to remember.
	 */
	const KEEP_KINDS = 1500;

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		// Before the off-site queue (priority 10) picks the backup up.
		add_action( 'dadsfam_backups_backup_complete', array( __CLASS__, 'record' ), 5, 1 );
	}

	/**
	 * Remember what a finished backup holds.
	 *
	 * @param array $meta Backup metadata.
	 */
	public static function record( $meta ) {
		if ( ! is_array( $meta ) || empty( $meta['id'] ) ) {
			return;
		}
		$kinds = self::kinds();
		$kinds[ (string) $meta['id'] ] = 'database' === DadsFam_Backups_Engine::retention_group( $meta ) ? 'd' : 's';
		self::save( $kinds );
	}

	/**
	 * Remember the kinds of every backup already on this server (upgrade).
	 */
	public static function seed() {
		$kinds = self::kinds();
		foreach ( DadsFam_Backups_Filesystem::instance()->list_backups() as $id => $meta ) {
			$kinds[ (string) $id ] = 'database' === DadsFam_Backups_Engine::retention_group( $meta ) ? 'd' : 's';
		}
		self::save( $kinds );
	}

	/**
	 * Stored kinds.
	 *
	 * @return array
	 */
	private static function kinds() {
		$kinds = get_option( self::KINDS, array() );
		return is_array( $kinds ) ? $kinds : array();
	}

	/**
	 * Store kinds, newest first, capped.
	 *
	 * @param array $kinds Kinds.
	 */
	private static function save( array $kinds ) {
		krsort( $kinds );
		if ( count( $kinds ) > self::KEEP_KINDS ) {
			$kinds = array_slice( $kinds, 0, self::KEEP_KINDS, true );
		}
		update_option( self::KINDS, $kinds, false );
	}

	/**
	 * What a backup holds: 'database' or 'site'. Unknown counts as 'site'.
	 *
	 * @param string $id Backup ID.
	 * @return string
	 */
	public static function kind_of( $id ) {
		$kinds = self::kinds();
		$id    = (string) $id;
		return ( isset( $kinds[ $id ] ) && 'd' === $kinds[ $id ] ) ? 'database' : 'site';
	}

	/**
	 * The backup ID inside a remote file name, or ''.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function id_from_name( $name ) {
		return preg_match( '/(dfb_\d{8}_\d{6}_[a-f0-9]{8})/', (string) $name, $m ) ? $m[1] : '';
	}

	/**
	 * When a backup was made, from its ID, or 0.
	 *
	 * @param string $id Backup ID (dfb_YYYYmmdd_HHMMSS_…, UTC).
	 * @return int
	 */
	public static function time_of( $id ) {
		if ( ! preg_match( '/^dfb_(\d{8})_(\d{6})/', (string) $id, $m ) ) {
			return 0;
		}
		$dt = DateTime::createFromFormat( 'Ymd His', $m[1] . ' ' . $m[2], new DateTimeZone( 'UTC' ) );
		return $dt ? $dt->getTimestamp() : 0;
	}

	/**
	 * Whether retention has anything to do.
	 *
	 * @param int $keep Plain count (0 = no limit).
	 * @return bool
	 */
	public static function active( $keep ) {
		return (int) $keep > 0 || has_filter( 'dadsfam_backups_retention_plan' );
	}

	/**
	 * What decides retention at $where when it is not the "how many" number.
	 *
	 * An add-on that replaces the plain count through the
	 * dadsfam_backups_retention_plan filter says so here, in words a person
	 * can act on. The screens show it beside the number (and set the number
	 * aside) and the AI abilities report it, so nobody is left believing a
	 * number that is not being used.
	 *
	 * @since 1.15.5
	 *
	 * @param string $where 'local', or the off-site destination key.
	 * @return string The explanation, or '' when the number decides.
	 */
	public static function rule_note( $where ) {
		/**
		 * Filters the explanation shown where a retention rule, rather than
		 * the "how many to keep" number, decides what is kept.
		 *
		 * Return '' (the default) when the number is in charge at $where.
		 *
		 * @since 1.15.5
		 *
		 * @param string $note  Plain-text explanation, or ''.
		 * @param string $where 'local', or the off-site destination key.
		 */
		$note = apply_filters( 'dadsfam_backups_retention_rule_note', '', (string) $where );
		return is_string( $note ) ? trim( wp_strip_all_tags( $note ) ) : '';
	}

	/**
	 * Decide what to remove.
	 *
	 * @param array  $items Newest first. Each: ref (what to delete), id (backup ID or ''), time (Unix time or 0), kind (site|database).
	 * @param int    $keep  How many of each kind to keep (0 = no limit).
	 * @param string $where 'local', or the off-site destination.
	 * @return array Refs to delete.
	 */
	public static function plan( array $items, $keep, $where ) {
		$items  = array_values( $items );
		$keep   = (int) $keep;
		$remove = array();
		$counts = array();
		if ( $keep > 0 ) {
			foreach ( $items as $it ) {
				$k            = $it['kind'];
				$counts[ $k ] = isset( $counts[ $k ] ) ? $counts[ $k ] + 1 : 1;
				if ( $counts[ $k ] > $keep ) {
					$remove[] = $it['ref'];
				}
			}
		}

		/**
		 * Filters which backups retention removes.
		 *
		 * Only refs from $items are honoured, and the newest backup of each
		 * kind is never removed, whatever is returned.
		 *
		 * @since 1.15.1
		 *
		 * @param array  $remove Refs the plain count would remove.
		 * @param array  $items  Newest first: ref, id, time, kind.
		 * @param int    $keep   The plain count (0 = no limit).
		 * @param string $where  'local', or the off-site destination.
		 */
		$plan = apply_filters( 'dadsfam_backups_retention_plan', $remove, $items, $keep, (string) $where );
		if ( ! is_array( $plan ) ) {
			return $remove;
		}
		$protect = array();
		$offered = array();
		foreach ( $items as $it ) {
			$offered[] = $it['ref'];
			if ( ! isset( $protect[ $it['kind'] ] ) ) {
				$protect[ $it['kind'] ] = $it['ref'];
			}
		}
		$out = array();
		foreach ( $plan as $ref ) {
			if ( in_array( $ref, $offered, true ) && ! in_array( $ref, $protect, true ) && ! in_array( $ref, $out, true ) ) {
				$out[] = $ref;
			}
		}
		return $out;
	}
}

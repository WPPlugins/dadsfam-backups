<?php
/**
 * Simple persistent logger for backup / restore activity.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Logger {

	const OPTION = 'dadsfam_backups_log';
	const MAX    = 300; // Keep the most recent N entries.

	/**
	 * Append a log line.
	 *
	 * @param string $message Message text.
	 * @param string $level   info|success|warning|error.
	 */
	public static function log( $message, $level = 'info' ) {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => (string) $message,
		);
		if ( count( $log ) > self::MAX ) {
			$log = array_slice( $log, -self::MAX );
		}
		update_option( self::OPTION, $log, false );
	}

	/**
	 * Return all log entries (newest first).
	 *
	 * @return array
	 */
	public static function get() {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			return array();
		}
		return array_reverse( $log );
	}

	/**
	 * Clear the log.
	 */
	public static function clear() {
		update_option( self::OPTION, array(), false );
	}
}

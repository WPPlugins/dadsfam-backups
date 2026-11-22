<?php
/**
 * Locks and one-time claims that really are exclusive, and option reads that
 * really are current.
 *
 * Why this exists (1.15.6). WordPress's add_option() is not "insert, or fail
 * if it already exists". It runs INSERT … ON DUPLICATE KEY UPDATE, and it
 * skips its own "does it exist?" check altogether once the same request has
 * deleted that option. So a request that has taken and released a lock once —
 * every run that drives a backup through more than one step — "wins" every
 * later attempt, even while another request holds the lock. And get_option()
 * answers from the request's own memory once it has looked, so a long request
 * keeps seeing the backup job, the upload queue and the log exactly as they
 * were when it started. Between them, these let a long-running request finish
 * a backup a second time after it had already finished and gone off-site, and
 * report it as failed.
 *
 * Everything here asks the database itself, in a single statement, so the
 * database decides — never a copy one request happens to be holding.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock has to be decided by the database in one statement; a cached answer is exactly the fault this class fixes.

/**
 * Database-decided locks, claims and fresh option reads.
 */
class DadsFam_Backups_Mutex {

	/**
	 * Take a lock for $ttl seconds.
	 *
	 * A free lock goes to exactly one request (a plain INSERT, which fails
	 * when the row is already there). A lock whose time has run out can be
	 * taken over, and only one request can win that as well: the UPDATE only
	 * matches the exact value that was seen, so a second request trying the
	 * same takeover changes nothing.
	 *
	 * @param string $name Option name that holds the lock.
	 * @param int    $ttl  Seconds the lock stays valid without a refresh.
	 * @return string Ownership token, or '' when someone else holds it.
	 */
	public static function acquire( $name, $ttl ) {
		global $wpdb;
		$ttl   = max( 1, (int) $ttl );
		$token = wp_generate_password( 16, false, false );
		$value = self::pack( time() + $ttl, $token );

		if ( self::insert( $name, $value ) ) {
			return $token;
		}

		$seen = self::raw( $name );
		if ( null === $seen ) {
			// Released between our INSERT and our look: one more try.
			return self::insert( $name, $value ) ? $token : '';
		}
		if ( time() < self::expires( $seen, $ttl ) ) {
			return ''; // Held, and alive.
		}

		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				$name,
				$seen
			)
		);
		self::forget( $name );
		return ( 1 === (int) $taken ) ? $token : '';
	}

	/**
	 * Keep a lock we hold alive for another $ttl seconds.
	 *
	 * @param string $name  Option name that holds the lock.
	 * @param string $token Token acquire() returned.
	 * @param int    $ttl   Seconds from now.
	 * @return bool False when the lock is no longer ours (taken over, or
	 *              cleared by a cancel), so the caller must stop.
	 */
	public static function refresh( $name, $token, $ttl ) {
		global $wpdb;
		if ( '' === (string) $token ) {
			return false;
		}
		$seen = self::raw( $name );
		if ( null === $seen || self::token_of( $seen ) !== (string) $token ) {
			return false;
		}
		$value = self::pack( time() + max( 1, (int) $ttl ), $token );
		if ( $value === $seen ) {
			return true;
		}
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				$name,
				$seen
			)
		);
		self::forget( $name );
		return 1 === (int) $done;
	}

	/**
	 * Let go of a lock — only if it is still ours, so a request that was
	 * taken over can never free the lock the new owner is holding.
	 *
	 * @param string $name  Option name that holds the lock.
	 * @param string $token Token acquire() returned.
	 * @return bool Whether a lock was released.
	 */
	public static function release( $name, $token ) {
		global $wpdb;
		if ( '' === (string) $token ) {
			return false;
		}
		$done = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				$name,
				'%|' . $wpdb->esc_like( (string) $token )
			)
		);
		self::forget( $name );
		return (int) $done > 0;
	}

	/**
	 * Claim something that must happen once only. The first caller gets
	 * true; everyone after gets false until the claim is deleted.
	 *
	 * @param string $name Option name for the claim.
	 * @return bool
	 */
	public static function claim_once( $name ) {
		return self::insert( $name, (string) time() );
	}

	/**
	 * get_option(), as the database has it now rather than as this request
	 * first saw it.
	 *
	 * @param string $name          Option name.
	 * @param mixed  $default_value Value when the option does not exist.
	 * @return mixed
	 */
	public static function fresh_option( $name, $default_value = false ) {
		self::forget( $name );
		return get_option( $name, $default_value );
	}

	/**
	 * Drop everything this request remembers about an option, so the next
	 * get_option() or update_option() goes to the database.
	 *
	 * @param string $name Option name.
	 */
	public static function forget( $name ) {
		wp_cache_delete( $name, 'options' );
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $name ] ) ) {
			unset( $not[ $name ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $all ) && isset( $all[ $name ] ) ) {
			if ( wp_using_ext_object_cache() ) {
				// The option is one of those WordPress loads with every page,
				// and this site shares that list between requests (Redis,
				// Memcached). WordPress keeps the shared list current on every
				// save, so take it afresh — and write nothing: a list this
				// request has been holding for minutes must never be put back
				// over what other requests have saved since (2.0.0).
				wp_cache_get( 'alloptions', 'options', true );
				return;
			}
			unset( $all[ $name ] );
			wp_cache_set( 'alloptions', $all, 'options' );
		}
	}

	/**
	 * Make what WordPress remembers of an option match a value that was just
	 * written straight to the table — the same steps update_option() takes
	 * after its own write.
	 *
	 * @since 2.0.0
	 *
	 * @param string      $name  Option name.
	 * @param string|null $value The stored (already serialised) value, or null if there is no such row.
	 */
	public static function remember( $name, $value ) {
		if ( null === $value ) {
			self::forget( $name );
			return;
		}
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $name ] ) ) {
			unset( $not[ $name ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
		$all = wp_load_alloptions( true );
		if ( is_array( $all ) && isset( $all[ $name ] ) ) {
			if ( $all[ $name ] !== $value ) {
				$all[ $name ] = $value;
				wp_cache_set( 'alloptions', $all, 'options' );
			}
			return;
		}
		wp_cache_set( $name, $value, 'options' );
	}

	/**
	 * INSERT that fails when the row already exists.
	 *
	 * @param string $name  Option name.
	 * @param string $value Value.
	 * @return bool Whether this call created the row.
	 */
	private static function insert( $name, $value ) {
		global $wpdb;
		// WordPress 6.6 renamed "no" to "off"; both mean "not autoloaded".
		$autoload = function_exists( 'wp_autoload_values_to_autoload' ) ? 'off' : 'no';
		$done     = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				$name,
				$value,
				$autoload
			)
		);
		self::forget( $name );
		return 1 === (int) $done;
	}

	/**
	 * The stored value, straight from the table.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function raw( $name ) {
		global $wpdb;
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$name
			)
		);
	}

	/**
	 * Lock value: "<expiry timestamp>|<token>".
	 *
	 * @param int    $expires Unix time the lock runs out.
	 * @param string $token   Owner token.
	 * @return string
	 */
	private static function pack( $expires, $token ) {
		return (int) $expires . '|' . $token;
	}

	/**
	 * Owner token in a stored lock value.
	 *
	 * @param string $raw Stored value.
	 * @return string
	 */
	private static function token_of( $raw ) {
		$parts = explode( '|', (string) $raw, 2 );
		return isset( $parts[1] ) ? $parts[1] : '';
	}

	/**
	 * When a stored lock runs out.
	 *
	 * Also reads the two formats 1.15.5 and earlier wrote, so a lock taken
	 * by the old code while this update goes in is still honoured: the tick
	 * lock held the time it was taken, the upload lock an array with 'ts'.
	 *
	 * @param string $raw Stored value.
	 * @param int    $ttl Lifetime the caller uses, for the old formats.
	 * @return int Unix time; 0 when unreadable (treated as run out).
	 */
	private static function expires( $raw, $ttl ) {
		$raw = (string) $raw;
		if ( preg_match( '/^(\d+)\|/', $raw, $m ) ) {
			return (int) $m[1];
		}
		if ( ctype_digit( $raw ) ) {
			return (int) $raw + (int) $ttl;
		}
		$old = maybe_unserialize( $raw );
		if ( is_array( $old ) && isset( $old['ts'] ) ) {
			return (int) $old['ts'] + (int) $ttl;
		}
		return 0;
	}
}

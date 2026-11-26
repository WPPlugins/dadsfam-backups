<?php
/**
 * Autopilot — what the plugin has learned about this site.
 *
 * Everything here runs on the site's own server and nothing is sent anywhere.
 * It is not a language model. It is a small learning engine with three plain
 * parts, described on the Autopilot screen in the same words as here:
 *
 * 1. It remembers a few figures about every backup and every off-site upload
 *    (how long, how big, how many files and rows, when, how much room was
 *    left on the server).
 * 2. From those it works out what is normal for THIS site, using figures that
 *    one freak run cannot pull out of shape (the median, and the median
 *    distance from it), and which way things are heading (the middle slope of
 *    every pair of points — a Theil-Sen fit).
 * 3. Anything far outside normal is flagged in plain English.
 *
 * It retrains itself: the model is rebuilt from the stored figures every time
 * it is asked, so the newest backup always counts.
 *
 * @package DadsFam_Backups
 * @since   2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The learning engine behind Autopilot.
 */
class DadsFam_Backups_Brain {

	const OPT       = 'dadsfam_backups_brain';
	const OPT_PREFS = 'dadsfam_backups_autopilot';
	const MAX_RUNS  = 120;
	const MAX_FAILS = 30;
	const MAX_UPS   = 40;

	/** Backups needed before it will say what is normal. */
	const MIN_RUNS = 5;

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Brain|null
	 */
	private static $instance = null;

	/**
	 * Stored figures, loaded once per request.
	 *
	 * @var array|null
	 */
	private $data = null;

	/**
	 * The model built from them, built once per request.
	 *
	 * @var array|null
	 */
	private $model = null;

	/**
	 * Get the instance.
	 *
	 * @return DadsFam_Backups_Brain
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Listen for the events it learns from.
	 */
	public static function hooks() {
		$brain = self::instance();
		add_action( 'dadsfam_backups_backup_complete', array( $brain, 'on_backup' ), 20, 1 );
		add_action( 'dadsfam_backups_backup_failed', array( $brain, 'on_fail' ), 20, 2 );
		add_action( 'dadsfam_backups_offsite_uploaded', array( $brain, 'on_upload' ), 20, 2 );
		add_action( 'dadsfam_backups_offsite_trouble', array( $brain, 'on_upload_trouble' ), 20, 2 );
	}

	/* ----------------------------------------------------------------- */
	/* Switches                                                          */
	/* ----------------------------------------------------------------- */

	/**
	 * The two switches: learn, and fix things by itself.
	 *
	 * @return array { learn: bool, fix: bool }
	 */
	public static function prefs() {
		$saved = get_option( self::OPT_PREFS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'learn' => ! isset( $saved['learn'] ) || ! empty( $saved['learn'] ),
			'fix'   => ! isset( $saved['fix'] ) || ! empty( $saved['fix'] ),
		);
	}

	/**
	 * Change a switch.
	 *
	 * @param string $key   learn|fix.
	 * @param bool   $value On or off.
	 * @return array The switches as they now stand.
	 */
	public static function set_pref( $key, $value ) {
		$prefs = self::prefs();
		if ( isset( $prefs[ $key ] ) ) {
			$prefs[ $key ] = (bool) $value;
			update_option(
				self::OPT_PREFS,
				array(
					'learn' => $prefs['learn'] ? 1 : 0,
					'fix'   => $prefs['fix'] ? 1 : 0,
				),
				false
			);
		}
		return $prefs;
	}

	/* ----------------------------------------------------------------- */
	/* Storage                                                           */
	/* ----------------------------------------------------------------- */

	/**
	 * Everything it has stored.
	 *
	 * @return array
	 */
	public function data() {
		if ( null !== $this->data ) {
			return $this->data;
		}
		$data       = get_option( self::OPT, array() );
		$data       = is_array( $data ) ? $data : array();
		$data       = array_merge(
			array(
				'v'      => 1,
				'runs'   => array(),
				'fails'  => array(),
				'ups'    => array(),
				'open'   => array(),
				'fixes'  => array(),
				'fixlog' => array(),
				'doctor' => array(),
				'ask'    => array(),
				'seeded' => 0,
			),
			$data
		);
		$this->data = $data;
		if ( empty( $data['seeded'] ) ) {
			$this->seed();
		}
		return $this->data;
	}

	/**
	 * Save, and throw away the model built from the old figures.
	 *
	 * @param array $data Everything.
	 */
	public function save( array $data ) {
		$this->data  = $data;
		$this->model = null;
		update_option( self::OPT, $data, false );
	}

	/**
	 * Read one part of the store.
	 *
	 * @param string $key      Part.
	 * @param mixed  $fallback If it is not there.
	 * @return mixed
	 */
	public function get( $key, $fallback = array() ) {
		$data = $this->data();
		return isset( $data[ $key ] ) ? $data[ $key ] : $fallback;
	}

	/**
	 * Write one part of the store.
	 *
	 * @param string $key   Part.
	 * @param mixed  $value Value.
	 */
	public function set( $key, $value ) {
		$data         = $this->data();
		$data[ $key ] = $value;
		$this->save( $data );
	}

	/**
	 * Forget everything it has learned. The switches are kept.
	 */
	public function forget() {
		delete_option( self::OPT );
		$this->data  = null;
		$this->model = null;
		$data        = $this->data();
		// Start from nothing rather than from the history a second time.
		$data['runs'] = array();
		$data['ups']  = array();
		$this->save( $data );
	}

	/**
	 * The first time it runs it already knows the site: the backup history
	 * the plugin has kept all along holds the same figures.
	 */
	private function seed() {
		$data           = $this->data;
		$data['seeded'] = 1;
		if ( class_exists( 'DadsFam_Backups_History' ) ) {
			$history = DadsFam_Backups_History::instance()->all();
			$history = is_array( $history ) ? array_values( $history ) : array();
			usort(
				$history,
				static function ( $a, $b ) {
					return (int) ( isset( $a['completed'] ) ? $a['completed'] : 0 ) - (int) ( isset( $b['completed'] ) ? $b['completed'] : 0 );
				}
			);
			foreach ( $history as $h ) {
				$run = self::run_from_meta( $h, 0 );
				if ( null === $run ) {
					continue;
				}
				$data['runs'][] = $run;
				$prev           = $run['t'];
				$uploads        = ( isset( $h['uploads'] ) && is_array( $h['uploads'] ) ) ? $h['uploads'] : array();
				asort( $uploads );
				foreach ( $uploads as $dest => $at ) {
					// Times are kept to the second: a copy that landed within the
					// same second as the one before it took "about a second".
					$secs = max( 1, (int) $at - $prev );
					if ( (int) $at >= $prev && $secs < 6 * HOUR_IN_SECONDS ) {
						$data['ups'][ sanitize_key( (string) $dest ) ][] = array( (int) $at, $run['b'], $secs, 1 );
					}
					$prev = max( $prev, (int) $at );
				}
			}
			$data['runs'] = array_slice( $data['runs'], -self::MAX_RUNS );
			foreach ( $data['ups'] as $dest => $list ) {
				$data['ups'][ $dest ] = array_slice( $list, -self::MAX_UPS );
			}
		}
		$this->save( $data );
	}

	/**
	 * Turn a backup's record into the handful of figures kept about it.
	 *
	 * @param array $meta Backup record.
	 * @param int   $free Free space on the server when it finished, 0 if not known.
	 * @return array|null
	 */
	private static function run_from_meta( $meta, $free ) {
		if ( ! is_array( $meta ) || empty( $meta['created'] ) || empty( $meta['size'] ) ) {
			return null;
		}
		$created = (int) $meta['created'];
		$done    = ! empty( $meta['completed'] ) ? (int) $meta['completed'] : time();
		$order   = array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' );
		$sig     = '';
		$comp    = ( isset( $meta['components'] ) && is_array( $meta['components'] ) ) ? $meta['components'] : array();
		foreach ( $order as $part ) {
			$sig .= ( empty( $comp ) || ! empty( $comp[ $part ] ) ) ? '1' : '0';
		}
		return array(
			't' => $done,
			's' => max( 1, $done - $created ),
			'b' => (int) $meta['size'],
			'f' => isset( $meta['file_count'] ) ? (int) $meta['file_count'] : 0,
			'r' => isset( $meta['db_rows'] ) ? (int) $meta['db_rows'] : 0,
			'k' => isset( $meta['type'] ) ? sanitize_key( (string) $meta['type'] ) : '',
			'h' => (int) wp_date( 'G', $created ),
			'c' => $sig,
			'd' => (int) $free,
		);
	}

	/* ----------------------------------------------------------------- */
	/* Learning                                                          */
	/* ----------------------------------------------------------------- */

	/**
	 * A backup finished.
	 *
	 * @param array $meta Backup record.
	 */
	public function on_backup( $meta ) {
		try {
			$this->learn_backup( $meta );
		} catch ( \Throwable $e ) {
			unset( $e ); // Learning must never get in the way of a backup.
		}
	}

	/**
	 * Keep the figures of a finished backup.
	 *
	 * @param array $meta Backup record.
	 */
	private function learn_backup( $meta ) {
		$prefs = self::prefs();
		if ( ! $prefs['learn'] ) {
			return;
		}
		$free = 0;
		if ( function_exists( 'disk_free_space' ) && defined( 'WP_CONTENT_DIR' ) ) {
			$free = (int) @disk_free_space( WP_CONTENT_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts that forbid this call raise a warning; the figure is optional.
		}
		$run = self::run_from_meta( $meta, $free );
		if ( null === $run ) {
			return;
		}
		$data           = $this->data();
		$data['runs'][] = $run;
		$data['runs']   = array_slice( $data['runs'], -self::MAX_RUNS );
		if ( ! empty( $meta['id'] ) ) {
			$data['open'][ (string) $meta['id'] ] = array( $run['t'], $run['b'] );
			$data['open']                         = array_slice( $data['open'], -5, null, true );
		}
		$this->save( $data );
	}

	/**
	 * A backup failed.
	 *
	 * @param string $message What the server said.
	 * @param array  $work    Details from the engine.
	 */
	public function on_fail( $message, $work = array() ) {
		try {
			$this->learn_fail( $message, $work );
		} catch ( \Throwable $e ) {
			unset( $e ); // Learning must never make a failed backup worse.
		}
	}

	/**
	 * Keep why a backup failed.
	 *
	 * @param string $message What the server said.
	 * @param array  $work    Details from the engine.
	 */
	private function learn_fail( $message, $work = array() ) {
		$prefs = self::prefs();
		if ( ! $prefs['learn'] ) {
			return;
		}
		$data            = $this->data();
		$data['fails'][] = array(
			't' => time(),
			'k' => self::classify( $message ),
			'm' => substr( wp_strip_all_tags( (string) $message ), 0, 160 ),
			'y' => ( is_array( $work ) && isset( $work['type'] ) ) ? sanitize_key( (string) $work['type'] ) : '',
		);
		$data['fails']   = array_slice( $data['fails'], -self::MAX_FAILS );
		$this->save( $data );
	}

	/**
	 * A copy reached a destination.
	 *
	 * @param string $id   Backup id.
	 * @param string $dest Destination key.
	 */
	public function on_upload( $id, $dest ) {
		try {
			$this->note_upload( (string) $id, sanitize_key( (string) $dest ), true );
		} catch ( \Throwable $e ) {
			unset( $e ); // Learning must never get in the way of an upload.
		}
	}

	/**
	 * A destination refused a copy, or the upload to it stalled.
	 *
	 * @param string $id   Backup id.
	 * @param string $dest Destination key.
	 */
	public function on_upload_trouble( $id, $dest ) {
		try {
			$this->note_upload( (string) $id, sanitize_key( (string) $dest ), false );
		} catch ( \Throwable $e ) {
			unset( $e ); // Learning must never get in the way of the next try.
		}
	}

	/**
	 * Record one upload result.
	 *
	 * @param string $id   Backup id.
	 * @param string $dest Destination key.
	 * @param bool   $ok   Whether the copy arrived.
	 */
	private function note_upload( $id, $dest, $ok ) {
		$prefs = self::prefs();
		if ( ! $prefs['learn'] || '' === $dest ) {
			return;
		}
		$data  = $this->data();
		$now   = time();
		$bytes = 0;
		$secs  = 0;
		if ( isset( $data['open'][ $id ] ) ) {
			// Copies are sent one after another, straight after the backup: the
			// time since the last thing that happened to this backup is the
			// time this copy took.
			$bytes = (int) $data['open'][ $id ][1];
			$secs  = $ok ? max( 1, $now - (int) $data['open'][ $id ][0] ) : 0;
			if ( $ok ) {
				$data['open'][ $id ][0] = $now;
			}
			if ( $secs > 6 * HOUR_IN_SECONDS ) {
				$secs = 0; // It waited for a retry: not a measure of speed.
			}
		}
		$data['ups'][ $dest ][] = array( $now, $bytes, $secs, $ok ? 1 : 0 );
		$data['ups'][ $dest ]   = array_slice( $data['ups'][ $dest ], -self::MAX_UPS );
		$this->save( $data );
	}

	/**
	 * What kind of failure a message describes.
	 *
	 * @param string $message Error text.
	 * @return string memory|time|disk|zip|db|cancel|other
	 */
	public static function classify( $message ) {
		$m    = strtolower( (string) $message );
		$sets = array(
			'cancel' => array( 'cancel' ),
			'memory' => array( 'memory', 'out of mem' ),
			'time'   => array( 'maximum execution', 'time limit', 'timed out', 'timeout', 'time-out' ),
			'disk'   => array( 'no space', 'disk full', 'disk quota', 'quota exceeded', 'not enough space', 'could not write', 'failed to write', 'write failed' ),
			'zip'    => array( 'ziparchive', 'zip support', 'zip is not' ),
			'db'     => array( 'mysql', 'database', 'gone away', 'deadlock', 'crashed' ),
		);
		foreach ( $sets as $kind => $words ) {
			foreach ( $words as $word ) {
				if ( false !== strpos( $m, $word ) ) {
					return $kind;
				}
			}
		}
		return 'other';
	}

	/* ----------------------------------------------------------------- */
	/* Arithmetic                                                        */
	/* ----------------------------------------------------------------- */

	/**
	 * The middle value.
	 *
	 * @param array $values Numbers.
	 * @return float
	 */
	public static function median( array $values ) {
		$values = array_values( array_map( 'floatval', $values ) );
		$n      = count( $values );
		if ( 0 === $n ) {
			return 0.0;
		}
		sort( $values, SORT_NUMERIC );
		$mid = (int) floor( $n / 2 );
		return ( $n % 2 ) ? $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}

	/**
	 * How far values usually sit from their middle (median absolute deviation).
	 *
	 * @param array $values Numbers.
	 * @return float
	 */
	public static function spread( array $values ) {
		$mid  = self::median( $values );
		$dist = array();
		foreach ( $values as $v ) {
			$dist[] = abs( (float) $v - $mid );
		}
		return self::median( $dist );
	}

	/**
	 * How unusual a value is against a set of earlier ones: its distance from
	 * their middle, in units of their usual spread. One freak value among the
	 * earlier ones barely moves either figure, which is the point.
	 *
	 * @param float $value   The new value.
	 * @param array $earlier Earlier values.
	 * @return float Signed; about 3.5 and beyond is rare.
	 */
	public static function oddness( $value, array $earlier ) {
		$mid    = self::median( $earlier );
		$spread = self::spread( $earlier );
		// A site that never changes has no spread at all: allow 2% of normal,
		// so a 1% wobble is not called an anomaly.
		$spread = max( $spread, abs( $mid ) * 0.02, 1e-9 );
		return ( (float) $value - $mid ) / ( 1.4826 * $spread );
	}

	/**
	 * Which way a series is heading: the middle slope of every pair of points.
	 *
	 * @param array $points List of array( x, y ).
	 * @return float y per one x.
	 */
	public static function slope( array $points ) {
		$points = array_slice( array_values( $points ), -40 );
		$n      = count( $points );
		$slopes = array();
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$dx = (float) $points[ $j ][0] - (float) $points[ $i ][0];
				if ( abs( $dx ) > 1e-9 ) {
					$slopes[] = ( (float) $points[ $j ][1] - (float) $points[ $i ][1] ) / $dx;
				}
			}
		}
		return empty( $slopes ) ? 0.0 : self::median( $slopes );
	}

	/**
	 * The stretch of recent values that shows how things are NOW.
	 *
	 * The middle value of the last thirty backups shrugs off one odd run, which
	 * is what it is for. It is also slow to notice when a site moves to a new
	 * level for good (a quicker engine, a faster server, a slower host) and
	 * goes on quoting the old figure until half of the thirty are new. So: when
	 * the newest five agree with each other and sit well away from what came
	 * before, the values since the change are the normal and the rest is
	 * history.
	 *
	 * @since 2.1.1
	 *
	 * @param array $values Oldest first.
	 * @return array 'values' the stretch to use; 'from' the place it starts (0: no change found); 'was' the level before the change, or null.
	 */
	public static function settle( array $values ) {
		$values = array_values( array_map( 'floatval', $values ) );
		$n      = count( $values );
		$same   = array(
			'values' => $values,
			'from'   => 0,
			'was'    => null,
		);
		$need   = self::MIN_RUNS;
		if ( $n < 2 * $need ) {
			return $same;
		}
		$now  = self::median( array_slice( $values, -$need ) );
		$then = self::median( array_slice( $values, 0, $n - $need ) );
		if ( $now <= 0 || $then <= 0 || ( max( $now, $then ) / min( $now, $then ) ) < 1.3 ) {
			return $same;
		}

		// Walk back from the newest for as long as the values belong with the
		// newest ones. One stray among them is allowed; two in a row end it.
		$up   = $now > $then;
		$edge = sqrt( $now * $then );
		$from = $n;
		$kept = 0;
		$new  = 0;
		$seen = 0;
		$row  = 0;
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			++$seen;
			if ( $up ? $values[ $i ] > $edge : $values[ $i ] < $edge ) {
				++$new;
				$row = 0;
				if ( $new >= 0.8 * $seen ) {
					$from = $i;
					$kept = $new;
				}
			} elseif ( ++$row >= 2 ) {
				break;
			}
		}
		// Too few at the new level to call it, or so few left at the old one
		// that the plain middle value is already right.
		if ( $kept < $need || $from < $need ) {
			return $same;
		}

		$before = array_slice( $values, 0, $from );
		$after  = array_slice( $values, $from );
		$was    = self::median( $before );
		$is     = self::median( $after );
		if ( $was <= 0 || $is <= 0 ) {
			return $same;
		}
		// Sure only when the two stretches really are apart: what came before
		// sits on its own side of the line, and the gap is far wider than the
		// earlier values ever wobbled. That last test is what tells a change
		// of pace from a site that is simply getting slower a little each day.
		$edge = sqrt( $was * $is );
		$held = 0;
		foreach ( $before as $v ) {
			if ( $up ? $v < $edge : $v > $edge ) {
				++$held;
			}
		}
		$wobble = 1.4826 * max( self::spread( $before ), 0.02 * $was );
		if ( $held < 0.8 * count( $before ) || ( max( $is, $was ) / min( $is, $was ) ) < 1.3 || abs( $is - $was ) < 3 * $wobble ) {
			return $same;
		}
		return array(
			'values' => $after,
			'from'   => $from,
			'was'    => $was,
		);
	}

	/**
	 * Backups of the kind this site usually makes. A database-only backup is
	 * not compared with a full one.
	 *
	 * @return array
	 */
	private function like_runs() {
		$runs   = $this->get( 'runs' );
		$counts = array();
		foreach ( array_slice( $runs, -30 ) as $run ) {
			$sig            = isset( $run['c'] ) ? $run['c'] : '';
			$counts[ $sig ] = isset( $counts[ $sig ] ) ? $counts[ $sig ] + 1 : 1;
		}
		if ( empty( $counts ) ) {
			return array();
		}
		arsort( $counts );
		$usual = (string) key( $counts );
		$out   = array();
		foreach ( $runs as $run ) {
			if ( ( isset( $run['c'] ) ? $run['c'] : '' ) === $usual ) {
				$out[] = $run;
			}
		}
		return $out;
	}

	/* ----------------------------------------------------------------- */
	/* The model                                                         */
	/* ----------------------------------------------------------------- */

	/**
	 * What it knows about this site, rebuilt from the stored figures.
	 *
	 * @return array
	 */
	public function model() {
		if ( null !== $this->model ) {
			return $this->model;
		}
		$data   = $this->data();
		$like   = $this->like_runs();
		$recent = array_slice( $like, -30 );
		$now    = time();
		// How long a backup takes NOW: the backups since the pace last changed
		// for good, when it has, and otherwise all thirty.
		$time  = self::settle( wp_list_pluck( $recent, 's' ) );
		$paced = array_slice( $recent, $time['from'] );
		$m     = array(
			'runs'      => count( $data['runs'] ),
			'like'      => count( $like ),
			'ready'     => count( $like ) >= self::MIN_RUNS,
			'secs'      => (int) round( self::median( $time['values'] ) ),
			'size'      => (int) round( self::median( wp_list_pluck( $recent, 'b' ) ) ),
			'files'     => (int) round( self::median( wp_list_pluck( $recent, 'f' ) ) ),
			'rows'      => (int) round( self::median( wp_list_pluck( $recent, 'r' ) ) ),
			'last'      => empty( $data['runs'] ) ? 0 : (int) $data['runs'][ count( $data['runs'] ) - 1 ]['t'],
			'since'     => empty( $data['runs'] ) ? 0 : (int) $data['runs'][0]['t'],
			'gap'       => 0,
			'steady'    => false,
			'growth'    => null,
			'days_left' => null,
			'fails'     => 0,
			'ok_rate'   => null,
			'dests'     => array(),
			'best_hour' => null,
			'pace'      => null,
		);
		if ( null !== $time['was'] && isset( $paced[0]['t'] ) ) {
			$m['pace'] = array(
				'was'   => (int) round( $time['was'] ),
				'since' => (int) $paced[0]['t'],
			);
		}

		// How often backups run here, learned from the scheduled ones.
		$times = array();
		foreach ( $data['runs'] as $run ) {
			if ( 'manual' !== $run['k'] && 'safety' !== $run['k'] ) {
				$times[] = (int) $run['t'];
			}
		}
		$times = array_slice( $times, -21 );
		$gaps  = array();
		$count = count( $times );
		for ( $i = 1; $i < $count; $i++ ) {
			$gaps[] = $times[ $i ] - $times[ $i - 1 ];
		}
		if ( count( $gaps ) >= 5 ) {
			$m['gap']    = (int) round( self::median( $gaps ) );
			$m['steady'] = $m['gap'] > 0 && ( self::spread( $gaps ) / $m['gap'] ) < 0.25;
		}

		// Which way the size of the site is heading (bytes a day).
		$points = array();
		foreach ( array_slice( $like, -40 ) as $run ) {
			$points[] = array( $run['t'] / DAY_IN_SECONDS, $run['b'] );
		}
		if ( count( $points ) >= 6 && ( $points[ count( $points ) - 1 ][0] - $points[0][0] ) >= 3 ) {
			$m['growth'] = self::slope( $points );
		}

		// Which way free space on the server is heading, measured at each backup.
		$points = array();
		foreach ( array_slice( $data['runs'], -40 ) as $run ) {
			if ( ! empty( $run['d'] ) ) {
				$points[] = array( $run['t'] / DAY_IN_SECONDS, $run['d'] );
			}
		}
		if ( count( $points ) >= 6 && ( $points[ count( $points ) - 1 ][0] - $points[0][0] ) >= 3 ) {
			$per_day = self::slope( $points );
			$free    = (float) $points[ count( $points ) - 1 ][1];
			$needed  = 2.0 * $m['size'] + 256 * MB_IN_BYTES;
			if ( $per_day < -1 * MB_IN_BYTES ) {
				$m['days_left'] = (int) max( 0, floor( ( $free - $needed ) / ( -1 * $per_day ) ) );
			}
		}

		// How reliable backups have been over the last 30 days.
		$good = 0;
		foreach ( $data['runs'] as $run ) {
			if ( $run['t'] > $now - 30 * DAY_IN_SECONDS ) {
				++$good;
			}
		}
		foreach ( $data['fails'] as $fail ) {
			if ( $fail['t'] > $now - 30 * DAY_IN_SECONDS && 'cancel' !== $fail['k'] ) {
				++$m['fails'];
			}
		}
		if ( ( $good + $m['fails'] ) > 0 ) {
			$m['ok_rate'] = $good / ( $good + $m['fails'] );
		}

		// Each destination: its usual speed, whether it is slowing, whether it is failing.
		foreach ( $data['ups'] as $dest => $list ) {
			$speeds = array();
			foreach ( $list as $up ) {
				if ( ! empty( $up[3] ) && $up[2] > 0 && $up[1] > 0 ) {
					$speeds[] = $up[1] / $up[2];
				}
			}
			$streak = 0;
			for ( $i = count( $list ) - 1; $i >= 0 && empty( $list[ $i ][3] ); $i-- ) {
				++$streak;
			}
			$info = array(
				'n'      => count( $list ),
				'speed'  => self::median( $speeds ),
				'secs'   => 0,
				'slower' => 1.0,
				'streak' => $streak,
			);
			if ( $info['speed'] > 0 && $m['size'] > 0 ) {
				$info['secs'] = (int) max( 1, round( $m['size'] / $info['speed'] ) );
			}
			if ( count( $speeds ) >= 8 ) {
				$before = self::median( array_slice( $speeds, 0, -3 ) );
				$lately = self::median( array_slice( $speeds, -3 ) );
				if ( $lately > 0 ) {
					$info['slower'] = $before / $lately;
				}
			}
			$m['dests'][ $dest ] = $info;
		}

		// The hour of the day the server does this work fastest, if it has been
		// seen at several. Only backups made at today's pace are compared:
		// setting old slow ones beside new quick ones says nothing about the hour.
		$by_hour = array();
		foreach ( $paced as $run ) {
			$by_hour[ (int) $run['h'] ][] = $run['b'] / max( 1, $run['s'] );
		}
		$hours = array();
		foreach ( $by_hour as $hour => $speeds ) {
			if ( count( $speeds ) >= 3 ) {
				$hours[ $hour ] = self::median( $speeds );
			}
		}
		if ( count( $hours ) >= 3 && min( $hours ) > 0 && ( max( $hours ) / min( $hours ) ) >= 1.5 ) {
			$m['best_hour'] = (int) array_search( max( $hours ), $hours, true );
		}

		$this->model = $m;
		return $m;
	}

	/**
	 * Is the newest backup normal for this site?
	 *
	 * @return array List of array( code, tone, text ). Empty means normal, or too early to say.
	 */
	public function verdict() {
		$like = $this->like_runs();
		$n    = count( $like );
		if ( $n < self::MIN_RUNS + 1 ) {
			return array();
		}
		$last    = $like[ $n - 1 ];
		$earlier = array_slice( $like, max( 0, $n - 31 ), -1 );
		$out     = array();
		$check   = array(
			'b' => array( -0.25, 0.40 ),
			'f' => array( -0.20, null ),
			'r' => array( -0.30, null ),
		);
		foreach ( $check as $col => $limits ) {
			$values = wp_list_pluck( $earlier, $col );
			$mid    = self::median( $values );
			if ( $mid <= 0 ) {
				continue;
			}
			$change = ( $last[ $col ] - $mid ) / $mid;
			$odd    = self::oddness( $last[ $col ], $values );
			if ( $change <= $limits[0] && $odd <= -4 ) {
				$pct = (int) round( abs( $change ) * 100 );
				if ( 'b' === $col ) {
					/* translators: 1: percentage, 2: size of the newest backup, 3: usual size */
					$text = sprintf( __( 'The newest backup is %1$d%% smaller than usual: %2$s, where this site normally comes to about %3$s. If nothing big was deleted on purpose, something may be missing from it.', 'dadsfam-backups' ), $pct, size_format( $last['b'], 1 ), size_format( $mid, 1 ) );
				} elseif ( 'f' === $col ) {
					/* translators: 1: number of files in the newest backup, 2: usual number of files */
					$text = sprintf( __( 'The newest backup holds %1$s files, where this site normally has about %2$s. If files were not removed on purpose, check that a folder has not gone missing.', 'dadsfam-backups' ), number_format_i18n( $last['f'] ), number_format_i18n( $mid ) );
				} else {
					/* translators: 1: number of database rows in the newest backup, 2: usual number */
					$text = sprintf( __( 'The newest backup holds %1$s database rows, where this site normally has about %2$s. If nothing was cleared out on purpose, a table may have been emptied.', 'dadsfam-backups' ), number_format_i18n( $last['r'] ), number_format_i18n( $mid ) );
				}
				$out[] = array( 'small_' . $col, 'warn', $text );
			} elseif ( null !== $limits[1] && $change >= $limits[1] && $odd >= 4 && ( $last[ $col ] - $mid ) >= 20 * MB_IN_BYTES ) {
				/* translators: 1: percentage, 2: size of the newest backup, 3: usual size */
				$out[] = array( 'big_b', 'info', sprintf( __( 'The newest backup is %1$d%% bigger than usual: %2$s against the usual %3$s. Worth a look if nothing large was added on purpose — a runaway log file or another plugin\'s archives are the usual cause.', 'dadsfam-backups' ), (int) round( $change * 100 ), size_format( $last['b'], 1 ), size_format( $mid, 1 ) ) );
			}
		}
		$time = self::settle( wp_list_pluck( $earlier, 's' ) );
		$secs = $time['values'];
		$mid  = self::median( $secs );
		if ( $mid > 0 && $last['s'] >= 2.5 * $mid && ( $last['s'] - $mid ) >= 20 && self::oddness( $last['s'], $secs ) >= 4 ) {
			/* translators: 1: how long the newest backup took, 2: how long backups usually take */
			$out[] = array( 'slow', 'info', sprintf( __( 'The newest backup took %1$s, where it usually takes %2$s. The server was busy or short of power at the time.', 'dadsfam-backups' ), self::span( $last['s'] ), self::span( $mid ) ) );
		}
		return $out;
	}

	/**
	 * A length of time in words.
	 *
	 * @param int|float $seconds Seconds.
	 * @return string
	 */
	public static function span( $seconds ) {
		$seconds = (int) round( $seconds );
		if ( $seconds < 90 ) {
			/* translators: %d: number of seconds */
			return sprintf( _n( '%d second', '%d seconds', max( 1, $seconds ), 'dadsfam-backups' ), max( 1, $seconds ) );
		}
		if ( $seconds < 90 * MINUTE_IN_SECONDS ) {
			$minutes = (int) round( $seconds / MINUTE_IN_SECONDS );
			/* translators: %d: number of minutes */
			return sprintf( _n( '%d minute', '%d minutes', $minutes, 'dadsfam-backups' ), $minutes );
		}
		if ( $seconds < 36 * HOUR_IN_SECONDS ) {
			$hours = (int) round( $seconds / HOUR_IN_SECONDS );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $hours, 'dadsfam-backups' ), $hours );
		}
		$days = (int) round( $seconds / DAY_IN_SECONDS );
		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $days, 'dadsfam-backups' ), $days );
	}

	/**
	 * A destination's name as the user knows it.
	 *
	 * @param string $key Destination key.
	 * @return string
	 */
	public static function dest_name( $key ) {
		if ( class_exists( 'DadsFam_Backups_Offsite' ) ) {
			$drivers = DadsFam_Backups_Offsite::instance()->drivers();
			if ( isset( $drivers[ $key ]['label'] ) ) {
				return DadsFam_Backups_Offsite::place_label( $key, (string) $drivers[ $key ]['label'] );
			}
		}
		return strtoupper( (string) $key );
	}

	/**
	 * What it has to say, most important first.
	 *
	 * @return array List of array( tone, title, text ). tone: good|info|warn|bad.
	 */
	public function insights() {
		$m   = $this->model();
		$out = array();
		$now = time();

		if ( ! $m['ready'] ) {
			$out[] = array(
				'info',
				__( 'Still learning this site', 'dadsfam-backups' ),
				/* translators: 1: backups seen so far, 2: backups needed */
				sprintf( __( 'It has seen %1$d of the %2$d backups it needs before it will say what is normal here. Nothing to do — it learns from every backup.', 'dadsfam-backups' ), (int) $m['like'], self::MIN_RUNS ),
			);
			return $out;
		}

		foreach ( $this->verdict() as $v ) {
			$out[] = array( $v[1], __( 'The newest backup is not like the others', 'dadsfam-backups' ), $v[2] );
		}

		foreach ( $m['dests'] as $key => $d ) {
			if ( $d['streak'] >= 2 ) {
				$out[] = array(
					'bad',
					/* translators: %s: destination name */
					sprintf( __( '%s is not taking copies', 'dadsfam-backups' ), self::dest_name( $key ) ),
					/* translators: 1: destination name, 2: number of uploads */
					sprintf( __( 'The last %2$d copies sent to %1$s did not arrive. Open Off-site and press “Test it” for %1$s: the test says what is wrong.', 'dadsfam-backups' ), self::dest_name( $key ), (int) $d['streak'] ),
				);
			} elseif ( $d['slower'] >= 2.5 ) {
				$out[] = array(
					'warn',
					/* translators: %s: destination name */
					sprintf( __( '%s has slowed down', 'dadsfam-backups' ), self::dest_name( $key ) ),
					/* translators: 1: destination name, 2: how many times slower */
					sprintf( __( 'The last three copies to %1$s took about %2$s times as long as they used to. Copies still arrive; the slowness is at the storage or on the line to it, not on this site.', 'dadsfam-backups' ), self::dest_name( $key ), number_format_i18n( $d['slower'], 1 ) ),
				);
			}
		}

		if ( null !== $m['days_left'] && $m['days_left'] < 30 ) {
			$out[] = array(
				$m['days_left'] < 7 ? 'bad' : 'warn',
				__( 'The server is running out of room', 'dadsfam-backups' ),
				/* translators: %s: length of time, e.g. "12 days" */
				sprintf( __( 'Free space has been shrinking at every backup. At this rate there is room for about %s more. Ask your host for more space, or clear out what is no longer needed.', 'dadsfam-backups' ), self::span( $m['days_left'] * DAY_IN_SECONDS ) ),
			);
		}

		// Only while a schedule is on: a site whose owner has switched automatic
		// backups off is not "overdue", it is doing what it was told.
		if ( $m['steady'] && $m['last'] > 0 && self::schedule_on() && ( $now - $m['last'] ) > max( 2.2 * $m['gap'], $m['gap'] + 2 * HOUR_IN_SECONDS ) ) {
			$out[] = array(
				'warn',
				__( 'A backup is overdue', 'dadsfam-backups' ),
				/* translators: 1: usual time between backups, 2: time since the last one */
				sprintf( __( 'Backups here normally run about every %1$s. The last one was %2$s ago.', 'dadsfam-backups' ), self::span( $m['gap'] ), self::span( $now - $m['last'] ) ),
			);
		}

		if ( empty( $out ) ) {
			$out[] = array( 'good', __( 'Everything looks normal', 'dadsfam-backups' ), __( 'The newest backup matches what this site usually produces, and every destination is taking copies.', 'dadsfam-backups' ) );
		}

		$out[] = array(
			'info',
			__( 'What is normal here', 'dadsfam-backups' ),
			/* translators: 1: time a backup takes, 2: size, 3: number of files, 4: number of backups learned from */
			sprintf( __( 'A backup of this site takes about %1$s and comes to about %2$s (%3$s files). Learned from %4$d backups.', 'dadsfam-backups' ), self::span( $m['secs'] ), size_format( $m['size'], 1 ), number_format_i18n( $m['files'] ), (int) $m['like'] ),
		);

		// Said only for a change worth the words: half as long again, or a third
		// off, and twenty seconds at least.
		if ( is_array( $m['pace'] ) && $m['secs'] > 0 && $m['pace']['was'] > 0 && abs( $m['secs'] - $m['pace']['was'] ) >= 20 && ( max( $m['secs'], $m['pace']['was'] ) / min( $m['secs'], $m['pace']['was'] ) ) >= 1.5 ) {
			$out[] = array(
				'info',
				$m['secs'] < $m['pace']['was'] ? __( 'Backups got quicker', 'dadsfam-backups' ) : __( 'Backups got slower', 'dadsfam-backups' ),
				/* translators: 1: date, 2: how long a backup takes now, 3: how long it used to take */
				sprintf( __( 'Since %1$s a backup here takes about %2$s. Before that it took about %3$s.', 'dadsfam-backups' ), wp_date( (string) get_option( 'date_format', 'j F Y' ), $m['pace']['since'] ), self::span( $m['secs'] ), self::span( $m['pace']['was'] ) ),
			);
		}

		if ( null !== $m['growth'] && $m['size'] > 0 ) {
			$month = $m['growth'] * 30;
			if ( abs( $month ) >= 0.02 * $m['size'] && abs( $month ) >= MB_IN_BYTES ) {
				$out[] = array(
					'info',
					$month > 0 ? __( 'The site is growing', 'dadsfam-backups' ) : __( 'The site is getting smaller', 'dadsfam-backups' ),
					/* translators: %s: size, e.g. "12 MB" */
					sprintf( $month > 0 ? __( 'Backups are getting bigger by about %s a month.', 'dadsfam-backups' ) : __( 'Backups are getting smaller by about %s a month.', 'dadsfam-backups' ), size_format( abs( $month ), 1 ) ),
				);
			}
		}

		foreach ( $m['dests'] as $key => $d ) {
			if ( $d['secs'] > 0 && $d['streak'] < 2 ) {
				$out[] = array(
					'info',
					self::dest_name( $key ),
					/* translators: 1: destination name, 2: length of time */
					sprintf( __( 'A copy to %1$s usually takes about %2$s.', 'dadsfam-backups' ), self::dest_name( $key ), self::span( $d['secs'] ) ),
				);
			}
		}

		if ( $m['steady'] ) {
			/* translators: %s: length of time between backups */
			$out[] = array( 'info', __( 'How often', 'dadsfam-backups' ), sprintf( __( 'Backups here run about every %s.', 'dadsfam-backups' ), self::span( $m['gap'] ) ) );
		}

		if ( $m['fails'] > 0 && null !== $m['ok_rate'] ) {
			$out[] = array(
				'info',
				__( 'Reliability', 'dadsfam-backups' ),
				/* translators: 1: number of failed backups, 2: percentage that succeeded */
				sprintf( _n( '%1$d backup did not finish in the last 30 days; %2$d%% did.', '%1$d backups did not finish in the last 30 days; %2$d%% did.', (int) $m['fails'], 'dadsfam-backups' ), (int) $m['fails'], (int) round( $m['ok_rate'] * 100 ) ),
			);
		}

		if ( null !== $m['best_hour'] ) {
			$out[] = array(
				'info',
				__( 'Fastest time of day', 'dadsfam-backups' ),
				/* translators: %s: time of day */
				sprintf( __( 'This server does a backup fastest at around %s. If backups ever get in the way of visitors, that is the hour to schedule them.', 'dadsfam-backups' ), gmdate( (string) get_option( 'time_format', 'H:i' ), $m['best_hour'] * HOUR_IN_SECONDS ) ),
			);
		}

		return $out;
	}

	/**
	 * When the next automatic backup is booked for, by this plugin or by an
	 * add-on that schedules backups. 0 if none is.
	 *
	 * @return int
	 */
	public static function next_booked() {
		$free = (int) wp_next_scheduled( 'dadsfam_backups_scheduled_backup' );
		/** This filter is documented in includes/class-dfb-rest.php */
		$addon = (int) apply_filters( 'dadsfam_backups_addon_next_scheduled', 0 );
		$all   = array_filter( array( $free, $addon ) );
		return $all ? (int) min( $all ) : 0;
	}

	/**
	 * Whether automatic backups are switched on at all.
	 *
	 * @return bool
	 */
	public static function schedule_on() {
		$settings = dadsfam_backups_get_settings();
		return ! empty( $settings['schedule_enabled'] ) || self::next_booked() > 0;
	}

	/**
	 * One line for the Home screen.
	 *
	 * @return array { tone, text }
	 */
	public function headline() {
		$insights = $this->insights();
		$first    = $insights[0];
		return array(
			'tone' => $first[0],
			'text' => $first[1],
		);
	}
}

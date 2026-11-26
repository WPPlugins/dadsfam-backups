<?php
/**
 * Autopilot — the part that answers questions.
 *
 * Type a question in plain English and get an answer about THIS site's
 * backups, worked out on this server from this site's own figures. Nothing
 * is sent to any outside service and there is no language model behind it.
 *
 * How it works, in full:
 *
 * - It knows a fixed set of subjects (see subjects()). Each has a few words
 *   people use when they ask about it.
 * - A question is cut into words, common words are dropped, and words that
 *   mean the same are folded together ("put back", "recover" → "restore").
 * - Each subject is scored by how many of the question's words it shares,
 *   with rare words counting for more than common ones.
 * - It learns: a thumbs-up makes the words of that question count for more
 *   towards that subject on this site, a thumbs-down for less, and picking
 *   one of the "did you mean" choices teaches it a new way of asking.
 * - When it is not sure, it says so and offers the nearest subjects instead
 *   of guessing. Questions it could not answer are kept on this site only,
 *   so the gaps can be seen.
 *
 * The matching works on English words. On a site in another language the
 * answers are translated, but questions are best asked in English.
 *
 * @package DadsFam_Backups
 * @since   2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Questions and answers.
 */
class DadsFam_Backups_Assistant {

	/**
	 * Figures gathered once per question.
	 *
	 * @var array|null
	 */
	private static $facts = null;

	/* ----------------------------------------------------------------- */
	/* What it knows about                                               */
	/* ----------------------------------------------------------------- */

	/**
	 * The subjects: key => array( question as shown, words people use ).
	 * The words are matching data, not text shown to anyone, so they are not
	 * translated.
	 *
	 * @return array
	 */
	public static function subjects() {
		return array(
			'safe'     => array( __( 'Is my site safe?', 'dadsfam-backups' ), 'safe protected protection covered secure ok okay status fine worry everything alright' ),
			'last'     => array( __( 'When was the last backup?', 'dadsfam-backups' ), 'last latest newest recent previous when made ran backup ago' ),
			'next'     => array( __( 'When is the next backup?', 'dadsfam-backups' ), 'next upcoming due when booked scheduled automatic run again' ),
			'failed'   => array( __( 'Why did my backup fail?', 'dadsfam-backups' ), 'why fail failed failure error broken stopped stuck wrong problem crash incomplete finish keeps getting' ),
			'restore'  => array( __( 'How do I restore my site?', 'dadsfam-backups' ), 'restore recover undo revert how put site back earlier yesterday broke update' ),
			'where'    => array( __( 'Where are my backups kept?', 'dadsfam-backups' ), 'where kept stored location find folder saved copies live held' ),
			'offsite'  => array( __( 'Are my off-site copies working?', 'dadsfam-backups' ), 'offsite cloud gdrive onedrive s3 ftp sftp remote upload uploading copies working arrive sent destination storage connected' ),
			'duration' => array( __( 'How long does a backup take?', 'dadsfam-backups' ), 'duration long take takes time minutes seconds quick' ),
			'size'     => array( __( 'How big is a backup?', 'dadsfam-backups' ), 'size big large mb gb megabytes gigabytes files rows weigh' ),
			'space'    => array( __( 'How much room is left on the server?', 'dadsfam-backups' ), 'space room disk full left free hosting quota storage run out filling' ),
			'growing'  => array( __( 'Is my site growing?', 'dadsfam-backups' ), 'growing growth bigger larger trend increasing shrinking month getting' ),
			'included' => array( __( 'What is in a backup?', 'dadsfam-backups' ), 'included include contents contain what inside everything database plugins themes uploads media core whole' ),
			'exclude'  => array( __( 'How do I leave something out of a backup?', 'dadsfam-backups' ), 'exclude leave out skip ignore omit folder file cache except without' ),
			'schedule' => array( __( 'How do I change when backups run?', 'dadsfam-backups' ), 'schedule change often daily weekly monthly hourly time automatic automatically set frequency turn every make night' ),
			'download' => array( __( 'How do I download a backup to my computer?', 'dadsfam-backups' ), 'download computer pc laptop save local copy zip get file link' ),
			'move'     => array( __( 'How do I move my site to another host?', 'dadsfam-backups' ), 'move migrate migration transfer clone copy another new host hosting server domain staging import' ),
			'hacked'   => array( __( 'My site has been hacked — what do I do?', 'dadsfam-backups' ), 'hacked hack malware virus infected attacked compromised spam defaced' ),
			'email'    => array( __( 'Why do I not get backup emails?', 'dadsfam-backups' ), 'email emails mail notification notifications notify alert alerts receive inbox message' ),
			'slow'     => array( __( 'Backups slow my site down — what can I do?', 'dadsfam-backups' ), 'slow slows sluggish heavy load cpu visitors gentle performance busy lag speed faster' ),
			'cron'     => array( __( 'Why have automatic backups stopped?', 'dadsfam-backups' ), 'automatic stopped not running missed skipped cron scheduler never no backups happening overdue' ),
			'cancel'   => array( __( 'How do I stop a backup that is running?', 'dadsfam-backups' ), 'stop cancel abort halt running kill end pause' ),
			'verify'   => array( __( 'How do I know a backup is good?', 'dadsfam-backups' ), 'verify verified check good corrupt corrupted damaged valid test trust works intact integrity' ),
			'keep'     => array( __( 'How many backups are kept?', 'dadsfam-backups' ), 'keep kept many retention old older delete remove oldest limit number history prune' ),
			'fixed'    => array( __( 'What has Autopilot put right?', 'dadsfam-backups' ), 'autopilot fixed fix repaired repair put right itself did done healed mended' ),
			'learned'  => array( __( 'What has Autopilot learned about this site?', 'dadsfam-backups' ), 'autopilot learned learn know knows normal usual typical noticed insight about site' ),
			'how'      => array( __( 'How does Autopilot work? Is it real AI?', 'dadsfam-backups' ), 'autopilot ai artificial intelligence real chatgpt gpt claude model robot works work how data private privacy send sent anywhere trained training' ),
			'help'     => array( __( 'What can I ask?', 'dadsfam-backups' ), 'help ask questions hello hi hey what can you do examples' ),
		);
	}

	/**
	 * Words that help choose between subjects but cannot settle one alone:
	 * "when", "how", "backup" are in nearly every question.
	 *
	 * @var string
	 */
	const WEAK = ' what how why when where which who backup site ';

	/**
	 * Words that carry no meaning for matching.
	 *
	 * @var string
	 */
	const FILLER = ' a an the is are was were be been am do does did my our your i we you it its this that these those of to in on at for with and or but if so as by from me us can could should would will shall have has had please tell show give want need there here just really very any some all get got about into than then them they he she up one ';

	/**
	 * Cut a question into the words that matter.
	 *
	 * @param string $text Question.
	 * @return array Words, repeats kept.
	 */
	public static function words( $text ) {
		$text = ' ' . strtolower( remove_accents( wp_strip_all_tags( (string) $text ) ) ) . ' ';
		$text = str_replace( array( "'", '’' ), '', $text );
		$text = preg_replace( '/[^a-z0-9]+/', ' ', $text );
		// Phrases first, then single words that mean the same.
		$phrases = array(
			' off site '      => ' offsite ',
			' google drive '  => ' gdrive ',
			' one drive '     => ' onedrive ',
			' back up '       => ' backup ',
			' backed up '     => ' backup safe ',
			' backing up '    => ' backup ',
			' put back '      => ' restore ',
			' roll back '     => ' restore ',
			' rollback '      => ' restore ',
			' bring back '    => ' restore ',
			' go back '       => ' restore ',
			' how long '      => ' duration long ',
			' how big '       => ' size big ',
			' how much '      => ' much ',
			' how many '      => ' many ',
			' how often '     => ' often schedule ',
			' what time '     => ' when schedule ',
			' not working '   => ' broken ',
			' went wrong '    => ' failed ',
			' gone wrong '    => ' failed ',
			' didnt work '    => ' failed ',
			' did not work '  => ' failed ',
			' doesnt work '   => ' broken ',
			' does not work ' => ' broken ',
			' leave out '     => ' exclude ',
			' left out '      => ' exclude ',
			' run out '       => ' full ',
			' running out '   => ' full ',
			' turn on '       => ' schedule turn ',
			' wp cron '       => ' cron ',
			' taken over '    => ' hacked ',
			' last night '    => ' ',
		);
		$text    = str_replace( array_keys( $phrases ), array_values( $phrases ), $text );
		$same    = array(
			'backups'       => 'backup',
			'recover'       => 'restore',
			'recovery'      => 'restore',
			'restoring'     => 'restore',
			'restored'      => 'restore',
			'revert'        => 'restore',
			'failing'       => 'failed',
			'fails'         => 'failed',
			'fail'          => 'failed',
			'failure'       => 'failed',
			'errors'        => 'error',
			'crashed'       => 'crash',
			'cloud'         => 'offsite',
			'remote'        => 'offsite',
			'dropbox'       => 'offsite',
			'amazon'        => 's3',
			'migrate'       => 'move',
			'migration'     => 'move',
			'transfer'      => 'move',
			'clone'         => 'move',
			'emails'        => 'email',
			'mail'          => 'email',
			'scheduled'     => 'schedule',
			'scheduling'    => 'schedule',
			'downloading'   => 'download',
			'stored'        => 'kept',
			'slower'        => 'slow',
			'slowing'       => 'slow',
			'excluding'     => 'exclude',
			'excluded'      => 'exclude',
			'skip'          => 'exclude',
			'grow'          => 'growing',
			'grows'         => 'growing',
			'grown'         => 'growing',
			'hack'          => 'hacked',
			'verification'  => 'verify',
			'corrupted'     => 'corrupt',
			'storage'       => 'space',
			'automatically' => 'automatic',
			'auto'          => 'automatic',
			'protected'     => 'safe',
			'secure'        => 'safe',
			'repaired'      => 'fixed',
			'fix'           => 'fixed',
			'learnt'        => 'learned',
			'website'       => 'site',
			'websites'      => 'site',
			'blog'          => 'site',
			'day'           => 'daily',
			'everyday'      => 'daily',
			'week'          => 'weekly',
			'month'         => 'monthly',
			'hour'          => 'hourly',
			'work'          => 'working',
			'works'         => 'working',
			'worked'        => 'working',
			'upload'        => 'uploading',
			'uploaded'      => 'uploading',
			'copy'          => 'copies',
			'deleted'       => 'delete',
			'deletes'       => 'delete',
			'cancelled'     => 'cancel',
			'canceled'      => 'cancel',
			'stuck'         => 'failed',
			'hosting'       => 'host',
		);
		$out     = array();
		foreach ( explode( ' ', trim( $text ) ) as $word ) {
			if ( '' === $word || false !== strpos( self::FILLER, ' ' . $word . ' ' ) ) {
				continue;
			}
			$out[] = isset( $same[ $word ] ) ? $same[ $word ] : $word;
		}
		return $out;
	}

	/**
	 * Score every subject against a question.
	 *
	 * @param array $words Words of the question.
	 * @return array subject => score, best first.
	 */
	private static function score( array $words ) {
		$subjects = self::subjects();
		$docs     = array();
		$seen_in  = array();
		foreach ( $subjects as $key => $subject ) {
			$doc          = array_count_values( array_merge( self::words( $subject[0] ), self::words( $subject[1] ) ) );
			$docs[ $key ] = $doc;
			foreach ( array_keys( $doc ) as $word ) {
				$seen_in[ $word ] = isset( $seen_in[ $word ] ) ? $seen_in[ $word ] + 1 : 1;
			}
		}
		$learned = self::learned();
		$total   = count( $subjects );
		$asked   = array_unique( $words );
		$strong  = array();
		foreach ( $asked as $word ) {
			if ( false === strpos( self::WEAK, ' ' . $word . ' ' ) ) {
				$strong[] = $word;
			}
		}
		if ( empty( $strong ) ) {
			// Nothing but everyday words ("when", "backup"): let them offer
			// choices. ask() never answers these outright.
			$strong = $asked;
		}
		$scores = array();
		foreach ( $docs as $key => $doc ) {
			$score = 0.0;
			$hit   = 0;
			foreach ( $asked as $word ) {
				$taught = isset( $learned[ $key ][ $word ] ) ? (float) $learned[ $key ][ $word ] : 0.0;
				$known  = isset( $doc[ $word ] );
				if ( $known ) {
					// A word few subjects use says more than a word many use.
					$score += log( 1 + $total / $seen_in[ $word ] ) * ( $doc[ $word ] / ( $doc[ $word ] + 1.0 ) );
				}
				$score += $taught;
				// Does this word speak for this subject? Yes if the subject
				// knows it or the site has taught it; no if the site has
				// taught firmly against it.
				if ( in_array( $word, $strong, true ) && ( ( $known && $taught > -0.6 ) || $taught >= 0.4 ) ) {
					++$hit;
				}
			}
			$scores[ $key ] = array(
				$score / ( 1.0 + 0.12 * count( $asked ) ),
				$hit,
				empty( $strong ) ? 0.0 : $hit / count( $strong ),
			);
		}
		uasort(
			$scores,
			static function ( $a, $b ) {
				return $b[0] <=> $a[0];
			}
		);
		return $scores;
	}

	/**
	 * What this site has taught it: subject => word => weight.
	 *
	 * @return array
	 */
	private static function learned() {
		$ask = DadsFam_Backups_Brain::instance()->get( 'ask' );
		return ( isset( $ask['w'] ) && is_array( $ask['w'] ) ) ? $ask['w'] : array();
	}

	/* ----------------------------------------------------------------- */
	/* Asking, and learning from the answer                              */
	/* ----------------------------------------------------------------- */

	/**
	 * Answer a question.
	 *
	 * @param string $question The question as typed.
	 * @return array { q, subject, title, text, link, sure, choices }
	 */
	public static function ask( $question ) {
		$question = trim( substr( wp_strip_all_tags( (string) $question ), 0, 160 ) );
		$words    = self::words( $question );
		$subjects = self::subjects();
		$scores   = empty( $words ) ? array() : self::score( $words );
		$keys     = array_keys( $scores );
		$best     = isset( $keys[0] ) ? (float) $scores[ $keys[0] ][0] : 0.0;
		$second   = isset( $keys[1] ) ? (float) $scores[ $keys[1] ][0] : 0.0;
		// Sure only when the best subject is clearly ahead AND it accounts for
		// at least half of what was asked. One familiar word in a question
		// about something else is not an answer.
		$sure = $best >= 0.4 && ( $best - $second ) >= 0.12 * $best && $scores[ $keys[0] ][1] >= 1 && $scores[ $keys[0] ][2] >= 0.5;
		if ( $sure ) {
			// A question made only of everyday words is never answered outright.
			$sure = false;
			foreach ( $words as $word ) {
				if ( false === strpos( self::WEAK, ' ' . $word . ' ' ) ) {
					$sure = true;
					break;
				}
			}
		}
		$out = array(
			'q'       => $question,
			'subject' => '',
			'title'   => '',
			'text'    => '',
			'link'    => null,
			'sure'    => $sure,
			'choices' => array(),
		);
		// A question this site has already been told the answer to.
		$told = self::told();
		$mark = self::mark( $words );
		if ( '' !== $mark && isset( $told[ $mark ], $subjects[ $told[ $mark ] ] ) ) {
			$out['sure'] = true;
			return array_merge( $out, self::answer( $told[ $mark ] ) );
		}
		if ( $sure ) {
			return array_merge( $out, self::answer( $keys[0] ) );
		}
		foreach ( array_slice( $keys, 0, 3 ) as $key ) {
			if ( $scores[ $key ][0] > 0.15 && $scores[ $key ][1] >= 1 ) {
				$out['choices'][] = array( $key, $subjects[ $key ][0] );
			}
		}
		if ( '' !== $question ) {
			self::remember_miss( $question );
		}
		$out['text'] = empty( $out['choices'] )
			? __( 'It does not have an answer for that yet. It answers questions about backups, restoring, off-site copies, schedules and space on the server — try one of the examples.', 'dadsfam-backups' )
			: __( 'It is not sure which of these you mean:', 'dadsfam-backups' );
		return $out;
	}

	/**
	 * The answer on one subject.
	 *
	 * @param string $key Subject.
	 * @return array { subject, title, text, link }
	 */
	public static function answer( $key ) {
		$subjects = self::subjects();
		$key      = sanitize_key( (string) $key );
		if ( ! isset( $subjects[ $key ] ) ) {
			return array(
				'subject' => '',
				'title'   => '',
				'text'    => '',
				'link'    => null,
			);
		}
		$reply = call_user_func( array( __CLASS__, 'say_' . $key ) );
		return array(
			'subject' => $key,
			'title'   => $subjects[ $key ][0],
			'text'    => $reply[0],
			'link'    => isset( $reply[1] ) ? array( $reply[1], $reply[2] ) : null,
		);
	}

	/**
	 * Learn from a thumbs-up, a thumbs-down, or a "did you mean" choice.
	 *
	 * @param string $question The question that was asked.
	 * @param string $key      The subject it was about.
	 * @param bool   $good     Whether that subject was right.
	 */
	public static function teach( $question, $key, $good ) {
		$subjects = self::subjects();
		$key      = sanitize_key( (string) $key );
		$words    = array_unique( self::words( $question ) );
		if ( ! isset( $subjects[ $key ] ) || empty( $words ) ) {
			return;
		}
		$brain = DadsFam_Backups_Brain::instance();
		$ask   = $brain->get( 'ask' );
		$ask   = is_array( $ask ) ? $ask : array();
		$w     = ( isset( $ask['w'][ $key ] ) && is_array( $ask['w'][ $key ] ) ) ? $ask['w'][ $key ] : array();
		foreach ( $words as $word ) {
			$now        = isset( $w[ $word ] ) ? (float) $w[ $word ] : 0.0;
			$w[ $word ] = max( -1.5, min( 2.5, $now + ( $good ? 0.45 : -0.35 ) ) );
		}
		if ( count( $w ) > 80 ) {
			// Keep the words that matter most.
			uasort(
				$w,
				static function ( $a, $b ) {
					return abs( $b ) <=> abs( $a );
				}
			);
			$w = array_slice( $w, 0, 80, true );
		}
		$ask['w'][ $key ] = $w;
		// Remember the question itself too, so the same question gets the
		// same answer next time; a thumbs-down takes that back.
		$told = ( isset( $ask['x'] ) && is_array( $ask['x'] ) ) ? $ask['x'] : array();
		$mark = self::mark( $words );
		if ( $good ) {
			unset( $told[ $mark ] );
			$told[ $mark ] = $key;
			$told          = array_slice( $told, -60, null, true );
		} elseif ( isset( $told[ $mark ] ) && $told[ $mark ] === $key ) {
			unset( $told[ $mark ] );
		}
		$ask['x']    = $told;
		$ask['up']   = ( isset( $ask['up'] ) ? (int) $ask['up'] : 0 ) + ( $good ? 1 : 0 );
		$ask['down'] = ( isset( $ask['down'] ) ? (int) $ask['down'] : 0 ) + ( $good ? 0 : 1 );
		if ( $good && ! empty( $ask['miss'] ) ) {
			// It has now been taught this one: it is no longer a gap.
			$ask['miss'] = array_values( array_diff( (array) $ask['miss'], array( $question ) ) );
		}
		$brain->set( 'ask', $ask );
	}

	/**
	 * One mark for a question, whatever order its words came in.
	 *
	 * @param array $words Folded words.
	 * @return string
	 */
	private static function mark( array $words ) {
		$words = array_values( array_unique( $words ) );
		sort( $words, SORT_STRING );
		return 'q ' . implode( ' ', $words );
	}

	/**
	 * Questions this site has been told the answer to.
	 *
	 * @return array Mark => subject.
	 */
	private static function told() {
		$ask = DadsFam_Backups_Brain::instance()->get( 'ask' );
		return ( is_array( $ask ) && isset( $ask['x'] ) && is_array( $ask['x'] ) ) ? $ask['x'] : array();
	}

	/**
	 * Keep a question it could not answer, on this site only.
	 *
	 * @param string $question The question.
	 */
	private static function remember_miss( $question ) {
		$brain = DadsFam_Backups_Brain::instance();
		$ask   = $brain->get( 'ask' );
		$ask   = is_array( $ask ) ? $ask : array();
		$miss  = ( isset( $ask['miss'] ) && is_array( $ask['miss'] ) ) ? $ask['miss'] : array();
		if ( ! in_array( $question, $miss, true ) ) {
			$miss[]      = $question;
			$ask['miss'] = array_slice( $miss, -20 );
			$brain->set( 'ask', $ask );
		}
	}

	/**
	 * Questions it could not answer.
	 *
	 * @return array
	 */
	public static function misses() {
		$ask = DadsFam_Backups_Brain::instance()->get( 'ask' );
		return ( isset( $ask['miss'] ) && is_array( $ask['miss'] ) ) ? array_values( $ask['miss'] ) : array();
	}

	/**
	 * How much it has been taught on this site.
	 *
	 * @return array { up, down, words }
	 */
	public static function taught() {
		$ask   = DadsFam_Backups_Brain::instance()->get( 'ask' );
		$words = 0;
		foreach ( self::learned() as $list ) {
			$words += count( $list );
		}
		return array(
			'up'    => isset( $ask['up'] ) ? (int) $ask['up'] : 0,
			'down'  => isset( $ask['down'] ) ? (int) $ask['down'] : 0,
			'words' => $words,
		);
	}

	/* ----------------------------------------------------------------- */
	/* The answers                                                       */
	/* ----------------------------------------------------------------- */

	/**
	 * The site's own figures, gathered once.
	 *
	 * @return array
	 */
	private static function facts() {
		if ( null === self::$facts ) {
			$health = DadsFam_Backups_Operations::get_health();
			$usage  = DadsFam_Backups_Operations::get_storage_usage();
			$sched  = DadsFam_Backups_Operations::get_schedule();
			$dests  = array();
			if ( class_exists( 'DadsFam_Backups_Offsite' ) ) {
				foreach ( array_keys( (array) DadsFam_Backups_Offsite::instance()->enabled_destinations() ) as $key ) {
					$dests[ $key ] = DadsFam_Backups_Brain::dest_name( $key );
				}
			}
			self::$facts = array(
				'health' => is_array( $health ) ? $health : array(),
				'usage'  => is_array( $usage ) ? $usage : array(),
				'sched'  => is_array( $sched ) ? $sched : array(),
				'model'  => DadsFam_Backups_Brain::instance()->model(),
				'dests'  => $dests,
			);
		}
		return self::$facts;
	}

	/**
	 * Address of one of the plugin's screens.
	 *
	 * @param string $tab  Tab.
	 * @param string $view View inside it.
	 * @return string
	 */
	public static function url( $tab = 'dashboard', $view = '' ) {
		$url = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . ( 'dashboard' === $tab ? '' : '&tab=' . $tab ) );
		return ( '' !== $view ) ? $url . '&view=' . $view : $url;
	}

	/**
	 * "3 hours ago", from a timestamp.
	 *
	 * @param int $then Timestamp.
	 * @return string
	 */
	private static function ago( $then ) {
		/* translators: %s: length of time, e.g. "3 hours" */
		return sprintf( __( '%s ago', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( max( 1, time() - (int) $then ) ) );
	}

	/**
	 * Is my site safe?
	 *
	 * @return array
	 */
	private static function say_safe() {
		$f    = self::facts();
		$last = isset( $f['health']['last_backup_at'] ) ? (int) $f['health']['last_backup_at'] : 0;
		$off  = isset( $f['usage']['offsite_copies'] ) ? (int) $f['usage']['offsite_copies'] : 0;
		if ( $last <= 0 ) {
			return array( __( 'Not yet — there is no backup of this site. Press Back Up Now on the Home screen; it takes a minute or two.', 'dadsfam-backups' ), __( 'Open Home', 'dadsfam-backups' ), self::url() );
		}
		if ( $off > 0 ) {
			/* translators: 1: "3 hours ago", 2: number of off-site copies */
			return array( sprintf( _n( 'Yes. The newest backup was made %1$s, and %2$d copy is kept away from this server, so losing the server would not lose the backup.', 'Yes. The newest backup was made %1$s, and %2$d copies are kept away from this server, so losing the server would not lose the backups.', $off, 'dadsfam-backups' ), self::ago( $last ), $off ) );
		}
		/* translators: %s: "3 hours ago" */
		return array( sprintf( __( 'Partly. The newest backup was made %s, but every copy sits on the same server as the site. If the server is lost, so are the backups. Connect Google Drive or OneDrive on the Off-site screen — one click, no keys.', 'dadsfam-backups' ), self::ago( $last ) ), __( 'Open Off-site', 'dadsfam-backups' ), self::url( 'offsite' ) );
	}

	/**
	 * When was the last backup?
	 *
	 * @return array
	 */
	private static function say_last() {
		$f    = self::facts();
		$last = isset( $f['health']['last_backup_at'] ) ? (int) $f['health']['last_backup_at'] : 0;
		if ( $last <= 0 ) {
			return array( __( 'There has not been one yet. Press Back Up Now on the Home screen.', 'dadsfam-backups' ), __( 'Open Home', 'dadsfam-backups' ), self::url() );
		}
		/* translators: 1: "3 hours ago", 2: date and time */
		return array( sprintf( __( '%1$s — on %2$s.', 'dadsfam-backups' ), ucfirst( self::ago( $last ) ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) ), __( 'See all backups', 'dadsfam-backups' ), self::url( 'backups' ) );
	}

	/**
	 * When is the next backup?
	 *
	 * @return array
	 */
	private static function say_next() {
		$f    = self::facts();
		$next = isset( $f['health']['next_scheduled_at'] ) ? (int) $f['health']['next_scheduled_at'] : 0;
		if ( $next <= 0 ) {
			return array( __( 'No automatic backup is booked. Switch a schedule on, on the Schedule screen, and backups will run by themselves.', 'dadsfam-backups' ), __( 'Open Schedule', 'dadsfam-backups' ), self::url( 'schedule' ) );
		}
		/* translators: %s: date and time */
		return array( sprintf( __( 'The next automatic backup is booked for %s.', 'dadsfam-backups' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ), __( 'Open Schedule', 'dadsfam-backups' ), self::url( 'schedule' ) );
	}

	/**
	 * Why did my backup fail?
	 *
	 * @return array
	 */
	private static function say_failed() {
		$fails = DadsFam_Backups_Brain::instance()->get( 'fails' );
		$fail  = empty( $fails ) ? null : $fails[ count( $fails ) - 1 ];
		if ( null === $fail || $fail['t'] < time() - 30 * DAY_IN_SECONDS ) {
			return array( __( 'No backup has failed in the last 30 days. If something else looks wrong, the activity list shows everything the plugin has done.', 'dadsfam-backups' ), __( 'Open Activity', 'dadsfam-backups' ), self::url( 'help', 'activity' ) );
		}
		$why  = array(
			'memory' => __( 'the server ran out of memory part-way through. Choosing Gentle under Settings → Speed & server does the same work in smaller steps and usually cures it.', 'dadsfam-backups' ),
			'time'   => __( 'a step kept running into the server\'s time limit. Choosing Gentle under Settings → Speed & server does the same work in smaller steps and usually cures it.', 'dadsfam-backups' ),
			'disk'   => __( 'the server ran out of room while the backup was being written. Free up space or ask your host for more.', 'dadsfam-backups' ),
			'zip'    => __( 'this server is missing the ZIP support backups need. Ask your host to switch on the PHP "zip" extension.', 'dadsfam-backups' ),
			'db'     => __( 'the database stopped answering part-way through. That is usually a passing fault on the server; a second try normally works.', 'dadsfam-backups' ),
			'cancel' => __( 'it was cancelled.', 'dadsfam-backups' ),
			'other'  => __( 'the server reported this:', 'dadsfam-backups' ) . ' ' . $fail['m'],
		);
		$kind = isset( $why[ $fail['k'] ] ) ? $fail['k'] : 'other';
		/* translators: 1: "3 hours ago", 2: the reason */
		return array( sprintf( __( 'The last failure was %1$s: %2$s', 'dadsfam-backups' ), self::ago( $fail['t'] ), $why[ $kind ] ), __( 'Open Activity', 'dadsfam-backups' ), self::url( 'help', 'activity' ) );
	}

	/**
	 * How do I restore?
	 *
	 * @return array
	 */
	private static function say_restore() {
		return array( __( 'Open Backups, find the one made just before things went wrong, and press Restore. It asks you to confirm, keeps a safety copy of the site as it is now, then puts everything back. It takes a few minutes, and you can undo it with the safety copy.', 'dadsfam-backups' ), __( 'Open Backups', 'dadsfam-backups' ), self::url( 'backups' ) );
	}

	/**
	 * Where are my backups kept?
	 *
	 * @return array
	 */
	private static function say_where() {
		$f     = self::facts();
		$local = isset( $f['usage']['count'] ) ? (int) $f['usage']['count'] : 0;
		$off   = isset( $f['usage']['offsite_copies'] ) ? (int) $f['usage']['offsite_copies'] : 0;
		if ( empty( $f['dests'] ) ) {
			/* translators: %d: number of backups */
			return array( sprintf( _n( '%d backup is kept on this server, in a private folder nobody can download from. Nothing is kept anywhere else yet — connect storage on the Off-site screen so a lost server does not mean a lost backup.', '%d backups are kept on this server, in a private folder nobody can download from. Nothing is kept anywhere else yet — connect storage on the Off-site screen so a lost server does not mean lost backups.', $local, 'dadsfam-backups' ), $local ), __( 'Open Off-site', 'dadsfam-backups' ), self::url( 'offsite' ) );
		}
		/* translators: 1: number on this server, 2: number of off-site copies, 3: list of destinations */
		return array( sprintf( __( 'On this server: %1$d. Away from this server: %2$d, in %3$s.', 'dadsfam-backups' ), $local, $off, implode( ', ', $f['dests'] ) ), __( 'Open Off-site', 'dadsfam-backups' ), self::url( 'offsite' ) );
	}

	/**
	 * Are my off-site copies working?
	 *
	 * @return array
	 */
	private static function say_offsite() {
		$f = self::facts();
		if ( empty( $f['dests'] ) ) {
			return array( __( 'No off-site storage is connected, so every backup sits on the same server as the site. Connect Google Drive or OneDrive on the Off-site screen — one click, no keys.', 'dadsfam-backups' ), __( 'Open Off-site', 'dadsfam-backups' ), self::url( 'offsite' ) );
		}
		$lines = array();
		foreach ( $f['dests'] as $key => $name ) {
			$d = isset( $f['model']['dests'][ $key ] ) ? $f['model']['dests'][ $key ] : null;
			if ( null === $d || 0 === (int) $d['n'] ) {
				/* translators: %s: destination name */
				$lines[] = sprintf( __( '%s: connected; no copy has been sent since Autopilot started watching.', 'dadsfam-backups' ), $name );
			} elseif ( $d['streak'] >= 1 ) {
				/* translators: 1: destination name, 2: number of failed uploads */
				$lines[] = sprintf( _n( '%1$s: the last copy did not arrive (%2$d in a row). Press “Test it” on the Off-site screen.', '%1$s: the last copies did not arrive (%2$d in a row). Press “Test it” on the Off-site screen.', (int) $d['streak'], 'dadsfam-backups' ), $name, (int) $d['streak'] );
			} else {
				/* translators: %s: destination name */
				$lines[] = sprintf( __( '%s: working — the last copy arrived.', 'dadsfam-backups' ), $name );
			}
		}
		$waiting = isset( $f['usage']['offsite_pending'] ) ? (int) $f['usage']['offsite_pending'] : 0;
		if ( $waiting > 0 ) {
			/* translators: %d: number of backups waiting */
			$lines[] = sprintf( _n( '%d backup is waiting to be sent.', '%d backups are waiting to be sent.', $waiting, 'dadsfam-backups' ), $waiting );
		}
		return array( implode( ' ', $lines ), __( 'Open Off-site', 'dadsfam-backups' ), self::url( 'offsite' ) );
	}

	/**
	 * How long does a backup take?
	 *
	 * @return array
	 */
	private static function say_duration() {
		$f = self::facts();
		if ( ! $f['model']['ready'] ) {
			return array( __( 'It has not seen enough backups of this site to say yet. Most sites take from a few seconds to a few minutes; you can close the page while one runs.', 'dadsfam-backups' ) );
		}
		/* translators: %s: length of time */
		$text = sprintf( __( 'On this site, about %s.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( $f['model']['secs'] ) );
		foreach ( $f['model']['dests'] as $key => $d ) {
			if ( $d['secs'] > 0 ) {
				/* translators: 1: destination name, 2: length of time */
				$text .= ' ' . sprintf( __( 'Sending the copy to %1$s then takes about %2$s.', 'dadsfam-backups' ), DadsFam_Backups_Brain::dest_name( $key ), DadsFam_Backups_Brain::span( $d['secs'] ) );
			}
		}
		return array( $text );
	}

	/**
	 * How big is a backup?
	 *
	 * @return array
	 */
	private static function say_size() {
		$f = self::facts();
		if ( ! $f['model']['ready'] ) {
			return array( __( 'It has not seen enough backups of this site to say what is usual yet. Each backup\'s size is shown on the Backups screen.', 'dadsfam-backups' ), __( 'Open Backups', 'dadsfam-backups' ), self::url( 'backups' ) );
		}
		/* translators: 1: size, 2: number of files, 3: number of database rows */
		return array( sprintf( __( 'A backup of this site comes to about %1$s: %2$s files and %3$s database rows, packed into one file.', 'dadsfam-backups' ), size_format( $f['model']['size'], 1 ), number_format_i18n( $f['model']['files'] ), number_format_i18n( $f['model']['rows'] ) ) );
	}

	/**
	 * How much room is left?
	 *
	 * @return array
	 */
	private static function say_space() {
		$f    = self::facts();
		$free = isset( $f['health']['disk_free_human'] ) ? (string) $f['health']['disk_free_human'] : '';
		$used = isset( $f['usage']['human'] ) ? (string) $f['usage']['human'] : '';
		if ( '' === $free ) {
			return array( __( 'This hosting does not say how much room is free. The Health check screen shows what the backups themselves take up.', 'dadsfam-backups' ), __( 'Open Health check', 'dadsfam-backups' ), self::url( 'help', 'health' ) );
		}
		/* translators: 1: free space, 2: space used by backups */
		$text = sprintf( __( 'The server has %1$s free. Backups kept on it take up %2$s.', 'dadsfam-backups' ), $free, $used );
		if ( null !== $f['model']['days_left'] ) {
			/* translators: %s: length of time */
			$text .= ' ' . sprintf( __( 'Free space has been shrinking; at this rate there is room for about %s more.', 'dadsfam-backups' ), DadsFam_Backups_Brain::span( $f['model']['days_left'] * DAY_IN_SECONDS ) );
		}
		return array( $text, __( 'Open Health check', 'dadsfam-backups' ), self::url( 'help', 'health' ) );
	}

	/**
	 * Is my site growing?
	 *
	 * @return array
	 */
	private static function say_growing() {
		$f = self::facts();
		if ( null === $f['model']['growth'] ) {
			return array( __( 'It needs backups from at least three different days before it can see a trend. Ask again in a few days.', 'dadsfam-backups' ) );
		}
		$month = $f['model']['growth'] * 30;
		if ( abs( $month ) < max( MB_IN_BYTES, 0.02 * $f['model']['size'] ) ) {
			return array( __( 'No — its size has been steady.', 'dadsfam-backups' ) );
		}
		/* translators: %s: size */
		return array( sprintf( $month > 0 ? __( 'Yes — backups are getting bigger by about %s a month.', 'dadsfam-backups' ) : __( 'It is getting smaller — by about %s a month.', 'dadsfam-backups' ), size_format( abs( $month ), 1 ) ) );
	}

	/**
	 * What is in a backup?
	 *
	 * @return array
	 */
	private static function say_included() {
		$f     = self::facts();
		$names = array(
			'database' => __( 'the database', 'dadsfam-backups' ),
			'plugins'  => __( 'plugins', 'dadsfam-backups' ),
			'themes'   => __( 'themes', 'dadsfam-backups' ),
			'uploads'  => __( 'uploads (your media)', 'dadsfam-backups' ),
			'content'  => __( 'the rest of wp-content', 'dadsfam-backups' ),
			'core'     => __( 'WordPress itself', 'dadsfam-backups' ),
		);
		$parts = ( isset( $f['health']['components'] ) && is_array( $f['health']['components'] ) ) ? $f['health']['components'] : array();
		$out   = array();
		$off   = array();
		foreach ( $names as $key => $name ) {
			if ( empty( $parts ) || ! empty( $parts[ $key ] ) ) {
				$out[] = $name;
			} else {
				$off[] = $name;
			}
		}
		if ( empty( $off ) ) {
			/* translators: %s: list of parts */
			return array( sprintf( __( 'Everything, in one file: %s. One backup is enough to rebuild the whole site.', 'dadsfam-backups' ), implode( ', ', $out ) ), __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
		}
		/* translators: 1: parts included, 2: parts left out */
		return array( sprintf( __( 'Automatic backups hold: %1$s. Left out by the settings: %2$s.', 'dadsfam-backups' ), implode( ', ', $out ), implode( ', ', $off ) ), __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
	}

	/**
	 * How do I leave something out?
	 *
	 * @return array
	 */
	private static function say_exclude() {
		return array( __( 'Open Settings, find “Exclude files & folders”, and add the folder or file there. Cache folders and other backup plugins\' archives are worth leaving out; anything you would miss is not.', 'dadsfam-backups' ), __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
	}

	/**
	 * How do I change the schedule?
	 *
	 * @return array
	 */
	private static function say_schedule() {
		return array( __( 'Open Schedule, choose how often and at what time, and save. From then on backups run by themselves.', 'dadsfam-backups' ), __( 'Open Schedule', 'dadsfam-backups' ), self::url( 'schedule' ) );
	}

	/**
	 * How do I download a backup?
	 *
	 * @return array
	 */
	private static function say_download() {
		return array( __( 'Open Backups and press Download next to the one you want. It arrives as a single file you can keep anywhere.', 'dadsfam-backups' ), __( 'Open Backups', 'dadsfam-backups' ), self::url( 'backups' ) );
	}

	/**
	 * How do I move my site?
	 *
	 * @return array
	 */
	private static function say_move() {
		return array( __( 'Make a backup here and download it. On the new hosting, install WordPress and this plugin, open Backups, upload that file, and press Restore. The site\'s address is corrected for the new home as part of the restore.', 'dadsfam-backups' ), __( 'Open Backups', 'dadsfam-backups' ), self::url( 'backups' ) );
	}

	/**
	 * My site has been hacked.
	 *
	 * @return array
	 */
	private static function say_hacked() {
		return array( __( 'Restore the newest backup made BEFORE the break-in — a later one would bring the damage back with it. Then change every password (WordPress, hosting, database) and update WordPress, plugins and themes straight away, because whatever let them in is still there until you do.', 'dadsfam-backups' ), __( 'Open Backups', 'dadsfam-backups' ), self::url( 'backups' ) );
	}

	/**
	 * Why do I not get emails?
	 *
	 * @return array
	 */
	private static function say_email() {
		return array( __( 'Settings has the address backup emails go to and which ones are sent (every backup, or failures only). If that is right and nothing arrives, the site itself is failing to send mail — a mail plugin that sends through a real mailbox cures that.', 'dadsfam-backups' ), __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
	}

	/**
	 * Backups slow my site down.
	 *
	 * @return array
	 */
	private static function say_slow() {
		$f    = self::facts();
		$text = __( 'Choose Gentle under Settings → Speed & server: the backup takes a little longer and steps aside for your visitors. Scheduling backups for the quiet hours helps too.', 'dadsfam-backups' );
		if ( null !== $f['model']['best_hour'] ) {
			/* translators: %s: time of day */
			$text .= ' ' . sprintf( __( 'On this server they run fastest at around %s.', 'dadsfam-backups' ), gmdate( (string) get_option( 'time_format', 'H:i' ), $f['model']['best_hour'] * HOUR_IN_SECONDS ) );
		}
		return array( $text, __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
	}

	/**
	 * Why have automatic backups stopped?
	 *
	 * @return array
	 */
	private static function say_cron() {
		$f    = self::facts();
		$next = isset( $f['health']['next_scheduled_at'] ) ? (int) $f['health']['next_scheduled_at'] : 0;
		if ( $next <= 0 ) {
			return array( __( 'No schedule is switched on, so nothing runs by itself. Switch one on, on the Schedule screen.', 'dadsfam-backups' ), __( 'Open Schedule', 'dadsfam-backups' ), self::url( 'schedule' ) );
		}
		if ( $next < time() - 2 * HOUR_IN_SECONDS ) {
			return array( __( 'A backup is booked but its time has passed without it running. That means WordPress\'s own scheduler is not being run on this hosting. Ask your host to run wp-cron.php every 15 minutes. Until then, Autopilot makes up a missed backup whenever you open these screens.', 'dadsfam-backups' ), __( 'Open Schedule', 'dadsfam-backups' ), self::url( 'schedule' ) );
		}
		/* translators: %s: date and time */
		return array( sprintf( __( 'They have not stopped: the next one is booked for %s.', 'dadsfam-backups' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ), __( 'Open Schedule', 'dadsfam-backups' ), self::url( 'schedule' ) );
	}

	/**
	 * How do I stop a running backup?
	 *
	 * @return array
	 */
	private static function say_cancel() {
		return array( __( 'While a backup is running, a Cancel button sits beside its progress bar on the Home screen. Cancelling removes the half-made file; backups already finished are not touched.', 'dadsfam-backups' ), __( 'Open Home', 'dadsfam-backups' ), self::url() );
	}

	/**
	 * How do I know a backup is good?
	 *
	 * @return array
	 */
	private static function say_verify() {
		return array( __( 'Every backup is tested when it is made: the file is opened, checked from end to end and fingerprinted, and it only counts as complete once it has passed. Verify on the Backups screen runs the same test again at any time. Autopilot also compares each new backup with what is normal for this site and speaks up if one is suddenly much smaller.', 'dadsfam-backups' ), __( 'Open Backups', 'dadsfam-backups' ), self::url( 'backups' ) );
	}

	/**
	 * How many backups are kept?
	 *
	 * @return array
	 */
	private static function say_keep() {
		$f    = self::facts();
		$keep = isset( $f['health']['retention'] ) ? (int) $f['health']['retention'] : 0;
		if ( $keep > 0 ) {
			/* translators: %d: number of backups kept */
			return array( sprintf( _n( 'The newest %d backup is kept on this server; older ones are removed as new ones are made. Change the number in Settings. Each off-site destination has its own number on the Off-site screen.', 'The newest %d backups are kept on this server; older ones are removed as new ones are made. Change the number in Settings. Each off-site destination has its own number on the Off-site screen.', $keep, 'dadsfam-backups' ), $keep ), __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
		}
		return array( __( 'No limit is set, so every backup made on this server is kept until you delete it. Set a number in Settings to have old ones removed by themselves. Each off-site destination has its own number on the Off-site screen.', 'dadsfam-backups' ), __( 'Open Settings', 'dadsfam-backups' ), self::url( 'settings' ) );
	}

	/**
	 * What has Autopilot put right?
	 *
	 * @return array
	 */
	private static function say_fixed() {
		$log = DadsFam_Backups_Doctor::log( 3 );
		if ( empty( $log ) ) {
			return array( __( 'Nothing has needed putting right so far. It looks every hour.', 'dadsfam-backups' ), __( 'Open Autopilot', 'dadsfam-backups' ), self::url( 'help', 'autopilot' ) );
		}
		$lines = array();
		foreach ( $log as $entry ) {
			/* translators: 1: "3 hours ago", 2: what was done */
			$lines[] = sprintf( __( '%1$s: %2$s', 'dadsfam-backups' ), ucfirst( self::ago( $entry['t'] ) ), $entry['m'] );
		}
		return array( implode( ' ', $lines ), __( 'Open Autopilot', 'dadsfam-backups' ), self::url( 'help', 'autopilot' ) );
	}

	/**
	 * What has Autopilot learned?
	 *
	 * @return array
	 */
	private static function say_learned() {
		$lines = array();
		foreach ( DadsFam_Backups_Brain::instance()->insights() as $insight ) {
			if ( 'good' !== $insight[0] ) {
				$lines[] = $insight[2];
			}
			if ( count( $lines ) >= 3 ) {
				break;
			}
		}
		return array( implode( ' ', $lines ), __( 'Open Autopilot', 'dadsfam-backups' ), self::url( 'help', 'autopilot' ) );
	}

	/**
	 * How does Autopilot work?
	 *
	 * @return array
	 */
	private static function say_how() {
		return array( __( 'It runs entirely on this server and sends nothing anywhere. It is not ChatGPT and there is no language model behind it. It keeps a few figures about every backup, works out what is normal for this site, and flags anything far from it. It repairs a short list of known faults by itself. It answers questions by matching your words to subjects it knows, and it gets better at that each time you press the thumbs.', 'dadsfam-backups' ), __( 'See exactly how', 'dadsfam-backups' ), self::url( 'help', 'autopilot' ) );
	}

	/**
	 * What can I ask?
	 *
	 * @return array
	 */
	private static function say_help() {
		return array( __( 'Ask about this site\'s backups in your own words — for example: “Is my site safe?”, “Why did my backup fail?”, “How do I restore?”, “How much room is left?”, “Are my off-site copies working?”.', 'dadsfam-backups' ) );
	}
}

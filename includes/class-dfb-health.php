<?php
/**
 * Showing backup status where people already look.
 *
 *  - WordPress Site Health: "No backup in 9 days", "Backups are only on this
 *    server", "Your backups folder can be reached from the internet".
 *  - A small status dot in the admin bar (switchable; off on sites updated
 *    from an earlier version, on for new installs).
 *  - An optional weekly "all good / needs attention" email.
 *
 * Everything here reads stored state — the last result, the history, the
 * cached off-site summary — so it is cheap enough for every page load.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site Health, admin bar and the weekly report.
 */
class DadsFam_Backups_Health {

	/**
	 * Weekly report cron hook.
	 */
	const HOOK_WEEKLY = 'dadsfam_backups_weekly_report';

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_tests' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_bar_style' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'admin_bar_style' ) );
		add_action( self::HOOK_WEEKLY, array( __CLASS__, 'send_weekly' ), 10, 0 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule_weekly' ) );
		add_action( 'update_option_' . DADSFAM_BACKUPS_OPT_SETTINGS, array( __CLASS__, 'maybe_schedule_weekly' ), 20, 0 );
	}

	/* ------------------------------------------------------------------ */
	/* Shared state                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Put back the record of the newest backup when it has gone missing.
	 *
	 * The toolbar's "Backed up … ago" goes by that record, and the record is
	 * removed when the plugin is deleted — while the backup files themselves are
	 * kept. Installed again, the Home screen would list those backups and the
	 * toolbar would say there had never been one. Called on the plugin's own
	 * screen, where the list of backups is being read anyway.
	 *
	 * @since 2.0.0
	 */
	public static function remember_newest() {
		$last = get_option( 'dadsfam_backups_last_result', array() );
		if ( is_array( $last ) && ! empty( $last['created'] ) ) {
			return;
		}
		$newest = null;
		foreach ( DadsFam_Backups_Filesystem::instance()->list_backups() as $id => $meta ) {
			if ( ! is_array( $meta ) || empty( $meta['created'] ) ) {
				continue;
			}
			if ( null === $newest || (int) $meta['created'] > (int) $newest['created'] ) {
				$newest = $meta;
				if ( empty( $newest['id'] ) ) {
					$newest['id'] = (string) $id;
				}
			}
		}
		if ( null !== $newest ) {
			update_option( 'dadsfam_backups_last_result', $newest, false );
		}
	}

	/**
	 * Time of the newest good backup anywhere we know of (0 if none).
	 *
	 * @return int
	 */
	public static function newest_backup_time() {
		$newest = 0;
		$last   = get_option( 'dadsfam_backups_last_result', array() );
		if ( is_array( $last ) ) {
			$newest = max( isset( $last['created'] ) ? (int) $last['created'] : 0, 0 );
		}
		if ( class_exists( 'DadsFam_Backups_Offsite' ) && function_exists( 'dadsfam_backups_offsite_active' ) && dadsfam_backups_offsite_active() ) {
			$summary = DadsFam_Backups_Offsite::instance()->summary();
			$newest  = max( $newest, isset( $summary['newest'] ) ? (int) $summary['newest'] : 0 );
		}
		return $newest;
	}

	/**
	 * How old the newest backup may be before it counts as overdue.
	 *
	 * @return int Seconds.
	 */
	public static function overdue_after() {
		$settings = dadsfam_backups_get_settings();
		if ( empty( $settings['schedule_enabled'] ) ) {
			return 8 * DAY_IN_SECONDS;
		}
		switch ( $settings['schedule_freq'] ) {
			case 'daily':
				return 2 * DAY_IN_SECONDS + 6 * HOUR_IN_SECONDS;
			case 'monthly':
				return 33 * DAY_IN_SECONDS;
			default:
				return 8 * DAY_IN_SECONDS;
		}
	}

	/**
	 * Whether off-site copies are switched on.
	 *
	 * @return bool
	 */
	private static function offsite_on() {
		return class_exists( 'DadsFam_Backups_Offsite' ) && function_exists( 'dadsfam_backups_offsite_active' ) && dadsfam_backups_offsite_active() && DadsFam_Backups_Offsite::instance()->has_enabled_destinations();
	}

	/**
	 * Link to the plugin's screen.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	private static function screen_url( $tab = 'dashboard' ) {
		return admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=' . $tab );
	}

	/* ------------------------------------------------------------------ */
	/* Site Health                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Register the tests.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function site_health_tests( $tests ) {
		$tests['direct']['dadsfam_backups_recent']  = array(
			'label' => __( 'Recent backup', 'dadsfam-backups' ),
			'test'  => array( __CLASS__, 'test_recent' ),
		);
		$tests['direct']['dadsfam_backups_offsite'] = array(
			'label' => __( 'Off-site backup copies', 'dadsfam-backups' ),
			'test'  => array( __CLASS__, 'test_offsite' ),
		);
		$tests['direct']['dadsfam_backups_private'] = array(
			'label' => __( 'Backups folder privacy', 'dadsfam-backups' ),
			'test'  => array( __CLASS__, 'test_private' ),
		);
		return $tests;
	}

	/**
	 * Common result shape.
	 *
	 * @param string $test        Test id.
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Heading.
	 * @param string $description Paragraph (plain text).
	 * @param string $tab         Tab to link to.
	 * @return array
	 */
	private static function result( $test, $status, $label, $description, $tab = 'dashboard' ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Backups', 'dadsfam-backups' ),
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( self::screen_url( $tab ) ) . '">' . esc_html__( 'Open DadsFam Backups', 'dadsfam-backups' ) . '</a></p>',
			'test'        => $test,
		);
	}

	/**
	 * Is there a recent backup?
	 *
	 * @return array
	 */
	public static function test_recent() {
		$newest = self::newest_backup_time();
		if ( $newest < 1 ) {
			return self::result( 'dadsfam_backups_recent', 'critical', __( 'This site has never been backed up', 'dadsfam-backups' ), __( 'If something goes wrong there is nothing to put back. Take a backup now and switch on scheduled backups.', 'dadsfam-backups' ) );
		}
		$age = time() - $newest;
		/* translators: %s: time since the last backup, e.g. "3 days" */
		$ago = sprintf( __( 'The last backup was %s ago.', 'dadsfam-backups' ), human_time_diff( $newest, time() ) );
		if ( $age > 30 * DAY_IN_SECONDS ) {
			return self::result( 'dadsfam_backups_recent', 'critical', __( 'This site has not been backed up for over a month', 'dadsfam-backups' ), $ago . ' ' . __( 'Anything changed since then would be lost. Take a backup now and check the schedule.', 'dadsfam-backups' ), 'schedule' );
		}
		if ( $age > self::overdue_after() ) {
			return self::result( 'dadsfam_backups_recent', 'recommended', __( 'A backup is overdue', 'dadsfam-backups' ), $ago . ' ' . __( 'That is longer than your schedule expects. Check the schedule, or take a backup now.', 'dadsfam-backups' ), 'schedule' );
		}
		return self::result( 'dadsfam_backups_recent', 'good', __( 'This site has a recent backup', 'dadsfam-backups' ), $ago );
	}

	/**
	 * Are backups kept somewhere other than this server?
	 *
	 * @return array
	 */
	public static function test_offsite() {
		if ( self::offsite_on() ) {
			return self::result( 'dadsfam_backups_offsite', 'good', __( 'Backups are also kept off-site', 'dadsfam-backups' ), __( 'Every backup gets a second copy away from this server, so losing the server does not mean losing the backups.', 'dadsfam-backups' ), 'offsite' );
		}
		return self::result( 'dadsfam_backups_offsite', 'recommended', __( 'Backups are only kept on this server', 'dadsfam-backups' ), __( 'If this server is lost or hacked, its backups go with it. Connect Google Drive or OneDrive (free) so every backup gets a second home.', 'dadsfam-backups' ), 'offsite' );
	}

	/**
	 * Is the backups folder private?
	 *
	 * @return array
	 */
	public static function test_private() {
		$r = DadsFam_Backups_Privacy::status( true );
		$s = isset( $r['status'] ) ? $r['status'] : 'unknown';
		if ( 'exposed' === $s ) {
			return self::result( 'dadsfam_backups_private', 'critical', __( 'Your backups folder can be reached from the internet', 'dadsfam-backups' ), __( 'Anyone who guesses a backup\'s name could download a full copy of this site. The Settings tab shows exactly what to send your host to close it.', 'dadsfam-backups' ), 'settings' );
		}
		if ( 'private' === $s ) {
			return self::result( 'dadsfam_backups_private', 'good', __( 'Your backups folder is private', 'dadsfam-backups' ), __( 'A test file in the backups folder could not be downloaded from the internet.', 'dadsfam-backups' ), 'settings' );
		}
		if ( ! empty( $r['nginx'] ) ) {
			return self::result( 'dadsfam_backups_private', 'recommended', __( 'Backups folder privacy could not be confirmed', 'dadsfam-backups' ), __( 'This server runs Nginx, which ignores the usual protection file, and the automatic test could not run. Ask your host to block web access to the backups folder.', 'dadsfam-backups' ), 'settings' );
		}
		return self::result( 'dadsfam_backups_private', 'good', __( 'Your backups folder is protected', 'dadsfam-backups' ), __( 'The folder has its protection file in place. The automatic web test could not run here, which some hosts block.', 'dadsfam-backups' ), 'settings' );
	}

	/* ------------------------------------------------------------------ */
	/* Admin bar                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Whether the admin bar item should show for this user.
	 *
	 * @return bool
	 */
	private static function show_in_bar() {
		if ( ! is_admin_bar_showing() || ! current_user_can( apply_filters( 'dadsfam_backups_capability', 'manage_options' ) ) ) {
			return false;
		}
		$settings = dadsfam_backups_get_settings();
		return ! empty( $settings['admin_bar'] );
	}

	/**
	 * Current state for the bar: tone and short label.
	 *
	 * @return array tone (good|warn|bad|busy), label, title.
	 */
	public static function bar_state() {
		if ( DadsFam_Backups_Restore::instance()->is_running() ) {
			return array(
				'tone'  => 'busy',
				'label' => __( 'Restoring…', 'dadsfam-backups' ),
				'title' => __( 'A restore is running.', 'dadsfam-backups' ),
			);
		}
		if ( DadsFam_Backups_Engine::instance()->is_running() ) {
			return array(
				'tone'  => 'busy',
				'label' => __( 'Backing up…', 'dadsfam-backups' ),
				'title' => __( 'A backup is running.', 'dadsfam-backups' ),
			);
		}
		$newest = self::newest_backup_time();
		if ( $newest < 1 ) {
			return array(
				'tone'  => 'bad',
				'label' => __( 'No backup yet', 'dadsfam-backups' ),
				'title' => __( 'This site has never been backed up.', 'dadsfam-backups' ),
			);
		}
		/* translators: %s: time since the last backup, e.g. "3 hours" */
		$label = sprintf( __( 'Backed up %s ago', 'dadsfam-backups' ), human_time_diff( $newest, time() ) );
		$tone  = ( time() - $newest > self::overdue_after() ) ? 'warn' : 'good';
		return array(
			'tone'  => $tone,
			'label' => $label,
			'title' => 'good' === $tone ? __( 'Backups are up to date.', 'dadsfam-backups' ) : __( 'A backup is overdue.', 'dadsfam-backups' ),
		);
	}

	/**
	 * Add the admin bar item.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::show_in_bar() || ! is_object( $bar ) ) {
			return;
		}
		$state = self::bar_state();
		$bar->add_node(
			array(
				'id'    => 'dadsfam-backups',
				'title' => '<span class="dfb-ab-dot dfb-ab-' . esc_attr( $state['tone'] ) . '" aria-hidden="true"></span><span class="ab-label">' . esc_html( $state['label'] ) . '</span>',
				'href'  => esc_url( self::screen_url() ),
				'meta'  => array( 'title' => $state['title'] ),
			)
		);
	}

	/**
	 * The dot's colours, attached to the admin bar's own stylesheet.
	 */
	public static function admin_bar_style() {
		if ( ! self::show_in_bar() || ! wp_style_is( 'admin-bar', 'enqueued' ) ) {
			return;
		}
		$css = '#wpadminbar #wp-admin-bar-dadsfam-backups .dfb-ab-dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin:0 7px 1px 0;vertical-align:middle;box-shadow:0 0 0 2px rgba(255,255,255,.15)}'
			. '#wpadminbar .dfb-ab-good{background:#22c55e}#wpadminbar .dfb-ab-warn{background:#f59e0b}#wpadminbar .dfb-ab-bad{background:#ef4444}'
			. '#wpadminbar .dfb-ab-busy{background:#60a5fa;animation:dfbAbPulse 1.4s ease-in-out infinite}'
			. '@keyframes dfbAbPulse{50%{opacity:.35}}@media (prefers-reduced-motion:reduce){#wpadminbar .dfb-ab-busy{animation:none}}'
			. '@media screen and (max-width:782px){#wpadminbar #wp-admin-bar-dadsfam-backups{display:block}#wpadminbar #wp-admin-bar-dadsfam-backups .ab-label{display:none}#wpadminbar #wp-admin-bar-dadsfam-backups>.ab-item{padding:0 10px}#wpadminbar #wp-admin-bar-dadsfam-backups .dfb-ab-dot{width:14px;height:14px;margin:16px 0 0}}';
		wp_add_inline_style( 'admin-bar', $css );
	}

	/* ------------------------------------------------------------------ */
	/* Weekly report                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Keep the weekly event in step with the setting.
	 */
	public static function maybe_schedule_weekly() {
		$settings = dadsfam_backups_get_settings();
		$has      = wp_next_scheduled( self::HOOK_WEEKLY );
		if ( ! empty( $settings['email_weekly'] ) && ! $has ) {
			wp_schedule_event( self::next_monday_morning(), 'dadsfam_backups_weekly', self::HOOK_WEEKLY );
		} elseif ( empty( $settings['email_weekly'] ) && $has ) {
			wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		}
	}

	/**
	 * Next Monday at 08:00, site time.
	 *
	 * @return int
	 */
	private static function next_monday_morning() {
		$tz  = wp_timezone();
		$run = new DateTime( 'now', $tz );
		$run->modify( 'next monday' );
		$run->setTime( 8, 0, 0 );
		return $run->getTimestamp();
	}

	/**
	 * Everything the weekly report says.
	 *
	 * @return array ok, headline, rows, issues.
	 */
	public static function weekly_data() {
		$since   = time() - WEEK_IN_SECONDS;
		$made    = 0;
		$bytes   = 0;
		$history = class_exists( 'DadsFam_Backups_History' ) ? DadsFam_Backups_History::instance()->all() : array();
		foreach ( (array) $history as $h ) {
			if ( isset( $h['completed'] ) && (int) $h['completed'] >= $since ) {
				++$made;
				$bytes += isset( $h['size'] ) ? (int) $h['size'] : 0;
			}
		}

		$issues = array();
		$newest = self::newest_backup_time();
		if ( $newest < 1 ) {
			$issues[] = __( 'This site has never been backed up.', 'dadsfam-backups' );
		} elseif ( time() - $newest > self::overdue_after() ) {
			/* translators: %s: time since the last backup */
			$issues[] = sprintf( __( 'The last backup was %s ago, which is overdue.', 'dadsfam-backups' ), human_time_diff( $newest, time() ) );
		}

		$copies = null;
		if ( self::offsite_on() ) {
			$summary = DadsFam_Backups_Offsite::instance()->summary( true );
			$copies  = ! empty( $summary['known'] ) ? (int) $summary['copies'] : null;
			if ( ! empty( $summary['errors'] ) ) {
				$issues[] = sprintf(
					/* translators: %s: destination names */
					__( 'Could not reach: %s.', 'dadsfam-backups' ),
					implode( ', ', array_keys( (array) $summary['errors'] ) )
				);
			}
		} else {
			$issues[] = __( 'Backups are only kept on this server — connect Google Drive or OneDrive for a second copy.', 'dadsfam-backups' );
		}

		$privacy = DadsFam_Backups_Privacy::status( true );
		if ( isset( $privacy['status'] ) && 'exposed' === $privacy['status'] ) {
			$issues[] = __( 'The backups folder can be reached from the internet. The fix is on the Home screen of DadsFam Backups.', 'dadsfam-backups' );
		}

		$rows = array(
			array( __( 'Backups made this week', 'dadsfam-backups' ), number_format_i18n( $made ), false ),
			array( __( 'Newest backup', 'dadsfam-backups' ), $newest ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $newest ) : '—', false ),
			array( __( 'Copies off-site', 'dadsfam-backups' ), null === $copies ? '—' : number_format_i18n( $copies ), false ),
			array( __( 'Backed up this week', 'dadsfam-backups' ), DadsFam_Backups_Filesystem::human_size( $bytes ), false ),
		);

		return array(
			'ok'       => empty( $issues ),
			'headline' => empty( $issues ) ? __( 'All good', 'dadsfam-backups' ) : __( 'Needs attention', 'dadsfam-backups' ),
			'rows'     => $rows,
			'issues'   => $issues,
		);
	}

	/**
	 * Send the weekly report.
	 *
	 * @param bool $force Send even when the weekly email is switched off (the "send one now" button).
	 * @return bool
	 */
	public static function send_weekly( $force = false ) {
		$settings = dadsfam_backups_get_settings();
		if ( ! $force && empty( $settings['email_weekly'] ) ) {
			return false;
		}
		$data = self::weekly_data();
		$site = DadsFam_Backups_Notifications::site_label();

		$args = array(
			'preheader' => $data['ok'] ? __( 'Your backups are in order.', 'dadsfam-backups' ) : __( 'Something about your backups needs a look.', 'dadsfam-backups' ),
			'pill'      => $data['headline'],
			'pill_bg'   => $data['ok'] ? '#dcfce7' : '#fef3c7',
			'pill_fg'   => $data['ok'] ? '#166534' : '#92400e',
			'heading'   => $data['ok'] ? __( 'Your backups are in order', 'dadsfam-backups' ) : __( 'Your backups need attention', 'dadsfam-backups' ),
			/* translators: %s: site name */
			'intro'     => sprintf( __( 'This week\'s summary for %s.', 'dadsfam-backups' ), '<strong>' . esc_html( $site ) . '</strong>' ),
			'rows'      => $data['rows'],
			'cta'       => array(
				'label' => __( 'Open backups', 'dadsfam-backups' ),
				'url'   => self::screen_url(),
			),
		);
		if ( ! $data['ok'] ) {
			$args['alert'] = array(
				'title' => __( 'Needs attention', 'dadsfam-backups' ),
				'body'  => implode( ' ', $data['issues'] ),
			);
		}

		$text = $data['headline'] . "\n\n";
		foreach ( $data['rows'] as $row ) {
			$text .= $row[0] . ': ' . $row[1] . "\n";
		}
		if ( ! empty( $data['issues'] ) ) {
			$text .= "\n" . implode( "\n", $data['issues'] ) . "\n";
		}
		$text .= "\n" . self::screen_url() . "\n";

		/* translators: 1: site name, 2: "All good" or "Needs attention" */
		$subject = sprintf( __( '[%1$s] Weekly backup report: %2$s', 'dadsfam-backups' ), $site, $data['headline'] );
		return DadsFam_Backups_Notifications::send_custom( DadsFam_Backups_Notifications::recipients( $settings ), $subject, $args, $text );
	}
}

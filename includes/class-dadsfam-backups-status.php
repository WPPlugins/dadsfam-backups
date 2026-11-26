<?php
/**
 * One picture of where things stand (2.0.0).
 *
 * The status panel, the figures under it, the "where your backups are" panel
 * and the pill in the page header all used to work their own answer out, at
 * different moments, from different places — so they could disagree with each
 * other until the page was reloaded. They are all painted from this one
 * snapshot now, when the page is built and again every few seconds while it
 * is open.
 *
 * @package DadsFam_Backups
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DadsFam_Backups_Status
 */
class DadsFam_Backups_Status {

	/**
	 * Hook up the live endpoint.
	 */
	public static function init() {
		add_action( 'wp_ajax_dadsfam_backups_status', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_dadsfam_backups_dismiss_news', array( __CLASS__, 'ajax_dismiss_news' ) );
		add_action( 'wp_ajax_dadsfam_backups_theme', array( __CLASS__, 'ajax_theme' ) );
	}

	/**
	 * AJAX: "Got it" on the What's New panel.
	 */
	public static function ajax_dismiss_news() {
		if ( ! current_user_can( (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'dadsfam-backups' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'dadsfam-backups' ) ), 400 );
		}
		delete_option( 'dadsfam_backups_whats_new' );
		wp_send_json_success();
	}

	/**
	 * AJAX: remember which look (dark or light) this person wants.
	 *
	 * @since 2.0.0
	 */
	public static function ajax_theme() {
		if ( ! current_user_can( (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'dadsfam-backups' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'dadsfam-backups' ) ), 400 );
		}
		$theme = isset( $_POST['theme'] ) ? sanitize_key( wp_unslash( $_POST['theme'] ) ) : '';
		$theme = 'daylight' === $theme ? 'daylight' : 'midnight';
		update_user_meta( get_current_user_id(), 'dadsfam_backups_theme', $theme );
		wp_send_json_success( array( 'theme' => $theme ) );
	}

	/**
	 * AJAX: the current snapshot.
	 */
	public static function ajax() {
		if ( ! current_user_can( (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'dadsfam-backups' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'dadsfam_backups_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page.', 'dadsfam-backups' ) ), 400 );
		}
		wp_send_json_success( self::snapshot() );
	}

	/**
	 * "3 hours ago" for a timestamp, or a dash when there is none.
	 *
	 * @param int $time Unix timestamp.
	 * @return string
	 */
	public static function ago( $time ) {
		$time = (int) $time;
		if ( $time <= 0 ) {
			return '—';
		}
		if ( $time > time() ) {
			return __( 'just now', 'dadsfam-backups' );
		}
		/* translators: %s: human time difference, e.g. "3 hours" */
		return sprintf( __( '%s ago', 'dadsfam-backups' ), human_time_diff( $time, time() ) );
	}

	/**
	 * The figures behind the dashboard: what is stored, the last backup and
	 * the next one. Add-ons adjust them through the same filters as ever.
	 *
	 * @return array stats, sched, zip_ok, running.
	 */
	public static function dashboard() {
		$settings  = dadsfam_backups_get_settings();
		$backups   = DadsFam_Backups_Filesystem::instance()->list_backups();
		$count     = count( $backups );
		$last      = $count ? reset( $backups ) : null;
		$scheduler = DadsFam_Backups_Scheduler::instance();

		/** This filter is documented in includes/class-dfb-admin.php */
		$sched = apply_filters(
			'dadsfam_backups_dashboard_schedule_stat',
			array(
				'value' => ! empty( $settings['schedule_enabled'] ) ? $scheduler->next_run_human() : __( 'Off', 'dadsfam-backups' ),
				'label' => __( 'Next scheduled', 'dadsfam-backups' ),
				'note'  => '',
			)
		);

		$last_when = ( $last && isset( $last['created'] ) )
			? human_time_diff( (int) $last['created'], time() ) . ' ' . __( 'ago', 'dadsfam-backups' )
			: '—';
		$last_size = ( $last && isset( $last['size'] ) )
			? DadsFam_Backups_Filesystem::human_size( (int) $last['size'] )
			: '—';

		/** This filter is documented in includes/class-dfb-admin.php */
		$stats = apply_filters(
			'dadsfam_backups_dashboard_stats',
			array(
				'stored' => array(
					'value' => number_format_i18n( $count ),
					'label' => __( 'Backups stored', 'dadsfam-backups' ),
					'sub'   => '',
				),
				'last'   => array(
					'value' => $last_when,
					'label' => __( 'Last backup', 'dadsfam-backups' ),
					'sub'   => '',
				),
				'size'   => array(
					'value' => $last_size,
					'label' => __( 'Last size', 'dadsfam-backups' ),
					'sub'   => '',
				),
			),
			array(
				'count'   => $count,
				'last'    => $last,
				'backups' => $backups,
			)
		);

		return array(
			'stats'   => (array) $stats,
			'sched'   => (array) $sched,
			'zip_ok'  => DadsFam_Backups_Archiver::available(),
			'running' => DadsFam_Backups_Engine::instance()->is_running(),
		);
	}

	/**
	 * The plain-English answer to "is my site safe?".
	 *
	 * @param array $d Result of dashboard().
	 * @return array state, badge, icon, headline, detail, facts.
	 */
	public static function hero( $d ) {
		$stats   = $d['stats'];
		$sched   = $d['sched'];
		$zip_ok  = ! empty( $d['zip_ok'] );
		$running = ! empty( $d['running'] );

		$count   = (int) str_replace( array( ',', ' ' ), '', isset( $stats['stored']['value'] ) ? $stats['stored']['value'] : '0' );
		$last    = isset( $stats['last']['value'] ) ? (string) $stats['last']['value'] : '—';
		$where   = isset( $stats['last']['sub'] ) ? (string) $stats['last']['sub'] : '';
		$offs    = isset( $stats['stored']['sub'] ) ? (string) $stats['stored']['sub'] : '';
		$sched_v = isset( $sched['value'] ) ? (string) $sched['value'] : '';

		if ( ! $zip_ok ) {
			$state    = 'risk';
			$headline = __( 'Backups cannot run on this server', 'dadsfam-backups' );
			$detail   = __( 'The PHP “zip” extension is switched off, so nothing can be backed up until your host turns it on. Send them the note below and it is usually done the same day.', 'dadsfam-backups' );
		} elseif ( $running ) {
			$state    = 'busy';
			$headline = __( 'Backing up your site now', 'dadsfam-backups' );
			$detail   = __( 'You can close this page. It carries on in the background and finishes on its own.', 'dadsfam-backups' );
		} elseif ( $count < 1 ) {
			$state    = 'risk';
			$headline = __( 'Your site is not backed up yet', 'dadsfam-backups' );
			$detail   = __( 'If something broke today there would be nothing to go back to. One click on the blue button fixes that — you do not have to decide anything first.', 'dadsfam-backups' );
		} else {
			$state    = 'safe';
			$headline = __( 'Your site is protected', 'dadsfam-backups' );
			$detail   = ( '' !== $where )
				? sprintf(
					/* translators: 1: time ago, e.g. "4 hours", 2: where it is kept */
					__( 'Your most recent backup was made %1$s and is kept in %2$s. If anything goes wrong, you can put the site back the way it was.', 'dadsfam-backups' ),
					$last,
					$where
				)
				: sprintf(
					/* translators: %s: time ago, e.g. "4 hours" */
					__( 'Your most recent backup was made %s. If anything goes wrong, you can put the site back the way it was.', 'dadsfam-backups' ),
					$last
				);
		}

		/** This filter is documented in includes/class-dfb-admin.php */
		$hero  = (array) apply_filters(
			'dadsfam_backups_protection_state',
			array(
				'state'    => $state,
				'headline' => $headline,
				'detail'   => $detail,
			),
			array(
				'count'    => $count,
				'last'     => $last,
				'where'    => $where,
				'schedule' => $sched_v,
				'zip_ok'   => (bool) $zip_ok,
				'running'  => (bool) $running,
			)
		);
		$state = isset( $hero['state'] ) ? (string) $hero['state'] : 'safe';

		$facts = array();
		if ( $count > 0 ) {
			$facts[] = sprintf(
				/* translators: %s: number of backups */
				_n( '%s backup you can restore', '%s backups you can restore', $count, 'dadsfam-backups' ),
				number_format_i18n( $count )
			);
		}
		if ( '' !== $offs ) {
			$facts[] = $offs;
		}
		if ( '' !== $sched_v && __( 'Off', 'dadsfam-backups' ) !== $sched_v ) {
			$facts[] = sprintf(
				/* translators: %s: next scheduled run, e.g. "in 6 hours" */
				__( 'Next: %s', 'dadsfam-backups' ),
				$sched_v
			);
		}

		$meta   = array(
			'safe' => array( __( 'Protected', 'dadsfam-backups' ), 'dashicons-shield-alt' ),
			'busy' => array( __( 'Working', 'dadsfam-backups' ), 'dashicons-update' ),
			'warn' => array( __( 'Worth a look', 'dadsfam-backups' ), 'dashicons-flag' ),
			'risk' => array( __( 'Needs attention', 'dadsfam-backups' ), 'dashicons-warning' ),
		);
		$chosen = isset( $meta[ $state ] ) ? $meta[ $state ] : $meta['safe'];

		return array(
			'state'    => isset( $meta[ $state ] ) ? $state : 'safe',
			'badge'    => $chosen[0],
			'icon'     => $chosen[1],
			'headline' => isset( $hero['headline'] ) ? (string) $hero['headline'] : '',
			'detail'   => isset( $hero['detail'] ) ? (string) $hero['detail'] : '',
			'facts'    => $facts,
		);
	}

	/**
	 * Where the backups are: this server, and every off-site destination.
	 *
	 * Reads only what is already known (the cached listing of each
	 * destination). It never goes out to the network, so it is safe to call on
	 * every page view and every few seconds.
	 *
	 * @return array
	 */
	public static function locations() {
		$list   = DadsFam_Backups_Filesystem::instance()->list_backups();
		$bytes  = 0;
		$newest = 0;
		foreach ( $list as $meta ) {
			$bytes += isset( $meta['size'] ) ? (int) $meta['size'] : 0;
			$newest = max( $newest, isset( $meta['created'] ) ? (int) $meta['created'] : 0 );
		}
		$out = array(
			'local'   => array(
				'count'  => count( $list ),
				'size'   => DadsFam_Backups_Filesystem::human_size( $bytes ),
				'newest' => self::ago( $newest ),
				'line'   => count( $list )
					? sprintf(
						/* translators: 1: number of backups, 2: total size, 3: how long ago the newest was made */
						_n( '%1$s backup · %2$s · newest %3$s', '%1$s backups · %2$s · newest %3$s', count( $list ), 'dadsfam-backups' ),
						number_format_i18n( count( $list ) ),
						DadsFam_Backups_Filesystem::human_size( $bytes ),
						self::ago( $newest )
					)
					: __( 'No backups kept here right now', 'dadsfam-backups' ),
			),
			'offsite' => array(
				'active'       => false,
				'configured'   => false,
				'cold'         => false,
				'pending'      => 0,
				'pending_line' => '',
				'checked'      => '',
				'progress'     => null,
				'destinations' => array(),
			),
		);

		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! function_exists( 'dadsfam_backups_offsite_active' ) || ! dadsfam_backups_offsite_active() ) {
			return $out;
		}

		$offsite   = DadsFam_Backups_Offsite::instance();
		$settings  = dadsfam_backups_offsite_settings();
		$enabled   = $offsite->enabled_destinations();
		$inventory = $offsite->remote_inventory_cached();
		$known     = is_array( $inventory );
		$progress  = $offsite->progress();
		$pending   = (int) $offsite->pending_count();
		$checked   = (int) $offsite->inventory_time();
		$sending   = ( is_array( $progress ) && ! empty( $progress['id'] ) );

		$out['offsite']['active']     = true;
		$out['offsite']['configured'] = ! empty( $enabled );
		if ( 0 === count( $list ) && ! empty( $enabled ) && ! empty( $settings['delete_local_after_upload'] ) ) {
			// Empty on purpose: that is what "delete the local copy" is for.
			$out['local']['line'] = __( 'Nothing kept here — each backup is removed once it is safely off-site', 'dadsfam-backups' );
		}
		$out['offsite']['cold']    = ( ! empty( $enabled ) && ! $known );
		$out['offsite']['pending'] = $pending;
		$out['offsite']['checked'] = $checked ? sprintf(
			/* translators: %s: human time difference */
			__( 'Checked %s.', 'dadsfam-backups' ),
			self::ago( $checked )
		) : '';
		if ( $pending > 0 ) {
			$out['offsite']['pending_line'] = sprintf(
				/* translators: %s: number of backups */
				_n( '%s backup is waiting to go off-site.', '%s backups are waiting to go off-site.', $pending, 'dadsfam-backups' ),
				number_format_i18n( $pending )
			);
			// 2.0.1: when it is waiting for another try, say so and say when.
			$retry_at = method_exists( $offsite, 'next_retry' ) ? (int) $offsite->next_retry() : 0;
			if ( $retry_at > 0 ) {
				$out['offsite']['pending_line'] .= ' ' . sprintf(
					/* translators: %s: a time of day, e.g. 5:02 pm */
					__( 'A destination did not answer — trying again at %s.', 'dadsfam-backups' ),
					wp_date( (string) get_option( 'time_format', 'H:i' ), $retry_at )
				);
			}
		}

		if ( $sending ) {
			$sent  = isset( $progress['sent'] ) ? (int) $progress['sent'] : 0;
			$total = isset( $progress['total'] ) ? (int) $progress['total'] : 0;
			$pct   = $total > 0 ? (int) min( 100, floor( ( $sent / $total ) * 100 ) ) : 0;
			$phase = ( isset( $progress['phase'] ) && 'encrypt' === $progress['phase'] ) ? 'encrypt' : 'upload';

			$out['offsite']['progress'] = array(
				'dest'  => isset( $progress['dest'] ) ? (string) $progress['dest'] : '',
				'phase' => $phase,
				'pct'   => $pct,
				'line'  => ( 'encrypt' === $phase )
					? sprintf(
						/* translators: %s: percentage */
						__( 'Encrypting before it leaves this server… %s%%', 'dadsfam-backups' ),
						number_format_i18n( $pct )
					)
					: sprintf(
						/* translators: 1: destination name, 2: amount sent, 3: total size */
						__( 'Sending to %1$s — %2$s of %3$s', 'dadsfam-backups' ),
						isset( $progress['dest_label'] ) ? (string) $progress['dest_label'] : '',
						DadsFam_Backups_Filesystem::human_size( $sent ),
						DadsFam_Backups_Filesystem::human_size( $total )
					),
			);
		}

		foreach ( $offsite->drivers() as $key => $driver ) {
			$label = DadsFam_Backups_Offsite::place_label( $key, isset( $driver['label'] ) ? (string) $driver['label'] : '' );
			$dest  = array(
				'key'   => (string) $key,
				'label' => $label,
				'state' => 'off',
				'line'  => __( 'Not switched on', 'dadsfam-backups' ),
				'pct'   => 0,
			);

			if ( isset( $enabled[ $key ] ) ) {
				$info  = ( $known && isset( $inventory[ $key ] ) && is_array( $inventory[ $key ] ) ) ? $inventory[ $key ] : null;
				$files = ( $info && isset( $info['files'] ) && is_array( $info['files'] ) ) ? $info['files'] : array();
				$size  = 0;
				$new   = 0;
				foreach ( $files as $file ) {
					$size += isset( $file['size'] ) ? (int) $file['size'] : 0;
					$new   = max( $new, isset( $file['mtime'] ) ? (int) $file['mtime'] : 0 );
				}

				if ( $sending && isset( $progress['dest'] ) && (string) $progress['dest'] === (string) $key && 'upload' === $out['offsite']['progress']['phase'] ) {
					$dest['state'] = 'sending';
					$dest['pct']   = $out['offsite']['progress']['pct'];
					$dest['line']  = sprintf(
						/* translators: %s: percentage */
						__( 'Sending a backup now… %s%%', 'dadsfam-backups' ),
						number_format_i18n( $dest['pct'] )
					);
				} elseif ( $info && ! empty( $info['error'] ) ) {
					$dest['state'] = 'error';
					$dest['line']  = __( 'Could not be reached at the last check', 'dadsfam-backups' );
				} elseif ( null === $info ) {
					$dest['state'] = 'checking';
					$dest['line']  = __( 'Checking what is stored there…', 'dadsfam-backups' );
				} elseif ( empty( $files ) ) {
					$dest['state'] = ( $pending > 0 ) ? 'waiting' : 'empty';
					$dest['line']  = ( $pending > 0 )
						? __( 'Connected — the first backup is on its way', 'dadsfam-backups' )
						: __( 'Connected — your next backup goes here automatically', 'dadsfam-backups' );
				} else {
					$dest['state'] = 'ok';
					$dest['line']  = sprintf(
						/* translators: 1: number of backups, 2: total size, 3: how long ago the newest was made */
						_n( '%1$s backup · %2$s · newest %3$s', '%1$s backups · %2$s · newest %3$s', count( $files ), 'dadsfam-backups' ),
						number_format_i18n( count( $files ) ),
						DadsFam_Backups_Filesystem::human_size( $size ),
						self::ago( $new )
					);
				}
			} elseif ( ! empty( $settings['destinations'][ $key ]['enabled'] ) ) {
				// Switched on, but not usable right now (an add-on says no).
				$dest['state'] = 'paused';
				$dest['line']  = __( 'Switched on, but not available right now', 'dadsfam-backups' );
			}
			$out['offsite']['destinations'][] = $dest;
		}

		return $out;
	}

	/**
	 * Everything a screen needs to repaint itself.
	 *
	 * @return array
	 */
	public static function snapshot() {
		$d    = self::dashboard();
		$hero = self::hero( $d );
		$job  = DadsFam_Backups_Engine::instance()->get_job();
		$loc  = self::locations();

		$stats          = $d['stats'];
		$stats['sched'] = $d['sched'];
		$tiles          = array();
		foreach ( array( 'stored', 'last', 'size', 'sched' ) as $key ) {
			$row           = isset( $stats[ $key ] ) && is_array( $stats[ $key ] ) ? $stats[ $key ] : array();
			$tiles[ $key ] = array(
				'value' => isset( $row['value'] ) ? (string) $row['value'] : '—',
				'label' => isset( $row['label'] ) ? (string) $row['label'] : '',
				'sub'   => isset( $row['sub'] ) ? (string) $row['sub'] : '',
			);
		}

		$uploading = ( ! empty( $loc['offsite']['progress'] ) || (int) $loc['offsite']['pending'] > 0 );

		return array(
			'time'      => time(),
			// Something is happening right now: the page asks again sooner.
			'busy'      => ( ! empty( $d['running'] ) || $uploading || DadsFam_Backups_Restore::instance()->is_running() ),
			'backup'    => array(
				'running'  => ! empty( $d['running'] ),
				'progress' => ( $job && isset( $job['progress'] ) ) ? (int) $job['progress'] : 0,
				'message'  => ( $job && isset( $job['message'] ) ) ? (string) $job['message'] : '',
			),
			'hero'      => $hero,
			'stats'     => $tiles,
			'locations' => $loc,
		);
	}
}

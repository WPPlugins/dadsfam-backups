<?php
/**
 * The Off-site Backups screen.
 *
 * Connecting Google Drive or OneDrive, sending a backup off-site, and pulling
 * one back down when the site itself is gone.
 *
 * @package DadsFam_Backups
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Off-site tab and handles the connect flow.
 */
class DadsFam_Backups_Offsite_Admin {

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook everything up.
	 */
	private function __construct() {
		add_filter( 'dadsfam_backups_admin_tabs', array( $this, 'add_tab' ) );
		add_action( 'dadsfam_backups_render_admin_tab', array( $this, 'render_tab' ) );
		add_action( 'dadsfam_backups_admin_assets', array( $this, 'assets' ) );

		// The Dashboard tab's off-site figures and panels. These used to live in
		// the Pro add-on; off-site storage moved into this plugin in 1.9.0 and
		// the dashboard side of it belongs here with the rest of it.
		add_filter( 'dadsfam_backups_dashboard_stats', array( $this, 'filter_dashboard_stats' ), 10, 2 );
		add_filter( 'dadsfam_backups_protection_state', array( $this, 'filter_protection_state' ), 10, 2 );
		add_filter( 'dadsfam_backups_setup_steps', array( $this, 'filter_setup_steps' ), 10, 2 );
		add_filter( 'dadsfam_backups_dashboard_tiles', array( $this, 'filter_tiles' ) );
		add_action( 'dadsfam_backups_dashboard_after_stats', array( $this, 'dashboard_status_strip' ) );
		add_action( 'dadsfam_backups_dashboard_after_backup_card', array( $this, 'dashboard_panel' ) );
		add_action( 'admin_init', array( $this, 'retire_legacy_pro_dashboard' ), 20 );

		add_action( 'admin_post_dadsfam_backups_cloud_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_dadsfam_backups_cloud_return', array( $this, 'handle_return' ) );
		add_action( 'admin_post_dadsfam_backups_cloud_disconnect', array( $this, 'handle_disconnect' ) );

		// A provider may hand back a rotated token mid-refresh; keep it or the
		// connection quietly dies the next time the old one expires.
		add_action( 'dadsfam_backups_cloud_token_rotated', array( $this, 'persist_rotated_token' ), 10, 2 );

		DadsFam_Backups_Offsite_Ajax::instance();
	}

	/**
	 * Capability required for this screen.
	 *
	 * @return string
	 */
	private function cap() {
		return (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' );
	}

	/**
	 * Add the tab, after Backups.
	 *
	 * @param array $tabs slug => label.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		if ( ! dadsfam_backups_offsite_active() ) {
			return $tabs;
		}
		$out = array();
		foreach ( $tabs as $slug => $label ) {
			$out[ $slug ] = $label;
			if ( 'backups' === $slug ) {
				$out['offsite'] = __( 'Off-site', 'dadsfam-backups' );
			}
		}
		if ( ! isset( $out['offsite'] ) ) {
			$out['offsite'] = __( 'Off-site', 'dadsfam-backups' );
		}
		return $out;
	}

	/* --------------------------------------------------------------------- */
	/* Dashboard tab: off-site figures, status strip and panel               */
	/* --------------------------------------------------------------------- */

	/**
	 * Stand down a pre-handover Pro that still renders its own dashboard
	 * off-site figures, so the two never draw the same thing twice.
	 *
	 * Runs late on admin_init, by which point the add-on has registered.
	 *
	 * @return void
	 */
	public function retire_legacy_pro_dashboard() {
		if ( ! defined( 'DFBP_VERSION' ) || version_compare( DFBP_VERSION, DADSFAM_BACKUPS_PRO_DASH_HANDOVER, '>=' ) ) {
			return;
		}

		global $wp_filter;
		$hooks = array(
			'dadsfam_backups_dashboard_stats',
			'dadsfam_backups_dashboard_after_stats',
			'dadsfam_backups_dashboard_after_backup_card',
		);

		foreach ( $hooks as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! isset( $callback['function'] ) || ! is_array( $callback['function'] ) ) {
						continue;
					}
					if ( ! is_object( $callback['function'][0] ) ) {
						continue;
					}
					if ( 'DFBP_Admin' === get_class( $callback['function'][0] ) ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Whether the dashboard off-site UI should be drawn at all.
	 *
	 * @return bool
	 */
	private function dashboard_ready() {
		if ( ! dadsfam_backups_offsite_active() || ! current_user_can( $this->cap() ) ) {
			return false;
		}
		return DadsFam_Backups_Offsite::instance()->has_enabled_destinations();
	}

	/**
	 * Strip the archive suffixes off a remote filename to get the backup id.
	 *
	 * Off-site copies may be encrypted, so both `.enc` and `.zip` come off.
	 *
	 * @param string $name Remote file name.
	 * @return string Backup id, or '' when the name is not one of ours.
	 */
	private function backup_id_from_name( $name ) {
		$name = (string) $name;
		if ( '.enc' === substr( $name, -4 ) ) {
			$name = substr( $name, 0, -4 );
		}
		if ( '.zip' === substr( $name, -4 ) ) {
			$name = substr( $name, 0, -4 );
		}
		return ( 0 === strpos( $name, 'dfb_' ) ) ? $name : '';
	}

	/**
	 * Recover a backup's timestamp from its id when the remote gave us none.
	 *
	 * @param string $id Backup id.
	 * @return int Unix timestamp, 0 when unreadable.
	 */
	private function time_from_backup_name( $id ) {
		if ( preg_match( '/dfb_(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})/', (string) $id, $m ) ) {
			$ts = gmmktime( (int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1] );
			return $ts ? (int) $ts : 0;
		}
		return 0;
	}

	/**
	 * Short "where does this backup live" line under the Last backup figure.
	 *
	 * @param array $point One entry from compute_stats()'s point map.
	 * @return string
	 */
	private function point_location_label( $point ) {
		if ( empty( $point ) || ! is_array( $point ) ) {
			return '';
		}
		$labels = array_keys( ( isset( $point['dests'] ) && is_array( $point['dests'] ) ) ? $point['dests'] : array() );
		$local  = ! empty( $point['local'] );

		if ( empty( $labels ) ) {
			return $local ? __( 'On this server', 'dadsfam-backups' ) : '';
		}
		if ( $local ) {
			return __( 'Here + off-site', 'dadsfam-backups' );
		}
		$extra = count( $labels ) - 1;
		if ( $extra <= 0 ) {
			return $labels[0];
		}
		return sprintf(
			/* translators: 1: destination name, 2: number of further destinations */
			_n( '%1$s +%2$d more', '%1$s +%2$d more', $extra, 'dadsfam-backups' ),
			$labels[0],
			$extra
		);
	}

	/**
	 * What we know for certain without touching the remote inventory cache.
	 *
	 * The cache is deliberately cleared the moment an upload succeeds, so on the
	 * very next dashboard load it is cold — and a cold cache used to read as
	 * "nothing is off-site", which is the exact opposite of the truth. The
	 * upload log is authoritative and always current, so it answers instead.
	 *
	 * @return array array( 'has_offsite' => bool, 'when' => int, 'cold' => bool ).
	 */
	private function offsite_facts() {
		$offsite = DadsFam_Backups_Offsite::instance();
		$summary = $offsite->summary();
		$cached  = $offsite->remote_inventory_cached();

		return array(
			'has_offsite' => ( ! empty( $summary['copies'] ) || ! empty( $summary['uploaded'] ) ),
			'when'        => (int) ( ! empty( $summary['newest'] ) ? $summary['newest'] : $summary['last_upload'] ),
			'cold'        => ( null === $cached || ! is_array( $cached ) ),
		);
	}

	/**
	 * Fold the cached off-site inventory together with the local backups into
	 * one de-duplicated picture, and return display-ready figures for the
	 * dashboard's three headline stats plus a one-line protection status.
	 *
	 * Reads only the CACHED inventory — it never touches the network — so it is
	 * safe on every dashboard render. Returns null when there is nothing useful
	 * to add (no destinations, no cache yet, or genuinely nothing stored
	 * anywhere), in which case the local figures stand as they are.
	 *
	 * @return array|null
	 */
	public function compute_stats() {
		if ( ! $this->dashboard_ready() ) {
			return null;
		}

		$offsite = DadsFam_Backups_Offsite::instance();
		$inv     = $offsite->remote_inventory_cached();
		if ( null === $inv || ! is_array( $inv ) ) {
			return null; // Nothing cached yet; the panel's own refresh fills it in.
		}

		// Local backups, keyed by the same dfb_<stamp>_<rand> id used off-site.
		$local = DadsFam_Backups_Filesystem::instance()->list_backups();
		$local = is_array( $local ) ? $local : array();

		// One entry per backup id, holding its time, size, which destinations
		// hold it, and whether a copy is still on this server.
		$points = array();
		foreach ( $local as $id => $meta ) {
			$points[ $id ] = array(
				'time'  => isset( $meta['created'] ) ? (int) $meta['created'] : $this->time_from_backup_name( $id ),
				'size'  => isset( $meta['size'] ) ? (int) $meta['size'] : 0,
				'dests' => array(),
				'local' => true,
			);
		}

		$offsite_ids = array(); // Distinct ids present at one or more destinations.

		// remote_inventory() hands back dest => array( label, error, files ) —
		// reading it as dest => files empties the whole panel.
		foreach ( $inv as $info ) {
			if ( ! empty( $info['error'] ) || empty( $info['files'] ) ) {
				continue;
			}
			$label = isset( $info['label'] ) ? (string) $info['label'] : '';
			foreach ( (array) $info['files'] as $f ) {
				$name = isset( $f['name'] ) ? (string) $f['name'] : '';
				$id   = $this->backup_id_from_name( $name );
				if ( '' === $id ) {
					continue;
				}
				$size = isset( $f['size'] ) ? (int) $f['size'] : 0;
				$time = ! empty( $f['mtime'] ) ? (int) $f['mtime'] : $this->time_from_backup_name( $id );

				$offsite_ids[ $id ] = true;

				if ( ! isset( $points[ $id ] ) ) {
					$points[ $id ] = array(
						'time'  => $time,
						'size'  => $size,
						'dests' => array(),
						'local' => false,
					);
				} elseif ( empty( $points[ $id ]['local'] ) ) {
					// Off-site-only point already seen at another destination:
					// keep the most recent time and a sensible size (a plain
					// .zip is the true archive size; .enc is a touch larger).
					if ( $time > (int) $points[ $id ]['time'] ) {
						$points[ $id ]['time'] = $time;
					}
					$is_plain = ( '.zip' === substr( $name, -4 ) );
					if ( $points[ $id ]['size'] <= 0 || ( $is_plain && $size > 0 ) ) {
						$points[ $id ]['size'] = $size;
					}
				}

				if ( '' !== $label ) {
					$points[ $id ]['dests'][ $label ] = true;
				}
			}
		}

		$total_distinct = count( $points );
		if ( 0 === $total_distinct ) {
			return null; // Nothing anywhere — leave the local zeros and dashes.
		}
		$offsite_count = count( $offsite_ids );

		// Newest backup across everything.
		$newest = null;
		foreach ( $points as $p ) {
			if ( null === $newest || (int) $p['time'] > (int) $newest['time'] ) {
				$newest = $p;
			}
		}

		$stored_sub = ( $offsite_count > 0 )
			? sprintf(
				/* translators: %s: number of backups also stored off-site */
				_n( '%s off-site', '%s off-site', $offsite_count, 'dadsfam-backups' ),
				number_format_i18n( $offsite_count )
			)
			: '';

		$last_when = ( $newest && (int) $newest['time'] > 0 )
			? sprintf(
				/* translators: %s: human time difference */
				__( '%s ago', 'dadsfam-backups' ),
				human_time_diff( (int) $newest['time'], time() )
			)
			: '—';

		$size_val = ( $newest && (int) $newest['size'] > 0 )
			? DadsFam_Backups_Filesystem::human_size( (int) $newest['size'] )
			: '—';

		// One-line protection status shown under the grid.
		if ( $newest && ! empty( $newest['dests'] ) ) {
			$places = count( $newest['dests'] );
			$status = sprintf(
				/* translators: %d: number of off-site destinations */
				_n(
					'Your most recent backup is safely off-site in %d place.',
					'Your most recent backup is safely off-site in %d places.',
					$places,
					'dadsfam-backups'
				),
				$places
			);
			$protected = true;
		} elseif ( $offsite->pending_count() > 0 ) {
			$status    = __( 'Your most recent backup is on this server and is queued to upload off-site.', 'dadsfam-backups' );
			$protected = false;
		} else {
			$status    = __( 'Your most recent backup is only on this server — it has not been copied off-site yet.', 'dadsfam-backups' );
			$protected = false;
		}

		return array(
			'stored'    => array(
				'value' => number_format_i18n( $total_distinct ),
				'sub'   => $stored_sub,
			),
			'last'      => array(
				'value' => $last_when,
				'sub'   => $this->point_location_label( $newest ),
			),
			'size'      => array(
				'value' => $size_val,
				'sub'   => '',
			),
			'status'    => $status,
			'protected' => $protected,
			'points'    => $points,
		);
	}

	/**
	 * Merge the off-site-aware figures into the dashboard's headline stats.
	 *
	 * @param array $stats Local-only defaults.
	 * @param array $ctx   Local context (kept for the hook signature).
	 * @return array
	 */
	public function filter_dashboard_stats( $stats, $ctx = array() ) {
		unset( $ctx );
		$o = $this->compute_stats();
		if ( null === $o ) {
			return $stats;
		}
		foreach ( array( 'stored', 'last', 'size' ) as $k ) {
			if ( ! isset( $stats[ $k ], $o[ $k ] ) ) {
				continue;
			}
			if ( isset( $o[ $k ]['value'] ) ) {
				$stats[ $k ]['value'] = $o[ $k ]['value'];
			}
			if ( isset( $o[ $k ]['sub'] ) ) {
				$stats[ $k ]['sub'] = $o[ $k ]['sub'];
			}
		}
		return $stats;
	}

	/**
	 * Speak plainly about protection once off-site storage is in the picture.
	 *
	 * A site that uploads every backup and then deletes the local copy has an
	 * empty backup folder by design. The local figures alone read that as "no
	 * backups", which is the opposite of the truth — this puts it right.
	 *
	 * @param array $hero array( 'state', 'headline', 'detail' ).
	 * @param array $ctx  Dashboard context.
	 * @return array
	 */
	public function filter_protection_state( $hero, $ctx = array() ) {
		if ( ! $this->dashboard_ready() ) {
			return $hero;
		}
		// A server-level problem or a run in progress outranks anything here.
		if ( ! empty( $ctx['running'] ) || ( isset( $ctx['zip_ok'] ) && ! $ctx['zip_ok'] ) ) {
			return $hero;
		}

		$o = $this->compute_stats();
		if ( null === $o ) {
			// No usable inventory yet. If the upload log says a copy went up,
			// say so rather than declaring the site unprotected.
			$facts = $this->offsite_facts();
			if ( ! empty( $facts['has_offsite'] ) ) {
				$hero['state']    = 'safe';
				$hero['headline'] = __( 'Your site is protected', 'dadsfam-backups' );
				$hero['detail']   = $facts['when']
					? sprintf(
						/* translators: %s: human time difference, e.g. "4 hours" */
						__( 'Your most recent backup went off-site %s ago and is safely in your cloud storage. We are re-checking exactly what is up there now — the figures fill in on their own in a moment.', 'dadsfam-backups' ),
						human_time_diff( (int) $facts['when'], time() )
					)
					: __( 'Your backups are in your cloud storage. We are re-checking exactly what is up there now — the figures fill in on their own in a moment.', 'dadsfam-backups' );
			}
			return $hero;
		}

		$where = isset( $o['last']['sub'] ) ? (string) $o['last']['sub'] : '';
		$when  = isset( $o['last']['value'] ) ? (string) $o['last']['value'] : '';

		if ( ! empty( $o['protected'] ) ) {
			$hero['state']    = 'safe';
			$hero['headline'] = __( 'Your site is protected', 'dadsfam-backups' );
			$hero['detail']   = ( __( 'Here + off-site', 'dadsfam-backups' ) === $where )
				? sprintf(
					/* translators: %s: time ago, e.g. "4 hours" */
					__( 'Your most recent backup was made %s and there are two copies of it: one on this server and one in your cloud storage. If anything goes wrong, you can put the site back the way it was.', 'dadsfam-backups' ),
					$when
				)
				: sprintf(
					/* translators: 1: time ago, 2: destination name */
					__( 'Your most recent backup was made %1$s and is safely in %2$s. It is not on this server, which is exactly where you want it — if the server is ever lost, the backup is not lost with it.', 'dadsfam-backups' ),
					$when,
					$where
				);
			return $hero;
		}

		if ( DadsFam_Backups_Offsite::instance()->pending_count() > 0 ) {
			$hero['state']    = 'busy';
			$hero['headline'] = __( 'Your backup is on its way off-site', 'dadsfam-backups' );
			$hero['detail']   = __( 'It is on this server already and is being copied to your cloud storage now. This carries on by itself — there is nothing for you to do and nothing to keep open.', 'dadsfam-backups' );
			return $hero;
		}

		$hero['state']    = 'warn';
		$hero['headline'] = __( 'Your backup is only on this server', 'dadsfam-backups' );
		$hero['detail']   = __( 'You have a backup, but the only copy of it lives on the same server as the site. If that server is lost, both go together. The Off-site tab sends a copy to your cloud storage automatically from now on.', 'dadsfam-backups' );
		return $hero;
	}

	/**
	 * Tick the "keep a copy off this server" step once a destination is
	 * connected and something has actually landed there. Connected but empty
	 * is not done — that is the state people mistake for safety.
	 *
	 * @param array $steps Ordered list of steps.
	 * @param array $ctx   Dashboard context.
	 * @return array
	 */
	public function filter_setup_steps( $steps, $ctx = array() ) {
		unset( $ctx );
		if ( ! $this->dashboard_ready() ) {
			return $steps;
		}

		$o      = $this->compute_stats();
		$landed = false;
		if ( null !== $o && ! empty( $o['points'] ) ) {
			foreach ( $o['points'] as $point ) {
				if ( ! empty( $point['dests'] ) ) {
					$landed = true;
					break;
				}
			}
		}

		// The upload log is authoritative even when the inventory cache is cold,
		// which it always is straight after a successful upload.
		$facts = $this->offsite_facts();
		if ( ! empty( $facts['has_offsite'] ) ) {
			$landed = true;
		}

		foreach ( $steps as $i => $step ) {
			if ( ! isset( $step['key'] ) ) {
				continue;
			}
			// A backup that went off-site and then had its local copy deleted —
			// the normal, recommended setup — still means step one is done.
			if ( 'first' === $step['key'] && $landed ) {
				$steps[ $i ]['done'] = true;
			}
			if ( 'offsite' === $step['key'] ) {
				$steps[ $i ]['done'] = $landed;
				if ( ! $landed ) {
					$steps[ $i ]['todo']   = __( 'Your storage is connected — the first backup to finish gets sent up automatically. Nothing more to do here.', 'dadsfam-backups' );
					$steps[ $i ]['action'] = __( 'Check off-site', 'dadsfam-backups' );
				}
			}
		}
		return $steps;
	}

	/**
	 * Report the off-site tile's real state, including the moment straight after
	 * an upload when the remote listing has not been re-read yet.
	 *
	 * @param array $tiles Ordered list of tiles.
	 * @return array
	 */
	public function filter_tiles( $tiles ) {
		if ( ! $this->dashboard_ready() ) {
			return $tiles;
		}
		$facts   = $this->offsite_facts();
		$pending = (int) DadsFam_Backups_Offsite::instance()->pending_count();

		foreach ( $tiles as $i => $tile ) {
			if ( ! isset( $tile['tab'] ) || 'offsite' !== $tile['tab'] ) {
				continue;
			}
			if ( $pending > 0 ) {
				$tiles[ $i ]['state'] = __( 'Uploading now', 'dadsfam-backups' );
				$tiles[ $i ]['ok']    = true;
			} elseif ( ! empty( $facts['has_offsite'] ) && ( ! isset( $tile['state'] ) || '' === $tile['state'] || __( 'Not connected', 'dadsfam-backups' ) === $tile['state'] ) ) {
				$tiles[ $i ]['state'] = __( 'Connected — checking', 'dadsfam-backups' );
				$tiles[ $i ]['ok']    = true;
			} elseif ( empty( $facts['has_offsite'] ) ) {
				$tiles[ $i ]['state'] = __( 'Connected — nothing up yet', 'dadsfam-backups' );
				$tiles[ $i ]['ok']    = false;
			}
		}
		return $tiles;
	}

	/**
	 * A one-line protection status directly under the headline numbers.
	 *
	 * @return void
	 */
	public function dashboard_status_strip() {
		if ( ! $this->dashboard_ready() ) {
			return;
		}

		$o = $this->compute_stats();
		if ( null === $o ) {
			$state = 'load';
			$icon  = 'dashicons-update';
			$text  = __( 'Checking your off-site copies…', 'dadsfam-backups' );
		} else {
			$state = ! empty( $o['protected'] ) ? 'ok' : 'warn';
			$icon  = ! empty( $o['protected'] ) ? 'dashicons-yes-alt' : 'dashicons-cloud-upload';
			$text  = (string) $o['status'];
		}

		printf(
			'<div id="dfb-dash-offsite-status" class="dfb-dash-offsite-status is-%1$s"><span class="dashicons %2$s"></span><span class="dfb-dash-offsite-text">%3$s</span></div>',
			esc_attr( $state ),
			esc_attr( $icon ),
			esc_html( $text )
		);
	}

	/**
	 * The "Off-site backups" panel on the Dashboard tab: where each recent
	 * backup is being kept, and anything still waiting to go up.
	 *
	 * @return void
	 */
	public function dashboard_panel() {
		if ( ! $this->dashboard_ready() ) {
			return;
		}

		$offsite = DadsFam_Backups_Offsite::instance();
		$o       = $this->compute_stats();
		$facts   = $this->offsite_facts();
		$pending = (int) $offsite->pending_count();
		$checked = (int) $offsite->inventory_time();
		$rows    = array();

		if ( null !== $o && ! empty( $o['points'] ) ) {
			$points = $o['points'];
			uasort(
				$points,
				static function ( $a, $b ) {
					return (int) $b['time'] <=> (int) $a['time'];
				}
			);
			$rows = array_slice( $points, 0, 5, true );
		}

		$tab_url = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=offsite' );
		?>
		<div class="dfb-card dfb-card-accent" id="dfb-dash-offsite" data-dfb-cold="<?php echo esc_attr( ! empty( $facts['cold'] ) ? '1' : '0' ); ?>">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Off-site backups', 'dadsfam-backups' ); ?></h2>
				<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( $tab_url ); ?>">
					<?php esc_html_e( 'Manage off-site', 'dadsfam-backups' ); ?>
				</a>
			</div>

			<?php if ( $pending > 0 ) : ?>
				<p class="dfb-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of backups */
							_n(
								'%s finished backup is waiting to upload off-site.',
								'%s finished backups are waiting to upload off-site.',
								$pending,
								'dadsfam-backups'
							),
							number_format_i18n( $pending )
						)
					);
					?>
				</p>
			<?php endif; ?>

			<div class="dfb-offsite-live dfb-hidden" id="dfb-offsite-live">
				<div class="dfb-progress">
					<div class="dfb-bar" id="dfb-offsite-live-bar" style="width:0%"></div>
				</div>
				<div class="dfb-progress-meta">
					<span class="dfb-status" id="dfb-offsite-live-text"></span>
					<span class="dfb-status" id="dfb-offsite-live-pct"></span>
				</div>
			</div>

			<?php if ( empty( $rows ) ) : ?>
				<p class="dfb-restore-empty" id="dfb-offsite-empty">
					<?php
					// A cold cache is not the same as an empty cloud. The cache is
					// cleared the moment an upload succeeds, so saying "nothing is
					// up there" here would be wrong far more often than right.
					if ( ! empty( $facts['cold'] ) || ! empty( $facts['has_offsite'] ) ) {
						esc_html_e( 'Checking your cloud storage…', 'dadsfam-backups' );
					} else {
						esc_html_e( 'Nothing has been copied off-site yet. Your next backup goes up automatically.', 'dadsfam-backups' );
					}
					?>
				</p>
			<?php else : ?>
				<div class="dfb-restore-list">
					<?php foreach ( $rows as $row_id => $row ) : ?>
						<div class="dfb-restore-row is-static">
							<div class="dfb-restore-main">
								<span class="dfb-restore-when">
									<?php
									echo esc_html(
										(int) $row['time'] > 0
											? sprintf(
												/* translators: %s: human time difference */
												__( '%s ago', 'dadsfam-backups' ),
												human_time_diff( (int) $row['time'], time() )
											)
											: $row_id
									);
									?>
								</span>
								<span class="dfb-restore-tags">
									<?php if ( ! empty( $row['local'] ) ) : ?>
										<span class="dfb-tag dfb-tag-here"><?php esc_html_e( 'On this server', 'dadsfam-backups' ); ?></span>
									<?php endif; ?>
									<?php foreach ( array_keys( (array) $row['dests'] ) as $dest_label ) : ?>
										<span class="dfb-tag"><span class="dashicons dashicons-cloud"></span><?php echo esc_html( $dest_label ); ?></span>
									<?php endforeach; ?>
									<?php if ( empty( $row['local'] ) && empty( $row['dests'] ) ) : ?>
										<span class="dfb-tag"><?php esc_html_e( 'Location unknown', 'dadsfam-backups' ); ?></span>
									<?php endif; ?>
								</span>
							</div>
							<span class="dfb-restore-size">
								<?php echo esc_html( (int) $row['size'] > 0 ? DadsFam_Backups_Filesystem::human_size( (int) $row['size'] ) : '—' ); ?>
							</span>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<p class="dfb-help" id="dfb-offsite-checked">
				<?php
				if ( ! empty( $facts['cold'] ) ) {
					esc_html_e( 'Re-checking now…', 'dadsfam-backups' );
				} else {
					echo esc_html(
						$checked
							? sprintf(
								/* translators: %s: human time difference */
								__( 'Checked %s ago.', 'dadsfam-backups' ),
								human_time_diff( $checked, time() )
							)
							: __( 'Not checked yet.', 'dadsfam-backups' )
					);
				}
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Load the off-site stylesheet and script onto the plugin's screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function assets( $hook ) {
		unset( $hook );
		if ( ! dadsfam_backups_offsite_active() ) {
			return;
		}
		wp_enqueue_style( 'dadsfam-backups-offsite', DADSFAM_BACKUPS_URL . 'assets/css/offsite.css', array( 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION );
		wp_enqueue_script( 'dadsfam-backups-offsite', DADSFAM_BACKUPS_URL . 'assets/js/offsite.js', array( 'jquery', 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION, true );
		wp_localize_script(
			'dadsfam-backups-offsite',
			'DadsFamBackupsOffsite',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'dadsfam_backups_admin' ),
				'i18n'    => array(
					'saving'        => __( 'Saving…', 'dadsfam-backups' ),
					'saved'         => __( 'Saved.', 'dadsfam-backups' ),
					'testing'       => __( 'Testing…', 'dadsfam-backups' ),
					'genericError'  => __( 'Something went wrong. Please try again.', 'dadsfam-backups' ),
					'queued'        => __( 'Starting…', 'dadsfam-backups' ),
					'confirmCancel' => __( 'Stop the off-site upload? Your local backups are not touched.', 'dadsfam-backups' ),
					'uploadDone'    => __( 'Done — this backup is now off-site.', 'dadsfam-backups' ),
					'checking'      => __( 'Checking your cloud storage…', 'dadsfam-backups' ),
					'cloudNone'     => __( 'No backups found in your cloud storage yet', 'dadsfam-backups' ),
					'onServer'      => __( 'already on this site', 'dadsfam-backups' ),
					'encrypted'     => __( 'encrypted', 'dadsfam-backups' ),
					'onServerNote'  => __( 'This one is already on your site — restore it from the Backups tab whenever you like.', 'dadsfam-backups' ),
					/* translators: %s: download size, e.g. 68 MB */
					'sizeNote'      => __( 'About %s will be downloaded onto this site.', 'dadsfam-backups' ),
					'starting'      => __( 'Starting…', 'dadsfam-backups' ),
					'downloading'   => __( 'Downloading…', 'dadsfam-backups' ),
					'cloudReady'    => __( 'Downloaded. This backup is on your site and ready to restore.', 'dadsfam-backups' ),
					'resuming'      => __( 'Resuming…', 'dadsfam-backups' ),
					'cancelled'     => __( 'Download stopped.', 'dadsfam-backups' ),
					'cloudFailed'   => __( 'The download kept failing. The Logs tab has the detail.', 'dadsfam-backups' ),
				),
			)
		);
	}

	/**
	 * The providers this plugin connects to.
	 *
	 * @return array key => array( title, icon ).
	 */
	private function providers() {
		return array(
			'gdrive'   => array(
				'title' => __( 'Google Drive', 'dadsfam-backups' ),
				'icon'  => 'dashicons-google',
			),
			'onedrive' => array(
				'title' => __( 'OneDrive', 'dadsfam-backups' ),
				'icon'  => 'dashicons-cloud',
			),
		);
	}

	/* --------------------------------------------------------------------- */
	/* The tab                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Render the Off-site tab.
	 *
	 * @param string $tab Active tab slug.
	 */
	public function render_tab( $tab ) {
		if ( 'offsite' !== $tab ) {
			return;
		}
		$settings = dadsfam_backups_offsite_settings();
		$backups  = DadsFam_Backups_Filesystem::instance()->list_backups();
		?>
		<div class="dfb-offsite">
			<div class="dfb-card">
				<h2><span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Keep a copy somewhere else', 'dadsfam-backups' ); ?></h2>
				<p class="dfb-muted">
					<?php esc_html_e( 'A backup that only lives on the same server as your site is not really a backup. Connect Google Drive or OneDrive and every backup gets a second home — one click to connect, no keys, no developer setup.', 'dadsfam-backups' ); ?>
				</p>
			</div>

			<?php
			foreach ( $this->providers() as $key => $meta ) {
				$this->render_provider_card( $key, $meta['title'], $meta['icon'], (array) $settings['destinations'][ $key ] );
			}
			?>

			<div class="dfb-card">
				<h2><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'After a backup goes off-site', 'dadsfam-backups' ); ?></h2>
				<label class="dfb-check">
					<input type="checkbox" id="dfb-offsite-delete-local" <?php checked( ! empty( $settings['delete_local_after_upload'] ) ); ?> />
					<span><?php esc_html_e( 'Delete the local copy once it is safely off-site', 'dadsfam-backups' ); ?></span>
				</label>
				<p class="dfb-help"><?php esc_html_e( 'Saves disk space on your server. The backup stays in your cloud storage, and you can pull it back at any time from the panel below.', 'dadsfam-backups' ); ?></p>
				<div class="dfb-actions">
					<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-offsite-save"><span class="dashicons dashicons-yes"></span> <?php esc_html_e( 'Save settings', 'dadsfam-backups' ); ?></button>
					<span class="dfb-inline-status" id="dfb-offsite-save-status"></span>
				</div>
			</div>

			<div class="dfb-card">
				<h2><span class="dashicons dashicons-upload"></span> <?php esc_html_e( 'Send a backup off-site now', 'dadsfam-backups' ); ?></h2>
				<?php if ( empty( $backups ) ) : ?>
					<p class="dfb-muted"><?php esc_html_e( 'You have no backups on this site yet. Make one on the Backups tab first.', 'dadsfam-backups' ); ?></p>
				<?php else : ?>
					<div class="dfb-field">
						<label for="dfb-offsite-backup"><?php esc_html_e( 'Backup', 'dadsfam-backups' ); ?></label>
						<select id="dfb-offsite-backup" class="dfb-input">
							<?php foreach ( $backups as $id => $b ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>">
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: date and time, 2: file size */
											__( '%1$s · %2$s', 'dadsfam-backups' ),
											isset( $b['created'] ) ? wp_date( 'j M Y, H:i', (int) $b['created'] ) : $id,
											DadsFam_Backups_Filesystem::human_size( isset( $b['size'] ) ? (int) $b['size'] : 0 )
										)
									);
									?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="dfb-actions">
						<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-offsite-upload"><span class="dashicons dashicons-cloud-upload"></span> <?php esc_html_e( 'Send it off-site', 'dadsfam-backups' ); ?></button>
						<button type="button" class="dfb-btn dfb-btn-ghost dfb-hidden" id="dfb-offsite-stop"><span class="dashicons dashicons-no"></span> <?php esc_html_e( 'Stop', 'dadsfam-backups' ); ?></button>
						<span class="dfb-inline-status" id="dfb-offsite-upload-status"></span>
					</div>
					<div class="dfb-progress-wrap dfb-hidden" id="dfb-offsite-progress">
						<div class="dfb-progress"><div class="dfb-bar" id="dfb-offsite-progress-bar" style="width:0%"></div></div>
						<div class="dfb-progress-meta">
							<span id="dfb-offsite-progress-text"></span>
							<span id="dfb-offsite-progress-pct">0%</span>
						</div>
						<p class="dfb-help" id="dfb-offsite-progress-human"></p>
					</div>
				<?php endif; ?>
			</div>

			<?php $this->render_cloud_restore_card(); ?>
		</div>
		<?php
	}

	/**
	 * One provider card: connect, folder, how many to keep, test, disconnect.
	 *
	 * @param string $key   Provider key.
	 * @param string $title Display name.
	 * @param string $icon  Dashicon class.
	 * @param array  $cfg   Saved config for this provider.
	 */
	private function render_provider_card( $key, $title, $icon, $cfg ) {
		$connected = ! empty( $cfg['refresh_token'] );
		$rule      = DadsFam_Backups_Retention::rule_note( $key );

		$connect_url    = wp_nonce_url(
			admin_url( 'admin-post.php?action=dadsfam_backups_cloud_connect&provider=' . rawurlencode( $key ) ),
			'dadsfam_backups_cloud_connect_' . $key
		);
		$disconnect_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=dadsfam_backups_cloud_disconnect&provider=' . rawurlencode( $key ) ),
			'dadsfam_backups_cloud_disconnect_' . $key
		);
		?>
		<div class="dfb-card dfb-provider" data-provider="<?php echo esc_attr( $key ); ?>">
			<div class="dfb-card-head">
				<h2><span class="dashicons <?php echo esc_attr( $icon ); ?>"></span> <?php echo esc_html( $title ); ?></h2>
				<?php if ( $connected ) : ?>
					<span class="dfb-pill dfb-pill-ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Connected', 'dadsfam-backups' ); ?></span>
				<?php else : ?>
					<span class="dfb-pill"><?php esc_html_e( 'Not connected', 'dadsfam-backups' ); ?></span>
				<?php endif; ?>
			</div>

			<?php $this->render_return_notice( $key, $title ); ?>

			<?php if ( $connected ) : ?>
				<label class="dfb-check">
					<input type="checkbox" class="dfb-offsite-enabled" <?php checked( ! empty( $cfg['enabled'] ) ); ?> />
					<span><?php echo esc_html( sprintf( /* translators: provider name */ __( 'Send my backups to %s', 'dadsfam-backups' ), $title ) ); ?></span>
				</label>

				<div class="dfb-grid-2">
					<div class="dfb-field">
						<label for="dfb-<?php echo esc_attr( $key ); ?>-folder"><?php esc_html_e( 'Folder name', 'dadsfam-backups' ); ?></label>
						<input type="text" id="dfb-<?php echo esc_attr( $key ); ?>-folder" class="dfb-input dfb-offsite-folder" value="<?php echo esc_attr( $cfg['folder'] ); ?>" placeholder="DadsFam Backups" />
						<p class="dfb-help"><?php esc_html_e( 'Each site gets its own subfolder inside this one, named after the site — so a single account can hold several sites without them mixing.', 'dadsfam-backups' ); ?></p>
					</div>
					<div class="dfb-field dfb-field-narrow">
						<label for="dfb-<?php echo esc_attr( $key ); ?>-retention"><?php esc_html_e( 'How many to keep here', 'dadsfam-backups' ); ?></label>
						<input type="number" min="0" id="dfb-<?php echo esc_attr( $key ); ?>-retention" class="dfb-input dfb-offsite-retention" value="<?php echo esc_attr( (int) $cfg['retention'] ); ?>" <?php disabled( '' !== $rule ); ?> />
						<?php if ( '' !== $rule ) : ?>
							<p class="dfb-help dfb-help-rule"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <?php echo esc_html( $rule ); ?></p>
						<?php else : ?>
							<p class="dfb-help"><?php esc_html_e( '0 keeps everything.', 'dadsfam-backups' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<div class="dfb-actions">
					<button type="button" class="dfb-btn dfb-btn-secondary dfb-offsite-test" data-which="<?php echo esc_attr( $key ); ?>"><span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Test it', 'dadsfam-backups' ); ?></button>
					<span class="dfb-inline-status" data-test-status="<?php echo esc_attr( $key ); ?>"></span>
					<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( $disconnect_url ); ?>"><span class="dashicons dashicons-no"></span> <?php esc_html_e( 'Disconnect', 'dadsfam-backups' ); ?></a>
				</div>
			<?php else : ?>
				<p class="dfb-muted">
					<?php
					printf(
						/* translators: provider name */
						esc_html__( 'Click connect once and approve access. Your backups then upload to %s on their own.', 'dadsfam-backups' ),
						esc_html( $title )
					);
					?>
				</p>
				<div class="dfb-actions">
					<a class="dfb-btn dfb-btn-primary" href="<?php echo esc_url( $connect_url ); ?>"><span class="dashicons <?php echo esc_attr( $icon ); ?>"></span> <?php echo esc_html( sprintf( /* translators: provider name */ __( 'Connect %s', 'dadsfam-backups' ), $title ) ); ?></a>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The one-time message shown after coming back from the connect flow.
	 *
	 * @param string $key   Provider key.
	 * @param string $title Display name.
	 */
	private function render_return_notice( $key, $title ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only status flags on a redirect back from the connect flow.
		if ( ! isset( $_GET['dfb_cloud'] ) || sanitize_key( wp_unslash( $_GET['dfb_cloud'] ) ) !== $key ) {
			return;
		}
		$status = isset( $_GET['dfb_cloud_status'] ) ? sanitize_key( wp_unslash( $_GET['dfb_cloud_status'] ) ) : '';
		$detail = isset( $_GET['dfb_cloud_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['dfb_cloud_detail'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'connected' === $status ) {
			echo '<div class="dfb-notice dfb-notice-ok">' . esc_html( sprintf( /* translators: provider name */ __( '%s connected. Your backups can go here now.', 'dadsfam-backups' ), $title ) ) . '</div>';
		} elseif ( 'disconnected' === $status ) {
			echo '<div class="dfb-notice">' . esc_html( sprintf( /* translators: provider name */ __( '%s disconnected.', 'dadsfam-backups' ), $title ) ) . '</div>';
		} elseif ( 'error' === $status ) {
			echo '<div class="dfb-notice dfb-notice-warn">' . esc_html(
				sprintf(
					/* translators: 1: provider name, 2: reason */
					__( 'Could not connect %1$s (%2$s). Please try again.', 'dadsfam-backups' ),
					$title,
					'' !== $detail ? $detail : __( 'unknown', 'dadsfam-backups' )
				)
			) . '</div>';
		}
	}

	/**
	 * The restore-from-the-cloud panel.
	 */
	private function render_cloud_restore_card() {
		?>
		<div class="dfb-card dfb-card-accent" id="dfb-cloud-restore-card">
			<h2><span class="dashicons dashicons-cloud-saved"></span> <?php esc_html_e( 'Restore from a cloud backup', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted">
				<?php esc_html_e( 'Lost the server, or just do not have the backup here any more? Pick one of your off-site backups and it gets pulled back down onto this site. When it lands, a Restore button appears — nothing to download to your computer, nothing to re-upload, no filenames to type.', 'dadsfam-backups' ); ?>
			</p>

			<div class="dfb-restore-picker">
				<div class="dfb-restore-picker-head">
					<span class="dfb-restore-picker-title"><?php esc_html_e( 'Choose a backup', 'dadsfam-backups' ); ?></span>
					<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" id="dfb-cloud-refresh">
						<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Check again', 'dadsfam-backups' ); ?>
					</button>
				</div>

				<div class="dfb-restore-list" id="dfb-cloud-list" role="radiogroup" aria-label="<?php esc_attr_e( 'Backups available to restore', 'dadsfam-backups' ); ?>">
					<p class="dfb-restore-empty"><?php esc_html_e( 'Checking your cloud storage…', 'dadsfam-backups' ); ?></p>
				</div>
			</div>

			<div class="dfb-restore-chosen dfb-hidden" id="dfb-cloud-chosen">
				<div class="dfb-field dfb-hidden" id="dfb-cloud-dest-wrap">
					<label for="dfb-cloud-dest"><?php esc_html_e( 'Download from', 'dadsfam-backups' ); ?></label>
					<select id="dfb-cloud-dest" class="dfb-input"></select>
					<p class="dfb-help"><?php esc_html_e( 'This backup is stored in more than one place. Pick whichever is fastest for you — they are identical copies.', 'dadsfam-backups' ); ?></p>
				</div>

				<div class="dfb-field dfb-hidden" id="dfb-cloud-pass-wrap">
					<label for="dfb-cloud-pass"><?php esc_html_e( 'Passphrase', 'dadsfam-backups' ); ?></label>
					<input type="password" id="dfb-cloud-pass" class="dfb-input" autocomplete="off" />
					<p class="dfb-help"><?php esc_html_e( 'This backup is encrypted. Enter the passphrase it was encrypted with and it is unlocked here on your server — the passphrase never leaves it.', 'dadsfam-backups' ); ?></p>
				</div>

				<p class="dfb-help" id="dfb-cloud-point-note"></p>

				<div class="dfb-actions">
					<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-cloud-pull" disabled><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Bring this backup to my site', 'dadsfam-backups' ); ?></button>
					<span class="dfb-inline-status" id="dfb-cloud-status"></span>
				</div>
			</div>

			<div class="dfb-progress-wrap dfb-hidden" id="dfb-cloud-progress">
				<div class="dfb-progress"><div class="dfb-bar" id="dfb-cloud-progress-bar" style="width:0%"></div></div>
				<div class="dfb-progress-meta">
					<span id="dfb-cloud-progress-text"></span>
					<span id="dfb-cloud-progress-pct">0%</span>
				</div>
				<div class="dfb-actions">
					<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" id="dfb-cloud-cancel"><?php esc_html_e( 'Stop', 'dadsfam-backups' ); ?></button>
				</div>
			</div>

			<div class="dfb-notice dfb-notice-ok dfb-notice-action dfb-hidden" id="dfb-cloud-ready">
				<span id="dfb-cloud-ready-text"></span>
				<a class="dfb-btn dfb-btn-primary dfb-btn-small" href="<?php echo esc_url( admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=backups' ) ); ?>"><span class="dashicons dashicons-backup"></span> <?php esc_html_e( 'Restore this backup', 'dadsfam-backups' ); ?></a>
			</div>

			<div class="dfb-notice dfb-notice-warn dfb-notice-action dfb-hidden" id="dfb-cloud-error">
				<span id="dfb-cloud-error-text"></span>
				<span class="dfb-actions">
					<button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small" id="dfb-cloud-retry"><?php esc_html_e( 'Try again', 'dadsfam-backups' ); ?></button>
					<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" id="dfb-cloud-dismiss"><?php esc_html_e( 'Dismiss', 'dadsfam-backups' ); ?></button>
				</span>
			</div>
		</div>
		<?php
	}

	/* --------------------------------------------------------------------- */
	/* Connecting an account                                                 */
	/* --------------------------------------------------------------------- */

	/**
	 * The connection service in use for a provider.
	 *
	 * @param string $provider Provider key.
	 * @return string
	 */
	private function broker( $provider ) {
		$settings = dadsfam_backups_offsite_settings();
		$broker   = isset( $settings['destinations'][ $provider ]['broker'] ) ? trim( (string) $settings['destinations'][ $provider ]['broker'] ) : '';
		return untrailingslashit( '' !== $broker ? $broker : 'https://connect.dadsfam.co.za' );
	}

	/**
	 * Start the connect flow.
	 *
	 * A one-time state value is stored and re-checked on the way back, so a
	 * link someone else crafted cannot attach an account to this site.
	 */
	public function handle_connect() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'dadsfam-backups' ) );
		}
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		check_admin_referer( 'dadsfam_backups_cloud_connect_' . $provider );
		if ( ! array_key_exists( $provider, $this->providers() ) ) {
			wp_die( esc_html__( 'Unknown cloud provider.', 'dadsfam-backups' ) );
		}

		$state = wp_generate_password( 24, false, false );
		set_transient( 'dadsfam_backups_cloud_state_' . $provider, $state, 15 * MINUTE_IN_SECONDS );

		$authorize = $this->broker( $provider ) . '/authorize?' . http_build_query(
			array(
				'provider' => $provider,
				'state'    => $state,
				'return'   => admin_url( 'admin-post.php?action=dadsfam_backups_cloud_return&provider=' . rawurlencode( $provider ) ),
			)
		);
		wp_redirect( $authorize ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the external connection service, by design.
		exit;
	}

	/**
	 * Come back from the connection service.
	 *
	 * The service sends a one-time claim code rather than the token itself, so
	 * the token is fetched server-to-server and never appears in a URL, a
	 * browser history, or a server access log.
	 */
	public function handle_return() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'dadsfam-backups' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- this IS the return leg; the one-time state below is the check.
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		if ( ! array_key_exists( $provider, $this->providers() ) ) {
			wp_die( esc_html__( 'Unknown cloud provider.', 'dadsfam-backups' ) );
		}

		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		if ( '' !== $error ) {
			$this->redirect_back( $provider, 'error', $error );
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$claim = isset( $_GET['claim'] ) ? sanitize_text_field( wp_unslash( $_GET['claim'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$expected = get_transient( 'dadsfam_backups_cloud_state_' . $provider );
		delete_transient( 'dadsfam_backups_cloud_state_' . $provider );

		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			$this->redirect_back( $provider, 'error', 'state_mismatch' );
		}
		if ( '' === $claim ) {
			$this->redirect_back( $provider, 'error', 'no_claim' );
		}

		$resp = wp_remote_post(
			$this->broker( $provider ) . '/claim',
			array(
				'timeout' => 30,
				'body'    => array(
					'provider' => $provider,
					'claim'    => $claim,
				),
			)
		);
		if ( is_wp_error( $resp ) ) {
			$this->redirect_back( $provider, 'error', 'claim_network' );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $body ) || empty( $body['refresh_token'] ) ) {
			$this->redirect_back( $provider, 'error', 'claim_failed' );
		}

		$settings = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
		$settings = is_array( $settings ) ? wp_parse_args( $settings, dadsfam_backups_offsite_defaults() ) : dadsfam_backups_offsite_defaults();

		$settings['destinations'][ $provider ]['refresh_token'] = (string) $body['refresh_token'];
		$settings['destinations'][ $provider ]['enabled']       = 1;
		dadsfam_backups_offsite_save( $settings );
		delete_transient( 'dadsfam_backups_cloud_tok_' . $provider );

		DadsFam_Backups_Logger::log(
			sprintf( /* translators: provider key */ __( 'Connected cloud destination: %s.', 'dadsfam-backups' ), $provider ),
			'info'
		);
		$this->redirect_back( $provider, 'connected', '' );
	}

	/**
	 * Disconnect an account.
	 */
	public function handle_disconnect() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'dadsfam-backups' ) );
		}
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		check_admin_referer( 'dadsfam_backups_cloud_disconnect_' . $provider );
		if ( ! array_key_exists( $provider, $this->providers() ) ) {
			wp_die( esc_html__( 'Unknown cloud provider.', 'dadsfam-backups' ) );
		}

		$settings = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
		$settings = is_array( $settings ) ? wp_parse_args( $settings, dadsfam_backups_offsite_defaults() ) : dadsfam_backups_offsite_defaults();

		$settings['destinations'][ $provider ]['refresh_token'] = '';
		$settings['destinations'][ $provider ]['enabled']       = 0;
		dadsfam_backups_offsite_save( $settings );
		delete_transient( 'dadsfam_backups_cloud_tok_' . $provider );

		$this->redirect_back( $provider, 'disconnected', '' );
	}

	/**
	 * Keep a refresh token the provider swapped out mid-flight.
	 *
	 * @param string $provider Provider key.
	 * @param string $token    Replacement refresh token.
	 */
	public function persist_rotated_token( $provider, $token ) {
		if ( ! array_key_exists( $provider, $this->providers() ) || '' === (string) $token ) {
			return;
		}
		$settings = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
		if ( ! is_array( $settings ) || ! isset( $settings['destinations'][ $provider ] ) ) {
			return;
		}
		$settings['destinations'][ $provider ]['refresh_token'] = (string) $token;
		dadsfam_backups_offsite_save( $settings );
	}

	/**
	 * Back to the Off-site tab with a status flag.
	 *
	 * @param string $provider Provider key.
	 * @param string $status   connected | disconnected | error.
	 * @param string $detail   Optional reason.
	 */
	private function redirect_back( $provider, $status, $detail ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'dfb_cloud'        => $provider,
					'dfb_cloud_status' => $status,
					'dfb_cloud_detail' => $detail,
				),
				admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=offsite' )
			)
		);
		exit;
	}
}

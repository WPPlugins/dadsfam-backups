<?php
/**
 * Admin interface: branded, tabbed UI for backups, restore, scheduling,
 * settings and logs.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Admin {

	/**
	 * Singleton.
	 *
	 * @var DadsFam_Backups_Admin
	 */
	private static $instance = null;

	/**
	 * Our admin page hook suffix.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Get singleton.
	 *
	 * @return DadsFam_Backups_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . DADSFAM_BACKUPS_BASENAME, array( $this, 'action_links' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'dashboard_widget' ) );
	}

	/**
	 * Register the at-a-glance dashboard widget.
	 */
	public function dashboard_widget() {
		if ( ! current_user_can( $this->cap() ) ) {
			return;
		}
		wp_add_dashboard_widget( 'dadsfam_backups_status', __( 'DadsFam Backups', 'dadsfam-backups' ), array( $this, 'render_dashboard_widget' ) );
	}

	/**
	 * Render the dashboard widget: last backup, health, next scheduled run.
	 */
	public function render_dashboard_widget() {
		$list = DadsFam_Backups_Filesystem::instance()->list_backups();
		$last = null;
		foreach ( $list as $m ) {
			$last = $m;
			break;
		}

		// Off-site copies count as protection. Without this the widget calls a
		// site "not protected" the moment the local copy is deleted after a
		// successful upload — which is exactly what deleting it is for.
		$offsite = ( class_exists( 'DadsFam_Backups_Offsite' ) && dadsfam_backups_offsite_active() )
			? DadsFam_Backups_Offsite::instance()->summary()
			: array(
				'configured'  => false,
				'newest'      => 0,
				'last_upload' => 0,
				'uploaded'    => 0,
				'failed'      => 0,
				'pending'     => 0,
				'copies'      => 0,
			);

		$local_time = ( $last && isset( $last['created'] ) ) ? (int) $last['created'] : 0;
		$newest     = max( $local_time, (int) $offsite['newest'] );

		$dot  = '#dc2626';
		$sub  = '';
		$line = __( 'No backups yet — your site is not protected.', 'dadsfam-backups' );

		if ( $newest > 0 ) {
			$age  = time() - $newest;
			$dot  = ( $age <= 7 * DAY_IN_SECONDS ) ? '#16a34a' : '#d97706';
			$line = sprintf(
				/* translators: %s: human time diff */
				__( 'Last backup %s ago', 'dadsfam-backups' ),
				human_time_diff( $newest, time() )
			);

			if ( $local_time > 0 && $local_time >= (int) $offsite['newest'] ) {
				$sub = sprintf(
					/* translators: 1: size, 2: number of files, 3: backup type */
					__( '%1$s · %2$s files · %3$s', 'dadsfam-backups' ),
					DadsFam_Backups_Filesystem::human_size( isset( $last['size'] ) ? $last['size'] : 0 ),
					number_format_i18n( isset( $last['file_count'] ) ? $last['file_count'] : 0 ),
					ucfirst( isset( $last['type'] ) ? $last['type'] : 'manual' )
				);
			} else {
				// Nothing on this server, but a copy is safely elsewhere.
				$sub = __( 'Held off-site, not on this server.', 'dadsfam-backups' );
			}
		} elseif ( $offsite['configured'] ) {
			// Configured but nothing has landed yet — worth a nudge, not an alarm.
			$dot  = '#d97706';
			$line = __( 'No backups yet — off-site storage is ready and waiting for the first one.', 'dadsfam-backups' );
		}

		$next = wp_next_scheduled( DadsFam_Backups_Scheduler::HOOK_RUN );

		/**
		 * Filter the next scheduled run shown in the widget, so add-ons
		 * (Pro advanced schedules) can report theirs.
		 *
		 * @param int $next Unix timestamp (0 = none).
		 */
		$next   = (int) apply_filters( 'dadsfam_backups_widget_next_scheduled', (int) $next );
		$stored = count( $list );

		echo '<div style="display:flex;align-items:flex-start;gap:10px;">';
		echo '<span style="flex:0 0 auto;width:12px;height:12px;border-radius:999px;background:' . esc_attr( $dot ) . ';margin-top:4px;"></span>';
		echo '<div style="flex:1;">';
		echo '<div style="font-weight:600;color:#1e293b;">' . esc_html( $line ) . '</div>';
		if ( '' !== $sub ) {
			echo '<div style="color:#64748b;font-size:12px;margin-top:2px;">' . esc_html( $sub ) . '</div>';
		}
		echo '<div style="color:#64748b;font-size:12px;margin-top:8px;">';
		/* translators: %s: number of backups */
		echo esc_html( sprintf( _n( '%s backup stored on this server.', '%s backups stored on this server.', $stored, 'dadsfam-backups' ), number_format_i18n( $stored ) ) );

		if ( $offsite['copies'] > 0 ) {
			echo '<br>' . esc_html(
				sprintf(
					/* translators: %s: number of backups */
					_n( '%s backup stored off-site.', '%s backups stored off-site.', $offsite['copies'], 'dadsfam-backups' ),
					number_format_i18n( $offsite['copies'] )
				)
			);
		}

		if ( $next ) {
			echo '<br>' . esc_html(
				sprintf(
					/* translators: %s: human time diff */
					__( 'Next scheduled backup in %s.', 'dadsfam-backups' ),
					human_time_diff( time(), (int) $next )
				)
			);
		}

		foreach ( $this->offsite_lines( $offsite ) as $oline ) {
			echo '<br>' . esc_html( $oline );
		}

		/**
		 * Extra status lines for the widget, for add-ons.
		 *
		 * @param array $extra Array of plain-text lines.
		 */
		$extra = apply_filters( 'dadsfam_backups_widget_extra_lines', array() );
		foreach ( (array) $extra as $xline ) {
			if ( '' !== (string) $xline ) {
				echo '<br>' . esc_html( (string) $xline );
			}
		}
		echo '</div>';
		echo '<p style="margin:12px 0 0;"><a class="button button-secondary" href="' . esc_url( admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG ) ) . '">' . esc_html__( 'Open DadsFam Backups', 'dadsfam-backups' ) . '</a></p>';
		echo '</div></div>';
	}

	/**
	 * The off-site status lines for the dashboard widget.
	 *
	 * @param array $offsite Output of the off-site summary.
	 * @return array Plain-text lines.
	 */
	private function offsite_lines( array $offsite ) {
		$lines = array();
		if ( empty( $offsite['configured'] ) ) {
			return $lines;
		}

		if ( ! empty( $offsite['last_upload'] ) ) {
			if ( ! empty( $offsite['failed'] ) && empty( $offsite['uploaded'] ) ) {
				$lines[] = sprintf(
					/* translators: %s: human time diff */
					__( 'Off-site: the last upload failed %s ago — the Logs tab says why.', 'dadsfam-backups' ),
					human_time_diff( (int) $offsite['last_upload'], time() )
				);
			} else {
				$lines[] = sprintf(
					/* translators: 1: human time diff, 2: number of destinations */
					_n(
						'Off-site: last upload %1$s ago, to %2$s destination.',
						'Off-site: last upload %1$s ago, to %2$s destinations.',
						max( 1, (int) $offsite['uploaded'] ),
						'dadsfam-backups'
					),
					human_time_diff( (int) $offsite['last_upload'], time() ),
					number_format_i18n( (int) $offsite['uploaded'] )
				);
			}
		}

		if ( ! empty( $offsite['pending'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: number of backups */
				_n( '%s backup waiting to go off-site.', '%s backups waiting to go off-site.', (int) $offsite['pending'], 'dadsfam-backups' ),
				number_format_i18n( (int) $offsite['pending'] )
			);
		}

		return $lines;
	}


	/**
	 * Capability gate (shared with the AJAX layer).
	 *
	 * @return string
	 */
	private function cap() {
		return apply_filters( 'dadsfam_backups_capability', 'manage_options' );
	}

	/**
	 * Register the admin menu.
	 */
	public function menu() {
		$this->hook = add_menu_page(
			__( 'DadsFam Backups', 'dadsfam-backups' ),
			__( 'DadsFam Backups', 'dadsfam-backups' ),
			$this->cap(),
			DADSFAM_BACKUPS_SLUG,
			array( $this, 'render' ),
			'dashicons-backup',
			81
		);
	}

	/**
	 * Quick links on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Backups', 'dadsfam-backups' ) . '</a>' );
		return $links;
	}

	/**
	 * Enqueue styles + scripts only on our page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		if ( $hook !== $this->hook ) {
			return;
		}

		wp_enqueue_style( 'dadsfam-backups-admin', DADSFAM_BACKUPS_URL . 'assets/css/admin.css', array(), DADSFAM_BACKUPS_VERSION );
		wp_enqueue_script( 'dadsfam-backups-admin', DADSFAM_BACKUPS_URL . 'assets/js/admin.js', array( 'jquery' ), DADSFAM_BACKUPS_VERSION, true );

		/**
		 * Fires on the DadsFam Backups admin page so add-ons (e.g. Pro) can
		 * enqueue their own assets into the same screen.
		 *
		 * @param string $hook Current admin page hook suffix.
		 */
		do_action( 'dadsfam_backups_admin_assets', $hook );

		$engine        = DadsFam_Backups_Engine::instance();
		$restore       = DadsFam_Backups_Restore::instance();
		$backup_job    = $engine->get_job();
		$restore_job   = $restore->get_job();

		wp_localize_script(
			'dadsfam-backups-admin',
			'DadsFamBackups',
			array(
				'ajaxurl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'dadsfam_backups_admin' ),
				'thisSite'       => site_url(),
				'chunkBytes'     => DadsFam_Backups_Import::max_chunk_bytes(),
				'backupRunning'  => $engine->is_running(),
				'restoreRunning' => $restore->is_running(),
				'loginUrl'       => wp_login_url( admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG ) ),
				'backupStatus'   => $backup_job ? array(
					'progress' => isset( $backup_job['progress'] ) ? (int) $backup_job['progress'] : 0,
					'message'  => isset( $backup_job['message'] ) ? $backup_job['message'] : '',
				) : null,
				'restoreStatus'  => $restore_job ? array(
					'progress' => isset( $restore_job['progress'] ) ? (int) $restore_job['progress'] : 0,
					'message'  => isset( $restore_job['message'] ) ? $restore_job['message'] : '',
				) : null,
				'i18n'           => array(
					'confirmDelete'  => __( 'Delete this backup permanently? This cannot be undone.', 'dadsfam-backups' ),
					'confirmCancel'  => __( 'Cancel the running backup?', 'dadsfam-backups' ),
					'confirmRestore' => __( 'Restore this backup now? Your current site files and/or database will be overwritten. Make sure you have a fresh backup first.', 'dadsfam-backups' ),
					'confirmClear'   => __( 'Clear the activity log?', 'dadsfam-backups' ),
					'starting'       => __( 'Starting…', 'dadsfam-backups' ),
					'heroStart'      => __( 'Back Up Now', 'dadsfam-backups' ),
					'heroRunning'    => __( 'Running…', 'dadsfam-backups' ),
					'consoleTitle'   => __( 'Live activity', 'dadsfam-backups' ),
					'heroBusyBadge'  => __( 'Working', 'dadsfam-backups' ),
					'heroBusyHead'   => __( 'Backing up your site now', 'dadsfam-backups' ),
					'heroBusyDetail' => __( 'You can close this page. It carries on in the background and finishes on its own.', 'dadsfam-backups' ),
					'working'        => __( 'Working…', 'dadsfam-backups' ),
					'unsaved'        => __( 'You have unsaved changes', 'dadsfam-backups' ),
					'genericError'   => __( 'Something went wrong. Please try again.', 'dadsfam-backups' ),
					'pickOne'        => __( 'Select at least one thing to back up.', 'dadsfam-backups' ),
					'restorePickOne' => __( 'Tick at least one part to restore.', 'dadsfam-backups' ),
					'done'           => __( 'Done!', 'dadsfam-backups' ),
					'reloading'      => __( 'Refreshing…', 'dadsfam-backups' ),
					'confirmClone'   => __( 'Turn THIS site into a copy of the backup’s site? Everything currently here will be replaced. Continue?', 'dadsfam-backups' ),
					'cloneTitle'     => __( 'Clone onto this site', 'dadsfam-backups' ),
					'restoreTitle'   => __( 'Restore backup', 'dadsfam-backups' ),
					'cloneGo'        => __( 'Clone onto this site', 'dadsfam-backups' ),
					'restoreGo'      => __( 'Restore now', 'dadsfam-backups' ),
					'cloneBanner'    => __( 'This backup is a copy of {from}. Restoring it here makes this site ({to}) an exact copy — every link and image is rewritten to this address automatically.', 'dadsfam-backups' ),
					'cloneReady'     => __( 'Uploaded ✓ — this backup is a copy of {from}. Ready to clone it onto this site:', 'dadsfam-backups' ),
					'cloneNow'       => __( 'Clone onto this site now', 'dadsfam-backups' ),
					'restoreRelogin' => __( 'Done. You have been signed out because the restore put back the site\'s user accounts. Log in again — if this was a copy of another site, use that site\'s username and password. Taking you to the login page…', 'dadsfam-backups' ),
					'logInAgain'     => __( 'Log in again', 'dadsfam-backups' ),
					'scanning'       => __( 'Scanning the server…', 'dadsfam-backups' ),
				),
			)
		);
	}

	/* ----------------------------------------------------------------- */
	/* Rendering                                                          */
	/* ----------------------------------------------------------------- */

	/**
	 * Current tab slug.
	 *
	 * @return string
	 */
	private function current_tab() {
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$valid = array_keys( $this->tabs() );
		return in_array( $tab, $valid, true ) ? $tab : 'dashboard';
	}

	/**
	 * The admin tab list. Add-ons (e.g. Pro) can append their own tabs.
	 *
	 * @return array slug => label
	 */
	private function tabs() {
		$tabs = array(
			'dashboard' => __( 'Dashboard', 'dadsfam-backups' ),
			'backups'   => __( 'Backups', 'dadsfam-backups' ),
			'schedule'  => __( 'Schedule', 'dadsfam-backups' ),
			'settings'  => __( 'Settings', 'dadsfam-backups' ),
			'logs'      => __( 'Logs', 'dadsfam-backups' ),
		);
		/**
		 * Filter the admin tabs.
		 *
		 * @param array $tabs slug => label.
		 */
		return apply_filters( 'dadsfam_backups_admin_tabs', $tabs );
	}

	/**
	 * URL for a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function tab_url( $tab ) {
		return admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=' . $tab );
	}

	/**
	 * Render the whole page.
	 */
	public function render() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dadsfam-backups' ) );
		}

		$tab  = $this->current_tab();
		$tabs = $this->tabs();
		?>
		<div class="wrap dfb-wrap">
			<div class="dfb-header">
				<div class="dfb-header-main">
					<span class="dfb-logo" aria-hidden="true">
						<span class="dashicons dashicons-backup"></span>
					</span>
					<div>
						<h1 class="dfb-title"><?php esc_html_e( 'DadsFam Backups', 'dadsfam-backups' ); ?></h1>
						<p class="dfb-subtitle"><?php esc_html_e( 'Reliable, resumable backups for your WordPress site.', 'dadsfam-backups' ); ?></p>
					</div>
				</div>
				<span class="dfb-version">v<?php echo esc_html( DADSFAM_BACKUPS_VERSION ); ?></span>
			</div>

			<nav class="dfb-tabs">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( $this->tab_url( $slug ) ); ?>"
						class="dfb-tab <?php echo $tab === $slug ? 'is-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="dfb-body">
				<?php
				switch ( $tab ) {
					case 'dashboard':
						$this->tab_dashboard();
						break;
					case 'backups':
						$this->tab_backups();
						break;
					case 'schedule':
						$this->tab_schedule();
						break;
					case 'settings':
						$this->tab_settings();
						break;
					case 'logs':
						$this->tab_logs();
						break;
					default:
						/**
						 * Render an add-on tab (e.g. DadsFam Backups Pro). The
						 * active tab slug is passed so the add-on can match it.
						 *
						 * @param string $tab Active tab slug.
						 */
						do_action( 'dadsfam_backups_render_admin_tab', $tab );
				}
				?>
			</div>

			<p class="dfb-footer">
				<?php
				printf(
					/* translators: %s: heart icon */
					esc_html__( 'DadsFam Backups %s Built in South Africa.', 'dadsfam-backups' ),
					'·'
				);
				?>
				<a href="https://dadsfam.co.za/" target="_blank" rel="noopener noreferrer">dadsfam.co.za</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Component checkbox list.
	 *
	 * @param array  $components Current component flags.
	 * @param string $name_base Field name base, e.g. 'components' or 'settings_components'.
	 * @param string $id_prefix Unique id prefix.
	 */
	private function component_checkboxes( $components, $name_base, $id_prefix ) {
		$items = array(
			'database' => array( __( 'Database', 'dadsfam-backups' ), __( 'All your posts, pages, settings, users and orders.', 'dadsfam-backups' ) ),
			'plugins'  => array( __( 'Plugins', 'dadsfam-backups' ), __( 'Everything in wp-content/plugins.', 'dadsfam-backups' ) ),
			'themes'   => array( __( 'Themes', 'dadsfam-backups' ), __( 'Everything in your themes folder.', 'dadsfam-backups' ) ),
			'uploads'  => array( __( 'Uploads (Media)', 'dadsfam-backups' ), __( 'Your media library — images, PDFs, etc.', 'dadsfam-backups' ) ),
			'content'  => array( __( 'Other wp-content', 'dadsfam-backups' ), __( 'mu-plugins, languages, and any custom folders.', 'dadsfam-backups' ) ),
			'core'     => array( __( 'WordPress core', 'dadsfam-backups' ), __( 'wp-admin, wp-includes and root files. Usually not needed.', 'dadsfam-backups' ) ),
		);
		echo '<div class="dfb-components">';
		foreach ( $items as $key => $meta ) {
			$id      = esc_attr( $id_prefix . '-' . $key );
			$checked = ! empty( $components[ $key ] ) ? 'checked' : '';
			echo '<label class="dfb-component" for="' . esc_attr( $id ) . '">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" data-comp="' . esc_attr( $key ) . '" name="' . esc_attr( $name_base ) . '[' . esc_attr( $key ) . ']" value="1" ' . esc_attr( $checked ) . ' />';
			echo '<span class="dfb-component-text"><strong>' . esc_html( $meta[0] ) . '</strong><em>' . esc_html( $meta[1] ) . '</em></span>';
			echo '</label>';
		}
		echo '</div>';
	}

	/**
	 * Pro upsell banner.
	 *
	 * @param string $context Where it shows (changes the copy).
	 */
	private function upsell_banner( $context = 'general' ) {
		// If the Pro add-on is active it can hide this banner.
		if ( apply_filters( 'dadsfam_backups_hide_upsell', false ) ) {
			return;
		}

		$features = array(
			__( 'Send backups off-site to Amazon S3 &amp; S3-compatible, FTP/FTPS &amp; SFTP', 'dadsfam-backups' ),
			__( 'Encrypt your off-site copies so the cloud can’t read them', 'dadsfam-backups' ),
			__( 'Automatic upload after every backup, with remote retention', 'dadsfam-backups' ),
			__( 'Hourly &amp; twice-daily schedules', 'dadsfam-backups' ),
			__( 'One-click decrypt &amp; restore from off-site', 'dadsfam-backups' ),
		);
		?>
		<div class="dfb-upsell">
			<div class="dfb-upsell-content">
				<span class="dfb-pro-badge"><?php esc_html_e( 'PRO', 'dadsfam-backups' ); ?></span>
				<h3><?php esc_html_e( 'Unlock DadsFam Backups Pro', 'dadsfam-backups' ); ?></h3>
				<ul>
					<?php foreach ( $features as $f ) : ?>
						<li><?php echo wp_kses( $f, array() ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="dfb-upsell-cta">
				<a class="dfb-btn dfb-btn-gold" href="https://dadsfam.co.za/plugins/dadsfam-backups/" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Get Pro', 'dadsfam-backups' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * The guided part: three steps to a site that is genuinely safe, with the
	 * ones already done ticked off and the next one to do made obvious.
	 *
	 * Most people never finish setting a backup plugin up because nothing ever
	 * tells them what "finished" looks like. This tells them.
	 *
	 * @param array $stats The merged headline stats.
	 * @param array $sched The schedule stat.
	 * @return void
	 */
	private function safety_steps( $stats, $sched ) {
		$count    = (int) str_replace( array( ',', ' ' ), '', isset( $stats['stored']['value'] ) ? $stats['stored']['value'] : '0' );
		$sched_v  = isset( $sched['value'] ) ? (string) $sched['value'] : '';
		$on_sched = ( '' !== $sched_v && __( 'Off', 'dadsfam-backups' ) !== $sched_v );

		$steps = array(
			array(
				'key'    => 'first',
				'done'   => ( $count > 0 ),
				'title'  => __( 'Make your first backup', 'dadsfam-backups' ),
				'todo'   => __( 'One click. It takes care of everything on its own.', 'dadsfam-backups' ),
				'did'    => __( 'Done — you have something to go back to.', 'dadsfam-backups' ),
				'action' => __( 'Back up now', 'dadsfam-backups' ),
				'url'    => '',
			),
			array(
				'key'    => 'offsite',
				'done'   => false,
				'title'  => __( 'Keep a copy off this server', 'dadsfam-backups' ),
				'todo'   => __( 'A backup stored beside your site dies with your site. Connect Google Drive or OneDrive — no keys, no setup, one click.', 'dadsfam-backups' ),
				'did'    => __( 'Done — your backups live somewhere else too.', 'dadsfam-backups' ),
				'action' => __( 'Connect storage', 'dadsfam-backups' ),
				'url'    => $this->tab_url( 'offsite' ),
			),
			array(
				'key'    => 'auto',
				'done'   => $on_sched,
				'title'  => __( 'Put it on autopilot', 'dadsfam-backups' ),
				'todo'   => __( 'Backups you have to remember are backups you will forget. Pick a time and never think about it again.', 'dadsfam-backups' ),
				'did'    => __( 'Done — it runs on its own from here.', 'dadsfam-backups' ),
				'action' => __( 'Set a schedule', 'dadsfam-backups' ),
				'url'    => $this->tab_url( 'schedule' ),
			),
		);

		/**
		 * Filter the guided setup steps, so the off-site layer can mark its own
		 * step as done and add-ons can join in.
		 *
		 * @param array $steps Ordered list of steps.
		 * @param array $ctx   array( 'count', 'scheduled' ).
		 */
		$steps = (array) apply_filters(
			'dadsfam_backups_setup_steps',
			$steps,
			array(
				'count'     => $count,
				'scheduled' => $on_sched,
			)
		);

		$total = count( $steps );
		$done  = 0;
		foreach ( $steps as $step ) {
			if ( ! empty( $step['done'] ) ) {
				++$done;
			}
		}
		if ( $done >= $total ) {
			return; // Fully set up. Stop nagging — that is the whole point.
		}
		$pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
		?>
		<section class="dfb-setup" aria-label="<?php esc_attr_e( 'Setting up your safety net', 'dadsfam-backups' ); ?>">
			<div class="dfb-setup-head">
				<div>
					<h2><?php esc_html_e( 'Finish your safety net', 'dadsfam-backups' ); ?></h2>
					<p><?php esc_html_e( 'Three things and your site is properly covered. Do them in any order — this keeps track for you.', 'dadsfam-backups' ); ?></p>
				</div>
				<div class="dfb-setup-count">
					<span class="dfb-setup-count-num"><?php echo esc_html( $done . '/' . $total ); ?></span>
					<span class="dfb-setup-count-lbl"><?php esc_html_e( 'done', 'dadsfam-backups' ); ?></span>
				</div>
			</div>

			<div class="dfb-setup-track" role="presentation">
				<div class="dfb-setup-fill" style="width:<?php echo esc_attr( (string) $pct ); ?>%"></div>
			</div>

			<ol class="dfb-setup-list">
				<?php
				$n = 0;
				foreach ( $steps as $step ) :
					++$n;
					$is_done = ! empty( $step['done'] );
					?>
					<li class="dfb-setup-step <?php echo $is_done ? 'is-done' : ''; ?>">
						<span class="dfb-setup-num" aria-hidden="true">
							<?php echo $is_done ? '<span class="dashicons dashicons-yes"></span>' : esc_html( (string) $n ); ?>
						</span>
						<span class="dfb-setup-body">
							<strong><?php echo esc_html( $step['title'] ); ?></strong>
							<em><?php echo esc_html( $is_done ? $step['did'] : $step['todo'] ); ?></em>
						</span>
						<?php if ( ! $is_done ) : ?>
							<?php if ( '' !== $step['url'] ) : ?>
								<a class="dfb-setup-go" href="<?php echo esc_url( $step['url'] ); ?>">
									<?php echo esc_html( $step['action'] ); ?><span class="dashicons dashicons-arrow-right-alt2"></span>
								</a>
							<?php else : ?>
								<button type="button" class="dfb-setup-go" id="dfb-setup-start">
									<?php echo esc_html( $step['action'] ); ?><span class="dashicons dashicons-arrow-right-alt2"></span>
								</button>
							<?php endif; ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>
		<?php
	}

	/**
	 * The big tap-tiles. Everything the plugin does, as six things you press,
	 * each showing its own state — instead of six words in a menu bar.
	 *
	 * @param array $stats The merged headline stats.
	 * @param array $sched The schedule stat.
	 * @param int   $count Number of backups.
	 * @return void
	 */
	private function nav_tiles( $stats, $sched ) {
		$last  = isset( $stats['last']['value'] ) ? (string) $stats['last']['value'] : '—';
		$where = isset( $stats['last']['sub'] ) ? (string) $stats['last']['sub'] : '';
		$count = (int) str_replace( array( ',', ' ' ), '', isset( $stats['stored']['value'] ) ? $stats['stored']['value'] : '0' );
		$offs  = isset( $stats['stored']['sub'] ) ? (string) $stats['stored']['sub'] : '';

		$tiles = array(
			array(
				'tab'   => 'backups',
				'icon'  => 'dashicons-archive',
				'tone'  => 'blue',
				'title' => __( 'Your backups', 'dadsfam-backups' ),
				'state' => ( $count > 0 )
					? sprintf(
						/* translators: %s: number of backups */
						_n( '%s ready to restore', '%s ready to restore', $count, 'dadsfam-backups' ),
						number_format_i18n( $count )
					)
					: __( 'None yet', 'dadsfam-backups' ),
				'ok'    => ( $count > 0 ),
			),
			array(
				'tab'   => 'offsite',
				'icon'  => 'dashicons-cloud',
				'tone'  => 'teal',
				'title' => __( 'Off-site copies', 'dadsfam-backups' ),
				'state' => ( '' !== $offs ) ? $offs : __( 'Not connected', 'dadsfam-backups' ),
				'ok'    => ( '' !== $offs ),
			),
			array(
				'tab'   => 'schedule',
				'icon'  => 'dashicons-calendar-alt',
				'tone'  => 'amber',
				'title' => __( 'Automatic backups', 'dadsfam-backups' ),
				'state' => isset( $sched['value'] ) ? (string) $sched['value'] : __( 'Off', 'dadsfam-backups' ),
				'ok'    => ( isset( $sched['value'] ) && __( 'Off', 'dadsfam-backups' ) !== $sched['value'] ),
			),
			array(
				'tab'   => 'backups',
				'icon'  => 'dashicons-image-rotate',
				'tone'  => 'violet',
				'title' => __( 'Put my site back', 'dadsfam-backups' ),
				'state' => ( $count > 0 ) ? sprintf( /* translators: %s: time ago */ __( 'Newest is %s', 'dadsfam-backups' ), $last ) : __( 'Nothing to restore yet', 'dadsfam-backups' ),
				'ok'    => ( $count > 0 ),
			),
			array(
				'tab'   => 'settings',
				'icon'  => 'dashicons-admin-generic',
				'tone'  => 'slate',
				'title' => __( 'Settings', 'dadsfam-backups' ),
				'state' => __( 'What to include, emails, tidying up', 'dadsfam-backups' ),
				'ok'    => true,
			),
			array(
				'tab'   => 'support',
				'icon'  => 'dashicons-sos',
				'tone'  => 'slate',
				'title' => __( 'Get help', 'dadsfam-backups' ),
				'state' => __( 'A real person, not a robot', 'dadsfam-backups' ),
				'ok'    => true,
			),
		);
		/**
		 * Filter the dashboard tiles, so the off-site layer and add-ons can
		 * report their own state rather than have it inferred.
		 *
		 * @param array $tiles Ordered list of tiles.
		 */
		$tiles = (array) apply_filters( 'dadsfam_backups_dashboard_tiles', $tiles );
		?>
		<div class="dfb-tiles">
			<?php foreach ( $tiles as $tile ) : ?>
				<a class="dfb-tile dfb-tile-<?php echo esc_attr( $tile['tone'] ); ?>" href="<?php echo esc_url( $this->tab_url( $tile['tab'] ) ); ?>">
					<span class="dfb-tile-icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr( $tile['icon'] ); ?>"></span></span>
					<span class="dfb-tile-title"><?php echo esc_html( $tile['title'] ); ?></span>
					<span class="dfb-tile-state <?php echo $tile['ok'] ? 'is-ok' : 'is-off'; ?>"><?php echo esc_html( $tile['state'] ); ?></span>
					<span class="dfb-tile-go" aria-hidden="true"><span class="dashicons dashicons-arrow-right-alt2"></span></span>
				</a>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Plain-English answers to the four things that actually go wrong, written
	 * for somebody reading them in a panic. No jargon, no links to a manual —
	 * the steps are right here.
	 *
	 * @return void
	 */
	private function recovery_plan() {
		$backups_url = $this->tab_url( 'backups' );
		$offsite_url = $this->tab_url( 'offsite' );

		$cases = array(
			array(
				'icon' => 'dashicons-admin-plugins',
				'q'    => __( 'I updated something and now my site is broken', 'dadsfam-backups' ),
				'a'    => __( 'Open Your backups, find the one made just before the update, and press Restore. Your site goes back to exactly how it was. Takes a couple of minutes and you do not lose anything else.', 'dadsfam-backups' ),
				'cta'  => __( 'Open Your backups', 'dadsfam-backups' ),
				'url'  => $backups_url,
			),
			array(
				'icon' => 'dashicons-shield',
				'q'    => __( 'My site has been hacked', 'dadsfam-backups' ),
				'a'    => __( 'Restore a backup from before it happened, then change your WordPress password and your hosting password straight away. Restoring first stops the damage; changing the passwords stops them walking back in.', 'dadsfam-backups' ),
				'cta'  => __( 'Open Your backups', 'dadsfam-backups' ),
				'url'  => $backups_url,
			),
			array(
				'icon' => 'dashicons-cloud',
				'q'    => __( 'My hosting is gone and the whole server is lost', 'dadsfam-backups' ),
				'a'    => __( 'This is what off-site copies are for. Install WordPress somewhere new, install this plugin, connect the same Google Drive or OneDrive account, and your backups are listed waiting for you. Pick one and bring it back.', 'dadsfam-backups' ),
				'cta'  => __( 'Open Off-site', 'dadsfam-backups' ),
				'url'  => $offsite_url,
			),
			array(
				'icon' => 'dashicons-trash',
				'q'    => __( 'I deleted something by mistake', 'dadsfam-backups' ),
				'a'    => __( 'Restore a backup from before you deleted it. If it was a page, a post or an order, the database on its own is enough — you do not have to put the whole site back.', 'dadsfam-backups' ),
				'cta'  => __( 'Open Your backups', 'dadsfam-backups' ),
				'url'  => $backups_url,
			),
		);
		?>
		<section class="dfb-card dfb-recovery">
			<h2><span class="dashicons dashicons-editor-help"></span> <?php esc_html_e( 'If the worst happens', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Press whichever one has gone wrong and it tells you exactly what to do. Worth a read now, while nothing is on fire.', 'dadsfam-backups' ); ?></p>
			<div class="dfb-recovery-list">
				<?php foreach ( $cases as $case ) : ?>
					<details class="dfb-recovery-item">
						<summary>
							<span class="dfb-recovery-icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr( $case['icon'] ); ?>"></span></span>
							<span class="dfb-recovery-q"><?php echo esc_html( $case['q'] ); ?></span>
							<span class="dfb-recovery-chev" aria-hidden="true"><span class="dashicons dashicons-arrow-down-alt2"></span></span>
						</summary>
						<div class="dfb-recovery-a">
							<p><?php echo esc_html( $case['a'] ); ?></p>
							<a class="dfb-btn dfb-btn-secondary dfb-btn-small" href="<?php echo esc_url( $case['url'] ); ?>"><?php echo esc_html( $case['cta'] ); ?></a>
						</div>
					</details>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
	}

	/* ----------------------------------------------------------------- */
	/* Tabs                                                               */
	/* ----------------------------------------------------------------- */

	/**
	 * The one thing anybody opening this screen actually wants to know:
	 * if the site died right now, would they be all right?
	 *
	 * Everything else on the dashboard is detail. This answers it in a
	 * sentence, in a colour, before any number is read.
	 *
	 * @param array $stats   The merged headline stats.
	 * @param array $sched   The schedule stat.
	 * @param bool  $zip_ok  Whether ZipArchive is available.
	 * @param bool  $running Whether a backup is running right now.
	 * @return void
	 */
	private function protection_hero( $stats, $sched, $zip_ok, $running ) {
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

		/**
		 * Filter the protection status shown at the top of the dashboard, so
		 * the off-site layer and add-ons can speak with fuller knowledge than
		 * the local figures alone.
		 *
		 * @param array $hero  array( 'state', 'headline', 'detail' ).
		 * @param array $ctx   array( 'count', 'last', 'where', 'schedule', 'zip_ok', 'running' ).
		 */
		$hero = (array) apply_filters(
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

		$state    = isset( $hero['state'] ) ? (string) $hero['state'] : 'safe';
		$headline = isset( $hero['headline'] ) ? (string) $hero['headline'] : '';
		$detail   = isset( $hero['detail'] ) ? (string) $hero['detail'] : '';

		// Short, scannable facts. Only the ones that are actually true.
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
		$badge  = $chosen[0];
		$icon   = $chosen[1];
		?>
		<section class="dfb-hero is-<?php echo esc_attr( $state ); ?>" aria-label="<?php esc_attr_e( 'Backup protection status', 'dadsfam-backups' ); ?>">
			<div class="dfb-hero-glow" aria-hidden="true"></div>

			<div class="dfb-hero-mark" aria-hidden="true">
				<svg viewBox="0 0 120 120" class="dfb-hero-ring" role="presentation" focusable="false">
					<circle class="dfb-ring-track" cx="60" cy="60" r="52" />
					<circle class="dfb-ring-arc" cx="60" cy="60" r="52" />
				</svg>
				<span class="dfb-hero-icon"><span class="dashicons <?php echo esc_attr( $icon ); ?>"></span></span>
			</div>

			<div class="dfb-hero-copy">
				<span class="dfb-hero-badge"><?php echo esc_html( $badge ); ?></span>
				<h2 class="dfb-hero-headline"><?php echo esc_html( $headline ); ?></h2>
				<p class="dfb-hero-detail"><?php echo esc_html( $detail ); ?></p>
				<?php if ( ! empty( $facts ) ) : ?>
					<ul class="dfb-hero-facts">
						<?php foreach ( $facts as $fact ) : ?>
							<li><?php echo esc_html( $fact ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<div class="dfb-hero-action">
				<button type="button" id="dfb-hero-start" class="dfb-hero-btn" <?php disabled( ! $zip_ok || $running ); ?>>
					<span class="dashicons dashicons-backup"></span>
					<span><?php echo $running ? esc_html__( 'Running…', 'dadsfam-backups' ) : esc_html__( 'Back Up Now', 'dadsfam-backups' ); ?></span>
				</button>
				<span class="dfb-hero-action-note"><?php esc_html_e( 'Everything, in one file. Nothing to choose.', 'dadsfam-backups' ); ?></span>
			</div>
		</section>
		<?php
	}

	/**
	 * Dashboard: run a backup + quick stats.
	 */
	private function tab_dashboard() {
		$settings  = dadsfam_backups_get_settings();
		$fs        = DadsFam_Backups_Filesystem::instance();
		$backups   = $fs->list_backups();
		$count     = count( $backups );
		$last      = $count ? reset( $backups ) : null;
		$zip_ok    = DadsFam_Backups_Archiver::available();
		$scheduler = DadsFam_Backups_Scheduler::instance();
		$running   = DadsFam_Backups_Engine::instance()->is_running();

		/**
		 * Filter the "Next scheduled" quick stat so add-ons (Pro advanced
		 * schedules) can report their own schedule instead of "Off".
		 *
		 * @param array $sched_stat array( 'value' => string, 'label' => string, 'note' => string ).
		 */
		$sched_stat = apply_filters(
			'dadsfam_backups_dashboard_schedule_stat',
			array(
				'value' => ! empty( $settings['schedule_enabled'] ) ? $scheduler->next_run_human() : __( 'Off', 'dadsfam-backups' ),
				'label' => __( 'Next scheduled', 'dadsfam-backups' ),
				'note'  => '',
			)
		);

		// Local defaults for the three headline stats. Add-ons (Pro off-site
		// backups) enrich these through the dadsfam_backups_dashboard_stats filter so the
		// figures reflect copies stored off-site as well, not only what is
		// currently sitting on this server.
		$last_when = ( $last && isset( $last['created'] ) )
			? human_time_diff( (int) $last['created'], time() ) . ' ' . __( 'ago', 'dadsfam-backups' )
			: '—';
		$last_size = ( $last && isset( $last['size'] ) )
			? DadsFam_Backups_Filesystem::human_size( (int) $last['size'] )
			: '—';

		/**
		 * Filter the three headline dashboard stats: stored, last, size.
		 *
		 * Each entry is array( 'value' => string, 'label' => string, 'sub' => string ),
		 * where 'sub' is an optional small line shown under the number (empty by
		 * default). This lets the Pro add-on fold in what is stored off-site.
		 *
		 * @param array $stats Local-only defaults.
		 * @param array $ctx   array( 'count' => int, 'last' => array|null, 'backups' => array ).
		 */
		$data_stats = apply_filters(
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
		?>
		<?php if ( ! $zip_ok ) : ?>
			<div class="dfb-notice dfb-notice-error">
				<strong><?php esc_html_e( 'Heads up:', 'dadsfam-backups' ); ?></strong>
				<?php esc_html_e( 'PHP ZipArchive is not enabled on this server, so backups cannot run. Please ask your host to enable the PHP “zip” extension.', 'dadsfam-backups' ); ?>
			</div>
		<?php endif; ?>

		<?php
		DadsFam_Backups_Protect_Admin::undo_banner( 'dashboard' );
		$this->protection_hero( $data_stats, $sched_stat, $zip_ok, $running );
		$this->safety_steps( $data_stats, $sched_stat );
		$this->nav_tiles( $data_stats, $sched_stat );
		?>

		<div class="dfb-grid dfb-grid-stats dfb-grid-compact">
			<?php
			$data_stats['sched'] = $sched_stat;
			$stat_icons          = array(
				'stored' => 'dashicons-database',
				'last'   => 'dashicons-clock',
				'size'   => 'dashicons-media-archive',
				'sched'  => 'dashicons-calendar-alt',
			);
			foreach ( array( 'stored', 'last', 'size', 'sched' ) as $stat_key ) :
				$stat_row = isset( $data_stats[ $stat_key ] ) ? $data_stats[ $stat_key ] : array();
				$stat_val = isset( $stat_row['value'] ) ? $stat_row['value'] : '—';
				$stat_lbl = isset( $stat_row['label'] ) ? $stat_row['label'] : '';
				$stat_sub = isset( $stat_row['sub'] ) ? $stat_row['sub'] : '';
				?>
				<div class="dfb-stat" data-dfb-stat="<?php echo esc_attr( $stat_key ); ?>">
					<span class="dfb-stat-chip" aria-hidden="true">
						<span class="dashicons <?php echo esc_attr( $stat_icons[ $stat_key ] ); ?>"></span>
					</span>
					<span class="dfb-stat-value"><?php echo esc_html( $stat_val ); ?></span>
					<span class="dfb-stat-label"><?php echo esc_html( $stat_lbl ); ?></span>
					<span class="dfb-stat-sub"><?php echo esc_html( $stat_sub ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>

		<?php if ( ! empty( $sched_stat['note'] ) ) : ?>
			<p class="dfb-muted dfb-schedule-note"><?php echo esc_html( $sched_stat['note'] ); ?></p>
		<?php endif; ?>

		<?php
		/**
		 * Fires on the dashboard tab straight after the quick stats.
		 * The Pro add-on renders its "Off-site backups" panel here.
		 */
		do_action( 'dadsfam_backups_dashboard_after_stats' );
		?>

		<div class="dfb-card">
			<h2><?php esc_html_e( 'Create a backup', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Choose what to include, then start. You can safely leave this page once it begins — large sites are backed up in small, resumable steps so they never time out.', 'dadsfam-backups' ); ?></p>

			<div id="dfb-backup-form" class="<?php echo $running ? 'dfb-hidden' : ''; ?>">
				<?php $this->component_checkboxes( $settings['components'], 'components', 'dfb-dash' ); ?>
				<div class="dfb-actions">
					<button type="button" id="dfb-start" class="dfb-btn dfb-btn-primary" <?php disabled( ! $zip_ok ); ?>>
						<span class="dashicons dashicons-backup"></span>
						<?php esc_html_e( 'Back Up Now', 'dadsfam-backups' ); ?>
					</button>
				</div>
			</div>

			<div id="dfb-progress" class="dfb-progress-wrap <?php echo $running ? '' : 'dfb-hidden'; ?>">
				<div class="dfb-progress">
					<div id="dfb-bar" class="dfb-bar" style="width:0%"></div>
				</div>
				<div class="dfb-progress-meta">
					<span id="dfb-status" class="dfb-status"><?php esc_html_e( 'Working…', 'dadsfam-backups' ); ?></span>
					<button type="button" id="dfb-cancel" class="dfb-btn dfb-btn-ghost dfb-btn-small"><?php esc_html_e( 'Cancel', 'dadsfam-backups' ); ?></button>
				</div>
			</div>

			<div id="dfb-result" class="dfb-result dfb-hidden"></div>
		</div>

		<?php
		/**
		 * Fires right after the "Create a backup" card on the dashboard. The Pro
		 * add-on renders its off-site upload panel + progress bar here, so the
		 * upload status sits directly beneath the backup you just made.
		 */
		do_action( 'dadsfam_backups_dashboard_after_backup_card' );
		$this->recovery_plan();
		$this->server_space_card();
		DadsFam_Backups_Protect_Admin::dashboard_extras();
		?>

		<?php $this->upsell_banner( 'dashboard' ); ?>
		<?php
	}

	/**
	 * Server space: what this plugin is using on the disk, and a clean-up
	 * button that says what it is going to do BEFORE it is pressed.
	 *
	 * Until 1.13.0 the equivalent button (in Pro) shared an hourly throttle
	 * with the automatic sweep, so it usually reported "0 files / 0 B" and
	 * looked broken. It also only ever looked at the top of the staging
	 * folder, so an interrupted backup's multi-gigabyte archive — which never
	 * gets a sidecar and therefore never appears in the list — was invisible
	 * and never removed. Now the card is honest about both.
	 */
	private function server_space_card() {
		$report = DadsFam_Backups_Ajax::space_report();
		$tidy   = ( 0 === $report['removable']['count'] && 0 === $report['recoverable'] );
		?>
		<div class="dfb-card dfb-space" id="dfb-space-card" data-loaded="1">
			<div class="dfb-space-head">
				<div>
					<h2><span class="dashicons dashicons-database"></span> <?php esc_html_e( 'Space on your server', 'dadsfam-backups' ); ?></h2>
					<p class="dfb-muted"><?php esc_html_e( 'Everything this plugin has on the disk right now, and whether any of it is leftovers you can safely clear.', 'dadsfam-backups' ); ?></p>
				</div>
				<span class="dfb-space-verdict <?php echo $tidy ? 'is-tidy' : 'is-messy'; ?>" id="dfb-space-verdict">
					<?php echo $tidy ? esc_html__( '✓ All tidy', 'dadsfam-backups' ) : esc_html__( 'Leftovers found', 'dadsfam-backups' ); ?>
				</span>
			</div>

			<div class="dfb-space-tiles" id="dfb-space-tiles">
				<div class="dfb-space-tile">
					<strong id="dfb-space-backups"><?php echo esc_html( $report['backups']['human'] ); ?></strong>
					<span>
						<?php
						printf(
							/* translators: %d: number of backups */
							esc_html( _n( '%d backup kept on this server', '%d backups kept on this server', $report['backups']['count'], 'dadsfam-backups' ) ),
							(int) $report['backups']['count']
						);
						?>
					</span>
					<em><?php esc_html_e( 'Never touched by clean-up.', 'dadsfam-backups' ); ?></em>
				</div>
				<div class="dfb-space-tile <?php echo $report['removable']['count'] > 0 ? 'is-warn' : ''; ?>">
					<strong id="dfb-space-removable"><?php echo esc_html( $report['removable']['human'] ); ?></strong>
					<span id="dfb-space-removable-label">
						<?php
						printf(
							/* translators: %d: number of leftover files */
							esc_html( _n( '%d leftover you can clear', '%d leftovers you can clear', $report['removable']['count'], 'dadsfam-backups' ) ),
							(int) $report['removable']['count']
						);
						?>
					</span>
					<em><?php esc_html_e( 'Interrupted backups, abandoned staging copies, half-finished downloads.', 'dadsfam-backups' ); ?></em>
				</div>
				<div class="dfb-space-tile">
					<strong id="dfb-space-inuse"><?php echo esc_html( $report['in_use']['human'] ); ?></strong>
					<span id="dfb-space-inuse-label">
						<?php
						printf(
							/* translators: %d: number of files */
							esc_html( _n( '%d working file in use right now', '%d working files in use right now', $report['in_use']['count'], 'dadsfam-backups' ) ),
							(int) $report['in_use']['count']
						);
						?>
					</span>
					<em><?php esc_html_e( 'Belongs to a backup, upload or restore that is running. Left alone.', 'dadsfam-backups' ); ?></em>
				</div>
				<?php if ( '' !== $report['disk_free_human'] ) : ?>
				<div class="dfb-space-tile is-quiet">
					<strong><?php echo esc_html( $report['disk_free_human'] ); ?></strong>
					<span><?php esc_html_e( 'free on the disk', 'dadsfam-backups' ); ?></span>
					<em><?php esc_html_e( 'The whole server, not only this plugin.', 'dadsfam-backups' ); ?></em>
				</div>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $report['items'] ) ) : ?>
			<details class="dfb-space-details" id="dfb-space-details">
				<summary><?php esc_html_e( 'Show me exactly what is there', 'dadsfam-backups' ); ?></summary>
				<ul class="dfb-space-list" id="dfb-space-list">
					<?php foreach ( $report['items'] as $it ) : ?>
						<li class="<?php echo $it['recover'] ? 'is-recover' : ( $it['removable'] ? 'is-removable' : 'is-kept' ); ?>">
							<span class="dfb-space-list__icon" aria-hidden="true"><?php echo $it['recover'] ? '↩' : ( $it['removable'] ? '🗑' : '🔒' ); ?></span>
							<span class="dfb-space-list__what"><strong><?php echo esc_html( $it['label'] ); ?></strong> <code><?php echo esc_html( $it['name'] ); ?></code></span>
							<span class="dfb-space-list__meta">
								<?php echo esc_html( $it['human'] ); ?>
								<?php if ( '' !== $it['age'] ) : ?>
									· <?php
									/* translators: %s: how long ago */
									printf( esc_html__( 'last touched %s ago', 'dadsfam-backups' ), esc_html( $it['age'] ) );
									?>
								<?php endif; ?>
								<?php if ( '' !== $it['why'] ) : ?>
									· <?php echo esc_html( $it['why'] ); ?>
								<?php endif; ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
			<?php endif; ?>

			<div class="dfb-space-actions">
				<button type="button" class="dfb-btn <?php echo $tidy ? 'dfb-btn-secondary' : 'dfb-btn-primary'; ?>" id="dfb-space-clean" <?php disabled( $tidy ); ?>>
					<span class="dashicons dashicons-trash"></span>
					<?php
					if ( $tidy ) {
						esc_html_e( 'Nothing to clean up', 'dadsfam-backups' );
					} else {
						printf(
							/* translators: %s: human size */
							esc_html__( 'Clear %s of leftovers now', 'dadsfam-backups' ),
							esc_html( $report['removable']['human'] )
						);
					}
					?>
				</button>
				<button type="button" class="dfb-btn dfb-btn-ghost" id="dfb-space-rescan" title="<?php esc_attr_e( 'Look again', 'dadsfam-backups' ); ?>">
					<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Check again', 'dadsfam-backups' ); ?>
				</button>
				<span class="dfb-space-msg" id="dfb-space-msg" role="status"></span>
			</div>
			<p class="dfb-help"><?php esc_html_e( 'Leftovers older than a day are cleared automatically every hour. This button clears anything abandoned for more than ten minutes, and it never touches a real backup — if it finds a finished backup that had dropped off your list, it puts it back instead of deleting it.', 'dadsfam-backups' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Backups list + restore.
	 */
	private function tab_backups() {
		$fs      = DadsFam_Backups_Filesystem::instance();
		$backups = $fs->list_backups();
		$restore_running = DadsFam_Backups_Restore::instance()->is_running();
		DadsFam_Backups_Protect_Admin::undo_banner( 'backups' );
		DadsFam_Backups_Tools_Admin::putback_banner();
		?>
		<div id="dfb-restore-progress" class="dfb-card dfb-restore-card <?php echo $restore_running ? '' : 'dfb-hidden'; ?>">
			<h2><?php esc_html_e( 'Restore in progress', 'dadsfam-backups' ); ?></h2>
			<div class="dfb-progress">
				<div id="dfb-restore-bar" class="dfb-bar dfb-bar-restore" style="width:0%"></div>
			</div>
			<div class="dfb-progress-meta">
				<span id="dfb-restore-status" class="dfb-status"><?php esc_html_e( 'Working…', 'dadsfam-backups' ); ?></span>
				<button type="button" id="dfb-restore-cancel" class="dfb-btn dfb-btn-ghost dfb-btn-small"><?php esc_html_e( 'Cancel', 'dadsfam-backups' ); ?></button>
			</div>
		</div>

		<div class="dfb-card">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-upload"></span> <?php esc_html_e( 'Import a backup', 'dadsfam-backups' ); ?></h2>
			</div>
			<p class="dfb-muted"><?php esc_html_e( 'Upload a backup created by DadsFam Backups — even a large one, or one from another site — to add it here so you can restore it. Encrypted off-site copies (.zip.enc) are fine too; they are unlocked automatically using this site’s passphrase. Big files are sent in small pieces, so your host’s upload limits don’t matter.', 'dadsfam-backups' ); ?></p>
			<details class="dfb-clone-guide">
				<summary><span class="dashicons dashicons-migrate"></span> <?php esc_html_e( 'Copying your LIVE site onto this one? Read this — 30 seconds', 'dadsfam-backups' ); ?></summary>
				<ol>
					<li><?php esc_html_e( 'On your LIVE site: Back up now with Database + Uploads + Plugins + Themes ticked, and “WordPress core” left OFF. Download the .zip.', 'dadsfam-backups' ); ?></li>
					<li><?php esc_html_e( 'On THIS site: choose that .zip below and click “Upload & import”.', 'dadsfam-backups' ); ?></li>
					<li><?php esc_html_e( 'Click the big “Clone onto this site now” button that appears, and confirm once.', 'dadsfam-backups' ); ?></li>
				</ol>
				<p><?php esc_html_e( 'That’s it. This site becomes an exact copy of the live one, with every link and image pointed at this address automatically — no wp-config edits, no search-and-replace tools. Afterwards, log in with your LIVE site’s username and password.', 'dadsfam-backups' ); ?></p>
			</details>
			<div class="dfb-import-row">
				<input type="file" id="dfb-import-file" accept=".zip,.enc,application/zip,application/octet-stream" />
				<button type="button" id="dfb-import-start" class="dfb-btn dfb-btn-primary"><span class="dashicons dashicons-upload"></span> <?php esc_html_e( 'Upload &amp; import', 'dadsfam-backups' ); ?></button>
			</div>
			<div id="dfb-import-progress" class="dfb-progress dfb-hidden">
				<div id="dfb-import-bar" class="dfb-bar" style="width:0%"></div>
			</div>
			<div id="dfb-import-live" class="dfb-import-live dfb-hidden">
				<p class="dfb-import-live__head"><?php esc_html_e( 'While this is running', 'dadsfam-backups' ); ?></p>
				<ul class="dfb-import-live__list">
					<li><?php esc_html_e( 'Keep this tab open. The upload happens in your browser, so it pauses if you close it.', 'dadsfam-backups' ); ?></li>
					<li><?php esc_html_e( 'If it does stop — closed tab, dropped wifi, flat battery — nothing is lost. Choose the same file again and it carries on from where it got to.', 'dadsfam-backups' ); ?></li>
					<li><?php esc_html_e( 'The file is sent in pieces, and the size adjusts itself to your connection. A short pause between pieces is normal.', 'dadsfam-backups' ); ?></li>
					<li><?php esc_html_e( 'Nothing on this site changes yet. Uploading only adds the backup to your list — you choose separately whether to restore it.', 'dadsfam-backups' ); ?></li>
				</ul>
			</div>
			<div id="dfb-import-status" class="dfb-status dfb-import-status"></div>
			<div class="dfb-scan-row">
				<p class="dfb-muted dfb-scan-help"><?php esc_html_e( 'Already put a backup on the server (via cPanel File Manager, FTP, or copied from off-site)? Drop the .zip into this folder, then click Scan — no need to fiddle with the database:', 'dadsfam-backups' ); ?></p>
				<code class="dfb-drop-path"><?php echo esc_html( DadsFam_Backups_Filesystem::instance()->dir() ); ?></code>
				<div class="dfb-scan-btn-row">
					<button type="button" id="dfb-scan-server" class="dfb-btn dfb-btn-secondary"><span class="dashicons dashicons-search"></span> <?php esc_html_e( 'Scan for backups on the server', 'dadsfam-backups' ); ?></button>
				</div>
				<div id="dfb-scan-status" class="dfb-status"></div>
			</div>
		</div>

		<?php DadsFam_Backups_Tools_Admin::import_cards(); ?>

		<div class="dfb-card">
			<div class="dfb-card-head">
				<h2><?php esc_html_e( 'Your backups', 'dadsfam-backups' ); ?></h2>
				<a href="<?php echo esc_url( $this->tab_url( 'dashboard' ) ); ?>" class="dfb-btn dfb-btn-primary dfb-btn-small">
					<span class="dashicons dashicons-plus-alt2"></span><?php esc_html_e( 'New backup', 'dadsfam-backups' ); ?>
				</a>
			</div>

			<?php if ( empty( $backups ) ) : ?>
				<div class="dfb-empty">
					<span class="dashicons dashicons-archive"></span>
					<p><?php esc_html_e( 'No backups yet. Head to the Dashboard and create your first one.', 'dadsfam-backups' ); ?></p>
				</div>
			<?php else : ?>
				<table class="dfb-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Date', 'dadsfam-backups' ); ?></th>
							<th><?php esc_html_e( 'Type', 'dadsfam-backups' ); ?></th>
							<th><?php esc_html_e( 'Contents', 'dadsfam-backups' ); ?></th>
							<th><?php esc_html_e( 'Size', 'dadsfam-backups' ); ?></th>
							<th class="dfb-col-actions"><?php esc_html_e( 'Actions', 'dadsfam-backups' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $backups as $id => $meta ) : ?>
							<?php
							$created      = isset( $meta['created'] ) ? (int) $meta['created'] : 0;
							$date         = $created ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '—';
							$type         = isset( $meta['type'] ) ? $meta['type'] : 'manual';
							$components   = isset( $meta['components'] ) ? array_keys( array_filter( $meta['components'] ) ) : array();
							$download_url = wp_nonce_url(
								admin_url( 'admin-ajax.php?action=dadsfam_backups_download&id=' . rawurlencode( $id ) ),
								'dadsfam_backups_download'
							);
							?>
							<tr data-id="<?php echo esc_attr( $id ); ?>">
								<td>
									<strong><?php echo esc_html( $date ); ?></strong>
									<?php DadsFam_Backups_Protect_Admin::row_note( $id, $meta ); ?>
									<span class="dfb-row-sub">
										<?php
										// The row count only where it is known: a converted
										// UpdraftPlus backup has its database but no count,
										// and "0 DB rows" read as an empty database (1.15.3).
										$dfb_sub = array(
											sprintf(
												/* translators: %s: number of files */
												__( '%s files', 'dadsfam-backups' ),
												number_format_i18n( isset( $meta['file_count'] ) ? $meta['file_count'] : 0 )
											),
										);
										if ( ! empty( $meta['db_rows'] ) ) {
											$dfb_sub[] = sprintf(
												/* translators: %s: number of database rows */
												__( '%s DB rows', 'dadsfam-backups' ),
												number_format_i18n( $meta['db_rows'] )
											);
										}
										if ( isset( $meta['converted_from'] ) && 'UpdraftPlus' === $meta['converted_from'] ) {
											$dfb_sub[] = __( 'converted from UpdraftPlus', 'dadsfam-backups' );
										}
										echo esc_html( implode( ' · ', $dfb_sub ) );
										?>
									</span>
								</td>
								<td>
									<span class="dfb-badge dfb-badge-<?php echo 'scheduled' === $type ? 'info' : ( 'imported' === $type ? 'success' : 'neutral' ); ?>">
										<?php echo esc_html( ucfirst( $type ) ); ?>
									</span>
								</td>
								<td>
									<?php
									if ( empty( $components ) ) {
										echo '—';
									} else {
										echo '<span class="dfb-chips">';
										foreach ( $components as $c ) {
											echo '<span class="dfb-chip">' . esc_html( ucfirst( $c ) ) . '</span>';
										}
										echo '</span>';
									}
									?>
								</td>
								<td><?php echo esc_html( isset( $meta['size'] ) ? DadsFam_Backups_Filesystem::human_size( $meta['size'] ) : '—' ); ?></td>
								<td class="dfb-col-actions">
									<?php DadsFam_Backups_Protect_Admin::row_buttons( $id, $meta ); ?>
									<?php DadsFam_Backups_Tools_Admin::row_buttons( $id, $meta ); ?>
									<a class="dfb-btn dfb-btn-secondary dfb-btn-small" href="<?php echo esc_url( $download_url ); ?>">
										<span class="dashicons dashicons-download"></span><?php esc_html_e( 'Download', 'dadsfam-backups' ); ?>
									</a>
									<button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-verify" data-id="<?php echo esc_attr( $id ); ?>">
										<span class="dashicons dashicons-yes-alt"></span><?php esc_html_e( 'Verify', 'dadsfam-backups' ); ?>
									</button>
									<button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-restore-open"
										data-id="<?php echo esc_attr( $id ); ?>"
										data-has-db="<?php echo ! empty( $meta['components']['database'] ) ? '1' : '0'; ?>" data-foreign="<?php $dadsfam_backups_origin = ! empty( $meta['origin_site'] ) ? $meta['origin_site'] : ( ! empty( $meta['site_url'] ) ? $meta['site_url'] : '' ); echo ( '' !== $dadsfam_backups_origin && untrailingslashit( $dadsfam_backups_origin ) !== untrailingslashit( site_url() ) ) ? '1' : '0'; ?>" data-origin="<?php echo esc_attr( $dadsfam_backups_origin ); ?>" data-components="<?php $dadsfam_backups_present = array(); foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $dadsfam_backups_c ) { if ( ! empty( $meta['components'][ $dadsfam_backups_c ] ) ) { $dadsfam_backups_present[] = $dadsfam_backups_c; } } echo esc_attr( implode( ',', $dadsfam_backups_present ) ); ?>">
										<span class="dashicons <?php echo ( ! empty( $dadsfam_backups_origin ) && untrailingslashit( $dadsfam_backups_origin ) !== untrailingslashit( site_url() ) ) ? 'dashicons-migrate' : 'dashicons-update'; ?>"></span><?php echo ( ! empty( $dadsfam_backups_origin ) && untrailingslashit( $dadsfam_backups_origin ) !== untrailingslashit( site_url() ) ) ? esc_html__( 'Clone here', 'dadsfam-backups' ) : esc_html__( 'Restore', 'dadsfam-backups' ); ?>
									</button>
									<button type="button" class="dfb-btn dfb-btn-danger dfb-btn-small dfb-delete" data-id="<?php echo esc_attr( $id ); ?>">
										<span class="dashicons dashicons-trash"></span>
									</button>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<?php DadsFam_Backups_Protect_Admin::safety_card(); ?>

		<?php DadsFam_Backups_Tools_Admin::move_card(); ?>

		<?php $this->upsell_banner( 'backups' ); ?>

		<!-- Restore modal -->
		<div id="dfb-restore-modal" class="dfb-modal dfb-hidden" role="dialog" aria-modal="true" aria-labelledby="dfb-restore-title">
			<div class="dfb-modal-backdrop"></div>
			<div class="dfb-modal-box">
				<h2 id="dfb-restore-title"><?php esc_html_e( 'Restore backup', 'dadsfam-backups' ); ?></h2>
				<div id="dfb-clone-banner" class="dfb-clone-banner dfb-hidden"></div>
				<div class="dfb-notice dfb-notice-warn">
					<?php esc_html_e( 'Restoring overwrites your current site. We strongly recommend testing restores on a staging copy first, and taking a fresh backup before you begin.', 'dadsfam-backups' ); ?>
				</div>
				<?php DadsFam_Backups_Protect_Admin::restore_preview_slot(); ?>
				<input type="hidden" id="dfb-restore-id" value="" />
				<p class="dfb-restore-parts-label"><?php esc_html_e( 'Choose what to restore:', 'dadsfam-backups' ); ?></p>
				<div class="dfb-restore-parts">
					<label class="dfb-check" data-comp="database"><input type="checkbox" class="dfb-rc" value="database" checked /> <?php esc_html_e( 'Database', 'dadsfam-backups' ); ?> <span class="dfb-rc-note"><?php esc_html_e( 'content, settings, users, orders', 'dadsfam-backups' ); ?></span></label>
					<label class="dfb-check" data-comp="plugins"><input type="checkbox" class="dfb-rc" value="plugins" checked /> <?php esc_html_e( 'Plugins', 'dadsfam-backups' ); ?></label>
					<label class="dfb-check" data-comp="themes"><input type="checkbox" class="dfb-rc" value="themes" checked /> <?php esc_html_e( 'Themes', 'dadsfam-backups' ); ?></label>
					<label class="dfb-check" data-comp="uploads"><input type="checkbox" class="dfb-rc" value="uploads" checked /> <?php esc_html_e( 'Uploads', 'dadsfam-backups' ); ?> <span class="dfb-rc-note"><?php esc_html_e( 'media library', 'dadsfam-backups' ); ?></span></label>
					<label class="dfb-check" data-comp="content"><input type="checkbox" class="dfb-rc" value="content" checked /> <?php esc_html_e( 'Other wp-content', 'dadsfam-backups' ); ?></label>
					<label class="dfb-check" data-comp="core"><input type="checkbox" class="dfb-rc" value="core" checked /> <?php esc_html_e( 'WordPress core', 'dadsfam-backups' ); ?></label>
				</div>
				<p class="dfb-restore-parts-label"><?php esc_html_e( 'The web address inside your content:', 'dadsfam-backups' ); ?></p>
				<label class="dfb-check" id="dfb-restore-rewrite-row">
					<input type="checkbox" id="dfb-restore-rewrite" checked />
					<?php esc_html_e( 'Change the old address to this one', 'dadsfam-backups' ); ?>
					<span class="dfb-rc-note"><?php esc_html_e( 'recommended', 'dadsfam-backups' ); ?></span>
				</label>
				<p class="dfb-help" id="dfb-restore-rewrite-help"><?php esc_html_e( 'Leave this ticked when you are copying a site somewhere new. Every mention of the old web address — in posts, pages, menus, image links and theme settings — is changed to this site, so nothing still points back at where the backup came from. Untick it only if you want the database left word-for-word as it was: useful when you are putting a site back where it came from, or keeping an untouched copy to look at. Be aware that on a different address, unticked means images and links will still point at the old site.', 'dadsfam-backups' ); ?></p>
				<p class="dfb-help"><?php esc_html_e( 'Either way, the site address itself is always set to this install — otherwise WordPress would send you off to the old site and you would not be able to reach this copy at all.', 'dadsfam-backups' ); ?></p>
				<label class="dfb-check dfb-check-advanced"><input type="checkbox" id="dfb-restore-config" /> <?php esc_html_e( 'Also overwrite wp-config.php (advanced — usually leave off)', 'dadsfam-backups' ); ?></label>
				<p class="dfb-help" id="dfb-restore-help"><?php esc_html_e( 'Tip: to copy a whole site, leave everything ticked — that brings your content, theme and plugins across and points the addresses at this site for you. Or untick parts to restore just what you need (e.g. only Uploads, or only Plugins).', 'dadsfam-backups' ); ?></p>
				<?php DadsFam_Backups_Protect_Admin::restore_safety_option(); ?>
				<div class="dfb-modal-actions">
					<button type="button" class="dfb-btn dfb-btn-ghost" id="dfb-restore-close"><?php esc_html_e( 'Cancel', 'dadsfam-backups' ); ?></button>
					<button type="button" class="dfb-btn dfb-btn-danger" id="dfb-restore-go"><?php esc_html_e( 'Restore now', 'dadsfam-backups' ); ?></button>
				</div>
			</div>
		</div>
		<?php DadsFam_Backups_Tools_Admin::modals(); ?>
		<?php
	}

	/**
	 * Schedule tab.
	 */
	private function tab_schedule() {
		$settings  = dadsfam_backups_get_settings();
		$scheduler = DadsFam_Backups_Scheduler::instance();
		?>
		<div class="dfb-card">
			<h2><?php esc_html_e( 'Automatic backups', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Let DadsFam Backups run on its own. No server cron setup needed — it runs through WordPress and resumes itself until each backup is finished.', 'dadsfam-backups' ); ?></p>

			<div class="dfb-field dfb-field-toggle">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-schedule-enabled" <?php checked( ! empty( $settings['schedule_enabled'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Enable scheduled backups', 'dadsfam-backups' ); ?></span>
			</div>

			<div class="dfb-field">
				<label for="dfb-schedule-freq"><?php esc_html_e( 'How often', 'dadsfam-backups' ); ?></label>
				<select id="dfb-schedule-freq">
					<option value="daily" <?php selected( $settings['schedule_freq'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'dadsfam-backups' ); ?></option>
					<option value="weekly" <?php selected( $settings['schedule_freq'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'dadsfam-backups' ); ?></option>
					<option value="monthly" <?php selected( $settings['schedule_freq'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'dadsfam-backups' ); ?></option>
				</select>
				<p class="dfb-help"><?php esc_html_e( 'Need hourly or twice-daily backups? That’s available in Pro.', 'dadsfam-backups' ); ?></p>
			</div>

			<div class="dfb-field">
				<label for="dfb-schedule-time"><?php esc_html_e( 'Preferred time of day', 'dadsfam-backups' ); ?></label>
				<input type="time" id="dfb-schedule-time" value="<?php echo esc_attr( $settings['schedule_time'] ); ?>" />
				<p class="dfb-help">
					<?php
					printf(
						/* translators: %s: timezone string */
						esc_html__( 'Your site timezone is %s.', 'dadsfam-backups' ),
						'<code>' . esc_html( wp_timezone_string() ) . '</code>'
					);
					?>
				</p>
			</div>

			<?php $local_rule = DadsFam_Backups_Retention::rule_note( 'local' ); ?>
			<div class="dfb-field">
				<label for="dfb-retention"><?php esc_html_e( 'Keep this many recent backups', 'dadsfam-backups' ); ?></label>
				<input type="number" id="dfb-retention" min="0" step="1" value="<?php echo esc_attr( (int) $settings['retention'] ); ?>" <?php disabled( '' !== $local_rule ); ?> />
				<?php if ( '' !== $local_rule ) : ?>
					<p class="dfb-help dfb-help-rule"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <?php echo esc_html( $local_rule ); ?></p>
				<?php else : ?>
					<p class="dfb-help"><?php esc_html_e( 'Older backups beyond this number are deleted automatically. Set to 0 to keep everything.', 'dadsfam-backups' ); ?></p>
				<?php endif; ?>
			</div>

			<div class="dfb-next-run">
				<span class="dashicons dashicons-clock"></span>
				<?php
				printf(
					/* translators: %s: next run time */
					esc_html__( 'Next run: %s', 'dadsfam-backups' ),
					'<strong>' . esc_html( ! empty( $settings['schedule_enabled'] ) ? $scheduler->next_run_human() : __( 'Not scheduled', 'dadsfam-backups' ) ) . '</strong>'
				);
				?>
			</div>

			<div class="dfb-actions">
				<button type="button" class="dfb-btn dfb-btn-primary dfb-save-settings"><?php esc_html_e( 'Save schedule', 'dadsfam-backups' ); ?></button>
				<span class="dfb-save-status" aria-live="polite"></span>
			</div>
		</div>

		<?php DadsFam_Backups_Protect_Admin::schedule_card(); ?>

		<?php $this->upsell_banner( 'schedule' ); ?>
		<?php
	}

	/**
	 * Settings tab.
	 */
	private function tab_settings() {
		$settings = dadsfam_backups_get_settings();
		?>
		<div class="dfb-find" id="dfb-find">
			<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 2a8 8 0 105.3 14l5.4 5.4 1.4-1.4-5.4-5.4A8 8 0 0010 2zm0 2a6 6 0 110 12 6 6 0 010-12z"/></svg>
			<input type="search" id="dfb-find-input" placeholder="<?php esc_attr_e( 'Find a setting… e.g. email, exclude, download link', 'dadsfam-backups' ); ?>" autocomplete="off" />
		</div>
		<div class="dfb-find-empty" id="dfb-find-empty" hidden><?php esc_html_e( 'No setting matches that. Try another word.', 'dadsfam-backups' ); ?></div>

		<div class="dfb-card">
			<h2><?php esc_html_e( 'What to back up by default', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'These are the defaults for scheduled backups and the dashboard.', 'dadsfam-backups' ); ?></p>
			<?php $this->component_checkboxes( $settings['components'], 'settings_components', 'dfb-set' ); ?>
		</div>

		<div class="dfb-card">
			<h2><?php esc_html_e( 'Exclude files &amp; folders', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'One pattern per line. You can use names (node_modules), paths (wp-content/cache) or wildcards (*.log). Lines starting with # are ignored.', 'dadsfam-backups' ); ?></p>
			<textarea id="dfb-exclusions" rows="6" class="dfb-textarea"><?php echo esc_textarea( $settings['exclusions'] ); ?></textarea>
		</div>

		<div class="dfb-card">
			<h2><?php esc_html_e( 'Email notifications', 'dadsfam-backups' ); ?></h2>
			<div class="dfb-field dfb-field-toggle">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-email-enabled" <?php checked( ! empty( $settings['email_enabled'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Email me about backups', 'dadsfam-backups' ); ?></span>
			</div>
			<div class="dfb-field">
				<label for="dfb-email-to"><?php esc_html_e( 'Send to', 'dadsfam-backups' ); ?></label>
				<input type="text" id="dfb-email-to" class="dfb-input" value="<?php echo esc_attr( $settings['email_to'] ); ?>" placeholder="you@example.com" />
				<p class="dfb-help"><?php esc_html_e( 'Separate multiple addresses with commas.', 'dadsfam-backups' ); ?></p>
			</div>
			<div class="dfb-field">
				<label for="dfb-email-on"><?php esc_html_e( 'When', 'dadsfam-backups' ); ?></label>
				<select id="dfb-email-on">
					<option value="fail" <?php selected( $settings['email_on'], 'fail' ); ?>><?php esc_html_e( 'Only when a backup fails', 'dadsfam-backups' ); ?></option>
					<option value="all" <?php selected( $settings['email_on'], 'all' ); ?>><?php esc_html_e( 'Every backup (success &amp; failure)', 'dadsfam-backups' ); ?></option>
				</select>
			</div>

			<div class="dfb-field dfb-field-toggle" style="margin-top:6px;">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-email-download-link" <?php checked( ! empty( $settings['email_download_link'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Add a secure download link to success emails', 'dadsfam-backups' ); ?></span>
			</div>
			<p class="dfb-help"><?php esc_html_e( 'The email gets a one-off download button that streams the backup straight from your server. The link stops working automatically once it expires — no login needed to use it.', 'dadsfam-backups' ); ?></p>
			<div class="dfb-grid dfb-grid-2">
				<div class="dfb-field">
					<label for="dfb-dl-hours"><?php esc_html_e( 'Link lasts (hours)', 'dadsfam-backups' ); ?></label>
					<input type="number" id="dfb-dl-hours" class="dfb-input" min="1" max="168" step="1" value="<?php echo esc_attr( (int) $settings['dl_link_hours'] ); ?>" />
					<p class="dfb-help"><?php esc_html_e( 'After this many hours the link expires, whether it was used or not. Default: 24.', 'dadsfam-backups' ); ?></p>
				</div>
				<div class="dfb-field dfb-field-toggle">
					<label class="dfb-switch">
						<input type="checkbox" id="dfb-dl-single" <?php checked( ! empty( $settings['dl_link_single_use'] ) ); ?> />
						<span class="dfb-slider"></span>
					</label>
					<span><?php esc_html_e( 'One-time link (dies after first download)', 'dadsfam-backups' ); ?></span>
					<p class="dfb-help"><?php esc_html_e( 'Off is recommended: some email providers and virus scanners open links automatically, which would use up a one-time link before you click it.', 'dadsfam-backups' ); ?></p>
				</div>
			</div>

			<div class="dfb-field" style="margin-top:8px;">
				<button type="button" class="dfb-btn dfb-btn-secondary" id="dfb-test-email">
					<span class="dashicons dashicons-email"></span><?php esc_html_e( 'Send test email', 'dadsfam-backups' ); ?>
				</button>
				<p class="dfb-help"><?php esc_html_e( 'Sends a sample notification to the address above so you can confirm delivery and see the design. Save your settings first if you changed the address.', 'dadsfam-backups' ); ?></p>
			</div>
		</div>

		<details class="dfb-card dfb-advanced">
			<summary><?php esc_html_e( 'Performance (advanced)', 'dadsfam-backups' ); ?></summary>
			<p class="dfb-muted"><?php esc_html_e( 'Defaults work well for almost everyone. Lower these if your host has very tight limits; raise them on a powerful server to finish faster.', 'dadsfam-backups' ); ?></p>
			<div class="dfb-grid dfb-grid-2">
				<div class="dfb-field">
					<label for="dfb-tick-seconds"><?php esc_html_e( 'Seconds of work per step', 'dadsfam-backups' ); ?></label>
					<span class="dfb-field-inline"><input type="number" id="dfb-tick-seconds" min="5" max="120" step="1" value="<?php echo esc_attr( (int) $settings['tick_seconds'] ); ?>" /><button type="button" class="dfb-rec" data-target="dfb-tick-seconds" data-value="20"><?php esc_html_e( 'Recommended: 20', 'dadsfam-backups' ); ?></button></span>
					<p class="dfb-help"><?php esc_html_e( 'A backup is done in short steps so a host cannot time it out. Lower this if your host kills long requests (many shared hosts stop at 30 seconds).', 'dadsfam-backups' ); ?></p>
				</div>
				<div class="dfb-field">
					<label for="dfb-tick-files"><?php esc_html_e( 'Max files per step', 'dadsfam-backups' ); ?></label>
					<span class="dfb-field-inline"><input type="number" id="dfb-tick-files" min="25" max="5000" step="25" value="<?php echo esc_attr( (int) $settings['tick_files'] ); ?>" /><button type="button" class="dfb-rec" data-target="dfb-tick-files" data-value="500"><?php esc_html_e( 'Recommended: 500', 'dadsfam-backups' ); ?></button></span>
					<p class="dfb-help"><?php esc_html_e( 'How many files go into the archive before the plugin pauses and starts the next step.', 'dadsfam-backups' ); ?></p>
				</div>
				<div class="dfb-field">
					<label for="dfb-tick-mb"><?php esc_html_e( 'Max MB per step', 'dadsfam-backups' ); ?></label>
					<span class="dfb-field-inline"><input type="number" id="dfb-tick-mb" min="1" step="1" value="<?php echo esc_attr( (int) round( $settings['tick_bytes'] / 1048576 ) ); ?>" /><button type="button" class="dfb-rec" data-target="dfb-tick-mb" data-value="64"><?php esc_html_e( 'Recommended: 64', 'dadsfam-backups' ); ?></button></span>
					<p class="dfb-help"><?php esc_html_e( 'Same idea, by size. A step stops at whichever of these three limits it hits first.', 'dadsfam-backups' ); ?></p>
				</div>
				<div class="dfb-field">
					<label for="dfb-db-batch"><?php esc_html_e( 'Database rows per batch', 'dadsfam-backups' ); ?></label>
					<span class="dfb-field-inline"><input type="number" id="dfb-db-batch" min="50" max="20000" step="50" value="<?php echo esc_attr( (int) $settings['db_batch'] ); ?>" /><button type="button" class="dfb-rec" data-target="dfb-db-batch" data-value="2000"><?php esc_html_e( 'Recommended: 2000', 'dadsfam-backups' ); ?></button></span>
					<p class="dfb-help"><?php esc_html_e( 'How many database rows are read at a time. Lower it if the database export step runs out of memory on a huge table.', 'dadsfam-backups' ); ?></p>
				</div>
			</div>
		</details>

		<?php DadsFam_Backups_Protect_Admin::settings_card(); ?>

		<div class="dfb-card dfb-save-bar" id="dfb-save-bar">
			<span class="dfb-save-hint" id="dfb-save-hint"><?php esc_html_e( 'Changes are only applied when you save.', 'dadsfam-backups' ); ?></span>
			<span class="dfb-save-status" aria-live="polite"></span>
			<button type="button" class="dfb-btn dfb-btn-primary dfb-save-settings"><?php esc_html_e( 'Save settings', 'dadsfam-backups' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Logs tab.
	 */
	private function tab_logs() {
		$log = DadsFam_Backups_Logger::get();
		?>
		<div class="dfb-card">
			<div class="dfb-card-head">
				<h2><?php esc_html_e( 'Activity log', 'dadsfam-backups' ); ?></h2>
				<?php if ( ! empty( $log ) ) : ?>
					<button type="button" id="dfb-clear-log" class="dfb-btn dfb-btn-ghost dfb-btn-small">
						<span class="dashicons dashicons-trash"></span><?php esc_html_e( 'Clear log', 'dadsfam-backups' ); ?>
					</button>
				<?php endif; ?>
			</div>

			<?php if ( empty( $log ) ) : ?>
				<div class="dfb-empty">
					<span class="dashicons dashicons-list-view"></span>
					<p><?php esc_html_e( 'Nothing logged yet.', 'dadsfam-backups' ); ?></p>
				</div>
			<?php else : ?>
				<table class="dfb-table dfb-log-table">
					<tbody>
						<?php foreach ( $log as $entry ) : ?>
							<?php
							$level = isset( $entry['level'] ) ? $entry['level'] : 'info';
							$badge = in_array( $level, array( 'info', 'success', 'warning', 'error' ), true ) ? $level : 'info';
							$when  = isset( $entry['time'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] ) : '';
							?>
							<tr>
								<td class="dfb-log-when"><?php echo esc_html( $when ); ?></td>
								<td class="dfb-log-level"><span class="dfb-badge dfb-badge-<?php echo esc_attr( $badge ); ?>"><?php echo esc_html( ucfirst( $level ) ); ?></span></td>
								<td class="dfb-log-msg"><?php echo esc_html( isset( $entry['message'] ) ? $entry['message'] : '' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}

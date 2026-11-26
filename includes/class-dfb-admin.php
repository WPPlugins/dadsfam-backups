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
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'admin_head', array( $this, 'preload_fonts' ), 1 );
	}

	/**
	 * Ask the browser for the two fonts the screens are set in straight away,
	 * so the text does not change shape a moment after the page appears.
	 *
	 * Both files are inside the plugin; nothing is fetched from another site.
	 *
	 * @since 2.0.0
	 */
	public function preload_fonts() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $this->hook ) || $screen->id !== $this->hook ) {
			return;
		}
		foreach ( array( 'manrope-latin-wght-normal.woff2', 'sora-latin-wght-normal.woff2' ) as $file ) {
			printf(
				'<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin />' . "\n",
				esc_url( DADSFAM_BACKUPS_URL . 'assets/fonts/' . $file )
			);
		}
	}

	/**
	 * The look this person chose for the plugin's screens.
	 *
	 * Kept per person, so one administrator switching to the light look does
	 * not change it for anyone else.
	 *
	 * @since 2.0.0
	 *
	 * @return string midnight | daylight
	 */
	public static function theme() {
		$saved = get_user_meta( get_current_user_id(), 'dadsfam_backups_theme', true );
		return 'daylight' === $saved ? 'daylight' : 'midnight';
	}

	/**
	 * Mark the plugin's own screen on the page body, so the new look can
	 * colour the whole canvas and not only the box the screen sits in.
	 *
	 * @since 2.0.0
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $this->hook ) || $screen->id !== $this->hook ) {
			return $classes;
		}
		return trim( (string) $classes . ' dfb-screen dfb-theme-' . self::theme() );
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
					__( 'Off-site: the last upload failed %s ago — Help & tools → Activity says why.', 'dadsfam-backups' ),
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

		// Before the toolbar is drawn: if the record of the newest backup has
		// gone missing while the backups are still here, put it back.
		if ( class_exists( 'DadsFam_Backups_Health' ) ) {
			DadsFam_Backups_Health::remember_newest();
		}

		wp_enqueue_style( 'dadsfam-backups-admin', DADSFAM_BACKUPS_URL . 'assets/css/admin.css', array(), DADSFAM_BACKUPS_VERSION );
		// 2.0.0: the shared interface layer (dialogs, toasts, the one Save bar,
		// live status). The page script builds on it, so it loads first.
		wp_enqueue_script( 'dadsfam-backups-ui', DADSFAM_BACKUPS_URL . 'assets/js/ui.js', array( 'jquery' ), DADSFAM_BACKUPS_VERSION, true );
		wp_enqueue_script( 'dadsfam-backups-admin', DADSFAM_BACKUPS_URL . 'assets/js/admin.js', array( 'jquery', 'dadsfam-backups-ui' ), DADSFAM_BACKUPS_VERSION, true );
		wp_localize_script(
			'dadsfam-backups-ui',
			'DadsFamBackupsUI',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'dadsfam_backups_admin' ),
				'i18n'    => array(
					'ok'        => __( 'OK', 'dadsfam-backups' ),
					'cancel'    => __( 'Cancel', 'dadsfam-backups' ),
					'yes'       => __( 'Yes, go ahead', 'dadsfam-backups' ),
					'close'     => __( 'Close', 'dadsfam-backups' ),
					'sure'      => __( 'Are you sure?', 'dadsfam-backups' ),
					'note'      => __( 'Just so you know', 'dadsfam-backups' ),
					'unsaved'   => __( 'You have unsaved changes', 'dadsfam-backups' ),
					'saving'    => __( 'Saving…', 'dadsfam-backups' ),
					'saved'     => __( 'Saved. Your changes are in place.', 'dadsfam-backups' ),
					'saveFail'  => __( 'That could not be saved. Please try again.', 'dadsfam-backups' ),
					'leave'     => __( 'You have changes that are not saved yet.', 'dadsfam-backups' ),
					'pillBusy'  => __( 'Backing up…', 'dadsfam-backups' ),
					'pillSend'  => __( 'Sending off-site…', 'dadsfam-backups' ),
					'needsSave' => __( 'Save your changes first, then try that again.', 'dadsfam-backups' ),
				),
			)
		);

		/**
		 * Fires on the DadsFam Backups admin page so add-ons (e.g. Pro) can
		 * enqueue their own assets into the same screen.
		 *
		 * @param string $hook Current admin page hook suffix.
		 */
		do_action( 'dadsfam_backups_admin_assets', $hook );

		// Last of all, so one look applies to every card on the page — add-ons' included.
		wp_enqueue_style( 'dadsfam-backups-ui', DADSFAM_BACKUPS_URL . 'assets/css/ui.css', array( 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION );
		// The look itself: colours, type, icons and motion for every screen,
		// in a dark and a light version. Nothing in it changes what a screen does.
		wp_enqueue_style( 'dadsfam-backups-aurora', DADSFAM_BACKUPS_URL . 'assets/css/aurora.css', array( 'dadsfam-backups-ui' ), DADSFAM_BACKUPS_VERSION );

		$engine      = DadsFam_Backups_Engine::instance();
		$restore     = DadsFam_Backups_Restore::instance();
		$backup_job  = $engine->get_job();
		$restore_job = $restore->get_job();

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
					'confirmDelete'   => __( 'Delete this backup permanently? This cannot be undone.', 'dadsfam-backups' ),
					'confirmCancel'   => __( 'Cancel the running backup?', 'dadsfam-backups' ),
					'confirmRestore'  => __( 'Restore this backup now? Your current site files and/or database will be overwritten. Make sure you have a fresh backup first.', 'dadsfam-backups' ),
					'confirmClear'    => __( 'Clear the activity log?', 'dadsfam-backups' ),
					'starting'        => __( 'Starting…', 'dadsfam-backups' ),
					'heroStart'       => __( 'Back Up Now', 'dadsfam-backups' ),
					'heroRunning'     => __( 'Running…', 'dadsfam-backups' ),
					'consoleTitle'    => __( 'Live activity', 'dadsfam-backups' ),
					'heroBusyBadge'   => __( 'Working', 'dadsfam-backups' ),
					'heroBusyHead'    => __( 'Backing up your site now', 'dadsfam-backups' ),
					'heroBusyDetail'  => __( 'You can close this page. It carries on in the background and finishes on its own.', 'dadsfam-backups' ),
					'working'         => __( 'Working…', 'dadsfam-backups' ),
					'unsaved'         => __( 'You have unsaved changes', 'dadsfam-backups' ),
					'genericError'    => __( 'Something went wrong. Please try again.', 'dadsfam-backups' ),
					'pickOne'         => __( 'Select at least one thing to back up.', 'dadsfam-backups' ),
					'restorePickOne'  => __( 'Tick at least one part to restore.', 'dadsfam-backups' ),
					'done'            => __( 'Done!', 'dadsfam-backups' ),
					'reloading'       => __( 'Refreshing…', 'dadsfam-backups' ),
					'confirmClone'    => __( 'Turn THIS site into a copy of the backup’s site? Everything currently here will be replaced. Continue?', 'dadsfam-backups' ),
					'cloneTitle'      => __( 'Clone onto this site', 'dadsfam-backups' ),
					'restoreTitle'    => __( 'Restore backup', 'dadsfam-backups' ),
					'cloneGo'         => __( 'Clone onto this site', 'dadsfam-backups' ),
					'restoreGo'       => __( 'Restore now', 'dadsfam-backups' ),
					'cloneBanner'     => __( 'This backup is a copy of {from}. Restoring it here makes this site ({to}) an exact copy — every link and image is rewritten to this address automatically.', 'dadsfam-backups' ),
					'cloneReady'      => __( 'Uploaded ✓ — this backup is a copy of {from}. Ready to clone it onto this site:', 'dadsfam-backups' ),
					'cloneNow'        => __( 'Clone onto this site now', 'dadsfam-backups' ),
					'restoreRelogin'  => __( 'Done. You have been signed out because the restore put back the site\'s user accounts. Log in again — if this was a copy of another site, use that site\'s username and password. Taking you to the login page…', 'dadsfam-backups' ),
					'logInAgain'      => __( 'Log in again', 'dadsfam-backups' ),
					'scanning'        => __( 'Scanning the server…', 'dadsfam-backups' ),
					// 2.0.0: every sentence the page script says is translatable.
					'stalledBackup'   => __( 'Backup stalled — the server may be hitting a memory or time limit. Open Help & tools → Activity to see why, or choose Gentle under Settings → Speed & server, then try again.', 'dadsfam-backups' ),
					'stalledRestore'  => __( 'Restore stalled — the server may be hitting a memory or time limit. Open Help & tools → Activity to see why, then try again.', 'dadsfam-backups' ),
					'impChoose'       => __( 'Please choose a backup file first.', 'dadsfam-backups' ),
					'impWrongType'    => __( 'That is not a DadsFam backup — choose a .zip, or a .zip.enc if it came from encrypted off-site storage.', 'dadsfam-backups' ),
					'impChecking'     => __( 'Checking for an earlier upload…', 'dadsfam-backups' ),
					'impLeave'        => __( 'Your backup is still uploading. Leave now and it pauses — you can carry on later, but it will not finish on its own.', 'dadsfam-backups' ),
					'impPaused'       => __( '{msg} {pct}% is safely on the server — choose the same file and press Upload again to carry on from here.', 'dadsfam-backups' ),
					'impInterrupted'  => __( 'Upload interrupted.', 'dadsfam-backups' ),
					'impFailed'       => __( 'Upload failed.', 'dadsfam-backups' ),
					'impImporting'    => __( 'Checking and importing…', 'dadsfam-backups' ),
					'impImportFailed' => __( 'Import failed.', 'dadsfam-backups' ),
					'impNoFinish'     => __( 'Could not finish the import.', 'dadsfam-backups' ),
					'impAdjust'       => __( 'Adjusting piece size for this server — continuing from {pct}%…', 'dadsfam-backups' ),
					'impDropped'      => __( 'Your connection dropped repeatedly.', 'dadsfam-backups' ),
					'impRetry'        => __( 'Connection hiccup at {pct}% — retrying in {wait}s (attempt {attempt} of {max})…', 'dadsfam-backups' ),
					'impResume'       => __( 'Carrying on from where it stopped —', 'dadsfam-backups' ),
					'spLeftover1'     => __( '1 leftover you can clear', 'dadsfam-backups' ),
					'spLeftoverN'     => __( '{n} leftovers you can clear', 'dadsfam-backups' ),
					'spInUse1'        => __( '1 working file in use right now', 'dadsfam-backups' ),
					'spInUseN'        => __( '{n} working files in use right now', 'dadsfam-backups' ),
					'spTidy'          => __( '✓ All tidy', 'dadsfam-backups' ),
					'spMessy'         => __( 'Leftovers found', 'dadsfam-backups' ),
					'spNothing'       => __( 'Nothing to clean up', 'dadsfam-backups' ),
					'spClear'         => __( 'Clear {size} of leftovers now', 'dadsfam-backups' ),
					'spChecking'      => __( 'Checking…', 'dadsfam-backups' ),
					'class'           => __( 'dfb-space-msg is-busy', 'dadsfam-backups' ),
					'spNoCheck'       => __( 'Could not check. Try again.', 'dadsfam-backups' ),
					'spNoServer'      => __( 'Could not reach the server.', 'dadsfam-backups' ),
					'spClearing'      => __( 'Clearing…', 'dadsfam-backups' ),
					'spCleanFailed'   => __( 'Clean-up failed.', 'dadsfam-backups' ),
					'spNoServerSafe'  => __( 'Could not reach the server. Nothing was changed.', 'dadsfam-backups' ),
					'yesDelete'       => __( 'Yes, delete it', 'dadsfam-backups' ),
					'titleDelete'     => __( 'Delete this backup?', 'dadsfam-backups' ),
					'titleRestore'    => __( 'Restore this backup?', 'dadsfam-backups' ),
					'yesStop'         => __( 'Yes, stop it', 'dadsfam-backups' ),
					'keepGoing'       => __( 'Keep going', 'dadsfam-backups' ),
					'titleStop'       => __( 'Stop what is running?', 'dadsfam-backups' ),
					'yesClear'        => __( 'Yes, clear it', 'dadsfam-backups' ),
					'verifying'       => __( 'Verifying…', 'dadsfam-backups' ),
					'verifyOk'        => __( 'Backup verified — everything checks out.', 'dadsfam-backups' ),
					'verifyBad'       => __( 'Backup FAILED verification!', 'dadsfam-backups' ),
					'sending'         => __( 'Sending…', 'dadsfam-backups' ),
				),
			)
		);
	}

	/* ----------------------------------------------------------------- */
	/* Rendering                                                          */
	/* ----------------------------------------------------------------- */

	/**
	 * The six places everything lives (2.0.0).
	 *
	 * Eleven tabs in two rows became six sections. Each is named for what you
	 * go there to do, and every older tab still opens: it lands in the section
	 * its contents moved to.
	 *
	 * @return array slug => array( label, dashicon, one-line description ).
	 */
	private function sections() {
		return array(
			'dashboard' => array( __( 'Home', 'dadsfam-backups' ), 'dashicons-admin-home', '' ),
			'backups'   => array( __( 'Backups', 'dadsfam-backups' ), 'dashicons-archive', __( 'Every backup you can go back to. Restore one, download it, or bring one in from somewhere else.', 'dadsfam-backups' ) ),
			'offsite'   => array( __( 'Off-site', 'dadsfam-backups' ), 'dashicons-cloud', __( 'Keep a copy of every backup somewhere other than this server, so losing the server does not mean losing the backups.', 'dadsfam-backups' ) ),
			'schedule'  => array( __( 'Schedule', 'dadsfam-backups' ), 'dashicons-calendar-alt', __( 'Make backups happen on their own, and decide how many to keep.', 'dadsfam-backups' ) ),
			'settings'  => array( __( 'Settings', 'dadsfam-backups' ), 'dashicons-admin-generic', __( 'What goes into a backup, who gets told about it, and how hard it works your server.', 'dadsfam-backups' ) ),
			'help'      => array( __( 'Help & tools', 'dadsfam-backups' ), 'dashicons-sos', __( 'Check everything is healthy, see what has happened, and get help from a real person.', 'dadsfam-backups' ), __( 'Help', 'dadsfam-backups' ) ),
		);
	}

	/**
	 * Tabs registered the way they always have been. Add-ons (and this
	 * plugin's own Off-site and Support screens) still add theirs through the
	 * `dadsfam_backups_admin_tabs` filter; sections() decides where each shows.
	 *
	 * @return array
	 */
	private function tabs() {
		$tabs = array(
			'dashboard' => __( 'Dashboard', 'dadsfam-backups' ),
			'backups'   => __( 'Backups', 'dadsfam-backups' ),
			'schedule'  => __( 'Schedule', 'dadsfam-backups' ),
			'settings'  => __( 'Settings', 'dadsfam-backups' ),
			'logs'      => __( 'Logs', 'dadsfam-backups' ),
		);
		return (array) apply_filters( 'dadsfam_backups_admin_tabs', $tabs );
	}

	/**
	 * Which section an older (or add-on) tab now lives in.
	 *
	 * @return array tab slug => section slug.
	 */
	private function tab_homes() {
		/**
		 * Filter which section each registered tab is shown inside.
		 *
		 * A tab that is not listed gets its own entry at the end of the menu.
		 *
		 * @since 2.0.0
		 *
		 * @param array $homes Tab slug => section slug.
		 */
		return (array) apply_filters(
			'dadsfam_backups_tab_sections',
			array(
				'logs'          => 'help',
				'support'       => 'help',
				'dfbp_license'  => 'settings',
				'dfbp_storage'  => 'offsite',
				'dfbp_schedule' => 'schedule',
				'dfbp_tools'    => 'help',
			)
		);
	}

	/**
	 * Work out which section and view a request is for.
	 *
	 * @return array section, view, extra (an add-on tab shown on its own).
	 */
	private function route() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: which screen to show.
		$req  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$sections = $this->sections();
		$homes    = $this->tab_homes();
		$out      = array(
			'section' => 'dashboard',
			'view'    => $view,
			'extra'   => '',
		);

		if ( isset( $sections[ $req ] ) ) {
			$out['section'] = $req;
		} elseif ( isset( $homes[ $req ] ) && isset( $sections[ $homes[ $req ] ] ) ) {
			$out['section'] = $homes[ $req ];
			if ( '' === $view ) {
				// Open the part of the section the old tab's contents moved to.
				$views       = array(
					'logs'         => 'activity',
					'support'      => 'support',
					'dfbp_license' => 'licence',
					'dfbp_tools'   => 'tools',
				);
				$out['view'] = isset( $views[ $req ] ) ? $views[ $req ] : '';
			}
		} elseif ( array_key_exists( $req, $this->tabs() ) ) {
			$out['section'] = 'extra';
			$out['extra']   = $req;
		}
		return $out;
	}

	/**
	 * Add-on tabs that are shown inside a section.
	 *
	 * @param string $section Section slug.
	 * @return array Tab slugs.
	 */
	private function embeds( $section ) {
		$tabs = $this->tabs();
		$out  = array();
		foreach ( $this->tab_homes() as $tab => $home ) {
			if ( $home === $section && isset( $tabs[ $tab ] ) && ! in_array( $tab, array( 'logs', 'support' ), true ) ) {
				$out[] = $tab;
			}
		}
		return $out;
	}

	/**
	 * Print an add-on's tab inside the section it now lives in.
	 *
	 * @param string $tab Tab slug.
	 */
	private function embed( $tab ) {
		echo '<div class="dfb-embed" data-dfb-embed="' . esc_attr( $tab ) . '">';
		do_action( 'dadsfam_backups_render_admin_tab', $tab );
		echo '</div>';
	}

	/**
	 * URL of a section (or of an older tab, which lands in its section).
	 *
	 * @param string $tab  Section or tab slug.
	 * @param string $view Optional view inside the section.
	 * @return string
	 */
	private function tab_url( $tab, $view = '' ) {
		$url = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . ( 'dashboard' === $tab ? '' : '&tab=' . $tab ) );
		return ( '' !== $view ) ? $url . '&view=' . $view : $url;
	}

	/**
	 * Render the admin page.
	 */
	public function render() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dadsfam-backups' ) );
		}
		$route    = $this->route();
		$section  = $route['section'];
		$sections = $this->sections();
		$homes    = $this->tab_homes();
		$hero     = DadsFam_Backups_Status::hero( DadsFam_Backups_Status::dashboard() );
		?>
		<div class="wrap dfb-wrap dfb-v2 dfb-au" id="dfb-app" data-dfb-section="<?php echo esc_attr( $section ); ?>" data-dfb-theme="<?php echo esc_attr( self::theme() ); ?>">
			<h1 class="screen-reader-text"><?php esc_html_e( 'DadsFam Backups', 'dadsfam-backups' ); ?></h1>
			<div class="dfb-mast">
				<div class="dfb-header">
					<div class="dfb-header-main">
						<span class="dfb-logo" aria-hidden="true">
							<span class="dashicons dashicons-backup"></span>
						</span>
						<div>
							<p class="dfb-title"><?php esc_html_e( 'DadsFam Backups', 'dadsfam-backups' ); ?></p>
							<p class="dfb-subtitle"><?php esc_html_e( 'Your whole site, safe — and one click to put it back.', 'dadsfam-backups' ); ?></p>
						</div>
					</div>
					<div class="dfb-header-side">
						<a class="dfb-pill is-<?php echo esc_attr( $hero['state'] ); ?>" id="dfb-pill" href="<?php echo esc_url( $this->tab_url( 'dashboard' ) ); ?>">
							<span class="dfb-pill-dot" aria-hidden="true"></span>
							<span class="dfb-pill-text" id="dfb-pill-text"><?php echo esc_html( $hero['badge'] ); ?></span>
						</a>
						<button type="button" class="dfb-theme-toggle" id="dfb-theme-toggle" aria-pressed="<?php echo 'daylight' === self::theme() ? 'true' : 'false'; ?>" title="<?php esc_attr_e( 'Switch between the dark and the light look', 'dadsfam-backups' ); ?>">
							<span class="dfb-theme-knob" aria-hidden="true"></span>
							<span class="screen-reader-text"><?php esc_html_e( 'Use the light look', 'dadsfam-backups' ); ?></span>
						</button>
						<span class="dfb-version">v<?php echo esc_html( DADSFAM_BACKUPS_VERSION ); ?></span>
					</div>
				</div>
				<nav class="dfb-tabs dfb-nav" aria-label="<?php esc_attr_e( 'DadsFam Backups sections', 'dadsfam-backups' ); ?>">
					<?php foreach ( $sections as $slug => $info ) : ?>
						<a href="<?php echo esc_url( $this->tab_url( $slug ) ); ?>" class="dfb-tab dfb-nav-item <?php echo $section === $slug ? 'is-active' : ''; ?>" <?php echo $section === $slug ? 'aria-current="page"' : ''; ?>>
							<span class="dashicons <?php echo esc_attr( $info[1] ); ?>" aria-hidden="true"></span>
							<span class="dfb-nav-label"<?php echo empty( $info[3] ) ? '' : ' data-short="' . esc_attr( $info[3] ) . '"'; ?>><?php echo esc_html( $info[0] ); ?></span>
						</a>
					<?php endforeach; ?>
					<?php
					// A tab from an add-on this plugin has no section for keeps a place of its own.
					foreach ( $this->tabs() as $slug => $label ) :
						if ( isset( $sections[ $slug ] ) || isset( $homes[ $slug ] ) ) {
							continue;
						}
						?>
						<a href="<?php echo esc_url( $this->tab_url( $slug ) ); ?>" class="dfb-tab dfb-nav-item <?php echo $route['extra'] === $slug ? 'is-active' : ''; ?>">
							<span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span>
							<span class="dfb-nav-label"><?php echo esc_html( $label ); ?></span>
						</a>
					<?php endforeach; ?>
				</nav>
			</div>

			<div class="dfb-body dfb-section-<?php echo esc_attr( $section ); ?>">
				<?php if ( isset( $sections[ $section ] ) && '' !== $sections[ $section ][2] ) : ?>
					<header class="dfb-page-head">
						<h2><?php echo esc_html( $sections[ $section ][0] ); ?></h2>
						<p><?php echo esc_html( $sections[ $section ][2] ); ?></p>
					</header>
				<?php endif; ?>
				<?php
				switch ( $section ) {
					case 'dashboard':
						$this->tab_dashboard();
						break;
					case 'backups':
						$this->tab_backups();
						break;
					case 'offsite':
						$this->tab_offsite();
						break;
					case 'schedule':
						$this->tab_schedule();
						break;
					case 'settings':
						$this->tab_settings( $route['view'] );
						break;
					case 'help':
						$this->tab_help( $route['view'] );
						break;
					default:
						do_action( 'dadsfam_backups_render_admin_tab', $route['extra'] );
				}
				?>
			</div>

			<div class="dfb-savebar" id="dfb-savebar" hidden>
				<span class="dfb-savebar-text" id="dfb-savebar-text"><?php esc_html_e( 'You have unsaved changes', 'dadsfam-backups' ); ?></span>
				<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" id="dfb-savebar-undo"><?php esc_html_e( 'Discard', 'dadsfam-backups' ); ?></button>
				<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-savebar-save"><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e( 'Save changes', 'dadsfam-backups' ); ?></button>
			</div>
			<div class="dfb-toasts" id="dfb-toasts" aria-live="polite"></div>

			<p class="dfb-footer">
				<?php
				printf(
					/* translators: %s: separator dot */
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
	 * A row of views inside a section, and which one is open.
	 *
	 * @param string $section Section slug.
	 * @param array  $views   View slug => array( label, dashicon ).
	 * @param string $current Requested view.
	 * @return string The view that is open.
	 */
	private function views_nav( $section, $views, $current ) {
		if ( ! isset( $views[ $current ] ) ) {
			$current = (string) key( $views );
		}
		echo '<div class="dfb-views" role="tablist" aria-label="' . esc_attr__( 'Parts of this section', 'dadsfam-backups' ) . '">';
		foreach ( $views as $slug => $info ) {
			printf(
				'<a class="dfb-view-tab%1$s" role="tab" aria-selected="%2$s" data-dfb-view="%3$s" href="%4$s"><span class="dashicons %5$s" aria-hidden="true"></span>%6$s</a>',
				$slug === $current ? ' is-active' : '',
				$slug === $current ? 'true' : 'false',
				esc_attr( $slug ),
				esc_url( $this->tab_url( $section, $slug ) ),
				esc_attr( $info[1] ),
				esc_html( $info[0] )
			);
		}
		echo '</div>';
		return $current;
	}

	/**
	 * Open one view's panel.
	 *
	 * @param string $slug    View slug.
	 * @param string $current The view that is open.
	 */
	private function view_open( $slug, $current ) {
		echo '<div class="dfb-view" role="tabpanel" data-dfb-view="' . esc_attr( $slug ) . '"' . ( $slug === $current ? '' : ' hidden' ) . '>';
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
	 * The status panel: one plain-English answer to "is my site safe?".
	 *
	 * @param array $hero    Result of DadsFam_Backups_Status::hero().
	 * @param bool  $zip_ok  Whether backups can run at all.
	 * @param bool  $running Whether a backup is running now.
	 */
	private function protection_hero( $hero, $zip_ok, $running ) {
		?>
		<section class="dfb-hero is-<?php echo esc_attr( $hero['state'] ); ?>" id="dfb-hero" aria-label="<?php esc_attr_e( 'Backup protection status', 'dadsfam-backups' ); ?>">
			<div class="dfb-hero-glow" aria-hidden="true"></div>
			<div class="dfb-hero-mark" aria-hidden="true">
				<svg viewBox="0 0 120 120" class="dfb-hero-ring" role="presentation" focusable="false">
					<circle class="dfb-ring-track" cx="60" cy="60" r="52" />
					<circle class="dfb-ring-arc" cx="60" cy="60" r="52" />
				</svg>
				<span class="dfb-hero-icon"><span class="dashicons <?php echo esc_attr( $hero['icon'] ); ?>"></span></span>
			</div>
			<div class="dfb-hero-copy">
				<span class="dfb-hero-badge"><?php echo esc_html( $hero['badge'] ); ?></span>
				<h2 class="dfb-hero-headline"><?php echo esc_html( $hero['headline'] ); ?></h2>
				<p class="dfb-hero-detail"><?php echo esc_html( $hero['detail'] ); ?></p>
				<ul class="dfb-hero-facts" id="dfb-hero-facts"<?php echo empty( $hero['facts'] ) ? ' hidden' : ''; ?>>
					<?php foreach ( $hero['facts'] as $fact ) : ?>
						<li><?php echo esc_html( $fact ); ?></li>
					<?php endforeach; ?>
				</ul>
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
	 * Under the status panel: the progress of a running backup, and — folded
	 * away until somebody wants it — the choice of what goes in.
	 *
	 * @param array $settings Plugin settings.
	 * @param bool  $zip_ok   Whether backups can run at all.
	 * @param bool  $running  Whether a backup is running now.
	 */
	private function runner_card( $settings, $zip_ok, $running ) {
		?>
		<div class="dfb-card dfb-runner" id="dfb-runner">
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
			<details class="dfb-choose" id="dfb-choose">
				<summary>
					<span class="dashicons dashicons-admin-settings" aria-hidden="true"></span>
					<span class="dfb-choose-text">
						<strong><?php esc_html_e( 'Only want part of the site?', 'dadsfam-backups' ); ?></strong>
						<em><?php esc_html_e( 'Choose what goes into this backup. Leave it alone to back up everything.', 'dadsfam-backups' ); ?></em>
					</span>
					<span class="dfb-choose-chev dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</summary>
				<div id="dfb-backup-form" class="<?php echo $running ? 'dfb-hidden' : ''; ?>">
					<?php $this->component_checkboxes( $settings['components'], 'components', 'dfb-dash' ); ?>
					<div class="dfb-actions">
						<button type="button" id="dfb-start" class="dfb-btn dfb-btn-primary" <?php disabled( ! $zip_ok ); ?>>
							<span class="dashicons dashicons-backup"></span>
							<?php esc_html_e( 'Back up just these', 'dadsfam-backups' ); ?>
						</button>
						<span class="dfb-muted"><?php esc_html_e( 'You can leave this page once it starts — it carries on by itself.', 'dadsfam-backups' ); ?></span>
					</div>
				</div>
			</details>
		</div>
		<?php
	}

	/**
	 * "Where your backups are": this server and every off-site destination,
	 * each with what it holds and what it is doing right now. Repainted every
	 * few seconds from the same snapshot that built it.
	 */
	private function locations_panel() {
		$loc     = DadsFam_Backups_Status::locations();
		$offsite = $loc['offsite'];
		$icons   = array(
			'gdrive'   => 'dashicons-google',
			'onedrive' => 'dashicons-cloud',
			's3'       => 'dashicons-database',
			'ftp'      => 'dashicons-admin-network',
			'sftp'     => 'dashicons-lock',
		);
		$on      = 0;
		foreach ( $offsite['destinations'] as $dest ) {
			if ( 'off' !== $dest['state'] ) {
				++$on;
			}
		}
		?>
		<section class="dfb-card dfb-places" id="dfb-dash-offsite" data-dfb-cold="<?php echo esc_attr( $offsite['cold'] ? '1' : '0' ); ?>" aria-label="<?php esc_attr_e( 'Where your backups are', 'dadsfam-backups' ); ?>">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-location" aria-hidden="true"></span> <?php esc_html_e( 'Where your backups are', 'dadsfam-backups' ); ?></h2>
				<?php if ( $offsite['active'] ) : ?>
					<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( $this->tab_url( 'offsite' ) ); ?>"><?php esc_html_e( 'Manage off-site', 'dadsfam-backups' ); ?></a>
				<?php endif; ?>
			</div>
			<div class="dfb-places-grid">
				<div class="dfb-place is-<?php echo esc_attr( $loc['local']['count'] > 0 ? 'ok' : 'empty' ); ?>" data-dfb-place="local">
					<span class="dfb-place-icon" aria-hidden="true"><span class="dashicons dashicons-admin-site-alt3"></span></span>
					<span class="dfb-place-body">
						<span class="dfb-place-name"><?php esc_html_e( 'This server', 'dadsfam-backups' ); ?></span>
						<span class="dfb-place-line" data-dfb-line><?php echo esc_html( $loc['local']['line'] ); ?></span>
					</span>
					<span class="dfb-place-dot" aria-hidden="true"></span>
				</div>
				<?php foreach ( $offsite['destinations'] as $dest ) : ?>
					<?php
					if ( 'off' === $dest['state'] && $on > 0 ) {
						continue; // Something is connected: the ones that are not are on the Off-site screen.
					}
					$icon = isset( $icons[ $dest['key'] ] ) ? $icons[ $dest['key'] ] : 'dashicons-cloud';
					?>
					<a class="dfb-place is-<?php echo esc_attr( $dest['state'] ); ?>" data-dfb-place="<?php echo esc_attr( $dest['key'] ); ?>" href="<?php echo esc_url( $this->tab_url( 'offsite' ) ); ?>">
						<span class="dfb-place-icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr( $icon ); ?>"></span></span>
						<span class="dfb-place-body">
							<span class="dfb-place-name"><?php echo esc_html( $dest['label'] ); ?></span>
							<span class="dfb-place-line" data-dfb-line><?php echo esc_html( $dest['line'] ); ?></span>
							<span class="dfb-place-bar" aria-hidden="true"><i data-dfb-bar style="width:<?php echo esc_attr( (string) (int) $dest['pct'] ); ?>%"></i></span>
						</span>
						<span class="dfb-place-dot" aria-hidden="true"></span>
					</a>
				<?php endforeach; ?>
			</div>
			<?php if ( $offsite['active'] && 0 === $on ) : ?>
				<p class="dfb-places-warn">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<?php esc_html_e( 'Every backup is on the same server as your site. If the server is lost, so are they. Connecting one of these takes a minute.', 'dadsfam-backups' ); ?>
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
			<p class="dfb-places-note">
				<span id="dfb-places-pending"><?php echo esc_html( $offsite['pending_line'] ); ?></span>
				<span id="dfb-places-checked"><?php echo esc_html( $offsite['checked'] ); ?></span>
			</p>
		</section>
		<?php
	}

	/**
	 * The last few things that happened, in the plugin's own words.
	 */
	private function recent_activity() {
		$log = array_slice( (array) DadsFam_Backups_Logger::get(), 0, 6 );
		?>
		<section class="dfb-card dfb-recent">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-list-view" aria-hidden="true"></span> <?php esc_html_e( 'What has been happening', 'dadsfam-backups' ); ?></h2>
				<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( $this->tab_url( 'help', 'activity' ) ); ?>"><?php esc_html_e( 'See everything', 'dadsfam-backups' ); ?></a>
			</div>
			<?php if ( empty( $log ) ) : ?>
				<p class="dfb-muted"><?php esc_html_e( 'Nothing yet. Your first backup shows up here.', 'dadsfam-backups' ); ?></p>
			<?php else : ?>
				<ul class="dfb-recent-list">
					<?php foreach ( $log as $entry ) : ?>
						<?php
						$level = isset( $entry['level'] ) && in_array( $entry['level'], array( 'info', 'success', 'warning', 'error' ), true ) ? $entry['level'] : 'info';
						?>
						<li class="is-<?php echo esc_attr( $level ); ?>">
							<span class="dfb-recent-dot" aria-hidden="true"></span>
							<span class="dfb-recent-msg"><?php echo esc_html( isset( $entry['message'] ) ? $entry['message'] : '' ); ?></span>
							<span class="dfb-recent-when"><?php echo esc_html( DadsFam_Backups_Status::ago( isset( $entry['time'] ) ? (int) $entry['time'] : 0 ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * What changed in this version, shown once to a site that was updated.
	 *
	 * @param bool $always Show it whether or not it has been dismissed (Help & tools).
	 */
	private function whats_new( $always = false ) {
		if ( ! $always && ! get_option( 'dadsfam_backups_whats_new' ) ) {
			return;
		}
		$moved = array(
			__( 'Logs', 'dadsfam-backups' )    => __( 'Help & tools → Activity', 'dadsfam-backups' ),
			__( 'Support', 'dadsfam-backups' ) => __( 'Help & tools → Get help', 'dadsfam-backups' ),
		);
		// An add-on tab that is now shown inside a section says so too.
		$tabs     = $this->tabs();
		$sections = $this->sections();
		foreach ( $this->tab_homes() as $tab => $home ) {
			if ( isset( $tabs[ $tab ], $sections[ $home ] ) && ! in_array( $tab, array( 'logs', 'support' ), true ) ) {
				$moved[ (string) $tabs[ $tab ] ] = $sections[ $home ][0];
			}
		}
		/**
		 * Filter the "where things moved to" list in the What's New panel.
		 *
		 * @since 2.0.0
		 *
		 * @param array $moved Old tab name => where it is now.
		 */
		$moved = (array) apply_filters( 'dadsfam_backups_whats_new_moved', $moved );
		?>
		<section class="dfb-card dfb-news" id="dfb-news">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-megaphone" aria-hidden="true"></span> <?php esc_html_e( 'New in version 2.1', 'dadsfam-backups' ); ?></h2>
				<?php if ( ! $always ) : ?>
					<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" id="dfb-news-dismiss"><?php esc_html_e( 'Got it', 'dadsfam-backups' ); ?></button>
				<?php endif; ?>
			</div>
			<ul class="dfb-news-list">
				<li><strong><?php esc_html_e( 'Autopilot keeps up with a change of pace (2.1.1).', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'When backups get much quicker or slower for good, Autopilot used to go on quoting the old time for about a week. Now it takes the time from the backups since the change — five in a row at the new pace is enough — and tells you that backups got quicker or slower, since when, and what they took before.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'S3 storage by its right name (2.1.1).', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'Storage that speaks S3 but is not Amazon’s was being called “Amazon S3”. It is now called “S3 storage”.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Autopilot (2.1.0).', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'The plugin now looks after itself. It learns what a normal backup of this site looks like and says when one is not, puts a short list of faults right without being asked, and answers questions about your backups in plain English. It runs on this server and sends nothing anywhere. Find it on the Home screen and under Help & tools → Autopilot.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Lighter, quicker screens (2.1.0).', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'These screens used to keep your computer busy even while nothing was happening. Same look, a fraction of the work — and a section starts loading the moment the mouse rests on it.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Off-site copies that arrive on a bad day (2.0.1).', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'A storage server that goes quiet for a minute no longer costs you the copy. The part that stalled is sent again, a destination that failed is tried again by itself a few minutes later, and nothing that has already arrived is sent twice.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'A new look, dark or light.', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'Every screen has been redrawn. The switch at the top of the screen changes between the dark and the light version, and remembers which one you like.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Everything has a simpler home.', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'Six sections instead of a double row of tabs, each named for what you go there to do. Nothing was removed, and your settings are exactly as you left them.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Backups are several times faster and far lighter on your server.', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'The backup file is now written once instead of being rewritten at every step, and the database is read in a way that does not slow down on big tables.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Scheduled backups finish in one go', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'instead of a little at a time between visits.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'Nothing added to your visitors’ page loads.', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'When no backup is running, the plugin no longer asks your database anything as a page loads. It used to ask four times on every page view.', 'dadsfam-backups' ); ?></li>
				<li><strong><?php esc_html_e( 'One Save button.', 'dadsfam-backups' ); ?></strong> <?php esc_html_e( 'It appears at the bottom of the screen the moment you change something.', 'dadsfam-backups' ); ?></li>
			</ul>
			<p class="dfb-news-moved">
				<strong><?php esc_html_e( 'Looking for something?', 'dadsfam-backups' ); ?></strong>
				<?php
				$bits = array();
				foreach ( $moved as $old => $now ) {
					/* translators: 1: the old tab name, 2: where it is now */
					$bits[] = sprintf( __( '%1$s is now under %2$s', 'dadsfam-backups' ), $old, $now );
				}
				echo esc_html( implode( ' · ', $bits ) . '.' );
				?>
			</p>
		</section>
		<?php
	}

	/**
	 * Home: is the site safe, one button to make it so, and where the backups are.
	 */
	private function tab_dashboard() {
		$settings   = dadsfam_backups_get_settings();
		$d          = DadsFam_Backups_Status::dashboard();
		$hero       = DadsFam_Backups_Status::hero( $d );
		$zip_ok     = $d['zip_ok'];
		$running    = $d['running'];
		$data_stats = $d['stats'];
		$sched_stat = $d['sched'];
		?>
		<?php if ( ! $zip_ok ) : ?>
			<div class="dfb-notice dfb-notice-error">
				<strong><?php esc_html_e( 'Heads up:', 'dadsfam-backups' ); ?></strong>
				<?php esc_html_e( 'PHP ZipArchive is not enabled on this server, so backups cannot run. Please ask your host to enable the PHP “zip” extension.', 'dadsfam-backups' ); ?>
			</div>
		<?php endif; ?>
		<?php
		DadsFam_Backups_Protect_Admin::undo_banner( 'dashboard' );
		$this->whats_new();
		$this->protection_hero( $hero, $zip_ok, $running );
		$this->runner_card( $settings, $zip_ok, $running );
		// The three-step guide comes straight after the big button for as long
		// as there is a step left to do, and prints nothing once there is not.
		$this->safety_steps( $data_stats, $sched_stat );
		$this->locations_panel();
		?>
		<div class="dfb-grid dfb-grid-stats dfb-grid-compact" id="dfb-stats">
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
		 * Fires on the dashboard after the stat cards.
		 *
		 * @since 1.4.0
		 */
		do_action( 'dadsfam_backups_dashboard_after_stats' );

		/**
		 * Fires on the dashboard after the backup card.
		 */
		do_action( 'dadsfam_backups_dashboard_after_backup_card' );
		?>
		<div class="dfb-cols">
			<?php
			$this->recent_activity();
			$this->recovery_plan();
			?>
		</div>
		<?php
		DadsFam_Backups_Protect_Admin::dashboard_extras();
		$this->upsell_banner( 'dashboard' );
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
	 * Is this server meant to hold no backups — each one removed from here as
	 * soon as it is safely off-site?
	 *
	 * @since 2.0.0
	 *
	 * @return bool
	 */
	private function local_copies_move_on() {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! function_exists( 'dadsfam_backups_offsite_active' ) || ! dadsfam_backups_offsite_active() ) {
			return false;
		}
		$settings = dadsfam_backups_offsite_settings();
		return ! empty( $settings['delete_local_after_upload'] ) && ! empty( DadsFam_Backups_Offsite::instance()->enabled_destinations() );
	}

	/**
	 * Backups: the list first, then everything else you can do with one.
	 */
	private function tab_backups() {
		$fs              = DadsFam_Backups_Filesystem::instance();
		$backups         = $fs->list_backups();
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
				<h2><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span> <?php esc_html_e( 'On this server', 'dadsfam-backups' ); ?></h2>
				<a href="<?php echo esc_url( $this->tab_url( 'dashboard' ) ); ?>" class="dfb-btn dfb-btn-primary dfb-btn-small">
					<span class="dashicons dashicons-plus-alt2"></span><?php esc_html_e( 'New backup', 'dadsfam-backups' ); ?>
				</a>
			</div>

			<?php if ( empty( $backups ) ) : ?>
				<div class="dfb-empty">
					<span class="dashicons dashicons-archive"></span>
					<?php if ( $this->local_copies_move_on() ) : ?>
						<p><?php esc_html_e( 'Nothing is kept on this server, and that is how you have set it: each backup is removed from here once it is safely off-site. Your backups are under “Kept off-site” below.', 'dadsfam-backups' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'No backups are kept on this server right now. Press “Back Up Now” on the Home screen and one appears here.', 'dadsfam-backups' ); ?></p>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<table class="dfb-table dfb-backups-table">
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
									<div class="dfb-row-actions">
									<?php DadsFam_Backups_Protect_Admin::row_buttons( $id, $meta ); ?>
									<?php DadsFam_Backups_Tools_Admin::row_buttons( $id, $meta ); ?>
									<a class="dfb-btn dfb-btn-secondary dfb-btn-small" href="<?php echo esc_url( $download_url ); ?>">
										<span class="dashicons dashicons-download"></span><?php esc_html_e( 'Download', 'dadsfam-backups' ); ?>
									</a>
									<button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-verify" data-id="<?php echo esc_attr( $id ); ?>">
										<span class="dashicons dashicons-yes-alt"></span><?php esc_html_e( 'Verify', 'dadsfam-backups' ); ?>
									</button>
									<button type="button" class="dfb-btn dfb-btn-primary dfb-btn-small dfb-restore-open"
										data-id="<?php echo esc_attr( $id ); ?>"
										data-has-db="<?php echo ! empty( $meta['components']['database'] ) ? '1' : '0'; ?>" data-foreign="<?php $dadsfam_backups_origin = ! empty( $meta['origin_site'] ) ? $meta['origin_site'] : ( ! empty( $meta['site_url'] ) ? $meta['site_url'] : '' ); echo ( '' !== $dadsfam_backups_origin && untrailingslashit( $dadsfam_backups_origin ) !== untrailingslashit( site_url() ) ) ? '1' : '0'; ?>" data-origin="<?php echo esc_attr( $dadsfam_backups_origin ); ?>" data-components="<?php $dadsfam_backups_present = array(); foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $dadsfam_backups_c ) { if ( ! empty( $meta['components'][ $dadsfam_backups_c ] ) ) { $dadsfam_backups_present[] = $dadsfam_backups_c; } } echo esc_attr( implode( ',', $dadsfam_backups_present ) ); ?>">
										<span class="dashicons <?php echo ( ! empty( $dadsfam_backups_origin ) && untrailingslashit( $dadsfam_backups_origin ) !== untrailingslashit( site_url() ) ) ? 'dashicons-migrate' : 'dashicons-update'; ?>"></span><?php echo ( ! empty( $dadsfam_backups_origin ) && untrailingslashit( $dadsfam_backups_origin ) !== untrailingslashit( site_url() ) ) ? esc_html__( 'Clone here', 'dadsfam-backups' ) : esc_html__( 'Restore', 'dadsfam-backups' ); ?>
									</button>
									<button type="button" class="dfb-btn dfb-btn-danger dfb-btn-small dfb-delete" data-id="<?php echo esc_attr( $id ); ?>" aria-label="<?php esc_attr_e( 'Delete this backup', 'dadsfam-backups' ); ?>" title="<?php esc_attr_e( 'Delete this backup', 'dadsfam-backups' ); ?>">
										<span class="dashicons dashicons-trash" aria-hidden="true"></span>
									</button>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
		/**
		 * Fires on the Backups screen after the list of backups on this server.
		 *
		 * @since 2.0.0
		 */
		do_action( 'dadsfam_backups_backups_after_list' );

		DadsFam_Backups_Protect_Admin::safety_card();
		?>
		<details class="dfb-fold" id="dfb-bring-in" <?php echo empty( $backups ) ? 'open' : ''; ?>>
			<summary>
				<span class="dfb-fold-icon" aria-hidden="true"><span class="dashicons dashicons-upload"></span></span>
				<span class="dfb-fold-text">
					<strong><?php esc_html_e( 'Bring a backup in from somewhere else', 'dadsfam-backups' ); ?></strong>
					<em><?php esc_html_e( 'Upload a backup file, fetch one from a link, or convert one made by another plugin.', 'dadsfam-backups' ); ?></em>
				</span>
				<span class="dfb-fold-chev dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
			</summary>
			<div class="dfb-fold-body">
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
			</div>
		</details>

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
	 * Off-site: where copies go, and what happens to them.
	 */
	private function tab_offsite() {
		$embeds = $this->embeds( 'offsite' );
		$own    = array_key_exists( 'offsite', $this->tabs() );
		if ( $own ) {
			do_action( 'dadsfam_backups_render_admin_tab', 'offsite' );
		}
		foreach ( $embeds as $tab ) {
			$this->embed( $tab );
		}
		if ( ! $own && empty( $embeds ) ) {
			?>
			<div class="dfb-card">
				<div class="dfb-empty">
					<span class="dashicons dashicons-cloud"></span>
					<p><?php esc_html_e( 'Off-site storage is not available on this site right now.', 'dadsfam-backups' ); ?></p>
				</div>
			</div>
			<?php
		}
		$this->upsell_banner( 'offsite' );
	}

	/**
	 * Schedule: when backups happen on their own, and how many are kept.
	 */
	private function tab_schedule() {
		$settings  = dadsfam_backups_get_settings();
		$scheduler = DadsFam_Backups_Scheduler::instance();
		$d         = DadsFam_Backups_Status::dashboard();
		$next      = isset( $d['sched']['value'] ) ? (string) $d['sched']['value'] : '';
		$is_on     = ( '' !== $next && __( 'Off', 'dadsfam-backups' ) !== $next );
		?>
		<div class="dfb-banner is-<?php echo $is_on ? 'ok' : 'warn'; ?>">
			<span class="dfb-banner-icon" aria-hidden="true"><span class="dashicons <?php echo $is_on ? 'dashicons-yes-alt' : 'dashicons-warning'; ?>"></span></span>
			<span class="dfb-banner-text">
				<?php if ( $is_on ) : ?>
					<strong><?php esc_html_e( 'Backups are running on their own.', 'dadsfam-backups' ); ?></strong>
					<?php
					/* translators: %s: when the next backup runs */
					echo esc_html( sprintf( __( 'Next one: %s.', 'dadsfam-backups' ), $next ) );
					?>
				<?php else : ?>
					<strong><?php esc_html_e( 'Automatic backups are off.', 'dadsfam-backups' ); ?></strong>
					<?php esc_html_e( 'Right now a backup only happens when somebody remembers to press the button. Switch it on below and forget about it.', 'dadsfam-backups' ); ?>
				<?php endif; ?>
			</span>
		</div>

		<div class="dfb-card" data-dfb-settings>
			<h2><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php esc_html_e( 'Automatic backups', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Let DadsFam Backups run on its own. No server cron setup needed — it runs through WordPress and resumes itself until each backup is finished.', 'dadsfam-backups' ); ?></p>

			<div class="dfb-field dfb-field-toggle">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-schedule-enabled" <?php checked( ! empty( $settings['schedule_enabled'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Enable scheduled backups', 'dadsfam-backups' ); ?></span>
			</div>

			<div class="dfb-grid dfb-grid-2">
				<div class="dfb-field">
					<label for="dfb-schedule-freq"><?php esc_html_e( 'How often', 'dadsfam-backups' ); ?></label>
					<select id="dfb-schedule-freq">
						<option value="daily" <?php selected( $settings['schedule_freq'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'dadsfam-backups' ); ?></option>
						<option value="weekly" <?php selected( $settings['schedule_freq'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'dadsfam-backups' ); ?></option>
						<option value="monthly" <?php selected( $settings['schedule_freq'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'dadsfam-backups' ); ?></option>
					</select>
					<?php if ( ! apply_filters( 'dadsfam_backups_hide_upsell', false ) ) : ?>
						<p class="dfb-help"><?php esc_html_e( 'Need hourly or twice-daily backups? That’s available in Pro.', 'dadsfam-backups' ); ?></p>
					<?php endif; ?>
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

			<div class="dfb-actions dfb-proxy">
				<button type="button" class="dfb-btn dfb-btn-primary dfb-save-settings"><?php esc_html_e( 'Save schedule', 'dadsfam-backups' ); ?></button>
				<span class="dfb-save-status" aria-live="polite"></span>
			</div>
		</div>

		<div data-dfb-settings>
			<?php DadsFam_Backups_Protect_Admin::schedule_card(); ?>
		</div>

		<?php $local_rule = DadsFam_Backups_Retention::rule_note( 'local' ); ?>
		<div class="dfb-card" data-dfb-settings>
			<h2><span class="dashicons dashicons-archive" aria-hidden="true"></span> <?php esc_html_e( 'How many to keep on this server', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Old backups make room for new ones, so the disk never fills up. A backup you have pinned is never removed.', 'dadsfam-backups' ); ?></p>
			<div class="dfb-field">
				<label for="dfb-retention"><?php esc_html_e( 'Keep this many recent backups', 'dadsfam-backups' ); ?></label>
				<input type="number" id="dfb-retention" min="0" step="1" value="<?php echo esc_attr( (int) $settings['retention'] ); ?>" <?php disabled( '' !== $local_rule ); ?> />
				<?php if ( '' !== $local_rule ) : ?>
					<p class="dfb-help dfb-help-rule"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <?php echo esc_html( $local_rule ); ?></p>
				<?php else : ?>
					<p class="dfb-help"><?php esc_html_e( 'Older backups beyond this number are deleted automatically. Set to 0 to keep everything.', 'dadsfam-backups' ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<?php
		/**
		 * Fires at the end of the Schedule screen, before any add-on tabs shown there.
		 *
		 * @since 2.0.0
		 */
		do_action( 'dadsfam_backups_schedule_cards' );

		foreach ( $this->embeds( 'schedule' ) as $tab ) {
			$this->embed( $tab );
		}
		$this->upsell_banner( 'schedule' );
	}

	/**
	 * Settings, in a few plain groups.
	 *
	 * @param string $view Requested view.
	 */
	private function tab_settings( $view = '' ) {
		$settings = dadsfam_backups_get_settings();
		$embeds   = $this->embeds( 'settings' );
		$views    = array(
			'backup'  => array( __( 'What to back up', 'dadsfam-backups' ), 'dashicons-category' ),
			'email'   => array( __( 'Emails', 'dadsfam-backups' ), 'dashicons-email' ),
			'speed'   => array( __( 'Speed & server', 'dadsfam-backups' ), 'dashicons-performance' ),
			'privacy' => array( __( 'Reminders & privacy', 'dadsfam-backups' ), 'dashicons-shield' ),
		);
		if ( in_array( 'dfbp_license', $embeds, true ) ) {
			$views['licence'] = array( __( 'License', 'dadsfam-backups' ), 'dashicons-admin-network' );
		}
		/**
		 * Filter the views shown on the Settings screen.
		 *
		 * Print a view's contents on `dadsfam_backups_settings_view_{slug}`.
		 *
		 * @since 2.0.0
		 *
		 * @param array $views Slug => array( label, dashicon class ).
		 */
		$views = (array) apply_filters( 'dadsfam_backups_settings_views', $views );
		$mode  = isset( $settings['perf_mode'] ) ? (string) $settings['perf_mode'] : 'auto';
		$view  = $this->views_nav( 'settings', $views, $view );

		$this->view_open( 'backup', $view );
		?>
		<div class="dfb-card" data-dfb-settings>
			<h2><span class="dashicons dashicons-category" aria-hidden="true"></span> <?php esc_html_e( 'What to back up by default', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'These are the defaults for scheduled backups and the dashboard.', 'dadsfam-backups' ); ?></p>
			<?php $this->component_checkboxes( $settings['components'], 'settings_components', 'dfb-set' ); ?>
		</div>

		<div class="dfb-card" data-dfb-settings>
			<h2><span class="dashicons dashicons-hidden" aria-hidden="true"></span> <?php esc_html_e( 'Exclude files &amp; folders', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'One pattern per line. You can use names (node_modules), paths (wp-content/cache) or wildcards (*.log). Lines starting with # are ignored.', 'dadsfam-backups' ); ?></p>
			<textarea id="dfb-exclusions" rows="6" class="dfb-textarea"><?php echo esc_textarea( $settings['exclusions'] ); ?></textarea>
		</div>
		</div>

		<?php $this->view_open( 'email', $view ); ?>
		<div data-dfb-settings>
		<div class="dfb-card">
			<h2><span class="dashicons dashicons-email" aria-hidden="true"></span> <?php esc_html_e( 'Email notifications', 'dadsfam-backups' ); ?></h2>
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

			<div class="dfb-field dfb-field-toggle">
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

			<div class="dfb-field">
				<button type="button" class="dfb-btn dfb-btn-secondary" id="dfb-test-email">
					<span class="dashicons dashicons-email"></span><?php esc_html_e( 'Send test email', 'dadsfam-backups' ); ?>
				</button>
				<p class="dfb-help"><?php esc_html_e( 'Sends a sample notification to the address above so you can confirm delivery and see the design. Save your settings first if you changed the address.', 'dadsfam-backups' ); ?></p>
			</div>
		</div>
		</div>
		</div>

		<?php $this->view_open( 'speed', $view ); ?>
		<div class="dfb-card" data-dfb-settings>
			<h2><span class="dashicons dashicons-performance" aria-hidden="true"></span> <?php esc_html_e( 'How hard should backups work your server?', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'A backup is done in short steps so no host can time it out. Pick how those steps are sized — if you are not sure, leave it on Automatic.', 'dadsfam-backups' ); ?></p>
			<input type="hidden" id="dfb-perf-mode" data-dfb-setting="perf_mode" value="<?php echo esc_attr( $mode ); ?>" />
			<div class="dfb-modes" role="radiogroup" aria-label="<?php esc_attr_e( 'How hard backups work the server', 'dadsfam-backups' ); ?>">
				<?php
				$modes = array(
					'auto'   => array( __( 'Automatic', 'dadsfam-backups' ), __( 'Recommended. Tunes itself to your server and finishes as fast as it safely can.', 'dadsfam-backups' ), 'dashicons-superhero' ),
					'gentle' => array( __( 'Gentle', 'dadsfam-backups' ), __( 'Slower backups that step aside for your visitors. For a small or busy server.', 'dadsfam-backups' ), 'dashicons-heart' ),
					'custom' => array( __( 'Custom', 'dadsfam-backups' ), __( 'Set the step sizes yourself. For a host with unusual limits.', 'dadsfam-backups' ), 'dashicons-admin-tools' ),
				);
				foreach ( $modes as $key => $info ) :
					?>
					<label class="dfb-mode">
						<input type="radio" name="dfb-perf-mode-choice" value="<?php echo esc_attr( $key ); ?>" <?php checked( $mode, $key ); ?> />
						<span class="dfb-mode-card">
							<span class="dfb-mode-icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr( $info[2] ); ?>"></span></span>
							<strong><?php echo esc_html( $info[0] ); ?></strong>
							<em><?php echo esc_html( $info[1] ); ?></em>
						</span>
					</label>
				<?php endforeach; ?>
			</div>

			<div class="dfb-custom-perf" id="dfb-custom-perf"<?php echo 'custom' === $mode ? '' : ' hidden'; ?>>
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
			</div>

			<details class="dfb-more">
				<summary><?php esc_html_e( 'Troubleshooting', 'dadsfam-backups' ); ?></summary>
				<div class="dfb-field dfb-field-toggle">
					<label class="dfb-switch">
						<input type="checkbox" id="dfb-engine-classic" data-dfb-setting="engine_classic" <?php checked( ! empty( $settings['engine_classic'] ) ); ?> />
						<span class="dfb-slider"></span>
					</label>
					<span><?php esc_html_e( 'Use the classic archive builder', 'dadsfam-backups' ); ?></span>
				</div>
				<p class="dfb-help"><?php esc_html_e( 'Leave this off unless support asks you to switch it on. The classic builder rewrites the whole backup file at every step, which is slower and needs twice the free space. The plugin switches to it by itself if the fast builder ever fails its own check on your server.', 'dadsfam-backups' ); ?></p>
				<p class="dfb-help">
					<?php
					echo esc_html(
						'stream' === DadsFam_Backups_Engine::zip_mode()
							? __( 'In use right now: the fast builder.', 'dadsfam-backups' )
							: __( 'In use right now: the classic builder.', 'dadsfam-backups' )
					);
					?>
				</p>
			</details>
		</div>
		</div>

		<?php $this->view_open( 'privacy', $view ); ?>
		<div data-dfb-settings>
			<?php DadsFam_Backups_Protect_Admin::settings_card(); ?>
		</div>
		</div>

		<?php
		foreach ( $views as $slug => $info ) {
			if ( in_array( $slug, array( 'backup', 'email', 'speed', 'privacy' ), true ) ) {
				continue;
			}
			$this->view_open( $slug, $view );
			if ( 'licence' === $slug && in_array( 'dfbp_license', $embeds, true ) ) {
				$this->embed( 'dfbp_license' );
			}
			/**
			 * Fires inside an add-on's view on the Settings screen.
			 *
			 * @since 2.0.0
			 */
			do_action( 'dadsfam_backups_settings_view_' . $slug );
			echo '</div>';
		}
		// Any other add-on tab that belongs here, below the views.
		foreach ( $embeds as $tab ) {
			if ( 'dfbp_license' !== $tab ) {
				$this->embed( $tab );
			}
		}
		?>
		<div class="dfb-proxy">
			<button type="button" class="dfb-btn dfb-btn-primary dfb-save-settings"><?php esc_html_e( 'Save settings', 'dadsfam-backups' ); ?></button>
			<span class="dfb-save-status" aria-live="polite"></span>
		</div>
		<?php
	}

	/**
	 * Help & tools: is everything healthy, what has happened, and who to ask.
	 *
	 * @param string $view Requested view.
	 */
	private function tab_help( $view = '' ) {
		$embeds = $this->embeds( 'help' );
		$views  = array(
			'health'   => array( __( 'Health check', 'dadsfam-backups' ), 'dashicons-heart' ),
			'activity' => array( __( 'Activity', 'dadsfam-backups' ), 'dashicons-list-view' ),
		);
		if ( in_array( 'dfbp_tools', $embeds, true ) ) {
			$views['tools'] = array( __( 'Tools', 'dadsfam-backups' ), 'dashicons-admin-tools' );
		}
		$views['support'] = array( __( 'Get help', 'dadsfam-backups' ), 'dashicons-sos' );
		/**
		 * Filter the views shown on the Help & tools screen.
		 *
		 * Print a view's contents on `dadsfam_backups_help_view_{slug}`.
		 *
		 * @since 2.0.0
		 *
		 * @param array $views Slug => array( label, dashicon class ).
		 */
		$views = (array) apply_filters( 'dadsfam_backups_help_views', $views );
		$view  = $this->views_nav( 'help', $views, $view );

		$this->view_open( 'health', $view );
		$this->health_card();
		$this->server_space_card();
		echo '</div>';

		$this->view_open( 'activity', $view );
		$this->tab_logs();
		echo '</div>';

		foreach ( $views as $slug => $info ) {
			if ( in_array( $slug, array( 'health', 'activity' ), true ) ) {
				continue;
			}
			$this->view_open( $slug, $view );
			if ( 'tools' === $slug && in_array( 'dfbp_tools', $embeds, true ) ) {
				$this->embed( 'dfbp_tools' );
			}
			if ( 'support' === $slug ) {
				if ( array_key_exists( 'support', $this->tabs() ) ) {
					do_action( 'dadsfam_backups_render_admin_tab', 'support' );
				}
				$this->whats_new( true );
			}
			/**
			 * Fires inside an add-on's view on the Help & tools screen.
			 *
			 * @since 2.0.0
			 */
			do_action( 'dadsfam_backups_help_view_' . $slug );
			echo '</div>';
		}
		foreach ( $embeds as $tab ) {
			if ( 'dfbp_tools' !== $tab ) {
				$this->embed( $tab );
			}
		}
	}

	/**
	 * Health check: every test the plugin runs on itself, in one list.
	 */
	private function health_card() {
		$h      = DadsFam_Backups_Operations::get_health();
		$h      = is_array( $h ) ? $h : array();
		$checks = array();
		$add    = static function ( $status, $label, $detail ) use ( &$checks ) {
			$checks[] = array(
				'status' => $status,
				'label'  => $label,
				'detail' => $detail,
			);
		};

		$zip_ok = ! empty( $h['zip_available'] );
		$add(
			$zip_ok ? 'ok' : 'fail',
			$zip_ok ? __( 'Backups can run on this server', 'dadsfam-backups' ) : __( 'Backups cannot run on this server', 'dadsfam-backups' ),
			$zip_ok ? __( 'The PHP “zip” extension is switched on.', 'dadsfam-backups' ) : __( 'The PHP “zip” extension is switched off. Ask your host to turn it on — it is usually done the same day.', 'dadsfam-backups' )
		);
		$dir_ok = ! empty( $h['dir_writable'] );
		$add(
			$dir_ok ? 'ok' : 'fail',
			$dir_ok ? __( 'The backups folder can be written to', 'dadsfam-backups' ) : __( 'The backups folder cannot be written to', 'dadsfam-backups' ),
			$dir_ok ? __( 'New backups have somewhere to go.', 'dadsfam-backups' ) : __( 'The folder is missing or locked. Ask your host to make wp-content/uploads writable.', 'dadsfam-backups' )
		);
		if ( isset( $h['space_for_next'] ) && null !== $h['space_for_next'] ) {
			$room = ! empty( $h['space_for_next'] );
			$free = isset( $h['disk_free_human'] ) ? (string) $h['disk_free_human'] : '';
			$add(
				$room ? 'ok' : 'warn',
				$room ? __( 'There is room for the next backup', 'dadsfam-backups' ) : __( 'Disk space is getting tight', 'dadsfam-backups' ),
				/* translators: %s: free disk space, e.g. "12 GB" */
				sprintf( __( '%s free on the disk.', 'dadsfam-backups' ), $free )
			);
		}

		$map = array(
			'good'        => 'ok',
			'recommended' => 'warn',
			'critical'    => 'fail',
		);
		foreach ( array( 'test_recent', 'test_offsite', 'test_private' ) as $test ) {
			$r = call_user_func( array( 'DadsFam_Backups_Health', $test ) );
			if ( ! is_array( $r ) || empty( $r['label'] ) ) {
				continue;
			}
			$add(
				isset( $map[ $r['status'] ] ) ? $map[ $r['status'] ] : 'warn',
				(string) $r['label'],
				isset( $r['description'] ) ? wp_strip_all_tags( (string) $r['description'] ) : ''
			);
		}

		$settings = dadsfam_backups_get_settings();
		$off      = get_option( 'dadsfam_backups_stream_off', array() );
		if ( 'stream' === DadsFam_Backups_Engine::zip_mode() ) {
			$add( 'ok', __( 'The fast backup builder is in use', 'dadsfam-backups' ), __( 'Each backup file is written once, start to finish, instead of being rewritten at every step.', 'dadsfam-backups' ) );
		} elseif ( ! empty( $settings['engine_classic'] ) ) {
			$add( 'ok', __( 'The classic backup builder is in use', 'dadsfam-backups' ), __( 'Chosen in Settings → Speed & server. Backups are slower and need more free space this way.', 'dadsfam-backups' ) );
		} elseif ( is_array( $off ) && ! empty( $off['time'] ) ) {
			$add(
				'warn',
				__( 'The classic backup builder is in use', 'dadsfam-backups' ),
				/* translators: %s: how long ago */
				sprintf( __( 'The fast builder did not pass its own check on this server %s, so the plugin switched itself back. Your backups are fine — they just take longer. It is tried again after the next update.', 'dadsfam-backups' ), DadsFam_Backups_Status::ago( (int) $off['time'] ) )
			);
		} else {
			$add( 'ok', __( 'The classic backup builder is in use', 'dadsfam-backups' ), __( 'This server is missing something the fast builder needs, so the tried-and-tested one is doing the job.', 'dadsfam-backups' ) );
		}

		$bad = 0;
		foreach ( $checks as $check ) {
			if ( 'ok' !== $check['status'] ) {
				++$bad;
			}
		}
		$icons = array(
			'ok'   => 'dashicons-yes-alt',
			'warn' => 'dashicons-flag',
			'fail' => 'dashicons-warning',
		);
		?>
		<div class="dfb-card dfb-health">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-heart" aria-hidden="true"></span> <?php esc_html_e( 'Health check', 'dadsfam-backups' ); ?></h2>
				<span class="dfb-badge dfb-badge-<?php echo $bad ? 'warning' : 'success'; ?>">
					<?php
					echo esc_html(
						$bad
							? sprintf(
								/* translators: %s: number of checks */
								_n( '%s thing to look at', '%s things to look at', $bad, 'dadsfam-backups' ),
								number_format_i18n( $bad )
							)
							: __( 'All good', 'dadsfam-backups' )
					);
					?>
				</span>
			</div>
			<ul class="dfb-health-list">
				<?php foreach ( $checks as $check ) : ?>
					<li class="is-<?php echo esc_attr( $check['status'] ); ?>">
						<span class="dashicons <?php echo esc_attr( $icons[ $check['status'] ] ); ?>" aria-hidden="true"></span>
						<span class="dfb-health-body">
							<strong><?php echo esc_html( $check['label'] ); ?></strong>
							<em><?php echo esc_html( $check['detail'] ); ?></em>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Activity log.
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

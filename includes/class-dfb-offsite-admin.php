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
						<input type="number" min="0" id="dfb-<?php echo esc_attr( $key ); ?>-retention" class="dfb-input dfb-offsite-retention" value="<?php echo esc_attr( (int) $cfg['retention'] ); ?>" />
						<p class="dfb-help"><?php esc_html_e( '0 keeps everything.', 'dadsfam-backups' ); ?></p>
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

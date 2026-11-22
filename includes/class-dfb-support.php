<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- every class file in this plugin is named class-dfb-*.php; matching the folder matters more than the sniff.
/**
 * The Support screen.
 *
 * Every way to reach a human, the details worth quoting when you do, and the
 * handful of checks that answer most questions before they get asked.
 *
 * @package DadsFam_Backups
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the Support tab.
 */
class DadsFam_Backups_Support {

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
	 * Hook the tab up.
	 */
	private function __construct() {
		add_filter( 'dadsfam_backups_admin_tabs', array( $this, 'add_tab' ) );
		add_action( 'dadsfam_backups_render_admin_tab', array( $this, 'render_tab' ) );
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
	 * Add Support as the last tab.
	 *
	 * @param array $tabs slug => label.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$tabs['support'] = __( 'Support', 'dadsfam-backups' );
		return $tabs;
	}

	/**
	 * Render the tab when it is the active one.
	 *
	 * @param string $tab Active tab slug.
	 * @return void
	 */
	public function render_tab( $tab ) {
		if ( 'support' !== $tab || ! current_user_can( $this->cap() ) ) {
			return;
		}
		$this->render_get_support();
		$this->render_troubleshooting();
		$this->render_more_plugins();
	}

	/**
	 * Where to get help, and what to mention when you write in.
	 *
	 * @return void
	 */
	private function render_get_support() {
		$routes = array(
			array(
				'label' => __( 'WordPress.org forum', 'dadsfam-backups' ),
				'text'  => 'wordpress.org/support/plugin/dadsfam-backups',
				'url'   => 'https://wordpress.org/support/plugin/dadsfam-backups/',
			),
			array(
				'label' => __( 'Community forum', 'dadsfam-backups' ),
				'text'  => 'forum.dadsfam.co.za',
				'url'   => 'https://forum.dadsfam.co.za/',
			),
			array(
				'label' => __( 'Email', 'dadsfam-backups' ),
				'text'  => 'support@dadsfam.co.za',
				'url'   => 'mailto:support@dadsfam.co.za',
			),
			array(
				'label' => __( 'Contact form', 'dadsfam-backups' ),
				'text'  => 'plugins.dadsfam.co.za/contact-us',
				'url'   => 'https://plugins.dadsfam.co.za/contact-us/',
			),
			array(
				'label' => __( 'All DadsFam plugins', 'dadsfam-backups' ),
				'text'  => 'plugins.dadsfam.co.za',
				'url'   => 'https://plugins.dadsfam.co.za/',
			),
		);
		?>
		<div class="dfb-card dfb-card-accent">
			<h2><span class="dashicons dashicons-sos"></span> <?php esc_html_e( 'Get support', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted">
				<?php esc_html_e( 'Stuck, found a bug, or want a feature? We would genuinely like to hear from you. The quickest routes are below.', 'dadsfam-backups' ); ?>
			</p>

			<table class="dfb-table dfb-support-table">
				<tbody>
					<?php foreach ( $routes as $route ) : ?>
						<tr>
							<td><?php echo esc_html( $route['label'] ); ?></td>
							<td>
								<a href="<?php echo esc_url( $route['url'] ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html( $route['text'] ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<p class="dfb-help dfb-support-env">
				<?php esc_html_e( 'When you write in, it helps to mention:', 'dadsfam-backups' ); ?>
				<code><?php echo esc_html( $this->environment_line() ); ?></code>
			</p>
		</div>
		<?php
	}

	/**
	 * The one-line environment summary worth quoting in a support message.
	 *
	 * @return string
	 */
	public function environment_line() {
		$bits = array(
			'DadsFam Backups ' . DADSFAM_BACKUPS_VERSION,
		);

		if ( defined( 'DFBP_VERSION' ) ) {
			$bits[] = 'Pro ' . DFBP_VERSION;
		}

		$bits[] = 'WordPress ' . get_bloginfo( 'version' );
		$bits[] = 'PHP ' . PHP_VERSION;

		if ( ! DadsFam_Backups_Archiver::available() ) {
			$bits[] = __( 'ZipArchive missing', 'dadsfam-backups' );
		}

		$dests = $this->connected_destinations();
		if ( ! empty( $dests ) ) {
			$bits[] = sprintf(
				/* translators: %s: comma-separated list of connected off-site destinations */
				__( 'off-site: %s', 'dadsfam-backups' ),
				implode( ', ', $dests )
			);
		}

		return implode( ', ', $bits ) . '.';
	}

	/**
	 * Labels of the off-site destinations that are switched on.
	 *
	 * @return array
	 */
	private function connected_destinations() {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return array();
		}

		$offsite = DadsFam_Backups_Offsite::instance();
		$drivers = (array) $offsite->drivers();
		$out     = array();

		foreach ( array_keys( (array) $offsite->enabled_destinations() ) as $key ) {
			$out[] = ( isset( $drivers[ $key ]['label'] ) && '' !== $drivers[ $key ]['label'] )
				? (string) $drivers[ $key ]['label']
				: (string) $key;
		}
		return $out;
	}

	/**
	 * The questions that actually come in, and what to try first.
	 *
	 * @return void
	 */
	private function render_troubleshooting() {
		$settings_url = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=settings' );
		$logs_url     = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=logs' );
		$offsite_url  = admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=offsite' );

		$points = array(
			__( 'A backup that seems to stop part-way is usually just waiting its turn. Backups are made in resumable steps, and on some hosts each step needs a page view or a cron run to fire. If the site is very quiet, open any page on it and the job picks up where it left off.', 'dadsfam-backups' ),
			__( 'If your host has set DISABLE_WP_CRON, scheduled backups will not start on their own. Ask them for a real server cron hitting wp-cron.php, or run your backups manually.', 'dadsfam-backups' ),
			__( 'Backups cannot run at all without the PHP "zip" extension. If the Home screen warns about ZipArchive, that is a one-line change for your host.', 'dadsfam-backups' ),
			__( 'Off-site uploads that stop arriving are nearly always a revoked or expired connection. Reconnect the account on the Off-site screen — your existing backups up there are untouched.', 'dadsfam-backups' ),
			__( 'Encrypted off-site backups can only be unlocked with the passphrase they were made with. It is never sent anywhere, so if it is lost the backup cannot be opened by anyone, including us. Keep a copy somewhere safe.', 'dadsfam-backups' ),
			__( 'Whatever the problem, Help & tools → Activity almost always names it. Paste the relevant lines into your message and it will be sorted far quicker.', 'dadsfam-backups' ),
		);
		?>
		<div class="dfb-card">
			<h2><span class="dashicons dashicons-lightbulb"></span> <?php esc_html_e( 'Before you write in', 'dadsfam-backups' ); ?></h2>
			<ul class="dfb-support-list">
				<?php foreach ( $points as $point ) : ?>
					<li><?php echo esc_html( $point ); ?></li>
				<?php endforeach; ?>
			</ul>
			<div class="dfb-actions">
				<a class="dfb-btn dfb-btn-secondary dfb-btn-small" href="<?php echo esc_url( $logs_url ); ?>"><?php esc_html_e( 'Open Activity', 'dadsfam-backups' ); ?></a>
				<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'dadsfam-backups' ); ?></a>
				<?php if ( dadsfam_backups_offsite_active() ) : ?>
					<a class="dfb-btn dfb-btn-ghost dfb-btn-small" href="<?php echo esc_url( $offsite_url ); ?>"><?php esc_html_e( 'Open Off-site', 'dadsfam-backups' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The rest of the range, for anyone who wants it.
	 *
	 * @return void
	 */
	private function render_more_plugins() {
		$plugins = array(
			array(
				'name'  => 'DadsFam SMTP',
				'note'  => __( 'Makes sure the mail your site sends actually arrives, with logging and a real delivery test.', 'dadsfam-backups' ),
				'url'   => 'https://wordpress.org/plugins/dadsfam-email-smtp/',
				'badge' => 'wp',
				'icon'  => 'email-alt',
			),
			array(
				'name'  => 'DadsFam Invoice Manager',
				'note'  => __( 'Proper invoices, quotes and credit notes for WooCommerce, in your own branding.', 'dadsfam-backups' ),
				'url'   => 'https://wordpress.org/plugins/dadsfam-invoice-manager/',
				'badge' => 'wp',
				'icon'  => 'media-spreadsheet',
			),
			array(
				'name'  => 'DadsFam Cache',
				'note'  => __( 'Page caching that makes your site quick without breaking your checkout.', 'dadsfam-backups' ),
				'url'   => 'https://wordpress.org/plugins/dadsfam-cache/',
				'badge' => 'wp',
				'icon'  => 'performance',
			),
			array(
				'name'  => 'DadsFam Anti-Spam',
				'note'  => __( 'Stops form, comment and login spam without making your visitors solve puzzles.', 'dadsfam-backups' ),
				'url'   => 'https://plugins.dadsfam.co.za/',
				'badge' => '',
				'icon'  => 'shield-alt',
			),
			array(
				'name'  => 'DadsFam SEO',
				'note'  => __( 'Scoring, schema and plain-English fixes for every page, including AI-citability checks.', 'dadsfam-backups' ),
				'url'   => 'https://plugins.dadsfam.co.za/',
				'badge' => '',
				'icon'  => 'chart-line',
			),
			array(
				'name'  => 'DadsFam Login Security',
				'note'  => __( 'Locks down the most attacked page on your site without locking you out of it.', 'dadsfam-backups' ),
				'url'   => 'https://plugins.dadsfam.co.za/',
				'badge' => '',
				'icon'  => 'lock',
			),
		);

		$guides = array(
			array(
				'name' => __( 'Backups, explained', 'dadsfam-backups' ),
				'note' => 'wordpressbackups.net',
				'url'  => 'https://wordpressbackups.net/',
			),
			array(
				'name' => __( 'Backups, South Africa', 'dadsfam-backups' ),
				'note' => 'wordpressbackups.co.za',
				'url'  => 'https://wordpressbackups.co.za/',
			),
			array(
				'name' => __( 'Invoicing, explained', 'dadsfam-backups' ),
				'note' => 'wordpressinvoices.com',
				'url'  => 'https://wordpressinvoices.com/',
			),
			array(
				'name' => __( 'Invoicing, South Africa', 'dadsfam-backups' ),
				'note' => 'wordpressinvoices.co.za',
				'url'  => 'https://wordpressinvoices.co.za/',
			),
			array(
				'name' => __( 'Email that arrives', 'dadsfam-backups' ),
				'note' => 'wordpressemails.com',
				'url'  => 'https://wordpressemails.com/',
			),
		);
		?>
		<div class="dfb-card dfb-more">
			<h2><span class="dashicons dashicons-groups"></span> <?php esc_html_e( 'More from DadsFam', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-more__lede">
				<?php esc_html_e( 'Everything here is built by the same two hands as this plugin. The free versions stay free.', 'dadsfam-backups' ); ?>
			</p>

			<div class="dfb-more__grid">
				<?php foreach ( $plugins as $plugin ) : ?>
					<a class="dfb-more__item" href="<?php echo esc_url( $plugin['url'] ); ?>" target="_blank" rel="noopener noreferrer">
						<span class="dfb-more__icon" aria-hidden="true"><span class="dashicons dashicons-<?php echo esc_attr( $plugin['icon'] ); ?>"></span></span>
						<span class="dfb-more__body">
							<span class="dfb-more__name">
								<?php echo esc_html( $plugin['name'] ); ?>
								<?php if ( 'wp' === $plugin['badge'] ) : ?>
									<span class="dfb-more__badge" title="<?php esc_attr_e( 'Available on WordPress.org', 'dadsfam-backups' ); ?>">WordPress.org</span>
								<?php endif; ?>
							</span>
							<span class="dfb-more__note"><?php echo esc_html( $plugin['note'] ); ?></span>
						</span>
					</a>
				<?php endforeach; ?>
			</div>

			<h3 class="dfb-more__sub"><?php esc_html_e( 'Guides and plain-English explainers', 'dadsfam-backups' ); ?></h3>
			<div class="dfb-more__links">
				<?php foreach ( $guides as $guide ) : ?>
					<a class="dfb-more__chip" href="<?php echo esc_url( $guide['url'] ); ?>" target="_blank" rel="noopener noreferrer">
						<strong><?php echo esc_html( $guide['name'] ); ?></strong>
						<span><?php echo esc_html( $guide['note'] ); ?></span>
					</a>
				<?php endforeach; ?>
			</div>

			<div class="dfb-more__host">
				<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
				<div>
					<strong><?php esc_html_e( 'Need hosting or a domain?', 'dadsfam-backups' ); ?></strong>
					<p>
						<?php esc_html_e( 'SA Domainz does domain registration and WordPress hosting, run by the same family. Every site on it comes with these plugins already set up.', 'dadsfam-backups' ); ?>
					</p>
				</div>
				<a class="dfb-btn dfb-btn-secondary" href="https://sadomainz.com/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit SA Domainz', 'dadsfam-backups' ); ?></a>
			</div>

			<p class="dfb-help dfb-more__foot">
				<?php esc_html_e( 'DadsFam is a small family operation in Cape Town. The free plugins stay free; Pro is what keeps the lights on. Thank you for using them.', 'dadsfam-backups' ); ?>
			</p>
		</div>
		<?php
	}
}

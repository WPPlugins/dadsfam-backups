<?php
/**
 * Screen pieces for the 1.15.0 tools: moving a site by link, converting
 * UpdraftPlus backups, and browsing a backup. The Backups tab calls these at
 * fixed points; the behaviour lives in assets/js/tools.js.
 *
 * @package DadsFam_Backups
 * @since   1.15.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the tools and load their script and styles.
 */
class DadsFam_Backups_Tools_Admin {

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 21 );
	}

	/**
	 * Load the script and styles on the plugin's screen.
	 */
	public static function enqueue() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( DADSFAM_BACKUPS_SLUG !== $page ) {
			return;
		}
		wp_enqueue_style( 'dadsfam-backups-tools', DADSFAM_BACKUPS_URL . 'assets/css/tools.css', array( 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION );
		wp_enqueue_script( 'dadsfam-backups-tools', DADSFAM_BACKUPS_URL . 'assets/js/tools.js', array( 'jquery', 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION, true );

		$fetch   = DadsFam_Backups_Transfer::job();
		$updraft = DadsFam_Backups_Updraft::job();
		wp_localize_script(
			'dadsfam-backups-tools',
			'DadsFamBackupsTools',
			array(
				'fileUrl'   => admin_url( 'admin-post.php' ),
				'fileNonce' => wp_create_nonce( 'dadsfam_backups_file' ),
				'fetch'     => empty( $fetch ) ? null : DadsFam_Backups_Transfer::state( $fetch ),
				'updraft'   => empty( $updraft ) ? null : DadsFam_Backups_Updraft::state( $updraft ),
				'i18n'      => array(
					'error'        => __( 'Something went wrong. Please try again.', 'dadsfam-backups' ),
					'creating'     => __( 'Creating the link…', 'dadsfam-backups' ),
					'copy'         => __( 'Copy', 'dadsfam-backups' ),
					'copied'       => __( 'Copied', 'dadsfam-backups' ),
					'validUntil'   => __( 'Works until {date}. Anyone with this link can download this backup, so share it only with the new site.', 'dadsfam-backups' ),
					'checking'     => __( 'Checking the link…', 'dadsfam-backups' ),
					'resume'       => __( 'Carry on', 'dadsfam-backups' ),
					'cancelSure'   => __( 'Stop and throw away what has been copied so far?', 'dadsfam-backups' ),
					'convertSure'  => __( 'Convert this UpdraftPlus backup into a DadsFam backup? The UpdraftPlus files are not changed.', 'dadsfam-backups' ),
					'loading'      => __( 'Loading…', 'dadsfam-backups' ),
					'top'          => __( 'Site files', 'dadsfam-backups' ),
					'empty'        => __( 'This folder is empty in the backup.', 'dadsfam-backups' ),
					'more'         => __( 'Only the first 2,000 items are shown.', 'dadsfam-backups' ),
					'noFiles'      => __( 'This backup holds only the database, so there are no files to browse.', 'dadsfam-backups' ),
					'download'     => __( 'Download', 'dadsfam-backups' ),
					'putBack'      => __( 'Put back', 'dadsfam-backups' ),
					/* translators: %s: number of files */
					'filesIn'      => __( '%s files', 'dadsfam-backups' ),
					'putBackTitle' => __( 'Put back {path}', 'dadsfam-backups' ),
					'working'      => __( 'Working…', 'dadsfam-backups' ),
					'undo'         => __( 'Undo this', 'dadsfam-backups' ),
					'heldTitle'    => __( 'Held back for safety:', 'dadsfam-backups' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Backups tab: above the list                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Undo offer for the last put-back.
	 */
	public static function putback_banner() {
		$u = DadsFam_Backups_Browse::undo_info();
		if ( empty( $u ) ) {
			return;
		}
		?>
		<div class="dfb-card dfb-putback-banner" id="dfb-putback-banner" role="status">
			<span class="dashicons dashicons-backup" aria-hidden="true"></span>
			<p>
				<?php
				printf(
					/* translators: 1: number of files, 2: file or folder, 3: time ago */
					esc_html( _n( 'You put back %1$s file (%2$s) %3$s ago.', 'You put back %1$s files (%2$s) %3$s ago.', (int) $u['restored'], 'dadsfam-backups' ) ),
					esc_html( number_format_i18n( (int) $u['restored'] ) ),
					'<code>' . esc_html( $u['path'] ) . '</code>',
					esc_html( human_time_diff( (int) $u['time'], time() ) )
				);
				?>
			</p>
			<button type="button" class="dfb-btn dfb-btn-secondary dfb-putback-undo"><span class="dashicons dashicons-undo"></span><?php esc_html_e( 'Undo this', 'dadsfam-backups' ); ?></button>
			<span class="dfb-putback-undo-status" aria-live="polite"></span>
		</div>
		<?php
	}

	/**
	 * Copy from another site, and UpdraftPlus backups found here.
	 */
	public static function import_cards() {
		?>
		<div class="dfb-card dfb-fetch-card" id="dfb-fetch">
			<h2><span class="dashicons dashicons-migrate" aria-hidden="true"></span> <?php esc_html_e( 'Copy a backup from another site', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Moving a site? On the old site, open DadsFam Backups → Backups → "Move this site" and create a transfer link. Paste it here and this site copies the backup straight across — no downloading and uploading, no size limits.', 'dadsfam-backups' ); ?></p>
			<div class="dfb-fetch-row">
				<label class="screen-reader-text" for="dfb-fetch-url"><?php esc_html_e( 'Transfer link', 'dadsfam-backups' ); ?></label>
				<input type="url" id="dfb-fetch-url" class="dfb-input" placeholder="https://old-site.example/?dadsfam_backups_download=…" autocomplete="off" spellcheck="false" />
				<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-fetch-go"><span class="dashicons dashicons-download"></span><?php esc_html_e( 'Copy it here', 'dadsfam-backups' ); ?></button>
			</div>
			<div class="dfb-progress dfb-hidden" id="dfb-fetch-progress"><div class="dfb-bar" id="dfb-fetch-bar"></div></div>
			<p class="dfb-tool-status" id="dfb-fetch-status" aria-live="polite"></p>
			<p class="dfb-tool-actions dfb-hidden" id="dfb-fetch-actions">
				<button type="button" class="dfb-btn dfb-btn-secondary" id="dfb-fetch-resume"><?php esc_html_e( 'Carry on', 'dadsfam-backups' ); ?></button>
				<button type="button" class="dfb-btn dfb-btn-ghost" id="dfb-fetch-cancel"><?php esc_html_e( 'Cancel', 'dadsfam-backups' ); ?></button>
			</p>
		</div>
		<?php
		$sets = DadsFam_Backups_Updraft::sets();
		if ( empty( $sets ) ) {
			return;
		}
		$converted = DadsFam_Backups_Updraft::converted_sets();
		?>
		<div class="dfb-card dfb-updraft-card" id="dfb-updraft">
			<h2><span class="dashicons dashicons-randomize" aria-hidden="true"></span> <?php esc_html_e( 'UpdraftPlus backups on this site', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Turn any of these into a DadsFam backup, so you can restore it, browse it, or move it to another site from here. The UpdraftPlus files themselves are not changed.', 'dadsfam-backups' ); ?></p>
			<table class="dfb-table dfb-table-compact">
				<tbody>
				<?php foreach ( $sets as $set ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $set['created_label'] ); ?></strong></td>
						<td><span class="dfb-chips"><?php foreach ( $set['parts'] as $p ) : ?><span class="dfb-chip"><?php echo esc_html( 'db' === $p ? __( 'Database', 'dadsfam-backups' ) : ucfirst( $p ) ); ?></span><?php endforeach; ?></span></td>
						<td><?php echo esc_html( $set['size'] ); ?></td>
						<td class="dfb-col-actions">
							<?php if ( isset( $converted[ $set['nonce'] ] ) ) : ?>
								<span class="dfb-badge dfb-badge-success" title="<?php esc_attr_e( 'This backup is already in Your backups. Delete that copy to convert it again.', 'dadsfam-backups' ); ?>"><?php esc_html_e( 'Converted', 'dadsfam-backups' ); ?></span>
							<?php else : ?>
								<button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-updraft-go" data-set="<?php echo esc_attr( $set['nonce'] ); ?>"><?php esc_html_e( 'Convert', 'dadsfam-backups' ); ?></button>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<div class="dfb-progress dfb-hidden" id="dfb-updraft-progress"><div class="dfb-bar" id="dfb-updraft-bar"></div></div>
			<p class="dfb-tool-status" id="dfb-updraft-status" aria-live="polite"></p>
			<p class="dfb-tool-actions dfb-hidden" id="dfb-updraft-actions">
				<button type="button" class="dfb-btn dfb-btn-secondary" id="dfb-updraft-resume"><?php esc_html_e( 'Carry on', 'dadsfam-backups' ); ?></button>
				<button type="button" class="dfb-btn dfb-btn-ghost" id="dfb-updraft-cancel"><?php esc_html_e( 'Cancel', 'dadsfam-backups' ); ?></button>
			</p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Backups tab: below the list                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Move this site to another website.
	 */
	public static function move_card() {
		$backups = DadsFam_Backups_Filesystem::instance()->list_backups();
		$fmt     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="dfb-card dfb-move-card" id="dfb-move">
			<h2><span class="dashicons dashicons-admin-links" aria-hidden="true"></span> <?php esc_html_e( 'Move this site to another website', 'dadsfam-backups' ); ?></h2>
			<ol class="dfb-steps">
				<li><?php esc_html_e( 'Create a transfer link for a backup here.', 'dadsfam-backups' ); ?></li>
				<li><?php esc_html_e( 'On the new site, install DadsFam Backups and paste the link under Backups → "Copy a backup from another site".', 'dadsfam-backups' ); ?></li>
				<li><?php esc_html_e( 'Click "Clone here" on the copied backup. The web address is changed for you.', 'dadsfam-backups' ); ?></li>
			</ol>
			<?php if ( empty( $backups ) ) : ?>
				<p class="dfb-muted"><?php esc_html_e( 'Make a backup first, then come back here.', 'dadsfam-backups' ); ?></p>
			<?php else : ?>
				<div class="dfb-move-row">
					<label for="dfb-move-backup"><?php esc_html_e( 'Backup', 'dadsfam-backups' ); ?></label>
					<select id="dfb-move-backup">
						<?php foreach ( $backups as $id => $meta ) : ?>
							<?php
							$on    = isset( $meta['components'] ) ? array_keys( array_filter( (array) $meta['components'] ) ) : array();
							$label = ( isset( $meta['created'] ) ? wp_date( $fmt, (int) $meta['created'] ) : $id ) . ' — ' . ( array( 'database' ) === $on ? __( 'database only', 'dadsfam-backups' ) : __( 'files and database', 'dadsfam-backups' ) );
							if ( ! empty( $meta['size'] ) ) {
								$label .= ' (' . DadsFam_Backups_Filesystem::human_size( (int) $meta['size'] ) . ')';
							}
							?>
							<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="dfb-move-hours"><?php esc_html_e( 'Link works for', 'dadsfam-backups' ); ?></label>
					<select id="dfb-move-hours">
						<option value="6"><?php esc_html_e( '6 hours', 'dadsfam-backups' ); ?></option>
						<option value="24" selected><?php esc_html_e( '1 day', 'dadsfam-backups' ); ?></option>
						<option value="72"><?php esc_html_e( '3 days', 'dadsfam-backups' ); ?></option>
						<option value="168"><?php esc_html_e( '7 days', 'dadsfam-backups' ); ?></option>
					</select>
					<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-move-go"><span class="dashicons dashicons-admin-links"></span><?php esc_html_e( 'Create transfer link', 'dadsfam-backups' ); ?></button>
				</div>
				<div class="dfb-move-result dfb-hidden" id="dfb-move-result">
					<div class="dfb-snippet"><code id="dfb-move-link"></code><button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small" id="dfb-move-copy"><?php esc_html_e( 'Copy', 'dadsfam-backups' ); ?></button></div>
					<p class="dfb-help" id="dfb-move-note"></p>
					<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small" id="dfb-move-revoke"><span class="dashicons dashicons-dismiss"></span><?php esc_html_e( 'Switch this link off now', 'dadsfam-backups' ); ?></button>
				</div>
				<p class="dfb-tool-status" id="dfb-move-status" aria-live="polite"></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Browse button for a backup row.
	 *
	 * @param string $id   Backup ID.
	 * @param array  $meta Meta.
	 */
	public static function row_buttons( $id, array $meta ) {
		$created = isset( $meta['created'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $meta['created'] ) : $id;
		$files   = false;
		foreach ( array( 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			if ( ! empty( $meta['components'][ $c ] ) ) {
				$files = true;
			}
		}
		?>
		<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small dfb-browse-open" data-id="<?php echo esc_attr( $id ); ?>" data-date="<?php echo esc_attr( $created ); ?>" data-files="<?php echo $files ? '1' : '0'; ?>" title="<?php esc_attr_e( 'Look inside: download or put back single files', 'dadsfam-backups' ); ?>">
			<span class="dashicons dashicons-portfolio" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Browse', 'dadsfam-backups' ); ?></span>
		</button>
		<?php
	}

	/**
	 * The browse window.
	 */
	public static function modals() {
		?>
		<div id="dfb-browse-modal" class="dfb-modal dfb-hidden" role="dialog" aria-modal="true" aria-labelledby="dfb-browse-title">
			<div class="dfb-modal-backdrop"></div>
			<div class="dfb-modal-box dfb-browse-box">
				<h2 id="dfb-browse-title"><?php esc_html_e( 'Inside this backup', 'dadsfam-backups' ); ?></h2>
				<p class="dfb-muted" id="dfb-browse-sub"></p>
				<nav class="dfb-crumbs" id="dfb-browse-crumbs" aria-label="<?php esc_attr_e( 'Folder', 'dadsfam-backups' ); ?>"></nav>
				<div class="dfb-browse-list" id="dfb-browse-list" aria-live="polite"></div>
				<div class="dfb-putback dfb-hidden" id="dfb-putback">
					<h3 id="dfb-putback-title"></h3>
					<label class="dfb-check"><input type="radio" name="dfb-putback-mode" value="missing" checked /> <?php esc_html_e( 'Only put back files that are missing (safest)', 'dadsfam-backups' ); ?></label>
					<label class="dfb-check"><input type="radio" name="dfb-putback-mode" value="replace" /> <?php esc_html_e( 'Also replace the current versions with the ones from the backup', 'dadsfam-backups' ); ?></label>
					<p class="dfb-help"><?php esc_html_e( 'Either way you can undo it for 24 hours. Server settings files, this plugin and wp-config.php are never overwritten — download those instead.', 'dadsfam-backups' ); ?></p>
					<div class="dfb-progress dfb-hidden" id="dfb-putback-progress"><div class="dfb-bar" id="dfb-putback-bar"></div></div>
					<p class="dfb-tool-status" id="dfb-putback-status" aria-live="polite"></p>
					<div class="dfb-modal-actions">
						<button type="button" class="dfb-btn dfb-btn-ghost" id="dfb-putback-cancel"><?php esc_html_e( 'Back', 'dadsfam-backups' ); ?></button>
						<button type="button" class="dfb-btn dfb-btn-primary" id="dfb-putback-go"><?php esc_html_e( 'Put back', 'dadsfam-backups' ); ?></button>
					</div>
				</div>
				<div class="dfb-modal-actions">
					<button type="button" class="dfb-btn dfb-btn-ghost" id="dfb-browse-close"><?php esc_html_e( 'Close', 'dadsfam-backups' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}
}

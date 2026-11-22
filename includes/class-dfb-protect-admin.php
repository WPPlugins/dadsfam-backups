<?php
/**
 * Screen pieces for the 1.14.0 protections. The existing screens call these
 * at a handful of fixed points, so the new features sit in their own file and
 * the long-standing screens barely change.
 *
 * @package DadsFam_Backups
 * @since   1.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the new admin pieces and load their script and styles.
 */
class DadsFam_Backups_Protect_Admin {

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
	}

	/**
	 * Is this the plugin's own screen?
	 *
	 * @return bool
	 */
	private static function on_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return DADSFAM_BACKUPS_SLUG === $page;
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private static function tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		return isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
	}

	/**
	 * Load the script and styles on the plugin's screen.
	 */
	public static function enqueue() {
		if ( ! self::on_screen() ) {
			return;
		}
		wp_enqueue_style( 'dadsfam-backups-protect', DADSFAM_BACKUPS_URL . 'assets/css/protect.css', array( 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION );
		wp_enqueue_script( 'dadsfam-backups-protect', DADSFAM_BACKUPS_URL . 'assets/js/protect.js', array( 'jquery', 'dadsfam-backups-admin' ), DADSFAM_BACKUPS_VERSION, true );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag that opens the undo dialog.
		$auto_undo = isset( $_GET['dfb_undo'] ) && '1' === sanitize_key( wp_unslash( $_GET['dfb_undo'] ) );

		wp_localize_script(
			'dadsfam-backups-protect',
			'DadsFamBackupsProtect',
			array(
				'autoUndo' => $auto_undo,
				'tab'      => self::tab(),
				'i18n'     => array(
					'checking'       => __( 'Checking what this restore would change…', 'dadsfam-backups' ),
					'previewFailed'  => __( 'Could not work out what this restore would change. You can still restore.', 'dadsfam-backups' ),
					'safetyStarting' => __( 'Taking a safety copy of what is about to be replaced…', 'dadsfam-backups' ),
					'safetyProgress' => __( 'Safety copy: {pct}% — the restore starts as soon as it is done.', 'dadsfam-backups' ),
					'safetyDone'     => __( 'Safety copy saved. Starting the restore…', 'dadsfam-backups' ),
					'safetyFailed'   => __( 'The safety copy could not be made, so nothing was restored and your site is unchanged.', 'dadsfam-backups' ),
					'safetyNoRoom'   => __( 'Not enough room on the server for a safety copy as well as this restore.', 'dadsfam-backups' ),
					'undoTitle'      => __( 'Put things back as they were', 'dadsfam-backups' ),
					'undoGo'         => __( 'Put things back', 'dadsfam-backups' ),
					'pin'            => __( 'Keep this backup until I unpin it', 'dadsfam-backups' ),
					'unpin'          => __( 'Pinned — kept until you unpin it. Click to unpin.', 'dadsfam-backups' ),
					'notePrompt'     => __( 'A short note for this backup (e.g. "Before the redesign"):', 'dadsfam-backups' ),
					'noteAdd'        => __( 'Add note', 'dadsfam-backups' ),
					'saving'         => __( 'Saving…', 'dadsfam-backups' ),
					'genericError'   => __( 'Something went wrong. Please try again.', 'dadsfam-backups' ),
					'foreignTitle'   => __( 'Other backup plugins\' files are being copied into every backup', 'dadsfam-backups' ),
					'foreignBody'    => __( 'These folders hold backups made by other plugins. Backing up backups makes every archive bigger and slower. Skipping them deletes nothing — the files stay exactly where they are.', 'dadsfam-backups' ),
					'foreignSkip'    => __( 'Skip them in future backups', 'dadsfam-backups' ),
					'foreignKeep'    => __( 'Keep backing them up', 'dadsfam-backups' ),
					'foreignAtLeast' => __( 'at least', 'dadsfam-backups' ),
					'privacyRun'     => __( 'Testing…', 'dadsfam-backups' ),
					'copy'           => __( 'Copy', 'dadsfam-backups' ),
					'copied'         => __( 'Copied', 'dadsfam-backups' ),
					'sending'        => __( 'Sending…', 'dadsfam-backups' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * "Not what you wanted? Put things back" banner.
	 *
	 * @param string $context dashboard|backups.
	 */
	public static function undo_banner( $context ) {
		$meta = DadsFam_Backups_Safety::undo_candidate();
		if ( ! $meta ) {
			return;
		}
		$created = isset( $meta['created'] ) ? (int) $meta['created'] : 0;
		$parts   = array();
		foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
			if ( ! empty( $meta['components'][ $c ] ) ) {
				$parts[] = $c;
			}
		}
		?>
		<div class="dfb-card dfb-undo-banner" role="status">
			<span class="dfb-undo-icon dashicons dashicons-undo" aria-hidden="true"></span>
			<div class="dfb-undo-text">
				<strong><?php esc_html_e( 'Restored something that was not what you wanted?', 'dadsfam-backups' ); ?></strong>
				<span>
					<?php
					printf(
						/* translators: %s: time ago, e.g. "2 hours" */
						esc_html__( 'A safety copy was taken %s ago, just before the last restore. One click puts those parts back exactly as they were at that moment.', 'dadsfam-backups' ),
						esc_html( human_time_diff( $created, time() ) )
					);
					?>
				</span>
			</div>
			<?php if ( 'backups' === $context ) : ?>
				<button type="button" class="dfb-btn dfb-btn-primary dfb-restore-open dfb-undo-open"
					data-id="<?php echo esc_attr( (string) $meta['id'] ); ?>"
					data-foreign="0" data-origin="" data-undo="1"
					data-components="<?php echo esc_attr( implode( ',', $parts ) ); ?>">
					<span class="dashicons dashicons-undo"></span><?php esc_html_e( 'Put things back', 'dadsfam-backups' ); ?>
				</button>
			<?php else : ?>
				<a class="dfb-btn dfb-btn-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG . '&tab=backups&dfb_undo=1' ) ); ?>">
					<span class="dashicons dashicons-undo"></span><?php esc_html_e( 'Put things back', 'dadsfam-backups' ); ?>
				</a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Safety copies, listed under the backups table so the space they take is
	 * visible and they can be restored or removed by hand.
	 */
	public static function safety_card() {
		$copies = DadsFam_Backups_Safety::all();
		if ( empty( $copies ) ) {
			return;
		}
		$fs = DadsFam_Backups_Filesystem::instance();
		?>
		<div class="dfb-card dfb-safety-card">
			<div class="dfb-card-head">
				<h2><span class="dashicons dashicons-shield-alt" aria-hidden="true"></span> <?php esc_html_e( 'Safety copies', 'dadsfam-backups' ); ?></h2>
			</div>
			<p class="dfb-muted"><?php esc_html_e( 'Taken automatically just before a restore, so the restore can be undone. The newest two are kept; they are not uploaded off-site and do not count towards "keep this many backups".', 'dadsfam-backups' ); ?></p>
			<table class="dfb-table dfb-table-compact">
				<tbody>
				<?php foreach ( $copies as $id => $meta ) : ?>
					<?php
					$created = isset( $meta['created'] ) ? (int) $meta['created'] : 0;
					$target  = isset( $meta['safety_for'] ) ? $fs->get_meta( (string) $meta['safety_for'] ) : array();
					$parts   = array();
					foreach ( array( 'database', 'plugins', 'themes', 'uploads', 'content', 'core' ) as $c ) {
						if ( ! empty( $meta['components'][ $c ] ) ) {
							$parts[] = $c;
						}
					}
					?>
					<tr data-id="<?php echo esc_attr( $id ); ?>">
						<td>
							<strong><?php echo esc_html( $created ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '—' ); ?></strong>
							<span class="dfb-row-sub">
								<?php
								if ( ! empty( $target['created'] ) ) {
									printf(
										/* translators: %s: date of the backup that was restored */
										esc_html__( 'Taken before restoring the backup from %s', 'dadsfam-backups' ),
										esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $target['created'] ) )
									);
								} else {
									esc_html_e( 'Taken before a restore', 'dadsfam-backups' );
								}
								if ( ! empty( $meta['safety_used'] ) ) {
									echo ' · ' . esc_html__( 'already put back', 'dadsfam-backups' );
								}
								?>
							</span>
						</td>
						<td><span class="dfb-chips"><?php foreach ( $parts as $p ) : ?><span class="dfb-chip"><?php echo esc_html( ucfirst( $p ) ); ?></span><?php endforeach; ?></span></td>
						<td><?php echo esc_html( isset( $meta['size'] ) ? DadsFam_Backups_Filesystem::human_size( $meta['size'] ) : '—' ); ?></td>
						<td class="dfb-col-actions">
							<button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-restore-open dfb-undo-open"
								data-id="<?php echo esc_attr( $id ); ?>" data-foreign="0" data-origin="" data-undo="1"
								data-components="<?php echo esc_attr( implode( ',', $parts ) ); ?>">
								<span class="dashicons dashicons-undo"></span><?php esc_html_e( 'Put back', 'dadsfam-backups' ); ?>
							</button>
							<button type="button" class="dfb-btn dfb-btn-danger dfb-btn-small dfb-delete" data-id="<?php echo esc_attr( $id ); ?>" aria-label="<?php esc_attr_e( 'Delete this safety copy', 'dadsfam-backups' ); ?>">
								<span class="dashicons dashicons-trash"></span>
							</button>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Restore dialog                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Where the "what this restore changes" preview appears.
	 */
	public static function restore_preview_slot() {
		echo '<div id="dfb-impact" class="dfb-impact dfb-hidden" aria-live="polite"></div>';
	}

	/**
	 * The safety copy option.
	 */
	public static function restore_safety_option() {
		?>
		<div class="dfb-safety-row" id="dfb-restore-safety-row">
			<label class="dfb-check">
				<input type="checkbox" id="dfb-restore-safety" checked />
				<?php esc_html_e( 'Take a safety copy of what gets replaced first', 'dadsfam-backups' ); ?>
				<span class="dfb-rc-note"><?php esc_html_e( 'recommended', 'dadsfam-backups' ); ?></span>
			</label>
			<p class="dfb-help"><?php esc_html_e( 'If the restore is not what you wanted, one click puts everything back exactly as it was a moment before. It takes a little longer and needs some free space.', 'dadsfam-backups' ); ?></p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Backups list                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Note shown under a backup's date.
	 *
	 * @param string $id   Backup ID.
	 * @param array  $meta Meta.
	 */
	public static function row_note( $id, array $meta ) {
		$note = isset( $meta['note'] ) ? (string) $meta['note'] : '';
		echo '<span class="dfb-note' . ( '' === $note ? ' dfb-hidden' : '' ) . '" data-id="' . esc_attr( $id ) . '">' . esc_html( $note ) . '</span>';
	}

	/**
	 * Pin and note buttons for a backup row.
	 *
	 * @param string $id   Backup ID.
	 * @param array  $meta Meta.
	 */
	public static function row_buttons( $id, array $meta ) {
		$pinned = ! empty( $meta['pinned'] );
		$note   = isset( $meta['note'] ) ? (string) $meta['note'] : '';
		?>
		<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small dfb-pin<?php echo $pinned ? ' is-pinned' : ''; ?>"
			data-id="<?php echo esc_attr( $id ); ?>" aria-pressed="<?php echo $pinned ? 'true' : 'false'; ?>"
			title="<?php echo $pinned ? esc_attr__( 'Pinned — kept until you unpin it. Click to unpin.', 'dadsfam-backups' ) : esc_attr__( 'Keep this backup until I unpin it', 'dadsfam-backups' ); ?>">
			<span class="dashicons dashicons-admin-post" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Pin', 'dadsfam-backups' ); ?></span>
		</button>
		<button type="button" class="dfb-btn dfb-btn-ghost dfb-btn-small dfb-note-edit" data-id="<?php echo esc_attr( $id ); ?>" data-note="<?php echo esc_attr( $note ); ?>" title="<?php esc_attr_e( 'Add or change a note', 'dadsfam-backups' ); ?>">
			<span class="dashicons dashicons-edit" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Note', 'dadsfam-backups' ); ?></span>
		</button>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Dashboard                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Dashboard additions: a loud warning if the folder is public, and the
	 * slot the other-plugins' backups check fills in.
	 */
	public static function dashboard_extras() {
		$privacy = DadsFam_Backups_Privacy::result();
		if ( isset( $privacy['status'] ) && 'exposed' === $privacy['status'] ) {
			self::privacy_exposed_notice( $privacy );
		}
		echo '<div id="dfb-foreign" class="dfb-foreign dfb-hidden" aria-live="polite"></div>';
	}

	/**
	 * Warning and fix for an exposed folder.
	 *
	 * @param array $privacy Check result.
	 */
	private static function privacy_exposed_notice( array $privacy ) {
		$fix = DadsFam_Backups_Privacy::fix( $privacy );
		?>
		<div class="dfb-card dfb-privacy-alert" role="alert">
			<h2><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'Your backups folder can be reached from the internet', 'dadsfam-backups' ); ?></h2>
			<p><?php echo esc_html( $privacy['detail'] ); ?></p>
			<p><?php echo esc_html( $fix['text'] ); ?></p>
			<div class="dfb-snippet"><code><?php echo esc_html( $fix['snippet'] ); ?></code><button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-copy" data-copy="<?php echo esc_attr( $fix['snippet'] ); ?>"><?php esc_html_e( 'Copy', 'dadsfam-backups' ); ?></button></div>
			<p><button type="button" class="dfb-btn dfb-btn-secondary dfb-privacy-run"><?php esc_html_e( 'Test again', 'dadsfam-backups' ); ?></button> <span class="dfb-privacy-status" aria-live="polite"></span></p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Schedule tab                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Extra database backups card.
	 */
	public static function schedule_card() {
		$s = dadsfam_backups_get_settings();
		?>
		<div class="dfb-card">
			<h2><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Extra database backups', 'dadsfam-backups' ); ?></h2>
			<p class="dfb-muted"><?php esc_html_e( 'Shops and busy sites change their database all day — orders, customers, comments — while their files hardly change. Back up just the database more often, in between your full backups. It is quick and small.', 'dadsfam-backups' ); ?></p>

			<div class="dfb-field dfb-field-toggle">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-schedule-db-enabled" data-dfb-setting="schedule_db_enabled" <?php checked( ! empty( $s['schedule_db_enabled'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Also back up the database on its own', 'dadsfam-backups' ); ?></span>
			</div>

			<div class="dfb-field">
				<label for="dfb-schedule-db-freq"><?php esc_html_e( 'How often', 'dadsfam-backups' ); ?></label>
				<select id="dfb-schedule-db-freq" data-dfb-setting="schedule_db_freq">
					<option value="daily" <?php selected( $s['schedule_db_freq'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'dadsfam-backups' ); ?></option>
					<option value="weekly" <?php selected( $s['schedule_db_freq'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'dadsfam-backups' ); ?></option>
				</select>
			</div>

			<div class="dfb-field">
				<label for="dfb-schedule-db-time"><?php esc_html_e( 'Time of day', 'dadsfam-backups' ); ?></label>
				<input type="time" id="dfb-schedule-db-time" data-dfb-setting="schedule_db_time" value="<?php echo esc_attr( $s['schedule_db_time'] ); ?>" />
				<p class="dfb-help"><?php esc_html_e( 'Pick a different time from your full backup. If both land at once, the full backup wins — it includes the database anyway.', 'dadsfam-backups' ); ?></p>
			</div>

			<p class="dfb-help"><?php esc_html_e( '"Keep this many recent backups" applies to database-only backups and full backups separately, so frequent database backups never push your last full backup out.', 'dadsfam-backups' ); ?></p>

			<div class="dfb-next-run">
				<span class="dashicons dashicons-clock"></span>
				<?php
				printf(
					/* translators: %s: next run time */
					esc_html__( 'Next database backup: %s', 'dadsfam-backups' ),
					'<strong class="dfb-next-db-run">' . esc_html( ! empty( $s['schedule_db_enabled'] ) ? DadsFam_Backups_DB_Schedule::next_run_human() : __( 'Not scheduled', 'dadsfam-backups' ) ) . '</strong>'
				);
				?>
			</div>

			<div class="dfb-actions dfb-proxy">
				<button type="button" class="dfb-btn dfb-btn-primary dfb-save-settings"><?php esc_html_e( 'Save', 'dadsfam-backups' ); ?></button>
				<span class="dfb-save-status" aria-live="polite"></span>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Settings tab                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Reminders and privacy card.
	 */
	public static function settings_card() {
		$s       = dadsfam_backups_get_settings();
		$privacy = DadsFam_Backups_Privacy::result();
		$status  = isset( $privacy['status'] ) ? $privacy['status'] : '';
		?>
		<div class="dfb-card" id="dfb-reminders">
			<h2><span class="dashicons dashicons-shield" aria-hidden="true"></span> <?php esc_html_e( 'Reminders and privacy', 'dadsfam-backups' ); ?></h2>

			<div class="dfb-field dfb-field-toggle">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-admin-bar" data-dfb-setting="admin_bar" <?php checked( ! empty( $s['admin_bar'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Show backup status in the admin bar', 'dadsfam-backups' ); ?></span>
			</div>
			<p class="dfb-help"><?php esc_html_e( 'A small coloured dot at the top of every screen: green when backups are up to date, amber when one is overdue, red when there is none. Only administrators see it.', 'dadsfam-backups' ); ?></p>

			<div class="dfb-field dfb-field-toggle">
				<label class="dfb-switch">
					<input type="checkbox" id="dfb-email-weekly" data-dfb-setting="email_weekly" <?php checked( ! empty( $s['email_weekly'] ) ); ?> />
					<span class="dfb-slider"></span>
				</label>
				<span><?php esc_html_e( 'Email me a weekly backup report', 'dadsfam-backups' ); ?></span>
			</div>
			<p class="dfb-help">
				<?php esc_html_e( 'Every Monday morning: "All good" or exactly what needs attention. Sent to the notification address above.', 'dadsfam-backups' ); ?>
				<button type="button" class="dfb-linkish dfb-weekly-test"><?php esc_html_e( 'Send me one now', 'dadsfam-backups' ); ?></button>
				<span class="dfb-weekly-status" aria-live="polite"></span>
			</p>

			<h3 class="dfb-subhead"><?php esc_html_e( 'Are my backups private?', 'dadsfam-backups' ); ?></h3>
			<p class="dfb-privacy-line dfb-privacy-<?php echo esc_attr( '' === $status ? 'none' : $status ); ?>">
				<span class="dfb-privacy-status" aria-live="polite">
					<?php
					if ( '' === $status ) {
						esc_html_e( 'Not tested yet.', 'dadsfam-backups' );
					} else {
						echo esc_html( $privacy['detail'] );
						echo ' ';
						/* translators: %s: time ago */
						echo esc_html( sprintf( __( '(Tested %s ago.)', 'dadsfam-backups' ), human_time_diff( (int) $privacy['checked'], time() ) ) );
					}
					?>
				</span>
			</p>
			<div class="dfb-privacy-fix<?php echo 'exposed' === $status ? '' : ' dfb-hidden'; ?>">
				<?php
				if ( 'exposed' === $status ) {
					$fix = DadsFam_Backups_Privacy::fix( $privacy );
					echo '<p>' . esc_html( $fix['text'] ) . '</p><div class="dfb-snippet"><code>' . esc_html( $fix['snippet'] ) . '</code><button type="button" class="dfb-btn dfb-btn-secondary dfb-btn-small dfb-copy" data-copy="' . esc_attr( $fix['snippet'] ) . '">' . esc_html__( 'Copy', 'dadsfam-backups' ) . '</button></div>';
				}
				?>
			</div>
			<p><button type="button" class="dfb-btn dfb-btn-secondary dfb-privacy-run"><?php esc_html_e( 'Test now', 'dadsfam-backups' ); ?></button></p>
			<p class="dfb-help"><?php esc_html_e( 'Puts a harmless test file in the backups folder, tries to download it the way a stranger would, then deletes it.', 'dadsfam-backups' ); ?></p>
		</div>
		<?php
	}
}

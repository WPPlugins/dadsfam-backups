<?php
/**
 * Email notifications for backup results.
 *
 * Sends a polished, mobile-friendly HTML email (with a plain-text fallback for
 * clients that don't render HTML). Success emails can include a secure,
 * self-expiring download link straight to the backup file.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Notifications {

	/**
	 * Plain-text alternative held for the current wp_mail() call.
	 *
	 * @var string|null
	 */
	private static $alt_body = null;

	/* -------------------------------------------------------------------- */
	/* Public entry points                                                  */
	/* -------------------------------------------------------------------- */

	/**
	 * Send a success notification (if enabled and configured for it).
	 *
	 * @param array $meta Backup metadata.
	 */
	public static function backup_complete( $meta ) {
		$settings = dadsfam_backups_get_settings();
		if ( empty( $settings['email_enabled'] ) || 'all' !== $settings['email_on'] ) {
			return;
		}

		$site     = self::site_name();
		$size_txt = DadsFam_Backups_Filesystem::human_size( isset( $meta['size'] ) ? $meta['size'] : 0 );
		$subject  = sprintf( /* translators: site name */ __( '[%s] Backup completed successfully', 'dadsfam-backups' ), $site );

		$rows = array(
			array( __( 'Backup ID', 'dadsfam-backups' ), isset( $meta['id'] ) ? $meta['id'] : '—', true ),
			array( __( 'Size', 'dadsfam-backups' ), $size_txt, false ),
			array( __( 'Files', 'dadsfam-backups' ), number_format_i18n( isset( $meta['file_count'] ) ? $meta['file_count'] : 0 ), false ),
			array( __( 'Database rows', 'dadsfam-backups' ), number_format_i18n( isset( $meta['db_rows'] ) ? $meta['db_rows'] : 0 ), false ),
			array( __( 'Type', 'dadsfam-backups' ), ucfirst( isset( $meta['type'] ) ? $meta['type'] : 'manual' ), false ),
			array( __( 'Completed', 'dadsfam-backups' ), self::now_label(), false ),
		);

		// Optional secure download button.
		$cta      = null;
		$file_ok  = false;
		if ( ! empty( $meta['id'] ) && class_exists( 'DadsFam_Backups_Download' ) ) {
			$path    = DadsFam_Backups_Filesystem::instance()->archive_path( $meta['id'] );
			$file_ok = is_file( $path );
		}

		/**
		 * Lets an add-on replace the download link with a note (or suppress it).
		 * Return an array( 'note' => '…' ) to show an info line instead of the
		 * download button — used by the Pro "delete local copy after off-site
		 * upload" option, where a local download link would soon stop working
		 * because the file is about to be removed. Return null/absent to keep the
		 * default behaviour.
		 *
		 * @param array|null $override Info override, or null.
		 * @param array      $meta     Backup meta.
		 * @param bool       $file_ok  Whether the local file currently exists.
		 */
		$link_override = apply_filters( 'dadsfam_backups_email_download_override', null, $meta, $file_ok );

		if ( is_array( $link_override ) && ! empty( $link_override['note'] ) ) {
			// An add-on asked us to show an informational note instead of a link.
			$rows[] = array( __( 'Stored', 'dadsfam-backups' ), $link_override['note'], false );
		} elseif ( $file_ok && ! empty( $settings['email_download_link'] ) ) {
			$url = DadsFam_Backups_Download::create_link( $meta['id'] );
			if ( '' !== $url ) {
				$cta = array(
					'url'   => $url,
					'label' => sprintf( /* translators: file size */ __( 'Download backup (%s)', 'dadsfam-backups' ), $size_txt ),
					'note'  => sprintf(
						/* translators: link lifetime, e.g. "24 hours" */
						__( 'This private link works for %s, then stops working automatically. Anyone with the link can download the backup, so avoid forwarding this email.', 'dadsfam-backups' ),
						DadsFam_Backups_Download::lifetime_label()
					),
				);
			}
		}

		$html = self::shell(
			array(
				'preheader' => sprintf( /* translators: 1: backup size, 2: number of files */ __( 'Backup finished — %1$s, %2$s files.', 'dadsfam-backups' ), $size_txt, number_format_i18n( isset( $meta['file_count'] ) ? $meta['file_count'] : 0 ) ),
				'pill'      => __( 'Completed', 'dadsfam-backups' ),
				'pill_bg'   => '#dcfce7',
				'pill_fg'   => '#166534',
				'heading'   => __( 'Backup completed successfully', 'dadsfam-backups' ),
				'intro'     => sprintf( /* translators: site name */ __( 'A new backup of %s just finished. Here are the details:', 'dadsfam-backups' ), '<strong>' . esc_html( $site ) . '</strong>' ),
				'rows'      => $rows,
				'cta'       => $cta,
			)
		);

		self::send_html( self::recipients( $settings ), $subject, $html, self::plain_success( $meta, $site, $cta ) );
	}

	/**
	 * Send a failure notification.
	 *
	 * @param string $error Error message.
	 */
	public static function backup_failed( $error ) {
		$settings = dadsfam_backups_get_settings();
		if ( empty( $settings['email_enabled'] ) ) {
			return;
		}

		$site    = self::site_name();
		$subject = sprintf( /* translators: site name */ __( '[%s] Backup FAILED', 'dadsfam-backups' ), $site );

		$rows = array(
			array( __( 'Site', 'dadsfam-backups' ), home_url(), false ),
			array( __( 'When', 'dadsfam-backups' ), self::now_label(), false ),
		);

		$html = self::shell(
			array(
				'preheader' => __( 'A backup did not finish — action may be needed.', 'dadsfam-backups' ),
				'pill'      => __( 'Failed', 'dadsfam-backups' ),
				'pill_bg'   => '#fee2e2',
				'pill_fg'   => '#991b1b',
				'heading'   => __( 'A backup failed', 'dadsfam-backups' ),
				'intro'     => sprintf( /* translators: site name */ __( 'A backup of %s did not complete. The reason is below — most issues clear up on a retry, or after freeing disk space.', 'dadsfam-backups' ), '<strong>' . esc_html( $site ) . '</strong>' ),
				'alert'     => array(
					'title' => __( 'What went wrong', 'dadsfam-backups' ),
					'body'  => $error,
				),
				'rows'      => $rows,
				'cta'       => array(
					'url'   => admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG ),
					'label' => __( 'Open DadsFam Backups', 'dadsfam-backups' ),
					'note'  => __( 'Review the log and run the backup again from your dashboard.', 'dadsfam-backups' ),
				),
			)
		);

		self::send_html( self::recipients( $settings ), $subject, $html, self::plain_failure( $error, $site ) );
	}

	/**
	 * Send a test email so the person can confirm delivery + design.
	 *
	 * @return bool Whether wp_mail reported success.
	 */
	public static function send_test() {
		$settings = dadsfam_backups_get_settings();
		$site     = self::site_name();
		$to       = self::recipients( $settings );

		$html = self::shell(
			array(
				'preheader' => __( 'Test message from DadsFam Backups.', 'dadsfam-backups' ),
				'pill'      => __( 'Test', 'dadsfam-backups' ),
				'pill_bg'   => '#dbeafe',
				'pill_fg'   => '#1e40af',
				'heading'   => __( 'Your backup emails are working', 'dadsfam-backups' ),
				'intro'     => sprintf( /* translators: site name */ __( 'This is a test message from %s. If you can read this, notification emails from DadsFam Backups are reaching your inbox correctly.', 'dadsfam-backups' ), '<strong>' . esc_html( $site ) . '</strong>' ),
				'rows'      => array(
					array( __( 'Site', 'dadsfam-backups' ), home_url(), false ),
					array( __( 'Recipients', 'dadsfam-backups' ), implode( ', ', $to ), false ),
					array( __( 'Sent', 'dadsfam-backups' ), self::now_label(), false ),
				),
				'cta'       => null,
			)
		);

		$text  = __( 'This is a test message from DadsFam Backups.', 'dadsfam-backups' ) . "\n";
		$text .= __( 'If you can read this, notification emails are reaching your inbox correctly.', 'dadsfam-backups' ) . "\n\n" . self::plain_footer();

		return self::send_html( $to, sprintf( /* translators: site name */ __( '[%s] Backup email test', 'dadsfam-backups' ), $site ), $html, $text );
	}

	/* -------------------------------------------------------------------- */
	/* HTML template                                                        */
	/* -------------------------------------------------------------------- */

	/**
	 * Render the full HTML email around the supplied content.
	 *
	 * Table-based, inline-styled and email-client safe (Outlook included).
	 *
	 * @param array $a Content parts.
	 * @return string
	 */
	private static function shell( $a ) {
		$site      = self::site_name();
		$site_url  = home_url();
		$preheader = isset( $a['preheader'] ) ? $a['preheader'] : '';
		$font      = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

		// Stat rows.
		$rows_html = '';
		if ( ! empty( $a['rows'] ) ) {
			$last = count( $a['rows'] ) - 1;
			foreach ( array_values( $a['rows'] ) as $i => $row ) {
				$label  = esc_html( $row[0] );
				$mono   = ! empty( $row[2] );
				$value  = esc_html( $row[1] );
				$border = $i === $last ? '' : 'border-bottom:1px solid #eef2f7;';
				$vstyle = 'color:#111827;font-size:14px;font-weight:600;text-align:right;' . ( $mono ? "font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;letter-spacing:.2px;" : '' );
				$rows_html .= '<tr>'
					. '<td style="padding:11px 0;' . $border . 'color:#6b7280;font-size:13px;font-family:' . $font . ';">' . $label . '</td>'
					. '<td style="padding:11px 0 11px 16px;' . $border . 'font-family:' . $font . ';' . $vstyle . '">' . $value . '</td>'
					. '</tr>';
			}
			$rows_html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;margin:6px 0 4px;">' . $rows_html . '</table>';
		}

		// Optional alert box (errors).
		$alert_html = '';
		if ( ! empty( $a['alert'] ) ) {
			$alert_html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:separate;margin:4px 0 18px;">'
				. '<tr><td style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:14px 16px;">'
				. '<div style="font-family:' . $font . ';font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:#991b1b;margin-bottom:5px;">' . esc_html( $a['alert']['title'] ) . '</div>'
				. '<div style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px;color:#7f1d1d;word-break:break-word;">' . esc_html( $a['alert']['body'] ) . '</div>'
				. '</td></tr></table>';
		}

		// Optional CTA button + note.
		$cta_html = '';
		if ( ! empty( $a['cta'] ) ) {
			$cta_html = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:22px auto 6px;"><tr>'
				. '<td align="center" style="border-radius:12px;background:#1a4fa0;">'
				. '<a href="' . esc_url( $a['cta']['url'] ) . '" style="display:inline-block;padding:15px 34px;font-family:' . $font . ';font-size:16px;font-weight:700;line-height:1;color:#ffffff;text-decoration:none;border-radius:12px;">'
				. esc_html( $a['cta']['label'] ) . '</a>'
				. '</td></tr></table>';
			if ( ! empty( $a['cta']['note'] ) ) {
				$cta_html .= '<p style="margin:10px 0 2px;font-family:' . $font . ';font-size:12px;line-height:1.6;color:#94a3b8;text-align:center;">' . esc_html( $a['cta']['note'] ) . '</p>';
			}
		}

		$pill = '';
		if ( ! empty( $a['pill'] ) ) {
			$pill = '<span style="display:inline-block;padding:5px 12px;border-radius:999px;background:' . esc_attr( $a['pill_bg'] ) . ';color:' . esc_attr( $a['pill_fg'] ) . ';font-family:' . $font . ';font-size:12px;font-weight:700;letter-spacing:.3px;">' . esc_html( $a['pill'] ) . '</span>';
		}

		ob_start();
		?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<title><?php echo esc_html( $a['heading'] ); ?></title>
</head>
<body style="margin:0;padding:0;background:#eef2f7;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;font-size:1px;line-height:1px;"><?php echo esc_html( $preheader ); ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef2f7;">
<tr><td align="center" style="padding:26px 14px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;background:#ffffff;border-radius:18px;overflow:hidden;box-shadow:0 10px 30px rgba(18,58,120,.10);">

<!-- header -->
<tr><td style="background-color:#123a78;background-image:linear-gradient(135deg,#1a4fa0,#123a78);padding:26px 30px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
<td style="font-family:<?php echo esc_attr( $font ); ?>;">
<div style="font-size:12px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:#bcd2f5;">DadsFam Backups</div>
<div style="font-size:20px;font-weight:800;color:#ffffff;margin-top:3px;"><?php echo esc_html( $site ); ?></div>
</td>
<td align="right" valign="top"><?php echo $pill; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
</tr></table>
</td></tr>

<!-- body -->
<tr><td style="padding:30px 30px 8px;">
<h1 style="margin:0 0 10px;font-family:<?php echo esc_attr( $font ); ?>;font-size:22px;line-height:1.3;font-weight:800;color:#0f172a;"><?php echo esc_html( $a['heading'] ); ?></h1>
<p style="margin:0 0 16px;font-family:<?php echo esc_attr( $font ); ?>;font-size:15px;line-height:1.65;color:#475569;"><?php echo wp_kses_post( $a['intro'] ); ?></p>
<?php echo $alert_html; // phpcs:ignore WordPress.Security.EscapeOutput ?>
<?php echo $rows_html; // phpcs:ignore WordPress.Security.EscapeOutput ?>
<?php echo $cta_html; // phpcs:ignore WordPress.Security.EscapeOutput ?>
</td></tr>

<!-- footer -->
<tr><td style="padding:22px 30px 28px;">
<div style="border-top:1px solid #eef2f7;padding-top:18px;font-family:<?php echo esc_attr( $font ); ?>;font-size:12px;line-height:1.6;color:#94a3b8;">
<?php esc_html_e( 'Sent by DadsFam Backups', 'dadsfam-backups' ); ?> · <a href="<?php echo esc_url( $site_url ); ?>" style="color:#1a4fa0;text-decoration:none;"><?php echo esc_html( wp_parse_url( $site_url, PHP_URL_HOST ) ); ?></a><br>
<?php esc_html_e( 'You are receiving this because backup emails are switched on in your settings.', 'dadsfam-backups' ); ?>
</div>
</td></tr>

</table>
</td></tr>
</table>
</body></html>
		<?php
		return trim( ob_get_clean() );
	}

	/* -------------------------------------------------------------------- */
	/* Sending + plain-text                                                 */
	/* -------------------------------------------------------------------- */

	/**
	 * Send an HTML email with a plain-text alternative.
	 *
	 * @param array|string $to      Recipients.
	 * @param string       $subject Subject.
	 * @param string       $html    HTML body.
	 * @param string       $text    Plain-text alternative.
	 */
	private static function send_html( $to, $subject, $html, $text ) {
		self::$alt_body = $text;
		add_action( 'phpmailer_init', array( __CLASS__, 'set_alt_body' ) );
		$sent = wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_action( 'phpmailer_init', array( __CLASS__, 'set_alt_body' ) );
		self::$alt_body = null;
		return (bool) $sent;
	}

	/**
	 * Attach the plain-text alternative to the outgoing message.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer|object $phpmailer Mailer.
	 */
	public static function set_alt_body( $phpmailer ) {
		if ( null !== self::$alt_body && is_object( $phpmailer ) ) {
			$phpmailer->AltBody = self::$alt_body;
		}
	}

	/**
	 * Plain-text version of the success email.
	 *
	 * @param array       $meta Metadata.
	 * @param string      $site Site name.
	 * @param array|null  $cta  CTA (for the link).
	 * @return string
	 */
	private static function plain_success( $meta, $site, $cta ) {
		$out  = sprintf( /* translators: %s: site address */ __( 'A backup of %s completed successfully.', 'dadsfam-backups' ), home_url() ) . "\n\n";
		$out .= __( 'Backup ID:', 'dadsfam-backups' ) . ' ' . ( isset( $meta['id'] ) ? $meta['id'] : '—' ) . "\n";
		$out .= __( 'Size:', 'dadsfam-backups' ) . ' ' . DadsFam_Backups_Filesystem::human_size( isset( $meta['size'] ) ? $meta['size'] : 0 ) . "\n";
		$out .= __( 'Files:', 'dadsfam-backups' ) . ' ' . number_format_i18n( isset( $meta['file_count'] ) ? $meta['file_count'] : 0 ) . "\n";
		$out .= __( 'Database rows:', 'dadsfam-backups' ) . ' ' . number_format_i18n( isset( $meta['db_rows'] ) ? $meta['db_rows'] : 0 ) . "\n";
		$out .= __( 'Type:', 'dadsfam-backups' ) . ' ' . ucfirst( isset( $meta['type'] ) ? $meta['type'] : 'manual' ) . "\n";
		if ( $cta ) {
			$out .= "\n" . __( 'Download this backup:', 'dadsfam-backups' ) . "\n" . $cta['url'] . "\n";
			$out .= '(' . $cta['note'] . ")\n";
		}
		$out .= "\n" . self::plain_footer();
		return $out;
	}

	/**
	 * Plain-text version of the failure email.
	 *
	 * @param string $error Error.
	 * @param string $site  Site name.
	 * @return string
	 */
	private static function plain_failure( $error, $site ) {
		$out  = sprintf( /* translators: %s: site address */ __( 'A backup of %s failed.', 'dadsfam-backups' ), home_url() ) . "\n\n";
		$out .= __( 'Reason:', 'dadsfam-backups' ) . ' ' . $error . "\n\n";
		$out .= __( 'Open your dashboard:', 'dadsfam-backups' ) . ' ' . admin_url( 'admin.php?page=' . DADSFAM_BACKUPS_SLUG ) . "\n\n";
		$out .= self::plain_footer();
		return $out;
	}

	/* -------------------------------------------------------------------- */
	/* Small helpers                                                        */
	/* -------------------------------------------------------------------- */

	/**
	 * Resolve recipient list.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	public static function recipients( $settings ) {
		$raw = isset( $settings['email_to'] ) ? $settings['email_to'] : get_option( 'admin_email' );
		$out = array();
		foreach ( preg_split( '/[,\s]+/', (string) $raw ) as $addr ) {
			$addr = trim( $addr );
			if ( is_email( $addr ) ) {
				$out[] = $addr;
			}
		}
		if ( empty( $out ) ) {
			$out[] = get_option( 'admin_email' );
		}
		return $out;
	}

	/**
	 * Site name, decoded.
	 *
	 * @return string
	 */
	private static function site_name() {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Localised "now" timestamp in the site's timezone.
	 *
	 * @return string
	 */
	private static function now_label() {
		$fmt = get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' );
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( $fmt );
		}
		return date_i18n( $fmt );
	}

	/**
	 * Plain-text footer.
	 *
	 * @return string
	 */
	private static function plain_footer() {
		return "—\n" . __( 'Sent by DadsFam Backups', 'dadsfam-backups' ) . "\n" . home_url();
	}

	/**
	 * Send an email in this plugin's standard layout from elsewhere in the
	 * plugin (1.14.0: the weekly report).
	 *
	 * @param array|string $to         Recipients.
	 * @param string       $subject    Subject.
	 * @param array        $shell_args Layout arguments, as for shell().
	 * @param string       $text       Plain-text alternative.
	 * @return bool
	 */
	public static function send_custom( $to, $subject, array $shell_args, $text ) {
		return self::send_html( $to, $subject, self::shell( $shell_args ), $text );
	}

	/**
	 * The site's name, as the emails show it.
	 *
	 * @return string
	 */
	public static function site_label() {
		return self::site_name();
	}
}

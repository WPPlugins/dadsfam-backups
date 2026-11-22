<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- every class file in this plugin is named class-dfb-*.php; matching the folder matters more than the sniff.
/**
 * The live activity console.
 *
 * The window under the progress bar that shows what the server is actually
 * doing, line by line, while a backup runs. Not a power-user extra: it is how
 * anybody watching a long backup knows the thing is alive and not hung.
 *
 * @package DadsFam_Backups
 */

defined( 'ABSPATH' ) || exit;

/**
 * Feeds the live console.
 */
class DadsFam_Backups_Console {

	/**
	 * How many recent log entries the console shows behind the live lines.
	 */
	const HISTORY = 12;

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
	 * Hook the endpoint up.
	 */
	private function __construct() {
		add_action( 'wp_ajax_dadsfam_backups_console_tail', array( $this, 'tail' ) );
	}

	/**
	 * Whether this plugin should draw the console itself.
	 *
	 * A pre-handover Pro draws its own, so we stand aside rather than let two
	 * consoles stack up on the same screen.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( defined( 'DFBP_VERSION' ) && version_compare( DFBP_VERSION, DADSFAM_BACKUPS_PRO_DASH_HANDOVER, '<' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Capability gate.
	 *
	 * @return string
	 */
	private function cap() {
		return (string) apply_filters( 'dadsfam_backups_capability', 'manage_options' );
	}

	/**
	 * Recent history, oldest first so the newest sits at the bottom of the
	 * console where the eye lands.
	 *
	 * @return array
	 */
	private function history() {
		$lines = array();
		if ( ! class_exists( 'DadsFam_Backups_Logger' ) ) {
			return $lines;
		}
		$entries = array_slice( DadsFam_Backups_Logger::get(), 0, self::HISTORY );
		$entries = array_reverse( $entries );
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['message'] ) ) {
				continue;
			}
			$lines[] = '[' . date_i18n( 'H:i:s', isset( $entry['time'] ) ? (int) $entry['time'] : time() ) . '] '
				. '[' . ( isset( $entry['level'] ) ? $entry['level'] : 'info' ) . '] '
				. wp_strip_all_tags( (string) $entry['message'] );
		}
		return $lines;
	}

	/**
	 * The lines describing whatever is happening right now.
	 *
	 * @return array array( 'lines' => array, 'active' => bool ).
	 */
	private function live() {
		$lines  = array();
		$active = false;

		// A backup being built.
		$job = get_option( DADSFAM_BACKUPS_OPT_JOB, false );
		if ( is_array( $job ) && ! empty( $job['id'] ) && ! in_array( isset( $job['stage'] ) ? $job['stage'] : '', array( 'complete', 'error' ), true ) ) {
			$active  = true;
			$lines[] = '> ' . wp_strip_all_tags( isset( $job['message'] ) ? (string) $job['message'] : '' )
				. ( isset( $job['progress'] ) ? ' [' . (int) $job['progress'] . '%]' : '' );
		}

		// A restore being applied.
		if ( class_exists( 'DadsFam_Backups_Restore' ) ) {
			$restore = DadsFam_Backups_Restore::instance()->get_job();
			if ( is_array( $restore ) && ! empty( $restore['id'] ) && ! in_array( isset( $restore['stage'] ) ? $restore['stage'] : '', array( 'complete', 'error' ), true ) ) {
				$active  = true;
				$lines[] = '> ' . wp_strip_all_tags( isset( $restore['message'] ) ? (string) $restore['message'] : '' )
					. ( isset( $restore['progress'] ) ? ' [' . (int) $restore['progress'] . '%]' : '' );
			}
		}

		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return array(
				'lines'  => $lines,
				'active' => $active,
			);
		}
		$offsite = DadsFam_Backups_Offsite::instance();

		// An off-site upload in flight. This reads the option this plugin
		// actually writes — the Pro console was still looking at the old
		// pre-1.9.0 key, so this line had silently stopped appearing.
		$progress = $offsite->progress();
		if ( is_array( $progress ) && ! empty( $progress['id'] ) ) {
			$active = true;
			$file   = isset( $progress['file'] ) ? (string) $progress['file'] : '';
			$dest   = isset( $progress['dest_label'] ) ? (string) $progress['dest_label'] : '';
			if ( ! empty( $progress['total'] ) ) {
				$sent    = (int) ( isset( $progress['sent'] ) ? $progress['sent'] : 0 );
				$total   = (int) $progress['total'];
				$pct     = (int) floor( $sent * 100 / max( 1, $total ) );
				$lines[] = '> ' . sprintf(
					/* translators: 1: file name, 2: destination, 3: bytes sent, 4: total bytes, 5: percentage */
					__( 'Uploading %1$s to %2$s — %3$s of %4$s (%5$d%%)', 'dadsfam-backups' ),
					$file,
					$dest,
					size_format( $sent ),
					size_format( $total ),
					$pct
				);
			} else {
				$lines[] = '> ' . sprintf(
					/* translators: %s: file name */
					__( 'Uploading %s…', 'dadsfam-backups' ),
					$file
				);
			}
		}

		// A backup being pulled back down from the cloud.
		if ( class_exists( 'DadsFam_Backups_Cloud_Restore' ) ) {
			$pull = get_option( DadsFam_Backups_Cloud_Restore::STATE_OPTION, false );
			if ( is_array( $pull ) && empty( $pull['done'] ) && empty( $pull['error'] ) && ! empty( $pull['stage'] ) ) {
				$active  = true;
				$lines[] = '> ' . wp_strip_all_tags( isset( $pull['message'] ) ? (string) $pull['message'] : '' )
					. ( isset( $pull['percent'] ) ? ' [' . (int) $pull['percent'] . '%]' : '' );
			}
		}

		// Anything queued still counts as work in progress.
		$pending = (int) $offsite->pending_count();
		if ( $pending > 0 ) {
			$active  = true;
			$lines[] = '> ' . sprintf(
				/* translators: %s: number of backups */
				_n( '%s backup waiting in the upload queue', '%s backups waiting in the upload queue', $pending, 'dadsfam-backups' ),
				number_format_i18n( $pending )
			);
		}

		return array(
			'lines'  => $lines,
			'active' => $active,
		);
	}

	/**
	 * The off-site upload in flight, shaped for the dashboard's progress bar.
	 *
	 * The console tells you what is happening in words; this is the same thing
	 * as a bar, because a bar is what people actually watch.
	 *
	 * @return array|null
	 */
	private function upload_bar() {
		if ( ! class_exists( 'DadsFam_Backups_Offsite' ) || ! dadsfam_backups_offsite_active() ) {
			return null;
		}
		$progress = DadsFam_Backups_Offsite::instance()->progress();
		if ( ! is_array( $progress ) || empty( $progress['id'] ) ) {
			return null;
		}

		$sent  = (int) ( isset( $progress['sent'] ) ? $progress['sent'] : 0 );
		$total = (int) ( isset( $progress['total'] ) ? $progress['total'] : 0 );
		$dest  = isset( $progress['dest_label'] ) ? (string) $progress['dest_label'] : '';
		$pct   = $total > 0 ? min( 100, (int) floor( $sent * 100 / max( 1, $total ) ) ) : 0;

		if ( $total > 0 ) {
			$text = sprintf(
				/* translators: 1: destination, 2: bytes sent, 3: total bytes */
				__( 'Uploading to %1$s — %2$s of %3$s', 'dadsfam-backups' ),
				$dest,
				size_format( $sent ),
				size_format( $total )
			);
		} else {
			$text = $dest
				? sprintf(
					/* translators: %s: destination name */
					__( 'Uploading to %s…', 'dadsfam-backups' ),
					$dest
				)
				: __( 'Uploading…', 'dadsfam-backups' );
		}

		return array(
			'percent' => $pct,
			'text'    => $text,
			'label'   => $total > 0 ? $pct . '%' : '',
		);
	}

	/**
	 * The backup being made, shaped for the progress bar.
	 *
	 * A step of a large backup can run for many seconds, and the page hears
	 * nothing from that step until it ends. The engine records where it has
	 * got to every two seconds, though — this hands that to the page, so the
	 * bar and the line above it keep moving with the console (2.0.0).
	 *
	 * @since 2.0.0
	 *
	 * @return array|null
	 */
	private function backup_bar() {
		$job = get_option( DADSFAM_BACKUPS_OPT_JOB, false );
		if ( ! is_array( $job ) || empty( $job['id'] ) || in_array( isset( $job['stage'] ) ? $job['stage'] : '', array( 'complete', 'error' ), true ) ) {
			return null;
		}
		return array(
			'id'       => (string) $job['id'],
			'progress' => isset( $job['progress'] ) ? (int) $job['progress'] : 0,
			'message'  => wp_strip_all_tags( isset( $job['message'] ) ? (string) $job['message'] : '' ),
		);
	}

	/**
	 * AJAX: hand the console its current contents.
	 *
	 * @return void
	 */
	public function tail() {
		if ( ! current_user_can( $this->cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'dadsfam-backups' ) ), 403 );
		}
		check_ajax_referer( 'dadsfam_backups_admin', 'nonce' );

		$live = $this->live();

		/**
		 * Filter the live console output, so add-ons can report their own work.
		 *
		 * @param array $payload array( 'active' => bool, 'lines' => string[] ).
		 */
		$payload = (array) apply_filters(
			'dadsfam_backups_console_lines',
			array(
				'active' => (bool) $live['active'],
				'lines'  => array_merge( $this->history(), $live['lines'] ),
				'upload' => $this->upload_bar(),
				'backup' => $this->backup_bar(),
			)
		);

		wp_send_json_success( $payload );
	}
}

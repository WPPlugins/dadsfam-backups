<?php
/**
 * Plugin Name:       DadsFam Backups
 * Plugin URI:        https://plugins.dadsfam.co.za/
 * Description:       Reliable, resumable backups for your WordPress site — full database + files, scheduled or on-demand, with one-click restore and free off-site copies to Google Drive or OneDrive.
 * Version:           2.1.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            DadsFam
 * Author URI:        https://www.dadsfam.co.za/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dadsfam-backups
 * Domain Path:       /languages
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// ---------------------------------------------------------------------------
// Constants.
// ---------------------------------------------------------------------------
define( 'DADSFAM_BACKUPS_VERSION', '2.1.0' );
define( 'DADSFAM_BACKUPS_FILE', __FILE__ );
define( 'DADSFAM_BACKUPS_PATH', plugin_dir_path( __FILE__ ) );
define( 'DADSFAM_BACKUPS_URL', plugin_dir_url( __FILE__ ) );
define( 'DADSFAM_BACKUPS_BASENAME', plugin_basename( __FILE__ ) );
define( 'DADSFAM_BACKUPS_SLUG', 'dadsfam-backups' );

// Option keys.
define( 'DADSFAM_BACKUPS_OPT_SETTINGS', 'dadsfam_backups_settings' );
define( 'DADSFAM_BACKUPS_OPT_JOB', 'dadsfam_backups_active_job' );
define( 'DADSFAM_BACKUPS_OPT_INDEX', 'dadsfam_backups_index' );
define( 'DADSFAM_BACKUPS_OPT_DLTOKENS', 'dadsfam_backups_dl_tokens' );
define( 'DADSFAM_BACKUPS_OPT_OFFSITE', 'dadsfam_backups_offsite' );
define( 'DADSFAM_BACKUPS_OPT_LIVE', 'dadsfam_backups_live' );

// Off-site cron hooks.
define( 'DADSFAM_BACKUPS_CRON_OFFSITE', 'dadsfam_backups_offsite_upload' );
define( 'DADSFAM_BACKUPS_CRON_WATCHDOG', 'dadsfam_backups_offsite_watchdog' );

// The Pro add-on version that hands off-site storage over to this plugin.
// Older Pro runs its own copy, so we stand aside to avoid double uploads.
define( 'DADSFAM_BACKUPS_PRO_HANDOVER', '1.6.0' );

// The Pro add-on version that also hands the dashboard's off-site figures and
// panel over to this plugin. An older Pro still draws its own, so we unhook it
// rather than let both render the same thing.
define( 'DADSFAM_BACKUPS_PRO_DASH_HANDOVER', '1.6.2' );

// ---------------------------------------------------------------------------
// Includes.
// ---------------------------------------------------------------------------
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-paths.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dadsfam-backups-mutex.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-upgrade.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-logger.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-filesystem.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-housekeeping.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-database.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-archiver.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dadsfam-backups-stream-zip.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-import.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-engine.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-restore.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-scheduler.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-notifications.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-download.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-cli.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-ajax.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-rest.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-history.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-operations.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-abilities.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dadsfam-backups-status.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-admin.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-destination-cloud.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-destination-gdrive.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-destination-onedrive.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-offsite.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-cloud-restore.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-offsite-ajax.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-offsite-admin.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-support.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-console.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-pins.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-safety.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-impact.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-privacy.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-foreign.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-db-schedule.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-health.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-protect-ajax.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-protect-admin.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-transfer.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-updraft.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-browse.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-tools-ajax.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-tools-admin.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-retention.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-brain.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-doctor.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-assistant.php';
require_once DADSFAM_BACKUPS_PATH . 'includes/class-dfb-autopilot.php';

/**
 * Default settings.
 *
 * @return array
 */
function dadsfam_backups_default_settings() {
	return array(
		'components'          => array(
			'database' => 1,
			'plugins'  => 1,
			'themes'   => 1,
			'uploads'  => 1,
			'content'  => 1, // Other wp-content (mu-plugins, languages, dropins, custom dirs).
			'core'     => 0, // WordPress core + root files (wp-admin, wp-includes) — off by default.
		),
		'schedule_enabled'    => 0,
		'schedule_freq'       => 'weekly', // daily | weekly | monthly.
		'schedule_time'       => '03:00',  // 24h HH:MM in site timezone.
		'retention'           => 5,        // keep last N backups (0 = unlimited).
		'exclusions'          => "node_modules\n.git\n*.log\ncache\nwp-content/cache", // one pattern per line.
		'email_enabled'       => 0,
		'email_to'            => get_option( 'admin_email' ),
		'email_on'            => 'fail', // all | fail.
		'email_download_link' => 1,      // include a secure download link in success emails.
		'dl_link_hours'       => 24,       // link lifetime in hours.
		'dl_link_single_use'  => 0,       // consume the link after one full download.
		'tick_seconds'        => 15,      // max seconds of work per AJAX tick.
		'tick_files'          => 250,     // max files added per tick.
		'tick_bytes'          => 26214400, // ~25MB per tick.
		'db_batch'            => 200,     // rows per DB read batch.
		// 1.14.0.
		'schedule_db_enabled' => 0,       // extra database-only backups on their own schedule.
		'schedule_db_freq'    => 'daily',   // daily | weekly.
		'schedule_db_time'    => '12:00',   // 24h HH:MM in site timezone.
		'admin_bar'           => 1,         // status dot in the admin bar (upgrades start with it off).
		'email_weekly'        => 0,         // weekly "all good / needs attention" email.
		// 2.0.0.
		'perf_mode'           => 'auto',    // auto | gentle | custom — how hard a backup works the server.
		'engine_classic'      => 0,         // 1 = build archives with ZipArchive instead of the append-only writer.
	);
}

/**
 * Get merged settings.
 *
 * @return array
 */
function dadsfam_backups_get_settings() {
	$saved = get_option( DADSFAM_BACKUPS_OPT_SETTINGS, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, dadsfam_backups_default_settings() );
}


/**
 * Default off-site settings.
 *
 * Google Drive and OneDrive ship with this plugin. An add-on may add further
 * destinations and off-site encryption through the filters below; the keys are
 * declared here so the code path is safe when nothing does.
 *
 * @return array
 */
function dadsfam_backups_offsite_defaults() {
	$cloud = array(
		'enabled'       => 0,
		'refresh_token' => '',
		'folder'        => 'DadsFam Backups',
		'broker'        => '', // Empty = the DadsFam connection service.
		'client_id'     => '', // Optional: connect with your own app instead.
		'client_secret' => '',
		'retention'     => 0,
	);

	return array(
		'destinations'              => array(
			'gdrive'   => $cloud,
			'onedrive' => $cloud,
		),
		'encryption'                => array(
			'enabled'    => 0,
			'passphrase' => '',
		),
		'delete_local_after_upload' => 0,
	);
}

/**
 * Merged off-site settings.
 *
 * @return array
 */
function dadsfam_backups_offsite_settings() {
	$saved = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	$defaults = dadsfam_backups_offsite_defaults();
	$out      = wp_parse_args( $saved, $defaults );

	// Deep-merge each destination so newly added keys always exist.
	foreach ( $defaults['destinations'] as $k => $def ) {
		$saved_dest                = isset( $saved['destinations'][ $k ] ) && is_array( $saved['destinations'][ $k ] ) ? $saved['destinations'][ $k ] : array();
		$out['destinations'][ $k ] = wp_parse_args( $saved_dest, $def );
	}
	$out['encryption'] = wp_parse_args( isset( $saved['encryption'] ) && is_array( $saved['encryption'] ) ? $saved['encryption'] : array(), $defaults['encryption'] );

	/**
	 * The full off-site configuration.
	 *
	 * An add-on that supplies extra destinations adds them under
	 * ['destinations'] here, keeping its own settings wherever it likes.
	 *
	 * @param array $out Settings.
	 */
	return (array) apply_filters( 'dadsfam_backups_offsite_settings', $out );
}

/**
 * Save the off-site settings this plugin owns.
 *
 * @param array $settings Full settings array.
 * @return void
 */
function dadsfam_backups_offsite_save( array $settings ) {
	update_option( DADSFAM_BACKUPS_OPT_OFFSITE, $settings, false );
}

/**
 * Save a change to one off-site destination, whoever owns it.
 *
 * Reading the off-site configuration already works for every destination,
 * including the ones an add-on contributes, because they are merged in on the
 * `dadsfam_backups_offsite_settings` filter. Writing had no equivalent: this
 * plugin could only ever save the destinations it stores itself, so a change to
 * an add-on's destination had nowhere to go.
 *
 * This is the missing half. An add-on claims its own keys on the filter below,
 * writes them wherever it keeps them, and returns true to say it has dealt with
 * it. Anything unclaimed is a destination this plugin owns, and is written here.
 *
 * Only settings are ever written this way. Credentials and tokens are set up by
 * the person connecting the destination and are never accepted here.
 *
 * @param string $key     Destination key (gdrive, onedrive, or one added by an add-on).
 * @param array  $changes Field => value pairs to merge into that destination.
 * @return bool True if the change was saved.
 */
function dadsfam_backups_offsite_save_destination( $key, array $changes ) {
	$key = (string) $key;
	if ( '' === $key || empty( $changes ) ) {
		return false;
	}

	/**
	 * Let whoever owns this destination save the change itself.
	 *
	 * Return true to claim it. Returning false (the default) leaves it to the
	 * free plugin, which owns Google Drive and OneDrive.
	 *
	 * @param bool   $handled Whether an add-on has saved this itself.
	 * @param string $key     Destination key.
	 * @param array  $changes Field => value pairs.
	 */
	if ( true === apply_filters( 'dadsfam_backups_offsite_save_destination', false, $key, $changes ) ) {
		return true;
	}

	$settings = get_option( DADSFAM_BACKUPS_OPT_OFFSITE, array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}
	if ( ! isset( $settings['destinations'] ) || ! is_array( $settings['destinations'] ) ) {
		$settings['destinations'] = array();
	}

	$defaults = dadsfam_backups_offsite_defaults();
	if ( ! isset( $defaults['destinations'][ $key ] ) ) {
		return false; // Not ours, and nobody claimed it.
	}

	$current = isset( $settings['destinations'][ $key ] ) && is_array( $settings['destinations'][ $key ] )
		? $settings['destinations'][ $key ]
		: array();

	$settings['destinations'][ $key ] = array_merge( $defaults['destinations'][ $key ], $current, $changes );

	dadsfam_backups_offsite_save( $settings );

	/**
	 * Fires after one destination's settings change.
	 *
	 * @param string $key     Destination key.
	 * @param array  $changes What changed.
	 */
	do_action( 'dadsfam_backups_offsite_destination_saved', $key, $changes );

	return true;
}

/**
 * Whether this plugin should run off-site storage itself.
 *
 * An older Pro add-on carries its own copy of the off-site engine. Running
 * both would upload everything twice, so this plugin stands aside until Pro
 * is updated.
 *
 * @return bool
 */
function dadsfam_backups_offsite_active() {
	if ( defined( 'DFBP_VERSION' ) && version_compare( DFBP_VERSION, DADSFAM_BACKUPS_PRO_HANDOVER, '<' ) ) {
		return false;
	}
	return true;
}

/**
 * Tell the owner why the off-site screens are quiet.
 */
function dadsfam_backups_notice_old_pro() {
	if ( ! current_user_can( 'activate_plugins' ) || dadsfam_backups_offsite_active() ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>' . esc_html__(
		'DadsFam Backups now handles off-site storage itself, including Google Drive and OneDrive. Your installed DadsFam Backups Pro is an older version that still does this too, so off-site storage is being left to Pro for now. Update Pro to switch over — nothing is lost in the meantime and your connections stay exactly as they are.',
		'dadsfam-backups'
	) . '</p></div>';
}
add_action( 'admin_notices', 'dadsfam_backups_notice_old_pro' );

/**
 * Boot the plugin.
 */
function dadsfam_backups_boot() {
	DadsFam_Backups_Scheduler::instance();

	// While a restore is replacing the site, its scheduled tasks wait (1.15.7).
	DadsFam_Backups_Restore::hooks();

	// Runs once after updating from a pre-1.8.0 install, and must come after
	// the scheduler above so the rebuilt schedule can use its cron intervals.
	DadsFam_Backups_Upgrade::maybe_upgrade();

	DadsFam_Backups_Ajax::instance();
	DadsFam_Backups_REST::instance();

	// Expose the plugin to the WordPress Abilities API so AI assistants
	// connected through an MCP plugin (e.g. WPVibe) can operate it. No-op on
	// WordPress versions without the Abilities API.
	DadsFam_Backups_Abilities::init();
	DadsFam_Backups_History::instance();
	DadsFam_Backups_Download::instance();

	// 1.14.0: safety copies + undo, the extra database schedule, Site Health,
	// the admin bar status and the weekly report.
	DadsFam_Backups_Safety::hooks();
	DadsFam_Backups_DB_Schedule::hooks();
	DadsFam_Backups_Health::hooks();
	DadsFam_Backups_Autopilot::hooks();
	DadsFam_Backups_Protect_Ajax::hooks();

	// 1.15.0: move a site by link, convert UpdraftPlus backups, browse and put back files.
	DadsFam_Backups_Tools_Ajax::hooks();

	// 1.15.1: one retention planner for local and off-site copies.
	DadsFam_Backups_Retention::hooks();

	// Off-site storage: Google Drive and OneDrive, plus anything an add-on
	// registers. Left alone while an older Pro is running its own copy.
	if ( dadsfam_backups_offsite_active() ) {
		DadsFam_Backups_Offsite::instance();
		DadsFam_Backups_Cloud_Restore::instance()->hooks();
		if ( ! wp_next_scheduled( DADSFAM_BACKUPS_CRON_WATCHDOG ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', DADSFAM_BACKUPS_CRON_WATCHDOG );
		}
	}

	if ( is_admin() ) {
		DadsFam_Backups_Status::init();
		DadsFam_Backups_Admin::instance();
		DadsFam_Backups_Offsite_Admin::instance();
		DadsFam_Backups_Support::instance();
		DadsFam_Backups_Console::instance();
		DadsFam_Backups_Protect_Admin::hooks();
		DadsFam_Backups_Tools_Admin::hooks();
	}

	/**
	 * Fires after DadsFam Backups (free) has loaded.
	 * The Pro add-on hooks here to extend the engine, storage, and admin UI.
	 */
	do_action( 'dadsfam_backups_loaded' );
}
add_action( 'plugins_loaded', 'dadsfam_backups_boot' );

/**
 * Is anything going on that a page view might need to move along — a backup
 * being made, or one waiting to go off-site?
 *
 * Until 2.0.0 every page view on the site asked the database that question
 * four times (seven with the Pro add-on). The answer is now kept in one small
 * setting that WordPress loads with every page anyway, so a site with nothing
 * going on does not ask at all. A site that has never recorded the answer
 * counts as busy, which is simply how it always behaved.
 *
 * @since 2.0.0
 *
 * @return bool
 */
function dadsfam_backups_live() {
	return '0' !== (string) get_option( DADSFAM_BACKUPS_OPT_LIVE, '1' );
}

/**
 * Record that there is work in hand. Called straight after a backup's record
 * or an upload-queue entry has been written.
 *
 * Always writes a new value, read back past anything this request remembers:
 * that is what lets dadsfam_backups_settle() tell "nothing has happened since
 * I looked" from "something has just started".
 *
 * @since 2.0.0
 */
function dadsfam_backups_wake() {
	if ( class_exists( 'DadsFam_Backups_Mutex' ) ) {
		DadsFam_Backups_Mutex::forget( DADSFAM_BACKUPS_OPT_LIVE );
	}
	update_option( DADSFAM_BACKUPS_OPT_LIVE, sprintf( '%.6F', microtime( true ) ), true );
}

/**
 * Record that there is nothing in hand — but only if that is what the
 * database says right now, and only if nothing has been started since this
 * request first looked.
 *
 * @since 2.0.0
 */
function dadsfam_backups_settle() {
	global $wpdb;
	if ( ! class_exists( 'DadsFam_Backups_Mutex' ) ) {
		return;
	}
	$seen = get_option( DADSFAM_BACKUPS_OPT_LIVE, null );
	if ( '0' === $seen ) {
		return;
	}

	// An unfinished backup, however long ago it last moved, is work in hand.
	$job = DadsFam_Backups_Mutex::fresh_option( DADSFAM_BACKUPS_OPT_JOB, false );
	if ( is_array( $job ) && ! empty( $job['id'] ) && ! in_array( isset( $job['stage'] ) ? $job['stage'] : '', array( 'complete', 'error' ), true ) ) {
		return;
	}
	// So is a backup waiting to go off-site.
	$queue = DadsFam_Backups_Mutex::fresh_option( 'dadsfam_backups_offsite_queue', array() );
	if ( is_array( $queue ) && ! empty( $queue ) ) {
		return;
	}
	/**
	 * Filter whether something outside this plugin still needs page views to
	 * be watched (return true to keep the per-page checks switched on).
	 *
	 * @since 2.0.0
	 *
	 * @param bool $busy Default false.
	 */
	if ( apply_filters( 'dadsfam_backups_live_work', false ) ) {
		return;
	}

	// Written straight to the table so that it can be conditional: "set to
	// idle only if it still holds what I saw". A backup that started a moment
	// ago has changed the value, and is left alone.
	if ( null === $seen ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'yes')", DADSFAM_BACKUPS_OPT_LIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an insert that must not overwrite a value written a moment ago by another request; add_option() cannot promise that. The cache is brought into line just below.
	} else {
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = '0' WHERE option_name = %s AND option_value = %s", DADSFAM_BACKUPS_OPT_LIVE, (string) $seen ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-set, which update_option() cannot do. The cache is brought into line just below.
	}
	// Whatever the table holds now — idle, or the mark of something that
	// started in that instant — is what this site should remember.
	$now = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", DADSFAM_BACKUPS_OPT_LIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads back the row written above so the cache can be set to exactly that.
	DadsFam_Backups_Mutex::remember( DADSFAM_BACKUPS_OPT_LIVE, $now );
}

/**
 * Keep a running backup moving on ANY page view (front-end or admin), even
 * with the dashboard closed or the browser throttling background tabs — the
 * heartbeat notices a stalled job and advances it one tick. When nothing is
 * going on it costs nothing: no database query at all (2.0.0).
 */
function dadsfam_backups_heartbeat_shutdown() {
	if ( ! class_exists( 'DadsFam_Backups_Engine' ) ) {
		return;
	}
	// An ordinary page view takes the marker's word that nothing is going on.
	// A background request (cron, WP-CLI) always looks for real, and raises
	// the marker again if it ever finds a backup the marker had missed.
	$live = dadsfam_backups_live();
	if ( ! $live && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	$job = get_option( DADSFAM_BACKUPS_OPT_JOB, false );
	if ( is_array( $job ) && ! empty( $job['id'] ) ) {
		if ( ! $live && ! in_array( isset( $job['stage'] ) ? $job['stage'] : '', array( 'complete', 'error' ), true ) ) {
			dadsfam_backups_wake();
			$live = true;
		}
		DadsFam_Backups_Engine::instance()->heartbeat();
	}
	if ( $live ) {
		dadsfam_backups_settle();
	}
}
add_action( 'shutdown', 'dadsfam_backups_heartbeat_shutdown', 99 );

// ---------------------------------------------------------------------------
// Activation / Deactivation.
// ---------------------------------------------------------------------------
register_activation_hook( __FILE__, 'dadsfam_backups_activate' );
register_deactivation_hook( __FILE__, 'dadsfam_backups_deactivate' );

/**
 * Activation: create secure backup directory and seed settings.
 */
function dadsfam_backups_activate() {
	// Someone reactivating after an update from a pre-1.8.0 version still has
	// their settings under the old keys — bring them across before deciding
	// whether this is a fresh install.
	DadsFam_Backups_Upgrade::maybe_upgrade();

	if ( false === get_option( DADSFAM_BACKUPS_OPT_SETTINGS ) ) {
		add_option( DADSFAM_BACKUPS_OPT_SETTINGS, dadsfam_backups_default_settings() );
	}
	DadsFam_Backups_Filesystem::instance()->ensure_backup_dir();
	DadsFam_Backups_Scheduler::instance()->reschedule();

	if ( false === get_option( DADSFAM_BACKUPS_OPT_OFFSITE ) ) {
		add_option( DADSFAM_BACKUPS_OPT_OFFSITE, dadsfam_backups_offsite_defaults(), '', false );
	}
	if ( ! wp_next_scheduled( DADSFAM_BACKUPS_CRON_WATCHDOG ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', DADSFAM_BACKUPS_CRON_WATCHDOG );
	}
}

/**
 * Deactivation: clear scheduled events.
 */
function dadsfam_backups_deactivate() {
	DadsFam_Backups_Scheduler::instance()->clear_schedule();
	wp_clear_scheduled_hook( DADSFAM_BACKUPS_CRON_WATCHDOG );
	wp_clear_scheduled_hook( DADSFAM_BACKUPS_CRON_OFFSITE );
	wp_clear_scheduled_hook( 'dadsfam_backups_cloud_pull_tick' );
	wp_clear_scheduled_hook( 'dadsfam_backups_autopilot_retry' );
}

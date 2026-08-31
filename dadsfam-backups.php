<?php
/**
 * Plugin Name:       DadsFam Backups
 * Plugin URI:        https://dadsfam.co.za/plugins/dadsfam-backups/
 * Description:       Reliable, resumable backups for your WordPress site — full database + files, scheduled or on-demand, with one-click restore. The honest freemium backup plugin.
 * Version:           1.7.0
 * Requires at least: 5.6
 * Requires PHP:      7.2
 * Author:            DadsFam
 * Author URI:        https://dadsfam.co.za/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dadsfam-backups
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// ---------------------------------------------------------------------------
// Constants.
// ---------------------------------------------------------------------------
define( 'DFB_VERSION', '1.7.0' );
define( 'DFB_FILE', __FILE__ );
define( 'DFB_PATH', plugin_dir_path( __FILE__ ) );
define( 'DFB_URL', plugin_dir_url( __FILE__ ) );
define( 'DFB_BASENAME', plugin_basename( __FILE__ ) );
define( 'DFB_SLUG', 'dadsfam-backups' );

// Option keys.
define( 'DFB_OPT_SETTINGS', 'dfb_settings' );
define( 'DFB_OPT_JOB', 'dfb_active_job' );
define( 'DFB_OPT_INDEX', 'dfb_backups_index' );
define( 'DFB_OPT_DLTOKENS', 'dfb_dl_tokens' );

// ---------------------------------------------------------------------------
// Includes.
// ---------------------------------------------------------------------------
require_once DFB_PATH . 'includes/class-dfb-logger.php';
require_once DFB_PATH . 'includes/class-dfb-filesystem.php';
require_once DFB_PATH . 'includes/class-dfb-database.php';
require_once DFB_PATH . 'includes/class-dfb-archiver.php';
require_once DFB_PATH . 'includes/class-dfb-import.php';
require_once DFB_PATH . 'includes/class-dfb-engine.php';
require_once DFB_PATH . 'includes/class-dfb-restore.php';
require_once DFB_PATH . 'includes/class-dfb-scheduler.php';
require_once DFB_PATH . 'includes/class-dfb-notifications.php';
require_once DFB_PATH . 'includes/class-dfb-download.php';
require_once DFB_PATH . 'includes/class-dfb-cli.php';
require_once DFB_PATH . 'includes/class-dfb-ajax.php';
require_once DFB_PATH . 'includes/class-dfb-rest.php';
require_once DFB_PATH . 'includes/class-dfb-history.php';
require_once DFB_PATH . 'includes/class-dfb-operations.php';
require_once DFB_PATH . 'includes/class-dfb-abilities.php';
require_once DFB_PATH . 'includes/class-dfb-admin.php';

/**
 * Default settings.
 *
 * @return array
 */
function dfb_default_settings() {
	return array(
		'components'        => array(
			'database' => 1,
			'plugins'  => 1,
			'themes'   => 1,
			'uploads'  => 1,
			'content'  => 1, // Other wp-content (mu-plugins, languages, dropins, custom dirs).
			'core'     => 0, // WordPress core + root files (wp-admin, wp-includes) — off by default.
		),
		'schedule_enabled'  => 0,
		'schedule_freq'     => 'weekly', // daily | weekly | monthly.
		'schedule_time'     => '03:00',  // 24h HH:MM in site timezone.
		'retention'         => 5,        // keep last N backups (0 = unlimited).
		'exclusions'        => "node_modules\n.git\n*.log\ncache\nwp-content/cache", // one pattern per line.
		'email_enabled'     => 0,
		'email_to'          => get_option( 'admin_email' ),
		'email_on'          => 'fail', // all | fail.
		'email_download_link' => 1,      // include a secure download link in success emails.
		'dl_link_hours'     => 24,       // link lifetime in hours.
		'dl_link_single_use' => 0,       // consume the link after one full download.
		'tick_seconds'      => 15,      // max seconds of work per AJAX tick.
		'tick_files'        => 250,     // max files added per tick.
		'tick_bytes'        => 26214400, // ~25MB per tick.
		'db_batch'          => 200,     // rows per DB read batch.
	);
}

/**
 * Get merged settings.
 *
 * @return array
 */
function dfb_get_settings() {
	$saved = get_option( DFB_OPT_SETTINGS, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, dfb_default_settings() );
}

/**
 * Boot the plugin.
 */
function dfb_boot() {
	DFB_Scheduler::instance();
	DFB_Ajax::instance();
	DFB_REST::instance();

	// Expose the plugin to the WordPress Abilities API so AI assistants
	// connected through an MCP plugin (e.g. WPVibe) can operate it. No-op on
	// WordPress versions without the Abilities API.
	DFB_Abilities::init();
	DFB_History::instance();
	DFB_Download::instance();
	if ( is_admin() ) {
		DFB_Admin::instance();
	}

	/**
	 * Fires after DadsFam Backups (free) has loaded.
	 * The Pro add-on hooks here to extend the engine, storage, and admin UI.
	 */
	do_action( 'dfb_loaded' );
}
add_action( 'plugins_loaded', 'dfb_boot' );

/**
 * Keep a running backup moving on ANY page view (front-end or admin), even
 * with the dashboard closed or the browser throttling background tabs — the
 * heartbeat notices a stalled job and advances it one tick. Cheap when idle:
 * a single cached get_option.
 */
function dfb_heartbeat_shutdown() {
	if ( ! class_exists( 'DFB_Engine' ) ) {
		return;
	}
	$job = get_option( DFB_OPT_JOB, false );
	if ( is_array( $job ) && ! empty( $job['id'] ) ) {
		DFB_Engine::instance()->heartbeat();
	}
}
add_action( 'shutdown', 'dfb_heartbeat_shutdown', 99 );

// ---------------------------------------------------------------------------
// Activation / Deactivation.
// ---------------------------------------------------------------------------
register_activation_hook( __FILE__, 'dfb_activate' );
register_deactivation_hook( __FILE__, 'dfb_deactivate' );

/**
 * Activation: create secure backup directory and seed settings.
 */
function dfb_activate() {
	if ( false === get_option( DFB_OPT_SETTINGS ) ) {
		add_option( DFB_OPT_SETTINGS, dfb_default_settings() );
	}
	DFB_Filesystem::instance()->ensure_backup_dir();
	DFB_Scheduler::instance()->reschedule();
}

/**
 * Deactivation: clear scheduled events.
 */
function dfb_deactivate() {
	DFB_Scheduler::instance()->clear_schedule();
}

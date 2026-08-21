<?php
/**
 * Location helper.
 *
 * Every directory this plugin reads or writes is resolved here, through the
 * WordPress API wherever an API exists:
 *
 *   - this plugin's own folder ....... plugin_dir_path() / plugin_dir_url()
 *   - the uploads folder ............. wp_get_upload_dir()
 *   - the themes folder .............. get_theme_root()
 *
 * A backup plugin also has to read the WordPress installation root and the
 * wp-content and plugins folders, because "back up my whole site" means
 * exactly those directories. WordPress does not expose functions for those
 * three locations — the documented way to reference them is the core
 * constants — so they are read here, once, and every other file in the plugin
 * asks this class instead of hardcoding anything.
 *
 * All values come back normalised with wp_normalize_path() and a trailing
 * slash, so path comparisons behave the same on Windows as on Linux.
 *
 * @package DadsFam_Backups
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DadsFam_Backups_Paths {

	/**
	 * The WordPress installation root (where wp-load.php lives).
	 *
	 * Used as the base that archived paths are stored relative to, so a
	 * backup can be restored onto a site living at a different absolute path.
	 *
	 * @return string Normalised, trailing slash.
	 */
	public static function site_root() {
		return self::normalize( ABSPATH );
	}

	/**
	 * The wp-content directory.
	 *
	 * @return string Normalised, trailing slash.
	 */
	public static function content_dir() {
		if ( defined( 'WP_CONTENT_DIR' ) && WP_CONTENT_DIR ) {
			return self::normalize( WP_CONTENT_DIR );
		}
		return self::normalize( self::site_root() . 'wp-content' );
	}

	/**
	 * The plugins directory (all plugins, not just this one).
	 *
	 * @return string Normalised, trailing slash.
	 */
	public static function plugins_dir() {
		if ( defined( 'WP_PLUGIN_DIR' ) && WP_PLUGIN_DIR ) {
			return self::normalize( WP_PLUGIN_DIR );
		}
		return self::normalize( self::content_dir() . 'plugins' );
	}

	/**
	 * The themes directory.
	 *
	 * @return string Normalised, trailing slash.
	 */
	public static function themes_dir() {
		return self::normalize( get_theme_root() );
	}

	/**
	 * The uploads directory.
	 *
	 * @return string Normalised, trailing slash.
	 */
	public static function uploads_dir() {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['basedir'] ) ) {
			return self::normalize( $uploads['basedir'] );
		}
		return self::normalize( self::content_dir() . 'uploads' );
	}

	/**
	 * This plugin's own directory.
	 *
	 * @return string Normalised, trailing slash.
	 */
	public static function plugin_dir() {
		return self::normalize( plugin_dir_path( DADSFAM_BACKUPS_FILE ) );
	}

	/**
	 * Make a path comparable: forward slashes, one trailing slash.
	 *
	 * @param string $path Any path.
	 * @return string
	 */
	public static function normalize( $path ) {
		return trailingslashit( wp_normalize_path( (string) $path ) );
	}

	/**
	 * Express an absolute path relative to the WordPress root.
	 *
	 * Falls back to the directory's own name when it lives outside the root
	 * (a themes or uploads folder moved elsewhere on disk), so the archive
	 * still gets a sensible entry instead of an absolute path.
	 *
	 * @param string $abs Absolute path.
	 * @return string Relative path, no leading or trailing slash.
	 */
	public static function relative_to_root( $abs ) {
		$root = self::site_root();
		$abs  = self::normalize( $abs );
		if ( 0 === strpos( $abs, $root ) ) {
			return trim( substr( $abs, strlen( $root ) ), '/' );
		}
		return trim( basename( untrailingslashit( $abs ) ), '/' );
	}
}

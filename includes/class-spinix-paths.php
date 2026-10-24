<?php
/**
 * Where things are on this server.
 *
 * Spinix backs up and restores the whole WordPress installation, so it needs the
 * real location of the WordPress folder, wp-content, plugins, must-use plugins,
 * themes and uploads, including sites that moved any of these folders with the
 * documented wp-config.php constants. Every location is resolved here, at runtime,
 * and the rest of the plugin only calls these methods (no hard-coded paths).
 *
 * WordPress has no functions that return the folder paths of the WordPress
 * installation, wp-content or plugins, so those three use the core constants that
 * hold them (and that follow custom locations). Everything else uses the
 * WordPress API: get_theme_root(), wp_upload_dir() and WPMU_PLUGIN_DIR.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Paths {

	/**
	 * WordPress installation folder (contains wp-admin, wp-includes, wp-load.php).
	 *
	 * @return string Normalized path without trailing slash.
	 */
	public static function root() {
		return Spinix_Env::norm( ABSPATH );
	}

	/**
	 * Content folder (wp-content, or a custom location).
	 *
	 * @return string
	 */
	public static function content() {
		return Spinix_Env::norm( WP_CONTENT_DIR );
	}

	/**
	 * Folder that contains all plugins.
	 *
	 * @return string
	 */
	public static function plugins() {
		return Spinix_Env::norm( WP_PLUGIN_DIR );
	}

	/**
	 * Folder of one plugin, or a plugin's main file.
	 *
	 * @param string $rel Plugin folder or file relative to the plugins folder (e.g. "akismet" or "hello.php").
	 * @return string
	 */
	public static function plugin( $rel ) {
		return Spinix_Env::norm( self::plugins() . '/' . ltrim( (string) $rel, '/' ) );
	}

	/**
	 * Must-use plugins folder.
	 *
	 * @return string
	 */
	public static function mu_plugins() {
		return Spinix_Env::norm( WPMU_PLUGIN_DIR );
	}

	/**
	 * Themes folder.
	 *
	 * @return string
	 */
	public static function themes() {
		return Spinix_Env::norm( get_theme_root() );
	}

	/**
	 * Uploads folder of the current site.
	 *
	 * @return string
	 */
	public static function uploads() {
		$up = wp_upload_dir( null, false );
		return Spinix_Env::norm( $up['basedir'] );
	}
}

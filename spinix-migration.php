<?php
/**
 * Plugin Name:       Spinix Migration & Backup
 * Description:       Fast, safe backup, migration and restore for WordPress. One-file .spinix backups, automatic domain change, safe atomic restore with undo, database dumps and plugin/theme/file ZIP downloads.
 * Version:           1.0.1
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Spinix Technologies Ltd
 * Author URI:        https://spinixtechnologies.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       spinix-migration
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Two copies of the plugin active at once (e.g. restored from an older backup in a differently named folder).
if ( defined( 'SPINIX_VERSION' ) ) {
	return;
}

define( 'SPINIX_VERSION', '1.0.1' );
define( 'SPINIX_FILE', __FILE__ );
define( 'SPINIX_DIR', plugin_dir_path( __FILE__ ) );
define( 'SPINIX_URL', plugin_dir_url( __FILE__ ) );
define( 'SPINIX_BASENAME', plugin_basename( __FILE__ ) );
define( 'SPINIX_MIN_PHP', '7.4' );

if ( version_compare( PHP_VERSION, SPINIX_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p><strong>Spinix Migration &amp; Backup</strong> needs PHP 7.4 or newer. This server runs PHP ' . esc_html( PHP_VERSION ) . '. Ask your hosting provider to upgrade PHP (it is usually a one-click change in your hosting control panel).</p></div>';
		}
	);
	return;
}

require_once SPINIX_DIR . 'includes/loader.php';

register_activation_hook( __FILE__, array( 'Spinix_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Spinix_Plugin', 'deactivate' ) );

Spinix_Plugin::instance();

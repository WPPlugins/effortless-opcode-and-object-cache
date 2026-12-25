<?php
/**
 * Plugin Name: EffortLess Opcode and Object Cache
 * Description: Shows whether PHP OPcache and a persistent object cache are active, can switch OPcache off through .user.ini where the host allows it, and installs an object cache drop-in for Redis, Memcached, APCu or files.
 * Version: 1.0.13
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: domclic
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Donate link: https://id7.dev/donate/
 * Text Domain: effortless-opcode-and-object-cache
 * Domain Path: /languages
 * Network: true
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ELOOC_VERSION', '1.0.13' );
define( 'ELOOC_FILE', __FILE__ );
define( 'ELOOC_DIR', __DIR__ . '/' );

add_action( 'init', 'elooc_load_bundled_translations', 1 );
/**
 * Load the bundled translation on WordPress before 6.8 when no language pack exists.
 *
 * From WordPress 6.8, core registers the "Domain Path" folder itself and uses the bundled
 * .mo file when there is no language pack, so this does nothing there. An installed
 * language pack always takes priority.
 *
 * @return void
 */
function elooc_load_bundled_translations() {
	if ( version_compare( get_bloginfo( 'version' ), '6.8', '>=' ) ) {
		return;
	}
	$domain = 'effortless-opcode-and-object-cache';
	$locale = determine_locale();
	if ( 'en_US' === $locale ) {
		return;
	}
	$pack = WP_LANG_DIR . '/plugins/' . $domain . '-' . $locale;
	if ( file_exists( $pack . '.mo' ) || file_exists( $pack . '.l10n.php' ) ) {
		return;
	}
	$bundled = ELOOC_DIR . 'languages/' . $domain . '-' . $locale . '.mo';
	if ( file_exists( $bundled ) ) {
		load_textdomain( $domain, $bundled );
	}
}

require_once ELOOC_DIR . 'includes/class-elooc-donate-notice.php';
require_once ELOOC_DIR . 'includes/class-elooc-config.php';
require_once ELOOC_DIR . 'includes/class-elooc-status.php';
require_once ELOOC_DIR . 'includes/class-elooc-tester.php';
require_once ELOOC_DIR . 'includes/class-elooc-filesystem.php';
require_once ELOOC_DIR . 'includes/class-elooc-dropin.php';
require_once ELOOC_DIR . 'includes/class-elooc-user-ini.php';
require_once ELOOC_DIR . 'includes/class-elooc-admin.php';

register_deactivation_hook( __FILE__, array( 'ELOOC_Dropin', 'on_deactivate' ) );

ELOOC_Admin::init();
add_action( 'admin_init', array( 'ELOOC_Dropin', 'sync' ) );

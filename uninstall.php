<?php
/**
 * Removes the plugin's stored data and the files it created.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'ELOOC_DIR' ) ) {
	define( 'ELOOC_DIR', __DIR__ . '/' );
}
if ( ! defined( 'ELOOC_VERSION' ) ) {
	define( 'ELOOC_VERSION', '0' );
}

require_once ELOOC_DIR . 'includes/class-elooc-config.php';
require_once ELOOC_DIR . 'includes/class-elooc-filesystem.php';
require_once ELOOC_DIR . 'includes/class-elooc-dropin.php';
require_once ELOOC_DIR . 'includes/class-elooc-user-ini.php';

// A drop-in still in place belongs to this plugin only when it carries our marker; this also deletes the cache folder.
ELOOC_Dropin::remove();
ELOOC_User_Ini::remove();

delete_metadata( 'user', 0, 'elooc_flash', '', true );
ELOOC_Config::delete();
if ( is_multisite() ) {
	delete_site_option( 'elooc_settings' );
}

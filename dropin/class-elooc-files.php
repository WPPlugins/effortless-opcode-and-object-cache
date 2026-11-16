<?php
/**
 * File operations of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * File operations of the file backend and of the marker files, through the WordPress filesystem class.
 *
 * Uses WP_Filesystem_Direct on its own: the drop-in loads before WP_Filesystem() can run, and a cache
 * must never ask for credentials.
 */
final class ELOOC_Files {

	/**
	 * Filesystem object.
	 *
	 * @var WP_Filesystem_Direct|null
	 */
	private static $fs = null;

	/**
	 * The filesystem object.
	 *
	 * @return WP_Filesystem_Direct
	 */
	private static function fs() {
		if ( null === self::$fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			self::$fs = new WP_Filesystem_Direct( null );
		}
		return self::$fs;
	}

	/**
	 * Contents of a file.
	 *
	 * @param string $path Path.
	 * @return string|false False when the file cannot be read.
	 */
	public static function read( $path ) {
		return self::fs()->get_contents( $path );
	}

	/**
	 * Write a file readable by the owner only.
	 *
	 * @param string $path Path.
	 * @param string $data Contents.
	 * @return bool
	 */
	public static function write( $path, $data ) {
		return (bool) self::fs()->put_contents( $path, $data, 0600 );
	}

	/**
	 * Create a folder and its parents, readable by the owner only.
	 *
	 * @param string $path Folder.
	 * @return bool
	 */
	public static function make_dir( $path ) {
		$path = rtrim( $path, '/\\' );
		if ( '' === $path ) {
			return false;
		}
		if ( is_dir( $path ) ) {
			return true;
		}
		if ( ! self::make_dir( dirname( $path ) ) ) {
			return false;
		}
		return self::fs()->mkdir( $path, 0700 ) || is_dir( $path );
	}

	/**
	 * Delete a file.
	 *
	 * @param string $path Path.
	 * @return bool Whether the file existed.
	 */
	public static function delete( $path ) {
		return (bool) self::fs()->delete( $path, false, 'f' );
	}

	/**
	 * Delete an empty folder.
	 *
	 * @param string $path Folder.
	 * @return bool
	 */
	public static function remove_dir( $path ) {
		return (bool) self::fs()->rmdir( $path );
	}

	/**
	 * Move a file or folder, replacing the target.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @return bool
	 */
	public static function move( $from, $to ) {
		return (bool) self::fs()->move( $from, $to, true );
	}

	/**
	 * Set the modification time of a file, creating it when missing.
	 *
	 * @param string $path Path.
	 * @param int    $time Time, 0 for now.
	 * @return bool
	 */
	public static function touch( $path, $time = 0 ) {
		return (bool) self::fs()->touch( $path, $time );
	}

	/**
	 * Whether a folder can be written to.
	 *
	 * @param string $path Folder.
	 * @return bool
	 */
	public static function writable( $path ) {
		return (bool) self::fs()->is_writable( $path );
	}
}

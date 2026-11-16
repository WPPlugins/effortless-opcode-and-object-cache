<?php
/**
 * WP_Filesystem access.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Small wrapper around the WordPress filesystem API, using the direct method only.
 */
final class ELOOC_Filesystem {

	/**
	 * The filesystem object, or null when direct access is unavailable.
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private static function fs() {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem || ! is_object( $wp_filesystem ) ) {
			// Direct access only: no credentials form is shown.
			add_filter( 'filesystem_method', array( __CLASS__, 'force_direct' ) );
			WP_Filesystem();
			remove_filter( 'filesystem_method', array( __CLASS__, 'force_direct' ) );
		}
		return $wp_filesystem && is_object( $wp_filesystem ) ? $wp_filesystem : null;
	}

	/**
	 * Filter callback: use the direct method.
	 *
	 * @return string
	 */
	public static function force_direct(): string {
		return 'direct';
	}

	/**
	 * Whether a file exists.
	 *
	 * @param string $path File.
	 * @return bool
	 */
	public static function exists( string $path ): bool {
		// Plain PHP: WP_Filesystem would first create and delete a test file in wp-content on every call.
		return file_exists( $path );
	}

	/**
	 * File contents, empty when missing.
	 *
	 * @param string $path File.
	 * @return string
	 */
	public static function read( string $path ): string {
		$fs = self::fs();
		if ( ! $fs || ! $fs->exists( $path ) ) {
			return '';
		}
		$content = $fs->get_contents( $path );
		return is_string( $content ) ? $content : '';
	}

	/**
	 * Write a file.
	 *
	 * @param string   $path    File.
	 * @param string   $content Contents.
	 * @param int|null $mode    File mode, null for the WordPress default.
	 * @return bool
	 */
	public static function write( string $path, string $content, ?int $mode = null ): bool {
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		$is_php = '.php' === substr( $path, -4 );
		if ( $is_php && ! self::is_valid_php( $content ) ) {
			return false;
		}

		// Write beside the target, then move it over: the file is complete before it takes its name, so a
		// request that loads it at the same moment sees a whole file or none, never half of one.
		$temp = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( ! $fs->put_contents( $temp, $content, $mode ?? FS_CHMOD_FILE ) ) {
			$fs->delete( $temp );
			return false;
		}
		if ( ! $fs->move( $temp, $path, true ) ) {
			$fs->delete( $temp );
			return false;
		}
		if ( $is_php && ELOOC_Status::opcache_api_allowed() ) {
			opcache_invalidate( $path, true );
		}
		return true;
	}

	/**
	 * Whether PHP source parses.
	 *
	 * @param string $source PHP source.
	 * @return bool
	 */
	private static function is_valid_php( string $source ): bool {
		try {
			token_get_all( $source, TOKEN_PARSE );
			return true;
		} catch ( ParseError $e ) {
			return false;
		}
	}

	/**
	 * Delete a folder and everything in it.
	 *
	 * @param string $path Folder.
	 * @return bool
	 */
	public static function delete_dir( string $path ): bool {
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		return ! $fs->exists( $path ) || $fs->delete( $path, true );
	}

	/**
	 * Delete a file.
	 *
	 * @param string $path File.
	 * @return bool
	 */
	public static function delete( string $path ): bool {
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		if ( ! $fs->exists( $path ) ) {
			return true;
		}
		$deleted = $fs->delete( $path );
		if ( $deleted && '.php' === substr( $path, -4 ) && ELOOC_Status::opcache_api_allowed() ) {
			opcache_invalidate( $path, true );
		}
		return (bool) $deleted;
	}
}

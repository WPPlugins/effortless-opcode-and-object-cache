<?php
/**
 * Managed block in .user.ini.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds or removes "opcache.enable=1" or "=0" in the site's .user.ini between marker lines.
 */
final class ELOOC_User_Ini {

	/**
	 * First marker line.
	 */
	private const BEGIN = '; BEGIN EffortLess Opcode and Object Cache';

	/**
	 * Last marker line.
	 */
	private const END = '; END EffortLess Opcode and Object Cache';

	/**
	 * Path of the file PHP reads, in the WordPress root folder.
	 *
	 * @return string
	 */
	public static function path(): string {
		$name = (string) ini_get( 'user_ini.filename' );
		return ABSPATH . ( '' === $name ? '.user.ini' : $name );
	}

	/**
	 * Whether this PHP reads per-folder ini files (CGI and FastCGI/FPM only).
	 *
	 * @return bool
	 */
	public static function supported(): bool {
		return '' !== (string) ini_get( 'user_ini.filename' ) && false !== strpos( PHP_SAPI, 'cgi' );
	}

	/**
	 * File contents without our block.
	 *
	 * @param string $content File contents.
	 * @return string
	 */
	private static function strip( string $content ): string {
		$pattern = '/\R?' . preg_quote( self::BEGIN, '/' ) . '.*?' . preg_quote( self::END, '/' ) . '\R?/s';
		return rtrim( (string) preg_replace( $pattern, "\n", $content ) );
	}

	/**
	 * Whether our block is in the file.
	 *
	 * @return bool
	 */
	public static function has_block(): bool {
		return false !== strpos( ELOOC_Filesystem::read( self::path() ), self::BEGIN );
	}

	/**
	 * The value our block sets: '1', '0', or null when there is no block.
	 *
	 * @return string|null
	 */
	public static function block_value(): ?string {
		// Only the lines between our markers count; the rest of the file belongs to the site, and may use CRLF.
		$pattern = '/' . preg_quote( self::BEGIN, '/' ) . '(.*?)' . preg_quote( self::END, '/' ) . '/s';
		if ( ! preg_match( $pattern, ELOOC_Filesystem::read( self::path() ), $block ) ) {
			return null;
		}
		return preg_match( '/^[ \t]*opcache\.enable[ \t]*=[ \t]*([01])[ \t]*\r?$/m', $block[1], $match ) ? $match[1] : null;
	}

	/**
	 * Add the block, keeping any other content.
	 *
	 * @param bool $enable True writes opcache.enable=1, false writes opcache.enable=0.
	 * @return true|WP_Error
	 */
	public static function add( bool $enable = true ) {
		if ( ! self::supported() ) {
			return new WP_Error( 'elooc_ini_unsupported', __( 'This PHP does not read .user.ini files (it needs to run as CGI or FastCGI/FPM).', 'effortless-opcode-and-object-cache' ) );
		}
		$existing = self::strip( ELOOC_Filesystem::read( self::path() ) );
		$content  = ( '' === $existing ? '' : $existing . "\n\n" ) . self::BEGIN . "\nopcache.enable=" . ( $enable ? '1' : '0' ) . "\n" . self::END . "\n";
		if ( ! ELOOC_Filesystem::write( self::path(), $content ) ) {
			return new WP_Error( 'elooc_ini_write', __( 'The .user.ini file could not be written. Check that PHP may write to the WordPress folder.', 'effortless-opcode-and-object-cache' ) );
		}
		return true;
	}

	/**
	 * Remove the block; delete the file if nothing else is left.
	 *
	 * @return true|WP_Error
	 */
	public static function remove() {
		if ( ! ELOOC_Filesystem::exists( self::path() ) ) {
			return true;
		}
		$rest = self::strip( ELOOC_Filesystem::read( self::path() ) );
		$done = '' === trim( $rest ) ? ELOOC_Filesystem::delete( self::path() ) : ELOOC_Filesystem::write( self::path(), $rest . "\n" );
		return $done ? true : new WP_Error( 'elooc_ini_write', __( 'The .user.ini file could not be changed.', 'effortless-opcode-and-object-cache' ) );
	}
}

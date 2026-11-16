<?php
/**
 * Settings storage.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the plugin settings. On Multisite they are network options.
 */
final class ELOOC_Config {

	/**
	 * Option name.
	 */
	private const OPTION = 'elooc_settings';

	/**
	 * Backends a user can choose.
	 */
	public const BACKENDS = array( 'auto', 'redis', 'memcached', 'apcu', 'file' );

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	private static function defaults(): array {
		return array(
			'backend'        => 'auto',
			'redis_host'     => '127.0.0.1',
			'redis_port'     => 6379,
			'redis_db'       => 0,
			'redis_password' => '',
			'memcached_host' => '127.0.0.1',
			'memcached_port' => 11211,
			'ttl_days'       => 7,
			'salt'           => '',
			'secret'         => '',
			'installed'      => '',
			'sync_sig'       => '',
			'conn_sig'       => '',
			'sync_retry'     => 0,
		);
	}

	/**
	 * Read the stored option.
	 *
	 * @return array
	 */
	private static function read(): array {
		$value = is_multisite() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Store the option.
	 *
	 * @param array $value Settings.
	 * @return void
	 */
	private static function write( array $value ): void {
		if ( is_multisite() ) {
			update_site_option( self::OPTION, $value );
		} else {
			update_option( self::OPTION, $value, false );
		}
	}

	/**
	 * All settings, with the standalone random key salt created on first use.
	 *
	 * @return array
	 */
	public static function get(): array {
		$stored = self::read();
		$all    = array_merge( self::defaults(), $stored );
		if ( '' === (string) $all['salt'] || '' === (string) $all['secret'] ) {
			$all['salt']   = '' === (string) $all['salt'] ? bin2hex( random_bytes( 6 ) ) : $all['salt'];
			$all['secret'] = '' === (string) $all['secret'] ? bin2hex( random_bytes( 32 ) ) : $all['secret'];
			self::write( $all );
		}
		return $all;
	}

	/**
	 * Replace the key salt and the signing secret.
	 *
	 * Every key and signature of the old ones stops matching, so entries that a cache server
	 * still holds from an earlier installation of the drop-in can never be read again.
	 *
	 * @return array The complete settings.
	 */
	public static function rotate_keys(): array {
		self::update(
			array(
				'salt'   => bin2hex( random_bytes( 6 ) ),
				'secret' => bin2hex( random_bytes( 32 ) ),
			)
		);
		return self::get();
	}

	/**
	 * Merge values into the stored settings.
	 *
	 * @param array $values Settings to change.
	 * @return void
	 */
	public static function update( array $values ): void {
		self::write( array_merge( self::get(), $values ) );
	}

	/**
	 * Clean submitted settings. Only the keys present in the input change; the rest keep their stored value.
	 *
	 * @param array $input Unslashed form values.
	 * @return array The complete settings.
	 */
	public static function sanitize( array $input ): array {
		$current = self::get();
		$out     = array();

		if ( isset( $input['backend'] ) && is_string( $input['backend'] ) ) {
			$backend        = sanitize_key( $input['backend'] );
			$out['backend'] = in_array( $backend, self::BACKENDS, true ) ? $backend : 'auto';
		}
		foreach ( array(
			'redis_host'     => '127.0.0.1',
			'memcached_host' => '127.0.0.1',
		) as $key => $fallback ) {
			if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) {
				$value       = trim( sanitize_text_field( $input[ $key ] ) );
				$out[ $key ] = '' === $value ? $fallback : $value;
			}
		}
		foreach ( array(
			'redis_port'     => array( 6379, 0, 65535 ),
			'redis_db'       => array( 0, 0, 255 ),
			'memcached_port' => array( 11211, 1, 65535 ),
			'ttl_days'       => array( 7, 1, 30 ),
		) as $key => $range ) {
			if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) {
				$value       = is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : $range[0];
				$out[ $key ] = max( $range[1], min( $range[2], $value ) );
			}
		}

		// A blank password field keeps the stored one; the "clear" box removes it.
		if ( ! empty( $input['redis_password_clear'] ) ) {
			$out['redis_password'] = '';
		} elseif ( isset( $input['redis_password'] ) && is_string( $input['redis_password'] ) && '' !== $input['redis_password'] ) {
			$out['redis_password'] = $input['redis_password'];
		}

		return array_merge( $current, $out );
	}

	/**
	 * Settings as the drop-in expects them.
	 *
	 * @param array  $settings Plugin settings.
	 * @param string $backend  Resolved backend: redis, memcached or apcu.
	 * @return array
	 */
	public static function for_dropin( array $settings, string $backend ): array {
		return array(
			'backend'        => $backend,
			'salt'           => $settings['salt'],
			'secret'         => $settings['secret'],
			'ttl'            => (int) $settings['ttl_days'] * DAY_IN_SECONDS,
			'redis_host'     => $settings['redis_host'],
			'redis_port'     => (int) $settings['redis_port'],
			'redis_db'       => (int) $settings['redis_db'],
			'redis_password' => $settings['redis_password'],
			'memcached_host' => $settings['memcached_host'],
			'memcached_port' => (int) $settings['memcached_port'],
		);
	}

	/**
	 * Delete the stored settings.
	 *
	 * @return void
	 */
	public static function delete(): void {
		if ( is_multisite() ) {
			delete_site_option( self::OPTION );
		} else {
			delete_option( self::OPTION );
		}
	}
}

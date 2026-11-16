<?php
/**
 * Backend availability and connection tests.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks which cache servers this PHP can use and whether they answer.
 */
final class ELOOC_Tester {

	/**
	 * Whether the PHP extension of a backend is available.
	 *
	 * @param string $backend redis, memcached, apcu or file.
	 * @return bool
	 */
	public static function extension_loaded( string $backend ): bool {
		switch ( $backend ) {
			case 'redis':
				return extension_loaded( 'redis' ) && class_exists( 'Redis' );
			case 'memcached':
				return extension_loaded( 'memcached' ) && class_exists( 'Memcached' );
			case 'apcu':
				return function_exists( 'apcu_fetch' ) && function_exists( 'apcu_enabled' );
			case 'file':
				return true;
		}
		return false;
	}

	/**
	 * Try a backend with the given settings: connect, write, read, delete.
	 *
	 * @param string $backend  redis, memcached, apcu or file.
	 * @param array  $settings Plugin settings.
	 * @return true|string True when it works, otherwise a message.
	 */
	public static function test( string $backend, array $settings ) {
		if ( ! self::extension_loaded( $backend ) ) {
			/* translators: %s: backend name. */
			return sprintf( __( 'The PHP extension for %s is not loaded.', 'effortless-opcode-and-object-cache' ), $backend );
		}

		$key   = 'elooc_test_' . bin2hex( random_bytes( 4 ) );
		$value = 'ok-' . $key;

		try {
			if ( 'redis' === $backend ) {
				$redis = new Redis();
				$host  = (string) $settings['redis_host'];
				$port  = '/' === substr( $host, 0, 1 ) ? 0 : (int) $settings['redis_port'];
				if ( ! $redis->connect( $host, $port, 1.0, null, 0, 1.0 ) ) {
					return __( 'Could not connect to the Redis server.', 'effortless-opcode-and-object-cache' );
				}
				if ( '' !== (string) $settings['redis_password'] ) {
					$redis->auth( (string) $settings['redis_password'] );
				}
				$redis->select( (int) $settings['redis_db'] );
				$redis->setex( $key, 30, $value );
				$read = $redis->get( $key );
				$redis->del( $key );
			} elseif ( 'memcached' === $backend ) {
				$memcached = new Memcached();
				$memcached->setOption( Memcached::OPT_CONNECT_TIMEOUT, 1000 );
				$memcached->addServer( (string) $settings['memcached_host'], (int) $settings['memcached_port'] );
				$versions = $memcached->getVersion();
				if ( ! is_array( $versions ) || ! $versions || in_array( '255.255.255', $versions, true ) ) {
					return __( 'Could not connect to the Memcached server.', 'effortless-opcode-and-object-cache' );
				}
				$memcached->set( $key, $value, 30 );
				$read = $memcached->get( $key );
				$memcached->delete( $key );
			} elseif ( 'file' === $backend ) {
				$dir = WP_CONTENT_DIR . '/cache/elooc-' . substr( md5( (string) $settings['salt'] ), 0, 8 );
				if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
					return __( 'The folder wp-content/cache could not be created or is not writable.', 'effortless-opcode-and-object-cache' );
				}
				$file = $dir . '/' . $key . '.tmp';
				if ( ! ELOOC_Filesystem::write( $file, $value ) ) {
					return __( 'A test file could not be written to the cache folder.', 'effortless-opcode-and-object-cache' );
				}
				$read = ELOOC_Filesystem::read( $file );
				ELOOC_Filesystem::delete( $file );
			} else {
				if ( ! apcu_enabled() ) {
					return __( 'APCu is installed but not enabled for this PHP process (apc.enabled, and apc.enable_cli for command line).', 'effortless-opcode-and-object-cache' );
				}
				apcu_store( $key, $value, 30 );
				$read = apcu_fetch( $key );
				apcu_delete( $key );
			}
		} catch ( Throwable $e ) {
			return $e->getMessage();
		}

		return $value === $read ? true : __( 'The server accepted the connection but a stored value could not be read back.', 'effortless-opcode-and-object-cache' );
	}

	/**
	 * The first working backend, in the order Redis, Memcached, APCu, files.
	 *
	 * @param array $settings Plugin settings.
	 * @return string Empty when none works.
	 */
	public static function detect( array $settings ): string {
		foreach ( array( 'redis', 'memcached', 'apcu', 'file' ) as $backend ) {
			if ( true === self::test( $backend, $settings ) ) {
				return $backend;
			}
		}
		return '';
	}
}

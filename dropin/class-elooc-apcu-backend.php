<?php
/**
 * APCu backend of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * APCu shared memory of the web server process pool.
 */
class ELOOC_Apcu_Backend extends ELOOC_Backend {

	/**
	 * Prefix that keeps server keys short.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Check that APCu is usable.
	 *
	 * @param array $config Settings.
	 * @throws Exception When APCu is missing or disabled.
	 */
	public function __construct( array $config ) {
		if ( ! function_exists( 'apcu_fetch' ) || ! function_exists( 'apcu_enabled' ) || ! apcu_enabled() ) {
			throw new Exception( 'APCu is not available.' );
		}
		$this->prefix = 'elooc' . substr( md5( (string) $config['salt'] ), 0, 8 ) . '_';
	}

	/**
	 * Server key.
	 *
	 * @param string $logical Logical key.
	 * @return string
	 */
	public function key( $logical ) {
		return $this->prefix . md5( $logical );
	}

	/**
	 * Read one value.
	 *
	 * @param string $key Server key.
	 * @return string|null
	 */
	public function get( $key ) {
		$value = apcu_fetch( $key, $success );
		return $success && is_string( $value ) ? $value : null;
	}

	/**
	 * Read many values.
	 *
	 * @param string[] $keys Server keys.
	 * @return array
	 */
	public function get_many( array $keys ) {
		if ( ! $keys ) {
			return array();
		}
		$values = apcu_fetch( array_values( $keys ) );
		$found  = array();
		if ( is_array( $values ) ) {
			foreach ( $values as $key => $value ) {
				if ( is_string( $value ) ) {
					$found[ $key ] = $value;
				}
			}
		}
		return $found;
	}

	/**
	 * Store a value.
	 *
	 * @param string $key  Server key.
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds.
	 * @return bool
	 */
	public function set( $key, $data, $ttl ) {
		return (bool) apcu_store( $key, $data, $ttl );
	}

	/**
	 * Store several values in one call.
	 *
	 * @param array $items Server key => payload.
	 * @param int   $ttl   Seconds.
	 * @return bool[]
	 */
	public function set_many( array $items, $ttl ) {
		$failed = apcu_store( $items, null, $ttl );
		$failed = is_array( $failed ) ? $failed : array();
		$result = array();
		foreach ( array_keys( $items ) as $key ) {
			$result[ $key ] = ! isset( $failed[ $key ] );
		}
		return $result;
	}

	/**
	 * Store a value if the key is free.
	 *
	 * @param string $key  Server key.
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds.
	 * @return bool
	 */
	public function add( $key, $data, $ttl ) {
		return (bool) apcu_add( $key, $data, $ttl );
	}

	/**
	 * Delete a value.
	 *
	 * @param string $key Server key.
	 * @return bool Whether the key existed.
	 */
	public function delete( $key ) {
		return (bool) apcu_delete( $key );
	}

	/**
	 * Delete several values in one call.
	 *
	 * @param string[] $keys Server keys.
	 * @return bool[]
	 */
	public function delete_many( array $keys ) {
		$keys   = array_values( $keys );
		$absent = apcu_delete( $keys );
		$absent = is_array( $absent ) ? array_flip( $absent ) : array();
		$result = array();
		foreach ( $keys as $key ) {
			$result[ $key ] = ! isset( $absent[ $key ] );
		}
		return $result;
	}

	/**
	 * Whether a key exists.
	 *
	 * @param string $key Server key.
	 * @return bool
	 */
	public function exists( $key ) {
		return (bool) apcu_exists( $key );
	}
}

<?php
/**
 * Storage backend base class of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage backend: moves opaque strings in and out of a cache server.
 */
abstract class ELOOC_Backend {

	/**
	 * Server key for a logical key.
	 *
	 * @param string $logical Logical key.
	 * @return string
	 */
	public function key( $logical ) {
		return $logical;
	}

	/**
	 * Read one value.
	 *
	 * @param string $key Server key.
	 * @return string|null Null when missing.
	 */
	abstract public function get( $key );

	/**
	 * Read many values.
	 *
	 * @param string[] $keys Server keys.
	 * @return array Server key => string, missing keys left out.
	 */
	abstract public function get_many( array $keys );

	/**
	 * Store a value.
	 *
	 * @param string $key  Server key.
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds, 0 for no expiry.
	 * @return bool False when the server refused the write.
	 */
	abstract public function set( $key, $data, $ttl );

	/**
	 * Store a value only if the key is free.
	 *
	 * @param string $key  Server key.
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds, 0 for no expiry.
	 * @return bool
	 */
	abstract public function add( $key, $data, $ttl );

	/**
	 * Delete a value.
	 *
	 * @param string $key Server key.
	 * @return bool Whether the key existed.
	 */
	abstract public function delete( $key );

	/**
	 * Whether a key exists, without transferring its value where the server can tell.
	 *
	 * @param string $key Server key.
	 * @return bool
	 */
	public function exists( $key ) {
		return null !== $this->get( $key );
	}

	/**
	 * Store several values with the same lifetime.
	 *
	 * @param array $items Server key => payload.
	 * @param int   $ttl   Seconds, 0 for no expiry.
	 * @return bool[] Server key => whether the write was accepted.
	 */
	public function set_many( array $items, $ttl ) {
		$result = array();
		foreach ( $items as $key => $data ) {
			$result[ $key ] = $this->set( $key, $data, $ttl );
		}
		return $result;
	}

	/**
	 * Delete several values.
	 *
	 * @param string[] $keys Server keys.
	 * @return bool[] Server key => whether it existed.
	 */
	public function delete_many( array $keys ) {
		$result = array();
		foreach ( $keys as $key ) {
			$result[ $key ] = $this->delete( $key );
		}
		return $result;
	}

	/**
	 * Drop everything the backend can drop cheaply when the whole cache is flushed.
	 *
	 * @return void
	 */
	public function flush_all() {}
}

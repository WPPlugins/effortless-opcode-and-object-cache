<?php
/**
 * Memcached backend of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Memcached through the memcached extension.
 */
class ELOOC_Memcached_Backend extends ELOOC_Backend {

	/**
	 * Connection.
	 *
	 * @var Memcached
	 */
	private $memcached;

	/**
	 * Prefix that keeps server keys short and valid.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Connect to the server.
	 *
	 * The connection object is persistent: the server list and the options are set once per PHP worker.
	 *
	 * @param array $config Settings.
	 * @throws Exception When the server cannot be used.
	 */
	public function __construct( array $config ) {
		if ( ! class_exists( 'Memcached' ) ) {
			throw new Exception( 'The memcached PHP extension is not loaded.' );
		}
		$host            = (string) ( $config['memcached_host'] ?? '127.0.0.1' );
		$port            = (int) ( $config['memcached_port'] ?? 11211 );
		$this->prefix    = 'elooc' . substr( md5( (string) $config['salt'] ), 0, 8 ) . '_';
		$this->memcached = new Memcached( 'elooc' . md5( $host . ':' . $port ) );
		if ( ! $this->memcached->getServerList() ) {
			$this->memcached->setOption( Memcached::OPT_CONNECT_TIMEOUT, 1000 );
			$this->memcached->setOption( Memcached::OPT_NO_BLOCK, false );
			$this->memcached->setOption( Memcached::OPT_TCP_NODELAY, true );
			$this->memcached->setOption( Memcached::OPT_SERVER_FAILURE_LIMIT, 1 );
			$this->memcached->setOption( Memcached::OPT_RETRY_TIMEOUT, 5 );
			$this->memcached->addServer( $host, $port );
		}
	}

	/**
	 * Throw when the last call failed because of the connection, not because of the data.
	 *
	 * A missing key, a key that exists and a value that is too large are normal answers.
	 *
	 * @return void
	 * @throws Exception When the server cannot be reached.
	 */
	private function check() {
		$code   = $this->memcached->getResultCode();
		$normal = array( Memcached::RES_SUCCESS, Memcached::RES_NOTFOUND, Memcached::RES_NOTSTORED, Memcached::RES_DATA_EXISTS, Memcached::RES_END );
		if ( defined( 'Memcached::RES_E2BIG' ) ) {
			$normal[] = constant( 'Memcached::RES_E2BIG' );
		}
		if ( ! in_array( $code, $normal, true ) ) {
			throw new Exception( 'Memcached answered with error code ' . (int) $code . '.' );
		}
	}

	/**
	 * Server key: md5 keeps any logical key within memcached's limits.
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
		$value = $this->memcached->get( $key );
		if ( ! is_string( $value ) ) {
			$this->check();
			return null;
		}
		return $value;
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
		$values = $this->memcached->getMulti( array_values( $keys ) );
		$found  = array();
		if ( is_array( $values ) ) {
			foreach ( $values as $key => $value ) {
				if ( is_string( $value ) ) {
					$found[ $key ] = $value;
				}
			}
		} else {
			$this->check();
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
		$ok = $this->memcached->set( $key, $data, min( $ttl, 2592000 ) );
		if ( ! $ok ) {
			$this->check();
		}
		return (bool) $ok;
	}

	/**
	 * Store several values in one round trip.
	 *
	 * @param array $items Server key => payload.
	 * @param int   $ttl   Seconds.
	 * @return bool[]
	 */
	public function set_many( array $items, $ttl ) {
		if ( count( $items ) < 2 ) {
			return parent::set_many( $items, $ttl );
		}
		$ok = $this->memcached->setMulti( $items, min( $ttl, 2592000 ) );
		if ( ! $ok ) {
			$this->check();
		}
		return array_fill_keys( array_keys( $items ), (bool) $ok );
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
		$ok = $this->memcached->add( $key, $data, min( $ttl, 2592000 ) );
		if ( ! $ok ) {
			$this->check();
		}
		return (bool) $ok;
	}

	/**
	 * Delete a value.
	 *
	 * @param string $key Server key.
	 * @return bool Whether the key existed.
	 */
	public function delete( $key ) {
		$ok = $this->memcached->delete( $key );
		if ( ! $ok ) {
			$this->check();
		}
		return (bool) $ok;
	}

	/**
	 * Delete several values in one round trip.
	 *
	 * @param string[] $keys Server keys.
	 * @return bool[]
	 */
	public function delete_many( array $keys ) {
		$keys = array_values( $keys );
		if ( count( $keys ) < 2 ) {
			return parent::delete_many( $keys );
		}
		$replies = $this->memcached->deleteMulti( $keys );
		$result  = array();
		foreach ( $keys as $key ) {
			$result[ $key ] = is_array( $replies ) && true === ( $replies[ $key ] ?? false );
		}
		if ( ! is_array( $replies ) ) {
			$this->check();
		}
		return $result;
	}
}

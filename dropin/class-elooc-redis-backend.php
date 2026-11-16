<?php
/**
 * Redis backend of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redis through the phpredis extension.
 */
class ELOOC_Redis_Backend extends ELOOC_Backend {

	/**
	 * Connection.
	 *
	 * @var Redis
	 */
	private $redis;

	/**
	 * Connect, authenticate and select the database.
	 *
	 * The connection is persistent, so a PHP worker reuses it between requests.
	 *
	 * @param array $config Settings.
	 * @throws Exception When the server cannot be used.
	 */
	public function __construct( array $config ) {
		if ( ! class_exists( 'Redis' ) ) {
			throw new Exception( 'The redis PHP extension is not loaded.' );
		}
		$this->redis = new Redis();
		$host        = (string) ( $config['redis_host'] ?? '127.0.0.1' );
		$port        = (int) ( $config['redis_port'] ?? 6379 );
		$db          = (int) ( $config['redis_db'] ?? 0 );
		$password    = (string) ( $config['redis_password'] ?? '' );
		if ( '/' === substr( $host, 0, 1 ) ) {
			$port = 0;
		}
		$persistent_id = 'elooc' . md5( $host . ':' . $port . ':' . $db . ':' . $password );
		if ( ! $this->redis->pconnect( $host, $port, 1.0, $persistent_id, 0, 1.0 ) ) {
			throw new Exception( 'Could not connect to Redis.' );
		}
		if ( '' !== $password ) {
			$this->redis->auth( $password );
		}
		if ( 0 !== $db ) {
			$this->redis->select( $db );
		}
	}

	/**
	 * Whether an exception only says that the server is out of memory for writes.
	 *
	 * @param Exception $e Exception.
	 * @return bool
	 */
	private function refused( $e ) {
		return 0 === strpos( $e->getMessage(), 'OOM' ) || 0 === strpos( $e->getMessage(), 'READONLY' );
	}

	/**
	 * Read one value.
	 *
	 * @param string $key Server key.
	 * @return string|null
	 */
	public function get( $key ) {
		$value = $this->redis->get( $key );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Read many values.
	 *
	 * @param string[] $keys Server keys.
	 * @return array
	 */
	public function get_many( array $keys ) {
		$found = array();
		if ( ! $keys ) {
			return $found;
		}
		$values = $this->redis->mGet( array_values( $keys ) );
		foreach ( array_values( $keys ) as $i => $key ) {
			if ( isset( $values[ $i ] ) && is_string( $values[ $i ] ) ) {
				$found[ $key ] = $values[ $i ];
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
	 * @throws RedisException When the connection fails.
	 */
	public function set( $key, $data, $ttl ) {
		try {
			return $ttl > 0 ? (bool) $this->redis->setex( $key, $ttl, $data ) : (bool) $this->redis->set( $key, $data );
		} catch ( RedisException $e ) {
			if ( $this->refused( $e ) ) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Store several values in one round trip.
	 *
	 * @param array $items Server key => payload.
	 * @param int   $ttl   Seconds.
	 * @return bool[]
	 * @throws RedisException When the connection fails.
	 */
	public function set_many( array $items, $ttl ) {
		if ( count( $items ) < 2 ) {
			return parent::set_many( $items, $ttl );
		}
		try {
			$pipe = $this->redis->multi( Redis::PIPELINE );
			foreach ( $items as $key => $data ) {
				if ( $ttl > 0 ) {
					$pipe->setex( $key, $ttl, $data );
				} else {
					$pipe->set( $key, $data );
				}
			}
			$replies = $pipe->exec();
		} catch ( RedisException $e ) {
			if ( $this->refused( $e ) ) {
				return array_fill_keys( array_keys( $items ), false );
			}
			throw $e;
		}
		$result = array();
		foreach ( array_keys( $items ) as $i => $key ) {
			$result[ $key ] = is_array( $replies ) && ! empty( $replies[ $i ] );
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
	 * @throws RedisException When the connection fails.
	 */
	public function add( $key, $data, $ttl ) {
		$options = $ttl > 0 ? array(
			'nx',
			'ex' => $ttl,
		) : array( 'nx' );
		try {
			return (bool) $this->redis->set( $key, $data, $options );
		} catch ( RedisException $e ) {
			if ( $this->refused( $e ) ) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Delete a value.
	 *
	 * @param string $key Server key.
	 * @return bool Whether the key existed.
	 */
	public function delete( $key ) {
		return (int) $this->redis->del( $key ) > 0;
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
		$pipe = $this->redis->multi( Redis::PIPELINE );
		foreach ( $keys as $key ) {
			$pipe->del( $key );
		}
		$replies = $pipe->exec();
		$result  = array();
		foreach ( $keys as $i => $key ) {
			$result[ $key ] = is_array( $replies ) && isset( $replies[ $i ] ) && (int) $replies[ $i ] > 0;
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
		return (int) $this->redis->exists( $key ) > 0;
	}
}

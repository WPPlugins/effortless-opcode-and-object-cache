<?php
/**
 * Object cache class of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Object cache with a runtime layer and an optional persistent backend.
 *
 * Group and full flushes change a version token that is part of every key, so a
 * flush never has to scan the server. Entries under an old token expire by their TTL.
 *
 * If the backend fails, or cannot be used in this process, the cache carries on for the
 * request alone and leaves a marker file; the next request that reaches the backend
 * flushes it, so no change made in the meantime can leave an old entry behind.
 */
class WP_Object_Cache {

	/**
	 * Runtime layer: group => id => value.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * Persistent backend, null when unavailable.
	 *
	 * @var ELOOC_Backend|null
	 */
	private $backend = null;

	/**
	 * Settings written by the plugin.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Key that signs every stored payload.
	 *
	 * @var string
	 */
	private $secret = '';

	/**
	 * Binary key for the BLAKE2b signature.
	 *
	 * @var string
	 */
	private $mac_key = '';

	/**
	 * Whether the sodium extension can sign payloads.
	 *
	 * @var bool
	 */
	private $sodium = false;

	/**
	 * Groups shared by all sites.
	 *
	 * @var array
	 */
	private $global_groups = array();

	/**
	 * Groups kept in memory for this request only.
	 *
	 * @var array
	 */
	private $non_persistent_groups = array();

	/**
	 * Key prefix of the current site.
	 *
	 * @var string
	 */
	private $blog_prefix = '';

	/**
	 * Whether this is a multisite network.
	 *
	 * @var bool
	 */
	private $multisite = false;

	/**
	 * Version tokens read in this request: 'all' and 'g:group'.
	 *
	 * @var array
	 */
	private $tokens = array();

	/**
	 * Whether the tokens were read from the server.
	 *
	 * @var bool
	 */
	private $tokens_loaded = false;

	/**
	 * Whether a backend is configured but not in use, so changes made now are not seen by it.
	 *
	 * @var bool
	 */
	private $degraded = false;

	/**
	 * Whether the marker for a lost invalidation was written in this request.
	 *
	 * @var bool
	 */
	private $dirty_marked = false;

	/**
	 * Seconds an entry without its own expiry lives on the server.
	 *
	 * @var int
	 */
	private $ttl = 604800;

	/**
	 * Last backend error.
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Cache hits and misses of this request.
	 *
	 * @var int
	 */
	public $cache_hits = 0;

	/**
	 * Cache misses of this request.
	 *
	 * @var int
	 */
	public $cache_misses = 0;

	/**
	 * Connect to the configured backend.
	 *
	 * @param array $config Settings written by the plugin.
	 */
	public function __construct( array $config = array() ) {
		$this->config    = $config;
		$this->secret    = (string) ( $config['secret'] ?? $config['salt'] ?? '' );
		$this->sodium    = function_exists( 'sodium_crypto_generichash' ) && extension_loaded( 'sodium' );
		$this->mac_key   = hash( 'sha256', $this->secret, true );
		$this->multisite = function_exists( 'is_multisite' ) && is_multisite();
		if ( ! empty( $config['ttl'] ) ) {
			$this->ttl = max( 60, (int) $config['ttl'] );
		}
		$this->switch_to_blog( function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1 );

		$name           = (string) ( $config['backend'] ?? 'none' );
		$class          = $this->backend_class( $name );
		$this->degraded = 'none' !== $name && '' !== $name;

		if ( 'apcu' === $name && 'cli' === PHP_SAPI ) {
			// The command line has its own APCu memory: its writes would never reach the web server's.
			$this->error = 'APCu memory of the command line is separate from the web server\'s.';
			$class       = '';
		} elseif ( $class && $this->recently_down() ) {
			$class = '';
		}

		if ( $class ) {
			try {
				$this->backend  = new $class( $config );
				$this->degraded = false;
				$this->after_connect();
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		}
	}

	/**
	 * Backend class for a setting value.
	 *
	 * @param string $name Backend name.
	 * @return string
	 */
	private function backend_class( $name ) {
		$map = array(
			'redis'     => 'ELOOC_Redis_Backend',
			'memcached' => 'ELOOC_Memcached_Backend',
			'apcu'      => 'ELOOC_Apcu_Backend',
			'file'      => 'ELOOC_File_Backend',
		);
		if ( isset( $map[ $name ] ) ) {
			return $map[ $name ];
		}
		// A custom adapter class, used by the test suite.
		if ( 'custom' === $name && ! empty( $this->config['backend_class'] ) && class_exists( (string) $this->config['backend_class'] ) ) {
			return (string) $this->config['backend_class'];
		}
		return '';
	}

	/**
	 * Path of a marker file in wp-content/cache.
	 *
	 * @param string $name 'down' or 'dirty'.
	 * @return string
	 */
	private function flag( $name ) {
		return ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : sys_get_temp_dir() ) . '/cache/elooc-' . $name . '-' . substr( md5( (string) ( $this->config['salt'] ?? '' ) ), 0, 8 );
	}

	/**
	 * Whether a cache server was found unreachable in the last half minute.
	 *
	 * One request pays the connection timeout; the others skip the server until the marker is old.
	 *
	 * @return bool
	 */
	private function recently_down() {
		if ( ! in_array( $this->config['backend'] ?? '', array( 'redis', 'memcached' ), true ) ) {
			return false;
		}
		$flag = $this->flag( 'down' );
		if ( file_exists( $flag ) && filemtime( $flag ) > time() - 30 ) {
			$this->error = 'The cache server did not answer a moment ago; it is tried again shortly.';
			return true;
		}
		return false;
	}

	/**
	 * Write a marker file.
	 *
	 * @param string $name 'down' or 'dirty'.
	 * @return void
	 */
	private function touch_flag( $name ) {
		$file = $this->flag( $name );
		ELOOC_Files::make_dir( dirname( $file ) );
		ELOOC_Files::touch( $file );
	}

	/**
	 * Note that a change could not reach the server, so the next request that does must flush it.
	 *
	 * @return void
	 */
	private function mark_dirty() {
		if ( ! $this->dirty_marked ) {
			$this->dirty_marked = true;
			$this->touch_flag( 'dirty' );
		}
	}

	/**
	 * Note a change to a group while the backend is out of reach.
	 *
	 * @param string $group Group, empty for all of them.
	 * @return void
	 */
	private function note_unreached( $group = '' ) {
		if ( $this->degraded && ( '' === $group || ! isset( $this->non_persistent_groups[ $group ] ) ) ) {
			$this->mark_dirty();
		}
	}

	/**
	 * Flush after an outage during which changes may have been missed.
	 *
	 * @return void
	 */
	private function after_connect() {
		$file = $this->flag( 'dirty' );
		if ( file_exists( $file ) ) {
			if ( $this->flush() ) {
				ELOOC_Files::delete( $file );
			}
		}
	}

	/**
	 * Remember a backend failure and carry on without the backend.
	 *
	 * @param Throwable $e Error.
	 * @return void
	 */
	private function fail( $e ) {
		$this->error    = $e->getMessage();
		$this->backend  = null;
		$this->degraded = true;
		if ( in_array( $this->config['backend'] ?? '', array( 'redis', 'memcached' ), true ) ) {
			$this->touch_flag( 'down' );
		}
		$this->mark_dirty();
	}

	/**
	 * Information for the plugin's status screen.
	 *
	 * @return array
	 */
	public function elooc_info() {
		return array(
			'configured' => (string) ( $this->config['backend'] ?? 'none' ),
			'connected'  => null !== $this->backend,
			'error'      => $this->error,
			'hits'       => $this->cache_hits,
			'misses'     => $this->cache_misses,
			'ttl'        => $this->ttl,
		);
	}

	/**
	 * Validate a cache key.
	 *
	 * @param int|string $key Key.
	 * @return bool
	 */
	private function valid_key( $key ) {
		return ( is_int( $key ) || is_string( $key ) ) && '' !== $key;
	}

	/**
	 * Runtime id of a key: site prefix plus key.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 * @return string
	 */
	private function id( $key, $group ) {
		return ( isset( $this->global_groups[ $group ] ) ? '' : $this->blog_prefix ) . $key;
	}

	/**
	 * Whether a group is stored on the server.
	 *
	 * @param string $group Group.
	 * @return bool
	 */
	private function persistent( $group ) {
		return null !== $this->backend && ! isset( $this->non_persistent_groups[ $group ] );
	}

	/**
	 * Whether a stored version token is well formed.
	 *
	 * @param mixed $token Value read from the server.
	 * @return bool
	 */
	private function valid_token( $token ) {
		return is_string( $token ) && 12 === strlen( $token ) && ctype_xdigit( $token );
	}

	/**
	 * Create a version token on the server.
	 *
	 * @param string $key    Server key of the token.
	 * @param bool   $exists Whether an unusable value is already there and must be replaced.
	 * @return string
	 */
	private function new_token( $key, $exists ) {
		$fresh = bin2hex( random_bytes( 6 ) );
		if ( $exists ) {
			$this->backend->set( $key, $fresh, 0 );
			return $fresh;
		}
		if ( $this->backend->add( $key, $fresh, 0 ) ) {
			return $fresh;
		}
		$current = $this->backend->get( $key );
		return $this->valid_token( $current ) ? $current : $fresh;
	}

	/**
	 * Server key of a token.
	 *
	 * @param string $scope 'all', 'groups' or 'g:' followed by a group name.
	 * @return string
	 */
	private function token_key( $scope ) {
		return $this->backend->key( $this->config['salt'] . ':v:' . $scope );
	}

	/**
	 * Group names that have a token of their own.
	 *
	 * @param string|null $raw Stored list.
	 * @return string[]
	 */
	private function decode_groups( $raw ) {
		$list = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/**
	 * Read all version tokens in one or two round trips.
	 *
	 * The token for everything is read together with the list of groups that were flushed on
	 * their own; only those need a second read. Other groups share the empty token.
	 *
	 * @return void
	 */
	private function load_tokens() {
		if ( $this->tokens_loaded ) {
			return;
		}
		$all_key = $this->token_key( 'all' );
		$list    = $this->token_key( 'groups' );
		$found   = $this->backend->get_many( array( $all_key, $list ) );

		$all = $found[ $all_key ] ?? null;
		if ( ! $this->valid_token( $all ) ) {
			$all = $this->new_token( $all_key, null !== $all );
		}
		$tokens = array( 'all' => $all );

		$groups = $this->decode_groups( $found[ $list ] ?? null );
		if ( $groups ) {
			$keys = array();
			foreach ( $groups as $group ) {
				$keys[ $group ] = $this->token_key( 'g:' . $group );
			}
			$values = $this->backend->get_many( array_values( $keys ) );
			foreach ( $keys as $group => $key ) {
				$value                   = $values[ $key ] ?? null;
				$tokens[ 'g:' . $group ] = $this->valid_token( $value ) ? $value : $this->new_token( $key, null !== $value );
			}
		}

		$this->tokens        = $tokens;
		$this->tokens_loaded = true;
	}

	/**
	 * Version token of a server-side namespace.
	 *
	 * @param string $scope 'all' or 'g:' followed by a group name.
	 * @return string
	 */
	private function token( $scope ) {
		$this->load_tokens();
		return $this->tokens[ $scope ] ?? '';
	}

	/**
	 * Server key of an entry.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 * @return string
	 */
	private function server_key( $key, $group ) {
		return $this->backend->key(
			$this->config['salt'] . ':' . $this->token( 'all' ) . $this->token( 'g:' . $group ) . ':' . $group . ':' . $this->id( $key, $group )
		);
	}

	/**
	 * Copy objects so callers cannot change cached ones.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function copy( $value ) {
		return is_object( $value ) ? clone $value : $value;
	}

	/**
	 * Signature of a payload.
	 *
	 * @param string $algorithm 'b' for keyed BLAKE2b, 'h' for HMAC-SHA1.
	 * @param string $message   Text to sign.
	 * @return string
	 */
	private function mac( $algorithm, $message ) {
		if ( 'b' === $algorithm ) {
			return bin2hex( sodium_crypto_generichash( $message, $this->mac_key, 16 ) );
		}
		return hash_hmac( 'sha1', $message, $this->secret );
	}

	/**
	 * Payload to store: expiry time, signature and the serialized value.
	 *
	 * The signature covers the server key too, so a value somebody copied under another key,
	 * or one that has run out, is never accepted.
	 *
	 * @param mixed  $data       Value.
	 * @param int    $ttl        Seconds the entry lives.
	 * @param string $server_key Server key the payload is stored under.
	 * @return string
	 * @throws Exception When the value cannot be serialized.
	 */
	private function encode( $data, $ttl, $server_key ) {
		// Wrapped in an array, which WordPress always serializes, so integers, objects and false come back as they went in.
		$body      = maybe_serialize( array( $data ) );
		$expiry    = time() + (int) $ttl;
		$algorithm = $this->sodium ? 'b' : 'h';
		return 'x' . $expiry . '|' . $algorithm . '|' . $this->mac( $algorithm, $server_key . "\n" . $expiry . "\n" . $body ) . '|' . $body;
	}

	/**
	 * Decode a payload.
	 *
	 * @param string $raw        Payload.
	 * @param string $server_key Server key it was read from.
	 * @param bool   $found      Set to whether the payload is genuine, current and could be decoded.
	 * @param int    $expiry     Set to the time the entry expires.
	 * @return mixed
	 */
	private function decode( $raw, $server_key, &$found, &$expiry = 0 ) {
		$found  = false;
		$expiry = 0;
		if ( ! is_string( $raw ) || 'x' !== substr( $raw, 0, 1 ) ) {
			return false;
		}
		$first  = strpos( $raw, '|' );
		$second = false === $first ? false : strpos( $raw, '|', $first + 1 );
		$third  = false === $second ? false : strpos( $raw, '|', $second + 1 );
		if ( false === $third ) {
			return false;
		}
		$time      = substr( $raw, 1, $first - 1 );
		$algorithm = substr( $raw, $first + 1, $second - $first - 1 );
		$mac       = substr( $raw, $second + 1, $third - $second - 1 );
		$body      = substr( $raw, $third + 1 );
		if ( '' === $time || ! ctype_digit( $time ) || (int) $time <= time() || ( 'b' === $algorithm && ! $this->sodium ) || ! in_array( $algorithm, array( 'b', 'h' ), true ) ) {
			return false;
		}
		if ( ! hash_equals( $this->mac( $algorithm, $server_key . "\n" . $time . "\n" . $body ), $mac ) ) {
			return false;
		}
		// The signature was checked, so $body is exactly what encode() produced.
		$wrapped = maybe_unserialize( $body );
		if ( ! is_array( $wrapped ) || ! array_key_exists( 0, $wrapped ) ) {
			return false;
		}
		$found  = true;
		$expiry = (int) $time;
		return $wrapped[0];
	}

	/**
	 * Expiry in seconds for an entry.
	 *
	 * @param int $expire Requested expiry, 0 for none.
	 * @return int
	 */
	private function ttl_for( $expire ) {
		$expire = (int) $expire;
		return $expire > 0 ? $expire : $this->ttl;
	}

	/**
	 * Add global groups.
	 *
	 * @param string|string[] $groups Groups.
	 * @return void
	 */
	public function add_global_groups( $groups ) {
		foreach ( (array) $groups as $group ) {
			$this->global_groups[ $group ] = true;
		}
	}

	/**
	 * Add groups kept only in memory.
	 *
	 * @param string|string[] $groups Groups.
	 * @return void
	 */
	public function add_non_persistent_groups( $groups ) {
		foreach ( (array) $groups as $group ) {
			$this->non_persistent_groups[ $group ] = true;
		}
	}

	/**
	 * Follow a site switch.
	 *
	 * @param int $blog_id Site ID.
	 * @return void
	 */
	public function switch_to_blog( $blog_id ) {
		$this->blog_prefix = $this->multisite ? (int) $blog_id . ':' : '';
	}

	/**
	 * Read an entry.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 * @param bool       $force Skip the runtime layer.
	 * @param bool       $found Set to whether the entry exists.
	 * @return mixed False when missing.
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$group = $group ? $group : 'default';
		$found = false;
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$id = $this->id( $key, $group );

		if ( ( ! $force || ! $this->persistent( $group ) ) && isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] ) ) {
			$found = true;
			++$this->cache_hits;
			return $this->copy( $this->cache[ $group ][ $id ] );
		}

		if ( $this->persistent( $group ) ) {
			try {
				$server_key = $this->server_key( $key, $group );
				$raw        = $this->backend->get( $server_key );
				if ( null !== $raw ) {
					$value = $this->decode( $raw, $server_key, $found );
					if ( $found ) {
						$this->cache[ $group ][ $id ] = $this->copy( $value );
						++$this->cache_hits;
						return $value;
					}
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		}

		$found = false;
		++$this->cache_misses;
		return false;
	}

	/**
	 * Read several entries.
	 *
	 * @param array  $keys  Keys.
	 * @param string $group Group.
	 * @param bool   $force Skip the runtime layer.
	 * @return array Key => value, false when missing.
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$group  = $group ? $group : 'default';
		$values = array();
		$wanted = array();

		foreach ( $keys as $key ) {
			if ( ! $this->valid_key( $key ) ) {
				$values[ $key ] = false;
				continue;
			}
			$id = $this->id( $key, $group );
			if ( ( ! $force || ! $this->persistent( $group ) ) && isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] ) ) {
				$values[ $key ] = $this->copy( $this->cache[ $group ][ $id ] );
				++$this->cache_hits;
			} else {
				$values[ $key ] = false;
				$wanted[ $key ] = true;
			}
		}

		if ( $wanted && $this->persistent( $group ) ) {
			try {
				$server_keys = array();
				foreach ( array_keys( $wanted ) as $key ) {
					$server_keys[ $key ] = $this->server_key( $key, $group );
				}
				$raw = $this->backend->get_many( array_values( $server_keys ) );
				foreach ( $server_keys as $key => $server_key ) {
					if ( isset( $raw[ $server_key ] ) ) {
						$value = $this->decode( $raw[ $server_key ], $server_key, $found );
						if ( $found ) {
							$this->cache[ $group ][ $this->id( $key, $group ) ] = $this->copy( $value );
							$values[ $key ]                                     = $value;
							unset( $wanted[ $key ] );
							++$this->cache_hits;
						}
					}
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		}

		$this->cache_misses += count( $wanted );
		return $values;
	}

	/**
	 * Whether an entry exists.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 * @return bool
	 */
	private function exists( $key, $group ) {
		$id = $this->id( $key, $group );
		if ( isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] ) ) {
			return true;
		}
		if ( $this->persistent( $group ) ) {
			try {
				return $this->backend->exists( $this->server_key( $key, $group ) );
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		}
		return false;
	}

	/**
	 * Payload for the server, or null when the value cannot be serialized.
	 *
	 * Such a value is kept for this request only; whatever the server held under the key is removed
	 * by the caller so it cannot be read back as the old value.
	 *
	 * @param mixed  $data       Value.
	 * @param int    $ttl        Seconds.
	 * @param string $server_key Server key.
	 * @return string|null
	 */
	private function payload( $data, $ttl, $server_key ) {
		try {
			return $this->encode( $data, $ttl, $server_key );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * Store an entry.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Group.
	 * @param int        $expire Seconds, 0 for the default.
	 * @return bool
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$group = $group ? $group : 'default';
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$this->cache[ $group ][ $this->id( $key, $group ) ] = $this->copy( $data );

		if ( $this->persistent( $group ) ) {
			try {
				$server_key = $this->server_key( $key, $group );
				$ttl        = $this->ttl_for( $expire );
				$payload    = $this->payload( $data, $ttl, $server_key );
				if ( null === $payload || ! $this->backend->set( $server_key, $payload, $ttl ) ) {
					// A refused write (item too large, memory full) or a value that cannot be stored must not leave the older value behind.
					$this->backend->delete( $server_key );
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		} else {
			$this->note_unreached( $group );
		}
		return true;
	}

	/**
	 * Store an entry only if it does not exist.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Group.
	 * @param int        $expire Seconds.
	 * @return bool
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		$group = $group ? $group : 'default';
		if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) {
			return false;
		}
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$id = $this->id( $key, $group );

		if ( $this->persistent( $group ) ) {
			try {
				$server_key = $this->server_key( $key, $group );
				$ttl        = $this->ttl_for( $expire );
				$payload    = $this->payload( $data, $ttl, $server_key );
				if ( null !== $payload ) {
					$stored = $this->backend->add( $server_key, $payload, $ttl );
					if ( ! $stored ) {
						$raw = $this->backend->get( $server_key );
						if ( null !== $raw ) {
							$this->decode( $raw, $server_key, $valid );
							if ( $valid ) {
								return false;
							}
							// The entry is there but unusable (damaged, expired, signed for another key): replace it.
							$this->backend->delete( $server_key );
							$stored = $this->backend->add( $server_key, $payload, $ttl );
						}
					}
					if ( $stored ) {
						$this->cache[ $group ][ $id ] = $this->copy( $data );
						return true;
					}
					// Taken by another request a moment ago, or refused by the server: not added either way.
					return false;
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		} else {
			$this->note_unreached( $group );
		}

		if ( isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] ) ) {
			return false;
		}
		$this->cache[ $group ][ $id ] = $this->copy( $data );
		return true;
	}

	/**
	 * Replace an existing entry.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Group.
	 * @param int        $expire Seconds.
	 * @return bool
	 */
	public function replace( $key, $data, $group = 'default', $expire = 0 ) {
		$group = $group ? $group : 'default';
		if ( ! $this->valid_key( $key ) || ! $this->exists( $key, $group ) ) {
			return false;
		}
		return $this->set( $key, $data, $group, $expire );
	}

	/**
	 * Store several entries, in one round trip where the backend allows.
	 *
	 * @param array  $data   Key => value.
	 * @param string $group  Group.
	 * @param int    $expire Seconds.
	 * @return bool[]
	 */
	public function set_multiple( array $data, $group = 'default', $expire = 0 ) {
		$group  = $group ? $group : 'default';
		$result = array();
		$items  = array();
		$ttl    = $this->ttl_for( $expire );

		foreach ( $data as $key => $value ) {
			if ( ! $this->valid_key( $key ) ) {
				$result[ $key ] = false;
				continue;
			}
			$this->cache[ $group ][ $this->id( $key, $group ) ] = $this->copy( $value );
			$result[ $key ]                                     = true;
			if ( ! $this->persistent( $group ) ) {
				$this->note_unreached( $group );
			}
		}

		if ( $this->persistent( $group ) ) {
			try {
				$drop = array();
				foreach ( $data as $key => $value ) {
					if ( ! $this->valid_key( $key ) ) {
						continue;
					}
					$server_key = $this->server_key( $key, $group );
					$payload    = $this->payload( $value, $ttl, $server_key );
					if ( null === $payload ) {
						$drop[] = $server_key;
					} else {
						$items[ $server_key ] = $payload;
					}
				}
				if ( $items ) {
					foreach ( $this->backend->set_many( $items, $ttl ) as $server_key => $accepted ) {
						if ( ! $accepted ) {
							$drop[] = $server_key;
						}
					}
				}
				if ( $drop ) {
					$this->backend->delete_many( $drop );
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		}
		return $result;
	}

	/**
	 * Add several entries.
	 *
	 * @param array  $data   Key => value.
	 * @param string $group  Group.
	 * @param int    $expire Seconds.
	 * @return bool[]
	 */
	public function add_multiple( array $data, $group = 'default', $expire = 0 ) {
		$result = array();
		foreach ( $data as $key => $value ) {
			$result[ $key ] = $this->add( $key, $value, $group, $expire );
		}
		return $result;
	}

	/**
	 * Delete an entry.
	 *
	 * @param int|string $key        Key.
	 * @param string     $group      Group.
	 * @param bool       $deprecated Unused.
	 * @return bool
	 */
	public function delete( $key, $group = 'default', $deprecated = false ) {
		unset( $deprecated ); // Part of core's signature.
		$group = $group ? $group : 'default';
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$id     = $this->id( $key, $group );
		$exists = isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] );
		unset( $this->cache[ $group ][ $id ] );

		if ( $this->persistent( $group ) ) {
			try {
				$removed = $this->backend->delete( $this->server_key( $key, $group ) );
				$exists  = $exists || $removed;
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		} else {
			$this->note_unreached( $group );
		}
		return $exists;
	}

	/**
	 * Delete several entries, in one round trip where the backend allows.
	 *
	 * @param array  $keys  Keys.
	 * @param string $group Group.
	 * @return bool[]
	 */
	public function delete_multiple( array $keys, $group = 'default' ) {
		$group  = $group ? $group : 'default';
		$result = array();
		$server = array();

		foreach ( $keys as $key ) {
			if ( ! $this->valid_key( $key ) ) {
				continue;
			}
			$id = $this->id( $key, $group );

			$result[ $key ] = isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] );
			unset( $this->cache[ $group ][ $id ] );
		}

		if ( $this->persistent( $group ) ) {
			try {
				foreach ( array_keys( $result ) as $key ) {
					$server[ $key ] = $this->server_key( $key, $group );
				}
				if ( $server ) {
					$removed = $this->backend->delete_many( array_values( $server ) );
					foreach ( $server as $key => $server_key ) {
						$result[ $key ] = $result[ $key ] || ! empty( $removed[ $server_key ] );
					}
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		} else {
			$this->note_unreached( $group );
		}
		return $result;
	}

	/**
	 * Add to a numeric entry.
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Amount.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	public function incr( $key, $offset = 1, $group = 'default' ) {
		$group = $group ? $group : 'default';
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$value = $this->get( $key, $group, true, $found );
		if ( ! $found ) {
			return false;
		}
		$value = is_numeric( $value ) ? (int) $value : 0;
		$value = max( 0, $value + (int) $offset );

		// Keep the time the entry has left; storing it again with the default would stretch a short-lived counter.
		$remaining = 0;
		if ( $this->persistent( $group ) ) {
			try {
				$server_key = $this->server_key( $key, $group );
				$raw        = $this->backend->get( $server_key );
				if ( null !== $raw ) {
					$this->decode( $raw, $server_key, $valid, $expiry );
					if ( $valid && $expiry > time() ) {
						$remaining = $expiry - time();
					}
				}
			} catch ( Throwable $e ) {
				$this->fail( $e );
			}
		}
		$this->set( $key, $value, $group, $remaining );
		return $value;
	}

	/**
	 * Subtract from a numeric entry.
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Amount.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	public function decr( $key, $offset = 1, $group = 'default' ) {
		return $this->incr( $key, - (int) $offset, $group );
	}

	/**
	 * Remove everything, in memory and on the server.
	 *
	 * @return bool False when the server could not be told.
	 */
	public function flush() {
		$this->cache         = array();
		$this->tokens        = array();
		$this->tokens_loaded = false;
		if ( null === $this->backend ) {
			$this->note_unreached();
			return true;
		}
		try {
			$this->backend->flush_all();
			if ( ! $this->backend->set( $this->token_key( 'all' ), bin2hex( random_bytes( 6 ) ), 0 ) ) {
				$this->mark_dirty();
				return false;
			}
		} catch ( Throwable $e ) {
			$this->fail( $e );
			return false;
		}
		return true;
	}

	/**
	 * Remove the in-memory layer only.
	 *
	 * @return bool
	 */
	public function flush_runtime() {
		$this->cache = array();
		return true;
	}

	/**
	 * Remove one group, for all sites.
	 *
	 * @param string $group Group.
	 * @return bool False when the server could not be told.
	 */
	public function flush_group( $group ) {
		$group = $group ? $group : 'default';
		unset( $this->cache[ $group ] );
		if ( ! $this->persistent( $group ) ) {
			$this->note_unreached( $group );
			return true;
		}
		try {
			if ( ! $this->backend->set( $this->token_key( 'g:' . $group ), bin2hex( random_bytes( 6 ) ), 0 ) ) {
				$this->mark_dirty();
				return false;
			}
			$this->register_group( $group );
		} catch ( Throwable $e ) {
			$this->fail( $e );
			return false;
		}
		$this->tokens        = array();
		$this->tokens_loaded = false;
		return true;
	}

	/**
	 * Add a group to the list of groups that have a token of their own, checking that the entry stuck.
	 *
	 * @param string $group Group.
	 * @return void
	 */
	private function register_group( $group ) {
		$list = $this->token_key( 'groups' );
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$groups = $this->decode_groups( $this->backend->get( $list ) );
			if ( in_array( $group, $groups, true ) ) {
				return;
			}
			$groups[] = $group;
			$this->backend->set( $list, wp_json_encode( $groups ), 0 );
		}
	}

	/**
	 * Print request statistics.
	 *
	 * @return void
	 */
	public function stats() {
		echo '<p><strong>Cache Hits:</strong> ' . (int) $this->cache_hits . '<br><strong>Cache Misses:</strong> ' . (int) $this->cache_misses . '</p>';
	}
}

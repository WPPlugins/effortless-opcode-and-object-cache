<?php
/**
 * File backend of the object cache drop-in.
 *
 * The plugin joins this file with the others in this folder into wp-content/object-cache.php.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Files in a folder under wp-content/cache, for servers with no cache extension.
 *
 * Each entry is one file that starts with a PHP exit statement, so a web server that
 * ignores the folder's access rules still cannot show its contents. Folders and files are
 * readable by the PHP user only.
 */
class ELOOC_File_Backend extends ELOOC_Backend {

	/**
	 * First line of every entry file.
	 */
	private const HEADER = "<?php exit; ?>\n";

	/**
	 * Cache folder, with a trailing slash.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Prepare the folder.
	 *
	 * @param array $config Settings.
	 * @throws Exception When the folder cannot be used.
	 */
	public function __construct( array $config ) {
		$base = ! empty( $config['file_dir'] ) ? (string) $config['file_dir'] : WP_CONTENT_DIR . '/cache/elooc-' . substr( md5( (string) $config['salt'] ), 0, 8 );

		$this->dir = rtrim( $base, '/\\' ) . '/';
		if ( ! ELOOC_Files::make_dir( $this->dir ) ) {
			throw new Exception( 'The cache folder could not be created.' );
		}
		if ( ! ELOOC_Files::writable( $this->dir ) ) {
			throw new Exception( 'The cache folder is not writable.' );
		}
		if ( ! file_exists( $this->dir . 'index.php' ) ) {
			ELOOC_Files::write( $this->dir . 'index.php', "<?php\n// Silence is golden.\n" );
			ELOOC_Files::write( $this->dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		$this->maybe_collect_garbage();
	}

	/**
	 * Clean part of the folder when the last cleaning is more than five minutes old.
	 *
	 * A stamp file keeps the time and the next shard to clean. Each run stops after a fraction of a
	 * second, and the next one carries on, so no request is held up for long.
	 *
	 * @return void
	 */
	private function maybe_collect_garbage() {
		$stamp = $this->dir . 'gc.stamp';
		if ( file_exists( $stamp ) && filemtime( $stamp ) > time() - 300 ) {
			return;
		}
		$start = (int) ELOOC_Files::read( $stamp ) % 256;
		ELOOC_Files::write( $stamp, (string) $start ); // Claims this run: other requests see a fresh stamp.
		$done = $this->collect_garbage( $start, microtime( true ) + 0.15 );
		ELOOC_Files::write( $stamp, (string) ( ( $start + $done ) % 256 ) );
	}

	/**
	 * Server key: a hash, so any logical key is a safe file name.
	 *
	 * @param string $logical Logical key.
	 * @return string
	 */
	public function key( $logical ) {
		return md5( $logical );
	}

	/**
	 * Path of an entry file.
	 *
	 * @param string $key Server key.
	 * @return string
	 */
	private function path( $key ) {
		return $this->dir . substr( $key, 0, 2 ) . '/' . $key . '.php';
	}

	/**
	 * Expiry time written in the header of an entry file, read without loading the payload.
	 *
	 * @param string $path File.
	 * @return int|null Null when the file is missing or damaged, 0 for no expiry.
	 */
	private function expiry_of( $path ) {
		// Only the first two lines are read; a file that is gone, or not an entry, is a normal answer.
		try {
			$file   = new SplFileObject( $path, 'rb' );
			$first  = $file->fgets();
			$second = $file->fgets();
		} catch ( Exception $e ) {
			return null;
		}
		return self::HEADER === $first ? (int) $second : null;
	}

	/**
	 * Read an entry file.
	 *
	 * @param string $path File.
	 * @return string|null Payload, null when missing, damaged or expired.
	 */
	private function read( $path ) {
		$raw = file_exists( $path ) ? ELOOC_Files::read( $path ) : false;
		if ( false === $raw || 0 !== strpos( $raw, self::HEADER ) ) {
			return null;
		}
		$newline = strpos( $raw, "\n", strlen( self::HEADER ) );
		if ( false === $newline ) {
			return null;
		}
		$expiry = (int) substr( $raw, strlen( self::HEADER ), $newline - strlen( self::HEADER ) );
		if ( $expiry > 0 && $expiry < time() ) {
			ELOOC_Files::delete( $path );
			return null;
		}
		return substr( $raw, $newline + 1 );
	}

	/**
	 * File contents for a payload.
	 *
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds, 0 for no expiry.
	 * @return string
	 */
	private function pack( $data, $ttl ) {
		return self::HEADER . ( $ttl > 0 ? time() + $ttl : 0 ) . "\n" . $data;
	}

	/**
	 * Make sure the shard folder of a path exists.
	 *
	 * @param string $path Entry file.
	 * @return void
	 */
	private function shard( $path ) {
		$folder = dirname( $path );
		ELOOC_Files::make_dir( $folder );
	}

	/**
	 * Read one value.
	 *
	 * @param string $key Server key.
	 * @return string|null
	 */
	public function get( $key ) {
		return $this->read( $this->path( $key ) );
	}

	/**
	 * Read many values.
	 *
	 * @param string[] $keys Server keys.
	 * @return array
	 */
	public function get_many( array $keys ) {
		$found = array();
		foreach ( $keys as $key ) {
			$value = $this->read( $this->path( $key ) );
			if ( null !== $value ) {
				$found[ $key ] = $value;
			}
		}
		return $found;
	}

	/**
	 * Whether a live entry exists, judged from its header only.
	 *
	 * @param string $key Server key.
	 * @return bool
	 */
	public function exists( $key ) {
		$expiry = $this->expiry_of( $this->path( $key ) );
		return null !== $expiry && ( 0 === $expiry || $expiry >= time() );
	}

	/**
	 * Store a value: write a temporary file, then rename it over the entry.
	 *
	 * @param string $key  Server key.
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds.
	 * @return bool
	 * @throws Exception When the folder is not writable.
	 */
	public function set( $key, $data, $ttl ) {
		$path = $this->path( $key );
		$this->shard( $path );
		$temp = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( ! ELOOC_Files::write( $temp, $this->pack( $data, $ttl ) ) ) {
			throw new Exception( 'The cache folder is not writable.' );
		}
		// The temporary file is complete, so a reader sees the old entry, no entry (a miss) or the new one, never half of it.
		if ( ! ELOOC_Files::move( $temp, $path ) ) {
			ELOOC_Files::delete( $temp );
			return false;
		}
		return true;
	}

	/**
	 * Create a lock file, which only one process at a time can do.
	 *
	 * Opening a file in mode 'x' fails when it exists. A lock left behind by a process that died is
	 * taken over after ten seconds.
	 *
	 * @param string $lock Lock file.
	 * @return bool Whether this process now holds the lock.
	 */
	private function lock( $lock ) {
		if ( file_exists( $lock ) && filemtime( $lock ) < time() - 10 ) {
			ELOOC_Files::delete( $lock );
		}
		try {
			new SplFileObject( $lock, 'x' );
			return true;
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Store a value only if no live entry exists.
	 *
	 * Two requests that add the same key at once cannot both succeed: the one that holds the lock
	 * file checks the entry and writes it, the other is told that the key is taken.
	 *
	 * @param string $key  Server key.
	 * @param string $data Payload.
	 * @param int    $ttl  Seconds.
	 * @return bool
	 * @throws Exception When the folder is not writable.
	 */
	public function add( $key, $data, $ttl ) {
		$path = $this->path( $key );
		$this->shard( $path );
		$lock = $path . '.lock.tmp';
		if ( ! $this->lock( $lock ) ) {
			return false;
		}
		try {
			if ( file_exists( $path ) ) {
				if ( null !== $this->read( $path ) ) {
					return false;
				}
				ELOOC_Files::delete( $path ); // Expired or damaged.
			}
			return $this->set( $key, $data, $ttl );
		} finally {
			ELOOC_Files::delete( $lock );
		}
	}

	/**
	 * Delete a value.
	 *
	 * @param string $key Server key.
	 * @return bool Whether the entry existed.
	 */
	public function delete( $key ) {
		return ELOOC_Files::delete( $this->path( $key ) );
	}

	/**
	 * Move every shard folder aside; the garbage collection deletes them bit by bit.
	 *
	 * @return void
	 */
	public function flush_all() {
		$trash = $this->dir . 'trash-' . bin2hex( random_bytes( 3 ) );
		if ( ! ELOOC_Files::make_dir( $trash ) ) {
			return;
		}
		foreach ( (array) scandir( $this->dir ) as $entry ) {
			if ( 1 === preg_match( '/^[0-9a-f]{2}$/', $entry ) && is_dir( $this->dir . $entry ) ) {
				ELOOC_Files::move( $this->dir . $entry, $trash . '/' . $entry );
			}
		}
		ELOOC_Files::touch( $this->dir . 'gc.stamp', time() - 400 ); // The next request starts removing them.
	}

	/**
	 * Delete a folder's files until a deadline.
	 *
	 * @param string $folder   Folder.
	 * @param float  $deadline Time to stop, as microtime(true).
	 * @return bool Whether the folder is gone.
	 */
	private function remove_tree( $folder, $deadline ) {
		foreach ( (array) scandir( $folder ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			if ( microtime( true ) > $deadline ) {
				return false;
			}
			$child = $folder . '/' . $entry;
			if ( is_dir( $child ) ) {
				$this->remove_tree( $child, $deadline );
			} else {
				ELOOC_Files::delete( $child );
			}
		}
		return ELOOC_Files::remove_dir( $folder );
	}

	/**
	 * Delete expired entries, abandoned temporary files and moved-aside folders, until a deadline.
	 *
	 * @param int   $first    First shard number, 0 to 255.
	 * @param float $deadline Time to stop, as microtime(true).
	 * @return int How many shards were cleaned.
	 */
	private function collect_garbage( $first, $deadline ) {
		foreach ( (array) glob( $this->dir . 'trash-*', GLOB_ONLYDIR ) as $trash ) {
			if ( ! $this->remove_tree( $trash, $deadline ) ) {
				return 0;
			}
		}
		$done = 0;
		while ( $done < 256 && microtime( true ) < $deadline ) {
			$folder = $this->dir . sprintf( '%02x', ( $first + $done ) % 256 ) . '/';
			foreach ( (array) ( is_dir( $folder ) ? scandir( $folder ) : array() ) as $name ) {
				$file = $folder . $name;
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				if ( '.tmp' === substr( $name, -4 ) ) {
					if ( is_file( $file ) && filemtime( $file ) < time() - HOUR_IN_SECONDS ) {
						ELOOC_Files::delete( $file );
					}
					continue;
				}
				$expiry = $this->expiry_of( $file );
				if ( null === $expiry || ( $expiry > 0 && $expiry < time() ) ) {
					ELOOC_Files::delete( $file );
				}
			}
			++$done;
		}
		return $done;
	}
}

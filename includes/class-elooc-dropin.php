<?php
/**
 * Object cache drop-in management.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds, installs, updates and removes wp-content/object-cache.php.
 */
final class ELOOC_Dropin {

	/**
	 * Marker that identifies a drop-in written by this plugin.
	 */
	private const MARKER = 'ELOOC-DROPIN: yes';

	/**
	 * Files in dropin/ that hold the classes, in the order they are joined into the drop-in.
	 */
	private const CLASS_FILES = array(
		'class-elooc-backend',
		'class-elooc-redis-backend',
		'class-elooc-memcached-backend',
		'class-elooc-apcu-backend',
		'class-elooc-files',
		'class-elooc-file-backend',
		'class-wp-object-cache',
	);

	/**
	 * Capability that manages the drop-in.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Path of the installed drop-in.
	 *
	 * @return string
	 */
	public static function path(): string {
		return WP_CONTENT_DIR . '/object-cache.php';
	}

	/**
	 * PHP source of a value that holds only strings and integers.
	 *
	 * @param array $config Drop-in settings.
	 * @return string
	 */
	private static function literal( array $config ): string {
		$lines = array();
		foreach ( $config as $key => $value ) {
			$text    = is_int( $value ) ? (string) $value : "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
			$lines[] = "\t'" . $key . "' => " . $text . ',';
		}
		return "array(\n" . implode( "\n", $lines ) . "\n)";
	}

	/**
	 * The drop-in source with the settings filled in.
	 *
	 * @param array $config Drop-in settings.
	 * @return string
	 */
	public static function build( array $config ): string {
		$template = ELOOC_Filesystem::read( ELOOC_DIR . 'dropin/object-cache.php' );
		if ( '' === $template ) {
			return '';
		}

		// The classes live in files of their own in the plugin; the drop-in is one file.
		$classes = '';
		foreach ( self::CLASS_FILES as $name ) {
			$code = ELOOC_Filesystem::read( ELOOC_DIR . 'dropin/' . $name . '.php' );
			if ( '' === $code ) {
				return '';
			}
			$classes .= trim( (string) preg_replace( '/\A<\?php.*?exit;\s*\}/s', '', $code, 1 ) ) . "\n\n";
		}

		$literal = self::literal( $config );
		$source  = (string) preg_replace_callback(
			'#// ELOOC_CONFIG_BEGIN\..*?// ELOOC_CONFIG_END\.#s',
			static function () use ( $literal ) {
				return "// ELOOC_CONFIG_BEGIN.\n\$GLOBALS['elooc_config'] = " . $literal . ";\n// ELOOC_CONFIG_END.";
			},
			$template,
			1
		);
		return str_replace( '// ELOOC_CLASSES.', rtrim( $classes ), $source );
	}

	/**
	 * State of wp-content/object-cache.php: none, ours or foreign.
	 *
	 * @return string
	 */
	public static function state(): string {
		if ( ! ELOOC_Filesystem::exists( self::path() ) ) {
			return 'none';
		}
		return false !== strpos( substr( ELOOC_Filesystem::read( self::path() ), 0, 2000 ), self::MARKER ) ? 'ours' : 'foreign';
	}

	/**
	 * Write the drop-in.
	 *
	 * @param array $settings Plugin settings.
	 * @return string|WP_Error The backend in use, or an error.
	 */
	public static function install( array $settings ) {
		if ( 'foreign' === self::state() ) {
			return new WP_Error( 'elooc_foreign', __( 'Another plugin or the host has already installed wp-content/object-cache.php. It was left untouched; remove it first if you want to use this plugin.', 'effortless-opcode-and-object-cache' ) );
		}

		$backend = (string) $settings['backend'];
		if ( 'auto' === $backend ) {
			$backend = ELOOC_Tester::detect( $settings );
			if ( '' === $backend ) {
				return new WP_Error( 'elooc_none', __( 'No usable cache server was found. Install the Redis, Memcached or APCu PHP extension and start the server, then try again.', 'effortless-opcode-and-object-cache' ) );
			}
		} else {
			$result = ELOOC_Tester::test( $backend, $settings );
			if ( true !== $result ) {
				return new WP_Error( 'elooc_test', $result );
			}
		}

		// The settings are stored only now that the server has answered, so a mistyped host never reaches the live drop-in.
		$stored     = ELOOC_Config::get();
		$connection = self::connection_signature( ELOOC_Config::for_dropin( $settings, $backend ) );
		$unchanged  = 'ours' === self::state() && $backend === (string) $stored['installed'] && $connection === (string) $stored['conn_sig'];
		ELOOC_Config::update( array_diff_key( $settings, array_flip( array( 'salt', 'secret', 'installed', 'sync_sig', 'conn_sig', 'sync_retry' ) ) ) );

		if ( ! $unchanged ) {
			// New keys and signatures: whatever an earlier installation left on a cache server, or in the
			// cache folder, can never be read again, so no stale entry comes back to life. Changing only
			// the maximum age needs no new keys.
			self::purge_file_cache();
			ELOOC_Config::rotate_keys();
		}
		$config = ELOOC_Config::for_dropin( ELOOC_Config::get(), $backend );

		$source = self::build( $config );
		if ( '' === $source || ! ELOOC_Filesystem::write( self::path(), $source, 0600 ) ) {
			return new WP_Error( 'elooc_write', __( 'wp-content/object-cache.php could not be written. Check that PHP may write to the wp-content folder.', 'effortless-opcode-and-object-cache' ) );
		}

		ELOOC_Config::update(
			array(
				'installed'  => $backend,
				'sync_sig'   => self::signature( $config ),
				'conn_sig'   => $connection,
				'sync_retry' => 0,
			)
		);
		return $backend;
	}

	/**
	 * Delete the drop-in if this plugin wrote it.
	 *
	 * @return true|WP_Error
	 */
	public static function remove() {
		$state = self::state();
		if ( 'foreign' === $state ) {
			return new WP_Error( 'elooc_foreign', __( 'The installed object-cache.php was not written by this plugin, so it was left in place.', 'effortless-opcode-and-object-cache' ) );
		}
		if ( 'ours' === $state && ! ELOOC_Filesystem::delete( self::path() ) ) {
			return new WP_Error( 'elooc_delete', __( 'wp-content/object-cache.php could not be deleted. Delete it by hand.', 'effortless-opcode-and-object-cache' ) );
		}
		self::purge_file_cache();
		ELOOC_Config::update(
			array(
				'installed' => '',
				'sync_sig'  => '',
				'conn_sig'  => '',
			)
		);
		return true;
	}

	/**
	 * Delete the folders the file backend wrote under wp-content/cache.
	 *
	 * @return void
	 */
	public static function purge_file_cache(): void {
		foreach ( (array) glob( WP_CONTENT_DIR . '/cache/elooc-*', GLOB_ONLYDIR ) as $folder ) {
			ELOOC_Filesystem::delete_dir( $folder );
		}
	}

	/**
	 * Fingerprint of what the drop-in is built from: the plugin version and its settings.
	 *
	 * @param array $config Drop-in settings.
	 * @return string
	 */
	private static function signature( array $config ): string {
		return md5( ELOOC_VERSION . '|' . wp_json_encode( $config ) );
	}

	/**
	 * Fingerprint of what decides which server the drop-in talks to: everything except the keys and the maximum age.
	 *
	 * @param array $config Drop-in settings.
	 * @return string
	 */
	private static function connection_signature( array $config ): string {
		return md5( (string) wp_json_encode( array_diff_key( $config, array_flip( array( 'salt', 'secret', 'ttl' ) ) ) ) );
	}

	/**
	 * Bring an installed drop-in up to date with the plugin and its settings.
	 *
	 * @return void
	 */
	public static function sync(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$settings = ELOOC_Config::get();
		if ( '' === (string) $settings['installed'] ) {
			return;
		}
		if ( (int) $settings['sync_retry'] > time() ) {
			return; // The last write failed a moment ago; do not retry on every admin page.
		}
		$config    = ELOOC_Config::for_dropin( $settings, (string) $settings['installed'] );
		$signature = self::signature( $config );
		// Nothing changed since the drop-in was written: no need to read any file.
		if ( $signature === (string) $settings['sync_sig'] && ELOOC_Filesystem::exists( self::path() ) ) {
			return;
		}
		if ( 'ours' !== self::state() ) {
			return;
		}
		$source = self::build( $config );
		if ( '' !== $source && ELOOC_Filesystem::write( self::path(), $source, 0600 ) ) {
			ELOOC_Config::update(
				array(
					'sync_sig'   => $signature,
					'sync_retry' => 0,
				)
			);
		} else {
			ELOOC_Config::update( array( 'sync_retry' => time() + 300 ) );
		}
	}

	/**
	 * Plugin deactivation: take our drop-in away so the cache does not outlive the plugin.
	 *
	 * @return void
	 */
	public static function on_deactivate(): void {
		self::remove();
	}
}

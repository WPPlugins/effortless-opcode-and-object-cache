<?php
/**
 * Read-only status of OPcache and the object cache.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects what PHP and WordPress report about both caches.
 */
final class ELOOC_Status {

	/**
	 * OPcache state.
	 *
	 * @return array
	 */
	public static function opcache(): array {
		$loaded  = extension_loaded( 'Zend OPcache' ) && function_exists( 'opcache_get_status' );
		$ini_key = 'cli' === PHP_SAPI ? 'opcache.enable_cli' : 'opcache.enable';
		$enabled = $loaded && filter_var( ini_get( $ini_key ), FILTER_VALIDATE_BOOLEAN );
		$data    = array(
			'loaded'  => $loaded,
			'enabled' => $enabled,
			'ini'     => array(
				'opcache.enable'                => (string) ini_get( 'opcache.enable' ),
				'opcache.memory_consumption'    => (string) ini_get( 'opcache.memory_consumption' ),
				'opcache.max_accelerated_files' => (string) ini_get( 'opcache.max_accelerated_files' ),
				'opcache.validate_timestamps'   => (string) ini_get( 'opcache.validate_timestamps' ),
				'opcache.revalidate_freq'       => (string) ini_get( 'opcache.revalidate_freq' ),
			),
			'stats'   => array(),
		);

		if ( $enabled ) {
			$status = self::opcache_api_allowed() ? opcache_get_status( false ) : false;
			if ( is_array( $status ) ) {
				$data['stats'] = array(
					'used_memory'    => (int) ( $status['memory_usage']['used_memory'] ?? 0 ),
					'free_memory'    => (int) ( $status['memory_usage']['free_memory'] ?? 0 ),
					'cached_scripts' => (int) ( $status['opcache_statistics']['num_cached_scripts'] ?? 0 ),
					'hit_rate'       => (float) ( $status['opcache_statistics']['opcache_hit_rate'] ?? 0 ),
					'full'           => ! empty( $status['cache_full'] ),
				);
			}
		}
		return $data;
	}

	/**
	 * Whether opcache.restrict_api lets the running script call the OPcache functions.
	 *
	 * A restricted call raises a warning, so it is not made.
	 *
	 * @return bool
	 */
	public static function opcache_api_allowed(): bool {
		if ( ! function_exists( 'opcache_get_status' ) || ! function_exists( 'opcache_invalidate' ) ) {
			return false;
		}
		$restrict = (string) ini_get( 'opcache.restrict_api' );
		if ( '' === $restrict ) {
			return true;
		}
		$included = get_included_files();
		return isset( $included[0] ) && 0 === strpos( $included[0], $restrict );
	}

	/**
	 * Object cache state.
	 *
	 * @return array
	 */
	public static function object_cache(): array {
		global $wp_object_cache;
		$info = is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'elooc_info' ) ? $wp_object_cache->elooc_info() : array();

		return array(
			'persistent' => wp_using_ext_object_cache(),
			'dropin'     => ELOOC_Dropin::state(),
			'info'       => $info,
			'available'  => array(
				'redis'     => ELOOC_Tester::extension_loaded( 'redis' ),
				'memcached' => ELOOC_Tester::extension_loaded( 'memcached' ),
				'apcu'      => ELOOC_Tester::extension_loaded( 'apcu' ),
			),
		);
	}
}

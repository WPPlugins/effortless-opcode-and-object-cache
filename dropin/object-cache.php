<?php
/**
 * Persistent object cache drop-in.
 *
 * Written by the EffortLess Opcode and Object Cache plugin. Do not edit: the plugin
 * rewrites this file when its settings change.
 *
 * ELOOC-DROPIN: yes
 * ELOOC-DROPIN-VERSION: 1.0.3
 *
 * Entries are stored in Redis, Memcached, APCu or files. If the backend cannot be reached
 * the cache keeps working for the current request only, like WordPress without a
 * persistent cache.
 *
 * @package ELOOC_Object_Cache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ELOOC_CONFIG_BEGIN.
$GLOBALS['elooc_config'] = array(
	'backend' => 'none',
	'salt'    => 'unconfigured',
	'secret'  => 'unconfigured',
	'ttl'     => 604800,
);
// ELOOC_CONFIG_END.

// ELOOC_CLASSES.

/**
 * Create the cache object.
 *
 * @return void
 */
function wp_cache_init() {
	global $wp_object_cache, $elooc_config;
	$wp_object_cache = new WP_Object_Cache( $elooc_config ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Creating core's own $wp_object_cache is what an object-cache.php drop-in is for.
}

/**
 * Add an entry if it does not exist.
 *
 * @param int|string $key    Key.
 * @param mixed      $data   Value.
 * @param string     $group  Group.
 * @param int        $expire Seconds.
 * @return bool
 */
function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
	global $wp_object_cache;
	return $wp_object_cache->add( $key, $data, $group, (int) $expire );
}

/**
 * Add several entries.
 *
 * @param array  $data   Key => value.
 * @param string $group  Group.
 * @param int    $expire Seconds.
 * @return bool[]
 */
function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
	global $wp_object_cache;
	return $wp_object_cache->add_multiple( $data, $group, $expire );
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
function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
	global $wp_object_cache;
	return $wp_object_cache->replace( $key, $data, $group, (int) $expire );
}

/**
 * Store an entry.
 *
 * @param int|string $key    Key.
 * @param mixed      $data   Value.
 * @param string     $group  Group.
 * @param int        $expire Seconds.
 * @return bool
 */
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	global $wp_object_cache;
	return $wp_object_cache->set( $key, $data, $group, (int) $expire );
}

/**
 * Store several entries.
 *
 * @param array  $data   Key => value.
 * @param string $group  Group.
 * @param int    $expire Seconds.
 * @return bool[]
 */
function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
	global $wp_object_cache;
	return $wp_object_cache->set_multiple( $data, $group, $expire );
}

/**
 * Read an entry.
 *
 * @param int|string $key   Key.
 * @param string     $group Group.
 * @param bool       $force Skip the runtime layer.
 * @param bool       $found Set to whether the entry exists.
 * @return mixed
 */
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	global $wp_object_cache;
	return $wp_object_cache->get( $key, $group, $force, $found );
}

/**
 * Read several entries.
 *
 * @param array  $keys  Keys.
 * @param string $group Group.
 * @param bool   $force Skip the runtime layer.
 * @return array
 */
function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
	global $wp_object_cache;
	return $wp_object_cache->get_multiple( $keys, $group, $force );
}

/**
 * Delete an entry.
 *
 * @param int|string $key   Key.
 * @param string     $group Group.
 * @return bool
 */
function wp_cache_delete( $key, $group = '' ) {
	global $wp_object_cache;
	return $wp_object_cache->delete( $key, $group );
}

/**
 * Delete several entries.
 *
 * @param array  $keys  Keys.
 * @param string $group Group.
 * @return bool[]
 */
function wp_cache_delete_multiple( array $keys, $group = '' ) {
	global $wp_object_cache;
	return $wp_object_cache->delete_multiple( $keys, $group );
}

/**
 * Increase a numeric entry.
 *
 * @param int|string $key    Key.
 * @param int        $offset Amount.
 * @param string     $group  Group.
 * @return int|false
 */
function wp_cache_incr( $key, $offset = 1, $group = '' ) {
	global $wp_object_cache;
	return $wp_object_cache->incr( $key, $offset, $group );
}

/**
 * Decrease a numeric entry.
 *
 * @param int|string $key    Key.
 * @param int        $offset Amount.
 * @param string     $group  Group.
 * @return int|false
 */
function wp_cache_decr( $key, $offset = 1, $group = '' ) {
	global $wp_object_cache;
	return $wp_object_cache->decr( $key, $offset, $group );
}

/**
 * Remove everything.
 *
 * @return bool
 */
function wp_cache_flush() {
	global $wp_object_cache;
	return $wp_object_cache->flush();
}

/**
 * Remove the in-memory layer.
 *
 * @return bool
 */
function wp_cache_flush_runtime() {
	global $wp_object_cache;
	return $wp_object_cache->flush_runtime();
}

/**
 * Remove one group.
 *
 * @param string $group Group.
 * @return bool
 */
function wp_cache_flush_group( $group ) {
	global $wp_object_cache;
	return $wp_object_cache->flush_group( $group );
}

/**
 * Whether a cache feature is supported.
 *
 * @param string $feature Feature name.
 * @return bool
 */
function wp_cache_supports( $feature ) {
	return in_array(
		$feature,
		array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ),
		true
	);
}

/**
 * Close the cache.
 *
 * @return bool
 */
function wp_cache_close() {
	return true;
}

/**
 * Register groups shared by all sites.
 *
 * @param string|string[] $groups Groups.
 * @return void
 */
function wp_cache_add_global_groups( $groups ) {
	global $wp_object_cache;
	$wp_object_cache->add_global_groups( $groups );
}

/**
 * Register groups kept only in memory.
 *
 * @param string|string[] $groups Groups.
 * @return void
 */
function wp_cache_add_non_persistent_groups( $groups ) {
	global $wp_object_cache;
	$wp_object_cache->add_non_persistent_groups( $groups );
}

/**
 * Follow a site switch.
 *
 * @param int $blog_id Site ID.
 * @return void
 */
function wp_cache_switch_to_blog( $blog_id ) {
	global $wp_object_cache;
	$wp_object_cache->switch_to_blog( $blog_id );
}

/**
 * Reset the cache (deprecated in WordPress).
 *
 * @return void
 */
function wp_cache_reset() {
	_deprecated_function( __FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()' );
	global $wp_object_cache;
	$wp_object_cache->flush_runtime();
}

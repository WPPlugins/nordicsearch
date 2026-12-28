<?php
/**
 * Keeps a long indexing run inside PHP's memory limit: WordPress' in-memory object cache grows with every product,
 * term and meta row that is read, and nothing else ever empties it during one request.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Memory {

	/**
	 * Empty the in-memory (per request) object cache. A persistent object cache (Redis, Memcached) is not deleted from or invalidated:
	 * only its runtime layer is emptied, and only when the cache implementation says it can do that. Otherwise the
	 * caches of the given products are cleaned one by one.
	 *
	 * @param int[] $post_ids Products just read (used only when the runtime cache cannot be flushed).
	 */
	public static function relax( array $post_ids = array() ) {
		if ( self::flushRuntime() ) {
			return;
		}
		foreach ( $post_ids as $id ) {
			clean_post_cache( (int) $id );
		}
	}

	/** @var bool|null Tests only: force the answer of supportsRuntimeFlush(). */
	public static $assume_flush = null;

	/** @var bool|null Tests only: replaces the result of wp_cache_flush_runtime() (no flush happens). */
	public static $flush_result = null;

	/**
	 * Can the runtime layer of the object cache be emptied without touching a persistent store? True for the default
	 * (non persistent) cache and for persistent caches that report flush_runtime support.
	 *
	 * @return bool
	 */
	public static function supportsRuntimeFlush() {
		if ( null !== self::$assume_flush ) {
			return (bool) self::$assume_flush;
		}
		return function_exists( 'wp_cache_flush_runtime' ) && ( ! wp_using_ext_object_cache() || ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) );
	}

	/**
	 * Empty only the runtime (per request) layer of the object cache. Never a deletion, invalidation or cache swap in a
	 * persistent store (ordinary read-through on a cache miss still happens afterwards).
	 *
	 * @return bool The result of wp_cache_flush_runtime(); false when it is not supported (Redis, Memcached without
	 *              flush_runtime support) or the call itself failed. Nothing is deleted or invalidated in that case.
	 */
	public static function flushRuntime() {
		if ( ! self::supportsRuntimeFlush() || ! function_exists( 'wp_cache_flush_runtime' ) ) {
			return false;
		}
		if ( null !== self::$flush_result ) {
			return (bool) self::$flush_result; // Tests only.
		}
		return (bool) wp_cache_flush_runtime();
	}
}

<?php
/**
 * Rate limit per client for the public search entry points (REST autocomplete and the product results page).
 *
 * Fixed window: the start of the window is stored together with the counter and is never renewed by later requests.
 * With a persistent object cache the counter is a single atomic increment; without one it is a transient that keeps
 * its absolute expiry. IPv6 clients are grouped by /64. Forwarded-for headers are ignored unless the site owner
 * lists them with the filter `nordicsearch_trusted_proxy_headers`.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class RateLimit {

	const WINDOW = 60;
	const GROUP  = 'nordicsearch_rl';

	/** Default requests per minute and client. */
	public static function defaultMax( $context ) {
		return 'page' === $context ? 120 : 600;
	}

	/**
	 * Group key of the client (hex). IPv4 as is, IPv6 reduced to its /64 network, empty when unknown.
	 *
	 * The address comes from REMOTE_ADDR. Behind a CDN or proxy every visitor would share one address; the site owner
	 * can name the trusted header(s) (server variable names such as HTTP_CF_CONNECTING_IP) with the filter
	 * `nordicsearch_trusted_proxy_headers`. Off by default, because such headers can be forged by anyone otherwise.
	 */
	public static function client() {
		$ip      = '';
		$headers = (array) apply_filters( 'nordicsearch_trusted_proxy_headers', array() );
		foreach ( $headers as $h ) {
			$h = strtoupper( str_replace( '-', '_', (string) $h ) );
			if ( 0 !== strpos( $h, 'HTTP_' ) ) {
				$h = 'HTTP_' . $h;
			}
			if ( empty( $_SERVER[ $h ] ) ) {
				continue;
			}
			$list = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $h ] ) ) );
			$cand = trim( (string) $list[0] );
			if ( false !== filter_var( $cand, FILTER_VALIDATE_IP ) ) {
				$ip = $cand;
				break;
			}
		}
		if ( '' === $ip && isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		$bin = '' === $ip ? false : @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $bin ) {
			return '';
		}
		if ( 16 === strlen( $bin ) ) {
			if ( "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr( $bin, 0, 12 ) ) {
				$bin = substr( $bin, 12 ); // IPv4-mapped IPv6 address.
			} else {
				$bin = substr( $bin, 0, 8 ); // /64.
			}
		}
		return bin2hex( $bin );
	}

	/**
	 * Count a request and tell whether the client is over the limit.
	 *
	 * @param string $context 'rest' or 'page'.
	 * @return bool True when the request must be refused.
	 */
	public static function limited( $context = 'rest' ) {
		$max = (int) apply_filters( 'nordicsearch_rate_limit', self::defaultMax( $context ), $context );
		if ( $max <= 0 ) {
			return false;
		}
		$key = 'nordicsearch_rl_' . $context . '_' . substr( md5( self::client() ), 0, 16 );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, self::WINDOW ); // The expiry is set once, when the window starts.
			$n = wp_cache_incr( $key, 1, self::GROUP );
			if ( false !== $n ) {
				return (int) $n > $max;
			}
		}
		$now = time();
		$v   = get_transient( $key );
		if ( ! is_array( $v ) || ! isset( $v['s'], $v['n'] ) || $now >= (int) $v['s'] + self::WINDOW ) {
			$v = array(
				's' => $now,
				'n' => 0,
			);
		}
		if ( (int) $v['n'] >= $max ) {
			return true;
		}
		++$v['n'];
		set_transient( $key, $v, max( 1, (int) $v['s'] + self::WINDOW - $now ) );
		return false;
	}
}

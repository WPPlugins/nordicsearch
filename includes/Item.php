<?php
/**
 * Catalog item as the engine sees it (same shape as the catalogs used in the parity tests, see src/hent_katalog.py):
 * id, navn, sku, kort (max 400 chars), besk (max 600 chars), kategorier[], tags[], attributter[], pris, lager.
 * The plugin adds two optional keys: skus[] (parent SKU followed by variation SKUs) and gtins[] (normalised GTINs of the parent and its published variations; only when present).
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Item {

	/**
	 * Normalise a GTIN: spaces and hyphens removed; the result must be 8 to 14 digits, otherwise null.
	 * Kept as a string, so leading zeros survive. No other cleaning, no fuzzy matching.
	 *
	 * @param mixed $v Raw value.
	 * @return string|null
	 */
	public static function gtin( $v ) {
		if ( ! is_scalar( $v ) ) {
			return null;
		}
		$s = preg_replace( '/[\s\-]+/u', '', (string) $v );
		return ( null !== $s && preg_match( '/^[0-9]{8,14}$/', $s ) ) ? $s : null;
	}

	/** Normalise an item to the canonical shape (also used to detect unchanged products). */
	public static function normalize( array $v ) {
		$skus = array();
		if ( isset( $v['skus'] ) && is_array( $v['skus'] ) ) {
			foreach ( $v['skus'] as $s ) {
				$s = trim( (string) $s );
				if ( '' !== $s ) {
					$skus[] = $s;
				}
			}
		} elseif ( isset( $v['sku'] ) && '' !== trim( (string) $v['sku'] ) ) {
			$skus[] = trim( (string) $v['sku'] );
		}
		$list = function ( $k ) use ( $v ) {
			$o = array();
			if ( isset( $v[ $k ] ) && is_array( $v[ $k ] ) ) {
				foreach ( $v[ $k ] as $x ) {
					$o[] = (string) $x;
				}
			}
			return $o;
		};
		$gtins = array();
		if ( isset( $v['gtins'] ) && is_array( $v['gtins'] ) ) {
			foreach ( $v['gtins'] as $x ) {
				$x = self::gtin( $x );
				if ( null !== $x && ! in_array( $x, $gtins, true ) ) {
					$gtins[] = $x;
				}
			}
		}
		$out = array(
			'id'          => (int) $v['id'],
			'navn'        => isset( $v['navn'] ) ? (string) $v['navn'] : '',
			'skus'        => $skus,
			'kort'        => isset( $v['kort'] ) ? (string) $v['kort'] : '',
			'besk'        => isset( $v['besk'] ) ? (string) $v['besk'] : '',
			'kategorier'  => $list( 'kategorier' ),
			'tags'        => $list( 'tags' ),
			'attributter' => $list( 'attributter' ),
			'pris'        => ( isset( $v['pris'] ) && null !== $v['pris'] ) ? round( (float) $v['pris'], 6 ) : null,
			'lager'       => ! empty( $v['lager'] ),
		);
		// Only present when the product has a GTIN, so items without GTIN are byte-identical to before.
		if ( $gtins ) {
			$out['gtins'] = $gtins;
		}
		return $out;
	}

	/** Everything that influences postings (not price and stock). */
	public static function textKey( array $v ) {
		$c = $v;
		unset( $c['pris'], $c['lager'] );
		return wp_json_encode( $c );
	}

	/** Item in the shape Index::__construct expects. */
	public static function forEngine( array $v ) {
		$v['sku'] = $v['skus'] ? $v['skus'][0] : '';
		return $v;
	}
}

<?php
/**
 * Reads catalog items from WooCommerce. Field extraction mirrors src/hent_katalog.py (Store API based) used in all
 * parity tests; differences are listed in readme/report:
 *  - one item per parent product; variable products add their variation SKUs to the SKU field and SKU lookup
 *  - attributes: visible attributes only (taxonomy terms or custom values), like the Store API
 *  - descriptions: tags stripped, shortcodes removed (not executed), short max 400, long max 600 characters
 *  - price: display price (tax setting respected), for variable products the lowest variation price
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class WooItemSource implements ItemSource {

	/** Clean text like hent_katalog.ren(): strip tags, decode entities, collapse whitespace. */
	public static function ren( $t ) {
		$t = (string) $t;
		$t = preg_replace( '/<[^>]+>/', ' ', $t );
		$t = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = preg_replace( '/\s+/u', ' ', $t );
		return trim( (string) $t );
	}

	public function count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type='product' AND post_status='publish'", $wpdb->posts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Published product ids after a cursor, in id order. Reads ids only: no post, term or meta cache is primed here (the caller
	 * primes what it keeps).
	 *
	 * @param string $cursor Last id seen.
	 * @param int    $limit  Max ids.
	 * @param bool   $strict Language slots (D3.3): a failed read throws instead of returning an empty list.
	 * @return int[]
	 */
	public function ids( $cursor, $limit, $strict = false ) {
		global $wpdb;
		if ( ! $strict ) {
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type='product' AND post_status='publish' AND ID>%d ORDER BY ID ASC LIMIT %d", $wpdb->posts, (int) $cursor, (int) $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( isset( $wpdb->ready ) && false === $wpdb->ready ) {
			throw new \RuntimeException( 'NordicSearch product read failed' );
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type='product' AND post_status='publish' AND ID>%d ORDER BY ID ASC LIMIT %d", $wpdb->posts, (int) $cursor, (int) $limit ) );
		if ( false === $r || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			throw new \RuntimeException( 'NordicSearch product read failed' );
		}
		$out = array();
		foreach ( $wpdb->last_result as $o ) {
			$out[] = (int) $o->ID;
		}
		return $out;
	}

	public function next( $cursor, $limit ) {
		$ids   = $this->ids( $cursor, $limit );
		$items = array();
		if ( $ids ) {
			_prime_post_caches( $ids, true, true );
			foreach ( $ids as $id ) {
				$it = $this->load( $id );
				if ( $it ) {
					$items[] = $it;
				}
			}
			// The items are plain arrays now: drop the product objects, terms and meta this batch loaded.
			Memory::relax( $ids );
		}
		return array(
			'items'  => $items,
			'cursor' => $ids ? (string) end( $ids ) : (string) $cursor,
			'done'   => count( $ids ) < $limit,
		);
	}

	public function load( $pid ) {
		$p = $this->indexable( $pid );
		return $p ? $this->extract( $p ) : null;
	}

	/**
	 * The product when it may be indexed (published, visible in search, no password), else null. Cheap compared with extract():
	 * the language source checks this before it asks for a language (D1.2).
	 *
	 * @param int $pid Product id (a variation maps to its parent).
	 * @return \WC_Product|null
	 */
	public function indexable( $pid ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$p = wc_get_product( $pid );
		if ( $p && $p->is_type( 'variation' ) ) {
			$p = wc_get_product( $p->get_parent_id() );
		}
		if ( ! $p || 'publish' !== get_post_status( $p->get_id() ) ) {
			return null;
		}
		if ( ! in_array( $p->get_catalog_visibility(), array( 'visible', 'search' ), true ) ) {
			return null;
		}
		// Password protected products are never indexed: search must not confirm words from their text.
		if ( '' !== (string) get_post_field( 'post_password', $p->get_id() ) ) {
			return null;
		}
		return $p;
	}

	/** @param \WC_Product $p Product. */
	public function extract( $p ) {
		$id   = $p->get_id();
		$skus = array();
		$sku  = (string) $p->get_sku();
		if ( '' !== $sku ) {
			$skus[] = $sku;
		}
		if ( $p->is_type( 'variable' ) ) {
			$children = $p->get_children();
			if ( $children ) {
				global $wpdb;
				$child_ids    = array_map( 'intval', $children );
				$query_args   = array_merge( array( $wpdb->postmeta, $wpdb->posts ), $child_ids );
				// Only published (enabled) variations: a disabled variation is private, and its SKU must not find the parent.
				$rows = $wpdb->get_col( $wpdb->prepare( "SELECT pm.meta_value FROM %i pm INNER JOIN %i v ON v.ID=pm.post_id WHERE pm.meta_key='_sku' AND pm.meta_value<>'' AND v.post_status='publish' AND v.post_type='product_variation' AND pm.post_id IN (" . implode( ',', array_fill( 0, count( $child_ids ), '%d' ) ) . ") ORDER BY pm.post_id", $query_args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				foreach ( $rows as $s ) {
					if ( ! in_array( $s, $skus, true ) ) {
						$skus[] = $s;
					}
				}
			}
		}
		// GTIN (WooCommerce core field _global_unique_id) of the product and its published variations.
		$gtins = array();
		$g     = Item::gtin( method_exists( $p, 'get_global_unique_id' ) ? $p->get_global_unique_id( 'edit' ) : '' );
		if ( null !== $g ) {
			$gtins[] = $g;
		}
		if ( $p->is_type( 'variable' ) ) {
			$children = $p->get_children();
			if ( $children ) {
				global $wpdb;
				// Read straight from postmeta (like variant SKUs) instead of loading every variation object: much cheaper on big
				// variable products. The price is that filters on the getter (woocommerce_product_get_global_unique_id) are not applied to variations.
				$child_ids    = array_map( 'intval', $children );
				$query_args   = array_merge( array( $wpdb->postmeta, $wpdb->posts ), $child_ids );
				$rows         = $wpdb->get_col( $wpdb->prepare( "SELECT pm.meta_value FROM %i pm INNER JOIN %i v ON v.ID=pm.post_id WHERE pm.meta_key='_global_unique_id' AND pm.meta_value<>'' AND v.post_status='publish' AND v.post_type='product_variation' AND pm.post_id IN (" . implode( ',', array_fill( 0, count( $child_ids ), '%d' ) ) . ") ORDER BY pm.post_id", $query_args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				foreach ( $rows as $x ) {
					$x = Item::gtin( $x );
					if ( null !== $x && ! in_array( $x, $gtins, true ) ) {
						$gtins[] = $x;
					}
				}
			}
		}
		$names = function ( $tax ) use ( $id ) {
			$t = get_the_terms( $id, $tax );
			$o = array();
			if ( $t && ! is_wp_error( $t ) ) {
				foreach ( $t as $term ) {
					$o[] = self::ren( $term->name );
				}
			}
			return $o;
		};
		$attrs = array();
		foreach ( $p->get_attributes() as $attr ) {
			if ( ! is_object( $attr ) || ! $attr->get_visible() ) {
				continue;
			}
			if ( $attr->is_taxonomy() ) {
				if ( ! taxonomy_exists( $attr->get_name() ) ) {
					continue;
				}
				foreach ( $names( $attr->get_name() ) as $n ) {
					$attrs[] = $n;
				}
			} else {
				foreach ( (array) $attr->get_options() as $o ) {
					$attrs[] = self::ren( $o );
				}
			}
		}
		$price = null;
		if ( '' !== (string) $p->get_price( 'edit' ) ) {
			$price = $p->is_type( 'variable' ) ? (float) $p->get_variation_price( 'min', true ) : (float) wc_get_price_to_display( $p );
		}
		$out = array(
			'id'          => $id,
			'navn'        => self::ren( $p->get_name() ),
			'skus'        => $skus,
			'kort'        => mb_substr( self::ren( strip_shortcodes( $p->get_short_description() ) ), 0, 400 ),
			'besk'        => mb_substr( self::ren( strip_shortcodes( $p->get_description() ) ), 0, 600 ),
			'kategorier'  => $names( 'product_cat' ),
			'tags'        => $names( 'product_tag' ),
			'attributter' => $attrs,
			'pris'        => $price,
			'lager'       => $p->is_in_stock(),
		);
		if ( $gtins ) {
			$out['gtins'] = $gtins;
		}
		// Only when something listens (NordicSearch Pro): extra text for the three existing text fields. Without a filter the item is untouched.
		if ( has_filter( 'nordicsearch_extra_index_text' ) ) {
			$out = self::with_extra_text( $out, $p );
		}
		return $out;
	}

	/** Maximum extra text a filter may add: characters per value, values per field, characters per product. */
	const EXTRA_VALUE_MAX   = 200;
	const EXTRA_VALUES_MAX  = 40;
	const EXTRA_PRODUCT_MAX = 1000;

	/**
	 * Adds the text a filter returns to the item. Free limits what is accepted: only the keys attr (searchable attribute text,
	 * high weight, also spelling vocabulary), kort (medium) and besk (low), at most 200 characters per value, 40 values per field and 1,000
	 * characters per product. Name, SKU, GTIN, price and stock cannot be changed this way. A failing filter leaves the item as it was.
	 *
	 * @param array       $out Item as extracted.
	 * @param \WC_Product $p   Product.
	 * @return array
	 */
	private static function with_extra_text( array $out, $p ) {
		try {
			$extra = apply_filters( 'nordicsearch_extra_index_text', array(), $p, $out );
		} catch ( \Throwable $e ) {
			return $out;
		}
		if ( ! is_array( $extra ) || ! $extra ) {
			return $out;
		}
		$left = self::EXTRA_PRODUCT_MAX;
		foreach ( array( 'attr', 'kort', 'besk' ) as $field ) {
			if ( empty( $extra[ $field ] ) || ! is_array( $extra[ $field ] ) || $left <= 0 ) {
				continue;
			}
			$vals = array();
			foreach ( $extra[ $field ] as $v ) {
				if ( ! is_string( $v ) && ! is_int( $v ) && ! is_float( $v ) ) {
					continue;
				}
				$v = mb_substr( self::ren( strip_shortcodes( (string) $v ) ), 0, self::EXTRA_VALUE_MAX );
				if ( '' === $v ) {
					continue;
				}
				$v = mb_substr( $v, 0, $left );
				$left -= mb_strlen( $v );
				$vals[] = $v;
				if ( count( $vals ) >= self::EXTRA_VALUES_MAX || $left <= 0 ) {
					break;
				}
			}
			if ( ! $vals ) {
				continue;
			}
			if ( 'attr' === $field ) {
				$out['attributter'] = array_merge( $out['attributter'], $vals );
			} else {
				$out[ $field ] = trim( $out[ $field ] . ' ' . implode( ' ', $vals ) );
			}
		}
		return $out;
	}
}

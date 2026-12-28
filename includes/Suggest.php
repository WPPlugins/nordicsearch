<?php
/**
 * Category and brand suggestions in the dropdown (F3).
 *
 * At most 3 categories and 2 brands whose name matches the query through the engine's own key (Text::nogle) as a
 * prefix. They are shown above the products and never change the product list (R1). The names and keys are cached in
 * one option; it is rebuilt when a term changes.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Suggest {

	const MAX_CATS   = 3;
	const MAX_BRANDS = 2;
	const OPTION     = 'nordicsearch_term_keys';
	const MAX_TERMS  = 600;

	public static function hooks() {
		foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $h ) {
			add_action( $h, array( __CLASS__, 'flush' ) );
		}
	}

	public static function flush() {
		delete_option( self::OPTION );
		// One pool per language (1.3): all of them are dropped, whatever the state of the language plugin is right now.
		global $wpdb;
		$rows = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPTION . '__' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as $name ) {
			delete_option( (string) $name );
		}
	}

	/** Brand taxonomies that exist on this site. */
	public static function brandTaxonomies() {
		$out = array();
		foreach ( array( 'product_brand', 'pa_brand', 'pa_maerke', 'pa_marke' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$out[] = $tax;
			}
		}
		return $out;
	}

	/** Keys of the words in a name, by the engine's own function. */
	public static function keys( $name, $lang ) {
		$keys = array();
		foreach ( Text::tokens( Text::lower( $name ), LanguagePacks::uni( $lang ) ) as $tok ) {
			$keys[] = Text::nogle( $tok, $lang );
		}
		return $keys;
	}

	/**
	 * The term pool: array( type (cat|brand), name, url, keys[] ), most used first. Cached.
	 *
	 * @param string $lang Engine language.
	 * @return array
	 */
	public static function pool( $lang, $slug = '' ) {
		$slug   = (string) $slug;
		$option = '' === $slug ? self::OPTION : self::OPTION . '__' . $slug; // 1.3: one pool per language
		$cached = get_option( $option, null );
		if ( is_array( $cached ) && isset( $cached['lang'], $cached['pool'] ) && $cached['lang'] === $lang && 2 === (int) ( $cached['v'] ?? 1 ) ) {
			return $cached['pool'];
		}
		$pool = array();
		$sets = array( 'cat' => array( 'product_cat' ), 'brand' => self::brandTaxonomies() );
		foreach ( $sets as $type => $taxes ) {
			foreach ( $taxes as $tax ) {
				$args = array(
					'taxonomy'   => $tax,
					'hide_empty' => true,
					'number'     => self::MAX_TERMS,
					'orderby'    => 'count',
					'order'      => 'DESC',
				);
				if ( '' !== $slug ) {
					$args = Languages::adapter()->queryArgs( $slug, $args ); // only the terms of this language
					if ( ! isset( $args['lang'] ) ) {
						return array(); // the language cannot be established right now (NOT_READY, unknown): no pool, and nothing is stored (an empty pool would stay)
					}
				}
				$terms = get_terms( $args );
				if ( is_wp_error( $terms ) ) {
					continue;
				}
				foreach ( $terms as $t ) {
					if ( 'cat' === $type && 'uncategorized' === $t->slug ) {
						continue;
					}
					$link = get_term_link( $t );
					if ( is_wp_error( $link ) ) {
						continue;
					}
					$name   = html_entity_decode( wp_strip_all_tags( $t->name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					$pool[] = array( $type, $name, $link, self::keys( $name, $lang ), (int) $t->term_id, (string) $t->taxonomy ); // 1.3: term id and taxonomy (checked again when shown)
				}
			}
		}
		if ( $pool ) { // D5.10.1: an empty pool (a failed or language-less read) is never stored
			update_option( $option, array( 'lang' => $lang, 'pool' => $pool, 'v' => 2 ), false );
		}
		return $pool;
	}

	/**
	 * Is the term still there and in the language? A taxonomy that is not translatable is shared by all languages (the term must exist).
	 * Fail-closed: an unknown taxonomy, a failed lookup, a deleted term, a term without a language or in another language is not shown.
	 */
	private static function termInLanguage( $ad, array $row, $slug ) {
		if ( ! isset( $row[4], $row[5] ) || '' === $slug ) {
			return false; // a pool from before 1.3 commit 6 (no term id): shown again once it is rebuilt
		}
		$tr = $ad->translatesTaxonomy( (string) $row[5] );
		if ( null === $tr ) {
			return false;
		}
		if ( false === $tr ) {
			$t = get_term( (int) $row[4], (string) $row[5] );
			return $t instanceof \WP_Term;
		}
		$l = $ad->termLanguage( (int) $row[4], (string) $row[5] );
		return $l->isKnown() && $l->value() === $slug;
	}

	/**
	 * Does every query key match the start of a name key?
	 *
	 * @param string[] $qkeys Keys of the query words.
	 * @param string[] $nkeys Keys of the name words.
	 */
	public static function matches( array $qkeys, array $nkeys ) {
		if ( ! $qkeys || ! $nkeys ) {
			return false;
		}
		foreach ( $qkeys as $qk ) {
			if ( strlen( $qk ) < 2 ) {
				return false;
			}
			$hit = false;
			foreach ( $nkeys as $nk ) {
				if ( 0 === strpos( $nk, $qk ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Suggestions for a query.
	 *
	 * @param string $q Query.
	 * @return array categories => list of array( name, url ), brands => same
	 */
	public static function forQuery( $q, $slug = null ) {
		$out            = array( 'categories' => array(), 'brands' => array() );
		list( $ml, $s ) = Search::scope( $slug );
		$lang           = $ml ? ( '' !== $s ? Search::engineLang( $s ) : null ) : Settings::engineLanguage();
		if ( ! $lang ) {
			return $out;
		}
		$qkeys = self::keys( (string) $q, $lang );
		if ( ! $qkeys ) {
			return $out;
		}
		$exact = array();
		$other = array();
		foreach ( self::pool( $lang, $ml ? $s : '' ) as $row ) {
			if ( ! self::matches( $qkeys, $row[3] ) ) {
				continue;
			}
			// An exact name match (all words, same count) goes first.
			if ( $row[3] === $qkeys ) {
				$exact[] = $row;
			} else {
				$other[] = $row;
			}
		}
		$ad = $ml ? Languages::adapter() : null;
		foreach ( array_merge( $exact, $other ) as $row ) {
			$bucket = 'cat' === $row[0] ? 'categories' : 'brands';
			$max    = 'cat' === $row[0] ? self::MAX_CATS : self::MAX_BRANDS;
			if ( count( $out[ $bucket ] ) < $max ) {
				// D5.10: the language of a suggestion is checked when it is shown (only the few that are returned), not when the pool was built.
				if ( $ad && ! self::termInLanguage( $ad, $row, $s ) ) {
					continue;
				}
				$out[ $bucket ][] = array(
					'name' => $row[1],
					'url'  => $row[2],
				);
			}
		}
		return $out;
	}
}

<?php
/**
 * Polylang (free) adapter. Uses only the documented Polylang function reference (pll_*). No SQL against Polylang's
 * data, no PLL() calls, no mutation of the current language. Every lookup gets an explicit language, so with() is
 * pure bookkeeping (see LangAdapterBase).
 *
 * Every call is wrapped: the API functions are not defined until Polylang has initialised a context (plugins_loaded
 * priority 1, and not at all in a front request while no language is configured), so a missing function or a thrown
 * Throwable gives NOT_READY / failed, never a fatal error and never a guess.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class PolylangAdapter extends LangAdapterBase {

	const SLUG_RE = '/^[a-z0-9_-]{2,10}$/';

	public function id() {
		return 'polylang';
	}

	public function version() {
		return defined( 'POLYLANG_VERSION' ) ? (string) (int) POLYLANG_VERSION : '';
	}

	public function registry() {
		if ( ! defined( 'POLYLANG_VERSION' ) ) {
			return LangRegistry::absent( 'polylang', 'plugin_missing' );
		}
		if ( ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_default_language' ) ) {
			return LangRegistry::notReady( 'polylang', 'api_not_loaded' );
		}
		try {
			$slugs   = pll_languages_list( array( 'fields' => 'slug' ) );
			$locales = pll_languages_list( array( 'fields' => 'locale' ) );
			$names   = pll_languages_list( array( 'fields' => 'name' ) );
			$default = pll_default_language( 'slug' );
		} catch ( \Throwable $e ) {
			return LangRegistry::notReady( 'polylang', 'exception' );
		}
		if ( ! is_array( $slugs ) || ! is_array( $locales ) || ! is_array( $names ) ) {
			return LangRegistry::notReady( 'polylang', 'not_an_array' );
		}
		if ( ! $slugs ) {
			return LangRegistry::notReady( 'polylang', 'empty_list' );
		}
		$slugs   = array_values( $slugs );
		$locales = array_values( $locales );
		$names   = array_values( $names );
		if ( count( $slugs ) !== count( $locales ) || count( $slugs ) !== count( $names ) ) {
			return LangRegistry::notReady( 'polylang', 'field_lists_differ' );
		}
		$langs = array();
		foreach ( $slugs as $i => $slug ) {
			if ( ! is_string( $slug ) || ! preg_match( self::SLUG_RE, $slug ) || ! is_string( $locales[ $i ] ) || isset( $langs[ $slug ] ) ) {
				return LangRegistry::notReady( 'polylang', 'invalid_entry' );
			}
			$langs[ $slug ] = array(
				'locale' => $locales[ $i ],
				'name'   => is_string( $names[ $i ] ) ? $names[ $i ] : '',
			);
		}
		if ( ! is_string( $default ) || ! isset( $langs[ $default ] ) ) {
			return LangRegistry::notReady( 'polylang', 'default_not_in_list' );
		}
		$translates = $this->translatesPostType( 'product' );
		if ( null === $translates ) {
			return LangRegistry::notReady( 'polylang', 'post_type_lookup_failed' ); // unknown is never READY
		}
		if ( false === $translates ) {
			// Products are not translatable in Polylang's settings: the catalogue is language independent (1.2).
			return LangRegistry::absent( 'polylang', 'products_not_translated' );
		}
		// D7.6: READY needs schema 5 confirmed (a failed or pending upgrade, see the backoff transient nordicsearch_schema_retry,
		// keeps the adapter NOT_READY, so no generation with site_lang is created).
		if ( get_option( 'nordicsearch_db_version' ) !== Schema::DB_VERSION ) {
			return LangRegistry::notReady( 'polylang', 'schema_not_confirmed' );
		}
		return LangRegistry::ready( 'polylang', $default, $langs );
	}

	public function current() {
		if ( ! function_exists( 'pll_current_language' ) ) {
			return null;
		}
		try {
			$c = pll_current_language( 'slug' );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $c ) && preg_match( self::SLUG_RE, $c ) ? $c : null;
	}

	/**
	 * Resolves the post that carries the language: the product itself, or the parent of a variation.
	 *
	 * @return array|LangResult array( id, post_type ) or a failed result.
	 */
	private function carrier( $pid ) {
		$post = get_post( (int) $pid );
		if ( ! $post ) {
			return LangResult::failed( 'post_not_found' );
		}
		if ( 'product_variation' === $post->post_type ) {
			$parent = $post->post_parent ? get_post( (int) $post->post_parent ) : null;
			if ( ! $parent ) {
				return LangResult::failed( 'variation_without_parent' );
			}
			$post = $parent;
		}
		return array( (int) $post->ID, (string) $post->post_type );
	}

	private function resetDbError() {
		global $wpdb;
		if ( is_object( $wpdb ) ) {
			$wpdb->last_error = '';
		}
	}

	private function dbError() {
		global $wpdb;
		return is_object( $wpdb ) && '' !== (string) $wpdb->last_error;
	}

	/**
	 * Language term relations of a post, read directly (read only) from WordPress' own tables.
	 *
	 * @return array|false Rows (empty = successful read without a language), false = the read failed.
	 */
	private function languageRelations( $id ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ( isset( $wpdb->ready ) && false === $wpdb->ready ) ) {
			return false;
		}
		$wpdb->last_error = '';
		// query() first (a filter that empties the SQL makes it return false without last_error); then read this
		// query's rows from last_result. Never get_col( $sql ), which could read a stale result.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( "SELECT tt.term_taxonomy_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = 'language'", $wpdb->term_relationships, $wpdb->term_taxonomy, (int) $id ) );
		if ( false === $r || '' !== (string) $wpdb->last_error ) {
			return false;
		}
		if ( '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return false;
		}
		$rows = array();
		foreach ( $wpdb->last_result as $o ) { // the rows of THIS query (public last_result)
			$rows[] = isset( $o->term_taxonomy_id ) ? (int) $o->term_taxonomy_id : 0;
		}
		return $rows;
	}

	/** @return LangResult|null A failed result when the slug is not valid and known in the live READY registry. */
	private function badSlug( $slug ) {
		if ( ! is_string( $slug ) || ! preg_match( self::SLUG_RE, $slug ) ) {
			return LangResult::failed( 'invalid_slug' );
		}
		$reg = $this->liveRegistry();
		if ( ! $reg->isReady() ) {
			return LangResult::failed( 'registry_' . $reg->state() . ':' . $reg->reason() );
		}
		return $reg->has( $slug ) ? null : LangResult::failed( 'unknown_language' );
	}

	public function postLanguage( $pid ) {
		if ( ! function_exists( 'pll_get_post_language' ) || ! function_exists( 'pll_is_translated_post_type' ) ) {
			return LangResult::failed( 'api_not_loaded' );
		}
		// Every product lookup needs a live, validated registry (READY): a non-empty list is not enough.
		$reg = $this->liveRegistry();
		if ( ! $reg->isReady() ) {
			return LangResult::failed( 'registry_' . $reg->state() . ':' . $reg->reason() );
		}
		$c = $this->carrier( $pid );
		if ( $c instanceof LangResult ) {
			return $c;
		}
		list( $id, $type ) = $c;
		try {
			if ( ! pll_is_translated_post_type( $type ) ) {
				// Not "no language": the post type is not under Polylang, so nothing can be said about any product.
				return LangResult::failed( 'post_type_not_translated:' . $type );
			}
			$this->resetDbError();
			$lang = pll_get_post_language( $id, 'slug' );
			if ( $this->dbError() ) {
				return LangResult::failed( 'db_error' ); // a read error inside Polylang: false is not "no language"
			}
			if ( false === $lang || null === $lang || '' === $lang ) {
				// pll_get_post_language gives false both for "no language" and for a failed read. "No language" is only
				// confirmed by a controlled read of WordPress' own taxonomy tables (SQL errors give an empty array
				// from wp_get_object_terms, so that function cannot be used for this).
				$rows = $this->languageRelations( $id );
				if ( false === $rows ) {
					return LangResult::failed( 'language_read_failed' );
				}
				return $rows ? LangResult::failed( 'language_inconsistent' ) : LangResult::none();
			}
		} catch ( \Throwable $e ) {
			return LangResult::failed( 'exception' );
		}
		if ( is_string( $lang ) && $reg->has( $lang ) ) {
			return LangResult::known( $lang );
		}
		return LangResult::failed( 'slug_not_in_registry' );
	}

	public function group( $pid ) {
		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return LangResult::failed( 'api_not_loaded' );
		}
		$lang = $this->postLanguage( $pid );
		if ( ! $lang->isKnown() ) {
			return $lang; // none stays none, failed stays failed
		}
		$c = $this->carrier( $pid );
		if ( $c instanceof LangResult ) {
			return $c;
		}
		$id = $c[0];
		try {
			$t = pll_get_post_translations( $id );
		} catch ( \Throwable $e ) {
			return LangResult::failed( 'exception' );
		}
		if ( ! is_array( $t ) ) {
			return LangResult::failed( 'not_an_array' );
		}
		$reg = $this->liveRegistry();
		$out = array();
		foreach ( $t as $slug => $tid ) {
			if ( ! is_string( $slug ) || ! $reg->has( $slug ) || ! is_numeric( $tid ) || (int) $tid <= 0 ) {
				return LangResult::failed( 'invalid_group_entry' );
			}
			$st = $this->productState( (int) $tid );
			if ( $st->isFailed() ) {
				return LangResult::failed( 'sibling_state_failed' ); // a failed read never drops a sibling silently
			}
			if ( $st->isKnown() ) {
				$out[ $slug ] = (int) $tid;
			}
		}
		if ( ! isset( $out[ $lang->value() ] ) ) {
			$out[ $lang->value() ] = $id; // Polylang may omit an ungrouped post; the post itself always belongs.
		}
		if ( $out[ $lang->value() ] !== $id ) {
			return LangResult::failed( 'group_inconsistent' );
		}
		ksort( $out );
		return LangResult::known( $out );
	}

	/**
	 * One read for all candidates (search results, 1.3 commit 6): the post type and the language term of every id, from WordPress' own
	 * tables (read only). Fail-closed: a failed read, an unknown or other language, no language and anything that is not a product give
	 * false for that id (a variation or an unusual id is checked one by one by isInLanguage()).
	 */
	public function inLanguageBatch( array $pids, $slug ) {
		global $wpdb;
		$pids = array_values( array_unique( array_filter( array_map( 'intval', $pids ), function ( $i ) {
			return $i > 0;
		} ) ) );
		$out = array();
		foreach ( $pids as $p ) {
			$out[ $p ] = false;
		}
		if ( ! $pids || null !== $this->badSlug( $slug ) || ! function_exists( 'pll_is_translated_post_type' ) || ! is_object( $wpdb ) ) {
			return $out;
		}
		try {
			if ( true !== pll_is_translated_post_type( 'product' ) ) {
				return $out;
			}
		} catch ( \Throwable $e ) {
			return $out;
		}
		$query_args   = array_merge( array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ), array_map( 'intval', $pids ) );
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( "SELECT p.ID AS id, p.post_type AS pt, t.slug AS slug FROM %i p LEFT JOIN %i tr ON tr.object_id = p.ID LEFT JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'language' LEFT JOIN %i t ON t.term_id = tt.term_id WHERE p.ID IN (" . implode( ',', array_fill( 0, count( $pids ), '%d' ) ) . ")", $query_args ) );
		if ( false === $r || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return $out;
		}
		$reg   = $this->liveRegistry();
		$seen  = array();
		$other = array();
		foreach ( $wpdb->last_result as $row ) {
			$id = (int) $row->id;
			if ( 'product' !== (string) $row->pt ) {
				$other[ $id ] = true; // variations and anything else: the exact check below
				continue;
			}
			$seen[ $id ] = isset( $seen[ $id ] ) ? $seen[ $id ] : array();
			if ( null !== $row->slug ) {
				$seen[ $id ][] = (string) $row->slug; // (the join also yields the product's other term relations, without a language term)
			}
		}
		foreach ( $seen as $id => $slugs ) {
			$slugs = array_unique( $slugs );
			$out[ $id ] = 1 === count( $slugs ) && $slugs[0] === $slug && $reg->has( $slug );
		}
		foreach ( array_keys( $other ) as $id ) {
			$out[ $id ] = $this->isInLanguage( $id, $slug );
		}
		return $out;
	}

	public function termLanguage( $termId, $taxonomy ) {
		if ( ! function_exists( 'pll_get_term_language' ) ) {
			return LangResult::failed( 'api_not_loaded' );
		}
		$reg = $this->liveRegistry();
		if ( ! $reg->isReady() ) {
			return LangResult::failed( 'registry_not_ready' );
		}
		try {
			$t = get_term( (int) $termId, (string) $taxonomy );
			if ( is_wp_error( $t ) || ! ( $t instanceof \WP_Term ) ) {
				return LangResult::none(); // gone
			}
			$l = pll_get_term_language( (int) $termId, 'slug' );
		} catch ( \Throwable $e ) {
			return LangResult::failed( 'exception' );
		}
		if ( is_string( $l ) && '' !== $l ) {
			return $reg->has( $l ) ? LangResult::known( $l ) : LangResult::failed( 'slug_not_in_registry' );
		}
		return LangResult::none();
	}

	public function queryArgs( $slug, array $callerArgs = array() ) {
		if ( LangRegistry::ABSENT === $this->liveRegistry()->state() ) {
			return $callerArgs; // products not translated: the shop runs as 1.2, no language filter
		}
		if ( null !== $this->badSlug( $slug ) ) {
			return $this->unsatisfiable( $callerArgs ); // never 'lang' => '' or 'de,en' (all languages)
		}
		return array_merge( $callerArgs, array( 'lang' => $slug ) ); // the language filter always wins
	}

	public function termName( $termId, $taxonomy, $slug ) {
		if ( ! function_exists( 'pll_get_term' ) || ! function_exists( 'pll_is_translated_taxonomy' ) ) {
			return LangResult::failed( 'api_not_loaded' );
		}
		$bad = $this->badSlug( $slug );
		if ( $bad ) {
			return $bad;
		}
		try {
			if ( ! pll_is_translated_taxonomy( (string) $taxonomy ) ) {
				$t = get_term( (int) $termId, (string) $taxonomy );
				return ( $t instanceof \WP_Term ) ? LangResult::known( $t->name ) : LangResult::failed( 'term_not_found' );
			}
			$tid = (int) pll_get_term( (int) $termId, (string) $slug );
		} catch ( \Throwable $e ) {
			return LangResult::failed( 'exception' );
		}
		if ( $tid <= 0 ) {
			return LangResult::none(); // documented: 0 = not translated, no language, or unknown language
		}
		$t = get_term( $tid, (string) $taxonomy );
		return ( $t instanceof \WP_Term ) ? LangResult::known( $t->name ) : LangResult::failed( 'term_not_found' );
	}

	public function permalink( $pid, $slug ) {
		$bad = $this->badSlug( $slug );
		if ( $bad ) {
			return $bad;
		}
		$g = $this->group( $pid );
		if ( ! $g->isKnown() ) {
			return $g;
		}
		$m = $g->value();
		if ( ! isset( $m[ $slug ] ) ) {
			return LangResult::none();
		}
		$u = get_permalink( $m[ $slug ] );
		return is_string( $u ) && '' !== $u ? LangResult::known( $u ) : LangResult::failed( 'no_permalink' );
	}

	/**
	 * Home URLs of all languages. A language URL that equals the plain home URL for a non-default language means
	 * Polylang's link layer was not available (pll_home_url then silently falls back), which is a failure here.
	 *
	 * @return LangResult known( slug => url ) | failed
	 */
	private function homeUrls() {
		if ( null !== $this->homeMemo ) {
			return $this->homeMemo; // a successful answer is remembered for the request (Languages::resetMemo() drops the adapter)
		}
		$r = $this->homeUrlsRead();
		if ( $r->isKnown() ) {
			$this->homeMemo = $r;
		}
		return $r;
	}

	/** @var LangResult|null */
	private $homeMemo = null;

	private function homeUrlsRead() {
		if ( ! function_exists( 'pll_home_url' ) ) {
			return LangResult::failed( 'api_not_loaded' );
		}
		$reg = $this->liveRegistry();
		if ( ! $reg->isReady() ) {
			return LangResult::failed( 'registry_not_ready:' . $reg->reason() );
		}
		$urls  = array();
		$plain = home_url( '/' );
		try {
			foreach ( $reg->slugs() as $s ) {
				$u = pll_home_url( $s );
				if ( ! is_string( $u ) || '' === $u ) {
					return LangResult::failed( 'empty_home_url' );
				}
				if ( $s !== $reg->defaultLang() && $u === $plain ) {
					return LangResult::failed( 'link_layer_unavailable' );
				}
				$urls[ $s ] = $u;
			}
		} catch ( \Throwable $e ) {
			return LangResult::failed( 'exception' );
		}
		return LangResult::known( $urls );
	}

	public function homeUrl( $slug ) {
		$all = $this->homeUrls();
		if ( ! $all->isKnown() ) {
			return $all;
		}
		$u = $all->value();
		return isset( $u[ $slug ] ) ? LangResult::known( $u[ $slug ] ) : LangResult::failed( 'unknown_language' );
	}

	public function formTarget( $slug ) {
		$all = $this->homeUrls();
		if ( ! $all->isKnown() ) {
			return $all;
		}
		$urls = $all->value();
		if ( ! isset( $urls[ $slug ] ) ) {
			return LangResult::failed( 'unknown_language' );
		}
		// Query parameter format: any language URL carries ?lang=. Then every language (also the default, which
		// would otherwise fall back to cookie or browser language) gets the hidden field.
		$param = false;
		foreach ( $urls as $u ) {
			$q = array();
			wp_parse_str( (string) wp_parse_url( $u, PHP_URL_QUERY ), $q );
			if ( isset( $q['lang'] ) ) {
				$param = true;
			}
		}
		$action = (string) strtok( $urls[ $slug ], '?' );
		$rest   = array();
		wp_parse_str( (string) wp_parse_url( $urls[ $slug ], PHP_URL_QUERY ), $rest );
		unset( $rest['lang'] );
		if ( $rest ) {
			$action .= '?' . http_build_query( $rest );
		}
		return LangResult::known(
			array(
				'action' => $action,
				'hidden' => $param ? array( 'lang' => (string) $slug ) : array(),
			)
		);
	}

	public function translatesPostType( $postType ) {
		if ( ! function_exists( 'pll_is_translated_post_type' ) ) {
			return null;
		}
		try {
			return (bool) pll_is_translated_post_type( (string) $postType );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	public function translatesTaxonomy( $taxonomy ) {
		if ( ! function_exists( 'pll_is_translated_taxonomy' ) ) {
			return null;
		}
		try {
			return (bool) pll_is_translated_taxonomy( (string) $taxonomy );
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}

<?php
/**
 * Language adapter interface (1.3 prototype). The only implementations in 1.3 are None and Polylang (free).
 * A WPML adapter can implement the same interface later: it would override LangAdapterBase::enter()/leave()
 * to switch language and use the documented WPML filters. Nothing here is WPML specific.
 *
 * Contract:
 *  - No method throws. Lookups return LangResult (known / none / failed), never a bare value that could hide a failure.
 *  - Only documented public functions of the language plugin are used. No SQL against its tables and no
 *    mutation of its internal state.
 *  - with() restores the context on exceptions and for nested calls.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

interface LanguageAdapter {

	/** @return string none | polylang (later: wpml) */
	public function id();

	/** @return string Major version of the language plugin ('' when unknown). Part of the snapshot identity. */
	public function version();

	/** @return LangRegistry Live registry: ABSENT, NOT_READY or READY. */
	public function registry();

	/** @return string|null Current language slug (frontend and result page only), null when unknown. */
	public function current();

	/**
	 * Language of a product. Variations use their parent's language.
	 *
	 * @param int $pid Product id.
	 * @return LangResult known(slug) | none (confirmed without language) | failed
	 */
	public function postLanguage( $pid );

	/** Runs $fn with the live registry computed once (batch of product lookups). Returns the value of $fn. */
	public function batch( $fn );

	/** @return LangResult known(status) exists | none (confirmed deleted, or orphan variation: remove without language lookup) | failed (db error) */
	public function productState( $pid );

	/**
	 * @return string show | hide | failed. The caller decides the mode with registry(). ABSENT: 'show' (one language, 1.2).
	 *                NOT_READY: 'failed'. READY: only a confirmed match is 'show'.
	 */
	public function visibility( $pid, $slug );

	/** @return bool True only for a confirmed match in $slug; false for other language, none and failed. */
	public function isInLanguage( $pid, $slug );

	/**
	 * Translation group of a product, including the product itself.
	 *
	 * @param int $pid Product id.
	 * @return LangResult known(slug => pid, existing posts only) | none (product has no language) | failed
	 */
	public function group( $pid );

	/**
	 * Runs $fn( $slug ) in the context of a language. The context is restored on exceptions and for nested calls.
	 * Exceptions from $fn are rethrown after the context is restored.
	 *
	 * @param string   $slug Language slug.
	 * @param callable $fn   Callback.
	 * @return mixed Return value of $fn.
	 */
	public function with( $slug, $fn );

	/** @return string|null Language of the innermost with() call, null outside. */
	public function context();

	/**
	 * Merges the language filter into the caller's query arguments and returns the result. The language filter always
	 * wins: a caller 'lang' is overwritten, and for an invalid slug, an unknown slug or a registry that is not READY the
	 * result can never match anything (post__in = array( 0 ) whatever the caller gave, include = array( 0 ), no 'lang'),
	 * never an unfiltered language ('' or 'de,en' would mean all languages). Callers must not merge their own
	 * arguments over the result.
	 *
	 * @param string $slug       Language slug.
	 * @param array  $callerArgs WP_Query / get_terms arguments of the caller.
	 * @return array
	 */
	public function queryArgs( $slug, array $callerArgs = array() );

	/** @return LangResult known(name) of a term in the language | none (no translation) | failed */
	public function termName( $termId, $taxonomy, $slug );

	/** @return LangResult known(url) of the translation of a post in the language | none | failed */
	public function permalink( $pid, $slug );

	/** @return LangResult known(url) home URL in the language | failed */
	public function homeUrl( $slug );

	/**
	 * Search form target in the language.
	 *
	 * @return LangResult known( array( 'action' => url, 'hidden' => array( name => value ) ) ) | failed.
	 *                    URL format query parameter gives a hidden field (a GET form drops the query of its action).
	 */
	public function formTarget( $slug );

	/**
	 * Language check of many products in one read (search results). Fail-closed like isInLanguage(): only a confirmed match is true.
	 *
	 * @param int[]  $pids Product ids.
	 * @param string $slug Language slug.
	 * @return bool[] pid => true only for a confirmed match in $slug (KNOWN other language, NONE and FAILED are false).
	 */
	public function inLanguageBatch( array $pids, $slug );

	/** @return LangResult known(slug) language of a term | none (the term exists without a language, or is gone) | failed */
	public function termLanguage( $termId, $taxonomy );

	/** @return bool|null Whether the post type is translatable. null = unknown (lookup failed). */
	public function translatesPostType( $postType );

	/** @return bool|null Whether the taxonomy is translatable. null = unknown (lookup failed). */
	public function translatesTaxonomy( $taxonomy );
}

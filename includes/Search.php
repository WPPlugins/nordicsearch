<?php
/**
 * Search orchestration: engine lookup, display-time checks, WooCommerce fallback and the product results page.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Search {

	const MAX_QUERY_CHARS = 128;
	const RESULT_CAP      = 1000;
	const GTIN_BATCH      = 50;
	/** Most products on one GTIN that are walked when the object cache cannot empty its runtime layer. */
	const GTIN_NOFLUSH_CAP = 1000;

	/** @var int|null Tests only: replaces GTIN_NOFLUSH_CAP. */
	public static $noFlushCapOverride = null;

	public static function noFlushCap() {
		return null !== self::$noFlushCapOverride ? (int) self::$noFlushCapOverride : self::GTIN_NOFLUSH_CAP;
	}

	/** @var bool True while we run WooCommerce's own search (fallback, admin comparison). */
	public static $bypass = false;
	/** @var array Per-request cache of engine results. */
	private static $cache = array();

	public static function hooks() {
		add_action( 'pre_get_posts', array( __CLASS__, 'preGetPosts' ), 99 );
	}

	/**
	 * The language scope of a search (1.3 commit 6): array( ml (bool), slug (string) ).
	 *  - G0 (gate shut: no READY adapter, schema 5 not confirmed, or forced off): array( false, '' ), exactly 1.2.
	 *  - Multi-language: the language of the search is the explicit slug (REST ?lang=), else the adapter's current language, else a hint
	 *    (the query's own `lang`), else the default language. A slug that is not in the registry, and a hold (the adapter does not answer
	 *    right now), give array( true, '' ): nothing can be served, and the fallback matches nothing (fail-closed, D5.2).
	 *
	 * @param string|null $explicit Slug asked for (REST). Invalid: closed.
	 * @param string|null $hint     Slug from the query itself (used when the adapter has no current language).
	 * @return array
	 */
	public static function scope( $explicit = null, $hint = null ) {
		if ( ! Languages::gate() ) {
			return array( false, '' );
		}
		$reg = Languages::liveRegistry();
		if ( LangRegistry::ABSENT === $reg->state() ) {
			return array( false, '' ); // no language plugin (or products not translated): 1.2, also while leftovers of language slots are cleaned up
		}
		if ( ! $reg->isReady() ) {
			// Hold (D5.13, D7.25): a site that is established as multi-language (owner ml, or a valid READY snapshot) stops searching while the
			// adapter does not answer. Languages::mode() has the same definition.
			return Languages::held() ? array( true, '' ) : array( false, '' );
		}
		if ( is_string( $explicit ) ) {
			return array( true, $reg->has( $explicit ) ? $explicit : '' ); // an explicit slug that is not a language (also '') is closed, never replaced
		}
		$cur = Languages::adapter()->current();
		if ( is_string( $cur ) && $reg->has( $cur ) ) {
			return array( true, $cur );
		}
		if ( is_string( $hint ) && '' !== $hint && $reg->has( $hint ) ) {
			return array( true, $hint );
		}
		return array( true, (string) $reg->defaultLang() );
	}

	/**
	 * THE language decision of the main product search query (D7.13.2): scope() with the query's own `lang` as hint, and a form that could not
	 * establish its language (nslang=0, D5.11.1) is closed (slug ''). In language mode the slug '' means "no language: refuse, do not count,
	 * no add-on". preGetPosts, Stats::watch, Pro's redirect and normalKey/clauses without a slug all read this one decision.
	 *
	 * @param \WP_Query $q Main query.
	 * @return array ml (bool), slug (string)
	 */
	public static function queryScope( $q ) {
		list( $ml, $slug ) = self::scope( null, self::queryLang( $q ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only flag.
		if ( $ml && isset( $_GET['nslang'] ) && is_string( $_GET['nslang'] ) && '0' === sanitize_text_field( wp_unslash( $_GET['nslang'] ) ) ) {
			$slug = '';
		}
		return array( $ml, $slug );
	}

	/**
	 * The language for a caller that passes none (Pro 1.1 and the like): when the main query of this request is a product search it is that
	 * query's decision (queryScope), otherwise scope() of the current language.
	 *
	 * @return array ml (bool), slug (string)
	 */
	public static function implicitScope() {
		$q = isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null;
		if ( $q instanceof \WP_Query && ! is_admin() && $q->is_main_query() && $q->is_search() ) {
			$pt = $q->get( 'post_type' );
			if ( 'product' === $pt || ( is_array( $pt ) && in_array( 'product', $pt, true ) ) ) {
				return self::queryScope( $q );
			}
		}
		return self::scope( null );
	}

	/** Engine language of a language slot from the registry; null when the locale has no engine (the slot is served by WooCommerce). */
	public static function engineLang( $slug ) {
		$reg = Languages::liveRegistry();
		$l   = $reg->languages();
		return $reg->isReady() && isset( $l[ $slug ]['locale'] ) ? Settings::engineLanguageForLocale( (string) $l[ $slug ]['locale'] ) : null;
	}

	/**
	 * Usable index of the active generation: array(g, lang[, gen row]) or null.
	 *
	 * Multi-language: only the generation of the slot of THAT language, validated against the generation table (status active, site_lang
	 * equal to the slot, engine language equal to the language's engine, engine version). The old mixed generation of slot '' is never
	 * read. An unreadable pointer (PointerReadFailed, D5.3), an unknown language, a slot that is building or at a limit give null: the
	 * caller serves that language with WooCommerce's search, restricted to the language.
	 *
	 * @param string|null $slug Slot (multi-language only; null: the current language).
	 * @return array|null
	 */
	public static function usable( $slug = null ) {
		list( $ml, $s ) = self::scope( $slug );
		return self::usableIn( $ml, $s );
	}

	private static function usableIn( $ml, $s ) {
		if ( ! $ml ) {
			$a    = Scheduler::active( '' );
			$lang = Settings::engineLanguage();
			if ( ! $a['usable'] || ! $a['g'] || ! $lang || $a['lang'] !== $lang || (int) $a['engine'] !== Scheduler::ENGINE_VER ) {
				return null;
			}
			// D4.10.1: where language slots can exist, the pointer is validated against the generation table.
			if ( Languages::gate() ) {
				try {
					if ( ! Scheduler::genIsActive( (int) $a['g'] ) ) {
						return null;
					}
				} catch ( \Throwable $e ) {
					return null;
				}
			}
			return array( (int) $a['g'], $lang );
		}
		if ( '' === $s ) {
			return null;
		}
		if ( array_key_exists( $s, self::$usableMemo ) ) {
			return self::$usableMemo[ $s ];
		}
		try {
			$a = Scheduler::active( $s );
		} catch ( PointerReadFailed $e ) {
			return null; // D5.3: fail-closed, WooCommerce fallback for this language
		} catch ( \Throwable $e ) {
			return null;
		}
		$lang = self::engineLang( $s );
		if ( '' !== self::pointerVerdict( $s, $a, $lang ) ) {
			return self::$usableMemo[ $s ] = null;
		}
		try {
			// D4.10.1: the pointer is validated against the generation table, with ONE read (id, slot and status in the WHERE clause).
			$row = ( new Store() )->activeGenOfSlot( (int) $a['g'], $s );
		} catch ( \Throwable $e ) {
			return null; // a failed read is not remembered
		}
		// D5.12: ... and so is the generation row itself: slot, engine language, engine version and data version.
		if ( '' !== self::rowVerdict( $s, $a, $lang, $row ) ) {
			return self::$usableMemo[ $s ] = null;
		}
		return self::$usableMemo[ $s ] = array( (int) $a['g'], $lang, $row );
	}

	/**
	 * THE usability contract of a language slot (D7.14.1), shared by search (usableIn) and the diagnostics (Diagnostics::serves), so that
	 * the two can never disagree. Stage 1, the pointer: a generation, a usable pointer, the engine language of the slot's language, the
	 * engine version and the slot of the pointer. Returns '' when the pointer is usable, else the reason.
	 *
	 * @param string      $s    Slot.
	 * @param array       $a    Scheduler::active( $s ).
	 * @param string|null $lang Engine language of the slot's language (engineLang).
	 * @return string '' or no_generation|engine_mismatch|engine_version|pointer_stale
	 */
	public static function pointerVerdict( $s, array $a, $lang ) {
		if ( ! $a['usable'] || ! $a['g'] ) {
			return 'no_generation';
		}
		if ( ! $lang || (string) $a['lang'] !== (string) $lang ) {
			return 'engine_mismatch';
		}
		if ( (int) $a['engine'] !== Scheduler::ENGINE_VER ) {
			return 'engine_version';
		}
		if ( (string) $a['site'] !== (string) $s ) {
			return 'pointer_stale';
		}
		return '';
	}

	/**
	 * Stage 2 of the contract: the generation row (D5.12): status active, slot, engine language, engine version and the data version of
	 * the pointer. Search reads it with Store::activeGenOfSlot (status and slot in the WHERE clause, so a retired or foreign row is null);
	 * the diagnostics read the row of the pointer's generation unfiltered to be able to say why. Returns '' when usable.
	 *
	 * @param string      $s    Slot.
	 * @param array       $a    Scheduler::active( $s ).
	 * @param string|null $lang Engine language of the slot's language.
	 * @param array|null  $row  Generation row (null: none).
	 * @return string '' or pointer_stale|retired|engine_version (an older data version is also an older engine version here)
	 */
	public static function rowVerdict( $s, array $a, $lang, $row ) {
		if ( ! is_array( $row ) ) {
			return 'pointer_stale';
		}
		if ( 'retired' === $row['status'] ) {
			return 'retired';
		}
		if ( 'active' !== $row['status'] || (string) ( isset( $row['site_lang'] ) ? $row['site_lang'] : '' ) !== (string) $s || (string) $row['lang'] !== (string) $lang ) {
			return 'pointer_stale';
		}
		if ( (int) $row['engine_ver'] !== Scheduler::ENGINE_VER || (int) $row['data_ver'] !== (int) $a['data'] ) {
			return 'engine_version';
		}
		return '';
	}

	/** @var array Per request: slot => usable() answer (a failed pointer read is never remembered). */
	private static $usableMemo = array();

	/** Drop what is remembered for the request (the generation or the language setup changed: tick, publish, retire, tests). */
	public static function forget() {
		self::$usableMemo = array();
	}

	/**
	 * Ranked product ids from the NordicSearch engine, or null when the index cannot be used (fallback).
	 *
	 * @param string      $q    Query.
	 * @param int         $k    Max ids.
	 * @param string|null $slug Language (multi-language only; null: the current language).
	 * @return int[]|null
	 */
	public static function ids( $q, $k, $slug = null ) {
		list( $ml, $s ) = self::scope( $slug );
		$u              = self::usableIn( $ml, $s );
		if ( ! $u ) {
			return null;
		}
		$q       = (string) $q;
		$k       = (int) $k;
		$q_soegt = $q;
		$extra   = 0;
		// 1.3 (D7.1): add-ons get the language of the search as an extra argument ('' without a language plugin) and are skipped for
		// languages they cannot serve (see Addons).
		// THE language is the one scope() decided (D7.18): no add-on call has its own idea of it. '' in G0, a slug of the registry in language mode
		// (a hold or an unknown slug is '' with $ml true: Addons run nothing then).
		$as = $ml ? $s : '';
		// Add-ons (NordicSearch Pro) may rewrite the text part and ask for extra ids; an error there never breaks search.
		try {
			$rew = Addons::query( $q, $as );
			if ( is_string( $rew ) ) {
				$q_soegt = mb_substr( trim( $rew ), 0, self::MAX_QUERY_CHARS );
			}
			$extra = min( self::RESULT_CAP, max( 0, (int) Addons::extraK( $q, $as ) ) );
		} catch ( \Throwable $e ) {
			$q_soegt = $q;
			$extra   = 0;
		}
		// The cache holds the engine's ids; the key includes the rewritten query.
		$key = ( $ml ? $s . '|' : '' ) . $u[0] . '|' . ( $k + $extra ) . '|' . $q . '|' . $q_soegt;
		if ( isset( self::$cache[ $key ] ) ) {
			$ids = self::$cache[ $key ];
		} else {
			try {
				$store = new Store();
				$gen = isset( $u[2] ) ? $u[2] : $store->gen( $u[0] );
				if ( ! $gen ) {
					return null;
				}
				$ix = new DbIndex( $store, $u[0], $u[1] );
				if ( $q_soegt !== $q ) {
					// Price clauses and the "without" clause always come from the original query, never from the rewrite.
					$ix->klausulOverride = $ix->klausuler( $q );
				}
				$ids = array_map( 'intval', $ix->soeg( $q_soegt, $k + $extra ) );
				$ids = self::withGtin( $ix, $ids, $q, $q_soegt, (int) $gen['data_ver'] );
			} catch ( \Throwable $e ) {
				return null;
			}
			self::$cache[ $key ] = $ids;
		}
		$ids = self::enforce( $ids, $q, $q_soegt, $as );
		// The final cap, after the add-on filter (GTIN candidates may exceed $k before it).
		return array_slice( $ids, 0, $k );
	}

	/**
	 * Exact GTIN lookup, outside the engine. When the whole query (spaces and hyphens removed) is a GTIN of 8 to 14
	 * digits, ALL visible products with that GTIN are put first, in ascending document number, in front of the engine's
	 * result. Everything after this (add-on exclusions, WP_Query filters on the results page) then removes what it must,
	 * and the first product left is result number 1: the lowest visible document number that satisfies the restrictions.
	 * The result cap is applied last, in ids(), after those filters: cutting here could drop every valid candidate.
	 *
	 * Nothing can be re-inserted against an engine filter: a query of only digits, spaces and hyphens contains no price
	 * or "without" clause (every clause pattern in engine/LanguagePacks.php needs a word or < > before the number), and
	 * enforce() intersects the add-on's answer with the ids built here, so an add-on can never add a product.
	 *
	 * An existing SKU match wins: when the query the engine searched finds the SKU of a displayable product, the engine's
	 * result is returned unchanged. A SKU product that is not displayable does not hide the GTIN product.
	 *
	 * The lookup is off for a generation built before GTINs were indexed (data version 1), judged on the generation the
	 * engine searched, so one search has one generation context.
	 *
	 * Resources: the candidates are read and checked in batches of 50 in document order, and the walk covers every
	 * candidate (correctness before speed in this rare case), so time grows with the number of products that share the
	 * GTIN. Memory stays flat through Memory::flushRuntime() every 500 candidates. Without runtime flush support (a
	 * persistent object cache such as some Memcached drop-ins) a GTIN shared by more than GTIN_NOFLUSH_CAP products is
	 * not promoted: the engine's ordinary result is returned for that query.
	 *
	 * @param DbIndex $ix       Index.
	 * @param int[]   $ids      Engine ids.
	 * @param string  $q        Original query.
	 * @param string  $q_soegt  Query that was searched.
	 * @param int     $data_ver Data version of the generation $ix reads.
	 * @return int[]
	 */
	private static function withGtin( $ix, array $ids, $q, $q_soegt, $data_ver ) {
		$gtin = Item::gtin( $q );
		if ( null === $gtin || $data_ver < Scheduler::DATA_VER || ! function_exists( 'wc_get_product' ) ) {
			return $ids;
		}
		// A persistent object cache that cannot empty its runtime layer must not get a deletion, an invalidation or a cache
		// swap from a search (ordinary read-through on a cache miss still happens), so the walk cannot keep memory flat
		// there. Above the cap this one query gets the engine's ordinary result, never an incomplete GTIN list. The count is
		// one indexed COUNT, before anything is read into memory. COUNT and walk do not share a snapshot: a concurrent
		// change batch can make the walk see slightly more than the cap.
		$flush = Memory::supportsRuntimeFlush();
		if ( ! $flush && $ix->gtinCount( $gtin ) > self::noFlushCap() ) {
			return $ids;
		}
		$batch = $ix->gtinBatch( $gtin, 0, self::GTIN_BATCH );
		if ( ! $batch['cursor'] ) {
			return $ids;
		}
		foreach ( $ix->skuPids( $q_soegt ) as $pid ) {
			if ( self::displayable( wc_get_product( $pid ) ) ) {
				return $ids;
			}
		}
		$first  = array();
		$rounds = 0;
		while ( true ) {
			_prime_post_caches( array_values( $batch['products'] ), true, true );
			foreach ( $batch['products'] as $pid ) { // Ascending document number.
				if ( self::displayable( wc_get_product( $pid ) ) ) {
					$first[ $pid ] = $pid;
				}
			}
			if ( ! $batch['has_more'] ) {
				break;
			}
			// Every 500 candidates: empty the runtime layer of the object cache (posts, meta, products), so up to 20,000
			// products on one GTIN stay inside the memory limit. A flush that fails ends the walk: the engine's ordinary result
			// is returned, never a GTIN list that could be incomplete or cost the request its memory.
			if ( $flush && 0 === ++$rounds % 10 && ! Memory::flushRuntime() ) {
				return $ids;
			}
			$batch = $ix->gtinBatch( $gtin, $batch['cursor'], self::GTIN_BATCH );
		}
		if ( ! $first ) {
			return $ids;
		}
		return array_values( array_unique( array_merge( array_values( $first ), $ids ) ) );
	}

	/**
	 * Filter nordicsearch_result_ids, enforced: the answer is intersected with the engine's ids in the add-on's order,
	 * so an add-on can reorder and remove, never add.
	 *
	 * @param int[]  $ids     Engine ids.
	 * @param string $q       Original query.
	 * @param string $q_soegt Query that was searched.
	 * @return int[]
	 */
	private static function enforce( array $ids, $q, $q_soegt, $slug = '' ) {
		if ( ! has_filter( 'nordicsearch_result_ids' ) ) {
			return $ids;
		}
		try {
			$out = Addons::resultIds( $ids, $q, $q_soegt, $slug );
		} catch ( \Throwable $e ) {
			return $ids;
		}
		if ( ! is_array( $out ) ) {
			return $ids;
		}
		$out = array_intersect( array_map( 'intval', array_filter( $out, 'is_scalar' ) ), $ids );
		return array_values( array_unique( $out ) );
	}

	/**
	 * Display-time check: published, visible in search, not password protected, and visible according to WooCommerce
	 * itself (the filter woocommerce_product_is_visible used by membership and B2B plugins, and the "hide out of stock
	 * items" setting).
	 *
	 * WC_Product::is_visible() cannot be used alone: outside the main query it does not count products with the
	 * visibility "Search results only" as visible (it asks is_search()). Those products are checked with the same
	 * rules here.
	 */
	public static function displayable( $product ) {
		if ( ! $product || 'publish' !== get_post_status( $product->get_id() ) ) {
			return false;
		}
		$vis = $product->get_catalog_visibility();
		if ( ! in_array( $vis, array( 'visible', 'search' ), true ) ) {
			return false;
		}
		if ( '' !== (string) get_post_field( 'post_password', $product->get_id() ) || post_password_required( $product->get_id() ) ) {
			return false;
		}
		if ( 'visible' === $vis ) {
			return (bool) $product->is_visible();
		}
		$visible = ! ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $product->is_in_stock() );
		return (bool) apply_filters( 'woocommerce_product_is_visible', $visible, $product->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
	}

	public static function excerpt( $product ) {
		$t = $product->get_short_description();
		if ( '' === trim( wp_strip_all_tags( (string) $t ) ) ) {
			$t = $product->get_description();
		}
		$t = wp_strip_all_tags( strip_shortcodes( (string) $t ) );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		return mb_strlen( $t ) > 120 ? mb_substr( $t, 0, 119 ) . "\u{2026}" : $t;
	}

	/** One result row of the REST response. */
	public static function row( $product ) {
		$img   = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : '';
		$price = $product->get_price_html();
		$row   = array(
			'id'         => $product->get_id(),
			'name'       => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'        => get_permalink( $product->get_id() ),
			'image'      => $img ? $img : null,
			'price_html' => wp_kses_post( $price ),
			'in_stock'   => (bool) $product->is_in_stock(),
			'excerpt'    => self::excerpt( $product ),
		);
		// The SKU is only sent when the store shows it: setting on and SKUs enabled in WooCommerce.
		if ( ! empty( Settings::get()['show_sku'] ) && function_exists( 'wc_product_sku_enabled' ) && wc_product_sku_enabled() && 'no' !== get_option( 'woocommerce_enable_sku', 'yes' ) ) {
			$row['sku'] = (string) $product->get_sku();
		}
		return $row;
	}

	public static function moreUrl( $q, $slug = null ) {
		list( $ml, $s ) = self::scope( $slug );
		$base           = home_url( '/' );
		$args           = array(
			's'         => rawurlencode( $q ),
			'post_type' => 'product',
		);
		if ( $ml ) {
			// "See all" stays in the language (D5): the form target of the language, with the hidden field of a query string URL format.
			// D5.11: where that target cannot be established (hold, a failed lookup) there is no link: never home_url() plus a guessed language.
			$t = '' !== $s ? Languages::adapter()->formTarget( $s ) : null;
			if ( ! $t || ! $t->isKnown() ) {
				return '';
			}
			$v    = $t->value();
			$base = (string) $v['action'];
			$args = array_merge( $v['hidden'], $args );
		}
		return add_query_arg( $args, $base );
	}

	/**
	 * Payload of GET /nordicsearch/v1/search.
	 *
	 * @param string      $q     Query (already sanitised).
	 * @param int         $limit Max results.
	 * @param string|null $slug  Language (multi-language only; null: the current language).
	 * @return array
	 */
	public static function results( $q, $limit, $slug = null ) {
		$q              = mb_substr( trim( $q ), 0, self::MAX_QUERY_CHARS );
		$limit          = max( 1, min( 20, (int) $limit ) );
		list( $ml, $s ) = self::scope( $slug );
		$out            = array(
			'q'        => $q,
			'status'   => 'ok',
			'results'  => array(),
			'total'    => 0,
			'more_url' => self::moreUrl( $q, $s ),
		);
		$min = Settings::get()['min_chars'];
		if ( mb_strlen( $q ) < $min ) {
			return $out;
		}
		$ids = self::ids( $q, $limit + 24, $ml ? $s : null );
		if ( null === $ids ) {
			$out['status'] = 'fallback';
			return self::decorate( self::fallback( $out, $q, $limit, $ml ? $s : null ), $q, $ml ? $s : null );
		}
		$rows  = array();
		// D5.2: a result in another language, without a language, or that cannot be checked is never shown. One read for all candidates.
		$inLang = $ml ? Languages::adapter()->inLanguageBatch( $ids, $s ) : null;
		foreach ( $ids as $id ) {
			if ( $inLang && empty( $inLang[ $id ] ) ) {
				continue;
			}
			$p = wc_get_product( $id );
			if ( ! self::displayable( $p ) ) {
				continue;
			}
			if ( count( $rows ) < $limit ) {
				$rows[] = self::row( $p );
			}
			++$out['total'];
		}
		$out['results'] = $rows;
		return self::decorate( $out, $q, $ml ? $s : null );
	}

	/**
	 * Extras above the products: matching categories and brands, and what add-ons add (filter nordicsearch_results).
	 * Neither can change the product list.
	 *
	 * @param array       $out  Payload.
	 * @param string      $q    Query.
	 * @param string|null $slug Language (multi-language only).
	 * @return array
	 */
	private static function decorate( array $out, $q, $slug = null ) {
		$list = $out['results'];
		$tot  = $out['total'];
		try {
			if ( ! empty( Settings::get()['suggest_terms'] ) ) {
				$sug = Suggest::forQuery( $q, $slug );
				if ( $sug['categories'] || $sug['brands'] ) {
					$out['suggest'] = $sug;
				}
			}
			$more = Addons::results( $out, $q, null === $slug ? '' : (string) $slug ); // G0: null = ''
			if ( is_array( $more ) ) {
				// An add-on may add a "go to" suggestion on this site; nothing else is taken over.
				if ( isset( $more['goto'] ) && is_array( $more['goto'] ) && ! empty( $more['goto']['url'] ) && ! empty( $more['goto']['title'] ) ) {
					$url = self::ownUrl( (string) $more['goto']['url'] );
					if ( '' !== $url ) {
						$out['goto'] = array(
							'title' => mb_substr( wp_strip_all_tags( (string) $more['goto']['title'] ), 0, 120 ),
							'url'   => $url,
						);
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $out['goto'] );
		}
		$out['results'] = $list;
		$out['total']   = $tot;
		return $out;
	}

	/**
	 * Price and "without" clauses of a query, read with the engine's own parser (for add-ons such as redirects that must
	 * not act on a query with clauses). Null when the index cannot be used.
	 *
	 * @param string $q Query.
	 * @return array|null array( filters, negative )
	 */
	public static function clauses( $q, $slug = null ) {
		$explicit       = null !== $slug; // A caller that passes the language itself is language aware (Pro 1.3).
		list( $ml, $s ) = $explicit ? self::scope( $slug ) : self::implicitScope();
		if ( Addons::denied( $ml ? $s : '', $explicit ) ) {
			return null; // 1.3 (D7.1, D7.17): hold, unknown language, or an add-on that is not language aware outside legacy_slug.
		}
		$u = self::usableIn( $ml, $s );
		if ( ! $u ) {
			return null;
		}
		try {
			$ix = new DbIndex( new Store(), $u[0], $u[1] );
			return $ix->klausuler( (string) $q );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Normalised search: the engine's own key for every word, joined with one space (null when the language is unsupported). */
	public static function normalKey( $q, $slug = null ) {
		$explicit       = null !== $slug;
		list( $ml, $s ) = $explicit ? self::scope( $slug ) : self::implicitScope();
		if ( Addons::denied( $ml ? $s : '', $explicit ) ) {
			return null; // 1.3 (D7.1, D7.17): see clauses().
		}
		$lang = $ml ? ( '' !== $s ? self::engineLang( $s ) : null ) : Settings::engineLanguage();
		if ( ! $lang ) {
			return null;
		}
		$keys = array();
		foreach ( Text::tokens( Text::lower( (string) $q ), LanguagePacks::uni( $lang ) ) as $tok ) {
			$keys[] = Text::nogle( $tok, $lang );
		}
		return implode( ' ', $keys );
	}

	/** A URL on this site (relative, or same host): the escaped URL, or '' for anything else. */
	public static function ownUrl( $url ) {
		$url = trim( $url );
		if ( '' === $url || preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $url ) && 0 !== stripos( $url, 'http://' ) && 0 !== stripos( $url, 'https://' ) ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			return '';
		}
		if ( '/' === $url[0] ) {
			return esc_url_raw( home_url( $url ) );
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $host || ! $home || 0 !== strcasecmp( (string) $host, (string) $home ) ) {
			return '';
		}
		return esc_url_raw( $url );
	}

	/**
	 * The final language guard (D5.2) for a list of ids, in the order given: in language mode only products confirmed to be in the
	 * language of the slot are kept (another language, no language and a failed check are removed). Without language slots (G0) the list
	 * is returned as it is. Used by the admin preview, which then shows what REST shows.
	 *
	 * @param int[]       $ids  Product ids.
	 * @param string|null $slug Language (multi-language only).
	 * @return int[]
	 */
	public static function languageChecked( array $ids, $slug = null ) {
		list( $ml, $s ) = self::scope( $slug );
		if ( ! $ml || ! $ids ) {
			return $ids;
		}
		$ok  = '' !== $s ? Languages::adapter()->inLanguageBatch( $ids, $s ) : array();
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! empty( $ok[ $id ] ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * WooCommerce's default product search (same shape). Multi-language: restricted to the language, and every row is checked again
	 * (D5.1, D5.2); a language that cannot be established gets nothing, never another language's products.
	 */
	public static function fallback( array $out, $q, $limit, $slug = null ) {
		list( $ml, $s ) = self::scope( $slug );
		$wc             = self::wooSearch( $q, $limit, $ml ? $s : null );
		$out['results'] = array();
		$inLang         = $ml ? Languages::adapter()->inLanguageBatch( $wc['ids'], $s ) : null;
		foreach ( $wc['ids'] as $id ) {
			if ( $inLang && empty( $inLang[ $id ] ) ) {
				continue;
			}
			$p = wc_get_product( $id );
			if ( self::displayable( $p ) ) {
				$out['results'][] = self::row( $p );
			}
		}
		$out['total'] = $wc['total'];
		return $out;
	}

	/**
	 * @param string      $q     Query.
	 * @param int         $limit Max ids.
	 * @param string|null $slug  Language (multi-language only; null: the current language).
	 * @return array ids, total
	 */
	public static function wooSearch( $q, $limit, $slug = null ) {
		list( $ml, $s ) = self::scope( $slug );
		$old            = self::$bypass;
		self::$bypass   = true;
		$args           = array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			's'              => $q,
			'posts_per_page' => $limit,
			'fields'         => 'ids',
		);
		if ( function_exists( 'wc_get_product_visibility_term_ids' ) ) {
			$vis               = wc_get_product_visibility_term_ids();
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'taxonomy' => 'product_visibility',
					'field'    => 'term_taxonomy_id',
					'terms'    => array( $vis['exclude-from-search'] ),
					'operator' => 'NOT IN',
				),
			);
		}
		if ( $ml ) {
			$args = Languages::adapter()->queryArgs( $s, $args ); // the language filter always wins; unknown or not READY: matches nothing
		}
		try {
			$wq = new \WP_Query( $args );
		} finally {
			self::$bypass = $old;
		}
		return array(
			'ids'   => array_map( 'intval', $wq->posts ),
			'total' => (int) $wq->found_posts,
		);
	}

	/** Product search results page: WooCommerce's own flow with our ranking. */
	public static function preGetPosts( $q ) {
		if ( self::$bypass || is_admin() || ! $q->is_main_query() || ! $q->is_search() ) {
			return;
		}
		$pt = $q->get( 'post_type' );
		if ( 'product' !== $pt && ! ( is_array( $pt ) && in_array( 'product', $pt, true ) ) ) {
			return;
		}
		$s = trim( (string) $q->get( 's' ) );
		if ( '' === $s ) {
			return;
		}
		// Multi-language (D5.1): the language of the page is set on the query FIRST, so that WooCommerce's own search (no usable index, over
		// the limit, a language without an engine, a failed pointer read, a rate limited visitor) is filtered by Polylang itself, and a
		// guard removes whatever still is in another language (D5.2). Only the query variable is set, never the global language.
		// D5.11.1, D7.13.2: ONE decision, including the hint and a form that could not establish its language (nslang=0): that search is
		// refused, never answered in a guessed language.
		list( $ml, $slug ) = self::queryScope( $q );
		if ( $ml ) {
			self::langQuery( $q, $slug );
		}
		// Submitted search (results page, "See all", Enter): counted only when the store has switched statistics on.
		Stats::watch( $q, $ml ? $slug : '' );
		// The engine does real work for every query: limit the rate per client here too (WooCommerce search takes over).
		if ( RateLimit::limited( 'page' ) ) {
			return;
		}
		$ids = self::ids( mb_substr( $s, 0, self::MAX_QUERY_CHARS ), self::RESULT_CAP, $ml ? $slug : null );
		if ( null === $ids ) {
			return;
		}
		$q->set( 'post__in', $ids ? $ids : array( 0 ) );
		// Our posts_search replacement below also drops WordPress' own "no password protected posts" condition.
		$q->set( 'has_password', false );
		// Keep an explicit sort order chosen by the visitor; otherwise rank by relevance.
		$order = $q->get( 'orderby' );
		if ( in_array( $order, array( '', 'relevance', 'post__in' ), true ) || ! $order ) {
			$q->set( 'orderby', 'post__in' );
			$q->set( 'order', 'ASC' );
		}
		add_filter(
			'posts_search',
			function ( $search, $wq ) use ( $q ) {
				return $wq === $q ? '' : $search;
			},
			99,
			2
		);
	}

	/** A single valid slug in the query's own `lang` variable, else null ('all' and lists such as 'da,de' are not a language). */
	private static function queryLang( $q ) {
		$l = $q->get( 'lang' );
		return is_string( $l ) && preg_match( '/^[a-z0-9_-]{2,10}$/D', $l ) ? $l : null;
	}

	/**
	 * Language filter of the results page: `lang` is set (it overwrites a different or `all` value, for product searches only), and when
	 * the language cannot be established the query matches nothing. A guard on the_posts (last) then removes every post that is not
	 * confirmed to be in the language (KNOWN other language, NONE and FAILED are removed, D5.2).
	 */
	private static function langQuery( $q, $slug ) {
		$ad   = Languages::adapter();
		$args = $ad->queryArgs( $slug );
		if ( isset( $args['lang'] ) ) {
			$q->set( 'lang', $args['lang'] );
		} else {
			$q->set( 'lang', '' );
		}
		if ( isset( $args['post__in'] ) ) {
			$q->set( 'post__in', $args['post__in'] );
		}
		// D5.9: the guard runs as late as there is (the_posts, last), so posts that other filters add are checked too, and the filters of
		// the query are never suppressed for a product search (suppress_filters would skip the_posts and the guard).
		$q->set( 'suppress_filters', false );
		add_filter(
			'the_posts',
			function ( $posts, $wq ) use ( $q, $slug, $ad ) {
				if ( $wq !== $q || ! is_array( $posts ) ) {
					return $posts;
				}
				// D5.9.1: the id is derived from each post itself in both passes (the keys of $posts may have gaps or be strings).
				$idOf = function ( $p ) {
					return is_object( $p ) && isset( $p->ID ) ? (int) $p->ID : ( is_numeric( $p ) ? (int) $p : 0 );
				};
				$ids = array();
				foreach ( $posts as $p ) {
					$ids[] = $idOf( $p );
				}
				$ok   = '' !== $slug ? $ad->inLanguageBatch( $ids, $slug ) : array();
				$keep = array();
				foreach ( $posts as $p ) {
					if ( ! empty( $ok[ $idOf( $p ) ] ) ) {
						$keep[] = $p;
					}
				}
				return $keep;
			},
			PHP_INT_MAX,
			2
		);
	}
}

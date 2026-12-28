<?php
/**
 * Items of one language slot (1.3): WooCommerce products filtered by the language adapter.
 *
 * Every language lookup has three outcomes (design D1.1): KNOWN (the product is in a language), NONE (confirmed without a
 * language or confirmed gone) and FAILED. KNOWN in this slot's language gives an item, KNOWN in another language and NONE give
 * null (the product is not indexed in this slot, so Changes::apply deletes it from the slot). FAILED throws
 * LangLookupFailed: Changes::apply then stops before it acknowledges anything (applied_ver stays), so the watermark does not
 * move and the slot backs off through the scheduler's ordinary failure path; Builder rolls its batch back.
 *
 * Order in load() (D1.2): existence, then indexability (published, visible, no password), then the language. A deleted, trashed,
 * draft or hidden product is removed without any language lookup and can never throw LangLookupFailed.
 *
 * Reads of the product list are strict (D3.3): a failed database read throws, it is never an empty list. Work per next() call is
 * bounded (D3.4): at most SCAN_CAP ids are looked at, and a call may return no items with done = false.
 *
 * Variations are not products of their own: they take the language of their parent (adapter rule), and the variant SKUs of an
 * item come from the children of that one (translated) parent only, so they are always in the item's own language.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

/** A language lookup failed: nothing may be acknowledged and nothing may be deleted on the strength of it. */
final class LangLookupFailed extends \RuntimeException {
}

final class LangItemSource implements ItemSource {

	/** Ids looked at per next() call, however many of them match (D3.4: bounded work per batch). */
	const SCAN_CAP = 500;

	/** @var string Slot (Polylang slug). */
	private $slug;
	/** @var LanguageAdapter */
	private $adapter;
	/** @var WooItemSource */
	private $woo;
	/**
	 * Diagnostics of this instance: products without a language (not indexed anywhere), products in another language,
	 * products confirmed gone.
	 *
	 * @var int[]
	 */
	public $counts = array(
		'none'  => 0,
		'other' => 0,
		'gone'  => 0,
	);
	/**
	 * Tolerant mode (the sweep, D3.6): a failed language lookup of one product in next() skips that product and records its id in
	 * $failedIds instead of throwing. The listing itself is never tolerant: a failed database read throws (D3.3).
	 *
	 * @var bool
	 */
	public $tolerant = false;
	/** @var int[] Products skipped because their lookup failed (tolerant mode). */
	public $failedIds = array();

	public function __construct( $slug, ?LanguageAdapter $adapter = null, ?WooItemSource $woo = null ) {
		$this->slug    = Scheduler::slot( $slug );
		$this->adapter = $adapter ? $adapter : Languages::adapter();
		$this->woo     = $woo ? $woo : new WooItemSource();
		if ( '' === $this->slug ) {
			throw new \InvalidArgumentException( 'LangItemSource needs a language slug' );
		}
	}

	public function slug() {
		return $this->slug;
	}

	private function failed( LangResult $r ) {
		// The reason is a code from the adapter, never user input; it is not escaped here because it is only used in a
		// scheduler error text that the admin screen escapes on output.
		throw new LangLookupFailed( 'language lookup failed (' . $this->slug . '): ' . $r->reason() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Run lookups with one registry read (adapter batch). Nested calls share it.
	 *
	 * @param callable $fn Work.
	 * @return mixed
	 */
	public function batch( $fn ) {
		return $this->adapter->batch( $fn );
	}

	/**
	 * Is the product (by language only) in this slot? Throws on FAILED.
	 *
	 * @param int $pid Product id.
	 * @return bool
	 */
	private function mine( $pid ) {
		$r = $this->adapter->postLanguage( $pid );
		if ( $r->isFailed() ) {
			$this->failed( $r );
		}
		if ( $r->isNone() ) {
			++$this->counts['none'];
			return false;
		}
		if ( $r->value() !== $this->slug ) {
			++$this->counts['other'];
			return false;
		}
		return true;
	}

	/**
	 * Products of this language after a cursor. The cursor is the last product id that was looked at (not the last one that was
	 * kept), so it stays a plain product id. At most SCAN_CAP ids are looked at per call (D3.4): a call may return no items and
	 * done = false, with the cursor moved on (Builder and the sweep accept that). Only the ids that match are loaded and primed;
	 * every id that was looked at is dropped from the runtime cache afterwards.
	 */
	public function next( $cursor, $limit ) {
		$limit = max( 1, (int) $limit );
		$items = array();
		$cur   = (string) $cursor;
		$done  = false;
		$this->adapter->batch(
			function () use ( &$items, &$cur, &$done, $limit ) {
				$left = self::SCAN_CAP;
				while ( count( $items ) < $limit && $left > 0 ) {
					$page = min( $left, max( $limit, 100 ) );
					$ids  = $this->woo->ids( $cur, $page, true ); // strict: a failed read throws (D3.3).
					if ( ! $ids ) {
						$done = true;
						return;
					}
					_prime_post_caches( $ids, false, false ); // posts only: no meta priming for ids that may not match.
					update_object_term_cache( $ids, 'product' ); // one query for the page: the language lookups below then hit the cache.
					$mine    = array();
					$stopped = false; // the page was left before its last id because the batch is full
					$last    = count( $ids ) - 1;
					foreach ( $ids as $k => $id ) {
						$cur = (string) $id;
						--$left;
						try {
							if ( $this->mine( $id ) ) {
								$mine[] = $id;
							}
						} catch ( LangLookupFailed $e ) {
							if ( ! $this->tolerant ) {
								throw $e;
							}
							$this->failedIds[] = (int) $id;
						}
						if ( count( $items ) + count( $mine ) >= $limit ) {
							$stopped = $k < $last;
							break;
						}
					}
					if ( $mine ) {
						_prime_post_caches( $mine, true, true );
						foreach ( $mine as $id ) {
							$it = $this->woo->load( $id );
							if ( $it ) {
								$items[] = $it;
							}
						}
					}
					Memory::relax( $ids );
					// D3.8: done only when the whole page was gone through and it was short. If the page was left early, ids are still
					// unseen, and a chosen product that turns out not to be indexable (hidden, password) must not end the walk.
					if ( ! $stopped && count( $ids ) < $page ) {
						$done = true;
						return;
					}
				}
			}
		);
		return array(
			'items'  => $items,
			'cursor' => $cur,
			'done'   => $done,
		);
	}

	/**
	 * State of one product in this slot: the item, or null when it must not be indexed here. Throws on FAILED.
	 *
	 * @param int $pid Product id.
	 * @return array|null
	 */
	public function load( $pid ) {
		$pid = (int) $pid;
		// D1.2: existence first. Confirmed gone: out of every slot, no language lookup.
		$st = $this->adapter->productState( $pid );
		if ( $st->isFailed() ) {
			$this->failed( $st );
		}
		if ( $st->isNone() ) {
			++$this->counts['gone'];
			return null;
		}
		// Indexability next (published, visible, no password): trash, draft and hidden products give null with no language lookup.
		$p = $this->woo->indexable( $pid );
		if ( ! $p ) {
			return null;
		}
		if ( ! $this->mine( $pid ) ) {
			return null;
		}
		return $this->woo->extract( $p );
	}

	/**
	 * Number of products in this language, for the diagnostics and the product limit: one strict SQL count over the published
	 * products that carry the language's term (posts and term_relationships only; the term taxonomy id comes from
	 * pll_languages_list). Failure-tolerant: it never throws and never caches a low number. On any failure the last good number
	 * is returned (0 when there is none) and nothing is stored.
	 */
	public function count() {
		global $wpdb;
		$key = 'nordicsearch_lc_' . md5( $this->slug );
		$hit = get_transient( $key );
		if ( false !== $hit ) {
			return (int) $hit;
		}
		try {
			$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
			$tts   = pll_languages_list( array( 'fields' => 'term_taxonomy_id' ) );
			$pos   = is_array( $slugs ) && is_array( $tts ) && count( $slugs ) === count( $tts ) ? array_search( $this->slug, array_values( $slugs ), true ) : false;
			if ( false === $pos ) {
				throw new \RuntimeException( 'no language term' );
			}
			$tt  = (int) array_values( $tts )[ $pos ];
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$r = $wpdb->query( $wpdb->prepare( "SELECT COUNT(*) AS n FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID WHERE p.post_type = 'product' AND p.post_status = 'publish' AND tr.term_taxonomy_id = %d", $wpdb->posts, $wpdb->term_relationships, $tt ) );
			if ( false === $r || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) || ! isset( $wpdb->last_result[0]->n ) ) {
				throw new \RuntimeException( 'count failed' );
			}
			$n = (int) $wpdb->last_result[0]->n;
		} catch ( \Throwable $e ) {
			return (int) get_option( $key . '_last', 0 );
		}
		set_transient( $key, $n, 600 );
		update_option( $key . '_last', $n, false );
		return $n;
	}
}

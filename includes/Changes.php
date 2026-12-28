<?php
/**
 * Versioned change log: WordPress/WooCommerce hooks append "re-sync product X" entries; the scheduler applies them
 * to the active generation and to a generation under construction (catch-up).
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Changes {

	/** @var int Time of the last call to the scheduler from touch(). */
	private static $scheduled = 0;

	/** Called when the scheduler starts a tick. */
	public static function reset() {
		self::$scheduled = 0;
	}

	public static function hooks() {
		// Product and variation lifecycle (REST, CSV import, bulk edit and admin saves all end in save()/delete()).
		add_action( 'woocommerce_new_product', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_delete_product', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_trash_product', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_delete_product_variation', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_trash_product_variation', array( __CLASS__, 'product' ), 20 );
		add_action( 'wp_trash_post', array( __CLASS__, 'post' ), 20 );
		add_action( 'untrashed_post', array( __CLASS__, 'post' ), 20 );
		add_action( 'before_delete_post', array( __CLASS__, 'post' ), 20 );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 20, 3 );
		// Plain post saves (a password set or removed with wp_update_post, quick edit) do not call the WooCommerce hooks.
		add_action( 'save_post_product', array( __CLASS__, 'post' ), 20 );
		// Stock and price changes that do not call save().
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'product' ), 20 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'product' ), 20 );
		// Terms: a renamed category, tag or attribute term changes the strong words of its products.
		add_action( 'edited_term', array( __CLASS__, 'term' ), 20, 3 );
		add_action( 'delete_term', array( __CLASS__, 'term' ), 20, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'objectTerms' ), 20, 6 );
		// 1.3 hook matrix (design section 6). Every handler below returns at once unless language slots are active
		// (Changes::ml()), so a shop without a READY language plugin behaves as in 1.2.
		add_action( 'pll_save_post', array( __CLASS__, 'pllSavePost' ), 20, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'meta' ), 20, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'meta' ), 20, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'preDeleteTerm' ), 20, 2 );
		add_action( 'pll_add_language', array( __CLASS__, 'languagesChanged' ), 20 );
		add_action( 'pll_update_language', array( __CLASS__, 'languagesChanged' ), 20 );
		add_action( 'pll_update_default_lang', array( __CLASS__, 'languagesChanged' ), 20 );
	}

	/** Post meta that changes an indexed field (price, stock, SKU, GTIN, visibility). Translations sync these. */
	const META_KEYS = array( '_price', '_regular_price', '_sale_price', '_stock', '_stock_status', '_sku', '_global_unique_id', '_visibility' );

	/** Option with the time of the last language list change or sweep request (every slot starts a new sweep after it). */
	const OPT_SWEEP_REQ = 'nordicsearch_sweep_req';
	/** Option with the time of the last language list change (the snapshot of the registry is stale after it). */
	const OPT_LANG_STALE = 'nordicsearch_lang_stale';

	/**
	 * Is the site established as multi-language, so that changes are logged (Languages::established(): the gate is open, schema 5 is
	 * confirmed, and the adapter is READY or, when it does not answer, a READY snapshot exists: D3.6A)? Without it nothing here changes
	 * the behaviour of 1.2 (G0).
	 */
	public static function ml() {
		return Languages::established();
	}

	/** @return LanguageAdapter */
	private static function adapter() {
		return Languages::adapter();
	}

	/** Group lookups remembered per request, at most (least recently used first out). */
	public static $memoCap = 1000;

	/** @var array[] Group lookups of this request: adapter key and product id => ids. Only KNOWN answers; cleared when a group or a language changes. */
	private static $groupMemo = array();

	/** Forget the group lookups of this request (a group or a language changed, or a test changed the data behind the hooks' back). */
	public static function resetMemo() {
		self::$groupMemo = array();
		Languages::resetMemo();
	}

	/** Ids of a product plus its translation group. Never throws. A group that cannot be read still logs the product itself. */
	private static function withGroup( $id ) {
		try {
			$ad  = self::adapter();
			$key = get_class( $ad ) . ':' . $ad->id() . ':' . $ad->version() . ':' . (int) $id; // stable: adapter class, id and version
			if ( isset( self::$groupMemo[ $key ] ) ) {
				$hit = self::$groupMemo[ $key ];
				unset( self::$groupMemo[ $key ] );
				self::$groupMemo[ $key ] = $hit; // most recently used goes last
				return $hit; // the rows are still written by the caller, only the lookup is remembered
			}
			$st = $ad->productState( $id );
			if ( $st->isNone() ) {
				return array( $id ); // D1.2: confirmed gone (or an orphan): no language lookup, every slot removes it.
			}
			$g = $ad->group( $id );
			if ( $g->isKnown() ) {
				if ( count( self::$groupMemo ) >= self::$memoCap ) {
					array_shift( self::$groupMemo ); // least recently used
				}
				self::$groupMemo[ $key ] = array_values( array_unique( array_merge( array( $id ), array_map( 'intval', array_values( $g->value() ) ) ) ) );
				return self::$groupMemo[ $key ];
			}
			if ( $g->isFailed() || $st->isFailed() ) {
				self::rememberGroup( $id ); // D1.2: log the pid anyway, and resume the group reconciliation later.
			}
		} catch ( \Throwable $e ) {
			self::rememberGroup( $id );
		}
		return array( $id );
	}

	/**
	 * Prefix of the option rows of the retry queue (D3.6.1). One row per queue ENTRY, not per product: the name is
	 * prefix + pid + '_' + a random revision, the value is "<enqueued>|<order>". Two writers for the same product, also within the same
	 * second, make two rows with two names; the worker removes exactly the row (revision) it has processed, never a newer one, and moves
	 * a failing row to the back with one atomic UPDATE of its order key. Nothing is read-modified-written as a whole.
	 */
	const RETRY_PREFIX = 'nordicsearch_gretry_';

	/** Most entries in the retry queue. */
	const RETRY_MAX = 1000;

	/** A new revision for a queue row. */
	public static function newRevision() {
		return bin2hex( random_bytes( 6 ) );
	}

	/** Order key of a queue row: microseconds, so that rows of one second keep their order. */
	private static function retrySeq() {
		return (int) ( microtime( true ) * 1000000 );
	}

	private static function retryInsert( $pid, $ts, $seq = null ) {
		global $wpdb;
		$name = self::RETRY_PREFIX . (int) $pid . '_' . self::newRevision();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, (int) $ts . '|' . ( null === $seq ? self::retrySeq() : (int) $seq ), 'no' ) );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Queue a product whose group could not be read: one INSERT of a row with a unique name. Adding is atomic and loses nothing when
	 * several requests write at the same time, also for the same product in the same second. The pid itself is logged by the caller anyway.
	 */
	private static function rememberGroup( $id ) {
		self::retryInsert( $id, time() );
	}

	/**
	 * The queue entries, oldest first: name, pid, ts. Read straight from the database.
	 *
	 * @param int $limit Most entries.
	 * @return array[]
	 */
	public static function retryEntries( $limit = 0 ) {
		global $wpdb;
		$limit            = $limit > 0 ? (int) $limit : self::RETRY_MAX + 500;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r   = $wpdb->query( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY CAST(SUBSTRING_INDEX(option_value, %s, -1) AS UNSIGNED), option_id LIMIT %d', $wpdb->options, $wpdb->esc_like( self::RETRY_PREFIX ) . '%', '|', $limit ) );
		$out = array();
		if ( false === $r || ! is_array( $wpdb->last_result ) ) {
			return $out;
		}
		foreach ( $wpdb->last_result as $row ) {
			if ( preg_match( '/^' . preg_quote( self::RETRY_PREFIX, '/' ) . '(\d+)_[0-9a-f]+$/', (string) $row->option_name, $m ) ) {
				$out[] = array(
					'name' => (string) $row->option_name,
					'pid'  => (int) $m[1],
					'ts'   => (int) $row->option_value,
				);
			}
		}
		return $out;
	}

	/**
	 * The retry queue as pid => time (the oldest entry of a product), oldest first.
	 *
	 * @return array
	 */
	public static function groupRetryList() {
		$out = array();
		foreach ( self::retryEntries() as $e ) {
			if ( ! isset( $out[ $e['pid'] ] ) ) {
				$out[ $e['pid'] ] = $e['ts'];
			}
		}
		return $out;
	}

	/**
	 * Keep the queue within RETRY_MAX (opus 4): the oldest entries go (the sweep repairs what they would have fixed). Independent of the
	 * sweep, so it also works while the tick is on hold.
	 *
	 * @return int Entries removed.
	 */
	public static function trimRetryQueue() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::RETRY_PREFIX ) . '%' ) );
		if ( $n <= self::RETRY_MAX ) {
			return 0;
		}
		// Chunks of at most 1,000 rows (opus 4): one huge DELETE would hold locks on the options table.
		$removed = 0;
		$left    = $n - self::RETRY_MAX;
		while ( $left > 0 ) {
			$chunk = min( 1000, $left );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$r = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s ORDER BY CAST(SUBSTRING_INDEX(option_value, %s, -1) AS UNSIGNED), option_id LIMIT %d', $wpdb->options, $wpdb->esc_like( self::RETRY_PREFIX ) . '%', '|', $chunk ) );
			if ( false === $r || 0 === (int) $r ) {
				break;
			}
			$removed += (int) $r;
			$left    -= (int) $r;
		}
		wp_cache_delete( 'notoptions', 'options' );
		return $removed;
	}

	/** Remove exactly one entry (one DELETE of its own row). @return bool true when the statement worked. */
	private static function retryRemove( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name=%s', $wpdb->options, $name ) );
		wp_cache_delete( $name, 'options' );
		return false !== $r;
	}

	/** Move an entry to the back of the queue (it failed again): ONE atomic UPDATE of its order key. */
	private static function retryBack( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value=CONCAT(SUBSTRING_INDEX(option_value, %s, 1), %s, %d) WHERE option_name=%s', $wpdb->options, '|', '|', self::retrySeq(), $name ) );
		wp_cache_delete( $name, 'options' );
	}

	/** Replace the whole queue (tests): pid => time, in order. */
	public static function groupRetrySet( array $q ) {
		self::groupRetryClear();
		$seq = self::retrySeq();
		foreach ( $q as $pid => $ts ) {
			self::retryInsert( (int) $pid, (int) $ts, $seq++ );
		}
	}

	/** Empty the queue. */
	public static function groupRetryClear() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::RETRY_PREFIX ) . '%' ) );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Resume the group reconciliation: products whose group was unreadable at hook time are logged again with their group once
	 * the adapter answers. Bounded (D7 of the review): at most $cap entries per call, and not after $deadline. A product that is
	 * confirmed gone is dropped at once (checked before any group lookup). Entries are also dropped when the group is known, the
	 * product has no group, or after 7 days (the sweep repairs what is left).
	 *
	 * Atomic (D3.6.1): an entry is removed only after its rows were logged and the log write was confirmed, and only THAT entry
	 * (its own revision) is removed, with one DELETE; a failing entry goes to the back with one UPDATE. A writer that adds an entry for
	 * the same product meanwhile, also in the same second, loses nothing.
	 *
	 * @param float|null $deadline microtime() after which no entry is started.
	 * @param int        $cap      Entries per call.
	 * @return int Number of entries still waiting.
	 */
	public static function retryGroups( $deadline = null, $cap = 50 ) {
		if ( ! self::ml() ) {
			return count( self::retryEntries() );
		}
		$m = self::retryEntries();
		if ( ! $m ) {
			return 0;
		}
		$ad   = self::adapter();
		$seen = 0;
		$ad->batch(
			function () use ( $m, $ad, $deadline, $cap, &$seen ) {
				foreach ( $m as $e ) {
					if ( $seen >= $cap || ( $seen >= self::RETRY_MIN && null !== $deadline && microtime( true ) >= $deadline ) ) {
						break; // the deadline never stops a call before RETRY_MIN entries: a spent slice must not starve the queue
					}
					++$seen;
					$pid = $e['pid'];
					if ( time() - (int) $e['ts'] > 7 * DAY_IN_SECONDS ) {
						self::retryRemove( $e['name'] );
						continue;
					}
					try {
						$st = $ad->productState( $pid );
						if ( $st->isFailed() ) {
							self::retryBack( $e['name'] );
							continue;
						}
						if ( $st->isNone() ) {
							self::retryRemove( $e['name'] ); // gone: every slot removes it, there is no group to reconcile
							continue;
						}
						$g = $ad->group( $pid );
					} catch ( \Throwable $x ) {
						self::retryBack( $e['name'] ); // a failing entry goes to the back, so it cannot block the rest
						continue;
					}
					if ( $g->isFailed() ) {
						self::retryBack( $e['name'] );
						continue;
					}
					if ( $g->isKnown() && ! self::log( array_map( 'intval', array_values( $g->value() ) ) ) ) {
						self::retryBack( $e['name'] ); // the log write was not confirmed: the entry stays
						continue;
					}
					self::retryRemove( $e['name'] );
				}
			}
		);
		return count( self::retryEntries() );
	}

	/** Entries retryGroups() always looks at per call, whatever the deadline says. */
	const RETRY_MIN = 5;

	/**
	 * Append rows to the change log and plan a tick.
	 *
	 * @param int[] $ids Product ids (parents).
	 * @return bool true when every row was written (confirmed).
	 */
	private static function log( array $ids ) {
		$store = null;
		$all   = true;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			try {
				$store = $store ? $store : new Store();
				$store->addChange( $id, 'u' );
			} catch ( \Throwable $e ) {
				$all = false;
				continue;
			}
		}
		$now = time();
		if ( $store && $now - self::$scheduled >= 5 ) {
			self::$scheduled = $now;
			Scheduler::schedule( 15 );
		}
		return $all;
	}

	/** Polylang saved a product with its translations: the product and the whole group (after the save). */
	public static function pllSavePost( $post_id, $post = null, $translations = array() ) {
		if ( ! self::ml() || 'product' !== get_post_type( (int) $post_id ) ) {
			return;
		}
		self::resetMemo();
		$ids = array( (int) $post_id );
		foreach ( (array) $translations as $tid ) {
			$ids[] = (int) $tid;
		}
		self::log( array_merge( $ids, self::withGroup( (int) $post_id ) ) );
	}

	/** Price, stock, SKU, GTIN or visibility meta changed: translations that sync it belong to the group. */
	public static function meta( $a, $post_id = 0, $key = '' ) {
		// added_/updated_post_meta: ( $meta_id, $post_id, $key ); deleted_post_meta: ( $meta_ids, $post_id, $key ).
		if ( ! in_array( $key, self::META_KEYS, true ) || ! self::ml() ) {
			return;
		}
		$t = get_post_type( (int) $post_id );
		if ( 'product' === $t || 'product_variation' === $t ) {
			self::touch( (int) $post_id );
		}
	}

	/** @var int Terms with more objects than this ask for a rebuild instead of one log row per product (tests lower it). */
	public static $termLimit = 3000;

	/**
	 * A term with a very large number of products changed: a rebuild (and a sweep) is requested in every active language slot,
	 * not only slot '' (D3.6C). Without language slots it is the 1.2 request for slot ''.
	 */
	private static function bigTerm() {
		if ( self::ml() ) {
			foreach ( Scheduler::slots() as $slot ) {
				if ( '' !== $slot ) {
					Scheduler::requestRebuild( 'term', false, $slot );
				}
			}
			update_option( self::OPT_SWEEP_REQ, time(), false );
			return;
		}
		Scheduler::requestRebuild( 'term', false );
	}

	/** A term is about to be deleted: its products are read before the relations go (delete_term fires too late for that). */
	public static function preDeleteTerm( $term_id, $taxonomy ) {
		if ( ! self::ml() || ( 'product_cat' !== $taxonomy && 'product_tag' !== $taxonomy && 0 !== strpos( (string) $taxonomy, 'pa_' ) ) ) {
			return;
		}
		$ids = get_objects_in_term( (int) $term_id, $taxonomy );
		if ( is_wp_error( $ids ) || ! $ids ) {
			return;
		}
		if ( count( $ids ) > self::$termLimit ) {
			self::bigTerm();
			return;
		}
		foreach ( $ids as $id ) {
			self::touch( (int) $id );
		}
	}

	/** The list of languages changed (added, edited, new default): the registry snapshot is stale and every slot sweeps again. */
	public static function languagesChanged() {
		if ( ! Languages::gate() ) {
			return;
		}
		update_option( self::OPT_LANG_STALE, time(), false );
		update_option( self::OPT_SWEEP_REQ, time(), false );
	}

	/** @param int|\WC_Product $product Product, variation or id. */
	public static function product( $product ) {
		$id = is_object( $product ) ? $product->get_id() : (int) $product;
		self::touch( $id );
	}

	public static function post( $post_id ) {
		$t = get_post_type( $post_id );
		if ( 'product' === $t || 'product_variation' === $t ) {
			self::touch( (int) $post_id );
		}
	}

	public static function transition( $new, $old, $post ) {
		if ( $new !== $old && $post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			self::touch( (int) $post->ID );
		}
	}

	public static function objectTerms( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = array() ) {
		if ( ( 'language' === $taxonomy || 'post_translations' === $taxonomy ) && self::ml() ) {
			self::resetMemo(); // a language or a group changed: earlier group lookups of this request are stale
		}
		if ( 'product_visibility' === $taxonomy && self::ml() && 'product' === get_post_type( (int) $object_id ) ) {
			self::touch( (int) $object_id ); // catalog visibility and out-of-stock live in this taxonomy
			return;
		}
		if ( 'language' === $taxonomy && self::ml() && 'product' === get_post_type( (int) $object_id ) ) {
			// A product changed language: it is logged once, and every slot looks it up (the old slot deletes it, the new
			// one indexes it). Its group is logged with it.
			self::touch( (int) $object_id );
			return;
		}
		if ( 'post_translations' === $taxonomy && self::ml() ) {
			// A translation group changed. The members before are the objects still on the old group terms (the object itself
			// has just left them), the members after are the objects on the new ones.
			$ids = array( (int) $object_id );
			foreach ( array_merge( (array) $old_tt_ids, (array) $tt_ids ) as $tt ) {
				$t = get_term_by( 'term_taxonomy_id', (int) $tt, 'post_translations' );
				if ( $t instanceof \WP_Term ) {
					$in = get_objects_in_term( $t->term_id, 'post_translations' );
					if ( is_array( $in ) ) {
						$ids = array_merge( $ids, array_map( 'intval', $in ) );
					}
				}
			}
			$products = array();
			foreach ( array_unique( $ids ) as $i ) {
				if ( 'product' === get_post_type( $i ) ) {
					$products[] = $i;
				}
			}
			self::log( $products );
			return;
		}
		if ( 'product_cat' === $taxonomy || 'product_tag' === $taxonomy || 0 === strpos( (string) $taxonomy, 'pa_' ) ) {
			self::touch( (int) $object_id );
		}
	}

	/** A term was renamed or deleted: re-sync its products (a very large term just forces a rebuild). */
	public static function term( $term_id, $tt_id, $taxonomy ) {
		if ( 'product_cat' !== $taxonomy && 'product_tag' !== $taxonomy && 0 !== strpos( (string) $taxonomy, 'pa_' ) ) {
			return;
		}
		$ids = get_objects_in_term( (int) $term_id, $taxonomy );
		if ( is_wp_error( $ids ) || ! $ids ) {
			return;
		}
		if ( count( $ids ) > self::$termLimit ) {
			self::bigTerm();
			return;
		}
		foreach ( $ids as $id ) {
			self::touch( (int) $id );
		}
	}

	/** Log a change for a product (variations map to their parent). */
	public static function touch( $id ) {
		if ( $id <= 0 || ! Scheduler::indexingEnabled() ) {
			return;
		}
		if ( 'product_variation' === get_post_type( $id ) ) {
			$parent = (int) wp_get_post_parent_id( $id );
			if ( $parent > 0 ) {
				$id = $parent;
			}
		}
		// Every change is logged, also repeated ones for the same product in one request. Skipping them would lose
		// a change when a long running process (import, CLI) saves a product again after the scheduler has already
		// read it. The scheduler merges the rows of one product when it applies them.
		// 1.3 with language slots: the product and its translation group (translations sync price, stock, categories).
		if ( self::ml() ) {
			self::log( self::withGroup( $id ) );
			return;
		}
		try {
			( new Store() )->addChange( $id, 'u' );
		} catch ( \Throwable $e ) {
			return;
		}
		// One scheduling call per few seconds is enough (it only pulls the next tick forward).
		$now = time();
		if ( $now - self::$scheduled >= 5 ) {
			self::$scheduled = $now;
			Scheduler::schedule( 15 );
		}
	}

	/**
	 * Apply a slice of the log to one generation.
	 *
	 * @param Store      $store      Store.
	 * @param int        $g          Generation.
	 * @param string     $lang       Engine language.
	 * @param ItemSource $source     Source of current product state.
	 * @param int        $limit      Max log rows.
	 * @param int        $after      Only versions above this.
	 * @param bool       $vocabFlag  Set to true when a raw strong word appeared or disappeared (by reference).
	 * @return bool True when the log is exhausted for this generation.
	 *
	 * Language slots (D1.1): $source->load() answers an item (KNOWN, in this slot), null (NONE, other language, confirmed gone:
	 * the product is deleted from this slot) or throws LangLookupFailed (FAILED). The exception leaves this method before the
	 * setGen() below, so a failed lookup acknowledges nothing and the watermark (applied_ver) stays where it was; items already
	 * written in this batch are idempotent and are written again.
	 */
	public static function apply( Store $store, $g, $lang, ItemSource $source, $limit, $after, &$vocabFlag ) {
		$rows = $store->changesAfter( $after, $limit );
		if ( ! $rows ) {
			return true;
		}
		$latest = array();
		$max    = $after;
		foreach ( $rows as $r ) {
			$latest[ (int) $r['pid'] ] = $r['op'];
			$max                       = max( $max, (int) $r['ver'] );
		}
		$ix  = new Indexer( $store, $g, $lang );
		$run = function () use ( $latest, $source, $ix, &$vocabFlag ) {
			foreach ( array_keys( $latest ) as $pid ) {
				$item = $source->load( $pid );
				$res  = $item ? $ix->upsert( $item ) : $ix->delete( $pid );
				if ( $res['vocab'] ) {
					$vocabFlag = true;
				}
			}
		};
		if ( $source instanceof LangItemSource ) {
			$source->batch( $run ); // one registry read for the whole batch
		} else {
			$run();
		}
		$store->setGen( $g, array( 'applied_ver' => $max ) );
		Memory::relax( array_keys( $latest ) );
		return count( $rows ) < $limit;
	}

	// ------------------------------------------------------------------ reconciliation sweep (design D3.1, D3.2, D3.4-D3.7)

	/** A new sweep of a slot starts this long after the previous one started (6 days: it finishes within the 7 day limit). */
	const SWEEP_CYCLE = 518400;
	/** A completed sweep older than this is reported as overdue in the diagnostics. */
	const SWEEP_MAX_AGE = 604800;
	/** Products per sweep batch. */
	const SWEEP_BATCH = 10;
	/** The guaranteed share is given every this many ticks of the slot. */
	const SWEEP_EVERY = 10;
	/** A sweep (both phases) must finish within this many days under constant load, with the default budget (D3.7). */
	const SWEEP_TARGET_DAYS = 5;
	/** Slots that share the tick budget in the worst case (commit 5 runs them round robin: each slot gets every fourth tick). */
	const SWEEP_SLOTS = 4;
	/** Most products a sweep is forced to work through in one tick when it is behind its schedule (D3.7). */
	const SWEEP_FORCE_CAP = 200;
	/** A sweep that finished with failed lookups is tried again after this many seconds, at most SWEEP_RETRIES times per cycle (D3.10). */
	const SWEEP_RETRY = 3600;
	const SWEEP_RETRIES = 3;
	/** Share of the hourly CPU budget the sweep may use when it is behind, even when the budget is spent. */
	const SWEEP_RESERVE = 0.1;

	/**
	 * Products the sweep must work through in one guaranteed share, scaled by the size of the generation (D3.7).
	 *
	 * The arithmetic: a sweep loads every product twice (phase a: the products of the language, phase b: the documents), so it
	 * needs 2 x n_docs loads. Under constant load the only certain progress is the guaranteed share, given every SWEEP_EVERY-th
	 * tick of the slot. During a rebuild or a backlog the scheduler ticks every Scheduler::PAUSE seconds (12 s), and with
	 * SWEEP_SLOTS slots a slot gets every fourth of those ticks. In SWEEP_TARGET_DAYS days that is
	 * days x 86400 / (12 x 4) ticks per slot, so ticks / SWEEP_EVERY shares (5 days: 9,000 ticks, 900 shares). With
	 * n_docs = 20,000 the sweep needs 40,000 loads / 900 shares = 45 products per share (the minimum is SWEEP_BATCH). Measured
	 * at about 1.3 ms per product (fix4.php) that is about 0.06 s of CPU in every tenth tick, about 2 % on top of the 0.3 s
	 * slice. The opportunistic share (what is left of the slice) only makes it faster. The guaranteed share is only a floor:
	 * when the CPU budget is spent the tick is skipped, so progress is also tied to time (sweepForced(), D3.7).
	 *
	 * @param int $nDocs Documents in the active generation.
	 * @return int
	 */
	public static function sweepGuaranteed( $nDocs ) {
		$ticks  = self::SWEEP_TARGET_DAYS * 86400 / ( Scheduler::PAUSE * self::SWEEP_SLOTS );
		$shares = max( 1, (int) floor( $ticks / self::SWEEP_EVERY ) );
		return max( self::SWEEP_BATCH, (int) ceil( 2 * max( 0, (int) $nDocs ) / $shares ) );
	}

	/**
	 * Days a sweep of $nDocs documents needs under constant load (only the guaranteed share), for the arithmetic in the docs and
	 * the test.
	 *
	 * @param int $nDocs Documents.
	 * @return float
	 */
	public static function sweepDays( $nDocs ) {
		$per   = self::sweepGuaranteed( $nDocs );
		$sharesNeeded = ceil( 2 * max( 0, (int) $nDocs ) / $per );
		return $sharesNeeded * self::SWEEP_EVERY * Scheduler::PAUSE * self::SWEEP_SLOTS / 86400;
	}

	/**
	 * Products one sweep call must work through at least (D3.7c). Inside the budget: the forced catch-up, and in every SWEEP_EVERY-th
	 * tick the guaranteed share too (it is NOT given in the other ticks: min = forced there). Outside the budget (spent): the forced
	 * catch-up, but at most what the reserve that is left can pay for (SWEEP_COST seconds per product), and never less than one batch.
	 *
	 * @param int   $nDocs       Documents of the active generation.
	 * @param int   $forced      sweepForced().
	 * @param int   $ticks       Tick count of the sweep.
	 * @param bool  $outside     The CPU budget is spent.
	 * @param float $reserveLeft CPU seconds of the reserve that are left (outside only).
	 * @return int
	 */
	public static function sweepMin( $nDocs, $forced, $ticks, $outside, $reserveLeft = 0.0 ) {
		if ( $outside ) {
			$cap = (int) floor( max( 0.0, (float) $reserveLeft ) / Scheduler::SWEEP_COST );
			return max( self::SWEEP_BATCH, min( $forced > 0 ? (int) $forced : self::SWEEP_BATCH, $cap ) );
		}
		return 0 === (int) $ticks % self::SWEEP_EVERY ? max( self::sweepGuaranteed( $nDocs ), (int) $forced ) : (int) $forced;
	}

	/**
	 * Products the sweep must work through in this tick to stay on schedule (D3.7): the sweep is expected to have looked at
	 * 2 x n_docs x elapsed / SWEEP_TARGET_DAYS products by now. Time, not the number of ticks, decides: when the CPU budget
	 * has made ticks rare or empty the sweep falls behind, and the forced work catches up (at most SWEEP_FORCE_CAP per tick).
	 *
	 * @param int   $nDocs Documents in the active generation.
	 * @param array $st    Sweep state.
	 * @param int   $now   Time.
	 * @return int 0 when the sweep is on schedule or not running.
	 */
	public static function sweepForced( $nDocs, array $st, $now ) {
		if ( 'idle' === $st['phase'] || ! $st['started'] ) {
			return 0;
		}
		$expected = 2 * max( 0, (int) $nDocs ) * max( 0, $now - (int) $st['started'] ) / ( self::SWEEP_TARGET_DAYS * 86400 );
		$behind   = $expected - (int) $st['checked'];
		if ( $behind <= 0 ) {
			return 0;
		}
		return (int) min( self::SWEEP_FORCE_CAP, max( self::SWEEP_BATCH, ceil( $behind ) ) );
	}

	/**
	 * The sweep state of a slot with defaults.
	 *
	 * @param mixed $stored Stored state.
	 * @return array
	 */
	public static function sweepDefaults( $stored ) {
		return wp_parse_args(
			is_array( $stored ) ? $stored : array(),
			array(
				'g'             => 0,
				'phase'         => 'idle', // idle | a (membership and content, forward over the language's products) | b (surplus documents).
				'cursor_pid'    => '0',
				'cursor_d'      => 0,
				'started'       => 0,
				'req'           => 0, // The sweep request (OPT_SWEEP_REQ) this sweep answered: a request is consumed, never raced.
				'open'          => 0, // 1 while a batch is under way: an interrupted batch may have lost a vocabulary signal (D3.5).
				'checked'       => 0,
				'repaired'      => 0,
				'failed'        => 0, // Products whose language lookup failed (skipped, D3.6).
				'retries'       => 0, // Retry sweeps started after a sweep with failed lookups, in this cycle (D3.10).
				'ticks'         => 0,
				'completed'     => 0, // Time the last sweep finished (the diagnostics show this, not the start).
				'done_checked'  => 0,
				'done_repaired' => 0,
				'done_failed'   => 0,
				'done_started'  => 0,
			)
		);
	}

	/**
	 * Does a sweep have to start now? It starts when none has run, when the generation changed, when the last start is
	 * SWEEP_CYCLE old, or when a sweep request (language list change, big term change) is newer than the one the last sweep answered.
	 *
	 * @param array $st  State.
	 * @param int   $g   Active generation.
	 * @param int   $now Time.
	 * @return bool
	 */
	public static function sweepDue( array $st, $g, $now ) {
		if ( 'idle' !== $st['phase'] ) {
			return (int) $st['g'] !== (int) $g; // A running sweep of another generation is void.
		}
		if ( ! $st['started'] || (int) $st['g'] !== (int) $g || $now - (int) $st['started'] >= self::SWEEP_CYCLE || (int) get_option( self::OPT_SWEEP_REQ, 0 ) > (int) $st['req'] ) {
			return true;
		}
		// D3.10: a sweep that finished with failed lookups was not a full reconciliation: try again soon, a few times per cycle.
		return (int) $st['done_failed'] > 0 && (int) $st['retries'] < self::SWEEP_RETRIES && $now - (int) $st['completed'] >= self::SWEEP_RETRY;
	}

	/**
	 * Seconds until the sweep wants a tick (D3.10.1): soon while it runs, at once when a start is due, and when the retry of a sweep that
	 * finished with failed lookups falls due, or the next cycle starts. The scheduler is woken for it even in a shop with no changes and
	 * no builds.
	 *
	 * @param array $st  Sweep state (sweepDefaults()).
	 * @param int   $g   Active generation.
	 * @param int   $now Time.
	 * @return int
	 */
	public static function sweepNextIn( $st, $g, $now ) {
		$st = self::sweepDefaults( $st );
		if ( 'idle' !== $st['phase'] ) {
			return Scheduler::PAUSE;
		}
		if ( self::sweepDue( $st, $g, $now ) ) {
			return 5;
		}
		$at = (int) $st['started'] + self::SWEEP_CYCLE;
		if ( (int) $st['done_failed'] > 0 && (int) $st['retries'] < self::SWEEP_RETRIES ) {
			$at = min( $at, (int) $st['completed'] + self::SWEEP_RETRY );
		}
		return max( 5, $at - $now );
	}

	/**
	 * One step of the reconciliation sweep of an active generation: incremental and resumable (the state says where it is).
	 *
	 * Phase a walks the products of the slot's language in id order and upserts each one. Indexer::upsert compares the new
	 * normalised item with the stored snapshot (the `==` test, Indexer.php) and answers noop when the index is right, so a
	 * non-noop result is a deviation that is repaired on the spot and counted in `repaired`. That finds missing products and
	 * wrong content. Phase b walks the documents of the generation by document number and removes those whose product no
	 * longer belongs to the slot (deleted, other language, no language, hidden): surplus and wrong-language documents.
	 *
	 * Needs no empty change queue and holds no lock of its own (the caller holds the slot's lock). It works while the deadline
	 * has not passed, and at least $minProducts products when $must is set (the guaranteed share, sweepGuaranteed()).
	 *
	 * Failures: a failed language lookup of one product is counted in `failed` and skipped (no upsert, no deletion); the sweep has
	 * no watermark, so D1.1 still holds. A failed database read (the product list, the documents) throws and changes nothing: the
	 * caller keeps the old state and the same batch is read again (D3.3).
	 *
	 * Durable rebuild signal (D3.5): before a batch the state is saved through $persist with open = 1; open = 0 is saved with the
	 * batch result. If the process dies after an upsert, the next call sees open = 1 and raises the vocabulary flag, because the
	 * signal of the lost batch cannot be known.
	 *
	 * @param Store         $store      Store.
	 * @param int           $g          Active generation.
	 * @param string        $lang       Engine language.
	 * @param ItemSource    $source     Source of the slot's products.
	 * @param array         $st         State (sweepDefaults()).
	 * @param float         $deadline   microtime() until which batches may start.
	 * @param bool          $must       Run at least $minProducts products.
	 * @param bool          $vocabFlag  Set to true when a raw strong word appeared or disappeared (by reference).
	 * @param callable|null $persist    function ( array $state, bool $vocab ): bool. Saves the state (called before and after each batch)
	 *                                  and, when $vocab is true, the rebuild signal in the same write. Returns false when nothing was saved.
	 * @param int           $minProducts Guaranteed products when $must.
	 * @param float|null    $cpuCap     D3.7d: CPU seconds this call may use (measured between batches with getrusage, not estimated); the
	 *                                  call stops before the next batch once the measured CPU has reached it, so the overrun is one batch at most.
	 *                                  The product estimate ($minProducts) is for planning only.
	 * @return array New state.
	 */
	public static function sweep( Store $store, $g, $lang, ItemSource $source, array $st, $deadline, $must, &$vocabFlag, $persist = null, $minProducts = self::SWEEP_BATCH, $cpuCap = null ) {
		$now = time();
		if ( ! empty( $st['open'] ) ) {
			$vocabFlag  = true; // An earlier batch did not finish: its vocabulary signal may be lost.
			$st['open'] = 0;
		}
		if ( self::sweepDue( $st, $g, $now ) ) {
			$cycle = ! $st['started'] || (int) $st['g'] !== (int) $g || $now - (int) $st['started'] >= self::SWEEP_CYCLE || (int) get_option( self::OPT_SWEEP_REQ, 0 ) > (int) $st['req'];
			$st    = array_merge(
				$st,
				array(
					'retries'    => $cycle ? 0 : (int) $st['retries'] + 1,
					'g'          => (int) $g,
					'phase'      => 'a',
					'cursor_pid' => '0',
					'cursor_d'   => 0,
					'started'    => $now,
					'req'        => (int) get_option( self::OPT_SWEEP_REQ, 0 ),
					'checked'    => 0,
					'repaired'   => 0,
					'failed'     => 0,
				)
			);
		}
		if ( 'idle' === $st['phase'] ) {
			return $st;
		}
		$lang_source = $source instanceof LangItemSource ? $source : null;
		$was_tolerant = $lang_source ? $lang_source->tolerant : false;
		if ( $lang_source ) {
			$lang_source->tolerant = true; // restored in the finally below: Builder must never see tolerant mode (D3.9, D1.1)
		}
		$ix       = new Indexer( $store, (int) $g, $lang );
		$done     = 0; // products worked through in this call
		$cpu0     = Scheduler::cpu();
		$batches  = 0;
		$notified = false; // the vocabulary signal has been saved together with a batch result
		$run      = function () use ( &$st, &$done, &$batches, &$vocabFlag, &$notified, $store, $g, $ix, $source, $lang_source, $deadline, $must, $minProducts, $persist, $cpuCap, $cpu0 ) {
			while ( 'idle' !== $st['phase'] && ( ( $must && $done < $minProducts ) || microtime( true ) < $deadline ) ) {
				if ( null !== $cpuCap && $batches > 0 && Scheduler::cpu() - $cpu0 >= (float) $cpuCap ) {
					break; // D3.7d: the measured CPU has reached the cap: the overrun is the one batch that was already running
				}
				++$batches;
				$wrote = false;
				$batch = $st;
				if ( $persist ) {
					$batch['open'] = 1;
					if ( ! call_user_func( $persist, $batch, $vocabFlag && ! $notified ) ) {
						throw new \RuntimeException( 'NordicSearch sweep state could not be saved' ); // no index change before the marker is saved (D3.5.1)
					}
					$notified = $notified || $vocabFlag;
				}
				try {
					if ( 'a' === $batch['phase'] ) {
						$r = $source->next( $batch['cursor_pid'], self::SWEEP_BATCH );
						if ( $lang_source && $lang_source->failedIds ) {
							$batch['failed'] += count( $lang_source->failedIds );
							$lang_source->failedIds = array();
						}
						foreach ( $r['items'] as $item ) {
							$res = $ix->upsert( $item );
							$wrote = $wrote || ! $res['noop'];
							++$batch['checked'];
							++$done;
							if ( ! $res['noop'] ) {
								++$batch['repaired'];
							}
							if ( $res['vocab'] ) {
								$vocabFlag = true;
							}
						}
						$batch['cursor_pid'] = (string) $r['cursor'];
						if ( ! $r['items'] ) {
							$done += self::SWEEP_BATCH; // an empty batch (the scan cap was reached) still counts as work
						}
						if ( $r['done'] ) {
							$batch['phase']    = 'b';
							$batch['cursor_d'] = 0;
						}
					} else {
						$rows = $store->docsAfter( (int) $g, (int) $batch['cursor_d'], self::SWEEP_BATCH ); // strict: throws when the read fails.
						foreach ( $rows as $row ) {
							$pid = (int) $row['pid'];
							++$batch['checked'];
							++$done;
							try {
								$gone = null === $source->load( $pid );
							} catch ( LangLookupFailed $e ) {
								++$batch['failed']; // D3.6: no deletion on the strength of a failed lookup, and carry on.
								$gone = false;
							}
							if ( $gone ) {
								$res   = $ix->delete( $pid );
								$wrote = true;
								++$batch['repaired'];
								if ( $res['vocab'] ) {
									$vocabFlag = true;
								}
							}
							$batch['cursor_d'] = (int) $row['d'];
						}
						if ( count( $rows ) < self::SWEEP_BATCH ) {
							$batch['phase']         = 'idle';
							$batch['completed']     = time();
							$batch['done_checked']  = (int) $batch['checked'];
							$batch['done_repaired'] = (int) $batch['repaired'];
							$batch['done_failed']   = (int) $batch['failed'];
							$batch['done_started']  = (int) $batch['started'];
						}
					}
				} catch ( \Throwable $e ) {
					if ( $persist && ! $wrote && ! $vocabFlag ) {
						$st['open'] = 0; // nothing was written: no signal can be lost.
						call_user_func( $persist, $st, false );
					}
					throw $e;
				}
				$batch['open'] = 0;
				$st            = $batch;
				if ( $persist ) {
					// The vocabulary signal is saved in the same write as the cleared marker (D3.5.1): a kill right after this call
					// cannot lose it. D3.5.2: a persist that fails after a batch ends the sweep (the batch is written, the state is not:
					// the marker stays open and the next call raises the vocabulary signal).
					if ( ! call_user_func( $persist, $st, $vocabFlag && ! $notified ) ) {
						throw new \RuntimeException( 'NordicSearch sweep state could not be saved after a batch' );
					}
					$notified = $notified || $vocabFlag;
				}
			}
		};
		try {
			if ( $lang_source ) {
				$lang_source->batch( $run );
			} else {
				$run();
			}
		} finally {
			if ( $lang_source ) {
				$lang_source->tolerant = $was_tolerant;
			}
		}
		return $st;
	}
}

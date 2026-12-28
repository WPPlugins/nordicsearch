<?php
/**
 * Background indexing through Action Scheduler (bundled with WooCommerce; its global settings are never changed).
 *
 * State is kept per slot (1.3): one generation per slot, with its own options and state. Slot '' is the 1.2 slot: the same option
 * names, data and behaviour as 1.2, no migration and no rebuild on upgrade. With a READY language adapter (and the gate open:
 * Languages::gate()) every language is a slot with a slug, run round robin by runSlots() under ONE lock, one time slice and one CPU
 * budget; the old mixed generation of slot '' is retired (ownership, D2.1). Without one everything is 1.2 (G0).
 *
 * One unique action `nordicsearch_tick` does all work in slices of at most ~5 seconds:
 *   1. apply logged changes to the active generation
 *   2. start a rebuild when the policy says so
 *   3. advance the rebuild (resumable), switch generations atomically when complete
 *   4. clean up retired generations
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

/** A tick (or a part of it) is given up quietly: nothing was changed, nothing counts as a failure; the tick comes back soon. */
class TickAborted extends \RuntimeException {
}

/** The pointer of a language slot could not be READ (a database error): never the same as 'the slot has no generation' (opus, D4.11.3). */
final class PointerReadFailed extends TickAborted {
}

final class Scheduler {

	const HOOK         = 'nordicsearch_tick';
	const WATCHDOG     = 'nordicsearch_watchdog';
	const GROUP        = 'nordicsearch';
	const ENGINE_VER   = 2; // 2: variant U (UNICODE) for da, de, es, nb, it; tokeniseringen ændret, så indekset genopbygges
	/**
	 * Data version of a generation: 2 = the gtins table is filled. A generation with a lower data version still serves
	 * search (tokenisation is unchanged), but is rebuilt in the background; GTIN lookup is off until the new one is active.
	 */
	const DATA_VER     = 2;
	/**
	 * Seconds of work per tick (one batch may overrun it a little), the pause before the next tick during a rebuild.
	 * 0.3 s / 12 s is the only measured combination that keeps product page and checkout within +10 % (p95) while a
	 * rebuild runs on one shared vCPU (G2); 2/2, 1/3, 0.5/6 gave +17 to +66 %. The price is a slow first build (about
	 * 20 minutes for 20,000 products). An adaptive pause (fast when the site is idle) is a possible later improvement.
	 */
	const SLICE        = 0.3;
	const PAUSE        = 12;
	/** A retired generation is kept this long for searches that already started on it. */
	const GRACE        = 120;
	const OPT_ACTIVE   = 'nordicsearch_active';
	const OPT_SCHED    = 'nordicsearch_sched';
	/** Shared state of the tick: round-robin cursor, the CPU budget log, the sweep reserve log (D3.7c). */
	const OPT_SLOTS    = 'nordicsearch_slots';
	/** Ownership of the generations: array( phase, from, to, since, absent_since ). 'to' is '' (1.2) or 'ml' (language slots), D2.1. */
	const OPT_OWNER    = 'nordicsearch_owner';
	/** Queued requests of a slot with a slug: one option row per request, named prefix + slug + '|' + revision (D3.11.1). */
	const REQ_PREFIX   = 'nordicsearch_rreq_';
	/** The tick has been on hold (adapter NOT_READY) for longer than this many seconds: the change log is cut and every slot rebuilds when the adapter is READY again (opus 4). */
	const HOLD_MAX     = 604800;
	/** Seconds the janitor (purge of retired generations) gets of its own, outside the slice of the slots (opus 2). */
	const JANITOR_SLICE = 0.05;
	/** A slot that has been failing for longer than this many seconds is discarded (D4.7). */
	const FAIL_DISCARD = 86400;
	/** Seconds of CPU the sweep is assumed to need per product when it is forced through the reserve (measured 1.3 ms, D3.7). */
	const SWEEP_COST   = 0.003;

	public static function hooks() {
		add_action( self::HOOK, array( __CLASS__, 'tick' ) );
		add_action( self::WATCHDOG, array( __CLASS__, 'watchdog' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensureWatchdog' ) );
	}

	// ------------------------------------------------------------------ state

	/**
	 * Normalise a slot name. null and '' are the 1.2 slot; any other name must look like a Polylang slug.
	 *
	 * @param string|null $slug Slot.
	 * @return string
	 */
	public static function slot( $slug ) {
		$slug = null === $slug ? '' : (string) $slug;
		if ( '' !== $slug && ! preg_match( '/^[a-z0-9_-]{2,10}$/D', $slug ) ) {
			throw new \InvalidArgumentException( 'Invalid slot name' );
		}
		return $slug;
	}

	/** Option holding the active generation of a slot ('' keeps the 1.2 name). */
	public static function optActive( $slug = '' ) {
		$slug = self::slot( $slug );
		return '' === $slug ? self::OPT_ACTIVE : self::OPT_ACTIVE . '__' . $slug;
	}

	/** Option holding the scheduler state of a slot ('' keeps the 1.2 name). */
	public static function optSched( $slug = '' ) {
		$slug = self::slot( $slug );
		return '' === $slug ? self::OPT_SCHED : self::OPT_SCHED . '__' . $slug;
	}

	/**
	 * The advisory lock. ONE lock for every slot (D4.3, 1.3 commit 5): creation, publication, retire, pruning and adoptOrphans of all
	 * slots are decided under it, so two ticks can never decide differently about the same generation, and every generation has one
	 * owner (its site_lang). The slot argument is kept for the callers; the answer is always the 1.2 name `tick`.
	 */
	public static function lockKey( $slug = '' ) {
		self::slot( $slug );
		return 'tick';
	}

	/**
	 * Every slot that has state: '' first, then the slugs that have an option, sorted. Not strict: see slotsStrict() for decisions.
	 *
	 * @return string[]
	 */
	public static function slots() {
		global $wpdb;
		$slugs = array();
		$rows  = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPT_ACTIVE . '__' ) . '%', $wpdb->esc_like( self::OPT_SCHED . '__' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as $name ) {
			$slug = substr( $name, strpos( $name, '__' ) + 2 );
			if ( preg_match( '/^[a-z0-9_-]{2,10}$/D', $slug ) ) {
				$slugs[ $slug ] = true;
			}
		}
		$slugs = array_keys( $slugs );
		sort( $slugs );
		return array_merge( array( '' ), $slugs );
	}

	/**
	 * The slots that own anything, read strictly (D4.2): the slugs with a slot option plus the slugs that own a generation row
	 * (gen.site_lang), so a generation without a slot option still has its owner. A failed read (SQL error, query() false) gives null,
	 * and the caller must then prune nothing and clean up nothing: a failure may never turn into "only slot ''".
	 *
	 * @param Store|null $store Store.
	 * @return string[]|null '' first, then the slugs sorted; null when a read failed.
	 */
	public static function slotsStrict( $store = null ) {
		global $wpdb;
		$store = $store ? $store : new Store();
		if ( isset( $wpdb->ready ) && false === $wpdb->ready ) {
			return null;
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPT_ACTIVE . '__' ) . '%', $wpdb->esc_like( self::OPT_SCHED . '__' ) . '%' ) );
		if ( false === $r || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return null;
		}
		$slugs = array();
		foreach ( $wpdb->last_result as $row ) {
			$slug = substr( (string) $row->option_name, strpos( (string) $row->option_name, '__' ) + 2 );
			if ( preg_match( '/^[a-z0-9_-]{2,10}$/D', $slug ) ) {
				$slugs[ $slug ] = true;
			}
		}
		$gens = get_option( 'nordicsearch_db_version' ) === Schema::DB_VERSION ? $store->genSlots() : array(); // no site_lang column before schema 5
		if ( null === $gens ) {
			return null;
		}
		foreach ( $gens as $slug ) {
			if ( preg_match( '/^[a-z0-9_-]{2,10}$/D', $slug ) ) {
				$slugs[ $slug ] = true;
			}
		}
		$slugs = array_keys( $slugs );
		sort( $slugs );
		return array_merge( array( '' ), $slugs );
	}

	public static function active( $slug = '' ) {
		$slug = self::slot( $slug );
		// D4.10.1: the pointer of a language slot is read straight from the database (the authoritative copy); a persistent object cache
		// can hold a value that was never committed. Slot '' keeps the 1.2 path.
		if ( '' === $slug ) {
			$a = get_option( self::optActive( $slug ), array() );
		} else {
			// A failed read is NOT 'no generation': it throws, and the callers skip the slot (no retire, no rule (c) rebuild).
			$r = self::readOptionStrict( self::optActive( $slug ) );
			if ( null === $r ) {
				throw new PointerReadFailed( 'NordicSearch could not read the active pointer of a language slot' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			$a = $r['value'];
		}
		$def = array(
			'g'      => 0,
			'lang'   => '',
			'engine' => 0,
			'data'   => 1,
			'n'      => 0,
			'built'  => 0,
			'usable' => false,
		);
		if ( '' !== $slug ) {
			$def['site'] = $slug; // The slot a generation serves (gen.site_lang). Slot '' has no such key: 1.2 data is unchanged.
		}
		return wp_parse_args( is_array( $a ) ? $a : array(), $def );
	}

	public static function sched( $slug = '' ) {
		$slug = self::slot( $slug );
		$s    = get_option( self::optSched( $slug ), array() );
		$def  = array(
			'policy'   => Policy::fresh(),
			'budget'   => array(),
			'building' => 0,
			'error'    => '',
			'fails'    => 0,
			'retired'  => array(),
			'last_end' => 0,
			'reason'   => '',
			'products' => 0,
		);
		if ( '' !== $slug ) {
			$def['next_at']     = 0; // Back-off of this slot only (a failed slot is skipped until then). Slot '' backs off through the tick.
			$def['sweep']       = array(); // Reconciliation sweep state (Changes::sweepDefaults). Slot '' has no sweep: 1.2 data is unchanged.
			$def['fail_since']  = 0; // Start of the current run of failures (D4.7: more than 24 hours and the slot is discarded).
			$def['products_at'] = 0; // Time of the last product count (language slots count at most hourly, D4.1).
			$def['gone']        = 0; // Time the slot was retired because its language is gone.
		}
		return wp_parse_args( is_array( $s ) ? $s : array(), $def );
	}

	private static function saveSched( array $s, $slug = '' ) {
		return update_option( self::optSched( $slug ), $s, false );
	}

	private static function saveActive( array $a, $slug = '' ) {
		Search::forget();
		if ( '' !== $slug ) {
			if ( ! self::writeActiveDirect( $slug, $a ) ) {
				throw new \RuntimeException( 'NordicSearch could not save the active generation of a language slot' );
			}
			return;
		}
		update_option( self::optActive( $slug ), $a, true );
	}

	/**
	 * Write the active pointer of a language slot straight to the database (D4.10.1): $wpdb->update (insert when the row is missing) with
	 * its result checked, a read-back, and then the object cache entry (and the autoload bundle) is dropped. Never update_option(): that
	 * publishes the new value to the object cache at once, before anything is committed.
	 *
	 * @return bool true when the pointer in the database equals $a.
	 */
	private static function writeActiveDirect( $slug, array $a ) {
		global $wpdb;
		$name = self::optActive( $slug );
		$val  = maybe_serialize( $a );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->update( $wpdb->options, array( 'option_value' => $val, 'autoload' => 'yes' ), array( 'option_name' => $name ) );
		if ( false === $r ) {
			self::forgetOptionCache( $name );
			return false;
		}
		if ( 0 === (int) $r ) {
			$cur = self::readOptionFresh( $name );
			if ( null === $cur ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$ins = $wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $val, 'autoload' => 'yes' ) );
				if ( false === $ins ) {
					self::forgetOptionCache( $name );
					return false;
				}
			}
		}
		self::forgetOptionCache( $name );
		$chk = self::readOptionFresh( $name );
		return is_array( $chk ) && $chk == $a; // phpcs:ignore Universal.Operators.StrictComparisons
	}

	/** Is generation $g the one with status 'active' in the generation table? (The authoritative answer; Search validates the pointer with it.) */
	public static function genIsActive( $g ) {
		if ( (int) $g <= 0 ) {
			return false;
		}
		$row = ( new Store() )->gen( (int) $g, true );
		return $row && 'active' === $row['status'];
	}

	/**
	 * D4.10.1: make the pointer of a language slot agree with the generation table (under the lock). A pointer to a generation that is not
	 * 'active' (a process died between COMMIT and the pointer write) is moved to the slot's active generation; without one it is cleared
	 * (the slot rebuilds, the language is served by the WooCommerce fallback meanwhile).
	 */
	private static function repairActive( Store $store, $slug ) {
		if ( '' === $slug ) {
			return;
		}
		try {
			$a = self::active( $slug );
		} catch ( PointerReadFailed $e ) {
			return; // never repair (or clear) a pointer that could not be read
		}
		if ( $a['g'] && self::genIsActiveRow( $store, (int) $a['g'] ) ) {
			return;
		}
		$act = null;
		foreach ( $store->gensOfSlot( $slug ) as $r ) {
			if ( 'active' === $r['status'] && ( ! $act || (int) $r['g'] > (int) $act['g'] ) ) {
				$act = $r;
			}
		}
		if ( ! $act && ! $a['g'] ) {
			return;
		}
		if ( $act ) {
			$full = $store->gen( (int) $act['g'], true );
			self::saveActive(
				array(
					'g'      => (int) $act['g'],
					'lang'   => (string) $full['lang'],
					'engine' => (int) $full['engine_ver'],
					'data'   => (int) $full['data_ver'],
					'n'      => (int) $full['n_docs'],
					'built'  => (int) $full['built'],
					'usable' => true,
					'site'   => $slug,
				),
				$slug
			);
		} else {
			self::clearActive( $slug );
		}
	}

	private static function genIsActiveRow( Store $store, $g ) {
		$row = $store->gen( (int) $g, true );
		return $row && 'active' === $row['status'];
	}

	/**
	 * After an interrupted tick (opus 4): the active generation must exist in the generation table. Language slots are repaired from the
	 * table; slot '' (1.2 path, nothing changes in normal operation) is only checked passively: a pointer to a generation that is not
	 * active makes the slot unusable and forces a rebuild.
	 */
	private static function checkActiveExists( Store $store, $slug ) {
		if ( '' !== $slug ) {
			self::repairActive( $store, $slug );
			return;
		}
		$a = self::active( '' );
		if ( $a['g'] && ! self::genIsActiveRow( $store, (int) $a['g'] ) ) {
			$a['usable'] = false;
			$a['g']      = 0;
			self::saveActive( $a, '' );
			$s           = self::sched( '' );
			$s['policy'] = Policy::noteForce( $s['policy'], time() );
			$s['reason'] = 'interrupted';
			self::saveSched( $s, '' );
		}
	}

	/** An active option without a generation (the slot has nothing that serves). */
	private static function clearActive( $slug ) {
		$def = array(
			'g'      => 0,
			'lang'   => '',
			'engine' => 0,
			'data'   => 1,
			'n'      => 0,
			'built'  => 0,
			'usable' => false,
		);
		if ( '' !== $slug ) {
			$def['site'] = $slug;
		}
		self::saveActive( $def, $slug );
	}

	/**
	 * Read an option straight from the database (no cache), for the checks that a write really happened. update_option() returns false
	 * for an unchanged value, so its result cannot tell a failed write from a no-op: the read-back can (D3.5.2).
	 *
	 * @param string $name Option name.
	 * @return mixed|null null when missing or the read failed.
	 */
	public static function readOptionFresh( $name ) {
		$r = self::readOptionStrict( $name );
		return null === $r ? null : $r['value'];
	}

	/**
	 * Read an option from the database and tell 'missing' from 'the read failed'.
	 *
	 * @param string $name Option name.
	 * @return array|null array( found => bool, value => mixed|null ); null when the read FAILED.
	 */
	public static function readOptionStrict( $name ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $name ) );
		if ( false === $r || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return null;
		}
		if ( ! isset( $wpdb->last_result[0]->option_value ) ) {
			return array(
				'found' => false,
				'value' => null,
			);
		}
		return array(
			'found' => true,
			'value' => maybe_unserialize( $wpdb->last_result[0]->option_value ),
		);
	}

	/** Drop an option from the object cache (and the autoload bundle), so that the next read comes from the database. */
	private static function forgetOptionCache( $name ) {
		Search::forget(); // the pointer changed: what a search remembered for this request is dropped
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Shared state of the tick (round-robin cursor, CPU budget log, sweep reserve log). */
	public static function shared() {
		$x = get_option( self::OPT_SLOTS, array() );
		return wp_parse_args(
			is_array( $x ) ? $x : array(),
			array(
				'cursor' => 0,
				'budget' => array(),
				'rcpu'   => array(), // The sweep reserve: array( time, seconds ) pairs, one reserve for all slots (D3.7c).
				'hold_since'        => 0, // Start of the current hold (adapter NOT_READY on an established multi-language site).
				'recovery_hold'     => 0, // The hold (its hold_since) the marker belongs to: a new hold over HOLD_MAX needs a new marker (D4.11.1).
				'recovery'          => 0, // D4.11: time the recovery after a hold over HOLD_MAX started; kept until every affected slot has a new generation.
			)
		);
	}

	private static function saveShared( array $x ) {
		update_option( self::OPT_SLOTS, $x, false );
	}

	/** The ownership record (D2.1). */
	public static function owner() {
		$o = get_option( self::OPT_OWNER, array() );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'phase'        => 'done',
				'from'         => '',
				'to'           => '',
				'since'        => 0,
				'absent_since' => 0,
			)
		);
	}

	/** @var int|null Tests only: replaces the CPU budget per hour. */
	public static $budgetOverride = null;

	/** @var float|null Tests only: replaces the slice of a tick (0 = already spent: only the guaranteed work runs). */
	public static $sliceOverride = null;

	/** Seconds of work per tick. */
	private static function slice() {
		return null !== self::$sliceOverride ? (float) self::$sliceOverride : self::SLICE;
	}

	/** @var float CPU seconds this tick spent outside the budget (the sweep reserve): not counted again in the main budget (D3.7c). */
	private static $outsideCpu = 0.0;

	/** @var bool The retry queue of the group lookups has been worked through in this tick (once per tick, not once per slot). */
	private static $retryDone = false;

	public static function budgetLimit() {
		if ( null !== self::$budgetOverride ) {
			return (int) self::$budgetOverride;
		}
		return defined( 'NORDICSEARCH_CPU_BUDGET' ) ? (int) NORDICSEARCH_CPU_BUDGET : 120;
	}

	/**
	 * Indexing runs only when WooCommerce is present and the language is supported. A site that is established as multi-language
	 * (a READY registry now, or a READY snapshot while the adapter does not answer) always logs changes (D3.6A, opus 4): its slots
	 * have their own languages, so the locale of the site does not decide.
	 */
	public static function indexingEnabled() {
		return class_exists( 'WooCommerce' ) && ( null !== Settings::engineLanguage() || Languages::established() );
	}

	// ------------------------------------------------------------------ Action Scheduler glue

	/** Schedule (or pull forward) the single pending tick. */
	public static function schedule( $delay = 15 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$when = time() + max( 0, (int) $delay );
		$next = as_next_scheduled_action( self::HOOK, array(), self::GROUP );
		if ( is_int( $next ) && $next > 0 ) {
			if ( $next <= $when ) {
				return;
			}
			as_unschedule_action( self::HOOK, array(), self::GROUP );
		}
		// `true` = the tick that is running right now (it calls this to plan its successor). Action Scheduler's
		// uniqueness check counts that running action, so a unique insert would be refused and the chain would die.
		// No pending tick exists here (checked above), so a plain insert cannot create a duplicate.
		as_schedule_single_action( $when, self::HOOK, array(), self::GROUP, true !== $next );
	}

	public static function ensureWatchdog() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		// Version 2 of the watchdog runs every 5 minutes (1.0: hourly), so a killed job resumes quickly.
		if ( 2 !== (int) get_option( 'nordicsearch_watchdog_v', 0 ) ) {
			as_unschedule_all_actions( self::WATCHDOG, array(), self::GROUP );
			update_option( 'nordicsearch_watchdog_v', 2, false );
		}
		if ( ! as_has_scheduled_action( self::WATCHDOG, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 300, 300, self::WATCHDOG, array(), self::GROUP, true );
		}
	}

	/** Every 5 minutes: free a stuck job (per slot, D4.7), and make sure a tick is planned while there is work. */
	public static function watchdog() {
		if ( self::noteStalled( 'g0' !== Languages::mode() ) && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		self::schedule( 0 );
	}

	/**
	 * Count a stuck run in every slot whose progress has stood still (each slot has its own progress, D4.7) and start a new window.
	 *
	 * @param bool $withSlots Also the slots with a slug (multi-language mode).
	 * @return bool true when a slot was stuck.
	 */
	private static function noteStalled( $withSlots = true ) {
		$any = false;
		foreach ( self::slots() as $sl ) {
			if ( '' !== $sl && ! $withSlots ) {
				continue; // opus 5: language slots are only watched in multi-language mode; in 1.2 mode the watchdog is exactly the 1.2 one
			}
			if ( Diagnostics::stalled( null, $sl ) ) {
				if ( '' === $sl ) {
					self::noteFailure( 'stalled', $sl );
				} else {
					// Opus 7a: the watchdog does not hold the lock (the stuck process does). It never writes a slot's state: the failure is a queued
					// request that the next run of the slot counts under the lock.
					self::queueRequest( $sl, array( 'fail' => 'stalled' ) );
				}
				Diagnostics::restartWindow( $sl );
				$any = true;
			}
		}
		return $any;
	}

	/** Count a failed attempt (interrupted, stuck) without losing an earlier error text. */
	public static function noteFailure( $code, $slug = '' ) {
		$slug       = self::slot( $slug );
		$s          = self::sched( $slug );
		$s['fails'] = (int) $s['fails'] + 1;
		$s['error'] = $code;
		if ( '' !== $slug && ! $s['fail_since'] ) {
			$s['fail_since'] = time();
		}
		self::saveSched( $s, $slug );
	}

	/**
	 * "Rebuild from the start": drop the generation that is being built (the active one keeps serving), clear the
	 * failures and the progress, and start a new build. For a slot with a slug the request is queued and carried out by the
	 * tick under the shared lock (D3.11); only that slot's progress is reset and slot '' is never touched (D4.7).
	 */
	public static function restartFromScratch( $slug = '' ) {
		$slug = self::slot( $slug );
		if ( '' !== $slug ) {
			$ok = self::queueRequest( $slug, array( 'scratch' => true ) );
			if ( $ok ) {
				self::schedule( 2 );
			}
			return $ok; // D7.15: false when the request could not be queued
		}
		$s = self::sched( $slug );
		if ( $s['building'] ) {
			$store              = new Store();
			$g                  = (int) $s['building'];
			$s['retired'][ $g ] = time() - self::GRACE; // Nobody searches a half built generation: purge at once.
			$store->setGen( $g, array( 'status' => 'retired' ) );
		}
		$s['building'] = 0;
		$s['fails']    = 0;
		$s['error']    = '';
		$s['policy']   = Policy::noteForce( Policy::finished( $s['policy'] ), time() );
		$s['reason']   = 'manual';
		self::saveSched( $s, $slug );
		Diagnostics::reset( $slug );
		self::schedule( 2 );
		return true;
	}

	public static function unscheduleAll() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
			as_unschedule_all_actions( self::WATCHDOG, array(), self::GROUP );
		}
	}

	// ------------------------------------------------------------------ requests

	/** Prefix of the option rows with the queued requests of a slot (the rows end in '|' + a revision). */
	public static function optReq( $slug ) {
		return self::REQ_PREFIX . self::slot( $slug ) . '|';
	}

	/**
	 * Queue a request for a slot (D3.11.1): ONE INSERT of a row with a unique name (prefix + slug + '|' + random revision). No
	 * read-modify-write: a 'term' request can never overwrite a 'scratch' request, identical requests are separate rows, and a tick
	 * that saves the state it read at its start cannot overwrite a request. The tick consumes exactly the rows it has applied.
	 *
	 * @param string $slug Slot.
	 * @param array  $req  reason (string), now (bool), scratch (bool), fail (string: a failure to count, written by the watchdog).
	 * @return bool true when the row was written.
	 */
	private static function queueRequest( $slug, array $req ) {
		global $wpdb;
		$name = self::optReq( $slug ) . Changes::newRevision();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, wp_json_encode( $req ), 'no' ) );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === (int) $r; // D4.11: the INSERT is checked
	}

	/**
	 * The queued requests of a slot, oldest first: name and the request. Read straight from the database.
	 *
	 * @param string $slug Slot.
	 * @return array[]
	 */
	public static function requestRows( $slug ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r   = $wpdb->query( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id', $wpdb->options, $wpdb->esc_like( self::optReq( $slug ) ) . '%' ) );
		$out = array();
		if ( false === $r || ! is_array( $wpdb->last_result ) ) {
			return $out;
		}
		foreach ( $wpdb->last_result as $row ) {
			$q = json_decode( (string) $row->option_value, true );
			if ( is_array( $q ) ) {
				$out[] = array(
					'name' => (string) $row->option_name,
					'req'  => $q,
				);
			}
		}
		return $out;
	}

	/** Remove all queued requests of a slot (tests, and a slot that is dropped). */
	public static function clearRequests( $slug ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::optReq( $slug ) ) . '%' ) );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Is there a queued manual request for the slot? It also lifts the slot's back-off. */
	private static function hasRequest( $slug ) {
		foreach ( self::requestRows( $slug ) as $r ) {
			if ( ! empty( $r['req']['now'] ) || ! empty( $r['req']['scratch'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Carry out the queued requests of a slot at the start of its run. The new state is saved first; it is READ BACK from the database,
	 * and only when it is really there are the processed rows deleted, each by its own name (a request that arrived meanwhile has another
	 * revision and stays). A save that fails throws and leaves every row: nothing is acknowledged that is not persisted (D3.11.1).
	 *
	 * @param Store  $store Store.
	 * @param string $slug  Slot.
	 * @param array  $s     Scheduler state.
	 * @return array The state with the requests applied (saved).
	 */
	private static function takeRequests( Store $store, $slug, array $s ) {
		global $wpdb;
		$rows = self::requestRows( $slug );
		if ( ! $rows ) {
			return $s;
		}
		$now     = time();
		$scratch = false;
		$force   = false;
		$vocab   = false;
		$reason  = '';
		$fails   = 0;
		$code    = '';
		foreach ( $rows as $r ) {
			$q = $r['req'];
			if ( ! empty( $q['scratch'] ) ) {
				$scratch = true;
			} elseif ( ! empty( $q['now'] ) ) {
				$force = true;
			} elseif ( isset( $q['fail'] ) ) {
				++$fails;
				$code = (string) $q['fail'];
			} else {
				$vocab = true;
			}
			if ( isset( $q['reason'] ) && '' !== (string) $q['reason'] ) {
				$reason = (string) $q['reason'];
			}
		}
		if ( $scratch ) {
			if ( $s['building'] ) {
				$g                  = (int) $s['building'];
				$s['retired'][ $g ] = $now - self::GRACE;
				$store->setGen( $g, array( 'status' => 'retired' ) );
			}
			$s['building']    = 0;
			$s['fails']       = 0;
			$s['error']       = '';
			$s['fail_since']  = 0;
			$s['next_at']     = 0;
			$s['policy']      = Policy::noteForce( Policy::finished( $s['policy'] ), $now );
			$s['reason']      = 'manual';
			Diagnostics::reset( $slug );
		} else {
			if ( $force ) {
				$s['policy'] = Policy::noteForce( $s['policy'], $now );
				$s['reason'] = $reason;
			} elseif ( $vocab ) {
				$s['policy'] = Policy::noteVocabChange( $s['policy'], $now );
				$s['reason'] = $reason;
			}
			if ( $fails ) {
				$s['fails'] = (int) $s['fails'] + $fails;
				$s['error'] = $code;
				if ( ! $s['fail_since'] ) {
					$s['fail_since'] = $now;
				}
			}
		}
		self::saveSched( $s, $slug );
		$chk = self::readOptionFresh( self::optSched( $slug ) );
		if ( ! is_array( $chk ) || $chk != $s ) { // phpcs:ignore Universal.Operators.StrictComparisons
			throw new \RuntimeException( 'NordicSearch could not save the slot state: queued requests are kept' );
		}
		foreach ( $rows as $r ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name=%s', $wpdb->options, $r['name'] ) );
			wp_cache_delete( $r['name'], 'options' );
		}
		return $s;
	}

	/**
	 * Ask for a rebuild.
	 *
	 * @param string $reason Why.
	 * @param bool   $now    true = at once (manual, engine/language change), false = rule (b) debounce.
	 * @param string $slug   Slot. A slot with a slug is queued (D3.11); slot '' keeps the 1.2 behaviour.
	 */
	public static function requestRebuild( $reason, $now, $slug = '' ) {
		$slug = self::slot( $slug );
		if ( '' !== $slug ) {
			$ok = self::queueRequest(
				$slug,
				array(
					'reason' => $reason,
					'now'    => (bool) $now,
				)
			);
			if ( $ok ) {
				self::schedule( $now ? 2 : 30 );
			}
			return $ok; // D7.15: false when the request could not be queued
		}
		$s = self::sched( $slug );
		if ( $now ) {
			$s['policy'] = Policy::noteForce( $s['policy'], time() );
		} else {
			$s['policy'] = Policy::noteVocabChange( $s['policy'], time() );
		}
		$s['reason'] = $reason;
		self::saveSched( $s, $slug );
		self::schedule( $now ? 2 : 30 );
		return true;
	}

	// ------------------------------------------------------------------ the tick

	/** CPU seconds of this process so far (user + system). */
	public static function cpu() {
		if ( function_exists( 'getrusage' ) ) {
			$r = getrusage();
			if ( is_array( $r ) ) {
				return $r['ru_utime.tv_sec'] + $r['ru_utime.tv_usec'] / 1e6 + $r['ru_stime.tv_sec'] + $r['ru_stime.tv_usec'] / 1e6;
			}
		}
		return microtime( true );
	}

	/**
	 * The scheduled tick. Without language slots (gate closed, no READY adapter: ABSENT) it is the 1.2 tick of slot ''. With a READY
	 * adapter it runs every language slot round robin under one lock and one time budget (runSlots). An established multi-language site
	 * whose adapter does not answer does nothing destructive and waits ('hold').
	 *
	 * @param int $wait Seconds to wait for the lock (the CLI waits; the scheduled action does not).
	 * @return int|null Seconds until the next tick (the scheduled action ignores it).
	 */
	public static function tick( $wait = 0 ) {
		self::$lockMissed = false;
		$mode             = Languages::mode();
		if ( 'g0' === $mode ) {
			return self::tickSlot( '', null, null, $wait );
		}
		return self::tickSlots( $mode, $wait );
	}

	/** @var bool The last tick did not get the lock (somebody else holds it): it did nothing. */
	public static $lockMissed = false;

	/**
	 * Called when the lock is held by somebody else: alive and working, or hung (no progress for 15 minutes).
	 *
	 * @param bool $plan The caller is the scheduled tick: plan the next one.
	 * @return int Seconds until we come back.
	 */
	private static function lockBusy( $plan ) {
		if ( $plan ) {
			if ( self::noteStalled( 'g0' !== Languages::mode() ) ) {
				self::schedule( 5 );
				return 5;
			}
			self::schedule( 30 );
		}
		return 30;
	}

	/**
	 * One tick for one slot, under the shared lock. Slot '' is the 1.2 tick (language and items from Settings and WooCommerce). A slot
	 * with a slug runs here only in tests (the sluice): it needs the gate, an engine language and an item source. It keeps its own
	 * state, back-off and budget, so one slot's failure never blocks another. The language slots of a real site run through runSlots().
	 *
	 * @param string          $slug   Slot.
	 * @param string|null     $lang   Engine language (slugs only).
	 * @param ItemSource|null $source Items (slugs only).
	 * @return int|null Seconds until this slot wants another tick, null when idle.
	 */
	public static function tickSlot( $slug = '', $lang = null, $source = null, $wait = 0 ) {
		$slug = self::slot( $slug );
		if ( '' !== $slug ) {
			if ( ! Languages::gate() || ! is_string( $lang ) || '' === $lang || ! ( $source instanceof ItemSource ) ) {
				throw new \LogicException( 'Slots other than the default one are not available yet' );
			}
			$gate = self::sched( $slug );
			if ( (int) $gate['next_at'] > time() && ! self::hasRequest( $slug ) ) {
				return (int) $gate['next_at'] - time();
			}
		}
		$store = new Store();
		$lock  = self::lockKey( $slug );
		if ( ! $store->lock( $lock, (int) $wait ) ) {
			self::$lockMissed = true;
			return self::lockBusy( '' === $slug );
		}
		Changes::reset();
		self::$outsideCpu = 0.0;
		self::$retryDone  = false;
		// The previous tick took the lock and never finished: it was killed (timeout, fatal error, restart).
		$interrupted = Diagnostics::start( $slug );
		if ( $interrupted ) {
			self::noteFailure( 'interrupted', $slug );
		}
		$cpu  = self::cpu();
		$next = null;
		try {
			if ( $interrupted ) {
				self::checkActiveExists( $store, $slug ); // opus 4, inside the try (opus 6)
			}
			if ( '' === $slug ) {
				if ( ! self::holdExit( $store ) ) {
					throw new TickAborted( 'recovery not safe' ); // D4.11.2: no normal drift when the hold could not be ended safely
				}
				if ( Languages::gate() ) {
					Changes::trimRetryQueue(); // opus 3: bounded here too (only where language slots can exist)
				}
			} else {
				self::repairActive( $store, $slug );
			}
			$next = self::run( $store, $slug, $lang, $source );
			self::slotOk( $slug );
			if ( '' === $slug ) {
				self::ownerBack( $store );
				self::recoveryFinish( $store, array( '' ) );
				$cl = self::cleanupGone( $store ); // D2.2: leftovers of retired language slots are purged until nothing is left
				if ( null !== $cl ) {
					$next = null === $next ? $cl : min( $next, $cl );
				}
			}
		} catch ( TickAborted $e ) {
			$next = 60;
		} catch ( \Throwable $e ) {
			$next = self::slotFailed( $slug, $e );
		}
		Diagnostics::finish( $slug );
		$used = max( 0.0, self::cpu() - $cpu - self::$outsideCpu );
		$s    = self::sched( $slug );
		$b    = new Budget( self::budgetLimit(), 3600, $s['budget'] );
		$b->record( time(), $used );
		$s['budget'] = $b->log;
		self::saveSched( $s, $slug );
		$store->unlock( $lock );
		if ( null !== $next && '' === $slug ) {
			self::schedule( $next );
		}
		return $next;
	}

	/** A slot's run ended without an exception: its back-off and failure clock are cleared. */
	private static function slotOk( $slug ) {
		if ( '' === $slug ) {
			return;
		}
		$ok = self::sched( $slug );
		if ( 'discarded' === $ok['reason'] && (int) $ok['next_at'] > time() ) {
			return; // a discarded slot waits out its hour (D4.7)
		}
		if ( (int) $ok['next_at'] || ( 0 === (int) $ok['fails'] && (int) $ok['fail_since'] ) ) {
			$ok['next_at'] = 0;
			if ( 0 === (int) $ok['fails'] ) {
				$ok['fail_since'] = 0;
			}
			self::saveSched( $ok, $slug );
		}
	}

	/**
	 * A slot's run threw: count the failure and back the slot off. Returns the seconds until it should be tried again.
	 *
	 * @param string     $slug Slot.
	 * @param \Throwable $e    The exception.
	 * @return int
	 */
	private static function slotFailed( $slug, \Throwable $e ) {
		$s          = self::sched( $slug );
		$s['fails'] = (int) $s['fails'] + 1;
		$s['error'] = substr( $e->getMessage(), 0, 300 );
		$next       = $s['fails'] >= Diagnostics::MAX_FAILS ? 1800 : 120;
		if ( '' !== $slug ) {
			$s['next_at'] = time() + $next;
			if ( ! $s['fail_since'] ) {
				$s['fail_since'] = time();
			}
		}
		self::saveSched( $s, $slug );
		return $next;
	}

	/** A slot that has been failing for more than 24 hours (D4.7). */
	private static function failedTooLong( array $s, $now ) {
		return (int) $s['fails'] >= Diagnostics::MAX_FAILS && (int) $s['fail_since'] > 0 && $now - (int) $s['fail_since'] > self::FAIL_DISCARD;
	}

	// ------------------------------------------------------------------ the tick for language slots (1.3 commit 5)

	/**
	 * The language tick: one lock, one time budget, every slot (D4.3).
	 *
	 * @param string $mode 'ml' or 'hold'.
	 * @return int|null
	 */
	private static function tickSlots( $mode, $wait = 0 ) {
		$store = new Store();
		$lock  = self::lockKey( '' );
		if ( ! $store->lock( $lock, (int) $wait ) ) {
			self::$lockMissed = true;
			return self::lockBusy( true );
		}
		Changes::reset();
		self::$outsideCpu = 0.0;
		self::$retryDone  = false;
		$cpu              = self::cpu();
		$next             = null;
		try {
			Changes::trimRetryQueue(); // opus 4: the retry queue is bounded here, in hold as well
			if ( 'hold' === $mode ) {
				// The site is established as multi-language and the adapter does not answer: no build, no retire, no deletion, no slot change.
				// Policy for the change log (opus 4): a hold longer than HOLD_MAX (7 days) cuts the log to its newest row (nothing can apply it
				// meanwhile, and it must not grow without limit) and flags that every slot rebuilds when the adapter answers again.
				$h = self::shared();
				if ( ! $h['hold_since'] ) {
					$h['hold_since'] = time();
					self::saveShared( $h );
				} elseif ( time() - (int) $h['hold_since'] > self::HOLD_MAX ) {
					// D4.11: the recovery marker is saved and READ BACK before anything is cut; the stale generations are retired and only then is
					// the log cut. Every step is idempotent: a process that dies anywhere in it is resumed by the next tick.
					if ( self::recoveryStart( (int) $h['hold_since'] ) ) {
						self::recoveryApply( $store, true );
					}
				}
				$next = 300;
			} else {
				$next = self::runSlots( $store, Languages::adapter() );
			}
		} catch ( \Throwable $e ) {
			$next = 120;
			update_option( 'nordicsearch_slots_error', substr( $e->getMessage(), 0, 300 ), false );
		}
		$sh   = self::shared();
		$used = max( 0.0, self::cpu() - $cpu - self::$outsideCpu );
		$b    = new Budget( self::budgetLimit(), 3600, $sh['budget'] );
		$b->record( time(), $used );
		$sh['budget'] = $b->log;
		self::saveShared( $sh );
		$store->unlock( $lock );
		if ( null !== $next ) {
			self::schedule( $next );
		}
		return $next;
	}

	/** Engine language of a slot from the registry (null: unsupported locale, the slot has no index). */
	private static function slotLang( LangRegistry $live, $slug ) {
		$l = $live->languages();
		return isset( $l[ $slug ]['locale'] ) ? Settings::engineLanguageForLocale( (string) $l[ $slug ]['locale'] ) : null;
	}

	/**
	 * Does the slot want the Builder (a generation is being built, or one is due)? Used to pick the one slot that builds in a tick.
	 */
	private static function wantsBuild( array $s, array $active, $lang, $now ) {
		if ( null === $lang ) {
			return false;
		}
		if ( $s['building'] ) {
			return true;
		}
		if ( ! $active['g'] || (int) $active['engine'] !== self::ENGINE_VER || (int) $active['data'] < self::DATA_VER || $active['lang'] !== $lang ) {
			return true;
		}
		return (bool) Policy::due( $s['policy'], $now )['run'];
	}

	/**
	 * Every slot of a READY registry, round robin, under the shared lock and one deadline (design section 7).
	 *
	 * - Slots in backoff are skipped. An exception is caught per slot.
	 * - The slice is shared. The first slot in the rotation always gets a change batch ("must"), the slot with pending changes that comes
	 *   first in the rotation too, and exactly one slot builds in a tick (the first in default-language order that has a build under
	 *   way or due); a batch may overrun the slice. The cursor moves to the first slot that did not get its turn, or on by one.
	 * - The decisions that concern several slots (language list, absence, ownership, retire, adoptOrphans, purge, pruning) are made here,
	 *   under the lock, from strict reads. A failed read of the slots or the generations stops pruning and the destructive cleanup.
	 *
	 * @param Store           $store Store.
	 * @param LanguageAdapter $ad    Adapter.
	 * @return int|null Seconds until the next tick.
	 */
	private static function runSlots( Store $store, LanguageAdapter $ad ) {
		$now  = time();
		$sl   = microtime( true ) + self::slice();
		$live = $ad->registry();
		if ( ! $live->isReady() ) {
			return 300; // Not authoritative any more: nothing happens.
		}
		$sh = self::shared();
		if ( ! self::holdExit( $store ) ) {
			return 60; // the recovery could not be done safely (marker not saved, generations not read): nothing is cut, nothing runs; try again
		}
		$sh            = self::shared();
		$recoveryRetry = false;
		if ( $sh['recovery'] ) {
			foreach ( $live->slugs() as $slug ) {
				// The rebuild is also asked for explicitly; rule (c) starts it anyway, so a failed INSERT only delays (and makes the tick come
				// back soon). A slot that is discarded or without engine is not asked (opus 5): it would churn in every tick.
				if ( null !== self::slotLang( $live, $slug ) && ! self::recoveryExempt( $slug ) && ! self::requestRows( $slug ) && ! self::sched( $slug )['building'] && ! self::recoveryGenOk( $store, $slug, (int) $sh['recovery'] ) ) {
					if ( ! self::queueRequest(
						$slug,
						array(
							'reason' => 'recovery',
							'now'    => true,
						)
					) ) {
						$recoveryRetry = true;
					}
				}
			}
		}
		$dbnow = Languages::dbNow();
		if ( null !== $dbnow && Languages::remember( $live, $ad, $dbnow ) ) {
			delete_option( Changes::OPT_LANG_STALE );
		}
		$owned = self::slotsStrict( $store ); // null: a read failed (D4.2).
		$known = null === $owned ? array() : array_values( array_diff( $owned, array( '' ) ) );
		$wait  = null;

		// Languages that are gone: tracked in the persisted absence map under this lock, retired after two live READY lookups and 600 s.
		if ( null !== $owned && null !== $dbnow ) {
			$abs = Languages::loadAbsence( $ad );
			$new = Languages::trackAbsence( $abs, $live, $known, $dbnow );
			if ( $new !== $abs ) {
				update_option( Languages::absenceOption( $ad ), $new, false );
			}
			foreach ( Languages::retireCandidates( $new, $live, $known, $dbnow ) as $gone ) {
				self::retireSlot( $store, $gone );
			}
			if ( $new ) {
				$wait = 300; // Absence is only observed by ticks: keep coming back until it is decided.
			}
		}

		// Ownership: the old, mixed generation of slot '' never serves a multi-language site (D2.1).
		if ( null !== $owned ) {
			if ( ! self::ownerForward( $store, $live ) ) {
				throw new TickAborted( 'legacy_slug not settled' ); // D7.20: add-ons are on hold until it is; the next tick tries again.
			}
		}

		$wanted = array_merge( array( $live->defaultLang() ), array_values( array_diff( $live->slugs(), array( $live->defaultLang() ) ) ) );
		$langs  = array();
		$state  = array();
		$max    = $store->maxVer();
		$pend   = array();
		$skip = array();
		foreach ( $wanted as $slug ) {
			$langs[ $slug ] = self::slotLang( $live, $slug );
			try {
				$state[ $slug ] = array( self::sched( $slug ), self::active( $slug ) );
			} catch ( PointerReadFailed $e ) {
				$skip[ $slug ] = true; // the pointer could not be read: the slot is left alone this tick
				continue;
			}
			$act            = $state[ $slug ][1];
			$gen            = $act['g'] ? $store->gen( (int) $act['g'], true ) : null;
			$pend[ $slug ]  = $gen && (int) $gen['applied_ver'] < $max; // changes waiting for this slot
		}
		$affected = $wanted; // D4.12: recoveryFinish gets ALL the slots, also those whose pointer could not be read this tick
		$wanted   = array_values( array_diff( $wanted, array_keys( $skip ) ) );
		// The one slot that builds in a tick (opus 9): a build that is under way is finished before another slot starts one (the default
		// language does not preempt it); else the first slot, default language first, that has a build due.
		$buildSlot = null;
		foreach ( $wanted as $slug ) {
			if ( (int) $state[ $slug ][0]['next_at'] <= $now && $state[ $slug ][0]['building'] && null !== $langs[ $slug ] ) {
				$buildSlot = $slug;
				break;
			}
		}
		if ( null === $buildSlot ) {
			foreach ( $wanted as $slug ) {
				if ( (int) $state[ $slug ][0]['next_at'] <= $now && self::wantsBuild( $state[ $slug ][0], $state[ $slug ][1], $langs[ $slug ], $now ) ) {
					$buildSlot = $slug;
					break;
				}
			}
		}
		$n         = count( $wanted );
		$start     = $n ? (int) $sh['cursor'] % $n : 0;
		$rotated   = array_merge( array_slice( $wanted, $start ), array_slice( $wanted, 0, $start ) );
		$mustApply = null;
		foreach ( $rotated as $slug ) {
			if ( $pend[ $slug ] && (int) $state[ $slug ][0]['next_at'] <= $now ) {
				$mustApply = $slug;
				break;
			}
		}
		$budget  = new Budget( self::budgetLimit(), 3600, $sh['budget'] );
		$served  = 0;
		$skipped = null;
		$next    = $wait;
		if ( $recoveryRetry ) {
			$next = null === $next ? 60 : min( $next, 60 );
		}
		foreach ( $rotated as $slug ) {
			$sch = $state[ $slug ][0];
			if ( (int) $sch['next_at'] > $now && ! self::hasRequest( $slug ) ) {
				$left = (int) $sch['next_at'] - $now;
				$next = null === $next ? $left : min( $next, $left );
				continue;
			}
			if ( $served > 0 && microtime( true ) >= $sl && $slug !== $buildSlot && $slug !== $mustApply ) {
				if ( null === $skipped ) {
					$skipped = $slug;
				}
				if ( $pend[ $slug ] ) {
					$next = null === $next ? 2 : min( $next, 2 ); // opus 2: soon only when the slot that had no turn has work waiting
				}
				if ( $state[ $slug ][1]['g'] && 'idle' !== Changes::sweepDefaults( $state[ $slug ][0]['sweep'] )['phase'] ) {
					$next = null === $next ? self::PAUSE : min( $next, self::PAUSE ); // opus 6: a running sweep of a slot without a turn
				} elseif ( $state[ $slug ][1]['g'] ) {
					$sn   = Changes::sweepNextIn( $state[ $slug ][0]['sweep'], (int) $state[ $slug ][1]['g'], $now ); // ... or one that falls due
					$next = null === $next ? $sn : min( $next, $sn );
				}
				continue;
			}
			$ctx = array(
				'sl'     => $sl,
				'must'   => 0 === $served || $slug === $mustApply,
				'build'  => $slug === $buildSlot,
				'shared' => true,
				'budget' => $budget,
			);
			$interrupted = Diagnostics::start( $slug );
			if ( $interrupted ) {
				self::noteFailure( 'interrupted', $slug );
			}
			try {
				if ( $interrupted ) {
					self::checkActiveExists( $store, $slug ); // opus 4, inside the try (opus 6): a failing check must not escape the tick
				}
				self::repairActive( $store, $slug ); // D4.10.1: the pointer follows the generation table
				$r = self::run( $store, $slug, $langs[ $slug ], new LangItemSource( $slug, $ad ), $ctx );
				self::slotOk( $slug );
			} catch ( TickAborted $e ) {
				$r = 60;
			} catch ( \Throwable $e ) {
				$r = self::slotFailed( $slug, $e );
			}
			Diagnostics::finish( $slug );
			++$served;
			if ( null !== $r ) {
				$next = null === $next ? $r : min( $next, $r );
			}
		}
		$sh           = self::shared();
		$sh['cursor'] = null !== $skipped ? (int) array_search( $skipped, $wanted, true ) : ( $n ? ( $start + 1 ) % $n : 0 );
		self::saveShared( $sh );

		// Cleanup that decides about generations: only from strict reads, once per tick, under the lock (D4.2, D4.3, opus 10). The purge has
		// a slice of its own (opus 2), so a spent slice does not make the tick come back every two seconds.
		if ( null !== $owned ) {
			$jsl = microtime( true ) + self::JANITOR_SLICE;
			foreach ( $owned as $slug ) {
				$s = self::sched( $slug );
				try {
					$active = self::active( $slug );
				} catch ( PointerReadFailed $e ) {
					continue; // the pointer could not be read: no adoptOrphans, no purge for this slot (the live generation must survive)
				}
				$res = self::janitor( $store, $s, $active, $slug, $jsl );
				self::saveSched( $s, $slug );
				if ( $res['more'] ) {
					$next = null === $next ? 2 : min( $next, 2 );
				}
				if ( null !== $res['wait'] ) {
					$w    = max( 5, $res['wait'] + 1 );
					$next = null === $next ? $w : min( $next, $w );
				}
				self::dropSlotIfGone( $store, $slug, $live );
			}
			self::pruneLog( $store, $owned );
		}
		if ( ! self::recoveryFinish( $store, $affected, $live ) && (int) self::shared()['recovery'] ) {
			$next = null === $next ? self::PAUSE : min( $next, self::PAUSE ); // not finished: the tick keeps coming back
		}
		if ( null !== $buildSlot && null !== $next ) {
			$next = max( $next, self::PAUSE ); // a build is under way: the 0.3 s / 12 s basis holds (nothing comes back faster than the pause)
		}
		return $next;
	}

	/**
	 * A slot whose language is gone and whose generations are all purged leaves no options behind. The slot '' keeps its options.
	 */
	private static function dropSlotIfGone( Store $store, $slug, LangRegistry $live ) {
		if ( '' === $slug || $live->has( $slug ) ) {
			return;
		}
		self::dropSlotOptions( $store, $slug );
	}

	/** Delete the options of a slot that has nothing left (no generation, nothing to purge). */
	private static function dropSlotOptions( Store $store, $slug ) {
		if ( '' === $slug ) {
			return false;
		}
		$s = self::sched( $slug );
		try {
			if ( $s['retired'] || self::active( $slug )['g'] || $s['building'] ) {
				return false;
			}
		} catch ( PointerReadFailed $e ) {
			return false;
		}
		if ( $store->gensOfSlot( $slug ) ) {
			return false;
		}
		delete_option( self::optActive( $slug ) );
		delete_option( self::optSched( $slug ) );
		self::clearRequests( $slug );
		delete_option( Diagnostics::optionFor( $slug ) );
		return true;
	}

	/**
	 * D2.2: slots that have been retired because their language is gone (gone > 0) are cleaned up also in 1.2 mode, until everything is
	 * removed: retired generations purged after the grace period (their index rows too), then the slot options. Only slots marked gone are
	 * touched, never a slot that is alive.
	 *
	 * @return int|null Seconds until the cleanup wants another tick, null when there is nothing left.
	 */
	private static function cleanupGone( Store $store ) {
		$slots = self::slotsStrict( $store );
		if ( null === $slots ) {
			return null;
		}
		$next = null;
		$sl   = microtime( true ) + self::JANITOR_SLICE;
		foreach ( $slots as $slug ) {
			if ( '' === $slug ) {
				continue;
			}
			$s = self::sched( $slug );
			if ( ! $s['gone'] ) {
				continue;
			}
			try {
				$res = self::janitor( $store, $s, self::active( $slug ), $slug, $sl );
			} catch ( PointerReadFailed $e ) {
				continue;
			}
			self::saveSched( $s, $slug );
			if ( self::dropSlotOptions( $store, $slug ) ) {
				continue;
			}
			$w    = $res['more'] ? 2 : ( null !== $res['wait'] ? max( 5, $res['wait'] + 1 ) : 60 );
			$next = null === $next ? $w : min( $next, $w );
		}
		return $next;
	}

	// ------------------------------------------------------------------ recovery after a long hold (D4.11, D4.11.1-3)

	/**
	 * End a hold (the adapter answers again, or the site is back in 1.2 mode). A hold of more than HOLD_MAX has cut the change log, so a
	 * recovery marker for THIS hold is started (and confirmed) first. The stale generations are retired before hold_since is cleared; a
	 * failure anywhere leaves hold_since where it is and returns false: the caller does no normal work (D4.11.2). Shared by the language
	 * tick and the 1.2 tick (opus 1a).
	 *
	 * @return bool false when something could not be done safely (nothing is cleared, nothing runs).
	 */
	private static function holdExit( Store $store ) {
		$h = self::shared();
		if ( ! $h['hold_since'] ) {
			return $h['recovery'] ? self::recoveryApply( $store ) : true;
		}
		if ( time() - (int) $h['hold_since'] > self::HOLD_MAX && ! self::recoveryStart( (int) $h['hold_since'] ) ) {
			return false;
		}
		$h = self::shared();
		if ( $h['recovery'] && ! self::recoveryApply( $store ) ) {
			return false;
		}
		$h['hold_since'] = 0;
		self::saveShared( $h );
		$chk = self::readOptionFresh( self::OPT_SLOTS );
		return is_array( $chk ) && 0 === (int) ( $chk['hold_since'] ?? 1 );
	}

	/**
	 * Save the recovery marker of a hold and read it back. Every NEW hold that goes over HOLD_MAX needs its own marker (D4.11.1): the
	 * generations that were rebuilt after an earlier marker miss the rows the new cut removes, so they must be retired too.
	 *
	 * @param int $holdSince The start of the hold the marker is for.
	 * @return bool true when the marker is in the database.
	 */
	private static function recoveryStart( $holdSince ) {
		$h = self::shared();
		if ( $h['recovery'] && (int) $h['recovery_hold'] === (int) $holdSince ) {
			return true;
		}
		$h['recovery']      = time();
		$h['recovery_hold'] = (int) $holdSince;
		self::saveShared( $h );
		$chk = self::readOptionFresh( self::OPT_SLOTS );
		return is_array( $chk ) && (int) ( $chk['recovery'] ?? 0 ) === (int) $h['recovery'] && (int) ( $chk['recovery_hold'] ?? -1 ) === (int) $holdSince;
	}

	/**
	 * The change log was (or is about to be) cut: every generation that is not newer than the marker misses log rows. All of them are
	 * retired (also builds in progress), the pointers are reconciled (an active pointer to a generation that is not active, a building
	 * pointer to one that is not building: also when nothing live was found, so a process that died between setGen and saveSched is
	 * cleaned up, D4.11.3), and only then is the log cut, with a database guard that no stale generation is live (D4.11.2). All reads are
	 * strict: a failed read does nothing destructive and returns false.
	 *
	 * @return bool true when everything was done (or nothing was due).
	 */
	private static function recoveryApply( Store $store, $hold = false ) {
		$at = (int) self::shared()['recovery'];
		if ( $at <= 0 ) {
			return true;
		}
		try {
			$owned = self::slotsStrict( $store );
			if ( null === $owned ) {
				return false;
			}
			foreach ( $owned as $slug ) {
				$stale = array();
				foreach ( $store->gensOfSlotStrict( $slug ) as $r ) {
					if ( in_array( $r['status'], array( 'building', 'active' ), true ) && (int) $r['created'] <= $at ) { // the marker's own second counts as before it
						$stale[] = $r;
					}
				}
				$s       = self::sched( $slug );
				$changed = false;
				foreach ( $stale as $r ) {
					$g = (int) $r['g'];
					$store->setGen( $g, array( 'status' => 'retired' ) );
					$s['retired'][ $g ] = 'building' === $r['status'] ? time() - self::GRACE : time();
					$changed            = true;
				}
				if ( $s['building'] ) {
					$row = $store->gen( (int) $s['building'], true );
					if ( ! $row || 'building' !== $row['status'] ) {
						$s['building'] = 0; // never resume a generation that is not being built
						$s['policy']   = Policy::noteForce( Policy::finished( $s['policy'] ), time() );
						$changed       = true;
					}
				}
				if ( $changed ) {
					self::saveSched( $s, $slug );
				}
				$a = self::active( $slug ); // may throw PointerReadFailed: nothing is cleared on an unread pointer
				if ( $a['g'] && ! self::genIsActiveRow( $store, (int) $a['g'] ) ) {
					if ( '' === $slug ) {
						$a['usable'] = false;
						$a['g']      = 0;
						self::saveActive( $a, '' );
					} else {
						self::clearActive( $slug );
					}
				}
			}
			// The log is cut only if no generation that is not newer than the marker is live (checked by the database in the DELETE itself).
			$store->pruneChangesRecovery( $at, $hold );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Has the slot a usable active generation that is newer than the recovery marker? */
	private static function recoveryGenOk( Store $store, $slug, $at ) {
		try {
			$a = self::active( $slug );
		} catch ( PointerReadFailed $e ) {
			return false;
		}
		if ( ! $a['g'] || ! $a['usable'] ) {
			return false;
		}
		$row = $store->gen( (int) $a['g'], true );
		return $row && 'active' === $row['status'] && (int) $row['created'] > (int) $at;
	}

	/** A slot that is discarded or gone does not rebuild on its own: it counts as recovered (no churn every tick, opus 5). */
	private static function recoveryExempt( $slug ) {
		$s = self::sched( $slug );
		// Slot '' has no 'gone' and no 'next_at' (1.2 data): it is exempt when discarded (opus, recovery '').
		return (int) ( $s['gone'] ?? 0 ) > 0 || ( 'discarded' === $s['reason'] && ( '' === $slug || (int) ( $s['next_at'] ?? 0 ) > time() ) );
	}

	/**
	 * The marker stays until every affected slot has a new generation (a slot whose language has no engine is served by the fallback
	 * legitimately; a discarded slot counts as done). Cleared with a read-back.
	 *
	 * @param string[]          $slots Slots that must have recovered ('' = the 1.2 slot).
	 * @param LangRegistry|null $live  Registry (language slots).
	 * @return bool true when the marker is gone (or there was none).
	 */
	private static function recoveryFinish( Store $store, array $slots, $live = null ) {
		$at = (int) self::shared()['recovery'];
		if ( $at <= 0 ) {
			return true;
		}
		foreach ( $slots as $slug ) {
			// D4.12: a slot whose pointer cannot be read right now never counts as finished, whatever its state would otherwise say.
			try {
				self::active( $slug );
			} catch ( PointerReadFailed $e ) {
				return false;
			}
			$lang = '' === $slug ? Settings::engineLanguage() : ( $live ? self::slotLang( $live, $slug ) : null );
			// Slot '' that is discarded counts as done like a slug does (opus, recovery '').
			if ( null !== $lang && ! self::recoveryExempt( $slug ) && ! self::recoveryGenOk( $store, $slug, $at ) ) {
				return false;
			}
		}
		$h             = self::shared();
		$h['recovery'] = 0;
		self::saveShared( $h );
		$chk = self::readOptionFresh( self::OPT_SLOTS );
		return is_array( $chk ) && 0 === (int) ( $chk['recovery'] ?? 1 );
	}

	// ------------------------------------------------------------------ ownership (D2.1) and retire

	/**
	 * Move the ownership of the generations to the language slots (D2.1). Every step is idempotent and checks its own completion, so a
	 * tick that dies in the middle is resumed by the next one:
	 *  1. phase = migrating
	 *  2. the building generation of slot '' is retired at once
	 *  3. the slots exist (a slot is created with a forced first build)
	 *  4. the active generation of slot '' is retired. It is a mixed generation: it never serves a multi-language search, so it does not
	 *     wait for the default language's slot (which may have no engine at all, such as English)
	 *  5. phase = done
	 */
	private static function ownerForward( Store $store, LangRegistry $live ) {
		// D7.20: the language the unscoped add-on rules belong to is settled here, at the first authoritative step to multi-language mode
		// (stored and read back) and before anything else moves. Unsettled: no transition, add-ons stay on hold (Addons::state).
		if ( ! Addons::settleLegacy( (string) $live->defaultLang() ) ) {
			return false;
		}
		$o = self::owner();
		if ( 'ml' === $o['to'] && 'done' === $o['phase'] ) {
			return true;
		}
		if ( 'ml' !== $o['to'] ) {
			$o = array(
				'phase'        => 'migrating',
				'from'         => '',
				'to'           => 'ml',
				'since'        => time(),
				'absent_since' => 0,
			);
			update_option( self::OPT_OWNER, $o, false );
		}
		$s0 = self::sched( '' );
		if ( $s0['building'] ) {
			$g                   = (int) $s0['building'];
			$s0['retired'][ $g ] = time() - self::GRACE;
			$store->setGen( $g, array( 'status' => 'retired' ) );
			$s0['building'] = 0;
			$s0['policy']   = Policy::finished( $s0['policy'] );
			self::saveSched( $s0, '' );
		}
		foreach ( $live->slugs() as $slug ) {
			if ( false === get_option( self::optSched( $slug ), false ) ) {
				$st           = self::sched( $slug );
				$st['policy'] = Policy::noteForce( $st['policy'], time() );
				$st['reason'] = 'first';
				self::saveSched( $st, $slug );
			}
		}
		self::retireSlotGens( $store, '', false );
		$o['phase']        = 'done';
		$o['absent_since'] = 0;
		update_option( self::OPT_OWNER, $o, false );
		return true;
	}

	/**
	 * The way back (the adapter is ABSENT, 1.2 behaviour): the language slots are kept for 24 hours of observed ABSENT, and retired when
	 * slot '' has a usable generation. Only a live ABSENT registry counts: NOT_READY and a snapshot never start or advance it.
	 */
	private static function ownerBack( Store $store ) {
		$o = self::owner();
		if ( 'ml' !== $o['to'] ) {
			return;
		}
		$reg = Languages::adapter()->registry();
		if ( LangRegistry::ABSENT !== $reg->state() ) {
			return;
		}
		$t = Languages::dbNow();
		if ( null === $t ) {
			return;
		}
		if ( ! $o['absent_since'] ) {
			$o['absent_since'] = $t;
			$o['phase']        = 'back';
			update_option( self::OPT_OWNER, $o, false );
			return;
		}
		$a0 = self::active( '' );
		// Slot '' must be able to serve: a usable generation, or a legitimate WooCommerce fallback because the site language has no engine (D2.2).
		$fallbackOk = null === Settings::engineLanguage();
		if ( $t - (int) $o['absent_since'] < 86400 || ( ! $fallbackOk && ( ! $a0['g'] || ! $a0['usable'] ) ) ) {
			return;
		}
		$slots = self::slotsStrict( $store );
		if ( null === $slots ) {
			return;
		}
		foreach ( $slots as $slug ) {
			if ( '' !== $slug ) {
				self::retireSlot( $store, $slug );
			}
		}
		update_option(
			self::OPT_OWNER,
			array(
				'phase'        => 'done',
				'from'         => 'ml',
				'to'           => '',
				'since'        => $t,
				'absent_since' => 0,
			),
			false
		);
		delete_option( Languages::SNAPSHOT_OPTION ); // the way back is done: a stale READY snapshot must not hold the site in multi-language mode again
	}

	/**
	 * Retire every live generation of a slot (the active one too: a slot that cannot move on must not hold the change log). They are
	 * purged after the grace period; a half built generation, which nobody searches, at once.
	 */
	private static function retireSlotGens( Store $store, $slug, $immediate ) {
		$s    = self::sched( $slug );
		$rows = $store->gensOfSlot( $slug );
		foreach ( $rows as $r ) {
			$g = (int) $r['g'];
			if ( 'retired' !== $r['status'] ) {
				$store->setGen( $g, array( 'status' => 'retired' ) );
				$s['retired'][ $g ] = ( $immediate || 'building' === $r['status'] ) ? time() - self::GRACE : time();
			} elseif ( ! isset( $s['retired'][ $g ] ) ) {
				$s['retired'][ $g ] = time();
			}
		}
		$s['building'] = 0;
		$s['policy']   = Policy::finished( $s['policy'] );
		self::saveSched( $s, $slug );
		try {
			if ( (int) self::active( $slug )['g'] ) {
				self::clearActive( $slug );
			}
		} catch ( PointerReadFailed $e ) {
			self::clearActive( $slug ); // its generations were just retired: the pointer must not name one of them
		}
	}

	/** A language is gone (D1.6): its generations are retired and its slot is dropped when they are purged. */
	private static function retireSlot( Store $store, $slug ) {
		self::retireSlotGens( $store, $slug, false );
		$s = self::sched( $slug );
		if ( ! $s['gone'] ) {
			$s['gone'] = time();
			self::saveSched( $s, $slug );
		}
	}

	/** Retire a slot that has been failing for more than 24 hours (D4.7). It starts again with a fresh build after an hour. */
	private static function discardSlot( Store $store, $slug, $why ) {
		self::retireSlotGens( $store, $slug, false );
		$s               = self::sched( $slug );
		$s['fails']      = 0;
		$s['fail_since'] = 0;
		$s['error']      = (string) $why;
		$s['next_at']    = time() + 3600;
		$s['policy']     = Policy::noteForce( Policy::fresh(), time() );
		$s['reason']     = 'discarded';
		self::saveSched( $s, $slug );
	}

	// ------------------------------------------------------------------ one slot

	/**
	 * One run of one slot. Returns the seconds until the slot wants another tick, null when idle.
	 *
	 * @param Store           $store      Store.
	 * @param string          $slug       Slot.
	 * @param string|null     $slotLang   Engine language (slugs).
	 * @param ItemSource|null $slotSource Items (slugs).
	 * @param array           $ctx        sl (deadline), must (at least one change batch), build (this slot may build), shared (the caller
	 *                                    cleans up and prunes), budget (a shared Budget).
	 * @return int|null
	 */
	private static function run( Store $store, $slug = '', $slotLang = null, $slotSource = null, array $ctx = array() ) {
		if ( '' === $slug ) {
			return self::runBody( $store, $slug, $slotLang, $slotSource, $ctx );
		}
		try {
			return self::runBody( $store, $slug, $slotLang, $slotSource, $ctx );
		} catch ( PointerReadFailed $e ) {
			return 30; // the pointer could not be read: the slot is skipped this tick (no retire, no rebuild, no failure counted)
		}
	}

	/** The work of run(); see there. */
	private static function runBody( Store $store, $slug = '', $slotLang = null, $slotSource = null, array $ctx = array() ) {
		$ctx = array_merge(
			array(
				'sl'     => null,
				'must'   => true,
				'build'  => true,
				'shared' => false,
				'budget' => null,
			),
			$ctx
		);
		$now = time();
		$sl  = null === $ctx['sl'] ? microtime( true ) + self::slice() : (float) $ctx['sl'];
		$s   = self::sched( $slug );
		if ( '' !== $slug ) {
			$s = self::takeRequests( $store, $slug, $s ); // D3.11
			if ( self::failedTooLong( $s, $now ) ) {
				self::discardSlot( $store, $slug, 'failed for more than 24 hours: ' . $s['error'] );
				return 3600;
			}
		}
		$budget = $ctx['budget'] instanceof Budget ? $ctx['budget'] : new Budget( self::budgetLimit(), 3600, $s['budget'] );
		if ( ! $budget->allowed( $now ) ) {
			// D3.7: a spent CPU budget must not stop a sweep that is behind its schedule. It gets a fixed share of the hourly budget
			// (SWEEP_RESERVE, one reserve for all slots) and works only as many products as it is behind (at most SWEEP_FORCE_CAP).
			if ( '' !== $slug && is_string( $slotLang ) && $slotSource instanceof ItemSource && class_exists( 'WooCommerce' ) ) {
				self::sweepStep( $store, $slug, $s, self::active( $slug ), $slotLang, $slotSource, microtime( true ), true );
			}
			return max( 5, $budget->nextAllowed( $now ) - $now );
		}
		$lang   = '' === $slug ? Settings::engineLanguage() : $slotLang;
		$active = self::active( $slug );
		if ( null === $lang || ! class_exists( 'WooCommerce' ) ) {
			if ( '' !== $slug && null === $lang && ( $active['g'] || $s['building'] ) ) {
				self::retireSlotGens( $store, $slug, false ); // A language without an engine has no index: nothing may hold the change log.
			}
			return null; // Standard search is active; nothing to index.
		}

		// A crash right after the switch can leave "building" pointing at the generation that is already active.
		if ( $s['building'] && (int) $s['building'] === (int) $active['g'] ) {
			$s['building'] = 0;
			$s['policy']   = Policy::finished( $s['policy'] );
			self::saveSched( $s, $slug );
		}

		// The product count is a diagnostic only: there is no product limit.
		$source = '' === $slug ? new WooItemSource() : $slotSource;
		if ( '' === $slug ) {
			$products      = $source->count();
			$s['products'] = $products;
		} else {
			// Language slots: the product count is a diagnostic only, taken at most hourly (or when a build is about to start).
			if ( ! $active['g'] || $now - (int) $s['products_at'] >= 3600 ) {
				$products         = $source->count();
				$s['products']    = $products;
				$s['products_at'] = $now;
				self::saveSched( $s, $slug );
			}
		}

		// Rule (c): engine or language version changed, or nothing built yet.
		if ( ! $s['building'] && ( ! $active['g'] || (int) $active['engine'] !== self::ENGINE_VER || (int) $active['data'] < self::DATA_VER || $active['lang'] !== $lang ) && ! $s['policy']['pending'] ) {
			$s['policy'] = Policy::noteForce( $s['policy'], $now );
			$s['reason'] = $active['g'] ? 'version' : 'first';
		}

		// 1. Changes to the active generation (rule a; rule b flags the policy).
		if ( $active['g'] && (int) $active['engine'] === self::ENGINE_VER && $active['lang'] === $lang ) {
			$flag  = false;
			$done  = false;
			$first = '' !== $slug && (bool) $ctx['must']; // slot '' is exactly the 1.2 loop (opus 10)
			while ( ! $done && ( $first || microtime( true ) < $sl ) ) {
				$first = false;
				$gen   = $store->gen( $active['g'], true );
				if ( ! $gen ) {
					break;
				}
				$done = Changes::apply( $store, (int) $active['g'], $lang, $source, 100, (int) $gen['applied_ver'], $flag );
			}
			if ( $flag ) {
				$s['policy'] = Policy::noteVocabChange( $s['policy'], time() );
				$s['reason'] = 'vocab';
			}
		}

		// 1b. Reconciliation sweep (slots with a slug, 1.3 D3.1/D3.2/D3.7): membership and content of the active generation against the
		// slot's source, incremental and resumable. It needs no empty change queue: it works on the active generation under the shared
		// lock, takes what is left of the slice, gets a guaranteed batch every tenth tick, and is forced to keep its schedule (it is
		// expected to finish within SWEEP_TARGET_DAYS), so a log that never drains or a spent CPU budget cannot starve it.
		if ( '' !== $slug ) {
			self::sweepStep( $store, $slug, $s, $active, $lang, $source, $sl, false );
		}

		// 2. Start a rebuild? The new generation is remembered at once: a crash must not leave it without an owner. Only the slot that
		// builds in this tick may start one.
		if ( ! $s['building'] && $ctx['build'] ) {
			$due = Policy::due( $s['policy'], $now );
			if ( $due['run'] ) {
				$g             = $store->createGen( $lang, self::ENGINE_VER, $store->stableVer(), self::DATA_VER, $slug ); // D7.6: a slug needs schema 5 (checked in Store).
				$s['building'] = $g;
				$s['policy']   = Policy::started( $s['policy'], $now );
				$s['error']    = '';
				$s['fails']    = 0;
				self::saveSched( $s, $slug );
			}
		}

		// 3. Advance the rebuild. A generation that a plugin version without GTIN support started is never finished here:
		// its first part has no gtins rows. It is retired, and a new one is built; the active generation serves search meanwhile.
		if ( $s['building'] && $ctx['build'] ) {
			$bg = $store->gen( (int) $s['building'], true );
			if ( $bg && 'building' !== $bg['status'] ) {
				// D4.11.3: a generation that is retired (or already active) is never built on: the pointer is dropped and the slot rebuilds.
				$s['building'] = 0;
				$s['policy']   = Policy::noteForce( Policy::finished( $s['policy'] ), $now );
				$s['reason']   = 'version';
				self::saveSched( $s, $slug );
				return 2;
			}
			if ( ! $bg || (int) $bg['data_ver'] < self::DATA_VER ) {
				if ( $bg ) {
					$s['retired'][ (int) $s['building'] ] = time();
					$store->setGen( (int) $s['building'], array( 'status' => 'retired' ) );
				}
				$s['building'] = 0;
				$s['policy']   = Policy::noteForce( Policy::finished( $s['policy'] ), $now );
				$s['reason']   = 'version';
				self::saveSched( $s, $slug );
				return 2;
			}
		}
		if ( $s['building'] && $ctx['build'] ) {
			$g       = (int) $s['building'];
			$builder = new Builder( $store, $slotSource instanceof ItemSource ? $slotSource : $source, $g );
			$phase = $builder->step( $sl );
			if ( $builder->batches > 0 ) {
				// Progress was made: earlier failures (interruptions) no longer count.
				$s['fails'] = 0;
				$s['error'] = '';
			}
			if ( $builder->vocabChanged ) {
				$s['policy'] = Policy::noteVocabChange( $s['policy'], time() );
			}
			if ( 'ready' === $phase ) {
				$flag = false;
				// Final catch-up, then the atomic switch.
				do {
					$gen  = $store->gen( $g, true );
					$done = Changes::apply( $store, $g, $lang, $source, 200, (int) $gen['applied_ver'], $flag );
				} while ( ! $done );
				if ( $flag ) {
					$s['policy'] = Policy::noteVocabChange( $s['policy'], time() );
				}
				$gen = $store->gen( $g, true );
				$old = (int) $active['g'];
				// D4.10 / D4.10.1: one transaction, every step verified. Slot '' keeps the 1.2 order (pointer inside the transaction, then COMMIT).
				// A language slot publishes in the generation table only (status), COMMITs, and THEN writes its pointer straight to the database
				// (never update_option, which would publish to the object cache first): a process that dies before COMMIT changes nothing anywhere,
				// one that dies between COMMIT and the pointer write is repaired from the generation table at the next tick (repairActive), and
				// until then nothing serves from the slot (the pointer names a generation that is no longer active).
				global $wpdb;
				if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					throw new \RuntimeException( 'NordicSearch could not start the publishing transaction' );
				}
				$now_active = array(
					'g'      => $g,
					'lang'   => $lang,
					'engine' => self::ENGINE_VER,
					'data'   => (int) $gen['data_ver'], // The generation's own data version, never the code's.
					'n'      => (int) $gen['n_docs'],
					'built'  => time(),
					'usable' => true,
				);
				if ( '' !== $slug ) {
					$now_active['site'] = $slug;
				}
				try {
					$store->setGen(
						$g,
						array(
							'status' => 'active',
							'built'  => time(),
						)
					);
					if ( $old ) {
						$store->setGen( $old, array( 'status' => 'retired' ) );
					}
					if ( '' === $slug ) {
						self::saveActive( $now_active, $slug );
						$chk = self::readOptionFresh( self::optActive( $slug ) );
						if ( ! is_array( $chk ) || $chk != $now_active ) { // phpcs:ignore Universal.Operators.StrictComparisons
							throw new \RuntimeException( 'NordicSearch could not save the new active generation' );
						}
					}
					if ( false === $wpdb->query( 'COMMIT' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						throw new \RuntimeException( 'NordicSearch could not commit the publishing transaction' );
					}
				} catch ( \Throwable $e ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					self::forgetOptionCache( self::optActive( $slug ) ); // the cache may hold the value that was rolled back
					throw $e;
				}
				if ( '' !== $slug ) {
					self::saveActive( $now_active, $slug ); // after COMMIT; throws when the database refuses: repairActive finishes it
				}
				// Remember the switch (and the retired generation, with the time it was retired) before anything else.
				$s['building'] = 0;
				$s['policy']   = Policy::finished( $s['policy'] );
				$s['last_end'] = time();
				$s['fails']    = 0;
				$s['error']    = '';
				if ( $old ) {
					$s['retired'][ $old ] = time();
				}
				$active = self::active( $slug );
				self::saveSched( $s, $slug );
			}
		}

		// 4. Janitor: generations that are neither active nor being built (left by a crash) are retired, and retired
		// generations are removed after the grace period for searches that were already running on them. With several slots the
		// language tick does this for all of them under strict reads (runSlots).
		$wait = null;  // Seconds until the nearest grace period ends.
		$more = false; // Purging is not finished.
		if ( ! $ctx['shared'] ) {
			$res  = self::janitor( $store, $s, $active, $slug, $sl );
			$wait = $res['wait'];
			$more = $res['more'];
			// Prune the change log (always keep the newest row so versions stay monotone). The log is shared by all slots, so it is
			// pruned only up to the lowest applied version of every live generation (watermark, from the generation table).
			self::pruneLog( $store, null );
		}

		$s['fails'] = $s['building'] ? $s['fails'] : 0;
		self::saveSched( $s, $slug );

		// 5. When to come back: a pause between slices of a rebuild (the site keeps its CPU), soon when there is
		// something to purge or apply, otherwise when the grace period or the policy says so.
		if ( $s['building'] ) {
			return self::PAUSE;
		}
		if ( $more ) {
			return 2;
		}
		$next = null;
		$act  = self::active( $slug );
		if ( $act['g'] ) {
			$gen = $store->gen( (int) $act['g'], true );
			if ( $gen && $store->maxVer() > (int) $gen['applied_ver'] ) {
				$next = 5;
			}
		}
		if ( null !== $wait ) {
			$w    = max( 5, $wait + 1 );
			$next = null === $next ? $w : min( $next, $w );
		}
		$due = Policy::due( $s['policy'], time() );
		if ( null !== $due['at'] ) {
			$at   = max( 5, $due['at'] - time() );
			$next = null === $next ? $at : min( $next, $at );
		}
		if ( '' !== $slug && $act['g'] ) {
			// D3.10.1: the sweep keeps ticking while it runs, and the scheduler is woken when the next sweep, or the retry of a sweep with
			// failed lookups, falls due: also in a shop with no changes and no builds.
			$sn   = Changes::sweepNextIn( $s['sweep'], (int) $act['g'], time() );
			$next = null === $next ? $sn : min( $next, $sn );
		}
		return $next;
	}

	/**
	 * Retire what nobody owns in a slot and purge retired generations after the grace period.
	 *
	 * @param Store  $store  Store.
	 * @param array  $s      Scheduler state of the slot (by reference).
	 * @param array  $active Its active generation.
	 * @param string $slug   Slot.
	 * @param float  $sl     Deadline for the purge.
	 * @return array wait (seconds until the nearest grace period ends, null for none), more (purging is not finished).
	 */
	private static function janitor( Store $store, array &$s, array $active, $slug, $sl ) {
		$wait = null;
		$more = false;
		self::adoptOrphans( $store, $s, $active, $slug );
		foreach ( $s['retired'] as $rg => $since ) {
			$rg  = (int) $rg;
			$row = $store->gen( $rg, true );
			if ( ! $row || $rg === (int) $active['g'] || $rg === (int) $s['building'] ) {
				unset( $s['retired'][ $rg ] );
				continue;
			}
			$left = (int) $since + self::GRACE - time();
			if ( $left > 0 ) {
				$wait = null === $wait ? $left : min( $wait, $left );
				continue;
			}
			if ( microtime( true ) < $sl && $store->purgeGen( $rg, 5000 ) ) {
				unset( $s['retired'][ $rg ] );
			} else {
				$more = true;
			}
		}
		return array(
			'wait' => $wait,
			'more' => $more,
		);
	}

	/**
	 * Prune the change log up to the lowest applied version of every live generation, read from the generation table (D4.2, D4.5):
	 * every building and active generation of every slot counts, also a building one in a slot with no active generation (with its real
	 * applied_ver, not 0; slot '' keeps the 1.2 rule: a building generation without an active one holds the whole log). A failed read
	 * of the generations or of the slots prunes nothing. The DELETE itself takes the minimum over the generation table at the moment
	 * it runs (Store::pruneChangesLive), and the caller holds the shared lock (opus 10).
	 *
	 * @param Store         $store Store.
	 * @param string[]|null $owned Slots already read strictly by the caller, or null to read them here.
	 */
	private static function pruneLog( Store $store, $owned ) {
		if ( null === $owned ) {
			$owned = self::slotsStrict( $store );
		}
		if ( null === $owned ) {
			return;
		}
		$live = $store->liveGens();
		if ( null === $live || ! $live ) {
			return;
		}
		$act0 = (int) self::active( '' )['g'];
		$lows = array();
		foreach ( $live as $r ) {
			$slot = isset( $r['site_lang'] ) ? (string) $r['site_lang'] : '';
			if ( '' === $slot && 'building' === $r['status'] && $act0 <= 0 ) {
				return;
			}
			$lows[] = (int) $r['applied_ver'];
		}
		$low = min( $lows );
		if ( $low > 0 ) {
			$store->pruneChangesLive( $low );
		}
	}

	/**
	 * Retire generations that nobody owns: stale "building" rows and duplicate "active" rows. A generation belongs to the
	 * slot in its site_lang column, so one slot never retires another slot's generations (slot '' with no other slot
	 * looks at every row, as 1.2 did).
	 */
	private static function adoptOrphans( Store $store, array &$s, array $active, $slug = '' ) {
		// D4.6: the generations of a slot are the rows with its site_lang once schema 5 is confirmed (slot '' = site_lang ''), so a
		// new slug generation that exists before its slot's first saveSched is never retired by slot ''. While the upgrade is
		// pending there is no site_lang column, and 1.2 behaviour (every row) applies. D4.3: a slot never decides about another slot's
		// generation, and having no slot option is no licence for cleanup across languages.
		$schema5 = '' !== $slug || get_option( 'nordicsearch_db_version' ) === Schema::DB_VERSION;
		foreach ( $schema5 ? $store->gensOfSlot( $slug ) : $store->allGens() as $row ) {
			$g = (int) $row['g'];
			if ( $g === (int) $active['g'] || $g === (int) $s['building'] ) {
				continue;
			}
			if ( 'retired' !== $row['status'] ) {
				$store->setGen( $g, array( 'status' => 'retired' ) );
			}
			if ( ! isset( $s['retired'][ $g ] ) ) {
				$s['retired'][ $g ] = time();
			}
		}
	}

	/**
	 * One sweep step of a slot (see run(), step 1b). Saves the sweep state in $s.
	 *
	 * @param Store      $store   Store.
	 * @param string     $slug    Slot (with a slug).
	 * @param array      $s       Scheduler state of the slot (by reference; the sweep state and a vocabulary signal are written to it).
	 * @param array      $active  Active generation of the slot.
	 * @param string     $lang    Engine language.
	 * @param ItemSource $source  Source.
	 * @param float      $sl      Deadline of the slice.
	 * @param bool       $outside true when the CPU budget is spent: only forced work, within the reserve.
	 */
	private static function sweepStep( Store $store, $slug, array &$s, array $active, $lang, ItemSource $source, $sl, $outside ) {
		if ( ! $active['g'] || (int) $active['engine'] !== self::ENGINE_VER || $active['lang'] !== $lang || ! $active['usable'] ) {
			return;
		}
		$now    = time();
		$sw     = Changes::sweepDefaults( $s['sweep'] );
		$gen    = $store->gen( (int) $active['g'], true );
		$n      = (int) ( $gen['n_docs'] ?? 0 );
		$forced = Changes::sweepForced( $n, $sw, $now );
		$min    = 0;
		$capLeft = 0.0;
		if ( $outside ) {
			// D3.7c: ONE reserve for all slots: the CPU seconds the sweep used outside the budget in the last hour, in any slot, must
			// stay under SWEEP_RESERVE of the budget. An overdue sweep that is not running yet may start through the reserve too.
			$shared         = self::shared();
			$shared['rcpu'] = array_values(
				array_filter(
					(array) $shared['rcpu'],
					function ( $e ) use ( $now ) {
						return is_array( $e ) && $now - (int) $e[0] < 3600;
					}
				)
			);
			$used           = 0.0;
			foreach ( $shared['rcpu'] as $e ) {
				$used += (float) $e[1];
			}
			$cap     = Changes::SWEEP_RESERVE * self::budgetLimit();
			$overdue = 'idle' === $sw['phase'] && Changes::sweepDue( $sw, (int) $active['g'], $now );
			if ( ( $forced <= 0 && ! $overdue ) || $used >= $cap ) {
				return;
			}
			// The catch-up is bounded by what the reserve can pay for: at most one batch beyond it (the loop checks per batch).
			$capLeft = $cap - $used;
			$min     = Changes::sweepMin( $n, $forced, 0, true, $capLeft );
		}
		$cpu0 = self::cpu(); // D3.7c: all work counts, also the retry queue of the group lookups.
		try {
			if ( ! self::$retryDone ) {
				self::$retryDone = true;
				Changes::retryGroups( $sl, 50 ); // Groups that could not be read when their hook ran (D1.2); bounded by the slice and a cap.
			}
			// D3.7d: outside the budget the cap is the MEASURED CPU that is left of the reserve, after the retry queue has been paid for. The
			// product estimate above only plans; the sweep loop checks the real CPU between its batches (overrun: one batch at most).
			$cpuCap = $outside ? max( 0.0, $capLeft - ( self::cpu() - $cpu0 ) ) : null;
			$sw['ticks'] = (int) $sw['ticks'] + 1;
			$ticks       = $sw['ticks'];
			$vf          = false;
			$vnoted      = false;
			$persist     = function ( array $state, $vocab = false ) use ( &$s, $slug, &$vnoted ) {
				$s['sweep'] = $state; // D3.5: the batch marker is saved before the batch and with its result.
				if ( $vocab ) {
					// D3.5.1: the rebuild signal goes into the same write as the cleared marker.
					$s['policy'] = Policy::noteVocabChange( $s['policy'], time() );
					$s['reason'] = 'vocab';
					$vnoted      = true;
				}
				self::saveSched( $s, $slug );
				// D3.5.2: the whole state is checked after the write (cursor, phase, marker, counters, rebuild signal), straight from the
				// database. update_option() returns false for an unchanged value, so a failed write can only be told by reading back.
				$chk = self::readOptionFresh( self::optSched( $slug ) );
				if ( ! is_array( $chk ) || ! isset( $chk['sweep'] ) || $chk['sweep'] != $state ) { // phpcs:ignore Universal.Operators.StrictComparisons
					return false;
				}
				return ! $vocab || ( isset( $chk['policy'], $chk['reason'] ) && $chk['policy'] == $s['policy'] && 'vocab' === $chk['reason'] ); // phpcs:ignore Universal.Operators.StrictComparisons
			};
			$must = $outside || $forced > 0 || 0 === $ticks % Changes::SWEEP_EVERY;
			if ( ! $outside ) {
				$min = Changes::sweepMin( $n, $forced, $ticks, false ); // min = forced outside the every-tenth tick (D3.7c, opus)
			}
			$deadline    = $outside ? microtime( true ) : $sl;
			$sw          = Changes::sweep( $store, (int) $active['g'], $lang, $source, $sw, $deadline, $must, $vf, $persist, $min, $cpuCap );
			$sw['ticks'] = $ticks;
			$s['sweep']  = $sw;
			if ( $vf && ! $vnoted ) {
				$s['policy'] = Policy::noteVocabChange( $s['policy'], time() );
				$s['reason'] = 'vocab';
			}
			self::saveSched( $s, $slug );
		} finally {
			// D3.7c: the CPU of work done outside the budget is kept also when the work threw, and is not counted again in the budget.
			if ( $outside ) {
				$spent            = max( 0.0, self::cpu() - $cpu0 );
				$shared           = self::shared();
				$shared['rcpu'][] = array( $now, $spent );
				self::saveShared( $shared );
				self::$outsideCpu += $spent;
			}
		}
	}

	/**
	 * State of the reconciliation sweep of a slot for the diagnostics: the last COMPLETED sweep (not only the start of the
	 * current one) and whether it is overdue (older than 7 days).
	 *
	 * @param string $slug Slot.
	 * @return array running, started, completed, checked, repaired (last completed), current_checked, current_repaired, overdue
	 */
	public static function sweepStatus( $slug ) {
		$s  = self::sched( $slug );
		$sw = Changes::sweepDefaults( isset( $s['sweep'] ) ? $s['sweep'] : array() );
		return array(
			'running'          => 'idle' !== $sw['phase'],
			'started'          => (int) $sw['started'],
			'completed'        => (int) $sw['completed'],
			'checked'          => (int) $sw['done_checked'],
			'repaired'         => (int) $sw['done_repaired'],
			'failed'           => (int) $sw['done_failed'],
			// A sweep that finished with failed lookups was not a full reconciliation (D3.10): shown as such, and tried again.
			'with_errors'      => (int) $sw['completed'] > 0 && (int) $sw['done_failed'] > 0,
			'current_failed'   => 'idle' !== $sw['phase'] ? (int) $sw['failed'] : 0,
			'current_checked'  => 'idle' !== $sw['phase'] ? (int) $sw['checked'] : 0,
			'current_repaired' => 'idle' !== $sw['phase'] ? (int) $sw['repaired'] : 0,
			'overdue'          => (int) $sw['completed'] > 0 ? ( time() - (int) $sw['completed'] > Changes::SWEEP_MAX_AGE ) : ( (int) $sw['started'] > 0 && time() - (int) $sw['started'] > Changes::SWEEP_MAX_AGE ),
		);
	}

	// ------------------------------------------------------------------ status for the admin page

	/**
	 * Status of a slot. D4.4: the engine language of a slot with a slug comes from the adapter's registry (the language's locale), not
	 * from the active generation, so a new slot without a generation does not say 'unsupported_language'. D5.3 and commit 7: an unread
	 * pointer (PointerReadFailed) is never 'no generation' and never a fatal error: it answers 'unreadable'.
	 *
	 * @return array key (ok|pending|building|error|standard|unreadable), detail
	 */
	public static function status( $slug = '' ) {
		$slug = self::slot( $slug );
		$s    = self::sched( $slug );
		try {
			$active = self::active( $slug );
		} catch ( PointerReadFailed $e ) {
			return array( 'unreadable', 'pointer_unreadable' );
		}
		$lang = '' === $slug ? Settings::engineLanguage() : self::statusSlotLang( $slug, $active );
		if ( null === $lang || '' === $lang ) {
			return array( 'standard', 'unsupported_language' );
		}
		if ( $s['error'] && (int) $s['fails'] >= Diagnostics::MAX_FAILS ) {
			return array( 'error', $s['error'] );
		}
		if ( $s['building'] ) {
			return array( 'building', $active['usable'] ? 'old_serves' : 'no_index_yet' );
		}
		if ( ! $active['g'] || ! $active['usable'] ) {
			return array( 'standard', 'not_built' );
		}
		if ( $s['policy']['pending'] ) {
			return array( 'pending', '' );
		}
		return array( 'ok', '' );
	}

	/**
	 * Engine language of a slot with a slug for the status: from the registry the tick would act on (live READY, or the stored snapshot
	 * while the adapter does not answer). A slot whose language is not in the registry (removed) falls back to what its generation says.
	 *
	 * @param string $slug   Slot.
	 * @param array  $active Active pointer of the slot.
	 * @return string|null
	 */
	private static function statusSlotLang( $slug, array $active ) {
		try {
			$reg = Languages::liveRegistry(); // memoised per request (commit 6); NOT_READY: the stored snapshot
			if ( ! $reg->isReady() ) {
				$reg = Languages::view( Languages::adapter() )['registry'];
			}
			$l = $reg->languages();
			if ( isset( $l[ $slug ]['locale'] ) ) {
				return Settings::engineLanguageForLocale( (string) $l[ $slug ]['locale'] );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // the registry could not be asked: use the generation below
		}
		$lang = (string) $active['lang'];
		return '' === $lang ? null : $lang;
	}
}

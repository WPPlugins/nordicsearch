<?php
/**
 * Adapter detection, registry snapshot and the guard against destructive actions (1.3 prototype).
 * No existing code path calls this class yet.
 *
 * Detection rules (design rev. 3):
 *  - Polylang is detected by POLYLANG_VERSION (defined when polylang.php loads, so detection is meaningful from
 *    plugins_loaded and later, not in an earlier mu-plugin).
 *  - WPML is detected by ICL_SITEPRESS_VERSION alone (Polylang never defines it). Then the result is ABSENT
 *    (1.2 behaviour), also when Polylang is active and also without the SitePress class. Never Polylang.
 *  - Before plugins_loaded we cannot know what is installed: the result is NOT_READY (pending), never ABSENT.
 *  - Polylang emulates parts of WPML: it defines the icl_* functions, the ICL_LANGUAGE_CODE and ICL_LANGUAGE_NAME
 *    constants and registers wpml_* filters (wpml_active_languages, wpml_default_language, wpml_object_id ...).
 *    These must never count as WPML. Neither a function, a constant nor a filter is used as evidence.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Languages {

	const SNAPSHOT_OPTION = 'nordicsearch_lang_registry';
	const OBSERVE_GAP     = 600;
	/** Prefix of the option that stores the absence map (see absenceOption()). */
	const ABSENCE_OPTION  = 'nordicsearch_lang_absent';

	/**
	 * @return array adapter (none|polylang), reason, pending (bool, too early to know), polylang (bool),
	 *               wpml (bool, a real WPML installation).
	 */
	public static function detect() {
		$pending  = function_exists( 'did_action' ) && ! did_action( 'plugins_loaded' );
		$polylang = defined( 'POLYLANG_VERSION' );
		$wpml     = defined( 'ICL_SITEPRESS_VERSION' );
		if ( $pending ) {
			$adapter = 'none';
			$reason  = 'before_plugins_loaded';
		} elseif ( $wpml ) {
			// Real WPML (also when Polylang is active): ABSENT, 1.2 behaviour. No WPML adapter in 1.3.
			$adapter = 'none';
			$reason  = 'wpml_installed';
		} elseif ( $polylang ) {
			$adapter = 'polylang';
			$reason  = 'polylang';
		} else {
			$adapter = 'none';
			$reason  = 'none_installed';
		}
		return array(
			'adapter'  => $adapter,
			'reason'   => $reason,
			'pending'  => $pending,
			'polylang' => $polylang,
			'wpml'     => $wpml,
		);
	}

	/**
	 * THE gate for language slots (1.3 commit 6): the only place that decides whether language slots can exist. Nothing else in the plugin
	 * asks for a constant. It is open when
	 *  - it is not forced shut (NORDICSEARCH_ML_DISABLE, an emergency switch: everything is 1.2 / G0),
	 *  - schema 5 is confirmed (db_version, D7.6), and
	 *  - the language adapter is READY, or the site is established as multi-language (owner 'ml', or a READY snapshot while the adapter is
	 *    NOT_READY), so a hold stays a hold and the way back to 1.2 is cleaned up. Search treats an ABSENT adapter as 1.2 whatever the gate says.
	 * Without a READY adapter (no Polylang, WPML, products not translated, no languages yet) the gate is shut and everything is G0.
	 *
	 * @return bool
	 */
	public static function gate() {
		if ( defined( 'NORDICSEARCH_ML_DISABLE' ) && NORDICSEARCH_ML_DISABLE ) {
			return false;
		}
		$dbv = get_option( 'nordicsearch_db_version' );
		if ( $dbv !== Schema::DB_VERSION ) {
			return false;
		}
		// Remembered for the request when it is certain (READY: open; ABSENT without owner: shut, also in G0); every other answer is asked again.
		$key = ( self::$testAdapter ? spl_object_id( self::$testAdapter ) : 0 ) . '|' . $dbv;
		if ( isset( self::$gateMemo[ $key ] ) ) {
			return self::$gateMemo[ $key ];
		}
		$state = self::liveState();
		$open  = self::gateOpen( $state );
		if ( LangRegistry::READY === $state || ( LangRegistry::ABSENT === $state && ! $open ) ) {
			self::$gateMemo[ $key ] = $open;
		}
		return $open;
	}

	/**
	 * Is the site held (D5.13)? The adapter does not answer (NOT_READY) and the site is established as multi-language: owner ml, or a valid
	 * READY snapshot (a kill between the snapshot and ownerForward must not let a mixed generation serve). ownerBack deletes the snapshot,
	 * so a site that went back to 1.2 is not held.
	 *
	 * @return bool
	 */
	public static function held() {
		if ( ! self::gate() || LangRegistry::NOT_READY !== self::liveState() ) {
			return false;
		}
		return self::gateOpen( LangRegistry::NOT_READY );
	}

	/** @var bool[] */
	private static $gateMemo = array();

	private static function gateOpen( $state ) {
		if ( LangRegistry::READY === $state ) {
			return true;
		}
		$o = get_option( Scheduler::OPT_OWNER, array() );
		if ( is_array( $o ) && isset( $o['to'] ) && 'ml' === $o['to'] ) {
			return true; // established (NOT_READY: hold) or on the way back to 1.2 (ABSENT: leftovers are cleaned up, search is 1.2 already)
		}
		if ( LangRegistry::NOT_READY !== $state ) {
			return false; // ABSENT without an owner: 1.2
		}
		$snap = self::snapshot( self::adapter() ); // established by a READY snapshot of this adapter (changes are still logged, D3.6A)
		return null !== $snap && (bool) $snap->slugs();
	}

	/** State of the live registry. READY is remembered for the request; every other answer is asked again. */
	private static function liveState() {
		$reg = self::liveRegistry();
		return $reg->state();
	}

	/**
	 * The live registry. A READY registry is remembered for the request (the lookup is several Polylang calls); every other answer is
	 * asked again, so a NOT_READY adapter that becomes ready is seen at once.
	 *
	 * @return LangRegistry
	 */
	public static function liveRegistry() {
		$key = self::$testAdapter ? spl_object_id( self::$testAdapter ) : 0;
		if ( isset( self::$mlMemo[ $key ] ) ) {
			return self::$mlMemo[ $key ];
		}
		$reg = self::adapter()->registry();
		if ( $reg->isReady() ) {
			self::$mlMemo[ $key ] = $reg;
		}
		return $reg;
	}

	/**
	 * Are language slots in use right now? Gate open and a live READY adapter. Without it everything is 1.2 (G0): one slot '', no
	 * language slot is ever built, nothing here changes search.
	 *
	 * @return bool
	 */
	public static function mlActive() {
		return self::gate() && LangRegistry::READY === self::liveState();
	}

	/**
	 * Is the site established as a multi-language site, so that changes are logged also when the adapter does not answer right now
	 * (D3.6A, opus 4)? True for a live READY registry, and for NOT_READY with a stored READY snapshot of the same adapter. ABSENT is
	 * not: that is a 1.2 site. The snapshot only decides to log; it never builds, retires or deletes anything.
	 *
	 * @return bool
	 */
	public static function established() {
		if ( ! self::gate() || get_option( 'nordicsearch_db_version' ) !== Schema::DB_VERSION ) {
			return false;
		}
		if ( self::mlActive() ) {
			return true;
		}
		$ad  = self::adapter();
		$reg = $ad->registry();
		if ( LangRegistry::NOT_READY !== $reg->state() ) {
			return false;
		}
		$snap = self::snapshot( $ad );
		return null !== $snap && (bool) $snap->slugs();
	}

	/**
	 * The ONE mode of the site (D7.25): 'ml' (live READY: language slots), 'hold' (the adapter does not answer and the site is
	 * established as multi-language: owner ml, or a valid READY snapshot; see held(): do nothing destructive, no build, wait) or 'g0'
	 * (1.2: slot '' only). Search (scope), Addons (state), Stats, Admin, Diagnostics and the Scheduler all build on this definition.
	 *
	 * @return string
	 */
	public static function mode() {
		if ( ! self::gate() || get_option( 'nordicsearch_db_version' ) !== Schema::DB_VERSION ) {
			return 'g0';
		}
		if ( self::liveRegistry()->isReady() ) {
			return 'ml';
		}
		return self::held() ? 'hold' : 'g0';
	}

	/** @var LangRegistry[] READY registries of this request, per test adapter. */
	private static $mlMemo = array();

	/** Forget the remembered answer (tests that change the language setup inside one process). */
	public static function resetMemo() {
		self::$mlMemo   = array();
		self::$gateMemo = array();
		self::$polylang = null;
		Search::forget();
	}

	/** @var LanguageAdapter|null Tests only: replaces the detected adapter (failure injection, call counting). */
	public static $testAdapter = null;

	/** @return LanguageAdapter */
	public static function adapter() {
		if ( self::$testAdapter instanceof LanguageAdapter ) {
			return self::$testAdapter;
		}
		$d = self::detect();
		if ( 'polylang' === $d['adapter'] ) {
			if ( null === self::$polylang ) {
				self::$polylang = new PolylangAdapter(); // one instance per request (its home URLs are remembered)
			}
			return self::$polylang;
		}
		return new NoneAdapter( $d['reason'], $d['pending'] );
	}

	/** @var PolylangAdapter|null */
	private static $polylang = null;

	/**
	 * Stored snapshot for an adapter (state SNAPSHOT, never READY). A snapshot written by another adapter or
	 * another major version is ignored.
	 *
	 * @return LangRegistry|null
	 */
	public static function snapshot( LanguageAdapter $adapter ) {
		$stored = get_option( self::SNAPSHOT_OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['adapter_ver'] ) || (string) $stored['adapter_ver'] !== $adapter->version() ) {
			return null; // bound to adapter identity: id (checked in fromSnapshot) and major version
		}
		return LangRegistry::fromSnapshot( $stored, $adapter->id() );
	}

	/**
	 * Stores the live registry, but only when it is READY and has changed. Never stores NOT_READY, ABSENT or a
	 * snapshot. The newest observation wins (race between two writers): an older $now never overwrites a newer
	 * stored one. The scheduler should call it under the tick lock.
	 *
	 * @param int $now Time of the registry lookup (when $live was read), NOT the time of this write. Required: with a
	 *                 default the write time would let a slow, older lookup overwrite a newer one. The write itself
	 *                 moves under the tick lock in the scheduler commit.
	 * @return bool True when something was written.
	 */
	public static function remember( LangRegistry $live, LanguageAdapter $adapter, $now ) {
		$snap = $live->snapshot();
		if ( null === $snap || $live->adapterId() !== $adapter->id() ) {
			return false;
		}
		$now                 = (int) $now;
		$snap['adapter_ver'] = $adapter->version();
		$old                 = get_option( self::SNAPSHOT_OPTION, null );
		if ( is_array( $old ) ) {
			if ( isset( $old['seen_at'] ) && (int) $old['seen_at'] > $now ) {
				return false;
			}
			$cmp = $old;
			unset( $cmp['seen_at'] );
			if ( $cmp === $snap ) {
				return false;
			}
		}
		$snap['seen_at'] = $now;
		return update_option( self::SNAPSHOT_OPTION, $snap, false );
	}

	/**
	 * Registry to act on. A live READY registry wins. Only when the live registry is NOT_READY is the stored
	 * snapshot of the same adapter returned (state SNAPSHOT, read only). ABSENT stays ABSENT (a stale snapshot must
	 * never turn "no language plugin" back into languages).
	 *
	 * @return array registry (LangRegistry), source (live|snapshot|none).
	 */
	public static function view( LanguageAdapter $adapter ) {
		$live = $adapter->registry();
		if ( LangRegistry::NOT_READY === $live->state() ) {
			$snap = self::snapshot( $adapter );
			if ( $snap ) {
				return array(
					'registry' => $snap,
					'source'   => 'snapshot',
				);
			}
		}
		return array(
			'registry' => $live,
			'source'   => $live->isReady() ? 'live' : 'none',
		);
	}

	/**
	 * Time from the database (SELECT UNIX_TIMESTAMP()), so that clock skew between web nodes cannot shrink the
	 * absence window. Pass the result as $now to trackAbsence() and retireCandidates() (or inject a time in tests).
	 *
	 * @return int|null Null when the read fails: then nothing may be tracked or retired.
	 */
	public static function dbNow() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ( isset( $wpdb->ready ) && false === $wpdb->ready ) ) {
			return null;
		}
		$wpdb->last_error = '';
		// query() first and the row from last_result (not get_var): a query filter that empties the SQL makes query()
		// return false without last_error, and get_var would read a stale last_result.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( 'SELECT UNIX_TIMESTAMP() AS ns_now' );
		if ( false === $r || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$rows = $wpdb->last_result;
		$t    = ( is_array( $rows ) && isset( $rows[0]->ns_now ) ) ? $rows[0]->ns_now : null;
		if ( null === $t || ! is_numeric( $t ) || (int) $t <= 0 ) {
			return null;
		}
		// Plausibility: the database clock must be within a day of this server's clock, else the result is invalid.
		if ( abs( (int) $t - time() ) > 86400 ) {
			return null;
		}
		return (int) $t;
	}

	/**
	 * Name of the option that stores the absence map: separate from SNAPSHOT_OPTION and bound to adapter id and
	 * version, so a map from another adapter or major version is never read. The map is written by the scheduler
	 * UNDER THE TICK LOCK (scheduler commit); nothing in this prototype writes it.
	 */
	public static function absenceOption( LanguageAdapter $adapter ) {
		return self::ABSENCE_OPTION . '__' . $adapter->id() . '_v' . $adapter->version();
	}

	/** @return array The stored absence map (validated), empty when missing or malformed. */
	public static function loadAbsence( LanguageAdapter $adapter ) {
		$m   = get_option( self::absenceOption( $adapter ), array() );
		$out = array();
		if ( ! is_array( $m ) ) {
			return $out;
		}
		foreach ( $m as $slug => $e ) {
			if ( is_string( $slug ) && preg_match( '/^[a-z0-9_-]{2,10}$/', $slug ) && is_array( $e ) && isset( $e['first'], $e['last'], $e['n'] ) ) {
				$first = (int) $e['first'];
				$last  = (int) $e['last'];
				$n     = (int) $e['n'];
				if ( $first <= 0 || $last < $first || $n < 1 ) {
					continue; // damaged entry: discarded, never trusted
				}
				$out[ $slug ] = array(
					'first' => $first,
					'last'  => $last,
					'n'     => $n,
				);
			}
		}
		return $out;
	}

	/**
	 * Tracks the first observed absence per slug (design D1.6). Only a live READY registry and a valid $now count:
	 * NOT_READY, ABSENT, a stored SNAPSHOT, an empty list and a failed time read leave the map untouched (no start,
	 * no reset). An entry is removed when the slug is present live OR is no longer in $known (so an entry cannot
	 * survive a retire and a later re-add). Each entry counts the distinct live READY lookups (different times) that
	 * lacked the slug.
	 *
	 * @param array $absent slug => array( 'first' => int, 'last' => int, 'n' => int ).
	 * @param string[] $known  Slugs we have slots for.
	 * @param int|null $now    Time of the lookup that produced $live (dbNow()).
	 * @return array
	 */
	public static function trackAbsence( array $absent, LangRegistry $live, array $known, $now ) {
		if ( ! $live->isReady() || ! is_int( $now ) || $now <= 0 ) {
			return $absent;
		}
		foreach ( array_keys( $absent ) as $slug ) {
			if ( $live->has( $slug ) || ! in_array( $slug, $known, true ) ) {
				unset( $absent[ $slug ] );
			}
		}
		foreach ( $known as $slug ) {
			if ( $live->has( $slug ) ) {
				continue;
			}
			if ( ! isset( $absent[ $slug ] ) ) {
				$absent[ $slug ] = array(
					'first' => $now,
					'last'  => $now,
					'n'     => 1,
				);
			} elseif ( $now > $absent[ $slug ]['last'] ) {
				$absent[ $slug ]['last'] = $now;
				++$absent[ $slug ]['n'];
			}
		}
		return $absent;
	}

	/**
	 * The only source of retire candidates. A slug may be retired when (a) its first observed absence is at least
	 * OBSERVE_GAP seconds old, (b) at least two distinct live READY lookups lacked it (the first one and this
	 * confirmation: call trackAbsence() with this lookup first) and (c) the current live READY registry still lacks
	 * it. A snapshot, NOT_READY, ABSENT, an empty list and an invalid time never yield a candidate.
	 *
	 * @param array    $absent From trackAbsence().
	 * @param string[] $known  Slugs with a slot.
	 * @param int|null $now    Time of the lookup that produced $live (dbNow()).
	 * @return string[]
	 */
	public static function retireCandidates( array $absent, LangRegistry $live, array $known, $now ) {
		if ( ! $live->isReady() || ! is_int( $now ) || $now <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( $known as $slug ) {
			if ( $live->has( $slug ) || ! isset( $absent[ $slug ] ) ) {
				continue;
			}
			$e = $absent[ $slug ];
			// Both spans: now - first and last - first (the latter damps skewed clocks between replicas).
			if ( $e['n'] >= 2 && $now - $e['first'] >= self::OBSERVE_GAP && $e['last'] - $e['first'] >= self::OBSERVE_GAP ) {
				$out[] = $slug;
			}
		}
		return $out;
	}
}

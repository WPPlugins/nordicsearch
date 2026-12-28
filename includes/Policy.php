<?php
/**
 * Rebuild policy and CPU budget. Pure logic with an injected clock (all functions take $now), so it can be tested
 * without WordPress.
 *
 * Rules (SPEC section 3):
 *  (a) price/stock/image and text changes with known strong words: incremental only, never touches the policy
 *  (b) a new raw strong word, or the last occurrence of one removed: schedule a full rebuild
 *      debounce 10 min, max delay 60 min from the first triggering change, at least 60 min between automatic rebuilds,
 *      1 running and at most 1 pending
 *  (c) changed engine or language version: full rebuild at once
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Policy {

	const DEBOUNCE     = 600;
	const MAX_DELAY    = 3600;
	const MIN_INTERVAL = 3600;

	/** @return array Empty policy state. */
	public static function fresh() {
		return array(
			'pending'    => false,  // a rebuild is wanted (rule b)
			'force'      => false,  // rebuild wanted at once (rule c, manual, first build)
			'first'      => 0,      // time of the first triggering change since the last rebuild started
			'last'       => 0,      // time of the latest triggering change
			'last_start' => 0,      // start of the latest rebuild
			'running'    => false,
		);
	}

	/** Rule (b): a vocabulary change was seen. */
	public static function noteVocabChange( array $st, $now ) {
		if ( ! $st['pending'] ) {
			$st['pending'] = true;
			$st['first']   = $now;
		}
		$st['last'] = $now;
		return $st;
	}

	/** Rule (c) or a manual rebuild: wanted at once. */
	public static function noteForce( array $st, $now ) {
		$st['force']   = true;
		$st['pending'] = true;
		if ( ! $st['first'] ) {
			$st['first'] = $now;
		}
		$st['last'] = $now;
		return $st;
	}

	/**
	 * Decide whether to start a rebuild now.
	 *
	 * @return array run (bool), at (int|null earliest time it could start, null when nothing is wanted)
	 */
	public static function due( array $st, $now ) {
		if ( ! $st['pending'] || $st['running'] ) {
			return array(
				'run' => false,
				'at'  => null,
			);
		}
		if ( $st['force'] ) {
			return array(
				'run' => true,
				'at'  => $now,
			);
		}
		$ready = min( $st['last'] + self::DEBOUNCE, $st['first'] + self::MAX_DELAY );
		$at    = max( $ready, $st['last_start'] ? $st['last_start'] + self::MIN_INTERVAL : 0 );
		return array(
			'run' => $now >= $at,
			'at'  => $at,
		);
	}

	/** A rebuild starts: consume the pending request. */
	public static function started( array $st, $now ) {
		$st['pending']    = false;
		$st['force']      = false;
		$st['first']      = 0;
		$st['last']       = 0;
		$st['last_start'] = $now;
		$st['running']    = true;
		return $st;
	}

	public static function finished( array $st ) {
		$st['running'] = false;
		return $st;
	}
}

/**
 * CPU budget: at most $limit seconds of indexing work in any sliding window of $period seconds.
 */
final class Budget {

	/** @var int */
	public $limit;
	/** @var int */
	public $period;
	/** @var array list of array(time, seconds) */
	public $log = array();

	public function __construct( $limit = 120, $period = 3600, array $log = array() ) {
		$this->limit  = $limit;
		$this->period = $period;
		$this->log    = $log;
	}

	private function prune( $now ) {
		$cut       = $now - $this->period;
		$this->log = array_values(
			array_filter(
				$this->log,
				function ( $e ) use ( $cut ) {
					return $e[0] > $cut;
				}
			)
		);
	}

	public function used( $now ) {
		$this->prune( $now );
		$sum = 0.0;
		foreach ( $this->log as $e ) {
			$sum += $e[1];
		}
		return $sum;
	}

	public function record( $now, $seconds ) {
		$this->log[] = array( $now, (float) $seconds );
		$this->prune( $now );
	}

	public function allowed( $now ) {
		return $this->used( $now ) < $this->limit;
	}

	/** Earliest time at which work is allowed again (== $now when allowed). */
	public function nextAllowed( $now ) {
		if ( $this->allowed( $now ) ) {
			return $now;
		}
		$used = $this->used( $now );
		foreach ( $this->log as $e ) {
			$used -= $e[1];
			if ( $used < $this->limit ) {
				return (int) ceil( $e[0] + $this->period );
			}
		}
		return $now + $this->period;
	}
}

<?php
/**
 * Result of a language lookup. A lookup has three outcomes that must never be mixed up:
 *
 *  - known:  the answer exists (a slug, a group, a name, a URL)
 *  - none:   confirmed absence (the product has no language, the term has no translation in that language)
 *  - failed: the lookup itself did not work (API missing, exception, unexpected value, unknown post)
 *
 * Callers must treat "failed" as "do not act" (no delete, no retire), and "none" as a valid empty answer.
 * 1.3 prototype: no existing code path uses this class yet.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class LangResult {

	const KNOWN  = 'known';
	const NONE   = 'none';
	const FAILED = 'failed';

	/** @var string */
	private $status;
	/** @var mixed */
	private $value;
	/** @var string */
	private $reason;

	private function __construct( $status, $value, $reason ) {
		$this->status = $status;
		$this->value  = $value;
		$this->reason = $reason;
	}

	/** @param mixed $value The answer. */
	public static function known( $value ) {
		return new self( self::KNOWN, $value, '' );
	}

	/** Confirmed: there is no such language or translation. A valid, empty answer. */
	public static function none() {
		return new self( self::NONE, null, '' );
	}

	/** The lookup failed. The reason is for diagnostics only. */
	public static function failed( $reason ) {
		return new self( self::FAILED, null, (string) $reason );
	}

	public function status() {
		return $this->status;
	}

	public function isKnown() {
		return self::KNOWN === $this->status;
	}

	public function isNone() {
		return self::NONE === $this->status;
	}

	public function isFailed() {
		return self::FAILED === $this->status;
	}

	/** @return mixed The answer when known, otherwise null. */
	public function value() {
		return $this->value;
	}

	public function reason() {
		return $this->reason;
	}

	/** @return array Plain form for logs and tests. */
	public function toArray() {
		return array(
			'status' => $this->status,
			'value'  => $this->value,
			'reason' => $this->reason,
		);
	}
}

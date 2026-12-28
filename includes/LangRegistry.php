<?php
/**
 * Language registry with three states, bound to the identity of the adapter that produced it.
 *
 *  - ABSENT:    no multilingual plugin (or none we support). 1.2 behaviour.
 *  - NOT_READY: a plugin exists but cannot give an authoritative list now (API not loaded yet, exception, empty
 *               list, default language missing). Never a basis for destructive action.
 *  - READY:     a non-empty list from a legal context that includes the default language.
 *
 * Only a live READY registry is authoritative; a stored SNAPSHOT is a distinct state and never counts. Callers must
 * escape output (url, attribute, html), also reason(): it can contain text from the language plugin.
 * Only READY is authoritative. Snapshots carry the adapter id, and a snapshot from another adapter is rejected.
 * 1.3 prototype: no existing code path uses this class yet.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class LangRegistry {

	const ABSENT    = 'absent';
	const NOT_READY = 'not_ready';
	const READY     = 'ready';
	/** A stored, read-only snapshot. Never authoritative: not READY, never a basis for removal or retire. */
	const SNAPSHOT = 'snapshot';

	/** @var string */
	private $state;
	/** @var string */
	private $adapter;
	/** @var string */
	private $default;
	/** @var array slug => array( 'locale' => ..., 'name' => ... ) */
	private $languages;
	/** @var string */
	private $reason;

	private function __construct( $state, $adapter, $default, array $languages, $reason ) {
		$this->state     = $state;
		$this->adapter   = (string) $adapter;
		$this->default   = (string) $default;
		$this->languages = $languages;
		$this->reason    = (string) $reason;
	}

	public static function absent( $adapter, $reason = '' ) {
		return new self( self::ABSENT, $adapter, '', array(), $reason );
	}

	public static function notReady( $adapter, $reason ) {
		return new self( self::NOT_READY, $adapter, '', array(), $reason );
	}

	/**
	 * @param string $adapter   Adapter id.
	 * @param string $default   Default language slug. Must be in $languages.
	 * @param array  $languages slug => array( 'locale' => ..., 'name' => ... ). Must not be empty.
	 * @return LangRegistry READY, or NOT_READY when the input is not authoritative.
	 */
	public static function ready( $adapter, $default, array $languages ) {
		if ( ! $languages ) {
			return self::notReady( $adapter, 'empty_list' );
		}
		if ( ! isset( $languages[ $default ] ) ) {
			return self::notReady( $adapter, 'default_not_in_list' );
		}
		return new self( self::READY, $adapter, $default, $languages, '' );
	}

	public function state() {
		return $this->state;
	}

	/** @return bool True only for a live, validated registry (the only authoritative kind). */
	public function isReady() {
		return self::READY === $this->state;
	}

	/** @return bool True for a stored snapshot: readable for routing, never authoritative. */
	public function isSnapshot() {
		return self::SNAPSHOT === $this->state;
	}

	public function adapterId() {
		return $this->adapter;
	}

	public function defaultLang() {
		return $this->default;
	}

	/** @return array slug => array( 'locale' => ..., 'name' => ... ) */
	public function languages() {
		return $this->languages;
	}

	/** @return string[] */
	public function slugs() {
		return array_keys( $this->languages );
	}

	public function has( $slug ) {
		return isset( $this->languages[ $slug ] );
	}

	public function reason() {
		return $this->reason;
	}

	/** @return array|null Snapshot for storage. Only a READY registry can be stored. */
	public function snapshot() {
		if ( ! $this->isReady() ) {
			return null;
		}
		return array(
			'adapter'   => $this->adapter,
			'default'   => $this->default,
			'languages' => $this->languages,
		);
	}

	/**
	 * Re-reads a stored snapshot for a given adapter. The result has state SNAPSHOT (isReady() is false).
	 * Every slug, locale and the default are validated again.
	 *
	 * @param mixed  $stored          Stored value (anything).
	 * @param string $expectedAdapter Id of the adapter that wants to use it.
	 * @return LangRegistry|null SNAPSHOT registry, or null when missing, malformed or from another adapter.
	 */
	public static function fromSnapshot( $stored, $expectedAdapter ) {
		if ( ! is_array( $stored ) || ! isset( $stored['adapter'], $stored['default'], $stored['languages'] ) ) {
			return null;
		}
		if ( $stored['adapter'] !== $expectedAdapter || ! is_array( $stored['languages'] ) || ! is_string( $stored['default'] ) ) {
			return null;
		}
		$clean = array();
		foreach ( $stored['languages'] as $slug => $l ) {
			if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9_-]{2,10}$/', $slug ) || ! is_array( $l ) || ! isset( $l['locale'] ) || ! is_string( $l['locale'] ) ) {
				return null;
			}
			$clean[ $slug ] = array(
				'locale' => $l['locale'],
				'name'   => isset( $l['name'] ) && is_string( $l['name'] ) ? $l['name'] : '',
			);
		}
		$r = self::ready( $expectedAdapter, $stored['default'], $clean );
		if ( ! $r->isReady() ) {
			return null;
		}
		return new self( self::SNAPSHOT, $expectedAdapter, $r->defaultLang(), $r->languages(), 'snapshot' );
	}
}

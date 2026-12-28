<?php
/**
 * Shared handling for language adapters: a stack of the slugs entered with with(), batch reuse of the live registry,
 * the existence check and the fail-closed guard.
 *
 * An adapter whose plugin needs a real language switch (WPML) overrides enter() and leave(). Polylang does not:
 * all its lookups take an explicit language, so the context is only bookkeeping.
 *
 * Principle: a failed or non-authoritative lookup never becomes NONE, ABSENT or "removed".
 * Callers must escape output (url, attribute, html), also LangResult::reason() and LangRegistry::reason().
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

abstract class LangAdapterBase implements LanguageAdapter {

	/** @var string[] */
	private $stack = array();
	/** @var int */
	private $batchDepth = 0;
	/** @var LangRegistry|null */
	private $memo = null;

	/** Hook for adapters that must switch language. Returns an opaque token for leave(). */
	protected function enter( $slug ) {
		return null;
	}

	/** Hook for adapters that must switch language. Must be safe to call once per enter(). */
	protected function leave( $token ) {
	}

	public function with( $slug, $fn ) {
		$token         = $this->enter( $slug );
		$this->stack[] = $slug;
		try {
			return call_user_func( $fn, $slug );
		} finally {
			array_pop( $this->stack );
			$this->leave( $token );
		}
	}

	public function context() {
		return $this->stack ? $this->stack[ count( $this->stack ) - 1 ] : null;
	}

	/**
	 * Runs $fn with the live registry computed once and reused (for a batch of product lookups). The memo is dropped
	 * when the outermost batch ends, also on exceptions.
	 */
	public function batch( $fn ) {
		++$this->batchDepth;
		try {
			return call_user_func( $fn );
		} finally {
			if ( 0 === --$this->batchDepth ) {
				$this->memo = null;
			}
		}
	}

	/** @return LangRegistry The live registry, reused inside batch(). A memo is only kept for a READY registry. */
	protected function liveRegistry() {
		if ( $this->batchDepth > 0 && null !== $this->memo ) {
			return $this->memo;
		}
		$r = $this->registry();
		if ( $this->batchDepth > 0 && $r->isReady() ) {
			$this->memo = $r;
		}
		return $r;
	}

	/**
	 * Existence check that needs no language lookup (design D1.2: call this before postLanguage/group).
	 * Uses a direct, controlled read of WordPress' own posts table so that a failed read (db error) can be told
	 * from a successful read without a row.
	 *
	 * @return LangResult known(post status) = exists and can be indexed | none = confirmed gone (no post row, or a
	 *                    variation whose parent is gone: cannot be indexed, must not block the queue) | failed = the
	 *                    read failed, or the id is invalid.
	 */
	public function productState( $pid ) {
		global $wpdb;
		$pid = (int) $pid;
		if ( $pid <= 0 || ! is_object( $wpdb ) ) {
			return LangResult::failed( 'cannot_check' );
		}
		try {
			$row = $this->postRow( $pid );
			if ( false === $row ) {
				return LangResult::failed( 'db_error' );
			}
			if ( null === $row ) {
				return LangResult::none();
			}
			if ( 'product_variation' === $row->post_type ) {
				$parent = (int) $row->post_parent > 0 ? $this->postRow( (int) $row->post_parent ) : null;
				if ( false === $parent ) {
					return LangResult::failed( 'db_error' );
				}
				if ( null === $parent ) {
					return LangResult::none(); // orphan variation: cannot be indexed
				}
			}
			return LangResult::known( (string) $row->post_status );
		} catch ( \Throwable $e ) {
			return LangResult::failed( 'exception' );
		}
	}

	/** @return object|null|false Row, null = successful read without row, false = failed read. */
	private function postRow( $id ) {
		global $wpdb;
		if ( isset( $wpdb->ready ) && false === $wpdb->ready ) {
			return false; // database not ready (connection problem): never "no row"
		}
		$wpdb->last_error = '';
		// query() first: if the query filter empties the SQL, query() returns false without last_error and get_row( $sql )
		// would read a stale last_result. The result of THIS query is read below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$r = $wpdb->query( $wpdb->prepare( 'SELECT ID, post_type, post_status, post_parent FROM %i WHERE ID = %d', $wpdb->posts, $id ) ); // An empty query (for instance removed by a query filter) makes query() return false: a failure.
		if ( false === $r || '' !== (string) $wpdb->last_error ) {
			return false;
		}
		// wpdb::get_row( null ) returns null (it needs a query string), so the row of THIS query is read from the public
		// last_result property.
		$rows = $wpdb->last_result;
		return ( is_array( $rows ) && isset( $rows[0] ) && is_object( $rows[0] ) ) ? $rows[0] : null;
	}

	/**
	 * Fail-closed language guard (design D5.2). The caller decides the mode with registry(), not with this method;
	 * visibility() only answers per product.
	 *
	 *  - registry ABSENT (no language plugin, WPML, or products not translated): the site is treated as one language,
	 *    no guard: 'show' (1.2 behaviour).
	 *  - registry NOT_READY or SNAPSHOT: 'failed' (hide or abort).
	 *  - registry READY: 'show' only when the product is KNOWN in exactly $slug. KNOWN in another language and NONE
	 *    give 'hide'. FAILED gives 'failed': the caller hides the product or aborts the search, never shows it.
	 *
	 * @return string show | hide | failed
	 */
	public function visibility( $pid, $slug ) {
		$reg = $this->liveRegistry();
		if ( LangRegistry::ABSENT === $reg->state() ) {
			return 'show';
		}
		if ( ! $reg->isReady() ) {
			return 'failed';
		}
		$r = $this->postLanguage( $pid );
		if ( $r->isFailed() ) {
			return 'failed';
		}
		return ( $r->isKnown() && $r->value() === $slug ) ? 'show' : 'hide';
	}

	/** @return bool True only for a confirmed match. Fail-closed: a failed lookup is false. */
	public function isInLanguage( $pid, $slug ) {
		return 'show' === $this->visibility( $pid, $slug );
	}

	/** Default: one isInLanguage() per product (inside one batch, so the registry is read once). Adapters override it with one read. */
	public function inLanguageBatch( array $pids, $slug ) {
		$self = $this;
		return $this->batch(
			function () use ( $pids, $slug, $self ) {
				$out = array();
				foreach ( $pids as $pid ) {
					$out[ (int) $pid ] = $self->isInLanguage( (int) $pid, $slug );
				}
				return $out;
			}
		);
	}

	public function termLanguage( $termId, $taxonomy ) {
		return LangResult::failed( 'not_supported' );
	}

	/**
	 * Query arguments that can never match anything. $callerArgs is kept, but the filters that would otherwise let
	 * results through are replaced: post__in becomes array( 0 ) whatever the caller gave, and a caller 'lang' is removed.
	 */
	protected function unsatisfiable( array $callerArgs = array() ) {
		// Single-post selectors would bypass post__in: removed together with a caller language.
		unset( $callerArgs['lang'], $callerArgs['p'], $callerArgs['page_id'], $callerArgs['name'], $callerArgs['pagename'], $callerArgs['attachment_id'] );
		return array_merge(
			$callerArgs,
			array(
				'post__in' => array( 0 ),
				'include'  => array( 0 ),
			)
		);
	}

	public function queryArgs( $slug, array $callerArgs = array() ) {
		return $this->unsatisfiable( $callerArgs );
	}
}

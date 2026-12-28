<?php
/**
 * The search engine over the database. Extends the pure in-memory reference engine (engine/Index.php) and replaces
 * every access to the full index with targeted lookups. Results are identical to the reference engine.
 *
 *  - postings: loaded per term (LazyPost)
 *  - vocabulary: indexed lookups by key (VocabCache); fuzzy candidates are scanned per length without keeping the
 *    vocabulary in memory; prefix candidates come from an indexed range query
 *  - suffix index: per ending (LazyHoved)
 *  - documents: price, stock, field lengths and ids only for the candidates of the current query
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

/** Per-request cache of vocabulary rows: key => array(cnt, cntl) or null when absent. */
final class VocabCache {
	public $store;
	public $g;
	public $rows = array();

	public function __construct( Store $store, $g ) {
		$this->store = $store;
		$this->g     = $g;
	}

	public function prefetch( array $keys ) {
		$need = array();
		foreach ( $keys as $k ) {
			$k = (string) $k;
			if ( ! array_key_exists( $k, $this->rows ) ) {
				$need[ $k ] = true;
			}
		}
		if ( ! $need ) {
			return;
		}
		$found = $this->store->vocabRows( $this->g, array_keys( $need ) );
		foreach ( $need as $k => $_ ) {
			$k                = (string) $k;
			$this->rows[ $k ] = isset( $found[ $k ] ) ? $found[ $k ] : null;
		}
	}

	public function get( $k ) {
		$k = (string) $k;
		if ( ! array_key_exists( $k, $this->rows ) ) {
			$this->prefetch( array( $k ) );
		}
		return $this->rows[ $k ];
	}

	public function clear() {
		$this->rows = array();
	}
}

/** ArrayAccess view of one counter column of the vocabulary. */
final class VocabView implements \ArrayAccess {
	private $c;
	private $i;

	public function __construct( VocabCache $c, $i ) {
		$this->c = $c;
		$this->i = $i;
	}

	#[\ReturnTypeWillChange]
	public function offsetExists( $k ) {
		$r = $this->c->get( $k );
		return null !== $r && $r[ $this->i ] > 0;
	}

	#[\ReturnTypeWillChange]
	public function offsetGet( $k ) {
		$r = $this->c->get( $k );
		return null === $r ? 0 : $r[ $this->i ];
	}

	#[\ReturnTypeWillChange]
	public function offsetSet( $k, $v ) {
		throw new \LogicException( 'read only' );
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset( $k ) {
		throw new \LogicException( 'read only' );
	}
}

/** Lazily loaded postings: term => array(d => array(field => tf)). */
final class LazyPost implements \ArrayAccess {
	private $store;
	private $g;
	private $cache = array();

	public function __construct( Store $store, $g ) {
		$this->store = $store;
		$this->g     = $g;
	}

	public function load( array $terms ) {
		$need = array();
		foreach ( $terms as $t ) {
			$t = (string) $t;
			if ( ! array_key_exists( $t, $this->cache ) ) {
				if ( '~' === substr( $t, 0, 1 ) ) {
					$this->cache[ $t ] = null;
				} else {
					$need[ $t ] = true;
				}
			}
		}
		if ( ! $need ) {
			return;
		}
		$found = $this->store->loadTerms( $this->g, array_keys( $need ) );
		foreach ( $need as $t => $_ ) {
			$t                 = (string) $t;
			$this->cache[ $t ] = isset( $found[ $t ] ) ? $found[ $t ] : null;
		}
	}

	#[\ReturnTypeWillChange]
	public function offsetExists( $t ) {
		$t = (string) $t;
		if ( ! array_key_exists( $t, $this->cache ) ) {
			$this->load( array( $t ) );
		}
		return null !== $this->cache[ $t ];
	}

	#[\ReturnTypeWillChange]
	public function offsetGet( $t ) {
		$t = (string) $t;
		if ( ! array_key_exists( $t, $this->cache ) ) {
			$this->load( array( $t ) );
		}
		return $this->cache[ $t ];
	}

	#[\ReturnTypeWillChange]
	public function offsetSet( $t, $v ) {
		$this->cache[ (string) $t ] = $v;
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset( $t ) {
		unset( $this->cache[ (string) $t ] );
	}
}

/** Suffix index: ending => list of terms (in first-appearance order). */
final class LazyHoved implements \ArrayAccess {
	private $store;
	private $g;
	private $cache = array();

	public function __construct( Store $store, $g ) {
		$this->store = $store;
		$this->g     = $g;
	}

	private function fetch( $h ) {
		$h = (string) $h;
		if ( ! array_key_exists( $h, $this->cache ) ) {
			$l                 = $this->store->suffixTerms( $this->g, $h );
			$this->cache[ $h ] = $l ? $l : null;
		}
		return $this->cache[ $h ];
	}

	#[\ReturnTypeWillChange]
	public function offsetExists( $h ) {
		return null !== $this->fetch( $h );
	}

	#[\ReturnTypeWillChange]
	public function offsetGet( $h ) {
		return $this->fetch( $h );
	}

	#[\ReturnTypeWillChange]
	public function offsetSet( $h, $v ) {
		throw new \LogicException( 'read only' );
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset( $h ) {
		throw new \LogicException( 'read only' );
	}
}

/** Exact SKU lookup. */
final class LazySku implements \ArrayAccess {
	private $store;
	private $g;
	private $cache = array();

	public function __construct( Store $store, $g ) {
		$this->store = $store;
		$this->g     = $g;
	}

	private function fetch( $k ) {
		$k = (string) $k;
		if ( ! array_key_exists( $k, $this->cache ) ) {
			$this->cache[ $k ] = $this->store->skuDoc( $this->g, $k );
		}
		return $this->cache[ $k ];
	}

	#[\ReturnTypeWillChange]
	public function offsetExists( $k ) {
		return null !== $this->fetch( $k );
	}

	#[\ReturnTypeWillChange]
	public function offsetGet( $k ) {
		return $this->fetch( $k );
	}

	#[\ReturnTypeWillChange]
	public function offsetSet( $k, $v ) {
		throw new \LogicException( 'read only' );
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset( $k ) {
		throw new \LogicException( 'read only' );
	}
}

/** Product ids by document number, loaded on demand (the candidates are preloaded in forbered()). */
final class LazyIds implements \ArrayAccess {
	private $store;
	private $g;
	public $cache = array();

	public function __construct( Store $store, $g ) {
		$this->store = $store;
		$this->g     = $g;
	}

	#[\ReturnTypeWillChange]
	public function offsetExists( $d ) {
		return null !== $this->offsetGet( $d );
	}

	#[\ReturnTypeWillChange]
	public function offsetGet( $d ) {
		$d = (int) $d;
		if ( ! array_key_exists( $d, $this->cache ) ) {
			$r                = $this->store->docsByD( $this->g, array( $d ) );
			$this->cache[ $d ] = isset( $r[ $d ] ) ? (int) $r[ $d ]['pid'] : null;
		}
		return $this->cache[ $d ];
	}

	#[\ReturnTypeWillChange]
	public function offsetSet( $d, $v ) {
		$this->cache[ (int) $d ] = $v;
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset( $d ) {
		unset( $this->cache[ (int) $d ] );
	}
}

class DbIndex extends Index {

	/** Resource limits per query (SECURITY: an unauthenticated visitor can send any text). */
	const MAX_WORDS      = 8;    // words (tokens) used from a query
	const MAX_FUZZY      = 3;    // fuzzy (typo) lookups per query
	const MAX_FUZZY_LEN  = 20;   // no fuzzy lookup for stem keys longer than this
	const FUZZY_BUDGET   = 1.0;  // seconds of fuzzy scanning per query

	/** @var Store */
	public $store;
	/** @var int */
	public $g;
	/** @var VocabCache */
	public $vcache;
	/** @var array Which limits changed the work of this query (for the parity test): words, fuzzy, long, time. */
	public $capHits = array();
	private $fuzzyUsed = 0;
	private $fuzzyEnd = 0.0;
	private $maxLen = null;
	/** @var array Vocabulary of one length, per request: len => array(keys, ords). */
	private $lenCache = array();

	public function __construct( Store $store, $g, $sprog, array $opts = array() ) {
		foreach ( $opts as $k => $v ) {
			$this->$k = $v;
		}
		$this->store     = $store;
		$this->g         = (int) $g;
		$this->sprog     = $sprog;
		$this->cfg       = LanguagePacks::get( $sprog );
		$this->delnogle  = null === $this->DELNOEGLE ? $this->cfg['delnoegle'] : $this->DELNOEGLE;
		$this->STOP      = array_flip( array_merge( $this->cfg['stop'], self::FAELLES_STOP ) );
		$this->PRAEP     = array_flip( $this->cfg['praep'] );
		$this->initV6();
		$this->vcache    = new VocabCache( $store, $this->g );
		$this->vocab     = new VocabView( $this->vcache, 0 );
		$this->raa_loes  = new VocabView( $this->vcache, 1 );
		$this->post      = new LazyPost( $store, $this->g );
		$this->hoved     = new LazyHoved( $store, $this->g );
		$this->sku       = new LazySku( $store, $this->g );
		$this->ids       = new LazyIds( $store, $this->g );
		$this->splitCache = array();
		$this->tidligStop = true;
		$gen             = $store->gen( $this->g );
		$this->N         = $gen ? (int) $gen['n_docs'] : 0;
		$this->avg       = array();
		foreach ( array_keys( self::FELTER ) as $i => $f ) {
			$this->flen[ $f ] = array();
			$this->avg[ $f ]  = $gen ? ( (float) $gen[ 's' . $i ] ) / max( 1, $this->N ) : 0.0;
		}
	}

	/** Number of known documents for scoring is the generation's N. */
	public function refreshStats() {
		$gen     = $this->store->gen( $this->g, true );
		$this->N = (int) $gen['n_docs'];
		foreach ( array_keys( self::FELTER ) as $i => $f ) {
			$this->avg[ $f ] = ( (float) $gen[ 's' . $i ] ) / max( 1, $this->N );
		}
	}

	// ------------------------------------------------------------ vocabulary based compound splitting

	public function kendt( $del ) {
		if ( $this->len( $del ) < 3 ) {
			return false;
		}
		$r = $this->vcache->get( $del );
		return null !== $r && ( $r[0] + $r[1] ) > 0;
	}

	/** Candidate keys opdel() will look up for the word $w. */
	public function splitKeys( $w ) {
		$w = (string) $w;
		$n = $this->len( $w );
		if ( $n < 6 || Text::harTal( $w ) ) {
			return array();
		}
		$keys = array();
		for ( $i = 3; $i < $n - 2; $i++ ) {
			$keys[ $this->sub( $w, $i ) ] = true;
			$venstre                      = $this->sub( $w, 0, $i );
			$keys[ $venstre ]             = true;
			$lv                           = $i;
			foreach ( $this->cfg['fuge'] as $s ) {
				$ls = strlen( $s );
				if ( substr( $venstre, -$ls ) === $s && $lv > $ls + 2 ) {
					$keys[ substr( $venstre, 0, -$ls ) ] = true;
				}
			}
		}
		return array_keys( $keys );
	}

	public function prefetchSplit( array $words ) {
		$all = array();
		foreach ( $words as $w ) {
			foreach ( $this->splitKeys( $w ) as $k ) {
				$all[ $k ] = true;
			}
		}
		$this->vcache->prefetch( array_keys( $all ) );
	}

	public function opdel( $w ) {
		$w = (string) $w;
		if ( ! array_key_exists( $w, $this->splitCache ) ) {
			$this->prefetchSplit( array( $w ) );
		}
		return parent::opdel( $w );
	}

	// ------------------------------------------------------------ query

	public function fortolk( $q ) {
		$res  = parent::fortolk( $q );
		$toks = $res[0];
		if ( count( $toks ) > self::MAX_WORDS ) {
			$toks               = array_slice( $toks, 0, self::MAX_WORDS );
			$res[0]             = $toks;
			$this->_hoved       = min( $this->_hoved, self::MAX_WORDS - 1 );
			$this->capHits['words'] = true;
		}
		$keys = array();
		foreach ( $toks as $i => $t ) {
			$keys[] = $this->nogle( $t );
			if ( isset( $toks[ $i + 1 ] ) ) {
				$keys[] = $this->nogle( $t . $toks[ $i + 1 ] );
			}
		}
		$this->post->load( $keys );
		$this->prefetchSplit( $keys );
		return $res;
	}

	/**
	 * Top 3 fuzzy candidates as in Fuzz::extract, but streamed over the stored vocabulary one length at a time.
	 * Candidates are ordered by score (desc) and first-appearance order (asc), exactly like the reference.
	 */
	protected function fuzzyKandidater( $w, $lw ) {
		if ( $lw > self::MAX_FUZZY_LEN ) {
			$this->capHits['long'] = true;
			return array();
		}
		if ( $this->fuzzyUsed >= self::MAX_FUZZY ) {
			$this->capHits['fuzzy'] = true;
			return array();
		}
		if ( 0 === $this->fuzzyUsed ) {
			$this->fuzzyEnd = microtime( true ) + self::FUZZY_BUDGET;
		} elseif ( microtime( true ) > $this->fuzzyEnd ) {
			$this->capHits['time'] = true;
			return array();
		}
		++$this->fuzzyUsed;
		$cutoff = $lw >= 5 ? 80 : 86;
		$wc     = count_chars( $w, 1 );
		$best   = array();
		if ( null === $this->maxLen ) {
			$this->maxLen = $this->store->vocabMaxLen( $this->g );
		}
		$n = 0;
		for ( $lc = 3; $lc <= $this->maxLen; $lc++ ) {
			$m  = $lw + $lc;
			$dl = $lw > $lc ? $lw - $lc : $lc - $lw;
			if ( ( 1 - $dl / $m ) * 100 < $cutoff ) {
				continue;
			}
			if ( ! isset( $this->lenCache[ $lc ] ) ) {
				$keys = array();
				$ords = array();
				foreach ( $this->store->vocabByLen( $this->g, $lc ) as $r ) {
					$keys[] = (string) $r['k'];
					$ords[] = (int) $r['ord'];
				}
				$this->lenCache[ $lc ] = array( $keys, $ords );
			}
			list( $keys, $ords ) = $this->lenCache[ $lc ];
			foreach ( $keys as $i => $c ) {
				if ( 0 === ( ++$n & 255 ) && microtime( true ) > $this->fuzzyEnd ) {
					$this->capHits['time'] = true;
					break 2;
				}
				// Upper bound from the character multiset overlap (lcs <= overlap) skips most words cheaply.
				$ov = 0;
				foreach ( count_chars( $c, 1 ) as $ch => $cn ) {
					if ( isset( $wc[ $ch ] ) ) {
						$ov += $cn < $wc[ $ch ] ? $cn : $wc[ $ch ];
					}
				}
				$floor = $cutoff;
				if ( count( $best ) >= 3 ) {
					$floor = max( $floor, $best[2][1] );
				}
				if ( ( 1 - ( $m - 2 * $ov ) / $m ) * 100 < $floor ) {
					continue;
				}
				$d = $m - 2 * ( $this->UNICODE ? Fuzz::lcsU( $w, $c ) : Fuzz::lcs( $w, $c ) );
				$s = ( 1 - $d / $m ) * 100;
				if ( $s < $cutoff ) {
					continue;
				}
				$best[] = array( $c, $s, $ords[ $i ] );
				usort(
					$best,
					function ( $x, $y ) {
						if ( $x[1] != $y[1] ) {
							return $x[1] > $y[1] ? -1 : 1;
						}
						return $x[2] <=> $y[2];
					}
				);
				$best = array_slice( $best, 0, 3 );
			}
		}
		return $best;
	}

	protected function praefiksKandidater( $w, $lw ) {
		return array_map( 'strval', $this->store->vocabPrefix( $this->g, $w, 3 ) );
	}

	/**
	 * Products the engine's own "SKU first" rule (engine/Index.php soeg()) finds for this query: the whole query or one
	 * of its tokens, normalised the same way, with at least 4 characters including a digit. Mirrors the engine's
	 * candidate list, without scoring anything.
	 *
	 * @return int[] Product ids.
	 */
	public function skuPids( $q ) {
		list( $toks ) = $this->fortolk( $q );
		$norm         = function ( $t ) {
			return preg_replace( '/[^0-9a-z]/', '', $this->UNICODE ? Text::ascii( $t, true ) : $t );
		};
		$cand = array( preg_replace( '/[^0-9a-z]/', '', $this->UNICODE ? Text::ascii( $q, true ) : Text::lower( $q ) ) );
		foreach ( $toks as $t ) {
			$cand[] = $norm( $t );
		}
		$ds = array();
		foreach ( $cand as $t ) {
			if ( strlen( $t ) >= 4 && Text::harTal( $t ) && isset( $this->sku[ $t ] ) ) {
				$ds[ (int) $this->sku[ $t ] ] = true;
			}
		}
		if ( ! $ds ) {
			return array();
		}
		$out = array();
		foreach ( $this->store->docsByD( $this->g, array_keys( $ds ) ) as $r ) {
			$out[] = (int) $r['pid'];
		}
		return $out;
	}

	/** Number of products that hold this (normalised) GTIN. */
	public function gtinCount( $gtin ) {
		return $this->store->gtinCount( $this->g, $gtin );
	}

	/**
	 * Next batch of products that hold this (normalised) GTIN, in ascending document number.
	 *
	 * @param string $gtin  GTIN.
	 * @param int    $after Document number to continue after (0 = from the start).
	 * @param int    $n     Batch size.
	 * @return array products (d => product id, only documents that still exist), cursor (last d read, 0 when none), has_more
	 */
	public function gtinBatch( $gtin, $after, $n ) {
		$ds = $this->store->gtinDocsAfter( $this->g, $gtin, $after, $n );
		if ( ! $ds ) {
			return array(
				'products' => array(),
				'cursor'   => 0,
				'has_more' => false,
			);
		}
		$docs = $this->store->docsByD( $this->g, $ds );
		$out  = array();
		foreach ( $ds as $d ) {
			if ( isset( $docs[ $d ] ) ) {
				$out[ $d ] = (int) $docs[ $d ]['pid'];
			}
		}
		return array(
			'products' => $out,
			'cursor'   => max( $ds ),
			'has_more' => count( $ds ) === (int) $n,
		);
	}

	/** Load document data (price, stock, field lengths, id) for the candidates. */
	protected function forbered( array $varer ) {
		$i = array_keys( self::FELTER );
		// In slices, so the database rows of a very frequent term never sit in memory all at once.
		foreach ( array_chunk( $varer, 1500 ) as $part ) {
			$rows = $this->store->docsByD( $this->g, $part );
			foreach ( $rows as $d => $r ) {
				$this->pris[ $d ]       = null === $r['price'] ? null : (float) $r['price'];
				$this->lager[ $d ]      = (bool) (int) $r['stock'];
				$this->ids->cache[ $d ] = (int) $r['pid'];
				foreach ( $i as $n => $f ) {
					$this->flen[ $f ][ $d ] = (int) $r[ 'f' . $n ];
				}
			}
			unset( $rows );
		}
	}
}

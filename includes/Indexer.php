<?php
/**
 * Writes documents into one generation: computes the terms of an item with the generation's frozen vocabulary and
 * updates postings, raw word counts, statistics, SKU map and suffix index incrementally.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Indexer {

	/** Tokens longer than this many bytes are ignored (database key length). The test catalogs have none above 47. */
	const MAX_TOKEN = 64;

	/** @var Store */
	public $store;
	/** @var int */
	public $g;
	/** @var string */
	public $lang;
	/** @var DbIndex Bound to the generation: provides stemming, stop words and splitting with the frozen vocabulary. */
	public $ix;

	public function __construct( Store $store, $g, $lang ) {
		$this->store = $store;
		$this->g     = (int) $g;
		$this->lang  = $lang;
		$this->ix    = new DbIndex( $store, $g, $lang );
	}

	/** Tokens of a text without stop words and over-long tokens. */
	private function words( $text ) {
		$out = array();
		foreach ( Text::tokens( $text, $this->ix->UNICODE ) as $t ) {
			if ( ! $this->ix->stop( $t ) && strlen( $t ) <= self::MAX_TOKEN ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/** Raw words of the strong text fields (name, categories, tags, attributes) with counts, in order of appearance. */
	public function rawWords( array $item ) {
		$raw  = array();
		$text = $item['navn'] . ' ' . implode( ' ', $item['kategorier'] ) . ' ' . implode( ' ', $item['tags'] ) . ' ' . implode( ' ', $item['attributter'] );
		foreach ( $this->words( $text ) as $t ) {
			$raw[ $t ] = isset( $raw[ $t ] ) ? $raw[ $t ] + 1 : 1;
		}
		return $raw;
	}

	/** Text of the six fields. */
	private function fieldTexts( array $item ) {
		return array(
			'navn' => $item['navn'],
			'kat'  => implode( ' ', $item['kategorier'] ),
			'attr' => implode( ' ', array_merge( $item['tags'], $item['attributter'] ) ),
			'sku'  => implode( ' ', $item['skus'] ),
			'kort' => $item['kort'],
			'besk' => $item['besk'],
		);
	}

	/** Warm the vocabulary cache for a batch of items. */
	public function prefetch( array $items ) {
		$keys = array();
		foreach ( $items as $item ) {
			foreach ( $this->fieldTexts( $item ) as $text ) {
				foreach ( $this->words( $text ) as $t ) {
					$keys[ $this->ix->nogle( $t ) ] = true;
				}
			}
		}
		$this->ix->prefetchSplit( array_keys( $keys ) );
	}

	/**
	 * Terms of an item.
	 *
	 * @return array post => term => field => tf (insertion ordered), flen => field => n, raw => word => count
	 */
	public function compute( array $item ) {
		$post = array();
		$flen = array();
		foreach ( $this->fieldTexts( $item ) as $f => $text ) {
			$n = 0;
			foreach ( $this->words( $text ) as $t ) {
				++$n;
				foreach ( $this->ix->udvid( $this->ix->nogle( $t ) ) as $term ) {
					$term = (string) $term;
					if ( isset( $post[ $term ][ $f ] ) ) {
						++$post[ $term ][ $f ];
					} else {
						$post[ $term ][ $f ] = 1;
					}
				}
			}
			$flen[ $f ] = max( 1, $n );
		}
		return array(
			'post' => $post,
			'flen' => $flen,
			'raw'  => $this->rawWords( $item ),
		);
	}

	/** Normalised SKUs of an item (key of the exact SKU lookup). */
	public static function skuKeys( array $item, $lang = null ) {
		$out = array();
		$uni = null !== $lang && LanguagePacks::uni( $lang );
		foreach ( $item['skus'] as $s ) {
			$k = preg_replace( '/[^0-9a-z]/', '', $uni ? Text::ascii( $s, true ) : Text::lower( $s ) );
			if ( '' !== $k && strlen( $k ) <= 100 ) {
				$out[ $k ] = true;
			}
		}
		return array_keys( $out );
	}

	/** GTINs of an item (already normalised by Item::normalize). @return string[] */
	public static function gtinKeys( array $item ) {
		return isset( $item['gtins'] ) ? array_map( 'strval', $item['gtins'] ) : array();
	}

	/** Suffix index rows (ending, ord, term) of one term, computed with the frozen vocabulary. */
	public function suffixRows( $term, $ord ) {
		$term = (string) $term;
		$len  = $this->ix->len( $term );
		$rows = array();
		if ( $len < 6 || Text::harTal( $term ) ) {
			return $rows;
		}
		for ( $i = 2; $i < $len - 2; $i++ ) {
			$h  = $this->ix->sub( $term, $i );
			$lh = $len - $i;
			if ( $lh >= $this->ix->EFTERMIN || ( $lh >= 3 && $this->ix->kendt( $this->ix->sub( $term, 0, $i ) ) ) ) {
				$rows[] = array( $h, $ord, $term );
			}
		}
		return $rows;
	}

	/** Prefix keys suffixRows() will look up for the terms. */
	public function suffixKeys( array $terms ) {
		$keys = array();
		foreach ( $terms as $t ) {
			$len = $this->ix->len( $t );
			if ( $len < 6 || Text::harTal( $t ) ) {
				continue;
			}
			for ( $i = 2; $i < $len - 2; $i++ ) {
				if ( $len - $i < $this->ix->EFTERMIN && $len - $i >= 3 ) {
					$keys[ $this->ix->sub( $t, 0, $i ) ] = true;
				}
			}
		}
		return array_keys( $keys );
	}

	// ------------------------------------------------------------------ incremental changes

	/**
	 * Insert or update one product.
	 *
	 * @param array $item Item (any shape; normalised here).
	 * @return array noop (bool), vocab (bool: a raw word appeared or disappeared), d (int)
	 */
	public function upsert( array $item ) {
		$item = Item::normalize( $item );
		$s    = $this->store;
		$g    = $this->g;
		$doc  = $s->docByPid( $g, $item['id'] );
		$old  = null;
		$d    = null;
		if ( $doc ) {
			$d   = (int) $doc['d'];
			$old = $s->getItem( $g, $d );
		}
		if ( $old && $old == $item ) { // phpcs:ignore Universal.Operators.StrictComparisons
			return array(
				'noop'  => true,
				'vocab' => false,
				'd'     => $d,
			);
		}
		$s->begin();
		try {
			$res = $this->write( $item, $old, $d );
			$s->commit();
		} catch ( \Throwable $e ) {
			$s->rollback();
			throw $e;
		}
		return $res;
	}

	/** Remove a product. @return array as upsert() */
	public function delete( $pid ) {
		$s   = $this->store;
		$doc = $s->docByPid( $this->g, $pid );
		if ( ! $doc ) {
			return array(
				'noop'  => true,
				'vocab' => false,
				'd'     => null,
			);
		}
		$d   = (int) $doc['d'];
		$old = $s->getItem( $this->g, $d );
		$s->begin();
		try {
			$res = $this->write( null, $old, $d );
			$s->commit();
		} catch ( \Throwable $e ) {
			$s->rollback();
			throw $e;
		}
		return $res;
	}

	/** Core of upsert/delete inside a transaction. $item null = delete. */
	private function write( $item, $old, $d ) {
		$s    = $this->store;
		$g    = $this->g;
		$vocab = false;

		// Price/stock only: no postings change.
		if ( $item && $old && Item::textKey( $item ) === Item::textKey( $old ) ) {
			$doc  = $s->docByPid( $g, $item['id'] );
			$rows = array( array( $d, $item['id'], $item['pris'], $item['lager'] ? 1 : 0, array( (int) $doc['f0'], (int) $doc['f1'], (int) $doc['f2'], (int) $doc['f3'], (int) $doc['f4'], (int) $doc['f5'] ) ) );
			$s->putDocs( $g, $rows );
			$s->putItem( $g, $d, $item );
			return array(
				'noop'  => false,
				'vocab' => false,
				'd'     => $d,
			);
		}

		$batch = array();
		if ( $item ) {
			$batch[] = $item;
		}
		if ( $old ) {
			$batch[] = $old;
		}
		$this->prefetch( $batch );
		$new = $item ? $this->compute( $item ) : null;
		$prv = $old ? $this->compute( $old ) : null;

		$gen = $s->gen( $g, true );

		// Postings diff.
		$changes = array();
		$terms   = array();
		if ( $prv ) {
			foreach ( $prv['post'] as $t => $fl ) {
				$terms[ $t ] = true;
			}
		}
		if ( $new ) {
			foreach ( $new['post'] as $t => $fl ) {
				$terms[ $t ] = true;
			}
		}
		$delta = 0;
		foreach ( $terms as $t => $_ ) {
			$t = (string) $t;
			$o = $prv && isset( $prv['post'][ $t ] ) ? $prv['post'][ $t ] : null;
			$n = $new && isset( $new['post'][ $t ] ) ? $new['post'][ $t ] : null;
			if ( $o === $n || ( null !== $o && null !== $n && $o == $n ) ) {
				continue;
			}
			$changes[ $t ] = $n;
			$delta        += ( null !== $n ? 1 : 0 ) - ( null !== $o ? 1 : 0 );
		}
		if ( null === $d ) {
			$d = (int) $gen['next_d'];
			$s->incGen( $g, array( 'next_d' => 1 ) );
		}
		$chunk = intdiv( $d, Postings::CHUNK );

		if ( $changes ) {
			$names    = array_map( 'strval', array_keys( $changes ) );
			$existing = $s->termsExisting( $g, $names );
			$rows     = $s->chunkRows( $g, $names, $chunk );
			$nextOrd  = (int) $s->gen( $g, true )['next_term'];
			$newTerms = array();
			foreach ( $changes as $t => $n ) {
				$t = (string) $t;
				if ( isset( $rows[ $t ] ) ) {
					$entries = Postings::decode( $rows[ $t ][0], $chunk );
					$ord     = null;
				} else {
					$entries = array();
					$ord     = null;
				}
				if ( null === $n ) {
					unset( $entries[ $d ] );
				} else {
					$entries[ $d ] = $n;
					ksort( $entries );
				}
				if ( isset( $rows[ $t ] ) ) {
					$ordRow = $rows[ $t ][2];
				} elseif ( isset( $existing[ $t ] ) ) {
					$ordRow = (int) $s->minTermOrd( $g, $t );
				} else {
					$ordRow           = $nextOrd++;
					$newTerms[ $t ] = $ordRow;
				}
				$s->replaceChunk( $g, $t, $chunk, $ordRow, count( $entries ), Postings::encode( $entries, $chunk ) );
			}
			$s->setGen( $g, array( 'next_term' => $nextOrd ) );
			// Terms that lost their last posting: drop their suffix rows.
			$gone = array();
			foreach ( $changes as $t => $n ) {
				if ( null === $n && isset( $existing[ (string) $t ] ) ) {
					$gone[] = (string) $t;
				}
			}
			if ( $gone ) {
				$still = $s->termsExisting( $g, $gone );
				$gone  = array_values( array_diff( $gone, array_keys( $still ) ) );
				if ( $gone ) {
					$s->deleteSuffixOf( $g, $gone );
				}
			}
			if ( $newTerms ) {
				$this->ix->vcache->prefetch( $this->suffixKeys( array_keys( $newTerms ) ) );
				$srows = array();
				foreach ( $newTerms as $t => $ord ) {
					foreach ( $this->suffixRows( $t, $ord ) as $r ) {
						$srows[] = $r;
					}
				}
				$s->addSuffix( $g, $srows );
			}
		}

		// Raw words (rebuild trigger) and statistics.
		$deltas = array();
		if ( $new ) {
			foreach ( $new['raw'] as $w => $c ) {
				$deltas[ (string) $w ] = $c;
			}
		}
		if ( $prv ) {
			foreach ( $prv['raw'] as $w => $c ) {
				$w            = (string) $w;
				$deltas[ $w ] = ( isset( $deltas[ $w ] ) ? $deltas[ $w ] : 0 ) - $c;
			}
		}
		$tr    = $s->bumpWords( $g, $deltas );
		$vocab = (bool) ( $tr['up'] || $tr['down'] );

		$inc = array( 'postings' => $delta );
		$cols = array( 'navn' => 0, 'kat' => 1, 'attr' => 2, 'sku' => 3, 'kort' => 4, 'besk' => 5 );
		foreach ( $cols as $f => $i ) {
			$inc[ 's' . $i ] = ( $new ? $new['flen'][ $f ] : 0 ) - ( $prv ? $prv['flen'][ $f ] : 0 );
		}
		if ( $new && ! $prv ) {
			$inc['n_docs'] = 1;
		} elseif ( ! $new && $prv ) {
			$inc['n_docs'] = -1;
		}
		$s->incGen( $g, $inc );

		// Document, snapshot and SKU rows.
		if ( $new ) {
			$fl = array();
			foreach ( $cols as $f => $i ) {
				$fl[] = $new['flen'][ $f ];
			}
			$s->putDocs( $g, array( array( $d, $item['id'], $item['pris'], $item['lager'] ? 1 : 0, $fl ) ) );
			$s->putItem( $g, $d, $item );
			$s->deleteSkusOfDoc( $g, $d );
			$pairs = array();
			foreach ( self::skuKeys( $item, $this->lang ) as $k ) {
				$pairs[ $k ] = $d;
			}
			if ( $pairs ) {
				$s->putSkus( $g, $pairs );
			}
			$s->deleteGtinsOfDoc( $g, $d );
			$gp = array();
			foreach ( self::gtinKeys( $item ) as $k ) {
				$gp[] = array( $k, $d );
			}
			if ( $gp ) {
				$s->putGtins( $g, $gp );
			}
		} else {
			$s->deleteDoc( $g, $d );
		}
		$this->ix->splitCache = array();
		$this->ix->vcache->clear();
		return array(
			'noop'  => false,
			'vocab' => $vocab,
			'd'     => $d,
		);
	}
}

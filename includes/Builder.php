<?php
/**
 * Resumable two-pass rebuild of a generation.
 *
 * Phases (persisted in the generation row, every step is one committed transaction):
 *   items   pass 1: read products, store snapshots, count raw strong words
 *   vocab   freeze the vocabulary (stem keys with first-appearance order, loose keys)
 *   post    pass 2: postings, field lengths and SKU map from the snapshots
 *   suffix  suffix index for compound words
 *   catchup apply versioned changes made since the rebuild started
 *   ready   complete; the scheduler switches generations
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

interface ItemSource {
	/**
	 * Next items after a cursor.
	 *
	 * @param string $cursor Opaque cursor ('' = start).
	 * @param int    $limit  Max items.
	 * @return array array(items => list of item arrays, cursor => string, done => bool)
	 */
	public function next( $cursor, $limit );

	/**
	 * Current state of one product (null when it must not be indexed).
	 *
	 * @param int $pid Product id.
	 * @return array|null
	 */
	public function load( $pid );

	/** Rough number of products (for progress display). */
	public function count();
}

/** Item source over a plain array (tests and CLI import). */
final class ArrayItemSource implements ItemSource {
	private $items;
	private $byId = array();

	public function __construct( array $items ) {
		$this->items = array_values( $items );
		foreach ( $this->items as $it ) {
			$this->byId[ (int) $it['id'] ] = $it;
		}
	}

	public function next( $cursor, $limit ) {
		$i   = (int) $cursor;
		$out = array_slice( $this->items, $i, $limit );
		$i  += count( $out );
		return array(
			'items'  => $out,
			'cursor' => (string) $i,
			'done'   => $i >= count( $this->items ),
		);
	}

	public function load( $pid ) {
		return isset( $this->byId[ $pid ] ) ? $this->byId[ $pid ] : null;
	}

	public function count() {
		return count( $this->items );
	}
}

final class Builder {

	/** @var Store */
	private $store;
	/** @var ItemSource */
	private $source;
	/** @var int */
	private $g;
	/** @var Indexer */
	private $ix;
	/** @var string */
	private $lang;
	/** True when a raw word appeared/disappeared during catch-up (next rebuild needed). */
	public $vocabChanged = false;
	/** Batches committed by this object (progress made). */
	public $batches = 0;
	/** Id of the last product read in pass 1 (shown in the diagnostics). */
	public $lastPid = 0;
	/** @var string Slot of the generation (gen.site_lang): its progress is reported under this slot only (D4.7). */
	private $slot = '';

	public function __construct( Store $store, ItemSource $source, $g ) {
		$this->store  = $store;
		$this->source = $source;
		$this->g      = (int) $g;
		$gen          = $store->gen( $this->g, true );
		$this->lang   = $gen['lang'];
		$this->slot   = isset( $gen['site_lang'] ) ? (string) $gen['site_lang'] : '';
		$this->ix     = new Indexer( $store, $this->g, $this->lang );
	}

	public function phase() {
		$gen = $this->store->gen( $this->g, true );
		return $gen['phase'];
	}

	/**
	 * Work until the deadline. Returns the phase reached ('ready' when complete).
	 *
	 * @param float $deadline microtime(true) after which no new batch is started.
	 */
	public function step( $deadline ) {
		$g0 = $this->store->gen( $this->g, true );
		if ( ! $g0 || 'building' !== $g0['status'] ) {
			throw new \RuntimeException( 'NordicSearch: a generation that is not being built is never built on' );
		}
		do {
			$phase = $this->phase();
			switch ( $phase ) {
				case 'items':
					$this->stepItems();
					break;
				case 'vocab':
					$this->stepVocab();
					break;
				case 'post':
					$r = $this->stepPost();
					if ( $r ) {
						return $r;
					}
					break;
				case 'suffix':
					$this->stepSuffix();
					break;
				case 'catchup':
					$this->stepCatchup();
					break;
				default:
					return $phase;
			}
			$gen   = $this->store->gen( $this->g, true );
			$phase = $gen['phase'];
			++$this->batches;
			// Progress after every batch: where a killed rebuild resumes, and proof that the job is alive.
			Diagnostics::beat( $this->g, $phase, (string) $gen['cur'], $this->lastPid, $this->slot );
			Memory::relax(); // Between batches: WordPress' in-memory cache must not grow with the catalog.
		} while ( 'ready' !== $phase && microtime( true ) < $deadline );
		return $phase;
	}

	private function stepItems() {
		$s   = $this->store;
		$g   = $this->g;
		$gen = $s->gen( $g, true );
		$res = $this->source->next( $gen['cur'], 25 );
		$s->begin();
		try {
			$deltas = array();
			$docs   = array();
			$next   = (int) $gen['next_d'];
			foreach ( $res['items'] as $raw ) {
				$item = Item::normalize( $raw );
				$this->lastPid = (int) $item['id'];
				$d    = $next++;
				$s->putItem( $g, $d, $item );
				$docs[] = array( $d, $item['id'], $item['pris'], $item['lager'] ? 1 : 0, array( 1, 1, 1, 1, 1, 1 ) );
				foreach ( $this->ix->rawWords( $item ) as $w => $c ) {
					$w            = (string) $w;
					$deltas[ $w ] = ( isset( $deltas[ $w ] ) ? $deltas[ $w ] : 0 ) + $c;
				}
			}
			if ( $docs ) {
				$s->putDocs( $g, $docs );
			}
			$s->bumpWords( $g, $deltas );
			$set = array(
				'next_d' => $next,
				'cur'    => (string) $res['cursor'],
			);
			if ( $res['done'] ) {
				$set['phase'] = 'vocab';
				$set['cur']   = '0';
			}
			$s->setGen( $g, $set );
			$s->commit();
		} catch ( \Throwable $e ) {
			$s->rollback();
			throw $e;
		}
	}

	private function stepVocab() {
		$s    = $this->store;
		$g    = $this->g;
		$gen  = $s->gen( $g, true );
		$rows = $s->wordsAfter( $g, (int) $gen['cur'], 2000 );
		$s->begin();
		try {
			$stem  = array();
			$loose = array();
			$last  = (int) $gen['cur'];
			foreach ( $rows as $r ) {
				$w     = (string) $r['word'];
				$n     = (int) $r['cnt'];
				$k     = Text::nogle( $w, $this->lang );
				$last  = (int) $r['ord'];
				if ( isset( $stem[ $k ] ) ) {
					$stem[ $k ][0] += $n;
				} else {
					$stem[ $k ] = array( $n, $last );
				}
				$kl            = Text::loes( $w, $this->lang, LanguagePacks::uni( $this->lang ) );
				$loose[ $kl ] = ( isset( $loose[ $kl ] ) ? $loose[ $kl ] : 0 ) + $n;
			}
			if ( $rows ) {
				$s->vocabAdd( $g, $stem, $loose );
			}
			$set = array( 'cur' => (string) $last );
			if ( count( $rows ) < 2000 ) {
				$set['phase'] = 'post';
				$set['cur']   = '-1';
			}
			$s->setGen( $g, $set );
			$s->commit();
		} catch ( \Throwable $e ) {
			$s->rollback();
			throw $e;
		}
		Text::flushCache();
	}

	/** @return string|null failure phase string */
	private function stepPost() {
		$s     = $this->store;
		$g     = $this->g;
		$gen   = $s->gen( $g, true );
		$items = $s->itemsAfter( $g, (int) $gen['cur'], 40 );
		$s->begin();
		try {
			$this->ix->prefetch( $items );
			$acc     = array();   // term => chunk => d => fields
			$ords    = array();   // term => ord
			$docs    = array();
			$pairs   = array();
			$gpairs  = array();
			$entries = 0;
			$next    = (int) $gen['next_term'];
			$last    = (int) $gen['cur'];
			foreach ( $items as $d => $item ) {
				$c = $this->ix->compute( $item );
				foreach ( $c['post'] as $term => $fl ) {
					$term = (string) $term;
					if ( ! isset( $ords[ $term ] ) ) {
						$ords[ $term ] = $next++;
					}
					$acc[ $term ][ intdiv( $d, Postings::CHUNK ) ][ $d ] = $fl;
					++$entries;
				}
				$docs[] = array( $d, $item['id'], $item['pris'], $item['lager'] ? 1 : 0, array_values( $c['flen'] ) );
				foreach ( Indexer::skuKeys( $item, $this->lang ) as $k ) {
					$pairs[ $k ] = $d;
				}
				foreach ( Indexer::gtinKeys( $item ) as $k ) {
					$gpairs[] = array( $k, $d );
				}
				$last = $d;
			}
			$rows = array();
			foreach ( $acc as $term => $chunks ) {
				foreach ( $chunks as $chunk => $ents ) {
					$rows[] = array( (string) $term, $chunk, $ords[ $term ], count( $ents ), Postings::encode( $ents, $chunk ) );
				}
			}
			if ( $rows ) {
				$s->appendChunks( $g, $rows );
			}
			if ( $docs ) {
				$s->putDocs( $g, $docs );
			}
			if ( $pairs ) {
				$s->putSkus( $g, $pairs );
			}
			if ( $gpairs ) {
				$s->putGtins( $g, $gpairs );
			}
			$set = array(
				'cur'       => (string) $last,
				'next_term' => $next,
			);
			$s->setGen( $g, $set );
			$s->incGen( $g, array( 'postings' => $entries ) );
			if ( count( $items ) < 40 ) {
				$sum = $s->docTotals( $g );
				$sum = $sum[0];
				$s->setGen(
					$g,
					array(
						'n_docs' => (int) $sum['n'],
						's0'     => (int) $sum['s0'],
						's1'     => (int) $sum['s1'],
						's2'     => (int) $sum['s2'],
						's3'     => (int) $sum['s3'],
						's4'     => (int) $sum['s4'],
						's5'     => (int) $sum['s5'],
						'phase'  => 'suffix',
						'cur'    => '',
					)
				);
			}
			$s->commit();
		} catch ( \Throwable $e ) {
			$s->rollback();
			throw $e;
		}
		$this->ix->ix->splitCache = array();
		$this->ix->ix->vcache->clear();
		Text::flushCache();
		return null;
	}

	private function stepSuffix() {
		$s    = $this->store;
		$g    = $this->g;
		$gen  = $s->gen( $g, true );
		$rows = $s->termsAfter( $g, (string) $gen['cur'], 1500 );
		$s->begin();
		try {
			$terms = array();
			foreach ( $rows as $r ) {
				$terms[] = (string) $r['term'];
			}
			$this->ix->ix->vcache->prefetch( $this->ix->suffixKeys( $terms ) );
			$out = array();
			foreach ( $rows as $r ) {
				foreach ( $this->ix->suffixRows( (string) $r['term'], (int) $r['ord'] ) as $x ) {
					$out[] = $x;
				}
			}
			if ( $out ) {
				$s->addSuffix( $g, $out );
			}
			$set = array();
			if ( count( $rows ) < 1500 ) {
				$set['phase'] = 'catchup';
				$set['cur']   = '';
			} else {
				$set['cur'] = (string) $terms[ count( $terms ) - 1 ];
			}
			$s->setGen( $g, $set );
			$s->commit();
		} catch ( \Throwable $e ) {
			$s->rollback();
			throw $e;
		}
		$this->ix->ix->vcache->clear();
	}

	/** Apply versioned changes made after the rebuild started. Moves to 'ready' when none are left. */
	private function stepCatchup() {
		$gen  = $this->store->gen( $this->g, true );
		$done = Changes::apply( $this->store, $this->g, $this->lang, $this->source, 100, (int) $gen['applied_ver'], $this->vocabChanged );
		if ( $done ) {
			$this->store->setGen( $this->g, array( 'phase' => 'ready' ) );
		}
	}
}

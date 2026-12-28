<?php
/**
 * Thin data access layer over the plugin tables. Every query is one $wpdb->prepare() call: table and column names go through %i,
 * values through %d, %s and %f. Binary payloads are sent as a hex string and decoded with UNHEX(), so no charset conversion can touch them.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 * phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- lists of placeholders are generated with array_fill, one group per row or id
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

class Store {

	/** @var array Generation rows cached for the request. */
	private $gens = array();

	public function t( $name ) {
		return Schema::t( $name );
	}

	/**
	 * Result helpers. Every statement in this class is written out as one literal $wpdb->prepare() call at the place where it is used
	 * (table and column names through %i, values through %d, %s and %f); these only look at what came back.
	 *
	 * @param int|bool $r Result of $wpdb->query().
	 * @return int|bool
	 */
	private function ok( $r ) {
		global $wpdb;
		if ( false === $r ) {
			throw new \RuntimeException( 'NordicSearch database error: ' . esc_html( $wpdb->last_error ) );
		}
		return $r;
	}

	/**
	 * @param array[]|null $r Result of $wpdb->get_results( ..., ARRAY_A ).
	 * @return array[]
	 */
	private function listOf( $r ) {
		global $wpdb;
		if ( null === $r && $wpdb->last_error ) {
			throw new \RuntimeException( 'NordicSearch database error: ' . esc_html( $wpdb->last_error ) );
		}
		return $r ? $r : array();
	}

	/** @param array|null $r Result of $wpdb->get_col(). */
	private function colOf( $r ) {
		return $r ? $r : array();
	}

	/**
	 * Strict reads (D3.3, the D1.8 pattern), part one: runs before the query (as an argument of prepare) and returns the arguments
	 * unchanged. A database that is not ready throws; last_error is cleared so that an error after the query is this query's.
	 *
	 * @param array $args Arguments of the prepare() call.
	 * @return array
	 */
	private function strictStart( array $args ) {
		global $wpdb;
		if ( isset( $wpdb->ready ) && false === $wpdb->ready ) {
			throw new \RuntimeException( 'NordicSearch database not ready' );
		}
		$wpdb->last_error = '';
		return $args;
	}

	/**
	 * Strict reads, part two: query() first, then false and last_error are checked, and only then last_result is read. A failed read
	 * throws; it is never a valid empty answer (an empty answer would let a sweep finish, a build finish or the change log be pruned
	 * on the strength of nothing). An empty query makes query() return false, which is a failed read too.
	 *
	 * @param int|bool $r Result of $wpdb->query().
	 * @return array[] Rows as associative arrays.
	 */
	private function strictRows( $r ) {
		global $wpdb;
		if ( false === $r || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			throw new \RuntimeException( 'NordicSearch database error: ' . esc_html( (string) $wpdb->last_error ) );
		}
		$out = array();
		foreach ( $wpdb->last_result as $o ) {
			$out[] = (array) $o;
		}
		return $out;
	}

	// ---------------------------------------------------------------- transactions and locks

	public function begin() {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
	}

	public function commit() {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
	}

	public function rollback() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
	}

	/**
	 * Advisory lock (connection bound). Returns true when acquired.
	 *
	 * @param string $name    Lock name.
	 * @param int    $timeout Seconds to wait.
	 */
	public function lock( $name, $timeout = 0 ) {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $this->lockName( $name ), $timeout ) );
	}

	public function unlock( $name ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lockName( $name ) ) );
	}

	/** Public name of a lock (for releasing the lock of a hung process). */
	public function lockNameFor( $name ) {
		return $this->lockName( $name );
	}

	/** Lock names are server wide in MySQL (max 64 characters): unique prefix plus a hash of the table prefix. */
	private function lockName( $name ) {
		global $wpdb;
		return 'nordicsearch_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $name ) ) . '_' . substr( md5( $wpdb->prefix ), 0, 16 );
	}

	// ---------------------------------------------------------------- generations

	public function gen( $g, $fresh = false ) {
		global $wpdb;
		if ( $fresh || ! isset( $this->gens[ $g ] ) ) {
			$r                = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE g=%d', $this->t( 'gen' ), $g ), ARRAY_A ) );
			$this->gens[ $g ] = $r ? $r[0] : null;
		}
		return $this->gens[ $g ];
	}

	/** The generation $g when it is the ACTIVE generation of slot $slug (one read), else null. */
	public function activeGenOfSlot( $g, $slug ) {
		global $wpdb;
		$r = $this->strictRows( $wpdb->query( $wpdb->prepare( "SELECT * FROM %i WHERE g=%d AND site_lang=%s AND status='active'", ...$this->strictStart( array( $this->t( 'gen' ), (int) $g, (string) $slug ) ) ) ) ); // D5.12.1: a failed read throws
		return $r ? $r[0] : null;
	}

	/**
	 * New generation. $dataVer is the data version of the code that builds it (Scheduler::DATA_VER); a generation that
	 * was created by an older plugin version has data_ver 1 and is never published after an upgrade.
	 */
	public function createGen( $lang, $engineVer, $startVer, $dataVer = 1, $siteLang = '' ) {
		global $wpdb;
		// D7.6: a generation for a slot (a slug) needs schema 5 to be confirmed. Checked here, so no caller can go around it.
		if ( '' !== (string) $siteLang ) {
			if ( ! preg_match( '/^[a-z0-9_-]{2,10}$/D', (string) $siteLang ) ) {
				throw new \InvalidArgumentException( 'Invalid slot name' );
			}
			if ( get_option( 'nordicsearch_db_version' ) !== Schema::DB_VERSION ) {
				throw new \RuntimeException( esc_html( 'Schema ' . Schema::DB_VERSION . ' is not confirmed: no generation for a slot' ) );
			}
		}
		// site_lang is only written when it has a value (the default is ''), so a store whose upgrade to schema 5 is still pending
		// can create generations exactly as 1.2 did. Callers that pass a slug need the column (verified before db_version 5).
		if ( '' !== (string) $siteLang ) {
			$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (status,lang,engine_ver,data_ver,phase,start_ver,applied_ver,created,next_word,next_term,site_lang) VALUES (%s,%s,%d,%d,%s,%d,%d,%d,1,1,%s)', $this->t( 'gen' ), 'building', $lang, $engineVer, $dataVer, 'items', $startVer, $startVer, time(), (string) $siteLang ) ) );
		} else {
			$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (status,lang,engine_ver,data_ver,phase,start_ver,applied_ver,created,next_word,next_term) VALUES (%s,%s,%d,%d,%s,%d,%d,%d,1,1)', $this->t( 'gen' ), 'building', $lang, $engineVer, $dataVer, 'items', $startVer, $startVer, time() ) ) );
		}
		return (int) $wpdb->insert_id;
	}

	/** @param array $set column => value (ints or strings). */
	public function setGen( $g, array $set ) {
		global $wpdb;
		$args = array( $this->t( 'gen' ) );
		foreach ( $set as $c => $v ) {
			$args[] = (string) $c;
			$args[] = (string) $v;
		}
		$args[] = $g;
		$this->ok( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ',', array_fill( 0, count( $set ), '%i=%s' ) ) . ' WHERE g=%d', ...$args ) ) );
		unset( $this->gens[ $g ] );
		Search::forget(); // a search that remembered this generation for the request must read it again
	}

	/** @param array $delta column => integer delta (may be negative). */
	public function incGen( $g, array $delta ) {
		global $wpdb;
		$cols = array();
		$args = array( $this->t( 'gen' ) );
		foreach ( $delta as $c => $v ) {
			if ( 0 === (int) $v ) {
				continue;
			}
			$cols[] = $c;
			$args[] = (string) $c;
			$args[] = (string) $c;
			$args[] = (int) $v;
		}
		if ( ! $cols ) {
			return;
		}
		$args[] = $g;
		$this->ok( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ',', array_fill( 0, count( $cols ), '%i=%i+(%d)' ) ) . ' WHERE g=%d', ...$args ) ) );
		unset( $this->gens[ $g ] );
	}

	/**
	 * Delete rows of a generation in slices. Returns true when everything is gone.
	 */
	public function purgeGen( $g, $limit = 5000 ) {
		global $wpdb;
		foreach ( array( 'post', 'suffix', 'vocab', 'words', 'items', 'docs', 'skus', 'gtins' ) as $tab ) {
			$n = $this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d LIMIT %d', $this->t( $tab ), $g, (int) $limit ) ) );
			if ( $n > 0 ) {
				return false;
			}
		}
		$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d', $this->t( 'gen' ), $g ) ) );
		unset( $this->gens[ $g ] );
		return true;
	}

	public function allGens() {
		global $wpdb;
		return $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT g,status,lang,n_docs,postings,built,created,phase FROM %i ORDER BY g', $this->t( 'gen' ) ), ARRAY_A ) );
	}

	/** Strict variant (D4.11.2): a failed read throws, it is never an empty list. */
	public function gensOfSlotStrict( $slug ) {
		global $wpdb;
		return $this->strictRows( $wpdb->query( $wpdb->prepare( 'SELECT g,status,lang,n_docs,postings,built,created,phase FROM %i WHERE site_lang=%s ORDER BY g', ...$this->strictStart( array( $this->t( 'gen' ), (string) $slug ) ) ) ) );
	}

	/**
	 * Cut the change log for a recovery (D4.11.2): only rows older than the newest one, and only if the DATABASE finds no live generation
	 * that is not newer than the marker (NOT EXISTS in the DELETE itself). After a hold nothing is left that could apply the rows, so all
	 * go; during a recovery the new generations need what arrives, so only the rows older than the marker go.
	 *
	 * @param int  $at   Marker time.
	 * @param bool $hold In a hold: every row but the newest.
	 */
	public function pruneChangesRecovery( $at, $hold ) {
		global $wpdb;
		$t = $this->t( 'changes' );
		$g = $this->t( 'gen' );
		if ( $hold ) {
			$this->ok( $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE ver<(SELECT m FROM (SELECT MAX(ver) AS m FROM %i) x) AND NOT EXISTS (SELECT 1 FROM %i WHERE status IN ('building','active') AND created<=%d)", $t, $t, $g, (int) $at ) ) );
			return;
		}
		$this->ok( $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE ver<(SELECT m FROM (SELECT MAX(ver) AS m FROM %i) x) AND ts<%d AND NOT EXISTS (SELECT 1 FROM %i WHERE status IN ('building','active') AND created<=%d)", $t, $t, (int) $at, $g, (int) $at ) ) );
	}

	/** Generations of one slot (gen.site_lang). Needs schema 5, so only called when another slot exists. */
	public function gensOfSlot( $slug ) {
		global $wpdb;
		return $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT g,status,lang,n_docs,postings,built,created,phase FROM %i WHERE site_lang=%s ORDER BY g', $this->t( 'gen' ), (string) $slug ), ARRAY_A ) );
	}

	/**
	 * applied_ver of every generation that is still live (building or active), in every slot, straight from the generation
	 * table. A generation counts from the moment createGen inserted it, before any slot option names it (D4.6).
	 *
	 * @return int[]|null g => applied_ver; null when the read failed (the caller must then not prune anything).
	 */
	public function liveGenVers() {
		global $wpdb;
		try {
			$rows = $this->strictRows( $wpdb->query( $wpdb->prepare( "SELECT g, applied_ver FROM %i WHERE status IN ('building','active')", ...$this->strictStart( array( $this->t( 'gen' ) ) ) ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['g'] ] = (int) $r['applied_ver'];
		}
		return $out;
	}

	/**
	 * Live generations (building or active) with their slot and applied_ver, strictly (D3.3, D4.2). The generation table is the
	 * conservative basis for the change log watermark: every live generation counts from the moment createGen inserted it.
	 *
	 * @return array[]|null Rows g, status, site_lang, applied_ver, n_docs, postings; null when the read failed.
	 */
	public function liveGens() {
		global $wpdb;
		try {
			if ( '' !== (string) $this->siteLangColumn() ) {
				return $this->strictRows( $wpdb->query( $wpdb->prepare( "SELECT g,status,applied_ver,n_docs,postings,site_lang FROM %i WHERE status IN ('building','active')", ...$this->strictStart( array( $this->t( 'gen' ) ) ) ) ) );
			}
			return $this->strictRows( $wpdb->query( $wpdb->prepare( "SELECT g,status,applied_ver,n_docs,postings FROM %i WHERE status IN ('building','active')", ...$this->strictStart( array( $this->t( 'gen' ) ) ) ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Slots (gen.site_lang) that own at least one generation, any status. @return string[]|null null when the read failed. */
	public function genSlots() {
		global $wpdb;
		try {
			$rows = $this->strictRows( $wpdb->query( $wpdb->prepare( "SELECT DISTINCT site_lang FROM %i WHERE site_lang<>''", ...$this->strictStart( array( $this->t( 'gen' ) ) ) ) ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return array_values( array_map( 'strval', array_column( $rows, 'site_lang' ) ) );
	}

	/** 'site_lang' when schema 5 is confirmed, else '' (the column does not exist while the upgrade is pending). */
	private function siteLangColumn() {
		return get_option( 'nordicsearch_db_version' ) === Schema::DB_VERSION ? 'site_lang' : '';
	}

	// ---------------------------------------------------------------- docs

	/** Documents of a generation after document number $after, as list of array(d, pid). Used by the reconciliation sweep. */
	public function docsAfter( $g, $after, $limit ) {
		global $wpdb;
		return $this->strictRows( $wpdb->query( $wpdb->prepare( 'SELECT d,pid FROM %i WHERE g=%d AND d>%d ORDER BY d LIMIT %d', ...$this->strictStart( array( $this->t( 'docs' ), $g, $after, $limit ) ) ) ) );
	}

	public function docByPid( $g, $pid ) {
		global $wpdb;
		$r = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE g=%d AND pid=%d', $this->t( 'docs' ), $g, $pid ), ARRAY_A ) );
		return $r ? $r[0] : null;
	}

	/** @return array d => row */
	public function docsByD( $g, array $ds ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $ds, 1500 ) as $part ) {
			$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT d,pid,price,stock,f0,f1,f2,f3,f4,f5 FROM %i WHERE g=%d AND d IN (' . implode( ',', array_fill( 0, count( $part ), '%d' ) ) . ')', ...array_merge( array( $this->t( 'docs' ), $g ), $part ) ), ARRAY_A ) );
			foreach ( $rows as $r ) {
				$out[ (int) $r['d'] ] = $r;
			}
		}
		return $out;
	}

	/** Insert or replace complete docs rows. $rows: list of array(d,pid,price|null,stock,flen[6]) */
	public function putDocs( $g, array $rows ) {
		global $wpdb;
		foreach ( array_chunk( $rows, 300 ) as $part ) {
			$args = array( $this->t( 'docs' ) );
			foreach ( $part as $r ) {
				$args[] = $g;
				$args[] = $r[0];
				$args[] = $r[1];
				$args[] = null === $r[2] ? 0 : 1; // IF( flag, price, NULL ): one row shape for rows with and without a price
				$args[] = null === $r[2] ? 0.0 : $r[2];
				$args[] = $r[3];
				foreach ( $r[4] as $len ) {
					$args[] = $len;
				}
			}
			$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,d,pid,price,stock,f0,f1,f2,f3,f4,f5) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%d,%d,IF(%d,%f,NULL),%d,%d,%d,%d,%d,%d,%d)' ) )
				. ' ON DUPLICATE KEY UPDATE pid=VALUES(pid),price=VALUES(price),stock=VALUES(stock),f0=VALUES(f0),f1=VALUES(f1),f2=VALUES(f2),f3=VALUES(f3),f4=VALUES(f4),f5=VALUES(f5)', ...$args ) ) );
		}
	}

	public function deleteDoc( $g, $d ) {
		global $wpdb;
		$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d AND d=%d', $this->t( 'docs' ), $g, $d ) ) );
		$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d AND d=%d', $this->t( 'items' ), $g, $d ) ) );
		$this->deleteSkusOfDoc( $g, $d );
		$this->deleteGtinsOfDoc( $g, $d );
	}

	/** Remove the SKU keys of one document. */
	public function deleteSkusOfDoc( $g, $d ) {
		global $wpdb;
		$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d AND d=%d', $this->t( 'skus' ), $g, $d ) ) );
	}

	/** Remove the GTIN keys of one document. */
	public function deleteGtinsOfDoc( $g, $d ) {
		global $wpdb;
		$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d AND d=%d', $this->t( 'gtins' ), $g, $d ) ) );
	}

	/** Time of a change log row (null when the row is gone). */
	public function changeTs( $ver ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT ts FROM %i WHERE ver=%d', $this->t( 'changes' ), $ver ) );
	}

	/** Document count and the sums of the six field lengths of a generation, as one row. */
	public function docTotals( $g ) {
		global $wpdb;
		return $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT COUNT(*) AS n,SUM(f0) AS s0,SUM(f1) AS s1,SUM(f2) AS s2,SUM(f3) AS s3,SUM(f4) AS s4,SUM(f5) AS s5 FROM %i WHERE g=%d', $this->t( 'docs' ), $g ), ARRAY_A ) );
	}

	// ---------------------------------------------------------------- items (snapshots)

	public function putItem( $g, $d, array $item ) {
		global $wpdb;
		$blob = gzcompress( wp_json_encode( $item, JSON_UNESCAPED_UNICODE ), 3 );
		$this->ok( $wpdb->query( $wpdb->prepare( 'REPLACE INTO %i (g,d,data) VALUES (%d,%d,UNHEX(%s))', $this->t( 'items' ), $g, $d, bin2hex( $blob ) ) ) );
	}

	public function getItem( $g, $d ) {
		global $wpdb;
		$r = $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM %i WHERE g=%d AND d=%d', $this->t( 'items' ), $g, $d ) );
		return null === $r ? null : json_decode( gzuncompress( $r ), true );
	}

	/** Items of a generation after document number $after. @return array d => item */
	public function itemsAfter( $g, $after, $limit ) {
		global $wpdb;
		$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT d,data FROM %i WHERE g=%d AND d>%d ORDER BY d LIMIT %d', $this->t( 'items' ), $g, $after, $limit ), ARRAY_A ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['d'] ] = json_decode( gzuncompress( $r['data'] ), true );
		}
		return $out;
	}

	// ---------------------------------------------------------------- skus

	public function putSkus( $g, array $pairs ) {
		global $wpdb;
		foreach ( array_chunk( $pairs, 400, true ) as $part ) {
							$args = array( $this->t( 'skus' ) );
				foreach ( $part as $sku => $d ) {
					$args[] = $g;
					$args[] = (string) $sku;
					$args[] = $d;
				}
				$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,sku,d) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,%d)' ) ) . ' ON DUPLICATE KEY UPDATE d=VALUES(d)', ...$args ) ) );
		}
	}

	public function skuDoc( $g, $sku ) {
		global $wpdb;
		$r = $wpdb->get_var( $wpdb->prepare( 'SELECT d FROM %i WHERE g=%d AND sku=%s', $this->t( 'skus' ), $g, $sku ) );
		return null === $r ? null : (int) $r;
	}

	// ---------------------------------------------------------------- gtins

	/** @param array $pairs list of array(gtin, d). Duplicates (same gtin, other d) are kept. */
	public function putGtins( $g, array $pairs ) {
		global $wpdb;
		foreach ( array_chunk( $pairs, 400 ) as $part ) {
							$args = array( $this->t( 'gtins' ) );
				foreach ( $part as $r ) {
					$args[] = $g;
					$args[] = (string) $r[0];
					$args[] = (int) $r[1];
				}
				$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (g,gtin,d) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,%d)' ) ), ...$args ) ) );
		}
	}

	/** Next $limit document numbers (after $after) holding a GTIN, ascending. @return int[] */
	public function gtinDocsAfter( $g, $gtin, $after, $limit ) {
		global $wpdb;
		$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT d FROM %i WHERE g=%d AND gtin=%s AND d>%d ORDER BY d LIMIT %d', $this->t( 'gtins' ), $g, (string) $gtin, (int) $after, (int) $limit ), ARRAY_A ) );
		return array_map( 'intval', array_column( $rows, 'd' ) );
	}

	/** Document numbers holding a GTIN, ascending. @return int[] */
	public function gtinDocs( $g, $gtin ) {
		return $this->gtinDocsAfter( $g, $gtin, 0, 1000000 );
	}

	/** Number of documents that hold this GTIN (cheap: one indexed COUNT). */
	public function gtinCount( $g, $gtin ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE g=%d AND gtin=%s', $this->t( 'gtins' ), $g, (string) $gtin ) );
	}

	/** Number of GTINs that more than $cap documents hold. */
	public function gtinOverCap( $g, $cap ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM (SELECT gtin FROM %i WHERE g=%d GROUP BY gtin HAVING COUNT(*)>%d) x', $this->t( 'gtins' ), $g, (int) $cap ) );
	}

	/** Number of GTINs that more than one document holds. */
	public function gtinDuplicates( $g ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM (SELECT gtin FROM %i WHERE g=%d GROUP BY gtin HAVING COUNT(*)>1) x', $this->t( 'gtins' ), $g ) );
	}

	// ---------------------------------------------------------------- words (raw strong words)

	/**
	 * Add deltas to the raw word counts. New words get ascending ord values.
	 *
	 * @param int   $g      Generation.
	 * @param array $deltas word => integer delta, in order of first appearance.
	 * @return array array('up' => words that went 0 -> positive (incl. new), 'down' => words that went positive -> 0)
	 */
	public function bumpWords( $g, array $deltas ) {
		global $wpdb;
		$up   = array();
		$down = array();
		if ( ! $deltas ) {
			return array(
				'up'   => $up,
				'down' => $down,
			);
		}
		$words = array_map( 'strval', array_keys( $deltas ) );
		$have  = array();
		foreach ( array_chunk( $words, 1000 ) as $part ) {
			$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT word,cnt FROM %i WHERE g=%d AND word IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', ...array_merge( array( $this->t( 'words' ), $g ), $part ) ), ARRAY_A ) );
			foreach ( $rows as $r ) {
				$have[ $r['word'] ] = (int) $r['cnt'];
			}
		}
		$gen  = $this->gen( $g, true );
		$next = (int) $gen['next_word'];
		$ins  = array();
		$upd  = array();
		foreach ( $deltas as $w => $dl ) {
			$w = (string) $w;
			if ( 0 === $dl ) {
				continue;
			}
			if ( isset( $have[ $w ] ) ) {
				$before = $have[ $w ];
				$after  = max( 0, $before + $dl );
				$upd[]  = array( $w, $after );
			} else {
				$before = 0;
				$after  = max( 0, $dl );
				$ins[]  = array( $w, $after, $next++ );
			}
			if ( $before <= 0 && $after > 0 ) {
				$up[] = $w;
			} elseif ( $before > 0 && $after <= 0 ) {
				$down[] = $w;
			}
		}
		foreach ( array_chunk( $ins, 400 ) as $part ) {
							$args = array( $this->t( 'words' ) );
				foreach ( $part as $r ) {
					$args[] = $g;
					$args[] = $r[0];
					$args[] = $r[1];
					$args[] = $r[2];
				}
				$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,word,cnt,ord) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,%d,%d)' ) ) . ' ON DUPLICATE KEY UPDATE cnt=cnt+VALUES(cnt)', ...$args ) ) );
		}
		foreach ( array_chunk( $upd, 400 ) as $part ) {
							$args = array( $this->t( 'words' ) );
				foreach ( $part as $r ) {
					$args[] = $g;
					$args[] = $r[0];
					$args[] = $r[1];
				}
				$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,word,cnt,ord) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,%d,0)' ) ) . ' ON DUPLICATE KEY UPDATE cnt=VALUES(cnt)', ...$args ) ) );
		}
		$this->setGen( $g, array( 'next_word' => $next ) );
		return array(
			'up'   => $up,
			'down' => $down,
		);
	}

	public function wordsAfter( $g, $ord, $limit ) {
		global $wpdb;
		return $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT word,cnt,ord FROM %i WHERE g=%d AND ord>%d AND cnt>0 ORDER BY ord LIMIT %d', $this->t( 'words' ), $g, $ord, $limit ), ARRAY_A ) );
	}

	// ---------------------------------------------------------------- vocabulary

	/** Rows keyed by k: array(cnt, cntl). */
	public function vocabRows( $g, array $keys ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $keys, 1000 ) as $part ) {
			$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT k,cnt,cntl FROM %i WHERE g=%d AND k IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', ...array_merge( array( $this->t( 'vocab' ), $g ), $part ) ), ARRAY_A ) );
			foreach ( $rows as $r ) {
				$out[ (string) $r['k'] ] = array( (int) $r['cnt'], (int) $r['cntl'] );
			}
		}
		return $out;
	}

	/**
	 * Add to vocabulary.
	 *
	 * @param array $stem  k => array(count, ord) for stem keys (first appearance order).
	 * @param array $loose k => count for loose keys.
	 */
	public function vocabAdd( $g, array $stem, array $loose ) {
		global $wpdb;
		foreach ( array_chunk( $stem, 400, true ) as $part ) {
							$args = array( $this->t( 'vocab' ) );
				foreach ( $part as $k => $r ) {
					$args[] = $g;
					$args[] = (string) $k;
					$args[] = $r[0];
					$args[] = $r[1];
					$args[] = Text::len( (string) $k );
				}
				$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,k,cnt,cntl,ord,len) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,%d,0,%d,%d)' ) )
					. ' ON DUPLICATE KEY UPDATE ord=IF(cnt=0,VALUES(ord),ord),cnt=cnt+VALUES(cnt)', ...$args ) ) );
		}
		foreach ( array_chunk( $loose, 400, true ) as $part ) {
							$args = array( $this->t( 'vocab' ) );
				foreach ( $part as $k => $n ) {
					$args[] = $g;
					$args[] = (string) $k;
					$args[] = $n;
					$args[] = Text::len( (string) $k );
				}
				$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,k,cnt,cntl,ord,len) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,0,%d,0,%d)' ) ) . ' ON DUPLICATE KEY UPDATE cntl=cntl+VALUES(cntl)', ...$args ) ) );
		}
	}

	/** Stem keys of one length in first-appearance order: list of array(k, ord). */
	public function vocabByLen( $g, $len ) {
		global $wpdb;
		return $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT k,ord FROM %i WHERE g=%d AND len=%d AND cnt>0 ORDER BY ord', $this->t( 'vocab' ), $g, $len ), ARRAY_A ) );
	}

	public function vocabMaxLen( $g ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(len) FROM %i WHERE g=%d AND cnt>0', $this->t( 'vocab' ), $g ) );
	}

	/** First (up to 3) stem keys of length >= 3 that start with $prefix, in first-appearance order. */
	public function vocabPrefix( $g, $prefix, $limit = 3 ) {
		global $wpdb;
		return $this->colOf( $wpdb->get_col( $wpdb->prepare( 'SELECT k FROM %i WHERE g=%d AND cnt>0 AND len>=3 AND k LIKE %s ORDER BY ord LIMIT %d', $this->t( 'vocab' ), $g, $wpdb->esc_like( $prefix ) . '%', $limit ) ) );
	}

	// ---------------------------------------------------------------- postings

	/**
	 * Load the postings of several terms.
	 *
	 * @return array term => array(d => array(field => tf)); absent terms are not in the result.
	 */
	public function loadTerms( $g, array $terms ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $terms, 300 ) as $part ) {
			$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT term,chunk,data FROM %i WHERE g=%d AND term IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ') ORDER BY term,chunk', ...array_merge( array( $this->t( 'post' ), $g ), $part ) ), ARRAY_A ) );
			foreach ( $rows as $r ) {
				$dec = Postings::decode( $r['data'], (int) $r['chunk'] );
				$t   = (string) $r['term'];
				if ( ! isset( $out[ $t ] ) ) {
					$out[ $t ] = $dec;
				} else {
					$out[ $t ] += $dec;
				}
			}
		}
		return $out;
	}

	/** Chunk rows of terms in one chunk: term => array(data, n) */
	public function chunkRows( $g, array $terms, $chunk ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $terms, 400 ) as $part ) {
			$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT term,data,n,ord FROM %i WHERE g=%d AND chunk=%d AND term IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', ...array_merge( array( $this->t( 'post' ), $g, $chunk ), $part ) ), ARRAY_A ) );
			foreach ( $rows as $r ) {
				$out[ (string) $r['term'] ] = array( $r['data'], (int) $r['n'], (int) $r['ord'] );
			}
		}
		return $out;
	}

	/** Which of the terms have postings (in any chunk)? @return array term => true */
	public function termsExisting( $g, array $terms ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $terms, 500 ) as $part ) {
			foreach ( $this->colOf( $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT term FROM %i WHERE g=%d AND term IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', ...array_merge( array( $this->t( 'post' ), $g ), $part ) ) ) ) as $t ) {
				$out[ (string) $t ] = true;
			}
		}
		return $out;
	}

	/**
	 * Append encoded entries (ascending d, beyond everything stored) to chunk rows.
	 *
	 * @param array $rows list of array(term, chunk, ord, n, data)
	 */
	public function appendChunks( $g, array $rows ) {
		$batch = array();
		$size  = 0;
		foreach ( $rows as $r ) {
			$batch[] = $r;
			$size   += strlen( $r[4] ) * 2 + 80;
			if ( $size > 400000 ) {
				$this->flushAppend( $g, $batch );
				$batch = array();
				$size  = 0;
			}
		}
		if ( $batch ) {
			$this->flushAppend( $g, $batch );
		}
	}

	/**
	 * One INSERT for a batch of chunk rows (binary data goes as hex through UNHEX).
	 *
	 * @param int     $g     Generation.
	 * @param array[] $batch Rows array(term, chunk, ord, n, data).
	 */
	private function flushAppend( $g, array $batch ) {
		global $wpdb;
		$args = array( $this->t( 'post' ) );
		foreach ( $batch as $r ) {
			$args[] = $g;
			$args[] = $r[0];
			$args[] = $r[1];
			$args[] = $r[2];
			$args[] = $r[3];
			$args[] = bin2hex( $r[4] );
		}
		$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (g,term,chunk,ord,n,data) VALUES ' . implode( ',', array_fill( 0, count( $batch ), '(%d,%s,%d,%d,%d,UNHEX(%s))' ) ) . ' ON DUPLICATE KEY UPDATE data=CONCAT(data,VALUES(data)),n=n+VALUES(n)', ...$args ) ) );
	}

	/** Replace a chunk row completely (or delete it when empty). */
	public function replaceChunk( $g, $term, $chunk, $ord, $n, $data ) {
		global $wpdb;
		if ( 0 === $n ) {
			$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d AND term=%s AND chunk=%d', $this->t( 'post' ), $g, $term, $chunk ) ) );
			return;
		}
		$this->ok( $wpdb->query( $wpdb->prepare( 'REPLACE INTO %i (g,term,chunk,ord,n,data) VALUES (%d,%s,%d,%d,%d,UNHEX(%s))', $this->t( 'post' ), $g, $term, $chunk, $ord, $n, bin2hex( $data ) ) ) );
	}

	/** Terms of a generation after $term (alphabetical) with their first-appearance ord. */
	public function termsAfter( $g, $term, $limit ) {
		global $wpdb;
		return $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT term,MIN(ord) AS ord FROM %i WHERE g=%d AND term>%s GROUP BY term ORDER BY term LIMIT %d', $this->t( 'post' ), $g, $term, $limit ), ARRAY_A ) );
	}

	public function minTermOrd( $g, $term ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(ord) FROM %i WHERE g=%d AND term=%s', $this->t( 'post' ), $g, $term ) );
		return null === $v ? null : (int) $v;
	}

	// ---------------------------------------------------------------- suffix index

	public function suffixTerms( $g, $h ) {
		global $wpdb;
		return array_map( 'strval', $this->colOf( $wpdb->get_col( $wpdb->prepare( 'SELECT t FROM %i WHERE g=%d AND h=%s ORDER BY ord', $this->t( 'suffix' ), $g, $h ) ) ) );
	}

	/** @param array $rows list of array(h, ord, t) */
	public function addSuffix( $g, array $rows ) {
		global $wpdb;
		foreach ( array_chunk( $rows, 500 ) as $part ) {
			$args = array( $this->t( 'suffix' ) );
			foreach ( $part as $r ) {
				$args[] = $g;
				$args[] = $r[0];
				$args[] = $r[1];
				$args[] = $r[2];
			}
			$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (g,h,ord,t) VALUES ' . implode( ',', array_fill( 0, count( $part ), '(%d,%s,%d,%s)' ) ), ...$args ) ) );
		}
	}

	public function deleteSuffixOf( $g, array $terms ) {
		global $wpdb;
		foreach ( array_chunk( $terms, 500 ) as $part ) {
			$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE g=%d AND t IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', ...array_merge( array( $this->t( 'suffix' ), $g ), $part ) ) ) );
		}
	}

	// ---------------------------------------------------------------- change log

	public function addChange( $pid, $op = 'u' ) {
		global $wpdb;
		$this->ok( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (pid,op,ts) VALUES (%d,%s,%d)', $this->t( 'changes' ), $pid, $op, time() ) ) );
	}

	public function maxVer() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ver) FROM %i', $this->t( 'changes' ) ) );
	}

	/** A gap in the version numbers is considered permanent (rolled back insert) once the row after it is this old. */
	const GAP_GRACE = 10;

	/**
	 * Log rows after a version, without ever skipping a row that is still being committed.
	 *
	 * Versions are AUTO_INCREMENT values, handed out when a writer inserts, but a row only becomes visible when its
	 * transaction commits. Two concurrent writers can therefore get 10 and 11 while 11 becomes visible first. A reader
	 * that takes 11 and remembers "applied up to 11" would never see 10. So rows are only returned up to the first gap
	 * in the numbering, unless the row after the gap is older than GAP_GRACE seconds (then the gap is a rolled back
	 * insert and will never be filled). The scheduler comes back soon while a gap is waiting.
	 */
	public function changesAfter( $ver, $limit ) {
		global $wpdb;
		$rows = $this->listOf( $wpdb->get_results( $wpdb->prepare( 'SELECT ver,pid,op,ts FROM %i WHERE ver>%d ORDER BY ver LIMIT %d', $this->t( 'changes' ), $ver, $limit ), ARRAY_A ) );
		$out  = array();
		$prev = (int) $ver;
		$now  = time();
		foreach ( $rows as $r ) {
			if ( (int) $r['ver'] !== $prev + 1 && $now - (int) $r['ts'] < self::GAP_GRACE ) {
				break;
			}
			$prev  = (int) $r['ver'];
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * A version that is certainly complete: everything up to it is committed. Rows younger than GAP_GRACE seconds are
	 * excluded, so a new generation never starts after a change that was still being committed.
	 */
	public function stableVer() {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ver) FROM %i WHERE ts<=%d', $this->t( 'changes' ), time() - self::GAP_GRACE ) );
		if ( null !== $v ) {
			return (int) $v;
		}
		// No old row: everything is new (or the log is empty). Start before the oldest row.
		$min = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(ver) FROM %i', $this->t( 'changes' ) ) );
		return null === $min ? 0 : max( 0, (int) $min - 1 );
	}

	/**
	 * Prune the change log up to $cap, but never beyond the lowest applied_ver of the generations that are live AT THE MOMENT THE
	 * DELETE RUNS (a subquery on the generation table): a generation that createGen inserted after $cap was computed still holds its
	 * rows back (opus 10). No live generation prunes nothing. Called under the shared scheduler lock, which closes the rest of the
	 * race (a generation created between reading and deleting).
	 *
	 * @param int $cap Highest version that may go.
	 */
	public function pruneChangesLive( $cap ) {
		global $wpdb;
		$t = $this->t( 'changes' );
		$g = $this->t( 'gen' );
		$this->ok( $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE ver<=%d AND ver<(SELECT m FROM (SELECT MAX(ver) AS m FROM %i) x) AND ver<=(SELECT COALESCE(MIN(applied_ver),0) FROM %i WHERE status IN ('building','active'))", $t, (int) $cap, $t, $g ) ) );
	}

	public function pruneChanges( $upto ) {
		global $wpdb;
		// The newest row always stays: version numbers must keep counting from it (a new generation starts after it).
		$t = $this->t( 'changes' );
		$this->ok( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ver<=%d AND ver<(SELECT m FROM (SELECT MAX(ver) AS m FROM %i) x)', $t, (int) $upto, $t ) ) );
	}
}

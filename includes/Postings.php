<?php
/**
 * Packed postings.
 *
 * A chunk covers CHUNK consecutive document numbers. Each entry: varint(d - chunk base), one byte with a bit per
 * field present (bit order = field order of the engine), then one varint term frequency per set bit.
 * Entries are independent of each other, so encoded entries (in ascending d) can simply be appended (CONCAT).
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Postings {

	const CHUNK = 4096;

	/** Field order = bit order (identical to Index::FELTER). */
	public static function fields() {
		return array( 'navn', 'kat', 'attr', 'sku', 'kort', 'besk' );
	}

	/**
	 * Encode entries of one chunk.
	 *
	 * @param array $entries d => array(field => tf), ascending d.
	 * @param int   $chunk   Chunk number.
	 * @return string
	 */
	public static function encode( array $entries, $chunk ) {
		$base = $chunk * self::CHUNK;
		$bit  = array_flip( self::fields() );
		$out  = '';
		foreach ( $entries as $d => $fl ) {
			$out  .= self::varint( $d - $base );
			$mask = 0;
			foreach ( $fl as $f => $tf ) {
				$mask |= 1 << $bit[ $f ];
			}
			$out .= chr( $mask );
			foreach ( self::fields() as $i => $f ) {
				if ( $mask & ( 1 << $i ) ) {
					$out .= self::varint( $fl[ $f ] );
				}
			}
		}
		return $out;
	}

	/**
	 * Decode a chunk.
	 *
	 * @param string $blob  Packed data.
	 * @param int    $chunk Chunk number.
	 * @return array d => array(field => tf), in ascending d; fields in engine order.
	 */
	public static function decode( $blob, $chunk ) {
		$out = array();
		if ( '' === $blob ) {
			return $out;
		}
		$a    = unpack( 'C*', $blob );
		$n    = count( $a );
		$i    = 1;
		$base = $chunk * self::CHUNK;
		$f    = self::fields();
		// Entries with the same fields and term frequencies share one PHP array (copy on write), so a term that
		// occurs in every product costs a few bytes per document instead of a full array.
		static $memo = array();
		if ( count( $memo ) > 2000 ) {
			$memo = array();
		}
		while ( $i <= $n ) {
			$x = $a[ $i++ ];
			$v = $x & 127;
			$s = 7;
			while ( $x & 128 ) {
				$x  = $a[ $i++ ];
				$v |= ( $x & 127 ) << $s;
				$s += 7;
			}
			$d    = $base + $v;
			$mask = $a[ $i++ ];
			$tfs  = array();
			for ( $b = 0; $b < 6; $b++ ) {
				if ( $mask & ( 1 << $b ) ) {
					$x = $a[ $i++ ];
					$v = $x & 127;
					$s = 7;
					while ( $x & 128 ) {
						$x  = $a[ $i++ ];
						$v |= ( $x & 127 ) << $s;
						$s += 7;
					}
					$tfs[ $b ] = $v;
				}
			}
			$key = $mask . ':' . implode( ',', $tfs );
			if ( ! isset( $memo[ $key ] ) ) {
				$e = array();
				foreach ( $tfs as $b => $v ) {
					$e[ $f[ $b ] ] = $v;
				}
				$memo[ $key ] = $e;
			}
			$out[ $d ] = $memo[ $key ];
		}
		return $out;
	}

	/** @param int $v Non-negative integer. */
	public static function varint( $v ) {
		$o = '';
		while ( $v >= 128 ) {
			$o .= chr( ( $v & 127 ) | 128 );
			$v >>= 7;
		}
		return $o . chr( $v );
	}
}

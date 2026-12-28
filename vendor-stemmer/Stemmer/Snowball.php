<?php
/**
 * Fælles grundlag for Snowball-stemmerne (da, de, sv).
 *
 * wamania/php-stemmer 4.0.0 følger en ældre version af Snowball-reglerne og giver andre stammer end
 * PyStemmer 3.1.0 (libstemmer_c 3.1.0), som NordicSearch-motoren er kalibreret på. De tre sprogklasser i
 * denne mappe er derfor omskrevet efter Snowball 3.1.0 (algorithms/danish.sbl, german.sbl, swedish.sbl)
 * og kontrolleret ord for ord mod PyStemmer (se plugin/tests/run_stems.php). Se PATCHES.txt.
 *
 * Ord er arrays af UTF-8-tegn; cursor-begrebet fra Snowball (backwards mode) er her slutindekset $n.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

abstract class Snowball implements Stemmer
{
    /** @return string[] */
    protected static function chars($word)
    {
        $w = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
        return $w === false ? array() : $w;
    }

    /** Pre-splitter en liste af endelser til tegn-arrays. */
    protected static function prep(array $list)
    {
        $out = array();
        foreach ($list as $s) {
            $out[$s] = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        }
        return $out;
    }

    /** Slutter $w[0..$end) på $suf? */
    protected static function endsAt(array $w, $end, array $suf)
    {
        $l = count($suf);
        if ($end < $l) {
            return false;
        }
        for ($i = 0; $i < $l; $i++) {
            if ($w[$end - $l + $i] !== $suf[$i]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Længste endelse fra $list, der slutter ved $end og starter ved eller efter $lb (find_among_b).
     * @return string|null
     */
    protected static function longest(array $w, $end, array $list, $lb = 0)
    {
        $best = null;
        $bl = 0;
        foreach ($list as $s => $chars) {
            $l = count($chars);
            if ($l > $bl && $end - $l >= $lb && self::endsAt($w, $end, $chars)) {
                $best = $s;
                $bl = $l;
            }
        }
        return $best;
    }

    protected static function len($s)
    {
        return mb_strlen((string) $s, 'UTF-8');
    }
}

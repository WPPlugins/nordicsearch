<?php
/**
 * Port af de dele af rapidfuzz, motoren bruger:
 *  - fuzz.ratio (normaliseret Indel-lighed, 0-100) med score_cutoff
 *  - process.extract(limit=3) (score faldende, ved lighed lavest indeks først)
 *  - DamerauLevenshtein.distance (ægte, ubegrænset Damerau-Levenshtein)
 * Strenge antages at være ASCII (motorens nøgler er foldet til ASCII); bytes sammenlignes.
 * Med $uni (v6 UNICODE) kan nøglerne indeholde andre tegn (µ, ω, kinesisk, arabisk): så sammenlignes tegn, ikke bytes
 * (hvert tegn afbildes på ét bytetegn før sammenligningen).
 */
namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Fuzz
{
    /** Afbilder to strenge, så hvert tegn bliver én byte (tegn uden for ASCII får bytes fra 0x80). */
    public static function enkelt($a, $b)
    {
        if (!preg_match('/[\x80-\xff]/', $a . $b)) {
            return array($a, $b);
        }
        $map = array();
        $out = array();
        foreach (array($a, $b) as $s) {
            $r = '';
            foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) {
                if (strlen($c) === 1) {
                    $r .= $c;
                } else {
                    if (!isset($map[$c])) {
                        $map[$c] = chr(128 + (count($map) % 128));
                    }
                    $r .= $map[$c];
                }
            }
            $out[] = $r;
        }
        return $out;
    }

    /** lcs() på tegn i stedet for bytes. */
    public static function lcsU($a, $b)
    {
        list($a, $b) = self::enkelt($a, $b);
        return self::lcs($a, $b);
    }

    /** Længde af længste fælles delsekvens. */
    public static function lcs($a, $b)
    {
        $n = strlen($a);
        $m = strlen($b);
        if ($n === 0 || $m === 0) {
            return 0;
        }
        $prev = array_fill(0, $m + 1, 0);
        for ($i = 0; $i < $n; $i++) {
            $ca = $a[$i];
            $cur = array(0);
            for ($j = 0; $j < $m; $j++) {
                if ($ca === $b[$j]) {
                    $cur[] = $prev[$j] + 1;
                } else {
                    $x = $prev[$j + 1];
                    $y = $cur[$j];
                    $cur[] = $x > $y ? $x : $y;
                }
            }
            $prev = $cur;
        }
        return $prev[$m];
    }

    /** rapidfuzz fuzz.ratio uden cutoff: (1 - indel/(len1+len2)) * 100 */
    public static function ratio($a, $b)
    {
        $m = strlen($a) + strlen($b);
        if ($m === 0) {
            return 100.0;
        }
        $d = $m - 2 * self::lcs($a, $b);
        return (1 - $d / $m) * 100;
    }

    /**
     * process.extract(w, choices, scorer=fuzz.ratio, limit=$limit, score_cutoff=$cutoff)
     * @return array[] liste af array(valg, score, indeks)
     */
    public static function extract($w, array $choices, $cutoff, $limit = 3, $uni = false)
    {
        $lw = $uni ? Text::len($w) : strlen($w);
        $best = array();
        foreach ($choices as $idx => $c) {
            $lc = $uni ? Text::len($c) : strlen($c);
            $m = $lw + $lc;
            $dl = $lw > $lc ? $lw - $lc : $lc - $lw;
            if ((1 - $dl / $m) * 100 < $cutoff) {
                continue;
            }
            $d = $m - 2 * ($uni ? self::lcsU($w, $c) : self::lcs($w, $c));
            $s = (1 - $d / $m) * 100;
            if ($s < $cutoff) {
                continue;
            }
            $best[] = array($c, $s, $idx);
        }
        usort($best, function ($x, $y) {
            if ($x[1] != $y[1]) {
                return $x[1] > $y[1] ? -1 : 1;
            }
            return $x[2] <=> $y[2];
        });
        return array_slice($best, 0, $limit);
    }

    /** Ægte Damerau-Levenshtein (Lowrance-Wagner) */
    public static function damerau($a, $b, $uni = false)
    {
        if ($uni) {
            list($a, $b) = self::enkelt($a, $b);
        }
        $la = strlen($a);
        $lb = strlen($b);
        if ($la === 0) {
            return $lb;
        }
        if ($lb === 0) {
            return $la;
        }
        $maxd = $la + $lb;
        $da = array();
        $d = array();
        $d[0] = array_fill(0, $lb + 2, $maxd);
        $d[1] = array_merge(array($maxd), range(0, $lb));
        for ($i = 1; $i <= $la; $i++) {
            $row = array_fill(0, $lb + 2, 0);
            $row[0] = $maxd;
            $row[1] = $i;
            $d[$i + 1] = $row;
        }
        for ($i = 1; $i <= $la; $i++) {
            $db = 0;
            $ai = $a[$i - 1];
            for ($j = 1; $j <= $lb; $j++) {
                $bj = $b[$j - 1];
                $k = isset($da[$bj]) ? $da[$bj] : 0;
                $l = $db;
                if ($ai === $bj) {
                    $cost = 0;
                    $db = $j;
                } else {
                    $cost = 1;
                }
                $v = min(
                    $d[$i][$j] + $cost,
                    $d[$i + 1][$j] + 1,
                    $d[$i][$j + 1] + 1,
                    $d[$k][$l] + ($i - $k - 1) + 1 + ($j - $l - 1)
                );
                $d[$i + 1][$j + 1] = $v;
            }
            $da[$ai] = $i;
        }
        return $d[$la + 1][$lb + 1];
    }

    public static function commonPrefix($a, $b, $uni = false)
    {
        if ($uni) {
            list($a, $b) = self::enkelt($a, $b);
        }
        $n = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }
        return $i;
    }
}

<?php
/**
 * Norsk Snowball-stemmer efter Snowball 3.1.0 (norwegian.sbl, inkl. ers-reglen og erte/ert). Omskrevet fra
 * wamania/php-stemmer 4.0.0 (MIT, se ../LICENSE), så resultatet er identisk med PyStemmer 3.1.0.
 * Se ../PATCHES.txt. Apostrofreglerne er udeladt: motorens tokens indeholder aldrig apostrof.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class Norwegian extends Snowball
{
    private static $v = array('a' => 1, 'e' => 1, "\u{ea}" => 1, 'i' => 1, 'o' => 1, "\u{f2}" => 1, "\u{f3}" => 1, "\u{f4}" => 1,
        'u' => 1, 'y' => 1, "\u{e6}" => 1, "\u{e5}" => 1, "\u{f8}" => 1);
    private static $sEnding = array('b' => 1, 'c' => 1, 'd' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'j' => 1, 'l' => 1, 'm' => 1,
        'n' => 1, 'o' => 1, 'p' => 1, 't' => 1, 'v' => 1, 'y' => 1, 'z' => 1);
    private static $main = null;
    private static $ersKeep = null;
    private static $ersDel = null;
    private static $pair = null;
    private static $other = null;

    private function init()
    {
        if (self::$main !== null) {
            return;
        }
        self::$main = self::prep(array(
            'a', 'e', 'ede', 'ande', 'ende', 'ane', 'ene', 'hetene', 'en', 'heten', 'ar',
            'er', 'heter', 'as', 'es', 'edes', 'endes', 'enes', 'hetenes', 'ens',
            'hetens', 'ets', 'et', 'het', 'ast', 'ers', 's', 'erte', 'ert',
        ));
        self::$ersKeep = self::prep(array('amm', 'ast', 'ind', 'kap', 'kk', 'lt', 'nk', 'omm', 'pp', 'v', "\u{f8}st"));
        self::$ersDel = self::prep(array('giv', 'hav', 'skap'));
        self::$pair = self::prep(array('dt', 'vt'));
        self::$other = self::prep(array('leg', 'eleg', 'ig', 'eig', 'lig', 'elig', 'els', 'lov', 'elov', 'slov', 'hetslov'));
    }

    public function stem($word)
    {
        $this->init();
        $w = self::chars(mb_strtolower($word, 'UTF-8'));
        $n = count($w);

        // mark_regions
        $p1 = $n;
        $i = 0;
        while ($i < $n && !isset(self::$v[$w[$i]])) {
            $i++;
        }
        if ($i < $n) {
            $i++;
            while ($i < $n && isset(self::$v[$w[$i]])) {
                $i++;
            }
            if ($i < $n) {
                $p1 = $i + 1;
            }
        }
        if ($n >= 3 && $p1 < 3) {
            $p1 = 3;
        }

        // main_suffix (substring inden for R1, handlingen uden grænse)
        if ($n >= $p1) {
            $m = self::longest($w, $n, self::$main, $p1);
            if ($m !== null) {
                $cur = $n - self::len($m);
                if ($m === 'ers') {
                    $k = self::longest($w, $cur, array_merge(self::$ersKeep, self::$ersDel));
                    if ($k === null || isset(self::$ersDel[$k])) {
                        $n = $cur;
                    }
                } elseif ($m === 's') {
                    $ok = false;
                    if ($cur >= 1) {
                        $x = $w[$cur - 1];
                        if (isset(self::$sEnding[$x])) {
                            $ok = true;
                        } elseif ($x === 'r' && !($cur >= 2 && $w[$cur - 2] === 'e')) {
                            $ok = true;
                        } elseif ($x === 'k' && $cur >= 2 && !isset(self::$v[$w[$cur - 2]])) {
                            $ok = true;
                        }
                    }
                    if ($ok) {
                        $n = $cur;
                    }
                } elseif ($m === 'erte' || $m === 'ert') {
                    $w = array_merge(array_slice($w, 0, $cur), array('e', 'r'));
                    $n = $cur + 2;
                } else {
                    $n = $cur;
                }
            }
        }
        // consonant_pair
        if ($n >= $p1 && self::longest($w, $n, self::$pair, $p1) !== null) {
            $n -= 1;
        }
        // other_suffix
        if ($n >= $p1) {
            $m = self::longest($w, $n, self::$other, $p1);
            if ($m !== null) {
                $n -= self::len($m);
            }
        }
        return implode('', array_slice($w, 0, $n));
    }
}

<?php
/**
 * Svensk Snowball-stemmer efter Snowball 3.1.0 (swedish.sbl, inkl. -et-reglen). Omskrevet fra
 * wamania/php-stemmer 4.0.0 (MIT, se ../LICENSE), så resultatet er identisk med PyStemmer 3.1.0.
 * Se ../PATCHES.txt.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class Swedish extends Snowball
{
    private static $v = array('a' => 1, 'e' => 1, 'i' => 1, 'o' => 1, 'u' => 1, 'y' => 1, "\u{e4}" => 1, "\u{e5}" => 1, "\u{f6}" => 1);
    private static $sEnding = array('b' => 1, 'c' => 1, 'd' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'j' => 1, 'k' => 1, 'l' => 1, 'm' => 1,
        'n' => 1, 'o' => 1, 'p' => 1, 'r' => 1, 't' => 1, 'v' => 1, 'y' => 1);
    private static $ostEnding = array('i' => 1, 'k' => 1, 'l' => 1, 'n' => 1, 'p' => 1, 'r' => 1, 't' => 1, 'u' => 1, 'v' => 1);
    private static $main = null;
    private static $pair = null;
    private static $other = null;
    private static $etNot = null;

    private function init()
    {
        if (self::$main === null) {
            self::$main = self::prep(array(
                'a', 'arna', 'erna', 'heterna', 'orna', 'ad', 'e', 'ade', 'ande', 'arne',
                'are', 'aste', 'en', 'anden', 'aren', 'heten', 'ern', 'ar', 'er', 'heter',
                'or', 'as', 'arnas', 'ernas', 'ornas', 'es', 'ades', 'andes', 'ens', 'arens',
                'hetens', 'erns', 'at', 'andet', 'het', 'ast', 's', 'et',
            ));
            self::$pair = self::prep(array('dd', 'gd', 'nn', 'dt', 'gt', 'kt', 'tt'));
            self::$other = self::prep(array('lig', 'ig', 'els', "\u{f6}st", 'fullt'));
            self::$etNot = self::prep(array(
                'h', 'iet', 'uit', 'fab', 'cit', 'dit', 'alit', 'ilit', 'mit', 'nit', 'pit', 'rit', 'sit', 'tit',
                'ivit', 'kvit', 'xit', 'kom', 'rak', 'pak', 'stak',
            ));
        }
    }

    /** et_condition ved cursor $cur: (non-v v not atlimit) and not among(...) */
    private function etCondition(array $w, $cur)
    {
        if ($cur < 3) {
            return false; // skal bruge non-v, v og mindst ét tegn mere (not atlimit)
        }
        if (isset(self::$v[$w[$cur - 1]]) || !isset(self::$v[$w[$cur - 2]])) {
            return false;
        }
        return self::longest($w, $cur, self::$etNot) === null;
    }

    public function stem($word)
    {
        $this->init();
        $w = self::chars(mb_strtolower($word, 'UTF-8'));
        $n = count($w);

        // mark_regions
        $p1 = $n;
        if ($n >= 3) {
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
                    if ($p1 < 3) {
                        $p1 = 3;
                    }
                }
            }
        }

        // main_suffix
        if ($n >= $p1) {
            $m = self::longest($w, $n, self::$main, $p1);
            if ($m !== null) {
                $cur = $n - self::len($m);
                if ($m === 's') {
                    if ($cur >= 2 && $w[$cur - 2] === 'e' && $w[$cur - 1] === 't' && $this->etCondition($w, $cur - 2)) {
                        $n = $cur - 2; // 'et' + 's' fjernes
                    } elseif ($cur >= 1 && isset(self::$sEnding[$w[$cur - 1]])) {
                        $n = $cur;
                    }
                } elseif ($m === 'et') {
                    if ($this->etCondition($w, $cur)) {
                        $n = $cur;
                    }
                } else {
                    $n = $cur;
                }
            }
        }
        // consonant_pair
        if ($n >= $p1 && $n - 2 >= $p1 && self::longest($w, $n, self::$pair, $p1) !== null) {
            $n -= 1;
        }
        // other_suffix
        if ($n >= $p1) {
            $m = self::longest($w, $n, self::$other, $p1);
            if ($m !== null) {
                $cur = $n - self::len($m);
                if ($m === "\u{f6}st") {
                    if ($cur >= 1 && isset(self::$ostEnding[$w[$cur - 1]])) {
                        $n -= 1;
                    }
                } elseif ($m === 'fullt') {
                    $n -= 1;
                } else {
                    $n = $cur;
                }
            }
        }
        return implode('', array_slice($w, 0, $n));
    }
}

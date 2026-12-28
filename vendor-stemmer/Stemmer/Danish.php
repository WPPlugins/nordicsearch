<?php
/**
 * Dansk Snowball-stemmer efter Snowball 3.1.0 (danish.sbl). Omskrevet fra wamania/php-stemmer 4.0.0
 * (MIT, se ../LICENSE), så resultatet er identisk med PyStemmer 3.1.0. Se ../PATCHES.txt.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class Danish extends Snowball
{
    private static $v = array('a' => 1, 'e' => 1, 'i' => 1, 'o' => 1, 'u' => 1, 'y' => 1, "\u{e5}" => 1, "\u{e6}" => 1, "\u{f8}" => 1);
    private static $sEnding = array('a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'j' => 1, 'k' => 1, 'l' => 1,
        'm' => 1, 'n' => 1, 'o' => 1, 'p' => 1, 'r' => 1, 't' => 1, 'v' => 1, 'y' => 1, 'z' => 1, "\u{e5}" => 1, "'" => 1);
    private static $undoubleC = array('b' => 1, 'd' => 1, 'f' => 1, 'g' => 1, 'k' => 1, 'l' => 1, 'm' => 1, 'n' => 1, 'p' => 1, 'r' => 1, 's' => 1, 't' => 1);
    private static $main = null;
    private static $pair = null;
    private static $other = null;

    private function init()
    {
        if (self::$main === null) {
            self::$main = self::prep(array(
                'hed', 'ethed', 'ered', 'e', 'erede', 'ende', 'erende', 'ene', 'erne', 'ere',
                'en', 'heden', 'eren', 'er', 'heder', 'erer', 's', 'heds', 'es', 'endes',
                'erendes', 'enes', 'ernes', 'eres', 'ens', 'hedens', 'erens', 'ers', 'ets',
                'erets', 'et', 'eret',
            ));
            self::$pair = self::prep(array('gd', 'dt', 'gt', 'kt'));
            self::$other = self::prep(array('ig', 'lig', 'elig', 'els', "l\u{f8}st"));
        }
    }

    public function stem($word)
    {
        $this->init();
        $w = self::chars(mb_strtolower($word, 'UTF-8'));
        $n = count($w);
        if ($n < 3) {
            return implode('', $w);
        }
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
        if ($p1 < 3) {
            $p1 = 3;
        }

        // main_suffix
        if ($n >= $p1) {
            $m = self::longest($w, $n, self::$main, $p1);
            if ($m !== null) {
                $cur = $n - self::len($m);
                if ($m !== 's') {
                    $n = $cur;
                } elseif ($cur >= 1 && isset(self::$sEnding[$w[$cur - 1]])) {
                    $n = $cur;
                }
            }
        }
        // consonant_pair
        $n = $this->consonantPair($w, $n, $p1);
        // other_suffix
        if ($n >= 4 && $w[$n - 4] === 'i' && $w[$n - 3] === 'g' && $w[$n - 2] === 's' && $w[$n - 1] === 't') {
            $n -= 2; // ['st'] 'ig' delete
        }
        if ($n >= $p1) {
            $m = self::longest($w, $n, self::$other, $p1);
            if ($m !== null) {
                if ($m === "l\u{f8}st") {
                    $n -= 1; // løst -> løs
                } else {
                    $n -= self::len($m);
                    $n = $this->consonantPair($w, $n, $p1);
                }
            }
        }
        // undouble
        if ($n > $p1 && $n >= 2 && isset(self::$undoubleC[$w[$n - 1]]) && $w[$n - 2] === $w[$n - 1]) {
            $n -= 1;
        }
        return implode('', array_slice($w, 0, $n));
    }

    private function consonantPair(array $w, $n, $p1)
    {
        if ($n >= $p1 && $n > 0 && self::longest($w, $n, self::$pair, $p1) !== null) {
            return $n - 1;
        }
        return $n;
    }
}

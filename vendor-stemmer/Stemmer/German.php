<?php
/**
 * Tysk Snowball-stemmer efter Snowball 3.1.0 (german.sbl, inkl. ae/oe/ue-foldning og -et-reglen).
 * Omskrevet fra wamania/php-stemmer 4.0.0 (MIT, se ../LICENSE), så resultatet er identisk med PyStemmer 3.1.0.
 * Se ../PATCHES.txt.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class German extends Snowball
{
    private static $v = array('a' => 1, 'e' => 1, 'i' => 1, 'o' => 1, 'u' => 1, 'y' => 1, "\u{e4}" => 1, "\u{f6}" => 1, "\u{fc}" => 1);
    private static $etEnding = array('d' => 1, 'f' => 1, 'g' => 1, 'k' => 1, 'l' => 1, 'm' => 1, 'n' => 1, 'r' => 1, 's' => 1, 't' => 1, 'U' => 1, 'z' => 1, "\u{e4}" => 1);
    private static $sEnding = array('b' => 1, 'd' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'k' => 1, 'l' => 1, 'm' => 1, 'n' => 1, 'r' => 1, 't' => 1);
    private static $stEnding = array('b' => 1, 'd' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'k' => 1, 'l' => 1, 'm' => 1, 'n' => 1, 't' => 1);
    private static $l1 = null;
    private static $l2 = null;
    private static $l3 = null;
    private static $l3b = null;
    private static $noEt = null;

    private function init()
    {
        if (self::$l1 === null) {
            self::$l1 = self::prep(array('em', 'ern', 'er', 'erin', 'erinnen', 'e', 'en', 'es', 's', 'ln', 'lns'));
            self::$l2 = self::prep(array('en', 'er', 'est', 'st', 'et'));
            self::$l3 = self::prep(array('end', 'ung', 'ig', 'ik', 'isch', 'lich', 'heit', 'keit'));
            self::$l3b = self::prep(array('lich', 'ig'));
            self::$noEt = self::prep(array('geordn', 'intern', 'plan', 'tick', 'tr'));
        }
    }

    public function stem($word)
    {
        $this->init();
        $w = self::chars(mb_strtolower($word, 'UTF-8'));
        $n = count($w);

        // prelude, del 1: u/y mellem vokaler -> U/Y
        for ($i = 0; $i + 2 < $n; $i++) {
            if (isset(self::$v[$w[$i]]) && ($w[$i + 1] === 'u' || $w[$i + 1] === 'y') && isset(self::$v[$w[$i + 2]])) {
                $w[$i + 1] = $w[$i + 1] === 'u' ? 'U' : 'Y';
            }
        }
        // prelude, del 2: ß -> ss, ae/oe/ue -> ä/ö/ü (men «qu» står urørt)
        $o = array();
        for ($i = 0; $i < $n;) {
            $c = $w[$i];
            $d = $i + 1 < $n ? $w[$i + 1] : '';
            if ($c === "\u{df}") {
                $o[] = 's';
                $o[] = 's';
                $i++;
            } elseif ($c === 'a' && $d === 'e') {
                $o[] = "\u{e4}";
                $i += 2;
            } elseif ($c === 'o' && $d === 'e') {
                $o[] = "\u{f6}";
                $i += 2;
            } elseif ($c === 'u' && $d === 'e') {
                $o[] = "\u{fc}";
                $i += 2;
            } elseif ($c === 'q' && $d === 'u') {
                $o[] = 'q';
                $o[] = 'u';
                $i += 2;
            } else {
                $o[] = $c;
                $i++;
            }
        }
        $w = $o;
        $n = count($w);

        // mark_regions
        $p1 = $n;
        $p2 = $n;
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
                    $i++;
                    $p1 = $i;
                    if ($p1 < 3) {
                        $p1 = 3;
                    }
                    while ($i < $n && !isset(self::$v[$w[$i]])) {
                        $i++;
                    }
                    if ($i < $n) {
                        $i++;
                        while ($i < $n && isset(self::$v[$w[$i]])) {
                            $i++;
                        }
                        if ($i < $n) {
                            $p2 = $i + 1;
                        }
                    }
                }
            }
        }

        // standard_suffix, trin 1
        $m = self::longest($w, $n, self::$l1);
        if ($m !== null) {
            $cur = $n - self::len($m);
            if ($p1 <= $cur) {
                switch ($m) {
                    case 'em':
                        if (!($cur >= 4 && $w[$cur - 4] === 's' && $w[$cur - 3] === 'y' && $w[$cur - 2] === 's' && $w[$cur - 1] === 't')) {
                            $n = $cur;
                        }
                        break;
                    case 'ern':
                    case 'er':
                    case 'erin':
                    case 'erinnen':
                        $n = $cur;
                        break;
                    case 'e':
                    case 'en':
                    case 'es':
                        $n = $cur;
                        // ['s'] 'nis': tegnet $w[$n-1] er 's', og de tre før det er n-i-s
                        if ($n >= 4 && $w[$n - 1] === 's' && $w[$n - 4] === 'n' && $w[$n - 3] === 'i' && $w[$n - 2] === 's') {
                            $n -= 1;
                        }
                        break;
                    case 's':
                        if ($cur >= 1 && isset(self::$sEnding[$w[$cur - 1]])) {
                            $n = $cur;
                        }
                        break;
                    case 'ln':
                    case 'lns':
                        $n = $cur;
                        $w[$n] = 'l';
                        $n++;
                        break;
                }
            }
        }

        // trin 2
        $m = self::longest($w, $n, self::$l2);
        if ($m !== null) {
            $cur = $n - self::len($m);
            if ($p1 <= $cur) {
                switch ($m) {
                    case 'en':
                    case 'er':
                    case 'est':
                        $n = $cur;
                        break;
                    case 'st':
                        if ($cur >= 1 && isset(self::$stEnding[$w[$cur - 1]]) && $cur - 1 - 3 >= 0) {
                            $n = $cur;
                        }
                        break;
                    case 'et':
                        if ($cur >= 1 && isset(self::$etEnding[$w[$cur - 1]])
                            && self::longest($w, $cur, self::$noEt) === null) {
                            $n = $cur;
                        }
                        break;
                }
            }
        }

        // trin 3
        $m = self::longest($w, $n, self::$l3);
        if ($m !== null) {
            $cur = $n - self::len($m);
            if ($p2 <= $cur) {
                switch ($m) {
                    case 'end':
                    case 'ung':
                        $n = $cur;
                        if ($n >= 2 && $w[$n - 2] === 'i' && $w[$n - 1] === 'g') {
                            $c2 = $n - 2;
                            if (!($c2 >= 1 && $w[$c2 - 1] === 'e') && $p2 <= $c2) {
                                $n = $c2;
                            }
                        }
                        break;
                    case 'ig':
                    case 'ik':
                    case 'isch':
                        if (!($cur >= 1 && $w[$cur - 1] === 'e')) {
                            $n = $cur;
                        }
                        break;
                    case 'lich':
                    case 'heit':
                        $n = $cur;
                        if ($n >= 2 && (($w[$n - 2] === 'e' && $w[$n - 1] === 'r') || ($w[$n - 2] === 'e' && $w[$n - 1] === 'n'))) {
                            if ($p1 <= $n - 2) {
                                $n -= 2;
                            }
                        }
                        break;
                    case 'keit':
                        $n = $cur;
                        $m2 = self::longest($w, $n, self::$l3b);
                        if ($m2 !== null) {
                            $c2 = $n - self::len($m2);
                            if ($p2 <= $c2) {
                                $n = $c2;
                            }
                        }
                        break;
                }
            }
        }

        // postlude
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $c = $w[$i];
            switch ($c) {
                case 'Y':
                    $c = 'y';
                    break;
                case 'U':
                    $c = 'u';
                    break;
                case "\u{e4}":
                    $c = 'a';
                    break;
                case "\u{f6}":
                    $c = 'o';
                    break;
                case "\u{fc}":
                    $c = 'u';
                    break;
            }
            $out .= $c;
        }
        return $out;
    }
}

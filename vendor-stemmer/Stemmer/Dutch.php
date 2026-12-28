<?php
/**
 * Hollandsk Snowball-stemmer (den klassiske, Porter-baserede "dutch_porter" fra Snowball 3.1.0), skrevet i samme stil som
 * Norwegian.php og identisk med PyStemmer 3.1.0 (algoritmen "dutch_porter", som src/motor.py bruger for nl). Se ../PATCHES.txt.
 *
 * Ordet er et array af UTF-8-tegn $w; cursoren i Snowballs backwards mode er slutindekset af det, der er tilbage.
 * Store Y og I er midlertidige markeringer (konsonant-y/i), som postludet gør små igen.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class Dutch extends Snowball
{
    private static $v = array('a' => 1, 'e' => 1, 'i' => 1, 'o' => 1, 'u' => 1, 'y' => 1, "\u{e8}" => 1);
    private static $vj = array('a' => 1, 'e' => 1, 'i' => 1, 'o' => 1, 'u' => 1, 'y' => 1, "\u{e8}" => 1, 'j' => 1);
    private static $vI = array('a' => 1, 'e' => 1, 'i' => 1, 'o' => 1, 'u' => 1, 'y' => 1, "\u{e8}" => 1, 'I' => 1);
    private static $acc = array(
        "\u{e4}" => 'a', "\u{e1}" => 'a', "\u{eb}" => 'e', "\u{e9}" => 'e', "\u{ef}" => 'i', "\u{ed}" => 'i',
        "\u{f6}" => 'o', "\u{f3}" => 'o', "\u{fc}" => 'u', "\u{fa}" => 'u',
    );
    private static $step1 = null;
    private static $step3 = null;

    private $w = array();
    private $p1 = 0;
    private $p2 = 0;
    private $eFound = false;

    private function init()
    {
        if (self::$step1 !== null) {
            return;
        }
        self::$step1 = self::prep(array('heden', 'en', 'ene', 's', 'se'));
        self::$step3 = self::prep(array('end', 'ing', 'ig', 'lijk', 'baar', 'bar'));
    }

    public function stem($word)
    {
        $this->init();
        $w = self::chars(mb_strtolower($word, 'UTF-8'));
        // prelude: fjern tegn med accent, og marker konsonant-y og -i med store bogstaver
        foreach ($w as $i => $c) {
            if (isset(self::$acc[$c])) {
                $w[$i] = self::$acc[$c];
            }
        }
        $n = count($w);
        if ($n && $w[0] === 'y') {
            $w[0] = 'Y';
        }
        for ($i = 0; $i < $n; $i++) {
            if (!isset(self::$v[$w[$i]])) {
                continue;
            }
            if ($i + 2 < $n && $w[$i + 1] === 'i' && isset(self::$v[$w[$i + 2]])) {
                $w[$i + 1] = 'I';
            } elseif ($i + 1 < $n && $w[$i + 1] === 'y') {
                $w[$i + 1] = 'Y';
            }
        }
        // mark_regions
        $p1 = $n;
        $p2 = $n;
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
        $this->w = $w;
        $this->p1 = $p1;
        $this->p2 = $p2;
        $this->eFound = false;
        $this->standardSuffix();
        // postlude
        $out = '';
        foreach ($this->w as $c) {
            $out .= $c === 'Y' ? 'y' : ($c === 'I' ? 'i' : $c);
        }
        return $out;
    }

    private function cut($from)
    {
        $this->w = array_slice($this->w, 0, $from);
    }

    private function undouble()
    {
        $n = count($this->w);
        if ($n >= 2 && $this->w[$n - 1] === $this->w[$n - 2] && in_array($this->w[$n - 1], array('k', 'd', 't'), true)) {
            $this->cut($n - 1);
        }
    }

    /** non-v for tegnet før position $at (false hvis der ikke er noget). */
    private function nonV($at, array $set)
    {
        return $at >= 1 && !isset($set[$this->w[$at - 1]]);
    }

    private function eEnding()
    {
        $this->eFound = false;
        $n = count($this->w);
        if ($n >= 1 && $this->w[$n - 1] === 'e' && $n - 1 >= $this->p1 && $this->nonV($n - 1, self::$v)) {
            $this->cut($n - 1);
            $this->eFound = true;
            $this->undouble();
        }
    }

    /** en_ending: gælder, når endelsen starter ved $at; R1, foregående tegn er konsonant og ikke "gem". */
    private function enEnding($at)
    {
        if ($at < $this->p1 || !$this->nonV($at, self::$v)) {
            return;
        }
        if ($at >= 3 && $this->w[$at - 3] === 'g' && $this->w[$at - 2] === 'e' && $this->w[$at - 1] === 'm') {
            return;
        }
        $this->cut($at);
        $this->undouble();
    }

    private function endsWith($s)
    {
        return self::endsAt($this->w, count($this->w), preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY));
    }

    private function standardSuffix()
    {
        $n = count($this->w);
        // step 1
        $m = self::longest($this->w, $n, self::$step1, 0);
        if ($m !== null) {
            $at = $n - strlen($m);
            if ($m === 'heden') {
                if ($at >= $this->p1) {
                    $this->w = array_merge(array_slice($this->w, 0, $at), array('h', 'e', 'i', 'd'));
                }
            } elseif ($m === 'en' || $m === 'ene') {
                $this->enEnding($at);
            } else {
                if ($at >= $this->p1 && $this->nonV($at, self::$vj)) {
                    $this->cut($at);
                }
            }
        }
        // step 2
        $this->eEnding();
        // step 3a
        $n = count($this->w);
        if ($this->endsWith('heid') && $n - 4 >= $this->p2 && !($n - 4 >= 1 && $this->w[$n - 5] === 'c')) {
            $this->cut($n - 4);
            $n = count($this->w);
            if ($this->endsWith('en')) {
                $this->enEnding($n - 2);
            }
        }
        // step 3b
        $n = count($this->w);
        $m = self::longest($this->w, $n, self::$step3, 0);
        if ($m !== null) {
            $at = $n - strlen($m);
            if ($m === 'end' || $m === 'ing') {
                if ($at >= $this->p2) {
                    $this->cut($at);
                    $n2 = count($this->w);
                    if ($this->endsWith('ig') && $n2 - 2 >= $this->p2 && !($n2 >= 3 && $this->w[$n2 - 3] === 'e')) {
                        $this->cut($n2 - 2);
                    } else {
                        $this->undouble();
                    }
                }
            } elseif ($m === 'ig') {
                if ($at >= $this->p2 && !($at >= 1 && $this->w[$at - 1] === 'e')) {
                    $this->cut($at);
                }
            } elseif ($m === 'lijk') {
                if ($at >= $this->p2) {
                    $this->cut($at);
                    $this->eEnding();
                }
            } elseif ($m === 'baar') {
                if ($at >= $this->p2) {
                    $this->cut($at);
                }
            } else { // bar
                if ($at >= $this->p2 && $this->eFound) {
                    $this->cut($at);
                }
            }
        }
        // step 4: dobbelt vokal
        $n = count($this->w);
        if ($n >= 4 && !isset(self::$vI[$this->w[$n - 1]])) {
            $a = $this->w[$n - 3];
            if ($a === $this->w[$n - 2] && ($a === 'a' || $a === 'e' || $a === 'o' || $a === 'u') && !isset(self::$v[$this->w[$n - 4]])) {
                array_splice($this->w, $n - 2, 1);
            }
        }
    }
}

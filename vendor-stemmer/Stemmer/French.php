<?php
/**
 * Fransk Snowball-stemmer efter Snowball 3.1.0 (algorithms/french.sbl, inkl. oux-reglen og undtagelserne par/col/tap/ni).
 * Omskrevet fra wamania/php-stemmer 4.0.0 (MIT, se ../LICENSE), så resultatet er identisk med PyStemmer 3.1.0.
 * Se ../PATCHES.txt. Elisionsreglen (c', qu' osv.) er udeladt: motorens tokens indeholder aldrig apostrof.
 *
 * Ordet er et array af UTF-8-tegn; cursoren $c er et indeks (backwards mode: slutindekset), $ket/$bra er
 * Snowballs slice-grænser. Procedurerne returnerer true/false som i Snowball, og ændringer i en fejlende gren
 * bevares (som i fail(...) i sbl-filen).
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class French extends Snowball
{
    private static $v = null;
    private static $keep = null;
    private static $ouxEnding = null;
    private static $std = null;
    private static $ement = null;
    private static $ite = null;
    private static $iv = null;
    private static $vv = null;
    private static $res = null;
    private static $dbl = null;

    private $w = array();
    private $c = 0;
    private $ket = 0;
    private $bra = 0;
    private $pV = 0;
    private $p1 = 0;
    private $p2 = 0;

    private function init()
    {
        if (self::$v !== null) {
            return;
        }
        $vowels = array('a', 'e', 'i', 'o', 'u', 'y', "\u{e2}", "\u{e0}", "\u{eb}", "\u{e9}", "\u{ea}", "\u{e8}", "\u{ef}", "\u{ee}", "\u{f4}", "\u{fb}", "\u{f9}");
        self::$v = array_fill_keys($vowels, 1);
        self::$keep = array_fill_keys(array('a', 'i', 'o', 'u', "\u{e8}", 's'), 1);
        self::$ouxEnding = array_fill_keys(array('b', 'h', 'j', 'l', 'n', 'p'), 1);
        self::$std = self::prep(array(
            'ance', 'iqUe', 'isme', 'able', 'iste', 'eux', 'ances', 'iqUes', 'ismes', 'ables', 'istes',
            'atrice', 'ateur', 'ation', 'atrices', 'ateurs', 'ations', 'logie', 'logies',
            'usion', 'ution', 'usions', 'utions', 'ence', 'ences', 'ement', 'ements',
            "it\u{e9}", "it\u{e9}s", 'if', 'ive', 'ifs', 'ives', 'eaux', 'aux', 'oux', 'euse', 'euses',
            'issement', 'issements', 'amment', 'emment', 'ment', 'ments',
        ));
        self::$ement = self::prep(array('iv', 'eus', 'abl', 'iqU', "i\u{e8}r", "I\u{e8}r"));
        self::$ite = self::prep(array('abil', 'ic', 'iv'));
        self::$iv = self::prep(array(
            "\u{ee}mes", "\u{ee}t", "\u{ee}tes", 'i', 'ie', 'ies', 'ir', 'ira', 'irai',
            'iraIent', 'irais', 'irait', 'iras', 'irent', 'irez', 'iriez',
            'irions', 'irons', 'iront', 'is', 'issaIent', 'issais', 'issait',
            'issant', 'issante', 'issantes', 'issants', 'isse', 'issent', 'isses',
            'issez', 'issiez', 'issions', 'issons', 'it',
        ));
        self::$vv = self::prep(array(
            'ions',
            "\u{e9}", "\u{e9}e", "\u{e9}es", "\u{e9}s", "\u{e8}rent", 'er', 'era', 'erai',
            'eraIent', 'erais', 'erait', 'eras', 'erez', 'eriez', 'erions',
            'erons', 'eront', 'ez', 'iez',
            "\u{e2}mes", "\u{e2}t", "\u{e2}tes", 'a', 'ai', 'aIent', 'ait', 'ant',
            'ante', 'antes', 'ants', 'as', 'asse', 'assent', 'asses', 'assiez',
            'assions',
            'ais', 'aise', 'aises', 'eais',
        ));
        self::$res = self::prep(array('ion', 'ier', "i\u{e8}re", 'Ier', "I\u{e8}re", 'e'));
        self::$dbl = self::prep(array('enn', 'onn', 'ett', 'ell', 'eill'));
    }

    private function isV($ch)
    {
        return isset(self::$v[$ch]);
    }

    /** gopast: indekset efter første tegn fra $i med (ikke-)vokal-egenskab, ellers -1. */
    private function gopast($i, $vowel)
    {
        $n = count($this->w);
        for (; $i < $n; $i++) {
            if ($this->isV($this->w[$i]) === $vowel) {
                return $i + 1;
            }
        }
        return -1;
    }

    private function del()
    {
        $len = $this->ket - $this->bra;
        array_splice($this->w, $this->bra, $len);
        if ($this->c >= $this->ket) {
            $this->c -= $len;
        } elseif ($this->c > $this->bra) {
            $this->c = $this->bra;
        }
    }

    private function repl($s)
    {
        $new = self::chars($s);
        $len = $this->ket - $this->bra;
        $adj = count($new) - $len;
        array_splice($this->w, $this->bra, $len, $new);
        if ($this->c >= $this->ket) {
            $this->c += $adj;
        } elseif ($this->c > $this->bra) {
            $this->c = $this->bra;
        }
        $this->ket = $this->bra + count($new);
    }

    /** [substring] among(...) i backwards mode: længste endelse; sætter ket/bra og flytter cursoren. */
    private function sub(array $list, $lb = 0)
    {
        $m = self::longest($this->w, $this->c, $list, $lb);
        if ($m === null) {
            return null;
        }
        $this->ket = $this->c;
        $this->c -= self::len($m);
        $this->bra = $this->c;
        return $m;
    }

    /** ['xy'] i backwards mode: matcher endelsen, sætter ket/bra og flytter cursoren. */
    private function lit($s)
    {
        $chars = self::chars($s);
        if (!self::endsAt($this->w, $this->c, $chars)) {
            return false;
        }
        $this->ket = $this->c;
        $this->c -= count($chars);
        $this->bra = $this->c;
        return true;
    }

    private function r2()
    {
        return $this->p2 <= $this->c;
    }

    private function r1()
    {
        return $this->p1 <= $this->c;
    }

    private function rv()
    {
        return $this->pV <= $this->c;
    }

    private function prelude()
    {
        $i = 0;
        while ($i < count($this->w)) {
            if ($this->preludeAt($i)) {
                continue;
            }
            $i++;
        }
    }

    private function preludeAt($i)
    {
        $w = &$this->w;
        $n = count($w);
        $ch = $w[$i];
        if ($this->isV($ch) && $i + 1 < $n) {
            $x = $w[$i + 1];
            if ($x === 'u' && $i + 2 < $n && $this->isV($w[$i + 2])) {
                $w[$i + 1] = 'U';
                return true;
            }
            if ($x === 'i' && $i + 2 < $n && $this->isV($w[$i + 2])) {
                $w[$i + 1] = 'I';
                return true;
            }
            if ($x === 'y') {
                $w[$i + 1] = 'Y';
                return true;
            }
        }
        if ($ch === "\u{eb}") {
            array_splice($w, $i, 1, array('H', 'e'));
            return true;
        }
        if ($ch === "\u{ef}") {
            array_splice($w, $i, 1, array('H', 'i'));
            return true;
        }
        if ($ch === 'y' && $i + 1 < $n && $this->isV($w[$i + 1])) {
            $w[$i] = 'Y';
            return true;
        }
        if ($ch === 'q' && $i + 1 < $n && $w[$i + 1] === 'u') {
            $w[$i + 1] = 'U';
            return true;
        }
        return false;
    }

    private function markRegions()
    {
        $w = $this->w;
        $n = count($w);
        $this->pV = $n;
        $this->p1 = $n;
        $this->p2 = $n;

        if ($n >= 3 && $this->isV($w[0]) && $this->isV($w[1])) {
            $this->pV = 3;
        } elseif ($n >= 3 && ($w[0] . $w[1] . $w[2] === 'par' || $w[0] . $w[1] . $w[2] === 'col' || $w[0] . $w[1] . $w[2] === 'tap')) {
            $this->pV = 3;
        } elseif ($n >= 3 && $w[0] === 'n' && $w[1] === 'i' && $this->isV($w[2])) {
            $this->pV = 3; // among-betingelsen (v) flytter cursoren forbi vokalen
        } else {
            for ($i = 1; $i < $n; $i++) {
                if ($this->isV($w[$i])) {
                    $this->pV = $i + 1;
                    break;
                }
            }
        }

        $a = $this->gopast(0, true);
        if ($a >= 0) {
            $b = $this->gopast($a, false);
            if ($b >= 0) {
                $this->p1 = $b;
                $a = $this->gopast($b, true);
                if ($a >= 0) {
                    $b = $this->gopast($a, false);
                    if ($b >= 0) {
                        $this->p2 = $b;
                    }
                }
            }
        }
    }

    private function standardSuffix()
    {
        $m = $this->sub(self::$std);
        if ($m === null) {
            return false;
        }
        switch ($m) {
            case 'ance':
            case 'iqUe':
            case 'isme':
            case 'able':
            case 'iste':
            case 'eux':
            case 'ances':
            case 'iqUes':
            case 'ismes':
            case 'ables':
            case 'istes':
                if (!$this->r2()) {
                    return false;
                }
                $this->del();
                return true;

            case 'atrice':
            case 'ateur':
            case 'ation':
            case 'atrices':
            case 'ateurs':
            case 'ations':
                if (!$this->r2()) {
                    return false;
                }
                $this->del();
                if ($this->lit('ic')) {
                    if ($this->r2()) {
                        $this->del();
                    } else {
                        $this->repl('iqU');
                    }
                }
                return true;

            case 'logie':
            case 'logies':
                if (!$this->r2()) {
                    return false;
                }
                $this->repl('log');
                return true;

            case 'usion':
            case 'ution':
            case 'usions':
            case 'utions':
                if (!$this->r2()) {
                    return false;
                }
                $this->repl('u');
                return true;

            case 'ence':
            case 'ences':
                if (!$this->r2()) {
                    return false;
                }
                $this->repl('ent');
                return true;

            case 'ement':
            case 'ements':
                if (!$this->rv()) {
                    return false;
                }
                $this->del();
                $m2 = $this->sub(self::$ement);
                if ($m2 === 'iv') {
                    if ($this->r2()) {
                        $this->del();
                        if ($this->lit('at') && $this->r2()) {
                            $this->del();
                        }
                    }
                } elseif ($m2 === 'eus') {
                    if ($this->r2()) {
                        $this->del();
                    } elseif ($this->r1()) {
                        $this->repl('eux');
                    }
                } elseif ($m2 === 'abl' || $m2 === 'iqU') {
                    if ($this->r2()) {
                        $this->del();
                    }
                } elseif ($m2 !== null) {
                    if ($this->rv()) {
                        $this->repl('i');
                    }
                }
                return true;

            case "it\u{e9}":
            case "it\u{e9}s":
                if (!$this->r2()) {
                    return false;
                }
                $this->del();
                $m2 = $this->sub(self::$ite);
                if ($m2 === 'abil') {
                    if ($this->r2()) {
                        $this->del();
                    } else {
                        $this->repl('abl');
                    }
                } elseif ($m2 === 'ic') {
                    if ($this->r2()) {
                        $this->del();
                    } else {
                        $this->repl('iqU');
                    }
                } elseif ($m2 === 'iv') {
                    if ($this->r2()) {
                        $this->del();
                    }
                }
                return true;

            case 'if':
            case 'ive':
            case 'ifs':
            case 'ives':
                if (!$this->r2()) {
                    return false;
                }
                $this->del();
                if ($this->lit('at') && $this->r2()) {
                    $this->del();
                    if ($this->lit('ic')) {
                        if ($this->r2()) {
                            $this->del();
                        } else {
                            $this->repl('iqU');
                        }
                    }
                }
                return true;

            case 'eaux':
                $this->repl('eau');
                return true;

            case 'aux':
                if (!$this->r1()) {
                    return false;
                }
                $this->repl('al');
                return true;

            case 'oux':
                if ($this->c >= 1 && isset(self::$ouxEnding[$this->w[$this->c - 1]])) {
                    $this->repl('ou');
                    return true;
                }
                return false;

            case 'euse':
            case 'euses':
                if ($this->r2()) {
                    $this->del();
                    return true;
                }
                if ($this->r1()) {
                    $this->repl('eux');
                    return true;
                }
                return false;

            case 'issement':
            case 'issements':
                if ($this->r1() && $this->c >= 1 && !$this->isV($this->w[$this->c - 1])) {
                    $this->c--;
                    $this->del();
                    return true;
                }
                return false;

            case 'amment':
                if ($this->rv()) {
                    $this->repl('ant');
                }
                return false;

            case 'emment':
                if ($this->rv()) {
                    $this->repl('ent');
                }
                return false;

            case 'ment':
            case 'ments':
                if ($this->c >= 1 && $this->isV($this->w[$this->c - 1]) && $this->pV <= $this->c - 1) {
                    $this->del();
                }
                return false;
        }
        return false;
    }

    private function iVerbSuffix()
    {
        if ($this->c < $this->pV) {
            return false;
        }
        $m = $this->sub(self::$iv, $this->pV);
        if ($m === null) {
            return false;
        }
        // not 'H' non-v delete (tegnene skal ligge inden for RV)
        if ($this->c - 1 < $this->pV) {
            return false;
        }
        $x = $this->w[$this->c - 1];
        if ($x === 'H' || $this->isV($x)) {
            return false;
        }
        $this->c--;
        $this->del();
        return true;
    }

    private function verbSuffix()
    {
        if ($this->c < $this->pV) {
            return false;
        }
        $m = $this->sub(self::$vv, $this->pV);
        if ($m === null) {
            return false;
        }
        switch ($m) {
            case 'ions':
                if (!$this->r2()) {
                    return false;
                }
                $this->del();
                return true;

            case "\u{e9}":
            case "\u{e9}e":
            case "\u{e9}es":
            case "\u{e9}s":
            case "\u{e8}rent":
            case 'er':
            case 'era':
            case 'erai':
            case 'eraIent':
            case 'erais':
            case 'erait':
            case 'eras':
            case 'erez':
            case 'eriez':
            case 'erions':
            case 'erons':
            case 'eront':
            case 'ez':
            case 'iez':
            case 'eais':
                $this->del();
                return true;

            case "\u{e2}mes":
            case "\u{e2}t":
            case "\u{e2}tes":
            case 'a':
            case 'ai':
            case 'aIent':
            case 'ait':
            case 'ant':
            case 'ante':
            case 'antes':
            case 'ants':
            case 'as':
            case 'asse':
            case 'assent':
            case 'asses':
            case 'assiez':
            case 'assions':
                if ($this->c >= 1 && $this->w[$this->c - 1] === 'e' && $this->pV <= $this->c - 1) {
                    $this->bra = $this->c - 1;
                }
                $this->del();
                return true;

            case 'ais':
            case 'aise':
            case 'aises':
                if (self::endsAt($this->w, $this->c, array('a', 'l')) && $this->c - 2 === 1) {
                    return false;
                }
                if (self::endsAt($this->w, $this->c, array('a', 'u', 'v'))) {
                    return false;
                }
                if (self::endsAt($this->w, $this->c, array("\u{e9}", 'p', 'l'))) {
                    return false;
                }
                $this->del();
                return true;
        }
        return false;
    }

    private function residualSuffix()
    {
        $n = count($this->w);
        if ($n >= 1 && $this->w[$n - 1] === 's') {
            $c = $n - 1;
            if (($c >= 2 && $this->w[$c - 2] === 'H' && $this->w[$c - 1] === 'i')
                || ($c >= 1 && !isset(self::$keep[$this->w[$c - 1]]))) {
                array_pop($this->w);
            }
        }
        $this->c = count($this->w);
        if ($this->c < $this->pV) {
            return;
        }
        $m = $this->sub(self::$res, $this->pV);
        if ($m === null) {
            return;
        }
        if ($m === 'ion') {
            if ($this->r2() && $this->c - 1 >= $this->pV && ($this->w[$this->c - 1] === 's' || $this->w[$this->c - 1] === 't')) {
                $this->c--;
                $this->del();
            }
        } elseif ($m === 'e') {
            $this->del();
        } else {
            $this->repl('i');
        }
    }

    private function end()
    {
        $this->c = count($this->w);
    }

    public function stem($word)
    {
        $this->init();
        $this->w = self::chars(mb_strtolower($word, 'UTF-8'));
        if (!$this->w) {
            return '';
        }
        $this->prelude();
        $this->markRegions();

        $this->end();
        $ok = $this->standardSuffix();
        if (!$ok) {
            $this->end();
            $ok = $this->iVerbSuffix();
        }
        if (!$ok) {
            $this->end();
            $ok = $this->verbSuffix();
        }
        if ($ok) {
            $n = count($this->w);
            if ($n > 0 && $this->w[$n - 1] === 'Y') {
                $this->w[$n - 1] = 'i';
            } elseif ($n > 0 && $this->w[$n - 1] === "\u{e7}") {
                $this->w[$n - 1] = 'c';
            }
        } else {
            $this->residualSuffix();
        }

        // un_double
        $this->end();
        if (self::longest($this->w, $this->c, self::$dbl) !== null) {
            array_pop($this->w);
        }

        // un_accent
        $i = count($this->w);
        $e = $i;
        while ($i > 0 && !$this->isV($this->w[$i - 1])) {
            $i--;
        }
        if ($e - $i >= 1 && $i >= 1 && ($this->w[$i - 1] === "\u{e9}" || $this->w[$i - 1] === "\u{e8}")) {
            $this->w[$i - 1] = 'e';
        }

        // postlude
        $out = array();
        $n = count($this->w);
        for ($i = 0; $i < $n; $i++) {
            $ch = $this->w[$i];
            if ($ch === 'H') {
                if ($i + 1 < $n && $this->w[$i + 1] === 'e') {
                    $out[] = "\u{eb}";
                    $i++;
                } elseif ($i + 1 < $n && $this->w[$i + 1] === 'i') {
                    $out[] = "\u{ef}";
                    $i++;
                }
            } elseif ($ch === 'I') {
                $out[] = 'i';
            } elseif ($ch === 'U') {
                $out[] = 'u';
            } elseif ($ch === 'Y') {
                $out[] = 'y';
            } else {
                $out[] = $ch;
            }
        }
        return implode('', $out);
    }
}

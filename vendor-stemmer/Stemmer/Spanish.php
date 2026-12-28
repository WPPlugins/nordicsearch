<?php
/**
 * Spansk Snowball-stemmer efter Snowball 3.1.0 (algorithms/spanish.sbl), skrevet i samme stil som French.php og Norwegian.php
 * og identisk med PyStemmer 3.1.0. Se ../PATCHES.txt.
 *
 * Endelserne er skrevet med Snowballs stringdefs ({a'} = a med akut osv.), som oversaettes i init(), saa filen er ren ASCII.
 * Ordet er et array af UTF-8-tegn; cursoren $c er slutindekset (backwards mode). Procedurerne returnerer true/false
 * som i Snowball.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class Spanish extends Snowball
{
    private static $v = null;
    private static $pron = null;
    private static $pron2 = null;
    private static $std = null;
    private static $stdKind = null;
    private static $sub1 = null;
    private static $sub2 = null;
    private static $sub3 = null;
    private static $yv = null;
    private static $verbG = null;
    private static $verb = null;
    private static $res = null;

    private $w = array();
    private $pV = 0;
    private $p1 = 0;
    private $p2 = 0;

    /** Snowball-stringdefs -> UTF-8. */
    private static function t($s)
    {
        return strtr($s, array("{a'}" => "\u{e1}", "{e'}" => "\u{e9}", "{i'}" => "\u{ed}", "{o'}" => "\u{f3}", "{u'}" => "\u{fa}", '{u"}' => "\u{fc}"));
    }

    private static function words($s)
    {
        return explode(' ', self::t($s));
    }

    private function init()
    {
        if (self::$v !== null) {
            return;
        }
        self::$v = array_fill_keys(self::words("a e i o u {a'} {e'} {i'} {o'} {u'} {u\"}"), 1);
        self::$pron = self::prep(self::words('me se sela selo selas selos la le lo las les los nos'));
        self::$pron2 = self::prep(self::words("i{e'}ndo {a'}ndo {a'}r {e'}r {i'}r ando iendo ar er ir yendo"));
        // 1 = slet i R2; 2 = slet i R2 (+ ic); 3 = log; 4 = u; 5 = ente; 6 = amente; 7 = mente; 8 = idad; 9 = iva/ivo
        $kinds = array(
            1 => 'anza anzas ico ica icos icas ismo ismos able ables ible ibles ista istas oso osa osos osas amiento amientos imiento imientos',
            2 => "adora ador aci{o'}n acion adoras adores aciones ante antes ancia ancias",
            3 => "log{i'}a log{i'}as",
            4 => "uci{o'}n ucion uciones",
            5 => 'encia encias',
            6 => 'amente',
            7 => 'mente',
            8 => 'idad idades',
            9 => 'iva ivo ivas ivos',
        );
        $all = array();
        self::$stdKind = array();
        foreach ($kinds as $k => $list) {
            foreach (self::words($list) as $s) {
                $all[] = $s;
                self::$stdKind[$s] = $k;
            }
        }
        self::$std = self::prep($all);
        self::$sub1 = self::prep(array('iv', 'os', 'ic', 'ad'));
        self::$sub2 = self::prep(array('ante', 'able', 'ible'));
        self::$sub3 = self::prep(array('abil', 'ic', 'iv'));
        self::$yv = self::prep(self::words("ya ye yan yen yeron yendo yo y{o'} yas yes yais yamos"));
        self::$verbG = array_fill_keys(self::words("en es {e'}is emos"), 1);
        $verb = self::words(
            "en es {e'}is emos " .
            "ar{i'}an ar{i'}as ar{a'}n ar{a'}s ar{i'}ais ar{i'}a ar{e'}is ar{i'}amos aremos ar{a'} ar{e'} " .
            "er{i'}an er{i'}as er{a'}n er{a'}s er{i'}ais er{i'}a er{e'}is er{i'}amos eremos er{a'} er{e'} " .
            "ir{i'}an ir{i'}as ir{a'}n ir{a'}s ir{i'}ais ir{i'}a ir{e'}is ir{i'}amos iremos ir{a'} ir{e'} " .
            "aba ada ida {i'}a ara iera ad ed id ase iese aste iste an aban {i'}an aran ieran asen iesen aron ieron " .
            "ado ido ando iendo i{o'} ar er ir as abas adas idas {i'}as aras ieras ases ieses {i'}s {a'}is abais " .
            "{i'}ais arais ierais aseis ieseis asteis isteis ados idos amos {a'}bamos {i'}amos imos {a'}ramos " .
            "i{e'}ramos i{e'}semos {a'}semos"
        );
        self::$verb = self::prep($verb);
        self::$res = self::prep(self::words("os a o {a'} {i'} {o'} e {e'}"));
    }

    private function r1($c)
    {
        return $this->p1 <= $c;
    }

    private function r2($c)
    {
        return $this->p2 <= $c;
    }

    private function rv($c)
    {
        return $this->pV <= $c;
    }

    /** Sletter $w[$from..$to). */
    private function del($from, $to)
    {
        array_splice($this->w, $from, $to - $from);
    }

    private function isV($i)
    {
        return isset($this->w[$i]) && isset(self::$v[$this->w[$i]]);
    }

    private function markRegions()
    {
        $n = count($this->w);
        $this->pV = $n;
        $this->p1 = $n;
        $this->p2 = $n;

        // pV
        $c = 0;
        $ok = false;
        if ($n >= 1 && $this->isV(0)) {
            // v (non-v gopast v) or (v gopast non-v)
            if ($n >= 2 && !$this->isV(1)) {
                $c = 2;
                while ($c < $n && !$this->isV($c)) {
                    $c++;
                }
                if ($c < $n) {
                    $c++;
                    $ok = true;
                }
            } elseif ($n >= 2 && $this->isV(1)) {
                $c = 2;
                while ($c < $n && $this->isV($c)) {
                    $c++;
                }
                if ($c < $n) {
                    $c++;
                    $ok = true;
                }
            }
        } elseif ($n >= 1) {
            // non-v (non-v gopast v) or (v next)
            if ($n >= 2 && !$this->isV(1)) {
                $c = 2;
                while ($c < $n && !$this->isV($c)) {
                    $c++;
                }
                if ($c < $n) {
                    $c++;
                    $ok = true;
                }
            } elseif ($n >= 3 && $this->isV(1)) {
                $c = 3;
                $ok = true;
            }
        }
        if ($ok) {
            $this->pV = $c;
        }

        // p1 og p2
        $c = 0;
        while ($c < $n && !$this->isV($c)) {
            $c++;
        }
        if ($c >= $n) {
            return;
        }
        $c++;
        while ($c < $n && $this->isV($c)) {
            $c++;
        }
        if ($c >= $n) {
            return;
        }
        $c++;
        $this->p1 = $c;
        while ($c < $n && !$this->isV($c)) {
            $c++;
        }
        if ($c >= $n) {
            return;
        }
        $c++;
        while ($c < $n && $this->isV($c)) {
            $c++;
        }
        if ($c >= $n) {
            return;
        }
        $this->p2 = $c + 1;
    }

    private function attachedPronoun()
    {
        $n = count($this->w);
        $p = self::longest($this->w, $n, self::$pron);
        if ($p === null) {
            return;
        }
        $bra = $n - self::len($p);
        $m = self::longest($this->w, $bra, self::$pron2);
        if ($m === null) {
            return;
        }
        $start = $bra - self::len($m);
        if (!$this->rv($start)) {
            return;
        }
        if ($m === self::t("i{e'}ndo")) {
            array_splice($this->w, $start, $n - $start, array('i', 'e', 'n', 'd', 'o'));
        } elseif ($m === self::t("{a'}ndo")) {
            array_splice($this->w, $start, $n - $start, array('a', 'n', 'd', 'o'));
        } elseif ($m === self::t("{a'}r")) {
            array_splice($this->w, $start, $n - $start, array('a', 'r'));
        } elseif ($m === self::t("{e'}r")) {
            array_splice($this->w, $start, $n - $start, array('e', 'r'));
        } elseif ($m === self::t("{i'}r")) {
            array_splice($this->w, $start, $n - $start, array('i', 'r'));
        } elseif ($m === 'yendo') {
            if ($start >= 1 && $this->w[$start - 1] === 'u') {
                $this->del($bra, $n);
            }
        } else {
            $this->del($bra, $n);
        }
    }

    private function standardSuffix()
    {
        $n = count($this->w);
        $m = self::longest($this->w, $n, self::$std);
        if ($m === null) {
            return false;
        }
        $s = $n - self::len($m);
        $k = self::$stdKind[$m];
        switch ($k) {
            case 1:
                if (!$this->r2($s)) {
                    return false;
                }
                $this->del($s, $n);
                return true;
            case 2:
                if (!$this->r2($s)) {
                    return false;
                }
                $this->del($s, $n);
                if ($s >= 2 && $this->w[$s - 2] === 'i' && $this->w[$s - 1] === 'c' && $this->r2($s - 2)) {
                    $this->del($s - 2, $s);
                }
                return true;
            case 3:
            case 4:
            case 5:
                if (!$this->r2($s)) {
                    return false;
                }
                $rep = array(3 => array('l', 'o', 'g'), 4 => array('u'), 5 => array('e', 'n', 't', 'e'));
                array_splice($this->w, $s, $n - $s, $rep[$k]);
                return true;
            case 6:
                if (!$this->r1($s)) {
                    return false;
                }
                $this->del($s, $n);
                $x = self::longest($this->w, $s, self::$sub1);
                if ($x !== null) {
                    $t = $s - self::len($x);
                    if ($this->r2($t)) {
                        $this->del($t, $s);
                        if ($x === 'iv' && $t >= 2 && $this->w[$t - 2] === 'a' && $this->w[$t - 1] === 't' && $this->r2($t - 2)) {
                            $this->del($t - 2, $t);
                        }
                    }
                }
                return true;
            case 7:
            case 8:
                if (!$this->r2($s)) {
                    return false;
                }
                $this->del($s, $n);
                $x = self::longest($this->w, $s, 7 === $k ? self::$sub2 : self::$sub3);
                if ($x !== null) {
                    $t = $s - self::len($x);
                    if ($this->r2($t)) {
                        $this->del($t, $s);
                    }
                }
                return true;
            case 9:
                if (!$this->r2($s)) {
                    return false;
                }
                $this->del($s, $n);
                if ($s >= 2 && $this->w[$s - 2] === 'a' && $this->w[$s - 1] === 't' && $this->r2($s - 2)) {
                    $this->del($s - 2, $s);
                }
                return true;
        }
        return false;
    }

    private function yVerbSuffix()
    {
        $n = count($this->w);
        $m = self::longest($this->w, $n, self::$yv, $this->pV);
        if ($m === null) {
            return false;
        }
        $s = $n - self::len($m);
        if ($s >= 1 && $this->w[$s - 1] === 'u') {
            $this->del($s, $n);
            return true;
        }
        return false;
    }

    private function verbSuffix()
    {
        $n = count($this->w);
        $m = self::longest($this->w, $n, self::$verb, $this->pV);
        if ($m === null) {
            return false;
        }
        $s = $n - self::len($m);
        if (isset(self::$verbG[$m]) && $s >= 2 && $this->w[$s - 1] === 'u' && $this->w[$s - 2] === 'g') {
            $s--;
        }
        $this->del($s, $n);
        return true;
    }

    private function residualSuffix()
    {
        $n = count($this->w);
        $m = self::longest($this->w, $n, self::$res);
        if ($m === null) {
            return;
        }
        $s = $n - self::len($m);
        if (!$this->rv($s)) {
            return;
        }
        $this->del($s, $n);
        if (($m === 'e' || $m === "\u{e9}") && $s >= 2 && $this->w[$s - 1] === 'u' && $this->w[$s - 2] === 'g' && $this->rv($s - 1)) {
            $this->del($s - 1, $s);
        }
    }

    public function stem($word)
    {
        $this->init();
        $this->w = self::chars(mb_strtolower($word, 'UTF-8'));
        $this->markRegions();
        $this->attachedPronoun();
        if (!$this->standardSuffix() && !$this->yVerbSuffix()) {
            $this->verbSuffix();
        }
        $this->residualSuffix();
        // postlude
        $map = array("\u{e1}" => 'a', "\u{e9}" => 'e', "\u{ed}" => 'i', "\u{f3}" => 'o', "\u{fa}" => 'u');
        foreach ($this->w as $i => $ch) {
            if (isset($map[$ch])) {
                $this->w[$i] = $map[$ch];
            }
        }
        return implode('', $this->w);
    }
}

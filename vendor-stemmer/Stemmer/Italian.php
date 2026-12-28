<?php
/**
 * Italiensk Snowball-stemmer efter Snowball 3.1.0 (algorithms/italian.sbl), skrevet i samme stil som Spanish.php og French.php
 * og identisk med PyStemmer 3.1.0. Se ../PATCHES.txt.
 *
 * Endelserne er skrevet med Snowballs stringdefs ({a`} = a med grav osv.), som oversaettes i init(), saa filen er ren ASCII.
 * Ordet er et array af UTF-8-tegn; cursoren $c er slutindekset (backwards mode). Procedurerne returnerer true/false
 * som i Snowball.
 */
namespace NordicSearch\Vendor\Snowball;

defined( 'ABSPATH' ) || exit;

class Italian extends Snowball
{
    private static $v = null;
    private static $elis = null;
    private static $pron = null;
    private static $pron2 = null;
    private static $std = null;
    private static $stdKind = null;
    private static $sub1 = null;
    private static $sub2 = null;
    private static $verb = null;
    private static $aeio = null;

    private $w = array();
    private $pV = 0;
    private $p1 = 0;
    private $p2 = 0;

    /** Snowball-stringdefs -> UTF-8. */
    private static function t($s)
    {
        return strtr($s, array("{a`}" => "\u{e0}", "{e`}" => "\u{e8}", "{i`}" => "\u{ec}", "{o`}" => "\u{f2}", "{u`}" => "\u{f9}"));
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
        self::$v = array_fill_keys(self::words("a e i o u {a`} {e`} {i`} {o`} {u`}"), 1);
        self::$aeio = array_fill_keys(self::words("a e i o {a`} {e`} {i`} {o`}"), 1);
        self::$elis = self::prep(explode(' ', "d' l' m' s' t' v' all' dall' dell' gl' nell' quell' quest' sull' tutt' un'"));
        self::$pron = self::prep(explode(' ',
            'ci gli la le li lo mi ne si ti vi sene gliela gliele glieli glielo gliene mela mele meli melo mene ' .
            'tela tele teli telo tene cela cele celi celo cene vela vele veli velo vene'));
        self::$pron2 = self::prep(array('ando', 'endo', 'ar', 'er', 'ir'));
        // 1 = slet i R2; 2 = slet i R2 (+ ic); 3 = log; 4 = u; 5 = ente; 6 = slet i RV; 7 = amente; 8 = ita; 9 = ivo
        $kinds = array(
            1 => "anza anze ico ici ica ice iche ichi ismo ismi abile abili ibile ibili ista iste isti ist{a`} ist{e`} ist{i`} " .
                 'oso osi osa ose mente atrice atrici ante anti',
            2 => 'azione azioni atore atori',
            3 => 'logia logie',
            4 => 'uzione uzioni usione usioni',
            5 => 'enza enze',
            6 => 'amento amenti imento imenti',
            7 => 'amente',
            8 => "it{a`}",
            9 => 'ivo ivi iva ive',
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
        self::$sub1 = self::prep(array('iv', 'os', 'ic', 'abil'));
        self::$sub2 = self::prep(array('abil', 'ic', 'iv'));
        self::$verb = self::prep(self::words(
            'ammo ando ano are arono asse assero assi assimo ata ate ati ato ava avamo avano avate avi avo emmo enda ende endi ' .
            "endo er{a`} erai eranno ere erebbe erebbero erei eremmo eremo ereste eresti erete er{o`} erono essero ete eva evamo " .
            "evano evate evi evo Yamo iamo immo ir{a`} irai iranno ire irebbe irebbero irei iremmo iremo ireste iresti irete " .
            "ir{o`} irono isca iscano isce isci isco iscono issero ita ite iti ito iva ivamo ivano ivate ivi ivo ono uta ute uti " .
            'uto ar ir'
        ));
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

    /** (non-v gopast v) fra $c; ny cursor eller -1. */
    private function nvGv($c)
    {
        $n = count($this->w);
        if ($c >= $n || $this->isV($c)) {
            return -1;
        }
        $c++;
        while ($c < $n && !$this->isV($c)) {
            $c++;
        }
        return $c < $n ? $c + 1 : -1;
    }

    /** gopast non-v fra $c; ny cursor eller -1. */
    private function gnv($c)
    {
        $n = count($this->w);
        while ($c < $n && $this->isV($c)) {
            $c++;
        }
        return $c < $n ? $c + 1 : -1;
    }

    private function elisions()
    {
        $n = count($this->w);
        $best = null;
        $bl = 0;
        foreach (self::$elis as $s => $chars) {
            $l = count($chars);
            if ($l > $bl && $l <= $n && array_slice($this->w, 0, $l) === $chars) {
                $best = $s;
                $bl = $l;
            }
        }
        // not atlimit: der skal vaere mere efter elisionen
        if ($best !== null && $bl < $n) {
            $this->del(0, $bl);
        }
    }

    private function prelude()
    {
        $acute = array("\u{e1}" => "\u{e0}", "\u{e9}" => "\u{e8}", "\u{ed}" => "\u{ec}", "\u{f3}" => "\u{f2}", "\u{fa}" => "\u{f9}");
        $n = count($this->w);
        for ($i = 0; $i < $n; $i++) {
            $ch = $this->w[$i];
            if (isset($acute[$ch])) {
                $this->w[$i] = $acute[$ch];
            } elseif ($ch === 'q' && $i + 1 < $n && $this->w[$i + 1] === 'u') {
                $this->w[$i + 1] = 'U';
                $i++;
            }
        }
        // v [u] v -> U, v [i] v -> I (fra venstre, paa den allerede aendrede streng)
        for ($p = 0; $p < $n; $p++) {
            if ($p + 2 >= $n || !$this->isV($p)) {
                continue;
            }
            if ($this->w[$p + 1] === 'u' && $this->isV($p + 2)) {
                $this->w[$p + 1] = 'U';
            } elseif ($this->w[$p + 1] === 'i' && $this->isV($p + 2)) {
                $this->w[$p + 1] = 'I';
            }
        }
    }

    private function markRegions()
    {
        $n = count($this->w);
        $this->pV = $n;
        $this->p1 = $n;
        $this->p2 = $n;

        $r = -1;
        if ($n >= 1 && $this->isV(0)) {
            $r = $this->nvGv(1);
            if ($r < 0 && $this->isV(1)) {
                $r = $this->gnv(2);
            }
        }
        if ($r < 0 && $n >= 5 && implode('', array_slice($this->w, 0, 5)) === 'divan') {
            $r = 5;
        }
        if ($r < 0 && $n >= 1 && !$this->isV(0)) {
            $r = $this->nvGv(1);
            if ($r < 0 && $this->isV(1) && $n > 2) {
                $r = 3;
            }
        }
        if ($r >= 0) {
            $this->pV = $r;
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
        if (!$this->rv($bra - self::len($m))) {
            return;
        }
        if ('ando' === $m || 'endo' === $m) {
            $this->del($bra, $n);
        } else {
            array_splice($this->w, $bra, $n - $bra, array('e'));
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
                if (!$this->rv($s)) {
                    return false;
                }
                $this->del($s, $n);
                return true;
            case 7:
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
            case 8:
                if (!$this->r2($s)) {
                    return false;
                }
                $this->del($s, $n);
                $x = self::longest($this->w, $s, self::$sub2);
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
                    $t = $s - 2;
                    if ($t >= 2 && $this->w[$t - 2] === 'i' && $this->w[$t - 1] === 'c' && $this->r2($t - 2)) {
                        $this->del($t - 2, $t);
                    }
                }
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
        $this->del($n - self::len($m), $n);
        return true;
    }

    private function vowelSuffix()
    {
        $n = count($this->w);
        if ($n >= 1 && isset(self::$aeio[$this->w[$n - 1]]) && $this->rv($n - 1)) {
            $this->del($n - 1, $n);
            $n--;
            if ($n >= 1 && $this->w[$n - 1] === 'i' && $this->rv($n - 1)) {
                $this->del($n - 1, $n);
                $n--;
            }
        }
        if ($n >= 2 && $this->w[$n - 1] === 'h' && ($this->w[$n - 2] === 'c' || $this->w[$n - 2] === 'g') && $this->rv($n - 2)) {
            $this->del($n - 1, $n);
        }
    }

    public function stem($word)
    {
        $this->init();
        $this->w = self::chars(mb_strtolower($word, 'UTF-8'));
        $this->elisions();
        $this->prelude();
        $this->markRegions();
        $this->attachedPronoun();
        if (!$this->standardSuffix()) {
            $this->verbSuffix();
        }
        $this->vowelSuffix();
        // postlude
        foreach ($this->w as $i => $ch) {
            if ('I' === $ch) {
                $this->w[$i] = 'i';
            } elseif ('U' === $ch) {
                $this->w[$i] = 'u';
            }
        }
        return implode('', $this->w);
    }
}

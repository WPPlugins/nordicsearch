<?php
/**
 * NordicSearch v4 (tag v4-frossen, src/motor.py): PHP-port af klassen Indeks.
 *
 * Porten er bevidst linje-for-linje, så Python-motoren fortsat er facit. Forskelle i opbygning (ikke i resultat):
 *  - varerne gemmes ikke; kun id, pris og lager pr. vare beholdes (indekset skal kunne serialiseres småt)
 *  - kathoved/navnnøgler (kun brugt af IDENTITET) bygges først, når IDENTITET er slået til
 *  - sæt af varenumre i søg() efterlignes via PySet, så ties sorteres som i CPython
 *
 * PHP 7.4-kompatibel.
 */
namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

class Index
{
    const FELTER = array('navn' => 3.0, 'kat' => 2.0, 'attr' => 1.5, 'sku' => 3.0, 'kort' => 0.6, 'besk' => 0.3);
    const K1 = 1.2;
    const B = 0.6;
    const FAELLES_STOP = array('the', 'and', 'for', 'of', 'with');

    // --- v2/v3-indstillinger ---
    public $STAERKE = array('navn' => true, 'kat' => true, 'attr' => true, 'sku' => true);
    public $VIDEN = 'staerk';
    public $DFMIN = null;
    public $LANG = true;
    public $FORBOGSTAV = true;
    public $REDIGER = true;
    public $SPLIT_STAERK = true;
    public $DAEK_STAERK = false;
    public $DAEKNING = 'fuld';
    // --- v4 ---
    public $HALE = true;
    public $PRISORD = true;
    public $TAL = true;
    public $PAR = true;
    public $IDENTITET = false;
    public $ID_HOVED = false;
    public $EFTERLED = false;
    public $DELNOEGLE = null;   // None = sprogpakkens valg
    public $EFTERMIN = 5;
    // --- v6 (tag v6-F-frossen; alle slået fra = v5-adfærd) ---
    public $V6 = null;             // null = sprogpakkens 'v6'; true/false tvinger. V6 slår UNICODE og INGEN_TOLERANCE til; sprogpakkens 'unicode' slår kun UNICODE til.
    public $UNICODE = false;       // U: tokenisér på Unicode-bogstaver/tal efter NFC; ligaturer foldes
    public $INGEN_TOLERANCE = false; // F: tilladt_ukendte = 0
    protected $stopU = null;       // UNICODE: stopord i accentfoldet form

    public $sprog;
    public $cfg;
    public $delnogle;
    public $STOP;
    public $PRAEP;
    public $raa = array();
    public $vocab = array();
    public $raa_loes = array();
    public $post = array();     // term => array(d => array(felt => tf))
    public $flen = array();
    public $sku = array();
    public $hoved = array();    // efterled => liste af termer
    public $ids = array();
    public $pris = array();
    public $lager = array();
    public $N = 0;
    public $avg = array();
    public $vocab_liste = array();
    public $splitCache = array();
    public $kathoved = null;
    public $navnnogler = null;
    public $varerRef = null;    // kun til lazy bygning af kathoved; ryddes ved serialisering

    // forespørgselstilstand (som self._hoved og self._grp_tok i Python)
    public $_hoved = -1;
    public $_grp_tok = array();
    /** DB-implementationen: grupper() stopper, så snart forespørgslen alligevel afvises (resultatet er identisk). */
    public $tidligStop = false;
    private $_tidlig = false;
    /**
     * Valgfri override af pris- og negativklausulerne: array(filtre, negativ) eller null (standard: uændret kodevej).
     * Bruges af Search::ids(), når en omskrevet forespørgsel søges, men klausulerne skal komme fra den oprindelige.
     */
    public $klausulOverride = null;

    public function __construct(array $varer, $sprog = 'da', array $opts = array())
    {
        foreach ($opts as $k => $v) {
            $this->$k = $v;
        }
        $this->sprog = $sprog;
        $this->cfg = LanguagePacks::get($sprog);
        $this->delnogle = $this->DELNOEGLE === null ? $this->cfg['delnoegle'] : $this->DELNOEGLE;
        $this->STOP = array_flip(array_merge($this->cfg['stop'], self::FAELLES_STOP));
        $this->PRAEP = array_flip($this->cfg['praep']);
        $this->initV6();

        $raa = array();
        foreach ($varer as $v) {
            $tekst = implode(' ', array(
                $v['navn'],
                implode(' ', $v['kategorier']),
                implode(' ', $v['tags']),
                implode(' ', $v['attributter']),
            ));
            foreach (Text::tokens($tekst, $this->UNICODE) as $t) {
                if (!$this->stop($t)) {
                    if (isset($raa[$t])) {
                        $raa[$t]++;
                    } else {
                        $raa[$t] = 1;
                    }
                }
            }
        }
        $this->raa = $raa;
        $vocab = array();
        foreach ($raa as $t => $n) {
            $k = $this->nogle((string) $t);
            $vocab[$k] = (isset($vocab[$k]) ? $vocab[$k] : 0) + $n;
        }
        $this->vocab = $vocab;
        $rl = array();
        foreach ($raa as $t => $n) {
            $k = Text::loes((string) $t, $sprog, $this->UNICODE);
            $rl[$k] = (isset($rl[$k]) ? $rl[$k] : 0) + $n;
        }
        $this->raa_loes = $rl;
        $this->raa = array(); // bruges kun under opbygning
        $this->splitCache = array();

        $felter = array_keys(self::FELTER);
        foreach ($felter as $f) {
            $this->flen[$f] = array();
        }
        $post = array();
        foreach ($varer as $d => $v) {
            $fv = array(
                'navn' => $v['navn'],
                'kat' => implode(' ', $v['kategorier']),
                'attr' => implode(' ', array_merge($v['tags'], $v['attributter'])),
                'sku' => isset($v['skus']) ? implode(' ', $v['skus']) : (isset($v['sku']) ? $v['sku'] : ''),
                'kort' => isset($v['kort']) ? $v['kort'] : '',
                'besk' => isset($v['besk']) ? $v['besk'] : '',
            );
            foreach ($fv as $f => $tekst) {
                $n = 0;
                foreach (Text::tokens($tekst, $this->UNICODE) as $t) {
                    if ($this->stop($t)) {
                        continue;
                    }
                    $n++;
                    foreach ($this->udvid($this->nogle($t)) as $term) {
                        if (isset($post[$term][$d][$f])) {
                            $post[$term][$d][$f]++;
                        } else {
                            $post[$term][$d][$f] = 1;
                        }
                    }
                }
                $this->flen[$f][$d] = max(1, $n);
            }
            // 'skus' (valgfri liste, bruges af pluginnet til variationsvarenumre) har forrang; uden den er opførslen uændret
            foreach (isset($v['skus']) ? $v['skus'] : array(isset($v['sku']) ? $v['sku'] : '') as $enSku) {
                if ($enSku !== '' && $enSku !== null) {
                    $this->sku[preg_replace('/[^0-9a-z]/', '', $this->UNICODE ? Text::ascii($enSku, true) : Text::lower($enSku))] = $d;
                }
            }
            $this->ids[$d] = $v['id'];
            $this->pris[$d] = isset($v['pris']) ? $v['pris'] : null;
            $this->lager[$d] = !empty($v['lager']);
        }
        $this->post = $post;
        if ($this->IDENTITET) {
            $this->byggIdentitet($varer);
        }

        // efterled i sammensatte ord
        $hoved = array();
        foreach (array_keys($post) as $t) {
            $t = (string) $t;
            $len = $this->len($t);
            if ($len >= 6 && !Text::harTal($t)) {
                $mb = $len !== strlen($t);
                for ($i = 2; $i < $len - 2; $i++) {
                    $h = $mb ? mb_substr($t, $i, null, 'UTF-8') : substr($t, $i);
                    $lh = $len - $i;
                    if ($this->EFTERLED) {
                        if ($lh >= 3 && $this->forledKendt($mb ? mb_substr($t, 0, $i, 'UTF-8') : substr($t, 0, $i))) {
                            $hoved[$h][] = $t;
                        }
                    } elseif ($lh >= $this->EFTERMIN || ($lh < $this->EFTERMIN && $lh >= 3 && $this->kendt($mb ? mb_substr($t, 0, $i, 'UTF-8') : substr($t, 0, $i)))) {
                        $hoved[$h][] = $t;
                    }
                }
            }
        }
        $this->hoved = $hoved;
        $this->N = count($varer);
        $this->avg = array();
        foreach (self::FELTER as $f => $_) {
            $this->avg[$f] = array_sum($this->flen[$f]) / max(1, count($this->flen[$f]));
        }
        $this->vocab_liste = array();
        foreach ($this->vocab as $w => $n) {
            $w = (string) $w;
            if ($this->len($w) >= 3) {
                $this->vocab_liste[] = $w;
            }
        }
    }

    /** Bygger kathoved og navnnøgler (kun nødvendigt, når IDENTITET bruges). */
    public function byggIdentitet(array $varer)
    {
        $this->navnnogler = array();
        $this->kathoved = array();
        foreach ($varer as $d => $v) {
            $nn = array();
            foreach (Text::tokens($v['navn'], $this->UNICODE) as $t) {
                if (!$this->stop($t) && !Text::harTal($t)) {
                    foreach ($this->udvid($this->nogle($t)) as $x) {
                        $nn[$x] = true;
                    }
                }
            }
            $this->navnnogler[$d] = $nn;
            $hv = array();
            foreach (array_merge(array_values($v['kategorier']), array_values($v['tags'])) as $k) {
                $h = $this->hovedord(Text::tokens($k, $this->UNICODE));
                if ($h !== null && $h !== '') {
                    $hn = $this->nogle($h);
                    $hv[$hn] = true;
                    $dele = $this->opdel($hn);
                    if ($dele) {
                        $hv[$dele[count($dele) - 1]] = true;
                    }
                }
            }
            $this->kathoved[$d] = $hv;
        }
    }

    /** Alt, der skal til for at genskabe indekset uden katalog (til serialisering/var_export). */
    public function exportState()
    {
        $s = array();
        foreach (array('sprog', 'delnogle', 'post', 'flen', 'sku', 'hoved', 'ids', 'pris', 'lager', 'N', 'avg', 'vocab',
            'raa_loes', 'vocab_liste', 'kathoved', 'navnnogler') as $k) {
            $s[$k] = $this->$k;
        }
        $s['flags'] = array();
        foreach (array('VIDEN', 'DFMIN', 'LANG', 'FORBOGSTAV', 'REDIGER', 'SPLIT_STAERK', 'DAEK_STAERK', 'DAEKNING', 'HALE', 'PRISORD',
            'TAL', 'PAR', 'IDENTITET', 'ID_HOVED', 'EFTERLED', 'DELNOEGLE', 'EFTERMIN', 'V6', 'UNICODE', 'INGEN_TOLERANCE') as $k) {
            $s['flags'][$k] = $this->$k;
        }
        return $s;
    }

    public static function fromState(array $s)
    {
        $o = (new \ReflectionClass(__CLASS__))->newInstanceWithoutConstructor();
        foreach ($s['flags'] as $k => $v) {
            $o->$k = $v;
        }
        unset($s['flags']);
        foreach ($s as $k => $v) {
            $o->$k = $v;
        }
        $o->cfg = LanguagePacks::get($o->sprog);
        $o->STOP = array_flip(array_merge($o->cfg['stop'], self::FAELLES_STOP));
        $o->PRAEP = array_flip($o->cfg['praep']);
        $o->initV6();
        return $o;
    }

    /** Løser V6 (sprogpakkens indstilling, hvis ikke sat) og afleder UNICODE, INGEN_TOLERANCE og stopordene i foldet form. */
    protected function initV6()
    {
        if ($this->V6 === null) {
            $this->V6 = LanguagePacks::v6($this->sprog);
        }
        if ($this->V6) {
            $this->UNICODE = true;
            $this->INGEN_TOLERANCE = true;
        } elseif (!$this->UNICODE && LanguagePacks::unicode($this->sprog)) {
            $this->UNICODE = true; // variant U: kun UNICODE, uden INGEN_TOLERANCE
        }
        $this->stopU = null;
        if ($this->UNICODE) {
            $this->stopU = array();
            foreach (array_keys($this->STOP) as $w) {
                $this->stopU[Text::ascii((string) $w, true)] = true;
            }
        }
    }

    public function nogle($tok)
    {
        return Text::nogle($tok, $this->sprog, $this->UNICODE);
    }

    /** Stopord. Med UNICODE testes også den accentfoldede form («più» og «piu»). */
    public function stop($t)
    {
        if (isset($this->STOP[$t])) {
            return true;
        }
        if ($this->stopU === null) {
            return false;
        }
        return isset($this->stopU[$t]) || (preg_match('/[\x80-\xff]/', $t) && isset($this->stopU[Text::ascii($t, true)]));
    }

    /** Længde i tegn (Pythons len). Uden UNICODE er nøglerne ASCII, og strlen er nok. */
    public function len($s)
    {
        return $this->UNICODE ? Text::len($s) : strlen($s);
    }

    /** Pythons s[start:stop] i tegn. */
    public function sub($s, $start, $length = null)
    {
        return $this->UNICODE ? Text::sub($s, $start, $length) : ($length === null ? (string) substr($s, $start) : (string) substr($s, $start, $length));
    }

    /** Hovedordet i en frase: sidste indholdsord før første præposition. */
    public function hovedord(array $toks)
    {
        $ord = array();
        foreach ($toks as $i => $t) {
            if ($i > 0 && isset($this->PRAEP[$t])) {
                break;
            }
            $ord[] = $t;
        }
        for ($j = count($ord) - 1; $j >= 0; $j--) {
            $t = (string) $ord[$j];
            if (!$this->stop($t) && !Text::harTal($t) && mb_strlen($t, 'UTF-8') >= 2) {
                return $t;
            }
        }
        return null;
    }

    // --- sammensatte ord ---------------------------------------------------
    public function kendt($del)
    {
        return $this->len($del) >= 3
            && ((isset($this->vocab[$del]) ? $this->vocab[$del] : 0) + (isset($this->raa_loes[$del]) ? $this->raa_loes[$del] : 0)) > 0;
    }

    public function forledKendt($f)
    {
        if ($this->kendt($f)) {
            return true;
        }
        foreach ($this->cfg['fuge'] as $s) {
            $ls = strlen($s);
            if ($this->len($f) > $ls + 2 && substr($f, -$ls) === $s && $this->kendt(substr($f, 0, -$ls))) {
                return true;
            }
        }
        return false;
    }

    public function opdel($w)
    {
        $w = (string) $w;
        if (array_key_exists($w, $this->splitCache)) {
            return $this->splitCache[$w];
        }
        $bedst = null;
        $n = $this->len($w);
        if ($n >= 6 && !Text::harTal($w)) {
            for ($i = 3; $i < $n - 2; $i++) {
                $venstre = $this->sub($w, 0, $i);
                $hoejre = $this->sub($w, $i);
                if (!$this->kendt($hoejre)) {
                    continue;
                }
                $kandidater = array($venstre);
                $lv = $i;
                foreach ($this->cfg['fuge'] as $s) {
                    $ls = strlen($s);
                    if (substr($venstre, -$ls) === $s && $lv > $ls + 2) {
                        $kandidater[] = substr($venstre, 0, -$ls);
                    }
                }
                foreach ($kandidater as $vk) {
                    if ($this->kendt($vk)) {
                        $point = min($this->len($vk), $n - $i) + 0.001 * (isset($this->vocab[$hoejre]) ? $this->vocab[$hoejre] : 0);
                        if ($bedst === null || $point > $bedst[0]) {
                            $bedst = array($point, array($vk, $hoejre));
                        }
                    }
                }
            }
        }
        $res = $bedst ? $bedst[1] : null;
        $this->splitCache[$w] = $res;
        return $res;
    }

    public function udvid($w)
    {
        $dele = $this->opdel($w);
        if (!$dele) {
            return array($w);
        }
        if (!$this->delnogle) {
            return array_merge(array($w), $dele);
        }
        $out = array($w);
        $set = array($w => true);
        foreach ($dele as $p) {
            if (!isset($set[$p])) {
                $set[$p] = true;
                $out[] = $p;
            }
        }
        foreach ($dele as $p) {
            $x = $this->nogle($p);
            if (!isset($set[$x])) {
                $set[$x] = true;
                $out[] = $x;
            }
        }
        return $out;
    }

    public function delnogler($dele)
    {
        if (!$this->delnogle) {
            return $dele;
        }
        $out = array();
        foreach ($dele as $p) {
            $out[] = isset($this->post[$p]) ? $p : $this->nogle($p);
        }
        return $out;
    }

    // --- forespørgsel -------------------------------------------------------
    private function rx($key)
    {
        return '/' . $this->cfg[$key] . '/u';
    }

    public function fortolk($q)
    {
        $q = Text::lower($q);
        if ($this->UNICODE) {
            $q = Text::nfc($q);
        }
        $filtre = array();
        if (preg_match($this->rx('mellem'), $q, $m)) {
            $filtre['min'] = (float) $m[1];
            $filtre['max'] = (float) $m[2];
            $q = str_replace($m[0], ' ', $q);
        }
        foreach (array(array('max', 'max'), array('min', 'min')) as $par) {
            list($key, $nogleNavn) = $par;
            if (preg_match($this->rx($key), $q, $m)) {
                $dele = preg_split('/\s+/u', trim($m[0], " \t\n\r\x0b\x0c"), -1, PREG_SPLIT_NO_EMPTY);
                $ordet = $dele ? $dele[0] : '';
                if ($this->PRISORD && in_array($ordet, array('max', 'maks', 'min', 'maximal'), true)
                    && !preg_match('/[€$]|kr|dkk|sek|eur|,-|:-/u', $m[0])
                    && preg_match('/^\p{L}+$/u', $ordet) && $this->viden($this->nogle($ordet)) > 0) {
                    continue; // «air max 270»: ordet er et katalogord, ikke en prisgrænse
                }
                $filtre[$nogleNavn] = (float) $m[1];
                $q = str_replace($m[0], ' ', $q);
            }
        }
        $negativ = array();
        if (preg_match('/\b' . $this->cfg['uden'] . '\s+(\w+)/u', $q, $m)) {
            $negativ[] = $this->nogle($m[1]);
            $q = str_replace($m[0], ' ', $q);
        }
        $alle = Text::tokens($q, $this->UNICODE);
        $h = $this->hovedord($alle);
        $toks = array();
        foreach ($alle as $t) {
            if (!$this->stop($t)) {
                $toks[] = $t;
            }
        }
        $pos = $h === null ? false : array_search($h, $toks, true);
        if ($pos !== false) {
            $this->_hoved = $pos;
        } else {
            $this->_hoved = $toks ? count($toks) - 1 : -1;
        }
        return array($toks, $filtre, $negativ);
    }

    /**
     * Pris- og negativklausulerne i en forespørgsel, fortolket med motorens egen fortolk() (uden DB-forhåndslæsning).
     * Forespørgselstilstanden (_hoved) bevares.
     *
     * @return array array(filtre, negativ)
     */
    public function klausuler($q)
    {
        $hoved = $this->_hoved;
        $r = self::fortolk($q);
        $this->_hoved = $hoved;
        return array($r[1], $r[2]);
    }

    /** Hver gruppe er en liste af muligheder: array(vægt, array(termer)). */
    public function grupper(array $toks)
    {
        $grp = array();
        $this->_grp_tok = array();
        $nogler = array();
        foreach ($toks as $t) {
            $nogler[] = $this->nogle($t);
        }
        $brugt = array();
        $nt = count($toks);
        $ukendtN = 0;
        foreach ($nogler as $i => $w) {
            if (isset($brugt[$i])) {
                continue;
            }
            $muligheder = array();
            $parret = false;
            $daekker = array($i);
            if ($i + 1 < $nt) {
                $samlet = $this->nogle($toks[$i] . $toks[$i + 1]);
                if (isset($this->post[$samlet]) && (!$this->PAR || ($samlet !== $w && $samlet !== $nogler[$i + 1]))) {
                    $muligheder[] = array(1.0, array($samlet));
                    $muligheder[] = array(0.9, array($w, $nogler[$i + 1]));
                    $brugt[$i + 1] = true;
                    $daekker[] = $i + 1;
                    $parret = true;
                }
            }
            if (isset($this->post[$w])) {
                $muligheder[] = array($parret ? 0.45 : 1.0, array($w));
            }
            $dele = $this->opdel($w);
            if ($dele) {
                $dele = $this->delnogler($dele);
            }
            if ($dele) {
                $alle = true;
                foreach ($dele as $d) {
                    if (!isset($this->post[$d])) {
                        $alle = false;
                        break;
                    }
                }
                if ($alle) {
                    $muligheder[] = array(0.85, $dele);
                }
            }
            $h = $this->hovedterm($w);
            if ($h) {
                $muligheder[] = array($parret ? 0.4 : 0.85, array($h));
            }
            $nogen = false;
            foreach ($muligheder as $mu) {
                foreach ($mu[1] as $t) {
                    if (isset($this->post[$t])) {
                        $nogen = true;
                        break 2;
                    }
                }
            }
            $lw = $this->len($w);
            if (!$nogen && $lw >= 4 && !Text::harTal($w)) {
                $fund = $this->fuzzyKandidater($w, $lw);
                foreach ($fund as $f) {
                    $kand = $f[0];
                    $sc = $f[1];
                    if ($this->len($kand) < $lw - 1) {
                        continue;
                    }
                    if ($this->FORBOGSTAV && $this->sub($kand, 0, 1) !== $this->sub($w, 0, 1)) {
                        continue;
                    }
                    $afst = Fuzz::damerau($w, $kand, $this->UNICODE);
                    if ($this->REDIGER && $afst > ($lw < 8 ? 1 : 2)) {
                        continue;
                    }
                    $faelles = Fuzz::commonPrefix($w, $kand, $this->UNICODE);
                    if ($this->HALE && $afst >= 2 && $faelles >= 4 && $faelles >= $lw - 5) {
                        continue;
                    }
                    if (isset($this->post[$kand])) {
                        $muligheder[] = array(0.9 * $sc / 100, array($kand));
                    } else {
                        $kd = $this->opdel($kand);
                        $kd = $kd ? $this->delnogler($kd) : $kd;
                        if ($kd) {
                            $alle = true;
                            foreach ($kd as $d) {
                                if (!isset($this->post[$d])) {
                                    $alle = false;
                                    break;
                                }
                            }
                            if ($alle) {
                                $muligheder[] = array(0.8 * $sc / 100, $kd);
                            }
                        }
                    }
                }
                $praefiks = $this->praefiksKandidater($w, $lw);
                foreach ($praefiks as $k) {
                    if (isset($this->post[$k])) {
                        $muligheder[] = array(0.7, array($k));
                    }
                }
            }
            if (!$muligheder) {
                $muligheder[] = array(1.0, array($w));
            }
            $grp[] = $muligheder;
            $this->_grp_tok[] = $daekker;
            // Flere ukendte grupper, end der højst kan tillades (antal grupper <= antal ord), afviser soeg() alligevel
            // forespørgslen; resten af ordene behøver derfor ikke (dyre) fuzzy-opslag.
            if ($this->_tidlig && !$this->gruppeKendt($muligheder) && ++$ukendtN > $this->tilladtUkendte($nt)) {
                return array();
            }
        }
        return $grp;
    }

    /** Fuzzy-kandidater: top 3 efter fuzz.ratio over hele ordforrådet. Kan overskrives af DB-implementationen. */
    protected function fuzzyKandidater($w, $lw)
    {
        return Fuzz::extract($w, $this->vocab_liste, $lw >= 5 ? 80 : 86, 3, $this->UNICODE);
    }

    /** De første (højst) 3 ordforrådsord i indsættelsesrækkefølge, der begynder med w. */
    protected function praefiksKandidater($w, $lw)
    {
        $praefiks = array();
        $lb = strlen($w);
        foreach ($this->vocab_liste as $k) {
            if (strncmp($k, $w, $lb) === 0) {
                $praefiks[] = $k;
                if (count($praefiks) >= 3) {
                    break;
                }
            }
        }
        return $praefiks;
    }

    /** Krog: kaldes med kandidatvarernes numre, før de scores (DB-implementationen henter varedata her). */
    protected function forbered(array $varer)
    {
    }

    /** Syntetisk term for alle sammensatte ord, der ender på w. */
    public function hovedterm($w)
    {
        if ($w === '' || $w === null || !isset($this->hoved[$w])) {
            return null;
        }
        $nogle = '~' . $w;
        if (!isset($this->post[$nogle])) {
            $samlet = array();
            foreach ($this->hoved[$w] as $t) {
                if ($t === (string) $w) {
                    continue;
                }
                foreach ($this->post[$t] as $d => $c) {
                    foreach ($c as $f => $n) {
                        if (isset($samlet[$d][$f])) {
                            $samlet[$d][$f] += $n;
                        } else {
                            $samlet[$d][$f] = $n;
                        }
                    }
                }
            }
            if (!$samlet) {
                return null;
            }
            $this->post[$nogle] = $samlet;
        }
        return $nogle;
    }

    // --- hvad butikken «fører» ------------------------------------------------
    public function viden($t)
    {
        if (empty($this->post[$t])) {
            return 0;
        }
        $post = $this->post[$t];
        foreach ($post as $c) {
            foreach ($c as $f => $_) {
                if (isset($this->STAERKE[$f])) {
                    return 2;
                }
            }
        }
        return ($this->DFMIN !== null && count($post) >= $this->DFMIN) ? 1 : 0;
    }

    public function tilladtUkendte($n)
    {
        if ($this->INGEN_TOLERANCE || $n < 4) {
            return 0;
        }
        return $this->LANG ? intdiv($n - 1, 2) : 1;
    }

    public function staerkt($t, $d)
    {
        if (!isset($this->post[$t][$d])) {
            return false;
        }
        foreach ($this->post[$t][$d] as $f => $_) {
            if (isset($this->STAERKE[$f])) {
                return true;
            }
        }
        return false;
    }

    public function gruppeKendt($g)
    {
        foreach ($g as $mu) {
            foreach ($mu[1] as $t) {
                if ($this->VIDEN === 'post') {
                    if (isset($this->post[$t])) {
                        return true;
                    }
                } elseif ($this->viden($t) > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    public function identitet($t, $d)
    {
        if ($this->kathoved === null) {
            throw new \RuntimeException('IDENTITET kræver, at indekset er bygget med IDENTITET = true');
        }
        if (isset($this->post[$t][$d]['navn'])) {
            return true;
        }
        $h = substr($t, 0, 1) === '~' ? substr($t, 1) : $t;
        $lh = strlen($h);
        foreach (array($this->kathoved[$d], $this->navnnogler[$d]) as $mgd) {
            foreach ($mgd as $k => $_) {
                $k = (string) $k;
                if ($k === $h || ($lh >= 3 && substr($k, -$lh) === $h && strlen($k) >= $lh)) {
                    return true;
                }
            }
        }
        return false;
    }

    public function bm25($term, $d)
    {
        if (!isset($this->post[$term][$d])) {
            return 0.0;
        }
        $post = $this->post[$term];
        $df = count($post);
        $idf = log(1 + ($this->N - $df + 0.5) / ($df + 0.5));
        $tf = 0.0;
        foreach ($post[$d] as $f => $n) {
            $tf += self::FELTER[$f] * $n / (1 - self::B + self::B * $this->flen[$f][$d] / max(1e-9, $this->avg[$f]));
        }
        return $idf * $tf / (self::K1 + $tf);
    }

    /** Pythons sum() over floats (Neumaier-kompenseret siden 3.12). */
    private static function pysum(array $xs)
    {
        $f = 0.0;
        $c = 0.0;
        foreach ($xs as $x) {
            $t = $f + $x;
            if (abs($f) >= abs($x)) {
                $c += ($f - $t) + $x;
            } else {
                $c += ($x - $t) + $f;
            }
            $f = $t;
        }
        if ($c != 0.0 && is_finite($c)) {
            $f += $c;
        }
        return $f;
    }

    /** @return array liste af varernes id i rangorden */
    public function soeg($q, $k = 10, $tolerance = null)
    {
        list($toks, $filtre, $negativ) = $this->fortolk($q);
        if ($this->klausulOverride !== null) {
            list($filtre, $negativ) = $this->klausulOverride;
        }
        $resultat = array();
        $qn = preg_replace('/[^0-9a-z]/', '', $this->UNICODE ? Text::ascii($q, true) : Text::lower($q));
        $kandSku = array($qn);
        foreach ($toks as $t) {
            $kandSku[] = preg_replace('/[^0-9a-z]/', '', $this->UNICODE ? Text::ascii($t, true) : $t);
        }
        foreach ($kandSku as $t) {
            if (strlen($t) >= 4 && Text::harTal($t) && isset($this->sku[$t])) {
                $resultat[$this->sku[$t]] = 1e6;
            }
        }
        $this->_tidlig = $this->tidligStop && $tolerance === null;
        $grp = $this->grupper($toks);
        $hovedG = count($grp) - 1;
        foreach ($this->_grp_tok as $gi => $dk) {
            if (in_array($this->_hoved, $dk, true)) {
                $hovedG = $gi;
                break;
            }
        }
        if ($tolerance === null) {
            $ukendte = array();
            foreach ($grp as $gi => $g) {
                if (!$this->gruppeKendt($g)) {
                    $ukendte[] = $gi;
                }
            }
            $talUkendt = false;
            if ($this->TAL) {
                foreach ($ukendte as $gi) {
                    foreach ($this->_grp_tok[$gi] as $i) {
                        if (Text::harTal($toks[$i])) {
                            $talUkendt = true;
                            break 2;
                        }
                    }
                }
            }
            if (count($ukendte) > $this->tilladtUkendte(count($grp)) || $talUkendt) {
                $grp = array();
            }
        }
        $ng = count($grp);
        $sjaelden = -1;
        if ($ng) {
            $bestKey = null;
            for ($gi = 0; $gi < $ng; $gi++) {
                $mx = 0;
                foreach ($grp[$gi] as $mu) {
                    foreach ($mu[1] as $t) {
                        $c = isset($this->post[$t]) ? count($this->post[$t]) : 0;
                        if ($c > $mx) {
                            $mx = $c;
                        }
                    }
                }
                $key = $mx ?: 1000000000;
                if ($bestKey === null || $key < $bestKey) {
                    $bestKey = $key;
                    $sjaelden = $gi;
                }
            }
        }
        $kset = new PySet();
        foreach ($grp as $g) {
            foreach ($g as $mu) {
                foreach ($mu[1] as $t) {
                    if (isset($this->post[$t])) {
                        foreach ($this->post[$t] as $d => $_) {
                            $kset->add($d);
                        }
                    }
                }
            }
        }
        $kandidater = $kset->toList();
        $this->forbered($kandidater);
        foreach ($kandidater as $d) {
            $pris = $this->pris[$d];
            if (isset($filtre['max']) && ($pris === null || $pris > $filtre['max'])) {
                continue;
            }
            if (isset($filtre['min']) && ($pris === null || $pris < $filtre['min'])) {
                continue;
            }
            $total = 0.0;
            $ramt = 0;
            $ramtSjaelden = false;
            $identitetOk = !$this->IDENTITET;
            foreach ($grp as $gi => $g) {
                $bedst = 0.0;
                $staerkRamt = false;
                foreach ($g as $mu) {
                    $vaegt = $mu[0];
                    $ts = $mu[1];
                    $nts = count($ts);
                    if ($this->SPLIT_STAERK && $nts > 1) {
                        $alleStaerke = true;
                        foreach ($ts as $t) {
                            if (!$this->staerkt($t, $d)) {
                                $alleStaerke = false;
                                break;
                            }
                        }
                        if (!$alleStaerke) {
                            continue;
                        }
                    }
                    $s = array();
                    $pos = 0;
                    foreach ($ts as $t) {
                        $x = $this->bm25($t, $d);
                        $s[] = $x;
                        if ($x > 0) {
                            $pos++;
                        }
                    }
                    $andel = $pos / $nts;
                    if ($andel) {
                        $bedst = max($bedst, $vaegt * self::pysum($s) * $andel * $andel);
                        if (!$staerkRamt) {
                            foreach ($ts as $t) {
                                if ($this->staerkt($t, $d)) {
                                    $staerkRamt = true;
                                    break;
                                }
                            }
                        }
                        if ($this->IDENTITET && ($gi === $hovedG || !$this->ID_HOVED) && $s[$nts - 1] > 0 && $this->identitet($ts[$nts - 1], $d)) {
                            $identitetOk = true;
                        }
                    }
                }
                if ($bedst > 0 && ($staerkRamt || !$this->DAEK_STAERK)) {
                    $ramt++;
                    $ramtSjaelden = $ramtSjaelden || $gi === $sjaelden;
                }
                $total += $bedst;
            }
            if (!$total) {
                continue;
            }
            if ($tolerance === null && !$identitetOk) {
                continue;
            }
            if ($tolerance !== null && $tolerance >= 0 && $ramt < $ng - $tolerance) {
                continue;
            }
            if ($tolerance === null && $this->DAEKNING === 'fuld' && $ramt < $ng - ($ng >= 4 ? $this->tilladtUkendte($ng) : 0)) {
                continue;
            }
            if ($tolerance === null && $this->DAEKNING === 'sjaeldneste' && $ng >= 2 && !$ramtSjaelden) {
                continue;
            }
            $total *= pow($ramt / max(1, $ng), 1.5);
            if ($negativ) {
                foreach ($negativ as $n) {
                    if ($this->bm25($n, $d) > 0) {
                        $total *= 0.3;
                        break;
                    }
                }
            }
            if ($this->lager[$d]) {
                $total *= 1.05;
            }
            $resultat[$d] = isset($resultat[$d]) ? max($resultat[$d], $total) : max(0, $total);
        }
        // sorted(..., key=-score) er stabil: ved lighed gælder resultat-ordbogens indsættelsesrækkefølge
        $items = array();
        $i = 0;
        foreach ($resultat as $d => $sc) {
            $items[] = array(-$sc, $i++, $d);
        }
        usort($items, function ($a, $b) {
            if ($a[0] != $b[0]) {
                return $a[0] < $b[0] ? -1 : 1;
            }
            return $a[1] <=> $b[1];
        });
        $out = array();
        foreach (array_slice($items, 0, $k) as $it) {
            $out[] = $this->ids[$it[2]];
        }
        return $out;
    }
}

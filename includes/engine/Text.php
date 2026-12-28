<?php
/**
 * Tekstfunktioner: port af _ascii, loes, tokens, nøgle fra src/motor.py (NordicSearch v4, tag v4-frossen).
 * PHP 7.4-kompatibel. Bruger mbstring; intl (Normalizer) hvis den findes, ellers genererede tabeller.
 *
 * v6 (flaget UNICODE, tag v6-F-frossen): tokenisering på Unicode-bogstaver og tal efter NFC, og ligaturerne œ, ł og đ foldes.
 * Alle funktioner tager derfor en valgfri parameter $uni; uden den er adfærden uændret (v5).
 */
namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Text
{
    /** Sæt til true for at tvinge tabel-fallback (bruges af testen). */
    public static $forceFallback = false;

    private static $fold = array(
        "\u{00e6}" => 'ae', "\u{00f8}" => 'oe', "\u{00e5}" => 'aa', "\u{00e4}" => 'ae',
        "\u{00f6}" => 'oe', "\u{00fc}" => 'ue', "\u{00df}" => 'ss',
    );
    /** v6: ligaturer, som NFKD ikke dekomponerer. */
    private static $foldU = array(
        "\u{00e6}" => 'ae', "\u{00f8}" => 'oe', "\u{00e5}" => 'aa', "\u{00e4}" => 'ae',
        "\u{00f6}" => 'oe', "\u{00fc}" => 'ue', "\u{00df}" => 'ss',
        "\u{0153}" => 'oe', "\u{0142}" => 'l', "\u{0111}" => 'd',
    );
    private static $table = null;
    private static $nfc = null;
    private static $nogleCache = array();

    public static function lower($s)
    {
        return mb_strtolower($s, 'UTF-8');
    }

    /** Python: _ascii(s, uni) = NFKD uden kombinerende tegn efter lower() og æøå-foldning. */
    public static function ascii($s, $uni = false)
    {
        $s = strtr(mb_strtolower($s, 'UTF-8'), $uni ? self::$foldU : self::$fold);
        if (!preg_match('/[^\x00-\x7f]/', $s)) {
            return $s;
        }
        if ($uni) {
            // v6: præcis som Python (NFKD uden tegn med kombinationsklasse != 0), også for tegn uden for de latinske blokke
            $t = self::nfcTables();
            if (!self::$forceFallback && class_exists('Normalizer')) {
                $n = \Normalizer::normalize($s, \Normalizer::FORM_KD);
                if ($n !== false) {
                    $r = preg_replace('/[' . $t['comb'] . ']/u', '', $n);
                    if ($r !== null) {
                        return $r;
                    }
                }
            }
            $r = strtr($s, $t['k']);
            if (preg_match('/[\x{ac00}-\x{d7a3}]/u', $r)) {
                $r = preg_replace_callback('/[\x{ac00}-\x{d7a3}]/u', function ($m) {
                    return implode('', self::hangulDecompose(self::cp($m[0])));
                }, $r);
            }
            return $r;
        }
        if (!self::$forceFallback && class_exists('Normalizer')) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_KD);
            if ($n !== false) {
                $r = preg_replace('/[\x{0300}-\x{036f}\x{1ab0}-\x{1aff}\x{1dc0}-\x{1dff}\x{20d0}-\x{20ff}\x{fe20}-\x{fe2f}]/u', '', $n);
                if ($r !== null) {
                    return $r;
                }
            }
        }
        if (self::$table === null) {
            self::$table = require __DIR__ . '/unicode-table.php';
        }
        return strtr($s, self::$table);
    }

    /** Unicode NFC (Normalizer, ellers kanonisk dekomposition og komposition fra tabellen). */
    public static function nfc($s)
    {
        if (!preg_match('/[^\x00-\x7f]/', $s)) {
            return $s;
        }
        if (!self::$forceFallback && class_exists('Normalizer')) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if ($n !== false) {
                return $n;
            }
        }
        return self::nfcFallback($s);
    }

    /** Kodepunkt for et UTF-8-tegn (uden mb_ord, som WordPress før 7.1 ikke kan garantere). */
    private static function cp($c)
    {
        $u = unpack('N', mb_convert_encoding($c, 'UCS-4BE', 'UTF-8'));
        return $u[1];
    }

    /** UTF-8-tegn for et kodepunkt (uden mb_chr). */
    private static function uchr($cp)
    {
        return mb_convert_encoding(pack('N', $cp), 'UTF-8', 'UCS-4BE');
    }

    /** Hangul-stavelse (kodepunkt) -> liste af jamo-tegn. */
    private static function hangulDecompose($cp)
    {
        $si = $cp - 0xAC00;
        $out = array(self::uchr(0x1100 + intdiv($si, 588)), self::uchr(0x1161 + intdiv($si % 588, 28)));
        if ($si % 28) {
            $out[] = self::uchr(0x11A7 + $si % 28);
        }
        return $out;
    }

    /** Sammensætning af to tegn (UAX #15): tabel og Hangul. */
    private static function compose2($a, $b, array $p)
    {
        if (isset($p[$a][$b])) {
            return $p[$a][$b];
        }
        if (strlen($a) > 1 && strlen($b) > 1) {
            $x = self::cp($a);
            $y = self::cp($b);
            if ($x >= 0x1100 && $x <= 0x1112 && $y >= 0x1161 && $y <= 0x1175) {
                return self::uchr(0xAC00 + (($x - 0x1100) * 21 + ($y - 0x1161)) * 28);
            }
            if ($x >= 0xAC00 && $x <= 0xD7A3 && ($x - 0xAC00) % 28 === 0 && $y >= 0x11A8 && $y <= 0x11C2) {
                return self::uchr($x + ($y - 0x11A7));
            }
        }
        return null;
    }

    /** NFC uden intl: kanonisk dekomposition, kanonisk rækkefølge af kombinerende tegn og komposition (UAX #15). */
    private static function nfcFallback($s)
    {
        $t = self::nfcTables();
        $d = $t['d'];
        $ccc = $t['ccc'];
        $seq = array();
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            if (strlen($c) === 1) {
                $seq[] = $c;
            } elseif (isset($d[$c])) {
                foreach (preg_split('//u', $d[$c], -1, PREG_SPLIT_NO_EMPTY) as $x) {
                    $seq[] = $x;
                }
            } else {
                $cp = self::cp($c);
                if ($cp >= 0xAC00 && $cp <= 0xD7A3) {
                    foreach (self::hangulDecompose($cp) as $x) {
                        $seq[] = $x;
                    }
                } else {
                    $seq[] = $c;
                }
            }
        }
        $n = count($seq);
        for ($i = 0; $i < $n;) {
            if (!isset($ccc[$seq[$i]])) {
                $i++;
                continue;
            }
            $run = array();
            for ($j = $i; $j < $n && isset($ccc[$seq[$j]]); $j++) {
                $run[] = array($ccc[$seq[$j]], $j, $seq[$j]);
            }
            if (count($run) > 1) {
                usort($run, function ($a, $b) {
                    return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
                });
                foreach ($run as $k => $r) {
                    $seq[$i + $k] = $r[2];
                }
            }
            $i = $j;
        }
        $out = array();
        $pos = -1;      // indeks af seneste starter i $out
        $last = 0;      // klassen af det seneste tegn efter starteren
        foreach ($seq as $ch) {
            $cc = isset($ccc[$ch]) ? $ccc[$ch] : 0;
            if ($pos >= 0) {
                $comp = ($last < $cc || $last === 0) ? self::compose2($out[$pos], $ch, $t['p']) : null;
                if ($comp !== null) {
                    $out[$pos] = $comp;
                    continue;
                }
            }
            if ($cc === 0) {
                $pos = count($out);
                $last = 0;
            } else {
                $last = $cc;
            }
            $out[] = $ch;
        }
        return implode('', $out);
    }

    private static function nfcTables()
    {
        if (self::$nfc === null) {
            self::$nfc = require __DIR__ . '/unicode-nfc.php';
        }
        return self::$nfc;
    }

    /** Løs nøgle: æ/ø/å, ä/ö/ü/ß og deres omskrivninger falder sammen. */
    public static function loes($s, $sprog = 'da', $uni = false)
    {
        $s = str_replace(array('aa', 'ae', 'oe'), array('a', 'a', 'o'), self::ascii($s, $uni));
        return $sprog === 'de' ? str_replace('ue', 'u', $s) : $s;
    }

    /**
     * Python: tokens(tekst, uni). v5: _TOK.findall (fast bogstavliste). v6: Unicode-bogstaver og tal efter NFC
     * (Pythons [^\W_] plus kombinerende tegn U+0300-U+036F).
     */
    public static function tokens($tekst, $uni = false)
    {
        if ($tekst === null || $tekst === '') {
            return array();
        }
        if ($uni) {
            $s = self::nfc(mb_strtolower($tekst, 'UTF-8'));
            $t = self::nfcTables();
            if (!preg_match_all('/[' . $t['alnum'] . '\x{0300}-\x{036f}]+/u', $s, $m)) {
                return array();
            }
            return $m[0];
        }
        if (!preg_match_all('/[0-9a-z\x{e6}\x{f8}\x{e5}\x{e4}\x{f6}\x{fc}\x{e9}\x{e8}\x{e1}\x{e0}\x{eb}\x{ef}\x{e7}\x{f1}\x{df}]+/iu', $tekst, $m)) {
            return array();
        }
        $out = array();
        foreach ($m[0] as $t) {
            $out[] = mb_strtolower($t, 'UTF-8');
        }
        return $out;
    }

    /** Tømmer nøglecachen (lange indeksbatches). */
    public static function flushCache()
    {
        self::$nogleCache = array();
    }

    /** Python: any(c.isdigit() for c in s). */
    public static function harTal($s)
    {
        if (preg_match('/[0-9]/', $s)) {
            return true;
        }
        if (!preg_match('/[^\x00-\x7f]/', $s)) {
            return false;
        }
        $t = self::nfcTables();
        return (bool) preg_match('/[' . $t['digit'] . ']/u', $s);
    }

    /** Længde i tegn (Pythons len); strlen for ASCII. */
    public static function len($s)
    {
        return preg_match('/[\x80-\xff]/', $s) ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    /** Pythons s[start:stop] (tegn, ikke bytes); substr for ASCII. */
    public static function sub($s, $start, $length = null)
    {
        if (preg_match('/[\x80-\xff]/', $s)) {
            return mb_substr($s, $start, $length, 'UTF-8');
        }
        return $length === null ? (string) substr($s, $start) : (string) substr($s, $start, $length);
    }

    /** Python: nøgle(tok, sprog, uni) = loes(stem(tok)), eller _ascii(tok) for tal/modelnumre. $uni null = sprogpakkens v6-indstilling. */
    public static function nogle($tok, $sprog = 'da', $uni = null)
    {
        if ($uni === null) {
            $uni = LanguagePacks::uni($sprog);
        }
        $c = &self::$nogleCache[$uni ? $sprog . '+u' : $sprog];
        if (isset($c[$tok])) {
            return $c[$tok];
        }
        if (self::harTal($tok)) {
            $r = self::ascii($tok, $uni);
        } else {
            $r = self::loes(Stemmers::stem($sprog, mb_strtolower($tok, 'UTF-8')), $sprog, $uni);
        }
        $c[$tok] = $r;
        return $r;
    }
}

<?php
/**
 * Sprogpakker da/de/sv/fr/nb/es/it: identiske med SPROG i src/motor.py (NordicSearch v4, tag v4-frossen).
 * Filen er UTF-8.
 */
namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class LanguagePacks
{
    /** Tvungen v6-indstilling pr. sprog (array sprog => bool), bruges af tests; har forrang for sprogpakkens 'v6'. */
    public static $v6Override = array();

    /**
     * v6 (flagene UNICODE og INGEN_TOLERANCE, tag v6-F-frossen) for sproget. Standard er false i alle pakker = v5-adfærd.
     * Indekset skal bygges om, når indstillingen skiftes (nøgler og postings afhænger af tokeniseringen).
     */
    public static function v6($sprog)
    {
        if (isset(self::$v6Override[$sprog])) {
            return (bool) self::$v6Override[$sprog];
        }
        if (self::$v6Default === null) {
            self::$v6Default = array();
            foreach (self::all() as $k => $p) {
                self::$v6Default[$k] = !empty($p['v6']);
            }
        }
        return !empty(self::$v6Default[$sprog]);
    }

    private static $v6Default = null;

    /** Tvungen U-indstilling pr. sprog (array sprog => bool), bruges af tests; har forrang for sprogpakkens 'unicode'. */
    public static $unicodeOverride = array();

    /**
     * Variant U (kun flaget UNICODE, ikke INGEN_TOLERANCE) for sproget. Selvstændig af 'v6'.
     * Indekset skal bygges om, når indstillingen skiftes (nøgler og postings afhænger af tokeniseringen).
     */
    public static function unicode($sprog)
    {
        if (isset(self::$unicodeOverride[$sprog])) {
            return (bool) self::$unicodeOverride[$sprog];
        }
        if (self::$unicodeDefault === null) {
            self::$unicodeDefault = array();
            foreach (self::all() as $k => $p) {
                self::$unicodeDefault[$k] = !empty($p['unicode']);
            }
        }
        return !empty(self::$unicodeDefault[$sprog]);
    }

    private static $unicodeDefault = null;

    /** Om sproget tokeniseres med UNICODE (v6 eller variant U). */
    public static function uni($sprog)
    {
        return self::v6($sprog) || self::unicode($sprog);
    }

    public static function get($sprog)
    {
        $p = self::all();
        if (!isset($p[$sprog])) {
            throw new \InvalidArgumentException('Unknown language: ' . esc_html($sprog));
        }
        return $p[$sprog];
    }

    public static function all()
    {
        return array(
            'da' => array(
                'stemmer' => 'danish',
                'stop' => explode(' ', 'og i til med af for på paa en et den det de som er fra der kr dkk til'),
                'praep' => explode(' ', 'i til med af for på paa fra uden om ved'),
                'fuge' => array('s', 'e'),
                'mellem' => 'mellem\s*(\d+)\s*(?:kr\.?|,-)?\s*og\s*(\d+)',
                'max' => '(?:under|max|maks|højst|hoejst|billigere end|op til|<)\s*(\d+)\s*(?:kr\.?|,-|dkk)?',
                'min' => '(?:over|min|mindst|fra|dyrere end|>)\s*(\d+)\s*(?:kr\.?|,-|dkk)',
                'uden' => 'uden',
                'delnoegle' => false,
                'v6' => false,
                'unicode' => true,
            ),
            'de' => array(
                'stemmer' => 'german',
                'stop' => explode(' ', 'und oder in im mit für fuer von vom zu zum zur der die das den dem des ein eine einen einem '
                    . 'einer auf an am aus bei bis ab für eur euro'),
                'praep' => explode(' ', 'mit für fuer aus von vom zu zum zur ohne bei an auf in im'),
                'fuge' => array('s', 'es', 'n', 'en', 'er', 'e', 'ens'),
                'mellem' => 'zwischen\s*(\d+)\s*(?:€|eur|euro)?\s*und\s*(\d+)',
                'max' => '(?:unter|bis|max|maximal|höchstens|hoechstens|billiger als|<)\s*(\d+)\s*(?:€|eur|euro|,-)?',
                'min' => '(?:über|ueber|ab|mindestens|teurer als|>)\s*(\d+)\s*(?:€|eur|euro)',
                'uden' => 'ohne',
                'delnoegle' => true,
                'v6' => false,
                'unicode' => true,
            ),
            'sv' => array(
                'stemmer' => 'swedish',
                'stop' => explode(' ', 'och i till med av för på en ett den det de som är från kr sek till'),
                'praep' => explode(' ', 'i till med av för på från utan om vid'),
                'fuge' => array('s', 'a', 'o', 'u', 'e'),
                'mellem' => 'mellan\s*(\d+)\s*(?:kr\.?|:-|sek)?\s*och\s*(\d+)',
                'max' => '(?:under|max|högst|hoegst|billigare än|upp till|<)\s*(\d+)\s*(?:kr\.?|:-|sek)?',
                'min' => '(?:över|oever|minst|från|dyrare än|>)\s*(\d+)\s*(?:kr\.?|:-|sek)',
                'uden' => 'utan',
                'delnoegle' => true,
                'v6' => false,
                'unicode' => false,
            ),
            'nl' => array(
                'stemmer' => 'dutch_porter',
                'stop' => explode(' ', 'en of in met voor van de het een op aan uit bij tot te eur euro'),
                'praep' => explode(' ', 'met voor uit van aan op bij in zonder tot'),
                'fuge' => array('s', 'en', 'e'),
                'mellem' => 'tussen\s*(\d+)\s*(?:€|eur|euro)?\s*en\s*(\d+)',
                'max' => '(?:onder|tot|max|maximaal|hoogstens|goedkoper dan|<)\s*(\d+)\s*(?:€|eur|euro|,-)?',
                'min' => '(?:boven|vanaf|minimaal|minstens|duurder dan|>)\s*(\d+)\s*(?:€|eur|euro)',
                'uden' => 'zonder',
                'delnoegle' => true,
                'v6' => false,
                'unicode' => false,
            ),
            'fr' => array(
                'stemmer' => 'french',
                'stop' => explode(' ', 'et ou de du des d le la les l un une pour avec en sur au aux à a eur euro euros'),
                'praep' => explode(' ', 'avec pour de du des en sur sans à au aux par'),
                'fuge' => array(),
                'mellem' => 'entre\s*(\d+)\s*(?:€|eur|euros?)?\s*et\s*(\d+)',
                'max' => '(?:moins de|max|maximum|jusqu\'à|jusqua|à moins de|<)\s*(\d+)\s*(?:€|eur|euros?)?',
                'min' => '(?:plus de|à partir de|min|minimum|>)\s*(\d+)\s*(?:€|eur|euros?)',
                'uden' => 'sans',
                'delnoegle' => false,
                'v6' => false,
                'unicode' => false,
            ),
            'nb' => array(
                'stemmer' => 'norwegian',
                'stop' => explode(' ', 'og i til med av for på paa en et ei den det de som er fra kr nok'),
                'praep' => explode(' ', 'i til med av for på paa fra uten om ved'),
                'fuge' => array('s', 'e'),
                'mellem' => 'mellom\s*(\d+)\s*(?:kr\.?|,-|nok)?\s*og\s*(\d+)',
                'max' => '(?:under|max|maks|høyst|hoeyst|billigere enn|opp til|<)\s*(\d+)\s*(?:kr\.?|,-|nok)?',
                'min' => '(?:over|min|minst|fra|dyrere enn|>)\s*(\d+)\s*(?:kr\.?|,-|nok)',
                'uden' => 'uten',
                'delnoegle' => false,
                'v6' => false,
                'unicode' => true,
            ),
            'es' => array(
                'stemmer' => 'spanish',
                'stop' => explode(' ', 'y o de del la el los las un una para con en por al a eur euro euros'),
                'praep' => explode(' ', 'con para de del en por sin a al'),
                'fuge' => array(),
                'mellem' => 'entre\s*(\d+)\s*(?:€|eur|euros?)?\s*y\s*(\d+)',
                'max' => '(?:menos de|max|máximo|maximo|hasta|por debajo de|<)\s*(\d+)\s*(?:€|eur|euros?)?',
                'min' => '(?:más de|mas de|desde|mínimo|minimo|>)\s*(\d+)\s*(?:€|eur|euros?)',
                'uden' => 'sin',
                'delnoegle' => false,
                'v6' => false,
                'unicode' => true,
            ),
            'it' => array(
                'stemmer' => 'italian',
                'stop' => explode(' ', 'e o di del della dei delle dello degli il lo la i gli le un una uno per con in su da al alla all dell nell sull dall nel nella nei nelle sul sulla sui sulle dal dalla dai dalle piu pi eur euro'),
                'praep' => explode(' ', 'con per di da in su senza a al alla all dell nell sull dall nel nella nelle sul sulla sulle dal dalla dello degli'),
                'fuge' => array(),
                'mellem' => 'tra\s*(\d+)\s*(?:€|eur|euro)?\s*e\s*(\d+)',
                'max' => '(?:sotto|meno di|max|massimo|fino a|<)\s*(\d+)\s*(?:€|eur|euro)?',
                'min' => '(?:sopra|più di|piu di|da|minimo|>)\s*(\d+)\s*(?:€|eur|euro)',
                'uden' => 'senza',
                'delnoegle' => false,
                'v6' => false,
                'unicode' => true,
            ),
        );
    }
}

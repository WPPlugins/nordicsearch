<?php
/**
 * Snowball-stemmere (da, de, sv, fr, nb, es, it, nl) via den vendorede wamania/php-stemmer (MIT) i ../../vendor-stemmer/.
 * Klasserne ligger i navnerummet NordicSearch\Vendor\Snowball, så de aldrig kolliderer med et andet plugin, der
 * leverer wamania/php-stemmer. Skal give samme stammer som PyStemmer; rettelser står i vendor-stemmer/PATCHES.txt.
 */
namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Stemmers
{
    private static $inst = array();
    private static $loaded = false;

    private static function load()
    {
        if (self::$loaded) {
            return;
        }
        $d = dirname(__DIR__, 2) . '/vendor-stemmer/Stemmer';
        $files = array(
            'Stemmer' => 'Stemmer.php',
            'Snowball' => 'Snowball.php',
            'Danish' => 'Danish.php',
            'German' => 'German.php',
            'Swedish' => 'Swedish.php',
            'French' => 'French.php',
            'Norwegian' => 'Norwegian.php',
            'Spanish' => 'Spanish.php',
            'Italian' => 'Italian.php',
            'Dutch' => 'Dutch.php',
        );
        foreach ($files as $class => $file) {
            $fq = __NAMESPACE__ . '\\Vendor\\Snowball\\' . $class;
            if (!class_exists($fq, false) && !interface_exists($fq, false)) {
                require_once $d . '/' . $file;
            }
        }
        self::$loaded = true;
    }

    public static function stem($sprog, $ord)
    {
        if (!isset(self::$inst[$sprog])) {
            self::load();
            switch ($sprog) {
                case 'da':
                    self::$inst[$sprog] = new Vendor\Snowball\Danish();
                    break;
                case 'de':
                    self::$inst[$sprog] = new Vendor\Snowball\German();
                    break;
                case 'sv':
                    self::$inst[$sprog] = new Vendor\Snowball\Swedish();
                    break;
                case 'fr':
                    self::$inst[$sprog] = new Vendor\Snowball\French();
                    break;
                case 'nb':
                    self::$inst[$sprog] = new Vendor\Snowball\Norwegian();
                    break;
                case 'es':
                    self::$inst[$sprog] = new Vendor\Snowball\Spanish();
                    break;
                case 'it':
                    self::$inst[$sprog] = new Vendor\Snowball\Italian();
                    break;
                case 'nl':
                    self::$inst[$sprog] = new Vendor\Snowball\Dutch();
                    break;
                default:
                    throw new \InvalidArgumentException('Unknown language: ' . esc_html($sprog));
            }
        }
        return self::$inst[$sprog]->stem($ord);
    }
}

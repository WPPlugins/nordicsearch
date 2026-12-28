<?php
/**
 * Efterligner iterationsrækkefølgen i CPython 3.13's set() af ikke-negative heltal (hash(n) == n).
 * Motoren itererer over et Python-set af varenumre; rækkefølgen afgør, hvem der vinder ved lige point
 * (sorted() er stabil over dict-indsættelsesrækkefølgen). Uden dette er paritet ikke mulig.
 */
namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class PySet
{
    private $t;
    private $mask = 7;
    private $fill = 0;
    private $used = 0;

    public function __construct()
    {
        $this->t = array_fill(0, 8, null);
    }

    public function add($key)
    {
        $t = &$this->t;
        $mask = $this->mask;
        $i = $key & $mask;
        $perturb = $key;
        while (true) {
            $probes = ($i + 9 <= $mask) ? 9 : 0;
            $j = $i;
            do {
                $e = $t[$j];
                if ($e === null) {
                    $t[$j] = $key;
                    $this->fill++;
                    $this->used++;
                    if ($this->fill * 5 < $mask * 3) {
                        return;
                    }
                    $this->resize($this->used > 50000 ? $this->used * 2 : $this->used * 4);
                    return;
                }
                if ($e === $key) {
                    return;
                }
                $j++;
            } while ($probes--);
            $perturb >>= 5;
            $i = ($i * 5 + 1 + $perturb) & $mask;
        }
    }

    private function resize($minused)
    {
        $newsize = 8;
        while ($newsize <= $minused) {
            $newsize <<= 1;
        }
        $newmask = $newsize - 1;
        $new = array_fill(0, $newsize, null);
        foreach ($this->t as $key) {
            if ($key === null) {
                continue;
            }
            $perturb = $key;
            $i = $key & $newmask;
            while (true) {
                if ($new[$i] === null) {
                    $new[$i] = $key;
                    break;
                }
                $found = false;
                if ($i + 9 <= $newmask) {
                    for ($j = 1; $j <= 9; $j++) {
                        if ($new[$i + $j] === null) {
                            $new[$i + $j] = $key;
                            $found = true;
                            break;
                        }
                    }
                }
                if ($found) {
                    break;
                }
                $perturb >>= 5;
                $i = ($i * 5 + 1 + $perturb) & $newmask;
            }
        }
        $this->t = $new;
        $this->mask = $newmask;
        $this->fill = $this->used;
    }

    /** @return int[] i Pythons iterationsrækkefølge */
    public function toList()
    {
        $out = array();
        foreach ($this->t as $k) {
            if ($k !== null) {
                $out[] = $k;
            }
        }
        return $out;
    }
}

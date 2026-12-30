<?php

namespace App\Services;

/**
 * Il passaggio dalle coordinate di una tavola a quelle di un'altra: uno
 * spostamento, una rotazione e una scala sola.
 *
 * Niente scale diverse sui due assi e niente deformazioni: due stampe della
 * stessa pianta differiscono solo per questo, e una trasformazione più libera
 * si adatterebbe anche a un punto segnato male, nascondendo l'errore invece di
 * mostrarlo nello scarto.
 *
 * I conti si fanno attorno al baricentro dei punti: un rilievo georeferenziato
 * ha coordinate da milioni, e senza si perderebbero i millimetri.
 */
final class Trasformazione
{
    private function __construct(
        private readonly float $daX,
        private readonly float $daY,
        private readonly float $aX,
        private readonly float $aY,
        private readonly float $re,
        private readonly float $im,
        /** Quanti punti l'hanno determinata. */
        public readonly int $punti,
        /** Lo scarto peggiore sui punti, in unità della tavola di arrivo. Null con due soli punti: tornano sempre. */
        public readonly ?float $scarto,
        /** Lo stesso scarto in parte della distanza fra i punti: si confronta fra tavole in unità diverse. */
        public readonly ?float $scartoRelativo,
    ) {}

    /**
     * Ai minimi quadrati, dai punti con lo stesso nome sulle due tavole.
     * Null se quelli in comune sono meno di due, o cadono uno sull'altro.
     *
     * @param  array<string, array{x: float, y: float}>  $da
     * @param  array<string, array{x: float, y: float}>  $a
     */
    public static function fra(array $da, array $a): ?self
    {
        $nomi = array_keys(array_intersect_key($da, $a));
        $n = count($nomi);

        if ($n < 2) {
            return null;
        }

        $media = fn (array $punti, string $asse) => array_sum(array_map(fn ($k) => $punti[$k][$asse], $nomi)) / $n;
        [$daX, $daY, $aX, $aY] = [$media($da, 'x'), $media($da, 'y'), $media($a, 'x'), $media($a, 'y')];

        $re = $im = $quadratiDa = $quadratiA = 0.0;

        foreach ($nomi as $k) {
            [$x, $y, $u, $v] = [$da[$k]['x'] - $daX, $da[$k]['y'] - $daY, $a[$k]['x'] - $aX, $a[$k]['y'] - $aY];
            $re += $x * $u + $y * $v;
            $im += $x * $v - $y * $u;
            $quadratiDa += $x * $x + $y * $y;
            $quadratiA += $u * $u + $v * $v;
        }

        if ($quadratiDa <= 0.0 || $quadratiA <= 0.0 || hypot($re, $im) <= 0.0) {
            return null;
        }

        $re /= $quadratiDa;
        $im /= $quadratiDa;

        if ($n === 2) {
            return new self($daX, $daY, $aX, $aY, $re, $im, $n, null, null);
        }

        $scarto = 0.0;
        foreach ($nomi as $k) {
            [$x, $y] = [$da[$k]['x'] - $daX, $da[$k]['y'] - $daY];
            $scarto = max($scarto, hypot($re * $x - $im * $y + $aX - $a[$k]['x'], $im * $x + $re * $y + $aY - $a[$k]['y']));
        }

        return new self($daX, $daY, $aX, $aY, $re, $im, $n, $scarto, $scarto / sqrt($quadratiA / $n));
    }

    /** @return array{x: float, y: float} */
    public function punto(float $x, float $y): array
    {
        [$x, $y] = [$x - $this->daX, $y - $this->daY];

        return [
            'x' => $this->re * $x - $this->im * $y + $this->aX,
            'y' => $this->im * $x + $this->re * $y + $this->aY,
        ];
    }

    /** Una direzione in gradi antiorari, girata quanto è girata la tavola: in (-180, 180]. */
    public function direzione(?float $gradi): ?float
    {
        if ($gradi === null) {
            return null;
        }

        $g = fmod($gradi + rad2deg(atan2($this->im, $this->re)), 360.0);

        return $g <= -180.0 ? $g + 360.0 : ($g > 180.0 ? $g - 360.0 : $g);
    }
}

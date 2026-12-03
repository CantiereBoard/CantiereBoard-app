<?php

namespace Database\Seeders\Demo;

/**
 * Uno scrittore di DXF R12 ridotto all'osso, per la pianta della demo.
 *
 * Il DXF è testo: coppie di righe, un codice di gruppo e un valore. Per una
 * pianta bastano linee, archi, cerchi e testi, più la tabella dei livelli con
 * un colore ciascuno. `$INSUNITS = 6` dice che le misure sono in metri, così il
 * visualizzatore misura giusto senza calibrazione.
 */
class Dxf
{
    /** Livello => colore ACI. */
    private const LIVELLI = [
        'MURI' => 7,
        'PORTE' => 3,
        'FINESTRE' => 5,
        'LOCALI' => 2,
        'ARREDI' => 8,
        'QUOTE' => 1,
        'CARTIGLIO' => 7,
    ];

    /** @var list<string> */
    private array $entita = [];

    public function linea(string $livello, float $x1, float $y1, float $x2, float $y2): void
    {
        $this->entita[] = $this->coppie([
            0 => 'LINE', 8 => $livello,
            10 => $x1, 20 => $y1, 30 => 0,
            11 => $x2, 21 => $y2, 31 => 0,
        ]);
    }

    public function rettangolo(string $livello, float $x1, float $y1, float $x2, float $y2): void
    {
        $this->linea($livello, $x1, $y1, $x2, $y1);
        $this->linea($livello, $x2, $y1, $x2, $y2);
        $this->linea($livello, $x2, $y2, $x1, $y2);
        $this->linea($livello, $x1, $y2, $x1, $y1);
    }

    public function cerchio(string $livello, float $x, float $y, float $raggio): void
    {
        $this->entita[] = $this->coppie([0 => 'CIRCLE', 8 => $livello, 10 => $x, 20 => $y, 30 => 0, 40 => $raggio]);
    }

    /** Angoli in gradi, in senso antiorario come vuole il DXF. */
    public function arco(string $livello, float $x, float $y, float $raggio, float $da, float $a): void
    {
        $this->entita[] = $this->coppie([
            0 => 'ARC', 8 => $livello, 10 => $x, 20 => $y, 30 => 0, 40 => $raggio, 50 => $da, 51 => $a,
        ]);
    }

    public function testo(string $livello, float $x, float $y, float $altezza, string $testo): void
    {
        $this->entita[] = $this->coppie([0 => 'TEXT', 8 => $livello, 10 => $x, 20 => $y, 30 => 0, 40 => $altezza, 1 => $testo]);
    }

    public function contenuto(): string
    {
        $livelli = '';
        foreach (self::LIVELLI as $nome => $colore) {
            $livelli .= $this->coppie([0 => 'LAYER', 2 => $nome, 70 => 0, 62 => $colore, 6 => 'CONTINUOUS']);
        }

        return implode('', [
            $this->coppie([0 => 'SECTION', 2 => 'HEADER']),
            $this->coppie([9 => '$ACADVER', 1 => 'AC1009']),
            $this->coppie([9 => '$INSUNITS', 70 => 6]),
            $this->coppie([0 => 'ENDSEC']),
            $this->coppie([0 => 'SECTION', 2 => 'TABLES']),
            $this->coppie([0 => 'TABLE', 2 => 'LTYPE', 70 => 1]),
            $this->coppie([0 => 'LTYPE', 2 => 'CONTINUOUS', 70 => 0, 3 => 'Solid line', 72 => 65, 73 => 0, 40 => 0.0]),
            $this->coppie([0 => 'ENDTAB']),
            $this->coppie([0 => 'TABLE', 2 => 'LAYER', 70 => count(self::LIVELLI)]),
            $livelli,
            $this->coppie([0 => 'ENDTAB']),
            $this->coppie([0 => 'ENDSEC']),
            $this->coppie([0 => 'SECTION', 2 => 'ENTITIES']),
            implode('', $this->entita),
            $this->coppie([0 => 'ENDSEC']),
            $this->coppie([0 => 'EOF']),
        ]);
    }

    /** @param array<int, string|int|float> $coppie */
    private function coppie(array $coppie): string
    {
        $righe = '';
        foreach ($coppie as $codice => $valore) {
            $righe .= $codice."\n".(is_float($valore) ? $this->numero($valore) : $valore)."\n";
        }

        return $righe;
    }

    private function numero(float $n): string
    {
        // Mai la notazione esponenziale né la virgola decimale: il DXF vuole il punto.
        return rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.') ?: '0';
    }
}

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

    /** Livello => colore con cui la miniatura lo disegna, su fondo bianco. */
    private const COLORI_MINIATURA = [
        'MURI' => [28, 39, 51],
        'PORTE' => [26, 143, 58],
        'FINESTRE' => [31, 95, 191],
        'LOCALI' => [150, 110, 0],
        'ARREDI' => [138, 143, 150],
        'QUOTE' => [192, 57, 43],
        'CARTIGLIO' => [28, 39, 51],
    ];

    /** @var list<string> */
    private array $entita = [];

    /**
     * Le stesse entità, in chiaro, per disegnarne la miniatura.
     *
     * @var list<array<string, mixed>>
     */
    private array $forme = [];

    public function linea(string $livello, float $x1, float $y1, float $x2, float $y2): void
    {
        $this->forme[] = compact('livello', 'x1', 'y1', 'x2', 'y2') + ['tipo' => 'linea'];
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
        $this->forme[] = compact('livello', 'x', 'y', 'raggio') + ['tipo' => 'arco', 'da' => 0.0, 'a' => 360.0];
        $this->entita[] = $this->coppie([0 => 'CIRCLE', 8 => $livello, 10 => $x, 20 => $y, 30 => 0, 40 => $raggio]);
    }

    /** Angoli in gradi, in senso antiorario come vuole il DXF. */
    public function arco(string $livello, float $x, float $y, float $raggio, float $da, float $a): void
    {
        $this->forme[] = compact('livello', 'x', 'y', 'raggio', 'da', 'a') + ['tipo' => 'arco'];
        $this->entita[] = $this->coppie([
            0 => 'ARC', 8 => $livello, 10 => $x, 20 => $y, 30 => 0, 40 => $raggio, 50 => $da, 51 => $a,
        ]);
    }

    public function testo(string $livello, float $x, float $y, float $altezza, string $testo): void
    {
        $this->forme[] = compact('livello', 'x', 'y', 'altezza', 'testo') + ['tipo' => 'testo'];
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

    /**
     * La miniatura della pianta, in PNG: quella che il browser farebbe aprendo
     * la tavola. Nella demo il visitatore non carica file, miniature comprese,
     * e senza questa l'elenco dei disegni resterebbe di riquadri vuoti.
     *
     * Si disegna al doppio e si rimpicciolisce: GD non smussa le linee, e il
     * ricampionamento è il modo più semplice di non farle scalettare.
     */
    public function png(int $lato, ?string $font): string
    {
        $xs = $ys = [];
        foreach ($this->forme as $f) {
            if ($f['tipo'] === 'linea') {
                array_push($xs, $f['x1'], $f['x2']);
                array_push($ys, $f['y1'], $f['y2']);
            } elseif ($f['tipo'] === 'arco') {
                array_push($xs, $f['x'] - $f['raggio'], $f['x'] + $f['raggio']);
                array_push($ys, $f['y'] - $f['raggio'], $f['y'] + $f['raggio']);
            } else {
                // La larghezza di un testo, a occhio: sei decimi dell'altezza per lettera.
                array_push($xs, $f['x'], $f['x'] + mb_strlen($f['testo']) * $f['altezza'] * 0.6);
                array_push($ys, $f['y'], $f['y'] + $f['altezza']);
            }
        }

        $larghezza = max($xs) - min($xs);
        $altezza = max($ys) - min($ys);
        $grande = $lato * 2;
        $margine = $grande * 0.05;
        $scala = ($grande - 2 * $margine) / max($larghezza, $altezza);
        $w = (int) ceil($larghezza * $scala + 2 * $margine);
        $h = (int) ceil($altezza * $scala + 2 * $margine);
        $x = fn (float $v) => (int) round($margine + ($v - min($xs)) * $scala);
        // Il CAD ha la y in su, l'immagine in giù.
        $y = fn (float $v) => (int) round($h - $margine - ($v - min($ys)) * $scala);

        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagesetthickness($img, 3);

        foreach ($this->forme as $f) {
            $colore = imagecolorallocate($img, ...self::COLORI_MINIATURA[$f['livello']]);

            if ($f['tipo'] === 'linea') {
                imageline($img, $x($f['x1']), $y($f['y1']), $x($f['x2']), $y($f['y2']), $colore);
            } elseif ($f['tipo'] === 'arco') {
                // Ribaltata la y, il verso antiorario del DXF diventa orario,
                // che è quello in cui GD conta gli angoli: si scambiano e si
                // cambiano di segno.
                $diametro = (int) round(2 * $f['raggio'] * $scala);
                imagearc($img, $x($f['x']), $y($f['y']), $diametro, $diametro, (int) round(-$f['a']), (int) round(-$f['da']), $colore);
            } elseif ($font !== null) {
                imagettftext($img, $f['altezza'] * $scala * 0.75, 0, $x($f['x']), $y($f['y']), $colore, $font, $f['testo']);
            }
        }

        $piccola = imagecreatetruecolor((int) round($w / 2), (int) round($h / 2));
        imagecopyresampled($piccola, $img, 0, 0, 0, 0, imagesx($piccola), imagesy($piccola), $w, $h);

        ob_start();
        imagepng($piccola);
        $png = (string) ob_get_clean();
        imagedestroy($img);
        imagedestroy($piccola);

        return $png;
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

<?php

namespace App\Services;

/**
 * Gli appunti scritti sopra una foto, come SVG che la foto la richiama.
 *
 * Serve all'archivio del cantiere: lì dentro c'è roba che si apre, e un JSON
 * di coordinate non si apre. L'SVG sì — con un doppio clic, in qualunque
 * browser — e mostra la foto con sopra i tratti, i testi e le quote come li ha
 * lasciati chi li ha scritti.
 *
 * La foto **non è dentro** l'SVG: è richiamata per nome, ed è il file che sta
 * accanto nella stessa cartella. Metterla dentro in base64 avrebbe raddoppiato
 * il peso dell'archivio per ogni foto annotata, e l'originale ci sarebbe stato
 * comunque. E non si compone un JPEG qui sul server, perché vorrebbe dire
 * decodificare foto da decine di megapixel solo per tirarci sopra due righe.
 *
 * Il disegno degli elementi è lo stesso di `AppuntiFoto.vue`, che li mostra a
 * schermo: chi cambia la forma di una quota là la cambia anche qui, o il
 * fascicolo consegnato non somiglierebbe a quello che si vedeva.
 */
class AppuntiFotoSvg
{
    /**
     * @param  array<string, mixed>  $appunti  nel formato di `FotografieController::validaAppunti()`
     * @param  string  $foto  il nome del file della foto, relativo all'SVG
     */
    public function scrivi(array $appunti, string $foto): string
    {
        $l = $this->n((float) ($appunti['larghezza'] ?? 0));
        $a = $this->n((float) ($appunti['altezza'] ?? 0));
        $href = $this->x(rawurlencode($foto));

        $svg = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            // Senza larghezza e altezza, solo il `viewBox`: aperto nel browser
            // si adatta alla finestra, invece di mostrare un angolo della foto
            // a grandezza naturale con le barre di scorrimento.
            ."<svg xmlns=\"http://www.w3.org/2000/svg\" xmlns:xlink=\"http://www.w3.org/1999/xlink\" viewBox=\"0 0 {$l} {$a}\">\n"
            // Tutti e due gli attributi: `href` lo leggono i browser di oggi,
            // `xlink:href` i programmi di grafica che si fermano a SVG 1.1.
            ."<image href=\"{$href}\" xlink:href=\"{$href}\" x=\"0\" y=\"0\" width=\"{$l}\" height=\"{$a}\" preserveAspectRatio=\"none\"/>\n";

        foreach ($appunti['elementi'] ?? [] as $elemento) {
            $svg .= match ($elemento['tipo'] ?? null) {
                'tratto' => $this->tratto($elemento),
                'testo' => $this->testo($elemento, (float) ($appunti['larghezza'] ?? 0)),
                'quota' => $this->quota($elemento),
                default => '',
            };
        }

        return $svg."</svg>\n";
    }

    /**
     * Un tratto a mano: una curva che passa per i punti e si spezza negli
     * spigoli, come a schermo (`resources/js/lib/tracciatoMano.js`, dove sta
     * il perché). Un punto solo è un tocco secco, e diventa un pallino.
     */
    private function tratto(array $t): string
    {
        $p = array_map('floatval', $t['punti'] ?? []);
        $colore = $this->colore($t['colore'] ?? '');
        $s = (float) ($t['spessore'] ?? 1);

        if (count($p) < 4) {
            return count($p) < 2 ? '' : sprintf("<circle cx=\"%s\" cy=\"%s\" r=\"%s\" fill=\"%s\"/>\n", $this->n($p[0]), $this->n($p[1]), $this->n($s / 2), $colore);
        }

        return sprintf(
            "<path d=\"%s\" fill=\"none\" stroke=\"%s\" stroke-width=\"%s\" stroke-linecap=\"round\" stroke-linejoin=\"round\"/>\n",
            self::tracciato($p, fn (float $v) => $this->n($v)), $colore, $this->n($s),
        );
    }

    /**
     * Il tracciato di un tratto: Catmull-Rom centripeta, spezzata dove il
     * tratto gira di più di sessanta gradi. Riga per riga come in
     * `tracciatoMano.js`.
     *
     * @param  list<float>  $p
     * @param  callable(float): string  $n
     */
    public static function tracciato(array $p, callable $n): string
    {
        $quanti = intdiv(count($p), 2);
        $x = fn (int $i) => $p[2 * $i];
        $y = fn (int $i) => $p[2 * $i + 1];
        $passo = fn (int $i, int $j) => sqrt(hypot($x($j) - $x($i), $y($j) - $y($i)));
        $liscio = function (int $i) use ($p, $quanti) {
            if ($i <= 0 || $i >= $quanti - 1) {
                return false;
            }

            $ax = $p[2 * $i] - $p[2 * $i - 2];
            $ay = $p[2 * $i + 1] - $p[2 * $i - 1];
            $bx = $p[2 * $i + 2] - $p[2 * $i];
            $by = $p[2 * $i + 3] - $p[2 * $i + 1];
            $l = hypot($ax, $ay) * hypot($bx, $by);

            return ! ($l > 0 && ($ax * $bx + $ay * $by) / $l < 0.5);
        };

        $d = 'M'.$n($x(0)).' '.$n($y(0));

        for ($i = 0; $i < $quanti - 1; $i++) {
            $j = $i + 1;
            $d2 = $passo($i, $j);
            [$c1x, $c1y, $c2x, $c2y] = [$x($i), $y($i), $x($j), $y($j)];

            if ($d2 > 0 && $liscio($i) && ($d1 = $passo($i - 1, $i)) > 0) {
                $k = 3 * $d1 * ($d1 + $d2);
                $a = 2 * $d1 * $d1 + 3 * $d1 * $d2 + $d2 * $d2;
                $c1x = ($d1 * $d1 * $x($j) - $d2 * $d2 * $x($i - 1) + $a * $x($i)) / $k;
                $c1y = ($d1 * $d1 * $y($j) - $d2 * $d2 * $y($i - 1) + $a * $y($i)) / $k;
            }

            if ($d2 > 0 && $liscio($j) && ($d3 = $passo($j, $j + 1)) > 0) {
                $k = 3 * $d3 * ($d3 + $d2);
                $a = 2 * $d3 * $d3 + 3 * $d3 * $d2 + $d2 * $d2;
                $c2x = ($d3 * $d3 * $x($i) - $d2 * $d2 * $x($j + 1) + $a * $x($j)) / $k;
                $c2y = ($d3 * $d3 * $y($i) - $d2 * $d2 * $y($j + 1) + $a * $y($j)) / $k;
            }

            $d .= 'C'.$n($c1x).' '.$n($c1y).' '.$n($c2x).' '.$n($c2y).' '.$n($x($j)).' '.$n($y($j));
        }

        return $d;
    }

    /**
     * Un testo, con l'alone bianco che lo fa leggere su qualunque foto.
     *
     * Va a capo dentro il suo riquadro, come a schermo; un testo scritto prima
     * che ci fossero i riquadri va a capo al bordo della foto, che è dove a
     * schermo lo si vede andare a capo.
     */
    private function testo(array $t, float $foto): string
    {
        $d = (float) ($t['dimensione'] ?? 12);
        $x = (float) ($t['x'] ?? 0);
        $y = (float) ($t['y'] ?? 0);
        $riquadro = isset($t['larghezza']) ? (float) $t['larghezza'] : ($foto > 0 ? max($foto - $x, $d * 3) : 0.0);
        $righe = self::aCapo((string) ($t['testo'] ?? ''), $riquadro, $d);

        $tspan = '';

        foreach ($righe as $i => $riga) {
            $tspan .= sprintf(
                '<tspan x="%s" y="%s">%s</tspan>',
                $this->n($x), $this->n($y + $d * (0.85 + 1.2 * $i)), $this->x($riga === '' ? ' ' : $riga),
            );
        }

        return sprintf(
            "<text font-family=\"sans-serif\" font-weight=\"600\" font-size=\"%s\" fill=\"%s\" stroke=\"#ffffff\" stroke-width=\"%s\" stroke-linejoin=\"round\" paint-order=\"stroke\" xml:space=\"preserve\">%s</text>\n",
            $this->n($d), $this->colore($t['colore'] ?? ''), $this->n($d * 0.18), $tspan,
        );
    }

    /**
     * Le righe di un testo dentro una larghezza, come `aCapo()` in
     * `resources/js/lib/riquadroTesto.js`.
     *
     * Là le parole si misurano col carattere vero; qui non c'è un browser, e
     * si stima: un carattere seminero senza grazie è largo in media poco più di
     * mezza grandezza. Le righe possono cadere una parola prima o dopo che a
     * schermo, ma restano dentro il riquadro, che è quello che conta: la stima
     * è un po' larga apposta.
     *
     * @return list<string>
     */
    public static function aCapo(string $testo, float $larghezza, float $dimensione): array
    {
        $battute = preg_split('/\r\n|\r|\n/', $testo) ?: [''];

        if ($larghezza <= 0 || $dimensione <= 0) {
            return $battute;
        }

        $perRiga = max(1, (int) floor($larghezza / ($dimensione * 0.6)));
        $righe = [];

        foreach ($battute as $battuta) {
            $riga = '';

            foreach (preg_split('/\s+/u', trim($battuta), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $parola) {
                $prova = $riga === '' ? $parola : $riga.' '.$parola;

                if (mb_strlen($prova) <= $perRiga) {
                    $riga = $prova;

                    continue;
                }

                if ($riga !== '') {
                    $righe[] = $riga;
                }

                // Una parola che da sola non ci sta si spezza a lettere.
                while (mb_strlen($parola) > $perRiga) {
                    $righe[] = mb_substr($parola, 0, $perRiga);
                    $parola = mb_substr($parola, $perRiga);
                }

                $riga = $parola;
            }

            $righe[] = $riga;
        }

        return $righe;
    }

    /**
     * Una linea di quotatura: la linea, le frecce, i trattini di fine e il
     * valore sopra, girato come la linea ma mai a testa in giù.
     */
    private function quota(array $q): string
    {
        $g = self::geometriaQuota($q);

        if ($g === null) {
            return '';
        }

        $colore = $this->colore($q['colore'] ?? '');
        $s = $this->n($g['s']);
        $alone = $this->n($g['s'] * 2.4);
        $linee = '';

        foreach ($g['segmenti'] as [$x1, $y1, $x2, $y2]) {
            $linee .= sprintf('M%s %s L%s %s ', $this->n($x1), $this->n($y1), $this->n($x2), $this->n($y2));
        }

        $frecce = '';

        foreach ($g['frecce'] as $f) {
            $frecce .= sprintf(
                '<polygon points="%s,%s %s,%s %s,%s" fill="%s"/>',
                $this->n($f[0]), $this->n($f[1]), $this->n($f[2]), $this->n($f[3]), $this->n($f[4]), $this->n($f[5]), $colore,
            );
        }

        return sprintf(
            "<g>"
            ."<path d=\"%s\" fill=\"none\" stroke=\"#ffffff\" stroke-opacity=\"0.85\" stroke-width=\"%s\" stroke-linecap=\"round\"/>"
            ."<path d=\"%s\" fill=\"none\" stroke=\"%s\" stroke-width=\"%s\" stroke-linecap=\"round\"/>"
            .'%s'
            ."<text transform=\"translate(%s %s) rotate(%s)\" x=\"0\" y=\"%s\" text-anchor=\"middle\" font-family=\"sans-serif\" font-weight=\"700\" font-size=\"%s\" fill=\"%s\" stroke=\"#ffffff\" stroke-width=\"%s\" stroke-linejoin=\"round\" paint-order=\"stroke\">%s</text>"
            ."</g>\n",
            $linee, $alone, $linee, $colore, $s, $frecce,
            $this->n($g['mx']), $this->n($g['my']), $this->n($g['angolo']), $this->n($g['testoY']),
            $this->n($g['d']), $colore, $this->n($g['d'] * 0.18), $this->x((string) ($q['valore'] ?? '')),
        );
    }

    /**
     * Le misure di una quota, le stesse di `geometriaQuota()` in
     * `AppuntiFoto.vue`.
     *
     * @return array{s: float, d: float, segmenti: list<array{float,float,float,float}>, frecce: list<list<float>>, mx: float, my: float, angolo: float, testoY: float}|null
     */
    public static function geometriaQuota(array $q): ?array
    {
        $p = array_map('floatval', $q['punti'] ?? []);

        if (count($p) < 4) {
            return null;
        }

        [$x1, $y1, $x2, $y2] = $p;
        $lunghezza = hypot($x2 - $x1, $y2 - $y1);

        if ($lunghezza <= 0) {
            return null;
        }

        $s = (float) ($q['spessore'] ?? 1);
        $d = (float) ($q['dimensione'] ?? 12);
        // Direzione della linea e la sua perpendicolare.
        $ux = ($x2 - $x1) / $lunghezza;
        $uy = ($y2 - $y1) / $lunghezza;
        $nx = -$uy;
        $ny = $ux;
        // Le frecce non più lunghe di un terzo della linea: su una quota corta
        // si mangerebbero tutta la linea.
        $freccia = min(max($s * 4, $d * 0.5), $lunghezza / 3);
        $mezza = $freccia * 0.35;
        $trattino = max($freccia, $d * 0.45);

        // Mai a testa in giù, e le verticali si leggono dal basso in alto,
        // come sulle tavole: l'angolo sta fra -90 (compreso) e 90 (escluso).
        $angolo = rad2deg(atan2($y2 - $y1, $x2 - $x1));

        if ($angolo >= 90) {
            $angolo -= 180;
        } elseif ($angolo < -90) {
            $angolo += 180;
        }

        return [
            's' => $s,
            'd' => $d,
            'segmenti' => [
                [$x1, $y1, $x2, $y2],
                [$x1 - $nx * $trattino, $y1 - $ny * $trattino, $x1 + $nx * $trattino, $y1 + $ny * $trattino],
                [$x2 - $nx * $trattino, $y2 - $ny * $trattino, $x2 + $nx * $trattino, $y2 + $ny * $trattino],
            ],
            'frecce' => [
                [$x1, $y1, $x1 + $ux * $freccia + $nx * $mezza, $y1 + $uy * $freccia + $ny * $mezza, $x1 + $ux * $freccia - $nx * $mezza, $y1 + $uy * $freccia - $ny * $mezza],
                [$x2, $y2, $x2 - $ux * $freccia + $nx * $mezza, $y2 - $uy * $freccia + $ny * $mezza, $x2 - $ux * $freccia - $nx * $mezza, $y2 - $uy * $freccia - $ny * $mezza],
            ],
            'mx' => ($x1 + $x2) / 2,
            'my' => ($y1 + $y2) / 2,
            'angolo' => $angolo,
            'testoY' => -($s * 1.5 + $d * 0.25),
        ];
    }

    /** Il colore è già stato controllato all'ingresso; qui si ricontrolla, costa niente. */
    private function colore(string $colore): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $colore) ? $colore : '#d92d20';
    }

    /** Un numero per l'SVG: punto decimale qualunque sia la lingua, due cifre bastano. */
    private function n(float $numero): string
    {
        $testo = rtrim(rtrim(sprintf('%.2F', $numero), '0'), '.');

        return $testo === '-0' ? '0' : $testo;
    }

    private function x(string $testo): string
    {
        return htmlspecialchars($testo, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

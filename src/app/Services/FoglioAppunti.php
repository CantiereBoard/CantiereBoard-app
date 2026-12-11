<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Scrive il PDF di una pagina per appunti: un A4 bianco, a righe, a quadretti
 * o a puntini.
 *
 * **Perché un PDF, e non un foglio disegnato dal browser.** Una pagina di
 * appunti è una tavola come le altre: sta nell'elenco, si apre, ci si scrive
 * sopra, si misura, si condivide con un link, ha la miniatura, entra nello
 * ZIP del cantiere e se ne va con lui. Tutto questo il modulo disegni lo sa
 * già fare con una planimetria PDF (vedi `MotorePdf`). Scrivendo un PDF vero,
 * il foglio prende tutto senza un «se è un foglio» sparso per il codice, e chi
 * lo scarica si porta via una pagina che si stampa.
 *
 * **Scritto a mano, e non con dompdf.** Sono quattro oggetti e qualche
 * centinaio di righe di disegno: dompdf passerebbe da HTML e CSS per arrivare
 * allo stesso posto, con una griglia che dipende da come impagina lui i
 * bordi. Qui ogni riga sta dove dice il conto.
 *
 * Il passo è quello dei quaderni: 8 mm fra le righe, 5 mm per quadretti e
 * puntini. Le coordinate del PDF sono punti tipografici (72 per pollice), e
 * gli appunti salvati stanno in quelle: per questo cambiare sfondo **non**
 * cambia la pagina, e i tratti restano dov'erano.
 */
class FoglioAppunti
{
    public const BIANCO = 'bianco';
    public const RIGHE = 'righe';
    public const QUADRETTI = 'quadretti';
    public const PUNTINI = 'puntini';

    public const SFONDI = [self::BIANCO, self::RIGHE, self::QUADRETTI, self::PUNTINI];

    /** A4 in punti tipografici, in verticale. */
    public const A4 = [595.28, 841.89];

    /** Un millimetro in punti. */
    private const MM = 72 / 25.4;

    /**
     * Il PDF, come stringa di byte.
     *
     * @param  bool  $orizzontale  A4 coricato invece che in piedi
     */
    public function scrivi(string $sfondo, bool $orizzontale = false): string
    {
        if (! in_array($sfondo, self::SFONDI, true)) {
            throw new InvalidArgumentException("Sfondo sconosciuto: {$sfondo}");
        }

        [$l, $a] = $orizzontale ? array_reverse(self::A4) : self::A4;

        $disegno = match ($sfondo) {
            self::BIANCO => '',
            self::RIGHE => $this->righe($l, $a),
            self::QUADRETTI => $this->quadretti($l, $a),
            self::PUNTINI => $this->puntini($l, $a),
        };

        return $this->documento($l, $a, $disegno);
    }

    /**
     * Le misure di una pagina scritta da qui: si leggono dal `MediaBox`.
     *
     * Serve quando si cambia sfondo, per rifare il foglio con lo stesso
     * orientamento senza tenerlo in una colonna in più. Un file che non è
     * nostro — non dovrebbe capitare — vale come A4 in piedi.
     */
    public function eOrizzontale(string $pdf): bool
    {
        if (! preg_match('#/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]#', $pdf, $m)) {
            return false;
        }

        return (float) $m[1] > (float) $m[2];
    }

    /**
     * Righe orizzontali a 8 mm, con un margine sopra e sotto come nei
     * quaderni: la prima riga non sta sul bordo del foglio.
     */
    private function righe(float $l, float $a): string
    {
        $passo = 8 * self::MM;
        $s = "0.70 0.79 0.88 RG 0.5 w\n";

        for ($y = $a - 20 * self::MM; $y > 12 * self::MM; $y -= $passo) {
            $s .= sprintf("0 %.2F m %.2F %.2F l\n", $y, $l, $y);
        }

        return $s."S\n";
    }

    /**
     * Quadretti da 5 mm su tutto il foglio, centrati: i mezzi quadretti
     * avanzano uguali sui due lati invece di finire tutti a destra.
     */
    private function quadretti(float $l, float $a): string
    {
        $passo = 5 * self::MM;
        $s = "0.76 0.83 0.90 RG 0.35 w\n";

        foreach ($this->passi($l, $passo) as $x) {
            $s .= sprintf("%.2F 0 m %.2F %.2F l\n", $x, $x, $a);
        }

        foreach ($this->passi($a, $passo) as $y) {
            $s .= sprintf("0 %.2F m %.2F %.2F l\n", $y, $l, $y);
        }

        return $s."S\n";
    }

    /**
     * Un puntino ogni 5 mm, dove si incrocerebbero i quadretti.
     *
     * Ogni puntino è un quadratino pieno di mezzo millimetro scarso: a quella
     * misura l'occhio non distingue un quadrato da un cerchio, e un cerchio
     * vorrebbe quattro curve per ognuno dei duemila e passa puntini della
     * pagina. Una linea lunga zero con le estremità tonde sarebbe più
     * elegante, ma la tela del browser la scarta senza disegnarla.
     */
    private function puntini(float $l, float $a): string
    {
        $passo = 5 * self::MM;
        $lato = 1.3;
        $s = "0.55 0.60 0.66 rg\n";

        foreach ($this->passi($l, $passo) as $x) {
            foreach ($this->passi($a, $passo) as $y) {
                $s .= sprintf("%.2F %.2F %.2F %.2F re\n", $x - $lato / 2, $y - $lato / 2, $lato, $lato);
            }
        }

        return $s."f\n";
    }

    /**
     * Le posizioni a passo fisso lungo un lato, centrate e senza toccare il
     * bordo.
     *
     * @return list<float>
     */
    private function passi(float $lunghezza, float $passo): array
    {
        $quanti = (int) floor($lunghezza / $passo);
        $inizio = ($lunghezza - ($quanti - 1) * $passo) / 2;
        $passi = [];

        for ($i = 0; $i < $quanti; $i++) {
            $passi[] = $inizio + $i * $passo;
        }

        return $passi;
    }

    /**
     * Il file: catalogo, albero delle pagine, la pagina e il suo disegno, con
     * la tabella dei riferimenti incrociati che il formato vuole in fondo.
     *
     * Il disegno si comprime quando zlib c'è (quasi sempre): i puntini sono
     * sessanta kilobyte di testo ripetitivo che diventano pochi kilobyte.
     */
    private function documento(float $l, float $a, string $disegno): string
    {
        $filtro = '';

        if (function_exists('gzcompress')) {
            $disegno = gzcompress($disegno, 9);
            $filtro = ' /Filter /FlateDecode';
        }

        $oggetti = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << >> /Contents 4 0 R >>', $l, $a),
            '<< /Length '.strlen($disegno).$filtro." >>\nstream\n".$disegno."\nendstream",
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $posizioni = [];

        foreach ($oggetti as $i => $oggetto) {
            $posizioni[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$oggetto}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($oggetti) + 1)."\n"."0000000000 65535 f \n";

        foreach ($posizioni as $posizione) {
            $pdf .= sprintf("%010d 00000 n \n", $posizione);
        }

        $pdf .= 'trailer'."\n".'<< /Size '.(count($oggetti) + 1).' /Root 1 0 R >>'."\n"
            .'startxref'."\n".$xref."\n".'%%EOF'."\n";

        return $pdf;
    }
}

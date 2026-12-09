<?php

namespace Database\Seeders\Demo;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;

/**
 * I file della demo, fatti al momento invece di stare nel repository.
 *
 * Una pianta in DXF, qualche PDF e una manciata di foto: abbastanza perché chi
 * prova la demo apra una tavola, metta un punto, scorra la cronologia delle
 * foto e scarichi un DURC. Generarli costa un secondo, e così nel repository
 * non entrano file binari, che git non sa confrontare e che ogni clone si
 * porterebbe dietro.
 *
 * Le foto sono disegni, non fotografie: un edificio stilizzato con ponteggio,
 * cielo e didascalia. Chi le vede capisce che sono di esempio, e non ci sono
 * diritti di nessuno da rispettare. Se un giorno si vorranno foto vere, basta
 * metterle in `database/seeders/Demo/foto/`: `foto()` usa quelle quando ci
 * sono.
 *
 * Ogni metodo restituisce un UploadedFile pronto per le API, scritto in una
 * cartella temporanea che `pulisci()` toglie alla fine.
 */
class MaterialeDemo
{
    private string $cartella;

    /** @var list<string> */
    private array $fotoVere;

    private int $prossimaFotoVera = 0;

    public function __construct()
    {
        $this->cartella = sys_get_temp_dir().'/cantiereboard-demo-'.bin2hex(random_bytes(4));
        mkdir($this->cartella, 0700, true);

        $this->fotoVere = glob(__DIR__.'/foto/*.{jpg,jpeg,JPG,JPEG}', GLOB_BRACE) ?: [];
        sort($this->fotoVere);
    }

    public function pulisci(): void
    {
        foreach (glob($this->cartella.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cartella);
    }

    private function file(string $nome, string $contenuto, string $mime): UploadedFile
    {
        $percorso = $this->cartella.'/'.$nome;
        file_put_contents($percorso, $contenuto);

        // `test: true` perché il file non arriva da un modulo: senza, Symfony
        // lo rifiuterebbe come caricamento non valido.
        return new UploadedFile($percorso, $nome, $mime, null, true);
    }

    // --- PDF ---------------------------------------------------------------

    /**
     * Un documento di una pagina, con la fascia «ESEMPIO» in diagonale: chi lo
     * scarica dalla demo non deve poterlo scambiare per uno vero.
     */
    public function pdf(string $nomeFile, string $titolo, array $righe): UploadedFile
    {
        $corpo = '';
        foreach ($righe as $etichetta => $valore) {
            $corpo .= '<tr><th>'.e($etichetta).'</th><td>'.e($valore).'</td></tr>';
        }

        $html = <<<HTML
<html><head><meta charset="utf-8"><style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1c2733; margin: 30px; }
    h1 { font-size: 20px; border-bottom: 2px solid #0F2231; padding-bottom: 6px; }
    table { width: 100%; border-collapse: collapse; margin-top: 18px; }
    th, td { text-align: left; padding: 7px 8px; border-bottom: 1px solid #d8dee6; vertical-align: top; }
    th { width: 35%; color: #55606d; font-weight: normal; }
    .esempio { position: fixed; top: 330px; left: -40px; width: 800px; text-align: center;
        font-size: 70px; color: #e8c9c4; transform: rotate(-30deg); font-weight: bold; }
    .nota { margin-top: 30px; font-size: 10px; color: #7a8591; }
</style></head><body>
<div class="esempio">DOCUMENTO DI ESEMPIO</div>
<h1>{$this->esc($titolo)}</h1>
<table>{$corpo}</table>
<p class="nota">Documento fittizio generato per la demo di CantiereBoard. Nomi, numeri e date sono inventati.</p>
</body></html>
HTML;

        return $this->file($nomeFile, Pdf::loadHTML($html)->setPaper('a4')->output(), 'application/pdf');
    }

    /**
     * Il disegno della planimetria, in un riquadro di 1000 x 640: un elenco
     * solo da cui escono sia l'SVG che va nel PDF sia la miniatura, così le
     * due cose non possono raccontare tavole diverse.
     *
     * @return list<array<string, mixed>>
     */
    private function formePlanimetria(): array
    {
        $blu = '#0F2231';
        $rosso = '#c0392b';
        $ocra = '#b07d12';
        $scritta = '#7a5408';

        return [
            ['poligono', [80, 560, 120, 90, 900, 70, 940, 580], '#f3f6ef', '#6b8f4e', 3, true],
            ['rett', 300, 200, 380, 250, '#e6ebf1', $blu, 6],
            ['linea', 490, 200, 490, 450, $blu, 3],
            ['linea', 300, 320, 680, 320, $blu, 3],
            ['rett', 680, 270, 90, 110, '#ffffff', $blu, 3],
            ['linea', 300, 490, 680, 490, $rosso, 2],
            ['linea', 300, 480, 300, 500, $rosso, 2],
            ['linea', 680, 480, 680, 500, $rosso, 2],
            ['testo', 490, 520, 22, 'middle', $rosso, '19,00'],
            ['linea', 260, 200, 260, 450, $rosso, 2],
            ['testo', 235, 330, 22, 'middle', $rosso, '12,50'],
            ['rett', 140, 470, 120, 70, '#fff4d6', $ocra, 2],
            ['testo', 200, 512, 16, 'middle', $scritta, 'Baracca'],
            ['cerchio', 820, 170, 40, $ocra, 3],
            ['testo', 820, 176, 16, 'middle', $scritta, 'Gru'],
            ['testo', 490, 270, 22, 'middle', $blu, 'EDIFICIO IN PROGETTO'],
            ['testo', 140, 610, 18, 'start', '#55606d', 'Accesso carrabile da Via Roma'],
            ['poligono', [930, 40, 945, 80, 915, 80], $blu, null, 0, false],
            ['testo', 930, 30, 18, 'middle', $blu, 'N'],
        ];
    }

    private function svgPlanimetria(): string
    {
        $corpo = '<rect x="0" y="0" width="1000" height="640" fill="#ffffff"/>';
        foreach ($this->formePlanimetria() as $f) {
            $corpo .= match ($f[0]) {
                'poligono' => sprintf('<polygon points="%s" fill="%s"%s/>', implode(',', $f[1]), $f[2],
                    $f[3] === null ? '' : sprintf(' stroke="%s" stroke-width="%d"%s', $f[3], $f[4], $f[5] ? ' stroke-dasharray="14 8"' : '')),
                'rett' => sprintf('<rect x="%d" y="%d" width="%d" height="%d" fill="%s" stroke="%s" stroke-width="%d"/>', ...array_slice($f, 1)),
                'linea' => sprintf('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="%d"/>', ...array_slice($f, 1)),
                'cerchio' => sprintf('<circle cx="%d" cy="%d" r="%d" fill="none" stroke="%s" stroke-width="%d"/>', ...array_slice($f, 1)),
                'testo' => sprintf('<text x="%d" y="%d" font-size="%d" text-anchor="%s" fill="%s">%s</text>', $f[1], $f[2], $f[3], $f[4], $f[5], $this->esc($f[6])),
            };
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="640" viewBox="0 0 1000 640">'.$corpo.'</svg>';
    }

    /**
     * La miniatura della planimetria: la prima pagina del PDF come la vede il
     * browser, cioè un A4 orizzontale con il titolo in alto, il disegno e il
     * cartiglio. Le proporzioni sono quelle della pagina, il resto è a occhio:
     * deve far riconoscere la tavola nell'elenco, non sostituirla.
     */
    public function planimetriaMiniatura(string $nomeFile, string $titolo): UploadedFile
    {
        $k = 2;
        $w = 480 * $k;
        $h = (int) round($w * 210 / 297);
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $col = function (string $hex) use ($img) {
            [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');

            return imagecolorallocate($img, $r, $g, $b);
        };
        $font = $this->font(regolare: true);

        // Margini e posto del disegno come nella pagina: 20 px su 842 di lato.
        $margine = $w * 20 / 842;
        $s = ($w - 2 * $margine) / 1000;
        $x0 = $margine;
        $y0 = $margine + $w * 22 / 842;
        $px = fn (float $x) => (int) round($x0 + $x * $s);
        $py = fn (float $y) => (int) round($y0 + $y * $s);

        if ($font !== null) {
            imagettftext($img, $w * 12 / 842, 0, (int) $margine, (int) ($margine + $w * 14 / 842), $col('#1c2733'), $font, $titolo);
        }

        foreach ($this->formePlanimetria() as $f) {
            imagesetthickness($img, max(1, (int) round(($f[0] === 'poligono' ? $f[4] : ($f[0] === 'testo' ? 1 : end($f))) * $s)));
            switch ($f[0]) {
                case 'poligono':
                    $punti = [];
                    foreach (array_chunk($f[1], 2) as [$x, $y]) {
                        array_push($punti, $px($x), $py($y));
                    }
                    imagefilledpolygon($img, $punti, $col($f[2]));
                    if ($f[3] !== null) {
                        imagepolygon($img, $punti, $col($f[3]));
                    }
                    break;
                case 'rett':
                    imagefilledrectangle($img, $px($f[1]), $py($f[2]), $px($f[1] + $f[3]), $py($f[2] + $f[4]), $col($f[5]));
                    imagerectangle($img, $px($f[1]), $py($f[2]), $px($f[1] + $f[3]), $py($f[2] + $f[4]), $col($f[6]));
                    break;
                case 'linea':
                    imageline($img, $px($f[1]), $py($f[2]), $px($f[3]), $py($f[4]), $col($f[5]));
                    break;
                case 'cerchio':
                    imagearc($img, $px($f[1]), $py($f[2]), (int) round(2 * $f[3] * $s), (int) round(2 * $f[3] * $s), 0, 360, $col($f[4]));
                    break;
                case 'testo':
                    if ($font === null) {
                        break;
                    }
                    $dimensione = $f[3] * $s * 0.75;
                    $riquadro = imagettfbbox($dimensione, 0, $font, $f[6]);
                    $larghezza = $riquadro[2] - $riquadro[0];
                    $x = $px($f[1]) - ($f[4] === 'middle' ? (int) round($larghezza / 2) : 0);
                    imagettftext($img, $dimensione, 0, $x, $py($f[2]), $col($f[5]), $font, $f[6]);
                    break;
            }
        }

        // Il cartiglio: la riga sotto il disegno.
        $sotto = $py(640) + (int) round($w * 10 / 842);
        imagesetthickness($img, 1);
        imageline($img, (int) $margine, $sotto, (int) ($w - $margine), $sotto, $col('#0F2231'));

        $piccola = imagecreatetruecolor(480, (int) round($h / $k));
        imagecopyresampled($piccola, $img, 0, 0, 0, 0, imagesx($piccola), imagesy($piccola), $w, $h);
        ob_start();
        imagepng($piccola);
        $png = (string) ob_get_clean();
        imagedestroy($img);
        imagedestroy($piccola);

        return $this->file($nomeFile, $png, 'image/png');
    }

    /** Una planimetria in PDF: il lotto, la sagoma dell'edificio, le quote. */
    public function planimetriaPdf(string $nomeFile, string $titolo): UploadedFile
    {
        $svg = $this->svgPlanimetria();

        $immagine = 'data:image/svg+xml;base64,'.base64_encode($svg);

        $html = <<<HTML
<html><head><meta charset="utf-8"><style>
    body { font-family: DejaVu Sans, sans-serif; margin: 20px; color: #1c2733; }
    h1 { font-size: 16px; margin: 0 0 10px; }
    .cartiglio { margin-top: 10px; font-size: 10px; color: #55606d; border-top: 1px solid #0F2231; padding-top: 6px; }
</style></head><body>
<h1>{$this->esc($titolo)}</h1>
<img src="{$immagine}" style="width: 100%;">
<div class="cartiglio">Scala 1:200 &middot; Tavola di esempio per la demo di CantiereBoard &middot; Elaborato fittizio</div>
</body></html>
HTML;

        return $this->file($nomeFile, Pdf::loadHTML($html)->setPaper('a4', 'landscape')->output(), 'application/pdf');
    }

    private function esc(string $testo): string
    {
        return htmlspecialchars($testo, ENT_QUOTES, 'UTF-8');
    }

    // --- DXF ---------------------------------------------------------------

    /**
     * La pianta del piano terra di una villetta, in metri: muri, porte con il
     * loro arco, finestre, nomi dei locali e due quote. Su livelli separati,
     * perché accendere e spegnere i livelli è una delle cose da provare.
     *
     * È un DXF R12, il formato più semplice che c'è: lo leggono tutti, e il
     * programma lo tratta come un caricamento qualunque (livelli, unità,
     * tratteggi).
     */
    /**
     * La pianta in DXF. Con `primaVersione` è la revisione precedente della
     * stessa tavola — bagno e studio ancora un locale solo — da caricare prima
     * e poi aggiornare: stessa origine e stessa unità, come una revisione vera.
     */
    public function piantaDxf(string $nomeFile, bool $primaVersione = false): UploadedFile
    {
        return $this->file($nomeFile, $this->pianta($primaVersione)->contenuto(), 'image/vnd.dxf');
    }

    /** La miniatura della pianta, come la farebbe il browser aprendola. */
    public function piantaMiniatura(string $nomeFile): UploadedFile
    {
        return $this->file($nomeFile, $this->pianta()->png(480, $this->font(regolare: true)), 'image/png');
    }

    private function pianta(bool $primaVersione = false): Dxf
    {
        $d = new Dxf;

        // Perimetro esterno (muri da 30 cm) e tramezzi.
        $d->rettangolo('MURI', 0, 0, 14, 10);
        $d->rettangolo('MURI', 0.3, 0.3, 13.7, 9.7);
        $d->linea('MURI', 6, 0.3, 6, 9.7);
        $d->linea('MURI', 6.1, 0.3, 6.1, 9.7);
        $d->linea('MURI', 0.3, 5, 6, 5);
        $d->linea('MURI', 0.3, 5.1, 6, 5.1);
        $d->linea('MURI', 6.1, 6.5, 13.7, 6.5);
        $d->linea('MURI', 6.1, 6.6, 13.7, 6.6);
        if (! $primaVersione) {
            $d->linea('MURI', 10, 6.6, 10, 9.7);
            $d->linea('MURI', 10.1, 6.6, 10.1, 9.7);
        }

        // Porte: un'apertura nel muro e l'arco della battuta.
        foreach ([[2.5, 5.05, 0], [6.05, 3, 90], [8, 6.55, 0], [11, 6.55, 0], [3, 0.15, 0]] as [$x, $y, $angolo]) {
            $d->arco('PORTE', $x, $y, 0.9, $angolo, $angolo + 90);
            $d->linea('PORTE', $x, $y, $x + 0.9 * cos(deg2rad($angolo)), $y + 0.9 * sin(deg2rad($angolo)));
        }

        // Finestre: tre linee parallele dentro lo spessore del muro.
        foreach ([[1.5, 9.85, 1.4], [8, 9.85, 1.6], [11.5, 9.85, 1.2], [9, 0.15, 2.4]] as [$x, $y, $l]) {
            foreach ([-0.1, 0, 0.1] as $scarto) {
                $d->linea('FINESTRE', $x, $y + $scarto, $x + $l, $y + $scarto);
            }
        }

        $d->testo('LOCALI', 2.2, 7.4, 0.35, 'SOGGIORNO');
        $d->testo('LOCALI', 2.6, 2.6, 0.35, 'CUCINA');
        $d->testo('LOCALI', 8.6, 3.2, 0.35, 'CAMERA');
        $d->testo('LOCALI', 7.4, 8.1, 0.3, 'BAGNO');
        if (! $primaVersione) {
            $d->testo('LOCALI', 11.1, 8.1, 0.3, 'STUDIO');
        }

        // Arredi essenziali, su un livello che si spegne volentieri.
        $d->rettangolo('ARREDI', 0.6, 0.6, 3.2, 1.2);
        $d->rettangolo('ARREDI', 7.5, 2, 9.5, 4);
        $d->cerchio('ARREDI', 4.4, 6.2, 0.6);
        $d->rettangolo('ARREDI', 6.4, 8.8, 7.2, 9.5);

        // Quote: la linea, i due segni e il valore.
        $d->linea('QUOTE', 0, -0.8, 14, -0.8);
        $d->linea('QUOTE', 0, -1, 0, -0.6);
        $d->linea('QUOTE', 14, -1, 14, -0.6);
        $d->testo('QUOTE', 6.6, -0.65, 0.3, '14,00');
        $d->linea('QUOTE', -0.8, 0, -0.8, 10);
        $d->linea('QUOTE', -1, 0, -0.6, 0);
        $d->linea('QUOTE', -1, 10, -0.6, 10);
        $d->testo('QUOTE', -1.6, 4.8, 0.3, '10,00');

        $d->testo('CARTIGLIO', 0, -2.2, 0.4, 'PIANTA PIANO TERRA - SCALA 1:100 - DISEGNO DI ESEMPIO');

        return $d;
    }

    // --- Foto --------------------------------------------------------------

    /**
     * Una foto di cantiere. Se in `foto/` ci sono foto vere le usa a giro,
     * altrimenti ne disegna una: le varianti cambiano luce, avanzamento
     * dell'edificio e presenza del ponteggio, così la cronologia non è una fila
     * di immagini identiche.
     */
    public function foto(string $nomeFile, string $didascalia, int $variante): UploadedFile
    {
        if ($this->fotoVere !== []) {
            $vera = $this->fotoVere[$this->prossimaFotoVera++ % count($this->fotoVere)];

            return $this->file($nomeFile, (string) file_get_contents($vera), 'image/jpeg');
        }

        $l = 1600;
        $h = 1200;
        $img = imagecreatetruecolor($l, $h);

        // Cielo: una sfumatura, più calda per le varianti «pomeriggio».
        $caldo = $variante % 3 === 2;
        for ($y = 0; $y < 760; $y++) {
            $t = $y / 760;
            $colore = imagecolorallocate(
                $img,
                (int) (($caldo ? 250 : 120) * (1 - $t) + 225 * $t),
                (int) (($caldo ? 190 : 170) * (1 - $t) + 232 * $t),
                (int) (($caldo ? 140 : 225) * (1 - $t) + 238 * $t),
            );
            imageline($img, 0, $y, $l, $y, $colore);
        }

        // Terreno di cantiere.
        imagefilledrectangle($img, 0, 760, $l, $h, imagecolorallocate($img, 150, 128, 100));
        for ($i = 0; $i < 400; $i++) {
            $grigio = 110 + ($i * 37) % 60;
            imagefilledellipse($img, ($i * 397) % $l, 780 + ($i * 131) % 420, 6 + $i % 9, 4 + $i % 5, imagecolorallocate($img, $grigio, $grigio - 15, $grigio - 30));
        }

        // L'edificio cresce con la variante: da uno a tre piani.
        $piani = 1 + $variante % 3;
        $base = 760;
        $altezzaPiano = 170;
        $muro = imagecolorallocate($img, 214, 206, 192);
        $bordo = imagecolorallocate($img, 90, 84, 76);
        $vetro = imagecolorallocate($img, 70, 96, 120);
        $sinistra = 420;
        $destra = 1180;
        $cima = $base - $piani * $altezzaPiano;

        imagefilledrectangle($img, $sinistra, $cima, $destra, $base, $muro);
        imagesetthickness($img, 4);
        imagerectangle($img, $sinistra, $cima, $destra, $base, $bordo);
        for ($p = 0; $p < $piani; $p++) {
            $y = $base - ($p + 1) * $altezzaPiano;
            imageline($img, $sinistra, $y, $destra, $y, $bordo);
            for ($f = 0; $f < 5; $f++) {
                $x = $sinistra + 50 + $f * 145;
                imagefilledrectangle($img, $x, $y + 45, $x + 80, $y + 125, $vetro);
            }
        }

        // Il ponteggio, nelle varianti pari: montanti e correnti arancioni.
        if ($variante % 2 === 0) {
            $tubo = imagecolorallocate($img, 230, 120, 30);
            imagesetthickness($img, 6);
            for ($x = $sinistra - 40; $x <= $destra + 40; $x += 95) {
                imageline($img, $x, $cima - 40, $x, $base, $tubo);
            }
            for ($y = $base; $y >= $cima - 40; $y -= 85) {
                imageline($img, $sinistra - 40, $y, $destra + 40, $y, $tubo);
            }
        }

        // Una gru, quando l'edificio è ancora basso.
        if ($piani < 3) {
            $gru = imagecolorallocate($img, 240, 190, 40);
            imagesetthickness($img, 10);
            imageline($img, 1350, $base, 1350, 180, $gru);
            imageline($img, 1050, 190, 1560, 190, $gru);
            imagesetthickness($img, 3);
            imageline($img, 1150, 190, 1150, 420, imagecolorallocate($img, 60, 60, 60));
        }

        // La didascalia, su una fascia scura in basso.
        imagefilledrectangle($img, 0, $h - 110, $l, $h, imagecolorallocatealpha($img, 15, 34, 49, 30));
        $bianco = imagecolorallocate($img, 255, 255, 255);
        $font = $this->font();
        if ($font !== null) {
            imagettftext($img, 34, 0, 40, $h - 60, $bianco, $font, $didascalia);
            imagettftext($img, 20, 0, 40, $h - 22, imagecolorallocate($img, 200, 210, 220), $font, 'Foto di esempio - demo CantiereBoard');
        } else {
            imagestring($img, 5, 40, $h - 80, $didascalia, $bianco);
        }

        ob_start();
        imagejpeg($img, null, 82);
        $jpeg = (string) ob_get_clean();
        imagedestroy($img);

        return $this->file($nomeFile, $jpeg, 'image/jpeg');
    }

    /** Il carattere che dompdf porta con sé: c'è dovunque ci sia il programma. */
    private function font(bool $regolare = false): ?string
    {
        $grassetto = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        $normale = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');

        foreach ($regolare ? [$normale, $grassetto] : [$grassetto, $normale] as $percorso) {
            if (is_file($percorso) && function_exists('imagettftext')) {
                return $percorso;
            }
        }

        return null;
    }
}

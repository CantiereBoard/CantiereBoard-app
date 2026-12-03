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

    /** Una planimetria in PDF: il lotto, la sagoma dell'edificio, le quote. */
    public function planimetriaPdf(string $nomeFile, string $titolo): UploadedFile
    {
        $svg = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="640" viewBox="0 0 1000 640">
  <rect x="0" y="0" width="1000" height="640" fill="#ffffff"/>
  <polygon points="80,560 120,90 900,70 940,580" fill="#f3f6ef" stroke="#6b8f4e" stroke-width="3" stroke-dasharray="14 8"/>
  <rect x="300" y="200" width="380" height="250" fill="#e6ebf1" stroke="#0F2231" stroke-width="6"/>
  <line x1="490" y1="200" x2="490" y2="450" stroke="#0F2231" stroke-width="3"/>
  <line x1="300" y1="320" x2="680" y2="320" stroke="#0F2231" stroke-width="3"/>
  <rect x="680" y="270" width="90" height="110" fill="#ffffff" stroke="#0F2231" stroke-width="3"/>
  <line x1="300" y1="490" x2="680" y2="490" stroke="#c0392b" stroke-width="2"/>
  <line x1="300" y1="480" x2="300" y2="500" stroke="#c0392b" stroke-width="2"/>
  <line x1="680" y1="480" x2="680" y2="500" stroke="#c0392b" stroke-width="2"/>
  <text x="490" y="520" font-size="22" text-anchor="middle" fill="#c0392b">19,00</text>
  <line x1="260" y1="200" x2="260" y2="450" stroke="#c0392b" stroke-width="2"/>
  <text x="235" y="330" font-size="22" text-anchor="middle" fill="#c0392b">12,50</text>
  <rect x="140" y="470" width="120" height="70" fill="#fff4d6" stroke="#b07d12" stroke-width="2"/>
  <text x="200" y="512" font-size="16" text-anchor="middle" fill="#7a5408">Baracca</text>
  <circle cx="820" cy="170" r="40" fill="none" stroke="#b07d12" stroke-width="3"/>
  <text x="820" y="176" font-size="16" text-anchor="middle" fill="#7a5408">Gru</text>
  <text x="490" y="270" font-size="22" text-anchor="middle" fill="#0F2231">EDIFICIO IN PROGETTO</text>
  <text x="140" y="610" font-size="18" fill="#55606d">Accesso carrabile da Via Roma</text>
  <polygon points="930,40 945,80 915,80" fill="#0F2231"/>
  <text x="930" y="30" font-size="18" text-anchor="middle" fill="#0F2231">N</text>
</svg>
SVG;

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
    public function piantaDxf(string $nomeFile): UploadedFile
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
        $d->linea('MURI', 10, 6.6, 10, 9.7);
        $d->linea('MURI', 10.1, 6.6, 10.1, 9.7);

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
        $d->testo('LOCALI', 11.1, 8.1, 0.3, 'STUDIO');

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

        return $this->file($nomeFile, $d->contenuto(), 'image/vnd.dxf');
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
    private function font(): ?string
    {
        foreach ([
            base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf'),
            base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf'),
        ] as $percorso) {
            if (is_file($percorso) && function_exists('imagettftext')) {
                return $percorso;
            }
        }

        return null;
    }
}

<?php

namespace App\Services;

use App\Services\Concerns\LeggeFoto;
use Illuminate\Http\UploadedFile;

/**
 * La foto caricata, ridotta a un peso ragionevole prima di salvarla.
 *
 * ## Perché si riduce l'originale
 *
 * Fino a qui l'originale si teneva intero, perché è la prova di com'era un
 * posto. Ma uno scatto da telefono pesa 4-6 MB e un cantiere ne fa centinaia:
 * con le quote di spazio (vedi `SpazioOccupato`) chi documenta bene finirebbe
 * lo spazio per primo. A 2560 pixel sul lato lungo la foto è ancora il doppio
 * di quello che uno schermo grande ne mostra, e la crepa che si vedeva si vede
 * ancora; il file pesa un quinto.
 *
 * ## Cosa si tiene
 *
 * **I dati EXIF**, copiati così come sono dall'originale: la data di scatto, che
 * ordina la cronologia delle foto; la posizione, se il telefono l'ha scritta;
 * e l'**orientamento**, per cui la foto non si gira nei pixel ma resta com'era,
 * con lo stesso segno che dice come mostrarla. Chi la legge dopo — la copia per
 * la stampa, la miniatura — la raddrizza come faceva con l'originale.
 *
 * **Il profilo colore**, per lo stesso motivo: i telefoni scattano in Display
 * P3, e senza il profilo i colori sbiadirebbero.
 *
 * ## Quando non si tocca
 *
 * Una foto già entro le misure resta com'è, byte per byte. Restano come sono
 * anche i formati che GD non sa riscrivere senza perdere qualcosa — le GIF, che
 * possono essere animate, e gli HEIC, che non sa leggere — e ogni foto su un
 * server senza GD. Se la copia ridotta pesasse più dell'originale, si tiene
 * l'originale, anche se è più grande di 2560 pixel: il limite è sul peso, e i
 * pixel sono il modo di ridurlo.
 */
class AlleggerimentoFoto
{
    use LeggeFoto;

    /** I formati che si sanno riscrivere. */
    protected const FORMATI = ['image/jpeg', 'image/png', 'image/webp'];

    /** @var list<string> i file temporanei da togliere a fine richiesta */
    protected array $temporanei = [];

    protected bool $pulizia = false;

    /**
     * La foto da salvare: la stessa, se va già bene, o una copia ridotta.
     *
     * La copia è un `UploadedFile` come l'originale, con il nome che finisce in
     * `.jpg`: chi la salva non deve sapere che è stata ridotta, e il peso, il
     * tipo e il nome che legge sono quelli del file che finisce sul disco.
     */
    public function alleggerisci(UploadedFile $foto): UploadedFile
    {
        $percorso = $foto->getRealPath();

        if ($percorso === false || ! function_exists('imagecreatetruecolor')) {
            return $foto;
        }

        $mime = $foto->getMimeType();
        $misure = @getimagesize($percorso);

        if (! in_array($mime, self::FORMATI, true) || $misure === false) {
            return $foto;
        }

        $lato = (int) config('spazio.foto.lato_massimo', 2560);
        $peso = (int) config('spazio.foto.peso_massimo', 2048) * 1024;
        $lungo = max($misure[0], $misure[1]);
        $originale = (int) $foto->getSize();

        if ($lungo <= $lato && $originale <= $peso) {
            return $foto;
        }

        $sorgente = $this->apri($percorso);

        if ($sorgente === null) {
            return $foto;
        }

        try {
            $larghezza = imagesx($sorgente);
            $altezza = imagesy($sorgente);
            $scala = min(1, $lato / max($larghezza, $altezza));
            $nuovaLarghezza = max(1, (int) round($larghezza * $scala));
            $nuovaAltezza = max(1, (int) round($altezza * $scala));

            $ridotta = imagecreatetruecolor($nuovaLarghezza, $nuovaAltezza);

            // Fondo bianco per chi ha la trasparenza: in un JPEG diventerebbe nera.
            imagefilledrectangle($ridotta, 0, 0, $nuovaLarghezza, $nuovaAltezza, imagecolorallocate($ridotta, 255, 255, 255));
            imagecopyresampled($ridotta, $sorgente, 0, 0, 0, 0, $nuovaLarghezza, $nuovaAltezza, $larghezza, $altezza);

            ob_start();
            $riuscito = imagejpeg($ridotta, null, (int) config('spazio.foto.qualita', 85));
            $dati = (string) ob_get_clean();
            imagedestroy($ridotta);
        } finally {
            imagedestroy($sorgente);
        }

        if (! $riuscito || $dati === '') {
            return $foto;
        }

        if ($mime === 'image/jpeg') {
            $dati = self::conMetadati($dati, (string) file_get_contents($percorso));
        }

        // Venuta più pesante — una schermata quasi tutta bianca è più leggera in
        // PNG che in JPEG, anche più grande: lo spazio è quello che conta.
        if (strlen($dati) >= $originale) {
            return $foto;
        }

        $temporaneo = tempnam(sys_get_temp_dir(), 'foto-');

        if ($temporaneo === false || file_put_contents($temporaneo, $dati) === false) {
            return $foto;
        }

        $this->daTogliere($temporaneo);

        $nome = pathinfo($foto->getClientOriginalName() ?: 'foto', PATHINFO_FILENAME) ?: 'foto';

        return new UploadedFile($temporaneo, $nome.'.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);
    }

    /**
     * Le foto fra i file: alleggerisce quelle, lascia gli altri come sono.
     *
     * @param  list<UploadedFile>  $file
     * @return list<UploadedFile>
     */
    public function alleggerisciTutte(array $file): array
    {
        return array_map(fn (UploadedFile $f) => $this->alleggerisci($f), array_values($file));
    }

    /**
     * Il JPEG ridotto con i segmenti EXIF e ICC dell'originale, subito dopo
     * l'inizio del file.
     *
     * Un JPEG è una fila di segmenti — `FF`, il tipo, due byte di lunghezza —
     * fino all'inizio dell'immagine vera (`FF DA`). Si prendono quelli `APP1`
     * che cominciano con «Exif» e quelli `APP2` del profilo colore; il resto
     * (le miniature di Photoshop, i commenti) resta indietro.
     */
    public static function conMetadati(string $ridotta, string $originale): string
    {
        if (! str_starts_with($originale, "\xFF\xD8") || ! str_starts_with($ridotta, "\xFF\xD8")) {
            return $ridotta;
        }

        $segmenti = '';
        $posizione = 2;
        $lunghezzaFile = strlen($originale);

        while ($posizione + 4 <= $lunghezzaFile && $originale[$posizione] === "\xFF") {
            $tipo = ord($originale[$posizione + 1]);

            // Inizio dei dati dell'immagine, o fine: i metadati sono prima.
            if ($tipo === 0xDA || $tipo === 0xD9) {
                break;
            }

            $lunghezza = unpack('n', substr($originale, $posizione + 2, 2))[1];
            $segmento = substr($originale, $posizione, $lunghezza + 2);
            $contenuto = substr($segmento, 4);

            if (($tipo === 0xE1 && str_starts_with($contenuto, "Exif\0\0"))
                || ($tipo === 0xE2 && str_starts_with($contenuto, "ICC_PROFILE\0"))) {
                $segmenti .= $segmento;
            }

            $posizione += $lunghezza + 2;
        }

        return "\xFF\xD8".$segmenti.substr($ridotta, 2);
    }

    /** Il file temporaneo se ne va a fine richiesta, quando è già sul disco. */
    protected function daTogliere(string $temporaneo): void
    {
        $this->temporanei[] = $temporaneo;

        if (! $this->pulizia) {
            $this->pulizia = true;
            app()->terminating(function (): void {
                foreach ($this->temporanei as $file) {
                    @unlink($file);
                }
                $this->temporanei = [];
            });
        }
    }
}

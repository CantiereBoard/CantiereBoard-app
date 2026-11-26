<?php

namespace App\Services;

use App\Services\Concerns\LeggeFoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * La copia rimpicciolita di una foto, quella che finisce nel PDF.
 *
 * ## Perché non si stampa l'originale
 *
 * Uno scatto da telefono è cinque megabyte e ottomila pixel di lato. Dentro un
 * PDF ci finisce in base64 — un terzo più pesante — e dodici scatti fanno un
 * allegato da sessanta megabyte che nessun server di posta accetta e nessuno
 * scarica in cantiere. Sulla pagina quella foto occupa otto centimetri: a 200
 * punti per pollice bastano seicento pixel, e millecinquecento sono già
 * abbondanti per chi la guarda a schermo ingrandendola.
 *
 * ## Perché non si butta l'originale
 *
 * È quello che si è visto in cantiere, ed è la prova. Al caricamento lo si
 * riduce solo fino a 2560 pixel (vedi `AlleggerimentoFoto`), dove il difetto si
 * vede ancora ingrandendo; a 1500 pixel, compresso per la posta, forse no.
 *
 * ## Quando non si riesce
 *
 * Senza GD, o su un formato che questa installazione non sa leggere, si
 * restituisce `null` e il PDF usa l'originale: un allegato pesante è un
 * fastidio, un verbale senza le sue foto è un danno.
 */
class FotoPerStampa
{
    use LeggeFoto;

    /** Il lato più lungo della copia: otto centimetri di pagina a 200 dpi, con margine. */
    protected const LATO_MASSIMO = 1500;

    /** Qualità JPEG: sopra non si vede la differenza, sotto si vedono i quadretti. */
    protected const QUALITA = 82;

    /**
     * Scrive la copia rimpicciolita accanto all'originale.
     *
     * @param  string  $cartella  dove metterla, sul disco `public`
     * @return string|null il percorso della copia, o null se non si è potuta fare
     */
    public function prepara(UploadedFile $foto, string $cartella): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $sorgente = $this->apri($foto->getRealPath());

        if ($sorgente === null) {
            return null;
        }

        try {
            $larghezza = imagesx($sorgente);
            $altezza = imagesy($sorgente);
            $lato = max($larghezza, $altezza);

            // Già piccola: la copia non servirebbe a niente e sarebbe un file in
            // più da cancellare. Il PDF userà l'originale.
            if ($lato <= self::LATO_MASSIMO) {
                return null;
            }

            $scala = self::LATO_MASSIMO / $lato;
            $nuovaLarghezza = max(1, (int) round($larghezza * $scala));
            $nuovaAltezza = max(1, (int) round($altezza * $scala));

            $ridotta = imagecreatetruecolor($nuovaLarghezza, $nuovaAltezza);

            // Il fondo bianco è per le immagini con trasparenza: un PNG con lo
            // sfondo trasparente, dentro un JPEG, diventerebbe nero.
            $bianco = imagecolorallocate($ridotta, 255, 255, 255);
            imagefilledrectangle($ridotta, 0, 0, $nuovaLarghezza, $nuovaAltezza, $bianco);

            imagecopyresampled(
                $ridotta, $sorgente,
                0, 0, 0, 0,
                $nuovaLarghezza, $nuovaAltezza, $larghezza, $altezza
            );
            $ridotta = $this->raddrizza($ridotta, $foto->getRealPath());

            $temporaneo = tempnam(sys_get_temp_dir(), 'stampa-');
            $riuscito = imagejpeg($ridotta, $temporaneo, self::QUALITA);
            imagedestroy($ridotta);

            if (! $riuscito) {
                @unlink($temporaneo);

                return null;
            }

            $percorso = $cartella.'/'.uniqid('stampa-', true).'.jpg';
            Storage::disk('public')->put($percorso, file_get_contents($temporaneo));
            @unlink($temporaneo);

            return $percorso;
        } finally {
            imagedestroy($sorgente);
        }
    }
}

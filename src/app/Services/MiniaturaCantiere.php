<?php

namespace App\Services;

use App\Services\Concerns\LeggeFoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * La foto che fa riconoscere un cantiere a colpo d'occhio nell'elenco.
 *
 * Non è una foto di documentazione — quelle stanno nei verbali e nelle cose da
 * fare, e lì l'originale si tiene perché è la prova. Questa serve a distinguere
 * la villa col tetto rosso dal capannone grigio in una riga alta quaranta
 * pixel, e dell'originale **non si tiene niente**: se ne fa un quadrato di 400
 * pixel ritagliato al centro, e basta.
 *
 * Quadrato perché nell'elenco le miniature stanno tutte nella stessa casella, e
 * uno scatto verticale accanto a uno orizzontale ne farebbe due di forma
 * diversa. Al centro perché è lì che chi fotografa mette la cosa che conta.
 */
class MiniaturaCantiere
{
    use LeggeFoto;

    /** Il lato del quadrato: il doppio della casella più grande in cui compare, per gli schermi densi. */
    protected const LATO = 400;

    protected const QUALITA = 82;

    public const CARTELLA = 'cantieri';

    /**
     * Scrive la miniatura sul disco `public` e ne restituisce il percorso.
     *
     * Senza GD — che nell'immagine di produzione c'è — si tiene il file com'è:
     * pesa di più, ma il cantiere ha la sua foto, e l'elenco la ritaglia comunque
     * a vista.
     */
    public function crea(UploadedFile $foto): string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return $foto->store(self::CARTELLA, 'public');
        }

        $sorgente = $this->apri($foto->getRealPath());

        if ($sorgente === null) {
            throw ValidationException::withMessages([
                'foto' => ['Non riesco a leggere questa immagine. Prova con una foto JPEG o PNG.'],
            ]);
        }

        try {
            $larghezza = imagesx($sorgente);
            $altezza = imagesy($sorgente);
            $lato = min($larghezza, $altezza);

            $miniatura = imagecreatetruecolor(self::LATO, self::LATO);

            // Fondo bianco per chi ha la trasparenza: in un JPEG diventerebbe nera.
            imagefilledrectangle($miniatura, 0, 0, self::LATO, self::LATO, imagecolorallocate($miniatura, 255, 255, 255));

            imagecopyresampled(
                $miniatura, $sorgente,
                0, 0,
                intdiv($larghezza - $lato, 2), intdiv($altezza - $lato, 2),
                self::LATO, self::LATO,
                $lato, $lato,
            );
            $miniatura = $this->raddrizza($miniatura, $foto->getRealPath());

            ob_start();
            imagejpeg($miniatura, null, self::QUALITA);
            $dati = ob_get_clean();
            imagedestroy($miniatura);

            $percorso = self::CARTELLA.'/'.uniqid('foto-', true).'.jpg';
            Storage::disk('public')->put($percorso, $dati);

            return $percorso;
        } finally {
            imagedestroy($sorgente);
        }
    }
}

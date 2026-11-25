<?php

namespace App\Services;

use App\Services\Concerns\LeggeFoto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * Le miniature delle foto del cantiere, e la data in cui sono state scattate.
 *
 * La cronologia mostra decine di foto insieme, e le foto si tengono intere —
 * sono una prova, vedi `Allegati` — cioè qualche megabyte l'una: scaricarle
 * tutte per farne dei francobolli vorrebbe dire centinaia di megabyte a chi è
 * in cantiere col telefono. La miniatura si fa **la prima volta che serve** e
 * resta sul disco: chi carica una foto non aspetta, e una foto che nessuno
 * guarda nella cronologia non costa niente.
 *
 * Stanno tutte sotto `miniature-foto/{cantiere}/`, con il nome ricavato dal
 * percorso dell'originale: quando il cantiere se ne va se ne va la cartella
 * intera, e quando se ne va una foto la sua miniatura si ritrova senza
 * cercarla (vedi `elimina()`).
 */
class MiniatureFoto
{
    use LeggeFoto;

    /** Il lato lungo: una colonna della cronologia su uno schermo denso. */
    protected const LATO = 480;

    protected const QUALITA = 78;

    public static function cartella(int $cantiereId): string
    {
        return "miniature-foto/{$cantiereId}";
    }

    public static function percorso(string $originale, int $cantiereId): string
    {
        return self::cartella($cantiereId).'/'.sha1($originale).'.jpg';
    }

    /**
     * Il percorso della miniatura, fatta adesso se non c'è ancora.
     *
     * Null quando l'originale non è un'immagine che GD sappia aprire — un HEIC
     * da iPhone, per esempio: la cronologia mostra allora un segnaposto, e la
     * foto vera si apre lo stesso nel browser che la sa leggere.
     */
    public function per(string $originale, int $cantiereId): ?string
    {
        $disco = Storage::disk('public');
        $percorso = self::percorso($originale, $cantiereId);

        if ($disco->exists($percorso)) {
            return $percorso;
        }

        if (! function_exists('imagecreatetruecolor') || ! $disco->exists($originale)) {
            return null;
        }

        $sorgente = $this->apri($disco->path($originale));

        if ($sorgente === null) {
            return null;
        }

        try {
            $larghezza = imagesx($sorgente);
            $altezza = imagesy($sorgente);
            $scala = min(1, self::LATO / max($larghezza, $altezza));
            $l = max(1, (int) round($larghezza * $scala));
            $a = max(1, (int) round($altezza * $scala));

            $miniatura = imagecreatetruecolor($l, $a);
            imagefilledrectangle($miniatura, 0, 0, $l, $a, imagecolorallocate($miniatura, 255, 255, 255));
            imagecopyresampled($miniatura, $sorgente, 0, 0, 0, 0, $l, $a, $larghezza, $altezza);
            $miniatura = $this->raddrizza($miniatura, $disco->path($originale));

            ob_start();
            imagejpeg($miniatura, null, self::QUALITA);
            $byte = ob_get_clean();
            imagedestroy($miniatura);

            $disco->put($percorso, $byte);

            return $percorso;
        } finally {
            imagedestroy($sorgente);
        }
    }

    /** Toglie la miniatura di una foto, se c'è. */
    public static function elimina(string $originale, ?int $cantiereId): void
    {
        if ($cantiereId !== null) {
            Storage::disk('public')->delete(self::percorso($originale, $cantiereId));
        }
    }

    /**
     * Quando è stata scattata: `DateTimeOriginal` dell'EXIF.
     *
     * Null se il file non ce l'ha — uno screenshot, un PNG, una foto passata
     * da WhatsApp, che l'EXIF lo toglie — e chi chiama ripiega sul momento del
     * caricamento. L'ora dell'EXIF è quella dell'orologio del telefono, senza
     * fuso: la si prende per ora italiana, che è quasi sempre vero.
     */
    public static function dataDiScatto(string $assoluto): ?CarbonImmutable
    {
        if (! function_exists('exif_read_data') || ! is_file($assoluto)) {
            return null;
        }

        $exif = @exif_read_data($assoluto);
        $valore = $exif['DateTimeOriginal'] ?? $exif['DateTimeDigitized'] ?? null;

        if (! is_string($valore) || ! preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}/', $valore)) {
            return null;
        }

        try {
            $data = CarbonImmutable::createFromFormat('Y:m:d H:i:s', substr($valore, 0, 19), config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        // Un telefono con l'orologio mai impostato scrive il 1° gennaio 1970,
        // o il 2000: una foto di cantiere non è più vecchia del cantiere.
        return $data && $data->year >= 2005 && $data->lte(now()->addDay()) ? $data : null;
    }
}

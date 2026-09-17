<?php

namespace App\Services\Concerns;

/**
 * Aprire una foto caricata e raddrizzarla, per chi poi ne fa una copia.
 *
 * Lo usano la copia per la stampa dei verbali e la miniatura del cantiere: tutte
 * e due devono riconoscere il formato dai byte e non dall'estensione, e tutte e
 * due devono girare lo scatto fatto in verticale. Due copie di questo codice si
 * sarebbero corrette una sola volta.
 */
trait LeggeFoto
{
    /**
     * L'immagine caricata in memoria, qualunque dei tre formati sia.
     *
     * `imagecreatefromstring` li riconosce da sé dai primi byte, quindi non ci
     * si fida dell'estensione — che su un file arrivato da un telefono dice
     * spesso `.jpg` su qualunque cosa.
     *
     * @return \GdImage|null
     */
    protected function apri(string $percorso)
    {
        $dati = @file_get_contents($percorso);

        if ($dati === false) {
            return null;
        }

        $immagine = @imagecreatefromstring($dati);

        if ($immagine === false) {
            return null;
        }

        // Le foto da telefono arrivano diritte nel file e girate nell'EXIF: senza
        // questo, in cantiere si scatta in verticale e nel verbale si ritrova
        // coricata.
        return $this->raddrizza($immagine, $percorso);
    }

    /**
     * Applica l'orientamento EXIF, se c'è e se dice qualcosa.
     *
     * @param  \GdImage  $immagine
     * @return \GdImage
     */
    protected function raddrizza($immagine, string $percorso)
    {
        if (! function_exists('exif_read_data')) {
            return $immagine;
        }

        $exif = @exif_read_data($percorso);
        $orientamento = $exif['Orientation'] ?? null;

        $gradi = match ($orientamento) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($gradi === 0) {
            return $immagine;
        }

        $girata = imagerotate($immagine, $gradi, 0);

        if ($girata === false) {
            return $immagine;
        }

        imagedestroy($immagine);

        return $girata;
    }
}

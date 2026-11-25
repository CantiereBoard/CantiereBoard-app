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
     * Oltre, non si apre. Un'immagine decodificata pesa quattro byte a pixel,
     * qualunque sia il peso del file: un PNG da 10 MB in tinta unita può
     * dichiarare 30.000 × 30.000 pixel, cioè 3,6 GB, e la regola `image` del
     * caricamento guarda solo i byte. 64 MP sono 256 MB: ci stanno gli scatti
     * da 50 MP dei telefoni, non una bomba.
     */
    protected const PIXEL_MASSIMI = 64_000_000;

    /**
     * L'immagine caricata in memoria, qualunque dei tre formati sia.
     *
     * `imagecreatefromstring` li riconosce da sé dai primi byte, quindi non ci
     * si fida dell'estensione — che su un file arrivato da un telefono dice
     * spesso `.jpg` su qualunque cosa.
     *
     * Non la raddrizza: girare l'originale ne farebbe una seconda copia a
     * piena risoluzione. Chi chiama prima la riduce, poi gira la copia con
     * `raddrizza()`.
     *
     * @return \GdImage|null
     */
    protected function apri(string $percorso)
    {
        // Le dimensioni si leggono dall'intestazione, senza decodificare.
        $misure = @getimagesize($percorso);

        if ($misure === false || $misure[0] * $misure[1] > self::PIXEL_MASSIMI) {
            return null;
        }

        $dati = @file_get_contents($percorso);

        if ($dati === false) {
            return null;
        }

        $immagine = @imagecreatefromstring($dati);

        return $immagine === false ? null : $immagine;
    }

    /**
     * Applica l'orientamento EXIF, se c'è e se dice qualcosa.
     *
     * Le foto da telefono arrivano diritte nel file e girate nell'EXIF: senza
     * questo, in cantiere si scatta in verticale e nel verbale si ritrova
     * coricata. `$percorso` è quello dell'originale, che l'EXIF ce l'ha.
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

<?php

namespace App\Notifiche;

/**
 * Una notifica da recapitare, indipendente dal mezzo che la porta.
 *
 * Volutamente povero: titolo, testo e un indirizzo da aprire. Tutto ciò che un
 * canale sa fare in più (formattazione, pulsanti, priorità) è affar suo e si
 * ricava da questi tre campi, perché un messaggio che sfrutta le capacità di
 * un canale non è più recapitabile dagli altri.
 */
class Messaggio
{
    public function __construct(
        public readonly string $titolo,
        public readonly string $testo,
        public readonly ?string $link = null,
    ) {}
}

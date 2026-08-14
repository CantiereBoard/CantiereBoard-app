<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email di una notifica qualsiasi, spedita dal canale `email`.
 *
 * Deliberatamente generica: riceve titolo, testo e un link, cioè esattamente
 * quello che riceve ogni altro canale. Un'email più ricca esiste già per i
 * promemoria ([`PromemoriaLavorazione`](PromemoriaLavorazione.php)) e la manda
 * il promemoria stesso quando l'utente spunta "manda anche una email"; questa
 * serve al canale, che deve saper recapitare qualunque notifica senza sapere
 * da cosa nasce.
 */
class Notifica extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $titolo,
        public string $testo,
        public ?string $link = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->titolo);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notifica', with: [
            'titolo' => $this->titolo,
            'testo' => $this->testo,
            'link' => $this->link,
        ]);
    }
}

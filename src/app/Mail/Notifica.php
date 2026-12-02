<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use App\Models\Organization;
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
        // Lo studio di chi riceve: la fascia in testa porta il suo nome e, un
        // domani, il suo logo. Facoltativo perché una notifica di prova può
        // partire anche senza un'organizzazione a cui riferirsi.
        public ?Organization $organizzazione = null,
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
            // Una notifica va a un collega, non a un committente: in testa c'è
            // sempre lo studio, anche quando parla di un cantiere personale.
            'intestazione' => $this->organizzazione?->intestazione(),
        ]);
    }
}

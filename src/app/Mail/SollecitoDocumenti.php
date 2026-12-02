<?php

namespace App\Mail;

use App\Models\Cantiere;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * La richiesta a un'impresa o a un artigiano dei documenti mancanti, scaduti
 * o in scadenza su un cantiere.
 *
 * Oggetto e corpo arrivano già scritti: li ha riletti — e magari ritoccati —
 * chi la manda, nell'anteprima. Qui non si ricompone niente, perché parte
 * quello che lui ha visto. Vedi `TestoMailDocumenti`.
 */
class SollecitoDocumenti extends Mailable
{
    public function __construct(
        public Cantiere $cantiere,
        public string $oggetto,
        public string $corpo,
        public ?User $mittente = null,
    ) {
    }

    public function envelope(): Envelope
    {
        // Come per i verbali: l'indirizzo resta quello autenticato sull'SMTP,
        // il nome è di chi scrive e le risposte — i documenti rinnovati —
        // tornano a lui, non a una casella che nessuno legge.
        return new Envelope(
            from: new Address(config('mail.from.address'), $this->mittente?->name ?: config('mail.from.name')),
            replyTo: $this->mittente?->email
                ? [new Address($this->mittente->email, $this->mittente->name)]
                : [],
            subject: $this->oggetto,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.sollecito-documenti',
            with: [
                'corpo' => $this->corpo,
                // Lo studio o il proprietario: vedi `Cantiere::intestazione()`.
                'intestazione' => $this->cantiere->intestazione(),
            ],
        );
    }
}

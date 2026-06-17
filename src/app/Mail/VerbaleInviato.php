<?php

namespace App\Mail;

use App\Models\Verbale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VerbaleInviato extends Mailable
{
    public function __construct(public Verbale $verbale)
    {
    }

    public function envelope(): Envelope
    {
        $data = $this->verbale->data_verbale->format('d/m/Y');
        $autore = $this->verbale->creatore;

        // L'indirizzo mittente resta quello autenticato sull'SMTP (SPF/DKIM),
        // ma il nome visualizzato è quello dell'autore del verbale e le
        // risposte vanno alla sua email.
        $nomeMittente = $autore?->name ?: config('mail.from.name');

        return new Envelope(
            from: new Address(config('mail.from.address'), $nomeMittente),
            replyTo: $autore?->email
                ? [new Address($autore->email, $autore->name)]
                : [],
            subject: "Verbale cantiere {$this->verbale->cantiere->nome} — {$data}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.verbale',
            with: ['verbale' => $this->verbale],
        );
    }

    public function attachments(): array
    {
        $pdf = Pdf::loadView('pdf.verbale', ['verbale' => $this->verbale]);
        $nome = 'verbale-' . $this->verbale->data_verbale->format('Y-m-d') . '.pdf';

        return [
            Attachment::fromData(fn () => $pdf->output(), $nome)
                ->withMime('application/pdf'),
        ];
    }
}

<?php

namespace App\Mail;

use App\Models\Verbale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Mailable;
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

        return new Envelope(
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

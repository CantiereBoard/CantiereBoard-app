<?php

namespace App\Mail;

use App\Models\Promemoria;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email di un promemoria su una lavorazione.
 *
 * Viene spedita solo se chi ha creato il promemoria ha chiesto anche l'email:
 * la notifica in-app c'è sempre, questa è un'aggiunta.
 */
class PromemoriaLavorazione extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Promemoria $promemoria) {}

    public function envelope(): Envelope
    {
        $lavorazione = $this->promemoria->lavorazione;

        return new Envelope(
            subject: 'Promemoria: '.($lavorazione?->nome ?? 'lavorazione'),
        );
    }

    public function content(): Content
    {
        $lavorazione = $this->promemoria->lavorazione;
        $gantt = $lavorazione?->gantt;

        return new Content(
            view: 'emails.promemoria',
            with: [
                'promemoria' => $this->promemoria,
                'lavorazione' => $lavorazione,
                'gantt' => $gantt,
                'cantiere' => $gantt?->cantiere,
                // Lo studio in testa alla mail, come in quella dei verbali —
                // o il proprietario, se il cantiere è personale.
                'intestazione' => $gantt?->cantiere?->intestazione(),
            ],
        );
    }
}

<?php

namespace App\Mail;

use App\Models\Verbale;
use App\Services\TestoMailVerbale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VerbaleInviato extends Mailable
{
    /**
     * @param  list<string>  $destinatari  gli indirizzi di questo invio.
     *
     * Arrivano da fuori e non si leggono da `verbale->destinatari`, che al
     * momento in cui questa mail si costruisce è ancora vuoto: si scrive dopo,
     * a invio riuscito. Senza, il PDF allegato — l'unica copia che molti
     * riceveranno — resterebbe l'unico a non dire a chi è andato.
     */
    public function __construct(public Verbale $verbale, public array $destinatari = [])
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
            // L'oggetto dice di che verbale si tratta: chi riceve sia i
            // sopralluoghi sia le riunioni li distingue senza aprirli.
            subject: $this->verbale->isDiCantiere()
                ? "Verbale di cantiere {$this->verbale->cantiere->nome} — {$data}"
                : "Verbale di sopralluogo {$this->verbale->cantiere->nome} — {$data}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.verbale',
            with: [
                'verbale' => $this->verbale,
                // Il corpo lo scrive lo studio nelle impostazioni, con i
                // segnaposti già sostituiti. Vedi `TestoMailVerbale`.
                'corpo' => app(TestoMailVerbale::class)->componi($this->verbale),
                // Chi manda: lo studio, o il proprietario quando il cantiere
                // è personale. Vedi `Cantiere::intestazione()` e
                // `emails.intestazione`.
                'intestazione' => $this->verbale->cantiere?->intestazione(),
                // In chiaro nel corpo, oltre che nelle intestazioni: chi apre
                // la mail deve vedere subito a chi altri è arrivata, senza
                // andare a cercare il campo «a» fra i dettagli del messaggio.
                'destinatari' => $this->destinatari,
            ],
        );
    }

    public function attachments(): array
    {
        $pdf = Pdf::loadView('pdf.verbale', [
            'verbale' => $this->verbale,
            'destinatari' => $this->destinatari,
        ]);
        $specie = $this->verbale->isDiCantiere() ? 'cantiere' : 'sopralluogo';
        $nome = "verbale-{$specie}-".$this->verbale->data_verbale->format('Y-m-d').'.pdf';

        return [
            Attachment::fromData(fn () => $pdf->output(), $nome)
                ->withMime('application/pdf'),
        ];
    }
}

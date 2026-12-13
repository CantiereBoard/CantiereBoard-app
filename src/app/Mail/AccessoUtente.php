<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email che porta un link per impostare la password.
 *
 * Serve due situazioni che tecnicamente sono la stessa cosa — un token a tempo
 * che autorizza a scrivere una password — ma che per chi le riceve sono molto
 * diverse: l'invito a un account appena creato e il recupero di una password
 * dimenticata. Un unico Mailable con due modi evita di duplicare la logica del
 * token tenendo separate le parole.
 */
class AccessoUtente extends Mailable
{
    use Queueable, SerializesModels;

    public const MODO_INVITO = 'invito';

    public const MODO_RECUPERO = 'recupero';

    /**
     * Chi ha aperto da sé il proprio studio: come l'invito, un account nuovo
     * che aspetta la password, ma l'ha chiesto lui e non c'è nessun altro a
     * cui chiedere di rimandare il link.
     */
    public const MODO_ISCRIZIONE = 'iscrizione';

    public function __construct(
        public User $utente,
        public string $token,
        public string $modo = self::MODO_RECUPERO,
    ) {}

    public function envelope(): Envelope
    {
        $applicazione = config('app.name');

        return new Envelope(
            subject: match ($this->modo) {
                self::MODO_ISCRIZIONE => "Conferma la tua iscrizione a {$applicazione}",
                self::MODO_INVITO => "Il tuo accesso a {$applicazione}",
                default => "Reimposta la password di {$applicazione}",
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.accesso',
            with: [
                'utente' => $this->utente,
                // Lo studio in cui è stato creato l'accesso: chi riceve
                // l'invito riconosce quello, non il nome del gestionale.
                'intestazione' => $this->utente->organization?->intestazione(),
                'invito' => $this->invito(),
                'iscrizione' => $this->modo === self::MODO_ISCRIZIONE,
                'url' => $this->url(),
                // Il token scade: dirlo evita che qualcuno apra il link fra una
                // settimana e pensi che l'applicazione sia rotta.
                'minuti' => (int) config('auth.passwords.users.expire', 60),
            ],
        );
    }

    /** Un account nuovo, che sia stato creato da un collega o da chi lo usa. */
    public function invito(): bool
    {
        return $this->modo === self::MODO_INVITO || $this->modo === self::MODO_ISCRIZIONE;
    }

    /**
     * Il link punta alla SPA, non a una rotta del backend: la pagina che
     * raccoglie la nuova password è in Vue, e il token viaggia nella query.
     */
    private function url(): string
    {
        $base = rtrim((string) config('app.url'), '/');

        return $base.'/imposta-password?'.http_build_query([
            'token' => $this->token,
            'email' => $this->utente->email,
            'invito' => $this->invito() ? 1 : 0,
        ]);
    }
}

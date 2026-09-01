<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chi deve cambiare la password non fa nient'altro finché non l'ha cambiata.
 *
 * Il controllo sta **qui e non solo nell'interfaccia**: nascondere le pagine
 * lato client è una cortesia, non una regola, e un client vecchio o costruito a
 * mano continuerebbe a lavorare come prima. Se lo si chiede, lo si chiede sul
 * serio.
 *
 * Restano aperte tre cose, e nessuna di più: sapere chi si è (serve
 * all'interfaccia per capire che deve mostrare la schermata), cambiare la
 * password, e uscire — perché nessuno dev'essere costretto a scegliere una
 * password per poter chiudere la sessione.
 */
class EnsurePasswordAggiornata
{
    /** Quello che si può fare mentre la password è ancora quella vecchia. */
    private const ROTTE_APERTE = [
        'me',
        'logout',
        'profilo/password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $utente = $request->user();

        if ($utente === null || ! $utente->deve_cambiare_password || $this->aperta($request)) {
            return $next($request);
        }

        abort(423, 'Devi scegliere una password nuova prima di continuare.');
    }

    private function aperta(Request $request): bool
    {
        foreach (self::ROTTE_APERTE as $rotta) {
            if ($request->is("api/{$rotta}")) {
                return true;
            }
        }

        return false;
    }
}

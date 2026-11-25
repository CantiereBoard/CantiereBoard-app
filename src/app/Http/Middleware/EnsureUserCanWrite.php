<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocca ogni richiesta che modifica dati se l'utente è di sola lettura.
 *
 * Rete di sicurezza applicata a tutto il gruppo autenticato: i permessi fini
 * restano quelli per-entità, ma un viewer non deve poter scrivere da nessuna
 * parte, nemmeno attraverso una rotta a cui ci si dimenticasse di applicare i
 * controlli puntuali. Le richieste in lettura passano indisturbate.
 */
class EnsureUserCanWrite
{
    /** Verbi che non modificano nulla e vanno lasciati passare sempre. */
    private const VERBI_SICURI = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Rotte in scrittura che devono restare accessibili anche in sola lettura.
     *
     * Riguardano l'utente e non i dati dell'applicazione: uscire, segnare come
     * letta una notifica arrivata a te, configurare il canale su cui ricevere
     * le tue notifiche. Negarle a un viewer significherebbe dargli una
     * campanella che non si spegne mai.
     *
     * Il PDF e il DXF degli appunti su un disegno stanno qui per un'altra
     * ragione: non salvano niente, restituiscono un file. Sono POST solo perché
     * i fogli arrivano dal browser e non stanno in un indirizzo — quello di
     * sessione il server non ce l'ha nemmeno — e chi guarda una tavola in sola
     * lettura è proprio quello che ha bisogno di portarsi via quello che ha
     * segnato.
     */
    private const ROTTE_ESENTI = [
        'logout',
        'notifiche/*',
        'profilo/*',
        // Chi ha la sola lettura trova i difetti come tutti gli altri, e deve
        // poterli dire: una segnalazione non tocca i dati dello studio.
        'segnalazioni',
        'disegni/*/appunti/pdf',
        'disegni/*/appunti/dxf',
        // Lo stesso per gli appunti sopra una foto: chi ha la sola lettura
        // li può scrivere per sé, senza salvarli, e portarseli via.
        'fotografie/*/*/appunti/pdf',
        // Lo stesso per il cronoprogramma in PDF: i fogli del diagramma li
        // disegna il browser e arrivano nel corpo, e chi lo stampa per la
        // baracca è spesso proprio chi il programma non lo scrive.
        'gantt/*/pdf',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $utente = $request->user();

        if ($utente === null
            || in_array($request->method(), self::VERBI_SICURI, true)
            || $this->esente($request)
        ) {
            return $next($request);
        }

        if (! $utente->puoScrivere()) {
            abort(403, 'Il tuo utente ha accesso in sola lettura.');
        }

        return $next($request);
    }

    private function esente(Request $request): bool
    {
        foreach (self::ROTTE_ESENTI as $rotta) {
            if ($request->is("api/{$rotta}")) {
                return true;
            }
        }

        return false;
    }
}

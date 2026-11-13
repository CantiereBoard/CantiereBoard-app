<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un amministratore che usa l'applicazione come strumento di lavoro: con
 * l'intestazione `X-Modalita: editor`, mandata dall'interfaccia quando è acceso
 * l'interruttore, la richiesta viene servita come se arrivasse da un editor.
 *
 * Può solo togliere: l'intestazione non dà niente a chi non è amministratore,
 * e il ruolo in colonna non cambia. Tutto il resto — cantieri visibili,
 * confine dell'organizzazione per il superadmin, rotte riservate — segue da
 * `User::ruolo()`, che è l'unico punto da cui passano i permessi.
 */
class ModalitaEditor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null
            && $request->header('X-Modalita') === 'editor'
            && $user->puoUsareModalitaEditor()) {
            $user->modalitaEditor = true;
        }

        return $next($request);
    }
}

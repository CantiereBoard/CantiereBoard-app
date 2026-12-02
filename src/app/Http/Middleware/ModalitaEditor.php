<?php

namespace App\Http\Middleware;

use App\Enums\Ruolo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un amministratore che lavora con un ruolo più basso del suo: con
 * l'intestazione `X-Modalita: editor` (o `admin`, per il superadmin), mandata
 * dall'interfaccia secondo l'interruttore, la richiesta viene servita come se
 * arrivasse da quel ruolo.
 *
 * Può solo togliere: un valore che non è fra le `modalitaDisponibili()` di chi
 * chiede viene ignorato, e il ruolo in colonna non cambia. Tutto il resto —
 * cantieri visibili, confine dell'organizzazione per il superadmin, rotte
 * riservate — segue da `User::ruolo()`, che è l'unico punto da cui passano i
 * permessi.
 *
 * Il nome è rimasto quello di quando l'unica modalità era l'editor.
 */
class ModalitaEditor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $chiesta = Ruolo::tryFrom((string) $request->header('X-Modalita'));

        if ($user !== null && $chiesta !== null && in_array($chiesta, $user->modalitaDisponibili(), true)) {
            $user->modalita = $chiesta;
        }

        return $next($request);
    }
}

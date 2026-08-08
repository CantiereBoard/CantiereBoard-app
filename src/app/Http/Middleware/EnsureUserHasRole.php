<?php

namespace App\Http\Middleware;

use App\Enums\Ruolo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Richiede un ruolo minimo per accedere alla rotta.
 *
 * Uso: `->middleware('ruolo:admin')` — passano admin e superadmin, perché il
 * confronto è sul livello gerarchico e non sull'uguaglianza. Elencare più
 * ruoli (`ruolo:admin,editor`) significa "almeno il più basso fra questi".
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$ruoli): Response
    {
        $utente = $request->user();

        if ($utente === null) {
            abort(401);
        }

        $richiesti = array_filter(array_map(
            fn (string $r) => Ruolo::tryFrom($r),
            $ruoli
        ));

        // Rotta configurata male: meglio negare che lasciare passare tutti.
        if ($richiesti === []) {
            abort(500, 'Middleware ruolo: nessun ruolo valido indicato.');
        }

        $soglia = min(array_map(fn (Ruolo $r) => $r->livello(), $richiesti));

        if ($utente->ruolo()->livello() < $soglia) {
            abort(403, 'Non hai i permessi necessari per questa operazione.');
        }

        return $next($request);
    }
}

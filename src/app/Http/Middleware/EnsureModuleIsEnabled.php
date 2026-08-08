<?php

namespace App\Http\Middleware;

use App\Support\Moduli;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sbarra le rotte di un modulo a chi non lo ha attivo.
 *
 * Uso: `->middleware('module:sicurezza')`.
 *
 * Il controllo è a monte dei controller di proposito: è la garanzia che
 * spegnere un modulo lo spenga davvero, senza dover ricordare un `if` in ogni
 * metodo. Vale anche per il piano dell'organizzazione, perché moduliAttivi()
 * incrocia i due livelli.
 */
class EnsureModuleIsEnabled
{
    public function handle(Request $request, Closure $next, string $modulo): Response
    {
        $utente = $request->user();

        if ($utente === null) {
            abort(401);
        }

        if (! Moduli::esiste($modulo)) {
            abort(500, "Modulo sconosciuto: {$modulo}.");
        }

        if (! $utente->haModulo($modulo)) {
            $nome = Moduli::meta($modulo)['nome'] ?? $modulo;

            abort(403, "Il modulo «{$nome}» non è attivo per il tuo utente.");
        }

        return $next($request);
    }
}

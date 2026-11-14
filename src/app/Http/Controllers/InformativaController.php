<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * I dati variabili delle pagine /privacy e /cookie.
 *
 * Il testo sta nel frontend; da qui arriva solo quello che cambia da
 * un'installazione all'altra — chi è il gestore, dove sono i server — e quello
 * che la configurazione decide e la pagina deve riportare giusto: il nome del
 * cookie di sessione, quanto vive un accesso inutilizzato. Scritti a mano nel
 * testo, il giorno che qualcuno cambia `.env` l'informativa direbbe il falso.
 *
 * Senza login: l'informativa deve poterla leggere chi non ha ancora un account.
 */
class InformativaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $gestore = array_map(
            fn ($valore) => is_string($valore) && trim($valore) !== '' ? trim($valore) : null,
            config('informativa.gestore'),
        );

        return response()->json([
            'applicazione' => config('app.name'),
            'gestore' => $gestore,
            'luogo_server' => config('informativa.luogo_server') ?: null,
            'aggiornata_il' => config('informativa.aggiornata_il'),
            'cookie_sessione' => config('session.cookie'),
            'durata_sessione_minuti' => (int) config('session.lifetime'),
            'inattivita_token_giorni' => (int) config('sanctum.inattivita_giorni'),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Support\Demo;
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
            'aggiornata_il' => $this->aggiornataIl(),
            'cookie_sessione' => config('session.cookie'),
            'durata_sessione_minuti' => (int) config('session.lifetime'),
            'inattivita_token_giorni' => (int) config('sanctum.inattivita_giorni'),
            // Le statistiche di visita, se accese: le due pagine aggiungono
            // allora il paragrafo su Umami. Spente, non ne parlano, perché un
            // trattamento che non avviene non va descritto.
            // Nella demo l'informativa sulla privacy apre con un riquadro che
            // dice come funziona: account condivisi, azzeramento notturno.
            'demo' => Demo::attiva() ? ['ora_ripristino' => config('demo.ora_ripristino')] : null,
            'statistiche' => config('statistiche.umami.attive') ? [
                'servizio' => 'Umami',
                'origine' => config('statistiche.umami.origine'),
            ] : null,
        ]);
    }

    /**
     * La più recente fra la data del testo e quella scritta nel `.env` di chi
     * gestisce l'installazione (vedi config/informativa.php). Le date sono
     * AAAA-MM-GG, quindi il confronto fra stringhe basta; una data scritta male
     * nel `.env` viene ignorata.
     */
    private function aggiornataIl(): string
    {
        $testo = (string) config('informativa.testo_aggiornato_il');
        $gestore = trim((string) config('informativa.aggiornata_il'));

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $gestore)) {
            return $testo;
        }

        return max($testo, $gestore);
    }
}

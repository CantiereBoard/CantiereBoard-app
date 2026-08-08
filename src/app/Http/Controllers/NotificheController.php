<?php

namespace App\Http\Controllers;

use App\Models\PromemoriaConsegna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La campanella: i promemoria recapitati all'utente autenticato.
 *
 * Non sta sotto il middleware di un modulo. I promemoria nascono dal modulo
 * pianificazione, ma una notifica già recapitata deve restare leggibile anche
 * se quel modulo viene spento: nasconderla lascerebbe un avviso non letto che
 * l'utente non può più raggiungere.
 */
class NotificheController extends Controller
{
    /** Quante notifiche tenere nell'elenco: la campanella non è un archivio. */
    private const LIMITE = 50;

    public function index(Request $request): JsonResponse
    {
        $consegne = PromemoriaConsegna::where('user_id', $request->user()->id)
            ->with('promemoria.lavorazione.gantt.cantiere')
            ->orderByDesc('created_at')
            ->limit(self::LIMITE)
            ->get();

        return response()->json([
            'non_lette' => $consegne->whereNull('letto_il')->count(),
            'notifiche' => $consegne->map(fn (PromemoriaConsegna $c) => $this->riga($c))->values(),
        ]);
    }

    public function segnaLetta(Request $request, PromemoriaConsegna $consegna): JsonResponse
    {
        // La consegna è personale: nessuno può segnare come letta quella di un
        // altro, nemmeno un amministratore.
        abort_unless($consegna->user_id === $request->user()->id, 403, 'Notifica non tua.');

        $consegna->segnaLetta();

        return response()->json($this->riga($consegna->fresh()));
    }

    public function segnaTutteLette(Request $request): JsonResponse
    {
        $aggiornate = PromemoriaConsegna::where('user_id', $request->user()->id)
            ->nonLette()
            ->update(['letto_il' => now(), 'updated_at' => now()]);

        return response()->json(['lette' => $aggiornate]);
    }

    private function riga(PromemoriaConsegna $consegna): array
    {
        $promemoria = $consegna->promemoria;
        $lavorazione = $promemoria?->lavorazione;
        $cantiere = $lavorazione?->gantt?->cantiere;

        return [
            'id' => $consegna->id,
            'letta' => $consegna->letto_il !== null,
            'ricevuta_il' => $consegna->created_at?->toIso8601String(),
            'nota' => $promemoria?->nota,
            'lavorazione' => $lavorazione === null ? null : [
                'id' => $lavorazione->id,
                'nome' => $lavorazione->nome,
                'data_inizio' => $lavorazione->data_inizio?->toDateString(),
                'data_fine' => $lavorazione->data_fine?->toDateString(),
            ],
            // Serve al frontend per costruire il link: si atterra sul cantiere,
            // che è il contenitore condiviso da tutti i moduli.
            'cantiere' => $cantiere === null ? null : [
                'id' => $cantiere->id,
                'nome' => $cantiere->nome,
            ],
        ];
    }
}

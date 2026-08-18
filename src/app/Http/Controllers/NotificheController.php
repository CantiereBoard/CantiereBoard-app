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

    /** Quante ne serve l'archivio per volta, scorrendo all'indietro. */
    private const PER_PAGINA = 50;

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

    /**
     * L'archivio: la stessa roba della campanella, ma senza il tetto.
     *
     * La campanella si ferma a 50 di proposito — è un avviso, non un archivio —
     * e chi riceve promemoria su molti cantieri le esaurisce in pochi giorni.
     * Qui si scorre all'indietro senza limite, e si può guardare solo ciò che
     * non si è ancora letto, che è la domanda vera quando ce ne sono tante.
     *
     * Lo scorrimento è a cursore invece che a numero di pagina: l'elenco cresce
     * dalla cima mentre lo si guarda, e con le pagine numerate una notifica
     * nuova fa scalare tutte le altre di una posizione, facendone ricomparire
     * una già vista in fondo alla pagina dopo. Il cursore è l'ultimo `id`
     * mostrato, non il `created_at`: due consegne dello stesso istante — un
     * promemoria che parte per più persone — hanno lo stesso timestamp, e un
     * cursore che non distingue ne salterebbe una.
     */
    public function archivio(Request $request): JsonResponse
    {
        $query = PromemoriaConsegna::where('user_id', $request->user()->id)
            ->with('promemoria.lavorazione.gantt.cantiere')
            ->orderByDesc('id');

        if ($request->boolean('solo_non_lette')) {
            $query->nonLette();
        }

        if ($request->filled('prima_di')) {
            $query->where('id', '<', (int) $request->input('prima_di'));
        }

        // Una in più del necessario: è il modo più economico di sapere se c'è
        // un seguito, senza una seconda query di conteggio.
        $consegne = $query->limit(self::PER_PAGINA + 1)->get();
        $altre = $consegne->count() > self::PER_PAGINA;

        return response()->json([
            // Il conteggio è sempre su tutte, non sul filtro: è quello che la
            // campanella mostra sul suo pallino, e deve dire la stessa cosa.
            'non_lette' => PromemoriaConsegna::where('user_id', $request->user()->id)
                ->nonLette()
                ->count(),
            'notifiche' => $consegne->take(self::PER_PAGINA)
                ->map(fn (PromemoriaConsegna $c) => $this->riga($c))
                ->values(),
            'altre' => $altre,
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

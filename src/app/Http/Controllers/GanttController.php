<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Gantt;
use App\Models\Lavorazione;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Diagrammi di Gantt di un cantiere (modulo pianificazione).
 *
 * Il diagramma non ha permessi propri: eredita quelli del cantiere, che è
 * l'anagrafica condivisa. Chi vede il cantiere vede i suoi diagrammi.
 */
class GanttController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        $diagrammi = $cantiere->gantt()
            ->withCount('lavorazioni')
            ->orderBy('nome')
            ->get();

        return response()->json($diagrammi->map(fn (Gantt $g) => $this->riga($g)));
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'mostra_in_calendario' => ['boolean'],
        ]);

        $gantt = $cantiere->gantt()->create([
            'nome' => $data['nome'],
            'mostra_in_calendario' => $data['mostra_in_calendario'] ?? true,
        ]);

        return response()->json($this->riga($gantt->loadCount('lavorazioni')), 201);
    }

    public function update(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'mostra_in_calendario' => ['boolean'],
        ]);

        $gantt->fill($data)->save();

        return response()->json($this->riga($gantt->loadCount('lavorazioni')));
    }

    public function destroy(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        // Le lavorazioni, le loro sotto-lavorazioni e le dipendenze se ne vanno
        // in cascata per vincolo di chiave esterna.
        $gantt->delete();

        return response()->json(null, 204);
    }

    /**
     * Lavorazioni del cantiere da mostrare nel calendario.
     *
     * Attraversa tutti i diagrammi con `mostra_in_calendario`: il calendario è
     * una vista d'insieme del cantiere, non di un singolo diagramma, ed è il
     * motivo per cui quel flag esiste — con più diagrammi (fasi, lotti, ipotesi
     * alternative) mostrarli tutti insieme sarebbe illeggibile.
     *
     * Restituisce una lista piatta: un calendario non ha modo di rappresentare
     * l'annidamento. Viaggia però il flag `sotto_lavorazione`, che basta a
     * rientrarle di un gradino nella casella del giorno.
     */
    public function calendario(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        $lavorazioni = Lavorazione::query()
            ->whereHas('gantt', fn ($q) => $q
                ->where('cantiere_id', $cantiere->id)
                ->where('mostra_in_calendario', true))
            ->datate()
            ->with(['assegnatario', 'gantt:id,nome'])
            ->orderBy('data_inizio')
            ->get();

        return response()->json($lavorazioni->map(fn (Lavorazione $l) => [
            'id' => $l->id,
            'nome' => $l->nome,
            'data_inizio' => $l->data_inizio->toDateString(),
            'data_fine' => $l->data_fine->toDateString(),
            'confermata' => $l->confermata,
            'avanzamento' => $l->avanzamento,
            'sotto_lavorazione' => $l->isSottoLavorazione(),
            'gantt' => ['id' => $l->gantt_id, 'nome' => $l->gantt?->nome],
            'assegnatario' => $l->assegnatario === null ? null : [
                'nome' => $l->assegnatario->ragione_sociale ?? $l->assegnatario->nominativo,
                'colore' => $l->assegnatario->colore,
            ],
        ]));
    }

    /** Pubblica il diagramma e restituisce l'URL del feed .ics. */
    public function pubblica(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        $gantt->pubblica();

        return response()->json($this->riga($gantt, conToken: true));
    }

    public function revocaPubblicazione(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        $gantt->revocaPubblicazione();

        return response()->json($this->riga($gantt));
    }

    /**
     * Rappresentazione di un diagramma.
     *
     * Il token compare solo su richiesta esplicita (subito dopo la
     * pubblicazione): è una credenziale, non un attributo qualunque.
     */
    private function riga(Gantt $gantt, bool $conToken = false): array
    {
        $riga = [
            'id' => $gantt->id,
            'cantiere_id' => $gantt->cantiere_id,
            'nome' => $gantt->nome,
            'mostra_in_calendario' => $gantt->mostra_in_calendario,
            'pubblico' => $gantt->pubblico,
            'lavorazioni_count' => $gantt->lavorazioni_count ?? null,
        ];

        if ($conToken || $gantt->pubblico) {
            $riga['token_pubblico'] = $gantt->token_pubblico;
        }

        return $riga;
    }
}

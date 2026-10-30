<?php

namespace App\Http\Controllers;

use App\Models\Lavorazione;
use App\Models\Promemoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Promemoria su una lavorazione: al massimo uno per lavorazione.
 *
 * Non c'è una `store` distinta da una `update`: salvare è sempre un upsert,
 * perché dal punto di vista di chi lo usa il promemoria è un attributo della
 * lavorazione, non un oggetto a sé che si crea e si elenca.
 */
class PromemoriaController extends Controller
{
    public function salva(Request $request, Lavorazione $lavorazione): JsonResponse
    {
        abort_unless($lavorazione->gantt->isVisibleTo($request->user()), 403, 'Lavorazione non accessibile.');
        abort_unless($lavorazione->gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $request->validate([
            'notifica_il' => ['required', 'date'],
            'nota' => ['nullable', 'string', 'max:2000'],
            'destinatari' => ['required', Rule::in([
                Promemoria::DESTINATARI_AUTORE,
                Promemoria::DESTINATARI_CANTIERE,
            ])],
        ]);

        $promemoria = $lavorazione->promemoria ?? new Promemoria([
            'lavorazione_id' => $lavorazione->id,
        ]);

        $promemoria->fill($data);
        $promemoria->lavorazione_id = $lavorazione->id;

        // L'autore è chi lo salva per ultimo: è lui che riceverà il promemoria
        // "solo a me", ed è la lettura più naturale di chi modifica un avviso
        // impostato da qualcun altro.
        $promemoria->creato_da = $request->user()->id;

        // Riprogrammare un promemoria già spedito lo rimette in coda: senza
        // azzerare inviato_il, spostare la data non avrebbe alcun effetto.
        $promemoria->inviato_il = null;

        $promemoria->save();

        return response()->json($this->riga($promemoria->fresh()), $promemoria->wasRecentlyCreated ? 201 : 200);
    }

    public function elimina(Request $request, Lavorazione $lavorazione): JsonResponse
    {
        abort_unless($lavorazione->gantt->isVisibleTo($request->user()), 403, 'Lavorazione non accessibile.');
        abort_unless($lavorazione->gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        // Le consegne già recapitate se ne vanno in cascata: un promemoria
        // annullato non deve restare nella campanella di nessuno.
        $lavorazione->promemoria?->delete();

        return response()->json(null, 204);
    }

    private function riga(Promemoria $promemoria): array
    {
        return [
            'id' => $promemoria->id,
            'lavorazione_id' => $promemoria->lavorazione_id,
            'notifica_il' => $promemoria->notifica_il?->toIso8601String(),
            'nota' => $promemoria->nota,
            'destinatari' => $promemoria->destinatari,
            'inviato' => $promemoria->inviato(),
            'autore' => $promemoria->autore?->only(['id', 'name']),
        ];
    }
}

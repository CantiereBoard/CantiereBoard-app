<?php

namespace App\Http\Controllers;

use App\Models\Mansione;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mansioni: i mestieri con cui si etichettano imprese e artigiani.
 *
 * L'elenco è leggibile da chiunque — serve nei filtri e nei moduli di
 * modifica — mentre modificarlo è da amministratori: una mansione rinominata
 * o eliminata cambia le etichette a tutta l'organizzazione.
 */
class MansioneController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Ordine per organizzazione e poi per nome: per chi sta dentro un solo
        // tenant è l'ordine alfabetico di prima, per il superadmin — che
        // attraversa i confini — tiene insieme le mansioni di uno stesso studio
        // invece di alternare i due elenchi voce per voce.
        $mansioni = Mansione::withCount(['imprese', 'artigiani'])
            ->with('organization:id,nome')
            ->orderBy('organization_id')
            ->orderBy('nome')
            ->get();

        return response()->json($mansioni->map(fn (Mansione $m) => $this->riga($m)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->valida($request);

        $mansione = Mansione::create(['nome' => $data['nome']]);

        return response()->json($this->riga($mansione->load('organization:id,nome')->loadCount(['imprese', 'artigiani'])), 201);
    }

    public function update(Request $request, Mansione $mansione): JsonResponse
    {
        $data = $this->valida($request, $mansione);

        $mansione->update(['nome' => $data['nome']]);

        return response()->json($this->riga($mansione->load('organization:id,nome')->loadCount(['imprese', 'artigiani'])));
    }

    public function destroy(Mansione $mansione): JsonResponse
    {
        // Le assegnazioni se ne vanno in cascata: imprese e artigiani restano,
        // perdono solo l'etichetta. Nessuna conferma speciale, ma il conteggio
        // nell'elenco dice quanti ne resteranno senza.
        $mansione->delete();

        return response()->json(null, 204);
    }

    private function valida(Request $request, ?Mansione $esistente = null): array
    {
        return $request->validate([
            'nome' => [
                'required', 'string', 'max:255',
                // Unica dentro l'organizzazione: due "Idraulico" nello stesso
                // elenco renderebbero il filtro ambiguo. L'organizzazione è
                // quella della mansione e non di chi la scrive: il superadmin
                // rinomina anche quelle di altri studi, e controllando le
                // proprie lascerebbe passare un doppione là dove il vincolo del
                // database poi lo rifiuta.
                Rule::unique('mansioni', 'nome')
                    ->where('organization_id', $esistente?->organization_id ?? $request->user()->organization_id)
                    ->ignore($esistente?->id),
            ],
        ]);
    }

    private function riga(Mansione $mansione): array
    {
        return [
            'id' => $mansione->id,
            'nome' => $mansione->nome,
            'imprese_count' => $mansione->imprese_count ?? 0,
            'artigiani_count' => $mansione->artigiani_count ?? 0,
            // Serve solo al superadmin, che vede l'elenco di tutte le
            // organizzazioni: senza il nome accanto, le mansioni di partenza
            // replicate per ogni studio sembrano scritte più volte.
            'organizzazione' => $mansione->organization?->only(['id', 'nome']),
        ];
    }
}

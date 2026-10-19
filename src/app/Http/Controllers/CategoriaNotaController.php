<?php

namespace App\Http\Controllers;

use App\Models\CategoriaNota;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Le categorie delle note di cantiere: appunto, rilievo, e quelle che lo studio
 * aggiunge.
 *
 * Stessa divisione delle etichette delle cose da fare, e per la stessa ragione:
 * leggerle è di tutti, governarle è di un amministratore, o l'elenco si riempie
 * di sinonimi e smette di dividere il taccuino.
 *
 * Diversamente dalle etichette, **una categoria in uso non si elimina**: ogni
 * nota ne deve avere una, e toglierla vorrebbe dire lasciare delle note fuori
 * da ogni pila. Si rinomina, o si spostano prima le note — che però non si
 * modificano — quindi in pratica resta, magari in fondo all'elenco.
 */
class CategoriaNotaController extends Controller
{
    private const COLORE_DEFAULT = '#4a7788';

    public function index(): JsonResponse
    {
        $categorie = CategoriaNota::withCount('note')
            ->with('organization:id,nome')
            ->orderBy('organization_id')
            ->orderBy('ordine')
            ->orderBy('nome')
            ->get();

        return response()->json($categorie->map(fn (CategoriaNota $c) => $this->riga($c)));
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $this->valida($request);

        $categoria = CategoriaNota::create([
            'nome' => $dati['nome'],
            'icona' => $dati['icona'] ?? null,
            'colore' => $dati['colore'] ?? self::COLORE_DEFAULT,
            // In fondo: la nuova arriva dopo quelle che lo studio ha già messo
            // in ordine.
            'ordine' => ((int) CategoriaNota::max('ordine')) + 1,
        ]);

        return response()->json($this->riga($categoria->load('organization:id,nome')->loadCount('note')), 201);
    }

    public function update(Request $request, CategoriaNota $categoria): JsonResponse
    {
        $dati = $this->valida($request, $categoria);

        $categoria->update([
            'nome' => $dati['nome'],
            'icona' => $dati['icona'] ?? null,
            'colore' => $dati['colore'] ?? self::COLORE_DEFAULT,
            'ordine' => $dati['ordine'] ?? $categoria->ordine,
        ]);

        return response()->json($this->riga($categoria->load('organization:id,nome')->loadCount('note')));
    }

    public function destroy(CategoriaNota $categoria): JsonResponse
    {
        $usi = $categoria->note()->count();

        abort_if(
            $usi > 0,
            422,
            $usi === 1
                ? 'C\'è una nota in questa categoria: non si può eliminare, ma si può rinominare.'
                : "Ci sono {$usi} note in questa categoria: non si può eliminare, ma si può rinominare."
        );

        $categoria->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, ?CategoriaNota $esistente = null): array
    {
        return $request->validate([
            'nome' => [
                'required', 'string', 'max:40',
                // Dentro l'organizzazione della categoria, non di chi scrive:
                // vedi la stessa regola in EtichettaDaFareController.
                Rule::unique('categorie_nota', 'nome')
                    ->where('organization_id', $esistente?->organization_id ?? $request->user()->organization_id)
                    ->ignore($esistente?->id),
            ],
            'icona' => ['nullable', 'string', 'max:16'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'ordine' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ], [
            'nome.unique' => 'C\'è già una categoria con questo nome.',
        ]);
    }

    /** @return array<string, mixed> */
    private function riga(CategoriaNota $categoria): array
    {
        return [
            ...$categoria->perElenco(),
            'usi' => $categoria->note_count ?? 0,
            'organizzazione' => $categoria->organizzazioneInElenco(),
        ];
    }
}

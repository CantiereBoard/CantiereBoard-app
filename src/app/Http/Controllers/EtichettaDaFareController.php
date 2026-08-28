<?php

namespace App\Http\Controllers;

use App\Models\EtichettaDaFare;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Le etichette delle cose da fare in studio.
 *
 * Leggerle è di tutti — servono nel modulo di inserimento e nei filtri —
 * mentre crearle, rinominarle ed eliminarle è degli amministratori: sono
 * poche voci condivise da tutta l'organizzazione, e un elenco che ognuno
 * allunga per conto proprio si riempie di sinonimi. È la stessa regola delle
 * mansioni, per la stessa ragione.
 */
class EtichettaDaFareController extends Controller
{
    /** Grigio-azzurro neutro: lo stesso default delle anagrafiche. */
    private const COLORE_DEFAULT = '#4a7788';

    public function index(): JsonResponse
    {
        // Ordine per organizzazione e poi per nome: per chi sta dentro un solo
        // tenant è l'ordine alfabetico di prima, per il superadmin — che
        // attraversa i confini — tiene insieme le etichette di uno stesso
        // studio invece di alternarle a due a due.
        $etichette = EtichettaDaFare::withCount('coseDaFare')
            ->with('organization:id,nome')
            ->orderBy('organization_id')
            ->orderBy('nome')
            ->get();

        return response()->json($etichette->map(fn (EtichettaDaFare $e) => $this->riga($e)));
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $this->valida($request);

        $etichetta = EtichettaDaFare::create([
            'nome' => $dati['nome'],
            'icona' => $dati['icona'] ?? null,
            'colore' => $dati['colore'] ?? self::COLORE_DEFAULT,
        ]);

        return response()->json($this->riga($etichetta->load('organization:id,nome')->loadCount('coseDaFare')), 201);
    }

    public function update(Request $request, EtichettaDaFare $etichetta): JsonResponse
    {
        $dati = $this->valida($request, $etichetta);

        $etichetta->update([
            'nome' => $dati['nome'],
            'icona' => $dati['icona'] ?? null,
            'colore' => $dati['colore'] ?? self::COLORE_DEFAULT,
        ]);

        return response()->json($this->riga($etichetta->load('organization:id,nome')->loadCount('coseDaFare')));
    }

    public function destroy(EtichettaDaFare $etichetta): JsonResponse
    {
        // Le voci che la portavano restano: perdono l'etichetta, non il testo.
        // Le righe della pivot se ne vanno con la foreign key, e il conteggio
        // nell'elenco dice in anticipo quante ne resteranno senza.
        $etichetta->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, ?EtichettaDaFare $esistente = null): array
    {
        return $request->validate([
            'nome' => [
                'required', 'string', 'max:40',
                // L'unicità è dentro l'organizzazione dell'etichetta, non
                // di chi la scrive: il superadmin modifica anche quelle di
                // altri studi, e controllando le proprie lascerebbe passare un
                // doppione là dove il vincolo del database poi lo rifiuta.
                Rule::unique('etichette_da_fare', 'nome')
                    ->where('organization_id', $esistente?->organization_id ?? $request->user()->organization_id)
                    ->ignore($esistente?->id),
            ],
            // Un'emoji, facoltativa. Il limite è in caratteri e non in emoji
            // perché quelle composte — una bandiera, una figura con il tono
            // della pelle — ne occupano più d'uno.
            'icona' => ['nullable', 'string', 'max:16'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
    }

    /** @return array<string, mixed> */
    private function riga(EtichettaDaFare $etichetta): array
    {
        return [
            'id' => $etichetta->id,
            'nome' => $etichetta->nome,
            'icona' => $etichetta->icona,
            'colore' => $etichetta->colore,
            'usi' => $etichetta->cose_da_fare_count ?? 0,
            // Serve solo al superadmin, che vede l'elenco di tutte le
            // organizzazioni: senza il nome accanto, sei etichette per due
            // studi sembrano sei etichette scritte due volte.
            'organizzazione' => $etichetta->organization?->only(['id', 'nome']),
        ];
    }
}

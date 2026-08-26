<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\PraticaEdilizia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Le pratiche edilizie di un cantiere.
 *
 * Le vede chi vede il cantiere, e le modifica chi può scrivere: il fascicolo
 * amministrativo è un dato della commessa, non un appunto personale.
 *
 * Fuori dai moduli come le note e le cose da fare: le pratiche riguardano il
 * cantiere in quanto tale, e spegnere la sicurezza o il gantt non deve farle
 * sparire.
 */
class PraticaEdiliziaController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json(
            $cantiere->praticheEdilizie()->get()
                ->map(fn (PraticaEdilizia $p) => $this->mostra($p))
                ->all()
        );
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $pratica = $cantiere->praticheEdilizie()->create($this->valida($request));

        return response()->json($this->mostra($pratica), 201);
    }

    public function update(Request $request, Cantiere $cantiere, PraticaEdilizia $pratica): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->appartiene($pratica, $cantiere);

        $pratica->update($this->valida($request));

        return response()->json($this->mostra($pratica));
    }

    public function destroy(Request $request, Cantiere $cantiere, PraticaEdilizia $pratica): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->appartiene($pratica, $cantiere);

        $pratica->delete();

        return response()->json(['eliminata' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        $dati = $request->validate([
            'tipo' => ['required', 'string', 'max:120'],
            'data' => ['required', 'date'],
            // Se questa data va letta anche nel programma lavori. Facoltativa
            // in ingresso perché una pratica registrata di fretta non deve
            // fallire per una spunta che nessuno ha toccato.
            'mostra_nel_gantt' => ['boolean'],
            'protocollo_comune' => ['nullable', 'string', 'max:120'],
            'protocollo_suap' => ['nullable', 'string', 'max:120'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
        ]);

        // Gli spazi in coda a un numero di protocollo lo rendono diverso da se
        // stesso quando lo si cerca.
        foreach (['tipo', 'protocollo_comune', 'protocollo_suap', 'descrizione'] as $campo) {
            if (isset($dati[$campo])) {
                $dati[$campo] = trim($dati[$campo]) ?: null;
            }
        }

        return $dati;
    }

    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    /**
     * La pratica dev'essere di questo cantiere: senza il controllo, l'id di una
     * pratica altrui passato a una rotta a cui si ha accesso la modificherebbe.
     */
    private function appartiene(PraticaEdilizia $pratica, Cantiere $cantiere): void
    {
        abort_unless($pratica->cantiere_id === $cantiere->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function mostra(PraticaEdilizia $pratica): array
    {
        return [
            'id' => $pratica->id,
            'tipo' => $pratica->tipo,
            'data' => $pratica->data?->toDateString(),
            'mostra_nel_gantt' => $pratica->mostra_nel_gantt,
            'protocollo_comune' => $pratica->protocollo_comune,
            'protocollo_suap' => $pratica->protocollo_suap,
            'descrizione' => $pratica->descrizione,
        ];
    }
}

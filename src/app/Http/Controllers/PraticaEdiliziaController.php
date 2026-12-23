<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\PraticaEdilizia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
            // Dopo quanti giorni dal deposito la pratica è efficace: trenta per
            // una SCIA alternativa al permesso di costruire. Dieci anni come
            // tetto, che nessun termine raggiunge, per fermare i refusi.
            'giorni_efficacia' => ['nullable', 'integer', 'min:0', 'max:3650'],
            // Le richieste di integrazione. Il termine e l'integrazione non
            // possono venire prima della richiesta: sarebbero giorni di
            // sospensione negativi, cioè una pratica efficace prima del tempo.
            'interruzioni' => ['nullable', 'array', 'max:20'],
            'interruzioni.*.richiesta_il' => ['required', 'date', 'after_or_equal:data'],
            'interruzioni.*.termine_il' => ['nullable', 'date', 'after_or_equal:interruzioni.*.richiesta_il'],
            'interruzioni.*.integrata_il' => ['nullable', 'date', 'after_or_equal:interruzioni.*.richiesta_il'],
            'interruzioni.*.nota' => ['nullable', 'string', 'max:500'],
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

        if (array_key_exists('interruzioni', $dati)) {
            $dati['interruzioni'] = $this->interruzioni($dati['interruzioni'] ?? []);
        }

        return $dati;
    }

    /**
     * In ordine di richiesta, con i soli campi previsti, e al più una aperta.
     *
     * Una sola aperta perché è così che va: l'ufficio non chiede una seconda
     * integrazione mentre aspetta la prima, e due aperte renderebbero
     * ambiguo quale termine fa decadere la pratica.
     *
     * @param  array<int, array<string, mixed>>  $righe
     * @return list<array<string, ?string>>|null
     */
    private function interruzioni(array $righe): ?array
    {
        $pulite = array_map(fn (array $r) => [
            'richiesta_il' => substr((string) $r['richiesta_il'], 0, 10),
            'termine_il' => empty($r['termine_il']) ? null : substr((string) $r['termine_il'], 0, 10),
            'integrata_il' => empty($r['integrata_il']) ? null : substr((string) $r['integrata_il'], 0, 10),
            'nota' => trim((string) ($r['nota'] ?? '')) ?: null,
        ], $righe);

        usort($pulite, fn ($a, $b) => $a['richiesta_il'] <=> $b['richiesta_il']);

        if (count(array_filter($pulite, fn ($r) => $r['integrata_il'] === null)) > 1) {
            throw ValidationException::withMessages([
                'interruzioni' => 'Può restare aperta una sola richiesta di integrazione: segna la data in cui le altre sono state integrate.',
            ]);
        }

        return $pulite === [] ? null : $pulite;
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
            'giorni_efficacia' => $pratica->giorni_efficacia,
            'interruzioni' => $pratica->interruzioni ?? [],
            // Calcolati e non salvati: dipendono da oggi.
            ...$pratica->efficacia(),
            'mostra_nel_gantt' => $pratica->mostra_nel_gantt,
            'protocollo_comune' => $pratica->protocollo_comune,
            'protocollo_suap' => $pratica->protocollo_suap,
            'descrizione' => $pratica->descrizione,
        ];
    }
}

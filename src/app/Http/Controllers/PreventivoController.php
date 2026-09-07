<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Preventivo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * I preventivi a forfait di un cantiere.
 *
 * Un forfait è una cifra pattuita con un'impresa o un artigiano per un pacchetto
 * di lavori: da lì in poi le lavorazioni di quel pacchetto non hanno un prezzo
 * proprio, puntano qui.
 *
 * Fuori dai moduli come le pratiche e le note: l'accordo economico è del
 * cantiere. Le lavorazioni che vi si agganciano sono un uso di questo dato —
 * chi ha spento la pianificazione vede comunque quanto ha pattuito, e con chi.
 */
class PreventivoController extends Controller
{
    /**
     * L'elenco **e** il riepilogo, in una risposta sola.
     *
     * Perché insieme: il totale dei lavori non si ricava dall'elenco dei
     * preventivi — ci vogliono anche le lavorazioni fuori dai forfait, che
     * stanno nei diagrammi. Farlo calcolare al browser vorrebbe dire caricare
     * tutte le lavorazioni di tutti i diagrammi per mostrare tre righe.
     */
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json([
            'preventivi' => $this->elenco($cantiere),
            'riepilogo' => $cantiere->importiLavori(),
        ]);
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $preventivo = $cantiere->preventivi()->create($this->valida($request, $cantiere));

        return response()->json([
            'preventivo' => $this->mostra($preventivo),
            'riepilogo' => $cantiere->importiLavori(),
        ], 201);
    }

    public function update(Request $request, Cantiere $cantiere, Preventivo $preventivo): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->appartiene($preventivo, $cantiere);

        $preventivo->update($this->valida($request, $cantiere));

        return response()->json([
            'preventivo' => $this->mostra($preventivo->fresh()),
            'riepilogo' => $cantiere->importiLavori(),
        ]);
    }

    /**
     * Elimina il preventivo. Le lavorazioni collegate restano.
     *
     * La foreign key è `null on delete`: il lavoro è ancora da fare, sparisce
     * solo l'accordo su quanto costa. Quelle lavorazioni tornano a essere senza
     * importo — che è esattamente quello che sono diventate — e i riepiloghi le
     * contano fra quelle da valorizzare invece di ignorarle.
     */
    public function destroy(Request $request, Cantiere $cantiere, Preventivo $preventivo): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->appartiene($preventivo, $cantiere);

        $preventivo->delete();

        return response()->json([
            'eliminato' => true,
            'riepilogo' => $cantiere->importiLavori(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request, Cantiere $cantiere): array
    {
        $dati = $request->validate([
            'oggetto' => ['required', 'string', 'max:255'],
            // Zero no: un forfait a zero non è un accordo, è un campo lasciato
            // com'era. Se non si sa ancora quanto, il preventivo non c'è ancora.
            'importo' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'fornitore_type' => ['required', Rule::in(['impresa', 'artigiano'])],
            'fornitore_id' => ['required', 'integer'],
            'riferimento' => ['nullable', 'string', 'max:120'],
            'data' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $this->validaFornitore($dati, $cantiere);

        foreach (['oggetto', 'riferimento', 'note'] as $campo) {
            if (isset($dati[$campo])) {
                $dati[$campo] = trim($dati[$campo]) ?: null;
            }
        }

        return $dati;
    }

    /**
     * Il fornitore dev'essere già associato al cantiere, come per l'assegnatario
     * di una lavorazione: un preventivo di chi non ci lavora è quasi sempre una
     * riga sbagliata nel menu, non un'intenzione.
     */
    private function validaFornitore(array $dati, Cantiere $cantiere): void
    {
        $id = (int) $dati['fornitore_id'];

        $associato = $dati['fornitore_type'] === 'impresa'
            ? $cantiere->imprese()->whereKey($id)->exists()
            : $cantiere->artigiani()->whereKey($id)->exists();

        if (! $associato) {
            throw ValidationException::withMessages([
                'fornitore_id' => ['Questa impresa o artigiano non è associato al cantiere.'],
            ]);
        }
    }

    /**
     * Il cantiere si vede, e su questo cantiere si parla di soldi.
     *
     * Il secondo controllo non è una ridondanza dell'interfaccia che nasconde i
     * preventivi: senza, un client vecchio o costruito a mano continuerebbe a
     * scriverne su un cantiere dove qualcuno ha deciso di non gestirli, e le
     * cifre ricomparirebbero il giorno che si riaccende.
     */
    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless(
            $cantiere->usaGestioneEconomica(),
            403,
            'La gestione economica non è attiva su questo cantiere.'
        );
    }

    /**
     * Il preventivo dev'essere di questo cantiere: senza il controllo, l'id di
     * un preventivo altrui passato a una rotta a cui si ha accesso lo
     * modificherebbe.
     */
    private function appartiene(Preventivo $preventivo, Cantiere $cantiere): void
    {
        abort_unless($preventivo->cantiere_id === $cantiere->id, 404);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function elenco(Cantiere $cantiere): array
    {
        return $cantiere->preventivi()
            ->with('fornitore')
            ->withCount('lavorazioni')
            ->get()
            ->map(fn (Preventivo $p) => $this->mostra($p))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function mostra(Preventivo $preventivo): array
    {
        $preventivo->loadMissing('fornitore');

        return [
            'id' => $preventivo->id,
            'oggetto' => $preventivo->oggetto,
            // Il cast decimal restituisce una stringa: al browser serve un
            // numero, o le somme concatenerebbero invece di sommare.
            'importo' => (float) $preventivo->importo,
            'fornitore' => [
                'tipo' => $preventivo->fornitore_type,
                'id' => (int) $preventivo->fornitore_id,
                // Null quando l'anagrafica non c'è più: l'accordo resta, e chi
                // legge deve vedere che il nome manca.
                'nome' => $preventivo->nomeFornitore(),
            ],
            'riferimento' => $preventivo->riferimento,
            'data' => $preventivo->data?->toDateString(),
            'note' => $preventivo->note,
            // Quante lavorazioni ci si appoggiano: serve a dire cosa succede
            // eliminandolo, e a capire se un forfait è già stato dettagliato.
            'lavorazioni' => (int) ($preventivo->lavorazioni_count ?? $preventivo->lavorazioni()->count()),
        ];
    }
}

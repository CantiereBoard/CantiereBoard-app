<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\ContattoCantiere;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * I contatti utili di un cantiere.
 *
 * Li vede chi vede il cantiere e li modifica chi può scrivere, come le note e
 * le pratiche: sono un dato della commessa, non l'appunto di una persona. Fuori
 * dai moduli per la stessa ragione — il numero del custode serve a chi segue i
 * documenti come a chi segue il programma lavori.
 *
 * **Non sono pubblici.** La pagina a token espone lo stato documentale di un
 * cantiere a chi ha il link: una rubrica di nomi e numeri di telefono è un'altra
 * cosa, e non ci entra.
 */
class ContattoCantiereController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json($this->elenco($cantiere));
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $cantiere->contattiUtili()->create($this->valida($request, $cantiere));

        return response()->json($this->elenco($cantiere), 201);
    }

    public function update(Request $request, Cantiere $cantiere, ContattoCantiere $contatto): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->appartiene($contatto, $cantiere);

        $contatto->update($this->valida($request, $cantiere));

        return response()->json($this->elenco($cantiere));
    }

    public function destroy(Request $request, Cantiere $cantiere, ContattoCantiere $contatto): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->appartiene($contatto, $cantiere);

        $contatto->delete();

        return response()->json($this->elenco($cantiere));
    }

    // --- Helper ------------------------------------------------------------

    /**
     * L'elenco intero a ogni risposta: la sezione è corta, e rimandarla evita
     * che il browser debba ricomporre a mano l'ordine dopo ogni modifica.
     */
    private function elenco(Cantiere $cantiere): array
    {
        return $cantiere->contattiUtili()
            ->with('anagrafica.referenti', 'anagrafica.indirizziEmail')
            ->get()
            ->map(fn (ContattoCantiere $c) => $c->toArray())
            ->all();
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, Cantiere $cantiere): array
    {
        $dati = $request->validate([
            'anagrafica_type' => ['nullable', Rule::in(ContattoCantiere::TIPI)],
            'anagrafica_id' => ['nullable', 'integer', 'required_with:anagrafica_type'],
            'ruolo' => ['nullable', 'string', 'max:120'],
            'ragione_sociale' => ['nullable', 'string', 'max:255'],
            'nome' => ['nullable', 'string', 'max:120'],
            'cognome' => ['nullable', 'string', 'max:120'],
            'telefono' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:30'],
            'codice_fiscale' => ['nullable', 'string', 'max:30'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:120'],
            'nota' => ['nullable', 'string', 'max:2000'],
        ], [
            'anagrafica_type.in' => "Si può collegare solo un'impresa, un artigiano o un tecnico.",
            'email.email' => "L'indirizzo email non è scritto bene.",
            'pec.email' => 'La PEC non è scritta bene.',
        ]);

        // Un contatto collegato prende nome e recapiti dall'anagrafica: i campi
        // scritti a mano resterebbero lì a dire un'altra cosa, e fra i due
        // nessuno saprebbe quale vale.
        if (! empty($dati['anagrafica_type'])) {
            $this->assicuraAnagrafica($dati['anagrafica_type'], (int) $dati['anagrafica_id']);

            return [
                'anagrafica_type' => $dati['anagrafica_type'],
                'anagrafica_id' => (int) $dati['anagrafica_id'],
                'ruolo' => $dati['ruolo'] ?? null,
                'nota' => $dati['nota'] ?? null,
            ];
        }

        // Scritto a mano: serve almeno un modo di chiamarlo per nome, o
        // l'elenco si riempirebbe di righe senza intestazione.
        if (($dati['ragione_sociale'] ?? '') === '' && ($dati['nome'] ?? '') === '' && ($dati['cognome'] ?? '') === '') {
            throw ValidationException::withMessages([
                'nome' => ['Serve almeno la ragione sociale oppure il nome e il cognome.'],
            ]);
        }

        return [...$dati, 'anagrafica_type' => null, 'anagrafica_id' => null];
    }

    /**
     * L'anagrafica collegata deve esistere **ed essere di questa
     * organizzazione**: lo scope globale sul tenant lo garantisce da sé, perché
     * la query parte da uno dei tre modelli che lo portano.
     */
    private function assicuraAnagrafica(string $tipo, int $id): void
    {
        $classe = Relation::getMorphedModel($tipo);

        abort_unless($classe && $classe::query()->whereKey($id)->exists(), 422, 'Anagrafica inesistente.');
    }

    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    private function appartiene(ContattoCantiere $contatto, Cantiere $cantiere): void
    {
        abort_unless($contatto->cantiere_id === $cantiere->id, 404);
    }
}

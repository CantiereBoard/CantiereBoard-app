<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Mansione;
use App\Models\Impresa;
use App\Models\User;
use App\Services\ConversioneAnagrafica;
use App\Support\Nomi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class ImpresaController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Impresa::visibiliA($request->user())->orderBy('ragione_sociale');

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('ragione_sociale', 'like', "%{$search}%")
                    ->orWhere('partita_iva', 'like', "%{$search}%")
                    ->orWhere('codice_fiscale', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhereHas('indirizziEmail', fn ($c) => $c->where('email', 'like', "%{$search}%"))
                    ->orWhereHas('referenti', fn ($c) => $c->where('nome', 'like', "%{$search}%")->orWhere('telefono', 'like', "%{$search}%"));
            });
        }

        // Filtro per mansione: accetta più id, e vale come "almeno una di
        // queste" — cercando un idraulico non si vuole escludere chi fa anche
        // altro.
        $mansioni = array_filter((array) $request->query('mansioni', []));

        if ($mansioni !== []) {
            $query->whereHas('mansioni', fn ($q) => $q->whereIn('mansioni.id', $mansioni));
        }


        // Gli elenchi correnti mostrano solo ciò che è in uso. L'archivio si
        // guarda dalla sua sezione, non mescolato al lavoro di tutti i giorni.
        $query->when(! $request->boolean('archiviati'), fn ($q) => $q->attivi())
            ->when($request->boolean('archiviati'), fn ($q) => $q->archiviati());

        $imprese = $query->with(['mansioni:id,nome', 'indirizziEmail', 'referenti', 'organization:id,nome'])->get();

        // Proprietario e organizzazione: come nei cantieri, e per le stesse due
        // ragioni — dire di chi è una scheda condivisa, e dare al superadmin di
        // che studio è quando li vede tutti insieme.
        $proprietari = $this->proprietariDi('impresa_user', 'impresa_id', $imprese);

        return response()->json($imprese->map(fn (Impresa $i) => $i->toArray() + [
            'proprietario' => $proprietari[$i->id] ?? null,
            'organizzazione' => $i->organizzazioneInElenco(),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $this->validateData($request);
        $impresa = Impresa::create(Arr::except($dati, ['mansioni', 'indirizzi_email', 'referenti']));
        $impresa->sincronizzaContatti($dati);
        $impresa->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Impresa::CAPABILITIES,
        ]);

        $this->sincronizzaMansioni($request, $impresa);

        return response()->json($impresa->load(['mansioni:id,nome', 'indirizziEmail', 'referenti']), 201);
    }

    public function show(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->load(['documenti.documentType', 'cantieri', 'mansioni:id,nome', 'indirizziEmail', 'referenti', 'utenti' => fn ($q) => $q->orderBy('name')]);

        return response()->json($impresa);
    }

    public function update(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $dati = $this->validateData($request);
        $impresa->update(Arr::except($dati, ['mansioni', 'indirizzi_email', 'referenti']));
        $impresa->sincronizzaContatti($dati);
        $this->sincronizzaMansioni($request, $impresa);

        return response()->json($impresa->load(['mansioni:id,nome', 'indirizziEmail', 'referenti']));
    }

    public function attachUtente(Request $request, Impresa $impresa): JsonResponse
    {
        return $this->attachUtenteTo($impresa, $request);
    }

    public function updateUtente(Request $request, Impresa $impresa, User $user): JsonResponse
    {
        return $this->updateUtenteOf($impresa, $user, $request);
    }

    public function detachUtente(Request $request, Impresa $impresa, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($impresa, $user, $request);
    }

    /**
     * Mette da parte senza eliminare: la scheda resta apribile e i documenti
     * al loro posto, ma sparisce dagli elenchi correnti.
     */
    public function archivia(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->archivia();

        return response()->json(['archiviato_il' => $impresa->archiviato_il]);
    }

    public function ripristina(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->ripristina();

        return response()->json(['archiviato_il' => null]);
    }

    public function destroy(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        // Non eliminabile se associata ad almeno un cantiere.
        if ($impresa->cantieri()->exists()) {
            return response()->json([
                'message' => "Impossibile eliminare l'impresa: è associata a uno o più cantieri. Rimuovila prima dai cantieri.",
            ], 422);
        }

        // Eliminando l'impresa si eliminano anche tutti i suoi documenti (file + record).
        foreach ($impresa->documenti as $documento) {
            if ($documento->file_path) {
                Storage::disk('public')->delete($documento->file_path);
            }
            $documento->delete();
        }

        $impresa->delete();

        return response()->json(null, 204);
    }

    /**
     * Cosa succederebbe convertendo questa impresa in artigiano: i campi
     * proposti e quello che si perde per strada.
     *
     * Si chiede prima di convertire, perché la conversione si conferma da un
     * modulo che deve poter dire cosa comporta. Vedi `ConversioneAnagrafica`.
     */
    public function anteprimaConversione(Request $request, Impresa $impresa, ConversioneAnagrafica $conversione): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        [, $nome, $cognome] = Nomi::scomponi($impresa->ragione_sociale);

        return response()->json([
            'suggerimento' => [
                'nome' => $nome,
                'cognome' => $cognome,
                // La ditta resta quella: cambia chi la manda avanti, non il
                // nome con cui fattura.
                'ragione_sociale' => $impresa->ragione_sociale,
            ],
            'avvertenze' => $conversione->avvertenze($impresa, 'artigiano'),
        ]);
    }

    /**
     * Da impresa ad artigiano: l'impresa che resta senza dipendenti, o che era
     * stata inserita nel posto sbagliato.
     */
    public function convertiInArtigiano(Request $request, Impresa $impresa, ConversioneAnagrafica $conversione): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $dati = $request->validate([
            // Nome e cognome non si indovinano da una ragione sociale: li
            // conferma chi converte, con la proposta dell'anteprima davanti.
            'nome' => ['nullable', 'string', 'max:255'],
            'cognome' => ['required', 'string', 'max:255'],
            'ragione_sociale' => ['nullable', 'string', 'max:255'],
        ]);

        $artigiano = $conversione->aArtigiano($impresa, $dati);

        return response()->json($artigiano->load(['mansioni:id,nome', 'indirizziEmail', 'referenti']));
    }

    protected function ensureVisible(Impresa $impresa, Request $request): void
    {
        abort_unless($impresa->isVisibleTo($request->user()), 403, 'Impresa non accessibile.');
    }

    /**
     * Allinea le mansioni assegnate.
     *
     * Il campo è facoltativo: se non arriva, le mansioni restano come sono —
     * un aggiornamento parziale non deve svuotarle per omissione.
     */
    protected function sincronizzaMansioni(Request $request, $entita): void
    {
        if (! $request->has('mansioni')) {
            return;
        }

        $ids = Mansione::whereIn('id', (array) $request->input('mansioni', []))->pluck('id');

        $entita->mansioni()->sync($ids);
    }

    protected function validateData(Request $request): array
    {
        return $request->validate([
            'ragione_sociale' => ['required', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:20'],
            'codice_fiscale' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'note' => ['nullable', 'string'],
            // Email e referenti sono elenchi, con tabelle loro: vedi HaContatti.
            ...Impresa::regoleContatti(),
            // Le mansioni non passano da qui: hanno una tabella pivot propria
            // e vengono allineate dopo il salvataggio.
            'mansioni' => ['sometimes', 'array'],
            'mansioni.*' => ['integer'],
        ]);
    }
}

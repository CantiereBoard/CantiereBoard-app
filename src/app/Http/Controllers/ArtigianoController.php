<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Mansione;
use App\Models\Artigiano;
use App\Models\User;
use App\Services\ConversioneAnagrafica;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

class ArtigianoController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Artigiano::visibiliA($request->user())->orderBy('cognome')->orderBy('nome');

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('cognome', 'like', "%{$search}%")
                    ->orWhere('nome', 'like', "%{$search}%")
                    ->orWhere('ragione_sociale', 'like', "%{$search}%")
                    ->orWhere('partita_iva', 'like', "%{$search}%")
                    ->orWhere('codice_fiscale', 'like', "%{$search}%")
                    // Il mestiere sta nelle mansioni: «elettricista» trova
                    // l'artigiano anche se il nome non lo si ricorda.
                    ->orWhereHas('mansioni', fn ($m) => $m->where('nome', 'like', "%{$search}%"))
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

        $artigiani = $query->with(['mansioni:id,nome', 'indirizziEmail', 'referenti', 'organization:id,nome'])->get();

        // Come per le imprese: di chi è la scheda, e di che studio.
        $proprietari = $this->proprietariDi('artigiano_user', 'artigiano_id', $artigiani);

        return response()->json($artigiani->map(fn (Artigiano $a) => $a->toArray() + [
            'proprietario' => $proprietari[$a->id] ?? null,
            'organizzazione' => $a->organizzazioneInElenco(),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $this->validateData($request);
        $artigiano = Artigiano::create(Arr::except($dati, ['mansioni', 'indirizzi_email', 'referenti']));
        $artigiano->sincronizzaContatti($dati);
        $artigiano->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Artigiano::CAPABILITIES,
        ]);

        $this->sincronizzaMansioni($request, $artigiano);

        return response()->json($artigiano->load(['mansioni:id,nome', 'indirizziEmail', 'referenti']), 201);
    }

    public function show(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $artigiano->load(['documenti.documentType', 'cantieri', 'mansioni:id,nome', 'indirizziEmail', 'referenti', 'utenti' => fn ($q) => $q->orderBy('name')]);

        return response()->json($artigiano);
    }

    public function update(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $dati = $this->validateData($request);
        $artigiano->update(Arr::except($dati, ['mansioni', 'indirizzi_email', 'referenti']));
        $artigiano->sincronizzaContatti($dati);
        $this->sincronizzaMansioni($request, $artigiano);

        return response()->json($artigiano->load(['mansioni:id,nome', 'indirizziEmail', 'referenti']));
    }

    public function attachUtente(Request $request, Artigiano $artigiano): JsonResponse
    {
        return $this->attachUtenteTo($artigiano, $request);
    }

    public function updateUtente(Request $request, Artigiano $artigiano, User $user): JsonResponse
    {
        return $this->updateUtenteOf($artigiano, $user, $request);
    }

    public function detachUtente(Request $request, Artigiano $artigiano, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($artigiano, $user, $request);
    }

    /**
     * Mette da parte senza eliminare: la scheda resta apribile e i documenti
     * al loro posto, ma sparisce dagli elenchi correnti.
     */
    public function archivia(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $artigiano->archivia();

        return response()->json(['archiviato_il' => $artigiano->archiviato_il]);
    }

    public function ripristina(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $artigiano->ripristina();

        return response()->json(['archiviato_il' => null]);
    }

    public function destroy(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        // Non eliminabile se associato ad almeno un cantiere.
        if ($artigiano->cantieri()->exists()) {
            return response()->json([
                'message' => "Impossibile eliminare l'artigiano: è associato a uno o più cantieri. Rimuovilo prima dai cantieri.",
            ], 422);
        }

        // Eliminando l'artigiano si eliminano anche tutti i suoi documenti (file + record).
        foreach ($artigiano->documenti as $documento) {
            if ($documento->file_path) {
                Storage::disk('public')->delete($documento->file_path);
            }
            $documento->delete();
        }

        $artigiano->delete();

        return response()->json(null, 204);
    }

    /** Cosa succederebbe convertendo questo artigiano in impresa. */
    public function anteprimaConversione(Request $request, Artigiano $artigiano, ConversioneAnagrafica $conversione): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        return response()->json([
            // Nome e cognome diventano una ragione sociale nell'ordine in cui
            // si legge un'insegna: «Mario Rossi», non «Rossi Mario».
            // La sua ditta individuale se ce l'ha: diventando impresa è già
            // quello il nome giusto. Altrimenti il nominativo, nell'ordine in
            // cui si legge un'insegna: «Mario Rossi», non «Rossi Mario».
            'suggerimento' => [
                'ragione_sociale' => $artigiano->ragione_sociale ?: trim("{$artigiano->nome} {$artigiano->cognome}"),
            ],
            'avvertenze' => $conversione->avvertenze($artigiano, 'impresa'),
        ]);
    }

    /** Da artigiano a impresa: l'artigiano che ha assunto qualcuno. */
    public function convertiInImpresa(Request $request, Artigiano $artigiano, ConversioneAnagrafica $conversione): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $dati = $request->validate([
            'ragione_sociale' => ['required', 'string', 'max:255'],
        ]);

        $impresa = $conversione->aImpresa($artigiano, $dati);

        return response()->json($impresa->load(['mansioni:id,nome', 'indirizziEmail', 'referenti']));
    }

    protected function ensureVisible(Artigiano $artigiano, Request $request): void
    {
        abort_unless($artigiano->isVisibleTo($request->user()), 403, 'Artigiano non accessibile.');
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
            'nome' => ['required', 'string', 'max:255'],
            'cognome' => ['required', 'string', 'max:255'],
            'ragione_sociale' => ['nullable', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:20'],
            'codice_fiscale' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'note' => ['nullable', 'string'],
            // Email e referenti sono elenchi, con tabelle loro: vedi HaContatti.
            ...Artigiano::regoleContatti(),
            // Le mansioni non passano da qui: hanno una tabella pivot propria
            // e vengono allineate dopo il salvataggio.
            'mansioni' => ['sometimes', 'array'],
            'mansioni.*' => ['integer'],
        ]);
    }
}

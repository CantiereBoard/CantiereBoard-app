<?php

namespace App\Http\Controllers;

use App\Models\Tecnico;
use App\Services\TimbroTecnico;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'anagrafica dei tecnici.
 *
 * Somiglia a quella degli artigiani, con due differenze che vengono da cosa
 * sono i tecnici:
 *
 * - **si riempie da sola** con le persone dello studio, cioè con gli utenti del
 *   gestionale (vedi `Tecnico::perUtente()`). Qui dentro si aggiungono a mano
 *   gli esterni: il geologo, lo strutturista, il collaudatore;
 * - **non si condivide uno per uno**: li vede tutta l'organizzazione. Vedi il
 *   perché su `Tecnico`.
 */
class TecnicoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Tecnico::visibiliA($request->user())->orderBy('cognome')->orderBy('nome');

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('cognome', 'like', "%{$search}%")
                    ->orWhere('nome', 'like', "%{$search}%")
                    ->orWhere('titolo', 'like', "%{$search}%")
                    ->orWhere('ruolo', 'like', "%{$search}%")
                    ->orWhere('studio', 'like', "%{$search}%")
                    ->orWhere('albo', 'like', "%{$search}%")
                    ->orWhere('partita_iva', 'like', "%{$search}%")
                    ->orWhere('codice_fiscale', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhereHas('indirizziEmail', fn ($c) => $c->where('email', 'like', "%{$search}%"))
                    ->orWhereHas('referenti', fn ($c) => $c->where('nome', 'like', "%{$search}%")->orWhere('telefono', 'like', "%{$search}%"));
            });
        }

        // Interni ed esterni sono due elenchi diversi nella testa di chi cerca:
        // «chi di noi segue questo?» e «chi è il geologo che avevamo usato?».
        if ($request->has('interni')) {
            $query->when(
                $request->boolean('interni'),
                fn ($q) => $q->whereNotNull('user_id'),
                fn ($q) => $q->whereNull('user_id')
            );
        }

        // Gli elenchi correnti mostrano solo ciò che è in uso. L'archivio si
        // guarda dalla sua sezione, non mescolato al lavoro di tutti i giorni.
        $query->when(! $request->boolean('archiviati'), fn ($q) => $q->attivi())
            ->when($request->boolean('archiviati'), fn ($q) => $q->archiviati());

        $tecnici = $query
            ->with([
                'utente:id,name,email',
                'indirizziEmail',
                'referenti',
                // I cantieri con le colonne delle tre figure: servono a dire che
                // incarico ha su ognuno, che non è detto sia quello abituale.
                'cantieri' => fn ($q) => $q->attivi()->orderBy('nome'),
                'organization:id,nome',
            ])
            ->get();

        return response()->json($tecnici->map(fn (Tecnico $t) => $t->toArray() + [
            'incarichi' => $t->incarichi(),
            // Per il filtro del superadmin. Un proprietario qui non c'è, ed è
            // voluto: `tecnico_user` è stata tolta perché i tecnici li vede
            // tutta l'organizzazione (vedi la migrazione del 14/09).
            'organizzazione' => $t->organizzazioneInElenco(),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $this->validateData($request);
        $tecnico = Tecnico::create(Arr::except($dati, ['indirizzi_email', 'referenti']));
        $tecnico->sincronizzaContatti($dati);

        return response()->json($tecnico->load(['utente:id,name,email', 'indirizziEmail', 'referenti']), 201);
    }

    public function update(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $dati = $this->validateData($request, $tecnico);
        $tecnico->update(Arr::except($dati, ['indirizzi_email', 'referenti']));
        $tecnico->sincronizzaContatti($dati);

        return response()->json($tecnico->load(['utente:id,name,email', 'indirizziEmail', 'referenti']));
    }

    /**
     * Mette da parte senza eliminare: la scheda resta apribile e le
     * lavorazioni che porta il suo nome restano al loro posto.
     */
    public function archivia(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $tecnico->archivia();

        return response()->json(['archiviato_il' => $tecnico->archiviato_il]);
    }

    public function ripristina(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $tecnico->ripristina();

        return response()->json(['archiviato_il' => null]);
    }

    // --- Timbro e firma -----------------------------------------------------
    //
    // Un PNG solo, che il PSC stampa nelle firme dove il tecnico è CSP o CSE:
    // vedi TimbroTecnico. Lo cambia chi può cambiare la scheda.

    public function caricaTimbro(Request $request, Tecnico $tecnico, TimbroTecnico $timbri): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $request->validate([
            'immagine' => ['required', 'file', 'mimes:png', 'max:5120', 'dimensions:max_width=4000,max_height=4000'],
        ], [
            'immagine.required' => "Scegli l'immagine con timbro e firma.",
            'immagine.mimes' => 'Carica un PNG: timbro e firma in un\'unica immagine, meglio se con lo sfondo trasparente.',
            'immagine.max' => "L'immagine è troppo grande: al massimo 5 MB.",
            'immagine.dimensions' => "L'immagine è troppo grande: al massimo 4000 pixel per lato.",
        ]);

        $timbri->salva($tecnico, $request->file('immagine'));

        return response()->json(['timbro_versione' => $tecnico->timbro_versione]);
    }

    public function timbro(Request $request, Tecnico $tecnico): Response
    {
        $this->ensureVisible($tecnico, $request);
        abort_unless($tecnico->timbro_path && Storage::disk('public')->exists($tecnico->timbro_path), 404);

        return Storage::disk('public')->response($tecnico->timbro_path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function togliTimbro(Request $request, Tecnico $tecnico, TimbroTecnico $timbri): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);
        $timbri->togli($tecnico);

        return response()->json(['timbro_versione' => null]);
    }

    protected function ensureVisible(Tecnico $tecnico, Request $request): void
    {
        abort_unless($tecnico->isVisibleTo($request->user()), 403, 'Tecnico non accessibile.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateData(Request $request, ?Tecnico $tecnico = null): array
    {
        $dati = $request->validate([
            'titolo' => ['nullable', 'string', 'max:20'],
            'nome' => ['nullable', 'string', 'max:255'],
            'cognome' => ['required', 'string', 'max:255'],
            'ruolo' => ['nullable', 'string', 'max:255'],
            'studio' => ['nullable', 'string', 'max:255'],
            'albo' => ['nullable', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:20'],
            'codice_fiscale' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'note' => ['nullable', 'string'],
            // Email e referenti sono elenchi, con tabelle loro: vedi HaContatti.
            ...Tecnico::regoleContatti(),
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Il legame con l'accesso al gestionale. Di norma lo mette il
            // programma (vedi `Tecnico::perUtente()`) e da qui non passa mai;
            // resta accettato perché serve il giorno che un esterno diventa un
            // collega. Dev'essere della stessa organizzazione — lo scope
            // globale non copre una chiave scritta a mano — e non può essere
            // già di un altro tecnico.
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('organization_id', $request->user()->organization_id),
                Rule::unique('tecnici', 'user_id')
                    ->where('organization_id', $request->user()->organization_id)
                    ->ignore($tecnico?->getKey()),
            ],
        ], [
            'user_id.unique' => 'Questo utente è già in anagrafica come tecnico.',
        ]);

        // Il cognome basta: di certi professionisti si conosce solo quello, e
        // pretendere il nome vorrebbe dire farselo inventare. In colonna però
        // ci va una stringa, non un nulla.
        if (array_key_exists('nome', $dati) && $dati['nome'] === null) {
            $dati['nome'] = '';
        }

        return $dati;
    }
}

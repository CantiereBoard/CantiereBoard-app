<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use App\Models\Tecnico;
use App\Models\User;
use App\Notifiche\Messaggio;
use App\Services\DocumentChecklistService;
use App\Services\EliminazioneCantiere;
use App\Services\MiniaturaCantiere;
use App\Support\Moduli;
use App\Support\Piani;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CantiereController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Cantiere::visibiliA($request->user())
            ->withCount(['imprese', 'artigiani'])
            // Le tre figure escono in ogni riga (vedi gli accessor su
            // Cantiere): senza il caricamento anticipato sarebbero tre query
            // per cantiere, e le pagine che elencano i cantieri sono parecchie.
            ->with(['direttoreLavori.indirizziEmail', 'csp.indirizziEmail', 'cse.indirizziEmail', 'rup.indirizziEmail', 'organization:id,nome'])
            ->orderBy('nome');

        // Gli elenchi correnti mostrano solo ciò che è in uso: l'archivio si
        // guarda dalla sua sezione, non mescolato al lavoro di tutti i giorni.
        $query->when(! $request->boolean('archiviati'), fn ($q) => $q->attivi())
            ->when($request->boolean('archiviati'), fn ($q) => $q->archiviati());

        // Ricerca su ciò con cui un cantiere viene davvero nominato a voce:
        // il nome, il codice, il comune, il committente.
        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('nome', 'like', "%{$search}%")
                    ->orWhere('codice', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhere('indirizzo', 'like', "%{$search}%")
                    ->orWhere('committente', 'like', "%{$search}%");
            });
        }

        if ($stato = $request->query('stato')) {
            $query->where('stato', $stato);
        }

        // Solo i cantieri su cui quel modulo è in uso: serve alla pagina di un
        // modulo, che non deve elencare cantieri su cui poi darebbe 403.
        // `moduli` nullo vale «tutti», quindi entra sempre.
        if ($modulo = $request->query('modulo')) {
            $query->where(fn ($q) => $q
                ->whereNull('moduli')
                ->orWhereJsonContains('moduli', $modulo));
        }

        $cantieri = $query->get();

        // Il proprietario di ogni cantiere, per dire nell'elenco quali sono di
        // qualcun altro: a chi li vede perché gli sono stati condivisi — o
        // perché amministra — non devono sembrare suoi.
        $proprietari = $this->proprietariDi('cantiere_user', 'cantiere_id', $cantieri);

        // I cantieri di un altro studio, per chi ci lavora da ospite: con il
        // nome dello studio, perché nell'elenco non sembrino del proprio.
        $utente = $request->user();
        $altri = $cantieri->filter(fn (Cantiere $c) => $c->ospite($utente))->pluck('organization_id')->unique()->all();
        $studi = $altri === [] ? [] : \App\Models\Organization::whereIn('id', $altri)->pluck('nome', 'id')->all();

        return response()->json($cantieri->map(fn (Cantiere $c) => $c->toArray() + [
            'proprietario' => $proprietari[$c->id] ?? null,
            'studio_ospite' => $studi[$c->organization_id] ?? null,
            // Serve al solo superadmin, che vede in una pagina i cantieri di
            // tutti gli studi: senza, non avrebbe modo di separarli.
            'organizzazione' => $c->organizzazioneInElenco(),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        // Dopo la validazione: chi ha sbagliato un campo lo scopre prima di
        // sapere che il piano è pieno, e corregge una cosa alla volta.
        Piani::assicuraPosto($request->user()->organization, Piani::CANTIERI);

        $cantiere = Cantiere::create($data);
        // Il creatore è il proprietario, con tutte le capacità.
        $cantiere->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Cantiere::CAPABILITIES,
        ]);

        return response()->json($cantiere, 201);
    }

    public function show(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->load([
            'direttoreLavori.indirizziEmail',
            'csp.indirizziEmail',
            'cse.indirizziEmail',
            'rup.indirizziEmail',
            // Con i contatti: da qui il verbale sa a chi scrivere, e chiede a
            // quali indirizzi di un'impresa mandare quando ne ha più d'uno.
            'imprese' => fn ($q) => $q->orderBy('ragione_sociale')->with(['indirizziEmail', 'referenti']),
            'artigiani' => fn ($q) => $q->orderBy('cognome')->with(['indirizziEmail', 'referenti']),
            'tecnici' => fn ($q) => $q->orderBy('cognome')->with(['indirizziEmail', 'referenti']),
            'utenti' => fn ($q) => $q->orderBy('name'),
            // Le imprese che il programma prevede e non sono ancora scelte:
            // la pianificazione ne propone i nomi mentre si scrive, perché la
            // stessa impresa scritta con una lettera diversa avrebbe un altro
            // colore.
            'impreseDaDefinire:id,cantiere_id,nome,colore',
            // I contatti utili viaggiano con il cantiere e non solo sulla loro
            // rotta: il verbale li pesca dalla rubrica dei destinatari, e
            // chiederli a parte vorrebbe dire una seconda chiamata per una
            // sezione che sta nella stessa pagina.
            'contattiUtili.anagrafica.indirizziEmail',
            'contattiUtili.anagrafica.referenti',
        ]);

        // I permessi viaggiano con il cantiere: senza, l'interfaccia dovrebbe
        // ricalcolare da sé chi è proprietario e chi amministra, e le due
        // risposte finirebbero prima o poi per divergere.
        // Le note interne dello studio sulle anagrafiche non viaggiano verso
        // chi guarda da ospite: vedi SchedaAnagraficaController.
        if ($cantiere->ospite($request->user())) {
            foreach (['imprese', 'artigiani', 'tecnici'] as $relazione) {
                $cantiere->{$relazione}->each->makeHidden('note');
            }
            foreach (['direttoreLavori', 'csp', 'cse', 'rup'] as $figura) {
                $cantiere->{$figura}?->makeHidden('note');
            }
        }

        // array_replace e non `+`: `utenti` c'è già, ed è da sostituire.
        return response()->json(array_replace($cantiere->toArray(), [
            // Quali moduli si usano su questo cantiere, incrociati con quelli
            // che l'utente ha: le linguette non devono comparire né per un
            // modulo spento sul cantiere né per uno che lui non ha.
            'moduli_usati' => array_values(array_intersect(
                $cantiere->moduliUsati(),
                $request->user()->moduliAttivi()
            )),
            // Chi guarda è il CSP o il CSE? Solo a loro la testata della pagina
            // conta i documenti scaduti e in scadenza: sono il loro lavoro, e
            // al direttore lavori quei numeri rossi direbbero solo di non
            // guardarli. La regola è la stessa delle dashboard.
            'coordinato' => $cantiere->coordinatoDa($request->user()),
            // E se è il direttore lavori: la pagina «Sono in cantiere» apre
            // il lato giusto da sola, invece di chiederlo ogni volta.
            'diretto' => $cantiere->direttoDa($request->user()),
            // Cosa proporre a chi riceve il cantiere, per chi ricopre una
            // figura: al coordinatore la sicurezza, al direttore lavori la
            // pianificazione. Gli altri ricevono tutte e due le aree.
            'capacita_suggerite' => $this->capacitaSuggerite($cantiere),
            // Con chi si presenta sui documenti, già risolto: l'interfaccia
            // mostra nome e logo che usciranno davvero, invece di indovinare
            // chi è il proprietario e come si chiama.
            'intestazione' => $this->anteprimaIntestazione($cantiere),
            // I membri di un altro studio portano il nome del loro: chi guarda
            // deve capire che non sono colleghi (docs/ospiti.md).
            'utenti' => $this->membriConStudio($cantiere),
            // Chi guarda da ospite vede di chi è il cantiere.
            'studio' => $cantiere->ospite($request->user()) ? $cantiere->organization?->nome : null,
            'permessi' => [
                'ospite' => $cantiere->ospite($request->user()),
                // Cambiare i permessi, passare la proprietà: il proprietario e
                // chi amministra lo studio titolare. Non chi amministra il
                // proprio studio e qui è ospite.
                'gestire' => $cantiere->isOwner($request->user()) || $cantiere->amministrataDa($request->user()),
                'condividere' => $cantiere->userCan($request->user(), 'condividi'),
                'eliminare' => $this->puoEliminare($cantiere, $request->user()),
                'configurare' => $this->puoEliminare($cantiere, $request->user()),
                'proprietario' => $cantiere->isOwner($request->user()),
                // Le due aree che la condivisione concede una per una: senza,
                // l'interfaccia mostrerebbe pulsanti che il server rifiuta.
                'pianificazione' => $cantiere->puoModificare($request->user(), Cantiere::PIANIFICAZIONE),
                'sicurezza' => $cantiere->puoModificare($request->user(), Cantiere::SICUREZZA),
            ],
        ]));
    }

    /** @return list<array<string, mixed>> */
    private function membriConStudio(Cantiere $cantiere): array
    {
        $esterni = $cantiere->utenti
            ->filter(fn (User $u) => (int) $u->organization_id !== (int) $cantiere->organization_id)
            ->pluck('organization_id')->unique()->all();
        $nomi = $esterni === [] ? [] : \App\Models\Organization::whereIn('id', $esterni)->pluck('nome', 'id')->all();

        return $cantiere->utenti->map(fn (User $u) => $u->toArray() + [
            'studio' => $nomi[$u->organization_id] ?? null,
        ])->values()->all();
    }

    /**
     * @return array<int, list<string>> id utente => capacità da proporre
     */
    private function capacitaSuggerite(Cantiere $cantiere): array
    {
        $figure = array_filter([
            $cantiere->csp?->user_id,
            $cantiere->cse?->user_id,
            $cantiere->direttoreLavori?->user_id,
            $cantiere->rup?->user_id,
        ]);

        $suggerite = [];

        foreach (User::query()->whereIn('id', array_unique($figure))->get() as $utente) {
            $suggerite[$utente->id] = $cantiere->capacitaSuggerite($utente);
        }

        return $suggerite;
    }

    /**
     * La foto del cantiere, per chi può vedere il cantiere.
     *
     * Può restare in cache: l'interfaccia la chiede con la versione
     * nell'indirizzo, e una foto nuova ha un indirizzo nuovo. Privata, perché
     * dietro c'è un controllo di accesso e una cache condivisa non lo sa.
     */
    public function foto(Request $request, Cantiere $cantiere): StreamedResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless($cantiere->foto_path && Storage::disk('public')->exists($cantiere->foto_path), 404);

        return Storage::disk('public')->response($cantiere->foto_path, 'foto-cantiere.jpg', [
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    /** Carica o sostituisce la foto: la vecchia se ne va dal disco. */
    public function caricaFoto(Request $request, Cantiere $cantiere, MiniaturaCantiere $miniature): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $request->validate([
            // Uno scatto da telefono: 10 MB lo coprono. Quello che si salva è
            // comunque una miniatura di pochi kilobyte.
            'foto' => ['required', 'image', 'max:10240'],
        ], [
            // Queste le legge chi ha appena scelto un file dal telefono: il
            // messaggio di serie direbbe «The foto field must be an image».
            'foto.required' => 'Scegli una foto da caricare.',
            'foto.image' => 'Il file scelto non è un\'immagine: carica una foto JPEG, PNG o WebP.',
            'foto.max' => 'La foto è troppo grande: al massimo 10 MB.',
        ]);

        $vecchia = $cantiere->foto_path;

        $cantiere->foto_path = $miniature->crea($request->file('foto'));
        $cantiere->save();

        if ($vecchia) {
            Storage::disk('public')->delete($vecchia);
        }

        return response()->json(['foto_versione' => $cantiere->foto_versione]);
    }

    public function eliminaFoto(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        if ($cantiere->foto_path) {
            Storage::disk('public')->delete($cantiere->foto_path);
            $cantiere->foto_path = null;
            $cantiere->save();
        }

        return response()->json(['foto_versione' => null]);
    }

    public function update(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $this->validateData($request, $cantiere);

        $rupPrima = $cantiere->rup_tecnico_id;

        $cantiere->update($data);

        // Un cantiere che smette di essere pubblico perde il RUP, e con lui
        // l'associazione nata solo da quella figura: resterebbe fra chi ci
        // lavora con l'incarico «RUP», e il PSC lo stamperebbe come tale su un
        // lavoro privato. Le altre figure restano associate quando cambiano —
        // ci hanno lavorato — ma il RUP di un appalto che non c'è non è
        // nessuno. Solo se l'incarico è ancora quello messo in automatico e la
        // persona non ricopre un'altra figura: chi l'ha riscritto l'ha voluto.
        if ($rupPrima && ! $cantiere->lavoro_pubblico && $cantiere->wasChanged('rup_tecnico_id')) {
            $altraFigura = collect(array_keys(Cantiere::FIGURE))
                ->contains(fn ($relazione) => (int) $cantiere->getAttribute(Cantiere::colonnaFigura($relazione)) === (int) $rupPrima);

            if (! $altraFigura) {
                $cantiere->tecnici()->wherePivot('descrizione', 'RUP')->detach($rupPrima);
            }
        }

        return response()->json($cantiere);
    }

    /**
     * Elimina il cantiere.
     *
     * Non basta avervi accesso: serve esserne **proprietario**, oppure
     * amministrare l'organizzazione. Un cantiere condiviso in lettura o in
     * scrittura resta di chi l'ha creato, e con lui se ne andrebbero i verbali
     * e l'intera pianificazione anche per tutti gli altri.
     */
    /**
     * Archivia il cantiere.
     *
     * Stessa regola dell'eliminazione — proprietario o amministratore — perché
     * sparisce dagli elenchi di tutti quelli con cui è condiviso. La differenza
     * è che qui non si perde niente: si riapre dall'archivio e torna com'era.
     */
    public function archivia(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless(
            $this->puoEliminare($cantiere, $request->user()),
            403,
            'Solo il proprietario del cantiere può archiviarlo.'
        );

        $cantiere->archivia();

        return response()->json(['archiviato_il' => $cantiere->archiviato_il]);
    }

    public function ripristina(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless(
            $this->puoEliminare($cantiere, $request->user()),
            403,
            'Solo il proprietario del cantiere può ripristinarlo.'
        );

        $cantiere->ripristina();

        return response()->json(['archiviato_il' => null]);
    }

    public function destroy(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless(
            $this->puoEliminare($cantiere, $request->user()),
            403,
            'Solo il proprietario del cantiere può eliminarlo.'
        );

        // Il seguito sta tutto in un servizio, e non e' pignoleria: le righe
        // figlie se ne vanno da sole con le foreign key, i file sul disco no, e
        // l'elenco di cosa cancellare cresce a ogni modulo che carica
        // qualcosa. Tenerlo in un posto solo e' l'unico modo perche' qualcuno
        // si ricordi di aggiornarlo.
        app(EliminazioneCantiere::class)->elimina($cantiere);

        return response()->json(null, 204);
    }

    /**
     * Sceglie quali moduli si usano su questo cantiere.
     *
     * Riservato al proprietario (e a chi amministra) perché cambia cosa vedono
     * tutti quelli con cui il cantiere è condiviso. Non è un permesso: i dati
     * restano, semplicemente quella parte non si usa qui.
     *
     * L'elenco è limitato ai moduli che chi sta scegliendo ha effettivamente:
     * nessuno può accendere su un cantiere qualcosa che lui stesso non vede.
     */
    public function moduli(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless(
            $this->puoEliminare($cantiere, $request->user()),
            403,
            'Solo il proprietario del cantiere può scegliere cosa ci si usa.'
        );

        $disponibili = array_values(array_intersect(
            array_keys(Moduli::assegnabili()),
            $request->user()->moduliAttivi()
        ));

        $data = $request->validate([
            'moduli' => ['present', 'array'],
            'moduli.*' => ['string', Rule::in($disponibili)],
            // La gestione economica sta qui e non fra i dati del cantiere:
            // è una decisione della stessa famiglia — cosa si usa su questo
            // cantiere — e la prende la stessa persona, il proprietario.
            'gestione_economica' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('gestione_economica', $data)) {
            $cantiere->gestione_economica = $data['gestione_economica'];
        }

        // I moduli che l'utente non ha restano come stanno: non deve poterli
        // spegnere per gli altri senza nemmeno vederli.
        $altrui = array_diff($cantiere->moduliUsati(), $disponibili);

        $cantiere->moduli = array_values(array_unique([...$data['moduli'], ...$altrui]));
        $cantiere->save();

        return response()->json([
            'moduli_usati' => array_values(array_intersect(
                $cantiere->moduliUsati(),
                $request->user()->moduliAttivi()
            )),
            'gestione_economica' => $cantiere->usaGestioneEconomica(),
        ]);
    }

    /**
     * Dice se il cantiere è dello studio o personale del proprietario: da qui
     * dipende chi compare in testa a cronoprogramma, mail e scheda esportata.
     *
     * Lo decide chi decide i moduli — il proprietario, o chi amministra —
     * perché cambia quello che ricevono committente e imprese da chiunque
     * mandi il documento.
     */
    public function intestazione(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless(
            $this->puoEliminare($cantiere, $request->user()),
            403,
            'Solo il proprietario del cantiere può scegliere con che intestazione si presenta.'
        );

        $data = $request->validate([
            'personale' => ['required', 'boolean'],
        ]);

        $cantiere->intestazione_personale = $data['personale'];
        $cantiere->save();

        return response()->json([
            'intestazione_personale' => $cantiere->intestazione_personale,
            'intestazione' => $this->anteprimaIntestazione($cantiere),
        ]);
    }

    /** Nome, sottotitolo e logo che usciranno sui documenti del cantiere. */
    private function anteprimaIntestazione(Cantiere $cantiere): array
    {
        $intestazione = $cantiere->intestazione();

        return [
            'personale' => $intestazione->personale,
            'nome' => $intestazione->nome,
            'sottotitolo' => $intestazione->sottotitolo,
            'logo' => $intestazione->logoDataUri(),
            // Di chi è, quando è personale: il proprietario, che chi guarda
            // può non essere.
            'proprietario' => $cantiere->proprietario()?->name,
        ];
    }

    public function checklist(Request $request, Cantiere $cantiere, DocumentChecklistService $service): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);
        $this->ensureModulo($cantiere, 'sicurezza');

        return response()->json($service->perCantiere($cantiere));
    }

    public function attachImpresa(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'impresa_id' => ['required', Rule::exists('imprese', 'id')->where('organization_id', $cantiere->organization_id)],
            'ruolo' => ['nullable', 'in:affidataria,esecutrice,subappaltatrice,altro'],
            'descrizione' => ['nullable', 'string', 'max:50'],
            // Il colore con cui compariranno le sue lavorazioni nel Gantt di
            // QUESTO cantiere. Senza, vale quello dell'anagrafica.
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $cantiere->imprese()->syncWithoutDetaching([
            $data['impresa_id'] => [
                'ruolo' => $data['ruolo'] ?? 'esecutrice',
                'descrizione' => $data['descrizione'] ?? null,
                'colore' => $data['colore'] ?? null,
            ],
        ]);

        return response()->json(['message' => 'Impresa associata al cantiere.']);
    }

    public function updateImpresa(Request $request, Cantiere $cantiere, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'descrizione' => ['nullable', 'string', 'max:50'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Spenta, l'impresa resta sul cantiere ma le sue scadenze non
            // suonano più: vedi `DocumentChecklistService`.
            'attivo' => ['nullable', 'boolean'],
        ]);

        // Aggiornamento parziale: si tocca solo ciò che è arrivato, così
        // cambiare il colore non cancella la descrizione e viceversa.
        $cantiere->imprese()->updateExistingPivot(
            $impresa->id,
            Arr::only($data, array_keys($request->only(['descrizione', 'colore', 'attivo'])))
        );

        return response()->json(['message' => 'Associazione aggiornata.']);
    }

    public function detachImpresa(Request $request, Cantiere $cantiere, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->imprese()->detach($impresa->id);

        return response()->json(['message' => 'Impresa rimossa dal cantiere.']);
    }

    public function attachArtigiano(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'artigiano_id' => ['required', Rule::exists('artigiani', 'id')->where('organization_id', $cantiere->organization_id)],
            'descrizione' => ['nullable', 'string', 'max:50'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $cantiere->artigiani()->syncWithoutDetaching([
            $data['artigiano_id'] => [
                'descrizione' => $data['descrizione'] ?? null,
                'colore' => $data['colore'] ?? null,
            ],
        ]);

        return response()->json(['message' => 'Artigiano associato al cantiere.']);
    }

    public function updateArtigiano(Request $request, Cantiere $cantiere, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'descrizione' => ['nullable', 'string', 'max:50'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'attivo' => ['nullable', 'boolean'],
        ]);

        $cantiere->artigiani()->updateExistingPivot(
            $artigiano->id,
            Arr::only($data, array_keys($request->only(['descrizione', 'colore', 'attivo'])))
        );

        return response()->json(['message' => 'Associazione aggiornata.']);
    }

    public function detachArtigiano(Request $request, Cantiere $cantiere, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->artigiani()->detach($artigiano->id);

        return response()->json(['message' => 'Artigiano rimosso dal cantiere.']);
    }

    public function attachTecnico(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'tecnico_id' => ['required', Rule::exists('tecnici', 'id')->where('organization_id', $cantiere->organization_id)],
            // L'incarico su **questo** cantiere: lo stesso professionista è
            // progettista qui e collaudatore là.
            'descrizione' => ['nullable', 'string', 'max:50'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $cantiere->tecnici()->syncWithoutDetaching([
            $data['tecnico_id'] => [
                'descrizione' => $data['descrizione'] ?? null,
                'colore' => $data['colore'] ?? null,
            ],
        ]);

        return response()->json(['message' => 'Tecnico associato al cantiere.']);
    }

    public function updateTecnico(Request $request, Cantiere $cantiere, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'descrizione' => ['nullable', 'string', 'max:50'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'attivo' => ['nullable', 'boolean'],
        ]);

        $cantiere->tecnici()->updateExistingPivot(
            $tecnico->id,
            Arr::only($data, array_keys($request->only(['descrizione', 'colore', 'attivo'])))
        );

        return response()->json(['message' => 'Associazione aggiornata.']);
    }

    public function detachTecnico(Request $request, Cantiere $cantiere, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->tecnici()->detach($tecnico->id);

        return response()->json(['message' => 'Tecnico rimosso dal cantiere.']);
    }

    public function generaToken(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);
        abort_unless($cantiere->puoModificare($request->user(), Cantiere::SICUREZZA), 403, 'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.');

        // Il token *è* la password del link: chi ce l'ha entra, e non c'è
        // nient'altro a fermarlo. Dieci caratteri restano comunque abbondanti —
        // `Str::random` attinge al generatore crittografico, e sessanta bit di
        // entropia rendono il tentativo alla cieca senza speranza anche a
        // milioni di richieste al secondo, figurarsi con il limite di frequenza
        // che protegge le rotte pubbliche.
        //
        // Il rischio vero non è indovinarlo, è farselo scappare: un motore di
        // ricerca che lo indicizza, un Referer verso l'esterno, uno screenshot.
        // È lì che vanno le contromisure, non nella lunghezza.
        do {
            $token = Str::random(10);
        } while (Cantiere::where('token_pubblico', $token)->exists());

        $cantiere->update(['token_pubblico' => $token]);
        return response()->json(['token_pubblico' => $cantiere->token_pubblico]);
    }

    public function revocaToken(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);
        abort_unless($cantiere->puoModificare($request->user(), Cantiere::SICUREZZA), 403, 'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.');
        $cantiere->update(['token_pubblico' => null]);
        return response()->json(null, 204);
    }

    public function attachUtente(Request $request, Cantiere $cantiere): JsonResponse
    {
        return $this->attachUtenteTo($cantiere, $request);
    }

    /**
     * Un cantiere condiviso si dice a chi lo riceve.
     *
     * È l'unica delle tre entità condivisibili che se lo merita: un cantiere è
     * un lavoro da seguire, e chi lo riceve deve sapere che da adesso lo
     * riguarda. Imprese e artigiani si condividono di continuo ed è
     * amministrazione dell'anagrafica — un avviso per ognuna insegnerebbe a
     * ignorarli tutti.
     *
     * Il collegamento è assoluto perché il messaggio esce di qui: finisce in una
     * mail o in una notifica sul telefono, dove un indirizzo relativo non porta
     * da nessuna parte.
     */
    protected function messaggioDiCondivisione(Model $entity, User $chiCondivide): ?Messaggio
    {
        if (! $entity instanceof Cantiere) {
            return null;
        }

        $base = rtrim((string) config('app.url'), '/');

        return new Messaggio(
            titolo: "Cantiere condiviso: {$entity->nome}",
            testo: "{$chiCondivide->name} ha condiviso con te il cantiere «{$entity->nome}»"
                .($entity->indirizzo ? " ({$entity->indirizzo})" : '')
                .'. Lo trovi fra i tuoi cantieri.',
            link: $base === '' ? null : "{$base}/cantieri/{$entity->id}",
        );
    }

    public function updateUtente(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        return $this->updateUtenteOf($cantiere, $user, $request);
    }

    public function detachUtente(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($cantiere, $user, $request);
    }

    public function trasferisciProprieta(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        return $this->trasferisciProprietaDi($cantiere, $user, $request);
    }

    /** Il nuovo proprietario lo deve sapere: da adesso il cantiere è suo. */
    protected function messaggioDiProprieta(Model $entity, User $chiCede): ?Messaggio
    {
        if (! $entity instanceof Cantiere) {
            return null;
        }

        $base = rtrim((string) config('app.url'), '/');

        return new Messaggio(
            titolo: "Ora sei il proprietario di: {$entity->nome}",
            testo: "{$chiCede->name} ti ha passato la proprietà del cantiere «{$entity->nome}»"
                .($entity->indirizzo ? " ({$entity->indirizzo})" : '')
                .'. Da adesso sei tu a gestirne condivisioni e impostazioni.',
            link: $base === '' ? null : "{$base}/cantieri/{$entity->id}",
        );
    }

    /**
     * Verifica che l'utente possa accedere al cantiere (admin o utente associato).
     */
    /**
     * Chi può eliminare: il proprietario, e chi amministra l'organizzazione —
     * quest'ultimo perché deve poter fare pulizia anche quando il proprietario
     * non c'è più.
     */
    protected function puoEliminare(Cantiere $cantiere, User $utente): bool
    {
        return $cantiere->isOwner($utente) || $cantiere->amministrataDa($utente);
    }

    /**
     * Il modulo dev'essere in uso su questo cantiere.
     *
     * Non è una barriera di sicurezza — i dati non sono segreti e chi ha il
     * modulo li vedrebbe comunque su un altro cantiere — ma la coerenza fra
     * quello che l'interfaccia mostra e quello che l'API accetta: senza,
     * spegnere un modulo nasconderebbe la linguetta lasciando le rotte aperte.
     */
    protected function ensureModulo(Cantiere $cantiere, string $modulo): void
    {
        abort_unless(
            $cantiere->usaModulo($modulo),
            403,
            'Questo modulo non è in uso su questo cantiere.'
        );
    }

    protected function ensureVisible(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    protected function validateData(Request $request, ?Cantiere $cantiere = null): array
    {
        // Le figure si scelgono fra i tecnici dello studio **del cantiere**: su
        // un cantiere di cui è ospite, chi modifica non deve poterci mettere un
        // tecnico del proprio studio, che lo studio titolare non vede.
        $studio = $cantiere?->organization_id ?? $request->user()->organization_id;

        $tecnico = [
            'nullable',
            'integer',
            Rule::exists('tecnici', 'id')->where('organization_id', $studio),
        ];

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'codice' => ['nullable', 'string', 'max:255'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            // Il punto si dà intero o non si dà: mezza coordinata sulla mappa
            // non indica niente.
            'latitudine' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitudine'],
            'longitudine' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitudine'],
            'committente' => ['nullable', 'string', 'max:255'],
            'committente_email' => ['nullable', 'email', 'max:255'],
            // Le tre figure del cantiere: si scelgono dall'anagrafica dei
            // tecnici invece di essere ribattute a mano su ogni commessa.
            // Anche gli esterni ci stanno — il CSE è quasi sempre uno di
            // fuori — solo che prima esistono, e poi si scelgono.
            //
            // Il vincolo sull'organizzazione va scritto: lo scope globale
            // protegge le query dei modelli, non un id arrivato in un modulo.
            'direttore_lavori_tecnico_id' => $tecnico,
            'csp_tecnico_id' => $tecnico,
            'cse_tecnico_id' => $tecnico,
            // Il RUP, nei lavori pubblici: stesso genere di scelta delle altre
            // figure.
            'lavoro_pubblico' => ['sometimes', 'boolean'],
            'rup_tecnico_id' => $tecnico,
            'descrizione' => ['nullable', 'string'],
            'data_inizio' => ['nullable', 'date'],
            'data_fine_presunta' => ['nullable', 'date'],
            'stato' => ['nullable', 'in:progettazione,esecuzione,chiuso'],
        ], [
            // I nomi dei campi qui sono chiavi, non parole: «The selected cse
            // tecnico id is invalid» non lo capirebbe nessuno. Succede solo a
            // chi scrive a mano nella richiesta — dal modulo si sceglie da un
            // elenco — ma quando succede deve dire cos'è andato storto.
            'direttore_lavori_tecnico_id.exists' => "Il direttore lavori scelto non è nell'anagrafica dei tecnici.",
            'csp_tecnico_id.exists' => "Il CSP scelto non è nell'anagrafica dei tecnici.",
            'cse_tecnico_id.exists' => "Il CSE scelto non è nell'anagrafica dei tecnici.",
            'rup_tecnico_id.exists' => "Il RUP scelto non è nell'anagrafica dei tecnici.",
            'latitudine.between' => 'La latitudine va da -90 a 90 gradi.',
            'longitudine.between' => 'La longitudine va da -180 a 180 gradi.',
            'latitudine.required_with' => 'Manca la latitudine: la posizione va data con entrambe le coordinate.',
            'longitudine.required_with' => 'Manca la longitudine: la posizione va data con entrambe le coordinate.',
            'latitudine.numeric' => 'La latitudine deve essere un numero in gradi decimali.',
            'longitudine.numeric' => 'La longitudine deve essere un numero in gradi decimali.',
        ]);

        // Un cantiere privato non ha RUP: togliere la spunta lo toglie, invece
        // di lasciarlo scritto da qualche parte dove nessuno lo vede più ma il
        // PSC continuerebbe a stamparlo. Il tecnico resta fra chi ci lavora.
        if (array_key_exists('lavoro_pubblico', $data) && ! $data['lavoro_pubblico']) {
            $data['rup_tecnico_id'] = null;
        }

        return $data;
    }
}

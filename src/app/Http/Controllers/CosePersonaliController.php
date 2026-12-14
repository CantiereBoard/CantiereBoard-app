<?php

namespace App\Http\Controllers;

use App\Models\CollegamentoCaldav;
use App\Models\CosaPersonale;
use App\Models\ListaCaldav;
use App\Services\AttivitaCaldav;
use App\Services\Caldav;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Le mie cose da fare: l'elenco personale, fuori dai cantieri, e gli elenchi
 * di attività collegati da Nextcloud o da un altro server CalDAV.
 *
 * Due specie di voci sulla stessa pagina:
 *
 * - **le personali**, scritte qui e salvate qui (`cose_personali`);
 * - **quelle di un elenco collegato**, che stanno sul server CalDAV e si
 *   leggono e scrivono là (vedi AttivitaCaldav). Si chiedono un elenco alla
 *   volta, a parte da `index()`: un server lento non deve tenere ferma la
 *   pagina, e un server spento non deve nascondere gli altri.
 *
 * Tutto è di chi guarda: ogni query parte da `$request->user()`, e una riga
 * altrui risponde 404 come se non esistesse. Lo scope dello studio, sui
 * modelli, è la seconda barriera.
 */
class CosePersonaliController extends Controller
{
    /** Per quanti giorni una personale fatta resta in vista. */
    public const GIORNI_FATTE = 30;

    /** Ogni collegamento è una richiesta verso fuori a ogni apertura. */
    public const MASSIMO_COLLEGAMENTI = 5;

    public function __construct(private readonly AttivitaCaldav $attivita) {}

    public function index(Request $request): JsonResponse
    {
        $utente = $request->user();

        $voci = CosaPersonale::query()
            ->where('user_id', $utente->id)
            ->where(fn ($q) => $q->whereNull('fatta_il')->orWhere('fatta_il', '>=', now()->subDays(self::GIORNI_FATTE)))
            ->orderBy('id')
            ->get();

        return response()->json([
            'voci' => $voci->map(fn (CosaPersonale $c) => $c->perApi())->all(),
            'giorni_fatte' => self::GIORNI_FATTE,
            'collegamenti' => $this->collegamentiDi($request),
        ]);
    }

    // ---------------------------------------------------------------------
    // Le personali
    // ---------------------------------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $dati = $this->valida($request, true);

        $cosa = CosaPersonale::create([...$this->perRiga($dati), 'user_id' => $request->user()->id]);

        return response()->json($cosa->perApi(), 201);
    }

    public function update(Request $request, CosaPersonale $cosa): JsonResponse
    {
        $this->assicuraSua($request, $cosa->user_id);

        $dati = $this->valida($request, false);

        // Spuntare di nuovo una già fatta non le cambia la data.
        if (array_key_exists('fatta', $dati) && (bool) $dati['fatta'] === ($cosa->fatta_il !== null)) {
            unset($dati['fatta']);
        }

        // Dal kanban: la colonna decide tutti e tre gli stati insieme.
        if (array_key_exists('colonna', $dati)) {
            $cosa->spostaIn($dati['colonna']);
            unset($dati['colonna'], $dati['fatta']);
        }

        $cosa->update($this->perRiga($dati));

        return response()->json($cosa->perApi());
    }

    public function destroy(Request $request, CosaPersonale $cosa): JsonResponse
    {
        $this->assicuraSua($request, $cosa->user_id);
        $cosa->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------
    // Le attività di un elenco collegato
    // ---------------------------------------------------------------------

    /**
     * Le attività aperte di un elenco. Un errore del server non è un errore
     * della pagina: torna con 200 e il suo messaggio, e l'elenco lo mostra
     * al suo posto.
     */
    public function vociLista(Request $request, ListaCaldav $lista): JsonResponse
    {
        $this->assicuraSua($request, $lista->user_id);

        try {
            $voci = $this->attivita->voci($lista, $request->boolean('rileggi'));
        } catch (RuntimeException $e) {
            return response()->json(['voci' => [], 'errore' => $e->getMessage()]);
        }

        return response()->json(['voci' => $voci, 'errore' => null]);
    }

    public function aggiungiInLista(Request $request, ListaCaldav $lista): JsonResponse
    {
        $this->assicuraSua($request, $lista->user_id);
        $dati = $this->valida($request, true);

        return $this->dalServer(fn () => response()->json($this->attivita->crea($lista, $dati), 201));
    }

    public function modificaInLista(Request $request, ListaCaldav $lista): JsonResponse
    {
        $this->assicuraSua($request, $lista->user_id);
        $href = $request->validate(['href' => ['required', 'string', 'max:2000']])['href'];
        $dati = $this->valida($request, false);

        // Dal kanban. CalDAV conosce «da fare», «in corso» e «completata»,
        // non l'attesa: meglio dirlo che metterla in una colonna sbagliata.
        if (array_key_exists('colonna', $dati)) {
            $colonna = $dati['colonna'];
            unset($dati['colonna'], $dati['fatta']);

            if ($colonna === 'in_attesa') {
                return response()->json(['message' => 'Nextcloud e gli altri server CalDAV non hanno lo stato «in attesa»: questa attività può stare in «Da fare», «In corso» o «Fatte».'], 422);
            }

            if ($colonna === 'fatta') {
                $dati['fatta'] = true;
            } else {
                $dati['stato'] = $colonna;
            }
        }

        return $this->dalServer(fn () => response()->json($this->attivita->modifica($lista, $href, $dati)));
    }

    public function eliminaInLista(Request $request, ListaCaldav $lista): JsonResponse
    {
        $this->assicuraSua($request, $lista->user_id);
        $href = $request->validate(['href' => ['required', 'string', 'max:2000']])['href'];

        return $this->dalServer(function () use ($lista, $href) {
            $this->attivita->elimina($lista, $href);

            return response()->json(null, 204);
        });
    }

    /** Colore e interruttore: il nome lo decide il server. */
    public function modificaLista(Request $request, ListaCaldav $lista): JsonResponse
    {
        $this->assicuraSua($request, $lista->user_id);

        $lista->update($request->validate([
            'colore' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'attiva' => ['sometimes', 'boolean'],
        ]));

        return response()->json($lista->perApi());
    }

    // ---------------------------------------------------------------------
    // I collegamenti
    // ---------------------------------------------------------------------

    public function collegamenti(Request $request): JsonResponse
    {
        return response()->json($this->collegamentiDi($request));
    }

    /**
     * Collega un account: prima si cercano gli elenchi, e solo se si trovano
     * si salva. Un collegamento che non funziona lo si saprebbe domattina,
     * davanti a una pagina vuota.
     */
    public function aggiungiCollegamento(Request $request): JsonResponse
    {
        $dati = $request->validate([
            'nome' => ['nullable', 'string', 'max:100'],
            'url' => ['required', 'string', 'max:2000'],
            'utente' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:500'],
        ]);

        if (CollegamentoCaldav::where('user_id', $request->user()->id)->count() >= self::MASSIMO_COLLEGAMENTI) {
            throw ValidationException::withMessages(['url' => ['Al massimo cinque collegamenti: togline uno prima di aggiungerne un altro.']]);
        }

        $dati['url'] = Caldav::normalizza($dati['url']);
        $dati['nome'] = trim((string) ($dati['nome'] ?? '')) ?: (parse_url($dati['url'], PHP_URL_HOST) ?: 'CalDAV');

        $collegamento = new CollegamentoCaldav([...$dati, 'user_id' => $request->user()->id]);

        try {
            $trovate = $this->attivita->trova($collegamento);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => [$e->getMessage()]]);
        }

        DB::transaction(function () use ($collegamento, $trovate) {
            $collegamento->fill(['letto_il' => now(), 'errore' => null])->save();
            $this->attivita->allineaListe($collegamento, $trovate);
        });

        return response()->json($collegamento->load('liste')->perApi(), 201);
    }

    /**
     * Nome, o indirizzo e credenziali. La password non torna mai al browser:
     * vuota vuol dire «la stessa di prima». Cambiato qualcosa che serve a
     * collegarsi, si ricercano gli elenchi, e se non si trovano non si salva.
     */
    public function modificaCollegamento(Request $request, CollegamentoCaldav $collegamento): JsonResponse
    {
        $this->assicuraSua($request, $collegamento->user_id);

        $dati = $request->validate([
            'nome' => ['sometimes', 'string', 'max:100'],
            'url' => ['sometimes', 'string', 'max:2000'],
            'utente' => ['sometimes', 'string', 'max:255'],
            'password' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (empty($dati['password'])) unset($dati['password']);
        if (isset($dati['url'])) $dati['url'] = Caldav::normalizza($dati['url']);

        $accesso = array_intersect_key($dati, array_flip(['url', 'utente', 'password']));
        $collegamento->fill($dati);

        // Si prova prima di salvare: credenziali sbagliate non devono
        // sostituire quelle che funzionavano.
        try {
            $trovate = $accesso !== [] ? $this->attivita->trova($collegamento) : null;
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => [$e->getMessage()]]);
        }

        DB::transaction(function () use ($collegamento, $trovate) {
            if ($trovate !== null) {
                $collegamento->fill(['letto_il' => now(), 'errore' => null]);
            }
            $collegamento->save();
            if ($trovate !== null) {
                $this->attivita->allineaListe($collegamento, $trovate);
                $collegamento->liste()->get()->each(fn (ListaCaldav $l) => $this->attivita->dimentica($l));
            }
        });

        return response()->json($collegamento->refresh()->load('liste')->perApi());
    }

    /** Ricerca gli elenchi: per quelli creati dall'altra parte dopo il collegamento. */
    public function aggiornaCollegamento(Request $request, CollegamentoCaldav $collegamento): JsonResponse
    {
        $this->assicuraSua($request, $collegamento->user_id);

        try {
            $trovate = $this->attivita->trova($collegamento);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->attivita->allineaListe($collegamento, $trovate);

        $collegamento->liste()->get()->each(fn (ListaCaldav $l) => $this->attivita->dimentica($l));

        return response()->json($collegamento->refresh()->load('liste')->perApi());
    }

    /** Toglie il collegamento qui; sul server non cambia niente. */
    public function eliminaCollegamento(Request $request, CollegamentoCaldav $collegamento): JsonResponse
    {
        $this->assicuraSua($request, $collegamento->user_id);

        $collegamento->liste()->get()->each(fn (ListaCaldav $l) => $this->attivita->dimentica($l));
        $collegamento->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function collegamentiDi(Request $request): array
    {
        return CollegamentoCaldav::query()
            ->where('user_id', $request->user()->id)
            ->with('liste')
            ->orderBy('nome')
            ->get()
            ->map(fn (CollegamentoCaldav $c) => $c->perApi())
            ->all();
    }

    /**
     * Gli stessi campi per le personali e per le attività di un elenco: la
     * pagina ha un modulo solo, qualunque sia la destinazione.
     *
     * @return array<string, mixed>
     */
    private function valida(Request $request, bool $nuova): array
    {
        return $request->validate([
            'titolo' => [$nuova ? 'required' : 'sometimes', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'scadenza' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'priorita' => ['sometimes', 'nullable', Rule::in(CosaPersonale::PRIORITA)],
            'fatta' => ['sometimes', 'boolean'],
            'colonna' => ['sometimes', Rule::in(CosaPersonale::COLONNE)],
        ]);
    }

    /**
     * `fatta` è un sì o un no per la pagina, una data per la tabella: quella
     * di quando la si è spuntata, che decide anche fino a quando resta in
     * vista.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function perRiga(array $dati): array
    {
        if (array_key_exists('fatta', $dati)) {
            $dati['fatta_il'] = $dati['fatta'] ? now() : null;
            unset($dati['fatta']);
        }

        return $dati;
    }

    /** Un errore del server CalDAV arriva alla pagina con il suo messaggio. */
    private function dalServer(callable $fai): JsonResponse
    {
        try {
            return $fai();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function assicuraSua(Request $request, int|string|null $proprietario): void
    {
        abort_unless((int) $proprietario === (int) $request->user()->id, 404);
    }
}

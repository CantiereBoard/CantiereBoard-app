<?php

namespace App\Http\Controllers;

use App\Models\CalendarioPersonale;
use App\Models\Cantiere;
use App\Models\Gantt;
use App\Models\ImpegnoGiornata;
use App\Models\Lavorazione;
use App\Models\TelefonataGiornata;
use App\Models\User;
use App\Services\CalendariPersonali;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * La mia giornata: il foglio dell'agenda di un giorno, ora per ora.
 *
 * Tre strati, dal basso:
 *
 * 1. **le lavorazioni** che si fanno quel giorno nei cantieri che si vedono —
 *    non hanno ore, occupano la giornata intera, e stanno sotto in trasparenza;
 * 2. **gli eventi dei calendari personali** a cui ci si è iscritti, alle loro
 *    ore, anche loro in trasparenza;
 * 3. **gli impegni**, i soli che si scrivono: presi dalle cose da fare, dalle
 *    scadenze, dagli eventi qui sotto, o messi a mano.
 *
 * Gli strati di sotto si guardano e non si toccano: servono a mettere gli
 * impegni dove c'è posto, o sopra sapendo cosa si sovrappone.
 *
 * Di lato, in cima, **gli impegni rimasti indietro**: quelli dei giorni prima
 * che non sono stati spuntati. Non spariscono con il loro giorno: si
 * ripresentano su ogni foglio dopo, finché non li si spunta, li si porta sul
 * giorno che si guarda o li si elimina.
 *
 * Accanto al foglio, e non sopra, **le telefonate**: un elenco a parte, con
 * un'ora facoltativa (vedi la migrazione `telefonate_della_giornata`).
 *
 * Le proposte — cose da fare e scadenze — non le calcola questa classe: le
 * prende la pagina dalla dashboard, che le sceglie già con le regole giuste
 * (di competenza, non rinviate, dei cantieri accesi). Rifarle qui vorrebbe dire
 * due elenchi che prima o poi dicono cose diverse.
 *
 * Tutto è di chi guarda: ogni query parte da `$request->user()`, e un impegno
 * altrui risponde 404 come se non esistesse.
 */
class GiornataController extends Controller
{
    /** Le ore della giornata se l'utente non le ha scelte. */
    public const INIZIO_PREDEFINITO = 8;

    public const FINE_PREDEFINITA = 19;

    /** Quanti impegni rimasti indietro si mandano al più. */
    public const TETTO_RIMASTI = 50;

    public function __construct(private readonly CalendariPersonali $calendari) {}

    public function index(Request $request): JsonResponse
    {
        $utente = $request->user();
        $giorno = $this->giorno($request);

        $impegni = ImpegnoGiornata::query()
            ->where('user_id', $utente->id)
            ->whereDate('data', $giorno->toDateString())
            ->with('cantiere:id,nome')
            ->orderBy('ora_inizio')
            ->get();

        // Prima quelle con l'ora, in ordine; poi quelle senza, come sono
        // state scritte.
        $telefonate = TelefonataGiornata::query()
            ->where('user_id', $utente->id)
            ->whereDate('data', $giorno->toDateString())
            ->with('cantiere:id,nome')
            ->orderByRaw('ora IS NULL')
            ->orderBy('ora')
            ->orderBy('id')
            ->get();

        $calendari = CalendarioPersonale::query()->where('user_id', $utente->id)->orderBy('nome')->get();

        return response()->json([
            'data' => $giorno->toDateString(),
            'oggi' => $giorno->isToday(),
            'ore' => self::ore($utente),
            'impegni' => $impegni->map(fn (ImpegnoGiornata $i) => $i->perApi())->all(),
            'rimasti' => $this->rimasti($utente, $giorno),
            'telefonate' => $telefonate->map(fn (TelefonataGiornata $t) => $t->perApi())->all(),
            'lavorazioni' => in_array('gantt', $utente->moduliAttivi(), true)
                ? $this->lavorazioni($utente, $giorno)
                : null,
            'calendari' => $calendari->map(fn (CalendarioPersonale $c) => $c->perApi())->all(),
        ]);
    }

    /**
     * Gli eventi dei calendari personali di un giorno.
     *
     * Stanno fuori da `index()` di proposito: quando la cache è scaduta vanno
     * scaricati da Google o da chi li ospita, e un calendario lento teneva
     * fermo l'intero foglio — impegni, telefonate, tutto — per secondi. Così
     * il foglio si disegna subito e gli eventi ci arrivano sotto dopo.
     */
    public function eventi(Request $request): JsonResponse
    {
        $calendari = CalendarioPersonale::query()->where('user_id', $request->user()->id)->orderBy('nome')->get();
        $esterni = $this->calendari->eventiDel($calendari, $this->giorno($request));

        return response()->json([
            'eventi' => $esterni['eventi'],
            'errori_calendari' => $esterni['errori'],
        ]);
    }

    /**
     * Cancella l'intero foglio di un giorno: tutti gli impegni, nient'altro.
     *
     * Le telefonate restano di proposito: svuotare il foglio vuol dire rifare
     * il programma della giornata, non dimenticare chi si doveva chiamare.
     */
    public function svuota(Request $request): JsonResponse
    {
        $giorno = $this->giorno($request);

        $tolti = ImpegnoGiornata::query()
            ->where('user_id', $request->user()->id)
            ->whereDate('data', $giorno->toDateString())
            ->delete();

        return response()->json(['tolti' => $tolti]);
    }

    public function store(Request $request): JsonResponse
    {
        $dati = $this->valida($request, true);

        $impegno = ImpegnoGiornata::create([...$dati, 'origine' => $dati['origine'] ?? 'manuale', 'user_id' => $request->user()->id]);

        return response()->json($impegno->load('cantiere:id,nome')->perApi(), 201);
    }

    public function update(Request $request, ImpegnoGiornata $impegno): JsonResponse
    {
        $this->assicuraProprio($request, $impegno);

        $dati = $this->valida($request, false, $impegno);
        $impegno->update($dati);

        return response()->json($impegno->load('cantiere:id,nome')->perApi());
    }

    public function destroy(Request $request, ImpegnoGiornata $impegno): JsonResponse
    {
        $this->assicuraProprio($request, $impegno);
        $impegno->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------
    // Telefonate
    // ---------------------------------------------------------------------

    public function aggiungiTelefonata(Request $request): JsonResponse
    {
        $dati = $this->validaTelefonata($request, true);

        $telefonata = TelefonataGiornata::create([...$dati, 'user_id' => $request->user()->id]);

        return response()->json($telefonata->load('cantiere:id,nome')->perApi(), 201);
    }

    public function modificaTelefonata(Request $request, TelefonataGiornata $telefonata): JsonResponse
    {
        abort_unless((int) $telefonata->user_id === (int) $request->user()->id, 404);

        $telefonata->update($this->validaTelefonata($request, false));

        return response()->json($telefonata->load('cantiere:id,nome')->perApi());
    }

    public function eliminaTelefonata(Request $request, TelefonataGiornata $telefonata): JsonResponse
    {
        abort_unless((int) $telefonata->user_id === (int) $request->user()->id, 404);
        $telefonata->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------
    // Calendari personali
    // ---------------------------------------------------------------------

    public function calendari(Request $request): JsonResponse
    {
        return response()->json(CalendarioPersonale::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('nome')
            ->get()
            ->map(fn (CalendarioPersonale $c) => $c->perApi())
            ->all());
    }

    public function aggiungiCalendario(Request $request): JsonResponse
    {
        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'url' => ['required', 'string', 'max:2000'],
            'colore' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        // Un tetto, perché ognuno è una richiesta verso fuori a ogni lettura.
        if (CalendarioPersonale::where('user_id', $request->user()->id)->count() >= 10) {
            throw ValidationException::withMessages(['url' => ['Al massimo dieci calendari: togline uno prima di aggiungerne un altro.']]);
        }

        $url = $this->indirizzoVerificato($dati['url']);

        $calendario = CalendarioPersonale::create([
            'user_id' => $request->user()->id,
            'nome' => $dati['nome'],
            'url' => $url,
            'colore' => $dati['colore'] ?? '#7c4dbd',
            'attivo' => true,
            'letto_il' => now(),
        ]);

        return response()->json($calendario->perApi(), 201);
    }

    public function modificaCalendario(Request $request, CalendarioPersonale $calendario): JsonResponse
    {
        $this->assicuraSuo($request, $calendario);

        $dati = $request->validate([
            'nome' => ['sometimes', 'string', 'max:100'],
            // L'indirizzo non torna mai al browser: si riscrive intero, o non
            // si manda.
            'url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'colore' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'attivo' => ['sometimes', 'boolean'],
        ]);

        if (! empty($dati['url'])) {
            $dati['url'] = $this->indirizzoVerificato($dati['url']);
            $dati['errore'] = null;
            $dati['letto_il'] = now();
        } else {
            unset($dati['url']);
        }

        $this->calendari->dimentica($calendario);
        $calendario->update($dati);

        return response()->json($calendario->perApi());
    }

    /** Svuota la cache: il calendario si rilegge alla prossima apertura. */
    public function aggiornaCalendario(Request $request, CalendarioPersonale $calendario): JsonResponse
    {
        $this->assicuraSuo($request, $calendario);
        $this->calendari->dimentica($calendario);
        $this->calendari->eventiDel([$calendario], CarbonImmutable::today());

        return response()->json($calendario->refresh()->perApi());
    }

    public function eliminaCalendario(Request $request, CalendarioPersonale $calendario): JsonResponse
    {
        $this->assicuraSuo($request, $calendario);
        $this->calendari->dimentica($calendario);
        $calendario->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------

    /**
     * Le ore del foglio di questo utente, scelte nelle impostazioni.
     *
     * @return array{inizio: int, fine: int}
     */
    public static function ore(User $utente): array
    {
        $inizio = (int) $utente->preferenza('giornata_inizio', self::INIZIO_PREDEFINITO);
        $fine = (int) $utente->preferenza('giornata_fine', self::FINE_PREDEFINITA);

        // Una coppia rovinata — a mano, o da un client vecchio — non deve
        // dare un foglio a zero ore: si torna a quella predefinita.
        if ($inizio < 0 || $fine > 24 || $fine <= $inizio) {
            return ['inizio' => self::INIZIO_PREDEFINITO, 'fine' => self::FINE_PREDEFINITA];
        }

        return ['inizio' => $inizio, 'fine' => $fine];
    }

    /**
     * Gli impegni rimasti indietro: non spuntati, di un giorno prima di quello
     * che si guarda **e** prima di oggi.
     *
     * Il secondo limite conta guardando avanti: sul foglio di venerdì, un
     * impegno di domani non è rimasto indietro, deve ancora venire. Il più
     * recente in cima, perché è quello che si ha ancora in mente; e un tetto,
     * perché un elenco di cento cose arretrate non lo legge nessuno — ma il
     * conto dice quanti sono davvero.
     *
     * @return array{voci: list<array<string, mixed>>, totale: int}
     */
    private function rimasti(User $utente, CarbonImmutable $giorno): array
    {
        $prima = $giorno->min(CarbonImmutable::today())->toDateString();

        $query = ImpegnoGiornata::query()
            ->where('user_id', $utente->id)
            ->where('fatto', false)
            ->whereDate('data', '<', $prima);

        $totale = (clone $query)->count();

        $voci = $query
            ->with('cantiere:id,nome')
            ->orderByDesc('data')
            ->orderBy('ora_inizio')
            ->limit(self::TETTO_RIMASTI)
            ->get()
            ->map(fn (ImpegnoGiornata $i) => $i->perApi())
            ->all();

        return ['voci' => $voci, 'totale' => $totale];
    }

    /**
     * Le lavorazioni che si fanno quel giorno, sui cantieri che si vedono.
     *
     * Le stesse del calendario della settimana nella dashboard, con le stesse
     * regole: diagrammi a date reali, giorni dentro le date e fuori dalle
     * pause, e **niente cantieri spenti** dalla dashboard — chi li ha spenti
     * l'ha fatto per non vederli, e un foglio della giornata che li rimette
     * sotto gli occhi lo smentirebbe.
     *
     * @return list<array<string, mixed>>
     */
    private function lavorazioni(User $utente, CarbonImmutable $giorno): array
    {
        $spenti = $utente->preferenza('cantieri_spenti', []);
        $spenti = is_array($spenti) ? array_map('intval', $spenti) : [];

        $cantieri = Cantiere::visibiliA($utente)->attivi()->pluck('nome', 'id')
            ->reject(fn ($nome, $id) => in_array((int) $id, $spenti, true));

        if ($cantieri->isEmpty()) return [];

        $data = $giorno->toDateString();

        return Lavorazione::query()
            ->whereHas('gantt', fn ($q) => $q
                ->whereIn('cantiere_id', $cantieri->keys()->all())
                ->where('scala', Gantt::SCALA_REALE))
            ->datate()
            ->where('data_inizio', '<=', $data)
            ->where('data_fine', '>=', $data)
            ->with('gantt:id,cantiere_id', 'assegnatario')
            ->orderBy('data_inizio')
            ->get()
            ->filter(fn (Lavorazione $l) => $l->lavoraIl($giorno))
            ->map(fn (Lavorazione $l) => [
                'id' => $l->id,
                'nome' => $l->nome,
                'milestone' => $l->isMilestone(),
                'confermata' => (bool) $l->confermata,
                'cantiere_id' => $l->gantt?->cantiere_id,
                'cantiere' => $cantieri[$l->gantt?->cantiere_id] ?? null,
                'assegnatario' => $l->assegnatario?->etichetta(),
                'colore' => $l->assegnatario?->colore,
                'comincia' => $l->data_inizio->isSameDay($giorno),
                'finisce' => $l->data_fine->isSameDay($giorno),
            ])
            ->values()
            ->all();
    }

    /** Il giorno chiesto, oggi se manca o non è una data. */
    private function giorno(Request $request): CarbonImmutable
    {
        $data = (string) $request->query('data', '');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            try {
                return CarbonImmutable::createFromFormat('Y-m-d', $data)->startOfDay();
            } catch (\Throwable) {
                // Una data impossibile (31 febbraio): si torna a oggi.
            }
        }

        return CarbonImmutable::today();
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, bool $nuovo, ?ImpegnoGiornata $esistente = null): array
    {
        $obbligo = $nuovo ? 'required' : 'sometimes';

        $dati = $request->validate([
            'data' => [$obbligo, 'date_format:Y-m-d'],
            'ora_inizio' => [$obbligo, 'date_format:H:i'],
            'ora_fine' => [$obbligo, 'date_format:H:i'],
            'titolo' => [$obbligo, 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'origine' => ['sometimes', 'string', Rule::in(ImpegnoGiornata::ORIGINI)],
            'origine_id' => ['sometimes', 'nullable', 'integer'],
            'cantiere_id' => ['sometimes', 'nullable', 'integer'],
            'fatto' => ['sometimes', 'boolean'],
        ]);

        $inizio = $dati['ora_inizio'] ?? substr((string) $esistente?->ora_inizio, 0, 5);
        $fine = $dati['ora_fine'] ?? substr((string) $esistente?->ora_fine, 0, 5);

        if ($fine <= $inizio) {
            throw ValidationException::withMessages(['ora_fine' => ["L'impegno deve finire dopo l'inizio."]]);
        }

        // Un cantiere si lega solo se lo si vede: altrimenti dal nome
        // dell'impegno si leggerebbe quello di un cantiere altrui.
        if (! empty($dati['cantiere_id'])
            && ! Cantiere::visibiliA($request->user())->whereKey($dati['cantiere_id'])->exists()
        ) {
            throw ValidationException::withMessages(['cantiere_id' => ['Cantiere non trovato.']]);
        }

        return $dati;
    }

    /** @return array<string, mixed> */
    private function validaTelefonata(Request $request, bool $nuova): array
    {
        $obbligo = $nuova ? 'required' : 'sometimes';

        $dati = $request->validate([
            'data' => [$obbligo, 'date_format:Y-m-d'],
            // L'ora si può togliere: `null` vuol dire «quando capita».
            'ora' => ['sometimes', 'nullable', 'date_format:H:i'],
            'chi' => [$obbligo, 'string', 'max:255'],
            'numero' => ['sometimes', 'nullable', 'string', 'max:40'],
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'cantiere_id' => ['sometimes', 'nullable', 'integer'],
            'fatto' => ['sometimes', 'boolean'],
        ]);

        // Come per gli impegni: un cantiere che non si vede non si lega.
        if (! empty($dati['cantiere_id'])
            && ! Cantiere::visibiliA($request->user())->whereKey($dati['cantiere_id'])->exists()
        ) {
            throw ValidationException::withMessages(['cantiere_id' => ['Cantiere non trovato.']]);
        }

        return $dati;
    }

    /** @throws ValidationException */
    private function indirizzoVerificato(string $url): string
    {
        $url = CalendariPersonali::normalizza($url);

        try {
            $this->calendari->verifica($url);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['url' => [$e->getMessage()]]);
        }

        return $url;
    }

    private function assicuraProprio(Request $request, ImpegnoGiornata $impegno): void
    {
        abort_unless((int) $impegno->user_id === (int) $request->user()->id, 404);
    }

    private function assicuraSuo(Request $request, CalendarioPersonale $calendario): void
    {
        abort_unless((int) $calendario->user_id === (int) $request->user()->id, 404);
    }
}

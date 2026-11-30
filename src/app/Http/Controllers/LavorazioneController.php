<?php

namespace App\Http\Controllers;

use App\Models\Gantt;
use App\Models\ImpresaDaDefinire;
use App\Models\Lavorazione;
use App\Services\SpostamentoLavorazioni;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lavorazioni di un diagramma: le barre del Gantt, gli eventi del calendario.
 *
 * Le lavorazioni si assegnano alle imprese e agli artigiani già associati al
 * cantiere: l'anagrafica è condivisa, il modulo non ne tiene una propria.
 */
class LavorazioneController extends Controller
{
    /**
     * Colori degli assegnatari, per cantiere, calcolati una volta sola.
     * Senza la memoria locale ogni riga rileggerebbe imprese e artigiani.
     *
     * @var array<int, array<string, string>>
     */
    private array $coloriPerCantiere = [];

    public function __construct(private readonly SpostamentoLavorazioni $spostamento) {}

    public function index(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        return response()->json($this->albero($gantt));
    }

    public function store(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $this->valida($request, $gantt);

        // Dove inserirla: il «+» fra due righe manda la lavorazione che sta
        // sotto. Senza, la nuova va in coda come sempre.
        $primaDi = $request->validate([
            'prima_di' => [
                'nullable',
                'integer',
                Rule::exists('lavorazioni', 'id')->where('gantt_id', $gantt->id),
            ],
        ])['prima_di'] ?? null;

        $lavorazione = DB::transaction(function () use ($gantt, $data, $primaDi) {
            $lavorazione = $gantt->lavorazioni()->create($data + [
                // In coda all'elenco: l'ordine esplicito si cambia trascinando.
                'ordine' => (int) $gantt->lavorazioni()->max('ordine') + 1,
            ]);

            if ($primaDi !== null) {
                $this->inserisciPrimaDi($gantt, (int) $lavorazione->id, (int) $primaDi);
            }

            return $lavorazione;
        });

        return response()->json($this->riga($lavorazione->fresh()), 201);
    }

    /**
     * Sposta la lavorazione appena creata subito prima di un'altra.
     *
     * Si lavora sulla sequenza come la vede chi guarda — ogni radice seguita
     * dalle sue figlie — e la si riscrive per intero, come fa il riordino a
     * trascinamento. Se nel dialogo si è scelto un padre diverso da quello
     * della riga di sotto, l'albero ricostruito la mette comunque fra le sue
     * sorelle nel punto più vicino a dove si era cliccato: l'ordine relativo
     * fra pari è l'unica cosa che `ordine` deve garantire.
     */
    private function inserisciPrimaDi(Gantt $gantt, int $nuova, int $primaDi): void
    {
        $lavorazioni = $gantt->lavorazioni()->get(['id', 'parent_id']);
        $perPadre = $lavorazioni->groupBy('parent_id');

        $sequenza = [];
        foreach ($lavorazioni->whereNull('parent_id') as $radice) {
            $sequenza[] = (int) $radice->id;
            foreach ($perPadre[$radice->id] ?? [] as $figlia) {
                $sequenza[] = (int) $figlia->id;
            }
        }

        $sequenza = array_values(array_diff($sequenza, [$nuova]));
        $posizione = array_search($primaDi, $sequenza, true);

        if ($posizione === false) {
            return;
        }

        array_splice($sequenza, $posizione, 0, [$nuova]);

        $this->scriviOrdine($gantt, $sequenza);
    }

    /**
     * Modifica una lavorazione e propaga lo spostamento a valle.
     *
     * Il confronto fra date vecchie e nuove decide se si è trattato di uno
     * spostamento (entrambe le date traslate della stessa quantità) o di un
     * ridimensionamento: nel primo caso viaggiano anche le sotto-lavorazioni.
     */
    public function update(Request $request, Lavorazione $lavorazione): JsonResponse
    {
        $gantt = $lavorazione->gantt;

        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Lavorazione non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $this->valida($request, $gantt, $lavorazione);

        $inizioPrima = $lavorazione->data_inizio?->toDateString();
        $finePrima = $lavorazione->data_fine?->toDateString();

        $spostate = DB::transaction(function () use ($lavorazione, $data, $inizioPrima, $finePrima) {
            $lavorazione->fill($data)->save();

            $deltaFine = $this->spostamento->differenzaGiorni($finePrima, $lavorazione->data_fine?->toDateString());
            $deltaInizio = $this->spostamento->differenzaGiorni($inizioPrima, $lavorazione->data_inizio?->toDateString());

            if ($deltaFine === 0) {
                return 0;
            }

            // Traslazione = entrambi gli estremi si muovono della stessa
            // quantità. Un ridimensionamento muove solo la fine.
            $traslata = $deltaInizio === $deltaFine;

            return $this->spostamento->propaga($lavorazione, $deltaFine, $traslata);
        });

        return response()->json([
            'lavorazione' => $this->riga($lavorazione->fresh()),
            // Il frontend usa questo numero per decidere se ricaricare l'intero
            // diagramma invece di aggiornare la sola barra modificata.
            'lavorazioni_spostate' => $spostate,
        ]);
    }

    public function destroy(Request $request, Lavorazione $lavorazione): JsonResponse
    {
        abort_unless($lavorazione->gantt->isVisibleTo($request->user()), 403, 'Lavorazione non accessibile.');
        abort_unless($lavorazione->gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        // Sotto-lavorazioni e dipendenze se ne vanno in cascata.
        $lavorazione->delete();

        return response()->json(null, 204);
    }

    /**
     * Sostituisce l'elenco delle lavorazioni da cui questa dipende.
     *
     * Rifiuta le dipendenze che creerebbero un ciclo: senza il controllo, lo
     * scheduling non andrebbe in loop (i visitati lo impediscono) ma il
     * diagramma diventerebbe impossibile da interpretare.
     */
    public function dipendenze(Request $request, Lavorazione $lavorazione): JsonResponse
    {
        abort_unless($lavorazione->gantt->isVisibleTo($request->user()), 403, 'Lavorazione non accessibile.');
        abort_unless($lavorazione->gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $request->validate([
            'dipende_da' => ['array'],
            'dipende_da.*' => [
                'integer',
                // Solo lavorazioni dello stesso diagramma: una dipendenza fra
                // cantieri diversi non avrebbe modo di essere disegnata.
                Rule::exists('lavorazioni', 'id')->where('gantt_id', $lavorazione->gantt_id),
            ],
        ]);

        $richieste = array_values(array_unique(array_map('intval', $data['dipende_da'] ?? [])));

        if (in_array((int) $lavorazione->getKey(), $richieste, true)) {
            throw ValidationException::withMessages([
                'dipende_da' => ['Una lavorazione non può dipendere da sé stessa.'],
            ]);
        }

        foreach ($richieste as $id) {
            if ($this->creerebbeCiclo($lavorazione, $id)) {
                throw ValidationException::withMessages([
                    'dipende_da' => ['Questa dipendenza creerebbe un ciclo fra le lavorazioni.'],
                ]);
            }
        }

        $lavorazione->dipendenze()->sync($richieste);

        return response()->json($this->riga($lavorazione->fresh()));
    }

    /**
     * Riordina le lavorazioni del diagramma.
     *
     * Riceve l'ordine di visualizzazione già deciso dal frontend — radici e
     * sotto-lavorazioni nella sequenza in cui compaiono — e assegna `ordine`
     * per posizione. Il vincolo che una figlia resti sotto il proprio padre lo
     * fa rispettare l'interfaccia, che è l'unica a sapere cosa l'utente stava
     * trascinando; qui basta che l'ordine relativo fra pari venga conservato,
     * ed è ciò che la ricostruzione dell'albero rilegge.
     *
     * Un solo `CASE` invece di N update: riordinare una lista lunga non deve
     * costare una query per riga.
     */
    public function riordina(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $request->validate([
            'ordine' => ['required', 'array'],
            'ordine.*' => [
                'integer',
                // Solo lavorazioni di questo diagramma: un id estraneo qui
                // riordinerebbe il piano di qualcun altro.
                Rule::exists('lavorazioni', 'id')->where('gantt_id', $gantt->id),
            ],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ordine'])));

        if ($ids === []) {
            return response()->json(['riordinate' => 0]);
        }

        return response()->json(['riordinate' => $this->scriviOrdine($gantt, $ids)]);
    }

    /**
     * Assegna `ordine` per posizione agli id dati.
     *
     * @param  list<int>  $ids
     */
    private function scriviOrdine(Gantt $gantt, array $ids): int
    {
        $casi = '';
        foreach ($ids as $posizione => $id) {
            $casi .= ' WHEN '.(int) $id." THEN {$posizione}";
        }

        return Lavorazione::where('gantt_id', $gantt->id)
            ->whereIn('id', $ids)
            ->update([
                'ordine' => DB::raw("CASE id{$casi} ELSE ordine END"),
                'updated_at' => now(),
            ]);
    }

    // --- Validazione -------------------------------------------------------

    /**
     * Regole comuni a creazione e modifica.
     *
     * @return array<string, mixed> attributi pronti per fill()
     */
    private function valida(Request $request, Gantt $gantt, ?Lavorazione $esistente = null): array
    {
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'tipo' => ['nullable', Rule::in([Lavorazione::LAVORAZIONE, Lavorazione::MILESTONE])],
            'data_inizio' => ['nullable', 'date'],
            'data_fine' => ['nullable', 'date', 'after_or_equal:data_inizio'],
            // Assente vuol dire «quelle che ha già»: il trascinamento manda le
            // sole date, e le pause seguono la barra (vedi più sotto). Una
            // lista vuota invece le toglie tutte.
            'interruzioni' => ['sometimes', 'nullable', 'array', 'max:50'],
            'interruzioni.*.dal' => ['required', 'date'],
            'interruzioni.*.al' => ['required', 'date', 'after_or_equal:interruzioni.*.dal'],
            // Il nome del pezzo con cui si riprende dopo la pausa, e quello
            // del primo pezzo, che una pausa davanti non ce l'ha.
            'interruzioni.*.nome' => ['nullable', 'string', 'max:255'],
            'nome_primo_tratto' => ['sometimes', 'nullable', 'string', 'max:255'],
            'avanzamento' => ['integer', 'between:0,100'],
            // Un importo mancante è "non lo so ancora", non zero: resta null.
            'importo' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            // …oppure la lavorazione è compresa in un forfait già pattuito, e
            // allora un prezzo suo non ce l'ha. Solo i preventivi di QUESTO
            // cantiere: agganciarsi al forfait di un'altra commessa
            // sposterebbe dei soldi da un cantiere all'altro.
            'preventivo_id' => [
                'nullable',
                'integer',
                Rule::exists('preventivi', 'id')->where('cantiere_id', $gantt->cantiere_id),
            ],
            'note' => ['nullable', 'string'],
            'confermata' => ['boolean'],
            'da_programmare' => ['boolean'],
            'ordine' => ['integer', 'min:0'],
            'parent_id' => [
                'nullable',
                'integer',
                Rule::exists('lavorazioni', 'id')->where('gantt_id', $gantt->id),
            ],
            'assegnatario_type' => ['nullable', Rule::in(['impresa', 'artigiano', 'tecnico', 'da_definire'])],
            // Un'impresa da definire si indica anche per nome: è così che la
            // si crea, scrivendola. Le altre solo per id.
            'assegnatario_id' => ['nullable', 'integer', 'required_if:assegnatario_type,impresa,artigiano,tecnico'],
            'assegnatario_nome' => ['nullable', 'string', 'max:255'],
        ]);

        // Su un cantiere dove la gestione economica è spenta le cifre non si
        // accettano affatto. L'interfaccia non le chiede nemmeno; questo è per
        // un client vecchio o costruito a mano, che altrimenti scriverebbe
        // importi destinati a ricomparire il giorno che si riaccende.
        if (! $gantt->cantiere->usaGestioneEconomica()) {
            $data['importo'] = null;
            $data['preventivo_id'] = null;
        }

        // Importo proprio e forfait sono alternative, e sommarli conterebbe due
        // volte gli stessi soldi — un errore che nel totale non si vede.
        // Chiederli entrambi è un errore di chi compila, e si dice.
        if (($data['preventivo_id'] ?? null) !== null && ($data['importo'] ?? null) !== null) {
            throw ValidationException::withMessages([
                'importo' => ['O la lavorazione ha un importo suo, o è compresa in un preventivo a forfait: non tutti e due.'],
            ]);
        }

        // Cambiare strada azzera l'altra, e non è una correzione arbitraria: è
        // cosa vuol dire passare da una all'altra. Senza, una modifica che
        // manda a forfait una lavorazione che aveva un prezzo si lascerebbe
        // dietro la vecchia cifra — invisibile nel modulo, ben viva nel record,
        // e il modello rifiuterebbe di salvare con un'eccezione oscura.
        if (($data['preventivo_id'] ?? null) !== null) {
            $data['importo'] = null;
        } elseif (($data['importo'] ?? null) !== null) {
            $data['preventivo_id'] = null;
        }

        // Una milestone è una data sola: la fine non si chiede e non si accetta,
        // perché un rombo con una durata non è più un rombo. Se la data manca
        // non c'è milestone — è tutto quello che una milestone è.
        if (($data['tipo'] ?? null) === Lavorazione::MILESTONE) {
            if (($data['data_inizio'] ?? null) === null) {
                throw ValidationException::withMessages([
                    'data_inizio' => ['Una milestone è una data: indica quando cade.'],
                ]);
            }

            $data['data_fine'] = $data['data_inizio'];
        }

        // Una fine senza inizio non colloca niente: è l'unico dei due casi
        // spaiati che resta un errore.
        if (($data['data_inizio'] ?? null) === null && ($data['data_fine'] ?? null) !== null) {
            throw ValidationException::withMessages([
                'data_fine' => ['Indica anche la data di inizio: una fine da sola non colloca la lavorazione.'],
            ]);
        }

        // Senza data di fine la lavorazione **dura un giorno**. È il caso più
        // comune fra quelle brevi, e obbligare a ripetere la stessa data due
        // volte è un attrito che non serve a niente. Le due colonne restano
        // comunque entrambe valorizzate, come pretende il CHECK sulla tabella.
        if (($data['data_inizio'] ?? null) !== null && ($data['data_fine'] ?? null) === null) {
            $data['data_fine'] = $data['data_inizio'];
        }

        $data = $this->interruzioni($data, $esistente);

        $data = $this->validaAssegnatario($data, $gantt, $esistente);
        $this->validaAnnidamento($data, $esistente);

        return $data;
    }

    /**
     * Le pause, tradotte negli scostamenti dall'inizio che stanno nel database.
     *
     * Tre casi:
     *
     * - **arrivano dal dialogo**: si controllano — una pausa che tocca il primo
     *   o l'ultimo giorno non interrompe niente, sposta una data, e va detto a
     *   chi l'ha scritta invece di correggerla di nascosto;
     * - **non arrivano**, e la barra si è solo spostata o allungata a destra:
     *   gli scostamenti restano quelli e le pause viaggiano con la barra, che è
     *   quello che si vuole trascinando una lavorazione interrotta;
     * - **non arrivano**, e si è tirato il bordo sinistro: lì gli scostamenti
     *   cambierebbero significato, e le pause scivolerebbero insieme
     *   all'inizio. Si rifanno dalle date di prima, che sono quelle che
     *   l'utente aveva davanti.
     *
     * In ogni caso quello che dopo uno spostamento esce dai margini si taglia:
     * accorciando una barra fino dentro una pausa, la pausa si accorcia con lei.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function interruzioni(array $data, ?Lavorazione $esistente): array
    {
        $inizio = isset($data['data_inizio']) ? CarbonImmutable::parse($data['data_inizio']) : null;
        $fine = isset($data['data_fine']) ? CarbonImmutable::parse($data['data_fine']) : null;

        // Una milestone non dura, e una lavorazione senza date non ha dove
        // averne: le pause se ne vanno con le date.
        if ($inizio === null || $fine === null || ($data['tipo'] ?? null) === Lavorazione::MILESTONE) {
            $data['interruzioni'] = null;
            $data['nome_primo_tratto'] = null;

            return $data;
        }

        if (array_key_exists('nome_primo_tratto', $data)) {
            $data['nome_primo_tratto'] = Lavorazione::nomeTratto($data['nome_primo_tratto']);
        }

        if (array_key_exists('interruzioni', $data)) {
            foreach ($data['interruzioni'] ?? [] as $i => $pausa) {
                if (substr($pausa['dal'], 0, 10) <= $inizio->toDateString() || substr($pausa['al'], 0, 10) >= $fine->toDateString()) {
                    throw ValidationException::withMessages([
                        "interruzioni.{$i}.dal" => ['Un\'interruzione sta dentro la lavorazione: il primo e l\'ultimo giorno sono di lavoro.'],
                    ]);
                }
            }

            $data['interruzioni'] = Lavorazione::scostamentiDa($data['interruzioni'] ?? [], $inizio, $fine);

            return $this->senzaPauseSenzaPezzi($data);
        }

        if ($esistente === null || empty($esistente->interruzioni) || ! $esistente->haDate()) {
            return $data;
        }

        $spostamentoInizio = (int) round($esistente->data_inizio->diffInDays($inizio, false));
        $spostamentoFine = (int) round($esistente->data_fine->diffInDays($fine, false));

        // Traslata: le pause vengono con lei, cioè si ricalcolano a partire
        // dal nuovo inizio con gli stessi scostamenti.
        $pause = $spostamentoInizio === $spostamentoFine
            ? array_map(fn ($p) => [
                'dal' => $inizio->addDays((int) $p['dal']),
                'al' => $inizio->addDays((int) $p['dal'] + (int) $p['giorni'] - 1),
                'nome' => $p['nome'] ?? null,
            ], $esistente->interruzioni)
            : $esistente->interruzioniDate();

        $data['interruzioni'] = Lavorazione::scostamentiDa($pause, $inizio, $fine);

        return $this->senzaPauseSenzaPezzi($data);
    }

    /**
     * Tolte tutte le pause non ci sono più pezzi, e il nome del primo non è
     * più il nome di niente: resterebbe nel record ad aspettare la prossima
     * interruzione, per ricomparire su un pezzo che nessuno ha chiamato così.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function senzaPauseSenzaPezzi(array $data): array
    {
        if ($data['interruzioni'] === null) {
            $data['nome_primo_tratto'] = null;
        }

        return $data;
    }

    /**
     * L'assegnatario dev'essere già associato al cantiere: assegnare una
     * lavorazione a chi non ci lavora è quasi sempre un errore di selezione,
     * non un'intenzione.
     *
     * Vale anche per i **tecnici**, che nel diagramma non portano lavorazioni
     * vere ma progetti, pratiche e scadenze burocratiche: sono barre come le
     * altre, e chi le fa dev'essere uno di quelli che stanno su quel cantiere.
     *
     * Le **imprese da definire** arrivano per nome, e il nome si traduce qui
     * nell'impresa del cantiere che si chiama così — creandola, la prima
     * volta. Crearne di nuove si può solo dove il diagramma lo consente;
     * tenere quella che la lavorazione ha già si può sempre, così spegnere
     * l'opzione non rende impossibile salvare le barre scritte prima.
     *
     * @return array<string, mixed>
     */
    private function validaAssegnatario(array $data, Gantt $gantt, ?Lavorazione $esistente): array
    {
        $nome = array_key_exists('assegnatario_nome', $data) ? ImpresaDaDefinire::normalizza((string) $data['assegnatario_nome']) : null;
        unset($data['assegnatario_nome']);

        if (($data['assegnatario_type'] ?? null) === null) {
            // «Nessuno» si dice con un null esplicito: l'id da solo non vale.
            if (array_key_exists('assegnatario_type', $data)) {
                $data['assegnatario_id'] = null;
            }

            return $data;
        }

        $cantiere = $gantt->cantiere;

        if ($data['assegnatario_type'] === 'da_definire') {
            return $this->daDefinire($data + ['assegnatario_id' => null], $gantt, $esistente, $nome);
        }

        $id = (int) $data['assegnatario_id'];

        $relazione = match ($data['assegnatario_type']) {
            'impresa' => $cantiere->imprese(),
            'artigiano' => $cantiere->artigiani(),
            'tecnico' => $cantiere->tecnici(),
        };

        if (! $relazione->whereKey($id)->exists()) {
            throw ValidationException::withMessages([
                'assegnatario_id' => ['Questa impresa, artigiano o tecnico non è associato al cantiere.'],
            ]);
        }

        return $data;
    }

    /**
     * L'impresa da definire a cui va la lavorazione, per nome o per id.
     *
     * Il nome vince sull'id: è quello che chi compila ha davanti e può aver
     * corretto. Un nome già usato sul cantiere — maiuscole e spazi a parte —
     * è la stessa impresa, con lo stesso colore.
     *
     * @return array<string, mixed>
     */
    private function daDefinire(array $data, Gantt $gantt, ?Lavorazione $esistente, ?string $nome): array
    {
        $cantiere = $gantt->cantiere;
        $perNome = $nome !== null && $nome !== '';

        $impresa = $perNome
            ? $cantiere->impreseDaDefinire()->where('nome', $nome)->first()
            : ($data['assegnatario_id'] === null ? null : $cantiere->impreseDaDefinire()->whereKey((int) $data['assegnatario_id'])->first());

        if (! $perNome && $impresa === null) {
            throw ValidationException::withMessages([
                'assegnatario_nome' => ['Scrivi il nome dell\'impresa da definire.'],
            ]);
        }

        // A opzione spenta si tiene solo quella che la lavorazione ha già:
        // altrimenti l'opzione sarebbe aggirabile scrivendo un nome apposta.
        $giaSua = $impresa !== null
            && $esistente !== null
            && $esistente->assegnatario_type === 'da_definire'
            && (int) $esistente->assegnatario_id === (int) $impresa->id;

        if (! $gantt->imprese_da_definire && ! $giaSua) {
            throw ValidationException::withMessages([
                'assegnatario_nome' => ['Questo diagramma non accetta imprese da definire: accendile dalle opzioni del diagramma.'],
            ]);
        }

        $impresa ??= ImpresaDaDefinire::perNome($cantiere, $nome);
        $data['assegnatario_id'] = $impresa->id;

        return $data;
    }

    /**
     * L'annidamento è limitato a un livello: una sotto-lavorazione non può
     * averne altre sotto di sé, e una lavorazione con figlie non può diventare
     * a sua volta figlia di qualcun altro.
     */
    private function validaAnnidamento(array $data, ?Lavorazione $esistente): void
    {
        $parentId = $data['parent_id'] ?? null;

        if ($parentId === null) {
            return;
        }

        if ($esistente !== null && (int) $parentId === (int) $esistente->getKey()) {
            throw ValidationException::withMessages([
                'parent_id' => ['Una lavorazione non può essere figlia di sé stessa.'],
            ]);
        }

        if (Lavorazione::whereKey($parentId)->whereNotNull('parent_id')->exists()) {
            throw ValidationException::withMessages([
                'parent_id' => ['Le sotto-lavorazioni non possono avere altre sotto-lavorazioni.'],
            ]);
        }

        if ($esistente !== null && $esistente->sottoLavorazioni()->exists()) {
            throw ValidationException::withMessages([
                'parent_id' => ['Questa lavorazione ha già delle sotto-lavorazioni e non può diventarne una.'],
            ]);
        }
    }

    /**
     * Vero se far dipendere $lavorazione da $candidato chiuderebbe un anello,
     * cioè se il candidato dipende già (anche indirettamente) dalla lavorazione.
     */
    private function creerebbeCiclo(Lavorazione $lavorazione, int $candidato): bool
    {
        $obiettivo = (int) $lavorazione->getKey();
        $visitati = [];
        $coda = [$candidato];

        while ($coda !== []) {
            $id = array_shift($coda);

            if ($id === $obiettivo) {
                return true;
            }

            if (isset($visitati[$id])) {
                continue;
            }

            $visitati[$id] = true;

            $coda = array_merge($coda, DB::table('lavorazione_dipendenze')
                ->where('lavorazione_id', $id)
                ->pluck('dipende_da_id')
                ->map(fn ($v) => (int) $v)
                ->all());
        }

        return false;
    }

    // --- Serializzazione ---------------------------------------------------

    /**
     * Elenco ad albero: le sotto-lavorazioni annidate sotto il proprio padre.
     *
     * @return list<array>
     */
    private function albero(Gantt $gantt): array
    {
        $lavorazioni = $gantt->lavorazioni()
            ->with(['assegnatario', 'dipendenze:id', 'promemoria', 'preventivo.fornitore'])
            ->get();

        $perPadre = $lavorazioni->groupBy('parent_id');

        return $lavorazioni
            ->whereNull('parent_id')
            ->map(fn (Lavorazione $l) => $this->riga($l) + [
                'sotto_lavorazioni' => ($perPadre[$l->id] ?? collect())
                    ->map(fn (Lavorazione $f) => $this->riga($f))
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    private function riga(Lavorazione $lavorazione): array
    {
        $lavorazione->loadMissing(['assegnatario', 'dipendenze:id', 'promemoria', 'preventivo.fornitore']);

        return [
            'id' => $lavorazione->id,
            'gantt_id' => $lavorazione->gantt_id,
            'parent_id' => $lavorazione->parent_id,
            'nome' => $lavorazione->nome,
            'tipo' => $lavorazione->tipo,
            'data_inizio' => $lavorazione->data_inizio?->toDateString(),
            'data_fine' => $lavorazione->data_fine?->toDateString(),
            'interruzioni' => $lavorazione->interruzioniPerApi(),
            'nome_primo_tratto' => $lavorazione->nome_primo_tratto,
            'avanzamento' => $lavorazione->avanzamento,
            // Il cast decimal restituisce una stringa: al browser serve un
            // numero, o `importo * avanzamento` concatenerebbe invece di
            // moltiplicare.
            'importo' => $lavorazione->importo === null ? null : (float) $lavorazione->importo,
            // Il forfait in cui è compresa, con l'oggetto per esteso: negli
            // elenchi al posto della cifra si legge di quale accordo fa parte,
            // e un id non lo direbbe a nessuno.
            'preventivo' => $this->preventivo($lavorazione),
            'note' => $lavorazione->note,
            'confermata' => $lavorazione->confermata,
            'da_programmare' => $lavorazione->da_programmare,
            'ordine' => $lavorazione->ordine,
            'assegnatario' => $this->assegnatario($lavorazione),
            'dipende_da' => $lavorazione->dipendenze->pluck('id')->all(),
            'promemoria' => $this->promemoria($lavorazione),
        ];
    }

    /**
     * Il preventivo a forfait che copre questa lavorazione, se c'è.
     *
     * Solo quel tanto che serve a scriverlo in una riga: chi vuole i dettagli
     * dell'accordo li trova nella scheda del cantiere, dove il preventivo vive.
     *
     * @return array<string, mixed>|null
     */
    private function preventivo(Lavorazione $lavorazione): ?array
    {
        $preventivo = $lavorazione->preventivo;

        if ($preventivo === null) {
            return null;
        }

        return [
            'id' => $preventivo->id,
            'oggetto' => $preventivo->oggetto,
            'importo' => (float) $preventivo->importo,
            'fornitore' => $preventivo->nomeFornitore(),
        ];
    }

    /**
     * Il promemoria impostato sulla lavorazione, se c'è. Sta nella riga perché
     * per chi usa l'applicazione è un attributo della lavorazione, non un
     * oggetto da andare a cercare altrove.
     */
    private function promemoria(Lavorazione $lavorazione): ?array
    {
        $promemoria = $lavorazione->promemoria;

        if ($promemoria === null) {
            return null;
        }

        return [
            'notifica_il' => $promemoria->notifica_il?->toIso8601String(),
            'nota' => $promemoria->nota,
            'destinatari' => $promemoria->destinatari,
            'inviato' => $promemoria->inviato(),
        ];
    }

    /** @return array<string, string> */
    private function colori(Lavorazione $lavorazione): array
    {
        $cantiere = $lavorazione->gantt?->cantiere;

        if ($cantiere === null) {
            return [];
        }

        return $this->coloriPerCantiere[$cantiere->id] ??= $cantiere->coloriAssegnatari();
    }

    /**
     * Chi è incaricato — impresa, artigiano o tecnico — ridotto a ciò che serve
     * per disegnare: un'etichetta e il colore con cui dipingere la barra.
     */
    private function assegnatario(Lavorazione $lavorazione): ?array
    {
        $entita = $lavorazione->assegnatario;

        if ($entita === null) {
            return null;
        }

        $chiave = "{$lavorazione->assegnatario_type}:{$entita->getKey()}";

        return [
            'tipo' => $lavorazione->assegnatario_type,
            'id' => $entita->getKey(),
            // Come si chiama ognuno lo dice l'anagrafica: vedi
            // `Impresa::etichetta()`.
            'nome' => $entita->etichetta(),
            // Il colore scelto su questo cantiere vince su quello
            // dell'anagrafica: la leggibilità dipende da cosa gli sta accanto.
            'colore' => $this->colori($lavorazione)[$chiave] ?? $entita->colore,
        ];
    }
}

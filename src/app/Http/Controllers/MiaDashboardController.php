<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\Artigiano;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Impresa;
use App\Models\Gantt;
use App\Models\Lavorazione;
use App\Models\Promemoria;
use App\Models\User;
use App\Services\CreditiAggiornamento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * La pagina che risponde a «cosa devo fare adesso».
 *
 * Non è il riepilogo di un cantiere né di un modulo: è quello di **una
 * persona**, attraverso tutti i cantieri che vede. Le altre pagine sono
 * organizzate per oggetto — questo cantiere, questa impresa, questo diagramma —
 * e vanno benissimo quando si sa già dove andare. Questa serve per il momento
 * in cui non lo si sa, che è quasi sempre il primo della giornata.
 *
 * ## Cosa ci finisce e cosa no
 *
 * Solo roba **con una scadenza addosso**: documenti scaduti o obbligatori e
 * mai caricati, cose ancora da
 * fare, promemoria che stanno per arrivare, lavorazioni in ritardo. Niente
 * conteggi generali e niente grafici: un numero che non chiede un'azione
 * occupa spazio e insegna a non guardare la pagina.
 *
 * Delle cose da fare in studio si elencano per lo stesso motivo solo quelle a
 * **priorità alta**: l'elenco completo è quello della scheda del cantiere, e
 * portarlo qui trasformerebbe la risposta a «cosa faccio adesso» nell'inventario
 * di tutto l'arretrato.
 *
 * ## Solo quello che tocca a chi guarda
 *
 * Vedere un cantiere non vuol dire doverne seguire tutto. Ogni riquadro mostra
 * ciò che è **di competenza** di chi guarda: i documenti al CSP e al CSE, i
 * ritardi e le lavorazioni da programmare al responsabile del diagramma, le
 * cose da fare a chi sono assegnate (o a chi le ha scritte, finché non sono di
 * nessuno). Il calendario della settimana resta di tutti: non chiede niente, fa
 * vedere chi c'è in cantiere.
 *
 * L'unica eccezione è il **calendario dei sette giorni**, che non segnala
 * niente: fa vedere cosa si muove questa settimana su tutti i cantieri. Non è
 * un numero, è la settimana — e risponde a una domanda che dalla scheda di un
 * cantiere alla volta non si può fare.
 *
 * ## Spegnere un cantiere
 *
 * Chi segue dieci commesse ne ha quasi sempre due o tre vive e le altre ferme,
 * e una pagina con dentro tutto non si legge più. Ogni persona può quindi
 * **spegnere** i cantieri che non la riguardano adesso: la scelta è sua, sta
 * nelle preferenze dell'utente e vale su ogni dispositivo.
 *
 * **Un cantiere spento non esiste per questa pagina.** Niente calendario, cose
 * da fare, ritardi, documenti, promemoria — e niente di quello che ci verrà
 * aggiunto. All'inizio alcune scadenze restavano visibili lo stesso, con l'idea
 * che non dovessero passare inosservate; nell'uso si è visto che chi spegne un
 * cantiere lo fa proprio per non vederselo davanti, e che mezza pagina di un
 * lavoro sospeso copre quello dei cantieri vivi.
 *
 * La regola non è ripetuta riquadro per riquadro, dove il prossimo che arriva
 * se la dimenticherebbe: sta nella forma di `__invoke()`. I riquadri ricevono
 * **soltanto** `$cantieri`, che gli spenti li ha già tolti. L'elenco completo,
 * `$tutti`, serve a una cosa sola — disegnare gli interruttori — e non va
 * passato a nient'altro. **Un riquadro nuovo prende i cantieri da `$cantieri`**,
 * e non da una query sua: una query che parte da `Cantiere::visibiliA()`, o che
 * segue una relazione senza filtrare per cantiere, rimette in pagina proprio
 * quello che l'utente ha chiesto di non vedere.
 *
 * Ogni riquadro dipende dal modulo che lo alimenta: chi non ha la sicurezza non
 * vede i documenti, chi non ha il gantt non vede le lavorazioni. Le cose da
 * fare non appartengono a nessun modulo e ci sono sempre.
 */
class MiaDashboardController extends Controller
{
    /** Oltre questa finestra non è più «adesso»: è programmazione. */
    private const GIORNI_AVANTI = 7;

    /** Quanti elementi per riquadro: la pagina deve poter essere letta tutta. */
    private const PER_RIQUADRO = 15;

    public function __invoke(Request $request): JsonResponse
    {
        $utente = $request->user();
        $moduli = $utente->moduliAttivi();

        // Tutti i cantieri che questa persona vede: servono SOLO agli
        // interruttori per accenderli e spegnerli. Vedi il commento della classe.
        $tutti = Cantiere::visibiliA($utente)->attivi()->pluck('nome', 'id');
        $spenti = $this->cantieriSpenti($utente);

        // I cantieri da mostrare. È l'unico elenco che i riquadri ricevono, e
        // ogni riquadro nuovo deve partire da qui.
        $cantieri = $tutti->reject(fn (string $nome, $id) => in_array((int) $id, $spenti, true));
        $idCantieri = array_map('intval', $cantieri->keys()->all());

        // I riquadri si calcolano solo se servono: `?riquadri=` con un elenco
        // separato da virgole fa rispondere solo quelli, gli altri a null. La
        // giornata, per le sue proposte, non guarda il calendario della
        // settimana, e calcolarlo per buttarlo via la rallentava. Senza il
        // parametro la risposta resta quella intera.
        $chiesti = $request->filled('riquadri')
            ? array_map('trim', explode(',', (string) $request->query('riquadri')))
            : null;
        $serve = fn (string $riquadro) => $chiesti === null || in_array($riquadro, $chiesti, true);

        return response()->json([
            'cantieri' => $cantieri->count(),
            // L'elenco serve a disegnare gli interruttori: uno per cantiere,
            // con dentro lo stato in cui si trova adesso. È l'unico posto in cui
            // un cantiere spento compare, e compare solo per essere riacceso.
            'elenco_cantieri' => $tutti
                ->map(fn (string $nome, $id) => [
                    'id' => (int) $id,
                    'nome' => $nome,
                    'acceso' => ! in_array((int) $id, $spenti, true),
                    // La scelta dei cantieri mette i preferiti in cima.
                    'preferito' => in_array((int) $id, $this->cantieriPreferiti($utente), true),
                ])
                ->values()
                ->all(),
            'documenti' => $serve('documenti') && in_array('sicurezza', $moduli, true)
                ? $this->documenti($this->cantieriCoordinati($utente, $idCantieri))
                : null,
            // I crediti di aggiornamento del coordinatore. È l'unico riquadro
            // che non parte da `$cantieri`, e non per eccezione alla regola:
            // non parla di nessun cantiere ma di chi guarda, e spegnere un
            // cantiere non cambia di un giorno la scadenza dei suoi corsi.
            'aggiornamento' => $serve('aggiornamento') && in_array('aggiornamento', $moduli, true)
                ? $this->aggiornamento($utente)
                : null,
            // I preferiti, per i collegamenti rapidi in cima alla pagina. Passano
            // dallo stesso elenco di tutto il resto: un cantiere nascosto non
            // compare nemmeno se è fra i preferiti (vedi il commento in testa).
            'preferiti' => $cantieri
                ->filter(fn (string $nome, $id) => in_array((int) $id, $this->cantieriPreferiti($utente), true))
                ->map(fn (string $nome, $id) => ['id' => (int) $id, 'nome' => $nome])
                ->values()
                ->all(),
            'da_fare' => $serve('da_fare') ? $this->daFare($utente, $idCantieri, $cantieri) : null,
            'promemoria' => $serve('promemoria') ? $this->promemoria($utente, $idCantieri) : null,
            'lavorazioni' => $serve('lavorazioni') && in_array('gantt', $moduli, true)
                ? $this->lavorazioni($idCantieri, $utente)
                : null,
            'da_programmare' => $serve('da_programmare') && in_array('gantt', $moduli, true)
                ? $this->daProgrammare($idCantieri, $cantieri, $utente)
                : null,
            'settimana' => $serve('settimana') && in_array('gantt', $moduli, true)
                ? $this->settimana($idCantieri, $cantieri)
                : null,
            // Le scelte che l'utente ha fatto su questa pagina viaggiano con i
            // dati: l'interruttore dev'essere già nella posizione giusta al
            // primo disegno, non spostarcisi dopo una seconda richiesta.
            'preferenze' => [
                'mostra_lavorazioni_in_ritardo' => $this->mostraRitardi($utente),
                'cantieri_spenti' => $spenti,
                'cantieri_preferiti' => $this->cantieriPreferiti($utente),
            ],
        ]);
    }

    /**
     * I crediti di aggiornamento, solo quando c'è qualcosa da fare: sotto
     * quota adesso, o una scopertura entro il preavviso. Un saldo in regola
     * per i prossimi due anni non chiede niente, e sta nella sua pagina.
     */
    private function aggiornamento(User $utente): ?array
    {
        $crediti = app(CreditiAggiornamento::class);
        $conto = $crediti->perUtente($utente);

        if (! $crediti->daSegnalare($conto)) {
            return null;
        }

        return [
            'quota' => $conto['quota'],
            'saldo' => $conto['saldo'],
            'in_regola' => $conto['in_regola'],
            'sotto_dal' => $conto['sotto_dal'],
            'mancano' => $conto['mancano'],
            'prossima' => $conto['prossima'],
        ];
    }

    /**
     * I cantieri di cui questa persona è coordinatore della sicurezza.
     *
     * Le scadenze dei documenti sono il lavoro del **CSP e del CSE**, e di
     * nessun altro. Il direttore lavori vede lo stesso cantiere — spesso glielo
     * condivide proprio il coordinatore — ma un DURC scaduto non è una cosa che
     * tocca a lui sistemare, e trovarselo in cima alla pagina di «cosa devo
     * fare adesso» gli insegnerebbe soltanto a non guardarla. Chi i documenti
     * li deve vedere tutti ha la pagina Scadenze documenti.
     *
     * Solo fra i cantieri che vede e che sono attivi: essere indicato come CSE
     * su una commessa che non gli è stata condivisa non gli apre i documenti di
     * quella commessa — la figura dice chi è, la condivisione cosa può leggere.
     *
     * La regola di chi coordina sta sul cantiere (`Cantiere::coordinatiDa`), non
     * qui: se la fa anche la pagina delle scadenze, e due copie della stessa
     * domanda prima o poi rispondono in modo diverso.
     *
     * @param  array<int, int>  $idCantieri
     * @return list<int>
     */
    private function cantieriCoordinati(User $utente, array $idCantieri): array
    {
        if ($idCantieri === []) {
            return [];
        }

        return Cantiere::query()
            ->whereIn('id', $idCantieri)
            ->coordinatiDa($utente)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Documenti scaduti e in scadenza dei cantieri che questa persona coordina.
     *
     * Solo quelli caricati **su** un cantiere, che sono gli stessi che mostra
     * la checklist della sicurezza. Quelli dell'anagrafica senza cantiere — la
     * visura di un'impresa caricata dalla sua scheda — non stanno su nessun
     * cantiere, quindi non stanno nemmeno fra quelli che uno coordina: si
     * trovano nella pagina Scadenze documenti.
     *
     * @param  list<int>  $idCantieri  i cantieri coordinati
     * @return array<string, mixed>
     */
    private function documenti(array $idCantieri): array
    {
        if ($idCantieri === []) {
            return ['scaduti' => [], 'in_scadenza' => [], ...$this->mancanti([])];
        }

        $query = Document::query()
            ->whereNotNull('data_scadenza')
            // La stessa finestra con cui la checklist del cantiere colora i
            // puntini: la costante sta sul documento, così le due schermate non
            // possono più divergere. Vedi `Document::GIORNI_PREAVVISO`.
            ->where('data_scadenza', '<=', now()->addDays(Document::GIORNI_PREAVVISO)->toDateString())
            // Solo l'**ultimo** documento di ogni tipo per ogni entità: un DURC
            // sostituito da uno nuovo non è più una scadenza di nessuno, e
            // lasciarlo qui vorrebbe dire che chi rinnova i documenti vede la
            // riga rossa restare finché non va a cancellare a mano il vecchio —
            // che invece si tiene apposta, perché è la storia dell'impresa.
            //
            // È la stessa regola della checklist del cantiere, che prende «il
            // documento più recente del tipo richiesto»: le due schermate
            // devono dire la stessa cosa, o una smentisce l'altra.
            ->whereNotExists(fn ($q) => $q
                ->selectRaw('1')
                ->from('documents as successivo')
                ->whereColumn('successivo.documentable_type', 'documents.documentable_type')
                ->whereColumn('successivo.documentable_id', 'documents.documentable_id')
                ->whereColumn('successivo.document_type_id', 'documents.document_type_id')
                // Alla stessa granularità con cui li guarda la checklist: un
                // DURC caricato sul cantiere A non parla per il cantiere B.
                ->where(fn ($q2) => $q2
                    ->whereColumn('successivo.cantiere_id', 'documents.cantiere_id')
                    ->orWhere(fn ($q3) => $q3
                        ->whereNull('successivo.cantiere_id')
                        ->whereNull('documents.cantiere_id')))
                // Gli allegati liberi non hanno un tipo e non si sostituiscono
                // a vicenda: ognuno è un file a sé, e restano tutti.
                ->whereNotNull('documents.document_type_id')
                // Il pareggio si rompe sull'id: `created_at` ha la precisione
                // del secondo, e due caricamenti nello stesso secondo
                // sarebbero altrimenti ciascuno «non il più recente»
                // dell'altro — e sparirebbero tutti e due.
                ->where(fn ($q2) => $q2
                    ->whereColumn('successivo.created_at', '>', 'documents.created_at')
                    ->orWhere(fn ($q3) => $q3
                        ->whereColumn('successivo.created_at', '=', 'documents.created_at')
                        ->whereColumn('successivo.id', '>', 'documents.id'))))
            ->whereIn('cantiere_id', $idCantieri)
            // Niente scadenze di chi è **spento su quel cantiere**. Un'impresa
            // che ha finito resta associata — è la storia di chi ci ha
            // lavorato, e le lavorazioni e i verbali la nominano — ma i suoi
            // documenti non chiedono più niente a nessuno.
            //
            // Il confronto è su `cantiere_id`, che qui c'è sempre: arrivano
            // solo documenti caricati su un cantiere coordinato.
            ->whereNotExists(fn ($q) => $this->associazioneSpenta($q, 'cantiere_impresa', 'impresa_id', 'impresa'))
            ->whereNotExists(fn ($q) => $this->associazioneSpenta($q, 'cantiere_artigiano', 'artigiano_id', 'artigiano'))
            ->with(['documentType:id,nome', 'cantiere:id,nome', 'documentable'])
            ->orderBy('data_scadenza');

        $documenti = $query->limit(self::PER_RIQUADRO * 2)->get();
        $oggi = now()->startOfDay();

        return [
            'scaduti' => $documenti
                ->filter(fn (Document $d) => $d->data_scadenza->lt($oggi))
                ->take(self::PER_RIQUADRO)
                ->map(fn (Document $d) => $this->documento($d))
                ->values()
                ->all(),
            'in_scadenza' => $documenti
                ->filter(fn (Document $d) => $d->data_scadenza->gte($oggi))
                ->take(self::PER_RIQUADRO)
                ->map(fn (Document $d) => $this->documento($d))
                ->values()
                ->all(),
            ...$this->mancanti($idCantieri),
        ];
    }

    /**
     * I documenti obbligatori che nessuno ha ancora caricato, sui cantieri
     * coordinati.
     *
     * Solo quelli di **imprese e artigiani attivi in cantiere**. Chi ha finito
     * resta associato, ma non gli si chiede più niente: è la stessa regola
     * delle scadenze qui sopra. I documenti del cantiere stesso restano fuori
     * perché sono il lavoro del coordinatore, non qualcosa da chiedere ad altri.
     *
     * «Mancante» vuol dire quello che vuol dire nella checklist del cantiere:
     * un tipo obbligatorio senza nessun documento di quel tipo caricato per
     * quell'entità **su quel cantiere** (vedi `Document::statoPerTipo`). Uno
     * scaduto non è mancante, e sta già fra gli scaduti.
     *
     * Si raggruppano per impresa o artigiano, una riga per ognuno con i
     * documenti che gli mancano. A un'impresa appena entrata ne mancano
     * facilmente sei, e sei righe con lo stesso nome coprirebbero tutto il
     * resto.
     *
     * Bastano tre query, qualunque sia il numero dei cantieri: tipi
     * obbligatori, associazioni attive, documenti caricati. Il confronto si fa
     * in memoria.
     *
     * @param  list<int>  $idCantieri  i cantieri coordinati
     * @return array{mancanti: list<array<string, mixed>>, mancanti_totale: int, mancanti_entita: int}
     */
    private function mancanti(array $idCantieri): array
    {
        $vuoto = ['mancanti' => [], 'mancanti_totale' => 0, 'mancanti_entita' => 0];

        if ($idCantieri === []) {
            return $vuoto;
        }

        $tipi = DocumentType::query()
            ->where('obbligatorio', true)
            ->whereIn('scope', [DocumentType::SCOPE_IMPRESA, DocumentType::SCOPE_ARTIGIANO])
            ->orderBy('ordine')
            ->get(['id', 'nome', 'scope'])
            ->groupBy('scope');

        if ($tipi->isEmpty()) {
            return $vuoto;
        }

        // Chi c'è e lavora, per cantiere. Un `attivo` nullo vale acceso, come
        // nella checklist: le righe più vecchie della colonna non l'avevano.
        $associazioni = collect();
        foreach (['impresa' => 'cantiere_impresa', 'artigiano' => 'cantiere_artigiano'] as $tipo => $pivot) {
            DB::table($pivot)
                ->whereIn('cantiere_id', $idCantieri)
                ->where(fn ($q) => $q->where('attivo', true)->orWhereNull('attivo'))
                ->get(['cantiere_id', "{$tipo}_id as entita_id"])
                ->each(fn ($r) => $associazioni->push([
                    'tipo' => $tipo,
                    'cantiere_id' => (int) $r->cantiere_id,
                    'entita_id' => (int) $r->entita_id,
                ]));
        }

        if ($associazioni->isEmpty()) {
            return $vuoto;
        }

        $caricati = Document::query()
            ->whereIn('cantiere_id', $idCantieri)
            ->whereIn('documentable_type', ['impresa', 'artigiano'])
            ->whereNotNull('document_type_id')
            ->get(['cantiere_id', 'documentable_type', 'documentable_id', 'document_type_id'])
            ->map(fn (Document $d) => "{$d->cantiere_id}|{$d->documentable_type}|{$d->documentable_id}|{$d->document_type_id}")
            ->flip();

        $righe = $associazioni
            ->map(function (array $a) use ($tipi, $caricati) {
                $mancano = $tipi->get($a['tipo'], collect())
                    ->reject(fn (DocumentType $t) => $caricati->has("{$a['cantiere_id']}|{$a['tipo']}|{$a['entita_id']}|{$t->id}"))
                    ->pluck('nome')
                    ->values()
                    ->all();

                return $a + ['documenti' => $mancano];
            })
            ->filter(fn (array $a) => $a['documenti'] !== []);

        if ($righe->isEmpty()) {
            return $vuoto;
        }

        // I nomi in due query, una per anagrafica, invece che uno per riga.
        $nomi = [
            'impresa' => Impresa::query()->whereIn('id', $righe->where('tipo', 'impresa')->pluck('entita_id'))->get()->keyBy('id'),
            'artigiano' => Artigiano::query()->whereIn('id', $righe->where('tipo', 'artigiano')->pluck('entita_id'))->get()->keyBy('id'),
        ];
        $nomiCantieri = Cantiere::query()->whereIn('id', $righe->pluck('cantiere_id')->unique())->pluck('nome', 'id');

        $elenco = $righe
            ->map(fn (array $a) => [
                'tipo' => $a['tipo'],
                'di' => $nomi[$a['tipo']]->get($a['entita_id'])?->etichetta() ?? '—',
                // Serve al nome per aprire la scheda con i recapiti: e' l'impresa
                // a cui quel documento va chiesto.
                'di_id' => $a['entita_id'],
                'cantiere' => $nomiCantieri->get($a['cantiere_id']),
                'cantiere_id' => $a['cantiere_id'],
                'documenti' => $a['documenti'],
            ])
            // Per cantiere e poi per nome: le righe dello stesso cantiere
            // vicine, perché si sistemano insieme aprendo la sua checklist.
            ->sortBy(fn (array $r) => mb_strtolower("{$r['cantiere']}\0{$r['di']}"))
            ->values();

        return [
            'mancanti' => $elenco->take(self::PER_RIQUADRO)->all(),
            'mancanti_totale' => $elenco->sum(fn (array $r) => count($r['documenti'])),
            'mancanti_entita' => $elenco->count(),
        ];
    }

    /**
     * «Questo documento è di un'entità spenta su questo cantiere».
     *
     * Una sola forma per imprese e artigiani: le due tabelle pivot sono
     * uguali a meno del nome della colonna, e scriverla due volte vorrebbe
     * dire correggerla due volte.
     *
     * @param  \Illuminate\Database\Query\Builder  $q
     */
    private function associazioneSpenta($q, string $pivot, string $colonna, string $tipo): void
    {
        $q->selectRaw('1')
            ->from($pivot)
            ->where('documents.documentable_type', $tipo)
            ->whereColumn($pivot.'.'.$colonna, 'documents.documentable_id')
            ->whereColumn($pivot.'.cantiere_id', 'documents.cantiere_id')
            ->where($pivot.'.attivo', false);
    }

    /** @return array<string, mixed> */
    private function documento(Document $documento): array
    {
        $entita = $documento->documentable;

        return [
            'id' => $documento->id,
            'titolo' => $documento->titolo ?: ($documento->documentType?->nome ?? 'documento'),
            'di' => $entita?->etichetta(),
            // Tipo e id dell'anagrafica a cui il documento appartiene: rendono
            // apribile il nome. Un documento del cantiere non ne ha — la sua
            // scheda e' la pagina del cantiere, che e' gia' un clic accanto.
            'di_tipo' => $documento->documentable_type === 'cantiere' ? null : $documento->documentable_type,
            'di_id' => $documento->documentable_type === 'cantiere' ? null : $documento->documentable_id,
            'cantiere' => $documento->cantiere?->nome,
            'cantiere_id' => $documento->cantiere_id,
            'data_scadenza' => $documento->data_scadenza?->toDateString(),
            'giorni' => (int) now()->startOfDay()->diffInDays($documento->data_scadenza, false),
        ];
    }

    /**
     * Le cose da fare aperte, di studio e di cantiere.
     *
     * Quelle di studio per esteso — sono le cose che si fanno **da qui**, e
     * questa pagina si guarda alla scrivania — e quelle di cantiere contate:
     * servono sul posto, e da qui basta sapere quante ce ne sono e dove.
     *
     * ## Le alte aperte, le medie ripiegate
     *
     * Le voci a **priorità alta** si elencano e basta: questa pagina esiste per
     * rispondere a «cosa devo fare adesso», e sono loro la risposta.
     *
     * Quelle a **priorità media** arrivano anche loro, ma in un elenco a parte
     * che l'interfaccia tiene chiuso. Prima erano solo un numero, e un numero
     * costringeva ad aprire il cantiere per sapere di cosa parlava: adesso si
     * leggono da qui, al prezzo di un clic, senza però contendere lo spazio a
     * quelle urgenti — che è il motivo per cui erano state escluse.
     *
     * Le **basse** restano un conteggio. Sono quelle da fare quando capita: un
     * elenco, anche ripiegato, direbbe che c'è da decidere qualcosa.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<string, mixed>
     */
    private function daFare(User $utente, array $idCantieri, $nomiCantieri): array
    {
        $aperte = CosaDaFare::query()
            ->whereIn('cantiere_id', $idCantieri)
            ->daFare()
            // Solo quelle che toccano a chi guarda: le sue, e quelle che ha
            // scritto lui senza ancora darle a nessuno. Quelle di un collega
            // stanno nella scheda del cantiere e nel kanban, non in cima alla
            // pagina di chi non le deve fare.
            ->diCompetenzaDi($utente)
            // Le voci rinviate a una data futura non ci sono, e non ci sono
            // nemmeno come numero: «nascondi fino al» vuol dire che fino a quel
            // giorno non se ne parla, e un conteggio in pagina sarebbe un modo
            // di parlarne. Tornano da sole quel giorno.
            ->visibili()
            ->with('autore:id,name', 'incaricato:id,name', 'etichette')
            ->orderBy('created_at')
            ->get();

        $studio = $aperte->where('ambito', CosaDaFare::STUDIO);
        $cantiere = $aperte->where('ambito', CosaDaFare::CANTIERE);

        // Chi aspetta una risposta esce dalle priorità: non è roba che si può
        // fare adesso, e lasciarla fra le urgenti vorrebbe dire rileggere ogni
        // giorno una voce su cui non si può fare niente. Resta in pagina, in
        // un elenco suo, perché «da quanto aspetta» è la domanda che prima o
        // poi fa prendere il telefono.
        $attesa = $studio->filter(fn (CosaDaFare $c) => $c->isInAttesa());
        $studio = $studio->reject(fn (CosaDaFare $c) => $c->isInAttesa());

        // Il filtro si fa qui e non in SQL: le voci aperte dei cantieri
        // visibili sono già state lette per contare quelle di cantiere, e una
        // seconda query direbbe la stessa cosa pagandola due volte.
        $urgenti = $studio->where('priorita', CosaDaFare::ALTA);
        $medie = $studio->where('priorita', CosaDaFare::MEDIA);
        // Tutto quello che non è alto né medio: le basse, e qualunque priorità
        // dovesse arrivare un domani. Scritto per differenza e non con un
        // `where` sulla bassa, perché una voce senza priorità sparirebbe dalla
        // pagina senza che nessuno se ne accorga.
        $basse = $studio->whereNotIn('priorita', [CosaDaFare::ALTA, CosaDaFare::MEDIA]);

        return [
            'studio' => $this->vociDaFare($urgenti, $nomiCantieri),
            'studio_totale' => $urgenti->count(),
            // Medie e basse hanno la stessa forma delle alte perché
            // l'interfaccia le disegna con lo stesso elenco: cambia dove
            // stanno — ripiegate invece che aperte — non cosa sono.
            'studio_medie' => $this->vociDaFare($medie, $nomiCantieri),
            'studio_medie_totale' => $medie->count(),
            'studio_basse' => $this->vociDaFare($basse, $nomiCantieri),
            'studio_basse_totale' => $basse->count(),
            // In attesa di riscontro: fuori dalle priorità, in un elenco suo.
            'studio_attesa' => $this->vociDaFare($attesa, $nomiCantieri),
            'studio_attesa_totale' => $attesa->count(),
            // Di quelle di cantiere basta sapere quante e su quali cantieri:
            // l'elenco vero si legge sul posto, dalla scheda del cantiere.
            // Anche qui chi aspetta un riscontro si conta a parte: il numero
            // in pagina deve dire quante cose si possono fare andando là.
            'cantiere_totale' => $cantiere->reject(fn (CosaDaFare $c) => $c->isInAttesa())->count(),
            'cantiere_attesa' => $cantiere->filter(fn (CosaDaFare $c) => $c->isInAttesa())->count(),
            'cantiere_per_cantiere' => $cantiere
                ->reject(fn (CosaDaFare $c) => $c->isInAttesa())
                ->groupBy('cantiere_id')
                ->map(fn ($voci, $id) => [
                    'cantiere_id' => $id,
                    'cantiere' => $nomiCantieri[$id] ?? null,
                    'quante' => $voci->count(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Le voci di un elenco di cose da fare, nella forma che usa la pagina.
     *
     * Alte e medie si disegnano con lo stesso elenco e devono quindi avere lo
     * stesso contenuto: due mappature gemelle divergerebbero alla prima volta
     * che si aggiunge un campo a una sola delle due.
     *
     * @param  \Illuminate\Support\Collection<int, CosaDaFare>  $voci
     * @param  \Illuminate\Support\Collection<int, string>  $nomiCantieri
     * @return list<array<string, mixed>>
     */
    private function vociDaFare($voci, $nomiCantieri): array
    {
        return $voci->take(self::PER_RIQUADRO)->map(fn (CosaDaFare $c) => [
            'id' => $c->id,
            'testo' => $c->testo,
            'priorita' => $c->priorita,
            'cantiere' => $nomiCantieri[$c->cantiere_id] ?? null,
            'cantiere_id' => $c->cantiere_id,
            'autore' => $c->autore?->name,
            'incaricato' => $c->incaricato?->name,
            'creata_il' => $c->created_at?->toIso8601String(),
            // Da quando aspetta un riscontro, per chi sta nell'elenco apposta.
            'in_attesa_dal' => $c->in_attesa_dal?->toIso8601String(),
            // Che genere di lavoro è: qui più che altrove, perché questa
            // pagina si guarda per scegliere cosa fare adesso, e una
            // telefonata e un disegno non si scelgono allo stesso modo.
            'etichette' => $c->etichette->map(fn ($e) => [
                'id' => $e->id,
                'nome' => $e->nome,
                'icona' => $e->icona,
                'colore' => $e->colore,
            ])->all(),
        ])->values()->all();
    }

    /**
     * I promemoria che stanno per arrivare e di cui questo utente è
     * destinatario.
     *
     * Il criterio è lo stesso che usa il dispatcher: chi l'ha scritto lo riceve
     * sempre, e se è rivolto al cantiere lo ricevono tutti quelli con cui è
     * condiviso. Duplicare quella regola qui sarebbe un modo per farle divergere
     * — questa query è la sua traduzione in SQL, e va cambiata insieme.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<int, array<string, mixed>>
     */
    private function promemoria(User $utente, array $idCantieri): array
    {
        return Promemoria::query()
            ->whereNull('inviato_il')
            ->where('notifica_il', '>=', now())
            // Il cantiere prima di tutto, anche per i promemoria scritti da sé:
            // prima quel ramo non guardava il cantiere, e un promemoria messo
            // su un cantiere spento — o archiviato — restava in pagina.
            ->whereHas('lavorazione.gantt', fn ($q) => $q->whereIn('cantiere_id', $idCantieri))
            ->where(fn ($q) => $q
                ->where('creato_da', $utente->id)
                ->orWhere('destinatari', Promemoria::DESTINATARI_CANTIERE))
            ->with('lavorazione.gantt.cantiere:id,nome')
            ->orderBy('notifica_il')
            ->limit(self::PER_RIQUADRO)
            ->get()
            ->map(fn (Promemoria $p) => [
                'id' => $p->id,
                'lavorazione' => $p->lavorazione?->nome,
                'cantiere' => $p->lavorazione?->gantt?->cantiere?->nome,
                'cantiere_id' => $p->lavorazione?->gantt?->cantiere?->id,
                'notifica_il' => $p->notifica_il?->toIso8601String(),
                'nota' => $p->nota,
            ])
            ->all();
    }

    /**
     * Le lavorazioni segnate «da programmare»: quelle che aspettano una
     * decisione prima di poter avere una data.
     *
     * Non sono un ritardo e non sono una scadenza: sono le cose che restano
     * ferme finché qualcuno non decide — il preventivo che non arriva, la
     * pratica da presentare, il committente che deve scegliere i serramenti.
     * Dentro al diagramma nessuno se le ricorda, perché lì si guarda cosa
     * comincia adesso; qui chiedono la decisione che aspettano.
     *
     * In ordine di cantiere e di nome: non hanno una data con cui ordinarle —
     * è proprio quello che manca.
     *
     * @param  list<int>  $idCantieri
     * @return array<int, array<string, mixed>>
     */
    private function daProgrammare(array $idCantieri, $nomiCantieri, User $utente): array
    {
        if ($idCantieri === []) {
            return [];
        }

        return Lavorazione::query()
            ->where('da_programmare', true)
            // Solo dai programmi di cui risponde: vedi `lavorazioni()`.
            ->whereHas('gantt', fn ($q) => $q->whereIn('cantiere_id', $idCantieri)->diCuiRisponde($utente))
            ->with('gantt:id,cantiere_id,nome')
            ->orderBy('nome')
            ->limit(self::PER_RIQUADRO)
            ->get()
            ->map(fn (Lavorazione $l) => [
                'id' => $l->id,
                'nome' => $l->nome,
                'cantiere' => $nomiCantieri[$l->gantt?->cantiere_id] ?? null,
                'cantiere_id' => $l->gantt?->cantiere_id,
                'gantt' => $l->gantt?->nome,
                // Se una data ce l'ha, è una da rivedere: dirlo evita di
                // riaprirla per scoprire che c'era.
                'data_inizio' => $l->data_inizio?->toDateString(),
                'data_fine' => $l->data_fine?->toDateString(),
                'note' => $l->note,
            ])
            ->sortBy(fn (array $r) => [$r['cantiere'] ?? '', $r['nome']])
            ->values()
            ->all();
    }

    /**
     * Lavorazioni in ritardo e in partenza.
     *
     * Solo dai diagrammi a **date reali**: in uno a giorni relativi le date
     * sono un'ancora convenzionale, e confrontarle con oggi direbbe che tutto
     * il piano è in ritardo dal 2000.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<string, mixed>
     */
    private function lavorazioni(array $idCantieri, User $utente): array
    {
        // Solo dai programmi di cui chi guarda **risponde** (vedi
        // `Gantt::diCuiRisponde`). Il coordinatore vede il cantiere e il suo
        // programma lavori, ma i ritardi di un programma che non ha scritto non
        // sono una cosa che tocca a lui rimettere in pari: in cima alla sua
        // pagina coprirebbero le scadenze che invece sono sue. Il calendario
        // della settimana resta di tutti — sapere chi c'è in cantiere serve
        // anche a lui.
        $suoi = fn ($q) => $q->whereIn('cantiere_id', $idCantieri)
            ->where('scala', Gantt::SCALA_REALE)
            ->diCuiRisponde($utente);
        $oggi = now()->startOfDay()->toDateString();

        // Chi lavora su piani lunghi si ritrova una coda di lavorazioni scadute
        // che conosce a memoria, e che copre quello che sta per succedere: può
        // spegnerle. La query non parte nemmeno, invece di scaricare righe da
        // buttare.
        $inRitardo = $this->mostraRitardi($utente)
            ? Lavorazione::query()
                ->whereHas('gantt', $suoi)
                ->datate()
                ->where('confermata', true)
                ->where('data_fine', '<', $oggi)
                ->where('avanzamento', '<', 100)
                ->with('gantt.cantiere:id,nome')
                ->orderBy('data_fine')
                ->limit(self::PER_RIQUADRO)
                ->get()
            : collect();

        // Le lavorazioni che stanno per cominciare non sono più qui: le mostra il
        // calendario dei sette giorni, che dice anche *quando* invece di «fra
        // tre giorni». Elencarle due volte allungava la pagina senza aggiungere
        // niente.
        return [
            'in_ritardo' => $inRitardo->map(fn (Lavorazione $l) => $this->lavorazione($l, $l->data_fine))->all(),
        ];
    }

    /**
     * I prossimi sette giorni, un elenco per giorno.
     *
     * Non è il calendario di un cantiere: è quello di **una persona**, e mette
     * insieme tutte le lavorazioni in corso sui cantieri che vede. È la
     * risposta a «questa settimana cosa si muove», che dalla scheda di un
     * cantiere alla volta non si ottiene.
     *
     * Una lavorazione compare in **ogni giorno che occupa**, non solo il primo:
     * un intonaco che dura cinque giorni è qualcosa che accade mercoledì tanto
     * quanto lunedì.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<string, mixed>
     */
    private function settimana(array $idCantieri, $nomiCantieri): array
    {
        $dal = now()->startOfDay();
        $al = $dal->copy()->addDays(self::GIORNI_AVANTI - 1);

        $lavorazioni = Lavorazione::query()
            ->whereHas('gantt', fn ($q) => $q
                ->whereIn('cantiere_id', $idCantieri)
                ->where('scala', Gantt::SCALA_REALE))
            ->datate()
            // Si sovrappone alla settimana: comincia prima della fine e finisce
            // dopo l'inizio. Prendere solo quelle che *cominciano* nel periodo
            // perderebbe tutto ciò che è già in corso.
            ->where('data_inizio', '<=', $al->toDateString())
            ->where('data_fine', '>=', $dal->toDateString())
            ->with('gantt.cantiere:id,nome', 'assegnatario')
            ->orderBy('data_inizio')
            ->get();

        $colori = $this->coloriPerCantiere($lavorazioni->pluck('gantt.cantiere_id')->unique()->filter()->all());

        $giorni = [];

        for ($i = 0; $i < self::GIORNI_AVANTI; $i++) {
            $giorno = $dal->copy()->addDays($i);

            // Dentro le date e fuori dalle pause: una lavorazione interrotta
            // quella settimana non sta succedendo, e chi guarda il calendario
            // ci andrebbe a cercare un'impresa che non c'è.
            $delGiorno = $lavorazioni->filter(fn (Lavorazione $l) => $l->lavoraIl($giorno));

            $giorni[] = [
                'data' => $giorno->toDateString(),
                'oggi' => $i === 0,
                // Sabato e domenica si distinguono: una lavorazione prevista di
                // domenica è quasi sempre una data da correggere.
                'festivo' => in_array($giorno->dayOfWeek, [0, 6], true),
                'lavorazioni' => $delGiorno->map(fn (Lavorazione $l) => $this->voceSettimana($l, $giorno, $colori, $nomiCantieri))
                    ->values()
                    ->all(),
            ];
        }

        return ['giorni' => $giorni, 'totale' => $lavorazioni->count()];
    }

    /** @return array<string, mixed> */
    private function voceSettimana(Lavorazione $l, $giorno, array $colori, $nomiCantieri): array
    {
        $cantiereId = $l->gantt?->cantiere_id;
        $chiave = "{$l->assegnatario_type}:{$l->assegnatario_id}";

        // Il pezzo che cade quel giorno, se la lavorazione interrotta gliene ha
        // dato uno: «Ponteggio · smontaggio» dice cosa succede in cantiere.
        $data = $giorno->toDateString();
        $tratto = collect($l->tratti())->first(
            fn (array $t) => $data >= $t['dal']->toDateString() && $data <= $t['al']->toDateString()
        );

        return [
            'id' => $l->id,
            'nome' => $l->nome.(($tratto['nome'] ?? null) === null ? '' : " · {$tratto['nome']}"),
            'milestone' => $l->isMilestone(),
            'confermata' => (bool) $l->confermata,
            'cantiere' => $nomiCantieri[$cantiereId] ?? null,
            'cantiere_id' => $cantiereId,
            'colore' => $colori[$cantiereId][$chiave] ?? $l->assegnatario?->colore,
            'assegnatario' => $l->assegnatario?->etichetta(),
            // Comincia o finisce proprio in questo giorno: sono i due momenti in
            // cui bisogna esserci.
            'comincia' => $l->data_inizio->isSameDay($giorno),
            'finisce' => $l->data_fine->isSameDay($giorno),
        ];
    }

    /**
     * I colori degli assegnatari, per cantiere.
     *
     * `Cantiere::coloriAssegnatari()` fa lo stesso lavoro ma per un cantiere
     * alla volta, e qui i cantieri sono tutti quelli dell'utente: due query
     * invece di due per cantiere. Il colore del pivot vince su quello
     * dell'anagrafica — è la stessa regola, perché la stessa impresa può avere
     * un colore diverso su due cantieri.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<int, array<string, string|null>>
     */
    private function coloriPerCantiere(array $idCantieri): array
    {
        if ($idCantieri === []) {
            return [];
        }

        $mappa = [];

        $imprese = DB::table('cantiere_impresa')
            ->join('imprese', 'imprese.id', '=', 'cantiere_impresa.impresa_id')
            ->whereIn('cantiere_impresa.cantiere_id', $idCantieri)
            ->get(['cantiere_impresa.cantiere_id', 'cantiere_impresa.impresa_id',
                'cantiere_impresa.colore as colore_pivot', 'imprese.colore']);

        foreach ($imprese as $riga) {
            $mappa[$riga->cantiere_id]["impresa:{$riga->impresa_id}"] = $riga->colore_pivot ?: $riga->colore;
        }

        $artigiani = DB::table('cantiere_artigiano')
            ->join('artigiani', 'artigiani.id', '=', 'cantiere_artigiano.artigiano_id')
            ->whereIn('cantiere_artigiano.cantiere_id', $idCantieri)
            ->get(['cantiere_artigiano.cantiere_id', 'cantiere_artigiano.artigiano_id',
                'cantiere_artigiano.colore as colore_pivot', 'artigiani.colore']);

        foreach ($artigiani as $riga) {
            $mappa[$riga->cantiere_id]["artigiano:{$riga->artigiano_id}"] = $riga->colore_pivot ?: $riga->colore;
        }

        return $mappa;
    }

    /**
     * I cantieri che questa persona ha spento sulla propria dashboard.
     *
     * Si conservano gli **spenti** e non gli accesi: così un cantiere condiviso
     * domani compare da solo, invece di restare invisibile finché qualcuno non
     * si accorge che manca. Vedi `PreferenzeController`.
     *
     * @return array<int, int>
     */
    /** I cantieri che questa persona ha messo fra i preferiti. */
    private function cantieriPreferiti(User $utente): array
    {
        $preferiti = $utente->preferenza('cantieri_preferiti', []);

        return is_array($preferiti) ? array_values(array_map('intval', $preferiti)) : [];
    }

    private function cantieriSpenti(User $utente): array
    {
        $spenti = $utente->preferenza('cantieri_spenti', []);

        return is_array($spenti) ? array_values(array_map('intval', $spenti)) : [];
    }

    /**
     * Le lavorazioni passate e non finite si vedono per impostazione
     * predefinita: nasconderle di default vorrebbe dire decidere per l'utente
     * che il ritardo non è un problema.
     */
    private function mostraRitardi(User $utente): bool
    {
        return (bool) $utente->preferenza('mostra_lavorazioni_in_ritardo', true);
    }

    /** @return array<string, mixed> */
    private function lavorazione(Lavorazione $l, $data): array
    {
        return [
            'id' => $l->id,
            'nome' => $l->nome,
            'milestone' => $l->isMilestone(),
            'avanzamento' => $l->avanzamento,
            'cantiere' => $l->gantt?->cantiere?->nome,
            'cantiere_id' => $l->gantt?->cantiere?->id,
            'data' => $data?->toDateString(),
            'giorni' => (int) now()->startOfDay()->diffInDays($data, false),
        ];
    }
}

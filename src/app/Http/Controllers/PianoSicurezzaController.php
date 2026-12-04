<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Gantt;
use App\Models\Lavorazione;
use App\Models\User;
use App\Models\PianoSicurezza;
use App\Models\RevisionePiano;
use App\Models\VoceLibreria;
use App\Models\VocePiano;
use App\Services\ComposizionePiano;
use App\Services\TimbroTecnico;
use App\Services\InquadramentoArea;
use App\Services\StampaPiano;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Il PSC e il fascicolo dell'opera di un cantiere (modulo psc).
 *
 * Le rotte stanno sotto `module:psc`, che controlla chi guarda; qui si
 * controlla il resto: il cantiere si vede, il cantiere usa il modulo, e per
 * scrivere serve la capacità `sicurezza` sul cantiere — la stessa dei
 * sopralluoghi. Il direttore lavori il piano lo legge, il coordinatore lo
 * scrive.
 *
 * Le voci (lavorazioni del PSC, interventi del fascicolo) arrivano copiate da
 * tre posti: la libreria dello studio, il piano di un altro cantiere, o da
 * zero. Vedi VocePiano per il perché della copia.
 */
class PianoSicurezzaController extends Controller
{
    public function __construct(
        private readonly ComposizionePiano $composizione,
        private readonly StampaPiano $stampa,
    ) {}

    public function show(Request $request, Cantiere $cantiere, string $tipo): JsonResponse
    {
        $this->assicuraTipo($tipo);
        $this->assicuraAccesso($cantiere, $request);

        $piano = $cantiere->pianiSicurezza()->where('tipo', $tipo)->first();

        return response()->json([
            'piano' => $piano ? $this->descrizione($piano) : null,
            'catalogo' => $this->catalogo($tipo),
            'modificabile' => $this->puoScrivere($cantiere, $request),
            'lavorazioni_gantt' => $tipo === PianoSicurezza::PSC ? $this->lavorazioniGantt($cantiere) : [],
        ]);
    }

    public function store(Request $request, Cantiere $cantiere, string $tipo): JsonResponse
    {
        $this->assicuraTipo($tipo);
        $this->assicuraAccesso($cantiere, $request);
        $this->assicuraScrittura($cantiere, $request);

        $piano = $cantiere->pianiSicurezza()->firstOrCreate(
            ['tipo' => $tipo],
            ['created_by' => $request->user()->id, 'dati' => $this->datiIniziali($cantiere)],
        );

        return response()->json(['piano' => $this->descrizione($piano)], 201);
    }

    public function update(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request, scrittura: true);

        $data = $request->validate([
            'dati' => ['sometimes', 'array'],
            'sezioni' => ['sometimes', 'array'],
            'testi_rischi' => ['sometimes', 'array'],
            'interferenze' => ['sometimes', 'nullable', 'array'],
        ]);

        if (array_key_exists('dati', $data)) {
            // La tabella delle interferenze ha un salvataggio suo: i dati
            // dell'opera mandati dal loro modulo non la toccano.
            $aParte = array_intersect_key($piano->dati ?? [], ['interferenze' => 1]);
            $piano->dati = $this->datiValidi($piano->tipo, $data['dati']) + $aParte;
        }

        if (array_key_exists('interferenze', $data) && $piano->tipo === PianoSicurezza::PSC) {
            // null torna alla proposta del cronoprogramma; una tabella, anche
            // vuota, è quella scritta per il cantiere e vale lei.
            $dati = $piano->dati ?? [];
            if ($data['interferenze'] === null) {
                unset($dati['interferenze']);
            } else {
                $righe = $this->righe($data['interferenze'], ['a', 'b', 'tipo', 'misure', 'imprese']);
                $azioni = array_keys(config('psc.azioni_interferenza'));
                $dati['interferenze'] = array_map(
                    fn ($r) => ['tipo' => in_array($r['tipo'], $azioni, true) ? $r['tipo'] : ''] + $r,
                    $righe,
                );
            }
            $piano->dati = $dati;
        }

        if (array_key_exists('sezioni', $data)) {
            // Si fondono e non si sostituiscono: l'interfaccia salva una
            // sezione alla volta, e una sezione mandata da sola non deve
            // cancellare le altre.
            $piano->sezioni = array_merge($piano->sezioni ?? [], $this->sezioniValide($piano->tipo, $data['sezioni']));
        }

        if (array_key_exists('testi_rischi', $data)) {
            $testi = $piano->testi_rischi ?? [];
            foreach ($data['testi_rischi'] as $chiave => $testo) {
                if (! array_key_exists($chiave, config('psc.rischi'))) {
                    continue;
                }
                $testo = is_string($testo) ? trim($testo) : '';
                if ($testo === '') {
                    unset($testi[$chiave]);
                } else {
                    $testi[$chiave] = Str::limit($testo, 20000, '');
                }
            }
            $piano->testi_rischi = $testi ?: null;
        }

        $piano->save();

        return response()->json(['piano' => $this->descrizione($piano)]);
    }

    public function destroy(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request);
        abort_unless(
            $this->puoEliminare($piano, $request),
            403,
            "Il {$piano->sigla()} lo elimina solo chi l'ha creato o un amministratore dello studio.",
        );
        $id = $piano->id;
        // I timbri dei coordinatori sostituiti nel frattempo, che solo le
        // revisioni di questo piano tenevano in vita.
        $timbri = $piano->revisioni->flatMap(fn (RevisionePiano $r) => TimbroTecnico::citatiDa($r->contenuto));
        $piano->delete();
        app(TimbroTecnico::class)->pulisci($timbri->unique());
        // Le immagini dell'area di quando erano del piano, che solo le sue
        // revisioni tenevano in vita.
        Storage::disk('public')->deleteDirectory(InquadramentoArea::cartellaPiano($id));

        return response()->json(null, 204);
    }

    // ------------------------------------------------------------------
    // Inquadramento dell'area: foto aerea, mappa, CTR
    //
    // Una per cantiere, per PSC e fascicolo insieme: vedi InquadramentoArea.
    // Sta qui e non con la foto del cantiere perché ne decide chi scrive la
    // sicurezza, e serve solo dove PSC e fascicolo sono in uso.
    // ------------------------------------------------------------------

    /** Carica l'immagine (al posto di quella che c'era) o ne cambia la didascalia. */
    public function caricaInquadramento(Request $request, Cantiere $cantiere, InquadramentoArea $inquadramento): JsonResponse
    {
        $this->assicuraAccesso($cantiere, $request);
        $this->assicuraScrittura($cantiere, $request);

        $data = $request->validate([
            'immagine' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:20480'],
            'didascalia' => ['nullable', 'string', 'max:500'],
        ], [
            'immagine.image' => 'Il file scelto non è un\'immagine: carica un JPEG, PNG o WebP.',
            'immagine.mimes' => 'Carica un JPEG, PNG o WebP: una CTR in PDF va prima esportata come immagine.',
            'immagine.max' => "L'immagine è troppo grande: al massimo 20 MB.",
        ]);

        if ($request->hasFile('immagine')) {
            $inquadramento->salva($cantiere, $request->file('immagine'), $data['didascalia'] ?? null);
        } else {
            abort_unless(isset($cantiere->inquadramento['percorso']), 422, "Scegli un'immagine da caricare.");
            $inquadramento->cambiaDidascalia($cantiere, $data['didascalia'] ?? null);
        }

        return response()->json(['inquadramento' => $cantiere->fresh()->inquadramento_area]);
    }

    public function immagineInquadramento(Request $request, Cantiere $cantiere): Response
    {
        $this->assicuraAccesso($cantiere, $request);

        $percorso = $cantiere->inquadramento['percorso'] ?? null;
        abort_unless($percorso && Storage::disk('public')->exists($percorso), 404);

        return Storage::disk('public')->response($percorso, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function togliInquadramento(Request $request, Cantiere $cantiere, InquadramentoArea $inquadramento): JsonResponse
    {
        $this->assicuraAccesso($cantiere, $request);
        $this->assicuraScrittura($cantiere, $request);
        $inquadramento->togli($cantiere);

        return response()->json(['inquadramento' => null]);
    }

    // ------------------------------------------------------------------
    // Voci
    // ------------------------------------------------------------------

    public function aggiungiVoce(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request, scrittura: true);

        $data = $request->validate([
            'da_libreria' => ['nullable', 'integer'],
            'da_voce' => ['nullable', 'integer'],
            'nome' => ['nullable', 'string', 'max:255'],
        ]);

        $contenuto = ['nome' => trim($data['nome'] ?? '') ?: 'Nuova '.config("psc.documenti.{$piano->tipo}.voce")];
        $origine = null;

        if (! empty($data['da_libreria'])) {
            // La libreria dello studio del cantiere: una voce di un'altra
            // organizzazione qui non si trova.
            $libreria = $this->libreriaDi($piano->cantiere, $request->user())->where('tipo', $piano->tipo)->findOrFail($data['da_libreria']);
            $contenuto = $libreria->contenuto();
            $origine = $libreria->id;
        } elseif (! empty($data['da_voce'])) {
            $altra = VocePiano::with('piano.cantiere')->findOrFail($data['da_voce']);
            abort_unless(
                $altra->piano->tipo === $piano->tipo && $altra->piano->cantiere?->isVisibleTo($request->user()),
                404,
            );
            $contenuto = $altra->contenuto();
            // Viene da un'altra copia della stessa voce di libreria: lo resta.
            $origine = $altra->voce_libreria_id;
        }

        $voce = $piano->voci()->create($contenuto + [
            'ordine' => (int) $piano->voci()->max('ordine') + 1,
            'voce_libreria_id' => $origine,
        ]);

        return response()->json($this->rigaVoce($voce->fresh(['lavorazione.assegnatario', 'lavorazione.gantt'])), 201);
    }

    public function aggiornaVoce(Request $request, VocePiano $voce): JsonResponse
    {
        $piano = $voce->piano;
        $this->assicuraPiano($piano, $request, scrittura: true);

        $data = $this->validaVoce($request, $piano->tipo);

        if (array_key_exists('lavorazione_id', $data) && $data['lavorazione_id'] !== null) {
            $diQuesto = Lavorazione::whereKey($data['lavorazione_id'])
                ->whereIn('gantt_id', $piano->cantiere->gantt()->select('id'))
                ->exists();
            abort_unless($diQuesto, 422, 'La lavorazione non è di questo cantiere.');
        }

        $voce->update($data);

        return response()->json($this->rigaVoce($voce->fresh(['lavorazione.assegnatario', 'lavorazione.gantt'])));
    }

    public function eliminaVoce(Request $request, VocePiano $voce): JsonResponse
    {
        $this->assicuraPiano($voce->piano, $request, scrittura: true);
        $voce->delete();

        return response()->json(null, 204);
    }

    /** Il nuovo ordine delle voci: l'elenco completo degli id, dal primo. */
    public function ordinaVoci(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request, scrittura: true);

        $ids = $request->validate(['ordine' => ['required', 'array'], 'ordine.*' => ['integer']])['ordine'];

        DB::transaction(function () use ($piano, $ids) {
            foreach (array_values($ids) as $posizione => $id) {
                $piano->voci()->whereKey($id)->update(['ordine' => $posizione + 1]);
            }
        });

        return response()->json($piano->voci()->with(['lavorazione.assegnatario', 'lavorazione.gantt'])->get()->map(fn ($v) => $this->rigaVoce($v)));
    }

    /**
     * Porta una voce del cantiere nella libreria dello studio.
     *
     * Con `aggiorna` riscrive la voce di libreria da cui era venuta — la
     * correzione fatta qui serve anche ai prossimi — altrimenti ne crea una
     * nuova. Mai in silenzio: la scelta la fa chi scrive, perché una voce di
     * libreria la usano anche i colleghi.
     */
    public function salvaInLibreria(Request $request, VocePiano $voce): JsonResponse
    {
        $piano = $voce->piano;
        $this->assicuraPiano($piano, $request, scrittura: true);
        abort_if($piano->cantiere->ospite($request->user()), 403, 'La libreria è dello studio titolare del cantiere.');

        $data = $request->validate([
            'aggiorna' => ['sometimes', 'boolean'],
            'categoria' => ['nullable', 'string', 'max:80'],
        ]);

        $libreria = ($data['aggiorna'] ?? false) && $voce->voce_libreria_id
            ? $this->libreriaDi($piano->cantiere, $request->user())->find($voce->voce_libreria_id)
            : null;

        if ($libreria !== null) {
            $libreria->update($voce->contenuto() + (array_key_exists('categoria', $data) ? ['categoria' => $data['categoria']] : []));
        } else {
            $libreria = VoceLibreria::create($voce->contenuto() + [
                'organization_id' => $piano->cantiere->organization_id,
                'tipo' => $piano->tipo,
                'categoria' => $data['categoria'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $voce->update(['voce_libreria_id' => $libreria->id]);
        }

        return response()->json(['voce' => $this->rigaVoce($voce->fresh(['lavorazione.assegnatario', 'lavorazione.gantt'])), 'libreria' => $libreria]);
    }

    /**
     * Da dove si può prendere una voce: la libreria dello studio e le voci
     * dello stesso tipo scritte nei piani degli altri cantieri che si vedono.
     *
     * Le seconde sono la ragione per cui la libreria non deve essere
     * perfetta: la lavorazione scritta per il cantiere dell'anno scorso è già
     * lì, anche se nessuno l'ha mai salvata in libreria.
     */
    public function origini(Request $request, Cantiere $cantiere, string $tipo): JsonResponse
    {
        $this->assicuraTipo($tipo);
        $this->assicuraAccesso($cantiere, $request);
        $q = trim((string) $request->query('q', ''));
        $escludi = $cantiere->id;

        $libreria = $this->libreriaDi($cantiere, $request->user())->where('tipo', $tipo)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('nome', 'like', "%{$q}%")->orWhere('categoria', 'like', "%{$q}%")))
            ->orderBy('categoria')->orderBy('nome')
            ->get(['id', 'categoria', 'nome', 'descrizione', 'rischi']);

        $cantieri = Cantiere::visibiliA($request->user())->select('id');

        $altre = VocePiano::query()
            ->whereHas('piano', fn ($w) => $w->where('tipo', $tipo)->whereIn('cantiere_id', $cantieri)->where('cantiere_id', '!=', $escludi))
            ->when($q !== '', fn ($w) => $w->where('nome', 'like', "%{$q}%"))
            ->with('piano.cantiere:id,nome')
            ->latest('updated_at')
            ->limit(200)
            ->get(['id', 'piano_sicurezza_id', 'nome', 'descrizione', 'rischi', 'updated_at'])
            ->map(fn (VocePiano $v) => [
                'id' => $v->id,
                'nome' => $v->nome,
                'descrizione' => $v->descrizione,
                'rischi' => $v->rischiNoti(),
                'cantiere' => $v->piano->cantiere?->nome,
            ]);

        return response()->json(['libreria' => $libreria, 'cantieri' => $altre]);
    }

    // ------------------------------------------------------------------
    // Importare le lavorazioni di un Gantt del cantiere
    // ------------------------------------------------------------------

    /**
     * Le lavorazioni di un diagramma del cantiere come le vede chi le importa
     * nel PSC, ciascuna con la proposta di che cosa farne.
     *
     * Si chiede quali, invece di importare tutto, perché il piano spesso ha già
     * delle lavorazioni scritte a mano e il Gantt ne ha alcune che nel PSC non
     * servono. La proposta tiene conto di quello che c'è:
     *
     * - una lavorazione **già collegata** a una voce del piano non si importa
     *   di nuovo: così importare due volte aggiunge solo quelle nuove del Gantt;
     * - una voce scritta a mano, non collegata e **con lo stesso nome**, si
     *   propone di collegarla invece di crearne una copia: guadagna date e
     *   impresa per le interferenze e non si raddoppia;
     * - per le altre si propone la voce della **libreria** con lo stesso nome,
     *   da cui prendere rischi e misure.
     *
     * Le milestone non compaiono: sono istanti, non lavorazioni con dei rischi.
     * Delle lavorazioni con sotto-lavorazioni si propongono le figlie e non il
     * padre, che nel Gantt è il contenitore che le raggruppa.
     */
    public function daGantt(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request, scrittura: true);
        abort_unless($piano->tipo === PianoSicurezza::PSC, 404);

        $cantiere = $piano->cantiere;
        abort_unless($cantiere->usaModulo('gantt'), 403, 'Il Gantt non è in uso su questo cantiere.');

        $diagrammi = $cantiere->gantt()->orderBy('nome')->orderBy('id')
            ->withCount(['lavorazioni' => fn ($q) => $q->where('tipo', '!=', Lavorazione::MILESTONE)])
            ->get()
            ->map(fn (Gantt $g) => ['id' => $g->id, 'nome' => $g->nome, 'quante' => $g->lavorazioni_count]);

        $id = $request->integer('gantt') ?: ($diagrammi->count() === 1 ? $diagrammi->first()['id'] : null);
        $gantt = $id ? $cantiere->gantt()->find($id) : null;

        if ($gantt === null) {
            return response()->json(['gantt' => $diagrammi, 'scelto' => null, 'lavorazioni' => [], 'libreria' => []]);
        }

        $libreria = $this->libreriaDi($cantiere, $request->user())->where('tipo', $piano->tipo)
            ->orderBy('categoria')->orderBy('nome')
            ->get(['id', 'categoria', 'nome']);
        $libreriaPerNome = [];
        foreach ($libreria as $v) {
            $libreriaPerNome[self::chiaveNome($v->nome)] ??= $v->id;
        }

        $voci = $piano->voci()->get(['id', 'nome', 'lavorazione_id']);
        $collegate = $voci->whereNotNull('lavorazione_id')->keyBy('lavorazione_id');
        // Le voci scritte a mano, per nome: ognuna si propone a una sola
        // lavorazione, la prima che la trova.
        $libere = [];
        foreach ($voci->whereNull('lavorazione_id') as $v) {
            $libere[self::chiaveNome($v->nome)] ??= $v->id;
        }

        $righe = [];
        foreach ($this->lavorazioniInOrdine($gantt) as [$l, $haFiglie]) {
            $chiave = self::chiaveNome($l->nome);
            $gia = $collegate->get($l->id);
            $simile = $gia ? null : ($libere[$chiave] ?? null);
            if ($simile !== null) {
                unset($libere[$chiave]);
            }

            $righe[] = $this->rigaLavorazione($l) + [
                'figlia' => $l->parent_id !== null,
                'padre' => $haFiglie,
                'voce_presente' => $gia?->id,
                'voce_simile' => $simile,
                'libreria_simile' => $gia ? null : ($libreriaPerNome[$chiave] ?? null),
            ];
        }

        return response()->json([
            'gantt' => $diagrammi,
            'scelto' => $gantt->id,
            'lavorazioni' => $righe,
            'libreria' => $libreria,
        ]);
    }

    /**
     * Importa nel piano le lavorazioni scelte di un Gantt del cantiere.
     *
     * Ogni riga o **collega** una voce già scritta (`voce_id`), che resta com'è
     * e guadagna solo il collegamento, o **crea** una voce nuova col nome del
     * Gantt, presa dalla libreria se è indicata (`libreria_id`). Le voci nuove
     * vanno in coda, nell'ordine in cui arrivano. Una lavorazione già collegata
     * a una voce del piano si salta: l'importazione si può ripetere.
     */
    public function importaDaGantt(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request, scrittura: true);
        abort_unless($piano->tipo === PianoSicurezza::PSC, 404);

        $cantiere = $piano->cantiere;
        abort_unless($cantiere->usaModulo('gantt'), 403, 'Il Gantt non è in uso su questo cantiere.');

        $data = $request->validate([
            'righe' => ['required', 'array', 'min:1'],
            'righe.*.lavorazione_id' => ['required', 'integer', 'distinct'],
            'righe.*.voce_id' => ['nullable', 'integer', 'distinct'],
            'righe.*.libreria_id' => ['nullable', 'integer'],
        ]);
        $righe = collect($data['righe']);

        $lavorazioni = Lavorazione::query()
            ->whereKey($righe->pluck('lavorazione_id'))
            ->whereIn('gantt_id', $cantiere->gantt()->select('id'))
            ->where('tipo', '!=', Lavorazione::MILESTONE)
            ->get()->keyBy('id');
        abort_unless($lavorazioni->count() === $righe->count(), 422, 'Alcune lavorazioni non sono di questo cantiere.');

        // Prima di guardare le voci: una riga già importata (la stessa
        // finestra confermata due volte, o un collega più svelto) si salta,
        // non fa fallire le altre perché la sua voce ora risulta collegata.
        $gia = $piano->voci()->whereNotNull('lavorazione_id')->pluck('lavorazione_id')->flip();
        $saltate = $righe->filter(fn ($r) => $gia->has($r['lavorazione_id']))->count();
        $righe = $righe->reject(fn ($r) => $gia->has($r['lavorazione_id']))->values();

        $voci = $piano->voci()->whereKey($righe->pluck('voce_id')->filter())->get()->keyBy('id');
        abort_unless($voci->count() === $righe->pluck('voce_id')->filter()->count(), 422, 'Alcune voci non sono di questo piano.');
        abort_if($voci->whereNotNull('lavorazione_id')->isNotEmpty(), 422, 'Una voce è già collegata a una lavorazione: si cambia aprendola.');

        $libreria = $this->libreriaDi($cantiere, $request->user())->where('tipo', $piano->tipo)
            ->whereKey($righe->pluck('libreria_id')->filter())->get()->keyBy('id');

        $esito = DB::transaction(function () use ($piano, $righe, $lavorazioni, $voci, $libreria, $saltate) {
            $ordine = (int) $piano->voci()->max('ordine');
            $esito = ['create' => 0, 'collegate' => 0, 'saltate' => $saltate];

            foreach ($righe as $r) {
                $l = $lavorazioni[$r['lavorazione_id']];

                if (! empty($r['voce_id'])) {
                    $voci[$r['voce_id']]->update(['lavorazione_id' => $l->id]);
                    $esito['collegate']++;
                    continue;
                }

                $origine = ! empty($r['libreria_id']) ? $libreria->get($r['libreria_id']) : null;
                $contenuto = $origine?->contenuto() ?? [];
                // L'impresa la dice il Gantt: quella scritta nella libreria è
                // del cantiere da cui la voce era stata salvata.
                if (isset($contenuto['campi']['impresa'])) {
                    unset($contenuto['campi']['impresa']);
                    $contenuto['campi'] = $contenuto['campi'] ?: null;
                }

                $piano->voci()->create(['nome' => $l->nome] + $contenuto + [
                    'ordine' => ++$ordine,
                    'lavorazione_id' => $l->id,
                    'voce_libreria_id' => $origine?->id,
                ]);
                $esito['create']++;
            }

            return $esito;
        });

        return response()->json($esito + [
            'voci' => $piano->voci()->with(['lavorazione.assegnatario', 'lavorazione.gantt'])->get()->map(fn ($v) => $this->rigaVoce($v)),
        ]);
    }

    /**
     * Le lavorazioni di un diagramma nell'ordine del suo elenco, ciascuna
     * figlia subito sotto il padre, senza le milestone.
     *
     * @return list<array{0: Lavorazione, 1: bool}> la lavorazione e se ha figlie
     */
    private function lavorazioniInOrdine(Gantt $gantt): array
    {
        $tutte = $gantt->lavorazioni()
            ->where('tipo', '!=', Lavorazione::MILESTONE)
            ->with(['assegnatario', 'gantt'])
            ->get();
        $figlie = $tutte->whereNotNull('parent_id')->groupBy('parent_id');

        $ordinate = [];
        foreach ($tutte->whereNull('parent_id') as $l) {
            $sue = $figlie->get($l->id, collect());
            $ordinate[] = [$l, $sue->isNotEmpty()];
            foreach ($sue as $f) {
                $ordinate[] = [$f, false];
            }
        }

        return $ordinate;
    }

    /**
     * Un nome ridotto a quello che conta per riconoscerlo: «Scavi di
     * sbancamento» e «scavi  di sbancamento.» sono la stessa lavorazione.
     */
    private static function chiaveNome(?string $nome): string
    {
        return Str::of((string) $nome)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->value();
    }

    // ------------------------------------------------------------------
    // Copiare un piano da un altro cantiere dello studio
    // ------------------------------------------------------------------

    /**
     * Le parti di un piano che si copiano da un altro cantiere, ciascuna da
     * sola. Le revisioni no: sono documenti emessi per quel cantiere.
     *
     * Si chiede quali, invece di copiare tutto, perché un piano è fatto di
     * pezzi che viaggiano in modo diverso. Le lavorazioni, le misure dei
     * rischi e i testi riscritti di due cantieri simili si assomigliano; i
     * dati dell'opera (importo, durata, uomini-giorno), i testi specifici
     * (l'area, il terreno) e la documentazione del fascicolo sono di quel
     * cantiere, e copiati in silenzio finirebbero in un documento firmato con
     * i numeri di un altro.
     */
    public const PARTI_COPIA = ['voci', 'testi', 'contesto', 'specifici', 'rischi', 'dati', 'schede'];

    /** Quale specie di sezione porta ciascuna delle tre parti di testo. */
    private const SEZIONI_PER_PARTE = ['testi' => 'standard', 'contesto' => 'domanda', 'specifici' => 'specifico'];

    /** I dati dell'opera, fuori dalle tabelle del fascicolo. */
    private const DATI_OPERA = ['natura_opera', 'descrizione', 'responsabile_lavori', 'durata_giorni', 'importo', 'max_lavoratori', 'uomini_giorno'];

    /**
     * I piani della stessa specie che si possono copiare in questo cantiere:
     * quelli degli altri cantieri **dello stesso studio** che chi guarda vede,
     * con quanto c'è in ciascuna parte, per scegliere sapendo cosa arriva.
     *
     * Lo stesso studio e non ogni cantiere visibile: la libreria e i testi
     * dello studio sono quelli su cui il piano si appoggia, e le voci ricordano
     * la voce di libreria da cui vengono. Il superadmin, che vede tutti gli
     * studi, altrimenti si vedrebbe offrire il PSC di un altro studio.
     */
    public function copiabili(Request $request, Cantiere $cantiere, string $tipo): JsonResponse
    {
        $this->assicuraTipo($tipo);
        $this->assicuraAccesso($cantiere, $request);

        $piani = PianoSicurezza::query()
            ->where('tipo', $tipo)
            ->where('cantiere_id', '!=', $cantiere->id)
            ->whereIn('cantiere_id', $this->cantieriDelloStudio($cantiere, $request)->select('id'))
            ->with(['cantiere'])
            ->withCount('voci')
            ->withMax('revisioni', 'numero')
            ->latest('updated_at')
            ->get()
            ->filter(fn (PianoSicurezza $p) => $p->cantiere?->usaModulo('psc'))
            ->map(fn (PianoSicurezza $p) => [
                'id' => $p->id,
                'cantiere' => ['id' => $p->cantiere->id, 'nome' => $p->cantiere->nome, 'codice' => $p->cantiere->codice],
                'aggiornato' => $p->updated_at?->toDateString(),
                'ultima_revisione' => $p->revisioni_max_numero,
                'quanti' => $this->quantiPerParte($p),
            ])
            ->values();

        return response()->json(['piani' => $piani]);
    }

    /**
     * Copia in questo cantiere le parti scelte del piano di un altro.
     *
     * Ogni parte copiata **sostituisce** la stessa parte di qui: «copia i
     * testi da Villa Rossi» vuol dire averli come lì, non un misto. Fanno
     * eccezione le voci, che si possono anche aggiungere in coda a quelle che
     * ci sono già — due cantieri a metà simili danno una lavorazione ciascuno.
     *
     * Le voci arrivano come copie, come una alla volta: senza il collegamento
     * al Gantt, che è dell'altro cantiere, e senza l'impresa esecutrice, che
     * qui sarà un'altra. Il piano nasce se non c'era.
     */
    public function copia(Request $request, Cantiere $cantiere, string $tipo): JsonResponse
    {
        $this->assicuraTipo($tipo);
        $this->assicuraAccesso($cantiere, $request);
        $this->assicuraScrittura($cantiere, $request);

        $data = $request->validate([
            'da_piano' => ['required', 'integer'],
            'parti' => ['required', 'array', 'min:1'],
            'parti.*' => [Rule::in(self::PARTI_COPIA)],
            'voci_esistenti' => ['nullable', Rule::in(['aggiungi', 'sostituisci'])],
        ], [
            'parti.required' => 'Scegli almeno una parte da copiare.',
            'parti.min' => 'Scegli almeno una parte da copiare.',
        ]);

        $origine = PianoSicurezza::with(['cantiere', 'voci'])->find($data['da_piano']);

        abort_unless(
            $origine !== null
                && $origine->tipo === $tipo
                && $origine->cantiere_id !== $cantiere->id
                && $this->cantieriDelloStudio($cantiere, $request)->whereKey($origine->cantiere_id)->exists()
                && $origine->cantiere?->usaModulo('psc'),
            404,
        );

        // Le parti che la specie non ha si ignorano invece di rifiutarle: il
        // fascicolo non ha misure per rischio, il PSC non ha le schede.
        $parti = array_values(array_diff(
            array_unique($data['parti']),
            $tipo === PianoSicurezza::PSC ? ['schede'] : ['rischi'],
        ));
        abort_if($parti === [], 422, 'Scegli almeno una parte da copiare.');

        $piano = DB::transaction(function () use ($cantiere, $tipo, $origine, $parti, $data, $request) {
            $piano = $cantiere->pianiSicurezza()->firstOrCreate(
                ['tipo' => $tipo],
                ['created_by' => $request->user()->id, 'dati' => $this->datiIniziali($cantiere)],
            );

            $specie = $this->specieSezioni($tipo);
            $sezioni = $piano->sezioni ?? [];
            foreach (self::SEZIONI_PER_PARTE as $parte => $tipoSezione) {
                if (! in_array($parte, $parti, true)) {
                    continue;
                }
                $sezioni = array_filter($sezioni, fn ($chiave) => ($specie[$chiave] ?? null) !== $tipoSezione, ARRAY_FILTER_USE_KEY);
                foreach ($origine->sezioni ?? [] as $chiave => $valore) {
                    if (($specie[$chiave] ?? null) === $tipoSezione) {
                        $sezioni[$chiave] = $valore;
                    }
                }
            }
            $piano->sezioni = $sezioni ?: null;

            if (in_array('rischi', $parti, true)) {
                $piano->testi_rischi = $origine->testi_rischi ?: null;
            }

            $dati = $piano->dati ?? [];
            if (in_array('dati', $parti, true)) {
                $dati = array_diff_key($dati, array_flip(self::DATI_OPERA))
                    + array_intersect_key($origine->dati ?? [], array_flip(self::DATI_OPERA));
            }
            if (in_array('schede', $parti, true)) {
                foreach (['dotazioni', 'documentazione'] as $tabella) {
                    $dati[$tabella] = $origine->dati[$tabella] ?? [];
                }
            }
            $piano->dati = $dati;
            $piano->save();

            if (in_array('voci', $parti, true)) {
                if (($data['voci_esistenti'] ?? 'aggiungi') === 'sostituisci') {
                    $piano->voci()->delete();
                }

                $ordine = (int) $piano->voci()->max('ordine');
                foreach ($origine->voci as $voce) {
                    $contenuto = $voce->contenuto();
                    // L'impresa esecutrice è quella dell'altro cantiere: qui la
                    // si scrive, o la dà il Gantt una volta collegata.
                    $campi = array_diff_key($contenuto['campi'] ?? [], ['impresa' => 1]);
                    $piano->voci()->create(['campi' => $campi ?: null] + $contenuto + [
                        'ordine' => ++$ordine,
                        'stima' => $voce->stima,
                        'voce_libreria_id' => $voce->voce_libreria_id,
                    ]);
                }
            }

            return $piano;
        });

        return response()->json(['piano' => $this->descrizione($piano->fresh())]);
    }

    /** Quanto c'è in ciascuna parte di un piano, per la scelta della copia. */
    private function quantiPerParte(PianoSicurezza $piano): array
    {
        $specie = $this->specieSezioni($piano->tipo);
        $quanti = ['voci' => (int) $piano->voci_count];

        foreach (self::SEZIONI_PER_PARTE as $parte => $tipoSezione) {
            $quanti[$parte] = collect($piano->sezioni ?? [])
                ->filter(fn ($v, $chiave) => ($specie[$chiave] ?? null) === $tipoSezione
                    && (($v['testo'] ?? null) !== null || ($v['presente'] ?? null) !== null))
                ->count();
        }

        $quanti['rischi'] = count($piano->testi_rischi ?? []);
        $quanti['dati'] = count(array_intersect_key($piano->dati ?? [], array_flip(self::DATI_OPERA)));
        $quanti['schede'] = count($piano->dati['dotazioni'] ?? []) + count($piano->dati['documentazione'] ?? []);

        return $quanti;
    }

    /** chiave della sezione => la sua specie (standard, specifico, domanda). */
    private function specieSezioni(string $tipo): array
    {
        $specie = [];
        foreach (config("psc.documenti.{$tipo}.capitoli", []) as $capitolo) {
            foreach ($capitolo['sezioni'] ?? [] as $chiave => $sezione) {
                $specie[$chiave] = $sezione['tipo'];
            }
        }

        return $specie;
    }

    /**
     * I cantieri dello studio di questo cantiere che chi guarda vede. Lo
     * studio è esplicito e non affidato allo scope, che il superadmin
     * attraversa.
     */
    private function cantieriDelloStudio(Cantiere $cantiere, Request $request)
    {
        return Cantiere::visibiliA($request->user())->where('cantieri.organization_id', $cantiere->organization_id);
    }

    // ------------------------------------------------------------------
    // Documento e revisioni
    // ------------------------------------------------------------------

    /** La bozza, composta adesso. */
    public function documento(Request $request, PianoSicurezza $piano): Response
    {
        $this->assicuraPiano($piano, $request);

        return $this->rendi($this->composizione->componi($piano), $request, $this->nomeFile($piano, null));
    }

    public function emetti(Request $request, PianoSicurezza $piano): JsonResponse
    {
        $this->assicuraPiano($piano, $request, scrittura: true);

        $data = $request->validate([
            // Proprio Y-m-d: la data finisce congelata nel contenuto della
            // revisione, e «25 November 2026» passava `date` per uscirne
            // tagliata a «25 Novembe».
            'data' => ['required', 'date_format:Y-m-d'],
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);

        $revisione = DB::transaction(function () use ($piano, $data, $request) {
            $precedenti = $piano->revisioni()->lockForUpdate()->get(['numero', 'data', 'motivo']);
            $numero = $precedenti->isEmpty() ? 0 : $precedenti->max('numero') + 1;
            $motivo = trim($data['motivo'] ?? '') ?: ($numero === 0 ? 'Prima emissione' : null);

            $intestazione = [
                'numero' => $numero,
                'data' => substr($data['data'], 0, 10),
                'motivo' => $motivo,
                'storia' => $precedenti->map(fn ($r) => ['numero' => $r->numero, 'data' => $r->data->toDateString(), 'motivo' => $r->motivo])->all(),
            ];

            return $piano->revisioni()->create([
                'numero' => $numero,
                'data' => $intestazione['data'],
                'motivo' => $motivo,
                'contenuto' => $this->composizione->componi($piano, $intestazione),
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json($revisione->load('autore:id,name'), 201);
    }

    public function documentoRevisione(Request $request, RevisionePiano $revisione): Response
    {
        $this->assicuraPiano($revisione->piano, $request);

        return $this->rendi($revisione->contenuto, $request, $this->nomeFile($revisione->piano, $revisione));
    }

    public function eliminaRevisione(Request $request, RevisionePiano $revisione): JsonResponse
    {
        $this->assicuraPiano($revisione->piano, $request, scrittura: true);

        // Solo l'ultima: togliere una revisione di mezzo lascerebbe un buco
        // nella numerazione che le copie già consegnate citano.
        $ultima = $revisione->piano->revisioni()->max('numero');
        abort_unless($revisione->numero === $ultima, 422, "Si può eliminare solo l'ultima revisione emessa.");

        $piano = $revisione->piano;
        $timbri = TimbroTecnico::citatiDa($revisione->contenuto);
        $revisione->delete();
        // Un'immagine dell'area sostituita dopo questa emissione era tenuta
        // solo per lei.
        app(InquadramentoArea::class)->pulisci($piano->cantiere);
        // Lo stesso per timbro e firma dei coordinatori.
        app(TimbroTecnico::class)->pulisci($timbri);

        return response()->json(null, 204);
    }

    // ------------------------------------------------------------------
    // Forma delle risposte
    // ------------------------------------------------------------------

    private function descrizione(PianoSicurezza $piano): array
    {
        $piano->loadMissing(['voci.lavorazione.assegnatario', 'voci.lavorazione.gantt', 'revisioni.autore:id,name', 'autore:id,name']);

        return [
            'id' => $piano->id,
            'tipo' => $piano->tipo,
            'dati' => $piano->dati ?? (object) [],
            // L'immagine dell'area è del cantiere: il piano la mostra e
            // rimanda alla scheda del cantiere per cambiarla.
            'inquadramento' => $piano->cantiere?->inquadramento_area,
            // Timbro e firma stanno sui tecnici: il PSC mostra quelli di CSP e
            // CSE e li fa caricare da qui, ma finiscono nell'anagrafica.
            'timbri' => $piano->tipo === PianoSicurezza::PSC ? $this->timbri($piano->cantiere) : null,
            // Chi firma di solito una scheda II-2 scritta durante i lavori: il
            // CSE. L'interfaccia lo propone, chi scrive lo cambia.
            'coordinatore' => $piano->tipo === PianoSicurezza::FASCICOLO ? $piano->cantiere?->cse?->etichetta() : null,
            'sezioni' => $this->composizione->sezioni($piano),
            'testi_rischi' => $this->composizione->testiRischi($piano),
            'interferenze_proposte' => $piano->tipo === PianoSicurezza::PSC ? $this->composizione->proposteInterferenze($piano) : [],
            'voci' => $piano->voci->map(fn ($v) => $this->rigaVoce($v))->values(),
            'revisioni' => $piano->revisioni->values(),
            'creato_da' => $piano->autore?->name,
            // Nel piano e non accanto: lo porta ogni risposta che lo restituisce,
            // anche la copia che l'ha appena creato.
            'eliminabile' => $this->puoEliminare($piano, request()),
        ];
    }

    /**
     * CSP e CSE del cantiere, con il loro timbro: per ruolo il tecnico e la
     * versione del PNG, null dove la figura non è indicata.
     */
    private function timbri(?Cantiere $cantiere): array
    {
        return collect(['csp', 'cse'])->mapWithKeys(fn ($ruolo) => [$ruolo => ($t = $cantiere?->{$ruolo}) ? [
            'tecnico_id' => $t->id,
            'nome' => $t->etichetta(),
            'timbro_versione' => $t->timbro_versione,
        ] : null])->all();
    }

    private function rigaVoce(VocePiano $voce): array
    {
        $l = $voce->lavorazione;

        return [
            'id' => $voce->id,
            'ordine' => $voce->ordine,
            'nome' => $voce->nome,
            'descrizione' => $voce->descrizione,
            'rischi' => (object) $voce->rischiNoti(),
            'altri_rischi' => $voce->altri_rischi,
            'misure' => $voce->misure,
            'campi' => (object) ($voce->campi ?? []),
            'adeguamenti' => $voce->adeguamenti ?? [],
            'stima' => $voce->stima,
            'stima_effettiva' => $voce->stimaEffettiva(),
            'lavorazione_id' => $voce->lavorazione_id,
            'lavorazione' => $l ? $this->rigaLavorazione($l) : null,
            'voce_libreria_id' => $voce->voce_libreria_id,
        ];
    }

    private function catalogo(string $tipo): array
    {
        return [
            'nome' => config("psc.documenti.{$tipo}.nome"),
            'sigla' => config("psc.documenti.{$tipo}.sigla"),
            'voce' => config("psc.documenti.{$tipo}.voce"),
            'voci' => config("psc.documenti.{$tipo}.voci"),
            'rischi' => collect(config('psc.rischi'))->map(fn ($r, $k) => ['chiave' => $k, 'nome' => $r['nome']])->values(),
            'stime' => config('psc.stime'),
            'campi_voce' => config("psc.campi_voce.{$tipo}"),
            'etichetta_misure' => config("psc.etichetta_misure.{$tipo}"),
            'azioni_interferenza' => config('psc.azioni_interferenza'),
            'punti_critici' => $tipo === PianoSicurezza::FASCICOLO ? config('psc.punti_critici') : null,
        ];
    }

    /** Le lavorazioni del Gantt a cui collegare una voce del PSC. */
    private function lavorazioniGantt(Cantiere $cantiere): array
    {
        if (! $cantiere->usaModulo('gantt')) {
            return [];
        }

        // Raggruppate per diagramma, i diagrammi in ordine di nome come
        // nell'elenco del Gantt: un cantiere con più programmi (lotti,
        // scenari) altrimenti mescola lavorazioni omonime di tutti.
        return Lavorazione::query()
            ->join('gantt', 'gantt.id', '=', 'lavorazioni.gantt_id')
            ->where('gantt.cantiere_id', $cantiere->id)
            ->select('lavorazioni.*')
            ->with(['assegnatario', 'gantt'])
            ->orderBy('gantt.nome')->orderBy('gantt.id')
            ->orderBy('lavorazioni.data_inizio')->orderBy('lavorazioni.ordine')
            ->get()
            ->map(fn (Lavorazione $l) => $this->rigaLavorazione($l))
            ->all();
    }

    /**
     * Una lavorazione del Gantt come la vede il piano. Il periodo è già
     * scritto nella scala del suo diagramma: in uno a giorni relativi le date
     * sono un'ancora convenzionale e mostrarle tradirebbe il «Giorno 1».
     */
    private function rigaLavorazione(Lavorazione $l): array
    {
        $g = $l->gantt;
        $periodo = null;

        if ($l->data_inizio && $l->data_fine) {
            if ($g?->isRelativa()) {
                $zero = $g->data_zero ?? Carbon::parse(Gantt::ANCORA_PREDEFINITA);
                [$dal, $al] = [(int) $zero->diffInDays($l->data_inizio) + 1, (int) $zero->diffInDays($l->data_fine) + 1];
                $periodo = 'Giorno '.$dal.($al !== $dal ? ' – '.$al : '');
            } else {
                [$dal, $al] = [$l->data_inizio->format('d/m/Y'), $l->data_fine->format('d/m/Y')];
                $periodo = $dal.($al !== $dal ? ' – '.$al : '');
            }
        }

        return [
            'id' => $l->id,
            'nome' => $l->nome,
            'gantt_id' => $l->gantt_id,
            'gantt' => $g?->nome,
            'data_inizio' => $l->data_inizio?->toDateString(),
            'data_fine' => $l->data_fine?->toDateString(),
            'periodo' => $periodo,
            'assegnatario' => $l->assegnatario?->etichetta(),
            // Un segnaposto non è un'impresa scelta: l'elenco delle voci
            // del piano non la mostra come esecutrice.
            'assegnatario_da_definire' => $l->assegnatario_type === 'da_definire',
            // Quello che serve per ridisegnarla nell'anteprima del Gantt della
            // linguetta delle interferenze: le pause, il colore, la scala.
            'tipo' => $l->tipo,
            'interruzioni' => $l->interruzioniPerApi(),
            'nome_primo_tratto' => $l->nome_primo_tratto,
            'confermata' => (bool) $l->confermata,
            'colore' => $l->assegnatario?->colore,
            'scala' => $g?->scala,
            // Il «Giorno 1» di un diagramma relativo: senza, il disegno
            // numererebbe ogni giorno come il primo.
            'data_zero' => $g?->isRelativa()
                ? ($g->data_zero ?? Carbon::parse(Gantt::ANCORA_PREDEFINITA))->toDateString()
                : $g?->data_zero?->toDateString(),
        ];
    }

    // ------------------------------------------------------------------
    // Validazione
    // ------------------------------------------------------------------

    /** Quello che il cantiere sa già e il piano non deve far riscrivere. */
    private function datiIniziali(Cantiere $cantiere): array
    {
        $giorni = $cantiere->data_inizio && $cantiere->data_fine_presunta
            ? (int) $cantiere->data_inizio->diffInDays($cantiere->data_fine_presunta) + 1
            : null;

        return array_filter(['durata_giorni' => $giorni], fn ($v) => $v !== null);
    }

    private function datiValidi(string $tipo, array $dati): array
    {
        $testi = ['natura_opera' => 255, 'descrizione' => 20000, 'responsabile_lavori' => 255];
        $numeri = ['durata_giorni', 'importo', 'max_lavoratori', 'uomini_giorno'];
        $pulito = [];

        foreach ($testi as $chiave => $lunghezza) {
            if (is_string($dati[$chiave] ?? null) && trim($dati[$chiave]) !== '') {
                $pulito[$chiave] = Str::limit(trim($dati[$chiave]), $lunghezza, '');
            }
        }

        foreach ($numeri as $chiave) {
            if (isset($dati[$chiave]) && is_numeric($dati[$chiave]) && $dati[$chiave] >= 0) {
                $pulito[$chiave] = $chiave === 'importo' ? round((float) $dati[$chiave], 2) : (int) $dati[$chiave];
            }
        }

        if ($tipo === PianoSicurezza::FASCICOLO) {
            $pulito['dotazioni'] = $this->righe($dati['dotazioni'] ?? [], ['misura', 'ubicazione', 'verifiche', 'periodicita']);
            $pulito['documentazione'] = $this->righe($dati['documentazione'] ?? [], ['gruppo', 'elaborato', 'autore', 'data', 'collocazione']);
        }

        return $pulito;
    }

    /** Righe di una tabella libera: solo le colonne note, solo testo. */
    private function righe(mixed $righe, array $colonne): array
    {
        if (! is_array($righe)) {
            return [];
        }

        return collect($righe)
            ->filter(fn ($r) => is_array($r))
            ->map(fn ($r) => collect($colonne)->mapWithKeys(fn ($c) => [$c => Str::limit(trim((string) (is_scalar($r[$c] ?? null) ? $r[$c] : '')), 2000, '')])->all())
            ->filter(fn ($r) => implode('', $r) !== '' && implode('', array_diff_key($r, ['gruppo' => 1])) !== '')
            ->take(300)
            ->values()->all();
    }

    private function sezioniValide(string $tipo, array $sezioni): array
    {
        $note = [];
        foreach (config("psc.documenti.{$tipo}.capitoli") as $capitolo) {
            $note += $capitolo['sezioni'] ?? [];
        }

        $pulite = [];
        foreach ($sezioni as $chiave => $valore) {
            if (! isset($note[$chiave]) || ! is_array($valore)) {
                continue;
            }

            $testo = is_string($valore['testo'] ?? null) ? trim($valore['testo']) : '';
            $voce = ['testo' => $testo === '' ? null : Str::limit($testo, 20000, '')];

            if ($note[$chiave]['tipo'] === 'domanda') {
                $presente = $valore['presente'] ?? null;
                $voce['presente'] = is_bool($presente) ? $presente : null;
            }

            $pulite[$chiave] = $voce;
        }

        return $pulite;
    }

    private function validaVoce(Request $request, string $tipo): array
    {
        $data = $request->validate([
            'nome' => ['sometimes', 'required', 'string', 'max:255'],
            'descrizione' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'rischi' => ['sometimes', 'nullable', 'array'],
            'altri_rischi' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'misure' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'campi' => ['sometimes', 'nullable', 'array'],
            'stima' => ['sometimes', 'nullable', 'integer', Rule::in(array_keys(config('psc.stime')))],
            'lavorazione_id' => ['sometimes', 'nullable', 'integer'],
            // Le schede II-2: solo sugli interventi del fascicolo.
            'adeguamenti' => ['sometimes', 'nullable', 'array', 'max:100', Rule::prohibitedIf($tipo !== PianoSicurezza::FASCICOLO)],
            'adeguamenti.*.data' => ['required', 'date'],
            'adeguamenti.*.punto' => ['nullable', 'string', Rule::in(array_keys(config('psc.punti_critici')))],
            'adeguamenti.*.modifica' => ['required', 'string', 'max:20000'],
            'adeguamenti.*.dotazione' => ['nullable', 'string', 'max:20000'],
            'adeguamenti.*.ausiliarie' => ['nullable', 'string', 'max:20000'],
            'adeguamenti.*.autore' => ['nullable', 'string', 'max:255'],
        ], [
            'adeguamenti.*.data.required' => 'Ogni adeguamento ha una data.',
            'adeguamenti.*.modifica.required' => "Ogni adeguamento dice che cosa è cambiato nell'opera.",
        ]);

        if (array_key_exists('adeguamenti', $data)) {
            $data['adeguamenti'] = self::adeguamentiPuliti($data['adeguamenti'] ?? []);
        }

        return self::pulisciVoce($data, $tipo);
    }

    /**
     * Gli adeguamenti di un intervento come si salvano: solo le chiavi note,
     * testi senza spazi attorno, in ordine di data — l'ordine in cui il
     * fascicolo li racconta — e null se non ne resta nessuno.
     */
    private static function adeguamentiPuliti(array $righe): ?array
    {
        $puliti = collect($righe)
            ->map(fn (array $r) => [
                'data' => Carbon::parse($r['data'])->toDateString(),
                'punto' => ($r['punto'] ?? null) ?: null,
                'modifica' => trim($r['modifica']),
                'dotazione' => trim((string) ($r['dotazione'] ?? '')) ?: null,
                'ausiliarie' => trim((string) ($r['ausiliarie'] ?? '')) ?: null,
                'autore' => trim((string) ($r['autore'] ?? '')) ?: null,
            ])
            ->sortBy('data')
            ->values()->all();

        return $puliti ?: null;
    }

    /**
     * Rischi e campi ridotti a quelli che il catalogo conosce: la stessa regola
     * per la libreria e per il piano, perché le voci passano dall'una
     * all'altro.
     */
    public static function pulisciVoce(array $data, string $tipo): array
    {
        if (array_key_exists('rischi', $data)) {
            $rischi = [];
            foreach ($data['rischi'] ?? [] as $chiave => $stima) {
                if (array_key_exists($chiave, config('psc.rischi')) && array_key_exists((int) $stima, config('psc.stime'))) {
                    $rischi[$chiave] = (int) $stima;
                }
            }
            $data['rischi'] = $rischi ?: null;
        }

        if (array_key_exists('campi', $data)) {
            $campi = [];
            foreach (array_keys(config("psc.campi_voce.{$tipo}", [])) as $chiave) {
                $valore = $data['campi'][$chiave] ?? null;
                if (is_string($valore) && trim($valore) !== '') {
                    $campi[$chiave] = Str::limit(trim($valore), 20000, '');
                }
            }
            $data['campi'] = $campi ?: null;
        }

        return $data;
    }

    // ------------------------------------------------------------------
    // Accesso
    // ------------------------------------------------------------------

    /**
     * La libreria dello studio a cui appartiene il cantiere. Esplicita e non
     * affidata allo scope, che il superadmin attraversa.
     *
     * Vuota per chi lavora sul cantiere da ospite (docs/ospiti.md): la
     * libreria è il sapere dello studio, non del cantiere, e chi viene da un
     * altro studio non la consulta, non ne prende voci e non ci salva.
     */
    private function libreriaDi(Cantiere $cantiere, User $utente)
    {
        $query = VoceLibreria::withoutGlobalScopes()->where('organization_id', $cantiere->organization_id);

        return $cantiere->ospite($utente) ? $query->whereRaw('1 = 0') : $query;
    }

    private function assicuraTipo(string $tipo): void
    {
        abort_unless(in_array($tipo, PianoSicurezza::TIPI, true), 404);
    }

    private function assicuraAccesso(?Cantiere $cantiere, Request $request): void
    {
        // Null quando il piano è di un altro studio: il cantiere porta lo
        // scope sul tenant, il piano no. Un 404 come per un id che non c'è.
        abort_if($cantiere === null, 404);
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('psc'), 403, 'PSC e fascicolo non sono in uso su questo cantiere.');
    }

    private function puoScrivere(Cantiere $cantiere, Request $request): bool
    {
        return $request->user()->puoScrivere() && $cantiere->puoModificare($request->user(), Cantiere::SICUREZZA);
    }

    /**
     * Eliminare il piano porta via voci e revisioni emesse, che sono documenti
     * già consegnati: non basta poter scrivere la sicurezza del cantiere,
     * serve averlo creato o amministrare lo studio. Un viewer no, anche se
     * l'ha creato prima di essere declassato.
     */
    private function puoEliminare(PianoSicurezza $piano, Request $request): bool
    {
        $utente = $request->user();

        return $utente->puoScrivere()
            && (($piano->created_by !== null && (int) $piano->created_by === $utente->id) || $utente->amministraStudio($piano->organization_id));
    }

    private function assicuraScrittura(Cantiere $cantiere, Request $request): void
    {
        abort_unless(
            $cantiere->puoModificare($request->user(), Cantiere::SICUREZZA),
            403,
            'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.',
        );
    }

    private function assicuraPiano(?PianoSicurezza $piano, Request $request, bool $scrittura = false): void
    {
        abort_if($piano === null, 404);
        $this->assicuraAccesso($piano->cantiere, $request);

        if ($scrittura) {
            $this->assicuraScrittura($piano->cantiere, $request);
        }
    }

    private function rendi(array $documento, Request $request, string $nome): Response
    {
        return $request->query('formato') === 'docx'
            ? $this->stampa->word($documento, $nome)
            : $this->stampa->pdf($documento, $nome);
    }

    /**
     * «PSC - Villa Rossi - rev 1 - 2026-11-13»: si riconosce nella cartella dei
     * download, e la bozza lo dice nel nome come i verbali non inviati.
     */
    private function nomeFile(PianoSicurezza $piano, ?RevisionePiano $revisione): string
    {
        $cantiere = Str::of($piano->cantiere->nome)->ascii()->replaceMatches('/[^A-Za-z0-9 ._-]+/', '')->squish()->limit(60, '');
        $versione = $revisione ? "rev {$revisione->numero} - {$revisione->data->toDateString()}" : 'bozza '.now()->toDateString();

        return "{$piano->sigla()} - {$cantiere} - {$versione}";
    }
}

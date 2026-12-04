<?php

namespace App\Http\Controllers;

use App\Mail\VerbaleInviato;
use App\Models\Cantiere;
use App\Models\EsitoVerifica;
use App\Models\FotoVerbale;
use App\Models\NotaCantiere;
use App\Models\PuntoNotaVerbale;
use App\Models\Verbale;
use App\Models\VerificaCantiere;
use App\Services\AlleggerimentoFoto;
use App\Services\FotoPerStampa;
use App\Services\MiniatureFoto;
use App\Services\SpazioOccupato;
use App\Support\ProvvedimentiCse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I verbali di un cantiere, di tre specie.
 *
 * Il **verbale di sopralluogo** appartiene al modulo sicurezza: racconta cosa
 * si è visto quel giorno e risponde al coordinatore. Il **verbale di cantiere**
 * appartiene al modulo `verbali`: è la riunione, la visita del committente,
 * quello che ci si è detti. Sono due elenchi separati perché chi cerca l'uno
 * non sta cercando l'altro.
 *
 * Il **provvedimento del CSE** — contestazione, segnalazione al committente,
 * comunicazione all'ASL, sospensione, ripresa — è della sicurezza come il
 * sopralluogo, ha un elenco suo e qualche campo in più (vedi
 * `App\Support\ProvvedimentiCse` e docs/verbali.md).
 *
 * Un controller solo perché la forma è la stessa — data, presenti, testo, foto,
 * destinatari, PDF che parte per mail — e due controller identici resterebbero
 * identici finché qualcuno non aggiorna solo uno dei due.
 *
 * ## Il modulo lo controlla il controller, non il middleware
 *
 * Quale modulo serva dipende dal `tipo` della singola riga, che una regola sulle
 * rotte non può guardare. `assicuraAccesso()` fa i tre controlli che servono:
 * il cantiere si vede, il cantiere usa quel modulo, e chi sta guardando ce
 * l'ha.
 *
 * ## Le foto non sono pubbliche
 *
 * Stanno sul disco `public` come i documenti — è lo stesso disco, non lo stesso
 * significato — e si scaricano solo da qui, dopo il controllo di accesso. Una
 * foto di cantiere ritrae persone e stati dei luoghi.
 */
class VerbaleController extends Controller
{
    /** Dove finiscono le foto dei verbali sul disco `public`. */
    protected const CARTELLA_FOTO = 'verbali';

    /**
     * Quello che l'interfaccia riceve con ogni verbale. Il precedente e i
     * seguiti servono ai provvedimenti: la catena contestazione → segnalazione
     * → comunicazione si legge nell'elenco senza aprirli uno per uno.
     */
    protected const RELAZIONI = [
        'impresePresenti', 'artigianiPresenti', 'creatore:id,name', 'foto', 'puntiNota', 'esitiVerifiche',
        'precedente:id,provvedimento,data_verbale,titolo,stato',
        'seguiti:id,precedente_id,provvedimento,data_verbale,titolo,stato',
    ];

    /** Foto da telefono: 10 MB coprono abbondantemente uno scatto moderno. */
    protected const REGOLE_FOTO = ['required', 'image', 'max:10240'];

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $tipo = $this->tipoRichiesto($request);
        $this->assicuraAccesso($cantiere, $request, $tipo);

        $verbali = $cantiere->verbali()
            ->where('tipo', $tipo)
            ->with(self::RELAZIONI)
            ->orderByDesc('data_verbale')
            ->orderByDesc('id')
            ->get();

        return response()->json($verbali);
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $tipo = $this->tipoRichiesto($request);
        $this->assicuraAccesso($cantiere, $request, $tipo);
        $this->assicuraScrittura($cantiere, $request, $tipo);

        $data = $this->validateData($request, $cantiere, $tipo);

        $verbale = new Verbale([
            'cantiere_id' => $cantiere->id,
            'tipo' => $tipo,
            'created_by' => $request->user()->id,
            'stato' => 'bozza',
        ]);
        $this->applica($verbale, $data);

        return response()->json($this->conRelazioni($verbale), 201);
    }

    public function update(Request $request, Verbale $verbale): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);
        abort_if($verbale->isInviato(), 422, 'Un verbale inviato non è più modificabile.');

        $data = $this->validateData($request, $verbale->cantiere, $verbale->tipo);
        $this->applica($verbale, $data);

        return response()->json($this->conRelazioni($verbale));
    }

    public function destroy(Request $request, Verbale $verbale): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);

        // I file non restano orfani sul disco: le righe se ne vanno da sole con
        // la foreign key, i loro file no — quelli li conosce solo PHP. Nemmeno
        // la miniatura della cronologia: la foreign key non passa dal modello,
        // e il suo `deleting` non scatterebbe.
        foreach ($verbale->foto as $foto) {
            Storage::disk('public')->delete($foto->file());
            MiniatureFoto::elimina($foto->path, $verbale->cantiere_id);
        }

        $verbale->delete();

        return response()->json(null, 204);
    }

    /**
     * Salva (se necessario) e invia il verbale: una volta inviato diventa
     * immodificabile. L'email con il PDF allegato va a committente, direttore
     * lavori, imprese presenti — agli indirizzi scelti per ciascuno — ed
     * eventuali indirizzi aggiuntivi.
     */
    public function invia(Request $request, Verbale $verbale): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);
        abort_if($verbale->isInviato(), 422, 'Il verbale è già stato inviato.');

        // L'invio implica il salvataggio automatico dei dati correnti.
        $data = $this->validateData($request, $verbale->cantiere, $verbale->tipo);
        $this->applica($verbale, $data);

        if ($verbale->isProvvedimento()) {
            $this->assicuraCompleto($verbale);
        }

        $verbale->load([
            'cantiere.direttoreLavori.indirizziEmail',
            'cantiere.cse.indirizziEmail',
            'impresePresenti.indirizziEmail',
            'artigianiPresenti',
            'creatore',
            'foto',
            'puntiNota',
            'esitiVerifiche',
            'cantiere.rup.indirizziEmail',
            'artigianiPresenti.indirizziEmail',
            'precedente',
        ]);

        $destinatari = $this->destinatari($verbale);

        // Un messaggio solo con tutti gli indirizzi nel campo «a», non uno per
        // destinatario: su un verbale chi lo riceve deve vedere **a chi altri è
        // andato**. È la stessa ragione per cui su carta il verbale si firma in
        // calce da tutti: dice chi era tenuto a saperlo, e toglie la domanda
        // «lo avranno mandato anche all'impresa?».
        //
        // Gli indirizzi viaggiano con la mail perché il PDF allegato li stampa
        // in fondo, e lì dentro `verbale->destinatari` è ancora vuoto: si
        // scrive qui sotto, a invio riuscito.
        if ($destinatari !== []) {
            Mail::to($destinatari)->send(new VerbaleInviato($verbale, $destinatari));
        }

        $verbale->update([
            'stato' => 'inviato',
            'inviato_at' => now(),
            'destinatari' => $destinatari,
        ]);

        // La ripresa chiude la sospensione da cui discende: è la «verifica
        // degli avvenuti adeguamenti» che la legge chiede, con la sua data.
        // Solo se l'esito non era già stato scritto a mano.
        $sospensione = $verbale->precedente;
        if ($verbale->provvedimento === 'ripresa' && $sospensione?->provvedimento === 'sospensione' && $sospensione->esito === null) {
            $sospensione->update(['esito' => 'ripresa', 'esito_il' => $verbale->data_verbale]);
        }

        return response()->json($this->conRelazioni($verbale));
    }

    /**
     * Com'è andata, dopo l'invio: l'impresa si è adeguata, il committente ha
     * risposto o no, la sospensione è finita.
     *
     * Si scrive su un provvedimento **già inviato** e solo lì: è la risposta
     * che si aspettava, non una parte del documento spedito, che resta
     * com'era. Ed è quello che decide il passo dopo — un'impresa che non si
     * adegua porta alla segnalazione, un committente che non risponde alla
     * comunicazione all'ASL.
     */
    public function esito(Request $request, Verbale $verbale): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);
        abort_unless($verbale->isProvvedimento(), 404);
        abort_unless($verbale->isInviato(), 422, 'L\'esito si registra dopo l\'invio: prima il provvedimento deve partire.');

        $possibili = array_keys(ProvvedimentiCse::ESITI[$verbale->provvedimento] ?? []);
        abort_if($possibili === [], 422, 'Per questo provvedimento non c\'è un esito da registrare.');

        $dati = $request->validate([
            'esito' => ['nullable', Rule::in($possibili)],
            'esito_il' => ['nullable', 'date', 'required_with:esito'],
            'esito_note' => ['nullable', 'string', 'max:5000'],
        ], [
            'esito_il.required_with' => 'Scrivi anche la data: è quella che conta, se qualcuno la chiede.',
        ]);

        $verbale->update([
            'esito' => $dati['esito'] ?? null,
            'esito_il' => isset($dati['esito']) ? $dati['esito_il'] : null,
            'esito_note' => trim((string) ($dati['esito_note'] ?? '')) ?: null,
        ]);

        return response()->json($this->conRelazioni($verbale));
    }

    /** Il catalogo dei provvedimenti per il modulo: specie, inosservanze, proposte, esiti. */
    public function catalogoProvvedimenti(): JsonResponse
    {
        return response()->json(ProvvedimentiCse::perInterfaccia());
    }

    /**
     * Un provvedimento non parte a metà: una contestazione senza impresa o
     * senza inosservanze non contesta niente a nessuno, e una volta inviata
     * non si corregge più. La bozza invece si salva com'è.
     */
    protected function assicuraCompleto(Verbale $verbale): void
    {
        $specie = $verbale->provvedimento;
        $verbale->loadMissing(['impresePresenti', 'artigianiPresenti']);
        $nessunoInteressato = $verbale->impresePresenti->isEmpty() && $verbale->artigianiPresenti->isEmpty();

        abort_if(
            in_array($specie, ['contestazione', 'sospensione', 'ripresa'], true) && $nessunoInteressato,
            422,
            'Indica a quali imprese o lavoratori autonomi si riferisce.'
        );
        abort_if(
            in_array($specie, ['contestazione', 'segnalazione', 'comunicazione'], true) && empty($verbale->inosservanze),
            422,
            'Spunta almeno un\'inosservanza: è quello che si contesta.'
        );
        abort_if(
            $specie === 'segnalazione' && empty($verbale->proposte),
            422,
            'La segnalazione al committente propone un provvedimento: sospensione, allontanamento o risoluzione del contratto.'
        );
    }

    /**
     * Il PDF del verbale, lo stesso che parte allegato alla mail.
     *
     * Serve perché chi lo scrive vuole rileggerlo come lo riceverà chi lo
     * riceve — e perché di un verbale già inviato la copia in PDF è il
     * documento, mentre il modulo a schermo è solo il modo in cui è stato
     * scritto. Finora si poteva avere solo dalla mail o scaricando l'archivio
     * di tutto il cantiere: due giri per una pagina.
     *
     * **Anche le bozze**, che lo dicono nel nome del file: un verbale non
     * inviato si stampa per portarselo in riunione, ed è proprio allora che
     * serve. Consegnarne uno senza sapere che è una bozza sarebbe invece un
     * guaio, e il nome è il posto dove si legge senza aprire.
     */
    public function pdf(Request $request, Verbale $verbale): Response
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);

        $verbale->load(['cantiere', 'impresePresenti', 'artigianiPresenti', 'creatore', 'foto', 'puntiNota', 'esitiVerifiche', 'precedente']);

        // Niente `destinatari` esplicito: qui vale quello fissato all'invio,
        // che per una bozza non c'è ancora.
        $pdf = Pdf::loadView('pdf.verbale', ['verbale' => $verbale]);

        return $pdf->download($this->nomeFilePdf($verbale));
    }

    /**
     * Il nome con cui il PDF arriva sul disco di chi lo scarica.
     *
     * Cantiere, specie e data: è quello che si legge nella cartella dei
     * download fra venti file, e «verbale.pdf» non direbbe niente. Lo stesso
     * criterio dell'archivio del cantiere, così i due combaciano.
     */
    protected function nomeFilePdf(Verbale $verbale): string
    {
        $specie = $verbale->isProvvedimento()
            ? mb_strtolower(ProvvedimentiCse::nome($verbale->provvedimento))
            : 'verbale '.$verbale->specie();
        $giorno = $verbale->data_verbale?->format('Y-m-d') ?? 'senza-data';

        // I caratteri che i sistemi operativi non accettano nei nomi di file:
        // il nome del cantiere lo scrive una persona e può contenerli.
        $cantiere = trim(preg_replace('~[\\/:*?"<>|]+~', '', (string) $verbale->cantiere?->nome));

        return trim("{$cantiere} - {$specie} {$giorno}")
            .($verbale->isInviato() ? '' : ' (bozza)')
            .'.pdf';
    }

    // --- Foto -------------------------------------------------------------

    /**
     * Aggiunge una foto al verbale.
     *
     * Il numero glielo dà il sistema — l'ultimo più uno — perché è quello con
     * cui il testo la richiama: sceglierlo a mano vorrebbe dire poter scrivere
     * due «foto 3».
     */
    public function caricaFoto(Request $request, Verbale $verbale): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);
        abort_if($verbale->isInviato(), 422, 'Un verbale inviato non è più modificabile.');

        $dati = $request->validate([
            'foto' => self::REGOLE_FOTO,
            'didascalia' => ['nullable', 'string', 'max:255'],
        ]);

        // Ridotta se è troppo grande, e solo se c'è posto: vedi `AlleggerimentoFoto`.
        $file = app(AlleggerimentoFoto::class)->alleggerisci($request->file('foto'));
        app(SpazioOccupato::class)->assicuraPosto($request->user(), $file, $verbale->cantiere->organization_id, 'foto');

        $foto = new FotoVerbale([
            'verbale_id' => $verbale->id,
            'user_id' => $request->user()->id,
            'ordine' => ((int) $verbale->foto()->max('ordine')) + 1,
            'didascalia' => isset($dati['didascalia']) ? trim($dati['didascalia']) : null,
            'path' => $file->store(self::CARTELLA_FOTO, 'public'),
            'nome' => mb_substr($file->getClientOriginalName(), 0, 255),
            'dimensione' => $file->getSize(),
            // Per la cronologia delle foto del cantiere: quando è stata
            // scattata, non quando è stata messa nel verbale.
            'scattata_il' => MiniatureFoto::dataDiScatto($file->getRealPath()) ?? now(),
        ]);

        // La copia per la stampa si prova a fare e non si pretende: senza, il
        // PDF usa l'originale. Vedi `FotoPerStampa`.
        $foto->path_stampa = app(FotoPerStampa::class)->prepara($file, self::CARTELLA_FOTO);
        $foto->save();

        return response()->json($this->conRelazioni($verbale), 201);
    }

    /** Cambia la didascalia di una foto. Il numero no: lo decide l'ordine. */
    public function aggiornaFoto(Request $request, Verbale $verbale, FotoVerbale $foto): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);
        $this->diQuestoVerbale($foto, $verbale);
        abort_if($verbale->isInviato(), 422, 'Un verbale inviato non è più modificabile.');

        $dati = $request->validate(['didascalia' => ['nullable', 'string', 'max:255']]);

        $foto->didascalia = isset($dati['didascalia']) ? trim($dati['didascalia']) : null;
        $foto->save();

        return response()->json($this->conRelazioni($verbale));
    }

    /**
     * Toglie una foto e rinumera quelle che restano.
     *
     * La rinumerazione è necessaria: se togliendo la seconda di quattro
     * restassero 1, 3, 4, nel PDF comparirebbero tre foto numerate 1, 3 e 4 e
     * il lettore cercherebbe la 2. I richiami già scritti nel testo però non si
     * spostano da soli, e l'interfaccia lo dice prima di cancellare.
     */
    public function eliminaFoto(Request $request, Verbale $verbale, FotoVerbale $foto): JsonResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->assicuraScrittura($verbale->cantiere, $request, $verbale->tipo);
        $this->diQuestoVerbale($foto, $verbale);
        abort_if($verbale->isInviato(), 422, 'Un verbale inviato non è più modificabile.');

        Storage::disk('public')->delete($foto->file());
        $foto->delete();

        foreach ($verbale->foto()->get() as $posto => $rimasta) {
            $rimasta->update(['ordine' => $posto + 1]);
        }

        return response()->json($this->conRelazioni($verbale));
    }

    /**
     * Guarda la foto, dopo il controllo di accesso.
     *
     * Di norma si consegna la **copia rimpicciolita**: chi apre un verbale con
     * otto foto le vuole vedere tutte, e otto scatti da cinque megabyte sulla
     * rete di un cantiere sono quaranta megabyte per otto anteprime. Con
     * `?originale=1` si prende quella vera, che è quella che si è caricata.
     */
    public function scaricaFoto(Request $request, Verbale $verbale, FotoVerbale $foto): StreamedResponse
    {
        $this->assicuraAccesso($verbale->cantiere, $request, $verbale->tipo);
        $this->diQuestoVerbale($foto, $verbale);

        $percorso = $request->boolean('originale') ? $foto->path : $foto->perStampa();

        abort_unless(Storage::disk('public')->exists($percorso), 404);

        // `inline`: la foto si guarda, non si scarica. Chi la vuole salvare usa
        // il menu del browser.
        return Storage::disk('public')->response($percorso, $foto->nome ?: 'foto.jpg');
    }

    // --- Il resto ---------------------------------------------------------

    /**
     * Costruisce la lista (unica, valida) dei destinatari del verbale.
     *
     * Committente, direttore lavori e — sui soli verbali di sopralluogo — il
     * **CSE**, più le imprese presenti e gli indirizzi aggiunti a mano su quel
     * verbale.
     *
     * Il CSE c'è sul sopralluogo perché quel verbale racconta la sicurezza in
     * cantiere, ed è esattamente la materia di cui il coordinatore per
     * l'esecuzione risponde: saperlo dopo, o non saperlo, è il modo in cui le
     * cose si perdono. Su un verbale di cantiere no: una riunione sui tempi e
     * sulle varianti non è materia sua, e riempirgli la casella lo abituerebbe
     * a non leggerli — che è il modo di non fargli arrivare quelli veri. Se in
     * un caso serve, si aggiunge fra gli indirizzi extra, che esistono per
     * questo. Il **CSP** non c'è mai: il suo lavoro finisce con il piano.
     *
     * ## Più indirizzi per la stessa impresa
     *
     * Imprese, direttore lavori e CSE possono avere più indirizzi in anagrafica,
     * e chi scrive il verbale sceglie a quali mandarlo (vedi
     * `verbali.indirizzi_scelti`). Chi non ha una scelta li riceve tutti.
     *
     * La scelta si incrocia con gli indirizzi **di adesso**: se nel frattempo
     * uno è stato tolto dall'anagrafica non riceve più niente, e se sono stati
     * tolti tutti quelli scelti si torna a tutti — un'impresa presente che resta
     * senza verbale perché qualcuno ha riordinato la rubrica sarebbe un errore
     * che nessuno vede.
     */
    protected function destinatari(Verbale $verbale): array
    {
        if ($verbale->isProvvedimento()) {
            return $this->destinatariProvvedimento($verbale);
        }

        $cantiere = $verbale->cantiere;

        $imprese = $verbale->impresePresenti
            ->flatMap(fn ($impresa) => $this->indirizziPer($verbale, 'impresa', $impresa))
            ->all();

        $indirizzi = array_merge(
            [$cantiere->committente_email],
            $this->indirizziPer($verbale, 'tecnico', $cantiere->direttoreLavori),
            $verbale->isDiCantiere() ? [] : $this->indirizziPer($verbale, 'tecnico', $cantiere->cse),
            $imprese,
            $verbale->email_extra ?? [],
        );

        return array_values(array_unique(array_filter(
            array_map('trim', $indirizzi),
            fn ($mail) => $mail && filter_var($mail, FILTER_VALIDATE_EMAIL),
        )));
    }

    /**
     * A chi va un provvedimento: dipende da quale.
     *
     * - **contestazione, sospensione, ripresa** — alle imprese e ai lavoratori
     *   autonomi interessati, che sono quelli che devono fare qualcosa, e in
     *   copia a committente, direttore lavori e CSE. Qui gli artigiani lo
     *   ricevono, a differenza dei verbali: un lavoratore autonomo contestato
     *   è il destinatario, non uno dei presenti;
     * - **segnalazione** — al committente e, nei lavori pubblici, al RUP che ne
     *   è il responsabile dei lavori; in copia DL e CSE. Non alle imprese: la
     *   segnalazione propone di allontanarle, e la decisione è del committente;
     * - **comunicazione all'ASL** — al CSE soltanto, più gli indirizzi
     *   aggiunti: quelli dell'ASL e dell'Ispettorato si scrivono a mano,
     *   perché cambiano da provincia a provincia.
     *
     * Il CSE è sempre fra i destinatari: è il suo atto, e la copia nella
     * casella è la prova che è partito.
     */
    protected function destinatariProvvedimento(Verbale $verbale): array
    {
        $cantiere = $verbale->cantiere;
        $specie = $verbale->provvedimento;
        $cse = $this->indirizziPer($verbale, 'tecnico', $cantiere->cse);

        $indirizzi = match ($specie) {
            'segnalazione' => array_merge(
                [$cantiere->committente_email],
                $cantiere->lavoro_pubblico ? $this->indirizziPer($verbale, 'tecnico', $cantiere->rup) : [],
                $this->indirizziPer($verbale, 'tecnico', $cantiere->direttoreLavori),
                $cse,
            ),
            'comunicazione' => $cse,
            default => array_merge(
                $verbale->impresePresenti->flatMap(fn ($i) => $this->indirizziPer($verbale, 'impresa', $i))->all(),
                $verbale->artigianiPresenti->flatMap(fn ($a) => $this->indirizziPer($verbale, 'artigiano', $a))->all(),
                [$cantiere->committente_email],
                $this->indirizziPer($verbale, 'tecnico', $cantiere->direttoreLavori),
                $cse,
            ),
        };

        return array_values(array_unique(array_filter(
            array_map('trim', array_merge($indirizzi, $verbale->email_extra ?? [])),
            fn ($mail) => $mail && filter_var($mail, FILTER_VALIDATE_EMAIL),
        )));
    }

    /**
     * Gli indirizzi di un soggetto a cui va questo verbale: quelli scelti, se
     * una scelta c'è e ne resta almeno uno, altrimenti tutti.
     *
     * @return list<string>
     */
    protected function indirizziPer(Verbale $verbale, string $tipo, $entita): array
    {
        if ($entita === null) {
            return [];
        }

        $tutti = $entita->indirizzi();
        $scelti = $verbale->indirizzi_scelti["{$tipo}:{$entita->getKey()}"] ?? null;

        if ($scelti === null) {
            return $tutti;
        }

        $voluti = array_map('mb_strtolower', $scelti);
        $rimasti = array_values(array_filter($tutti, fn ($email) => in_array(mb_strtolower($email), $voluti, true)));

        return $rimasti !== [] ? $rimasti : $tutti;
    }

    protected function applica(Verbale $verbale, array $data): void
    {
        $verbale->fill([
            'titolo' => $data['titolo'] ?? null,
            'data_verbale' => $data['data_verbale'],
            'contenuto' => $data['contenuto'] ?? null,
            'tags' => $data['tags'] ?? [],
            'email_extra' => $data['email_extra'] ?? [],
            'indirizzi_scelti' => $this->scelteDaSalvare($data['indirizzi_scelti'] ?? []),
        ])->save();

        if ($verbale->isProvvedimento()) {
            $verbale->fill([
                'provvedimento' => $data['provvedimento'],
                'inosservanze' => array_values(array_unique($data['inosservanze'] ?? [])) ?: null,
                // Le proposte sono della segnalazione: altrove non si salvano.
                'proposte' => $data['provvedimento'] === 'segnalazione'
                    ? (array_values(array_unique($data['proposte'] ?? [])) ?: null)
                    : null,
                'termine_adeguamento' => $data['provvedimento'] === 'contestazione' ? ($data['termine_adeguamento'] ?? null) : null,
                'precedente_id' => $data['precedente_id'] ?? null,
            ])->save();
        }

        $verbale->impresePresenti()->sync($data['imprese_presenti'] ?? []);
        $verbale->artigianiPresenti()->sync($data['artigiani_presenti'] ?? []);

        if (array_key_exists('punti_nota', $data)) {
            $this->sincronizzaPunti($verbale, $data['punti_nota'] ?? []);
        }

        if (array_key_exists('verifiche', $data)) {
            $this->sincronizzaVerifiche($verbale, $data['verifiche'] ?? []);
        }
    }

    /**
     * Rifà gli esiti delle verifiche ricorrenti, nell'ordine in cui arrivano.
     *
     * Si salvano solo le righe su cui si è detto qualcosa — un esito, un
     * commento, o tutti e due: nessuno dei due è obbligatorio, e una verifica
     * lasciata vuota non deve comparire nel verbale come se fosse stata fatta.
     *
     * Il testo si **ricopia** dall'elenco del cantiere finché il verbale è una
     * bozza, come per i punti dalle note. Una riga la cui verifica è stata
     * tolta dall'elenco nel frattempo arriva con `esito_id` e tiene il testo
     * che aveva: chi l'aveva già compilata non la perde.
     *
     * @param  list<array{verifica_id?: ?int, esito_id?: ?int, esito?: ?string, commento?: ?string}>  $righe
     */
    protected function sincronizzaVerifiche(Verbale $verbale, array $righe): void
    {
        $prima = $verbale->esitiVerifiche()->get()->keyBy('id');
        $elenco = VerificaCantiere::where('cantiere_id', $verbale->cantiere_id)->get()->keyBy('id');

        $verbale->esitiVerifiche()->delete();

        $ordine = 0;
        $viste = [];

        foreach ($righe as $riga) {
            $esito = in_array($riga['esito'] ?? null, EsitoVerifica::ESITI, true) ? $riga['esito'] : null;
            $commento = trim((string) ($riga['commento'] ?? '')) ?: null;

            if ($esito === null && $commento === null) {
                continue;
            }

            $verifica = isset($riga['verifica_id']) ? $elenco->get($riga['verifica_id']) : null;
            $vecchia = isset($riga['esito_id']) ? $prima->get($riga['esito_id']) : null;

            if ($verifica !== null) {
                // Due righe per la stessa verifica sarebbero due esiti diversi
                // per lo stesso controllo: vale la prima.
                if (isset($viste[$verifica->id])) {
                    continue;
                }
                $viste[$verifica->id] = true;
            } elseif ($vecchia === null) {
                // Né nell'elenco del cantiere né già in questo verbale: un id
                // di un altro cantiere, o inventato.
                continue;
            }

            EsitoVerifica::create([
                'verbale_id' => $verbale->id,
                'verifica_id' => $verifica?->id,
                'ordine' => ++$ordine,
                'descrizione' => $verifica?->descrizione ?? $vecchia->descrizione,
                'esito' => $esito,
                'commento' => $commento,
            ]);
        }
    }

    /**
     * Le scelte degli indirizzi come arrivano dal modulo, ripulite.
     *
     * Solo chiavi «impresa:id» e «tecnico:id», indirizzi senza spazi e senza
     * doppioni. Una scelta vuota non si salva: «a nessuno» non è una delle due
     * risposte che il modulo chiede — tutti, o solo alcuni — e salvarla
     * vorrebbe dire un'impresa presente che non riceve il verbale senza che
     * nessuno l'abbia deciso.
     *
     * @return array<string, list<string>>|null
     */
    protected function scelteDaSalvare(array $scelte): ?array
    {
        $pulite = [];

        foreach ($scelte as $chiave => $indirizzi) {
            if (! is_string($chiave) || ! preg_match('/^(impresa|artigiano|tecnico):\d+$/', $chiave) || ! is_array($indirizzi)) {
                continue;
            }

            $unici = [];

            foreach ($indirizzi as $indirizzo) {
                $indirizzo = trim((string) $indirizzo);
                $unici[mb_strtolower($indirizzo)] ??= $indirizzo;
            }

            unset($unici['']);

            if ($unici !== []) {
                $pulite[$chiave] = array_values($unici);
            }
        }

        return $pulite === [] ? null : $pulite;
    }

    /**
     * Rifà i punti presi dalle note, nell'ordine in cui sono stati scelti.
     *
     * Il testo si **ricopia** ogni volta: finché il verbale è una bozza, una
     * nota corretta nel frattempo deve arrivare aggiornata. Dall'invio in poi
     * il verbale non si tocca più, e la copia resta quella — che è il punto di
     * averla. Vedi `PuntoNotaVerbale`.
     *
     * @param  list<int>  $idNote
     */
    protected function sincronizzaPunti(Verbale $verbale, array $idNote): void
    {
        $verbale->puntiNota()->delete();

        if ($idNote === []) {
            return;
        }

        $note = NotaCantiere::with(['autore:id,name', 'allegati', 'aggiornamenti.autore:id,name'])
            ->where('cantiere_id', $verbale->cantiere_id)
            ->whereIn('id', $idNote)
            ->get()
            ->keyBy('id');

        $ordine = 0;

        // Si scorre l'elenco arrivato, non quello del database: l'ordine in cui
        // l'utente ha scelto i punti è l'ordine in cui vuole leggerli.
        foreach ($idNote as $id) {
            $nota = $note->get($id);

            if ($nota === null) {
                continue;
            }

            PuntoNotaVerbale::create([
                'verbale_id' => $verbale->id,
                'nota_id' => $nota->id,
                'ordine' => ++$ordine,
                // Una nota fatta solo di foto non ha testo: nel verbale resta
                // almeno scritto che cosa portava, invece di un punto vuoto.
                'testo' => ($nota->testo !== ''
                    ? $nota->testo
                    : 'Allegati: '.$nota->allegati->pluck('nome')->join(', '))
                    // Il seguito viaggia con la nota: un punto che dice «manca
                    // il POS» quando il POS è arrivato racconterebbe il falso.
                    .$nota->aggiornamenti->map(fn ($a) => "\n\n*Aggiornamento del "
                        .$a->data->format('d/m/Y')
                        .($a->autore ? ' ('.$a->autore->name.')' : '')
                        .'*: '.$a->testo)->join(''),
                'autore' => $nota->autore?->name,
                // La data del fatto, non quella in cui è stata ricopiata.
                'scritta_il' => $nota->data,
            ]);
        }
    }

    protected function conRelazioni(Verbale $verbale): Verbale
    {
        return $verbale->fresh(self::RELAZIONI);
    }

    protected function validateData(Request $request, Cantiere $cantiere, string $tipo): array
    {
        $impreseIds = $cantiere->imprese()->pluck('imprese.id')->all();
        $artigianiIds = $cantiere->artigiani()->pluck('artigiani.id')->all();

        $regole = [
            'titolo' => ['nullable', 'string', 'max:255'],
            'data_verbale' => ['required', 'date'],
            'contenuto' => ['nullable', 'string'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'email_extra' => ['nullable', 'array'],
            'email_extra.*' => ['email'],
            'indirizzi_scelti' => ['nullable', 'array'],
            'indirizzi_scelti.*' => ['array', 'min:1'],
            'indirizzi_scelti.*.*' => ['email'],
            'imprese_presenti' => ['nullable', 'array'],
            'imprese_presenti.*' => [Rule::in($impreseIds)],
            'artigiani_presenti' => ['nullable', 'array'],
            'artigiani_presenti.*' => [Rule::in($artigianiIds)],
        ];

        // I punti dalle note solo sui verbali di cantiere: su un sopralluogo
        // accettarli in silenzio vorrebbe dire salvare un dato che nessuna
        // schermata mostra.
        if ($tipo === Verbale::CANTIERE) {
            $regole['punti_nota'] = ['sometimes', 'array'];
            $regole['punti_nota.*'] = ['integer'];
        }

        // I campi dei provvedimenti. Il precedente dev'essere un provvedimento
        // dello stesso cantiere: la catena non attraversa i cantieri.
        if ($tipo === Verbale::PROVVEDIMENTO) {
            $regole['provvedimento'] = ['required', Rule::in(array_keys(ProvvedimentiCse::SPECIE))];
            $regole['inosservanze'] = ['nullable', 'array'];
            $regole['inosservanze.*'] = [Rule::in(array_keys(ProvvedimentiCse::inosservanzePiatte()))];
            $regole['proposte'] = ['nullable', 'array'];
            $regole['proposte.*'] = [Rule::in(array_keys(ProvvedimentiCse::PROPOSTE))];
            $regole['termine_adeguamento'] = ['nullable', 'date'];
            $regole['precedente_id'] = ['nullable', 'integer', Rule::exists('verbali', 'id')
                ->where('cantiere_id', $cantiere->id)
                ->where('tipo', Verbale::PROVVEDIMENTO)];
        }

        // Le verifiche ricorrenti solo sui sopralluoghi, per la stessa ragione:
        // sono della sicurezza, e un verbale di riunione non le mostra.
        if ($tipo === Verbale::SICUREZZA) {
            $regole['verifiche'] = ['sometimes', 'array'];
            $regole['verifiche.*'] = ['array'];
            $regole['verifiche.*.verifica_id'] = ['nullable', 'integer'];
            $regole['verifiche.*.esito_id'] = ['nullable', 'integer'];
            $regole['verifiche.*.esito'] = ['nullable', Rule::in(EsitoVerifica::ESITI)];
            $regole['verifiche.*.commento'] = ['nullable', 'string', 'max:2000'];
        }

        return $request->validate($regole, [
            // Il modulo non lo lascia fare; questo è per chi scrive la richiesta
            // a mano, e il messaggio di serie direbbe «indirizzi_scelti.impresa:12».
            'indirizzi_scelti.*.min' => 'Per ogni impresa va scelto almeno un indirizzo, oppure tutti.',
            'indirizzi_scelti.*.*.email' => 'Fra gli indirizzi scelti ce n\'è uno che non è un indirizzo email.',
            'provvedimento.required' => 'Scegli quale provvedimento stai scrivendo.',
            'precedente_id.exists' => 'Il provvedimento a cui fa seguito non è di questo cantiere.',
        ]);
    }

    /** La specie di verbale su cui si sta lavorando. */
    protected function tipoRichiesto(Request $request): string
    {
        $tipo = $request->input('tipo', Verbale::SICUREZZA);

        abort_unless(
            in_array($tipo, [Verbale::SICUREZZA, Verbale::CANTIERE, Verbale::PROVVEDIMENTO], true),
            422,
            'Specie di verbale sconosciuta.'
        );

        return $tipo;
    }

    /**
     * I tre controlli che servono: il cantiere si vede, il cantiere usa quel
     * modulo, e chi sta guardando ce l'ha.
     *
     * Il terzo di solito lo farebbe il middleware `module:`, ma qui il modulo
     * dipende dal tipo del verbale e le rotte sono comuni: se non si facesse
     * qui, chi ha solo il modulo verbali potrebbe leggere quelli di sicurezza.
     */
    protected function assicuraAccesso(?Cantiere $cantiere, Request $request, string $tipo): void
    {
        // Null quando il verbale è di un altro studio: `verbali` non porta lo
        // scope sul tenant, ma il cantiere sì, e dal verbale non si arriva a
        // un cantiere che non si può vedere. Prima finiva in un TypeError, cioè
        // in un 500: non esponeva niente, ma distinguere 500 da 404 diceva
        // quali id esistono negli altri studi. Ora è un 404 come per un id
        // che non c'è.
        abort_if($cantiere === null, 404);
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        $modulo = Verbale::MODULO[$tipo];
        $nome = $tipo === Verbale::CANTIERE ? 'I verbali di cantiere non sono' : 'La sicurezza non è';  // i provvedimenti sono della sicurezza

        abort_unless($cantiere->usaModulo($modulo), 403, "{$nome} in uso su questo cantiere.");
        abort_unless(in_array($modulo, $request->user()->moduliAttivi(), true), 403, 'Modulo non attivo.');
    }

    /**
     * Scrivere un verbale di sopralluogo è lavoro della sicurezza, e chiede la
     * capacità `sicurezza` sul cantiere: il direttore lavori lo legge, il
     * coordinatore lo scrive. I verbali di cantiere restano di chiunque veda
     * il cantiere, come le note.
     */
    protected function assicuraScrittura(Cantiere $cantiere, Request $request, string $tipo): void
    {
        if (Verbale::MODULO[$tipo] === 'sicurezza') {
            abort_unless($cantiere->puoModificare($request->user(), Cantiere::SICUREZZA), 403, 'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.');
        }
    }

    /**
     * La foto dev'essere di questo verbale: senza il controllo, l'id di una
     * foto altrui passato a una rotta a cui si ha accesso la cancellerebbe.
     */
    protected function diQuestoVerbale(FotoVerbale $foto, Verbale $verbale): void
    {
        abort_unless($foto->verbale_id === $verbale->id, 404);
    }
}

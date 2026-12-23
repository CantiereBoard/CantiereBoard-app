<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\GruppoLivelli;
use App\Models\Inquadratura;
use App\Models\Lucido;
use App\Models\VersioneDisegno;
use App\Services\AppuntiNelDxf;
use App\Services\ConversioneDwg;
use App\Services\FoglioAppunti;
use App\Services\PresaFoglio;
use App\Services\SpazioOccupato;
use App\Services\TabellaLayerDxf;
use App\Services\TratteggiDxf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I disegni di un cantiere (modulo disegni).
 *
 * Come i diagrammi di Gantt, il disegno non ha permessi propri: eredita quelli
 * del cantiere. Chi vede il cantiere vede i suoi disegni.
 *
 * Il lavoro vero è tutto al caricamento — conversione da DWG e lettura dei
 * livelli — e avviene dentro la richiesta, non in coda. È una scelta: chi
 * carica un disegno vuole sapere subito se è leggibile, e un errore che arriva
 * per email cinque minuti dopo, quando il file è già stato chiuso, non serve a
 * nessuno. Su un disegno normale la conversione dura qualche secondo.
 */
class DisegnoController extends Controller
{
    /** Le cartelle sul disco: l'originale da una parte, il derivato dall'altra. */
    protected const CARTELLA_ORIGINALI = 'disegni';
    protected const CARTELLA_VISTE = 'disegni/vista';
    protected const CARTELLA_MINIATURE = 'disegni/miniature';

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraCantiere($cantiere, $request);

        // `caricato_da` legge la relazione: senza il with() sarebbe una query
        // per ogni riga dell'elenco.
        // Gruppi e inquadrature arrivano con l'elenco: sono poche righe di
        // nomi, servono al pannello appena si apre una tavola, e soprattutto
        // servono *tutte* per scegliere da quale altra tavola ereditarle.
        // Senza i temporanei: sono tavole che qualcuno sta solo guardando, e
        // in elenco passerebbero per disegni del cantiere.
        $disegni = $cantiere->disegni()
            ->conservati()
            ->with(['utente:id,name', 'gruppi', 'inquadrature'])
            ->get()
            ->makeHidden('layers');

        return response()->json([
            'disegni' => $disegni,
            // Se il server non ha il convertitore, l'interfaccia lo dice prima
            // che qualcuno provi a caricare un DWG e si prenda un errore.
            'converte_dwg' => app(ConversioneDwg::class)->disponibile(),
        ]);
    }

    /**
     * Il singolo disegno, con lo stato dei livelli.
     *
     * Separato dall'elenco perché i livelli sono tanti — un disegno
     * architettonico ne ha facilmente cinquanta — e servono solo a chi apre il
     * disegno per guardarlo.
     */
    public function show(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        // I lucidi arrivano con il disegno e non con l'elenco: sono i tratti
        // veri e propri, cioè migliaia di coordinate, e servono solo a chi la
        // tavola la sta aprendo per guardarla.
        //
        // Il cantiere è due colonne, e serve al visualizzatore: il nome del
        // file che si condivide lo mette davanti a quello della tavola, perché
        // dall'altra parte arriva in una chat piena di allegati e «Pianta piano
        // terra» da solo non dice di quale cantiere si parli. Finora la
        // relazione non veniva caricata e quel nome restava sempre fuori.
        return response()->json($disegno->load([
            'cantiere:id,nome', 'utente:id,name', 'gruppi', 'inquadrature', 'lucidi.utente:id,name',
            // Le versioni precedenti, per sceglierne una da guardare o da
            // mandare con un link. Con i loro livelli: aprendone una, il
            // visualizzatore li applica come quelli della versione attuale.
            'versioni.utente:id,name',
        ]));
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraCantiere($cantiere, $request);

        $request->validate([
            'file' => ['required', 'file', 'max:51200'], // 50 MB, come i documenti
            'nome' => ['nullable', 'string', 'max:255'],
            'descrizione' => ['nullable', 'string'],
            // Aperto solo per guardarlo: vedi `conserva()`.
            'temporaneo' => ['sometimes', 'boolean'],
        ]);

        $temporaneo = $request->boolean('temporaneo');

        // Chi ne apre uno nuovo si porta via i suoi vecchi rimasti indietro:
        // così la pulizia avviene anche dove lo scheduler non gira.
        if ($temporaneo) {
            Disegno::eliminaTemporaneiScaduti($request->user()->id);
        }

        $file = $request->file('file');

        // Anche la tavola aperta solo per guardarla occupa il disco finché non
        // scade: conta come le altre.
        $preparato = $this->preparaFile($file, $request, $cantiere->organization_id);

        $nomeFile = $file->getClientOriginalName();

        $disegno = $cantiere->disegni()->create([
            'user_id' => $request->user()->id,
            // Il taglio a 255 vale per il ripiego, non per quello che si scrive:
            // quello lo limita già la validazione. Un nome di file lunghissimo
            // esiste, ed è meglio troncarlo che rifiutare il caricamento.
            'nome' => $request->input('nome') ?: mb_substr(pathinfo($nomeFile, PATHINFO_FILENAME), 0, 255),
            'descrizione' => $request->input('descrizione'),
            'formato' => $preparato['formato'],
            'file_path' => $preparato['file_path'],
            'nome_file' => $preparato['nome_file'],
            'dimensione' => $preparato['dimensione'],
            'dxf_path' => $preparato['dxf_path'],
            'layers' => $preparato['layers'],
            'unita' => $preparato['unita'],
            'temporaneo' => $temporaneo,
        ]);

        return response()->json($disegno->load(['utente:id,name', 'gruppi', 'inquadrature']), 201);
    }

    /**
     * Una pagina per appunti, nuova: un A4 bianco, a righe, a quadretti o a
     * puntini su cui scrivere a mano.
     *
     * Non si carica niente: il PDF lo scrive `FoglioAppunti`, e da lì in poi
     * il foglio è una planimetria PDF come le altre — si apre, ci si scrive
     * sopra con gli appunti, si condivide, finisce nello ZIP. È il motivo per
     * cui è un file vero e non un foglio che il browser si inventa: chi lo
     * scarica si porta via una pagina che si stampa, e il resto del modulo
     * non deve sapere che esiste.
     *
     * Nasce **calibrato in centimetri**: le coordinate sono punti del foglio,
     * e la misura vera del punto si conosce. Il metro su un foglio di appunti
     * misura il foglio — che è quello che ci si aspetta da un righello.
     */
    public function creaFoglio(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraCantiere($cantiere, $request);
        abort_unless($request->user()->puoScrivere(), 403, 'Accesso in sola lettura.');

        $data = $request->validate([
            'nome' => ['nullable', 'string', 'max:255'],
            'descrizione' => ['nullable', 'string'],
            'sfondo' => ['required', Rule::in(FoglioAppunti::SFONDI)],
            'orizzontale' => ['sometimes', 'boolean'],
        ], [
            'sfondo.in' => 'Lo sfondo può essere bianco, a righe, a quadretti o a puntini.',
        ]);

        $pdf = app(FoglioAppunti::class)->scrivi($data['sfondo'], $request->boolean('orizzontale'));

        app(SpazioOccupato::class)->assicuraPosto($request->user(), strlen($pdf), $cantiere->organization_id);

        // Il nome di ripiego è quello che si scriverebbe in cima al foglio: di
        // cosa sono questi appunti non lo sa nessuno, di quando sì.
        $nome = ($data['nome'] ?? null) ?: 'Appunti del '.now()->format('d/m/Y');
        $percorso = self::CARTELLA_ORIGINALI.'/'.Str::random(40).'.pdf';

        Storage::disk('public')->put($percorso, $pdf);

        $disegno = $cantiere->disegni()->create([
            'user_id' => $request->user()->id,
            'nome' => $nome,
            'descrizione' => $data['descrizione'] ?? null,
            'formato' => Disegno::FORMATO_PDF,
            'sfondo' => $data['sfondo'],
            'file_path' => $percorso,
            'nome_file' => $this->nomeFileFoglio($nome),
            'dimensione' => strlen($pdf),
            'dxf_path' => null,
            'layers' => null,
            'unita' => 'cm',
            'calibrazione' => 72 / 2.54,
        ]);

        return response()->json($disegno->load(['utente:id,name', 'gruppi', 'inquadrature']), 201);
    }

    /**
     * Cambia lo sfondo di una pagina per appunti: si riscrive il PDF.
     *
     * La pagina resta della stessa misura e nello stesso verso, quindi gli
     * appunti — che stanno in coordinate del foglio — restano esattamente dove
     * sono: cambia la carta, non quello che ci si è scritto sopra.
     *
     * Il file si riscrive **al suo posto**, non accanto: i link in sola
     * lettura e le copie aperte in altri browser lo richiedono allo stesso
     * indirizzo e vedono lo sfondo nuovo alla prossima apertura. La miniatura
     * invece se ne va: mostrava la carta di prima, e il visualizzatore ne
     * rifà una appena ha ridisegnato.
     */
    public function cambiaSfondo(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');
        abort_unless($disegno->eFoglio(), 422, 'Lo sfondo si cambia solo su una pagina per appunti.');

        $data = $request->validate([
            'sfondo' => ['required', Rule::in(FoglioAppunti::SFONDI)],
        ], [
            'sfondo.in' => 'Lo sfondo può essere bianco, a righe, a quadretti o a puntini.',
        ]);

        $disco = Storage::disk('public');
        $foglio = app(FoglioAppunti::class);
        $prima = $disegno->file_path && $disco->exists($disegno->file_path) ? $disco->get($disegno->file_path) : '';

        $pdf = $foglio->scrivi($data['sfondo'], $foglio->eOrizzontale($prima));

        // Solo quello che cresce: i puntini pesano più del foglio bianco, e uno
        // studio senza più spazio non deve poterli aggiungere. Tornare al
        // bianco invece libera, e non si nega mai.
        $crescita = strlen($pdf) - strlen($prima);
        if ($crescita > 0) {
            app(SpazioOccupato::class)->assicuraPosto($request->user(), $crescita, $disegno->cantiere->organization_id, 'sfondo');
        }

        $disco->put($disegno->file_path, $pdf);

        if ($disegno->miniatura_path) {
            $disco->delete($disegno->miniatura_path);
        }

        $disegno->forceFill([
            'sfondo' => $data['sfondo'],
            'dimensione' => strlen($pdf),
            'miniatura_path' => null,
        ])->save();

        return response()->json($disegno->load('utente:id,name')->makeHidden('layers'));
    }

    /**
     * Un disegno aperto solo per guardarlo diventa un disegno del cantiere.
     *
     * Il file è già stato caricato e convertito quando lo si è aperto: tenerlo
     * vuol dire togliere il segno di temporaneo e dargli un nome vero. Quello
     * che ci si è fatto sopra nel frattempo — l'unità di misura corretta, la
     * calibrazione, gli appunti salvati — resta, perché è sulla stessa riga.
     *
     * La data di caricamento diventa adesso: è il momento in cui la tavola
     * entra fra i disegni, ed è quello che l'elenco deve raccontare.
     */
    public function conserva(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');
        abort_unless($disegno->temporaneo, 422, 'Questo disegno è già fra quelli del cantiere.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'descrizione' => ['nullable', 'string'],
        ]);

        $disegno->fill($data + ['temporaneo' => false]);
        $disegno->created_at = now();
        $disegno->save();

        return response()->json($disegno->load(['utente:id,name', 'gruppi', 'inquadrature'])->makeHidden('layers'));
    }

    // --- Versioni ------------------------------------------------------------

    /**
     * Una versione nuova della stessa tavola.
     *
     * È la revisione della pianta che arriva dallo stesso file di CAD: stessa
     * origine, stessa scala, stessa unità. Per questo appunti, inquadrature,
     * gruppi, punti delle foto e link restano sulla tavola e cadono nello
     * stesso punto — stanno tutti in coordinate del disegno. La versione che
     * c'era passa fra le precedenti, con i suoi file, e si può ancora aprire.
     *
     * Che la revisione abbia davvero «la stessa impostazione» qui si controlla
     * solo dove il file lo dice:
     *
     * - **lo stesso tipo**: un PDF dopo un PDF, un DWG o un DXF dopo un DWG o un
     *   DXF. Le coordinate di un PDF sono punti del foglio, quelle di un CAD
     *   metri o millimetri: passare dall'uno all'altro sposterebbe ogni appunto;
     * - **la stessa unità**, se il file nuovo ne dichiara una e la tavola ne ha
     *   già una: un DXF in millimetri al posto di uno in metri renderebbe gli
     *   appunti mille volte più piccoli.
     *
     * Origine e scala il file non le dichiara in modo confrontabile: quelle le
     * garantisce chi carica, e l'interfaccia lo dice nel momento in cui sceglie
     * il file.
     */
    public function caricaVersione(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');
        abort_if($disegno->temporaneo, 422, 'Questa tavola è aperta solo per guardarla: tienila fra quelle del cantiere prima di aggiornarla.');
        // Una pagina per appunti non ha un file da cui arrivi una revisione:
        // l'ha scritta il server, e si cambia cambiandone lo sfondo.
        abort_if($disegno->eFoglio(), 422, 'Una pagina per appunti non ha versioni: se ne crea una nuova.');

        $request->validate([
            'file' => ['required', 'file', 'max:51200'],
        ]);

        $file = $request->file('file');
        $formato = $this->formato($file);

        if (($formato === Disegno::FORMATO_PDF) !== $disegno->ePdf()) {
            throw ValidationException::withMessages([
                'file' => $disegno->ePdf()
                    ? 'Questa tavola è una planimetria PDF: la versione nuova deve essere anche lei un PDF.'
                    : 'Questa tavola è un disegno di CAD: la versione nuova deve essere un DWG o un DXF.',
            ]);
        }

        $preparato = $this->preparaFile($file, $request, $disegno->cantiere->organization_id);

        if ($preparato['unita'] && $disegno->unita && $preparato['unita'] !== $disegno->unita) {
            $this->cancellaPreparato($preparato);

            throw ValidationException::withMessages([
                'file' => "La versione nuova è disegnata in {$preparato['unita']}, la tavola in {$disegno->unita}: "
                    .'gli appunti non cadrebbero più al loro posto. Esportala dal CAD con la stessa unità.',
            ]);
        }

        $disegno->nuovaVersione($preparato, $request->user());

        return response()->json($disegno->fresh()->load([
            'cantiere:id,nome', 'utente:id,name', 'gruppi', 'inquadrature', 'lucidi.utente:id,name', 'versioni.utente:id,name',
        ]));
    }

    /** Il file che il visualizzatore legge per una versione precedente. */
    public function vistaVersione(Request $request, VersioneDisegno $versione): StreamedResponse
    {
        abort_unless($versione->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        return $this->rispondiVista($versione);
    }

    public function originaleVersione(Request $request, VersioneDisegno $versione): StreamedResponse
    {
        abort_unless($versione->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');
        abort_unless(Storage::disk('public')->exists($versione->file_path), 404);

        return Storage::disk('public')->download($versione->file_path, $versione->nome_file);
    }

    /**
     * Toglie una versione precedente, con i suoi file.
     *
     * Quella attuale non passa di qui: è il disegno, e si toglie eliminando la
     * tavola. Un link fermo sulla versione tolta torna a seguire l'ultima —
     * meglio una tavola più nuova di un link che smette di funzionare.
     */
    public function eliminaVersione(Request $request, VersioneDisegno $versione): JsonResponse
    {
        abort_unless($versione->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');

        $versione->disegno->link()->where('versione', $versione->numero)->update(['versione' => null]);
        $versione->eliminaConIFile();

        return response()->json(null, 204);
    }

    /**
     * Si cambiano il nome, la descrizione e l'unità di misura. Non il file:
     * quello si aggiorna caricando una versione nuova (`caricaVersione`), che
     * tiene la precedente invece di sovrascriverla.
     *
     * **L'unità si può correggere** perché il file spesso non la dichiara:
     * `$INSUNITS` è facoltativo e in un DXF esportato di fretta vale zero, e
     * allora il metro può solo dire «4500 unità di disegno» — un numero da
     * interpretare, cioè il contrario di quello che serve in cantiere. Chi il
     * disegno lo conosce sa che sono millimetri, e questo è il posto dove
     * dirlo: resta sulla tavola e vale per chiunque la apra dopo.
     *
     * I campi sono tutti `sometimes` perché arrivano da due posti diversi — il
     * nome dall'elenco, l'unità dal metro — e chi manda l'uno non deve essere
     * costretto a rimandare anche l'altro.
     */
    public function update(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $data = $request->validate([
            'nome' => ['sometimes', 'required', 'string', 'max:255'],
            'descrizione' => ['sometimes', 'nullable', 'string'],
            // Null è un valore buono: vuol dire «non lo so», ed è quello che
            // dice il file quando non dichiara niente.
            'unita' => ['sometimes', 'nullable', Rule::in(Disegno::UNITA)],
            // Quante unità di disegno fanno un'unità vera: la si prende
            // misurando qualcosa di noto su una planimetria PDF, dove le
            // coordinate sono punti tipografici e da sole non dicono niente.
            // Il tetto è largo apposta — un PDF in punti calibrato in
            // chilometri dà numeri piccolissimi, uno in millimetri numeri
            // grandi — e serve solo a fermare i valori assurdi.
            'calibrazione' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
        ], [
            'unita.in' => 'Questa unità di misura non è fra quelle previste.',
            'calibrazione.gt' => 'La misura di riferimento deve essere maggiore di zero.',
        ]);

        $disegno->fill($data);

        // Il file di una pagina per appunti non ha un nome suo — l'ha scritto
        // il server — e scaricato deve chiamarsi come il foglio, anche dopo
        // averlo rinominato. Quello di una tavola caricata invece è il nome
        // con cui è arrivata, e resta.
        if ($disegno->eFoglio() && $disegno->isDirty('nome')) {
            $disegno->nome_file = $this->nomeFileFoglio($disegno->nome);
        }

        $disegno->save();

        return response()->json($disegno->load('utente:id,name')->makeHidden('layers'));
    }

    /**
     * Il DXF che il visualizzatore legge.
     *
     * Passa da qui e non da un indirizzo statico perché il disco `public` è
     * raggiungibile dal web: chiedere il file all'API significa che i permessi
     * del cantiere valgono anche per i disegni.
     */
    public function dxf(Request $request, Disegno $disegno): StreamedResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');
        // Una planimetria PDF si guarda dall'originale: vedi `originale()`.
        abort_if($disegno->ePdf(), 404, 'Questa tavola non ha un DXF: è una planimetria PDF.');

        return $this->rispondiVista($disegno);
    }

    /**
     * Il file da mostrare di una versione, attuale o precedente: il DXF
     * derivato, o il PDF stesso. Lo usano anche i link pubblici.
     */
    public static function rispondiVista(Disegno|VersioneDisegno $versione, array $intestazioni = []): StreamedResponse
    {
        $percorso = $versione->ePdf() ? $versione->file_path : $versione->dxf_path;

        abort_unless($percorso && Storage::disk('public')->exists($percorso), 404, 'Disegno non trovato.');

        return Storage::disk('public')->response($percorso, null, $intestazioni + [
            'Content-Type' => $versione->ePdf() ? 'application/pdf' : 'application/dxf',
        ]);
    }

    /**
     * Il disegno con dentro i fogli di appunti, come layer veri.
     *
     * Si esce in **DXF** anche da un DWG, e non per comodità: LibreDWG sa
     * scrivere DWG solo fino a r2000 e con uno scrittore che i suoi autori
     * chiamano sperimentale. Un DWG del 2018 tornerebbe indietro di vent'anni
     * di formato per aggiungergli quattro polilinee. L'originale resta
     * scaricabile intatto da `originale()`, che è il posto giusto per averlo
     * com'era.
     *
     * ## Da dove si parte, e perché non dal file di visualizzazione
     *
     * Il `dxf_path` è il derivato per il browser: ha tutti i livelli accesi e
     * scongelati (vedi `TabellaLayerDxf`) e i tratteggi troppo fitti resi pieni
     * (vedi `TratteggiDxf`). Vanno benissimo a schermo e sarebbero due
     * alterazioni in un file che torna in CAD — livelli riaccesi che il
     * progettista aveva congelato, campiture diventate macchie. Si riparte
     * quindi dall'originale: se è un DXF, quello; se è un DWG, una conversione
     * fatta adesso, che costa un secondo e mezzo e non porta le normalizzazioni.
     *
     * ## I fogli arrivano dal browser
     *
     * Come per il PDF degli appunti: quello che si scarica è **quello che si
     * vede**, e il foglio di sessione vive solo nel browser di chi lo scrive —
     * il server non ce l'ha e non può averlo. Chiedere al client cosa mostrare è
     * l'unico modo di far combaciare le due cose.
     */
    public function dxfConAppunti(Request $request, Disegno $disegno): BinaryFileResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        // Da una planimetria PDF non esce un DXF. Il PDF è un foglio stampato,
        // non geometria di CAD: quello che se ne ricaverebbe sarebbe un
        // disegno inventato, e chi lo riaprisse crederebbe di avere la tavola.
        // Gli appunti da lì si portano via come immagine o come PDF.
        abort_if($disegno->ePdf(), 422, 'Da una planimetria PDF non si ricava un DXF.');

        $dati = $request->validate([
            'fogli' => ['present', 'array', 'max:50'],
            'fogli.*.nome' => ['required', 'string', 'max:200'],
            // Gli stessi tetti del salvataggio di un lucido: servono a impedire
            // che una richiesta costruita a mano faccia masticare al server
            // cento megabyte di JSON, non a limitare chi disegna.
            'fogli.*.tratti' => ['present', 'array', 'max:5000'],
            ...$this->regoleSegni('fogli.*.tratti'),
        ]);

        $partenza = null;   // la conversione temporanea, se è servita

        // `tempnam()` **crea** il file e restituisce il suo nome: appendergli
        // un'estensione lascerebbe dietro il file vero, vuoto, a ogni
        // scaricamento. L'estensione qui non serve a niente — il nome che
        // conta è quello nell'intestazione della risposta.
        $risultato = tempnam(sys_get_temp_dir(), 'appunti-');

        try {
            $origine = $this->dxfDiPartenza($disegno, $partenza);

            app(AppuntiNelDxf::class)->scrivi($origine, $dati['fogli'], $risultato);
        } catch (RuntimeException $e) {
            if (is_file($risultato)) {
                unlink($risultato);
            }

            throw ValidationException::withMessages(['fogli' => $e->getMessage()]);
        } finally {
            if ($partenza !== null && is_file($partenza)) {
                unlink($partenza);
            }
        }

        // `deleteFileAfterSend`: il temporaneo se ne va da solo quando la
        // risposta è finita. Cancellarlo prima vorrebbe dire spedire un file
        // che non c'è più.
        return response()->download(
            $risultato,
            $this->nomeFileSicuro($disegno->nome).' - appunti.dxf',
            ['Content-Type' => 'application/dxf'],
        )->deleteFileAfterSend(true);
    }

    /**
     * Il DXF da cui partire per scriverci sopra gli appunti.
     *
     * @param  string|null  $temporaneo  valorizzato se si è dovuto convertire
     */
    protected function dxfDiPartenza(Disegno $disegno, ?string &$temporaneo): string
    {
        $disco = Storage::disk('public');

        abort_unless($disegno->file_path && $disco->exists($disegno->file_path), 404);

        $originale = $disco->path($disegno->file_path);

        if ($disegno->formato !== Disegno::FORMATO_DWG) {
            return $originale;
        }

        $temporaneo = tempnam(sys_get_temp_dir(), 'disegno-');
        app(ConversioneDwg::class)->converti($originale, $temporaneo);

        return $temporaneo;
    }

    /**
     * Il file come è stato caricato: il DWG, se di DWG si trattava.
     *
     * È quello che serve a chi il disegno deve aprirlo in CAD per lavorarci, ed
     * è la ragione per cui l'originale non viene buttato dopo la conversione.
     *
     * Su una planimetria **PDF** è anche il file che il visualizzatore legge:
     * lì l'originale e la vista sono la stessa cosa, e una seconda rotta che
     * restituisse lo stesso file sarebbe solo un altro posto in cui sbagliare i
     * permessi. Il browser lo chiede come blob, e l'intestazione da
     * scaricamento non lo riguarda.
     */
    public function originale(Request $request, Disegno $disegno): StreamedResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');
        abort_unless(Storage::disk('public')->exists($disegno->file_path), 404);

        return Storage::disk('public')->download($disegno->file_path, $disegno->nome_file);
    }

    public function destroy(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $disegno->eliminaConIFile();

        return response()->json(null, 204);
    }

    // --- Miniatura ----------------------------------------------------------

    /**
     * La miniatura della tavola, per chi può vedere il cantiere.
     *
     * Può restare in cache: l'interfaccia la chiede con la versione
     * nell'indirizzo, e una miniatura rifatta ha un indirizzo nuovo. Privata,
     * perché dietro c'è un controllo di accesso e una cache condivisa non lo sa.
     */
    public function miniatura(Request $request, Disegno $disegno): StreamedResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');
        abort_unless(
            $disegno->miniatura_path && Storage::disk('public')->exists($disegno->miniatura_path),
            404
        );

        return Storage::disk('public')->response($disegno->miniatura_path, 'miniatura.png', [
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    /**
     * Mette o cambia la miniatura.
     *
     * **L'immagine arriva dal browser**, già composta e già piccola. Non c'è
     * alternativa: un DXF lo disegna dxf-viewer in WebGL e un PDF lo disegna
     * pdf.js, e rifare l'uno e l'altro sul server per ricavarne un francobollo
     * vorrebbe dire due motori grafici in più da tenere allineati ai primi —
     * lo stesso ragionamento del PDF degli appunti.
     *
     * Arriva in due modi. Da sola, la prima volta che la tavola viene aperta:
     * è la vista d'insieme, e porta `solo_se_manca` — se nel frattempo
     * qualcuno ne ha scelta una, quella scelta non si tocca. Oppure perché chi
     * guarda ha inquadrato il particolare che fa riconoscere la tavola e ha
     * chiesto di usare quello: allora sostituisce quella che c'era, e la
     * vecchia se ne va dal disco.
     */
    public function impostaMiniatura(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');

        $request->validate([
            // PNG e basta: è quello che il visualizzatore produce, e un
            // disegno al tratto in JPEG si riempie di aloni attorno alle linee.
            // I tetti sono larghi rispetto a quello che arriva — 480 pixel sul
            // lato lungo, qualche decina di kB — e servono a fermare chi
            // provasse a depositare qui un file qualsiasi.
            'immagine' => ['required', 'image', 'mimes:png', 'max:2048', 'dimensions:max_width=1600,max_height=1600'],
            'solo_se_manca' => ['sometimes', 'boolean'],
        ], [
            'immagine.required' => 'La miniatura non è arrivata.',
            'immagine.image' => 'La miniatura non è un\'immagine.',
            'immagine.mimes' => 'La miniatura deve essere un PNG.',
            'immagine.max' => 'La miniatura è troppo grande.',
            'immagine.dimensions' => 'La miniatura è troppo grande.',
        ]);

        $vecchia = $disegno->miniatura_path;

        if ($vecchia && $request->boolean('solo_se_manca')) {
            return response()->json(['miniatura_versione' => $disegno->miniatura_versione]);
        }

        // Fuori da `fill()`: il percorso non è un campo che si possa mandare.
        $disegno->miniatura_path = $request->file('immagine')->store(self::CARTELLA_MINIATURE, 'public');
        // Senza toccare `updated_at`: la miniatura non è una modifica della
        // tavola, e quella automatica nasce solo perché qualcuno l'ha aperta.
        $disegno->timestamps = false;
        $disegno->save();
        $disegno->timestamps = true;

        if ($vecchia) {
            Storage::disk('public')->delete($vecchia);
        }

        return response()->json(['miniatura_versione' => $disegno->miniatura_versione]);
    }

    // --- Gruppi di livelli e inquadrature -----------------------------------

    /**
     * Crea un gruppo con i livelli che si stanno guardando adesso.
     *
     * Nasce così e non da un elenco da spuntare perché è il gesto naturale: si
     * sistema il disegno finché mostra quello che serve, e a quel punto gli si
     * dà un nome. Comporre a mente l'elenco dei livelli, senza vedere il
     * risultato, è il modo migliore per sbagliarlo.
     */
    public function creaGruppo(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $gruppo = $disegno->gruppi()->create($this->validaGruppo($request, $disegno));

        return response()->json($gruppo, 201);
    }

    /** Serve soprattutto a rifare l'elenco dei livelli tenendo il nome. */
    public function aggiornaGruppo(Request $request, GruppoLivelli $gruppo): JsonResponse
    {
        abort_unless($gruppo->isVisibleTo($request->user()), 403, 'Gruppo non accessibile.');

        $gruppo->update($this->validaGruppo($request, $gruppo->disegno, $gruppo->id));

        return response()->json($gruppo);
    }

    public function eliminaGruppo(Request $request, GruppoLivelli $gruppo): JsonResponse
    {
        abort_unless($gruppo->isVisibleTo($request->user()), 403, 'Gruppo non accessibile.');

        $gruppo->delete();

        return response()->json(null, 204);
    }

    public function creaInquadratura(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $inquadratura = $disegno->inquadrature()->create($this->validaInquadratura($request, $disegno));

        return response()->json($inquadratura, 201);
    }

    /**
     * Un'inquadratura si corregge risalvandola con quello che si guarda adesso,
     * come un gruppo: è così che è nata, ed è il modo naturale di ritoccarla.
     */
    public function aggiornaInquadratura(Request $request, Inquadratura $inquadratura): JsonResponse
    {
        abort_unless($inquadratura->isVisibleTo($request->user()), 403, 'Inquadratura non accessibile.');

        $inquadratura->update($this->validaInquadratura($request, $inquadratura->disegno, $inquadratura->id));

        return response()->json($inquadratura);
    }

    public function eliminaInquadratura(Request $request, Inquadratura $inquadratura): JsonResponse
    {
        abort_unless($inquadratura->isVisibleTo($request->user()), 403, 'Inquadratura non accessibile.');

        $inquadratura->delete();

        return response()->json(null, 204);
    }

    /**
     * Prende gruppi e inquadrature da un'altra tavola dello stesso cantiere.
     *
     * Serve al momento del caricamento — la revisione nuova di una pianta
     * rifarebbe da capo lo stesso lavoro — ma è una rotta a sé e non un pezzo
     * del caricamento: capita di accorgersene dopo, e a quel punto l'unica
     * alternativa sarebbe ricaricare il file.
     */
    public function ereditaDa(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $data = $request->validate([
            // `not_in` e non `different`: quest'ultimo confronta con un altro
            // campo della richiesta, non con un valore, e passerebbe sempre.
            'da' => ['required', 'integer', Rule::notIn([$disegno->id])],
            'gruppi' => ['array'],
            'gruppi.*' => ['integer'],
            'inquadrature' => ['array'],
            'inquadrature.*' => ['integer'],
        ], [
            'da.not_in' => 'Un disegno non può ereditare da se stesso.',
        ]);

        $sorgente = Disegno::find($data['da']);

        // Stesso controllo di visibilità della tavola di destinazione: senza,
        // un id indovinato porterebbe qui i gruppi di un altro cantiere.
        abort_unless(
            $sorgente && $sorgente->isVisibleTo($request->user()),
            403,
            'Disegno di origine non accessibile.'
        );

        $presi = $disegno->eredita($sorgente, $data['gruppi'] ?? [], $data['inquadrature'] ?? []);

        return response()->json([
            'presi' => $presi,
            'gruppi' => $disegno->gruppi()->get(),
            'inquadrature' => $disegno->inquadrature()->get(),
        ]);
    }

    // --- Appunti a mano (lucidi) -------------------------------------------

    /**
     * Salva sulla tavola un foglio di appunti.
     *
     * Chi ha la sola lettura non arriva qui, e non è una dimenticanza: sul
     * disegno degli altri non si scrive. Continua però ad avere il foglio di
     * sessione, che resta nel suo browser — annotare per capirci qualcosa
     * mentre si guarda una tavola non è scrivere sul cantiere.
     */
    public function creaLucido(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');

        $lucido = $disegno->lucidi()->create($this->validaLucido($request, $disegno) + [
            'user_id' => $request->user()->id,
        ]);

        return response()->json($lucido->load('utente:id,name'), 201);
    }

    /**
     * Si riscrive il foglio intero, non il singolo tratto.
     *
     * Un foglio di appunti si continua: ci si torna sopra il giorno dopo e si
     * aggiunge una freccia. Mandare solo il tratto nuovo farebbe risparmiare
     * qualche byte e in cambio bisognerebbe decidere chi vince quando due
     * persone annotano insieme; così l'ultimo che salva ha davanti quello che
     * ha disegnato lui, che è anche quello che si aspetta.
     *
     * Che non annotino insieme lo garantisce la presa (`PresaFoglio`): un
     * foglio preso da un altro non si riscrive. Salvare prende il foglio, o
     * rinnova la presa: chi salva sta scrivendo, anche da una scheda aperta
     * prima che la presa esistesse e che non la chiede.
     */
    public function aggiornaLucido(Request $request, Lucido $lucido, PresaFoglio $prese): JsonResponse
    {
        abort_unless(
            $lucido->disegno && $lucido->disegno->userCanWrite($request->user()),
            403,
            'Appunti non accessibili in scrittura.'
        );

        $dati = $this->validaLucido($request, $lucido->disegno, $lucido->id);

        if ($altro = $prese->prendi($lucido, $request->user())) {
            return $this->foglioPreso($lucido, $altro);
        }

        $lucido->update($dati);

        return response()->json($lucido->load('utente:id,name'));
    }

    /**
     * Prende un foglio per scriverci, o rinnova la presa.
     *
     * Risponde con il foglio **com'è adesso sul server**: chi l'ha aperto
     * prima che un altro ci scrivesse ne ha una copia vecchia, e scrivendoci
     * sopra la salverebbe al posto di quella nuova. Il browser la sostituisce
     * alla sua prima del primo tratto.
     */
    public function prendiLucido(Request $request, Lucido $lucido, PresaFoglio $prese): JsonResponse
    {
        abort_unless(
            $lucido->disegno && $lucido->disegno->userCanWrite($request->user()),
            403,
            'Appunti non accessibili in scrittura.'
        );

        if ($altro = $prese->prendi($lucido, $request->user())) {
            return $this->foglioPreso($lucido, $altro);
        }

        return response()->json($lucido->load('utente:id,name')->toArray() + ['presa_per' => PresaFoglio::DURATA]);
    }

    /** Lascia il foglio: chi lo voleva può prenderlo subito, senza aspettare che scada. */
    public function lasciaLucido(Request $request, Lucido $lucido, PresaFoglio $prese): JsonResponse
    {
        abort_unless(
            $lucido->disegno && $lucido->disegno->userCanWrite($request->user()),
            403,
            'Appunti non accessibili in scrittura.'
        );

        $prese->lascia($lucido, $request->user());

        return response()->json(null, 204);
    }

    /**
     * 423 Locked, con chi lo tiene: il browser lo dice e passa a un foglio
     * nuovo, invece di mostrare un errore generico.
     */
    protected function foglioPreso(Lucido $lucido, array $chi): JsonResponse
    {
        return response()->json([
            'message' => PresaFoglio::messaggio($lucido, $chi),
            'preso_da' => $chi['nome'],
        ], 423);
    }

    public function eliminaLucido(Request $request, Lucido $lucido, PresaFoglio $prese): JsonResponse
    {
        abort_unless(
            $lucido->disegno && $lucido->disegno->userCanWrite($request->user()),
            403,
            'Appunti non accessibili in scrittura.'
        );

        // Il foglio su cui un altro sta scrivendo non gli sparisce da sotto.
        if ($altro = $prese->chi($lucido, $request->user())) {
            return $this->foglioPreso($lucido, $altro);
        }

        $lucido->delete();

        return response()->json(null, 204);
    }

    /**
     * Più fogli di appunti diventano uno solo.
     *
     * Capita dopo qualche sopralluogo: «Architrave 12/09», «Architrave 19/09»,
     * «Architrave, seguito» sono lo stesso discorso in tre fogli, e da
     * accendere uno per uno. Si fa qui e non nel browser con un salvataggio e
     * due eliminazioni, per due ragioni: è tutto o niente — un'eliminazione
     * fallita a metà lascerebbe i tratti due volte — e i link in sola lettura
     * che mostravano uno dei fogli assorbiti devono passare al foglio unito,
     * invece di perderlo senza che chi li ha mandati se ne accorga.
     *
     * Il primo foglio dell'elenco è quello che resta: tiene il suo id, quindi i
     * link che già lo mostravano non cambiano, e i tratti degli altri gli vanno
     * in coda nell'ordine dato. La firma resta la sua, come quando qualcuno
     * aggiunge a un foglio scritto da un altro.
     */
    public function unisciLucidi(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');

        $request->validate([
            'lucidi' => ['required', 'array', 'min:2', 'max:50'],
            'lucidi.*' => ['integer', 'distinct', Rule::exists('lucidi', 'id')->where('disegno_id', $disegno->id)],
        ], [
            'lucidi.min' => 'Per unire servono almeno due fogli.',
            'lucidi.*.exists' => 'Uno dei fogli non è più su questa tavola.',
        ]);

        $ids = array_map('intval', $request->input('lucidi'));
        $tenuto = $ids[0];
        $assorbiti = array_slice($ids, 1);

        $data = $request->validate([
            // Unico fra i fogli che restano: quelli che si uniscono se ne
            // vanno, e il loro nome è libero.
            'nome' => ['required', 'string', 'max:60', Rule::unique('lucidi', 'nome')->where('disegno_id', $disegno->id)->whereNotIn('id', $ids)],
        ], ['nome.unique' => 'C\'è già un foglio di appunti con questo nome su questo disegno.']);

        $fogli = $disegno->lucidi()->whereIn('id', $ids)->get()->keyBy('id');

        // Unire riscrive il primo foglio e cancella gli altri: nessuno dei due
        // si fa su un foglio su cui un altro sta scrivendo.
        $prese = app(PresaFoglio::class);

        foreach ($fogli as $foglio) {
            if ($altro = $prese->chi($foglio, $request->user())) {
                return $this->foglioPreso($foglio, $altro);
            }
        }
        $tratti = collect($ids)->flatMap(fn (int $id) => $fogli[$id]->tratti ?? [])->values()->all();

        // Lo stesso tetto di un foglio salvato a mano: unire non è un modo per
        // aggirarlo.
        if (count($tratti) > 5000) {
            throw ValidationException::withMessages([
                'lucidi' => 'Insieme fanno '.count($tratti).' tratti, e un foglio ne tiene al massimo 5000.',
            ]);
        }

        DB::transaction(function () use ($disegno, $fogli, $tenuto, $assorbiti, $tratti, $data) {
            // Il nome prima si libera: i fogli assorbiti se ne vanno, e il
            // nome scelto può essere proprio quello di uno di loro.
            $disegno->lucidi()->whereIn('id', $assorbiti)->delete();

            $fogli[$tenuto]->update(['nome' => $data['nome'], 'tratti' => $tratti]);

            foreach ($disegno->link()->get() as $link) {
                $prima = $link->lucidi ?? [];

                if (! array_intersect($prima, $assorbiti)) {
                    continue;
                }

                $link->update(['lucidi' => array_values(array_unique(array_map(
                    fn ($id) => in_array((int) $id, $assorbiti, true) ? $tenuto : (int) $id,
                    $prima,
                )))]);
            }
        });

        return response()->json($disegno->lucidi()->with('utente:id,name')->get());
    }

    /**
     * Il PDF degli appunti: quello che si vede, su un foglio da mandare.
     *
     * L'immagine arriva dal browser già composta — la tavola disegnata in WebGL
     * con sopra i tratti — e non viene ricalcolata qui: il disegno lo sa
     * mettere a schermo solo il visualizzatore, e rifare sul server un
     * rasterizzatore DXF per stampare un appunto sarebbe un secondo motore
     * grafico da tenere allineato al primo.
     *
     * Il PDF invece si compone qui, perché quello che rende utile l'allegato
     * non è l'immagine ma il cartiglio: di quale cantiere e di quale tavola si
     * parla, quali fogli sono accesi, chi l'ha esportato e quando. È la
     * differenza fra un file da archiviare e uno screenshot.
     */
    public function pdfAppunti(Request $request, Disegno $disegno): Response
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $data = $request->validate([
            // Il tetto sta sui caratteri del base64: una vista a schermo intero
            // di una pianta pesa qualche centinaio di kB, dieci milioni di
            // caratteri sono già molto più del necessario e fermano una
            // richiesta che punti a riempire la memoria del PHP.
            'immagine' => ['required', 'string', 'max:10000000', 'starts_with:data:image/png;base64,'],
            'fogli' => ['array'],
            'fogli.*' => ['string', 'max:60'],
            'nota' => ['nullable', 'string', 'max:500'],
        ], [
            'immagine.starts_with' => 'L\'immagine degli appunti non è arrivata in PNG.',
        ]);

        $pdf = Pdf::loadView('pdf.appunti-disegno', [
            'disegno' => $disegno,
            'cantiere' => $disegno->cantiere,
            'immagine' => $data['immagine'],
            'larghezza' => $this->larghezzaInPagina($data['immagine']),
            'fogli' => $data['fogli'] ?? [],
            'nota' => $data['nota'] ?? null,
            'utente' => $request->user(),
            'quando' => now(),
        ])->setPaper('a4', 'landscape');

        // Il nome del file è quello che chi lo riceve legge nell'allegato:
        // «TAV03 - appunti.pdf» dice già tutto, «documento.pdf» niente.
        return $pdf->download($this->nomeFileSicuro($disegno->nome).' - appunti.pdf');
    }

    /**
     * Un foglio di appunti: un nome e i tratti.
     *
     * I tratti stanno in coordinate del disegno, quelle del CAD, e non hanno
     * nessun vincolo di intervallo: una tavola può stare fra 0,003 e tre
     * milioni. I tetti sul numero servono a un'altra cosa — impedire che una
     * richiesta costruita a mano faccia salvare cento megabyte di JSON — e sono
     * larghi abbastanza da non incontrarli disegnando.
     */
    protected function validaLucido(Request $request, Disegno $disegno, ?int $tranne = null): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:60', $this->nomeUnico('lucidi', $disegno, $tranne)],
            'tratti' => ['present', 'array', 'max:5000'],
            ...$this->regoleSegni('tratti'),
        ], [
            'nome.unique' => 'C\'è già un foglio di appunti con questo nome su questo disegno.',
            'tratti.*.colore.regex' => 'Il colore di un tratto non è uno di quelli della penna.',
            'tratti.*.punti.min' => 'Un tratto senza punti non è un tratto.',
            'tratti.*.testo.max' => 'Un testo sopra la tavola sta in cinquecento caratteri.',
            'tratti.*.valore.max' => 'La misura di una quota sta in sessanta caratteri.',
        ]);
    }

    /**
     * Le regole di un segno su un foglio di appunti: un tratto, un testo o una
     * quota.
     *
     * Il campo resta `tratti` anche se dentro adesso ci sono anche testi: è
     * la colonna, il formato dei link e dell'unione, e un nome nuovo avrebbe
     * chiesto di migrare tutto per una parola. Un segno senza `tipo` è un
     * tratto, come tutti quelli scritti prima dei testi.
     *
     * Un tratto ha colore, spessore e punti, in coordinate del disegno. Un
     * testo ha colore, il punto in alto a sinistra del suo riquadro, la
     * grandezza dei caratteri e la larghezza in cui va a capo, anche quelle in
     * unità del disegno: crescono con la tavola come l'inchiostro. `exclude`
     * toglie da ogni segno i campi dell'altro tipo, così nel database non
     * finisce niente che non sia del formato.
     *
     * Una quota è come sulle foto: colore, spessore e grandezza della scritta,
     * i due estremi (quattro numeri, non di più) e la misura come l'ha scritta
     * chi quota. È testo e non un numero: «2,40 m», «h 90», «da verificare».
     * Il disegno la saprebbe calcolare, ma la quota dice quello che si è
     * misurato in cantiere, che è proprio la cosa che può non tornare.
     *
     * @return array<string, list<mixed>>
     */
    protected function regoleSegni(string $p): array
    {
        $soloTesti = "exclude_unless:{$p}.*.tipo,testo";
        // Spessore e punti li hanno il tratto e la quota.
        $soloTratti = "exclude_if:{$p}.*.tipo,testo";
        $soloQuote = "exclude_unless:{$p}.*.tipo,quota";
        // La grandezza dei caratteri la hanno il testo e la quota.
        $conScritta = "exclude_unless:{$p}.*.tipo,testo,quota";

        // Una quota va da un punto a un altro: quattro numeri, non una
        // polilinea. La regola dei punti è la stessa del tratto, e il tipo lo
        // si legge accanto, dal nome del campo («tratti.3.punti»): una regola
        // sul segno intero porterebbe nei dati validati anche i campi estranei.
        $quattroPerLaQuota = function (string $attributo, $punti, \Closure $fail) {
            $tipo = request()->input(substr($attributo, 0, -strlen('.punti')).'.tipo');

            if ($tipo === 'quota' && count((array) $punti) !== 4) {
                $fail('Una quota va da un punto a un altro: quattro numeri.');
            }
        };

        return [
            "{$p}.*.tipo" => ['sometimes', Rule::in(['tratto', 'testo', 'quota'])],
            // Sei cifre esadecimali e nient'altro: il colore finisce dentro un
            // attributo SVG, e una stringa libera lì sarebbe un modo per
            // scriverci dentro qualcos'altro.
            "{$p}.*.colore" => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            "{$p}.*.spessore" => [$soloTratti, 'required', 'numeric', 'gt:0'],
            // Coppie x,y in fila: almeno due numeri, cioè un punto — un tocco
            // secco è un punto e va conservato com'è.
            "{$p}.*.punti" => [$soloTratti, 'required', 'array', 'min:2', 'max:20000', $quattroPerLaQuota],
            "{$p}.*.punti.*" => [$soloTratti, 'numeric'],
            "{$p}.*.valore" => [$soloQuote, 'required', 'string', 'max:60'],
            "{$p}.*.testo" => [$soloTesti, 'required', 'string', 'max:500'],
            "{$p}.*.x" => [$soloTesti, 'required', 'numeric'],
            "{$p}.*.y" => [$soloTesti, 'required', 'numeric'],
            "{$p}.*.dimensione" => [$conScritta, 'required', 'numeric', 'gt:0'],
            "{$p}.*.larghezza" => [$soloTesti, 'required', 'numeric', 'gt:0'],
        ];
    }

    /**
     * Quanto larga va messa l'immagine perché stia in una pagina sola.
     *
     * Con la sola larghezza al 100% una vista panoramica sfonda in fondo alla
     * pagina e il foglio diventa due: l'intestazione da una parte e il disegno
     * dall'altra, che è il modo più sicuro di non far capire di cosa si parla.
     * Serve quindi il rapporto fra i lati, e quello lo dice l'immagine stessa.
     *
     * Si legge dai primi caratteri del base64: l'intestazione di un PNG sta nei
     * primi ventiquattro byte, e decodificare qualche centinaio di kilobyte per
     * leggere due numeri sarebbe memoria buttata.
     *
     * @return float millimetri
     */
    protected function larghezzaInPagina(string $immagine): float
    {
        // A4 orizzontale meno i margini della pagina; l'altezza è quella che
        // resta sotto il cartiglio e sopra il piede.
        $larghezzaCassa = 277.0;
        $altezzaCassa = 140.0;

        $b64 = substr($immagine, strlen('data:image/png;base64,'));
        $misure = @getimagesizefromstring(base64_decode(substr($b64, 0, 64), false) ?: '');

        if (! $misure || $misure[0] <= 0) {
            return $larghezzaCassa;
        }

        return min($larghezzaCassa, $altezzaCassa * ($misure[0] / $misure[1]));
    }

    /** Il nome della tavola ridotto a qualcosa che stia in un nome di file. */
    /** «Appunti del 11/12/2026» → «Appunti del 11-12-2026.pdf». */
    protected function nomeFileFoglio(string $nome): string
    {
        return $this->nomeFileSicuro(str_replace('/', '-', $nome)).'.pdf';
    }

    protected function nomeFileSicuro(string $nome): string
    {
        $ripulito = preg_replace('/[^\p{L}\p{N} _.-]+/u', '', $nome) ?? '';
        $ripulito = trim(preg_replace('/\s+/u', ' ', $ripulito) ?? '');

        return $ripulito === '' ? 'disegno' : mb_substr($ripulito, 0, 80);
    }

    /**
     * Il nome è unico sulla tavola: due «idraulica» sarebbero indistinguibili
     * proprio dove si cerca in fretta. Il vincolo c'è anche nel database, ma
     * intercettarlo qui permette di dirlo con parole invece che con un 500.
     */
    protected function validaGruppo(Request $request, Disegno $disegno, ?int $tranne = null): array
    {
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:60', $this->nomeUnico('gruppi_livelli', $disegno, $tranne)],
            'livelli' => ['present', 'array'],
            'livelli.*' => ['string', 'max:255'],
            // Livello => percentuale di trasparenza. Facoltative tutte e due:
            // un gruppo salvato da un'interfaccia che non le conosce resta un
            // gruppo valido, opaco e a colori.
            'trasparenze' => ['sometimes', 'nullable', 'array'],
            'trasparenze.*' => ['integer', 'min:0', 'max:'.GruppoLivelli::TRASPARENZA_MASSIMA],
            'colori' => ['sometimes', Rule::in(GruppoLivelli::COLORI)],
            // I livelli che restano a colori quando il resto è in grigi o in
            // monocromo.
            'livelli_a_colori' => ['sometimes', 'nullable', 'array'],
            'livelli_a_colori.*' => ['string', 'max:255'],
        ], ['nome.unique' => 'C\'è già un gruppo con questo nome su questo disegno.']);

        if (array_key_exists('livelli_a_colori', $data)) {
            $data['livelli_a_colori'] = array_values(array_unique($data['livelli_a_colori'] ?? [])) ?: null;
        }

        if (array_key_exists('trasparenze', $data)) {
            // Solo i livelli che non sono pieni, e con un nome sensato: una
            // trasparenza a zero è l'assenza di trasparenza, e tenerla
            // vorrebbe dire due modi di scrivere la stessa cosa.
            //
            // La chiave come stringa e non `is_string`: il livello «0», che
            // c'è in ogni DXF, arriva a PHP come chiave intera, e veniva
            // scartato — la sua trasparenza spariva al salvataggio del gruppo.
            $trasparenze = array_filter(
                $data['trasparenze'] ?? [],
                fn ($valore, $livello) => $valore > 0 && mb_strlen((string) $livello) <= 255,
                ARRAY_FILTER_USE_BOTH,
            );
            $data['trasparenze'] = $trasparenze ?: null;
        }

        return $data;
    }

    protected function validaInquadratura(Request $request, Disegno $disegno, ?int $tranne = null): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:60', $this->nomeUnico('inquadrature', $disegno, $tranne)],
            // Coordinate di un CAD: possono essere negative e grandissime, e
            // l'unico vincolo sensato è che siano numeri.
            'min_x' => ['required', 'numeric'],
            'min_y' => ['required', 'numeric'],
            'max_x' => ['required', 'numeric', 'gt:min_x'],
            'max_y' => ['required', 'numeric', 'gt:min_y'],
        ], [
            'nome.unique' => 'C\'è già un\'inquadratura con questo nome su questo disegno.',
            'max_x.gt' => 'L\'inquadratura è vuota.',
            'max_y.gt' => 'L\'inquadratura è vuota.',
        ]);
    }

    protected function nomeUnico(string $tabella, Disegno $disegno, ?int $tranne): Unique
    {
        $regola = Rule::unique($tabella, 'nome')->where('disegno_id', $disegno->id);

        return $tranne === null ? $regola : $regola->ignore($tranne);
    }

    // --- Interni -----------------------------------------------------------

    /**
     * Il cantiere dev'essere visibile e deve usare questo modulo.
     *
     * Il middleware `module:disegni` ha già risposto alla domanda «questa
     * persona ha il modulo»; questa risponde a «su questo cantiere lo si usa»,
     * che è la scelta del proprietario e vive nella colonna `moduli`.
     */
    protected function assicuraCantiere(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('disegni'), 403, 'I disegni non sono in uso su questo cantiere.');
    }

    /**
     * DWG, DXF o PDF, deciso dall'estensione.
     *
     * Non dal tipo MIME: i browser mandano `application/octet-stream` per i
     * primi due, quando non mandano un tipo inventato dal sistema operativo di
     * turno. L'estensione, su questi formati, è l'informazione più attendibile
     * che arrivi — e comunque il file viene poi davvero letto, che è il
     * controllo vero.
     */
    protected function formato(UploadedFile $file): string
    {
        $estensione = strtolower($file->getClientOriginalExtension());

        if (! in_array($estensione, Disegno::FORMATI, true)) {
            throw ValidationException::withMessages([
                'file' => 'Si caricano disegni DWG, DXF o planimetrie PDF.',
            ]);
        }

        return $estensione;
    }

    /**
     * È davvero un PDF?
     *
     * Un DWG e un DXF li legge il convertitore, e un file che non lo è si
     * ferma lì: è il controllo vero di cui parla `formato()`. Un PDF invece
     * nessuno lo apre sul server — lo legge il browser — e senza questa riga
     * basterebbe rinominare qualunque cosa in `.pdf` per depositarla sul disco.
     *
     * Cinque byte: `%PDF-` è la firma che il formato impone in testa al file.
     * Non è una validazione del contenuto, è la porta chiusa a chi sbaglia file
     * e a chi ci prova.
     */
    protected function assicuraPdf(UploadedFile $file): void
    {
        $testa = @file_get_contents($file->getRealPath(), false, null, 0, 5);

        if ($testa !== '%PDF-') {
            throw ValidationException::withMessages([
                'file' => 'Questo file non è un PDF.',
            ]);
        }
    }

    /**
     * Mette sul disco un file caricato, originale e derivato, e restituisce le
     * colonne che lo descrivono. Serve al primo caricamento e alle versioni
     * nuove, che sono lo stesso lavoro.
     *
     * @return array{formato: string, file_path: string, nome_file: string, dimensione: int|null, dxf_path: string|null, layers: array|null, unita: string|null}
     */
    protected function preparaFile(UploadedFile $file, Request $request, ?int $organizzazione): array
    {
        $formato = $this->formato($file);

        if ($formato === Disegno::FORMATO_PDF) {
            $this->assicuraPdf($file);
        }

        app(SpazioOccupato::class)->assicuraPosto($request->user(), $file, $organizzazione);

        // L'originale si salva comunque: è il documento, e va restituito tale e
        // quale a chi lo scarica. Il derivato per il browser è un'altra cosa.
        $percorsoOriginale = $file->store(self::CARTELLA_ORIGINALI, 'public');

        try {
            // Un PDF non si converte: lo legge il browser com'è. Niente DXF
            // derivato, e niente livelli letti qui — quelli del PDF (i
            // «gruppi di contenuto facoltativo») li conosce solo chi lo apre,
            // e arrivano dal visualizzatore.
            [$percorsoVista, $lettura] = $formato === Disegno::FORMATO_PDF
                ? [null, ['livelli' => null, 'unita' => null]]
                : $this->preparaVista($percorsoOriginale, $formato);
        } catch (RuntimeException $e) {
            // Niente disegno, niente file avanzati sul disco: un caricamento
            // fallito non deve lasciare tracce da ripulire a mano.
            Storage::disk('public')->delete($percorsoOriginale);

            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return [
            'formato' => $formato,
            'file_path' => $percorsoOriginale,
            'nome_file' => mb_substr($file->getClientOriginalName(), 0, 255),
            'dimensione' => $file->getSize(),
            'dxf_path' => $percorsoVista,
            'layers' => $lettura['livelli'],
            'unita' => $lettura['unita'],
        ];
    }

    /** Un file preparato che poi non serve: via dal disco. */
    protected function cancellaPreparato(array $preparato): void
    {
        Storage::disk('public')->delete(array_filter([$preparato['file_path'], $preparato['dxf_path']]));
    }

    /**
     * Prepara il file che il browser leggerà, e restituisce quello che si è
     * letto strada facendo: lo stato dei livelli e l'unità di misura.
     *
     * Il DXF caricato direttamente non salta questo passaggio: anche lui va
     * normalizzato, altrimenti i suoi livelli congelati non arriverebbero mai
     * al visualizzatore. La differenza fra i due formati è solo il primo passo.
     *
     * @return array{0: string, 1: array{livelli: list<array<string, mixed>>, unita: ?string}}
     */
    protected function preparaVista(string $percorsoOriginale, string $formato): array
    {
        $disco = Storage::disk('public');
        $disco->makeDirectory(self::CARTELLA_VISTE);

        // Il nome del derivato è quello dell'originale — già una stringa casuale
        // scelta da Laravel — in un'altra cartella: restano appaiati a occhio,
        // e non c'è modo che due caricamenti si sovrascrivano a vicenda.
        $percorsoVista = self::CARTELLA_VISTE.'/'.pathinfo($percorsoOriginale, PATHINFO_FILENAME).'.dxf';

        $origineAssoluta = $disco->path($percorsoOriginale);
        $vistaAssoluta = $disco->path($percorsoVista);

        $temporaneo = null;

        try {
            if ($formato === Disegno::FORMATO_DWG) {
                // Senza l'estensione appiccicata al nome: `tempnam()` crea il
                // file e lo restituisce, e aggiungergli `.dxf` lasciava dietro
                // il file vero — uno per ogni DWG caricato, da sempre.
                $temporaneo = tempnam(sys_get_temp_dir(), 'disegno-');
                app(ConversioneDwg::class)->converti($origineAssoluta, $temporaneo);
                $origineAssoluta = $temporaneo;
            }

            $lettura = app(TabellaLayerDxf::class)->normalizza($origineAssoluta, $vistaAssoluta);

            // I tratteggi si sistemano in una passata a parte, sul file già
            // scritto: sono due lavori diversi — uno legge lo stato dei livelli,
            // l'altro riscrive delle entità — e una passata in più su un file
            // costa niente accanto ai settanta secondi che fa risparmiare in
            // apertura. Vedi `TratteggiDxf`.
            $this->sistemaTratteggi($vistaAssoluta);
        } catch (RuntimeException $e) {
            $disco->delete($percorsoVista);

            throw $e;
        } finally {
            if ($temporaneo !== null && is_file($temporaneo)) {
                unlink($temporaneo);
            }
        }

        return [$percorsoVista, $lettura];
    }

    /**
     * Rende pieni i tratteggi troppo fitti del file di visualizzazione.
     *
     * Si scrive accanto e si sostituisce: interrompersi a metà lascerebbe
     * altrimenti una tavola monca al posto di una lenta, che è peggio.
     *
     * Un intoppo qui **non** fa fallire il caricamento: il disegno si vede lo
     * stesso, solo più lentamente. Rifiutare la tavola per non essere riusciti a
     * renderla più veloce sarebbe sproporzionato.
     */
    protected function sistemaTratteggi(string $vistaAssoluta): void
    {
        $accanto = $vistaAssoluta.'.tratteggi';

        try {
            $cambiati = app(TratteggiDxf::class)->normalizza($vistaAssoluta, $accanto);

            if ($cambiati > 0) {
                rename($accanto, $vistaAssoluta);
            }
        } catch (RuntimeException $e) {
            // Niente: la tavola resta quella di prima.
        } finally {
            if (is_file($accanto)) {
                @unlink($accanto);
            }
        }
    }
}

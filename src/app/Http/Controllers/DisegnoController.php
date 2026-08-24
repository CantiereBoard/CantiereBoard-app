<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Services\ConversioneDwg;
use App\Services\TabellaLayerDxf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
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

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraCantiere($cantiere, $request);

        // `caricato_da` legge la relazione: senza il with() sarebbe una query
        // per ogni riga dell'elenco.
        $disegni = $cantiere->disegni()->with('utente:id,name')->get()->makeHidden('layers');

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

        return response()->json($disegno->load('utente:id,name'));
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraCantiere($cantiere, $request);

        $request->validate([
            'file' => ['required', 'file', 'max:51200'], // 50 MB, come i documenti
            'nome' => ['nullable', 'string', 'max:255'],
            'descrizione' => ['nullable', 'string'],
        ]);

        $file = $request->file('file');
        $formato = $this->formato($file);

        // L'originale si salva comunque: è il documento, e va restituito tale e
        // quale a chi lo scarica. Il derivato per il browser è un'altra cosa.
        $percorsoOriginale = $file->store(self::CARTELLA_ORIGINALI, 'public');

        try {
            [$percorsoVista, $lettura] = $this->preparaVista($percorsoOriginale, $formato);
        } catch (RuntimeException $e) {
            // Niente disegno, niente file avanzati sul disco: un caricamento
            // fallito non deve lasciare tracce da ripulire a mano.
            Storage::disk('public')->delete($percorsoOriginale);

            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $nomeFile = $file->getClientOriginalName();

        $disegno = $cantiere->disegni()->create([
            'user_id' => $request->user()->id,
            // Il taglio a 255 vale per il ripiego, non per quello che si scrive:
            // quello lo limita già la validazione. Un nome di file lunghissimo
            // esiste, ed è meglio troncarlo che rifiutare il caricamento.
            'nome' => $request->input('nome') ?: mb_substr(pathinfo($nomeFile, PATHINFO_FILENAME), 0, 255),
            'descrizione' => $request->input('descrizione'),
            'formato' => $formato,
            'file_path' => $percorsoOriginale,
            'nome_file' => mb_substr($nomeFile, 0, 255),
            'dimensione' => $file->getSize(),
            'dxf_path' => $percorsoVista,
            'layers' => $lettura['livelli'],
            'unita' => $lettura['unita'],
        ]);

        return response()->json($disegno->load('utente:id,name'), 201);
    }

    /**
     * Si cambiano il nome e la descrizione, non il file.
     *
     * Sostituire il disegno lasciando la stessa riga vorrebbe dire far cambiare
     * sotto i piedi il contenuto a chi lo sta guardando, e soprattutto perdere
     * la revisione precedente: una tavola aggiornata è un disegno nuovo, e va
     * caricata come tale.
     */
    public function update(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'descrizione' => ['nullable', 'string'],
        ]);

        $disegno->fill($data)->save();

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
        abort_unless($disegno->dxf_path && Storage::disk('public')->exists($disegno->dxf_path), 404);

        return Storage::disk('public')->response($disegno->dxf_path, $disegno->nome.'.dxf', [
            'Content-Type' => 'application/dxf',
        ]);
    }

    /**
     * Il file come è stato caricato: il DWG, se di DWG si trattava.
     *
     * È quello che serve a chi il disegno deve aprirlo in CAD per lavorarci, ed
     * è la ragione per cui l'originale non viene buttato dopo la conversione.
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

        foreach ([$disegno->file_path, $disegno->dxf_path] as $percorso) {
            if ($percorso) {
                Storage::disk('public')->delete($percorso);
            }
        }

        $disegno->delete();

        return response()->json(null, 204);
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
     * DWG o DXF, deciso dall'estensione.
     *
     * Non dal tipo MIME: i browser mandano `application/octet-stream` per
     * entrambi, quando non mandano un tipo inventato dal sistema operativo di
     * turno. L'estensione, su questi due formati, è l'informazione più
     * attendibile che arrivi — e comunque il file viene poi davvero letto, che
     * è il controllo vero.
     */
    protected function formato(UploadedFile $file): string
    {
        $estensione = strtolower($file->getClientOriginalExtension());

        if (! in_array($estensione, [Disegno::FORMATO_DWG, Disegno::FORMATO_DXF], true)) {
            throw ValidationException::withMessages([
                'file' => 'Si caricano disegni DWG o DXF.',
            ]);
        }

        return $estensione;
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
                $temporaneo = tempnam(sys_get_temp_dir(), 'disegno-').'.dxf';
                app(ConversioneDwg::class)->converti($origineAssoluta, $temporaneo);
                $origineAssoluta = $temporaneo;
            }

            $lettura = app(TabellaLayerDxf::class)->normalizza($origineAssoluta, $vistaAssoluta);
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
}

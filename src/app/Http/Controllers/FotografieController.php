<?php

namespace App\Http\Controllers;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\CommentoCosaDaFare;
use App\Models\CosaDaFare;
use App\Models\Disegno;
use App\Models\FotoVerbale;
use App\Models\NotaCantiere;
use App\Models\PuntoFoto;
use App\Models\RiferimentoTavola;
use App\Models\User;
use App\Models\Verbale;
use App\Services\Allegati;
use App\Services\MiniatureFoto;
use App\Services\PuntiComuni;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Il modulo fotografie: i punti sulle tavole, le loro foto, le etichette, la
 * cronologia di tutte le foto del cantiere e le foto caricate direttamente lì.
 *
 * Tre controlli, come ovunque: il middleware `module:fotografie` dice che la
 * persona ha il modulo, qui si guarda che il cantiere lo usi e che la persona
 * veda il cantiere. Per i punti si aggiunge la tavola, che vuol dire anche il
 * modulo disegni: un punto senza la sua tavola non ha dove stare.
 *
 * Scrivere — mettere un punto, caricare foto, cambiare etichette — è di chi
 * sul cantiere può scrivere, come gli appunti sulle tavole. Togliere una foto
 * o un punto è di chi li ha messi, del proprietario del cantiere e di chi
 * amministra: come per le foto delle cose da fare.
 *
 * Sopra ogni foto si possono scrivere **appunti e quote** — tratti a mano,
 * testi, linee di quotatura con il loro valore — che stanno sulla riga della
 * foto e non la toccano: il file resta quello scattato. Si esportano in
 * immagine e in PDF dalla foto aperta, e nell'archivio del cantiere come SVG
 * accanto alla foto (vedi `AppuntiFotoSvg`).
 */
class FotografieController extends Controller
{
    /** Quante etichette può avere una foto. */
    private const MASSIMO_ETICHETTE = 12;

    /** Le etichette di una foto: poche e corte, sono parole per ritrovarla. */
    private const REGOLE_ETICHETTE = [
        'etichette' => ['nullable', 'array', 'max:'.self::MASSIMO_ETICHETTE],
        'etichette.*' => ['string', 'max:40'],
    ];

    public function __construct(private readonly MiniatureFoto $miniature) {}

    // --- Punti ------------------------------------------------------------

    /**
     * I punti di una tavola, ognuno con le sue foto.
     *
     * Con `riflessi` anche quelli delle altre tavole con dei punti comuni, al
     * loro posto su questa. Vanno chiesti: l'app del telefono sposta i punti
     * che legge, e questi stanno in coordinate di un'altra tavola.
     */
    public function punti(Request $request, Disegno $disegno, PuntiComuni $comuni): JsonResponse
    {
        $this->assicuraTavola($disegno, $request->user());

        $punti = PuntoFoto::where('disegno_id', $disegno->id)
            ->with(['allegati', 'autore:id,name'])
            ->orderBy('id')
            ->get();

        $elenco = $punti->map(fn (PuntoFoto $p) => $this->punto($p, $request->user()));

        if ($request->boolean('riflessi')) {
            $elenco = $elenco->concat($comuni->riflessi($disegno)->map(fn (array $r) => [
                ...$this->punto($r['punto'], $request->user()),
                ...$r['posto'],
                'riflesso' => ['disegno_id' => $r['punto']->disegno_id, 'disegno' => $r['punto']->disegno->nome],
            ]));
        }

        return response()->json($elenco->values());
    }

    /**
     * Una firma dei punti della tavola, per accorgersi che qualcosa è cambiato
     * senza rileggerli tutti.
     *
     * La tavola aperta sul tablet la chiede ogni pochi secondi: quando chi è
     * in cantiere scatta dal telefono, la foto compare sul tablet senza
     * ricaricare la pagina. Costa due aggregati su indici, non una lista.
     */
    public function firmaPunti(Request $request, Disegno $disegno): JsonResponse
    {
        $this->assicuraTavola($disegno, $request->user());

        $tavole = [$disegno->id];
        $allineamenti = null;

        // Le altre tavole dello stesso piano: contano le loro foto, e i punti
        // comuni stessi, che correggendoli spostano tutto.
        if ($request->boolean('riflessi')) {
            $vicine = RiferimentoTavola::whereIn('riferimento_id', RiferimentoTavola::where('disegno_id', $disegno->id)->select('riferimento_id'))
                ->orderBy('id')
                ->get();
            $tavole = $vicine->pluck('disegno_id')->push($disegno->id)->unique()->values()->all();
            $allineamenti = $vicine->map(fn (RiferimentoTavola $t) => [$t->id, $t->punti, $t->riquadro])->toJson();
        }

        $punti = PuntoFoto::whereIn('disegno_id', $tavole)
            ->selectRaw('COUNT(*) AS quanti, MAX(updated_at) AS ultimo, MAX(id) AS massimo')
            ->first();

        $foto = Allegato::where('allegabile_type', (new PuntoFoto)->getMorphClass())
            ->whereIn('allegabile_id', PuntoFoto::whereIn('disegno_id', $tavole)->select('id'))
            ->selectRaw('COUNT(*) AS quanti, MAX(updated_at) AS ultimo')
            ->first();

        return response()->json([
            'firma' => sha1(implode('|', [
                $punti->quanti, $punti->ultimo, $punti->massimo, $foto->quanti, $foto->ultimo, $allineamenti,
            ])),
        ]);
    }

    /** Regole del cono ottico, uguali per creazione e aggiornamento. */
    private const REGOLE_CONO = [
        'direzione' => ['nullable', 'numeric', 'between:-360,360'],
        'apertura' => ['nullable', 'numeric', 'between:1,180'],
        'da_posizionare' => ['sometimes', 'boolean'],
    ];

    /**
     * I campi del cono presenti nella richiesta, pronti per il modello.
     * La direzione si porta in (-180, 180], come la scrive anche Wedge.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function cono(array $dati): array
    {
        $cono = [];

        if (array_key_exists('direzione', $dati)) {
            $cono['direzione'] = $dati['direzione'] === null ? null : self::angoloNormale((float) $dati['direzione']);
        }
        if (array_key_exists('apertura', $dati)) {
            $cono['apertura'] = $dati['apertura'] === null ? null : (float) $dati['apertura'];
        }
        if (array_key_exists('da_posizionare', $dati)) {
            $cono['da_posizionare'] = (bool) $dati['da_posizionare'];
        }

        return $cono;
    }

    /** Un angolo in gradi portato in (-180, 180]. */
    private static function angoloNormale(float $gradi): float
    {
        $a = fmod($gradi, 360.0);

        if ($a <= -180.0) {
            $a += 360.0;
        } elseif ($a > 180.0) {
            $a -= 360.0;
        }

        return $a;
    }

    /**
     * Un punto nuovo, di solito con le sue prime foto.
     *
     * Le foto possono anche arrivare dopo: chi è in cantiere segna i punti
     * sulla tavola prima del giro, e scatta passando.
     */
    public function creaPunto(Request $request, Disegno $disegno, Allegati $allegati): JsonResponse
    {
        $this->assicuraTavola($disegno, $request->user());
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Non puoi scrivere su questo cantiere.');

        $dati = $request->validate([
            // Coordinate del disegno, anche grandi (un DWG in millimetri), ma
            // finite: «1e999» passa `numeric` e diventa INF, che né il
            // database né il JSON accettano.
            'x' => ['required', 'numeric', 'between:-1e12,1e12'],
            'y' => ['required', 'numeric', 'between:-1e12,1e12'],
            ...self::REGOLE_CONO,
            'chiave' => ['nullable', 'string', 'max:64'],
            'titolo' => ['nullable', 'string', 'max:160'],
            'anteprima' => ['nullable', 'file', 'image', 'max:2048'],
            ...Allegati::regole(true, 'foto'),
            ...self::REGOLE_ETICHETTE,
        ], Allegati::messaggi('foto'));

        // Un caricamento già riuscito, di cui il telefono non ha avuto la
        // risposta: si restituisce il punto che c'è, non se ne fa un altro.
        if ($dati['chiave'] ?? null) {
            $esistente = PuntoFoto::where('user_id', $request->user()->id)
                ->where('chiave', $dati['chiave'])
                ->where('disegno_id', $disegno->id)
                ->with(['allegati', 'autore:id,name'])
                ->first();

            if ($esistente) {
                return response()->json($this->punto($esistente, $request->user()));
            }
        }

        $scritti = [];

        try {
            $punto = DB::transaction(function () use ($request, $disegno, $dati, $allegati, &$scritti) {
                $punto = PuntoFoto::create([
                    'cantiere_id' => $disegno->cantiere_id,
                    'disegno_id' => $disegno->id,
                    'user_id' => $request->user()->id,
                    'chiave' => $dati['chiave'] ?? null,
                    'x' => $dati['x'],
                    'y' => $dati['y'],
                    ...$this->cono($dati),
                    'titolo' => $this->testo($dati['titolo'] ?? null),
                    'anteprima_path' => $request->file('anteprima')?->store('punti-foto/anteprime', 'public'),
                ]);

                if ($punto->anteprima_path) {
                    $scritti[] = $punto->anteprima_path;
                }

                $scritti = array_merge($scritti, $allegati->salva(
                    $punto, $request->file('foto', []), $request->user(), 'punti-foto',
                    $this->pulisciEtichette($dati['etichette'] ?? []), 'foto',
                ));

                return $punto;
            });
        } catch (\Throwable $e) {
            // La transazione toglie le righe, i file li toglie chi li ha scritti.
            Storage::disk('public')->delete($scritti);

            throw $e;
        }

        return response()->json($this->punto($punto->fresh(['allegati', 'autore:id,name']), $request->user()), 201);
    }

    /**
     * Titolo, posizione, cono e anteprima.
     *
     * Un punto spostato o girato senza un'anteprima nuova — è il caso del
     * telefono, che non la sa fare — perde quella che ha: mostrerebbe il posto
     * di prima. La rifà la webapp alla prossima apertura della tavola, e con
     * `ritratto` dice dove stava il punto quando l'ha disegnata: se nel
     * frattempo si è mosso, o l'ha già fatta un altro, quell'immagine si lascia
     * cadere e la risposta porta il punto com'è adesso.
     */
    public function aggiornaPunto(Request $request, PuntoFoto $punto): JsonResponse
    {
        $this->assicuraPuntoScrivibile($punto, $request->user());

        $dati = $request->validate([
            'titolo' => ['nullable', 'string', 'max:160'],
            'x' => ['sometimes', 'numeric', 'between:-1e12,1e12'],
            'y' => ['sometimes', 'numeric', 'between:-1e12,1e12'],
            ...self::REGOLE_CONO,
            'anteprima' => ['nullable', 'file', 'image', 'max:2048'],
            'ritratto' => ['sometimes', 'array'],
            'ritratto.x' => ['required_with:ritratto', 'numeric'],
            'ritratto.y' => ['required_with:ritratto', 'numeric'],
            'ritratto.direzione' => ['nullable', 'numeric'],
        ]);

        if (array_key_exists('titolo', $dati)) {
            $punto->titolo = $this->testo($dati['titolo']);
        }

        if (isset($dati['x'], $dati['y'])) {
            $punto->x = $dati['x'];
            $punto->y = $dati['y'];
            // Chi manda una posizione la manda nelle coordinate del file.
            $punto->coordinate_locali = false;
        }

        // Il cono si aggiorna solo se arriva: il web, che non lo conosce,
        // spostando un punto non cancella la direzione messa dal telefono.
        $punto->fill($this->cono($dati));

        $vecchia = $punto->anteprima_path;

        if ($request->hasFile('anteprima')) {
            if (! isset($dati['ritratto']) || ($vecchia === null && $this->ritraeIlPunto($dati['ritratto'], $punto))) {
                $punto->anteprima_path = $request->file('anteprima')->store('punti-foto/anteprime', 'public');
            }
        } elseif ($punto->isDirty(['x', 'y', 'coordinate_locali', 'direzione', 'apertura', 'da_posizionare'])) {
            $punto->anteprima_path = null;
        }

        $punto->save();

        if ($vecchia && $vecchia !== $punto->anteprima_path) {
            Storage::disk('public')->delete($vecchia);
        }

        return response()->json($this->punto($punto->fresh(['allegati', 'autore:id,name']), $request->user()));
    }

    /** Se il punto è ancora dove stava quando la pagina ne ha disegnato l'anteprima. */
    private function ritraeIlPunto(array $ritratto, PuntoFoto $punto): bool
    {
        $direzione = $ritratto['direzione'] ?? null;

        return ! $punto->da_posizionare
            && abs((float) $ritratto['x'] - $punto->x) < 1e-6
            && abs((float) $ritratto['y'] - $punto->y) < 1e-6
            && ($direzione === null) === ($punto->direzione === null)
            && abs((float) $direzione - (float) $punto->direzione) < 1e-6;
    }

    /** Il punto con tutte le sue foto: le righe le toglie il modello, i file pure. */
    public function eliminaPunto(Request $request, PuntoFoto $punto): JsonResponse
    {
        $this->assicuraPuntoScrivibile($punto, $request->user());
        $this->assicuraAutoreOResponsabile($punto->user_id, $punto->cantiere, $request->user(), 'Puoi togliere solo i punti che hai messo tu.');

        $punto->delete();

        return response()->json(null, 204);
    }

    public function aggiungiFoto(Request $request, PuntoFoto $punto, Allegati $allegati): JsonResponse
    {
        $this->assicuraPuntoScrivibile($punto, $request->user());

        $dati = $request->validate([
            ...Allegati::regole(true, 'foto'),
            'foto' => ['required', 'array', 'min:1', 'max:'.Allegati::MASSIMO],
            ...self::REGOLE_ETICHETTE,
        ], Allegati::messaggi('foto'));

        $allegati->salva($punto, $request->file('foto', []), $request->user(), 'punti-foto', $this->pulisciEtichette($dati['etichette'] ?? []), 'foto');

        return response()->json($this->punto($punto->fresh(['allegati', 'autore:id,name']), $request->user()), 201);
    }

    public function eliminaFoto(Request $request, PuntoFoto $punto, Allegato $allegato): JsonResponse
    {
        $this->assicuraPuntoScrivibile($punto, $request->user());
        abort_unless($allegato->allegabile_type === 'punto_foto' && (int) $allegato->allegabile_id === (int) $punto->id, 404);
        $this->assicuraAutoreOResponsabile($allegato->user_id, $punto->cantiere, $request->user(), 'Puoi togliere solo le foto che hai caricato tu.');

        Storage::disk('public')->delete($allegato->path);
        $allegato->delete();

        return response()->json($this->punto($punto->fresh(['allegati', 'autore:id,name']), $request->user()));
    }

    // --- Foto caricate dalla linguetta Foto ---------------------------------

    /**
     * Foto attaccate al cantiere e basta: non a una nota, non a un punto.
     *
     * Servono quando la foto non ha un posto migliore — lo stato dei luoghi
     * alla consegna, il giro della settimana — e chi l'ha scattata non deve
     * inventarsi una nota per caricarla. Chi poi le vuole su una tavola mette
     * un punto: queste restano dove sono.
     *
     * Scriverle è di chi sul cantiere può scrivere, come i punti. Risponde con
     * le voci della cronologia, così la pagina le aggiunge senza ricaricare.
     */
    public function caricaFoto(Request $request, Cantiere $cantiere, Allegati $allegati): JsonResponse
    {
        $utente = $request->user();
        $this->assicuraCantiere($cantiere, $utente);
        abort_unless($utente->puoScrivere(), 403, 'Il tuo utente ha accesso in sola lettura.');

        $dati = $request->validate([
            ...Allegati::regole(true, 'foto'),
            'foto' => ['required', 'array', 'min:1', 'max:'.Allegati::MASSIMO],
            ...self::REGOLE_ETICHETTE,
        ], [...Allegati::messaggi('foto'), 'foto.required' => 'Scegli almeno una foto.']);

        $prima = (int) $cantiere->allegati()->max('id');
        $allegati->salva($cantiere, $request->file('foto', []), $utente, 'fotografie', $this->pulisciEtichette($dati['etichette'] ?? []), 'foto');

        $nuove = $cantiere->allegati()->where('id', '>', $prima)->with('autore:id,name')->get()
            ->map(fn (Allegato $a) => $this->voceDelCantiere($a, $cantiere, $utente))
            ->values();

        return response()->json(['foto' => $nuove], 201);
    }

    /** Una foto caricata dalla linguetta: di chi l'ha messa, del proprietario e di chi amministra. */
    public function eliminaFotoCantiere(Request $request, Cantiere $cantiere, Allegato $allegato): JsonResponse
    {
        $utente = $request->user();
        $this->assicuraCantiere($cantiere, $utente);
        abort_unless($allegato->allegabile_type === 'cantiere' && (int) $allegato->allegabile_id === (int) $cantiere->id, 404);
        abort_unless($utente->puoScrivere(), 403, 'Il tuo utente ha accesso in sola lettura.');
        $this->assicuraAutoreOResponsabile($allegato->user_id, $cantiere, $utente, 'Puoi togliere solo le foto che hai caricato tu.');

        Storage::disk('public')->delete($allegato->path);
        $allegato->delete();

        return response()->json(null, 204);
    }

    /**
     * Una o molte foto della cronologia, tolte in una volta: quelle caricate
     * dalla linguetta, dei punti sulle tavole e delle cose da fare. Quelle che
     * non si possono togliere si saltano, e la risposta dice quali sono andate,
     * così la pagina toglie solo quelle.
     */
    public function eliminaFotoMultiple(Request $request, Cantiere $cantiere): JsonResponse
    {
        $utente = $request->user();
        $this->assicuraCantiere($cantiere, $utente);
        abort_unless($utente->puoScrivere(), 403, 'Il tuo utente ha accesso in sola lettura.');

        $dati = $request->validate(['foto' => ['required', 'array', 'max:5000']]);

        // Si parte dalle voci che la cronologia mostra a chi chiede: quello
        // che non vede, o che non porta `eliminabile`, qui non si trova.
        $eliminate = $this->voci($cantiere, $utente)
            ->whereIn('chiave', array_filter($dati['foto'], 'is_string'))
            ->where('eliminabile', true);

        foreach (Allegato::whereIn('id', $eliminate->pluck('id'))->get() as $allegato) {
            Storage::disk('public')->delete($allegato->path);
            $allegato->delete();
        }

        return response()->json(['eliminate' => $eliminate->pluck('chiave')->values()]);
    }

    /** Il ritaglio della tavola attorno al punto. */
    public function anteprima(Request $request, PuntoFoto $punto): StreamedResponse
    {
        abort_unless(PuntoFoto::accessibileA($punto, $request->user()), 403, 'Punto non accessibile.');
        abort_unless($punto->anteprima_path && Storage::disk('public')->exists($punto->anteprima_path), 404);

        return Storage::disk('public')->response($punto->anteprima_path, 'punto.png', [
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    // --- Foto qualsiasi del cantiere: etichette e miniature ----------------

    /**
     * Le etichette di una foto, da dovunque venga: una nota, una cosa da fare,
     * un verbale, un punto. È la cronologia a cambiarle, ed è lì che servono:
     * ritrovare tutte le foto «impianti» del cantiere, comprese quelle che
     * qualcuno ha messo in una nota prima che esistessero i punti.
     */
    public function etichette(Request $request, string $tipo, int $id): JsonResponse
    {
        [$foto, $cantiere] = $this->foto($tipo, $id, $request->user());

        $this->assicuraFotoModificabile($foto, $cantiere, $request->user());

        $dati = $request->validate(self::REGOLE_ETICHETTE);
        $etichette = $this->pulisciEtichette($dati['etichette'] ?? []);

        $foto->etichette = $etichette === [] ? null : $etichette;
        $foto->save();

        return response()->json(['etichette' => $foto->etichette ?? []]);
    }

    /**
     * Le stesse etichette messe o tolte su molte foto in una volta.
     *
     * Si dice cosa **aggiungere** e cosa **togliere**, non l'elenco finale: le
     * foto scelte hanno etichette diverse fra loro, e riscriverle con un elenco
     * solo cancellerebbe quelle che non c'entrano — comprese quelle che un
     * altro ha appena messo.
     *
     * Le foto si cercano fra quelle della cronologia di chi chiede, che è
     * anche il controllo di accesso. Quelle che non si possono toccare si
     * saltano e si contano, invece di rifiutare tutto: chi sceglie un giorno
     * intero non deve andare a caccia dell'unica foto di sopralluogo.
     */
    public function etichetteMultiple(Request $request, Cantiere $cantiere): JsonResponse
    {
        $utente = $request->user();
        $this->assicuraCantiere($cantiere, $utente);
        abort_unless($utente->puoScrivere(), 403, 'Il tuo utente ha accesso in sola lettura.');

        // Niente regola a asterisco su `foto`: con migliaia di chiavi il
        // validatore ci mette secondi, e una chiave sbagliata non trova niente.
        $dati = $request->validate([
            'foto' => ['required', 'array', 'max:5000'],
            'aggiungi' => ['required_without:togli', 'array', 'max:'.self::MASSIMO_ETICHETTE],
            'aggiungi.*' => ['string', 'max:40'],
            'togli' => ['required_without:aggiungi', 'array', 'max:100'],
            'togli.*' => ['string', 'max:40'],
        ]);

        $aggiungi = $this->pulisciEtichette($dati['aggiungi'] ?? []);
        $togli = $this->pulisciEtichette($dati['togli'] ?? []);
        $chieste = collect($dati['foto'])->filter(fn ($c) => is_string($c))->unique();
        $voci = $this->voci($cantiere, $utente)->whereIn('chiave', $chieste->all());

        $fatte = [];
        $saltate = ['permesso' => 0, 'piene' => 0, 'sparite' => $chieste->count() - $voci->count()];

        DB::transaction(function () use ($voci, $cantiere, $utente, $aggiungi, $togli, &$fatte, &$saltate) {
            $foto = Allegato::whereIn('id', $voci->where('tipo', 'allegato')->pluck('id'))->lockForUpdate()->get()
                ->concat(FotoVerbale::whereIn('id', $voci->where('tipo', 'verbale')->pluck('id'))->with('verbale')->lockForUpdate()->get());

            foreach ($foto as $una) {
                if (! $this->puoModificareFoto($una, $cantiere, $utente)) {
                    $saltate['permesso']++;

                    continue;
                }

                $prima = $una->etichette ?? [];
                $dopo = array_values(array_unique([...array_diff($prima, $togli), ...$aggiungi]));

                // Lo stesso tetto della foto singola; toglierne è sempre permesso.
                if (count($dopo) > self::MASSIMO_ETICHETTE && count($dopo) > count($prima)) {
                    $saltate['piene']++;

                    continue;
                }

                if ($dopo !== $prima) {
                    $una->etichette = $dopo === [] ? null : $dopo;
                    $una->save();
                }

                $fatte[] = [
                    'chiave' => ($una instanceof FotoVerbale ? 'verbale-' : 'allegato-').$una->id,
                    'etichette' => $dopo,
                ];
            }
        });

        return response()->json(['foto' => $fatte, 'saltate' => $saltate]);
    }

    /** La miniatura per la cronologia, fatta la prima volta che serve. */
    public function miniatura(Request $request, string $tipo, int $id): StreamedResponse
    {
        [$foto, $cantiere] = $this->foto($tipo, $id, $request->user());

        // Un PDF o uno ZIP allegato a una nota si leggerebbe intero a ogni
        // richiesta, per poi non diventare una miniatura.
        $this->assicuraImmagine($foto);

        $percorso = $this->miniature->per($foto->path, $cantiere->id);

        abort_if($percorso === null, 404, 'Di questa foto non si riesce a fare la miniatura.');

        return Storage::disk('public')->response($percorso, 'miniatura.jpg', [
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    // --- Appunti e quote sopra una foto -------------------------------------

    /**
     * Gli appunti scritti sopra una foto, e se chi guarda li può cambiare.
     *
     * A parte e non nell'elenco: sono migliaia di numeri per foto. Le pagine
     * che li stendono sopra le miniature li chiedono quando la miniatura entra
     * in vista, e solo per le foto che ne hanno.
     */
    public function appunti(Request $request, string $tipo, int $id): JsonResponse
    {
        [$foto, $cantiere] = $this->foto($tipo, $id, $request->user());
        $this->assicuraImmagine($foto);

        return response()->json([
            'appunti' => $foto->appunti,
            'modificabili' => $this->puoModificareFoto($foto, $cantiere, $request->user()),
        ]);
    }

    /**
     * Si riscrive il foglio intero, come per gli appunti sulle tavole: chi
     * salva ha davanti quello che ha disegnato lui, ed è quello che si aspetta
     * di ritrovare. Un foglio vuoto toglie gli appunti.
     *
     * Le regole per chi li scrive sono quelle delle etichette: anche su un
     * verbale inviato, perché gli appunti stanno sopra la foto e non dentro il
     * verbale — il PDF mandato resta quello che era.
     */
    public function salvaAppunti(Request $request, string $tipo, int $id): JsonResponse
    {
        [$foto, $cantiere] = $this->foto($tipo, $id, $request->user());
        $this->assicuraImmagine($foto);
        $this->assicuraFotoModificabile($foto, $cantiere, $request->user());

        $appunti = $this->validaAppunti($request);

        $foto->appunti = $appunti;
        $foto->save();

        return response()->json(['appunti' => $foto->appunti, 'con_appunti' => Allegato::conAppunti($foto->appunti)]);
    }

    /**
     * Il PDF della foto con sopra gli appunti, su un foglio da mandare.
     *
     * Come per le tavole: l'immagine arriva composta dal browser, che è dove
     * gli appunti si disegnano, e qui si aggiunge il cartiglio — di quale
     * cantiere, da dove viene la foto, quando è stata scattata, chi esporta.
     * Funziona anche per chi ha la sola lettura (vedi `EnsureUserCanWrite`):
     * non salva niente, e quello che esporta può essere un appunto preso solo
     * per sé, senza salvarlo sulla foto.
     */
    public function pdfAppunti(Request $request, string $tipo, int $id): Response
    {
        [$foto, $cantiere] = $this->foto($tipo, $id, $request->user());
        $this->assicuraImmagine($foto);

        $dati = $request->validate([
            // In JPEG: una foto in PNG pesa cinque volte tanto. Il tetto sta
            // sui caratteri, come per le tavole, e il browser rimpicciolisce
            // prima di mandare — vedi `esportaPdf()` in `AppuntiFoto.vue`.
            'immagine' => ['required', 'string', 'max:15000000', 'regex:/^data:image\/(jpeg|png);base64,/'],
            'nota' => ['nullable', 'string', 'max:500'],
        ], [
            'immagine.regex' => 'L\'immagine con gli appunti non è arrivata in JPEG né in PNG.',
        ]);

        $grezza = base64_decode(substr($dati['immagine'], strpos($dati['immagine'], ',') + 1), true);
        $misure = $grezza === false ? false : @getimagesizefromstring($grezza);

        // Una foto finta da miliardi di pixel non deve arrivare a dompdf, che
        // la decomprimerebbe intera: il browser ne manda al massimo qualche
        // milione.
        abort_if(! $misure || $misure[0] <= 0 || $misure[1] <= 0, 422, 'L\'immagine con gli appunti non si legge.');
        abort_if($misure[0] * $misure[1] > 40_000_000, 422, 'L\'immagine con gli appunti è troppo grande.');

        $orizzontale = $misure[0] >= $misure[1];
        // La cassa del foglio A4 tolti margini, cartiglio e piede. Il
        // cartiglio qui è di tre righe e non di una come per le tavole, e una
        // foto che sfora in fondo spinge il piede su una seconda pagina vuota:
        // meglio un dito di bianco in più. La nota, se c'è, ne vuole altro.
        [$cassaL, $cassaA] = $orizzontale ? [277.0, 122.0] : [190.0, 205.0];
        $cassaA -= empty($dati['nota']) ? 0 : 20;
        $cassaA -= empty($foto->etichette) ? 0 : 6;

        $pdf = Pdf::loadView('pdf.appunti-foto', [
            'nome' => $foto->nome ?: 'Foto',
            'cantiere' => $cantiere,
            'fonte' => $this->fonteDi($foto),
            'scattata' => $foto->scattata_il,
            'etichette' => $foto->etichette ?? [],
            'immagine' => $dati['immagine'],
            'larghezza' => min($cassaL, $cassaA * ($misure[0] / $misure[1])),
            'nota' => $dati['nota'] ?? null,
            'utente' => $request->user(),
            'quando' => now(),
        ])->setPaper('a4', $orizzontale ? 'landscape' : 'portrait');

        return $pdf->download($this->nomeFile($foto->nome).' - appunti.pdf');
    }

    /**
     * Il foglio degli appunti, ripulito: solo i campi che servono, e numeri
     * che si possono scrivere.
     *
     * A mano e non con le regole a asterisco del validatore: un tratto sono
     * migliaia di numeri, e le regole a asterisco si espandono una per numero
     * — su un foglio annotato a lungo il salvataggio durerebbe secondi. Così
     * resta un giro solo, e fuori resta tutto quello che non è del formato:
     * un campo in più mandato a mano non finisce salvato nel database.
     *
     * Le coordinate sono pixel della foto (`larghezza` × `altezza`), lo
     * spessore e la grandezza del testo pure: sono inchiostro sulla foto, e
     * crescono con lei quando la si ingrandisce.
     *
     * @return array<string, mixed>|null
     */
    private function validaAppunti(Request $request): ?array
    {
        $dati = $request->validate([
            'appunti' => ['present', 'nullable', 'array'],
            'appunti.larghezza' => ['required_with:appunti', 'numeric', 'gt:0', 'max:100000'],
            'appunti.altezza' => ['required_with:appunti', 'numeric', 'gt:0', 'max:100000'],
            // `nullable` e non `present_with`: «appunti: null» è il modo in
            // cui l'interfaccia toglie tutto, e `present_with` lo rifiutava
            // perché il campo padre c'è anche quando vale null.
            'appunti.elementi' => ['nullable', 'array', 'max:1000'],
        ], [
            'appunti.elementi.max' => 'Sopra una foto ci stanno al massimo mille segni.',
            // L'interfaccia questi non li sbaglia mai: arrivano solo da una
            // richiesta scritta a mano, e una frase sola basta a tutti.
            'appunti.*' => 'Gli appunti non sono nel formato giusto: servono la larghezza e l\'altezza della foto e l\'elenco dei segni.',
            'appunti.present' => 'Mancano gli appunti: per toglierli tutti, mandali vuoti.',
            'appunti.array' => 'Gli appunti non sono nel formato giusto.',
        ]);

        if (empty($dati['appunti']['elementi'])) {
            return null;
        }

        $errori = [];
        $elementi = [];
        $puntiTotali = 0;

        foreach (array_values($dati['appunti']['elementi']) as $i => $e) {
            $tipo = is_array($e) ? ($e['tipo'] ?? null) : null;
            $chiave = "appunti.elementi.{$i}";

            if (! in_array($tipo, ['tratto', 'testo', 'quota'], true)) {
                $errori[$chiave] = 'Un segno sopra la foto non è né un tratto, né un testo, né una quota.';

                continue;
            }

            $colore = $e['colore'] ?? null;

            if (! is_string($colore) || ! preg_match('/^#[0-9a-fA-F]{6}$/', $colore)) {
                $errori["{$chiave}.colore"] = 'Il colore di un segno non è uno di quelli della penna.';

                continue;
            }

            $pulito = ['tipo' => $tipo, 'colore' => strtolower($colore)];

            if ($tipo !== 'testo') {
                $pulito['spessore'] = $this->misura($e['spessore'] ?? null);
            }

            if ($tipo !== 'tratto') {
                $pulito['dimensione'] = $this->misura($e['dimensione'] ?? null);
            }

            if (in_array(null, $pulito, true)) {
                $errori[$chiave] = 'Lo spessore o la grandezza di un segno non sono un numero valido.';

                continue;
            }

            if ($tipo === 'testo') {
                $x = $this->coordinata($e['x'] ?? null);
                $y = $this->coordinata($e['y'] ?? null);
                $testo = is_string($e['testo'] ?? null) ? trim(str_replace("\r\n", "\n", $e['testo'])) : '';

                // La larghezza del riquadro in cui il testo va a capo. Manca
                // nei testi scritti prima che ci fosse, che vanno a capo al
                // bordo della foto: vedi `AppuntiFotoSvg::testo()`.
                $riquadro = isset($e['larghezza']) ? $this->misura($e['larghezza']) : null;

                if ($x === null || $y === null) {
                    $errori[$chiave] = 'Un testo sopra la foto non ha una posizione valida.';
                } elseif (isset($e['larghezza']) && $riquadro === null) {
                    $errori["{$chiave}.larghezza"] = 'La larghezza del riquadro di un testo non è un numero valido.';
                } elseif ($testo === '' || mb_strlen($testo) > 500 || substr_count($testo, "\n") >= 20) {
                    $errori["{$chiave}.testo"] = 'Un testo sopra la foto va da un carattere a cinquecento, in non più di venti righe.';
                } else {
                    $elementi[] = $pulito + ['x' => $x, 'y' => $y, 'testo' => $testo]
                        + ($riquadro !== null ? ['larghezza' => $riquadro] : []);
                }

                continue;
            }

            $punti = $this->coppie($e['punti'] ?? null, $tipo === 'quota' ? 4 : 2, $tipo === 'quota' ? 4 : 20000);

            if ($punti === null) {
                $errori["{$chiave}.punti"] = $tipo === 'quota'
                    ? 'Una quota va da un punto a un altro.'
                    : 'Un tratto ha da uno a diecimila punti.';

                continue;
            }

            $puntiTotali += count($punti);

            if ($tipo === 'quota') {
                $valore = is_string($e['valore'] ?? null) ? trim($e['valore']) : '';

                if ($valore === '' || mb_strlen($valore) > 40 || str_contains($valore, "\n")) {
                    $errori["{$chiave}.valore"] = 'Il valore di una quota va da un carattere a quaranta, su una riga.';

                    continue;
                }

                $pulito['valore'] = $valore;
            }

            $elementi[] = $pulito + ['punti' => $punti];
        }

        if ($puntiTotali > 200000) {
            $errori['appunti.elementi'] = 'Gli appunti su questa foto sono troppi per salvarli: togline qualcuno.';
        }

        if ($errori !== []) {
            throw ValidationException::withMessages($errori);
        }

        return [
            'larghezza' => (float) $dati['appunti']['larghezza'],
            'altezza' => (float) $dati['appunti']['altezza'],
            'elementi' => $elementi,
        ];
    }

    /** Uno spessore o una grandezza: positivo e finito. */
    private function misura(mixed $valore): ?float
    {
        return is_numeric($valore) && (float) $valore > 0 && (float) $valore <= 100000 ? (float) $valore : null;
    }

    /**
     * Una coordinata in pixel della foto. Un po' fuori dalla foto è normale —
     * un tratto che esce dal bordo — ma «1e999» passa `is_numeric` e diventa
     * INF, che né il database né il JSON accettano.
     */
    private function coordinata(mixed $valore): ?float
    {
        return is_numeric($valore) && abs((float) $valore) <= 1e7 ? (float) $valore : null;
    }

    /** Coppie x,y in fila, da `$minimo` a `$massimo` numeri. @return list<float>|null */
    private function coppie(mixed $punti, int $minimo, int $massimo): ?array
    {
        if (! is_array($punti) || ! array_is_list($punti) || count($punti) < $minimo || count($punti) > $massimo || count($punti) % 2) {
            return null;
        }

        $puliti = [];

        foreach ($punti as $valore) {
            $c = $this->coordinata($valore);

            if ($c === null) {
                return null;
            }

            // Mezzo pixel della foto è già più di quanto un dito sappia
            // posare: due decimali bastano, e il JSON si accorcia di metà.
            $puliti[] = round($c, 2);
        }

        return $puliti;
    }

    /** Da dove viene la foto, detto come lo dice la cronologia. */
    private function fonteDi(Allegato|FotoVerbale $foto): string
    {
        if ($foto instanceof FotoVerbale) {
            $verbale = $foto->verbale;

            return $verbale->nomeSpecie()
                .($verbale->data_verbale ? ' del '.$verbale->data_verbale->format('d/m/Y') : '')
                .($verbale->titolo ? ' — '.$this->estratto($verbale->titolo) : '')
                .($foto->didascalia ? ' — '.$foto->didascalia : '');
        }

        $su = $foto->allegabile;

        return match (true) {
            $su instanceof Cantiere => 'Foto del cantiere',
            $su instanceof PuntoFoto => 'Tavola '.($su->disegno?->nome ?? '?').($su->titolo ? ' — '.$su->titolo : ''),
            $su instanceof NotaCantiere => 'Nota del '.$su->data?->format('d/m/Y')
                .(($e = $this->estratto($su->testo)) ? ' — '.$e : ''),
            $su instanceof CosaDaFare => 'Da fare — '.$this->estratto($su->testo),
            $su instanceof CommentoCosaDaFare => 'Commento a una cosa da fare — '.$this->estratto($su->cosaDaFare?->testo),
            default => '',
        };
    }

    /** Il nome della foto senza estensione, ridotto a qualcosa che stia in un nome di file. */
    private function nomeFile(?string $nome): string
    {
        $base = pathinfo((string) $nome, PATHINFO_FILENAME);
        $ripulito = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} _.-]+/u', '', $base) ?? '') ?? '');

        return $ripulito === '' ? 'foto' : mb_substr($ripulito, 0, 80);
    }

    // --- Cronologia --------------------------------------------------------

    /**
     * Tutte le foto del cantiere, dalla più recente.
     *
     * Da dovunque vengano — note, cose da fare e loro commenti, verbali, punti
     * sulle tavole — e **solo quelle che chi guarda può già vedere** là dove
     * stanno: i verbali di sopralluogo solo a chi ha la sicurezza, i punti
     * solo a chi vede le tavole. La cronologia è un altro modo di guardare le
     * stesse foto, non una porta per vederne di più.
     *
     * Le foto sono al massimo qualche migliaio per cantiere e la risposta è
     * fatta di righe corte: si manda tutto, e filtrare per etichetta, per
     * provenienza o per giorno lo fa la pagina senza tornare qui.
     */
    public function cronologia(Request $request, Cantiere $cantiere): JsonResponse
    {
        $utente = $request->user();
        $this->assicuraCantiere($cantiere, $utente);

        $voci = $this->voci($cantiere, $utente)
            ->sortByDesc(fn (array $v) => $v['quando'].sprintf('%012d', $v['id']))
            ->values();

        return response()->json([
            'foto' => $voci,
            'etichette' => $this->conteggioEtichette($voci),
            'puo_scrivere' => $utente->puoScrivere(),
        ]);
    }

    /**
     * Le sole etichette già usate nel cantiere, da suggerire mentre se ne
     * scrive una: sulle tavole la pagina ha in mano i punti di una tavola
     * sola, e suggerire solo quelle farebbe nascere «getto pilastri» e
     * «getto pilastro» su due tavole diverse. Le foto contate sono quelle
     * che la cronologia mostrerebbe a chi chiede, né una di più.
     */
    public function etichetteCantiere(Request $request, Cantiere $cantiere): JsonResponse
    {
        $utente = $request->user();
        $this->assicuraCantiere($cantiere, $utente);

        return response()->json($this->conteggioEtichette($this->voci($cantiere, $utente)));
    }

    /** Tutte le foto del cantiere che l'utente può vedere. @return Collection<int, array<string, mixed>> */
    private function voci(Cantiere $cantiere, User $utente): Collection
    {
        return collect()
            ->merge($this->dalleNote($cantiere))
            ->merge($this->dalleCoseDaFare($cantiere, $utente))
            ->merge($this->daiVerbali($cantiere, $utente))
            ->merge($this->daiPunti($cantiere, $utente))
            ->merge($this->dalCantiere($cantiere, $utente));
    }

    /** @return Collection<int, array{nome: string, quante: int}> in ordine alfabetico */
    private function conteggioEtichette(Collection $voci): Collection
    {
        return $voci->pluck('etichette')->flatten()->countBy()->sortKeys()
            ->map(fn ($quante, $nome) => ['nome' => $nome, 'quante' => $quante])
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function dalleNote(Cantiere $cantiere): Collection
    {
        $note = NotaCantiere::where('cantiere_id', $cantiere->id)->get(['id', 'testo', 'data', 'created_at'])->keyBy('id');

        return $this->allegatiDi('nota', $note->keys()->all())
            ->map(fn (Allegato $a) => $this->voceAllegato($a, [
                'tipo' => 'nota',
                'etichetta' => 'Nota del '.$note[$a->allegabile_id]->data?->format('d/m/Y'),
                'dettaglio' => $this->estratto($note[$a->allegabile_id]->testo),
                'collegamento' => ['scheda' => 'note', 'nota' => $a->allegabile_id],
            ]));
    }

    /** Le foto delle cose da fare e dei loro commenti. @return Collection<int, array<string, mixed>> */
    private function dalleCoseDaFare(Cantiere $cantiere, User $utente): Collection
    {
        $toglibile = $this->chiPuoTogliere($cantiere, $utente);
        $cose = CosaDaFare::where('cantiere_id', $cantiere->id)->get(['id', 'testo', 'ambito', 'user_id'])->keyBy('id');
        $commenti = CommentoCosaDaFare::whereIn('cosa_da_fare_id', $cose->keys()->all() ?: [0])->get(['id', 'cosa_da_fare_id', 'testo'])->keyBy('id');

        $dalleCose = $this->allegatiDi('cosa_da_fare', $cose->keys()->all())
            ->map(fn (Allegato $a) => $this->voceAllegato($a, [
                'tipo' => 'cosa_da_fare',
                'etichetta' => $cose[$a->allegabile_id]->ambito === 'studio' ? 'Da fare in studio' : 'Da fare in cantiere',
                'dettaglio' => $this->estratto($cose[$a->allegabile_id]->testo),
                'collegamento' => ['scheda' => 'da-fare', 'voce' => $a->allegabile_id],
            ]) + [
                // Anche chi ha scritto la voce, come in `AllegatoController::elimina()`.
                'eliminabile' => $toglibile($a->user_id) || $toglibile($cose[$a->allegabile_id]->user_id),
            ]);

        $daiCommenti = $this->allegatiDi('commento_cosa_da_fare', $commenti->keys()->all())
            ->map(function (Allegato $a) use ($cose, $commenti) {
                $cosa = $cose[$commenti[$a->allegabile_id]->cosa_da_fare_id];

                return $this->voceAllegato($a, [
                    'tipo' => 'commento',
                    'etichetta' => 'Commento a una cosa da fare',
                    'dettaglio' => $this->estratto($cosa->testo),
                    'collegamento' => ['scheda' => 'da-fare', 'voce' => $cosa->id],
                ]);
            });

        return $dalleCose->merge($daiCommenti);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function daiVerbali(Cantiere $cantiere, User $utente): Collection
    {
        // Ognuna delle due specie solo a chi ne ha il modulo, e solo se il
        // cantiere lo usa: è quello che decide se il verbale stesso si vede.
        $tipi = collect(Verbale::MODULO)
            ->filter(fn (string $modulo) => $cantiere->usaModulo($modulo) && in_array($modulo, $utente->moduliAttivi(), true))
            ->keys()
            ->all();

        if ($tipi === []) {
            return collect();
        }

        return FotoVerbale::query()
            ->whereHas('verbale', fn ($q) => $q->where('cantiere_id', $cantiere->id)->whereIn('tipo', $tipi))
            ->with(['verbale:id,cantiere_id,tipo,provvedimento,titolo,data_verbale', 'autore:id,name'])
            ->get()
            ->map(fn (FotoVerbale $f) => [
                'chiave' => "verbale-{$f->id}",
                'tipo' => 'verbale',
                'id' => $f->id,
                'nome' => $f->nome,
                'didascalia' => $f->didascalia,
                'quando' => ($f->scattata_il ?? $f->created_at)?->toIso8601String(),
                'caricata_il' => $f->created_at?->toIso8601String(),
                'autore' => $f->autore?->name,
                'etichette' => $f->etichette ?? [],
                'con_appunti' => Allegato::conAppunti($f->appunti),
                'file' => "/verbali/{$f->verbale_id}/foto/{$f->id}",
                'fonte' => [
                    'tipo' => 'verbale',
                    'etichetta' => $f->verbale->nomeSpecie()
                        .($f->verbale->data_verbale ? ' del '.$f->verbale->data_verbale->format('d/m/Y') : ''),
                    'dettaglio' => $this->estratto($f->verbale->titolo),
                    'collegamento' => [
                        'scheda' => $f->verbale->scheda(),
                        'verbale' => $f->verbale_id,
                    ],
                ],
                'punto' => null,
            ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function daiPunti(Cantiere $cantiere, User $utente): Collection
    {
        if (! $cantiere->usaModulo('disegni') || ! in_array('disegni', $utente->moduliAttivi(), true)) {
            return collect();
        }

        $punti = PuntoFoto::where('cantiere_id', $cantiere->id)
            ->whereHas('disegno', fn ($q) => $q->where('temporaneo', false))
            ->with('disegno:id,nome')
            ->get()
            ->keyBy('id');
        $toglibile = $this->chiPuoTogliere($cantiere, $utente);

        return $this->allegatiDi('punto_foto', $punti->keys()->all())
            ->map(function (Allegato $a) use ($punti, $toglibile) {
                $punto = $punti[$a->allegabile_id];

                return $this->voceAllegato($a, [
                    'tipo' => 'punto',
                    'etichetta' => 'Tavola '.$punto->disegno->nome,
                    'dettaglio' => $punto->titolo,
                    'collegamento' => ['scheda' => 'disegni', 'disegno' => $punto->disegno_id, 'punto' => $punto->id],
                ], $this->riassuntoPunto($punto)) + ['eliminabile' => $toglibile($a->user_id)];
            });
    }

    /** Le foto caricate dalla linguetta stessa. @return Collection<int, array<string, mixed>> */
    private function dalCantiere(Cantiere $cantiere, User $utente): Collection
    {
        return $this->allegatiDi('cantiere', [$cantiere->id])
            ->map(fn (Allegato $a) => $this->voceDelCantiere($a, $cantiere, $utente));
    }

    /**
     * Una foto caricata qui: non ha un altro posto dove portare, e chi l'ha
     * messa — o chi comanda sul cantiere — la può togliere da qui.
     *
     * @return array<string, mixed>
     */
    private function voceDelCantiere(Allegato $a, Cantiere $cantiere, User $utente): array
    {
        return $this->voceAllegato($a, [
            'tipo' => 'cantiere',
            'etichetta' => 'Caricata nelle foto',
            'dettaglio' => null,
            'collegamento' => null,
        ]) + [
            'eliminabile' => $this->chiPuoTogliere($cantiere, $utente)($a->user_id),
        ];
    }

    /**
     * Se l'utente può togliere una foto, dato chi l'ha caricata: lui stesso, il
     * proprietario del cantiere o chi amministra, purché possa scrivere.
     *
     * Le voci di note, commenti e verbali non lo chiedono e non si tolgono
     * dalla cronologia: sono documenti datati e firmati, e le loro foto seguono
     * le regole di chi le porta (vedi `AllegatoController::elimina()`).
     *
     * Il ruolo si guarda una volta sola, non a ogni foto.
     *
     * @return \Closure(?int): bool
     */
    private function chiPuoTogliere(Cantiere $cantiere, User $utente): \Closure
    {
        $scrive = $utente->puoScrivere();
        $responsabile = $cantiere->isOwner($utente) || $cantiere->amministrataDa($utente);

        return fn (?int $autore): bool => $scrive && ($responsabile || $autore === (int) $utente->id);
    }

    /** @return Collection<int, Allegato> le sole immagini */
    private function allegatiDi(string $tipo, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return Allegato::where('allegabile_type', $tipo)
            ->whereIn('allegabile_id', $ids)
            ->with('autore:id,name')
            ->get()
            ->filter(fn (Allegato $a) => $a->isImmagine())
            ->values();
    }

    /** @return array<string, mixed> */
    private function voceAllegato(Allegato $a, array $fonte, ?array $punto = null): array
    {
        return [
            'chiave' => "allegato-{$a->id}",
            'tipo' => 'allegato',
            'id' => $a->id,
            'nome' => $a->nome,
            'didascalia' => null,
            'quando' => ($a->scattata_il ?? $a->created_at)?->toIso8601String(),
            'caricata_il' => $a->created_at?->toIso8601String(),
            'autore' => $a->autore?->name,
            'etichette' => $a->etichette ?? [],
            'con_appunti' => Allegato::conAppunti($a->appunti),
            'file' => "/allegati/{$a->id}",
            'fonte' => $fonte,
            'punto' => $punto,
        ];
    }

    /** Quanto serve per disegnare il punto accanto alla foto. @return array<string, mixed> */
    private function riassuntoPunto(PuntoFoto $punto): array
    {
        return [
            'id' => $punto->id,
            'titolo' => $punto->titolo,
            'disegno_id' => $punto->disegno_id,
            'disegno' => $punto->disegno?->nome,
            'anteprima' => $punto->versioneAnteprima(),
        ];
    }

    // --- Serializzazione e controlli ----------------------------------------

    /** @return array<string, mixed> */
    private function punto(PuntoFoto $punto, User $utente): array
    {
        $responsabile = $punto->cantiere?->isOwner($utente) || (bool) $punto->cantiere?->amministrataDa($utente);

        return [
            'id' => $punto->id,
            'disegno_id' => $punto->disegno_id,
            'x' => $punto->x,
            'y' => $punto->y,
            'coordinate_locali' => (bool) $punto->coordinate_locali,
            'direzione' => $punto->direzione,
            'apertura' => $punto->apertura,
            'da_posizionare' => (bool) $punto->da_posizionare,
            'titolo' => $punto->titolo,
            'autore' => $punto->autore?->name,
            'user_id' => $punto->user_id,
            'created_at' => $punto->created_at?->toIso8601String(),
            'anteprima' => $punto->versioneAnteprima(),
            'eliminabile' => $utente->puoScrivere() && ($responsabile || (int) $punto->user_id === (int) $utente->id),
            'foto' => $punto->allegati
                ->filter(fn (Allegato $a) => $a->isImmagine())
                ->map(fn (Allegato $a) => $a->perElenco() + [
                    // Per le foto senza data di scatto: la striscia sotto la
                    // tavola le mette nel giorno in cui sono arrivate.
                    'caricata_il' => $a->created_at?->toIso8601String(),
                    'autore' => $a->autore?->name,
                    'eliminabile' => $utente->puoScrivere() && ($responsabile || (int) $a->user_id === (int) $utente->id),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * La foto chiesta e il suo cantiere, se chi chiede la può vedere.
     *
     * @return array{0: Allegato|FotoVerbale, 1: Cantiere}
     */
    private function foto(string $tipo, int $id, User $utente): array
    {
        if ($tipo === 'verbale') {
            $foto = FotoVerbale::with('verbale.cantiere')->findOrFail($id);
            $cantiere = $foto->verbale?->cantiere;
            abort_if($cantiere === null, 404);
            abort_unless(
                $cantiere->usaModulo($foto->verbale->modulo()) && in_array($foto->verbale->modulo(), $utente->moduliAttivi(), true),
                403,
                'Questo verbale non è accessibile.'
            );
        } elseif ($tipo === 'allegato') {
            $foto = Allegato::findOrFail($id);
            $cantiere = $foto->cantiere();
            abort_if($cantiere === null, 404);

            if ($foto->allegabile instanceof PuntoFoto) {
                abort_unless(PuntoFoto::accessibileA($foto->allegabile, $utente), 403, 'Tavola non accessibile.');
            }
        } else {
            abort(404);
        }

        $this->assicuraCantiere($cantiere, $utente);

        return [$foto, $cantiere];
    }

    /**
     * Chi può cambiare quello che sta attaccato a una foto — etichette,
     * appunti — senza cambiare la foto: chi scrive sul cantiere.
     *
     * Le foto di un sopralluogo sono della sicurezza: le tocca chi può
     * scrivere i verbali di sopralluogo, come per la didascalia. Anche su un
     * verbale inviato, però: etichette e appunti servono a ritrovare e a
     * spiegare la foto, non cambiano quello che il verbale ha detto.
     */
    private function puoModificareFoto(Allegato|FotoVerbale $foto, Cantiere $cantiere, User $utente): bool
    {
        if (! $utente->puoScrivere()) {
            return false;
        }

        if ($foto instanceof FotoVerbale && $foto->verbale->modulo() === 'sicurezza') {
            return $cantiere->puoModificare($utente, Cantiere::SICUREZZA);
        }

        return true;
    }

    private function assicuraFotoModificabile(Allegato|FotoVerbale $foto, Cantiere $cantiere, User $utente): void
    {
        abort_unless($utente->puoScrivere(), 403, 'Il tuo utente ha accesso in sola lettura.');
        abort_unless(
            $this->puoModificareFoto($foto, $cantiere, $utente),
            403,
            'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.'
        );
    }

    /** Gli appunti si scrivono sopra una foto: un PDF allegato a una nota non ne ha. */
    private function assicuraImmagine(Allegato|FotoVerbale $foto): void
    {
        abort_unless($foto instanceof FotoVerbale || $foto->isImmagine(), 404);
    }

    private function assicuraCantiere(?Cantiere $cantiere, User $utente): void
    {
        abort_unless($cantiere !== null && $cantiere->isVisibleTo($utente), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('fotografie'), 403, 'Le fotografie non sono in uso su questo cantiere.');
    }

    private function assicuraTavola(Disegno $disegno, User $utente): void
    {
        abort_unless($disegno->isVisibleTo($utente), 403, 'Disegno non accessibile.');
        $this->assicuraCantiere($disegno->cantiere, $utente);
    }

    private function assicuraPuntoScrivibile(PuntoFoto $punto, User $utente): void
    {
        abort_unless($punto->disegno !== null, 404);
        $this->assicuraTavola($punto->disegno, $utente);
        abort_unless($punto->disegno->userCanWrite($utente), 403, 'Non puoi scrivere su questo cantiere.');
    }

    private function assicuraAutoreOResponsabile(?int $autore, ?Cantiere $cantiere, User $utente, string $messaggio): void
    {
        abort_unless(
            (int) $autore === (int) $utente->id || $cantiere?->isOwner($utente) || (bool) $cantiere?->amministrataDa($utente),
            403,
            $messaggio
        );
    }

    /**
     * Etichette pulite: spazi tolti, minuscole, senza doppioni. «Impianti» e
     * «impianti » sono la stessa parola, e due bottoni nel filtro per la stessa
     * cosa ne dimezzerebbero l'utilità.
     *
     * @param  list<string>  $etichette
     * @return list<string>
     */
    private function pulisciEtichette(array $etichette): array
    {
        return collect($etichette)
            ->map(fn ($e) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $e))))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function testo(?string $testo): ?string
    {
        $testo = trim((string) $testo);

        return $testo === '' ? null : $testo;
    }

    /** La prima riga di un testo, accorciata: basta a riconoscerlo. */
    private function estratto(?string $testo): ?string
    {
        if ($testo === null || trim($testo) === '') {
            return null;
        }

        // Le note sono in un Markdown leggero: i segni non servono a riconoscerle.
        $riga = trim(strtok(preg_replace('/[#*_>`]+/', '', $testo), "\n"));

        return Str::limit($riga, 90);
    }
}

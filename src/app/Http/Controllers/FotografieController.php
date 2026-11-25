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
use App\Models\User;
use App\Models\Verbale;
use App\Services\Allegati;
use App\Services\MiniatureFoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Il modulo fotografie: i punti sulle tavole, le loro foto, le etichette e la
 * cronologia di tutte le foto del cantiere.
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
 */
class FotografieController extends Controller
{
    /** Le etichette di una foto: poche e corte, sono parole per ritrovarla. */
    private const REGOLE_ETICHETTE = [
        'etichette' => ['nullable', 'array', 'max:12'],
        'etichette.*' => ['string', 'max:40'],
    ];

    public function __construct(private readonly MiniatureFoto $miniature) {}

    // --- Punti ------------------------------------------------------------

    /** I punti di una tavola, ognuno con le sue foto. */
    public function punti(Request $request, Disegno $disegno): JsonResponse
    {
        $this->assicuraTavola($disegno, $request->user());

        $punti = PuntoFoto::where('disegno_id', $disegno->id)
            ->with(['allegati', 'autore:id,name'])
            ->orderBy('id')
            ->get();

        return response()->json($punti->map(fn (PuntoFoto $p) => $this->punto($p, $request->user()))->values());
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
            'titolo' => ['nullable', 'string', 'max:160'],
            'anteprima' => ['nullable', 'file', 'image', 'max:2048'],
            ...Allegati::regole(true, 'foto'),
            ...self::REGOLE_ETICHETTE,
        ], Allegati::messaggi('foto'));

        $scritti = [];

        try {
            $punto = DB::transaction(function () use ($request, $disegno, $dati, $allegati, &$scritti) {
                $punto = PuntoFoto::create([
                    'cantiere_id' => $disegno->cantiere_id,
                    'disegno_id' => $disegno->id,
                    'user_id' => $request->user()->id,
                    'x' => $dati['x'],
                    'y' => $dati['y'],
                    'titolo' => $this->testo($dati['titolo'] ?? null),
                    'anteprima_path' => $request->file('anteprima')?->store('punti-foto/anteprime', 'public'),
                ]);

                if ($punto->anteprima_path) {
                    $scritti[] = $punto->anteprima_path;
                }

                $scritti = array_merge($scritti, $allegati->salva(
                    $punto, $request->file('foto', []), $request->user(), 'punti-foto',
                    $this->pulisciEtichette($dati['etichette'] ?? []),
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

    /** Titolo e posizione; l'anteprima, se il punto si è spostato, arriva rifatta. */
    public function aggiornaPunto(Request $request, PuntoFoto $punto): JsonResponse
    {
        $this->assicuraPuntoScrivibile($punto, $request->user());

        $dati = $request->validate([
            'titolo' => ['nullable', 'string', 'max:160'],
            'x' => ['sometimes', 'numeric', 'between:-1e12,1e12'],
            'y' => ['sometimes', 'numeric', 'between:-1e12,1e12'],
            'anteprima' => ['nullable', 'file', 'image', 'max:2048'],
        ]);

        if (array_key_exists('titolo', $dati)) {
            $punto->titolo = $this->testo($dati['titolo']);
        }

        if (isset($dati['x'], $dati['y'])) {
            $punto->x = $dati['x'];
            $punto->y = $dati['y'];
        }

        if ($request->hasFile('anteprima')) {
            $vecchia = $punto->anteprima_path;
            $punto->anteprima_path = $request->file('anteprima')->store('punti-foto/anteprime', 'public');

            if ($vecchia) {
                Storage::disk('public')->delete($vecchia);
            }
        }

        $punto->save();

        return response()->json($this->punto($punto->fresh(['allegati', 'autore:id,name']), $request->user()));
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

        $allegati->salva($punto, $request->file('foto', []), $request->user(), 'punti-foto', $this->pulisciEtichette($dati['etichette'] ?? []));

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

        abort_unless($request->user()->puoScrivere(), 403, 'Il tuo utente ha accesso in sola lettura.');

        // Le foto di un sopralluogo sono della sicurezza: le etichetta chi può
        // scrivere i verbali di sopralluogo, come per la didascalia. Anche su un
        // verbale inviato, però: l'etichetta serve a ritrovare la foto nella
        // cronologia, non cambia quello che il verbale ha detto.
        if ($foto instanceof FotoVerbale && $foto->verbale->modulo() === 'sicurezza') {
            abort_unless(
                $cantiere->puoModificare($request->user(), Cantiere::SICUREZZA),
                403,
                'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.'
            );
        }

        $dati = $request->validate(self::REGOLE_ETICHETTE);
        $etichette = $this->pulisciEtichette($dati['etichette'] ?? []);

        $foto->etichette = $etichette === [] ? null : $etichette;
        $foto->save();

        return response()->json(['etichette' => $foto->etichette ?? []]);
    }

    /** La miniatura per la cronologia, fatta la prima volta che serve. */
    public function miniatura(Request $request, string $tipo, int $id): StreamedResponse
    {
        [$foto, $cantiere] = $this->foto($tipo, $id, $request->user());

        // Un PDF o uno ZIP allegato a una nota si leggerebbe intero a ogni
        // richiesta, per poi non diventare una miniatura.
        abort_unless($foto instanceof FotoVerbale || $foto->isImmagine(), 404);

        $percorso = $this->miniature->per($foto->path, $cantiere->id);

        abort_if($percorso === null, 404, 'Di questa foto non si riesce a fare la miniatura.');

        return Storage::disk('public')->response($percorso, 'miniatura.jpg', [
            'Cache-Control' => 'private, max-age=604800',
        ]);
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

        $voci = collect()
            ->merge($this->dalleNote($cantiere))
            ->merge($this->dalleCoseDaFare($cantiere))
            ->merge($this->daiVerbali($cantiere, $utente))
            ->merge($this->daiPunti($cantiere, $utente))
            ->sortByDesc(fn (array $v) => $v['quando'].sprintf('%012d', $v['id']))
            ->values();

        $etichette = $voci->pluck('etichette')->flatten()->countBy()->sortKeys()
            ->map(fn ($quante, $nome) => ['nome' => $nome, 'quante' => $quante])
            ->values();

        return response()->json([
            'foto' => $voci,
            'etichette' => $etichette,
            'puo_scrivere' => $utente->puoScrivere(),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function dalleNote(Cantiere $cantiere): Collection
    {
        $note = NotaCantiere::where('cantiere_id', $cantiere->id)->get(['id', 'testo', 'created_at'])->keyBy('id');

        return $this->allegatiDi('nota', $note->keys()->all())
            ->map(fn (Allegato $a) => $this->voceAllegato($a, [
                'tipo' => 'nota',
                'etichetta' => 'Nota del '.$note[$a->allegabile_id]->created_at?->format('d/m/Y'),
                'dettaglio' => $this->estratto($note[$a->allegabile_id]->testo),
                'collegamento' => ['scheda' => 'note', 'nota' => $a->allegabile_id],
            ]));
    }

    /** Le foto delle cose da fare e dei loro commenti. @return Collection<int, array<string, mixed>> */
    private function dalleCoseDaFare(Cantiere $cantiere): Collection
    {
        $cose = CosaDaFare::where('cantiere_id', $cantiere->id)->get(['id', 'testo', 'ambito'])->keyBy('id');
        $commenti = CommentoCosaDaFare::whereIn('cosa_da_fare_id', $cose->keys()->all() ?: [0])->get(['id', 'cosa_da_fare_id', 'testo'])->keyBy('id');

        $dalleCose = $this->allegatiDi('cosa_da_fare', $cose->keys()->all())
            ->map(fn (Allegato $a) => $this->voceAllegato($a, [
                'tipo' => 'cosa_da_fare',
                'etichetta' => $cose[$a->allegabile_id]->ambito === 'studio' ? 'Da fare in studio' : 'Da fare in cantiere',
                'dettaglio' => $this->estratto($cose[$a->allegabile_id]->testo),
                'collegamento' => ['scheda' => 'da-fare', 'voce' => $a->allegabile_id],
            ]));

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
            ->with(['verbale:id,cantiere_id,tipo,titolo,data_verbale', 'autore:id,name'])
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
                'file' => "/verbali/{$f->verbale_id}/foto/{$f->id}",
                'fonte' => [
                    'tipo' => 'verbale',
                    'etichetta' => ($f->verbale->isDiCantiere() ? 'Verbale di cantiere' : 'Verbale di sopralluogo')
                        .($f->verbale->data_verbale ? ' del '.$f->verbale->data_verbale->format('d/m/Y') : ''),
                    'dettaglio' => $this->estratto($f->verbale->titolo),
                    'collegamento' => [
                        'scheda' => $f->verbale->isDiCantiere() ? 'verbali' : 'sicurezza',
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

        return $this->allegatiDi('punto_foto', $punti->keys()->all())
            ->map(function (Allegato $a) use ($punti) {
                $punto = $punti[$a->allegabile_id];

                return $this->voceAllegato($a, [
                    'tipo' => 'punto',
                    'etichetta' => 'Tavola '.$punto->disegno->nome,
                    'dettaglio' => $punto->titolo,
                    'collegamento' => ['scheda' => 'disegni', 'disegno' => $punto->disegno_id, 'punto' => $punto->id],
                ], $this->riassuntoPunto($punto));
            });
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
        $responsabile = $punto->cantiere?->isOwner($utente) || $utente->amministra();

        return [
            'id' => $punto->id,
            'disegno_id' => $punto->disegno_id,
            'x' => $punto->x,
            'y' => $punto->y,
            'titolo' => $punto->titolo,
            'autore' => $punto->autore?->name,
            'user_id' => $punto->user_id,
            'created_at' => $punto->created_at?->toIso8601String(),
            'anteprima' => $punto->versioneAnteprima(),
            'eliminabile' => $utente->puoScrivere() && ($responsabile || (int) $punto->user_id === (int) $utente->id),
            'foto' => $punto->allegati
                ->filter(fn (Allegato $a) => $a->isImmagine())
                ->map(fn (Allegato $a) => $a->perElenco() + [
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
            (int) $autore === (int) $utente->id || $cantiere?->isOwner($utente) || $utente->amministra(),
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

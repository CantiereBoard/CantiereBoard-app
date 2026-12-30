<?php

namespace App\Services;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\PuntoFoto;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Le foto posizionate di un cantiere, pronte per Wedge.
 *
 * L'archivio ha la forma di una cartella di progetto di Wedge, così basta
 * scompattarlo dove Wedge monta i progetti:
 *
 *     plans/<file della tavola>.pdf
 *     photos/<tavola>/<foto>.jpg
 *     photos/wedge.json
 *
 * `wedge.json` dice dove sta ogni foto e dove guardava. Wedge lo legge da
 * solo (app/sidecar.py nel repository Wedge) e posiziona le foto ancora da
 * posizionare: nessuna foto va rimessa a mano.
 *
 * ## Coordinate
 *
 * Il server non apre i PDF, quindi non conosce le dimensioni delle pagine: le
 * coordinate partono come sono, **coordinate del disegno di CantiereBoard**
 * (punti tipografici, Y in su, pagine in colonna come in MotorePdf.js), e la
 * conversione in pixel la fa Wedge, che il PDF lo apre comunque per
 * rasterizzarlo. L'app del telefono scriveva lo stesso formato fino alla beta
 * 7; ora l'esportazione è solo questa.
 *
 * Wedge non apre DWG e DXF: le foto messe lì escono sul PDF che ha con quella
 * tavola dei punti comuni (vedi `PuntiComuni`), già nelle coordinate del PDF.
 * Quelle che non ci arrivano si dicono, in `riepilogo()` e in `escluse`.
 */
class EsportazioneWedge
{
    /** Versione del formato di wedge.json; Wedge rifiuta quelle che non conosce. */
    public const VERSIONE = 1;

    public function __construct(private readonly PuntiComuni $puntiComuni) {}

    /**
     * Quali foto escono, su quale PDF e dove; e quali no, con il motivo.
     *
     * Una foto in Wedge sta su una planimetria sola: su quella dov'è stata
     * messa, se è fra i PDF scelti, altrimenti sul primo che la può ricevere.
     *
     * @param  list<int>|null  $scelte  i PDF da usare; null vuol dire tutti
     * @return array{pdf: Collection<int, Disegno>, incluse: Collection, escluse: Collection}
     */
    private function piano(Cantiere $cantiere, ?array $scelte): array
    {
        $pdf = Disegno::where('cantiere_id', $cantiere->id)
            ->where('temporaneo', false)
            ->where('formato', Disegno::FORMATO_PDF)
            ->orderBy('id')
            ->get()
            ->keyBy('id');
        $usati = $scelte === null ? $pdf : $pdf->only($scelte);
        $passaggi = $usati->map(fn (Disegno $d) => $this->puntiComuni->verso($d));

        $punti = PuntoFoto::where('cantiere_id', $cantiere->id)
            ->whereHas('disegno', fn ($q) => $q->where('temporaneo', false))
            ->with(['disegno', 'allegati'])
            ->orderBy('disegno_id')
            ->orderBy('id')
            ->get();

        $incluse = collect();
        $escluse = collect();

        foreach ($punti as $punto) {
            $foto = $punto->allegati->filter(fn (Allegato $a) => $a->isImmagine())->values();

            if ($foto->isEmpty()) {
                continue;
            }

            if ($punto->da_posizionare) {
                $escluse->push(['punto' => $punto, 'foto' => $foto, 'motivo' => 'ancora da posizionare']);

                continue;
            }

            $su = $usati->get($punto->disegno_id);
            $posto = $su ? ['x' => $punto->x, 'y' => $punto->y, 'direzione' => $punto->direzione] : null;

            if (! $posto) {
                foreach ($passaggi as $id => $versoQuesto) {
                    $posto = $this->puntiComuni->posto($punto, $versoQuesto);

                    // Sopra lo zero si è fuori dal foglio: la prima pagina, la
                    // sola che Wedge mostra, sta sotto.
                    if ($posto && $posto['y'] <= 0) {
                        $su = $usati->get($id);

                        break;
                    }

                    $posto = null;
                }
            }

            if ($posto) {
                $incluse->push(['punto' => $punto, 'foto' => $foto, 'su' => $su, 'posto' => $posto]);
            } else {
                $escluse->push(['punto' => $punto, 'foto' => $foto, 'motivo' => $punto->coordinate_locali
                    ? 'messe prima del 29 dicembre 2026: apri la tavola e correggile da «Punti comuni»'
                    : 'su una tavola senza punti comuni con i PDF scelti, o fuori dal riquadro del piano']);
            }
        }

        return ['pdf' => $pdf, 'incluse' => $incluse, 'escluse' => $escluse];
    }

    /**
     * Quello che finirebbe nell'archivio, da far vedere prima di scaricarlo.
     *
     * @param  list<int>|null  $scelte
     * @return array<string, mixed>
     */
    public function riepilogo(Cantiere $cantiere, ?array $scelte = null): array
    {
        ['pdf' => $pdf, 'incluse' => $incluse, 'escluse' => $escluse] = $this->piano($cantiere, $scelte);
        $conta = fn (Collection $voci) => $voci->sum(fn (array $v) => $v['foto']->count());

        return [
            'foto' => $conta($incluse),
            'tavole' => $pdf->map(fn (Disegno $d) => [
                'id' => $d->id,
                'nome' => $d->nome,
                'foto' => $conta($incluse->filter(fn (array $v) => $v['su']->id === $d->id)),
            ])->values()->all(),
            'escluse' => $escluse->groupBy('motivo')->map(fn (Collection $voci, string $motivo) => [
                'motivo' => $motivo,
                'foto' => $conta($voci),
                'tavole' => $voci->map(fn (array $v) => $v['punto']->disegno->nome)->unique()->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Costruisce l'archivio e ne restituisce il percorso. **Chi lo riceve deve
     * cancellarlo**: il controller lo fa con `deleteFileAfterSend()`.
     *
     * @param  list<int>|null  $scelte  i PDF da usare; null vuol dire tutti
     */
    public function crea(Cantiere $cantiere, ?array $scelte = null): string
    {
        $disco = Storage::disk('public');

        ['incluse' => $incluse, 'escluse' => $escluse] = $this->piano($cantiere, $scelte);

        $percorso = tempnam(sys_get_temp_dir(), 'wedge-').'.zip';
        $zip = new ZipArchive();
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Non riesco a creare l'archivio in {$percorso}.");
        }

        $planimetrie = [];
        $foto = [];
        $usati = [];

        foreach ($incluse->groupBy(fn (array $v) => $v['su']->id) as $delDisegno) {
            /** @var Disegno $disegno */
            $disegno = $delDisegno->first()['su'];

            if (! $disco->exists($disegno->file_path)) {
                continue;
            }

            $filePianta = $this->libero($usati, 'plans', $this->pulisci($disegno->nome_file ?: "{$disegno->nome}.pdf"));
            $zip->addFile($disco->path($disegno->file_path), "plans/{$filePianta}");
            $planimetrie[] = ['id' => $disegno->id, 'nome' => $disegno->nome, 'file' => $filePianta, 'pagina' => 1];

            $cartella = $this->pulisci($disegno->nome);

            foreach ($delDisegno as ['punto' => $punto, 'foto' => $delPunto, 'posto' => $posto]) {
                /** @var Allegato $allegato */
                foreach ($delPunto as $allegato) {
                    if (! $disco->exists($allegato->path)) {
                        continue;
                    }

                    $nome = $this->libero($usati, "photos/{$cartella}", $this->pulisci($allegato->nome ?: basename($allegato->path)));
                    $zip->addFile($disco->path($allegato->path), "photos/{$cartella}/{$nome}");

                    $foto[] = [
                        'file' => "{$cartella}/{$nome}",
                        'planimetria' => $filePianta,
                        // Convenzione Wedge: gradi orari da +X (Y in giù).
                        'angolo' => $posto['direzione'] === null ? 0 : -$posto['direzione'],
                        'apertura' => $punto->apertura ?? 60,
                        'scattata_il' => $allegato->scattata_il?->toIso8601String(),
                        'cantiereboard' => [
                            ...$posto,
                            'punto_id' => $punto->id,
                            'foto_id' => $allegato->id,
                            // La tavola dov'è stata messa, se non è questa.
                            'tavola' => $punto->disegno->nome,
                        ],
                    ];
                }
            }
        }

        $zip->addFromString('photos/wedge.json', json_encode([
            'formato' => 'wedge-posizioni',
            'versione' => self::VERSIONE,
            'generato_da' => 'CantiereBoard',
            'generato_il' => now()->toIso8601String(),
            'coordinate' => 'cantiereboard-pdf',
            'cantiere' => ['id' => $cantiere->id, 'nome' => $cantiere->nome],
            'planimetrie' => $planimetrie,
            'foto' => $foto,
            // Per chi si chiede dove siano finite: Wedge non le legge.
            'escluse' => $escluse->flatMap(fn (array $v) => $v['foto']->map(fn (Allegato $a) => [
                'nome' => $a->nome, 'tavola' => $v['punto']->disegno->nome, 'motivo' => $v['motivo'],
            ]))->values()->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // Un archivio vuoto si chiude male: c'è sempre almeno wedge.json.
        $zip->close();

        return $percorso;
    }

    public function nomeFile(Cantiere $cantiere): string
    {
        return 'wedge-'.Str::slug($cantiere->nome ?: "cantiere-{$cantiere->id}").'.zip';
    }

    /** Un nome di file valido su Linux, Windows e macOS, senza percorsi dentro. */
    private function pulisci(string $nome): string
    {
        $nome = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]/u', '-', $nome) ?? 'file';
        $nome = trim(preg_replace('/\s+/u', ' ', $nome) ?? '', ' .');

        return $nome !== '' ? Str::limit($nome, 120, '') : 'file';
    }

    /**
     * Il nome se è libero nella cartella, altrimenti con «_2», «_3»… prima
     * dell'estensione: due foto con lo stesso nome non si sovrascrivono.
     *
     * @param  array<string, true>  $usati
     */
    private function libero(array &$usati, string $cartella, string $nome): string
    {
        $radice = pathinfo($nome, PATHINFO_FILENAME);
        $estensione = pathinfo($nome, PATHINFO_EXTENSION);
        $candidato = $nome;

        for ($i = 2; isset($usati[mb_strtolower("{$cartella}/{$candidato}")]); $i++) {
            $candidato = $radice."_{$i}".($estensione !== '' ? ".{$estensione}" : '');
        }

        $usati[mb_strtolower("{$cartella}/{$candidato}")] = true;

        return $candidato;
    }
}

<?php

namespace App\Services;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\PuntoFoto;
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
 * rasterizzarlo. Lo stesso formato lo scrive l'app del telefono, che in più
 * aggiunge le coordinate normalizzate `u`, `v`.
 *
 * Solo le tavole PDF: Wedge non apre DWG e DXF.
 */
class EsportazioneWedge
{
    /** Versione del formato di wedge.json; Wedge rifiuta quelle che non conosce. */
    public const VERSIONE = 1;

    /**
     * Costruisce l'archivio e ne restituisce il percorso. **Chi lo riceve deve
     * cancellarlo**: il controller lo fa con `deleteFileAfterSend()`.
     */
    public function crea(Cantiere $cantiere): string
    {
        $disco = Storage::disk('public');

        $punti = PuntoFoto::where('cantiere_id', $cantiere->id)
            ->where('da_posizionare', false)
            ->whereHas('disegno', fn ($q) => $q->where('temporaneo', false)->where('formato', 'pdf'))
            ->with(['disegno', 'allegati'])
            ->orderBy('disegno_id')
            ->orderBy('id')
            ->get();

        $percorso = tempnam(sys_get_temp_dir(), 'wedge-').'.zip';
        $zip = new ZipArchive();
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Non riesco a creare l'archivio in {$percorso}.");
        }

        $planimetrie = [];
        $foto = [];
        $usati = [];

        foreach ($punti->groupBy('disegno_id') as $delDisegno) {
            /** @var Disegno $disegno */
            $disegno = $delDisegno->first()->disegno;

            if (! $disco->exists($disegno->file_path)) {
                continue;
            }

            $filePianta = $this->libero($usati, 'plans', $this->pulisci($disegno->nome_file ?: "{$disegno->nome}.pdf"));
            $zip->addFile($disco->path($disegno->file_path), "plans/{$filePianta}");
            $planimetrie[] = ['id' => $disegno->id, 'nome' => $disegno->nome, 'file' => $filePianta, 'pagina' => 1];

            $cartella = $this->pulisci($disegno->nome);

            foreach ($delDisegno as $punto) {
                /** @var Allegato $allegato */
                foreach ($punto->allegati->filter(fn (Allegato $a) => $a->isImmagine()) as $allegato) {
                    if (! $disco->exists($allegato->path)) {
                        continue;
                    }

                    $nome = $this->libero($usati, "photos/{$cartella}", $this->pulisci($allegato->nome ?: basename($allegato->path)));
                    $zip->addFile($disco->path($allegato->path), "photos/{$cartella}/{$nome}");

                    $foto[] = [
                        'file' => "{$cartella}/{$nome}",
                        'planimetria' => $filePianta,
                        // Convenzione Wedge: gradi orari da +X (Y in giù).
                        'angolo' => $punto->direzione === null ? 0 : -$punto->direzione,
                        'apertura' => $punto->apertura ?? 60,
                        'scattata_il' => $allegato->scattata_il?->toIso8601String(),
                        'cantiereboard' => [
                            'x' => $punto->x,
                            'y' => $punto->y,
                            'direzione' => $punto->direzione,
                            'punto_id' => $punto->id,
                            'foto_id' => $allegato->id,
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

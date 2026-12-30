<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Services\EsportazioneWedge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Le foto posizionate del cantiere, con le tavole e wedge.json, in uno ZIP da
 * scompattare nella cartella del progetto Wedge. Vedi `EsportazioneWedge`.
 */
class EsportazioneWedgeController extends Controller
{
    public function __construct(private readonly EsportazioneWedge $esportazione) {}

    public function __invoke(Request $request, Cantiere $cantiere): BinaryFileResponse
    {
        $scelte = $this->scelte($request, $cantiere);

        return response()
            ->download($this->esportazione->crea($cantiere, $scelte), $this->esportazione->nomeFile($cantiere))
            ->deleteFileAfterSend();
    }

    /** Quante foto usciranno, su quali PDF, e quali no: prima di scaricare. */
    public function riepilogo(Request $request, Cantiere $cantiere): JsonResponse
    {
        return response()->json($this->esportazione->riepilogo($cantiere, $this->scelte($request, $cantiere)));
    }

    /**
     * I PDF chiesti con `tavole[]`; null, tutti. Quelli di un altro cantiere
     * non contano: l'esportazione guarda solo fra le tavole di questo.
     *
     * @return list<int>|null
     */
    private function scelte(Request $request, Cantiere $cantiere): ?array
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('fotografie') && $cantiere->usaModulo('disegni'), 403, 'Il cantiere non usa le fotografie sulle tavole.');

        $dati = $request->validate(['tavole' => ['sometimes', 'array'], 'tavole.*' => ['integer']]);

        return isset($dati['tavole']) ? array_map('intval', $dati['tavole']) : null;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Services\EsportazioneWedge;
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
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('fotografie'), 403, 'Il cantiere non usa le fotografie.');

        return response()
            ->download($this->esportazione->crea($cantiere), $this->esportazione->nomeFile($cantiere))
            ->deleteFileAfterSend();
    }
}

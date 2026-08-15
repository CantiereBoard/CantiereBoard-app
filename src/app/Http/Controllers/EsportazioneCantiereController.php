<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Services\EsportazioneCantiere;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Scarica un cantiere intero come archivio ZIP.
 *
 * Lo può fare **chiunque veda il cantiere**, non solo il proprietario: dentro
 * c'è esattamente ciò che quella persona già legge nella scheda, in una forma
 * che si porta via. Negarlo non proteggerebbe niente — basterebbe scaricare i
 * documenti uno per uno — e renderebbe più scomodo l'unico modo onesto di
 * consegnare il fascicolo a un committente.
 *
 * Quello che cambia con i permessi è il **contenuto**: documenti e verbali
 * entrano solo se chi esporta ha il modulo sicurezza, la pianificazione solo
 * se ha il gantt. L'esportazione non deve diventare la porta di servizio per
 * leggere i dati di un modulo che non si ha.
 */
class EsportazioneCantiereController extends Controller
{
    public function __construct(private readonly EsportazioneCantiere $esportazione) {}

    public function __invoke(Request $request, Cantiere $cantiere): BinaryFileResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');

        // L'archivio si costruisce su disco e non in memoria: un cantiere con
        // qualche decina di documenti pesanti metterebbe in ginocchio il
        // limite di memoria di PHP, e quello è proprio il cantiere che uno
        // vuole archiviare.
        $percorso = $this->esportazione->crea($cantiere, $request->user());

        return response()
            ->download($percorso, $this->esportazione->nomeFile($cantiere))
            ->deleteFileAfterSend();
    }
}

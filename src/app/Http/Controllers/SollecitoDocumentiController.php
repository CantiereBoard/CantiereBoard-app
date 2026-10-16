<?php

namespace App\Http\Controllers;

use App\Mail\SollecitoDocumenti;
use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use App\Services\DocumentChecklistService;
use App\Services\TestoMailDocumenti;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * La mail che chiede a un'impresa o a un artigiano i documenti scaduti o in
 * scadenza su un cantiere, dalla sua sezione nella scheda sicurezza.
 *
 * In due passi, e il primo non manda niente: l'anteprima compone il testo
 * dello studio con i dati veri, chi la manda la rilegge e la ritocca, e solo
 * il secondo passo spedisce — quello che ha davanti, non un testo ricomposto
 * di nascosto.
 */
class SollecitoDocumentiController extends Controller
{
    public function anteprima(
        Request $request,
        Cantiere $cantiere,
        string $tipo,
        int $id,
        DocumentChecklistService $checklist,
        TestoMailDocumenti $testi,
    ): JsonResponse {
        [$entita, $documenti] = $this->risolvi($request, $cantiere, $tipo, $id, $checklist);

        return response()->json([
            'impresa' => $entita->etichetta(),
            'indirizzi' => $entita->indirizzi(),
            'documenti' => $documenti,
            'oggetto' => TestoMailDocumenti::oggetto($cantiere),
            'corpo' => $testi->componi($cantiere, $entita->etichetta(), $documenti, $request->user()),
        ]);
    }

    public function invia(
        Request $request,
        Cantiere $cantiere,
        string $tipo,
        int $id,
        DocumentChecklistService $checklist,
    ): JsonResponse {
        $this->risolvi($request, $cantiere, $tipo, $id, $checklist);

        $dati = $request->validate([
            // Gli indirizzi dell'anagrafica e quelli aggiunti a mano: chi manda
            // può voler mettere anche il consulente che tiene i documenti.
            'destinatari' => ['required', 'array', 'min:1', 'max:20'],
            'destinatari.*' => ['required', 'email', 'max:255'],
            'oggetto' => ['required', 'string', 'max:200'],
            'corpo' => ['required', 'string', 'max:10000'],
        ], [
            'destinatari.required' => 'Scegli almeno un indirizzo a cui mandarla.',
            'destinatari.min' => 'Scegli almeno un indirizzo a cui mandarla.',
            'destinatari.*.email' => 'Uno degli indirizzi non è valido.',
        ]);

        $destinatari = array_values(array_unique(array_map(
            fn (string $mail) => mb_strtolower(trim($mail)),
            $dati['destinatari'],
        )));

        // Un messaggio solo con tutti nel campo «a», come per i verbali: chi lo
        // riceve vede a chi altri è andato, e in un'impresa non lo si inoltra
        // tre volte all'ufficio che lo ha già.
        Mail::to($destinatari)->send(new SollecitoDocumenti(
            $cantiere->loadMissing('organization'),
            trim($dati['oggetto']),
            trim($dati['corpo']),
            $request->user(),
        ));

        return response()->json([
            'message' => count($destinatari) === 1
                ? "Mail inviata a {$destinatari[0]}."
                : 'Mail inviata a '.count($destinatari).' indirizzi.',
        ]);
    }

    /**
     * L'impresa o l'artigiano e i suoi documenti da rinnovare su questo
     * cantiere.
     *
     * Si parte dalla checklist e non dall'anagrafica: chi non è associato al
     * cantiere non ha documenti da sollecitare **qui**, e chi è spento non ne
     * ha più — le sue scadenze hanno smesso di contare, ed è il punto dello
     * spegnerlo.
     *
     * @return array{0: Impresa|Artigiano, 1: array<string, list<array<string, ?string>>>}
     */
    private function risolvi(Request $request, Cantiere $cantiere, string $tipo, int $id, DocumentChecklistService $checklist): array
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('sicurezza'), 403, 'Questo modulo non è in uso su questo cantiere.');

        $sezione = collect($checklist->perCantiere($cantiere)['sezioni'])
            ->first(fn (array $s) => $s['tipo'] === $tipo && (int) $s['entita']['id'] === $id);

        abort_if($sezione === null, 404, 'Non è associato a questo cantiere.');
        abort_if($sezione['attivo'] === false, 422, 'Non è attivo in cantiere: le sue scadenze non contano più.');

        $documenti = TestoMailDocumenti::daSezione($sezione);

        abort_if(
            $documenti['scaduti'] === [] && $documenti['in_scadenza'] === [],
            422,
            'Non ha documenti scaduti o in scadenza su questo cantiere.'
        );

        $entita = ($tipo === 'impresa' ? Impresa::query() : Artigiano::query())
            ->with('indirizziEmail')
            ->findOrFail($id);

        return [$entita, $documenti];
    }
}

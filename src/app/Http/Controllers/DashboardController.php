<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Document;
use App\Services\DocumentChecklistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request, DocumentChecklistService $service): JsonResponse
    {
        // Solo i cantieri che usano davvero la sicurezza, e che non sono in
        // archivio: la dashboard è il riepilogo di ciò che c'è da seguire, e
        // un cantiere senza quel modulo non ha documenti da tenere in regola.
        // `moduli` nullo vale «tutti», quindi entra.
        $cantieri = Cantiere::visibiliA($request->user())
            ->attivi()
            // Il filtro del superadmin lo applica il server e non il browser,
            // come nel registro attività e a differenza degli elenchi: i
            // totali in cima li somma questo metodo, e tagliare le righe nel
            // browser lascerebbe i numeri grandi a contare anche gli studi
            // che non si stanno guardando. Per tutti gli altri non fa niente:
            // lo scope globale li ha già confinati al proprio studio.
            ->when(
                $request->integer('organizzazione'),
                fn ($q, $id) => $q->where('organization_id', $id)
            )
            ->where(fn ($q) => $q
                ->whereNull('moduli')
                ->orWhereJsonContains('moduli', 'sicurezza'))
            // Le due figure della sicurezza: servono a dire, per ogni cantiere,
            // se quei documenti sono da sistemare a chi guarda o a qualcun altro.
            ->with(['csp:id,user_id', 'cse:id,user_id', 'organization:id,nome'])
            ->orderBy('nome')
            ->get();

        $riepiloghi = [];
        $notifiche = [];

        foreach ($cantieri as $cantiere) {
            $checklist = $service->perCantiere($cantiere);

            // Chi guarda è il CSP o il CSE di questo cantiere? La pagina li
            // divide in due: su un cantiere che non coordina i documenti li
            // tiene in regola un altro, e leggere venti righe rosse senza sapere
            // se riguardano te è il modo di smettere di leggerle.
            $coordinato = $cantiere->coordinatoDa($request->user());

            $riepiloghi[] = [
                'id' => $cantiere->id,
                'nome' => $cantiere->nome,
                'stato' => $cantiere->stato,
                'coordinato' => $coordinato,
                'organizzazione' => $cantiere->organizzazioneInElenco(),
                'riepilogo' => $checklist['riepilogo'],
            ];

            // Una notifica per ogni casella che chiede qualcosa: manca, è
            // scaduta, o sta per scadere. Il `tipo` è lo stato stesso — sono le
            // parole di `Document::STATO_*`, le stesse che disegnano il puntino
            // in ogni altra schermata — invece di un vocabolario di questa
            // pagina che poi va tradotto (e che si era già scollato: qui
            // «scaduto» si disegnava arancione, nel cantiere rosso).
            $daSegnalare = [Document::STATO_MANCANTE, Document::STATO_SCADUTO, Document::STATO_IN_SCADENZA];

            foreach ($checklist['sezioni'] as $sezione) {
                // Chi è spento su questo cantiere non segnala niente, come nel
                // riepilogo e nella dashboard personale: una pagina che
                // continuasse a elencarlo sarebbe il posto dove la spunta non
                // ha funzionato.
                if (($sezione['attivo'] ?? true) === false) {
                    continue;
                }

                foreach ($sezione['documenti'] as $casella) {
                    if (! in_array($casella['stato'], $daSegnalare, true)) {
                        continue;
                    }

                    $notifiche[] = [
                        'tipo' => $casella['stato'],
                        'cantiere_id' => $cantiere->id,
                        'cantiere' => $cantiere->nome,
                        'coordinato' => $coordinato,
                        'entita' => $sezione['entita']['label'],
                        'entita_tipo' => $sezione['tipo'],
                        // Con l'id il nome diventa apribile: da qui si vede di
                        // chi e' il documento e si trova subito chi chiamare
                        // per averlo. Sul cantiere resta null: la scheda che
                        // apre questo nome e' quella di un'anagrafica.
                        'entita_id' => $sezione['tipo'] === 'cantiere' ? null : ($sezione['entita']['id'] ?? null),
                        'documento' => $casella['document_type']['nome'],
                        'data_scadenza' => $casella['documento']['data_scadenza'] ?? null,
                    ];
                }
            }
        }

        $tutte = collect($notifiche);
        $tue = $tutte->where('coordinato', true);

        // Ogni totale con dentro la parte che tocca a chi guarda: il numero
        // grande dice quanto c'è da fare in studio, quello piccolo quanto ne
        // risponde lui.
        $conta = fn (string $stato) => [
            'tutti' => $tutte->where('tipo', $stato)->count(),
            'coordinati' => $tue->where('tipo', $stato)->count(),
        ];

        return response()->json([
            'totali' => [
                'cantieri' => $cantieri->count(),
                'cantieri_coordinati' => collect($riepiloghi)->where('coordinato', true)->count(),
                'scaduti' => $conta(Document::STATO_SCADUTO),
                'in_scadenza' => $conta(Document::STATO_IN_SCADENZA),
                'mancanti' => $conta(Document::STATO_MANCANTE),
            ],
            'cantieri' => $riepiloghi,
            'notifiche' => $notifiche,
        ]);
    }
}

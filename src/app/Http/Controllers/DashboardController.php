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
        $cantieri = Cantiere::visibiliA($request->user())->orderBy('nome')->get();

        $riepiloghi = [];
        $notifiche = [];

        foreach ($cantieri as $cantiere) {
            $checklist = $service->perCantiere($cantiere);

            $riepiloghi[] = [
                'id' => $cantiere->id,
                'nome' => $cantiere->nome,
                'stato' => $cantiere->stato,
                'riepilogo' => $checklist['riepilogo'],
            ];

            // Costruisce le notifiche per documenti scaduti o mancanti obbligatori.
            foreach ($checklist['sezioni'] as $sezione) {
                foreach ($sezione['documenti'] as $casella) {
                    if ($casella['stato'] === Document::STATO_ARANCIONE) {
                        $notifiche[] = [
                            'tipo' => 'scaduto',
                            'cantiere_id' => $cantiere->id,
                            'cantiere' => $cantiere->nome,
                            'entita' => $sezione['entita']['label'],
                            'entita_tipo' => $sezione['tipo'],
                            'documento' => $casella['document_type']['nome'],
                            'data_scadenza' => $casella['documento']['data_scadenza'] ?? null,
                        ];
                    } elseif ($casella['stato'] === Document::STATO_ROSSO) {
                        $notifiche[] = [
                            'tipo' => 'mancante',
                            'cantiere_id' => $cantiere->id,
                            'cantiere' => $cantiere->nome,
                            'entita' => $sezione['entita']['label'],
                            'entita_tipo' => $sezione['tipo'],
                            'documento' => $casella['document_type']['nome'],
                            'data_scadenza' => null,
                        ];
                    }
                }
            }
        }

        return response()->json([
            'totali' => [
                'cantieri' => $cantieri->count(),
                'scaduti' => collect($notifiche)->where('tipo', 'scaduto')->count(),
                'mancanti' => collect($notifiche)->where('tipo', 'mancante')->count(),
            ],
            'cantieri' => $riepiloghi,
            'notifiche' => $notifiche,
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Document;
use App\Services\DocumentChecklistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PubCantiereController extends Controller
{
    public function show(string $token, DocumentChecklistService $service): JsonResponse
    {
        $cantiere = Cantiere::where('token_pubblico', $token)->firstOrFail();

        $payload = $this->soloDocumentiDisponibili($service->perCantiere($cantiere));

        // Verbali pubblici: solo quelli inviati, ordinati per data (più recenti
        // prima), con titolo, contenuto, tag e presenze.
        $payload['verbali'] = $cantiere->verbali()
            ->where('stato', 'inviato')
            ->with(['impresePresenti:id,ragione_sociale', 'artigianiPresenti:id,nome,cognome'])
            ->orderByDesc('data_verbale')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($v) => [
                'id' => $v->id,
                'titolo' => $v->titolo,
                'data_verbale' => $v->data_verbale->format('Y-m-d'),
                'contenuto' => $v->contenuto,
                'tags' => $v->tags ?? [],
                'imprese_presenti' => $v->impresePresenti->pluck('ragione_sociale'),
                'artigiani_presenti' => $v->artigianiPresenti->map(fn ($a) => trim("{$a->cognome} {$a->nome}")),
            ]);

        return response()->json($payload);
    }

    /**
     * Rimuove dalla checklist ogni traccia dei documenti mancanti: la pagina
     * pubblica mostra solo i documenti effettivamente caricati. Non viene
     * esposto né l'elenco dei tipi mancanti né alcun conteggio.
     */
    protected function soloDocumentiDisponibili(array $checklist): array
    {
        foreach ($checklist['sezioni'] as &$sezione) {
            // Tiene solo le caselle con un documento caricato; scarta i tipi vuoti.
            $sezione['documenti'] = array_values(array_filter(
                $sezione['documenti'],
                fn ($casella) => $casella['documento'] !== null
            ));
        }
        unset($sezione);

        // Il riepilogo conteggia anche i mancanti: non deve uscire dal backend.
        unset($checklist['riepilogo']);

        return $checklist;
    }

    public function downloadDocumento(string $token, Document $document): StreamedResponse
    {
        $cantiere = Cantiere::where('token_pubblico', $token)->firstOrFail();

        // Il documento deve appartenere al cantiere (direttamente o per contesto).
        $appartiene = $document->cantiere_id === $cantiere->id
            || ($document->documentable_type === 'cantiere' && $document->documentable_id === $cantiere->id);

        abort_unless($appartiene, 403, 'Documento non accessibile.');
        abort_unless(Storage::disk('public')->exists($document->file_path), 404);

        return Storage::disk('public')->download($document->file_path, $document->nome_file);
    }
}

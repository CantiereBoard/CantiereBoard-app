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
        return response()->json($service->perCantiere($cantiere));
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

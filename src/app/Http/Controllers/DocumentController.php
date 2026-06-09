<?php

namespace App\Http\Controllers;

use App\Models\Document;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'document_type_id' => ['required', 'exists:document_types,id'],
            'documentable_type' => ['required', 'in:cantiere,impresa,artigiano'],
            'documentable_id' => ['required', 'integer'],
            'cantiere_id' => ['nullable', 'exists:cantieri,id'],
            'data_scadenza' => ['nullable', 'date'],
            'note' => ['nullable', 'string'],
            'file' => ['required', 'file', 'max:51200'], // 50 MB
        ]);

        // Verifica che l'entita' a cui si allega il documento esista davvero.
        $modelClass = Relation::getMorphedModel($data['documentable_type']);
        $entita = $modelClass::findOrFail($data['documentable_id']);

        // Per i documenti del cantiere il contesto coincide con il cantiere stesso.
        $cantiereId = $data['documentable_type'] === 'cantiere'
            ? $entita->id
            : ($data['cantiere_id'] ?? null);

        $file = $request->file('file');
        $path = $file->store('documenti', 'public');

        $document = Document::create([
            'document_type_id' => $data['document_type_id'],
            'documentable_type' => $data['documentable_type'],
            'documentable_id' => $data['documentable_id'],
            'cantiere_id' => $cantiereId,
            'file_path' => $path,
            'nome_file' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'dimensione' => $file->getSize(),
            'data_scadenza' => $data['data_scadenza'] ?? null,
            'note' => $data['note'] ?? null,
        ]);

        return response()->json($document->load('documentType'), 201);
    }

    public function download(Document $document): StreamedResponse
    {
        abort_unless(Storage::disk('public')->exists($document->file_path), 404);

        return Storage::disk('public')->download($document->file_path, $document->nome_file);
    }

    public function destroy(Document $document): JsonResponse
    {
        if ($document->file_path) {
            Storage::disk('public')->delete($document->file_path);
        }

        $document->delete();

        return response()->json(null, 204);
    }
}

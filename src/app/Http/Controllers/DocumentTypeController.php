<?php

namespace App\Http\Controllers;

use App\Models\DocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DocumentType::query()->orderBy('ordine')->orderBy('id');

        if ($scope = $request->query('scope')) {
            $query->where('scope', $scope);
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);
        // I tipi creati da interfaccia vanno in coda all'ordinamento.
        $data['ordine'] = (int) DocumentType::max('ordine') + 1;

        $type = DocumentType::create($data);

        return response()->json($type, 201);
    }

    public function show(DocumentType $documentType): JsonResponse
    {
        return response()->json($documentType);
    }

    public function update(Request $request, DocumentType $documentType): JsonResponse
    {
        $documentType->update($this->validateData($request, $documentType->id));

        return response()->json($documentType);
    }

    public function destroy(DocumentType $documentType): JsonResponse
    {
        $documentType->delete();

        return response()->json(null, 204);
    }

    protected function validateData(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'scope' => ['required', 'in:cantiere,impresa,artigiano'],
            'obbligatorio' => ['required', 'boolean'],
            'richiede_scadenza' => ['required', 'boolean'],
            'descrizione' => ['nullable', 'string'],
        ]);
    }
}

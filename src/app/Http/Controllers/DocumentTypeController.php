<?php

namespace App\Http\Controllers;

use App\Models\DocumentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DocumentTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Ordine per organizzazione e poi per il proprio: per chi sta dentro un
        // solo studio è l'ordine di prima, per il superadmin — che li vede
        // tutti — tiene insieme i tipi di uno stesso studio invece di
        // alternarli. Con più studi i nomi si ripetono (il DURC ce l'hanno
        // tutti), ed è la pagina dove la mancanza si notava di più.
        $query = DocumentType::query()
            ->with('organization:id,nome')
            ->orderBy('organization_id')
            ->orderBy('ordine')
            ->orderBy('id');

        if ($scope = $request->query('scope')) {
            $query->where('scope', $scope);
        }

        return response()->json($query->get()->map(fn (DocumentType $t) => $t->toArray() + [
            'organizzazione' => $t->organizzazioneInElenco(),
        ]));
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
        // La foreign key cancella a cascata le righe dei documenti, ma i file
        // restano sul disco senza più nessuno che li citi: si tolgono prima,
        // finché si sa ancora quali sono.
        $percorsi = $documentType->documenti()->whereNotNull('file_path')->pluck('file_path')->all();
        if ($percorsi) {
            Storage::disk('public')->delete($percorsi);
        }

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

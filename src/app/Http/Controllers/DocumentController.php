<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\AlleggerimentoFoto;
use App\Services\SpazioOccupato;
use App\Services\TestoDocumento;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function store(Request $request, TestoDocumento $testo): JsonResponse
    {
        $data = $request->validate([
            // Allegato "tipizzato" (checklist) oppure "libero": almeno uno tra tipo e titolo.
            'document_type_id' => ['nullable', 'exists:document_types,id'],
            'titolo' => ['nullable', 'required_without:document_type_id', 'string', 'max:255'],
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

        // L'utente deve poter accedere all'entita' oppure al cantiere di contesto.
        $user = $request->user();
        $cantiereVisibile = $cantiereId
            ? (bool) Cantiere::find($cantiereId)?->isVisibleTo($user)
            : false;
        abort_unless($entita->isVisibleTo($user) || $cantiereVisibile, 403, 'Operazione non consentita.');
        $this->assicuraSicurezza($cantiereId, $user);

        // Il tipo deve essere dello stesso studio dell'entità. La regola
        // `exists` guarda la tabella intera: senza questo controllo un
        // documento potrebbe appoggiarsi al tipo di un altro studio, e sparire
        // a cascata quando quello studio elimina il suo tipo.
        if (! empty($data['document_type_id'])) {
            abort_unless(
                DocumentType::withoutGlobalScopes()
                    ->whereKey($data['document_type_id'])
                    ->where('organization_id', $entita->organization_id)
                    ->exists(),
                422,
                'Tipo di documento non valido.'
            );
        }

        // Una scansione fotografata è una foto come le altre: si riduce se è
        // troppo grande. Poi, solo se c'è posto.
        $file = app(AlleggerimentoFoto::class)->alleggerisci($request->file('file'));
        app(SpazioOccupato::class)->assicuraPosto($user, $file, $entita->organization_id);

        $path = $file->store('documenti', 'public');

        $document = Document::create([
            'document_type_id' => $data['document_type_id'] ?? null,
            // Il titolo si usa solo per gli allegati liberi (senza tipo).
            'titolo' => empty($data['document_type_id']) ? ($data['titolo'] ?? null) : null,
            'documentable_type' => $data['documentable_type'],
            'documentable_id' => $data['documentable_id'],
            'cantiere_id' => $cantiereId,
            'user_id' => $user->id,
            'file_path' => $path,
            'nome_file' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'dimensione' => $file->getSize(),
            'data_scadenza' => $data['data_scadenza'] ?? null,
            'note' => $data['note'] ?? null,
        ]);

        // Subito, e non in coda: un PDF normale si legge in meno di un
        // secondo, e così è già cercabile nella pagina pubblica quando chi
        // l'ha caricato va a controllare. Quello che non si legge adesso lo
        // riprende `documenti:estrai-testo`.
        $testo->estrai($document);

        return response()->json($document->load('documentType'), 201);
    }

    public function update(Request $request, Document $document): JsonResponse
    {
        $this->ensureAccess($document, $request->user());
        $this->assicuraSicurezza($document->cantiere_id, $request->user());

        $data = $request->validate([
            'data_scadenza' => ['nullable', 'date'],
        ]);

        $document->update(['data_scadenza' => $data['data_scadenza'] ?? null]);

        return response()->json($document->fresh());
    }

    public function download(Request $request, Document $document): StreamedResponse
    {
        $this->ensureAccess($document, $request->user());

        abort_unless(Storage::disk('public')->exists($document->file_path), 404);

        return Storage::disk('public')->download($document->file_path, $document->nome_file);
    }

    public function destroy(Request $request, Document $document): JsonResponse
    {
        $this->ensureAccess($document, $request->user());
        $this->assicuraSicurezza($document->cantiere_id, $request->user());

        if ($document->file_path) {
            Storage::disk('public')->delete($document->file_path);
        }

        $document->delete();

        return response()->json(null, 204);
    }

    /**
     * Toccare i documenti di un cantiere è lavoro della sicurezza: serve la
     * capacità `sicurezza` su quel cantiere. Vale per i suoi documenti e per
     * quelli di imprese e artigiani caricati dalla sua checklist.
     *
     * Un documento senza cantiere — il DURC caricato dalla scheda dell'impresa —
     * è dell'anagrafica, che è di tutto lo studio, e resta com'era.
     */
    protected function assicuraSicurezza(?int $cantiereId, User $user): void
    {
        if ($cantiereId === null) {
            return;
        }

        $cantiere = Cantiere::find($cantiereId);

        abort_unless(
            $cantiere && $cantiere->puoModificare($user, Cantiere::SICUREZZA),
            403,
            'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.'
        );
    }

    /**
     * Un documento è accessibile se l'utente può vedere il cantiere di contesto
     * oppure l'entità (cantiere/impresa/artigiano) a cui è allegato.
     */
    protected function ensureAccess(Document $document, User $user): void
    {
        if ($document->cantiere_id && Cantiere::find($document->cantiere_id)?->isVisibleTo($user)) {
            return;
        }

        $entita = $document->documentable;
        abort_unless($entita && $entita->isVisibleTo($user), 403, 'Documento non accessibile.');
    }
}

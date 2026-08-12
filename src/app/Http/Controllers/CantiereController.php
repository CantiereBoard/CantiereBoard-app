<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use App\Models\User;
use App\Services\DocumentChecklistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CantiereController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Cantiere::visibiliA($request->user())
            ->withCount(['imprese', 'artigiani'])
            ->orderBy('nome');

        // Ricerca su ciò con cui un cantiere viene davvero nominato a voce:
        // il nome, il codice, il comune, il committente.
        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('nome', 'like', "%{$search}%")
                    ->orWhere('codice', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhere('indirizzo', 'like', "%{$search}%")
                    ->orWhere('committente', 'like', "%{$search}%");
            });
        }

        if ($stato = $request->query('stato')) {
            $query->where('stato', $stato);
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);

        $cantiere = Cantiere::create($data);
        // Il creatore è il proprietario, con tutte le capacità.
        $cantiere->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Cantiere::CAPABILITIES,
        ]);

        return response()->json($cantiere, 201);
    }

    public function show(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->load([
            'imprese' => fn ($q) => $q->orderBy('ragione_sociale'),
            'artigiani' => fn ($q) => $q->orderBy('cognome'),
            'utenti' => fn ($q) => $q->orderBy('name'),
        ]);

        // I permessi viaggiano con il cantiere: senza, l'interfaccia dovrebbe
        // ricalcolare da sé chi è proprietario e chi amministra, e le due
        // risposte finirebbero prima o poi per divergere.
        return response()->json($cantiere->toArray() + [
            'permessi' => [
                'eliminare' => $this->puoEliminare($cantiere, $request->user()),
                'proprietario' => $cantiere->isOwner($request->user()),
            ],
        ]);
    }

    public function update(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $this->validateData($request);

        $cantiere->update($data);

        return response()->json($cantiere);
    }

    /**
     * Elimina il cantiere.
     *
     * Non basta avervi accesso: serve esserne **proprietario**, oppure
     * amministrare l'organizzazione. Un cantiere condiviso in lettura o in
     * scrittura resta di chi l'ha creato, e con lui se ne andrebbero i verbali
     * e l'intera pianificazione anche per tutti gli altri.
     */
    public function destroy(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        abort_unless(
            $this->puoEliminare($cantiere, $request->user()),
            403,
            'Solo il proprietario del cantiere può eliminarlo.'
        );

        // Elimina solo i documenti PROPRI del cantiere (record + file fisico).
        // I documenti di imprese e artigiani vengono preservati: il vincolo
        // FK su documents.cantiere_id e' "null on delete", quindi perdono solo
        // il riferimento al cantiere ma restano legati all'impresa/artigiano.
        foreach ($cantiere->documenti as $documento) {
            if ($documento->file_path) {
                Storage::disk('public')->delete($documento->file_path);
            }
            $documento->delete();
        }

        $cantiere->delete();

        return response()->json(null, 204);
    }

    public function checklist(Request $request, Cantiere $cantiere, DocumentChecklistService $service): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        return response()->json($service->perCantiere($cantiere));
    }

    public function attachImpresa(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'impresa_id' => ['required', 'exists:imprese,id'],
            'ruolo' => ['nullable', 'in:affidataria,esecutrice,subappaltatrice,altro'],
            'descrizione' => ['nullable', 'string', 'max:50'],
        ]);

        $cantiere->imprese()->syncWithoutDetaching([
            $data['impresa_id'] => [
                'ruolo' => $data['ruolo'] ?? 'esecutrice',
                'descrizione' => $data['descrizione'] ?? null,
            ],
        ]);

        return response()->json(['message' => 'Impresa associata al cantiere.']);
    }

    public function updateImpresa(Request $request, Cantiere $cantiere, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'descrizione' => ['nullable', 'string', 'max:50'],
        ]);

        $cantiere->imprese()->updateExistingPivot($impresa->id, ['descrizione' => $data['descrizione'] ?? null]);

        return response()->json(['message' => 'Descrizione aggiornata.']);
    }

    public function detachImpresa(Request $request, Cantiere $cantiere, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->imprese()->detach($impresa->id);

        return response()->json(['message' => 'Impresa rimossa dal cantiere.']);
    }

    public function attachArtigiano(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'artigiano_id' => ['required', 'exists:artigiani,id'],
            'descrizione' => ['nullable', 'string', 'max:50'],
        ]);

        $cantiere->artigiani()->syncWithoutDetaching([
            $data['artigiano_id'] => ['descrizione' => $data['descrizione'] ?? null],
        ]);

        return response()->json(['message' => 'Artigiano associato al cantiere.']);
    }

    public function updateArtigiano(Request $request, Cantiere $cantiere, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $request->validate([
            'descrizione' => ['nullable', 'string', 'max:50'],
        ]);

        $cantiere->artigiani()->updateExistingPivot($artigiano->id, ['descrizione' => $data['descrizione'] ?? null]);

        return response()->json(['message' => 'Descrizione aggiornata.']);
    }

    public function detachArtigiano(Request $request, Cantiere $cantiere, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->artigiani()->detach($artigiano->id);

        return response()->json(['message' => 'Artigiano rimosso dal cantiere.']);
    }

    public function generaToken(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        // Token corto (10 caratteri) e univoco per il link pubblico.
        do {
            $token = Str::random(10);
        } while (Cantiere::where('token_pubblico', $token)->exists());

        $cantiere->update(['token_pubblico' => $token]);
        return response()->json(['token_pubblico' => $cantiere->token_pubblico]);
    }

    public function revocaToken(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);
        $cantiere->update(['token_pubblico' => null]);
        return response()->json(null, 204);
    }

    public function attachUtente(Request $request, Cantiere $cantiere): JsonResponse
    {
        return $this->attachUtenteTo($cantiere, $request);
    }

    public function updateUtente(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        return $this->updateUtenteOf($cantiere, $user, $request);
    }

    public function detachUtente(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($cantiere, $user, $request);
    }

    /**
     * Verifica che l'utente possa accedere al cantiere (admin o utente associato).
     */
    /**
     * Chi può eliminare: il proprietario, e chi amministra l'organizzazione —
     * quest'ultimo perché deve poter fare pulizia anche quando il proprietario
     * non c'è più.
     */
    protected function puoEliminare(Cantiere $cantiere, User $utente): bool
    {
        return $cantiere->isOwner($utente) || $utente->amministra();
    }

    protected function ensureVisible(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    protected function validateData(Request $request): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'codice' => ['nullable', 'string', 'max:255'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'committente' => ['nullable', 'string', 'max:255'],
            'committente_email' => ['nullable', 'email', 'max:255'],
            'direttore_lavori_nome' => ['nullable', 'string', 'max:255'],
            'direttore_lavori_email' => ['nullable', 'email', 'max:255'],
            'descrizione' => ['nullable', 'string'],
            'data_inizio' => ['nullable', 'date'],
            'data_fine_presunta' => ['nullable', 'date'],
            'stato' => ['nullable', 'in:progettazione,esecuzione,chiuso'],
        ]);
    }
}

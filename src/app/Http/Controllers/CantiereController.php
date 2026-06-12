<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use App\Models\User;
use App\Services\DocumentChecklistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CantiereController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cantieri = Cantiere::visibiliA($request->user())
            ->withCount(['imprese', 'artigiani'])
            ->orderBy('nome')
            ->get();

        return response()->json($cantieri);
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

        return response()->json($cantiere);
    }

    public function update(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $data = $this->validateData($request);

        $cantiere->update($data);

        return response()->json($cantiere);
    }

    public function destroy(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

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
        ]);

        $cantiere->imprese()->syncWithoutDetaching([
            $data['impresa_id'] => ['ruolo' => $data['ruolo'] ?? 'esecutrice'],
        ]);

        return response()->json(['message' => 'Impresa associata al cantiere.']);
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
        ]);

        $cantiere->artigiani()->syncWithoutDetaching([$data['artigiano_id']]);

        return response()->json(['message' => 'Artigiano associato al cantiere.']);
    }

    public function detachArtigiano(Request $request, Cantiere $cantiere, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        $cantiere->artigiani()->detach($artigiano->id);

        return response()->json(['message' => 'Artigiano rimosso dal cantiere.']);
    }

    /**
     * Condivide il cantiere con un altro utente, assegnandone le capabilities.
     * Può condividere chi possiede la capability "condividi" (owner o membro abilitato).
     */
    public function attachUtente(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);
        abort_unless($cantiere->userCan($request->user(), 'condividi'), 403, 'Non puoi condividere questo cantiere.');

        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', Cantiere::CAPABILITIES)],
        ]);

        if ($cantiere->isOwner(User::findOrFail($data['user_id']))) {
            return response()->json(['message' => 'Questo utente è il proprietario del cantiere.'], 422);
        }

        $cantiere->utenti()->syncWithoutDetaching([
            $data['user_id'] => [
                'role' => 'member',
                'capabilities' => $this->capabilitiesConcedibili($request->user(), $cantiere, $data['capabilities'] ?? []),
            ],
        ]);

        return response()->json(['message' => 'Cantiere condiviso con l\'utente.']);
    }

    /**
     * Modifica le capabilities di un membro. Riservato al proprietario (o admin).
     */
    public function updateUtente(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);
        abort_unless($cantiere->isOwner($request->user()) || $request->user()->is_admin, 403, 'Solo il proprietario può modificare i permessi.');

        if ($cantiere->isOwner($user)) {
            return response()->json(['message' => 'Non puoi modificare i permessi del proprietario.'], 422);
        }

        $data = $request->validate([
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', Cantiere::CAPABILITIES)],
        ]);

        $cantiere->utenti()->updateExistingPivot($user->id, [
            'capabilities' => $data['capabilities'] ?? [],
        ]);

        return response()->json(['message' => 'Permessi aggiornati.']);
    }

    public function detachUtente(Request $request, Cantiere $cantiere, User $user): JsonResponse
    {
        $this->ensureVisible($cantiere, $request);

        // Il proprietario non può essere rimosso.
        if ($cantiere->isOwner($user)) {
            return response()->json(['message' => 'Il proprietario non può essere rimosso dal cantiere.'], 422);
        }

        // Può revocare l'accesso: il proprietario/admin (chiunque), oppure l'utente su se stesso.
        $isOwnerOrAdmin = $cantiere->isOwner($request->user()) || $request->user()->is_admin;
        abort_unless($isOwnerOrAdmin || $request->user()->id === $user->id, 403, 'Operazione non consentita.');

        $cantiere->utenti()->detach($user->id);

        return response()->json(['message' => 'Accesso al cantiere revocato.']);
    }

    /**
     * Un utente non-owner può concedere solo capabilities che possiede a sua volta;
     * owner e admin possono concedere qualsiasi capability.
     */
    protected function capabilitiesConcedibili(User $requester, Cantiere $cantiere, array $richieste): array
    {
        $richieste = array_values(array_unique($richieste));

        if ($cantiere->isOwner($requester) || $requester->is_admin) {
            return $richieste;
        }

        return array_values(array_filter($richieste, fn ($cap) => $cantiere->userCan($requester, $cap)));
    }

    /**
     * Verifica che l'utente possa accedere al cantiere (admin o utente associato).
     */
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
            'descrizione' => ['nullable', 'string'],
            'data_inizio' => ['nullable', 'date'],
            'data_fine_presunta' => ['nullable', 'date'],
            'stato' => ['nullable', 'in:progettazione,esecuzione,chiuso'],
        ]);
    }
}

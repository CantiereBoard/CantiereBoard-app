<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Impresa;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ImpresaController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Impresa::visibiliA($request->user())->orderBy('ragione_sociale');

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('ragione_sociale', 'like', "%{$search}%")
                    ->orWhere('partita_iva', 'like', "%{$search}%");
            });
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $impresa = Impresa::create($this->validateData($request));
        $impresa->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Impresa::CAPABILITIES,
        ]);

        return response()->json($impresa, 201);
    }

    public function show(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->load(['documenti.documentType', 'cantieri', 'utenti' => fn ($q) => $q->orderBy('name')]);

        return response()->json($impresa);
    }

    public function update(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->update($this->validateData($request));

        return response()->json($impresa);
    }

    public function attachUtente(Request $request, Impresa $impresa): JsonResponse
    {
        return $this->attachUtenteTo($impresa, $request);
    }

    public function updateUtente(Request $request, Impresa $impresa, User $user): JsonResponse
    {
        return $this->updateUtenteOf($impresa, $user, $request);
    }

    public function detachUtente(Request $request, Impresa $impresa, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($impresa, $user, $request);
    }

    public function destroy(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        // Non eliminabile se associata ad almeno un cantiere.
        if ($impresa->cantieri()->exists()) {
            return response()->json([
                'message' => "Impossibile eliminare l'impresa: è associata a uno o più cantieri. Rimuovila prima dai cantieri.",
            ], 422);
        }

        // Eliminando l'impresa si eliminano anche tutti i suoi documenti (file + record).
        foreach ($impresa->documenti as $documento) {
            if ($documento->file_path) {
                Storage::disk('public')->delete($documento->file_path);
            }
            $documento->delete();
        }

        $impresa->delete();

        return response()->json(null, 204);
    }

    protected function ensureVisible(Impresa $impresa, Request $request): void
    {
        abort_unless($impresa->isVisibleTo($request->user()), 403, 'Impresa non accessibile.');
    }

    protected function validateData(Request $request): array
    {
        return $request->validate([
            'ragione_sociale' => ['required', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:20'],
            'codice_fiscale' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'referente' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string'],
        ]);
    }
}

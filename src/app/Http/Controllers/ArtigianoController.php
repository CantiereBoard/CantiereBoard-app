<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Artigiano;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ArtigianoController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Artigiano::visibiliA($request->user())->orderBy('cognome')->orderBy('nome');

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('cognome', 'like', "%{$search}%")
                    ->orWhere('nome', 'like', "%{$search}%")
                    ->orWhere('partita_iva', 'like', "%{$search}%");
            });
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $artigiano = Artigiano::create($this->validateData($request));
        $artigiano->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Artigiano::CAPABILITIES,
        ]);

        return response()->json($artigiano, 201);
    }

    public function show(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $artigiano->load(['documenti.documentType', 'cantieri', 'utenti' => fn ($q) => $q->orderBy('name')]);

        return response()->json($artigiano);
    }

    public function update(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        $artigiano->update($this->validateData($request));

        return response()->json($artigiano);
    }

    public function attachUtente(Request $request, Artigiano $artigiano): JsonResponse
    {
        return $this->attachUtenteTo($artigiano, $request);
    }

    public function updateUtente(Request $request, Artigiano $artigiano, User $user): JsonResponse
    {
        return $this->updateUtenteOf($artigiano, $user, $request);
    }

    public function detachUtente(Request $request, Artigiano $artigiano, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($artigiano, $user, $request);
    }

    public function destroy(Request $request, Artigiano $artigiano): JsonResponse
    {
        $this->ensureVisible($artigiano, $request);

        // Non eliminabile se associato ad almeno un cantiere.
        if ($artigiano->cantieri()->exists()) {
            return response()->json([
                'message' => "Impossibile eliminare l'artigiano: è associato a uno o più cantieri. Rimuovilo prima dai cantieri.",
            ], 422);
        }

        // Eliminando l'artigiano si eliminano anche tutti i suoi documenti (file + record).
        foreach ($artigiano->documenti as $documento) {
            if ($documento->file_path) {
                Storage::disk('public')->delete($documento->file_path);
            }
            $documento->delete();
        }

        $artigiano->delete();

        return response()->json(null, 204);
    }

    protected function ensureVisible(Artigiano $artigiano, Request $request): void
    {
        abort_unless($artigiano->isVisibleTo($request->user()), 403, 'Artigiano non accessibile.');
    }

    protected function validateData(Request $request): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'cognome' => ['required', 'string', 'max:255'],
            'attivita' => ['nullable', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:20'],
            'codice_fiscale' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string'],
        ]);
    }
}

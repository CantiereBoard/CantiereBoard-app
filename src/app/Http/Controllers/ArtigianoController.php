<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ArtigianoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Artigiano::query()->orderBy('cognome')->orderBy('nome');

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

        return response()->json($artigiano, 201);
    }

    public function show(Artigiano $artigiano): JsonResponse
    {
        $artigiano->load(['documenti.documentType', 'cantieri']);

        return response()->json($artigiano);
    }

    public function update(Request $request, Artigiano $artigiano): JsonResponse
    {
        $artigiano->update($this->validateData($request));

        return response()->json($artigiano);
    }

    public function destroy(Artigiano $artigiano): JsonResponse
    {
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

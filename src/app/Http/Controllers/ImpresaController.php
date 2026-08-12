<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Mansione;
use App\Models\Impresa;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
                    ->orWhere('partita_iva', 'like', "%{$search}%")
                    ->orWhere('codice_fiscale', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhere('referente', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Filtro per mansione: accetta più id, e vale come "almeno una di
        // queste" — cercando un idraulico non si vuole escludere chi fa anche
        // altro.
        $mansioni = array_filter((array) $request->query('mansioni', []));

        if ($mansioni !== []) {
            $query->whereHas('mansioni', fn ($q) => $q->whereIn('mansioni.id', $mansioni));
        }


        // Gli elenchi correnti mostrano solo ciò che è in uso. L'archivio si
        // guarda dalla sua sezione, non mescolato al lavoro di tutti i giorni.
        $query->when(! $request->boolean('archiviati'), fn ($q) => $q->attivi())
            ->when($request->boolean('archiviati'), fn ($q) => $q->archiviati());

        return response()->json($query->with('mansioni:id,nome')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $impresa = Impresa::create(Arr::except($this->validateData($request), ['mansioni']));
        $impresa->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Impresa::CAPABILITIES,
        ]);

        $this->sincronizzaMansioni($request, $impresa);

        return response()->json($impresa->load('mansioni:id,nome'), 201);
    }

    public function show(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->load(['documenti.documentType', 'cantieri', 'mansioni:id,nome', 'utenti' => fn ($q) => $q->orderBy('name')]);

        return response()->json($impresa);
    }

    public function update(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->update(Arr::except($this->validateData($request), ['mansioni']));
        $this->sincronizzaMansioni($request, $impresa);

        return response()->json($impresa->load('mansioni:id,nome'));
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

    /**
     * Mette da parte senza eliminare: la scheda resta apribile e i documenti
     * al loro posto, ma sparisce dagli elenchi correnti.
     */
    public function archivia(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->archivia();

        return response()->json(['archiviato_il' => $impresa->archiviato_il]);
    }

    public function ripristina(Request $request, Impresa $impresa): JsonResponse
    {
        $this->ensureVisible($impresa, $request);

        $impresa->ripristina();

        return response()->json(['archiviato_il' => null]);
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

    /**
     * Allinea le mansioni assegnate.
     *
     * Il campo è facoltativo: se non arriva, le mansioni restano come sono —
     * un aggiornamento parziale non deve svuotarle per omissione.
     */
    protected function sincronizzaMansioni(Request $request, $entita): void
    {
        if (! $request->has('mansioni')) {
            return;
        }

        $ids = Mansione::whereIn('id', (array) $request->input('mansioni', []))->pluck('id');

        $entita->mansioni()->sync($ids);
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
            // Le mansioni non passano da qui: hanno una tabella pivot propria
            // e vengono allineate dopo il salvataggio.
            'mansioni' => ['sometimes', 'array'],
            'mansioni.*' => ['integer'],
        ]);
    }
}

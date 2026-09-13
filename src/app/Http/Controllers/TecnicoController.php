<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesEntitySharing;
use App\Models\Tecnico;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * L'anagrafica dei tecnici, gemella di quella degli artigiani.
 *
 * L'unica cosa che non ha un corrispettivo là è il legame con un utente del
 * gestionale: un tecnico può essere un collega dello studio, e allora è la
 * stessa persona che qui dentro ha un accesso. Vedi `Tecnico` per il perché il
 * nome resti scritto comunque sulla scheda.
 */
class TecnicoController extends Controller
{
    use ManagesEntitySharing;

    public function index(Request $request): JsonResponse
    {
        $query = Tecnico::visibiliA($request->user())->orderBy('cognome')->orderBy('nome');

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('cognome', 'like', "%{$search}%")
                    ->orWhere('nome', 'like', "%{$search}%")
                    ->orWhere('ruolo', 'like', "%{$search}%")
                    ->orWhere('studio', 'like', "%{$search}%")
                    ->orWhere('albo', 'like', "%{$search}%")
                    ->orWhere('partita_iva', 'like', "%{$search}%")
                    ->orWhere('codice_fiscale', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Interni ed esterni sono due elenchi diversi nella testa di chi cerca:
        // «chi di noi segue questo?» e «chi è il geologo che avevamo usato?».
        if ($request->has('interni')) {
            $query->when(
                $request->boolean('interni'),
                fn ($q) => $q->whereNotNull('user_id'),
                fn ($q) => $q->whereNull('user_id')
            );
        }

        // Gli elenchi correnti mostrano solo ciò che è in uso. L'archivio si
        // guarda dalla sua sezione, non mescolato al lavoro di tutti i giorni.
        $query->when(! $request->boolean('archiviati'), fn ($q) => $q->attivi())
            ->when($request->boolean('archiviati'), fn ($q) => $q->archiviati());

        return response()->json($query->with('utente:id,name,email')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $tecnico = Tecnico::create($this->validateData($request));
        $tecnico->utenti()->attach($request->user()->id, [
            'role' => 'owner',
            'capabilities' => Tecnico::CAPABILITIES,
        ]);

        return response()->json($tecnico->load('utente:id,name,email'), 201);
    }

    public function show(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $tecnico->load([
            'cantieri',
            'utente:id,name,email',
            'utenti' => fn ($q) => $q->orderBy('name'),
        ]);

        return response()->json($tecnico);
    }

    public function update(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $tecnico->update($this->validateData($request, $tecnico));

        return response()->json($tecnico->load('utente:id,name,email'));
    }

    public function attachUtente(Request $request, Tecnico $tecnico): JsonResponse
    {
        return $this->attachUtenteTo($tecnico, $request);
    }

    public function updateUtente(Request $request, Tecnico $tecnico, User $user): JsonResponse
    {
        return $this->updateUtenteOf($tecnico, $user, $request);
    }

    public function detachUtente(Request $request, Tecnico $tecnico, User $user): JsonResponse
    {
        return $this->detachUtenteFrom($tecnico, $user, $request);
    }

    /**
     * Mette da parte senza eliminare: la scheda resta apribile e le
     * lavorazioni che porta il suo nome restano al loro posto.
     */
    public function archivia(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $tecnico->archivia();

        return response()->json(['archiviato_il' => $tecnico->archiviato_il]);
    }

    public function ripristina(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        $tecnico->ripristina();

        return response()->json(['archiviato_il' => null]);
    }

    public function destroy(Request $request, Tecnico $tecnico): JsonResponse
    {
        $this->ensureVisible($tecnico, $request);

        // La stessa regola delle altre anagrafiche: finché è su un cantiere non
        // si elimina, o le lavorazioni che gli sono assegnate resterebbero
        // senza un nome. Per toglierlo di mezzo senza perdere la storia c'è
        // l'archiviazione.
        if ($tecnico->cantieri()->exists()) {
            return response()->json([
                'message' => 'Impossibile eliminare il tecnico: è associato a uno o più cantieri. Rimuovilo prima dai cantieri.',
            ], 422);
        }

        $tecnico->delete();

        return response()->json(null, 204);
    }

    protected function ensureVisible(Tecnico $tecnico, Request $request): void
    {
        abort_unless($tecnico->isVisibleTo($request->user()), 403, 'Tecnico non accessibile.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateData(Request $request, ?Tecnico $tecnico = null): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'cognome' => ['required', 'string', 'max:255'],
            'ruolo' => ['nullable', 'string', 'max:255'],
            'studio' => ['nullable', 'string', 'max:255'],
            'albo' => ['nullable', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:20'],
            'codice_fiscale' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'comune' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'pec' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string'],
            'colore' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Il collega che questo tecnico è, quando è uno di casa. Dev'essere
            // della stessa organizzazione — lo scope globale non copre una
            // chiave scritta a mano — e non può essere già un altro tecnico.
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('organization_id', $request->user()->organization_id),
                Rule::unique('tecnici', 'user_id')
                    ->where('organization_id', $request->user()->organization_id)
                    ->ignore($tecnico?->getKey()),
            ],
        ], [
            'user_id.unique' => 'Questo utente è già in anagrafica come tecnico.',
        ]);
    }
}

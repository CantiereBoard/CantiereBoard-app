<?php

namespace App\Http\Controllers;

use App\Enums\Ruolo;
use App\Models\User;
use App\Support\Moduli;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    /**
     * Elenco utenti. Accessibile a tutti gli autenticati (serve per
     * condividere le entità), ma limitato alla propria organizzazione e ai
     * soli campi essenziali.
     */
    public function index(Request $request): JsonResponse
    {
        $utenti = $this->query($request)
            // I moduli di ogni riga dipendono dal piano dell'organizzazione:
            // senza eager load sarebbe una query per utente.
            ->with('organization')
            ->orderBy('name')
            ->get(['id', 'organization_id', 'name', 'email', 'role']);

        return response()->json($utenti->map(fn (User $u) => $this->riga($u, $request->user())));
    }

    /**
     * Ruoli e moduli che chi sta guardando può assegnare: evita che il
     * frontend debba replicare le regole gerarchiche.
     */
    public function opzioni(Request $request): JsonResponse
    {
        $richiedente = $request->user();

        return response()->json([
            'ruoli' => array_map(fn (Ruolo $r) => [
                'valore' => $r->value,
                'etichetta' => $r->etichetta(),
                'descrizione' => $r->descrizione(),
            ], $richiedente->ruolo()->ruoliAssegnabili()),

            'moduli' => array_map(fn (string $chiave) => [
                'chiave' => $chiave,
                'nome' => Moduli::meta($chiave)['nome'],
                'descrizione' => Moduli::meta($chiave)['descrizione'],
                'icona' => Moduli::meta($chiave)['icona'] ?? null,
            ], $this->moduliConcedibili($richiedente)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $richiedente = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'role' => ['required', Rule::in($this->ruoliAssegnabili($richiedente))],
            'moduli' => ['array'],
            'moduli.*' => ['string', Rule::in($this->moduliConcedibili($richiedente))],
        ]);

        $user = User::create([
            // Un amministratore crea utenti solo nella propria organizzazione.
            'organization_id' => $richiedente->organization_id,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
        ]);

        $user->sincronizzaModuli($data['moduli'] ?? []);

        return response()->json($this->riga($user->fresh(), $richiedente), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $richiedente = $request->user();

        abort_unless(
            $richiedente->puoGestire($user),
            403,
            'Non puoi modificare un utente di pari livello o superiore al tuo.'
        );

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', Password::min(8)],
            'role' => ['sometimes', Rule::in($this->ruoliAssegnabili($richiedente))],
            'moduli' => ['sometimes', 'array'],
            'moduli.*' => ['string', Rule::in($this->moduliConcedibili($richiedente))],
        ]);

        $user->name = $data['name'];
        $user->email = $data['email'];

        if (array_key_exists('role', $data)) {
            $user->role = Ruolo::from($data['role']);
        }

        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->save();

        if (array_key_exists('moduli', $data)) {
            $user->sincronizzaModuli($data['moduli']);
        }

        return response()->json($this->riga($user->fresh(), $richiedente));
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'Non puoi eliminare il tuo stesso account.'], 422);
        }

        abort_unless(
            $request->user()->puoGestire($user),
            403,
            'Non puoi eliminare un utente di pari livello o superiore al tuo.'
        );

        $user->delete();

        return response()->json(null, 204);
    }

    // --- Helper ------------------------------------------------------------

    /**
     * Utenti visibili a chi sta chiedendo: la propria organizzazione, oppure
     * tutte se è il superadmin. Il modello User non ha lo scope globale sul
     * tenant (creerebbe ricorsione risolvendo l'utente autenticato), quindi il
     * filtro va messo qui.
     */
    private function query(Request $request)
    {
        $query = User::query();

        if (! $request->user()->isSuperadmin()) {
            $query->where('organization_id', $request->user()->organization_id);
        }

        return $query;
    }

    /** @return list<string> */
    private function ruoliAssegnabili(User $richiedente): array
    {
        return array_map(
            fn (Ruolo $r) => $r->value,
            $richiedente->ruolo()->ruoliAssegnabili()
        );
    }

    /**
     * Moduli che il richiedente può concedere: mai più di quelli attivi per la
     * sua organizzazione, e mai quelli core (impliciti per tutti).
     *
     * @return list<string>
     */
    private function moduliConcedibili(User $richiedente): array
    {
        $assegnabili = array_keys(Moduli::assegnabili());

        if ($richiedente->isSuperadmin()) {
            return array_values($assegnabili);
        }

        $organizzazione = $richiedente->organization?->moduliAttivi() ?? [];

        return array_values(array_intersect($assegnabili, $organizzazione));
    }

    /** Rappresentazione di un utente per l'elenco e le risposte di scrittura. */
    private function riga(User $user, User $richiedente): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->ruolo()->value,
            'role_label' => $user->ruolo()->etichetta(),
            'is_admin' => $user->amministra(),
            'moduli' => $user->moduliAttivi(),
            // Dice al frontend se mostrare i pulsanti di modifica ed
            // eliminazione su questa riga.
            'gestibile' => $richiedente->puoGestire($user),
        ];
    }
}

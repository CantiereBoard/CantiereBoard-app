<?php

namespace App\Http\Controllers;

use App\Enums\Ruolo;
use App\Models\Organization;
use App\Models\User;
use App\Regole\PasswordSicura;
use App\Services\DueFattori;
use App\Services\SpazioOccupato;
use App\Support\Moduli;
use App\Support\Piani;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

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
            ->get(['id', 'organization_id', 'name', 'email', 'role', 'quota_spazio']);

        // Lo spazio lo vede solo chi amministra: per gli altri questo elenco
        // serve a scegliere con chi condividere, e i contatori dei colleghi non
        // li riguardano. Una somma per studio, non una per persona.
        $usati = [];

        if ($request->user()->ruolo()->gestisceUtenti()) {
            foreach ($utenti->pluck('organization_id')->unique()->filter() as $studio) {
                $usati += app(SpazioOccupato::class)->perUtenti($studio);
            }
        }

        return response()->json($utenti->map(fn (User $u) => $this->riga($u, $request->user(), $usati)));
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

            // Solo al superadmin serve scegliere l'organizzazione: per tutti
            // gli altri esiste solo la propria e il campo non va mostrato.
            // Con i moduli che ognuna ha: al superadmin il form propone solo
            // quelli dello studio della persona, non tutto il catalogo.
            'organizzazioni' => $richiedente->isSuperadmin()
                ? Organization::orderBy('nome')->get(['id', 'nome', 'slug'])
                    ->map(fn (Organization $o) => $o->only(['id', 'nome', 'slug']) + [
                        'moduli' => array_values(array_intersect(array_keys(Moduli::assegnabili()), $o->moduliAttivi())),
                    ])
                : [],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $richiedente = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            // Facoltativa: senza, l'utente riceve un invito e se la sceglie da
            // sé. È la strada da preferire — vedi sotto.
            'password' => ['nullable', 'string', PasswordSicura::regola()],
            'role' => ['required', Rule::in($this->ruoliAssegnabili($richiedente))],
            'moduli' => ['array'],
            'moduli.*' => ['string', Rule::in(array_keys(Moduli::assegnabili()))],
            // Solo il superadmin può creare utenti fuori dalla propria
            // organizzazione: per gli altri il campo viene ignorato.
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'quota_spazio' => SpazioController::REGOLA_QUOTA,
        ], SpazioController::messaggiQuota());

        $organizzazione = $richiedente->isSuperadmin()
            ? ($data['organization_id'] ?? $richiedente->organization_id)
            : $richiedente->organization_id;

        // Vale anche per il superadmin: il limite è del piano dello studio, non
        // di chi crea. Per superarlo si cambia il piano dal pannello.
        Piani::assicuraPosto(Organization::find($organizzazione), Piani::UTENTI);

        $this->assicuraModuliDelloStudio($data['moduli'] ?? [], Organization::find($organizzazione));

        // Password provvisoria e irrecuperabile quando si invita: la riga deve
        // esistere prima di poter generare il token, ma nessuno deve poter
        // entrare con una password che l'utente non ha scelto.
        $invito = empty($data['password']);

        $user = User::create([
            'organization_id' => $organizzazione,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($invito ? Str::random(48) : $data['password']),
            'role' => $data['role'],
        ]);

        // Fuori dal fillable: è un limite che si dà a qualcuno, non un suo dato.
        if (isset($data['quota_spazio'])) {
            $user->quota_spazio = $data['quota_spazio'];
            $user->save();
        }

        $user->sincronizzaModuli($data['moduli'] ?? []);

        if ($invito) {
            $this->invia($user);
        }

        return response()->json(
            $this->riga($user->fresh(), $richiedente) + ['invitato' => $invito],
            201
        );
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
            'password' => ['nullable', 'string', PasswordSicura::regola()],
            'role' => ['sometimes', Rule::in($this->ruoliAssegnabili($richiedente))],
            'moduli' => ['sometimes', 'array'],
            'moduli.*' => ['string', Rule::in(array_keys(Moduli::assegnabili()))],
            'quota_spazio' => ['sometimes', ...SpazioController::REGOLA_QUOTA],
        ], SpazioController::messaggiQuota());

        // Prima di toccare qualunque campo: un modulo rifiutato non deve
        // lasciare a metà il resto della modifica.
        if (array_key_exists('moduli', $data)) {
            $this->assicuraModuliDelloStudio($data['moduli'], $user->organization);
        }

        $user->name = $data['name'];

        if (array_key_exists('quota_spazio', $data)) {
            $user->quota_spazio = $data['quota_spazio'];
        }
        $user->email = $data['email'];

        if (array_key_exists('role', $data)) {
            $user->role = Ruolo::from($data['role']);
        }

        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->save();

        // Una password reimpostata da un amministratore chiude tutte le
        // sessioni di quell'utente: di solito la si reimposta proprio perché
        // quella vecchia non è più al sicuro, e i token aperti con la vecchia
        // restavano buoni. Come il recupero via email (PasswordController).
        if (! empty($data['password'])) {
            $user->tokens()->delete();
        }

        if (array_key_exists('moduli', $data)) {
            $user->sincronizzaModuli($data['moduli']);
        }

        return response()->json($this->riga($user->fresh(), $richiedente));
    }

    /**
     * Rimanda il link per impostare la password.
     *
     * Serve quando l'invito è scaduto o non è mai arrivato. Non tocca la
     * password attuale: finché il nuovo link non viene usato, chi era già
     * dentro resta dentro.
     */
    public function reinvita(Request $request, User $user): JsonResponse
    {
        abort_unless(
            $request->user()->puoGestire($user),
            403,
            'Non puoi inviare un accesso a un utente di pari livello o superiore al tuo.'
        );

        $this->invia($user);

        return response()->json([
            'messaggio' => "Invito inviato a {$user->email}.",
        ]);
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
     * Manda l'invito, traducendo un guasto della posta in un errore
     * comprensibile: senza SMTP configurato l'invito non parte, e
     * l'amministratore deve saperlo subito invece di scoprirlo dall'utente che
     * non riesce a entrare.
     */
    private function invia(User $user): void
    {
        try {
            $user->inviaInvito();
        } catch (Throwable $e) {
            Log::error("[utenti] invito a {$user->email} non riuscito: {$e->getMessage()}");

            throw ValidationException::withMessages([
                'email' => ["L'account è stato salvato ma l'invito non è partito: controlla la configurazione della posta (MAIL_MAILER). Puoi rimandarlo dall'elenco utenti."],
            ]);
        }
    }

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
     * Moduli che il richiedente può concedere: mai quelli core (impliciti per
     * tutti) e, per chi non è superadmin, mai più di quelli attivi per la sua
     * organizzazione. Il superadmin vede l'intero catalogo, perché gestisce
     * persone di studi diversi: il limite dello studio lo mette
     * assicuraModuliDelloStudio, persona per persona.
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

    /**
     * Un modulo si accende per una persona solo se è già acceso per il suo
     * studio. Vale per chiunque conceda, superadmin compreso: il suo catalogo
     * è più largo, ma la persona sta comunque in un'organizzazione sola.
     *
     * @param  list<string>  $moduli
     */
    private function assicuraModuliDelloStudio(array $moduli, ?Organization $organizzazione): void
    {
        $delloStudio = $organizzazione?->moduliAttivi() ?? [];
        $fuori = array_values(array_diff(array_unique($moduli), $delloStudio));

        if ($fuori === []) {
            return;
        }

        $nomi = implode(', ', array_map(fn (string $m) => Moduli::meta($m)['nome'] ?? $m, $fuori));
        $studio = $organizzazione?->nome ?? 'la sua organizzazione';

        throw ValidationException::withMessages([
            'moduli' => count($fuori) === 1
                ? "Il modulo {$nomi} non è attivo per {$studio}: va acceso prima per l'organizzazione."
                : "I moduli {$nomi} non sono attivi per {$studio}: vanno accesi prima per l'organizzazione.",
        ]);
    }

    /** Rappresentazione di un utente per l'elenco e le risposte di scrittura. */
    /** @param  array<int, int>  $usati  lo spazio di ognuno, se chi guarda lo può vedere */
    private function riga(User $user, User $richiedente, ?array $usati = null): array
    {
        $usati ??= $richiedente->ruolo()->gestisceUtenti() && $user->organization_id !== null
            ? app(SpazioOccupato::class)->perUtenti($user->organization_id)
            : [];

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            // Il superadmin, a chi non lo è, si presenta come amministratore
            // dello studio: vedi User::ruoloVistoDa().
            'role' => $user->ruoloVistoDa($richiedente)->value,
            'role_label' => $user->ruoloVistoDa($richiedente)->etichetta(),
            'is_admin' => $user->amministra(),
            'moduli' => $this->moduliVisti($user, $richiedente),
            // Serve al superadmin, che vede utenti di organizzazioni diverse
            // nello stesso elenco.
            'organizzazione' => $user->organization?->only(['id', 'nome']),
            // Dice al frontend se mostrare i pulsanti di modifica ed
            // eliminazione su questa riga.
            'gestibile' => $richiedente->puoGestire($user),
            // Per offrire, a chi gestisce, di toglierla a chi ha perso il
            // telefono.
            'due_fattori' => DueFattori::attiva($user),
            'spazio' => $richiedente->ruolo()->gestisceUtenti() ? [
                'usato' => $usati[$user->id] ?? 0,
                'quota' => $user->quota_spazio,
            ] : null,
        ];
    }

    /**
     * I moduli del superadmin sono tutti quelli dell'installazione, anche
     * quelli che lo studio non ha: a un collega mostrarli direbbe quello che
     * l'etichetta tace. Gli si mostrano quelli che avrebbe un amministratore.
     *
     * @return list<string>
     */
    private function moduliVisti(User $user, User $richiedente): array
    {
        $moduli = $user->moduliAttivi();

        if ($user->ruoloVistoDa($richiedente) === $user->ruoloReale()) {
            return $moduli;
        }

        $delloStudio = [...Moduli::chiaviCore(), ...($user->organization?->moduliAttivi() ?? [])];

        return array_values(array_intersect($moduli, $delloStudio));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AuditEvento;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Il registro delle attività, per chi amministra.
 *
 * L'isolamento fra organizzazioni non è scritto qui: `AuditEvento` porta
 * `BelongsToOrganization`, quindi lo scope globale confina già ogni query
 * all'organizzazione di chi guarda e la lascia attraversare al solo superadmin.
 * L'elenco degli utenti invece va filtrato a mano, perché `User` è l'unico
 * modello a cui quello scope non si applica — risolvere l'utente autenticato
 * richiederebbe l'utente autenticato.
 */
class AuditController extends Controller
{
    /** Quanti eventi per volta, scorrendo all'indietro. */
    private const PER_PAGINA = 60;

    /**
     * Gli eventi, dal più recente.
     *
     * A cursore e non a pagine numerate, per la stessa ragione delle notifiche:
     * il registro cresce dalla cima mentre lo si guarda, e con le pagine un
     * evento nuovo farebbe scalare tutti gli altri facendone ricomparire uno
     * già visto in fondo alla pagina dopo. Il cursore è l'id, che qui è anche
     * l'ordine cronologico esatto — due eventi dello stesso secondo restano
     * distinti.
     */
    public function index(Request $request): JsonResponse
    {
        $filtri = $request->validate([
            'organizzazione' => ['nullable', 'integer'],
            'utente' => ['nullable', 'integer'],
            'azione' => ['nullable', 'string', 'max:20'],
            'dal' => ['nullable', 'date'],
            'al' => ['nullable', 'date'],
            'prima_di' => ['nullable', 'integer'],
        ]);

        $query = AuditEvento::query()->orderByDesc('id');

        // L'organizzazione la filtra il server e non il browser, a differenza
        // degli altri elenchi: qui gli eventi arrivano sessanta per volta, e
        // nascondere nel browser quelli degli altri studi mostrerebbe una
        // pagina quasi vuota facendo credere che di eventi non ce ne siano.
        // Per chi non è superadmin il filtro non serve e non fa niente: lo
        // scope globale lo ha già confinato al proprio studio.
        if (! empty($filtri['organizzazione'])) {
            $query->where('organization_id', $filtri['organizzazione']);
        }

        if (! empty($filtri['utente'])) {
            $query->where('user_id', $filtri['utente']);
        }

        if (! empty($filtri['azione'])) {
            $query->where('azione', $filtri['azione']);
        }

        if (! empty($filtri['dal'])) {
            $query->where('created_at', '>=', $filtri['dal'].' 00:00:00');
        }

        if (! empty($filtri['al'])) {
            // Fino a tutto il giorno indicato: chi scrive «al 18 agosto»
            // intende compreso, non «fino a mezzanotte del 18».
            $query->where('created_at', '<=', $filtri['al'].' 23:59:59');
        }

        if (! empty($filtri['prima_di'])) {
            $query->where('id', '<', $filtri['prima_di']);
        }

        // Uno in più del necessario: dice se c'è un seguito senza una seconda
        // query di conteggio.
        $eventi = $query->with('organization:id,nome')
            ->limit(self::PER_PAGINA + 1)
            ->get();

        $altri = $eventi->count() > self::PER_PAGINA;

        return response()->json([
            'eventi' => $eventi->take(self::PER_PAGINA)
                ->map(fn (AuditEvento $e) => $this->riga($e, $request->user()))
                ->values(),
            'altri' => $altri,
        ]);
    }

    /**
     * Chi c'è, e quando si è fatto vivo l'ultima volta.
     *
     * È la seconda domanda del modulo, e ha una risposta diversa dagli eventi:
     * un utente che non scrive niente non compare mai nel registro, ma può
     * benissimo passare le giornate a consultare. Qui si vede.
     */
    public function utenti(Request $request): JsonResponse
    {
        $richiedente = $request->user();

        $query = User::query()->with('organization:id,nome');

        if (! $richiedente->isSuperadmin()) {
            $query->where('organization_id', $richiedente->organization_id);
        }

        // Scelto uno studio, l'elenco delle persone è il suo: la tendina degli
        // utenti e quella delle organizzazioni parlano della stessa pagina, e
        // lasciarci dentro nomi di altri studi vorrebbe dire poter chiedere
        // «gli eventi di Mario dello studio Bianchi» dentro lo studio Rossi,
        // che è una domanda senza risposta.
        if ($richiedente->isSuperadmin() && ($id = $request->integer('organizzazione'))) {
            $query->where('organization_id', $id);
        }

        // Prima chi manca da più tempo, e in fondo chi è appena passato: la
        // domanda che porta qui è «chi non usa più il gestionale», non «chi c'è
        // adesso». Chi non si è mai fatto vivo viene per primo di tutti.
        $utenti = $query->orderByRaw('ultima_attivita_il IS NULL DESC')
            ->orderBy('ultima_attivita_il')
            ->get(['id', 'organization_id', 'name', 'email', 'role', 'ultima_attivita_il']);

        return response()->json($utenti->map(fn (User $u) => [
            'id' => $u->id,
            'nome' => $u->name,
            'email' => $u->email,
            'ruolo' => $u->ruoloVistoDa($richiedente)->etichetta(),
            'ultima_attivita_il' => $u->ultima_attivita_il?->toIso8601String(),
            'organizzazione' => $richiedente->isSuperadmin() ? $u->organization?->nome : null,
        ])->values());
    }

    /**
     * @return array<string, mixed>
     */
    private function riga(AuditEvento $evento, User $richiedente): array
    {
        return [
            'id' => $evento->id,
            'quando' => $evento->created_at?->toIso8601String(),
            // Il nome congelato nella riga, non quello dell'utente collegato:
            // se qualcuno cambia nome, il registro deve continuare a dire come
            // si chiamava quando ha fatto quella cosa.
            'utente' => $evento->utente_nome ?? $evento->utente_email ?? 'utente eliminato',
            'utente_id' => $evento->user_id,
            'azione' => $evento->azione,
            'risorsa' => $evento->risorsa,
            'risorsa_id' => $evento->risorsa_id,
            'metodo' => $evento->metodo,
            'percorso' => $evento->percorso,
            'esito' => $evento->esito,
            // Un tentativo respinto è un evento come gli altri, ma va
            // riconosciuto a colpo d'occhio: è il motivo per cui il registro
            // registra anche i fallimenti.
            'riuscito' => $evento->esito < 400,
            'ip' => $evento->ip,
            // L'organizzazione ha senso solo per chi ne vede più d'una.
            'organizzazione' => $richiedente->isSuperadmin() ? $evento->organization?->nome : null,
        ];
    }
}

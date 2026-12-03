<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use App\Notifiche\Messaggio;
use App\Notifiche\Notificatore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Logica condivisa di condivisione di un'entità (cantiere/impresa/artigiano)
 * con ruoli (owner/member) e capabilities per-utente.
 *
 * L'entità deve usare il trait App\Models\Concerns\BelongsToUsers e definire
 * la costante CAPABILITIES.
 */
trait ManagesEntitySharing
{
    /**
     * Il proprietario di ogni riga di un elenco, in una query sola.
     *
     * Serve a dire nell'elenco quali righe sono di qualcun altro — a chi le
     * vede perché gli sono state condivise, o perché amministra, non devono
     * sembrare sue — ed è quello su cui il superadmin filtra quando guarda
     * gli elenchi di tutti gli studi insieme.
     *
     * Non si carica la relazione `utenti` riga per riga: porterebbe dietro
     * tutte le condivisioni di ognuna, e qui ne serve una.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Model>  $righe
     * @return array<int, array{id: int, nome: string}>
     */
    protected function proprietariDi(string $pivot, string $colonna, $righe): array
    {
        if ($righe->isEmpty()) {
            return [];
        }

        return DB::table($pivot)
            ->join('users', 'users.id', '=', "{$pivot}.user_id")
            ->whereIn("{$pivot}.{$colonna}", $righe->modelKeys())
            ->where("{$pivot}.role", 'owner')
            ->get(["{$pivot}.{$colonna} as chiave", 'users.id', 'users.name'])
            ->mapWithKeys(fn ($r) => [(int) $r->chiave => ['id' => (int) $r->id, 'nome' => $r->name]])
            ->all();
    }

    /**
     * Condivide l'entità con un altro utente assegnandone le capabilities.
     * Può condividere chi possiede la capability "condividi".
     */
    protected function attachUtenteTo(Model $entity, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');
        abort_unless($entity->userCan($request->user(), 'condividi'), 403, 'Non hai il permesso di condividere questa risorsa.');

        $data = $request->validate([
            // Solo colleghi dello stesso studio. Con `exists:users,id` bastava
            // conoscere un id, che è sequenziale, per mandare a uno sconosciuto
            // di un altro studio la notifica con nome e indirizzo del cantiere,
            // e poi passargli la proprietà.
            'user_id' => [
                'required',
                Rule::exists('users', 'id')->where('organization_id', $entity->organization_id),
            ],
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', $entity::CAPABILITIES)],
        ], [
            'user_id.exists' => 'Si condivide solo con i colleghi dello stesso studio.',
        ]);

        $destinatario = User::findOrFail($data['user_id']);

        if ($entity->isOwner($destinatario)) {
            return response()->json(['message' => 'Questo utente è il proprietario della risorsa.'], 422);
        }

        // Se c'era già, questa chiamata sta cambiando i permessi e non
        // condividendo: si guarda **prima** di sincronizzare, o l'avviso
        // partirebbe a ogni ritocco.
        $eraGiaDentro = $entity->utenti()->whereKey($destinatario->id)->exists();

        // Su chi c'è già, questa chiamata riscriverebbe i suoi permessi: è il
        // lavoro di `updateUtenteOf`, che lo riserva al proprietario. Senza
        // questo controllo chi può solo condividere cambiava i permessi degli
        // altri passando di qui.
        if ($eraGiaDentro) {
            return response()->json(['message' => 'Questo utente ha già accesso: i suoi permessi si cambiano dalla sua riga.'], 422);
        }

        $entity->utenti()->syncWithoutDetaching([
            $data['user_id'] => [
                'role' => 'member',
                'capabilities' => $this->capabilitiesConcedibili($request->user(), $entity, $data['capabilities'] ?? []),
            ],
        ]);

        if (! $eraGiaDentro) {
            $this->avvisaDellaCondivisione($entity, $destinatario, $request->user());
        }

        return response()->json(['message' => 'Risorsa condivisa con l\'utente.']);
    }

    /**
     * Dice a chi riceve una condivisione che è successo.
     *
     * Senza, un cantiere condiviso compare nell'elenco di qualcuno che non ha
     * motivo di guardarlo: chi condivide dà per scontato che l'altro lo veda,
     * l'altro non sa che c'è, e la cosa si scopre giorni dopo per telefono.
     *
     * Va sui canali che la persona ha configurato — l'email c'è sempre — e non
     * nella campanella, che oggi contiene i soli promemoria delle lavorazioni.
     *
     * **Non fa fallire la condivisione.** Se il server di posta non risponde,
     * il cantiere è comunque condiviso: annullare tutto per un avviso non
     * partito vorrebbe dire che chi ha una casella di posta rotta non può più
     * condividere niente. Resta scritto nel log.
     */
    protected function avvisaDellaCondivisione(Model $entity, User $destinatario, User $chiCondivide): void
    {
        // A se stessi non si manda niente: capita a un amministratore che si
        // aggiunge a un cantiere altrui, e sa benissimo di averlo fatto.
        if ($destinatario->id === $chiCondivide->id) {
            return;
        }

        $messaggio = $this->messaggioDiCondivisione($entity, $chiCondivide);

        if ($messaggio === null) {
            return;
        }

        try {
            app(Notificatore::class)->inviaA($destinatario, $messaggio);
        } catch (Throwable $e) {
            Log::warning("[condivisione] avviso a {$destinatario->id} non riuscito: {$e->getMessage()}");
        }
    }

    /**
     * Il messaggio da mandare, o `null` per non mandare niente.
     *
     * Il valore predefinito è `null`: la condivisione di un'impresa o di un
     * artigiano è amministrazione dell'anagrafica, succede spesso e non chiede
     * niente a nessuno. Un avviso per ognuna insegnerebbe a ignorarli tutti,
     * compresi quelli che contano. Chi ha qualcosa da dire lo dichiara — vedi
     * `CantiereController`.
     */
    protected function messaggioDiCondivisione(Model $entity, User $chiCondivide): ?Messaggio
    {
        return null;
    }

    /**
     * Modifica le capabilities di un membro. Riservato al proprietario (o admin).
     */
    protected function updateUtenteOf(Model $entity, User $user, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');
        abort_unless($entity->isOwner($request->user()) || $entity->amministrataDa($request->user()), 403, 'Solo il proprietario può modificare i permessi.');

        if ($entity->isOwner($user)) {
            return response()->json(['message' => 'Non puoi modificare i permessi del proprietario.'], 422);
        }

        $this->soloFraIMembri($entity, $user);

        $data = $request->validate([
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', $entity::CAPABILITIES)],
        ]);

        $capacita = $data['capabilities'] ?? [];
        // A un ospite «condividi» non serve: userCan glielo nega comunque, e
        // salvarlo farebbe comparire una spunta che non vale.
        if ($entity->ospite($user)) {
            $capacita = array_values(array_diff($capacita, ['condividi']));
        }

        $entity->utenti()->updateExistingPivot($user->id, [
            'capabilities' => $capacita,
        ]);

        return response()->json(['message' => 'Permessi aggiornati.']);
    }

    /**
     * Permessi e revoca riguardano chi ha già accesso. L'utente dell'indirizzo
     * lo risolve il binding, che vede gli utenti di tutta l'installazione:
     * senza questo controllo la risposta sarebbe «fatto» per chiunque esista,
     * anche in un altro studio, e «non trovato» per un id libero, cioè un modo
     * di contare gli utenti degli altri.
     */
    protected function soloFraIMembri(Model $entity, User $user): void
    {
        abort_unless($entity->utenti()->whereKey($user->id)->exists(), 404, 'Questa persona non ha accesso.');
    }

    /**
     * Toglie a qualcuno l'accesso all'entità.
     *
     * - il proprietario non si toglie mai, nemmeno da sé: un cantiere senza
     *   proprietario non avrebbe più chi ne sceglie i moduli o lo elimina. Chi
     *   vuole uscirne passa prima la proprietà — vedi `trasferisciProprietaDi`;
     * - chiunque può togliere sé stesso: è il modo di uscire da un cantiere che
     *   non lo riguarda più;
     * - per togliere un altro serve essere proprietario, amministrare, oppure
     *   avere la spunta «condividi»: chi può dare l'accesso può anche toglierlo.
     */
    protected function detachUtenteFrom(Model $entity, User $user, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');

        if ($entity->isOwner($user)) {
            return response()->json([
                'message' => 'Il proprietario non può essere rimosso: prima deve passare la proprietà a un altro utente.',
            ], 422);
        }

        $sestesso = $request->user()->id === $user->id;
        $puoGestire = $entity->isOwner($request->user())
            || $entity->amministrataDa($request->user())
            || $entity->userCan($request->user(), 'condividi');

        abort_unless($sestesso || $puoGestire, 403, 'Non hai il permesso di gestire le condivisioni di questa risorsa.');

        $this->soloFraIMembri($entity, $user);

        $entity->utenti()->detach($user->id);

        return response()->json(['message' => 'Accesso revocato.']);
    }

    /**
     * Passa la proprietà a un altro utente che ha già accesso all'entità.
     *
     * Lo fa il proprietario, o chi amministra — che deve poterlo fare anche
     * quando il proprietario se n'è andato. Il vecchio proprietario resta fra i
     * membri con la spunta «condividi»: lascia la guida, non il lavoro, e se
     * vuole uscire del tutto ora può revocarsi da sé.
     *
     * Solo fra chi ha già accesso: dare la proprietà a qualcuno che il cantiere
     * non l'ha mai visto è condividerlo e cederlo in un gesto solo, e il secondo
     * va fatto guardando chi è già dentro.
     */
    protected function trasferisciProprietaDi(Model $entity, User $user, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');
        abort_unless(
            $request->user()->puoScrivere() && ($entity->isOwner($request->user()) || $entity->amministrataDa($request->user())),
            403,
            'Solo il proprietario può passare la proprietà.'
        );

        $ruolo = $entity->ruoloDi($user);

        // 404 e non 422, come in soloFraIMembri: chi non è fra i membri, per
        // questa risorsa, non c'è.
        abort_if($ruolo === null, 404, 'Prima condividi la risorsa con questo utente.');

        if ($ruolo === 'owner') {
            return response()->json(['message' => 'Questo utente è già il proprietario.'], 422);
        }

        // Il proprietario guida il cantiere per conto dello studio che ne è
        // titolare: una persona di un altro studio può lavorarci, non
        // prenderselo (docs/ospiti.md).
        if ($entity->ospite($user)) {
            return response()->json(['message' => 'Una persona di un altro studio non può diventare proprietaria: il cantiere resta dello studio che ne è titolare.'], 422);
        }

        // Un proprietario che non può scrivere non potrebbe fare niente di
        // quello che la proprietà permette, nemmeno ripassarla.
        if (! $user->puoScrivere()) {
            return response()->json(['message' => 'Un utente di sola lettura non può essere proprietario.'], 422);
        }

        DB::transaction(function () use ($entity, $user) {
            $vecchi = $entity->utenti()->wherePivot('role', 'owner')->pluck('users.id');

            foreach ($vecchi as $id) {
                // Tutte le capacità, non solo la condivisione: chi cede il
                // cantiere lascia la guida, non il lavoro che ci stava facendo.
                $entity->utenti()->updateExistingPivot($id, [
                    'role' => 'member',
                    'capabilities' => $entity::CAPABILITIES,
                ]);
            }

            $entity->utenti()->updateExistingPivot($user->id, [
                'role' => 'owner',
                'capabilities' => $entity::CAPABILITIES,
            ]);
        });

        $this->avvisaDellaProprieta($entity, $user, $request->user());

        return response()->json(['message' => 'Proprietà passata.']);
    }

    /**
     * Dice al nuovo proprietario che lo è diventato. Come per la condivisione,
     * un avviso non partito non annulla il passaggio.
     */
    protected function avvisaDellaProprieta(Model $entity, User $destinatario, User $chiCede): void
    {
        if ($destinatario->id === $chiCede->id) {
            return;
        }

        $messaggio = $this->messaggioDiProprieta($entity, $chiCede);

        if ($messaggio === null) {
            return;
        }

        try {
            app(Notificatore::class)->inviaA($destinatario, $messaggio);
        } catch (Throwable $e) {
            Log::warning("[condivisione] avviso di proprietà a {$destinatario->id} non riuscito: {$e->getMessage()}");
        }
    }

    /** Il messaggio per il nuovo proprietario, o `null` per non mandare niente. */
    protected function messaggioDiProprieta(Model $entity, User $chiCede): ?Messaggio
    {
        return null;
    }

    /**
     * Un utente non-owner può concedere solo capabilities che possiede a sua volta;
     * owner e admin possono concedere qualsiasi capability.
     */
    protected function capabilitiesConcedibili(User $requester, Model $entity, array $richieste): array
    {
        $richieste = array_values(array_unique($richieste));

        if ($entity->isOwner($requester) || $entity->amministrataDa($requester)) {
            return $richieste;
        }

        return array_values(array_filter($richieste, fn ($cap) => $entity->userCan($requester, $cap)));
    }
}

<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
     * Condivide l'entità con un altro utente assegnandone le capabilities.
     * Può condividere chi possiede la capability "condividi".
     */
    protected function attachUtenteTo(Model $entity, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');
        abort_unless($entity->userCan($request->user(), 'condividi'), 403, 'Non hai il permesso di condividere questa risorsa.');

        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', $entity::CAPABILITIES)],
        ]);

        if ($entity->isOwner(User::findOrFail($data['user_id']))) {
            return response()->json(['message' => 'Questo utente è il proprietario della risorsa.'], 422);
        }

        $entity->utenti()->syncWithoutDetaching([
            $data['user_id'] => [
                'role' => 'member',
                'capabilities' => $this->capabilitiesConcedibili($request->user(), $entity, $data['capabilities'] ?? []),
            ],
        ]);

        return response()->json(['message' => 'Risorsa condivisa con l\'utente.']);
    }

    /**
     * Modifica le capabilities di un membro. Riservato al proprietario (o admin).
     */
    protected function updateUtenteOf(Model $entity, User $user, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');
        abort_unless($entity->isOwner($request->user()) || $request->user()->amministra(), 403, 'Solo il proprietario può modificare i permessi.');

        if ($entity->isOwner($user)) {
            return response()->json(['message' => 'Non puoi modificare i permessi del proprietario.'], 422);
        }

        $data = $request->validate([
            'capabilities' => ['array'],
            'capabilities.*' => ['in:'.implode(',', $entity::CAPABILITIES)],
        ]);

        $entity->utenti()->updateExistingPivot($user->id, [
            'capabilities' => $data['capabilities'] ?? [],
        ]);

        return response()->json(['message' => 'Permessi aggiornati.']);
    }

    protected function detachUtenteFrom(Model $entity, User $user, Request $request): JsonResponse
    {
        abort_unless($entity->isVisibleTo($request->user()), 403, 'Risorsa non accessibile.');

        if ($entity->isOwner($user)) {
            return response()->json(['message' => 'Il proprietario non può essere rimosso.'], 422);
        }

        $isOwnerOrAdmin = $entity->isOwner($request->user()) || $request->user()->amministra();
        abort_unless($isOwnerOrAdmin || $request->user()->id === $user->id, 403, 'Operazione non consentita.');

        $entity->utenti()->detach($user->id);

        return response()->json(['message' => 'Accesso revocato.']);
    }

    /**
     * Un utente non-owner può concedere solo capabilities che possiede a sua volta;
     * owner e admin possono concedere qualsiasi capability.
     */
    protected function capabilitiesConcedibili(User $requester, Model $entity, array $richieste): array
    {
        $richieste = array_values(array_unique($richieste));

        if ($entity->isOwner($requester) || $requester->amministra()) {
            return $richieste;
        }

        return array_values(array_filter($richieste, fn ($cap) => $entity->userCan($requester, $cap)));
    }
}

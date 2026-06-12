<?php

namespace App\Models\Concerns;

use App\Models\ShareUserPivot;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Gestisce proprietà e condivisione di un'entità tra più utenti, con ruolo
 * (owner/member) e capabilities per-utente sul pivot.
 *
 * Il modello che usa il trait deve definire la costante CAPABILITIES con
 * l'elenco delle capacità concedibili (es. ['condividi']).
 * Il nome della tabella pivot segue la convenzione Laravel
 * (cantiere_user, impresa_user, artigiano_user).
 */
trait BelongsToUsers
{
    public function utenti(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(ShareUserPivot::class)
            ->withPivot('role', 'capabilities')
            ->withTimestamps();
    }

    /**
     * Limita la query alle entità visibili all'utente:
     * un admin vede tutto, gli altri solo quelle a cui sono associati.
     */
    public function scopeVisibiliA(Builder $query, User $user): Builder
    {
        if ($user->is_admin) {
            return $query;
        }

        return $query->whereHas('utenti', fn (Builder $q) => $q->whereKey($user->id));
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->is_admin || $this->utenti()->whereKey($user->id)->exists();
    }

    /** Ruolo dell'utente sull'entità ('owner' | 'member') o null se non associato. */
    public function ruoloDi(User $user): ?string
    {
        return $this->utenti()->where('users.id', $user->id)->first()?->pivot?->role;
    }

    public function isOwner(User $user): bool
    {
        return $this->ruoloDi($user) === 'owner';
    }

    /**
     * Verifica se l'utente può eseguire una capability sull'entità.
     * Admin globale e owner possono tutto.
     */
    public function userCan(User $user, string $capability): bool
    {
        if ($user->is_admin) {
            return true;
        }

        $pivot = $this->utenti()->where('users.id', $user->id)->first()?->pivot;

        if (! $pivot) {
            return false;
        }

        if ($pivot->role === 'owner') {
            return true;
        }

        return in_array($capability, $pivot->capabilities ?? [], true);
    }
}

<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Gestisce proprietà e condivisione di un'entità tra più utenti.
 * Il nome della tabella pivot segue la convenzione Laravel
 * (cantiere_user, impresa_user, artigiano_user).
 */
trait BelongsToUsers
{
    public function utenti(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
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
}

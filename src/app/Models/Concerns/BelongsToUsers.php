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
     * Limita la query alle entità visibili all'utente: chi amministra vede
     * tutto (entro la propria organizzazione, per via dello scope globale sul
     * tenant), gli altri solo quelle a cui sono associati.
     */
    public function scopeVisibiliA(Builder $query, User $user): Builder
    {
        if ($user->amministra()) {
            return $query;
        }

        return $query->whereHas('utenti', fn (Builder $q) => $q->whereKey($user->id));
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->amministrataDa($user) || $this->utenti()->whereKey($user->id)->exists();
    }

    /**
     * Chi amministra lo studio a cui l'entità appartiene. Non basta
     * amministrare il proprio: un ospite che nel suo studio è admin, qui è un
     * membro come gli altri (vedi User::amministraStudio).
     */
    public function amministrataDa(User $user): bool
    {
        return $user->amministraStudio($this->organization_id);
    }

    /** Se questa persona la vede da ospite, cioè da un altro studio. */
    public function ospite(User $user): bool
    {
        return $user->ospiteDi($this->organization_id);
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
     * Chi amministra e il proprietario possono tutto.
     */
    public function userCan(User $user, string $capability): bool
    {
        // Il ruolo di sola lettura non concede alcuna capacità, nemmeno sulle
        // entità che l'utente possiede: è un vincolo globale che sta sopra al
        // pivot di condivisione.
        if (! $user->puoScrivere()) {
            return false;
        }

        if ($this->amministrataDa($user)) {
            return true;
        }

        // Un ospite non condivide a sua volta, qualunque spunta abbia: chi
        // entra nel cantiere lo decide lo studio che ne è titolare.
        if ($capability === 'condividi' && $this->ospite($user)) {
            return false;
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

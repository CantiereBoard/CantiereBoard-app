<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Lega un'entità al proprio tenant.
 *
 * Applica lo scope globale di isolamento e assegna l'organizzazione in
 * automatico alla creazione, così nessun controller deve ricordarsene.
 */
trait BelongsToOrganization
{
    protected static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        static::creating(function ($model) {
            if ($model->organization_id === null && ($user = Auth::user()) !== null) {
                $model->organization_id = $user->organization_id;
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Query esplicitamente non filtrata per tenant.
     * Da usare solo dove l'accesso è legittimamente trasversale, come le
     * pagine pubbliche raggiunte da un token non indovinabile.
     */
    public function scopeSenzaFiltroOrganizzazione(Builder $query): Builder
    {
        return $query->withoutGlobalScope(OrganizationScope::class);
    }
}

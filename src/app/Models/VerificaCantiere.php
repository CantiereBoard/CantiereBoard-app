<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una verifica ricorrente della sicurezza di un cantiere: quello che il CSE
 * controlla a ogni sopralluogo. L'esito non sta qui ma nei verbali — vedi la
 * migrazione create_verifiche_ricorrenti.
 *
 * Non ha il trait BelongsToOrganization: appartiene al cantiere, e lo studio lo
 * eredita da lui. Ogni accesso parte da un cantiere già controllato.
 */
class VerificaCantiere extends Model
{
    protected $table = 'verifiche_cantiere';

    protected $fillable = ['cantiere_id', 'descrizione', 'ordine', 'created_by'];

    protected $casts = ['ordine' => 'integer'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function esiti(): HasMany
    {
        return $this->hasMany(EsitoVerifica::class, 'verifica_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Quello che più tavole hanno in comune, di solito un piano, con i punti che
 * lo fanno riconoscere. Vedi la migrazione create_riferimenti.
 */
class Riferimento extends Model
{
    protected $table = 'riferimenti';

    /** I nomi dei punti: tre bastano, sei sono già una pignoleria. */
    public const ETICHETTE = ['A', 'B', 'C', 'D', 'E', 'F'];

    protected $fillable = ['cantiere_id', 'nome', 'note'];

    protected $casts = ['note' => 'array'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function tavole(): HasMany
    {
        return $this->hasMany(RiferimentoTavola::class)->orderBy('id');
    }
}

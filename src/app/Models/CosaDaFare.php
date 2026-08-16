<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una cosa da fare su un cantiere.
 *
 * Si spunta e si despunta: chiudere per sbaglio una voce e non poterla
 * riaprire costringerebbe a riscriverla, perdendo chi l'aveva scritta e
 * quando.
 */
class CosaDaFare extends Model
{
    use HasFactory;

    /**
     * L'inflector inglese da "CosaDaFare" ricaverebbe `cosa_da_fares`. Come
     * per note, mansioni e canali, il nome italiano va dichiarato.
     */
    protected $table = 'cose_da_fare';

    protected $fillable = ['cantiere_id', 'user_id', 'testo', 'fatto_il', 'fatto_da', 'foto_path', 'foto_nome'];

    protected $casts = ['fatto_il' => 'datetime'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** Chi l'ha scritta. Null se quell'utente è stato eliminato. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Chi l'ha spuntata. */
    public function esecutore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fatto_da');
    }

    public function scopeDaFare(Builder $query): Builder
    {
        return $query->whereNull('fatto_il');
    }

    public function scopeFatte(Builder $query): Builder
    {
        return $query->whereNotNull('fatto_il');
    }

    public function isFatta(): bool
    {
        return $this->fatto_il !== null;
    }
}

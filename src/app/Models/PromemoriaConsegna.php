<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L'arrivo di un promemoria nella campanella di una singola persona.
 *
 * Separata dal promemoria perché lo stato di lettura è personale: lo stesso
 * avviso può essere già letto da uno e non dall'altro.
 */
class PromemoriaConsegna extends Model
{
    use HasFactory;

    protected $table = 'promemoria_consegne';

    protected $fillable = [
        'promemoria_id',
        'user_id',
        'letto_il',
    ];

    protected $casts = [
        'letto_il' => 'datetime',
    ];

    public function promemoria(): BelongsTo
    {
        return $this->belongsTo(Promemoria::class, 'promemoria_id');
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeNonLette(Builder $query): Builder
    {
        return $query->whereNull('letto_il');
    }

    public function segnaLetta(): void
    {
        if ($this->letto_il === null) {
            $this->letto_il = now();
            $this->save();
        }
    }
}

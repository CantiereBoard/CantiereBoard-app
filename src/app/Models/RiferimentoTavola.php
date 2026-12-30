<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dove cadono i punti di un riferimento su una tavola, nelle coordinate del
 * file come i punti foto. `punti` è `{"A": {"x": …, "y": …}, …}`.
 */
class RiferimentoTavola extends Model
{
    protected $table = 'riferimento_tavole';

    protected $fillable = ['riferimento_id', 'disegno_id', 'punti', 'riquadro', 'versione'];

    protected $casts = [
        'punti' => 'array',
        'riquadro' => 'array',
        'versione' => 'integer',
    ];

    public function riferimento(): BelongsTo
    {
        return $this->belongsTo(Riferimento::class);
    }

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    /** Senza riquadro il riferimento vale per tutta la tavola. */
    public function contiene(float $x, float $y): bool
    {
        $r = $this->riquadro;

        return ! $r || ($x >= $r['min_x'] && $x <= $r['max_x'] && $y >= $r['min_y'] && $y <= $r['max_y']);
    }
}

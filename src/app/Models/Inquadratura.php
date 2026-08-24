<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un pezzo di disegno a cui si torna: il bagno del primo piano, il vano scala,
 * il particolare del cordolo.
 *
 * È un rettangolo in coordinate del disegno — le stesse che il progettista vede
 * nel suo CAD — e non in quelle traslate con cui lavora il visualizzatore:
 * quella traslazione dipende dal file, e un'inquadratura salvata così non
 * potrebbe essere ereditata da nessun'altra tavola.
 */
class Inquadratura extends Model
{
    use HasFactory;

    /** «Inquadratura» al plurale l'inflector inglese non lo indovina. */
    protected $table = 'inquadrature';

    protected $fillable = ['disegno_id', 'nome', 'min_x', 'min_y', 'max_x', 'max_y'];

    protected $casts = [
        'min_x' => 'float',
        'min_y' => 'float',
        'max_x' => 'float',
        'max_y' => 'float',
    ];

    protected $hidden = ['disegno_id'];

    public function disegno(): BelongsTo
    {
        return $this->belongsTo(Disegno::class);
    }

    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->disegno?->isVisibleTo($user);
    }
}

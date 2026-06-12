<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Impresa extends Model
{
    use HasFactory, BelongsToUsers;

    protected $table = 'imprese';

    protected $fillable = [
        'ragione_sociale',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'referente',
        'email',
        'pec',
        'telefono',
        'note',
    ];

    public function cantieri(): BelongsToMany
    {
        return $this->belongsToMany(Cantiere::class, 'cantiere_impresa')
            ->withPivot('ruolo')
            ->withTimestamps();
    }

    public function documenti(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}

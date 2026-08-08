<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Artigiano extends Model
{
    use HasFactory, BelongsToOrganization, BelongsToUsers;

    /** Capacità assegnabili agli utenti con cui l'artigiano è condiviso. */
    public const CAPABILITIES = ['condividi'];

    protected $table = 'artigiani';

    protected $fillable = [
        'nome',
        'cognome',
        'attivita',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'email',
        'pec',
        'telefono',
        'note',
        // Colore identificativo, usato dal modulo gantt per dipingere
        // le lavorazioni assegnate a questa anagrafica.
        'colore',
    ];

    protected $appends = ['nominativo'];

    public function getNominativoAttribute(): string
    {
        return trim("{$this->cognome} {$this->nome}");
    }

    public function cantieri(): BelongsToMany
    {
        return $this->belongsToMany(Cantiere::class, 'cantiere_artigiano')
            ->withTimestamps();
    }

    public function documenti(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }
}

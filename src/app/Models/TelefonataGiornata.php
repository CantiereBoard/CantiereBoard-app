<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una telefonata da fare in un giorno: chi chiamare, il numero, e un'ora se
 * c'è — senza, si fa quando capita.
 *
 * È di chi l'ha scritta e basta, come un impegno (vedi la migrazione
 * `telefonate_della_giornata`).
 */
class TelefonataGiornata extends Model
{
    protected $table = 'telefonate_giornata';

    protected $fillable = [
        'user_id',
        'data',
        'ora',
        'chi',
        'numero',
        'note',
        'cantiere_id',
        'fatto',
    ];

    protected $casts = [
        // Con il formato, per la stessa ragione di ImpegnoGiornata.
        'data' => 'date:Y-m-d',
        'fatto' => 'boolean',
        'cantiere_id' => 'integer',
    ];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** @return array<string, mixed> */
    public function perApi(): array
    {
        return [
            'id' => $this->id,
            'data' => $this->data?->toDateString(),
            'ora' => $this->ora === null ? null : substr((string) $this->ora, 0, 5),
            'chi' => $this->chi,
            'numero' => $this->numero,
            'note' => $this->note,
            'cantiere_id' => $this->cantiere_id,
            'cantiere' => $this->cantiere?->nome,
            'fatto' => (bool) $this->fatto,
        ];
    }
}

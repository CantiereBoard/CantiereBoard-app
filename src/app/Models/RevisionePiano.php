<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un'emissione del piano, congelata.
 *
 * `contenuto` è il documento composto al momento dell'emissione — lo stesso
 * che ComposizionePiano produce per la bozza — e il PDF e il Word si rifanno da
 * lì. Una revisione non cambia più: né se si corregge la libreria, né se si
 * modifica il cantiere. È quello che è stato consegnato.
 */
class RevisionePiano extends Model
{
    protected $table = 'revisioni_piano';

    protected $fillable = [
        'piano_sicurezza_id',
        'numero',
        'data',
        'motivo',
        'contenuto',
        'created_by',
    ];

    protected $casts = [
        'numero' => 'integer',
        // Un giorno, senza ora e senza fuso: vedi Verbale.
        'data' => 'date:Y-m-d',
        'contenuto' => 'array',
    ];

    // Pesante e inutile in un elenco: si legge solo per stampare.
    protected $hidden = ['contenuto'];

    public function piano(): BelongsTo
    {
        return $this->belongsTo(PianoSicurezza::class, 'piano_sicurezza_id');
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

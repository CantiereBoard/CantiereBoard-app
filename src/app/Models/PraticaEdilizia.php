<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una pratica edilizia del cantiere.
 *
 * Al contrario di una nota, si modifica. Una nota è un appunto datato e
 * riscriverla falsificherebbe quello che qualcuno ha detto; una pratica è un
 * dato amministrativo che si completa nel tempo — si deposita, e il numero di
 * protocollo torna dall'ufficio qualche giorno dopo. Impedirne la modifica
 * costringerebbe a cancellare e riscrivere la stessa pratica per aggiungere un
 * numero.
 */
class PraticaEdilizia extends Model
{
    use HasFactory;

    /**
     * L'inflector inglese da "PraticaEdilizia" ricaverebbe `pratica_edilizias`.
     * Come per mansioni, canali e note, il nome italiano va dichiarato.
     */
    protected $table = 'pratiche_edilizie';

    protected $fillable = [
        'cantiere_id',
        'tipo',
        'data',
        'mostra_nel_gantt',
        'protocollo_comune',
        'protocollo_suap',
        'descrizione',
    ];

    protected $casts = [
        'data' => 'date',
        'mostra_nel_gantt' => 'boolean',
    ];

    /**
     * Il default della colonna, ripetuto qui perché Eloquent non rilegge la
     * riga dopo l'INSERT: senza, la pratica appena creata risponde
     * `mostra_nel_gantt: null` mentre nel database c'è `false`, e chi legge
     * l'API si trova un booleano che ha tre valori.
     */
    protected $attributes = [
        'mostra_nel_gantt' => false,
    ];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }
}

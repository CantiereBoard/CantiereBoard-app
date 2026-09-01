<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Verbale extends Model
{
    use HasFactory;

    protected $table = 'verbali';

    protected $fillable = [
        'cantiere_id',
        'titolo',
        'data_verbale',
        'contenuto',
        'tags',
        'email_extra',
        'destinatari',
        'stato',
        'inviato_at',
        'created_by',
    ];

    protected $casts = [
        // `date:Y-m-d` e non il semplice `date`: la data di un verbale è un
        // giorno, senza ora e senza fuso. Serializzata come data-e-ora finiva
        // in JSON come `2026-08-29T22:00:00Z` — il giorno prima, per via del
        // fuso — e un campo `<input type="date">` non sa leggerla e resta
        // vuoto. Nel dettaglio del verbale la data spariva per questo.
        'data_verbale' => 'date:Y-m-d',
        'tags' => 'array',
        'email_extra' => 'array',
        'destinatari' => 'array',
        'inviato_at' => 'datetime',
    ];

    public function isInviato(): bool
    {
        return $this->stato === 'inviato';
    }

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function creatore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function impresePresenti(): BelongsToMany
    {
        return $this->belongsToMany(Impresa::class, 'verbale_impresa');
    }

    public function artigianiPresenti(): BelongsToMany
    {
        return $this->belongsToMany(Artigiano::class, 'verbale_artigiano');
    }
}

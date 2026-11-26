<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Verbale extends Model
{
    use HasFactory;

    protected $table = 'verbali';

    /**
     * Di che specie è questo verbale. Finiscono nel database: non si cambiano.
     *
     * Due elenchi separati e non uno con un'etichetta: il verbale di
     * sopralluogo risponde al coordinatore della sicurezza, quello di cantiere
     * racconta una riunione o una visita. Chi cerca l'uno non sta cercando
     * l'altro, e un elenco unico da filtrare ogni volta sarebbe lavoro in più
     * per tutti e due.
     */
    public const SICUREZZA = 'sicurezza';

    public const CANTIERE = 'cantiere';

    /** Quale modulo dev'essere in uso sul cantiere per ciascuna specie. */
    public const MODULO = [
        self::SICUREZZA => 'sicurezza',
        self::CANTIERE => 'verbali',
    ];

    protected $fillable = [
        'cantiere_id',
        'tipo',
        'titolo',
        'data_verbale',
        'contenuto',
        'tags',
        'email_extra',
        // Per chi ha più di un indirizzo, quali ricevono questo verbale:
        // «impresa:12» => [indirizzi]. Chi non c'è li riceve tutti.
        'indirizzi_scelti',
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
        'indirizzi_scelti' => 'array',
        'destinatari' => 'array',
        'inviato_at' => 'datetime',
    ];

    public function isInviato(): bool
    {
        return $this->stato === 'inviato';
    }

    public function isDiCantiere(): bool
    {
        return $this->tipo === self::CANTIERE;
    }

    /** Il modulo che questo verbale richiede sul cantiere. */
    public function modulo(): string
    {
        return self::MODULO[$this->tipo] ?? self::MODULO[self::SICUREZZA];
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

    /**
     * Le foto, nell'ordine in cui sono numerate.
     *
     * L'ordine non è un vezzo: il testo del verbale le richiama per numero —
     * «[foto 2]» — e se cambiasse a ogni caricamento i richiami punterebbero
     * altrove.
     */
    public function foto(): HasMany
    {
        return $this->hasMany(FotoVerbale::class)->orderBy('ordine')->orderBy('id');
    }

    /**
     * I punti ripresi dalla lista note, nell'ordine in cui sono stati messi.
     *
     * Solo sui verbali di cantiere: in un verbale di sopralluogo le note del
     * cantiere non c'entrano — quello racconta cosa si è visto quel giorno, non
     * cosa era stato appuntato prima.
     */
    public function puntiNota(): HasMany
    {
        return $this->hasMany(PuntoNotaVerbale::class)->orderBy('ordine')->orderBy('id');
    }

    /**
     * Gli esiti delle verifiche ricorrenti del cantiere, nell'ordine
     * dell'elenco. Solo sui verbali di sopralluogo: è l'unico posto in cui si
     * dà l'esito di una verifica, perché è lì che si dice cosa si è visto.
     */
    public function esitiVerifiche(): HasMany
    {
        return $this->hasMany(EsitoVerifica::class)->orderBy('ordine')->orderBy('id');
    }
}

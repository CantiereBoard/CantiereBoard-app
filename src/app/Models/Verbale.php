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

    /**
     * Un provvedimento del CSE: contestazione, segnalazione al committente,
     * comunicazione all'ASL, sospensione, ripresa. Quale dei cinque lo dice
     * `provvedimento` (vedi `App\Support\ProvvedimentiCse`). È del modulo
     * sicurezza come il sopralluogo, da cui di solito nasce.
     */
    public const PROVVEDIMENTO = 'provvedimento';

    /** Quale modulo dev'essere in uso sul cantiere per ciascuna specie. */
    public const MODULO = [
        self::SICUREZZA => 'sicurezza',
        self::CANTIERE => 'verbali',
        self::PROVVEDIMENTO => 'sicurezza',
    ];

    protected $fillable = [
        'cantiere_id',
        'tipo',
        'provvedimento',
        'titolo',
        'data_verbale',
        'contenuto',
        'inosservanze',
        'proposte',
        'termine_adeguamento',
        'precedente_id',
        'esito',
        'esito_il',
        'esito_note',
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
        'inosservanze' => 'array',
        'proposte' => 'array',
        'termine_adeguamento' => 'date:Y-m-d',
        'esito_il' => 'date:Y-m-d',
    ];

    public function isInviato(): bool
    {
        return $this->stato === 'inviato';
    }

    public function isDiCantiere(): bool
    {
        return $this->tipo === self::CANTIERE;
    }

    public function isProvvedimento(): bool
    {
        return $this->tipo === self::PROVVEDIMENTO;
    }

    /**
     * La specie in una parola, per i nomi dei file: «cantiere»,
     * «sopralluogo», o quale provvedimento («contestazione», …).
     */
    public function specie(): string
    {
        return match ($this->tipo) {
            self::CANTIERE => 'cantiere',
            self::PROVVEDIMENTO => $this->provvedimento ?: 'provvedimento',
            default => 'sopralluogo',
        };
    }

    /**
     * Il nome della specie come si scrive in testa a un documento: «Verbale
     * di sopralluogo», «Contestazione scritta». Un posto solo, perché prima
     * ogni vista ripeteva «di cantiere o di sopralluogo» e una terza specie
     * sarebbe diventata un sopralluogo dappertutto.
     */
    public function nomeSpecie(): string
    {
        return match ($this->tipo) {
            self::CANTIERE => 'Verbale di cantiere',
            self::PROVVEDIMENTO => \App\Support\ProvvedimentiCse::nome($this->provvedimento),
            default => 'Verbale di sopralluogo',
        };
    }

    /**
     * L'inizio del nome dei file: «verbale-sopralluogo», «verbale-cantiere»,
     * «provvedimento-contestazione». In un fascicolo consegnato a terzi le
     * specie non si confondono.
     */
    public function prefissoFile(): string
    {
        return ($this->isProvvedimento() ? 'provvedimento-' : 'verbale-').$this->specie();
    }

    /** La linguetta del cantiere in cui sta: la sicurezza o i verbali DL. */
    public function scheda(): string
    {
        return $this->isDiCantiere() ? 'verbali' : 'sicurezza';
    }

    /** Il provvedimento da cui questo discende (la contestazione di una segnalazione). */
    public function precedente(): BelongsTo
    {
        return $this->belongsTo(self::class, 'precedente_id');
    }

    /** I provvedimenti che ne discendono. */
    public function seguiti(): HasMany
    {
        return $this->hasMany(self::class, 'precedente_id');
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

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Una lavorazione: la barra del diagramma, l'evento del calendario.
 *
 * Le date sono facoltative e vincolate ad andare in coppia (il database rifiuta
 * una lavorazione con un solo estremo). Senza date la lavorazione esiste
 * nell'elenco ma non è ancora collocata nel tempo.
 *
 * Il `tipo` distingue una lavorazione da una **milestone**: una data che conta
 * — consegna, collaudo, fine ponteggi — senza durata. Una milestone ha sempre
 * le date, e le ha uguali fra loro.
 */
class Lavorazione extends Model
{
    use HasFactory;

    /** Valori di `tipo`. Finiscono nel database: non vanno cambiati. */
    public const LAVORAZIONE = 'lavorazione';

    public const MILESTONE = 'milestone';

    protected $table = 'lavorazioni';

    protected $fillable = [
        'gantt_id',
        'parent_id',
        'assegnatario_type',
        'assegnatario_id',
        'nome',
        'tipo',
        'data_inizio',
        'data_fine',
        'avanzamento',
        'importo',
        'preventivo_id',
        'note',
        'confermata',
        // Aspetta una decisione — un preventivo, una pratica, il committente —
        // e compare nella dashboard fra le lavorazioni da programmare.
        'da_programmare',
        'ordine',
    ];

    protected $casts = [
        'data_inizio' => 'date',
        'data_fine' => 'date',
        'avanzamento' => 'integer',
        // I soldi non passano mai per un float: la somma di qualche centinaio
        // di righe accumulerebbe un errore visibile proprio dove non deve.
        'importo' => 'decimal:2',
        'confermata' => 'boolean',
        'da_programmare' => 'boolean',
        'ordine' => 'integer',
    ];

    /**
     * L'esclusività fra importo e forfait, tenuta qui perché il database non
     * può tenerla.
     *
     * Sarebbe un CHECK — è lì che stanno le altre invarianti delle lavorazioni,
     * perché valgono anche per chi scrive da console. Ma MariaDB rifiuta un
     * CHECK su una colonna che ha una foreign key con `ON DELETE SET NULL`, e
     * fra le due si tiene la foreign key: senza, eliminare un preventivo
     * lascerebbe delle lavorazioni a puntare a un accordo che non esiste più.
     *
     * Un'eccezione e non una correzione silenziosa: decidere qui quale dei due
     * valori buttare via vorrebbe dire scegliere al posto di chi ha scritto il
     * codice, e sbagliare la metà delle volte. Chi arriva da HTTP non ci
     * inciampa — il controller rifiuta la combinazione con una frase leggibile
     * prima di arrivare qui.
     */
    protected static function booted(): void
    {
        static::saving(function (self $lavorazione): void {
            if ($lavorazione->preventivo_id !== null && $lavorazione->importo !== null) {
                throw new LogicException(
                    "La lavorazione «{$lavorazione->nome}» è compresa in un preventivo a forfait "
                    .'e non può avere un importo suo: quei soldi sono già contati nel preventivo.'
                );
            }
        });
    }

    // --- Relazioni ---------------------------------------------------------

    public function gantt(): BelongsTo
    {
        return $this->belongsTo(Gantt::class);
    }

    /**
     * Il preventivo a forfait in cui questa lavorazione è compresa.
     *
     * Alternativo all'importo, mai insieme a lui: o la lavorazione ha un prezzo
     * suo, o è dentro una cifra già pattuita. A far rispettare l'alternativa è
     * il `saving` qui sopra, perché il database non può (vedi la migrazione).
     */
    public function preventivo(): BelongsTo
    {
        return $this->belongsTo(Preventivo::class);
    }

    /** L'impresa o l'artigiano incaricato (alias morph 'impresa' / 'artigiano'). */
    public function assegnatario(): MorphTo
    {
        return $this->morphTo();
    }

    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function sottoLavorazioni(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('ordine')->orderBy('id');
    }

    /** Il promemoria impostato su questa lavorazione, se c'è (al massimo uno). */
    public function promemoria(): HasOne
    {
        return $this->hasOne(Promemoria::class);
    }

    /** Lavorazioni da cui questa dipende: non può iniziare prima che finiscano. */
    public function dipendenze(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'lavorazione_dipendenze',
            'lavorazione_id',
            'dipende_da_id'
        );
    }

    /** Lavorazioni che dipendono da questa e slittano quando si sposta. */
    public function dipendenti(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'lavorazione_dipendenze',
            'dipende_da_id',
            'lavorazione_id'
        );
    }

    // --- Scope -------------------------------------------------------------

    /** Solo le lavorazioni collocate nel tempo: le uniche disegnabili. */
    public function scopeDatate(Builder $query): Builder
    {
        return $query->whereNotNull('data_inizio')->whereNotNull('data_fine');
    }

    public function scopeRadice(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    // --- Stato -------------------------------------------------------------

    public function haDate(): bool
    {
        return $this->data_inizio !== null && $this->data_fine !== null;
    }

    /** Compresa in un forfait: il suo valore sta nel preventivo, non qui. */
    public function isAForfait(): bool
    {
        return $this->preventivo_id !== null;
    }

    public function isSottoLavorazione(): bool
    {
        return $this->parent_id !== null;
    }

    /**
     * Una milestone è un istante, non un intervallo: `data_fine` uguale a
     * `data_inizio`, nessuna durata da tirare, un rombo invece di una barra.
     */
    public function isMilestone(): bool
    {
        return $this->tipo === self::MILESTONE;
    }

    /**
     * Durata in giorni interi, estremi inclusi.
     * Serve allo scheduling, che sposta le lavorazioni conservandone la durata.
     */
    public function durataGiorni(): ?int
    {
        return $this->haDate()
            ? $this->data_inizio->diffInDays($this->data_fine)
            : null;
    }
}

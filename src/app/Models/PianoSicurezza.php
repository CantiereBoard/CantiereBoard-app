<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Il PSC o il fascicolo dell'opera di un cantiere: uno per specie.
 *
 * Tiene solo quello che è del cantiere — i testi riscritti, le risposte alle
 * domande del contesto, i dati che l'anagrafica non ha — e le sue voci. Il
 * resto del documento lo compone ComposizionePiano partendo dallo studio e dal
 * catalogo. Vedi la migrazione create_piani_sicurezza per il perché.
 *
 * Non ha il trait BelongsToOrganization: appartiene al cantiere, e lo studio lo
 * eredita da lui. Ogni accesso parte da un cantiere già controllato.
 */
class PianoSicurezza extends Model
{
    protected $table = 'piani_sicurezza';

    public const PSC = 'psc';

    public const FASCICOLO = 'fascicolo';

    public const TIPI = [self::PSC, self::FASCICOLO];

    protected $fillable = [
        'cantiere_id',
        'tipo',
        'dati',
        'sezioni',
        'testi_rischi',
        'created_by',
    ];

    protected $casts = [
        'dati' => 'array',
        'sezioni' => 'array',
        'testi_rischi' => 'array',
    ];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** Chi l'ha creato: lui, o un amministratore, può eliminarlo. */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Le voci nell'ordine di stampa: è quello del cronoprogramma. */
    public function voci(): HasMany
    {
        return $this->hasMany(VocePiano::class)->orderBy('ordine')->orderBy('id');
    }

    public function revisioni(): HasMany
    {
        return $this->hasMany(RevisionePiano::class)->orderByDesc('numero');
    }

    /** Il nome del documento, per intero: «Piano di sicurezza e coordinamento». */
    public function nome(): string
    {
        return config("psc.documenti.{$this->tipo}.nome", $this->tipo);
    }

    public function sigla(): string
    {
        return config("psc.documenti.{$this->tipo}.sigla", $this->tipo);
    }
}

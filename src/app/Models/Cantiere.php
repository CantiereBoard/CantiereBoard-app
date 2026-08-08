<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Cantiere extends Model
{
    use HasFactory, BelongsToOrganization, BelongsToUsers;

    /**
     * Capacità assegnabili agli utenti con cui il cantiere è condiviso.
     * Per ora solo la condivisione; l'elenco può crescere in futuro.
     */
    public const CAPABILITIES = ['condividi'];

    protected $table = 'cantieri';

    protected $fillable = [
        'nome',
        'codice',
        'indirizzo',
        'comune',
        'committente',
        'committente_email',
        'direttore_lavori_nome',
        'direttore_lavori_email',
        'descrizione',
        'data_inizio',
        'data_fine_presunta',
        'stato',
        'token_pubblico',
    ];

    protected $casts = [
        'data_inizio' => 'date',
        'data_fine_presunta' => 'date',
    ];

    public function imprese(): BelongsToMany
    {
        return $this->belongsToMany(Impresa::class, 'cantiere_impresa')
            ->withPivot('ruolo', 'descrizione')
            ->withTimestamps();
    }

    public function artigiani(): BelongsToMany
    {
        return $this->belongsToMany(Artigiano::class, 'cantiere_artigiano')
            ->withPivot('descrizione')
            ->withTimestamps();
    }

    public function verbali(): HasMany
    {
        return $this->hasMany(Verbale::class);
    }

    /**
     * Diagrammi di Gantt del cantiere (modulo pianificazione).
     *
     * La relazione vive qui, sull'anagrafica condivisa, perché il cantiere è lo
     * stesso oggetto per tutti i moduli: è il modulo a dipendere dal cantiere,
     * non il contrario. A modulo spento la relazione semplicemente non viene
     * mai percorsa.
     */
    public function gantt(): HasMany
    {
        return $this->hasMany(Gantt::class);
    }

    /**
     * Documenti propri del cantiere (non quelli di imprese/artigiani).
     */
    public function documenti(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /**
     * Tutti i documenti che fanno riferimento a questo cantiere (anche di imprese/artigiani).
     */
    public function tuttiIDocumenti(): HasMany
    {
        return $this->hasMany(Document::class, 'cantiere_id');
    }

}

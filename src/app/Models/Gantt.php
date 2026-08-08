<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Un diagramma di Gantt di un cantiere.
 *
 * Un cantiere può averne più d'uno (fasi, lotti, scenari alternativi); il flag
 * mostra_in_calendario decide quali confluiscono nella vista calendario.
 *
 * Non ha organization_id né condivisione propria: eredita tutto dal cantiere,
 * che è l'entità condivisa. Chi vede il cantiere vede i suoi diagrammi, chi può
 * scrivere sul cantiere può modificarli.
 */
class Gantt extends Model
{
    use HasFactory;

    /** "Gantt" è invariante in italiano: niente pluralizzazione automatica. */
    protected $table = 'gantt';

    protected $fillable = [
        'cantiere_id',
        'nome',
        'mostra_in_calendario',
        'pubblico',
    ];

    protected $casts = [
        'mostra_in_calendario' => 'boolean',
        'pubblico' => 'boolean',
    ];

    /**
     * Il token non va mai serializzato per errore: chi lo ottiene accede al
     * feed senza autenticarsi. I controller lo espongono esplicitamente a chi
     * ha i permessi per vederlo.
     */
    protected $hidden = ['token_pubblico'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function lavorazioni(): HasMany
    {
        return $this->hasMany(Lavorazione::class)->orderBy('ordine')->orderBy('id');
    }

    /** Solo le lavorazioni di primo livello: le figlie stanno sotto il padre. */
    public function lavorazioniRadice(): HasMany
    {
        return $this->lavorazioni()->whereNull('parent_id');
    }

    // --- Pubblicazione -----------------------------------------------------

    /**
     * Rende il diagramma pubblico, generando il token se non c'è già.
     * Ripubblicare non rigenera il token: i calendari già sottoscritti
     * continuerebbero a puntare a un URL morto.
     */
    public function pubblica(): void
    {
        $this->pubblico = true;
        $this->token_pubblico ??= (string) Str::uuid();
        $this->save();
    }

    /**
     * Revoca la pubblicazione azzerando il token: chi aveva il vecchio link
     * non deve poter rientrare se il diagramma viene ripubblicato.
     */
    public function revocaPubblicazione(): void
    {
        $this->pubblico = false;
        $this->token_pubblico = null;
        $this->save();
    }

    // --- Permessi (delegati al cantiere) -----------------------------------

    /**
     * Il cantiere può risultare null: `gantt` non porta lo scope globale sul
     * tenant (è figlio del cantiere, non una radice), quindi il route-model
     * binding può recuperare un diagramma di un'altra organizzazione. Lo scope
     * su Cantiere lo rende irraggiungibile, e qui la cosa si traduce
     * correttamente in "non visibile" invece che in un errore.
     */
    public function isVisibleTo(User $user): bool
    {
        return $this->cantiere?->isVisibleTo($user) ?? false;
    }

    public function userCanWrite(User $user): bool
    {
        return $user->puoScrivere() && $this->isVisibleTo($user);
    }
}

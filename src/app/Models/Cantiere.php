<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUsers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Cantiere extends Model
{
    use HasFactory, BelongsToUsers;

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
        'descrizione',
        'data_inizio',
        'data_fine_presunta',
        'stato',
    ];

    protected $casts = [
        'data_inizio' => 'date',
        'data_fine_presunta' => 'date',
    ];

    public function imprese(): BelongsToMany
    {
        return $this->belongsToMany(Impresa::class, 'cantiere_impresa')
            ->withPivot('ruolo')
            ->withTimestamps();
    }

    public function artigiani(): BelongsToMany
    {
        return $this->belongsToMany(Artigiano::class, 'cantiere_artigiano')
            ->withTimestamps();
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

    /**
     * Utenti con accesso al cantiere, con ruolo e capabilities sul pivot.
     * (Override della relazione del trait per aggiungere i campi del pivot.)
     */
    public function utenti(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(CantiereUser::class)
            ->withPivot('role', 'capabilities')
            ->withTimestamps();
    }

    /** Ruolo dell'utente sul cantiere ('owner' | 'member') o null se non associato. */
    public function ruoloDi(User $user): ?string
    {
        return $this->utenti()->where('users.id', $user->id)->first()?->pivot?->role;
    }

    public function isOwner(User $user): bool
    {
        return $this->ruoloDi($user) === 'owner';
    }

    /**
     * Verifica se l'utente può eseguire una capability sul cantiere.
     * Admin globale e owner possono tutto.
     */
    public function userCan(User $user, string $capability): bool
    {
        if ($user->is_admin) {
            return true;
        }

        $pivot = optional($this->utenti()->where('users.id', $user->id)->first())->pivot;

        if (! $pivot) {
            return false;
        }

        if ($pivot->role === 'owner') {
            return true;
        }

        return in_array($capability, $pivot->capabilities ?? [], true);
    }
}

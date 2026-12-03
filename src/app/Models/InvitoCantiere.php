<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * L'invito a un cantiere per una persona di un altro studio, in attesa che
 * lo accetti. Vedi la migrazione `inviti_ai_cantieri` e docs/ospiti.md.
 *
 * Senza scope del tenant, di proposito: chi lo deve trovare è proprio una
 * persona di un altro studio. Lo si cerca sempre per email
 * (`scopePerUtente`) o dentro il proprio cantiere, mai per id nudo.
 */
class InvitoCantiere extends Model
{
    protected $table = 'cantiere_inviti';

    protected $fillable = ['cantiere_id', 'email', 'capabilities', 'invitato_da'];

    protected $casts = [
        'capabilities' => 'array',
    ];

    public static function normalizza(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function cantiere(): BelongsTo
    {
        // Chi riceve l'invito non è ancora dentro: lo scope del tenant gli
        // nasconderebbe il cantiere di cui deve leggere il nome.
        return $this->belongsTo(Cantiere::class)->withoutGlobalScopes();
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invitato_da');
    }

    /** Gli inviti indirizzati a questa persona. */
    public function scopePerUtente(Builder $query, User $utente): Builder
    {
        return $query->where('email', self::normalizza((string) $utente->email));
    }
}

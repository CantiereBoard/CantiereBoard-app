<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un corso di aggiornamento del coordinatore, o la sua abilitazione.
 *
 * Personale: appartiene a chi l'ha frequentato e a nessun altro, e non ha il
 * trait BelongsToOrganization perché non è un dato dello studio. Ogni query
 * parte da `user_id`.
 */
class CorsoAggiornamento extends Model
{
    protected $table = 'corsi_aggiornamento';

    public const TIPO_ABILITAZIONE = 'abilitazione';

    public const TIPO_AGGIORNAMENTO = 'aggiornamento';

    /** Quanti anni vale un corso: la finestra dentro cui si contano i crediti. */
    public const ANNI_VALIDITA = 5;

    /** Quanti crediti servono, sempre, dentro quella finestra. */
    public const QUOTA = 40;

    protected $fillable = [
        'user_id',
        'tipo',
        'titolo',
        'ente',
        'data',
        'crediti',
        'attestato_path',
        'attestato_nome',
        'attestato_dimensione',
        'note',
    ];

    protected $casts = [
        // Con il formato: una data serializzata a mezzanotte di Roma e
        // convertita in UTC diventerebbe il giorno prima.
        'data' => 'date:Y-m-d',
        'crediti' => 'float',
    ];

    protected $hidden = ['attestato_path'];

    protected $appends = ['valido_fino_al', 'ha_attestato'];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isAbilitazione(): bool
    {
        return $this->tipo === self::TIPO_ABILITAZIONE;
    }

    /**
     * L'ultimo giorno in cui i crediti contano.
     *
     * Cinque anni meno un giorno: un corso del 10 marzo 2021 vale fino al 9
     * marzo 2026 compreso. Contare anche il 10 sarebbe difendibile, ma fra le
     * due letture si sceglie quella che avvisa un giorno prima invece di uno
     * dopo.
     */
    public function validoFino(): Carbon
    {
        return $this->data->copy()->addYearsNoOverflow(self::ANNI_VALIDITA)->subDay();
    }

    public function getValidoFinoAlAttribute(): ?string
    {
        return $this->data?->copy()->addYearsNoOverflow(self::ANNI_VALIDITA)->subDay()->toDateString();
    }

    public function getHaAttestatoAttribute(): bool
    {
        return $this->attestato_path !== null;
    }
}

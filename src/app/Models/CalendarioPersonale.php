<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un calendario personale a cui l'utente si è iscritto: l'indirizzo iCal di
 * Google, Outlook, iCloud o di qualunque programma che ne pubblichi uno.
 *
 * Solo lettura: gli eventi si vedono in trasparenza sotto il foglio della
 * giornata, e non si scrive niente dall'altra parte.
 *
 * L'indirizzo è cifrato e non esce mai intero verso il browser: chi lo conosce
 * legge tutto il calendario, ed è per questo che i servizi lo chiamano
 * «indirizzo segreto». Al browser va solo l'host, per riconoscerlo.
 */
class CalendarioPersonale extends Model
{
    protected $table = 'calendari_personali';

    protected $fillable = ['user_id', 'nome', 'url', 'colore', 'attivo', 'letto_il', 'errore'];

    protected $casts = [
        'url' => 'encrypted',
        'attivo' => 'boolean',
        'letto_il' => 'datetime',
    ];

    protected $hidden = ['url'];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array<string, mixed> */
    public function perApi(): array
    {
        return [
            'id' => $this->id,
            'nome' => $this->nome,
            'host' => parse_url((string) $this->url, PHP_URL_HOST) ?: null,
            'colore' => $this->colore,
            'attivo' => (bool) $this->attivo,
            'letto_il' => $this->letto_il?->toIso8601String(),
            'errore' => $this->errore,
        ];
    }
}

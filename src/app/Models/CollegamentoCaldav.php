<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un account CalDAV da cui prendere le cose da fare: Nextcloud, ownCloud,
 * Radicale, Baïkal, SOGo, o qualunque server parli lo stesso protocollo.
 *
 * La password non esce mai verso il browser, e si salva cifrata: si può solo
 * sostituire. Su Nextcloud si consiglia una password per applicazione, che si
 * revoca da sola (vedi docs/cose-personali.md).
 */
class CollegamentoCaldav extends Model
{
    use BelongsToOrganization;

    protected $table = 'collegamenti_caldav';

    protected $fillable = ['user_id', 'nome', 'url', 'utente', 'password', 'letto_il', 'errore'];

    protected $casts = [
        'password' => 'encrypted',
        'letto_il' => 'datetime',
    ];

    protected $hidden = ['password'];

    public function utenteProprietario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function liste(): HasMany
    {
        return $this->hasMany(ListaCaldav::class, 'collegamento_caldav_id');
    }

    /** @return array<string, mixed> */
    public function perApi(): array
    {
        return [
            'id' => $this->id,
            'nome' => $this->nome,
            'url' => $this->url,
            'host' => parse_url((string) $this->url, PHP_URL_HOST) ?: null,
            'utente' => $this->utente,
            'letto_il' => $this->letto_il?->toIso8601String(),
            'errore' => $this->errore,
            'liste' => $this->liste->sortBy('nome', SORT_NATURAL | SORT_FLAG_CASE)->map(fn (ListaCaldav $l) => $l->perApi())->values()->all(),
        ];
    }
}

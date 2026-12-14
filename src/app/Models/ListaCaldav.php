<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un elenco di attività trovato su un server CalDAV: su Nextcloud, ognuno
 * degli elenchi dell'app Attività (e ogni calendario che accetta attività).
 *
 * Le attività non si copiano qui: si leggono da `url` quando servono (vedi
 * AttivitaCaldav). La riga tiene solo come mostrarlo — nome, colore — e se
 * mostrarlo.
 */
class ListaCaldav extends Model
{
    use BelongsToOrganization;

    protected $table = 'liste_caldav';

    protected $fillable = ['organization_id', 'user_id', 'collegamento_caldav_id', 'url', 'nome', 'colore', 'attiva', 'errore'];

    protected $casts = [
        'attiva' => 'boolean',
    ];

    public function collegamento(): BelongsTo
    {
        return $this->belongsTo(CollegamentoCaldav::class, 'collegamento_caldav_id');
    }

    /** @return array<string, mixed> */
    public function perApi(): array
    {
        return [
            'id' => $this->id,
            'collegamento_id' => $this->collegamento_caldav_id,
            'nome' => $this->nome,
            'colore' => $this->colore,
            'attiva' => (bool) $this->attiva,
            'errore' => $this->errore,
        ];
    }
}

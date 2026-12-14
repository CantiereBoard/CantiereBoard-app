<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una cosa da fare personale, scritta qui e non su un server CalDAV.
 *
 * Non riguarda un cantiere: è l'elenco di una persona — rinnovare l'iscrizione
 * all'ordine, chiamare il commercialista — dentro il suo studio. Le cose da
 * fare di un cantiere sono un'altra tabella (`cose_da_fare`) e un'altra cosa:
 * le vedono i colleghi, hanno un incaricato e uno stato.
 */
class CosaPersonale extends Model
{
    use BelongsToOrganization;

    protected $table = 'cose_personali';

    /** Le stesse tre delle cose da fare in studio (resources/js/lib/priorita.js). */
    public const PRIORITA = ['alta', 'media', 'bassa'];

    protected $fillable = ['user_id', 'titolo', 'note', 'scadenza', 'priorita', 'fatta_il'];

    protected $casts = [
        'scadenza' => 'date:Y-m-d',
        'fatta_il' => 'datetime',
    ];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return array<string, mixed> */
    public function perApi(): array
    {
        return [
            'id' => $this->id,
            'titolo' => $this->titolo,
            'note' => $this->note,
            'scadenza' => $this->scadenza?->toDateString(),
            'priorita' => $this->priorita,
            'fatta' => $this->fatta_il !== null,
            'fatta_il' => $this->fatta_il?->toIso8601String(),
        ];
    }
}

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

    /** Le colonne del kanban: le stesse di `CosaDaFare::COLONNE`. */
    public const COLONNE = CosaDaFare::COLONNE;

    protected $fillable = ['user_id', 'titolo', 'note', 'scadenza', 'priorita', 'in_corso_dal', 'in_attesa_dal', 'fatta_il'];

    protected $casts = [
        'scadenza' => 'date:Y-m-d',
        'in_corso_dal' => 'datetime',
        'in_attesa_dal' => 'datetime',
        'fatta_il' => 'datetime',
    ];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * La colonna del kanban, con la stessa precedenza delle cose da fare in
     * studio (`CosaDaFare::colonna`): fatta su tutto, poi l'attesa.
     */
    public function colonna(): string
    {
        return match (true) {
            $this->fatta_il !== null => 'fatta',
            $this->in_attesa_dal !== null => 'in_attesa',
            $this->in_corso_dal !== null => 'in_corso',
            default => 'da_fare',
        };
    }

    /**
     * Porta la voce in una colonna lasciando acceso solo il suo stato. Le date
     * restano quelle di prima se lo stato non cambia: rimettere in corso una
     * cosa già in corso non azzera da quando lo è.
     *
     * Non salva: la chiama `update` del controller insieme agli altri campi.
     */
    public function spostaIn(string $colonna): void
    {
        $adesso = now();

        $this->in_corso_dal = $colonna === 'in_corso' ? ($this->in_corso_dal ?? $adesso) : null;
        $this->in_attesa_dal = $colonna === 'in_attesa' ? ($this->in_attesa_dal ?? $adesso) : null;
        $this->fatta_il = $colonna === 'fatta' ? ($this->fatta_il ?? $adesso) : null;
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
            'colonna' => $this->colonna(),
            'in_corso_dal' => $this->in_corso_dal?->toIso8601String(),
            'in_attesa_dal' => $this->in_attesa_dal?->toIso8601String(),
            'creata_il' => $this->created_at?->toIso8601String(),
        ];
    }
}

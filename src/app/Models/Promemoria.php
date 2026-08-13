<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Un promemoria su una lavorazione: "avvisami il giorno tale".
 *
 * Alla scadenza il dispatcher lo trasforma in una consegna per ogni
 * destinatario (la campanella in-app), facoltativamente in una email, e in un
 * messaggio su ogni canale personale che il destinatario ha configurato
 * (ntfy, Telegram, …).
 */
class Promemoria extends Model
{
    use HasFactory;

    protected $table = 'lavorazione_promemoria';

    /** Solo a chi lo ha impostato. */
    public const DESTINATARI_AUTORE = 'autore';

    /** All'autore più tutti quelli con cui il cantiere è condiviso. */
    public const DESTINATARI_CANTIERE = 'cantiere';

    protected $fillable = [
        'lavorazione_id',
        'creato_da',
        'notifica_il',
        'nota',
        'via_email',
        'destinatari',
    ];

    protected $casts = [
        'notifica_il' => 'datetime',
        'inviato_il' => 'datetime',
        'via_email' => 'boolean',
    ];

    public function lavorazione(): BelongsTo
    {
        return $this->belongsTo(Lavorazione::class);
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creato_da');
    }

    public function consegne(): HasMany
    {
        return $this->hasMany(PromemoriaConsegna::class, 'promemoria_id');
    }

    /** Promemoria scaduti e non ancora spediti: la coda del dispatcher. */
    public function scopeDaInviare(Builder $query): Builder
    {
        return $query->whereNull('inviato_il')->where('notifica_il', '<=', now());
    }

    public function inviato(): bool
    {
        return $this->inviato_il !== null;
    }

    /**
     * Chi deve ricevere questo promemoria.
     *
     * Il nome non è `destinatari()` di proposito: quella è già una colonna, e
     * un metodo omonimo si presterebbe a essere scambiato per una relazione.
     *
     * L'autore c'è sempre, anche quando il promemoria è rivolto a tutto il
     * cantiere: chi imposta un avviso vuole riceverlo.
     *
     * @return Collection<int, User>
     */
    public function risolviDestinatari(): Collection
    {
        $autore = $this->autore;
        $soloAutore = collect($autore === null ? [] : [$autore]);

        if ($this->destinatari !== self::DESTINATARI_CANTIERE) {
            return $soloAutore;
        }

        // Il cantiere può mancare se la catena è stata spezzata da una
        // cancellazione concorrente: in quel caso resta almeno l'autore.
        $cantiere = $this->lavorazione?->gantt?->cantiere;

        if ($cantiere === null) {
            return $soloAutore;
        }

        return $cantiere->utenti()->get()
            ->concat($soloAutore)
            ->unique('id')
            ->values();
    }
}

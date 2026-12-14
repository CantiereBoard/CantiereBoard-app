<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un impegno sul foglio della giornata: un titolo, un giorno, un'ora di inizio
 * e una di fine.
 *
 * È di chi l'ha scritto e basta: nessuno scope di organizzazione, perché ogni
 * query parte già dall'utente (vedi la migrazione `create_giornata`).
 */
class ImpegnoGiornata extends Model
{
    protected $table = 'impegni_giornata';

    /** Da dove può nascere un impegno: l'elenco che il server accetta. */
    public const ORIGINI = ['manuale', 'cosa_da_fare', 'cosa_personale', 'attivita_caldav', 'documento', 'promemoria', 'lavorazione', 'aggiornamento', 'evento'];

    protected $fillable = [
        'user_id',
        'data',
        'ora_inizio',
        'ora_fine',
        'titolo',
        'note',
        'origine',
        'origine_id',
        'cantiere_id',
        'fatto',
    ];

    protected $casts = [
        // Con il formato: una data serializzata a mezzanotte di Roma e
        // convertita in UTC diventerebbe il giorno prima.
        'data' => 'date:Y-m-d',
        'fatto' => 'boolean',
        'origine_id' => 'integer',
        'cantiere_id' => 'integer',
    ];

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** @return array<string, mixed> */
    public function perApi(): array
    {
        return [
            'id' => $this->id,
            'data' => $this->data?->toDateString(),
            // «08:30» e non «08:30:00»: è quello che l'interfaccia scrive e
            // legge, e i secondi in un'agenda non vogliono dire niente.
            'ora_inizio' => substr((string) $this->ora_inizio, 0, 5),
            'ora_fine' => substr((string) $this->ora_fine, 0, 5),
            'titolo' => $this->titolo,
            'note' => $this->note,
            'origine' => $this->origine,
            'origine_id' => $this->origine_id,
            'cantiere_id' => $this->cantiere_id,
            'cantiere' => $this->cantiere?->nome,
            'fatto' => (bool) $this->fatto,
        ];
    }
}

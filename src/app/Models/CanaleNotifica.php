<?php

namespace App\Models;

use App\Notifiche\Canale;
use App\Notifiche\Registro;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un mezzo su cui un utente vuole ricevere le notifiche.
 *
 * Il tipo (`ntfy`, `telegram`, …) rimanda a una classe in
 * `config/notifiche.php`; `configurazione` è il blob che quella classe sa
 * leggere. Il modello non interpreta il contenuto: si limita a custodirlo e a
 * chiedere al canale di descriverlo quando serve mostrarlo.
 *
 * @property array<string, mixed> $configurazione
 */
class CanaleNotifica extends Model
{
    use HasFactory;

    /**
     * L'inflector di Laravel è inglese e da "CanaleNotifica" ricaverebbe
     * `canale_notificas`. È lo stesso inciampo di mansioni e imprese: i nomi
     * italiani vanno sempre dichiarati.
     */
    protected $table = 'canali_notifica';

    protected $fillable = [
        'user_id',
        'tipo',
        'etichetta',
        'configurazione',
        'attivo',
    ];

    protected $casts = [
        // Cifrato a riposo, per intero: contiene credenziali verso servizi
        // esterni che vanno rilette in chiaro a ogni invio, quindi non possono
        // essere un hash.
        'configurazione' => 'encrypted:array',
        'attivo' => 'boolean',
        'provato_il' => 'datetime',
    ];

    /**
     * La configurazione non esce mai così com'è: contiene segreti. Chi la
     * mostra passa da CanaliNotificaController, che li toglie.
     */
    protected $hidden = ['configurazione'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeAttivi(Builder $query): Builder
    {
        return $query->where('attivo', true);
    }

    /** L'implementazione che sa parlare con questo servizio, se esiste ancora. */
    public function canale(): ?Canale
    {
        return app(Registro::class)->per($this->tipo);
    }

    /**
     * Come chiamarlo nell'interfaccia: l'etichetta dell'utente se c'è, altrimenti
     * il riassunto che costruisce il canale (il topic, la chat…).
     */
    public function descrizione(): string
    {
        $canale = $this->canale();

        if ($canale === null) {
            return "Canale sconosciuto ({$this->tipo})";
        }

        return $this->etichetta ?: $canale->descrizione($this->configurazione ?? []);
    }
}

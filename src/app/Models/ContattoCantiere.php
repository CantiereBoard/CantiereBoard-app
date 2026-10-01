<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un contatto utile di un cantiere: chi c'entra senza lavorarci.
 *
 * O punta a un'anagrafica già registrata, o porta i propri dati addosso — e in
 * quel caso restano **del cantiere**, senza finire nell'anagrafica dello studio
 * (vedi la migrazione).
 *
 * Il modello sa rispondere alle stesse due domande per tutte e due le specie:
 * come si chiama (`etichetta`) e a che indirizzi si scrive (`indirizzi()`).
 * Quest'ultima ha la firma di `HaContatti::indirizzi()` apposta: è quella che
 * il verbale chiama su imprese e tecnici senza sapere cosa ha davanti.
 */
class ContattoCantiere extends Model
{
    protected $table = 'contatti_cantiere';

    /** Le anagrafiche a cui un contatto può puntare. */
    public const TIPI = ['impresa', 'artigiano', 'tecnico'];

    protected $fillable = [
        'cantiere_id',
        'anagrafica_type',
        'anagrafica_id',
        'ruolo',
        'ragione_sociale',
        'nome',
        'cognome',
        'telefono',
        'email',
        'pec',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'nota',
    ];

    protected $appends = ['etichetta', 'recapito_telefono', 'recapito_email'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function anagrafica(): MorphTo
    {
        return $this->morphTo('anagrafica');
    }

    public function isCollegato(): bool
    {
        return $this->anagrafica_type !== null && $this->anagrafica_id !== null;
    }

    /**
     * Come si chiama, da qualunque delle due specie arrivi.
     *
     * Per quello collegato il nome è **quello dell'anagrafica di adesso**, non
     * una copia fatta il giorno in cui lo si è aggiunto: un'impresa che cambia
     * ragione sociale la cambia dappertutto, e un contatto che continuasse a
     * chiamarla col vecchio nome sarebbe un secondo posto da correggere a mano.
     */
    public function getEtichettaAttribute(): string
    {
        if ($this->isCollegato()) {
            return $this->anagrafica?->etichetta() ?? '(anagrafica eliminata)';
        }

        if ($this->ragione_sociale) {
            return $this->ragione_sociale;
        }

        return trim("{$this->cognome} {$this->nome}") ?: '(senza nome)';
    }

    /** Il telefono da mostrare: il suo, o il primo referente dell'anagrafica. */
    public function getRecapitoTelefonoAttribute(): ?string
    {
        if (! $this->isCollegato()) {
            return $this->telefono;
        }

        return $this->anagrafica?->referenti->firstWhere('telefono', '!=', null)?->telefono;
    }

    /** L'email da mostrare: la sua, o la prima dell'anagrafica. */
    public function getRecapitoEmailAttribute(): ?string
    {
        return $this->isCollegato() ? ($this->anagrafica?->indirizzi()[0] ?? null) : $this->email;
    }

    /**
     * Gli indirizzi a cui si scrive.
     *
     * Stessa firma di `HaContatti::indirizzi()`: così un contatto può stare
     * accanto a imprese e tecnici dove si decide a chi mandare un verbale,
     * senza che quel codice debba chiedersi cosa ha davanti.
     *
     * @return list<string>
     */
    public function indirizzi(): array
    {
        if ($this->isCollegato()) {
            return $this->anagrafica?->indirizzi() ?? [];
        }

        return array_values(array_filter([$this->email]));
    }
}

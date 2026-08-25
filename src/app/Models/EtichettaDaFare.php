<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Un'etichetta da mettere sulle cose da fare in studio: telefonata, mail,
 * disegno, sopralluogo…
 *
 * L'elenco è dell'organizzazione e lo governa un amministratore: poche voci
 * condivise servono a filtrare, un elenco che ognuno allunga per conto proprio
 * si riempie di sinonimi e non serve a niente.
 */
class EtichettaDaFare extends Model
{
    use BelongsToOrganization, HasFactory;

    /** L'inflector inglese ricaverebbe `etichetta_da_fares`. */
    protected $table = 'etichette_da_fare';

    protected $fillable = ['organization_id', 'nome', 'icona', 'colore'];

    /**
     * Il nome della pivot è esplicito: Laravel dedurrebbe
     * `cosa_da_fare_etichetta_da_fare`, che non esiste.
     */
    public function coseDaFare(): BelongsToMany
    {
        return $this->belongsToMany(
            CosaDaFare::class,
            'etichette_cose_da_fare',
            'etichetta_da_fare_id',
            'cosa_da_fare_id',
        );
    }

    /**
     * Quante voci la portano: si dice prima di eliminarla, così si sa quante
     * ne resteranno senza.
     */
    public function quantiUtilizzi(): int
    {
        return $this->coseDaFare()->count();
    }
}

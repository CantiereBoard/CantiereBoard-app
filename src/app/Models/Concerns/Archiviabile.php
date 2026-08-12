<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Entità che si possono mettere da parte senza eliminarle.
 *
 * Un cantiere chiuso o un'impresa con cui non si lavora più restano dati
 * validi: i documenti vanno conservati e la scheda si deve poter ancora aprire.
 * Archiviare li toglie dagli elenchi di tutti i giorni, e basta.
 *
 * Niente scope globale, di proposito: uno scope globale nasconderebbe le righe
 * archiviate **ovunque**, comprese le relazioni già caricate e le pagine che
 * devono ancora mostrarle. Il filtro è esplicito negli elenchi, dove serve.
 */
trait Archiviabile
{
    public function scopeAttivi(Builder $query): Builder
    {
        return $query->whereNull('archiviato_il');
    }

    public function scopeArchiviati(Builder $query): Builder
    {
        return $query->whereNotNull('archiviato_il');
    }

    public function isArchiviato(): bool
    {
        return $this->archiviato_il !== null;
    }

    public function archivia(): void
    {
        // Riarchiviare non riscrive la data: quella originale dice quando la
        // cosa è uscita di scena, ed è l'informazione che interessa.
        if (! $this->isArchiviato()) {
            $this->archiviato_il = now();
            $this->save();
        }
    }

    public function ripristina(): void
    {
        $this->archiviato_il = null;
        $this->save();
    }
}

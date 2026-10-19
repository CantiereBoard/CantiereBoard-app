<?php

namespace App\Models\Concerns;

use App\Models\Allegato;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Storage;

/**
 * Più file attaccati a una riga: note, cose da fare, commenti.
 *
 * Le righe degli allegati non hanno una foreign key — sono polimorfe — e i
 * file li conosce solo PHP: tutt'e due se ne vanno qui, quando se ne va chi li
 * porta. Vale per le eliminazioni fatte **con il modello**: chi cancella in
 * blocco con una query, o lascia fare a una foreign key in cascata, chiama
 * `eliminaAllegati()` prima (vedi `EliminazioneCantiere`).
 */
trait HaAllegati
{
    protected static function bootHaAllegati(): void
    {
        static::deleting(function ($modello): void {
            $modello->eliminaAllegati();
        });
    }

    public function allegati(): MorphMany
    {
        return $this->morphMany(Allegato::class, 'allegabile')->orderBy('ordine')->orderBy('id');
    }

    /** Toglie righe e file, senza toccare la riga che li porta. */
    public function eliminaAllegati(): void
    {
        foreach ($this->allegati()->get() as $allegato) {
            Storage::disk('public')->delete($allegato->path);
            $allegato->delete();
        }
    }
}

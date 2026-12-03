<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Le sottoquery che dicono quali righe di un altro studio una persona può
 * caricare, perché partecipa a un loro cantiere (docs/ospiti.md).
 *
 * Partono tutte da `cantiere_user`: la condivisione è l'unica cosa che apre
 * un cantiere a chi non è dello studio. Contengono anche i cantieri del suo
 * studio, che lo scope farebbe passare comunque: tenerli fuori costerebbe una
 * join senza cambiare il risultato.
 */
final class CantieriOspite
{
    /** Gli id dei cantieri a cui la persona partecipa. */
    public static function di(User $utente): Builder
    {
        return DB::table('cantiere_user')->select('cantiere_id')->where('user_id', $utente->id);
    }

    /**
     * Gli id di una tabella pivot fra il cantiere e un'anagrafica, per i
     * cantieri della persona.
     */
    public static function collegati(User $utente, string $pivot, string $colonna): Builder
    {
        return DB::table($pivot)->select($colonna)->whereIn('cantiere_id', self::di($utente));
    }
}

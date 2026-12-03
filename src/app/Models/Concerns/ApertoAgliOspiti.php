<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Un modello di cui alcune righe di un altro studio passano lo scope del
 * tenant: quelle che stanno in un cantiere a cui la persona partecipa da
 * ospite (docs/ospiti.md).
 *
 * È l'unico varco in `OrganizationScope`, e ogni modello che lo apre dice da
 * sé quale riga passa, con `righePerOspite()`: il cantiere stesso, i suoi
 * figli che portano un organization_id, le anagrafiche collegate al cantiere.
 * Un modello che non implementa l'interfaccia resta chiuso come prima.
 *
 * Passare lo scope vuol dire **poter essere caricato**, non poter essere
 * visto o modificato da chiunque: i controller continuano a chiedere
 * `isVisibleTo` e le capacità, e gli elenchi della rubrica restano dello
 * studio (vedi VisibileATuttaLOrganizzazione::scopeVisibiliA).
 */
interface ApertoAgliOspiti
{
    /**
     * Restringe `$query` alle righe di altri studi che `$utente` può caricare.
     * Riceve una query già annidata in un `orWhere`: aggiunge condizioni, non
     * le apre con un `orWhere` suo.
     */
    public static function righePerOspite(Builder $query, User $utente): void;
}

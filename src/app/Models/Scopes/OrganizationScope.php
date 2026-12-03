<?php

namespace App\Models\Scopes;

use App\Models\Concerns\ApertoAgliOspiti;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Confina ogni query all'organizzazione dell'utente autenticato.
 *
 * È l'isolamento di base fra tenant: vale a monte di qualunque controller, così
 * una query dimenticata non può far trapelare dati di un altro cliente.
 *
 * Due eccezioni volute:
 *  - senza utente autenticato (comandi artisan, login, pagine pubbliche a token)
 *    il filtro non si applica: non c'è un'organizzazione a cui riferirsi;
 *  - il superadmin attraversa i confini, perché amministra l'installazione.
 *
 * E un varco, stretto: i modelli che implementano ApertoAgliOspiti lasciano
 * passare anche le righe di un altro studio che stanno in un cantiere a cui
 * l'utente partecipa da ospite (docs/ospiti.md). Ogni modello dice da sé
 * quali; gli altri restano chiusi.
 *
 * Lo scope non viene applicato al modello User: risolvere l'utente autenticato
 * richiede una query su users, che a sua volta applicherebbe lo scope, che a sua
 * volta richiederebbe l'utente autenticato. L'elenco utenti è filtrato
 * esplicitamente in UserController.
 */
class OrganizationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if ($user === null || $user->ruolo()->attraversaOrganizzazioni()) {
            return;
        }

        $colonna = $model->getTable().'.organization_id';

        if (! $model instanceof ApertoAgliOspiti) {
            $builder->where($colonna, $user->organization_id);

            return;
        }

        // Fra parentesi: un `orWhere` lasciato libero si mangerebbe le altre
        // condizioni della query, e il varco diventerebbe una porta.
        $builder->where(function (Builder $q) use ($colonna, $user, $model) {
            $q->where($colonna, $user->organization_id)
                ->orWhere(fn (Builder $ospite) => $model::righePerOspite($ospite, $user));
        });
    }
}

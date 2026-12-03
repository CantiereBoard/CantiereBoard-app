<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Un'anagrafica che **tutta l'organizzazione vede**, senza condivisione per
 * utente.
 *
 * Imprese, artigiani e tecnici sono la rubrica dello studio, non la rubrica di
 * chi li ha scritti. Due persone che lavorano insieme devono trovare la stessa
 * impresa con lo stesso numero di telefono: se uno la registra e un altro la
 * completa, chi non ce l'ha condivisa si ritrova a guardare una scheda a metà —
 * o a non trovarla affatto e a riscriverla, ed è così che un'anagrafica si
 * riempie di doppioni che divergono.
 *
 * I confini restano due, e bastano:
 *
 * - **il tenant**, garantito dallo scope globale (`BelongsToOrganization`):
 *   un'impresa di un altro studio non esiste proprio;
 * - **il cantiere**, che invece resta condiviso persona per persona: quello è
 *   il lavoro di qualcuno, e vederlo tutto non è affar di tutti.
 *
 * La firma è la stessa di `BelongsToUsers::scopeVisibiliA` perché i controller
 * chiamano `visibiliA($utente)` senza sapere quale anagrafica hanno davanti.
 * Dove convivono i due trait, questo vince — e lo si dichiara con `insteadof`,
 * così la scelta si legge nel modello invece di dipendere dall'ordine.
 *
 * Il pivot con gli utenti non sparisce: dice ancora **chi ha creato** la
 * scheda, che l'elenco mostra accanto al nome. Non dice più chi può vederla.
 */
trait VisibileATuttaLOrganizzazione
{
    public function scopeVisibiliA(Builder $query, User $user): Builder
    {
        // La rubrica è quella dello studio. Lo scope del tenant lascerebbe
        // passare anche le anagrafiche di un altro studio collegate a un
        // cantiere di cui si è ospiti (ApertoAgliOspiti): quelle si vedono
        // dentro il cantiere, non fra le proprie.
        if ($user->isSuperadmin()) {
            return $query;
        }

        return $query->where($this->getTable().'.organization_id', $user->organization_id);
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->organization_id === $user->organization_id || $user->isSuperadmin();
    }
}

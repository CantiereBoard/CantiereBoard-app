<?php

namespace App\Notifiche\Canali;

use App\Notifiche\Canale;

/**
 * Quello che quasi tutti i canali fanno allo stesso modo.
 *
 * Esiste per una ragione sola: aggiungere un metodo all'interfaccia non deve
 * costringere a scrivere lo stesso corpo in ogni classe. Il canale che ha
 * qualcosa di diverso da dire lo sovrascrive — le push del browser, per
 * esempio, non si configurano compilando un modulo.
 */
abstract class CanaleBase implements Canale
{
    public function modo(): string
    {
        return self::DA_MODULO;
    }

    public function datiInterfaccia(): array
    {
        return [];
    }
}

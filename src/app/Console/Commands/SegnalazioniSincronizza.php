<?php

namespace App\Console\Commands;

use App\Services\SegnalazioniRedmine;
use Illuminate\Console\Command;

/**
 * Il giro periodico delle segnalazioni: manda a Redmine quelle rimaste
 * indietro, ne rilegge lo stato e inoltra le risposte. Gira ogni cinque
 * minuti dallo scheduler.
 */
class SegnalazioniSincronizza extends Command
{
    protected $signature = 'segnalazioni:sincronizza';

    protected $description = 'Invia a Redmine le segnalazioni in attesa, ne aggiorna lo stato e inoltra le risposte';

    public function handle(SegnalazioniRedmine $redmine): int
    {
        if (! $redmine->configurato()) {
            $this->line('Redmine non è configurato (REDMINE_URL, REDMINE_API_KEY): niente da fare.');

            return self::SUCCESS;
        }

        $conto = $redmine->sincronizza();
        $this->info("Inviate {$conto['inviate']}, aggiornate {$conto['aggiornate']}, risposte inoltrate {$conto['risposte']}.");

        return self::SUCCESS;
    }
}

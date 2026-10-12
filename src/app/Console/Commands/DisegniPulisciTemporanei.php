<?php

namespace App\Console\Commands;

use App\Models\Disegno;
use Illuminate\Console\Command;

/**
 * Toglie i disegni temporanei rimasti indietro.
 *
 * Un disegno aperto «senza salvarlo» se ne va quando lo si chiude, ed è il
 * browser a dirlo al server. Ma un browser si chiude anche di colpo — la
 * batteria, la scheda uccisa dal telefono — e allora la riga e il suo file
 * restano lì, invisibili a tutti. Questo comando li raccoglie.
 *
 * Un giorno di margine: nessuno tiene una tavola aperta in consultazione così
 * a lungo, e cancellarla sotto gli occhi di chi la sta guardando sarebbe
 * peggio che lasciarla qualche ora di troppo.
 */
class DisegniPulisciTemporanei extends Command
{
    protected $signature = 'disegni:pulisci-temporanei';

    protected $description = 'Elimina i disegni temporanei rimasti aperti da più di un giorno';

    public function handle(): int
    {
        $tolti = Disegno::eliminaTemporaneiScaduti();

        $this->info($tolti === 0
            ? 'Nessun disegno temporaneo da togliere.'
            : "Disegni temporanei tolti: {$tolti}.");

        return self::SUCCESS;
    }
}

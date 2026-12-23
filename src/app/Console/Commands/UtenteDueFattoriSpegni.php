<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DueFattori;
use Illuminate\Console\Command;

/**
 * Spegne la verifica in due passaggi di un utente, dalla console.
 *
 * Dall'interfaccia la toglie chi amministra lo studio. Il superadmin però non
 * ha nessuno sopra di sé, e nemmeno l'amministratore unico di uno studio: se
 * perdono il telefono e i codici di riserva, la porta che resta è questa, che
 * richiede già l'accesso al server.
 */
class UtenteDueFattoriSpegni extends Command
{
    protected $signature = 'utente:due-fattori-spegni {utente : Email o id dell\'utente}';

    protected $description = 'Spegne la verifica in due passaggi di un utente che ha perso il telefono e i codici di riserva';

    public function handle(): int
    {
        $chi = (string) $this->argument('utente');
        $utente = User::query()->where('email', $chi)->orWhere('id', ctype_digit($chi) ? (int) $chi : 0)->first();

        if ($utente === null) {
            $this->error("Nessun utente «{$chi}».");

            return self::FAILURE;
        }

        if (! DueFattori::attiva($utente)) {
            $this->info("{$utente->email} non ha la verifica in due passaggi accesa.");

            return self::SUCCESS;
        }

        DueFattori::spegni($utente);
        $this->info("Verifica in due passaggi spenta per {$utente->email}: al prossimo accesso basta la password.");

        return self::SUCCESS;
    }
}

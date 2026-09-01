<?php

namespace App\Console\Commands;

use App\Enums\Ruolo;
use App\Models\Organization;
use App\Models\User;
use App\Regole\PasswordSicura;
use App\Support\Moduli;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AdminCrea extends Command
{
    protected $signature = 'admin:crea
                            {--email= : Email dell\'amministratore}
                            {--name=  : Nome visualizzato}
                            {--password= : Password (min. 12 caratteri)}
                            {--org= : Slug dell\'organizzazione (default: la prima esistente)}
                            {--ruolo= : superadmin oppure admin (default: superadmin se non ne esiste già uno)}
                            {--aggiorna : Se l\'email esiste già, aggiorna quell\'utente invece di fallire}';

    protected $description = 'Crea (o aggiorna) un utente amministratore';

    public function handle(): int
    {
        $email = $this->option('email') ?: $this->ask('Email amministratore');
        $name = $this->option('name') ?: $this->ask('Nome visualizzato', 'Amministratore');
        $password = $this->option('password') ?: $this->secret('Password (min. 12 caratteri)');

        $organizzazione = $this->organizzazione();

        if ($organizzazione === null) {
            $this->error('Nessuna organizzazione trovata: esegui prima "php artisan migrate".');

            return self::FAILURE;
        }

        $esistente = User::where('email', $email)->first();
        $aggiorna = $esistente !== null && $this->option('aggiorna');

        // Senza --aggiorna il comportamento resta quello di prima: fallire su
        // un'email già presente, per non sovrascrivere un account per sbaglio.
        if ($esistente !== null && ! $aggiorna) {
            $this->error("L'email {$email} è già registrata. Usa --aggiorna per reimpostare quell'utente.");

            return self::FAILURE;
        }

        $ruolo = $this->ruolo($esistente);

        $validation = Validator::make(
            ['email' => $email, 'password' => $password, 'ruolo' => $ruolo->value],
            [
                'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($esistente?->id)],
                'password' => ['required', PasswordSicura::regola()],
                'ruolo' => ['required', Rule::in([Ruolo::Superadmin->value, Ruolo::Admin->value])],
            ]
        );

        if ($validation->fails()) {
            foreach ($validation->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = $esistente ?? new User;
        $user->organization_id = $esistente?->organization_id ?? $organizzazione->id;
        $user->name = $name;
        $user->email = $email;
        $user->password = Hash::make($password);
        $user->role = $ruolo;
        $user->save();

        // Un amministratore appena creato senza moduli attivi si troverebbe
        // davanti un'applicazione vuota: gli concediamo tutti quelli che la sua
        // organizzazione ha a disposizione.
        if (! $aggiorna) {
            $user->sincronizzaModuli(array_intersect(
                array_keys(Moduli::assegnabili()),
                $organizzazione->moduliAttivi()
            ));
        }

        $verbo = $aggiorna ? 'aggiornato' : 'creato';
        $this->info("Amministratore {$verbo}: {$user->email} (id {$user->id}, ruolo {$ruolo->value}, organizzazione {$organizzazione->slug})");

        return self::SUCCESS;
    }

    private function organizzazione(): ?Organization
    {
        if ($slug = $this->option('org')) {
            $organizzazione = Organization::where('slug', $slug)->first();

            if ($organizzazione === null) {
                $this->error("Organizzazione «{$slug}» inesistente.");
            }

            return $organizzazione;
        }

        return Organization::orderBy('id')->first();
    }

    /**
     * Il primo amministratore di un'installazione è il superadmin; i successivi
     * sono admin, salvo indicazione esplicita con --ruolo.
     */
    private function ruolo(?User $esistente): Ruolo
    {
        if ($scelto = $this->option('ruolo')) {
            return Ruolo::tryFrom($scelto) ?? Ruolo::Admin;
        }

        if ($esistente !== null) {
            return $esistente->ruolo();
        }

        $esisteSuperadmin = User::where('role', Ruolo::Superadmin->value)->exists();

        return $esisteSuperadmin ? Ruolo::Admin : Ruolo::Superadmin;
    }
}

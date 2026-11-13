<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Moduli;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Crea un nuovo tenant e ne popola i tipi di documento predefiniti.
 *
 * In un'installazione self-hosted non serve mai: l'organizzazione di default
 * nasce con la migration. È il punto d'ingresso del provisioning SaaS.
 */
class OrganizzazioneCrea extends Command
{
    protected $signature = 'org:crea
                            {nome : Nome dell\'organizzazione}
                            {--slug= : Identificativo breve (default: derivato dal nome)}
                            {--piano= : Etichetta del piano commerciale}
                            {--moduli=* : Moduli concessi (default: tutti quelli community)}';

    protected $description = 'Crea una nuova organizzazione (tenant)';

    public function handle(): int
    {
        $nome = $this->argument('nome');
        $slug = $this->option('slug') ?: Str::slug($nome);

        if (Organization::where('slug', $slug)->exists()) {
            $this->error("Esiste già un'organizzazione con slug «{$slug}».");

            return self::FAILURE;
        }

        $moduli = $this->option('moduli') ?: array_keys(Moduli::assegnabili());

        $sconosciuti = array_diff($moduli, Moduli::chiavi());

        if ($sconosciuti !== []) {
            $this->error('Moduli inesistenti: '.implode(', ', $sconosciuti));

            return self::FAILURE;
        }

        $organizzazione = Organization::create([
            'nome' => $nome,
            'slug' => $slug,
            'piano' => $this->option('piano'),
            'attiva' => true,
        ]);

        $adesso = now();

        DB::table('module_organization')->insert(array_map(fn (string $modulo) => [
            'organization_id' => $organizzazione->id,
            'module' => $modulo,
            'attivo' => true,
            'created_at' => $adesso,
            'updated_at' => $adesso,
        ], $moduli));

        // Il seeder dà gli elenchi di partenza solo a chi non ne ha: chiamarlo
        // qui evita che il nuovo tenant parta a vuoto, senza toccare gli altri.
        $this->call('db:seed', ['--force' => true]);

        $this->info("Organizzazione creata: {$organizzazione->nome} (slug {$organizzazione->slug}, id {$organizzazione->id})");
        $this->line('Moduli concessi: '.implode(', ', $moduli));
        $this->line("Crea il primo amministratore con: php artisan admin:crea --org={$slug} --ruolo=admin");

        return self::SUCCESS;
    }
}

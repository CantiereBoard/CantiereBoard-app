<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Moduli;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Accende e spegne i moduli concessi a un'organizzazione.
 *
 * È la leva commerciale del SaaS: un cambio di piano passa da qui e ha effetto
 * immediato su tutti gli utenti del tenant, senza doverli toccare uno per uno.
 */
class OrganizzazioneModuli extends Command
{
    protected $signature = 'org:moduli
                            {slug : Slug dell\'organizzazione}
                            {--attiva=* : Moduli da concedere}
                            {--disattiva=* : Moduli da revocare}
                            {--scade= : Data di scadenza dei moduli concessi (AAAA-MM-GG)}';

    protected $description = 'Mostra o modifica i moduli concessi a un\'organizzazione';

    public function handle(): int
    {
        $organizzazione = Organization::where('slug', $this->argument('slug'))->first();

        if ($organizzazione === null) {
            $this->error("Organizzazione «{$this->argument('slug')}» inesistente.");

            return self::FAILURE;
        }

        $attiva = $this->option('attiva');
        $disattiva = $this->option('disattiva');

        $sconosciuti = array_diff([...$attiva, ...$disattiva], Moduli::chiavi());

        if ($sconosciuti !== []) {
            $this->error('Moduli inesistenti: '.implode(', ', $sconosciuti));

            return self::FAILURE;
        }

        $adesso = now();
        $scade = $this->option('scade');

        foreach ($attiva as $modulo) {
            $riga = DB::table('module_organization')
                ->where('organization_id', $organizzazione->id)
                ->where('module', $modulo);

            // updateOrInsert scriverebbe created_at anche sugli aggiornamenti,
            // falsando la data in cui il modulo è stato concesso la prima volta.
            if ($riga->exists()) {
                $riga->update(['attivo' => true, 'scade_il' => $scade, 'updated_at' => $adesso]);
            } else {
                DB::table('module_organization')->insert([
                    'organization_id' => $organizzazione->id,
                    'module' => $modulo,
                    'attivo' => true,
                    'scade_il' => $scade,
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ]);
            }
        }

        foreach ($disattiva as $modulo) {
            DB::table('module_organization')
                ->where('organization_id', $organizzazione->id)
                ->where('module', $modulo)
                ->update(['attivo' => false, 'updated_at' => $adesso]);
        }

        $this->info("Moduli attivi per «{$organizzazione->nome}»:");

        foreach ($organizzazione->moduliAttivi() as $modulo) {
            $meta = Moduli::meta($modulo);
            $core = ($meta['core'] ?? false) ? ' (sempre attivo)' : '';
            $this->line("  {$meta['icona']} {$modulo} — {$meta['nome']}{$core}");
        }

        $spenti = array_diff(Moduli::chiavi(), $organizzazione->moduliAttivi());

        if ($spenti !== []) {
            $this->line('Non attivi: '.implode(', ', $spenti));
        }

        return self::SUCCESS;
    }
}

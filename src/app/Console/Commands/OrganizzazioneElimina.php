<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\EliminazioneOrganizzazione;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Elimina uno o più studi con tutto quello che hanno, file compresi.
 *
 * Serve a separare un'installazione in due (docs/bunt.md): nella copia nuova si
 * eliminano gli studi che restano nella vecchia (`--tutte-tranne`), nella
 * vecchia lo studio che è partito.
 *
 * **Di default non scrive niente**: mostra cosa se ne andrebbe e si ferma.
 * Scrive solo con `--esegui`. Non si annulla: prima si fa il backup.
 */
class OrganizzazioneElimina extends Command
{
    protected $signature = 'org:elimina
                            {slug?* : Slug degli studi da eliminare}
                            {--tutte-tranne= : Elimina tutti gli studi tranne questo (slug)}
                            {--esegui : Elimina davvero (senza, mostra solo cosa succederebbe)}';

    protected $description = 'Elimina uno o più studi con cantieri, anagrafiche, persone e file';

    private const PER_SEZIONE = 25;

    public function handle(EliminazioneOrganizzazione $eliminazione): int
    {
        $studi = $this->studi();

        if ($studi === null) {
            return self::FAILURE;
        }

        if (! $this->option('esegui')) {
            foreach ($studi as $studio) {
                $this->mostra($eliminazione->pianifica($studio));
            }

            $rimasti = Organization::query()->whereNotIn('id', array_map(fn ($s) => $s->id, $studi))->orderBy('nome')->pluck('nome')->all();
            $this->newLine();
            $this->line('<comment>Studi che restano ('.count($rimasti).')</comment>: '.($rimasti === [] ? 'nessuno' : implode(', ', $rimasti)));
            $this->newLine();
            $this->warn('Prova a vuoto: non è stato scritto niente.');
            $this->line('Per eseguire si rilancia lo stesso comando con --esegui. Non si annulla: prima il backup.');

            return self::SUCCESS;
        }

        foreach ($studi as $studio) {
            $nome = $studio->nome;

            try {
                $piano = $eliminazione->esegui($studio);
            } catch (RuntimeException $e) {
                $this->error("«{$nome}»: ".$e->getMessage());

                return self::FAILURE;
            } catch (Throwable $e) {
                // I cantieri già eliminati restano eliminati, lo studio resta in
                // piedi con quello che gli rimane: rilanciando si riprende da lì.
                $this->error("«{$nome}»: eliminazione interrotta. Lo studio esiste ancora con quello che non è stato tolto; rilancia il comando per finire.");
                $this->line('Causa: '.$e->getMessage());

                return self::FAILURE;
            }

            $this->info("Eliminato «{$nome}»: ".count($piano['cantieri']).' cantieri, '.count($piano['utenti']).' persone.');
        }

        return self::SUCCESS;
    }

    /** @return list<Organization>|null */
    private function studi(): ?array
    {
        $slug = (array) $this->argument('slug');
        $tranne = $this->option('tutte-tranne');

        if (($slug === []) === ($tranne === null)) {
            $this->error('Indica gli studi da eliminare per slug, oppure --tutte-tranne=<slug> (non tutti e due).');

            return null;
        }

        if ($tranne !== null) {
            if (! Organization::query()->where('slug', $tranne)->exists()) {
                $this->error("Nessuno studio con slug «{$tranne}»: non elimino niente.");

                return null;
            }

            return Organization::query()->where('slug', '!=', $tranne)->orderBy('id')->get()->all();
        }

        $studi = [];
        foreach ($slug as $s) {
            $studio = Organization::query()->where('slug', $s)->first();

            if ($studio === null) {
                $this->error("Nessuno studio con slug «{$s}»: non elimino niente.");

                return null;
            }

            $studi[] = $studio;
        }

        return $studi;
    }

    /** @param  array<string, mixed>  $piano */
    private function mostra(array $piano): void
    {
        $s = $piano['studio'];
        $this->newLine();
        $this->line("<options=bold>{$s['nome']}</> ({$s['slug']})".($s['attiva'] ? '' : ' · sospeso'));
        $this->line("  {$piano['imprese']} imprese, {$piano['artigiani']} artigiani, {$piano['tecnici']} tecnici, {$piano['documenti_anagrafiche']} documenti delle anagrafiche");

        if ($piano['superadmin'] !== []) {
            $this->error('  Contiene un superadmin ('.implode(', ', $piano['superadmin']).'): con --esegui verrà rifiutato. Spostalo prima in uno studio che resta.');
        }

        $this->sezione('Persone', $piano['utenti']);
        $this->sezione('Cantieri', $piano['cantieri']);
        $this->sezione('Persone di altri studi che perdono l\'accesso da ospiti a questi cantieri', $piano['ospiti_persi']);
        $this->sezione('Cantieri di altri studi in cui le persone di questo erano ospiti', $piano['ospitalita_perse']);
    }

    /** @param  list<string>  $voci */
    private function sezione(string $titolo, array $voci): void
    {
        if ($voci === []) {
            return;
        }

        $this->line('  <comment>'.$titolo.' ('.count($voci).')</comment>');

        foreach (array_slice($voci, 0, self::PER_SEZIONE) as $voce) {
            $this->line("    · {$voce}");
        }

        if (count($voci) > self::PER_SEZIONE) {
            $this->line('    … e altri '.(count($voci) - self::PER_SEZIONE));
        }
    }
}

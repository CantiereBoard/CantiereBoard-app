<?php

namespace App\Console\Commands;

use App\Support\Demo;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Riporta la demo allo stato di partenza: database da zero, file cancellati,
 * dati di esempio rigenerati con le date di oggi.
 *
 * Lo lancia lo scheduler ogni notte (routes/console.php), e a mano si lancia
 * per provare o dopo un rilascio che ha cambiato il seeder.
 *
 * **Cancella tutto.** Per questo parte solo dove config/demo.php lo consente:
 * DEMO=true e DEMO_HOST uguale all'host di APP_URL. Sono due righe diverse del
 * `.env`, e una sola copiata per sbaglio sulla produzione non basta.
 *
 * Mentre si svuotano file e database l'applicazione è in manutenzione: pagina
 * «torno subito», invece di visitatori che vedono sparire i dati sotto le mani
 * o caricano un file in un database che sta per essere svuotato. Si riapre
 * prima di rigenerare i dati di esempio, perché il seeder li crea passando
 * dalle API, e in manutenzione anche le sue richieste riceverebbero un 503.
 * Per quei venti secondi, alle tre di notte, un visitatore vedrebbe la demo
 * riempirsi: è un prezzo che si paga volentieri per avere i dati creati come
 * li crea un utente.
 */
class DemoRipristina extends Command
{
    protected $signature = 'demo:ripristina
                            {--forza : Non chiedere conferma (lo usa lo scheduler)}';

    protected $description = 'Azzera la demo e la ricrea con i dati di esempio (solo con DEMO=true)';

    public function handle(): int
    {
        if (! Demo::ripristinoConsentito()) {
            $this->error('Questa non è una demo: il ripristino cancellerebbe tutto, e non parte.');
            $this->line('Servono DEMO=true e DEMO_HOST uguale all\'host di APP_URL ('
                .(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'non impostato').').');

            return self::FAILURE;
        }

        // Da root i file e le cartelle ricreati restano di root, e la notte dopo
        // lo scheduler, che gira come www-data, non riesce né a cancellarli né
        // a scriverci dentro: il ripristino fallisce e la demo resta in
        // manutenzione. Il chown all'avvio di `app` rimette a posto i
        // proprietari e nasconde la causa.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->error('Da root no: i file ricreati resterebbero di root e il ripristino notturno, che gira come www-data, fallirebbe.');
            $this->line('Lancialo come www-data: docker compose exec -u www-data app php artisan demo:ripristina --forza');

            return self::FAILURE;
        }

        if (! $this->option('forza') && ! $this->confirm('Cancello database e file della demo e la ricreo?')) {
            return self::FAILURE;
        }

        $inizio = microtime(true);
        Artisan::call('down', ['--retry' => 60]);

        try {
            $this->info('==> file');
            $this->svuotaFile();
            $this->giraLog();

            $this->info('==> database');
            Artisan::call('migrate:fresh', ['--force' => true]);
            Artisan::call('db:seed', ['--force' => true]);

            // Contatori dei tentativi, eventi dei calendari, sessioni: niente
            // di quello che c'era prima deve sopravvivere al giorno nuovo.
            Cache::flush();

            Artisan::call('up');

            $this->info('==> dati di esempio');
            $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
        } catch (Throwable $e) {
            // Una demo a metà va in manutenzione e ci resta: meglio la pagina
            // «torno subito» che un programma vuoto o rotto. Il log dice perché.
            report($e);
            Artisan::call('down', ['--retry' => 60]);
            $this->error('Ripristino fallito: '.$e->getMessage());
            $this->line('La demo resta in manutenzione. Dopo aver corretto, rilancia il comando.');

            return self::FAILURE;
        }

        $this->info(sprintf('Demo ripristinata in %.1f secondi.', microtime(true) - $inizio));

        return self::SUCCESS;
    }

    /** Tutto il disco dei file caricati, tranne il segnaposto del repository. */
    private function svuotaFile(): void
    {
        $disco = Storage::disk('public');

        foreach ($disco->directories() as $cartella) {
            $disco->deleteDirectory($cartella);
        }

        foreach ($disco->files() as $file) {
            if (basename($file) !== '.gitignore') {
                $disco->delete($file);
            }
        }

        // Anche gli archivi dei cantieri esportati, che stanno fuori dal disco.
        $esportazioni = storage_path('app/esportazioni');
        if (is_dir($esportazioni)) {
            foreach (glob($esportazioni.'/*') ?: [] as $file) {
                is_dir($file) ? $this->rimuovi($file) : @unlink($file);
            }
        }
    }

    /**
     * Il log del giorno prima diventa laravel.log.1, e quello di due giorni fa
     * se ne va.
     *
     * Il canale `single` non ruota mai, e sulla demo chiunque può far
     * scrivere righe al log (un errore provocato apposta porta con sé la sua
     * traccia). Senza un taglio cresce per sempre su un disco che è lo stesso
     * della produzione. Un giorno resta, perché è quello che serve per capire
     * chi ha fatto cosa la notte che qualcosa è andato storto; il registro
     * attività, nel database, si azzera comunque qui sotto.
     *
     * Dopo lo svuotamento dei file e prima del database: se il ripristino
     * fallisce, il perché finisce nel log nuovo e si legge subito.
     */
    private function giraLog(): void
    {
        $log = storage_path('logs/laravel.log');

        if (is_file($log)) {
            @rename($log, $log.'.1');
        }
    }

    private function rimuovi(string $cartella): void
    {
        foreach (glob($cartella.'/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $voce) {
            is_dir($voce) ? $this->rimuovi($voce) : @unlink($voce);
        }
        @rmdir($cartella);
    }
}

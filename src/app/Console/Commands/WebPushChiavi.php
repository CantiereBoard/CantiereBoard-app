<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/**
 * Genera la coppia di chiavi VAPID per le push del browser.
 *
 * Si esegue **una volta sola** per installazione. Le chiavi identificano il
 * server presso i servizi di push: cambiarle dopo che qualcuno si è iscritto
 * rende inservibili tutte le iscrizioni esistenti, e ogni utente dovrebbe
 * riattivare le notifiche su ogni suo dispositivo. Per questo il comando si
 * rifiuta di sovrascriverle senza `--forza`.
 */
class WebPushChiavi extends Command
{
    protected $signature = 'webpush:chiavi {--forza : Rigenera anche se ce ne sono già}';

    protected $description = 'Genera le chiavi VAPID da mettere in src/.env';

    public function handle(): int
    {
        if (! class_exists(VAPID::class)) {
            $this->error('Manca la libreria delle push: esegui `composer install` nel container app.');

            return self::FAILURE;
        }

        if (config('notifiche.vapid.privata') && ! $this->option('forza')) {
            $this->warn('Le chiavi VAPID sono già impostate.');
            $this->line('Rigenerarle rende inservibili tutte le iscrizioni esistenti:');
            $this->line('ogni utente dovrebbe riattivare le notifiche su ogni dispositivo.');
            $this->line('Se è davvero quello che vuoi, ripeti con --forza.');

            return self::FAILURE;
        }

        $chiavi = VAPID::createVapidKeys();

        $this->info('Chiavi generate. Copiale in src/.env:');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY='.$chiavi['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$chiavi['privateKey']);
        $this->line('VAPID_SUBJECT=mailto:tuo@indirizzo.it');
        $this->newLine();
        $this->comment('Poi: php artisan config:clear');
        $this->comment('La chiave privata è un segreto: chi ce l\'ha può mandare notifiche a nome tuo.');

        return self::SUCCESS;
    }
}

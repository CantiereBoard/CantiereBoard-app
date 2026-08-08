<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Attività pianificate
|--------------------------------------------------------------------------
|
| Perché girino serve un solo processo che tenga lo scheduler in vita:
|
|     docker compose exec -d app php artisan schedule:work
|
| oppure una riga di cron sull'host che chiami `schedule:run` ogni minuto.
| Senza, i promemoria restano in attesa e non vengono mai spediti.
|
*/

// Ogni minuto: la risoluzione con cui l'utente imposta l'orario di un
// promemoria è il minuto, quindi controllare più di rado li farebbe arrivare
// in ritardo. withoutOverlapping evita che un giro lento si accavalli al
// successivo e provi a spedire due volte gli stessi promemoria.
Schedule::command('promemoria:invia')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

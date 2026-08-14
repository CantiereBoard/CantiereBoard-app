<?php

use App\Notifiche\Canali\CanaleEmail;
use App\Notifiche\Canali\CanaleNtfy;
use App\Notifiche\Canali\CanaleTelegram;
use App\Notifiche\Canali\CanaleWebPush;

return [

    /*
    |--------------------------------------------------------------------------
    | Canali di notifica disponibili
    |--------------------------------------------------------------------------
    |
    | Ogni classe implementa App\Notifiche\Canale e descrive da sé i campi che
    | l'utente deve compilare: l'interfaccia web li disegna da lì e non sa
    | nulla dei singoli servizi. Aggiungere un canale è una classe e una riga
    | qui, senza toccare frontend né database.
    |
    | L'ordine è quello in cui i tipi compaiono nella scelta.
    |
    | L'email compare due volte nel sistema e non è una svista: qui è una
    | scelta permanente del destinatario, mentre `promemoria.via_email` è una
    | scelta di chi imposta il singolo promemoria. Perché nessuno riceva due
    | messaggi per lo stesso avviso, quando un promemoria ha già mandato la
    | sua email il dispatcher esclude questo canale per quel giro.
    |
    */

    'canali' => [
        CanaleEmail::class,
        CanaleWebPush::class,
        CanaleNtfy::class,
        CanaleTelegram::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Chiavi VAPID per le push del browser
    |--------------------------------------------------------------------------
    |
    | Identificano *questo* server presso i servizi di push dei browser. Si
    | generano una volta sola con `php artisan webpush:chiavi` e si mettono in
    | src/.env.
    |
    | **Non vanno cambiate dopo la messa in esercizio**: le iscrizioni già
    | concesse sono firmate con la chiave di allora, e sostituirla le rende
    | tutte inservibili — ogni utente dovrebbe riattivare le notifiche su ogni
    | suo dispositivo. La privata è un segreto: chi ce l'ha può mandare
    | notifiche a nome dell'applicazione.
    |
    | `soggetto` dice ai servizi di push chi contattare se qualcosa va storto:
    | un `mailto:` o l'indirizzo del sito.
    |
    */

    'vapid' => [
        'pubblica' => env('VAPID_PUBLIC_KEY'),
        'privata' => env('VAPID_PRIVATE_KEY'),
        'soggetto' => env('VAPID_SUBJECT', env('APP_URL', 'https://localhost')),
    ],

];

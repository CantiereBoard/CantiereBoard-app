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
    | L'email è nell'elenco ma non è un canale che si aggiunge: dichiara
    | `modo() === DA_ACCOUNT`, quindi c'è sempre, non ha una riga in
    | `canali_notifica` e non si può spegnere. È il recapito su cui il sistema
    | sa di poter trovare l'utente — quello con cui accede — e tutti gli altri
    | canali sono aggiunte a quello, non alternative.
    |
    | Resta la sovrapposizione con `promemoria.via_email`, che è la scelta di
    | chi imposta il singolo promemoria e manda un'email più ricca: quando
    | quella è già partita, il dispatcher salta il canale per quel giro,
    | altrimenti sarebbero due messaggi per lo stesso avviso.
    |
    */

    // I domini ospitati su questo stesso server, che `rete-interna.sh` punta
    // al reverse proxy su un IP privato. Sono gli unici indirizzi interni che
    // un canale di notifica può chiamare: vedi App\Notifiche\IndirizzoEsterno.
    'domini_interni' => env('DOMINIO_INTERNO', ''),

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

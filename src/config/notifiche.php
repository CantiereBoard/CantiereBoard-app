<?php

use App\Notifiche\Canali\CanaleNtfy;
use App\Notifiche\Canali\CanaleTelegram;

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
    | L'email non è in questo elenco di proposito: non è un canale che si
    | configura una volta, è una scelta che si fa su ogni singolo promemoria
    | (`promemoria.via_email`). Metterla anche qui significherebbe due
    | interruttori per la stessa cosa e messaggi doppi.
    |
    */

    'canali' => [
        CanaleNtfy::class,
        CanaleTelegram::class,
    ],

];

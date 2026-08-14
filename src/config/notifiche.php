<?php

use App\Notifiche\Canali\CanaleEmail;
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
    | L'email compare due volte nel sistema e non è una svista: qui è una
    | scelta permanente del destinatario, mentre `promemoria.via_email` è una
    | scelta di chi imposta il singolo promemoria. Perché nessuno riceva due
    | messaggi per lo stesso avviso, quando un promemoria ha già mandato la
    | sua email il dispatcher esclude questo canale per quel giro.
    |
    */

    'canali' => [
        CanaleEmail::class,
        CanaleNtfy::class,
        CanaleTelegram::class,
    ],

];

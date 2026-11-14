<?php

/*
|--------------------------------------------------------------------------
| Segnalazioni: dove vanno
|--------------------------------------------------------------------------
|
| Il Redmine che le riceve (docker/redmine). L'indirizzo è quello che il
| container dell'app raggiunge sulla rete docker — http://redmine:3000 — non
| quello pubblico: chi segnala non entra mai in Redmine.
|
| Senza indirizzo o senza chiave le segnalazioni si salvano lo stesso e
| restano «in attesa di invio»: partono al primo giro del comando
| segnalazioni:sincronizza dopo che lo si è configurato.
|
*/

return [
    'redmine' => [
        'url' => rtrim((string) env('REDMINE_URL', ''), '/'),
        'chiave' => env('REDMINE_API_KEY'),
        'progetto' => env('REDMINE_PROGETTO', 'cantiereboard'),

        // Il tracker Redmine di ciascun tipo. Sono gli id dei tre tracker che
        // Redmine crea con i dati predefiniti (Bug, Feature, Support), che
        // configura.sh carica: da cambiare qui solo se li si riorganizza.
        'tracker' => [
            'difetto' => (int) env('REDMINE_TRACKER_DIFETTO', 1),
            'proposta' => (int) env('REDMINE_TRACKER_PROPOSTA', 2),
            'domanda' => (int) env('REDMINE_TRACKER_DOMANDA', 3),
            'altro' => (int) env('REDMINE_TRACKER_ALTRO', 3),
        ],

        // Secondi: la segnalazione si prova a mandare mentre l'utente aspetta
        // la risposta del modulo, e un Redmine che non risponde non deve
        // tenerlo lì. Se non fa in tempo ci riprova il comando.
        'timeout' => 8,
    ],

    // I tipi, nell'ordine in cui si propongono.
    'tipi' => [
        'difetto' => 'Qualcosa non funziona',
        'proposta' => 'Proposta di una funzione',
        'domanda' => 'Domanda',
        'altro' => 'Altro',
    ],
];

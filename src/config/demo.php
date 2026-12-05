<?php

/*
|--------------------------------------------------------------------------
| Modalità demo
|--------------------------------------------------------------------------
|
| Un'installazione dimostrativa, con credenziali pubbliche e un ripristino
| notturno che riporta tutto com'era. È lo stesso codice della produzione,
| acceso da una variabile: niente branch apposito, così la demo mostra sempre
| il programma vero. Vedi docs/demo.md.
|
| Con DEMO=true:
|
| - ogni notte, all'ora indicata, `demo:ripristina` cancella database e file
|   e ricrea la demo con date relative al giorno (vedi DemoSeeder);
| - la posta va solo nel log e il server non fa richieste HTTP verso l'esterno:
|   la demo non deve diventare un modo di mandare email o di far chiamare
|   indirizzi a nostro nome;
| - si bloccano le operazioni che rovinerebbero la demo agli altri visitatori
|   (cambiare la password degli account pubblici, eliminarli) o che
|   porterebbero fuori qualcosa (collegamenti pubblici, canali di notifica,
|   calendari esterni, segnalazioni), e i visitatori non caricano file di
|   nessun tipo: disegni e foto li mette il seeder, compresi quelli in
|   database/seeders/Demo/materiale. Vedi ProtezioneDemo;
| - la pagina di accesso mostra le credenziali, e in cima a ogni pagina una
|   fascia dice che è una demo e quando si azzera.
|
| ## Due chiavi, non una
|
| `demo:ripristina` cancella tutto. Per farlo partire servono DEMO=true **e**
| DEMO_HOST uguale all'host di APP_URL: un DEMO=true copiato per sbaglio nel
| `.env` della produzione da solo non basta a farle perdere i dati.
|
*/

return [
    'attiva' => (bool) env('DEMO', false),

    // L'host su cui gira la demo, per esempio demo.cantiereboard.it. Deve
    // coincidere con quello di APP_URL: vedi sopra.
    'host' => env('DEMO_HOST'),

    // A che ora si azzera, ora di Roma. Nelle ore in cui c'è meno gente.
    'ora_ripristino' => env('DEMO_ORA_RIPRISTINO', '03:00'),

    // La password dei due account pubblici. È pubblica per definizione: sta
    // sulla pagina di accesso.
    'password' => env('DEMO_PASSWORD', 'CantiereDemo2026'),

    // Gli account che si mostrano sulla pagina di accesso e che nessun
    // visitatore può modificare o eliminare.
    'account' => [
        'admin' => [
            'nome' => 'Giulia Ferri',
            'email' => 'admin@demo.cantiereboard.it',
            'ruolo' => 'admin',
            'etichetta' => 'Amministratore',
            'descrizione' => 'Vede tutto lo studio, gestisce utenti e impostazioni.',
        ],
        'editor' => [
            'nome' => 'Marco Bassi',
            'email' => 'editor@demo.cantiereboard.it',
            'ruolo' => 'editor',
            'etichetta' => 'Utente',
            'descrizione' => 'Lavora sui cantieri che gli sono stati condivisi e sui propri.',
        ],
    ],

    // Il superadmin dell'installazione, per chi la gestisce: non pubblico e
    // facoltativo. Il ripristino lo ricrea a ogni notte, perché cancella anche
    // lui. Senza questi due valori non c'è.
    'superadmin' => [
        'email' => env('DEMO_SUPERADMIN_EMAIL'),
        'password' => env('DEMO_SUPERADMIN_PASSWORD'),
    ],

    // Lo spazio dello studio della demo, in megabyte. I visitatori non
    // caricano: lo occupano i file di esempio e il materiale di chi gestisce
    // la demo, e il superadmin quando prova un disegno.
    'quota_mb' => (int) env('DEMO_QUOTA_MB', 300),
];

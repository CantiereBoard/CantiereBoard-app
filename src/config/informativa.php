<?php

/*
|--------------------------------------------------------------------------
| Informativa privacy e cookie: chi gestisce questa installazione
|--------------------------------------------------------------------------
|
| Le pagine /privacy e /cookie sono le stesse per ogni installazione, ma chi
| risponde dei dati no: CantiereBoard è software libero, e chi lo installa sul
| proprio server ne diventa il gestore. I suoi recapiti stanno qui, e non nel
| codice, perché un'informativa che nomina il gestore sbagliato è peggio di
| nessuna.
|
| Il gestore tratta i dati per conto degli studi che usano l'installazione
| (responsabile del trattamento, art. 28 GDPR); ogni studio è titolare dei dati
| che ci mette dentro. Senza nome e email la pagina lo dice, invece di
| inventare un recapito.
|
*/

return [
    'gestore' => [
        'nome' => env('INFORMATIVA_GESTORE_NOME'),
        'indirizzo' => env('INFORMATIVA_GESTORE_INDIRIZZO'),
        'partita_iva' => env('INFORMATIVA_GESTORE_PIVA'),
        'email' => env('INFORMATIVA_GESTORE_EMAIL'),
        'pec' => env('INFORMATIVA_GESTORE_PEC'),
    ],

    // Dove stanno fisicamente i server: «Italia», «Germania (Hetzner)»...
    // L'informativa deve dire se i dati escono dall'Unione europea.
    'luogo_server' => env('INFORMATIVA_LUOGO_SERVER'),

    // La data che la pagina mostra come «ultimo aggiornamento». Si cambia a
    // mano quando si cambia il testo: è un impegno verso chi legge, non la
    // data dell'ultimo rilascio.
    'aggiornata_il' => env('INFORMATIVA_AGGIORNATA_IL', '2026-11-14'),
];

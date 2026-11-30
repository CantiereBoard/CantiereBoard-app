<?php

/*
|--------------------------------------------------------------------------
| Sostieni il progetto: dove arrivano le donazioni
|--------------------------------------------------------------------------
|
| La pagina /sostieni elenca i modi per dare una mano a CantiereBoard con un
| contributo. Le donazioni vanno a **chi sviluppa il programma**, non a chi lo
| installa: per questo i valori predefiniti qui sotto sono quelli del progetto,
| uguali per ogni installazione, e `.env` serve solo a cambiarli (o a
| spegnerli, con un valore vuoto).
|
| Nessun pagamento passa da qui. La pagina mette dei collegamenti verso i
| servizi esterni, e basta: niente pulsanti incorporati né script di terzi,
| che porterebbero cookie altrui su ogni pagina e un banner del consenso che
| oggi non serve (vedi InformativaCookie.vue). Chi dona lo fa sul sito del
| servizio, con le regole e le ricevute di quel servizio.
|
| Ogni canale accetta il nome utente oppure l'indirizzo completo. Un canale
| vuoto non compare; con tutti vuoti la voce di menu sparisce.
|
*/

return [
    'canali' => [
        // ko-fi.com/<nome>: contributi singoli o mensili, senza commissioni
        // della piattaforma sulle donazioni; si paga con carta o PayPal.
        'kofi' => env('SOSTEGNO_KOFI', ''),

        // liberapay.com/<nome>: donazioni ricorrenti, gestito da
        // un'associazione senza scopo di lucro.
        'liberapay' => env('SOSTEGNO_LIBERAPAY', ''),

        // github.com/sponsors/<nome>: per chi ha già un account GitHub.
        'github' => env('SOSTEGNO_GITHUB', ''),

        // paypal.me/<nome>: il più conosciuto, per chi ha già PayPal.
        'paypal' => env('SOSTEGNO_PAYPAL', ''),
    ],

    // Il bonifico: senza commissioni, ed è quello che chiede l'amministrazione
    // di uno studio che vuole la donazione in contabilità.
    'bonifico' => [
        'iban' => env('SOSTEGNO_IBAN', ''),
        'intestatario' => env('SOSTEGNO_INTESTATARIO', ''),
        'causale' => env('SOSTEGNO_CAUSALE', 'Contributo al progetto CantiereBoard'),
    ],
];

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Content Security Policy della pagina dell'app
    |--------------------------------------------------------------------------
    |
    | Dice al browser da dove la pagina puo' prendere script, immagini e
    | connessioni. La regola sta in `App\Http\Middleware\PoliticaContenuti`.
    |
    | - `attiva`: il browser blocca quello che la regola non ammette e lo
    |   segnala al server (finisce nel log come «[csp]»).
    | - `segnalazione`: non blocca niente, segnala soltanto. E' la retromarcia
    |   se dopo un rilascio una funzione smette di andare: si mette qui,
    |   `optimize:clear`, e l'app torna come prima senza toccare il codice.
    | - `spenta`: nessuna intestazione, come prima che esistesse.
    |
    */

    'csp' => env('CSP_MODALITA', 'attiva'),

];

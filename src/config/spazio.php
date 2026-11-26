<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Quanto può essere grande una foto, una volta sul server
    |--------------------------------------------------------------------------
    |
    | Ogni foto caricata — allegati, verbali, punti sulle tavole, attestati —
    | passa da `App\Services\AlleggerimentoFoto`. Se il lato lungo supera
    | `lato_massimo` pixel, o il file pesa più di `peso_massimo` kilobyte, il
    | server la ricomprime in JPEG con questa qualità; altrimenti la tiene
    | com'è.
    |
    | 2560 pixel sono il doppio di quello che occupa una foto aperta su uno
    | schermo grande, e quattro volte quello che finisce nel PDF di un verbale:
    | la crepa che si vedeva nell'originale si vede ancora. Uno scatto da
    | telefono passa da 4-6 MB a meno di uno.
    |
    */
    'foto' => [
        'lato_massimo' => (int) env('FOTO_LATO_MASSIMO', 2560),
        'peso_massimo' => (int) env('FOTO_PESO_MASSIMO_KB', 2048),
        'qualita' => (int) env('FOTO_QUALITA', 85),
    ],

    /*
    |--------------------------------------------------------------------------
    | La quota di una organizzazione appena creata
    |--------------------------------------------------------------------------
    |
    | In megabyte; vuoto vuol dire senza limite. Vale solo come punto di
    | partenza: la quota di ogni organizzazione la cambia il super
    | amministratore, e quella di ogni persona l'amministratore dello studio.
    |
    */
    'quota_nuove_organizzazioni_mb' => env('QUOTA_NUOVE_ORGANIZZAZIONI_MB'),

];

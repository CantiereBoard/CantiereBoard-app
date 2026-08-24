<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Il convertitore DWG → DXF
    |--------------------------------------------------------------------------
    |
    | DWG è un formato proprietario di Autodesk e non esiste modo di leggerlo
    | nel browser: l'unica implementazione libera è GNU LibreDWG, che qui viene
    | invocata come programma esterno (`dwg2dxf`) e non collegata al codice.
    |
    | La distinzione non è un dettaglio tecnico ma una scelta di licenza:
    | LibreDWG è GPL-3.0, e un processo separato è aggregazione — il codice di
    | CantiereBoard resta come sta, e la doppia licenza descritta in
    | LICENSING.md continua a reggere. Impacchettare la stessa libreria dentro
    | il bundle JavaScript (esistono build WebAssembly che lo fanno) sarebbe
    | invece un collegamento, e renderebbe il frontend non più concedibile con
    | una licenza commerciale.
    |
    | Se il binario non c'è, il modulo continua a funzionare: rifiuta i DWG
    | dicendolo, e accetta i DXF — che chiunque può esportare da AutoCAD,
    | BricsCAD, LibreCAD o QCAD senza passare da qui.
    |
    */
    'dwg2dxf' => env('DWG2DXF_BIN', 'dwg2dxf'),

    /*
    |--------------------------------------------------------------------------
    | Quanto si aspetta una conversione
    |--------------------------------------------------------------------------
    |
    | La conversione avviene durante la richiesta di caricamento: chi carica un
    | disegno deve sapere subito se è leggibile, e mettere in coda vorrebbe dire
    | un worker in più per un'operazione che su un file normale dura secondi.
    |
    | 55 secondi e non di più perché nginx chiude la connessione al PHP dopo 60
    | (`fastcgi_read_timeout`, valore predefinito). Scadere prima significa
    | rispondere «non ce l'ho fatta a convertirlo» invece di un 504 che non
    | spiega niente. Alzare questo numero senza alzare anche quello di nginx non
    | serve a nulla.
    |
    */
    'timeout' => (int) env('DWG_CONVERSIONE_TIMEOUT', 55),

];

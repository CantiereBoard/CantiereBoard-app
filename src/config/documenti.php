<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Il lettore del testo dei PDF
    |--------------------------------------------------------------------------
    |
    | `pdftotext`, di Poppler: estrae il testo dei documenti caricati perché la
    | pagina pubblica del cantiere possa cercarci dentro (vedi
    | `App\Services\TestoDocumento`). Come `dwg2dxf` per i disegni, viene
    | chiamato come programma esterno e non collegato al codice: Poppler è GPL,
    | e un processo separato è aggregazione — la doppia licenza descritta in
    | LICENSING.md non cambia.
    |
    | Se il binario non c'è, i documenti si caricano lo stesso: restano «non
    | ancora letti», si trovano per nome, e `documenti:estrai-testo` li riprende
    | quando il lettore arriva.
    |
    */
    'pdftotext' => env('PDFTOTEXT_BIN', 'pdftotext'),

    /*
    | Quanto si aspetta un PDF. Si legge durante il caricamento, che nginx
    | lascia vivere 60 secondi: un POS di trecento pagine si legge in un paio
    | di secondi, e uno che ne chiede più di venti è meglio lasciarlo al giro
    | pianificato che far scadere il caricamento.
    */
    'timeout' => (int) env('PDFTOTEXT_TIMEOUT', 20),

    /*
    | La memoria che pdftotext può prendersi: un PDF costruito apposta (uno
    | stream compresso che si gonfia a gigabyte) non deve poter far
    | intervenire l'OOM killer sul container. Vedi App\Support\ProgrammaEsterno.
    */
    'memoria_mb' => (int) env('PDFTOTEXT_MEMORIA_MB', 1024),

];

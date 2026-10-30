<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Solo l'app stessa. La SPA parla con l'API dalla sua stessa origine e il
    // CORS non le serve; con '*' qualunque sito poteva leggere le risposte
    // dell'API a chi aveva il token in mano, cioè a uno script iniettato.
    'allowed_origins' => [rtrim((string) env('APP_URL', ''), '/')],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];

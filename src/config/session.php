<?php

use Illuminate\Support\Str;

return [

    'driver' => env('SESSION_DRIVER', 'file'),

    'lifetime' => env('SESSION_LIFETIME', 120),

    'expire_on_close' => false,

    'encrypt' => false,

    'files' => storage_path('framework/sessions'),

    'connection' => env('SESSION_CONNECTION'),

    'table' => 'sessions',

    'store' => env('SESSION_STORE'),

    'lottery' => [2, 100],

    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_session'
    ),

    'path' => '/',

    'domain' => env('SESSION_DOMAIN'),

    // Il cookie viaggia solo in HTTPS se l'indirizzo pubblico è in HTTPS.
    // Prima andava acceso a mano con SESSION_SECURE_COOKIE=true, ed era una
    // riga facile da dimenticare (alla demo mancava). Chi ha davvero bisogno
    // del contrario, la variabile la può ancora scrivere.
    'secure' => env('SESSION_SECURE_COOKIE', str_starts_with((string) env('APP_URL'), 'https://')),

    'http_only' => true,

    'same_site' => 'lax',

];

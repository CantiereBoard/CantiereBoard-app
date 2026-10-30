<?php

use Laravel\Sanctum\Sanctum;

return [

    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:8080,localhost:5173,127.0.0.1,127.0.0.1:8000,::1',
        Sanctum::currentApplicationUrlWithPort()
    ))),

    'guard' => ['web'],

    'expiration' => null,

    // Giorni senza usarlo dopo cui un token smette di valere. Non è una
    // scadenza fissa: chi apre l'app anche solo una volta al mese non rifà
    // mai il login, ma il telefono perso o il computer lasciato acceso in un
    // ufficio altrui non tengono la porta aperta per sempre. Vedi
    // AppServiceProvider, dove si applica.
    'inattivita_giorni' => (int) env('SANCTUM_INATTIVITA_GIORNI', 30),

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ],

];

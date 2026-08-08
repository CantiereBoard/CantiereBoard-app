<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Dietro Nginx Proxy Manager: fidati degli header X-Forwarded-* del proxy
        // così Laravel rileva HTTPS e genera URL/asset con lo schema corretto.
        $middleware->trustProxies(at: '*');

        // Abilita l'autenticazione SPA stateful di Sanctum sul gruppo api.
        $middleware->statefulApi();

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            // Ruolo minimo richiesto, es. 'ruolo:admin' (passa anche superadmin).
            'ruolo' => \App\Http\Middleware\EnsureUserHasRole::class,
            // Modulo che deve essere attivo per l'utente, es. 'module:sicurezza'.
            'module' => \App\Http\Middleware\EnsureModuleIsEnabled::class,
            // Nega qualunque scrittura agli utenti di sola lettura.
            'scrittura' => \App\Http\Middleware\EnsureUserCanWrite::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

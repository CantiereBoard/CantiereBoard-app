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
        //
        // Solo dagli indirizzi privati, però, e non da '*'. Il proxy arriva
        // sempre dalla rete interna di Docker; con '*' ci si fidava anche di
        // un X-Forwarded-For scritto dal client, e l'IP che ne usciva era
        // quello che il client voleva: il limite sui tentativi di login
        // (`throttle:accesso`) si aggirava cambiandolo a ogni richiesta.
        //
        // E non di X-Forwarded-Host: NPM lo lascia passare com'è arrivato dal
        // client, quindi l'host degli URL generati (link nelle email, nei
        // feed .ics) lo sceglierebbe chi fa la richiesta. NPM inoltra già
        // l'Host originale, che basta.
        $middleware->trustProxies(
            at: [
                '127.0.0.1',
                '10.0.0.0/8',
                '172.16.0.0/12',
                '192.168.0.0/16',
            ],
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT,
        );

        // Abilita l'autenticazione SPA stateful di Sanctum sul gruppo api.
        $middleware->statefulApi();

        // Il registro delle attività e il "visto l'ultima volta". Su tutto il
        // gruppo api e non sulle rotte del modulo audit: deve osservare quello
        // che fanno gli altri, quindi sta dove passa tutto. Il lavoro vero è in
        // terminate(), dopo che la risposta è partita.
        $middleware->api(append: [
            \App\Http\Middleware\RegistraAttivita::class,
            // Dopo il registro, così un tentativo bloccato resta scritto: in
            // demo è il modo di riconoscere chi ci prova. Fuori dalla demo non
            // fa niente.
            \App\Http\Middleware\ProtezioneDemo::class,
        ]);

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            // Ruolo minimo richiesto, es. 'ruolo:admin' (passa anche superadmin).
            'ruolo' => \App\Http\Middleware\EnsureUserHasRole::class,
            // Modulo che deve essere attivo per l'utente, es. 'module:sicurezza'.
            'module' => \App\Http\Middleware\EnsureModuleIsEnabled::class,
            // Nega qualunque scrittura agli utenti di sola lettura.
            'scrittura' => \App\Http\Middleware\EnsureUserCanWrite::class,
            // Blocca tutto a chi deve ancora scegliere una password nuova.
            'password-aggiornata' => \App\Http\Middleware\EnsurePasswordAggiornata::class,
            // L'amministratore che lavora «da editor» (intestazione X-Modalita).
            'modalita-editor' => \App\Http\Middleware\ModalitaEditor::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

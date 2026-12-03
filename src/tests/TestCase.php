<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Le prove svuotano il database. Se per un errore di configurazione
        // puntassero a quello vero (un `php artisan config:cache` lasciato in
        // giro fa ignorare le variabili di phpunit.xml), cancellerebbero i
        // dati di tutti: meglio fermarsi prima di toccare qualunque cosa.
        $database = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Le prove girano solo su un database il cui nome finisce per _test, e questo si chiama «{$database}». "
                .'Se c\'è una configurazione in cache, toglila con php artisan config:clear.'
            );
        }

        // Nessuna prova parla con l'esterno: una chiamata vera a Telegram o a
        // un calendario sarebbe lenta, fragile e, peggio, reale.
        Http::preventStrayRequests();

        // I file caricati durante le prove non vanno fra quelli veri.
        config(['filesystems.disks.public.root' => storage_path('framework/testing/public')]);

        // Le prove fanno centinaia di richieste in pochi secondi, dallo stesso
        // indirizzo: i limiti di frequenza le respingerebbero con 429.
        $this->withoutMiddleware(ThrottleRequests::class);
    }
}

<?php

namespace App\Providers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\CommentoCosaDaFare;
use App\Models\CosaDaFare;
use App\Models\Impresa;
use App\Models\NotaCantiere;
use App\Models\Tecnico;
use App\Notifiche\Registro;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Uno solo per richiesta: il registro istanzia tutti i canali di
        // notifica alla prima interrogazione, e non c'è motivo di rifarlo a
        // ogni destinatario di un promemoria.
        $this->app->singleton(Registro::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Alias stabili per i campi documentable_type dei documenti.
        // morphMap (non enforceMorphMap) per non obbligare a mappare anche
        // i modelli usati da pacchetti terzi (es. User dei token Sanctum).
        Relation::morphMap([
            'cantiere' => Cantiere::class,
            'impresa' => Impresa::class,
            'artigiano' => Artigiano::class,
            // I tecnici non portano documenti, ma sono assegnatari di
            // lavorazioni: l'alias serve a `lavorazioni.assegnatario_type`
            // esattamente come agli altri due.
            'tecnico' => Tecnico::class,
            // Chi porta gli allegati (vedi `HaAllegati`).
            'nota' => NotaCantiere::class,
            'cosa_da_fare' => CosaDaFare::class,
            'commento_cosa_da_fare' => CommentoCosaDaFare::class,
        ]);

        // Il freno per indirizzo sulle porte d'ingresso: login, recupero e
        // impostazione della password. Venti al minuto non li raggiunge chi
        // sbaglia a digitare, li raggiunge subito chi prova password a raffica
        // o gira un elenco di email. Il freno per singola email sta nel
        // login (AuthController), perché quello va tolto quando si entra.
        //
        // La risposta porta anche `errors`, nella stessa forma degli errori di
        // validazione: le tre pagine pubbliche mostrano quelli, e senza un
        // messaggio in italiano l'utente vedrebbe un generico «non riuscito».
        RateLimiter::for('accesso', fn (Request $request) => Limit::perMinute(20)
            ->by($request->ip())
            ->response(function () {
                $messaggio = 'Troppi tentativi. Riprova fra un minuto.';

                return response()->json([
                    'message' => $messaggio,
                    'errors' => ['email' => [$messaggio]],
                ], 429);
            }));
    }
}

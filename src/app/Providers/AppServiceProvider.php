<?php

namespace App\Providers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\CommentoCosaDaFare;
use App\Models\CosaDaFare;
use App\Models\Impresa;
use App\Models\ImpresaDaDefinire;
use App\Models\NotaCantiere;
use App\Models\PuntoFoto;
use App\Models\Tecnico;
use App\Notifiche\Registro;
use App\Support\Demo;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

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
        // In demo niente esce dal server: la posta si scarta, e ogni
        // richiesta HTTP fatta dal programma (Telegram, ntfy, calendari, il
        // controllo delle password compromesse) si ferma prima di partire. Le
        // rotte che le farebbero partire sono già bloccate da ProtezioneDemo;
        // questo è il secondo cancello, per quelle che nessuno ha pensato di
        // elencare. Il controllo sulle password lo prevede e lascia passare.
        //
        // La posta va nel mailer `array`, che la tiene in memoria fino a fine
        // richiesta, e non in `log`. Il log scrive il messaggio intero, PDF
        // allegati compresi in base64, in laravel.log, che nessuno ruota: un
        // verbale con le foto pesa qualche megabyte, e chi premeva «invia» a
        // raffica riempiva il disco, che è lo stesso della produzione e degli
        // altri servizi del server. Per chi prova non cambia niente: l'invio
        // riesce e il verbale risulta inviato.
        if (Demo::attiva()) {
            config(['mail.default' => 'array']);
            Http::preventStrayRequests();
        }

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
            // L'impresa che il programma prevede ma che non è ancora scelta:
            // un nome e un colore sul cantiere, assegnataria come le altre.
            'da_definire' => ImpresaDaDefinire::class,
            // Chi porta gli allegati (vedi `HaAllegati`).
            'nota' => NotaCantiere::class,
            'cosa_da_fare' => CosaDaFare::class,
            'commento_cosa_da_fare' => CommentoCosaDaFare::class,
            // Le foto attaccate a un punto di una tavola (modulo fotografie).
            'punto_foto' => PuntoFoto::class,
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

        // L'iscrizione autonoma crea uno studio intero e manda una mail: oltre
        // ai venti al minuto dell'accesso, dieci all'ora per indirizzo. Chi
        // si iscrive lo fa una volta; chi ne fa dieci in un'ora sta riempiendo
        // il database di studi vuoti o usando il modulo per mandare posta a
        // indirizzi altrui.
        RateLimiter::for('iscrizione', fn (Request $request) => Limit::perHour(10)
            ->by('iscrizione:'.$request->ip())
            ->response(function () {
                $messaggio = 'Troppe iscrizioni da questa rete. Riprova fra un\'ora.';

                return response()->json([
                    'message' => $messaggio,
                    'errors' => ['email' => [$messaggio]],
                ], 429);
            }));

        // La ricerca della pagina pubblica parte mentre si scrive, e una
        // parola sono tre o quattro richieste: dentro i trenta al minuto
        // delle rotte pubbliche, che contano anche i download, si esaurirebbe
        // dopo un paio di ricerche. Ha un conto suo, per indirizzo. Al
        // tentativo di indovinare un token aggiunge poco: sono dieci
        // caratteri casuali, sessanta bit (vedi CantiereController::generaToken).
        RateLimiter::for('ricerca-pubblica', fn (Request $request) => Limit::perMinute(90)
            ->by($request->ip()));

        // L'esportazione del cantiere: ogni richiesta costruisce sul disco uno
        // zip che può arrivare alla quota intera dello studio, e lo tiene lì
        // finché non è partito. Nello studio vero la scarica una persona ogni
        // tanto, e dieci al minuto non li vede nessuno. Nella demo gli account
        // sono di tutti: il conto è per indirizzo, e tre ogni dieci minuti
        // bastano a provarla senza poter riempire il disco a raffica.
        RateLimiter::for('esportazione', function (Request $request) {
            $limite = Demo::attiva()
                ? Limit::perMinutes(10, 3)->by('esportazione:'.$request->ip())
                : Limit::perMinute(10)->by('esportazione:'.($request->user()?->getKey() ?? $request->ip()));

            return $limite->response(function (Request $request, array $intestazioni) {
                $minuti = max(1, (int) ceil(((int) ($intestazioni['Retry-After'] ?? 60)) / 60));

                return response()->json([
                    'message' => 'Troppe esportazioni di seguito. Riprova fra '
                        .($minuti === 1 ? 'un minuto.' : "{$minuti} minuti."),
                ], 429, $intestazioni);
            });
        });

        // I rapporti della CSP: li manda il browser, anche più d'uno per
        // pagina. Il limite tiene il log al riparo da chi li fabbrica.
        RateLimiter::for('csp', fn (Request $request) => Limit::perMinute(60)
            ->by($request->ip()));

        // Due regole in più sul token, a ogni richiesta e non solo al login.
        //
        // - Scade se resta fermo per `sanctum.inattivita_giorni`. Sanctum
        //   saprebbe solo una scadenza fissa dalla creazione (`expiration`),
        //   che rimanderebbe al login anche chi usa l'app tutti i giorni.
        // - Smette di valere se lo studio viene sospeso. Prima la sospensione
        //   si controllava solo entrando: chi era già dentro continuava a
        //   lavorare per sempre. Il superadmin non appartiene allo studio che
        //   sospende, e resta fuori dalla regola come al login.
        //
        // Un token che non vale risponde 401, e il frontend riporta al login,
        // che spiega perché uno studio sospeso non entra.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $valido): bool {
            if (! $valido) {
                return false;
            }

            $ultimoUso = $token->last_used_at ?? $token->created_at;
            if ($ultimoUso->lt(now()->subDays(config('sanctum.inattivita_giorni')))) {
                return false;
            }

            $utente = $token->tokenable;
            $studio = $utente?->organization;

            return $studio === null || $studio->attiva || $utente->isSuperadmin();
        });
    }
}

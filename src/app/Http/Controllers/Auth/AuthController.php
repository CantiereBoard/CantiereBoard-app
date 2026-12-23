<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Ruolo;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SostegnoController;
use App\Models\AuditEvento;
use App\Models\User;
use App\Regole\PasswordSicura;
use App\Services\DueFattori;
use App\Support\Demo;
use App\Support\Moduli;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            // Il codice della verifica in due passaggi, per chi l'ha accesa:
            // arriva alla seconda richiesta, insieme a email e password di
            // nuovo (vedi sotto).
            'codice' => ['nullable', 'string', 'max:32'],
        ]);

        // Il freno per singola email, da qualunque indirizzo arrivino i
        // tentativi: quello per IP della rotta non ferma chi ne cambia uno a
        // ogni giro. Conta solo gli errori e si azzera entrando, così chi
        // sbaglia due volte e poi indovina non se lo porta dietro. Dieci
        // errori di fila bloccano quell'email per un minuto: abbastanza per
        // rendere inutile un attacco, poco per farne un modo di chiudere fuori
        // qualcuno.
        //
        // Non per gli account pubblici della demo: lì la password è scritta
        // sulla pagina, e il freno per email diventerebbe proprio il modo di
        // chiudere fuori tutti gli altri visitatori sbagliandola apposta.
        // Resta quello per indirizzo IP, sulla rotta.
        $frenoPerEmail = ! Demo::emailPubblica($credentials['email']);
        $chiave = 'login:'.Str::lower($credentials['email']);
        if ($frenoPerEmail && RateLimiter::tooManyAttempts($chiave, 10)) {
            throw ValidationException::withMessages([
                'email' => ['Troppi tentativi con questa email. Riprova fra '
                    .RateLimiter::availableIn($chiave).' secondi.'],
            ])->status(429);
        }

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            if ($frenoPerEmail) {
                RateLimiter::hit($chiave, 60);
            }

            throw ValidationException::withMessages([
                'email' => ['Le credenziali inserite non sono corrette.'],
            ]);
        }

        // La verifica in due passaggi. Senza stato fra le due richieste: chi
        // ha la password giusta si sente rispondere «serve il codice», senza
        // token, e rimanda email, password e codice insieme. Un «mezzo
        // accesso» salvato da qualche parte sarebbe una cosa in più da far
        // scadere e da proteggere, e non darebbe niente: la password la
        // ricontrolla bcrypt in un attimo.
        //
        // Il freno per email resta acceso fino al codice giusto: è lui che
        // impedisce a chi conosce già la password di provare il milione di
        // codici possibili. Per questo il contatore si azzera solo dopo.
        if (DueFattori::attiva($user)) {
            if (blank($credentials['codice'] ?? null)) {
                return response()->json(['serve_codice' => true]);
            }

            if (! DueFattori::verifica($user, $credentials['codice'])) {
                if ($frenoPerEmail) {
                    RateLimiter::hit($chiave, 60);
                }

                throw ValidationException::withMessages([
                    'codice' => ['Il codice non è giusto, o è già stato usato. Aspetta il prossimo e riprova.'],
                ]);
            }
        }

        RateLimiter::clear($chiave);

        // Un'organizzazione sospesa (abbonamento scaduto, prova finita) non
        // perde i propri dati: semplicemente nessuno dei suoi utenti entra.
        if ($user->organization !== null && ! $user->organization->attiva && ! $user->isSuperadmin()) {
            throw ValidationException::withMessages([
                'email' => ['Questa organizzazione è sospesa. Contatta l\'amministratore.'],
            ]);
        }

        $token = $user->createToken('spa')->plainTextToken;

        // L'accesso va a registro da qui e non dal middleware: quando la
        // richiesta di login passa di lì non c'è ancora nessun utente
        // autenticato da attribuirle, e un registro delle attività senza gli
        // accessi mancherebbe proprio della riga che si va a cercare per prima.
        if ($user->organization?->haModulo('audit') && ! Demo::fuoriDalRegistro($user)) {
            AuditEvento::create([
                'organization_id' => $user->organization_id,
                'user_id' => $user->getKey(),
                'utente_nome' => $user->name,
                'utente_email' => $user->email,
                'azione' => 'accesso',
                'risorsa' => 'login',
                'metodo' => $request->method(),
                'percorso' => $request->path(),
                'esito' => 200,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
        }

        return response()->json([
            'token' => $token,
            'user' => $this->profilo($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profilo($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logout effettuato.']);
    }

    /**
     * Profilo restituito al frontend: oltre all'identità, tutto ciò che serve
     * alla SPA per costruire il menu e decidere cosa mostrare senza altre
     * chiamate (ruolo, permessi derivati, moduli attivi).
     */
    private function profilo(User $user): array
    {
        $moduli = $user->moduliAttivi();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->ruolo()->value,
            'role_label' => $user->ruolo()->etichetta(),
            'is_admin' => $user->amministra(),
            'is_superadmin' => $user->isSuperadmin(),
            'can_write' => $user->puoScrivere(),
            // L'interruttore dei ruoli: le posizioni, dal ruolo vero in giù,
            // e quella in cui è questa richiesta. Vuoto per chi non ha niente
            // da scegliere, e l'interruttore non compare.
            'modalita' => $user->modalitaDisponibili() === [] ? [] : array_map(
                fn (Ruolo $r) => ['valore' => $r->value, 'etichetta' => $r->etichetta(), 'descrizione' => $r->descrizione()],
                [$user->ruoloReale(), ...$user->modalitaDisponibili()],
            ),
            'modalita_attiva' => $user->ruolo()->value,
            'ruolo_reale' => $user->ruoloReale()->value,
            'ruolo_reale_label' => $user->ruoloReale()->etichetta(),
            // L'interfaccia deve saperlo subito: chi deve cambiare la password
            // non vede altro finché non l'ha fatto, e il server lo impedisce
            // comunque (vedi EnsurePasswordAggiornata).
            'deve_cambiare_password' => (bool) $user->deve_cambiare_password,
            'regole_password' => PasswordSicura::spiegazione(),
            'due_fattori' => DueFattori::attiva($user),
            'organization' => $user->organization === null ? null : [
                'id' => $user->organization->id,
                'nome' => $user->organization->nome,
                'slug' => $user->organization->slug,
            ],
            'moduli' => $moduli,
            'moduli_dettaglio' => Moduli::perFrontend($moduli),
            // Serve prima di disegnare qualunque pagina: è la guardia delle
            // rotte a decidere dove porta «/».
            'pagina_iniziale' => $user->preferenza('pagina_iniziale', 'dashboard'),
            // Dove le attività di Nextcloud sono spente: va saputo prima di
            // aprire la schermata, che altrimenti le chiederebbe al server per
            // niente.
            'caldav_spento' => array_values((array) $user->preferenza('caldav_spento', [])),
            // Se mostrare la voce «Sostieni il progetto»: senza canali
            // configurati porterebbe a una pagina vuota.
            'sostegno_attivo' => SostegnoController::attivo(),
            // In demo, la fascia in cima a ogni pagina: quando si azzera.
            'demo' => Demo::attiva() ? ['ora_ripristino' => config('demo.ora_ripristino')] : null,
        ];
    }
}

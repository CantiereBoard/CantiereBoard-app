<?php

namespace App\Http\Middleware;

use App\Models\AuditEvento;
use App\Models\User;
use App\Support\Demo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Segna che l'utente è vivo, e mette a registro quello che cambia.
 *
 * Il lavoro sta tutto in `terminate()`, che gira **dopo** che la risposta è
 * partita: un registro non deve far aspettare chi lo genera, e nessuna di
 * queste due scritture serve a costruire la risposta.
 *
 * Perché un middleware e non un evento sui modelli: qui interessa il gesto di
 * una persona, non la riga toccata. Un'importazione di computo scrive
 * duecento lavorazioni, e duecento righe di registro racconterebbero peggio di
 * una sola che dice «ha importato un computo». Il rovescio della medaglia è che
 * il registro sa cosa è stato chiamato ma non cosa è cambiato dentro: se un
 * domani servisse il prima-e-dopo di un singolo campo, quello è un secondo
 * meccanismo, non un'estensione di questo.
 */
class RegistraAttivita
{
    /**
     * Ogni quanto riscrivere `ultima_attivita_il`.
     *
     * Aggiornarlo a ogni richiesta significherebbe una scrittura su `users` per
     * ogni lettura di chiunque, e la domanda a cui il campo risponde — «questa
     * persona usa ancora il gestionale» — non ha bisogno del minuto esatto.
     */
    private const MINUTI_TOLLERANZA = 5;

    /**
     * Scritture che non raccontano niente di nessuno.
     *
     * Segnare letta una notifica è un POST, ma è una conseguenza dell'aver
     * guardato la campanella, non un atto: lasciarle dentro riempirebbe il
     * registro di righe che l'occhio deve scartare una per una.
     *
     * @var list<string>
     */
    private const IGNORATE = [
        'api/notifiche/*/letta',
        'api/notifiche/tutte-lette',
        'api/profilo/preferenze',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $utente = $request->user();

        if ($utente === null) {
            return;
        }

        // Il "visto l'ultima volta" si aggiorna sempre: e' una colonna sola, e
        // il giorno in cui si accende il registro dev'essere gia' popolata,
        // altrimenti risulterebbero tutti fermi da mai.
        $this->segnaAttivita($utente);

        // Le righe del registro invece no: chi non ha acceso il modulo non deve
        // accumulare una tabella che nessuno leggera'. Si guarda il piano
        // dell'organizzazione e non i moduli del singolo, perche' a essere
        // sorvegliati sono tutti, non solo chi ha la voce nel menu.
        if (! $this->daRegistrare($request) || Demo::fuoriDalRegistro($utente)) {
            return;
        }

        $studio = $this->studioDelDato($request) ?? $utente->organization_id;
        $organizzazione = $studio === $utente->organization_id
            ? $utente->organization
            : \App\Models\Organization::find($studio);

        if ($organizzazione?->haModulo('audit') ?? false) {
            $this->registra($request, $response, $utente, $studio);
        }
    }

    /**
     * Lo studio a cui appartiene il dato toccato, quando è un altro.
     *
     * Un ospite (docs/ospiti.md) lavora nel cantiere di un altro studio: le
     * sue modifiche vanno nel registro di quello studio, che è il titolare dei
     * dati e deve poter vedere chi li ha toccati, non nel registro del suo.
     * Si guarda il cantiere dell'indirizzo, o quello del dato
     * dell'indirizzo che ne porta uno.
     */
    private function studioDelDato(Request $request): ?int
    {
        foreach ($request->route()?->parameters() ?? [] as $valore) {
            if ($valore instanceof \App\Models\Cantiere) {
                return (int) $valore->organization_id;
            }

            if ($valore instanceof \Illuminate\Database\Eloquent\Model && $valore->getAttribute('cantiere_id') !== null) {
                $studio = DB::table('cantieri')->where('id', $valore->getAttribute('cantiere_id'))->value('organization_id');

                return $studio === null ? null : (int) $studio;
            }
        }

        return null;
    }

    /**
     * L'ultima volta che si è fatto vivo, letture comprese.
     *
     * Via query diretta e non `$utente->save()`: passando dal modello si
     * muoverebbe anche `updated_at`, e da quel momento «modificato» su un utente
     * vorrebbe dire «ha aperto una pagina».
     */
    private function segnaAttivita(User $utente): void
    {
        $ultima = $utente->ultima_attivita_il;

        if ($ultima !== null && $ultima->gt(now()->subMinutes(self::MINUTI_TOLLERANZA))) {
            return;
        }

        DB::table('users')->where('id', $utente->getKey())->update([
            'ultima_attivita_il' => now(),
        ]);
    }

    private function daRegistrare(Request $request): bool
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return false;
        }

        return ! $request->is(...self::IGNORATE);
    }

    private function registra(Request $request, Response $response, User $utente, ?int $studio): void
    {
        [$risorsa, $risorsaId] = $this->risorsa($request);

        AuditEvento::create([
            'organization_id' => $studio,
            'user_id' => $utente->getKey(),
            // Congelati adesso: fra un anno quell'utente potrebbe non esserci
            // più, e una riga senza nome non serve a niente.
            'utente_nome' => $utente->name,
            'utente_email' => $utente->email,
            'azione' => $this->azione($request),
            'risorsa' => $risorsa,
            'risorsa_id' => $risorsaId,
            'metodo' => $request->method(),
            'percorso' => mb_substr($request->path(), 0, 255),
            'esito' => $response->getStatusCode(),
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);
    }

    /**
     * Gesti che il verbo HTTP racconterebbe male.
     *
     * Unire due anagrafiche è un POST, ma quello che succede è che una scheda
     * **sparisce**: segnarlo «creato» nel registro sarebbe il contrario. Si
     * guarda l'ultimo pezzo del percorso, e solo per i gesti che qui dentro
     * sono nominati — il resto resta al verbo, che per le operazioni normali
     * dice la cosa giusta.
     *
     * @var array<string, string>
     */
    private const GESTI = [
        'unisci' => 'unito',
    ];

    private function azione(Request $request): string
    {
        $ultimo = basename($request->path());

        if (isset(self::GESTI[$ultimo])) {
            return self::GESTI[$ultimo];
        }

        return match ($request->method()) {
            'POST' => 'creato',
            'PUT', 'PATCH' => 'modificato',
            'DELETE' => 'eliminato',
            default => 'altro',
        };
    }

    /**
     * Su cosa ha agito: la prima risorsa del percorso e il primo id numerico.
     *
     * `cantieri/12/note` diventa «cantieri 12», non «note»: quello che serve
     * per raggruppare è l'oggetto di cui si parla, e le note di un cantiere
     * sono ancora quel cantiere. Il percorso intero resta nella sua colonna per
     * i casi in cui questa sintesi non basta.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function risorsa(Request $request): array
    {
        $segmenti = array_values(array_filter(
            explode('/', $request->path()),
            fn (string $s) => $s !== '' && $s !== 'api'
        ));

        $risorsa = null;
        $id = null;

        foreach ($segmenti as $segmento) {
            if (ctype_digit($segmento)) {
                if ($risorsa !== null && $id === null) {
                    $id = (int) $segmento;
                }

                continue;
            }

            $risorsa ??= mb_substr($segmento, 0, 60);
        }

        return [$risorsa, $id];
    }
}

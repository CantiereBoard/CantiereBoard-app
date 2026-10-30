<?php

namespace App\Notifiche\Canali;

use App\Models\User;
use App\Notifiche\Esito;
use App\Notifiche\IndirizzoEsterno;
use App\Notifiche\Messaggio;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Notifiche push tramite ntfy (ntfy.sh o un'istanza self-hosted).
 *
 * ## I tre modi supportati
 *
 * | Configurazione | Autenticazione | Quando si usa |
 * |---|---|---|
 * | solo URL | nessuna | topic pubblico: chiunque ne conosca il nome pubblica e legge |
 * | URL + utente + password | HTTP Basic | topic protetto con un account ntfy |
 * | URL + password, senza utente | Bearer | topic protetto con un access token |
 *
 * La distinzione fra le ultime due sta tutta nella presenza dell'username: è
 * la convenzione di ntfy stesso, dove un access token si incolla da solo,
 * senza un utente a cui appartenere.
 */
class CanaleNtfy extends CanaleBase
{
    private const NON_RAGGIUNGIBILE = 'Questo indirizzo non si può usare: deve essere un server ntfy raggiungibile da Internet.';

    /** Oltre questo tempo si rinuncia: una push non deve rallentare il resto. */
    private const TIMEOUT_SECONDI = 10;

    public function chiave(): string
    {
        return 'ntfy';
    }

    public function nome(): string
    {
        return 'ntfy';
    }

    public function presentazione(): string
    {
        return 'Recapita le notifiche sul telefono senza registrazioni: installa l\'app ntfy, '
            .'iscriviti a un topic e incolla qui il suo indirizzo. Funziona con ntfy.sh e con '
            .'qualunque istanza tua.';
    }

    public function campi(): array
    {
        return [
            [
                'chiave' => 'url',
                'etichetta' => 'Indirizzo del topic',
                'tipo' => 'url',
                'obbligatorio' => true,
                'esempio' => 'https://ntfy.sh/mio-topic-cantieri',
            ],
            [
                'chiave' => 'username',
                'etichetta' => 'Utente',
                'tipo' => 'testo',
                'obbligatorio' => false,
                'aiuto' => 'Solo per i topic protetti da un account ntfy. Lascialo vuoto se usi un access token.',
            ],
            [
                'chiave' => 'password',
                'etichetta' => 'Password o access token',
                'tipo' => 'segreto',
                'obbligatorio' => false,
                'aiuto' => 'Vuoto se il topic è pubblico. Con l\'utente compilato vale come password, da solo come access token.',
                'esempio' => 'tk_...',
            ],
        ];
    }

    public function valida(array $configurazione): array
    {
        $url = trim((string) ($configurazione['url'] ?? ''));

        if (! self::urlValido($url)) {
            throw ValidationException::withMessages([
                'configurazione.url' => ['Inserisci un indirizzo http o https completo, per esempio https://ntfy.sh/mio-topic.'],
            ]);
        }

        if (IndirizzoEsterno::risolvi($url) === null) {
            throw ValidationException::withMessages([
                'configurazione.url' => [self::NON_RAGGIUNGIBILE],
            ]);
        }

        return [
            'url' => $url,
            'username' => self::vuotoComeNull($configurazione['username'] ?? null),
            'password' => self::vuotoComeNull($configurazione['password'] ?? null),
        ];
    }

    public function descrizione(array $configurazione): string
    {
        $url = (string) ($configurazione['url'] ?? '');
        $topic = trim((string) parse_url($url, PHP_URL_PATH), '/') ?: $url;

        return $topic.' · '.$this->modalita($configurazione);
    }

    /**
     * Come si sta autenticando, a parole. Serve all'interfaccia per dire cosa
     * sta usando **senza mai mostrare il segreto**.
     */
    public function modalita(array $configurazione): string
    {
        $password = self::vuotoComeNull($configurazione['password'] ?? null);
        $username = self::vuotoComeNull($configurazione['username'] ?? null);

        if ($password === null) {
            return 'topic pubblico';
        }

        return $username !== null ? 'utente e password' : 'access token';
    }

    public function invia(array $configurazione, Messaggio $messaggio, User $destinatario): Esito
    {
        $url = (string) ($configurazione['url'] ?? '');

        if (! self::urlValido($url)) {
            return Esito::errore('Indirizzo del topic non valido.');
        }

        // Il controllo si rifà a ogni invio e non solo al salvataggio: il nome
        // può essere stato ripuntato nel frattempo. Gli IP che escono di qui
        // sono quelli a cui ci si collega, senza risolvere una seconda volta.
        $indirizzi = IndirizzoEsterno::risolvi($url);
        if ($indirizzi === null) {
            return Esito::errore(self::NON_RAGGIUNGIBILE);
        }

        try {
            $richiesta = Http::timeout(self::TIMEOUT_SECONDI)
                // Niente redirect: un 302 verso un indirizzo interno
                // scavalcherebbe il controllo appena fatto.
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => IndirizzoEsterno::opzioniCurl($url, $indirizzi),
                ])
                ->withHeaders(array_filter([
                    'Content-Type' => 'text/plain; charset=utf-8',
                    // ntfy legge titolo e link dagli header, che devono essere
                    // latin-1: i caratteri fuori ASCII vengono tolti invece di
                    // rischiare un header non valido.
                    'Title' => self::headerAscii($messaggio->titolo),
                    'Click' => $messaggio->link,
                ]));

            if ($intestazione = self::autorizzazione($configurazione)) {
                $richiesta = $richiesta->withHeaders(['Authorization' => $intestazione]);
            }

            $risposta = $richiesta->withBody($messaggio->testo, 'text/plain')->post($url);

            if ($risposta->failed()) {
                $motivo = "ntfy ha risposto HTTP {$risposta->status()}";

                if ($risposta->status() === 401 || $risposta->status() === 403) {
                    $motivo .= ': il topic è protetto e le credenziali non bastano.';
                }

                Log::warning("[ntfy] invio a {$url} rifiutato: {$motivo}");

                return Esito::errore($motivo);
            }

            return Esito::ok();
        } catch (Throwable $e) {
            Log::warning("[ntfy] invio a {$url} non riuscito: {$e->getMessage()}");

            // Il dettaglio resta nel log. Restituito all'utente, il testo
            // dell'eccezione diceva cosa c'era dall'altra parte (porta chiusa,
            // servizio che risponde in un altro protocollo...).
            return Esito::errore($e instanceof ConnectionException
                ? 'ntfy non risponde: controlla l\'indirizzo, o riprova più tardi.'
                : 'Invio a ntfy non riuscito.');
        }
    }

    /**
     * Solo http(s): un valore salvato non deve poter far parlare il backend
     * con un altro protocollo (file://, gopher://) né raggiungere risorse
     * locali.
     */
    public static function urlValido(?string $url): bool
    {
        if ($url === null || trim($url) === '') {
            return false;
        }

        $schema = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        return in_array($schema, ['http', 'https'], true) && $host !== null && $host !== '';
    }

    /**
     * Un username significa Basic; una password da sola è un access token
     * ntfy, che viaggia come Bearer.
     */
    private static function autorizzazione(array $configurazione): ?string
    {
        $password = self::vuotoComeNull($configurazione['password'] ?? null);
        $username = self::vuotoComeNull($configurazione['username'] ?? null);

        if ($password === null) {
            return null;
        }

        return $username !== null
            ? 'Basic '.base64_encode("{$username}:{$password}")
            : "Bearer {$password}";
    }

    /** Ripiego su un titolo neutro se non resta niente di stampabile. */
    private static function headerAscii(string $testo): string
    {
        $pulito = trim(preg_replace('/[^\x20-\x7E]/', '', $testo) ?? '');

        return $pulito !== '' ? $pulito : 'CantiereBoard';
    }

    private static function vuotoComeNull(mixed $valore): ?string
    {
        $valore = $valore === null ? null : trim((string) $valore);

        return ($valore === null || $valore === '') ? null : $valore;
    }
}

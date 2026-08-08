<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Invio di notifiche push tramite ntfy (ntfy.sh o un'istanza self-hosted).
 *
 * Ogni utente può configurare il proprio topic; quando c'è, ogni notifica
 * in-app viene rilanciata anche lì.
 *
 * ## I tre modi supportati
 *
 * | Configurazione | Autenticazione | Quando si usa |
 * |---|---|---|
 * | solo URL | nessuna | topic pubblico, chiunque conosca il nome può pubblicare e leggere |
 * | URL + utente + password | HTTP Basic | topic protetto con un account ntfy |
 * | URL + password (senza utente) | Bearer | topic protetto con un access token |
 *
 * La distinzione fra le ultime due sta tutta nella presenza dell'username: è la
 * stessa convenzione dell'originale e di ntfy stesso, dove un token si incolla
 * da solo senza un utente a cui appartenere.
 */
class Ntfy
{
    /** Oltre questo tempo si rinuncia: una push non deve rallentare il resto. */
    private const TIMEOUT_SECONDI = 10;

    /**
     * Pubblica un messaggio. **Non solleva mai eccezioni**: il fallimento di un
     * canale esterno non deve annullare la notifica in-app già registrata.
     *
     * @return bool true se ntfy ha accettato il messaggio
     */
    public function invia(
        ?string $url,
        string $titolo,
        string $messaggio,
        ?string $link = null,
        ?string $username = null,
        ?string $password = null,
    ): bool {
        if (! self::urlValido($url)) {
            return false;
        }

        try {
            $richiesta = Http::timeout(self::TIMEOUT_SECONDI)
                ->withHeaders(array_filter([
                    'Content-Type' => 'text/plain; charset=utf-8',
                    // ntfy legge titolo e link dagli header, che devono essere
                    // latin-1: i caratteri fuori ASCII vengono tolti invece di
                    // rischiare un header non valido.
                    'Title' => self::headerAscii($titolo),
                    'Click' => $link,
                ]));

            if ($intestazione = self::autorizzazione($username, $password)) {
                $richiesta = $richiesta->withHeaders(['Authorization' => $intestazione]);
            }

            $risposta = $richiesta->withBody($messaggio, 'text/plain')->post($url);

            if ($risposta->failed()) {
                Log::warning("[ntfy] invio a {$url} rifiutato con HTTP {$risposta->status()}");

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning("[ntfy] invio a {$url} non riuscito: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Solo http(s): un valore salvato non deve poter far parlare il backend con
     * un altro protocollo (file://, gopher://) né raggiungere risorse locali.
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
     * Modalità di autenticazione desumibile da come è configurato l'utente.
     * Serve all'interfaccia per spiegare cosa sta usando senza mostrare il
     * segreto.
     */
    public static function modalita(?string $url, ?string $username, bool $haPassword): string
    {
        if (! self::urlValido($url)) {
            return 'nessuno';
        }

        if (! $haPassword) {
            return 'pubblico';
        }

        return ($username !== null && $username !== '') ? 'utente-password' : 'token';
    }

    /**
     * Un username significa Basic; una password da sola è un access token ntfy,
     * che viaggia come Bearer.
     */
    private static function autorizzazione(?string $username, ?string $password): ?string
    {
        if ($password === null || $password === '') {
            return null;
        }

        if ($username !== null && $username !== '') {
            return 'Basic '.base64_encode("{$username}:{$password}");
        }

        return "Bearer {$password}";
    }

    /** Ripiego su un titolo neutro se non resta niente di stampabile. */
    private static function headerAscii(string $testo): string
    {
        $pulito = trim(preg_replace('/[^\x20-\x7E]/', '', $testo) ?? '');

        return $pulito !== '' ? $pulito : 'ERPbunt';
    }
}

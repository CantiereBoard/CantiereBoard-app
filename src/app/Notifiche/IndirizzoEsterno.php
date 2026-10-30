<?php

namespace App\Notifiche;

/**
 * Se il server può chiamare l'indirizzo che un utente ha scritto.
 *
 * I canali di notifica fanno partire richieste HTTP verso un indirizzo scelto
 * dall'utente (il topic ntfy, l'endpoint di una push). Senza controlli,
 * chiunque abbia un account poteva scrivere `http://db:3306`, l'indirizzo del
 * pannello del reverse proxy o `169.254.169.254`, premere «prova» e leggere
 * nella risposta cosa c'era dall'altra parte: una scansione della rete
 * interna dei container fatta dal server per conto suo.
 *
 * La regola: l'host deve risolversi **solo** a indirizzi pubblici. Fanno
 * eccezione i domini elencati in `DOMINIO_INTERNO`, cioè quelli che chi
 * amministra il server ospita sulla stessa macchina e che `rete-interna.sh`
 * punta di proposito al reverse proxy, su un IP privato (vedi
 * docs/operazioni.md). Li ha scritti l'amministratore e non l'utente, ed è
 * questo che li rende affidabili.
 *
 * Chi chiama usa gli IP restituiti per **fissare** la connessione
 * (`CURLOPT_RESOLVE`): se il nome venisse risolto una seconda volta al
 * momento dell'invio, un DNS che cambia risposta fra il controllo e la
 * richiesta (DNS rebinding) farebbe passare un indirizzo interno.
 */
class IndirizzoEsterno
{
    /**
     * Gli IP pubblici a cui collegarsi, una lista vuota per un dominio interno
     * dichiarato (lo risolve /etc/hosts), o null se l'indirizzo non si può
     * chiamare.
     *
     * @return list<string>|null
     */
    public static function risolvi(string $url): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower(trim($host, '[]'));

        if (in_array($host, self::dominiInterni(), true)) {
            return [];
        }

        $indirizzi = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            : self::indirizziDi($host);

        if ($indirizzi === []) {
            return null;
        }

        foreach ($indirizzi as $ip) {
            if (! self::pubblico($ip)) {
                return null;
            }
        }

        return $indirizzi;
    }

    /**
     * L'opzione curl che lega il nome agli IP appena controllati.
     *
     * @param  list<string>  $indirizzi
     * @return array<int, mixed>
     */
    public static function opzioniCurl(string $url, array $indirizzi): array
    {
        if ($indirizzi === []) {
            return [];
        }

        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $porta = parse_url($url, PHP_URL_PORT)
            ?: (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80);

        $elenco = implode(',', array_map(
            fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            $indirizzi
        ));

        return [CURLOPT_RESOLVE => ["{$host}:{$porta}:{$elenco}"]];
    }

    private static function pubblico(string $ip): bool
    {
        // NO_PRIV toglie 10/8, 172.16/12, 192.168/16 e fc00::/7; NO_RES
        // toglie loopback, link-local (169.254, il metadata dei cloud),
        // 0.0.0.0/8 e gli altri blocchi riservati.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return list<string> */
    private static function indirizziDi(string $host): array
    {
        $v4 = @gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$v4, ...$v6]));
    }

    /** @return list<string> */
    private static function dominiInterni(): array
    {
        $elenco = (string) config('notifiche.domini_interni', '');

        return array_values(array_filter(array_map(
            'strtolower',
            preg_split('/[\s,]+/', $elenco) ?: []
        )));
    }
}

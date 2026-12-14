<?php

namespace App\Services;

use App\Notifiche\IndirizzoEsterno;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Il protocollo CalDAV, quanto ne serve per le cose da fare: trovare gli
 * elenchi di attività di un account e parlare con le singole attività.
 *
 * ## Perché CalDAV e non l'API di Nextcloud
 *
 * L'app Attività di Nextcloud non ha un'API sua: le attività sono `VTODO`
 * dentro calendari CalDAV, ed è CalDAV che parlano anche Thunderbird,
 * DAVx⁵ e tasks.org. Lo stesso codice funziona quindi con ownCloud,
 * Radicale, Baïkal, SOGo, Davical, mailbox.org, Fastmail: chiunque esponga
 * attività su CalDAV. Il nome di Nextcloud compare solo nelle scorciatoie per
 * trovare l'indirizzo giusto.
 *
 * ## Le cautele
 *
 * Le stesse dei calendari personali (vedi CalendariPersonali): è un
 * indirizzo scritto dall'utente che il server va a chiamare, quindi ogni
 * richiesta passa da `IndirizzoEsterno` — solo host pubblici, IP fissati per
 * la connessione — e i redirect si seguono a mano ricontrollandoli. In più
 * qui si manda una password: un redirect verso un altro host la porterebbe
 * con sé, ed è per questo che un redirect si segue solo dentro lo stesso
 * host.
 *
 * L'XML si legge con DOM e `LIBXML_NONET`: niente risorse esterne, niente
 * entità da risolvere.
 *
 * ## Autenticazione
 *
 * Basic, che è quella di Nextcloud e di quasi tutti; se il server risponde
 * 401 chiedendo solo Digest (Baïkal com'era una volta, Davical) si riprova
 * con quella.
 */
class Caldav
{
    public const NS_DAV = 'DAV:';

    public const NS_CALDAV = 'urn:ietf:params:xml:ns:caldav';

    public const NS_APPLE = 'http://apple.com/ns/ical/';

    private const TIMEOUT_SECONDI = 15;

    /** Un elenco più grande è quasi certamente un errore. */
    private const MASSIMO_BYTE = 10 * 1024 * 1024;

    private const REDIRECT_MASSIMI = 5;

    /** Gli elenchi di un account oltre i quali si smette di contare. */
    private const MASSIMO_ELENCHI = 50;

    private bool $digest = false;

    public function __construct(private readonly string $utente, private readonly string $password) {}

    /**
     * Ripulisce l'indirizzo scritto dall'utente: lo schema se manca, niente
     * credenziali nell'indirizzo, e le pagine dell'interfaccia di Nextcloud
     * (`…/index.php/apps/tasks/…`, `…/apps/calendar`) ridotte alla radice
     * dell'installazione, sottocartella compresa.
     */
    public static function normalizza(string $url): string
    {
        $url = trim($url);

        if ($url !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://'.$url;
        }

        $url = preg_replace('#^(https?://)[^/@]*@#i', '$1', $url);
        $url = preg_replace('#^(https?://[^/]+(?:/.*?)?)/(?:index\.php(?:/.*)?|apps(?:/.*)?)$#i', '$1', $url);

        return $url;
    }

    /** Solo http e https, con un host. */
    public static function indirizzoValido(string $url): bool
    {
        return (bool) preg_match('#^https?://#i', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_string(parse_url($url, PHP_URL_HOST));
    }

    /**
     * Un href della risposta reso assoluto rispetto all'indirizzo chiesto.
     *
     * Quasi sempre è un percorso che comincia con `/`; i server che lo
     * scrivono intero, o relativo, ci sono lo stesso.
     */
    public static function assoluto(string $base, string $href): string
    {
        $href = trim($href);

        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        $radice = preg_replace('#^(https?://[^/]+).*$#i', '$1', $base);

        if (str_starts_with($href, '/')) {
            return $radice.$href;
        }

        $percorso = (string) parse_url($base, PHP_URL_PATH);
        $cartella = str_ends_with($percorso, '/') ? $percorso : (dirname($percorso) === '/' ? '/' : dirname($percorso).'/');

        return $radice.$cartella.$href;
    }

    /**
     * Gli elenchi di attività dell'account, a partire dall'indirizzo dato.
     *
     * L'indirizzo può essere la radice del server (`https://cloud.esempio.it`),
     * l'indirizzo CalDAV che le app mostrano (`…/remote.php/dav`), quello di
     * un singolo elenco, o una pagina dell'interfaccia di Nextcloud: dalla
     * radice si prova `/.well-known/caldav` (RFC 6764), poi la strada di
     * Nextcloud e ownCloud, poi la radice stessa. Trovato chi è l'utente
     * (`current-user-principal`), si chiede dove stanno i suoi calendari
     * (`calendar-home-set`) e lì si tengono quelli che accettano `VTODO`.
     *
     * @return list<array{url: string, nome: string, colore: ?string}>
     * @throws RuntimeException con un messaggio da mostrare all'utente
     */
    public function scopri(string $url): array
    {
        $url = self::normalizza($url);

        if (! self::indirizzoValido($url)) {
            throw new RuntimeException("Indirizzo non valido: scrivi quello del server, per esempio https://cloud.esempio.it.");
        }

        $percorso = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $radice = rtrim($url, '/');
        $partenze = $percorso === ''
            ? [$radice.'/.well-known/caldav', $radice.'/remote.php/dav/', $radice.'/']
            : [$url];

        $principale = null;
        $ultimoErrore = null;

        foreach ($partenze as $partenza) {
            try {
                [$risposte, $chiesto] = $this->propfind($partenza, 0, '<d:current-user-principal/>');
            } catch (RuntimeException $e) {
                // Utente e password sbagliati non migliorano cambiando
                // indirizzo: si dice subito.
                if ($e->getCode() === 401) throw $e;
                $ultimoErrore = $e;
                continue;
            }

            foreach ($risposte as $risposta) {
                $href = $this->hrefDentro($risposta['props']['{DAV:}current-user-principal'] ?? null);
                if ($href !== null) {
                    $principale = self::assoluto($chiesto, $href);
                    break 2;
                }
            }
        }

        if ($principale !== null) {
            [$risposte, $chiesto] = $this->propfind($principale, 0, '<c:calendar-home-set/>');
            $casa = null;
            foreach ($risposte as $risposta) {
                $href = $this->hrefDentro($risposta['props']['{'.self::NS_CALDAV.'}calendar-home-set'] ?? null);
                if ($href !== null) {
                    $casa = self::assoluto($chiesto, $href);
                    break;
                }
            }
            $dove = $casa ?? $principale;
        } elseif ($percorso !== '') {
            // Un server che non dice chi è l'utente: si guarda l'indirizzo
            // dato come se fosse già la cartella dei calendari, o un elenco.
            $dove = $url;
        } else {
            throw $ultimoErrore ?? new RuntimeException('A questo indirizzo non risponde un server CalDAV.');
        }

        [$risposte, $chiesto] = $this->propfind($dove, 1, '<d:resourcetype/><d:displayname/><c:supported-calendar-component-set/><a:calendar-color/>');

        $elenchi = [];

        foreach ($risposte as $risposta) {
            $tipo = $risposta['props']['{DAV:}resourcetype'] ?? null;
            if (! $tipo instanceof DOMElement || ! $this->haFiglio($tipo, self::NS_CALDAV, 'calendar')) continue;

            // Senza l'elenco dei componenti, il server li accetta tutti.
            $componenti = $risposta['props']['{'.self::NS_CALDAV.'}supported-calendar-component-set'] ?? null;
            if ($componenti instanceof DOMElement && ! $this->accettaAttivita($componenti)) continue;

            $indirizzo = self::assoluto($chiesto, $risposta['href']);
            $nome = trim((string) ($risposta['props']['{DAV:}displayname'] ?? null)?->textContent);
            if ($nome === '') {
                $nome = rawurldecode(basename(rtrim((string) parse_url($indirizzo, PHP_URL_PATH), '/'))) ?: 'Attività';
            }

            $colore = trim((string) ($risposta['props']['{'.self::NS_APPLE.'}calendar-color'] ?? null)?->textContent);

            $elenchi[$indirizzo] = [
                'url' => rtrim($indirizzo, '/').'/',
                'nome' => mb_substr($nome, 0, 150),
                'colore' => preg_match('/^#[0-9a-fA-F]{6}/', $colore) ? strtolower(substr($colore, 0, 7)) : null,
            ];

            if (count($elenchi) >= self::MASSIMO_ELENCHI) break;
        }

        return array_values($elenchi);
    }

    /**
     * PROPFIND con le proprietà indicate (scritte coi prefissi `d:`, `c:`,
     * `a:`), già lette.
     *
     * @return array{0: list<array{href: string, props: array<string, DOMElement>}>, 1: string} le risposte e l'indirizzo a cui sono arrivate, dopo i redirect
     * @throws RuntimeException
     */
    public function propfind(string $url, int $profondita, string $proprieta): array
    {
        $corpo = '<?xml version="1.0" encoding="utf-8"?>'
            .'<d:propfind xmlns:d="DAV:" xmlns:c="'.self::NS_CALDAV.'" xmlns:a="'.self::NS_APPLE.'">'
            ."<d:prop>{$proprieta}</d:prop></d:propfind>";

        [$risposta, $chiesto] = $this->richiesta('PROPFIND', $url, $corpo, ['Depth' => (string) $profondita]);

        if ($risposta->status() !== 207) {
            throw new RuntimeException($this->spiega($risposta->status()), $risposta->status());
        }

        return [$this->multistatus($risposta->body()), $chiesto];
    }

    /**
     * Una richiesta al server, con l'autenticazione, i controlli
     * sull'indirizzo e i redirect seguiti a mano.
     *
     * I redirect si seguono solo per le letture (GET, PROPFIND, REPORT) e
     * solo verso lo stesso host: una scrittura che rimbalza altrove vuol dire
     * che l'indirizzo è sbagliato, e la password non deve partire verso un
     * host diverso da quello che l'utente ha scritto.
     *
     * @param  array<string, string>  $intestazioni
     * @return array{0: Response, 1: string} la risposta e l'indirizzo finale
     * @throws RuntimeException
     */
    public function richiesta(string $metodo, string $url, ?string $corpo = null, array $intestazioni = [], string $tipo = 'application/xml; charset=utf-8'): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        for ($passo = 0; $passo <= self::REDIRECT_MASSIMI; $passo++) {
            if (! self::indirizzoValido($url)) {
                throw new RuntimeException('Indirizzo non valido: deve cominciare con https:// o http://.');
            }

            if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== $host) {
                throw new RuntimeException('Il server rimanda a un altro indirizzo ('.parse_url($url, PHP_URL_HOST).'): scrivi direttamente quello.');
            }

            $indirizzi = IndirizzoEsterno::risolvi($url);

            if ($indirizzi === null) {
                throw new RuntimeException('Questo indirizzo non si può usare: deve essere un server raggiungibile da Internet.');
            }

            $risposta = $this->invia($metodo, $url, $corpo, $intestazioni, $tipo, $indirizzi);

            // Solo Digest: si riprova una volta con quella.
            if ($risposta->status() === 401 && ! $this->digest) {
                $sfida = strtolower(implode(',', $risposta->headers()['WWW-Authenticate'] ?? $risposta->headers()['www-authenticate'] ?? []));
                if (str_contains($sfida, 'digest') && ! str_contains($sfida, 'basic')) {
                    $this->digest = true;
                    $risposta = $this->invia($metodo, $url, $corpo, $intestazioni, $tipo, $indirizzi);
                }
            }

            if (in_array($risposta->status(), [301, 302, 303, 307, 308], true) && in_array($metodo, ['GET', 'PROPFIND', 'REPORT'], true)) {
                $dove = $risposta->header('Location');
                if ($dove === '') break;
                $url = self::assoluto($url, $dove);
                continue;
            }

            if ($risposta->status() === 401) {
                throw new RuntimeException('Il server ha rifiutato utente e password. Su Nextcloud serve una password per applicazione: Impostazioni personali → Sicurezza → «Crea nuova password per applicazione».', 401);
            }

            return [$risposta, $url];
        }

        throw new RuntimeException('Il server rimanda da un indirizzo all\'altro senza arrivare: controlla l\'indirizzo.');
    }

    /** Il messaggio per l'utente di una risposta che non è quella attesa. */
    public function spiega(int $stato): string
    {
        return match (true) {
            $stato === 403 => 'Il server non lascia fare questa operazione con questo utente: forse l\'elenco è condiviso in sola lettura.',
            $stato === 404 => 'A questo indirizzo non c\'è niente: controlla l\'indirizzo del server.',
            $stato === 405, $stato === 501 => 'A questo indirizzo non risponde un server CalDAV.',
            $stato === 412 => 'L\'attività è stata cambiata nel frattempo dall\'altra parte: ricarica e riprova.',
            $stato === 507 => 'Lo spazio sul server è finito.',
            $stato >= 500 => "Il server ha un problema (HTTP {$stato}): riprova più tardi.",
            default => "Il server ha risposto HTTP {$stato}.",
        };
    }

    /**
     * @param  array<string, string>  $intestazioni
     * @param  list<string>  $indirizzi
     */
    private function invia(string $metodo, string $url, ?string $corpo, array $intestazioni, string $tipo, array $indirizzi): Response
    {
        try {
            $client = Http::timeout(self::TIMEOUT_SECONDI)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => IndirizzoEsterno::opzioniCurl($url, $indirizzi),
                    'on_headers' => function ($r) {
                        if ((int) $r->getHeaderLine('Content-Length') > self::MASSIMO_BYTE) {
                            throw new RuntimeException('troppo grande');
                        }
                    },
                ])
                ->withHeaders($intestazioni);

            $client = $this->digest
                ? $client->withDigestAuth($this->utente, $this->password)
                : $client->withBasicAuth($this->utente, $this->password);

            if ($corpo !== null) {
                $client = $client->withBody($corpo, $tipo);
            }

            $risposta = $client->send($metodo, $url);
        } catch (Throwable $e) {
            Log::info("[caldav] {$metodo} non riuscita: ".get_class($e).': '.$e->getMessage());

            $troppoGrande = false;
            for ($causa = $e; $causa !== null; $causa = $causa->getPrevious()) {
                $troppoGrande = $troppoGrande || str_contains($causa->getMessage(), 'troppo grande');
            }

            // Il dettaglio resta nel log: detto all'utente, il testo
            // dell'eccezione racconterebbe cosa c'è dall'altra parte.
            throw new RuntimeException($troppoGrande
                ? 'La risposta del server è troppo grande.'
                : 'Il server non risponde: controlla l\'indirizzo, o riprova più tardi.');
        }

        if (strlen($risposta->body()) > self::MASSIMO_BYTE) {
            throw new RuntimeException('La risposta del server è troppo grande.');
        }

        return $risposta;
    }

    /**
     * Le risposte di un 207 Multi-Status, con le proprietà trovate (stato
     * 200) per nome in notazione di Clark: `{DAV:}displayname`.
     *
     * @return list<array{href: string, props: array<string, DOMElement>}>
     * @throws RuntimeException
     */
    public function multistatus(string $xml): array
    {
        $documento = new DOMDocument;

        if ($xml === '' || ! @$documento->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('Il server ha risposto con qualcosa che non è CalDAV.');
        }

        $xpath = new DOMXPath($documento);
        $xpath->registerNamespace('d', self::NS_DAV);

        $risposte = [];

        foreach ($xpath->query('//d:response') as $risposta) {
            $href = trim($xpath->evaluate('string(d:href)', $risposta));
            if ($href === '') continue;

            $props = [];
            foreach ($xpath->query('d:propstat', $risposta) as $propstat) {
                $stato = $xpath->evaluate('string(d:status)', $propstat);
                if (! preg_match('#\s2\d\d(\s|$)#', $stato)) continue;

                foreach ($xpath->query('d:prop/*', $propstat) as $prop) {
                    $props['{'.$prop->namespaceURI.'}'.$prop->localName] = $prop;
                }
            }

            $risposte[] = ['href' => $href, 'props' => $props];
        }

        return $risposte;
    }

    /** Il testo del primo `<d:href>` dentro una proprietà. */
    private function hrefDentro(?DOMElement $proprieta): ?string
    {
        if ($proprieta === null) return null;

        $href = $proprieta->getElementsByTagNameNS(self::NS_DAV, 'href')->item(0);
        $testo = $href ? trim($href->textContent) : '';

        return $testo === '' ? null : $testo;
    }

    private function haFiglio(DOMElement $elemento, string $ns, string $nome): bool
    {
        return $elemento->getElementsByTagNameNS($ns, $nome)->length > 0;
    }

    private function accettaAttivita(DOMElement $insieme): bool
    {
        foreach ($insieme->getElementsByTagNameNS(self::NS_CALDAV, 'comp') as $comp) {
            if (strtoupper($comp->getAttribute('name')) === 'VTODO') return true;
        }

        return false;
    }
}

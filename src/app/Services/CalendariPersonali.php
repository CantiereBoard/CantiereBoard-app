<?php

namespace App\Services;

use App\Models\CalendarioPersonale;
use App\Notifiche\IndirizzoEsterno;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Legge i calendari personali a cui un utente si è iscritto e ne tira fuori
 * gli eventi di un giorno.
 *
 * ## Perché dal server e non dal browser
 *
 * Il browser non può leggere un calendario di Google da una pagina di un altro
 * sito (CORS), e l'indirizzo segreto starebbe in chiaro nella pagina. Lo legge
 * il server, che lo tiene cifrato.
 *
 * ## Le stesse cautele di ntfy
 *
 * È un indirizzo scritto dall'utente che il server va a chiamare: senza
 * controlli, `http://db:3306` o `169.254.169.254` farebbero leggere al server
 * la rete interna per conto di chiunque abbia un account. Ogni richiesta passa
 * da `IndirizzoEsterno` — solo host pubblici, IP fissati per la connessione —
 * e i redirect si seguono a mano, ricontrollando ogni passo: Outlook e iCloud
 * ne fanno uno, e seguirli alla cieca scavalcherebbe il controllo.
 *
 * ## Ricorrenze e fusi orari
 *
 * Li risolve sabre/vobject: un calendario vero è fatto per metà di eventi che
 * si ripetono («ogni martedì»), con eccezioni e spostamenti, e in fusi orari
 * scritti in tre modi diversi. Scriverlo a mano voleva dire sbagliarlo.
 *
 * ## La cache
 *
 * Gli eventi di una settimana si conservano un quarto d'ora per calendario:
 * aprire la pagina dieci volte in una mattina non deve voler dire dieci
 * richieste a Google, e un evento aggiunto sul telefono compare entro pochi
 * minuti. «Aggiorna» nelle impostazioni la svuota.
 */
class CalendariPersonali
{
    private const TIMEOUT_SECONDI = 10;

    /** Un calendario più grande è quasi certamente un indirizzo sbagliato. */
    private const MASSIMO_BYTE = 5 * 1024 * 1024;

    private const REDIRECT_MASSIMI = 3;

    private const MINUTI_CACHE = 15;

    private const MINUTI_ERRORE = 5;

    /** Quanti giorni si leggono a ogni lettura, a partire da ieri. */
    private const GIORNI_FINESTRA = 9;

    /**
     * Normalizza l'indirizzo scritto dall'utente: `webcal://` è lo schema con
     * cui i servizi pubblicano i calendari, e vuol dire https.
     */
    public static function normalizza(string $url): string
    {
        $url = trim($url);
        $url = preg_match('#^webcals?://#i', $url) ? preg_replace('#^webcals?://#i', 'https://', $url) : $url;

        return self::nextcloud($url);
    }

    /**
     * Nextcloud offre tre indirizzi per un calendario condiviso con un link, e
     * solo quello «di sottoscrizione» dà il file .ics. Gli altri due si
     * ricavano dallo stesso token:
     * - la pagina pubblica `…/apps/calendar/p/TOKEN[/vista/data]` diventa
     *   `…/remote.php/dav/public-calendars/TOKEN?export`;
     * - `public-calendars/TOKEN` senza `?export` risponderebbe all'elenco
     *   WebDAV, non al calendario: si aggiunge.
     * Il prefisso prima di `/index.php` o `/apps` resta, per i Nextcloud
     * installati in una sottocartella.
     */
    private static function nextcloud(string $url): string
    {
        if (preg_match('#^(https?://.+?)(?:/index\.php)?/apps/calendar/(?:embed|p)/([A-Za-z0-9]+)(?:[/?\#].*)?$#i', $url, $m)) {
            return "{$m[1]}/remote.php/dav/public-calendars/{$m[2]}?export";
        }

        if (preg_match('#^(https?://.+?/remote\.php/dav/public-calendars/[A-Za-z0-9]+)/?$#i', $url, $m)) {
            return "{$m[1]}?export";
        }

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
     * Legge il calendario e controlla che sia un calendario: serve quando lo si
     * aggiunge, per dire subito che l'indirizzo è sbagliato invece di scoprirlo
     * domattina guardando un foglio vuoto.
     *
     * @throws RuntimeException con un messaggio da mostrare all'utente
     */
    public function verifica(string $url): void
    {
        $this->leggi($this->scarica($url));
    }

    /**
     * Gli eventi di un giorno, da tutti i calendari attivi dell'utente.
     *
     * Un calendario che non si legge non ferma gli altri: il suo errore si
     * scrive sulla riga (lo si vede nelle impostazioni) e la pagina mostra
     * quello che c'è.
     *
     * @param  iterable<CalendarioPersonale>  $calendari
     * @return array{eventi: list<array<string, mixed>>, errori: list<array{id: int, nome: string, errore: string}>}
     */
    public function eventiDel(iterable $calendari, CarbonImmutable $giorno): array
    {
        $eventi = [];
        $errori = [];

        foreach ($calendari as $calendario) {
            if (! $calendario->attivo) continue;

            try {
                $settimana = $this->settimana($calendario);
            } catch (Throwable $e) {
                $errori[] = ['id' => $calendario->id, 'nome' => $calendario->nome, 'errore' => $calendario->errore ?? 'Calendario non leggibile.'];
                continue;
            }

            foreach ($settimana as $evento) {
                if ($this->toccaIlGiorno($evento, $giorno)) {
                    $eventi[] = [
                        ...$evento,
                        'calendario_id' => $calendario->id,
                        'calendario' => $calendario->nome,
                        'colore' => $calendario->colore,
                    ];
                }
            }
        }

        usort($eventi, fn ($a, $b) => [$a['tutto_il_giorno'] ? 0 : 1, $a['inizio']] <=> [$b['tutto_il_giorno'] ? 0 : 1, $b['inizio']]);

        return ['eventi' => $eventi, 'errori' => $errori];
    }

    public function dimentica(CalendarioPersonale $calendario): void
    {
        Cache::forget($this->chiave($calendario));
    }

    /**
     * Gli eventi della finestra corrente, dalla cache o letti adesso.
     *
     * @return list<array<string, mixed>>
     */
    private function settimana(CalendarioPersonale $calendario): array
    {
        $chiave = $this->chiave($calendario);
        $valore = Cache::get($chiave);

        if (! is_array($valore)) {
            try {
                $valore = ['eventi' => $this->leggi($this->scarica((string) $calendario->url))];
                $this->annota($calendario, ['letto_il' => now(), 'errore' => null]);
                Cache::put($chiave, $valore, now()->addMinutes(self::MINUTI_CACHE));
            } catch (Throwable $e) {
                // Un errore imprevisto all'utente arriva come «non leggibile»:
                // il motivo vero deve restare almeno nel log.
                if (! $e instanceof RuntimeException) {
                    Log::warning("[giornata] calendario {$calendario->id}: ".get_class($e).': '.$e->getMessage());
                }

                $valore = ['errore' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'Calendario non leggibile.', 0, 500)];
                $this->annota($calendario, ['errore' => $valore['errore']]);
                // Anche il fallimento si ricorda, per meno tempo: un
                // calendario che non risponde farebbe aspettare dieci secondi
                // a ogni apertura della pagina.
                Cache::put($chiave, $valore, now()->addMinutes(self::MINUTI_ERRORE));
            }
        }

        if (isset($valore['errore'])) {
            throw new RuntimeException($valore['errore']);
        }

        return $valore['eventi'];
    }

    /**
     * Scrive l'esito dell'ultima lettura senza toccare `updated_at`: la chiave
     * della cache dipende da quella colonna, e cambiarla a ogni lettura
     * vorrebbe dire non trovare mai niente in cache.
     *
     * @param  array<string, mixed>  $valori
     */
    private function annota(CalendarioPersonale $calendario, array $valori): void
    {
        DB::table('calendari_personali')->where('id', $calendario->id)->update($valori);
        $calendario->forceFill($valori)->syncOriginalAttributes(array_keys($valori));
    }

    /**
     * La chiave dipende dal giorno di oggi — la finestra si sposta a
     * mezzanotte — e dall'ultima modifica della riga: cambiato l'indirizzo, la
     * cache vecchia non vale più.
     */
    private function chiave(CalendarioPersonale $calendario): string
    {
        return sprintf('giornata:calendario:%d:%s:%s', $calendario->id, $calendario->updated_at?->timestamp ?? 0, now()->toDateString());
    }

    /** @throws RuntimeException */
    private function scarica(string $url): string
    {
        for ($passo = 0; $passo <= self::REDIRECT_MASSIMI; $passo++) {
            if (! self::indirizzoValido($url)) {
                throw new RuntimeException('Indirizzo non valido: deve cominciare con https://, http:// o webcal://.');
            }

            $indirizzi = IndirizzoEsterno::risolvi($url);

            if ($indirizzi === null) {
                throw new RuntimeException('Questo indirizzo non si può usare: deve essere un calendario raggiungibile da Internet.');
            }

            try {
                $risposta = Http::timeout(self::TIMEOUT_SECONDI)
                    ->withOptions([
                        'allow_redirects' => false,
                        'curl' => IndirizzoEsterno::opzioniCurl($url, $indirizzi),
                        // Si smette di leggere oltre il tetto invece di
                        // caricarsi in memoria un file di qualunque dimensione.
                        'on_headers' => function ($r) {
                            $lunghezza = (int) $r->getHeaderLine('Content-Length');
                            if ($lunghezza > self::MASSIMO_BYTE) {
                                throw new RuntimeException('Il calendario è troppo grande.');
                            }
                        },
                    ])
                    ->withHeaders(['Accept' => 'text/calendar, */*;q=0.5'])
                    ->get($url);
            } catch (Throwable $e) {
                Log::info("[giornata] calendario non raggiungibile: {$e->getMessage()}");

                $troppoGrande = false;
                for ($causa = $e; $causa !== null; $causa = $causa->getPrevious()) {
                    $troppoGrande = $troppoGrande || str_contains($causa->getMessage(), 'troppo grande');
                }

                // Il dettaglio resta nel log: detto all'utente, il testo
                // dell'eccezione racconterebbe cosa c'è dall'altra parte.
                throw new RuntimeException($troppoGrande
                    ? 'Il calendario è troppo grande.'
                    : 'Il calendario non risponde: controlla l\'indirizzo, o riprova più tardi.');
            }

            if ($risposta->redirect()) {
                $dove = $risposta->header('Location');

                if ($dove === '') break;

                // Un Location relativo si risolve sull'host di partenza.
                $url = str_starts_with($dove, '/')
                    ? preg_replace('#^(https?://[^/]+).*$#i', '$1', $url).$dove
                    : self::normalizza($dove);

                continue;
            }

            // L'indirizzo CalDAV di Nextcloud chiede utente e password: qui
            // non si danno, serve il link di sottoscrizione pubblico.
            if ($risposta->status() === 401 && str_contains($url, '/remote.php/dav/calendars/')) {
                throw new RuntimeException("Questo è l'indirizzo CalDAV di Nextcloud, che chiede utente e password. Serve invece il link di sottoscrizione: nel calendario di Nextcloud, ⋯ accanto al calendario → Condividi → Condividi link (+), poi ⋯ accanto al link → «Copia link di sottoscrizione».");
            }

            if ($risposta->status() === 401 || $risposta->status() === 403 || $risposta->status() === 404) {
                throw new RuntimeException("Il servizio ha rifiutato l'indirizzo (HTTP {$risposta->status()}): forse è stato reimpostato. Copia di nuovo l'indirizzo segreto.");
            }

            if ($risposta->failed()) {
                throw new RuntimeException("Il servizio ha risposto HTTP {$risposta->status()}.");
            }

            $corpo = $risposta->body();

            if (strlen($corpo) > self::MASSIMO_BYTE) {
                throw new RuntimeException('Il calendario è troppo grande.');
            }

            return $corpo;
        }

        throw new RuntimeException('Il calendario rimanda da un indirizzo all\'altro senza arrivare: controlla l\'indirizzo.');
    }

    /**
     * Gli eventi da ieri ai prossimi giorni, con le ricorrenze già sciolte.
     *
     * @return list<array<string, mixed>>
     * @throws RuntimeException
     */
    private function leggi(string $ics): array
    {
        if (! str_contains($ics, 'BEGIN:VCALENDAR')) {
            throw new RuntimeException("L'indirizzo non porta a un calendario iCal: usa quello che finisce in .ics (in Google è «Indirizzo segreto in formato iCal»).");
        }

        try {
            $calendario = Reader::read($ics, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (Throwable $e) {
            throw new RuntimeException('Il calendario non si riesce a leggere: il file non è un iCal valido.');
        }

        if (! $calendario instanceof VCalendar) {
            throw new RuntimeException('Il calendario non si riesce a leggere: il file non è un iCal valido.');
        }

        $fuso = new DateTimeZone(config('app.timezone'));
        $dal = new DateTimeImmutable('yesterday', $fuso);
        $al = $dal->modify('+'.self::GIORNI_FINESTRA.' days');

        try {
            // Scioglie le ricorrenze dentro la finestra e porta tutto in UTC;
            // gli eventi che non la toccano spariscono.
            $calendario = $calendario->expand($dal, $al, $fuso);
        } catch (Throwable $e) {
            throw new RuntimeException('Il calendario contiene ricorrenze che non si riescono a leggere.');
        }

        $eventi = [];

        foreach ($calendario->select('VEVENT') as $evento) {
            if (strtoupper((string) ($evento->STATUS ?? '')) === 'CANCELLED') continue;
            if (! isset($evento->DTSTART)) continue;

            $tuttoIlGiorno = ! $evento->DTSTART->hasTime();
            $inizio = DateTimeImmutable::createFromInterface($evento->DTSTART->getDateTime($fuso))->setTimezone($fuso);

            if (isset($evento->DTEND)) {
                $fine = DateTimeImmutable::createFromInterface($evento->DTEND->getDateTime($fuso))->setTimezone($fuso);
            } elseif (isset($evento->DURATION)) {
                $fine = $inizio->add($evento->DURATION->getDateInterval());
            } else {
                $fine = $tuttoIlGiorno ? $inizio->modify('+1 day') : $inizio;
            }

            $eventi[] = [
                'titolo' => mb_substr(trim((string) ($evento->SUMMARY ?? '')) ?: '(senza titolo)', 0, 200),
                'luogo' => isset($evento->LOCATION) ? mb_substr(trim((string) $evento->LOCATION), 0, 200) : null,
                'tutto_il_giorno' => $tuttoIlGiorno,
                // In ora locale, senza fuso: la pagina lavora con l'orologio
                // dell'agenda, non con istanti.
                'inizio' => $inizio->format('Y-m-d\TH:i'),
                'fine' => $fine->format('Y-m-d\TH:i'),
            ];

            // Un tetto: un calendario con migliaia di eventi in una settimana
            // è un errore, e la pagina non deve pagarlo.
            if (count($eventi) >= 500) break;
        }

        return $eventi;
    }

    /**
     * Se l'evento occupa almeno un pezzo del giorno. Per gli eventi di tutto il
     * giorno la fine è esclusa, come vuole iCal: dal 3 al 4 vuol dire il 3.
     *
     * @param  array<string, mixed>  $evento
     */
    private function toccaIlGiorno(array $evento, CarbonImmutable $giorno): bool
    {
        $inizioGiorno = $giorno->startOfDay()->format('Y-m-d\TH:i');
        $fineGiorno = $giorno->addDay()->startOfDay()->format('Y-m-d\TH:i');

        if ($evento['inizio'] === $evento['fine']) {
            return $evento['inizio'] >= $inizioGiorno && $evento['inizio'] < $fineGiorno;
        }

        return $evento['inizio'] < $fineGiorno && $evento['fine'] > $inizioGiorno;
    }
}

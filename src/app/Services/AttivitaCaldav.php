<?php

namespace App\Services;

use App\Models\CollegamentoCaldav;
use App\Models\ListaCaldav;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Le cose da fare che stanno su un server CalDAV: leggerle, spuntarle,
 * aggiungerne, cambiarle e toglierle, **sul server**.
 *
 * ## Si legge e si scrive dall'altra parte
 *
 * Non c'è una copia locale (vedi la migrazione `create_cose_personali`): la
 * pagina chiede le attività di un elenco, e quando se ne spunta una si
 * scrive subito sul server. Così quello che si vede su Nextcloud, sul
 * telefono con DAVx⁵ o in Thunderbird è lo stesso che si vede qui, e non c'è
 * una sincronizzazione da tenere in piedi.
 *
 * ## Come si cambia un'attività senza rovinarla
 *
 * Un'attività è un file iCal con dentro molto più di quello che la pagina
 * mostra: promemoria, etichette, sotto-attività, proprietà dei singoli
 * programmi (`X-APPLE-…`, `X-NEXTCLOUD-…`). Riscriverla da zero le
 * perderebbe. Per questo ogni modifica rilegge il file com'è adesso, cambia
 * solo le proprietà toccate e lo rimanda con `If-Match`: se nel frattempo
 * qualcuno l'ha cambiato dal telefono il server risponde 412, e si riparte
 * una volta dal file nuovo invece di sovrascrivere il suo lavoro.
 *
 * ## Le attività che si ripetono
 *
 * Segnare fatta un'attività con `RRULE` vorrebbe dire, per i programmi che
 * le gestiscono, spostarla alla prossima volta; per gli altri chiuderle
 * tutte. Non c'è un modo giusto per tutti, e chiudere per sempre una serie
 * per sbaglio è peggio che dover passare da Nextcloud: si rifiuta, e lo si
 * dice.
 *
 * ## Cosa si legge
 *
 * Solo le aperte, chiedendole già filtrate al server (`COMPLETED` assente):
 * un elenco usato da anni ha migliaia di attività chiuse, e scaricarle a ogni
 * apertura per buttarle non serve a nessuno. Quelle spuntate qui restano in
 * pagina fino al prossimo caricamento, per poter tornare indietro.
 *
 * ## La cache
 *
 * Tre minuti per elenco: aprire la pagina dieci volte non vuol dire dieci
 * richieste a Nextcloud, e un'attività aggiunta dal telefono arriva in poco.
 * Ogni scrittura la svuota; «Aggiorna» la scavalca.
 */
class AttivitaCaldav
{
    private const MINUTI_CACHE = 3;

    private const MINUTI_ERRORE = 2;

    /** Oltre, un elenco aperto è quasi certamente un errore. */
    private const TETTO_VOCI = 1000;

    /** I colori che prendono gli elenchi che non ne hanno uno loro. */
    public const COLORI = ['#0082c9', '#2ca02c', '#d62728', '#e8870b', '#7c4dbd', '#17becf', '#8c564b', '#e377c2'];

    public function client(CollegamentoCaldav $collegamento): Caldav
    {
        return new Caldav((string) $collegamento->utente, (string) $collegamento->password);
    }

    /**
     * Gli elenchi di attività che il collegamento raggiunge. Serve anche su un
     * collegamento non ancora salvato: lo si salva solo se funziona, e senza
     * tenere aperta una transazione mentre si aspetta il server.
     *
     * @return list<array{url: string, nome: string, colore: ?string}>
     * @throws RuntimeException
     */
    public function trova(CollegamentoCaldav $collegamento): array
    {
        try {
            $trovate = $this->client($collegamento)->scopri((string) $collegamento->url);
        } catch (RuntimeException $e) {
            $this->annota('collegamenti_caldav', $collegamento, ['errore' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }

        if ($trovate === []) {
            $messaggio = 'Il server risponde, ma con questo utente non ci sono elenchi di attività. Su Nextcloud si creano dall\'app Attività.';
            $this->annota('collegamenti_caldav', $collegamento, ['errore' => $messaggio]);
            throw new RuntimeException($messaggio);
        }

        return $trovate;
    }

    /**
     * Allinea le righe agli elenchi trovati: aggiunge quelli nuovi, aggiorna
     * il nome di quelli che c'erano — colore e interruttore restano quelli
     * scelti qui — e toglie quelli spariti dall'altra parte.
     *
     * @param  list<array{url: string, nome: string, colore: ?string}>  $trovate  da `trova()`
     */
    public function allineaListe(CollegamentoCaldav $collegamento, array $trovate): void
    {
        $esistenti = $collegamento->liste()->get()->keyBy('url');
        $visti = [];

        foreach ($trovate as $i => $trovata) {
            $visti[] = $trovata['url'];
            $lista = $esistenti[$trovata['url']] ?? null;

            if ($lista) {
                if ($lista->nome !== $trovata['nome']) {
                    $lista->update(['nome' => $trovata['nome']]);
                }
                continue;
            }

            ListaCaldav::create([
                'organization_id' => $collegamento->organization_id,
                'user_id' => $collegamento->user_id,
                'collegamento_caldav_id' => $collegamento->id,
                'url' => $trovata['url'],
                'nome' => $trovata['nome'],
                'colore' => $trovata['colore'] ?? self::COLORI[($esistenti->count() + $i) % count(self::COLORI)],
                'attiva' => true,
            ]);
        }

        $collegamento->liste()->whereNotIn('url', $visti)->delete();
        $this->annota('collegamenti_caldav', $collegamento, ['letto_il' => now(), 'errore' => null]);
    }

    /**
     * Le attività aperte di un elenco, dalla cache o lette adesso.
     *
     * @return list<array<string, mixed>>
     * @throws RuntimeException
     */
    public function voci(ListaCaldav $lista, bool $rileggi = false): array
    {
        $chiave = $this->chiave($lista);
        $valore = $rileggi ? null : Cache::get($chiave);

        if (! is_array($valore)) {
            try {
                $valore = ['voci' => $this->leggi($lista)];
                $this->annota('liste_caldav', $lista, ['errore' => null]);
                Cache::put($chiave, $valore, now()->addMinutes(self::MINUTI_CACHE));
            } catch (Throwable $e) {
                if (! $e instanceof RuntimeException) {
                    Log::warning("[cose personali] elenco {$lista->id}: ".get_class($e).': '.$e->getMessage());
                }

                $valore = ['errore' => mb_substr($e instanceof RuntimeException ? $e->getMessage() : 'Elenco non leggibile.', 0, 500)];
                $this->annota('liste_caldav', $lista, ['errore' => $valore['errore']]);
                // Anche il fallimento si ricorda, per meno tempo: un server
                // che non risponde farebbe aspettare ogni apertura.
                Cache::put($chiave, $valore, now()->addMinutes(self::MINUTI_ERRORE));
            }
        }

        if (isset($valore['errore'])) {
            throw new RuntimeException($valore['errore']);
        }

        return $valore['voci'];
    }

    public function dimentica(ListaCaldav $lista): void
    {
        Cache::forget($this->chiave($lista));
    }

    /**
     * Aggiunge un'attività all'elenco, con un nome di file nuovo e
     * `If-None-Match: *`: se per un caso impossibile il file esistesse già,
     * il server rifiuta invece di sovrascriverlo.
     *
     * @param  array<string, mixed>  $dati  titolo, note, scadenza, priorita
     * @return array<string, mixed> la voce come la legge la pagina
     * @throws RuntimeException
     */
    public function crea(ListaCaldav $lista, array $dati): array
    {
        $uid = (string) Str::uuid();
        $adesso = $this->adesso();

        $calendario = new VCalendar([
            'PRODID' => '-//CantiereBoard//Le mie cose da fare//IT',
            'VTODO' => [
                'UID' => $uid,
                'CREATED' => $adesso,
                'DTSTAMP' => $adesso,
                'STATUS' => 'NEEDS-ACTION',
                'SUMMARY' => $dati['titolo'],
            ],
        ]);

        $attivita = $calendario->VTODO;
        $this->applica($calendario, $attivita, $dati);

        $url = $lista->url.$uid.'.ics';
        $ics = $calendario->serialize();

        [$risposta] = $this->client($lista->collegamento)->richiesta('PUT', $url, $ics, ['If-None-Match' => '*'], 'text/calendar; charset=utf-8');

        if (! $risposta->successful()) {
            throw new RuntimeException($this->client($lista->collegamento)->spiega($risposta->status()));
        }

        $this->dimentica($lista);

        return $this->voce($ics, $url, $this->etag($risposta->header('ETag')));
    }

    /**
     * Cambia un'attività: rilegge il file, tocca solo i campi dati, lo rimanda
     * con `If-Match`. Su un 412 — l'ha cambiata qualcun altro nel frattempo —
     * si riparte una volta dal file nuovo.
     *
     * @param  array<string, mixed>  $dati  fatta, stato (da_fare|in_corso), titolo, note, scadenza, priorita
     * @return array<string, mixed>
     * @throws RuntimeException
     */
    public function modifica(ListaCaldav $lista, string $href, array $dati): array
    {
        $url = $this->dentro($lista, $href);
        $client = $this->client($lista->collegamento);

        for ($tentativo = 0; $tentativo < 2; $tentativo++) {
            [$risposta] = $client->richiesta('GET', $url, null, ['Accept' => 'text/calendar']);

            if ($risposta->status() === 404) {
                $this->dimentica($lista);
                throw new RuntimeException('L\'attività non c\'è più: forse è stata tolta dall\'altra parte.');
            }

            if (! $risposta->successful()) {
                throw new RuntimeException($client->spiega($risposta->status()));
            }

            $etag = $this->etag($risposta->header('ETag'));
            $calendario = $this->calendario($risposta->body());
            $attivita = $this->principale($calendario);

            if ($attivita === null) {
                throw new RuntimeException('Il file sul server non contiene un\'attività.');
            }

            if (array_key_exists('fatta', $dati) && isset($attivita->RRULE)) {
                throw new RuntimeException('È un\'attività che si ripete: segnala fatta da Nextcloud o dal programma che usi, che sa come passare alla prossima volta.');
            }

            $this->applica($calendario, $attivita, $dati);
            $ics = $calendario->serialize();

            [$scritta] = $client->richiesta('PUT', $url, $ics, $etag ? ['If-Match' => $etag] : [], 'text/calendar; charset=utf-8');

            if ($scritta->status() === 412 && $tentativo === 0) {
                continue;
            }

            if (! $scritta->successful()) {
                throw new RuntimeException($client->spiega($scritta->status()));
            }

            $this->dimentica($lista);

            return $this->voce($ics, $url, $this->etag($scritta->header('ETag')));
        }

        throw new RuntimeException($client->spiega(412));
    }

    /** @throws RuntimeException */
    public function elimina(ListaCaldav $lista, string $href): void
    {
        $url = $this->dentro($lista, $href);
        $client = $this->client($lista->collegamento);

        [$risposta] = $client->richiesta('DELETE', $url);

        // Già tolta dall'altra parte: il risultato è quello voluto.
        if (! $risposta->successful() && $risposta->status() !== 404) {
            throw new RuntimeException($client->spiega($risposta->status()));
        }

        $this->dimentica($lista);
    }

    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     * @throws RuntimeException
     */
    private function leggi(ListaCaldav $lista): array
    {
        $corpo = '<?xml version="1.0" encoding="utf-8"?>'
            .'<c:calendar-query xmlns:d="DAV:" xmlns:c="'.Caldav::NS_CALDAV.'">'
            .'<d:prop><d:getetag/><c:calendar-data/></d:prop>'
            .'<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VTODO">'
            .'<c:prop-filter name="COMPLETED"><c:is-not-defined/></c:prop-filter>'
            .'</c:comp-filter></c:comp-filter></c:filter>'
            .'</c:calendar-query>';

        $client = $this->client($lista->collegamento);
        [$risposta, $chiesto] = $client->richiesta('REPORT', $lista->url, $corpo, ['Depth' => '1']);

        if ($risposta->status() !== 207) {
            throw new RuntimeException($client->spiega($risposta->status()));
        }

        $voci = [];

        foreach ($client->multistatus($risposta->body()) as $r) {
            $dati = $r['props']['{'.Caldav::NS_CALDAV.'}calendar-data'] ?? null;
            if ($dati === null) continue;

            try {
                $voce = $this->voce(
                    $dati->textContent,
                    Caldav::assoluto($chiesto, $r['href']),
                    $this->etag(($r['props']['{DAV:}getetag'] ?? null)?->textContent),
                );
            } catch (Throwable) {
                // Un file rovinato non deve nascondere gli altri.
                continue;
            }

            // Il server può ignorare il filtro: si ricontrolla qui.
            if ($voce !== null && ! $voce['fatta']) {
                $voci[] = $voce;
            }

            if (count($voci) >= self::TETTO_VOCI) break;
        }

        return $voci;
    }

    /**
     * Un'attività come la legge la pagina, o null se è annullata.
     *
     * @return array<string, mixed>|null
     */
    private function voce(string $ics, string $url, ?string $etag): ?array
    {
        $attivita = $this->principale($this->calendario($ics));

        if ($attivita === null) return null;

        $stato = strtoupper((string) ($attivita->STATUS ?? ''));
        if ($stato === 'CANCELLED') return null;

        $fuso = new DateTimeZone(config('app.timezone'));
        $scadenza = null;

        if (isset($attivita->DUE)) {
            $quando = DateTimeImmutable::createFromInterface($attivita->DUE->getDateTime($fuso))->setTimezone($fuso);
            $scadenza = $attivita->DUE->hasTime() ? $quando->format('Y-m-d\TH:i') : $quando->format('Y-m-d');
        }

        $fatta = $stato === 'COMPLETED' || isset($attivita->COMPLETED);

        $genitore = null;
        foreach ($attivita->select('RELATED-TO') as $legame) {
            $tipo = strtoupper((string) ($legame['RELTYPE'] ?? 'PARENT'));
            if ($tipo === 'PARENT') {
                $genitore = (string) $legame;
                break;
            }
        }

        return [
            'uid' => (string) ($attivita->UID ?? ''),
            'href' => $url,
            'etag' => $etag,
            'titolo' => mb_substr(trim((string) ($attivita->SUMMARY ?? '')) ?: '(senza titolo)', 0, 255),
            'note' => isset($attivita->DESCRIPTION) ? mb_substr(trim((string) $attivita->DESCRIPTION), 0, 5000) : null,
            'scadenza' => $scadenza,
            'priorita' => $this->prioritaDa((int) (string) ($attivita->PRIORITY ?? 0)),
            'fatta' => $fatta,
            // Per il kanban: CalDAV ha «in corso» ma non «in attesa».
            'colonna' => $fatta ? 'fatta' : ($stato === 'IN-PROCESS' ? 'in_corso' : 'da_fare'),
            'ricorrente' => isset($attivita->RRULE),
            'genitore' => $genitore,
        ];
    }

    /**
     * Scrive sull'attività i campi dati, e solo quelli.
     *
     * @param  array<string, mixed>  $dati
     */
    private function applica(VCalendar $calendario, Component $attivita, array $dati): void
    {
        $adesso = $this->adesso();

        // `stato` arriva dal kanban, ed è l'unico modo di dire «in corso»:
        // da fare o in corso, in tutti e due i casi non più completata.
        $aperta = match (true) {
            array_key_exists('stato', $dati) => $dati['stato'] === 'in_corso' ? 'IN-PROCESS' : 'NEEDS-ACTION',
            array_key_exists('fatta', $dati) && ! $dati['fatta'] => 'NEEDS-ACTION',
            default => null,
        };

        if (array_key_exists('fatta', $dati) && $dati['fatta']) {
            $attivita->STATUS = 'COMPLETED';
            $attivita->{'PERCENT-COMPLETE'} = 100;
            $attivita->COMPLETED = $adesso;
        } elseif ($aperta !== null) {
            $attivita->STATUS = $aperta;
            unset($attivita->COMPLETED);
            // Al 100% resterebbe una fatta per i programmi che guardano
            // la percentuale; quella di un lavoro a metà invece resta.
            if ((int) (string) ($attivita->{'PERCENT-COMPLETE'} ?? 0) >= 100) {
                unset($attivita->{'PERCENT-COMPLETE'});
            }
        }

        if (array_key_exists('titolo', $dati)) {
            $attivita->SUMMARY = $dati['titolo'];
        }

        if (array_key_exists('note', $dati)) {
            unset($attivita->DESCRIPTION);
            if (trim((string) $dati['note']) !== '') {
                $attivita->DESCRIPTION = $dati['note'];
            }
        }

        if (array_key_exists('scadenza', $dati)) {
            unset($attivita->DUE);
            if (! empty($dati['scadenza'])) {
                $giorno = DateTimeImmutable::createFromFormat('!Y-m-d', $dati['scadenza'], new DateTimeZone(config('app.timezone')));
                $attivita->add($calendario->createProperty('DUE', $giorno, ['VALUE' => 'DATE']));
            }
        }

        if (array_key_exists('priorita', $dati)) {
            unset($attivita->PRIORITY);
            $numero = ['alta' => 1, 'media' => 5, 'bassa' => 9][$dati['priorita'] ?? ''] ?? null;
            if ($numero !== null) {
                $attivita->PRIORITY = $numero;
            }
        }

        $attivita->{'LAST-MODIFIED'} = $adesso;
        $attivita->DTSTAMP = $adesso;
    }

    /**
     * La scala di iCal (1 la più alta, 9 la più bassa, 0 nessuna) ridotta
     * alle tre delle cose da fare in studio, come la riducono Nextcloud e
     * Thunderbird.
     */
    private function prioritaDa(int $numero): ?string
    {
        return match (true) {
            $numero >= 1 && $numero <= 4 => 'alta',
            $numero === 5 => 'media',
            $numero >= 6 && $numero <= 9 => 'bassa',
            default => null,
        };
    }

    /** @throws RuntimeException */
    private function calendario(string $ics): VCalendar
    {
        try {
            $calendario = Reader::read($ics, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (Throwable) {
            throw new RuntimeException('Il file dell\'attività non si riesce a leggere.');
        }

        if (! $calendario instanceof VCalendar) {
            throw new RuntimeException('Il file dell\'attività non si riesce a leggere.');
        }

        return $calendario;
    }

    /** L'attività del file: quella senza RECURRENCE-ID, se ce n'è più d'una. */
    private function principale(VCalendar $calendario): ?Component
    {
        $prima = null;

        foreach ($calendario->select('VTODO') as $attivita) {
            if (! isset($attivita->{'RECURRENCE-ID'})) return $attivita;
            $prima ??= $attivita;
        }

        return $prima;
    }

    /**
     * L'indirizzo dell'attività, controllando che stia **dentro** l'elenco.
     *
     * L'href arriva dal browser: senza questo controllo, chi ha un elenco
     * collegato potrebbe far scrivere o cancellare al server, con la sua
     * password, un file qualunque dello stesso host.
     *
     * @throws RuntimeException
     */
    private function dentro(ListaCaldav $lista, string $href): string
    {
        $url = Caldav::assoluto($lista->url, $href);

        // Il confronto si fa sui percorsi decodificati: lo stesso server può
        // scrivere `nome%40dominio` in un href e `nome@dominio` in un altro.
        // Quello che resta dopo l'elenco deve essere un nome di file e basta.
        $base = rawurldecode($lista->url);
        $pieno = rawurldecode($url);
        $resto = str_starts_with($pieno, $base) ? substr($pieno, strlen($base)) : '';

        if ($resto === '' || preg_match('#[/?\#\\\\]|\.\.#', $resto)) {
            throw new RuntimeException('Questa attività non appartiene all\'elenco.');
        }

        return $url;
    }

    private function etag(?string $etag): ?string
    {
        $etag = trim((string) $etag);

        return $etag === '' ? null : $etag;
    }

    private function adesso(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Scrive l'esito senza toccare `updated_at`: la chiave della cache
     * dipende da quella colonna (vedi CalendariPersonali::annota).
     *
     * @param  array<string, mixed>  $valori
     */
    private function annota(string $tabella, CollegamentoCaldav|ListaCaldav $riga, array $valori): void
    {
        if ($riga->exists) {
            DB::table($tabella)->where('id', $riga->id)->update($valori);
        }
        $riga->forceFill($valori)->syncOriginalAttributes(array_keys($valori));
    }

    private function chiave(ListaCaldav $lista): string
    {
        return sprintf('cose-personali:lista:%d:%s', $lista->id, $lista->updated_at?->timestamp ?? 0);
    }
}

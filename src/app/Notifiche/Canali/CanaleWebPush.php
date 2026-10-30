<?php

namespace App\Notifiche\Canali;

use App\Models\User;
use App\Notifiche\Esito;
use App\Notifiche\IndirizzoEsterno;
use App\Notifiche\Messaggio;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Push del browser (Web Push, RFC 8030/8291).
 *
 * È l'unico canale che non dipende da nessun servizio terzo: l'applicazione è
 * già una PWA installabile, e le push native arrivano su Chrome, Firefox, Edge
 * e Safari senza account da aprire né costi. Il "servizio di push" è quello
 * del browser (Google, Mozilla, Apple), ma non c'è niente da configurare con
 * loro: bastano una coppia di chiavi VAPID generate una volta sola.
 *
 * ## Perché non c'è un modulo da compilare
 *
 * L'iscrizione la produce **il browser** dopo che l'utente ha concesso il
 * permesso: un endpoint e due chiavi che nessuno digiterebbe a mano. Per
 * questo il canale dichiara `DA_DISPOSITIVO`, e l'interfaccia mostra un
 * pulsante invece di campi di testo.
 *
 * Ne segue anche che un canale vale **per quel dispositivo**: averne più d'uno
 * — il telefono e il computer dell'ufficio — è normale, ed è la ragione per cui
 * la tabella dei canali non ha mai imposto un canale per tipo.
 *
 * ## Perché la libreria e non a mano
 *
 * Il corpo di una push va cifrato secondo RFC 8291: ECDH su P-256, HKDF,
 * AES-128-GCM, padding, più un JWT ES256 per VAPID. Sono tutte primitive che
 * PHP ha, ma è crittografia che o è esatta o tace: un errore non dà un errore,
 * dà una notifica che non arriva. `minishlink/web-push` la implementa da anni
 * ed è la scelta prudente.
 *
 * La libreria è una dipendenza in più da installare, e se manca **questo
 * canale lo dice** invece di far cadere l'applicazione: le classi si toccano
 * solo dentro `invia()`.
 *
 * ## Cosa serve perché funzioni
 *
 * - `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` in `src/.env`
 *   (`php artisan webpush:chiavi` le genera);
 * - **HTTPS**: i browser non registrano un service worker altrove, salvo
 *   `localhost`;
 * - su iPhone e iPad, l'app **installata sulla schermata Home**: Safari
 *   consente le push solo alle PWA installate.
 */
class CanaleWebPush extends CanaleBase
{
    public function chiave(): string
    {
        return 'webpush';
    }

    public function nome(): string
    {
        return 'Push del browser';
    }

    public function modo(): string
    {
        return self::DA_DISPOSITIVO;
    }

    public function presentazione(): string
    {
        return 'Notifiche di sistema sul dispositivo che stai usando, senza account né '
            .'servizi esterni. Vanno attivate su ogni dispositivo separatamente: quello '
            ."che accendi qui non vale sul telefono. Su iPhone e iPad l'app dev'essere "
            .'installata sulla schermata Home.';
    }

    /**
     * Non si compila niente: l'iscrizione arriva dal browser. I campi restano
     * vuoti proprio per dire questo all'interfaccia.
     */
    public function campi(): array
    {
        return [];
    }

    public function datiInterfaccia(): array
    {
        return [
            // Serve al browser per firmare l'iscrizione. È pubblica per
            // definizione: sta nel codice di ogni pagina che si iscrive.
            'chiave_pubblica' => (string) config('notifiche.vapid.pubblica'),
            'configurato' => $this->configurato(),
        ];
    }

    public function valida(array $configurazione): array
    {
        $endpoint = trim((string) ($configurazione['endpoint'] ?? ''));
        $p256dh = trim((string) ($configurazione['p256dh'] ?? ''));
        $auth = trim((string) ($configurazione['auth'] ?? ''));

        // Non è un modulo compilato a mano: se qualcosa non torna, il browser
        // ha mandato qualcosa di inatteso e l'unica cosa sensata è rifarlo.
        $valido = str_starts_with($endpoint, 'https://')
            && $p256dh !== ''
            && $auth !== '';

        abort_unless($valido, 422, "L'iscrizione mandata dal browser non è valida: riprova ad attivare le notifiche su questo dispositivo.");

        // L'endpoint lo sceglie il browser, ma la richiesta arriva da chiunque:
        // deve essere un servizio di push su Internet, non un indirizzo della
        // rete interna (vedi IndirizzoEsterno).
        abort_if(IndirizzoEsterno::risolvi($endpoint) === null, 422, "L'iscrizione punta a un indirizzo che non è un servizio di push.");

        return [
            'endpoint' => $endpoint,
            'p256dh' => $p256dh,
            'auth' => $auth,
        ];
    }

    public function descrizione(array $configurazione): string
    {
        return $this->servizio((string) ($configurazione['endpoint'] ?? ''));
    }

    public function invia(array $configurazione, Messaggio $messaggio, User $destinatario): Esito
    {
        if (! class_exists(WebPush::class)) {
            return Esito::errore(
                'La libreria delle push non è installata: esegui '
                .'`composer install` nel container app.'
            );
        }

        if (! $this->configurato()) {
            return Esito::errore(
                'Le chiavi VAPID non sono impostate: genera le chiavi con '
                .'`php artisan webpush:chiavi` e mettile in src/.env.'
            );
        }

        // Di nuovo a ogni invio, come per ntfy: il nome può essere stato
        // ripuntato dopo l'iscrizione. Qui la connessione non si può fissare
        // agli IP controllati (la apre la libreria), e il controllo resta il
        // filtro: i servizi di push veri stanno tutti su Internet.
        if (IndirizzoEsterno::risolvi((string) ($configurazione['endpoint'] ?? '')) === null) {
            return Esito::errore("L'iscrizione punta a un indirizzo che non è un servizio di push.");
        }

        try {
            $push = new WebPush(['VAPID' => [
                // Chi è il mittente: i servizi di push lo usano per avvisare in
                // caso di problemi. Un `mailto:` o l'indirizzo del sito.
                'subject' => (string) config('notifiche.vapid.soggetto'),
                'publicKey' => (string) config('notifiche.vapid.pubblica'),
                'privateKey' => (string) config('notifiche.vapid.privata'),
            ]]);

            $rapporto = $push->sendOneNotification(
                Subscription::create([
                    'endpoint' => $configurazione['endpoint'] ?? '',
                    'publicKey' => $configurazione['p256dh'] ?? '',
                    'authToken' => $configurazione['auth'] ?? '',
                    // Esplicito e non lasciato al default: `aes128gcm` è la
                    // cifratura di RFC 8291, quella che tutti i browser
                    // attuali si aspettano. Il vecchio `aesgcm` sopravvive
                    // nelle librerie per compatibilità e non serve più.
                    'contentEncoding' => 'aes128gcm',
                ]),
                json_encode([
                    'titolo' => $messaggio->titolo,
                    'testo' => $messaggio->testo,
                    'link' => $messaggio->link,
                ], JSON_UNESCAPED_UNICODE),
            );

            if ($rapporto->isSuccess()) {
                return Esito::ok();
            }

            $motivo = $rapporto->getReason() ?: 'il servizio di push ha rifiutato il messaggio';

            Log::warning("[webpush] invio rifiutato: {$motivo}");

            // 404 o 410: l'utente ha revocato il permesso, disinstallato la
            // PWA o ripulito i dati del browser. Non tornerà: il canale va
            // spento, non riprovato.
            if ($rapporto->isSubscriptionExpired()) {
                return Esito::scaduto(
                    'Questo dispositivo non è più iscritto (permesso revocato o dati del '
                    .'browser cancellati). Riattiva le notifiche da lì.'
                );
            }

            return Esito::errore($motivo);
        } catch (Throwable $e) {
            Log::warning("[webpush] invio non riuscito: {$e->getMessage()}");

            return Esito::errore($e->getMessage());
        }
    }

    private function configurato(): bool
    {
        return config('notifiche.vapid.pubblica') && config('notifiche.vapid.privata');
    }

    /**
     * Dall'endpoint si ricava il browser, che è l'unica cosa utile da mostrare
     * a chi ha tre dispositivi iscritti e deve capire quale sta guardando.
     */
    private function servizio(string $endpoint): string
    {
        $host = (string) parse_url($endpoint, PHP_URL_HOST);

        return match (true) {
            str_contains($host, 'fcm.googleapis.com') => 'Chrome o Edge',
            str_contains($host, 'mozilla.com') => 'Firefox',
            str_contains($host, 'notify.windows.com') => 'Windows',
            str_contains($host, 'push.apple.com') => 'Safari (Apple)',
            $host !== '' => $host,
            default => 'dispositivo',
        };
    }
}

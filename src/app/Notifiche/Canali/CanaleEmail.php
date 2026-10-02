<?php

namespace App\Notifiche\Canali;

use App\Mail\Notifica;
use App\Models\User;
use App\Notifiche\Esito;
use App\Notifiche\Messaggio;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Notifiche per posta elettronica, all'indirizzo dell'account.
 *
 * ## Perché è sempre acceso e non si tocca
 *
 * Non si aggiunge, non si sospende, non si elimina: è l'unica riga fissa
 * dell'elenco dei canali. La ragione è che l'email dell'account è l'unico
 * recapito che il sistema sa di avere per certo — è quello con cui si entra —
 * e un promemoria che non arriva da nessuna parte è un promemoria inutile.
 * Tutti gli altri canali sono aggiunte a questo, non alternative.
 *
 * Ne segue che **non ha una riga in `canali_notifica`**: non ci sarebbe niente
 * da scriverci, e una riga cancellabile contraddirebbe il fatto che non si può
 * spegnere. L'unica azione possibile è la prova.
 *
 * ## Perché non si può scegliere l'indirizzo
 *
 * L'email è quella con cui si accede, e questo è un requisito di sicurezza
 * prima che una semplificazione: un campo libero permetterebbe di far arrivare
 * le notifiche di un cantiere a un indirizzo che nessuno ha mai verificato —
 * basterebbe un minuto davanti alla sessione aperta di un collega. Chi vuole
 * riceverle altrove inoltra dal proprio programma di posta, che è il posto
 * giusto per farlo.
 *
 * Ne segue che il canale **non ha campi da configurare**: si aggiunge e basta.
 * Da qui la regola generale nel controller — un canale senza campi può
 * esistere una volta sola, perché due sarebbero indistinguibili e
 * manderebbero lo stesso messaggio due volte.
 *
 * ## I promemoria mandano la loro email, non questa
 *
 * Un promemoria ha un'email sua, dedicata — cantiere, diagramma, date,
 * avanzamento, nota — e la manda **a chi ha questo canale acceso**, prima di
 * passare dal dispatcher. Per quel giro il canale viene quindi escluso (vedi
 * `Notificatore::inviaA()`), o chi ce l'ha acceso riceverebbe due messaggi per
 * lo stesso avviso.
 *
 * Qui c'era una spunta sul singolo promemoria, `via_email`, che decideva se
 * mandare quell'email. Si sovrapponeva a questa scelta — permanente e del
 * destinatario — e il risultato era che togliendola l'email arrivava lo stesso,
 * mandata dal canale. È stata tolta: la forma della notifica non è una scelta
 * di chi scrive, e dove recapitarla lo decide chi riceve.
 */
class CanaleEmail extends CanaleBase
{
    public function chiave(): string
    {
        return 'email';
    }

    public function nome(): string
    {
        return 'Email';
    }

    public function modo(): string
    {
        return self::DA_ACCOUNT;
    }

    public function presentazione(): string
    {
        return "Manda le notifiche all'indirizzo con cui accedi. Non è modificabile: "
            ."è lo stesso dell'account, e riceverlo altrove significherebbe mandare i dati "
            .'di un cantiere a un indirizzo mai verificato.';
    }

    /** Nessun campo: non c'è niente da chiedere. */
    public function campi(): array
    {
        return [];
    }

    public function valida(array $configurazione): array
    {
        return [];
    }

    /**
     * L'indirizzo lo passa chi mostra la riga, che è l'unico a sapere di quale
     * utente si tratta: il canale non ha una configurazione da cui ricavarlo.
     */
    public function descrizione(array $configurazione): string
    {
        return $configurazione['indirizzo'] ?? "l'indirizzo del tuo account";
    }

    public function invia(array $configurazione, Messaggio $messaggio, User $destinatario): Esito
    {
        if (! filter_var((string) $destinatario->email, FILTER_VALIDATE_EMAIL)) {
            return Esito::errore("L'account non ha un indirizzo email valido.");
        }

        try {
            Mail::to($destinatario->email)->send(new Notifica(
                titolo: $messaggio->titolo,
                testo: $messaggio->testo,
                link: $messaggio->link,
                organizzazione: $destinatario->organization,
            ));

            return Esito::ok();
        } catch (Throwable $e) {
            Log::warning("[email] invio a {$destinatario->email} non riuscito: {$e->getMessage()}");

            // Il caso di gran lunga più frequente in autoinstallazione: MAIL_*
            // non configurato in src/.env. Vale la pena dirlo, invece di
            // rimandare all'utente un errore SMTP crudo.
            return Esito::errore(
                $e->getMessage()."\nSe il messaggio parla di connessione o autenticazione, "
                .'controlla le impostazioni MAIL_ in src/.env.'
            );
        }
    }
}

<?php

namespace App\Support;

use App\Enums\Ruolo;
use App\Models\User;

/**
 * Le domande che il resto del programma fa alla modalità demo.
 *
 * Una classe sola perché la risposta a «siamo in demo?» e a «questo è un
 * account pubblico?» deve essere la stessa dappertutto: nel middleware che
 * blocca, nel login, nelle informative, nel comando che azzera. Vedi
 * config/demo.php.
 */
final class Demo
{
    public static function attiva(): bool
    {
        return (bool) config('demo.attiva');
    }

    /**
     * Se il ripristino può cancellare questa installazione: demo accesa **e**
     * host dichiarato uguale a quello di APP_URL. Le due chiavi stanno in
     * righe diverse del `.env`, e servono entrambe.
     */
    public static function ripristinoConsentito(): bool
    {
        $host = strtolower(trim((string) config('demo.host')));
        $hostApp = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return self::attiva() && $host !== '' && $host === $hostApp;
    }

    /** Le email degli account pubblici, in minuscolo. @return list<string> */
    public static function emailPubbliche(): array
    {
        return array_values(array_map(
            fn (array $account) => strtolower($account['email']),
            config('demo.account', []),
        ));
    }

    /** Un account che nessun visitatore deve poter toccare: i pubblici e il superadmin. */
    public static function protetto(?User $utente): bool
    {
        if (! self::attiva() || $utente === null) {
            return false;
        }

        return $utente->isSuperadmin() || self::emailPubblica($utente->email);
    }

    /**
     * Se le azioni di questo utente restano fuori dal registro attività.
     *
     * Nella demo il registro lo legge chiunque entri come amministratrice, e
     * il superadmin è la persona vera che gestisce l'installazione: la sua
     * email e i suoi IP non sono da mostrare ai visitatori. Il ruolo vero,
     * non la modalità in cui sta guardando.
     */
    public static function fuoriDalRegistro(?User $utente): bool
    {
        return self::attiva() && $utente !== null && $utente->ruoloReale() === Ruolo::Superadmin;
    }

    public static function emailPubblica(?string $email): bool
    {
        return self::attiva() && in_array(strtolower(trim((string) $email)), self::emailPubbliche(), true);
    }

    /**
     * Quello che il frontend deve sapere: per la pagina di accesso le
     * credenziali, per la fascia l'ora del ripristino. Null fuori dalla demo.
     *
     * @return array<string, mixed>|null
     */
    public static function perFrontend(): ?array
    {
        if (! self::attiva()) {
            return null;
        }

        return [
            'ora_ripristino' => config('demo.ora_ripristino'),
            'account' => array_values(array_map(fn (array $a) => [
                'etichetta' => $a['etichetta'],
                'descrizione' => $a['descrizione'],
                'nome' => $a['nome'],
                'email' => $a['email'],
                'password' => config('demo.password'),
            ], config('demo.account', []))),
        ];
    }
}

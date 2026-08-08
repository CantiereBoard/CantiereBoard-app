<?php

namespace App\Support;

/**
 * Accesso in sola lettura al registro dei moduli (config/modules.php).
 *
 * Esiste per non spargere `config('modules')` per tutto il codice e per avere
 * un solo punto dove cambiare la forma del registro se un domani servisse.
 */
class Moduli
{
    /** @return array<string, array> chiave modulo => metadati */
    public static function tutti(): array
    {
        return config('modules', []);
    }

    /** @return list<string> */
    public static function chiavi(): array
    {
        return array_keys(self::tutti());
    }

    public static function esiste(string $chiave): bool
    {
        return array_key_exists($chiave, self::tutti());
    }

    public static function meta(string $chiave): ?array
    {
        return self::tutti()[$chiave] ?? null;
    }

    /** Un modulo core è sempre attivo e non compare tra quelli concedibili. */
    public static function isCore(string $chiave): bool
    {
        return (bool) (self::meta($chiave)['core'] ?? false);
    }

    /**
     * Moduli che un amministratore può accendere o spegnere per un utente.
     *
     * @return array<string, array>
     */
    public static function assegnabili(): array
    {
        return array_filter(self::tutti(), fn (array $m) => ! ($m['core'] ?? false));
    }

    /** @return list<string> */
    public static function chiaviCore(): array
    {
        return array_keys(array_filter(self::tutti(), fn (array $m) => $m['core'] ?? false));
    }

    /**
     * Moduli che richiedono una licenza commerciale.
     *
     * @return list<string>
     */
    public static function chiaviEnterprise(): array
    {
        return array_keys(array_filter(
            self::tutti(),
            fn (array $m) => ($m['edition'] ?? 'community') === 'enterprise'
        ));
    }

    /**
     * Metadati destinati al frontend, con la chiave inclusa in ogni voce.
     *
     * @param  list<string>  $chiavi  moduli da esporre
     * @return list<array>
     */
    public static function perFrontend(array $chiavi): array
    {
        $tutti = self::tutti();

        return array_values(array_map(
            fn (string $chiave) => [
                'chiave' => $chiave,
                'nome' => $tutti[$chiave]['nome'] ?? $chiave,
                'descrizione' => $tutti[$chiave]['descrizione'] ?? '',
                'icona' => $tutti[$chiave]['icona'] ?? null,
                'rotta' => $tutti[$chiave]['rotta'] ?? null,
                // Il frontend nasconde i moduli core dal lanciatore: non sono
                // una scelta dell'utente, sono il tronco su cui stanno gli altri.
                'core' => (bool) ($tutti[$chiave]['core'] ?? false),
            ],
            array_filter($chiavi, fn (string $c) => isset($tutti[$c]))
        ));
    }
}

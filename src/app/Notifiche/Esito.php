<?php

namespace App\Notifiche;

/**
 * Come è andato un invio.
 *
 * Un semplice `bool` non basta: quando l'utente preme "Prova" vuole sapere
 * *perché* non ha funzionato, e i servizi lo dicono ("chat not found",
 * "HTTP 401"). Quel motivo va mostrato, non sepolto nel log.
 */
class Esito
{
    private function __construct(
        public readonly bool $riuscito,
        public readonly ?string $errore = null,
    ) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function errore(string $motivo): self
    {
        return new self(false, $motivo);
    }
}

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
        /**
         * Il fallimento è **definitivo**: riprovare non servirà mai.
         *
         * Vale per un'iscrizione push revocata dal browser o scaduta. Non è la
         * rete che va e viene: quel destinatario non esiste più, e un canale
         * che fallirà per sempre va sospeso invece di riprovare a ogni
         * promemoria fino alla fine dei tempi.
         */
        public readonly bool $definitivo = false,
    ) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function errore(string $motivo): self
    {
        return new self(false, $motivo);
    }

    public static function scaduto(string $motivo): self
    {
        return new self(false, $motivo, true);
    }
}

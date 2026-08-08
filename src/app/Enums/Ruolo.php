<?php

namespace App\Enums;

/**
 * Ruolo globale dell'utente.
 *
 * Risponde alla domanda "che genere di cose può fare questa persona", mentre il
 * ruolo sul pivot di condivisione (owner/member) risponde a "su quali oggetti".
 * Le due dimensioni si compongono: un editor vede solo i cantieri che possiede
 * o che gli sono stati condivisi, un admin li vede tutti ma solo nella propria
 * organizzazione.
 */
enum Ruolo: string
{
    /** Gestisce l'installazione intera, tutte le organizzazioni, i moduli e i piani. */
    case Superadmin = 'superadmin';

    /** Governa la propria organizzazione: utenti, entità, condivisioni, moduli concessi. */
    case Admin = 'admin';

    /** Crea e modifica il proprio lavoro e quello condiviso con lui in scrittura. */
    case Editor = 'editor';

    /** Sola lettura: nessuna operazione di scrittura, in nessun contesto. */
    case Viewer = 'viewer';

    public function etichetta(): string
    {
        return match ($this) {
            self::Superadmin => 'Super amministratore',
            self::Admin => 'Amministratore',
            self::Editor => 'Editor',
            self::Viewer => 'Sola lettura',
        };
    }

    public function descrizione(): string
    {
        return match ($this) {
            self::Superadmin => "Controlla l'intera installazione: tutte le organizzazioni, i moduli e gli altri amministratori.",
            self::Admin => 'Gestisce utenti, dati e condivisioni della propria organizzazione.',
            self::Editor => 'Crea e modifica ciò che possiede o che gli è stato condiviso in scrittura.',
            self::Viewer => 'Consulta senza poter modificare nulla.',
        };
    }

    /**
     * Peso gerarchico: serve a impedire che un ruolo agisca su uno superiore
     * o pari (un admin non può modificare né declassare un altro admin).
     */
    public function livello(): int
    {
        return match ($this) {
            self::Superadmin => 40,
            self::Admin => 30,
            self::Editor => 20,
            self::Viewer => 10,
        };
    }

    /** Vede e amministra tutti i dati della propria organizzazione. */
    public function amministra(): bool
    {
        return $this->livello() >= self::Admin->livello();
    }

    /** Può creare o modificare qualcosa, da qualche parte. */
    public function puoScrivere(): bool
    {
        return $this->livello() >= self::Editor->livello();
    }

    /** Può creare, modificare ed eliminare utenti. */
    public function gestisceUtenti(): bool
    {
        return $this->amministra();
    }

    /** Supera i confini dell'organizzazione: solo il superadmin. */
    public function attraversaOrganizzazioni(): bool
    {
        return $this === self::Superadmin;
    }

    /**
     * Ruoli che un utente con questo ruolo può assegnare ad altri: mai il
     * proprio livello o superiore, così un admin non può creare altri admin
     * né promuovere sé stesso.
     */
    public function ruoliAssegnabili(): array
    {
        if ($this === self::Superadmin) {
            // Il superadmin è unico e si trasferisce con un comando dedicato,
            // non dall'elenco utenti: per questo non compare tra gli assegnabili.
            return [self::Admin, self::Editor, self::Viewer];
        }

        return array_values(array_filter(
            self::cases(),
            fn (self $r) => $r->livello() < $this->livello()
        ));
    }
}

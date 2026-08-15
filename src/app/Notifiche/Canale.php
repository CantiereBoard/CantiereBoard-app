<?php

namespace App\Notifiche;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Un mezzo con cui recapitare una notifica: ntfy, Telegram, e in futuro
 * qualunque altro.
 *
 * ## Perché un'interfaccia e non tre colonne in più
 *
 * La prima versione teneva la configurazione ntfy in `users.ntfy_*`. Funziona
 * finché il canale è uno solo: al secondo servono altre colonne, e all'utente
 * che ne vuole due dello stesso tipo (il topic di lavoro e quello personale)
 * non si può dire di sì. La configurazione sta quindi in una riga di
 * `canali_notifica` con un blob JSON cifrato, e la forma di quel blob la
 * descrive il canale stesso.
 *
 * ## Il canale descrive i propri campi
 *
 * `campi()` è insieme documentazione, validazione e sorgente del modulo che
 * l'utente compila: l'interfaccia web non sa nulla di ntfy né di Telegram, li
 * disegna da qui. Aggiungere un canale è una classe e una riga in
 * `config/notifiche.php`, senza toccare il frontend.
 */
interface Canale
{
    /** Si configura compilando un modulo: un indirizzo, un token. */
    public const DA_MODULO = 'modulo';

    /**
     * Si configura chiedendolo al dispositivo che si sta usando.
     *
     * Le push del browser sono così: l'iscrizione la produce il browser dopo
     * aver chiesto il permesso all'utente, e non c'è niente da digitare. Ne
     * segue anche che un canale del genere vale **per quel dispositivo**, e
     * averne più d'uno è normale — il telefono e il computer.
     */
    public const DA_DISPOSITIVO = 'dispositivo';

    /**
     * Non si configura affatto: **c'è sempre**, e il suo indirizzo è l'account.
     *
     * L'email è così. Non si aggiunge, non si sospende e non si elimina: è la
     * casella con cui si accede, e recapitare lì è il minimo che il sistema
     * possa garantire. Un canale del genere non ha una riga in
     * `canali_notifica` — non ci sarebbe niente da scriverci — e l'unica cosa
     * che si può fare è provarlo.
     */
    public const DA_ACCOUNT = 'account';

    /** Identificatore stabile: finisce nel database, non cambiarlo mai. */
    public function chiave(): string;

    /**
     * `DA_MODULO`, `DA_DISPOSITIVO` o `DA_ACCOUNT`: decide che interfaccia
     * disegnare e se il canale abbia una riga nel database.
     */
    public function modo(): string;

    /**
     * Dati pubblici che servono all'interfaccia per configurare il canale —
     * per le push, la chiave pubblica VAPID. Mai segreti: finiscono nel
     * browser di chiunque apra le impostazioni.
     *
     * @return array<string, mixed>
     */
    public function datiInterfaccia(): array;

    /** Nome mostrato all'utente. */
    public function nome(): string;

    /** Una frase che dice a cosa serve e cosa procurarsi prima di iniziare. */
    public function presentazione(): string;

    /**
     * I campi della configurazione, nell'ordine in cui vanno mostrati.
     *
     * Ogni campo: chiave, etichetta, tipo ('testo' | 'url' | 'segreto'),
     * obbligatorio, e facoltativamente aiuto ed esempio.
     *
     * @return array<int, array<string, mixed>>
     */
    public function campi(): array;

    /**
     * Controlla e normalizza la configurazione completa.
     *
     * @param  array<string, mixed>  $configurazione
     * @return array<string, mixed>
     *
     * @throws ValidationException con messaggi su `configurazione.<chiave>`
     */
    public function valida(array $configurazione): array;

    /**
     * Riassunto da mostrare nell'elenco dei canali: deve identificare *questo*
     * canale fra due dello stesso tipo, senza mai rivelare un segreto.
     *
     * @param  array<string, mixed>  $configurazione
     */
    public function descrizione(array $configurazione): string;

    /**
     * Recapita il messaggio. **Non solleva eccezioni**: il fallimento di un
     * servizio esterno non deve annullare la notifica in-app già registrata.
     *
     * Il destinatario arriva insieme al messaggio perché per qualche canale
     * *è* l'indirizzo: l'email va all'utente, non a un valore configurato.
     * Chi ha già tutto nella configurazione lo ignora.
     *
     * @param  array<string, mixed>  $configurazione
     */
    public function invia(array $configurazione, Messaggio $messaggio, User $destinatario): Esito;
}

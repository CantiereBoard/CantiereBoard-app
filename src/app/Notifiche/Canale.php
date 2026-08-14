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
    /** Identificatore stabile: finisce nel database, non cambiarlo mai. */
    public function chiave(): string;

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

<?php

namespace App\Services;

use App\Models\Lucido;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Chi sta scrivendo su un foglio di appunti, adesso.
 *
 * Un foglio salvato si riscrive intero a ogni salvataggio (vedi
 * `DisegnoController::aggiornaLucido`): con due persone sopra lo stesso
 * foglio vinceva l'ultima, e i tratti dell'altra sparivano senza che nessuno
 * se ne accorgesse. Ora chi comincia a scrivere **prende** il foglio, e
 * finché lo tiene gli altri non lo salvano, non lo uniscono e non lo
 * eliminano: possono guardarlo, e scrivere su un foglio loro.
 *
 * **Una presa e non un lucchetto.** Scade da sola dopo `DURATA` secondi, e
 * chi scrive la rinnova mentre ha la penna su quel foglio. Una scheda chiusa
 * di colpo, un telefono che perde la rete o si spegne, non tengono il foglio
 * bloccato più di un minuto: nessuno deve dover chiedere a un amministratore
 * di «liberarlo».
 *
 * Sta nella cache e non in una colonna: è un fatto di adesso, che fra un
 * minuto non vale più. Una colonna avrebbe chiesto una migrazione, e un
 * posto in più da pulire spostando un utente o eliminando uno studio, per
 * un'informazione che si butta da sola. Se la cache si svuota (un
 * `optimize:clear`), le prese se ne vanno e si riprendono al tratto dopo.
 */
class PresaFoglio
{
    /** Quanto dura una presa senza rinnovo, in secondi. Il browser la rinnova ogni 20. */
    public const DURATA = 60;

    /**
     * Chi tiene il foglio, se non è `$tranne`.
     *
     * @return array{id: int, nome: string}|null
     */
    public function chi(Lucido $lucido, ?User $tranne = null): ?array
    {
        $presa = Cache::get($this->chiave($lucido));

        if (! is_array($presa) || ($tranne && $presa['id'] === $tranne->id)) {
            return null;
        }

        return $presa;
    }

    /**
     * Prende il foglio per `$utente`, o rinnova la sua presa.
     *
     * Il controllo e la scrittura stanno dentro un lucchetto breve: due
     * persone che toccano il foglio nello stesso istante non devono
     * prenderlo tutte e due.
     *
     * @return array{id: int, nome: string}|null null se è suo; altrimenti chi lo tiene
     */
    public function prendi(Lucido $lucido, User $utente): ?array
    {
        return Cache::lock($this->chiave($lucido).':lucchetto', 5)->block(3, function () use ($lucido, $utente) {
            $altro = $this->chi($lucido, $utente);

            if ($altro) {
                return $altro;
            }

            Cache::put($this->chiave($lucido), ['id' => $utente->id, 'nome' => $utente->name], self::DURATA);

            return null;
        });
    }

    /** Lascia il foglio, se è di `$utente`: quello di un altro non si tocca. */
    public function lascia(Lucido $lucido, User $utente): void
    {
        Cache::lock($this->chiave($lucido).':lucchetto', 5)->block(3, function () use ($lucido, $utente) {
            $presa = Cache::get($this->chiave($lucido));

            if (is_array($presa) && $presa['id'] === $utente->id) {
                Cache::forget($this->chiave($lucido));
            }
        });
    }

    /** Il messaggio per chi trova il foglio preso. */
    public static function messaggio(Lucido $lucido, array $chi): string
    {
        return "Su «{$lucido->nome}» sta scrivendo {$chi['nome']}: puoi scrivere su un foglio nuovo.";
    }

    private function chiave(Lucido $lucido): string
    {
        return "presa-lucido:{$lucido->id}";
    }
}

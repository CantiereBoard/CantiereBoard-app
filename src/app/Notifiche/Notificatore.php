<?php

namespace App\Notifiche;

use App\Models\CanaleNotifica;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Recapita un messaggio su tutti i canali attivi di un utente.
 *
 * ## Perché non usa le notifiche di Laravel
 *
 * Il sistema di notifiche del framework ragiona per canali *dichiarati dal
 * codice* (`via()` restituisce mail, database, slack…). Qui i canali sono un
 * dato dell'utente, che può averne due dello stesso tipo con configurazioni
 * diverse. Sarebbe una forzatura in cambio di niente: quello che serve è
 * questo ciclo.
 *
 * ## Nessun errore risale
 *
 * Un canale che fallisce viene annotato nel log e basta. La notifica in-app è
 * già salvata quando si arriva qui (vedi PromemoriaInvia), e un bot Telegram
 * bloccato non deve impedire a ntfy di ricevere lo stesso messaggio, né far
 * fallire il comando che spedisce i promemoria di tutti gli altri.
 */
class Notificatore
{
    public function __construct(private readonly Registro $registro) {}

    /**
     * @return int quanti canali hanno accettato il messaggio
     */
    public function inviaA(User $utente, Messaggio $messaggio): int
    {
        $riusciti = 0;

        foreach ($utente->canaliNotifica()->attivi()->get() as $canale) {
            if ($this->inviaSu($canale, $messaggio)->riuscito) {
                $riusciti++;
            }
        }

        return $riusciti;
    }

    public function inviaSu(CanaleNotifica $canale, Messaggio $messaggio): Esito
    {
        $implementazione = $this->registro->per($canale->tipo);

        if ($implementazione === null) {
            // Succede solo se un tipo viene tolto da config/notifiche.php
            // lasciando indietro le righe che lo usavano.
            Log::warning("[notifiche] canale {$canale->id} di tipo sconosciuto '{$canale->tipo}'");

            return Esito::errore("Il canale di tipo '{$canale->tipo}' non è più disponibile.");
        }

        return $implementazione->invia($canale->configurazione ?? [], $messaggio);
    }
}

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
 *
 * ## Un mezzo, un messaggio
 *
 * `$tipiEsclusi` serve a un caso solo ma reale: un promemoria con `via_email`
 * ha già spedito la sua email, più ricca e specifica di quella del canale. Chi
 * ha anche il canale email attivo ne riceverebbe due per lo stesso avviso, e
 * la seconda direbbe meno della prima.
 */
class Notificatore
{
    public function __construct(private readonly Registro $registro) {}

    /**
     * @param  array<int, string>  $tipiEsclusi  Canali da saltare in questo giro,
     *                                           perché quel mezzo è già stato usato
     *                                           per lo stesso avviso.
     * @return int quanti canali hanno accettato il messaggio
     */
    public function inviaA(User $utente, Messaggio $messaggio, array $tipiEsclusi = []): int
    {
        $riusciti = 0;

        $canali = $utente->canaliNotifica()->attivi()
            ->when($tipiEsclusi !== [], fn ($q) => $q->whereNotIn('tipo', $tipiEsclusi))
            ->get();

        foreach ($canali as $canale) {
            // Il canale appartiene a questo utente: dirglielo evita che ogni
            // riga rifaccia la stessa query per risalire al proprietario.
            $canale->setRelation('user', $utente);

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

        $esito = $implementazione->invia($canale->configurazione ?? [], $messaggio, $canale->user);

        // Un fallimento definitivo — un'iscrizione push revocata — non
        // migliora aspettando: il canale si sospende da solo, così smette di
        // fallire a ogni promemoria e l'utente vede *perché* nelle
        // impostazioni, invece di non ricevere niente senza spiegazione.
        if (! $esito->riuscito && $esito->definitivo && $canale->attivo) {
            $canale->attivo = false;
            $canale->save();

            Log::info("[notifiche] canale {$canale->id} ({$canale->tipo}) sospeso: {$esito->errore}");
        }

        return $esito;
    }
}

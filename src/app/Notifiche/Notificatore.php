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
 * `$tipiEsclusi` serve a un caso solo ma reale: un promemoria ha già spedito
 * la sua email — quella dedicata, con l'avanzamento e il pulsante — prima di
 * passare di qui. Chi ha il canale email acceso ne riceverebbe due per lo
 * stesso avviso, e la seconda direbbe meno della prima.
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

        // `whereNotIn` anche sugli impliciti: se in passato qualcuno ha salvato
        // una riga di quel tipo, il ciclo qui sotto e quello degli impliciti
        // manderebbero lo stesso messaggio due volte.
        $daSaltare = array_merge($tipiEsclusi, array_keys($this->registro->impliciti()));

        $canali = $utente->canaliNotifica()->attivi()
            ->whereNotIn('tipo', $daSaltare)
            ->get();

        foreach ($canali as $canale) {
            // Il canale appartiene a questo utente: dirglielo evita che ogni
            // riga rifaccia la stessa query per risalire al proprietario.
            $canale->setRelation('user', $utente);

            if ($this->inviaSu($canale, $messaggio)->riuscito) {
                $riusciti++;
            }
        }

        // I canali sempre presenti non hanno una riga da leggere: ci sono e
        // basta. L'email è l'unico recapito che il sistema sa di avere per
        // certo, ed è il motivo per cui questo ciclo non guarda nessuna
        // preferenza — solo l'esclusione di chi ha già ricevuto per quella via.
        foreach ($this->registro->impliciti() as $chiave => $canale) {
            if (in_array($chiave, $tipiEsclusi, true)) {
                continue;
            }

            // Acceso di suo, ma spegnibile: chi lo ha spento dalle impostazioni
            // non lo riceve. È l'unica preferenza che questo ciclo guarda, e la
            // guarda perché è una scelta esplicita del destinatario — non una
            // dimenticanza di configurazione.
            if (! $utente->vuoleCanale($chiave)) {
                continue;
            }

            if ($canale->invia([], $messaggio, $utente)->riuscito) {
                $riusciti++;
            }
        }

        return $riusciti;
    }

    /**
     * Prova di un canale sempre presente, che non ha una riga da passare.
     */
    public function inviaSuTipo(string $tipo, User $utente, Messaggio $messaggio): Esito
    {
        $canale = $this->registro->per($tipo);

        if ($canale === null) {
            return Esito::errore("Il canale di tipo '{$tipo}' non esiste.");
        }

        return $canale->invia([], $messaggio, $utente);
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

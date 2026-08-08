<?php

namespace App\Console\Commands;

use App\Mail\PromemoriaLavorazione;
use App\Models\Promemoria;
use App\Models\PromemoriaConsegna;
use App\Models\User;
use App\Services\Ntfy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Spedisce i promemoria scaduti.
 *
 * Gira ogni minuto dallo scheduler (vedi routes/console.php). A ogni giro
 * prende i promemoria il cui momento è arrivato, scrive una consegna in-app per
 * ciascun destinatario, marca il promemoria come inviato e solo dopo tenta i
 * canali esterni.
 *
 * L'ordine conta: la consegna in-app viene committata **prima** di email e
 * ntfy, così il fallimento di un canale esterno non può annullare una notifica
 * che l'utente vedrebbe comunque nella campanella.
 */
class PromemoriaInvia extends Command
{
    protected $signature = 'promemoria:invia
                            {--limite=100 : Quanti promemoria elaborare al massimo in un giro}';

    protected $description = 'Spedisce i promemoria delle lavorazioni scaduti';

    public function __construct(private readonly Ntfy $ntfy)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $scaduti = Promemoria::daInviare()
            ->orderBy('notifica_il')
            ->limit((int) $this->option('limite'))
            ->pluck('id');

        if ($scaduti->isEmpty()) {
            return self::SUCCESS;
        }

        $spediti = 0;

        foreach ($scaduti as $id) {
            try {
                $spediti += $this->spedisci($id) ? 1 : 0;
            } catch (Throwable $e) {
                // Un promemoria che esplode non deve bloccare gli altri.
                Log::error("[promemoria] invio di {$id} non riuscito: {$e->getMessage()}");
                $this->error("Promemoria {$id}: {$e->getMessage()}");
            }
        }

        $this->info("Promemoria spediti: {$spediti} su {$scaduti->count()}.");

        return self::SUCCESS;
    }

    /** @return bool true se il promemoria è stato preso in carico da questo giro */
    private function spedisci(int $id): bool
    {
        /** @var array{promemoria: Promemoria, destinatari: \Illuminate\Support\Collection}|null $esito */
        $esito = DB::transaction(function () use ($id) {
            // Il blocco di riga più il ricontrollo su inviato_il impediscono il
            // doppio invio se due giri si sovrappongono. Niente SKIP LOCKED:
            // un secondo processo attende un istante e poi trova il promemoria
            // già spedito, che è il comportamento voluto.
            $promemoria = Promemoria::whereKey($id)
                ->whereNull('inviato_il')
                ->lockForUpdate()
                ->with(['lavorazione.gantt.cantiere', 'autore'])
                ->first();

            if ($promemoria === null) {
                return null;
            }

            $destinatari = $promemoria->risolviDestinatari();

            foreach ($destinatari as $utente) {
                PromemoriaConsegna::firstOrCreate([
                    'promemoria_id' => $promemoria->id,
                    'user_id' => $utente->id,
                ]);
            }

            $promemoria->inviato_il = now();
            $promemoria->save();

            return ['promemoria' => $promemoria, 'destinatari' => $destinatari];
        });

        if ($esito === null) {
            return false;
        }

        // Da qui in poi siamo fuori dalla transazione: la notifica in-app è
        // salvata e non può più essere annullata da un errore di rete.
        $this->inoltra($esito['promemoria'], $esito['destinatari']);

        return true;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $destinatari
     */
    private function inoltra(Promemoria $promemoria, $destinatari): void
    {
        if ($promemoria->via_email) {
            foreach ($destinatari as $utente) {
                try {
                    Mail::to($utente->email)->send(new PromemoriaLavorazione($promemoria));
                } catch (Throwable $e) {
                    Log::error("[promemoria] email a {$utente->email} non riuscita: {$e->getMessage()}");
                }
            }
        }

        // ntfy rilancia **ogni** notifica in-app per chi ha configurato un
        // canale, indipendentemente dalla scelta sull'email: sono due cose
        // diverse, una è un archivio e l'altra è un avviso immediato.
        foreach ($destinatari as $utente) {
            if (! Ntfy::urlValido($utente->ntfy_url)) {
                continue;
            }

            $this->ntfy->invia(
                url: $utente->ntfy_url,
                titolo: $promemoria->lavorazione?->nome ?? 'Promemoria',
                messaggio: $this->testo($promemoria),
                link: $this->link($promemoria),
                username: $utente->ntfy_username,
                password: $utente->ntfy_password,
            );
        }
    }

    /** Corpo del messaggio ntfy: testo semplice, poche righe. */
    private function testo(Promemoria $promemoria): string
    {
        $lavorazione = $promemoria->lavorazione;
        $gantt = $lavorazione?->gantt;
        $cantiere = $gantt?->cantiere;

        $righe = array_filter([
            $cantiere === null ? null : "Cantiere: {$cantiere->nome}",
            $gantt === null ? null : "Diagramma: {$gantt->nome}",
            $lavorazione?->haDate()
                ? 'Date: '.$lavorazione->data_inizio->format('d/m/Y').' → '.$lavorazione->data_fine->format('d/m/Y')
                : 'Date: non ancora definite',
            $promemoria->nota,
        ]);

        return implode("\n", $righe);
    }

    private function link(Promemoria $promemoria): ?string
    {
        $cantiere = $promemoria->lavorazione?->gantt?->cantiere;
        $base = rtrim((string) config('app.url'), '/');

        return ($cantiere === null || $base === '') ? null : "{$base}/cantieri/{$cantiere->id}";
    }
}

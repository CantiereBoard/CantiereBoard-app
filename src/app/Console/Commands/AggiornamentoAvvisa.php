<?php

namespace App\Console\Commands;

use App\Models\CorsoAggiornamento;
use App\Models\User;
use App\Notifiche\Messaggio;
use App\Notifiche\Notificatore;
use App\Services\CreditiAggiornamento;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avvisa i coordinatori i cui crediti stanno per scendere sotto quota.
 *
 * Gira una volta al giorno. Per ognuno guarda la prossima data in cui il
 * saldo scende sotto i quaranta — o quella in cui ci è sceso, se è già sotto —
 * e manda un avviso a sei mesi, a tre, a uno e il giorno stesso. Ogni soglia
 * parte una volta sola per quella data: la tabella `avvisi_aggiornamento` se
 * lo ricorda. Se nel frattempo un corso nuovo sposta la scopertura più in là,
 * la data cambia e gli avvisi ripartono per quella nuova.
 *
 * Arriva su email e canali personali e non nella campanella: la campanella
 * raccoglie i promemoria delle lavorazioni e porta al cantiere, e questo
 * avviso un cantiere non ce l'ha.
 */
class AggiornamentoAvvisa extends Command
{
    protected $signature = 'aggiornamento:avvisa
                            {--prova : Dice chi avviserebbe, senza mandare niente}';

    protected $description = 'Avvisa i coordinatori dei crediti di aggiornamento in scadenza';

    public function __construct(
        private readonly CreditiAggiornamento $crediti,
        private readonly Notificatore $notificatore,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $idUtenti = CorsoAggiornamento::query()
            ->where('tipo', CorsoAggiornamento::TIPO_ABILITAZIONE)
            ->pluck('user_id');

        $avvisati = 0;

        foreach (User::query()->whereIn('id', $idUtenti)->get() as $utente) {
            try {
                $avvisati += $this->valuta($utente) ? 1 : 0;
            } catch (Throwable $e) {
                Log::error("[aggiornamento] avviso a {$utente->email} non riuscito: {$e->getMessage()}");
                $this->error("{$utente->email}: {$e->getMessage()}");
            }
        }

        $this->info("Coordinatori avvisati: {$avvisati}.");

        return self::SUCCESS;
    }

    private function valuta(User $utente): bool
    {
        // Chi non ha più il modulo non ha più la pagina a cui l'avviso rimanda.
        if (! $utente->haModulo('aggiornamento')) {
            return false;
        }

        $conto = $this->crediti->perUtente($utente);

        if (! $this->crediti->daSegnalare($conto)) {
            return false;
        }

        $scoperto = $conto['in_regola'] ? $conto['prossima']['data'] : $conto['sotto_dal'];
        $giorni = (int) Carbon::today()->diffInDays(Carbon::parse($scoperto), false);

        // La soglia più stretta già raggiunta. Chi registra oggi un corso con
        // la scopertura fra quaranta giorni riceve quella dei novanta, non tre
        // avvisi di fila.
        $soglia = collect(CreditiAggiornamento::SOGLIE_AVVISO)
            ->filter(fn (int $s) => $giorni <= $s)
            ->min();

        if ($soglia === null) {
            return false;
        }

        $messaggio = $this->messaggio($conto);

        if ($this->option('prova')) {
            $this->line("{$utente->email} — soglia {$soglia} — {$messaggio->testo}");

            return true;
        }

        // Prima si scrive, poi si manda: se due giri si sovrappongono, il
        // secondo trova la riga e si ferma.
        try {
            DB::table('avvisi_aggiornamento')->insert([
                'user_id' => $utente->id,
                'scoperto_il' => $scoperto,
                'giorni_prima' => $soglia,
                'inviato_il' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $this->notificatore->inviaA($utente, $messaggio);

        return true;
    }

    private function messaggio(array $conto): Messaggio
    {
        $d = fn (string $data) => Carbon::parse($data)->format('d/m/Y');
        $n = fn (float $x) => rtrim(rtrim(number_format($x, 1, ',', ''), '0'), ',');
        $quota = $conto['quota'];

        if (! $conto['in_regola']) {
            $testo = "Dal {$d($conto['sotto_dal'])} hai {$n($conto['saldo'])} crediti validi su {$quota}: "
                ."ne mancano {$n($conto['mancano'])} per tornare in regola come CSP/CSE.";
        } else {
            $p = $conto['prossima'];
            $corsi = implode(', ', array_column($p['corsi'], 'titolo'));
            $testo = "Il {$d($p['data'])} scadono i crediti di: {$corsi}. "
                ."Scenderai a {$n($p['saldo_dopo'])} crediti su {$quota}: "
                ."te ne servono {$n($p['mancano'])} entro il {$d($p['ultimo_giorno'])}.";
        }

        $base = rtrim((string) config('app.url'), '/');

        return new Messaggio(
            titolo: 'Crediti di aggiornamento CSP/CSE',
            testo: $testo,
            link: $base === '' ? null : "{$base}/aggiornamento",
        );
    }
}

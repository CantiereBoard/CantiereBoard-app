<?php

namespace App\Services;

use App\Models\CorsoAggiornamento;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Il conto dei crediti di aggiornamento di un coordinatore.
 *
 * ## La regola
 *
 * Il CSP e il CSE devono avere **in ogni momento** almeno quaranta crediti
 * conseguiti negli ultimi cinque anni. Non è un quinquennio fisso che si
 * chiude e si riapre: è una finestra che scorre, e ogni corso esce dal conto
 * cinque anni dopo la sua data. Chi fa un corso solo da quaranta ore ha una
 * scadenza ogni cinque anni; chi ne fa dieci da quattro ne ha una ogni volta
 * che il più vecchio esce dalla finestra, e ognuna di quelle può farlo
 * scendere sotto quota. È per questo che serve un conto e non una data.
 *
 * L'abilitazione è il primo corso della serie e vale l'intera quota: nei
 * cinque anni dopo l'attestato da 120 ore non si deve niente. Dal giorno in
 * cui esce dal conto contano solo gli aggiornamenti.
 *
 * ## Come si fa il conto
 *
 * Ogni corso è un gradino in su il giorno della sua data e uno in giù il
 * giorno dopo l'ultimo in cui vale. Messi in fila, i gradini danno il saldo
 * giorno per giorno come una scala: fra un gradino e l'altro non cambia
 * niente, e basta guardare quei punti. Nel futuro i gradini sono solo in giù
 * — i corsi che verranno non si conoscono — e il primo che porta sotto quota
 * è la prossima scadenza vera. Le altre, più avanti, dicono quanti crediti
 * serviranno in tutto per arrivarci coperti: un corso fatto oggi vale cinque
 * anni, e copre ognuna di quelle date.
 *
 * Sta in un servizio perché lo usano tre posti — la pagina, la dashboard e il
 * comando che manda gli avvisi — e devono dire la stessa cosa.
 */
class CreditiAggiornamento
{
    /** Da quando la dashboard comincia a segnalare una scadenza: sei mesi. */
    public const GIORNI_PREAVVISO = 180;

    /**
     * Le soglie degli avvisi, in giorni prima della scopertura. Quaranta ore di
     * corsi non si trovano in una settimana: il primo avviso arriva con sei
     * mesi di margine, l'ultimo il giorno stesso.
     */
    public const SOGLIE_AVVISO = [180, 90, 30, 0];

    public function perUtente(User $utente, ?Carbon $oggi = null): array
    {
        $corsi = CorsoAggiornamento::query()
            ->where('user_id', $utente->id)
            ->orderBy('data')
            ->orderBy('id')
            ->get();

        return $this->calcola($corsi, $oggi);
    }

    /**
     * @param  Collection<int, CorsoAggiornamento>  $corsi
     */
    public function calcola(Collection $corsi, ?Carbon $oggi = null): array
    {
        $oggi = ($oggi ?? Carbon::today())->copy()->startOfDay();
        $quota = CorsoAggiornamento::QUOTA;

        $abilitazione = $corsi->first(fn (CorsoAggiornamento $c) => $c->isAbilitazione());

        if ($abilitazione === null) {
            return ['abilitazione' => false, 'quota' => $quota];
        }

        // I gradini: data => variazione del saldo, e chi la provoca.
        $gradini = [];

        foreach ($corsi as $corso) {
            $entra = $corso->data->toDateString();
            $esce = $corso->validoFino()->addDay()->toDateString();

            $gradini[$entra]['delta'] = ($gradini[$entra]['delta'] ?? 0) + $corso->crediti;
            $gradini[$esce]['delta'] = ($gradini[$esce]['delta'] ?? 0) - $corso->crediti;
            $gradini[$esce]['escono'][] = $corso;
        }

        ksort($gradini);

        $inizio = $corsi->min(fn (CorsoAggiornamento $c) => $c->data)->copy();
        // Cinque anni avanti bastano a vedere uscire tutti i corsi di oggi.
        $fine = $oggi->copy()->addYearsNoOverflow(CorsoAggiornamento::ANNI_VALIDITA)->addDay();

        // I tratti a saldo costante, dal primo corso a cinque anni da oggi.
        $tratti = [];
        $saldo = 0.0;
        $date = array_keys($gradini);

        foreach ($date as $i => $data) {
            $saldo = round($saldo + $gradini[$data]['delta'], 1);
            $al = isset($date[$i + 1])
                ? Carbon::parse($date[$i + 1])->subDay()
                : $fine->copy();

            $tratti[] = [
                'dal' => $data,
                'al' => $al->toDateString(),
                'saldo' => max(0.0, $saldo),
                'escono' => array_map(fn (CorsoAggiornamento $c) => $this->voce($c), $gradini[$data]['escono'] ?? []),
            ];
        }

        $oggiStr = $oggi->toDateString();
        $indiceOggi = 0;

        foreach ($tratti as $i => $t) {
            if ($t['dal'] <= $oggiStr) {
                $indiceOggi = $i;
            }
        }

        $saldoOggi = $tratti[$indiceOggi]['saldo'];
        $inRegola = $saldoOggi >= $quota;

        // Sotto quota da quando: si torna indietro finché si resta sotto.
        $sottoDal = null;

        if (! $inRegola) {
            $j = $indiceOggi;
            while ($j > 0 && $tratti[$j - 1]['saldo'] < $quota) {
                $j--;
            }
            $sottoDal = $tratti[$j]['dal'];
        }

        // Le scadenze future: ogni gradino in giù dopo oggi.
        $scadenze = [];

        foreach ($tratti as $i => $t) {
            if ($t['dal'] <= $oggiStr || $t['escono'] === []) {
                continue;
            }

            $scadenze[] = [
                'data' => $t['dal'],
                'ultimo_giorno' => Carbon::parse($t['dal'])->subDay()->toDateString(),
                'giorni' => (int) $oggi->diffInDays(Carbon::parse($t['dal'])),
                'corsi' => $t['escono'],
                'crediti' => round(array_sum(array_column($t['escono'], 'crediti')), 1),
                'saldo_dopo' => $t['saldo'],
                'mancano' => round(max(0, $quota - $t['saldo']), 1),
            ];
        }

        $prossima = $inRegola
            ? collect($scadenze)->first(fn (array $s) => $s['mancano'] > 0)
            : null;

        return [
            'abilitazione' => true,
            'quota' => $quota,
            'oggi' => $oggiStr,
            'saldo' => $saldoOggi,
            'in_regola' => $inRegola,
            'sotto_dal' => $sottoDal,
            'mancano' => $inRegola ? 0 : round($quota - $saldoOggi, 1),
            'prossima' => $prossima,
            'scadenze' => $scadenze,
            'inizio' => $inizio->toDateString(),
            'fine' => $fine->toDateString(),
            'serie' => array_map(fn (array $t) => [
                'dal' => $t['dal'],
                'al' => $t['al'],
                'saldo' => $t['saldo'],
            ], $tratti),
        ];
    }

    /**
     * Se c'è da dirlo adesso: sotto quota, o una scopertura entro il preavviso.
     * Lo usano la dashboard e il comando degli avvisi.
     */
    public function daSegnalare(array $conto): bool
    {
        if (! ($conto['abilitazione'] ?? false)) {
            return false;
        }

        return ! $conto['in_regola']
            || ($conto['prossima'] !== null && $conto['prossima']['giorni'] <= self::GIORNI_PREAVVISO);
    }

    private function voce(CorsoAggiornamento $corso): array
    {
        return [
            'id' => $corso->id,
            'titolo' => $this->titolo($corso),
            'crediti' => $corso->crediti,
            'data' => $corso->data->toDateString(),
        ];
    }

    public function titolo(CorsoAggiornamento $corso): string
    {
        if ($corso->titolo) {
            return $corso->titolo;
        }

        return $corso->isAbilitazione() ? 'Abilitazione CSP/CSE' : "Corso {$corso->ente}";
    }
}

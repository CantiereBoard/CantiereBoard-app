<?php

namespace App\Services;

use App\Models\Lavorazione;
use Illuminate\Support\Facades\DB;

/**
 * Propagazione degli spostamenti lungo le dipendenze.
 *
 * Politica: **ritardo costante**. Quando la fine di una lavorazione si sposta di
 * N giorni, tutto ciò che dipende da lei (anche indirettamente) slitta degli
 * stessi N giorni conservando la propria durata. Le lavorazioni senza date non
 * vengono toccate: non sono ancora collocate nel tempo.
 *
 * Le sotto-lavorazioni viaggiano con il padre solo se il padre è stato
 * *spostato* (inizio e fine traslati della stessa quantità) e non semplicemente
 * *ridimensionato*: allungare una lavorazione non deve trascinarsi dietro le
 * figlie, spostarla sì.
 *
 * Porting nota: BuntGant faceva tutto in una singola istruzione ricorsiva SQL
 * (`WITH RECURSIVE` su un insieme di archi unito). Qui la visita è in PHP: a
 * parità di risultato è leggibile senza conoscere le CTE, e l'insieme dei nodi
 * già visitati fa lo stesso lavoro che lì faceva l'UNION — ogni lavorazione si
 * sposta una volta sola anche se raggiungibile per più strade, e i cicli non
 * mandano la visita in loop.
 */
class SpostamentoLavorazioni
{
    /**
     * Sposta di `$giorni` tutto ciò che sta a valle di `$origine`.
     *
     * @param  bool  $origineSpostata  true se l'origine è stata traslata
     *                                 (non ridimensionata): in quel caso anche
     *                                 le sue sotto-lavorazioni la seguono.
     * @return int numero di lavorazioni effettivamente spostate
     */
    public function propaga(Lavorazione $origine, int $giorni, bool $origineSpostata): int
    {
        if ($giorni === 0) {
            return 0;
        }

        // L'origine è già stata salvata da chi ci chiama: entra fra i visitati
        // così una dipendenza circolare non la rispedisce indietro.
        $visitati = [$origine->getKey() => true];

        $coda = $this->successoriDi($origine, includiFiglie: $origineSpostata);
        $daSpostare = [];

        while ($coda !== []) {
            $id = array_shift($coda);

            if (isset($visitati[$id])) {
                continue;
            }

            $visitati[$id] = true;
            $daSpostare[] = $id;

            $lavorazione = Lavorazione::find($id);

            if ($lavorazione === null) {
                continue;
            }

            // A valle lo spostamento è sempre una traslazione di entrambe le
            // date, quindi le figlie seguono sempre il padre.
            foreach ($this->successoriDi($lavorazione, includiFiglie: true) as $successore) {
                if (! isset($visitati[$successore])) {
                    $coda[] = $successore;
                }
            }
        }

        if ($daSpostare === []) {
            return 0;
        }

        // Un solo UPDATE invece di N save(): lo spostamento deve essere atomico
        // e su un diagramma denso i nodi coinvolti sono facilmente decine.
        return Lavorazione::whereIn('id', $daSpostare)
            ->whereNotNull('data_inizio')
            ->update([
                'data_inizio' => DB::raw("DATE_ADD(data_inizio, INTERVAL {$giorni} DAY)"),
                'data_fine' => DB::raw("DATE_ADD(data_fine, INTERVAL {$giorni} DAY)"),
                'updated_at' => now(),
            ]);
    }

    /**
     * Differenza in giorni interi fra due date, nel verso "nuova meno vecchia".
     */
    public function differenzaGiorni(?string $vecchia, ?string $nuova): int
    {
        if ($vecchia === null || $nuova === null) {
            return 0;
        }

        $a = strtotime($vecchia);
        $b = strtotime($nuova);

        if ($a === false || $b === false) {
            return 0;
        }

        return (int) round(($b - $a) / 86400);
    }

    /**
     * Nodi immediatamente a valle: chi dipende dalla lavorazione e,
     * facoltativamente, le sue sotto-lavorazioni.
     *
     * @return list<int>
     */
    private function successoriDi(Lavorazione $lavorazione, bool $includiFiglie): array
    {
        $dipendenti = DB::table('lavorazione_dipendenze')
            ->where('dipende_da_id', $lavorazione->getKey())
            ->pluck('lavorazione_id')
            ->all();

        if (! $includiFiglie) {
            return array_map('intval', $dipendenti);
        }

        $figlie = Lavorazione::where('parent_id', $lavorazione->getKey())
            ->pluck('id')
            ->all();

        return array_map('intval', array_merge($dipendenti, $figlie));
    }
}

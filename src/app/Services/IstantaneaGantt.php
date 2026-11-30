<?php

namespace App\Services;

use App\Models\Gantt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Com'è fatto un programma dei lavori in un momento, e come rimetterlo così.
 *
 * È quello che sta sotto al Ctrl+Z del diagramma. Un'operazione sul Gantt non
 * si annulla rifacendola al contrario: spostare una barra fa slittare a
 * cascata le lavorazioni che dipendono da lei, eliminarne una si porta via le
 * sotto-lavorazioni, le dipendenze e il promemoria. L'inverso giusto lo sa
 * solo chi guarda lo stato intero, prima e dopo. Quindi l'interfaccia tiene
 * l'istantanea di prima e quella di dopo ogni modifica, e annullare vuol dire
 * rimettere quella di prima.
 *
 * ## Dentro un'istantanea
 *
 * Le righe delle lavorazioni del diagramma, **tutte le loro colonne** tranne i
 * tempi di scrittura (una colonna aggiunta domani entra da sé, invece di
 * restare fuori dall'annullamento senza che nessuno se ne accorga), le
 * dipendenze fra loro e i promemoria. Più un'impronta, che le riassume.
 *
 * ## L'impronta
 *
 * Serve a non fare danni. Annullare rimette lo stato **di prima di quella
 * modifica**: se nel frattempo un collega ha cambiato il programma, rimetterlo
 * vorrebbe dire cancellare anche il suo lavoro senza che nessuno lo veda.
 * Chi annulla manda quindi l'impronta dello stato che si aspetta di trovare,
 * cioè quella di dopo la sua modifica. Se non è quella di adesso, non si
 * tocca niente e glielo si dice.
 */
class IstantaneaGantt
{
    /** Le colonne che non raccontano il programma, solo quando lo si è scritto. */
    private const ESCLUSE = ['gantt_id', 'created_at', 'updated_at'];

    /** @return array{righe: list<array<string, mixed>>, dipendenze: list<array{0: int, 1: int}>, promemoria: list<array<string, mixed>>, impronta: string} */
    public function scatta(Gantt $gantt): array
    {
        $righe = DB::table('lavorazioni')
            ->where('gantt_id', $gantt->id)
            ->orderBy('id')
            ->get($this->colonne('lavorazioni'))
            ->map(fn ($r) => (array) $r)
            ->all();

        $ids = array_column($righe, 'id');

        $dipendenze = DB::table('lavorazione_dipendenze')
            ->whereIn('lavorazione_id', $ids ?: [0])
            ->orderBy('lavorazione_id')
            ->orderBy('dipende_da_id')
            ->get()
            ->map(fn ($r) => [(int) $r->lavorazione_id, (int) $r->dipende_da_id])
            ->all();

        $promemoria = DB::table('lavorazione_promemoria')
            ->whereIn('lavorazione_id', $ids ?: [0])
            ->orderBy('id')
            ->get($this->colonne('lavorazione_promemoria'))
            ->map(fn ($r) => (array) $r)
            ->all();

        return [
            'righe' => $righe,
            'dipendenze' => $dipendenze,
            'promemoria' => $promemoria,
            'impronta' => $this->impronta($righe, $dipendenze, $promemoria),
        ];
    }

    /**
     * Rimette il programma com'era nell'istantanea data.
     *
     * @param  array<string, mixed>  $istantanea  come l'ha data `scatta()`, tornata dal browser
     * @param  string  $attesa  l'impronta dello stato che chi annulla crede di trovare
     */
    public function ripristina(Gantt $gantt, array $istantanea, string $attesa): void
    {
        $righe = array_values($istantanea['righe'] ?? []);
        $dipendenze = array_values($istantanea['dipendenze'] ?? []);
        $promemoria = array_values($istantanea['promemoria'] ?? []);

        $this->valida($gantt, $righe, $dipendenze, $promemoria);

        DB::transaction(function () use ($gantt, $righe, $dipendenze, $promemoria, $attesa) {
            // Dentro la transazione e con il lucchetto sulle righe: fra il
            // controllo e la scrittura nessun altro deve poter cambiare niente.
            DB::table('lavorazioni')->where('gantt_id', $gantt->id)->lockForUpdate()->get(['id']);

            if ($this->scatta($gantt)['impronta'] !== $attesa) {
                throw new HttpException(409, 'Il programma è stato cambiato da qualcun altro dopo la tua modifica: annullarla adesso cancellerebbe anche il suo lavoro.');
            }

            $ids = array_map(fn ($r) => (int) $r['id'], $righe);
            $adesso = now();

            // 1. Via quello che nell'istantanea non c'era. Le sotto-lavorazioni,
            //    le dipendenze e i promemoria se ne vanno in cascata, e quelli
            //    che devono restare tornano ai passi seguenti.
            DB::table('lavorazioni')->where('gantt_id', $gantt->id)->whereNotIn('id', $ids ?: [0])->delete();

            // 2. Le righe, prima senza padre: un padre può essere fra quelle
            //    ancora da rimettere, e la foreign key non aspetta.
            $esistenti = DB::table('lavorazioni')->whereIn('id', $ids ?: [0])->pluck('id')->map(fn ($id) => (int) $id)->all();

            foreach ($righe as $riga) {
                $valori = ['parent_id' => null] + $riga;
                unset($valori['id']);

                if (in_array((int) $riga['id'], $esistenti, true)) {
                    DB::table('lavorazioni')->where('id', $riga['id'])->update(['parent_id' => null] + $valori + ['updated_at' => $adesso]);
                } else {
                    DB::table('lavorazioni')->insert(['id' => $riga['id'], 'gantt_id' => $gantt->id, 'parent_id' => null] + $valori + [
                        'created_at' => $adesso,
                        'updated_at' => $adesso,
                    ]);
                }
            }

            //    …poi i padri, quando ci sono tutti.
            foreach ($righe as $riga) {
                if (($riga['parent_id'] ?? null) !== null) {
                    DB::table('lavorazioni')->where('id', $riga['id'])->update(['parent_id' => $riga['parent_id']]);
                }
            }

            // 3. Le dipendenze, rifatte per intero.
            DB::table('lavorazione_dipendenze')->whereIn('lavorazione_id', $ids ?: [0])->delete();
            DB::table('lavorazione_dipendenze')->insert(array_map(
                fn ($d) => ['lavorazione_id' => (int) $d[0], 'dipende_da_id' => (int) $d[1]],
                $dipendenze,
            ));

            // 4. I promemoria: uno per lavorazione, quindi via quelli che non
            //    combaciano e dentro quelli dell'istantanea, con il loro id.
            $idPromemoria = array_map(fn ($p) => (int) $p['id'], $promemoria);
            DB::table('lavorazione_promemoria')
                ->whereIn('lavorazione_id', $ids ?: [0])
                ->whereNotIn('id', $idPromemoria ?: [0])
                ->delete();

            foreach ($promemoria as $p) {
                $valori = $p;
                unset($valori['id']);

                if (DB::table('lavorazione_promemoria')->where('id', $p['id'])->exists()) {
                    DB::table('lavorazione_promemoria')->where('id', $p['id'])->update($valori + ['updated_at' => $adesso]);
                } else {
                    DB::table('lavorazione_promemoria')->insert(['id' => $p['id']] + $valori + ['created_at' => $adesso, 'updated_at' => $adesso]);
                }
            }
        });
    }

    /**
     * Quello che arriva dal browser è un'istantanea solo finché lo si
     * controlla: le righe devono essere di questo diagramma (o non esistere
     * più), e quello a cui puntano — padri, dipendenze, forfait — deve stare
     * dentro questo programma o questo cantiere. Senza, un'«istantanea»
     * scritta a mano sposterebbe lavorazioni di altri cantieri.
     *
     * @param  list<array<string, mixed>>  $righe
     * @param  list<mixed>  $dipendenze
     * @param  list<array<string, mixed>>  $promemoria
     */
    private function valida(Gantt $gantt, array $righe, array $dipendenze, array $promemoria): void
    {
        $sbagliata = fn () => throw ValidationException::withMessages([
            'istantanea' => ['Lo stato da ripristinare non è valido: ricarica la pagina.'],
        ]);

        $colonne = $this->colonne('lavorazioni');
        $ids = [];

        foreach ($righe as $riga) {
            if (! is_array($riga) || ! isset($riga['id']) || array_diff(array_keys($riga), $colonne) !== []) {
                $sbagliata();
            }
            $ids[] = (int) $riga['id'];
        }

        // Un id che esiste già, ma in un altro diagramma.
        if (DB::table('lavorazioni')->whereIn('id', $ids ?: [0])->where('gantt_id', '<>', $gantt->id)->exists()) {
            $sbagliata();
        }

        $preventivi = DB::table('preventivi')->where('cantiere_id', $gantt->cantiere_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $daDefinire = DB::table('imprese_da_definire')->where('cantiere_id', $gantt->cantiere_id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($righe as $riga) {
            if (($riga['parent_id'] ?? null) !== null && ! in_array((int) $riga['parent_id'], $ids, true)) {
                $sbagliata();
            }
            if (($riga['preventivo_id'] ?? null) !== null && ! in_array((int) $riga['preventivo_id'], $preventivi, true)) {
                $sbagliata();
            }
            if (($riga['assegnatario_type'] ?? null) !== null && ! in_array($riga['assegnatario_type'], ['impresa', 'artigiano', 'tecnico', 'da_definire'], true)) {
                $sbagliata();
            }
            // Un'impresa da definire è del cantiere: puntare a quella di un
            // altro cantiere ne mostrerebbe il nome qui.
            if (($riga['assegnatario_type'] ?? null) === 'da_definire' && ! in_array((int) ($riga['assegnatario_id'] ?? 0), $daDefinire, true)) {
                $sbagliata();
            }
        }

        foreach ($dipendenze as $d) {
            if (! is_array($d) || count($d) !== 2 || ! in_array((int) $d[0], $ids, true) || ! in_array((int) $d[1], $ids, true)) {
                $sbagliata();
            }
        }

        $colonneP = $this->colonne('lavorazione_promemoria');
        foreach ($promemoria as $p) {
            if (! is_array($p) || ! isset($p['id'], $p['lavorazione_id'])
                || array_diff(array_keys($p), $colonneP) !== []
                || ! in_array((int) $p['lavorazione_id'], $ids, true)) {
                $sbagliata();
            }
        }

        // Un promemoria con questo id che appartiene a una lavorazione d'altri.
        $idP = array_map(fn ($p) => (int) $p['id'], $promemoria);
        if (DB::table('lavorazione_promemoria')->whereIn('id', $idP ?: [0])->whereNotIn('lavorazione_id', $ids ?: [0])->exists()) {
            $sbagliata();
        }
    }

    /** @return list<string> */
    private function colonne(string $tabella): array
    {
        return array_values(array_diff(Schema::getColumnListing($tabella), self::ESCLUSE));
    }

    /**
     * Un riassunto dello stato, uguale per due stati uguali.
     *
     * Tutto a stringa prima di riassumere: lo stesso numero può tornare dal
     * database come intero e dal browser come stringa, e non è una differenza.
     */
    private function impronta(array $righe, array $dipendenze, array $promemoria): string
    {
        $normalizza = fn (array $righe) => array_map(
            fn ($r) => array_map(fn ($v) => $v === null ? null : (string) $v, (array) $r),
            $righe,
        );

        return md5(json_encode([$normalizza($righe), $dipendenze, $normalizza($promemoria)]));
    }
}

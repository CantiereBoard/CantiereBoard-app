<?php

namespace App\Services;

use App\Models\Disegno;
use App\Models\PuntoFoto;
use App\Models\RiferimentoTavola;
use Illuminate\Support\Collection;

/**
 * Le foto di una tavola viste da un'altra, passando dai punti comuni.
 *
 * La foto resta sulla tavola dov'è stata messa: qui se ne calcola il posto
 * sulle altre, ogni volta. Copiarla vorrebbe dire correggerla in due posti
 * quando la si sposta, o quando si corregge un punto comune.
 */
class PuntiComuni
{
    /**
     * I passaggi verso una tavola, dalle altre che hanno un riferimento in
     * comune con lei. Quelle con meno di due punti uguali non ci sono.
     *
     * @return Collection<int, array{da: RiferimentoTavola, a: RiferimentoTavola, passaggio: Trasformazione}>
     */
    public function verso(Disegno $disegno): Collection
    {
        return RiferimentoTavola::where('disegno_id', $disegno->id)
            ->with(['riferimento.tavole.disegno'])
            ->orderBy('id')
            ->get()
            ->flatMap(fn (RiferimentoTavola $qui) => $qui->riferimento->tavole
                ->filter(fn (RiferimentoTavola $t) => $t->disegno_id !== $disegno->id && $t->disegno && ! $t->disegno->temporaneo)
                ->map(fn (RiferimentoTavola $t) => [
                    'da' => $t,
                    'a' => $qui,
                    'passaggio' => Trasformazione::fra($t->punti, $qui->punti),
                ]))
            ->filter(fn (array $p) => $p['passaggio'] !== null)
            ->values();
    }

    /**
     * Dove cade un punto foto secondo uno dei passaggi: il primo che lo
     * contiene, se la tavola di partenza o quella di arrivo portano più piani.
     *
     * @param  Collection<int, array{da: RiferimentoTavola, a: RiferimentoTavola, passaggio: Trasformazione}>  $passaggi
     * @return array{x: float, y: float, direzione: float|null}|null
     */
    public function posto(PuntoFoto $punto, Collection $passaggi): ?array
    {
        if (! self::spostabile($punto)) {
            return null;
        }

        foreach ($passaggi as ['da' => $da, 'a' => $a, 'passaggio' => $passaggio]) {
            if ($da->disegno_id !== $punto->disegno_id || ! $da->contiene($punto->x, $punto->y)) {
                continue;
            }

            $posto = $passaggio->punto($punto->x, $punto->y);

            if ($a->contiene($posto['x'], $posto['y'])) {
                return $posto + ['direzione' => $passaggio->direzione($punto->direzione)];
            }
        }

        return null;
    }

    /**
     * Le foto ancora da posizionare non sono da nessuna parte, e dei punti con
     * `coordinate_locali` non si sa dove stiano nel file.
     */
    public static function spostabile(PuntoFoto $punto): bool
    {
        return ! $punto->da_posizionare && ! $punto->coordinate_locali;
    }

    /**
     * I punti foto delle altre tavole, con il loro posto su questa.
     *
     * @return Collection<int, array{punto: PuntoFoto, posto: array{x: float, y: float, direzione: float|null}}>
     */
    public function riflessi(Disegno $disegno): Collection
    {
        $passaggi = $this->verso($disegno);

        if ($passaggi->isEmpty()) {
            return collect();
        }

        return PuntoFoto::whereIn('disegno_id', $passaggi->pluck('da.disegno_id')->unique())
            ->with(['allegati', 'autore:id,name', 'disegno', 'cantiere'])
            ->orderBy('id')
            ->get()
            ->map(fn (PuntoFoto $p) => ['punto' => $p, 'posto' => $this->posto($p, $passaggi)])
            ->filter(fn (array $r) => $r['posto'] !== null)
            ->values();
    }
}

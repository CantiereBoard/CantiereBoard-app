<?php

namespace App\Http\Controllers;

use App\Models\Disegno;
use App\Models\Riferimento;
use App\Models\RiferimentoTavola;
use App\Services\Trasformazione;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * I punti comuni di una tavola con le altre dello stesso piano.
 * Vedi `docs/fotografie.md`, «Le stesse foto su più tavole».
 */
class PuntiComuniController extends Controller
{
    /** I riferimenti del cantiere, con quello che ne è segnato su questa tavola. */
    public function index(Request $request, Disegno $disegno): JsonResponse
    {
        $this->assicuraTavola($request, $disegno);

        return response()->json($this->elenco($disegno));
    }

    /**
     * Segna i punti di un riferimento su questa tavola. Si manda il foglio
     * intero di quel riferimento, come per gli appunti; senza
     * `riferimento_id` ne nasce uno nuovo.
     */
    public function salva(Request $request, Disegno $disegno): JsonResponse
    {
        $this->assicuraScrivibile($request, $disegno);

        $coordinata = ['required', 'numeric', 'between:-1e12,1e12'];
        $dati = $request->validate([
            'riferimento_id' => ['nullable', 'integer', Rule::exists('riferimenti', 'id')->where('cantiere_id', $disegno->cantiere_id)],
            'nome' => ['required', 'string', 'max:120', Rule::unique('riferimenti', 'nome')
                ->where('cantiere_id', $disegno->cantiere_id)
                ->ignore($request->integer('riferimento_id') ?: null)],
            'note' => ['nullable', 'array:'.implode(',', Riferimento::ETICHETTE)],
            'note.*' => ['nullable', 'string', 'max:160'],
            'punti' => ['required', 'array:'.implode(',', Riferimento::ETICHETTE), 'min:1'],
            'punti.*.x' => $coordinata,
            'punti.*.y' => $coordinata,
            'riquadro' => ['nullable', 'array'],
            'riquadro.min_x' => ['required_with:riquadro', 'numeric', 'between:-1e12,1e12'],
            'riquadro.min_y' => ['required_with:riquadro', 'numeric', 'between:-1e12,1e12'],
            'riquadro.max_x' => ['required_with:riquadro', 'numeric', 'between:-1e12,1e12', 'gt:riquadro.min_x'],
            'riquadro.max_y' => ['required_with:riquadro', 'numeric', 'between:-1e12,1e12', 'gt:riquadro.min_y'],
        ], ['nome.unique' => 'C\'è già un riferimento con questo nome: sceglilo dall\'elenco.']);

        $numeri = fn (array $p) => array_map(fn ($n) => (float) $n, $p);
        $punti = array_map(fn (array $p) => $numeri(['x' => $p['x'], 'y' => $p['y']]), $dati['punti']);

        // Due nomi sullo stesso spigolo: è quasi sempre un tocco di troppo, e
        // la trasformazione che ne esce è sbagliata senza dirlo.
        if (count(array_unique(array_map(fn ($p) => json_encode($p), $punti))) < count($punti)) {
            throw ValidationException::withMessages(['punti' => 'Due punti cadono nello stesso posto.']);
        }

        ksort($punti);

        $riferimento = DB::transaction(function () use ($disegno, $dati, $punti, $numeri) {
            $riferimento = Riferimento::where('cantiere_id', $disegno->cantiere_id)->find($dati['riferimento_id'] ?? null)
                ?? new Riferimento(['cantiere_id' => $disegno->cantiere_id]);

            $riferimento->fill(['nome' => $dati['nome'], 'note' => array_filter($dati['note'] ?? []) ?: null])->save();

            RiferimentoTavola::updateOrCreate(
                ['riferimento_id' => $riferimento->id, 'disegno_id' => $disegno->id],
                [
                    'punti' => $punti,
                    'riquadro' => ($dati['riquadro'] ?? null)
                        ? $numeri(array_intersect_key($dati['riquadro'], array_flip(['min_x', 'min_y', 'max_x', 'max_y'])))
                        : null,
                    'versione' => $disegno->versione ?? 1,
                ],
            );

            return $riferimento;
        });

        return response()->json($this->elenco($disegno) + ['salvato' => $riferimento->id]);
    }

    /** Toglie i punti da questa tavola; senza più tavole se ne va il riferimento. */
    public function elimina(Request $request, Disegno $disegno, Riferimento $riferimento): JsonResponse
    {
        $this->assicuraScrivibile($request, $disegno);
        abort_unless((int) $riferimento->cantiere_id === (int) $disegno->cantiere_id, 404);

        DB::transaction(function () use ($disegno, $riferimento) {
            $riferimento->tavole()->where('disegno_id', $disegno->id)->delete();

            if (! $riferimento->tavole()->exists()) {
                $riferimento->delete();
            }
        });

        return response()->json($this->elenco($disegno));
    }

    /** @return array{riferimenti: list<array<string, mixed>>} */
    private function elenco(Disegno $disegno): array
    {
        $riferimenti = Riferimento::where('cantiere_id', $disegno->cantiere_id)
            ->with('tavole.disegno')
            ->orderBy('nome')
            ->get();

        return ['riferimenti' => $riferimenti->map(function (Riferimento $r) use ($disegno) {
            $qui = $r->tavole->firstWhere('disegno_id', $disegno->id);

            return [
                'id' => $r->id,
                'nome' => $r->nome,
                'note' => (object) ($r->note ?? []),
                'punti' => $qui ? (object) $qui->punti : null,
                'riquadro' => $qui?->riquadro,
                // Una revisione arrivata dopo: i punti potrebbero non essere più lì.
                'da_ricontrollare' => $qui !== null && $qui->versione !== (int) $disegno->versione,
                'altre' => $r->tavole
                    ->filter(fn (RiferimentoTavola $t) => $t->disegno_id !== $disegno->id && $t->disegno && ! $t->disegno->temporaneo)
                    ->map(fn (RiferimentoTavola $t) => [
                        'disegno_id' => $t->disegno_id,
                        'nome' => $t->disegno->nome,
                        'formato' => $t->disegno->formato,
                        'punti' => array_keys($t->punti),
                        'da_ricontrollare' => $t->versione !== (int) $t->disegno->versione,
                    ] + $this->confronto($disegno, $qui, $t))
                    ->values()
                    ->all(),
            ];
        })->all()];
    }

    /**
     * Quanto tornano i punti fra questa tavola e un'altra.
     *
     * Lo scarto si dà nelle unità di quella delle due che ne ha di vere: in
     * punti tipografici di un PDF non direbbe niente a nessuno.
     *
     * @return array<string, mixed>
     */
    private function confronto(Disegno $disegno, ?RiferimentoTavola $qui, RiferimentoTavola $la): array
    {
        $versoQui = ! $disegno->ePdf() && $disegno->unita;
        $passaggio = $qui
            ? ($versoQui ? Trasformazione::fra($la->punti, $qui->punti) : Trasformazione::fra($qui->punti, $la->punti))
            : null;
        $unita = $versoQui ? $disegno->unita : ($la->disegno->ePdf() ? null : $la->disegno->unita);

        return [
            'allineata' => $passaggio !== null,
            'scarto' => $unita ? $passaggio?->scarto : null,
            'unita' => $unita,
            'scarto_relativo' => $passaggio?->scartoRelativo,
        ];
    }

    private function assicuraTavola(Request $request, Disegno $disegno): void
    {
        abort_unless($disegno->isVisibleTo($request->user()), 403, 'Disegno non accessibile.');
        abort_unless($disegno->cantiere->usaModulo('fotografie'), 403, 'Le fotografie non sono in uso su questo cantiere.');
    }

    private function assicuraScrivibile(Request $request, Disegno $disegno): void
    {
        $this->assicuraTavola($request, $disegno);
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Non puoi scrivere su questo cantiere.');
        abort_if($disegno->temporaneo, 422, 'Salva la tavola prima di segnarci i punti comuni.');
    }
}

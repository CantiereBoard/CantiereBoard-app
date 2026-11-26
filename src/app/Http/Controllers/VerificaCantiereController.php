<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\EsitoVerifica;
use App\Models\VerificaCantiere;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * L'elenco delle verifiche ricorrenti della sicurezza di un cantiere (modulo
 * sicurezza): cosa controllare a ogni sopralluogo.
 *
 * Qui si scrive solo **cosa** verificare. L'esito si dà nel verbale di
 * sopralluogo e da nessun'altra parte: vedi la migrazione
 * create_verifiche_ricorrenti. L'elenco però mostra l'ultimo esito di ciascuna
 * dai verbali inviati, perché chi apre la linguetta vuole sapere com'era andata
 * l'ultima volta senza aprire i verbali uno per uno.
 *
 * Leggere: chi vede il cantiere. Scrivere: la capacità `sicurezza`, la stessa
 * dei verbali di sopralluogo.
 */
class VerificaCantiereController extends Controller
{
    /**
     * Le proposte per chi parte da un elenco vuoto: le verifiche che un CSE fa
     * quasi dappertutto. Si aggiungono con un tocco e si correggono dopo.
     */
    public const PROPOSTE = [
        'Funzionamento del differenziale del quadro elettrico di cantiere',
        'Integrità di parapetti e protezioni dei ponteggi',
        'Presenza ed efficienza degli estintori',
        'Recinzione e cartellonistica di cantiere',
        'Presenza della cassetta di primo soccorso',
    ];

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraAccesso($cantiere, $request);

        $verifiche = $cantiere->verificheRicorrenti()->get();
        $ultimi = $this->ultimiEsiti($verifiche->pluck('id')->all());

        return response()->json([
            'verifiche' => $verifiche->map(fn (VerificaCantiere $v) => $this->riga($v, $ultimi[$v->id] ?? null)),
            'proposte' => self::PROPOSTE,
        ]);
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraAccesso($cantiere, $request);
        $this->assicuraScrittura($cantiere, $request);

        $data = $request->validate(['descrizione' => ['required', 'string', 'max:500']]);

        $verifica = $cantiere->verificheRicorrenti()->create([
            'descrizione' => trim($data['descrizione']),
            'ordine' => (int) $cantiere->verificheRicorrenti()->max('ordine') + 1,
            'created_by' => $request->user()->id,
        ]);

        return response()->json($this->riga($verifica, null), 201);
    }

    public function update(Request $request, VerificaCantiere $verifica): JsonResponse
    {
        $this->assicuraAccesso($verifica->cantiere, $request);
        $this->assicuraScrittura($verifica->cantiere, $request);

        $data = $request->validate(['descrizione' => ['required', 'string', 'max:500']]);
        $verifica->update(['descrizione' => trim($data['descrizione'])]);

        return response()->json($this->riga($verifica, $this->ultimiEsiti([$verifica->id])[$verifica->id] ?? null));
    }

    /**
     * Toglie la verifica dall'elenco. I verbali che l'hanno registrata la
     * conservano: l'esito tiene la sua copia del testo.
     */
    public function destroy(Request $request, VerificaCantiere $verifica): JsonResponse
    {
        $this->assicuraAccesso($verifica->cantiere, $request);
        $this->assicuraScrittura($verifica->cantiere, $request);

        $verifica->delete();

        return response()->json(null, 204);
    }

    /** Il nuovo ordine: l'elenco completo degli id, dal primo. */
    public function ordina(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->assicuraAccesso($cantiere, $request);
        $this->assicuraScrittura($cantiere, $request);

        $ids = $request->validate(['ordine' => ['required', 'array'], 'ordine.*' => ['integer']])['ordine'];

        DB::transaction(function () use ($cantiere, $ids) {
            foreach (array_values($ids) as $posizione => $id) {
                $cantiere->verificheRicorrenti()->whereKey($id)->update(['ordine' => $posizione + 1]);
            }
        });

        return $this->index($request, $cantiere);
    }

    private function riga(VerificaCantiere $v, ?array $ultimo): array
    {
        return [
            'id' => $v->id,
            'descrizione' => $v->descrizione,
            'ordine' => $v->ordine,
            'ultimo_esito' => $ultimo,
        ];
    }

    /**
     * L'ultimo esito dato a ciascuna verifica in un verbale **inviato**: una
     * bozza non è ancora un fatto. Solo esiti positivi o negativi; un commento
     * senza esito non dice com'è andata.
     *
     * @param  list<int>  $ids
     * @return array<int, array{esito: string, data: ?string, verbale_id: int}>
     */
    private function ultimiEsiti(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $righe = EsitoVerifica::query()
            ->join('verbali', 'verbali.id', '=', 'esiti_verifiche_verbale.verbale_id')
            ->whereIn('esiti_verifiche_verbale.verifica_id', $ids)
            ->whereNotNull('esiti_verifiche_verbale.esito')
            ->where('verbali.stato', 'inviato')
            ->orderByDesc('verbali.data_verbale')
            ->orderByDesc('verbali.id')
            ->get(['esiti_verifiche_verbale.verifica_id', 'esiti_verifiche_verbale.esito', 'verbali.data_verbale', 'verbali.id as verbale_id']);

        $ultimi = [];
        foreach ($righe as $r) {
            $ultimi[$r->verifica_id] ??= [
                'esito' => $r->esito,
                'data' => substr((string) $r->data_verbale, 0, 10) ?: null,
                'verbale_id' => (int) $r->verbale_id,
            ];
        }

        return $ultimi;
    }

    private function assicuraAccesso(?Cantiere $cantiere, Request $request): void
    {
        // Null quando la verifica è di un altro studio: il cantiere porta lo
        // scope sul tenant, la verifica no. Un 404 come per un id che non c'è.
        abort_if($cantiere === null, 404);
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('sicurezza'), 403, 'La sicurezza non è in uso su questo cantiere.');
    }

    private function assicuraScrittura(Cantiere $cantiere, Request $request): void
    {
        abort_unless(
            $request->user()->puoScrivere() && $cantiere->puoModificare($request->user(), Cantiere::SICUREZZA),
            403,
            'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.',
        );
    }
}

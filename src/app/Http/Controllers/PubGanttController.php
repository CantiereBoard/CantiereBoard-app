<?php

namespace App\Http\Controllers;

use App\Models\Gantt;
use App\Models\Lavorazione;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * La pagina pubblica di un diagramma: lo stesso piano del feed .ics, ma da
 * guardare invece che da sottoscrivere.
 *
 * Chi riceve il link non è un utente: non ha login, non ha moduli, non ha
 * un'organizzazione. Vale la stessa protezione del feed — il token non
 * indovinabile, che esiste solo finché il diagramma è pubblicato — e vale lo
 * stesso token, perché sono due letture della stessa cosa: pubblicare una
 * volta accende sia il calendario da sottoscrivere sia la pagina da aprire, e
 * revocare le spegne entrambe. Due interruttori separati per la stessa
 * informazione sarebbero solo un modo di lasciarne uno acceso per sbaglio.
 *
 * Cosa **non** esce di qui, e non è una dimenticanza:
 *
 * - gli **importi**, che sono il valore del contratto e non riguardano chi
 *   guarda quando si fanno le cose;
 * - le **note**, che sono appunti interni scritti senza pensare che qualcuno
 *   fuori li leggerà;
 * - i **promemoria**, che sono di una persona e dicono chi viene avvisato e
 *   quando.
 *
 * Resta il piano: cosa si fa, quando, a che punto è e di chi è.
 */
class PubGanttController extends Controller
{
    /** @var array<string, string|null> Colori degli assegnatari su questo cantiere. */
    private array $colori = [];

    public function show(string $token): JsonResponse
    {
        // withoutGlobalScopes non serve su Gantt (non porta lo scope sul
        // tenant), ma la relazione col cantiere sì: senza utente autenticato lo
        // scope non filtra niente, ed è il comportamento voluto qui.
        $gantt = Gantt::where('token_pubblico', $token)
            ->where('pubblico', true)
            ->with('cantiere')
            ->first();

        // Spento come se non esistesse: vedi `Cantiere::pubblicabile()`.
        abort_if($gantt === null || ! $gantt->cantiere?->pubblicabile('gantt'), 404, 'Diagramma non trovato.');

        // `dipendenze` va caricata insieme alle altre: senza, ogni riga
        // farebbe la sua query per disegnare le frecce.
        $lavorazioni = $gantt->lavorazioni()->with(['assegnatario', 'dipendenze:id'])->get();

        // I colori scelti su questo cantiere, non quelli dell'anagrafica: una
        // barra riconosciuta qui dev'essere la stessa barra che si riconosce
        // dentro l'applicazione.
        $this->colori = $gantt->cantiere?->coloriAssegnatari() ?? [];

        return response()->json([
            'gantt' => [
                'nome' => $gantt->nome,
                'scala' => $gantt->scala,
                'data_zero' => $gantt->data_zero?->toDateString(),
            ],
            // Il nome del cantiere e nient'altro: indirizzo, committente e
            // direttore dei lavori sono di un'altra pagina pubblica, che ha un
            // token suo e si condivide con qualcun altro.
            'cantiere' => [
                'nome' => $gantt->cantiere?->nome,
            ],
            'lavorazioni' => $this->albero($lavorazioni),
        ]);
    }

    /**
     * Le lavorazioni annidate come le vuole il diagramma: le radici in ordine,
     * ciascuna con le proprie figlie sotto.
     *
     * L'albero si costruisce qui in memoria invece che con due query: sono le
     * lavorazioni di un solo diagramma, già tutte caricate, e una seconda
     * interrogazione servirebbe solo a rimettere in fila ciò che abbiamo già.
     *
     * @param  Collection<int, Lavorazione>  $lavorazioni
     * @return array<int, array<string, mixed>>
     */
    private function albero(Collection $lavorazioni): array
    {
        $perPadre = $lavorazioni->whereNotNull('parent_id')->groupBy('parent_id');

        return $lavorazioni
            ->whereNull('parent_id')
            ->map(fn (Lavorazione $l) => $this->riga($l) + [
                'sotto_lavorazioni' => ($perPadre->get($l->id) ?? collect())
                    ->map(fn (Lavorazione $f) => $this->riga($f))
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function riga(Lavorazione $lavorazione): array
    {
        return [
            'id' => $lavorazione->id,
            'parent_id' => $lavorazione->parent_id,
            'nome' => $lavorazione->nome,
            'tipo' => $lavorazione->tipo,
            'data_inizio' => $lavorazione->data_inizio?->toDateString(),
            'data_fine' => $lavorazione->data_fine?->toDateString(),
            'interruzioni' => $lavorazione->interruzioniPerApi(),
            'nome_primo_tratto' => $lavorazione->nome_primo_tratto,
            'avanzamento' => $lavorazione->avanzamento,
            // Una lavorazione non confermata è ancora un'ipotesi, e chi guarda
            // da fuori deve saperlo tanto quanto chi la scrive: il diagramma la
            // disegna tratteggiata.
            'confermata' => $lavorazione->confermata,
            'ordine' => $lavorazione->ordine,
            'assegnatario' => $this->assegnatario($lavorazione),
            'dipende_da' => $lavorazione->dipendenze->pluck('id')->all(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function assegnatario(Lavorazione $lavorazione): ?array
    {
        $entita = $lavorazione->assegnatario;

        if ($entita === null) {
            return null;
        }

        $chiave = "{$lavorazione->assegnatario_type}:{$entita->getKey()}";

        // Niente `id` né `tipo`, che dentro l'applicazione servono ad aprire
        // l'anagrafica: da qui non si apre niente, e sono riferimenti a righe
        // di un archivio che chi guarda non deve nemmeno sapere che esiste.
        return [
            'nome' => $entita->etichetta(),
            'colore' => $this->colori[$chiave] ?? $entita->colore,
        ];
    }
}

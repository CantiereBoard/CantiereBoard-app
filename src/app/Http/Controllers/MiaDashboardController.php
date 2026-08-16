<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\Document;
use App\Models\Gantt;
use App\Models\Impresa;
use App\Models\Lavorazione;
use App\Models\Promemoria;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La pagina che risponde a «cosa devo fare adesso».
 *
 * Non è il riepilogo di un cantiere né di un modulo: è quello di **una
 * persona**, attraverso tutti i cantieri che vede. Le altre pagine sono
 * organizzate per oggetto — questo cantiere, questa impresa, questo diagramma —
 * e vanno benissimo quando si sa già dove andare. Questa serve per il momento
 * in cui non lo si sa, che è quasi sempre il primo della giornata.
 *
 * ## Cosa ci finisce e cosa no
 *
 * Solo roba **con una scadenza addosso**: documenti scaduti, cose ancora da
 * fare, promemoria che stanno per arrivare, lavorazioni in ritardo. Niente
 * conteggi generali e niente grafici: un numero che non chiede un'azione
 * occupa spazio e insegna a non guardare la pagina.
 *
 * Ogni riquadro dipende dal modulo che lo alimenta: chi non ha la sicurezza non
 * vede i documenti, chi non ha il gantt non vede le lavorazioni. Le cose da
 * fare non appartengono a nessun modulo e ci sono sempre.
 */
class MiaDashboardController extends Controller
{
    /** Oltre questa finestra non è più «adesso»: è programmazione. */
    private const GIORNI_AVANTI = 7;

    /** Quanti elementi per riquadro: la pagina deve poter essere letta tutta. */
    private const PER_RIQUADRO = 15;

    public function __invoke(Request $request): JsonResponse
    {
        $utente = $request->user();
        $moduli = $utente->moduliAttivi();

        $cantieri = Cantiere::visibiliA($utente)->attivi()->pluck('nome', 'id');
        $idCantieri = $cantieri->keys()->all();

        return response()->json([
            'cantieri' => $cantieri->count(),
            'documenti' => in_array('sicurezza', $moduli, true)
                ? $this->documenti($utente, $idCantieri)
                : null,
            'da_fare' => $this->daFare($utente, $idCantieri, $cantieri),
            'promemoria' => $this->promemoria($utente, $idCantieri),
            'lavorazioni' => in_array('gantt', $moduli, true)
                ? $this->lavorazioni($idCantieri, $utente)
                : null,
            // Le scelte che l'utente ha fatto su questa pagina viaggiano con i
            // dati: l'interruttore dev'essere già nella posizione giusta al
            // primo disegno, non spostarcisi dopo una seconda richiesta.
            'preferenze' => [
                'mostra_lavorazioni_in_ritardo' => $this->mostraRitardi($utente),
            ],
        ]);
    }

    /**
     * Documenti scaduti e in scadenza.
     *
     * Comprende sia quelli legati a un cantiere sia quelli dell'anagrafica —
     * una visura, un DURC — che di cantiere non ne hanno uno solo: scadono
     * comunque, e quando scadono bloccano tutti i cantieri di quell'impresa.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<string, mixed>
     */
    private function documenti(User $utente, array $idCantieri): array
    {
        $imprese = Impresa::visibiliA($utente)->pluck('id')->all();
        $artigiani = Artigiano::visibiliA($utente)->pluck('id')->all();

        $query = Document::query()
            ->whereNotNull('data_scadenza')
            ->where('data_scadenza', '<=', now()->addDays(30)->toDateString())
            ->where(fn ($q) => $q
                ->whereIn('cantiere_id', $idCantieri)
                ->orWhere(fn ($q2) => $q2->where('documentable_type', 'impresa')->whereIn('documentable_id', $imprese))
                ->orWhere(fn ($q2) => $q2->where('documentable_type', 'artigiano')->whereIn('documentable_id', $artigiani)))
            ->with(['documentType:id,nome', 'cantiere:id,nome', 'documentable'])
            ->orderBy('data_scadenza');

        $documenti = $query->limit(self::PER_RIQUADRO * 2)->get();
        $oggi = now()->startOfDay();

        return [
            'scaduti' => $documenti
                ->filter(fn (Document $d) => $d->data_scadenza->lt($oggi))
                ->take(self::PER_RIQUADRO)
                ->map(fn (Document $d) => $this->documento($d))
                ->values()
                ->all(),
            'in_scadenza' => $documenti
                ->filter(fn (Document $d) => $d->data_scadenza->gte($oggi))
                ->take(self::PER_RIQUADRO)
                ->map(fn (Document $d) => $this->documento($d))
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function documento(Document $documento): array
    {
        $entita = $documento->documentable;

        return [
            'id' => $documento->id,
            'titolo' => $documento->titolo ?: ($documento->documentType?->nome ?? 'documento'),
            'di' => $entita?->ragione_sociale ?? $entita?->nominativo ?? $entita?->nome,
            'cantiere' => $documento->cantiere?->nome,
            'cantiere_id' => $documento->cantiere_id,
            'data_scadenza' => $documento->data_scadenza?->toDateString(),
            'giorni' => (int) now()->startOfDay()->diffInDays($documento->data_scadenza, false),
        ];
    }

    /**
     * Le cose da fare aperte, di studio e di cantiere.
     *
     * Quelle di studio per esteso — sono le cose che si fanno **da qui**, e
     * questa pagina si guarda alla scrivania — e quelle di cantiere contate:
     * servono sul posto, e da qui basta sapere quante ce ne sono e dove.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<string, mixed>
     */
    private function daFare(User $utente, array $idCantieri, $nomiCantieri): array
    {
        $aperte = CosaDaFare::query()
            ->whereIn('cantiere_id', $idCantieri)
            ->daFare()
            ->with('autore:id,name')
            ->orderBy('created_at')
            ->get();

        $studio = $aperte->where('ambito', CosaDaFare::STUDIO);
        $cantiere = $aperte->where('ambito', CosaDaFare::CANTIERE);

        return [
            'studio' => $studio->take(self::PER_RIQUADRO)->map(fn (CosaDaFare $c) => [
                'id' => $c->id,
                'testo' => $c->testo,
                'cantiere' => $nomiCantieri[$c->cantiere_id] ?? null,
                'cantiere_id' => $c->cantiere_id,
                'autore' => $c->autore?->name,
                'creata_il' => $c->created_at?->toIso8601String(),
            ])->values()->all(),
            'studio_totale' => $studio->count(),
            // Di quelle di cantiere basta sapere quante e su quali cantieri:
            // l'elenco vero si legge sul posto, dalla scheda del cantiere.
            'cantiere_totale' => $cantiere->count(),
            'cantiere_per_cantiere' => $cantiere
                ->groupBy('cantiere_id')
                ->map(fn ($voci, $id) => [
                    'cantiere_id' => $id,
                    'cantiere' => $nomiCantieri[$id] ?? null,
                    'quante' => $voci->count(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * I promemoria che stanno per arrivare e di cui questo utente è
     * destinatario.
     *
     * Il criterio è lo stesso che usa il dispatcher: chi l'ha scritto lo riceve
     * sempre, e se è rivolto al cantiere lo ricevono tutti quelli con cui è
     * condiviso. Duplicare quella regola qui sarebbe un modo per farle divergere
     * — questa query è la sua traduzione in SQL, e va cambiata insieme.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<int, array<string, mixed>>
     */
    private function promemoria(User $utente, array $idCantieri): array
    {
        return Promemoria::query()
            ->whereNull('inviato_il')
            ->where('notifica_il', '>=', now())
            ->where(fn ($q) => $q
                ->where('creato_da', $utente->id)
                ->orWhere(fn ($q2) => $q2
                    ->where('destinatari', Promemoria::DESTINATARI_CANTIERE)
                    ->whereHas('lavorazione.gantt', fn ($q3) => $q3->whereIn('cantiere_id', $idCantieri))))
            ->with('lavorazione.gantt.cantiere:id,nome')
            ->orderBy('notifica_il')
            ->limit(self::PER_RIQUADRO)
            ->get()
            ->map(fn (Promemoria $p) => [
                'id' => $p->id,
                'lavorazione' => $p->lavorazione?->nome,
                'cantiere' => $p->lavorazione?->gantt?->cantiere?->nome,
                'cantiere_id' => $p->lavorazione?->gantt?->cantiere?->id,
                'notifica_il' => $p->notifica_il?->toIso8601String(),
                'nota' => $p->nota,
            ])
            ->all();
    }

    /**
     * Lavorazioni in ritardo e in partenza.
     *
     * Solo dai diagrammi a **date reali**: in uno a giorni relativi le date
     * sono un'ancora convenzionale, e confrontarle con oggi direbbe che tutto
     * il piano è in ritardo dal 2000.
     *
     * @param  array<int, int>  $idCantieri
     * @return array<string, mixed>
     */
    private function lavorazioni(array $idCantieri, User $utente): array
    {
        $suoi = fn ($q) => $q->whereIn('cantiere_id', $idCantieri)->where('scala', Gantt::SCALA_REALE);
        $oggi = now()->startOfDay()->toDateString();

        // Chi lavora su piani lunghi si ritrova una coda di lavorazioni scadute
        // che conosce a memoria, e che copre quello che sta per succedere: può
        // spegnerle. La query non parte nemmeno, invece di scaricare righe da
        // buttare.
        $inRitardo = $this->mostraRitardi($utente)
            ? Lavorazione::query()
                ->whereHas('gantt', $suoi)
                ->datate()
                ->where('confermata', true)
                ->where('data_fine', '<', $oggi)
                ->where('avanzamento', '<', 100)
                ->with('gantt.cantiere:id,nome')
                ->orderBy('data_fine')
                ->limit(self::PER_RIQUADRO)
                ->get()
            : collect();

        $inArrivo = Lavorazione::query()
            ->whereHas('gantt', $suoi)
            ->datate()
            ->whereBetween('data_inizio', [$oggi, now()->addDays(self::GIORNI_AVANTI)->toDateString()])
            ->with('gantt.cantiere:id,nome')
            ->orderBy('data_inizio')
            ->limit(self::PER_RIQUADRO)
            ->get();

        return [
            'in_ritardo' => $inRitardo->map(fn (Lavorazione $l) => $this->lavorazione($l, $l->data_fine))->all(),
            'in_arrivo' => $inArrivo->map(fn (Lavorazione $l) => $this->lavorazione($l, $l->data_inizio))->all(),
        ];
    }

    /**
     * Le lavorazioni passate e non finite si vedono per impostazione
     * predefinita: nasconderle di default vorrebbe dire decidere per l'utente
     * che il ritardo non è un problema.
     */
    private function mostraRitardi(User $utente): bool
    {
        return (bool) $utente->preferenza('mostra_lavorazioni_in_ritardo', true);
    }

    /** @return array<string, mixed> */
    private function lavorazione(Lavorazione $l, $data): array
    {
        return [
            'id' => $l->id,
            'nome' => $l->nome,
            'milestone' => $l->isMilestone(),
            'avanzamento' => $l->avanzamento,
            'cantiere' => $l->gantt?->cantiere?->nome,
            'cantiere_id' => $l->gantt?->cantiere?->id,
            'data' => $data?->toDateString(),
            'giorni' => (int) now()->startOfDay()->diffInDays($data, false),
        ];
    }
}

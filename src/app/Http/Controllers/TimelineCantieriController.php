<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Gantt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lo storico dei lavori dello studio su un'unica linea del tempo.
 *
 * Le altre pagine guardano un cantiere alla volta e rispondono a «come va
 * questo lavoro». Questa risponde a una domanda che dalla scheda di un
 * cantiere non si può fare: **quando abbiamo fatto cosa, e quanto è durato**.
 * Serve per ritrovare l'anno di un intervento, per vedere quanti cantieri
 * correvano insieme in un certo periodo, e per accorgersi che quello che si
 * ricordava «di due anni fa» era in realtà di quattro.
 *
 * Per questo comprende **anche gli archiviati**, ed è l'unico elenco che lo fa
 * senza che glielo si chieda: un lavoro finito e messo da parte è proprio il
 * contenuto dello storico, non un residuo da nascondere.
 *
 * ## Da dove vengono le date
 *
 * In ordine di attendibilità, e la risposta dice sempre quale delle tre ha
 * usato, perché la differenza è tutta lì:
 *
 * 1. **L'anagrafica** — `data_inizio` e `data_fine_presunta`. È quello che
 *    qualcuno ha scritto sulla scheda del cantiere: è la fonte buona.
 * 2. **I cronoprogrammi** — la prima e l'ultima lavorazione datata dei
 *    diagrammi del cantiere. È una deduzione: il diagramma può essere un
 *    preventivo mai partito, una fase sola di un lavoro più lungo, o uno
 *    scenario scartato. Va mostrata, ma va detto che potrebbe essere sbagliata.
 * 3. **L'archiviazione** — `archiviato_il`, e solo come fine. Dice quando il
 *    cantiere è uscito di scena, che è spesso ma non sempre quando è finito:
 *    chi archivia sei mesi dopo, o tutto in un giorno appena comincia a usare
 *    il programma, sposta la barra di conseguenza. Ultima spiaggia, e marcata
 *    come incerta al pari della precedente.
 *
 * I diagrammi a **scala relativa** restano fuori del tutto. Le loro date non
 * sono dedotte: sono finte per costruzione — contano i giorni da un'ancora
 * convenzionale (vedi `Gantt::ANCORA_PREDEFINITA`) — e metterle sulla linea del
 * tempo piazzerebbe il cantiere nell'anno 2000.
 */
class TimelineCantieriController extends Controller
{
    /** Le date scritte sulla scheda del cantiere: la fonte buona. */
    private const ANAGRAFICA = 'anagrafica';

    /** Dedotte dalle lavorazioni dei cronoprogrammi: potrebbero essere sbagliate. */
    private const GANTT = 'gantt';

    /** Dedotte dal giorno in cui il cantiere è stato archiviato. */
    private const ARCHIVIO = 'archivio';

    public function __invoke(Request $request): JsonResponse
    {
        $utente = $request->user();

        $query = Cantiere::visibiliA($utente);

        // Gli archiviati ci sono di default — sono lo storico. Si possono
        // togliere, perché a volte si guarda questa pagina per capire cosa sta
        // correndo adesso e non per ricostruire il passato.
        if (! $request->boolean('archiviati', true)) {
            $query->attivi();
        }

        if ($search = $request->query('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('nome', 'like', "%{$search}%")
                    ->orWhere('codice', 'like', "%{$search}%")
                    ->orWhere('comune', 'like', "%{$search}%")
                    ->orWhere('indirizzo', 'like', "%{$search}%")
                    ->orWhere('committente', 'like', "%{$search}%");
            });
        }

        if ($stato = $request->query('stato')) {
            $query->where('stato', $stato);
        }

        $cantieri = $query->with('organization:id,nome')->orderBy('nome')->get();

        // Il modulo dev'essere attivo per l'utente, altrimenti i cronoprogrammi
        // per lui non esistono e non possono nemmeno fargli da ripiego.
        $conGantt = in_array('gantt', $utente->moduliAttivi(), true);
        $dedotte = $conGantt ? $this->dateDaiCronoprogrammi($cantieri->pluck('id')->all()) : [];

        $righe = $cantieri
            ->map(fn (Cantiere $c) => $this->riga($c, $c->usaModulo('gantt') ? ($dedotte[$c->id] ?? null) : null))
            ->values()
            ->all();

        usort($righe, $this->ordinamento(...));

        return response()->json([
            'cantieri' => $righe,
            // Serve alla legenda: a chi non ha la pianificazione non ha senso
            // spiegare una deduzione che sulla sua pagina non capita mai.
            'gantt_disponibile' => $conGantt,
        ]);
    }

    /**
     * Primo e ultimo giorno pianificato di ogni cantiere, presi da tutti i suoi
     * diagrammi in una volta sola.
     *
     * Query diretta e non le relazioni: qui interessano due estremi per
     * cantiere, e caricare le lavorazioni di mezzo studio per poi buttarle
     * sarebbe lavoro sprecato in proporzione al passato di chi apre la pagina.
     *
     * @param  list<int>  $idCantieri
     * @return array<int, object{inizio: ?string, fine: ?string, diagrammi: int}>
     */
    private function dateDaiCronoprogrammi(array $idCantieri): array
    {
        if ($idCantieri === []) {
            return [];
        }

        return DB::table('lavorazioni')
            ->join('gantt', 'gantt.id', '=', 'lavorazioni.gantt_id')
            ->whereIn('gantt.cantiere_id', $idCantieri)
            ->where('gantt.scala', '!=', Gantt::SCALA_RELATIVA)
            ->whereNotNull('lavorazioni.data_inizio')
            ->groupBy('gantt.cantiere_id')
            ->selectRaw(
                'gantt.cantiere_id as cantiere_id,'
                .' min(lavorazioni.data_inizio) as inizio,'
                .' max(lavorazioni.data_fine) as fine,'
                .' count(distinct gantt.id) as diagrammi'
            )
            ->get()
            ->keyBy('cantiere_id')
            ->all();
    }

    /**
     * La riga di un cantiere: le due date, da dove vengono e quanto dura.
     *
     * @param  object|null  $pianificate  gli estremi dedotti dai diagrammi
     * @return array<string, mixed>
     */
    private function riga(Cantiere $cantiere, ?object $pianificate): array
    {
        $inizio = $cantiere->data_inizio?->toDateString();
        $inizioDa = $inizio ? self::ANAGRAFICA : null;

        if ($inizio === null && $pianificate?->inizio) {
            $inizio = $this->giorno($pianificate->inizio);
            $inizioDa = self::GANTT;
        }

        $fine = $cantiere->data_fine_presunta?->toDateString();
        $fineDa = $fine ? self::ANAGRAFICA : null;

        if ($fine === null && $pianificate?->fine) {
            $fine = $this->giorno($pianificate->fine);
            $fineDa = self::GANTT;
        }

        if ($fine === null && $cantiere->archiviato_il !== null) {
            $fine = $cantiere->archiviato_il->toDateString();
            $fineDa = self::ARCHIVIO;
        }

        // Una fine che cade prima dell'inizio non è una barra corta: è il segno
        // che le due date parlano di due cose diverse — il cronoprogramma di
        // una fase preliminare, o un'archiviazione fatta a tavolino. Si tiene
        // l'inizio, che è il dato buono, e si butta la fine dedotta: meglio
        // nessuna durata che una durata negativa disegnata all'indietro.
        if ($inizio !== null && $fine !== null && $fine < $inizio && $fineDa !== self::ANAGRAFICA) {
            $fine = null;
            $fineDa = null;
        }

        return [
            'id' => $cantiere->id,
            'nome' => $cantiere->nome,
            'codice' => $cantiere->codice,
            'comune' => $cantiere->comune,
            'committente' => $cantiere->committente,
            'stato' => $cantiere->stato,
            // Per il filtro del superadmin: sullo storico di tutti gli studi
            // insieme le barre sarebbero altrimenti indistinguibili.
            'organizzazione' => $cantiere->organizzazioneInElenco(),
            'archiviato' => $cantiere->isArchiviato(),
            'archiviato_il' => $cantiere->archiviato_il?->toDateString(),
            'inizio' => $inizio,
            'fine' => $fine,
            'inizio_da' => $inizioDa,
            'fine_da' => $fineDa,
            // Basta un estremo dedotto perché la barra intera non sia
            // affidabile: se è sbagliato l'inizio, è sbagliata anche la durata.
            'incerta' => ($inizioDa !== null && $inizioDa !== self::ANAGRAFICA)
                || ($fineDa !== null && $fineDa !== self::ANAGRAFICA),
            'diagrammi' => (int) ($pianificate->diagrammi ?? 0),
            // Estremi inclusi: un lavoro cominciato e finito lo stesso giorno è
            // durato un giorno, non zero.
            'durata_giorni' => $inizio !== null && $fine !== null
                ? (int) ((strtotime($fine) - strtotime($inizio)) / 86400) + 1
                : null,
        ];
    }

    /**
     * Ordine della linea del tempo: dal lavoro più vecchio al più recente.
     *
     * Chi non ha nemmeno una data finisce in fondo, in ordine di nome: non ha
     * un posto nel tempo, e metterlo in mezzo agli altri vorrebbe dire
     * sceglierne uno per lui.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function ordinamento(array $a, array $b): int
    {
        if ($a['inizio'] === null || $b['inizio'] === null) {
            return ($a['inizio'] === null ? 1 : 0) <=> ($b['inizio'] === null ? 1 : 0)
                ?: strcasecmp($a['nome'], $b['nome']);
        }

        return strcmp($a['inizio'], $b['inizio']) ?: strcasecmp($a['nome'], $b['nome']);
    }

    /** I `min`/`max` del database tornano come stringhe, con o senza orario. */
    private function giorno(string $valore): string
    {
        return substr($valore, 0, 10);
    }
}

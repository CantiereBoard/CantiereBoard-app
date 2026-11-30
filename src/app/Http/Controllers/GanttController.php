<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\Gantt;
use App\Models\Lavorazione;
use App\Models\User;
use App\Services\IstantaneaGantt;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Diagrammi di Gantt di un cantiere (modulo pianificazione).
 *
 * Il diagramma non ha permessi propri: eredita quelli del cantiere, che è
 * l'anagrafica condivisa. Chi vede il cantiere vede i suoi diagrammi.
 */
class GanttController extends Controller
{
    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('gantt'), 403, 'La pianificazione non è in uso su questo cantiere.');

        $diagrammi = $cantiere->gantt()
            ->with('responsabile:id,name')
            ->withCount('lavorazioni')
            ->orderBy('nome')
            ->get();

        return response()->json($diagrammi->map(fn (Gantt $g) => $this->riga($g)));
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('gantt'), 403, 'La pianificazione non è in uso su questo cantiere.');
        abort_unless($cantiere->puoModificare($request->user(), Cantiere::PIANIFICAZIONE), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'scala' => [Rule::in([Gantt::SCALA_REALE, Gantt::SCALA_RELATIVA])],
            // Su scala reale è il giorno da cui parte l'asse, ed è facoltativa;
            // su scala relativa è l'ancora invisibile di "Giorno 1".
            'data_zero' => ['nullable', 'date'],
            'mostra_in_calendario' => ['boolean'],
        ]);

        $scala = $data['scala'] ?? Gantt::SCALA_REALE;
        $relativa = $scala === Gantt::SCALA_RELATIVA;

        $gantt = $cantiere->gantt()->create([
            // Chi lo crea ne risponde: è suo il piano, e suoi i ritardi che la
            // dashboard gli metterà davanti. Lo passa a un altro dalle
            // impostazioni del diagramma.
            'responsabile_id' => $request->user()->id,
            'nome' => $data['nome'],
            'scala' => $scala,
            // Un diagramma relativo ha sempre un'ancora: senza, non ci sarebbe
            // un "Giorno 1" da cui contare.
            'data_zero' => $relativa
                ? ($data['data_zero'] ?? Gantt::ANCORA_PREDEFINITA)
                : ($data['data_zero'] ?? null),
            // Un diagramma senza date vere non ha senso in un calendario.
            'mostra_in_calendario' => $relativa ? false : ($data['mostra_in_calendario'] ?? true),
        ]);

        return response()->json($this->riga($gantt->loadCount('lavorazioni')), 201);
    }

    public function update(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'mostra_in_calendario' => ['boolean'],
            'imprese_da_definire' => ['sometimes', 'boolean'],
            'responsabile_id' => ['sometimes', 'integer'],
        ]);

        if (array_key_exists('responsabile_id', $data)) {
            $this->assicuraResponsabile($gantt, (int) $data['responsabile_id']);
        }

        // La scala non si cambia da qui: le due conversioni hanno conseguenze
        // che vanno spiegate e confermate, e stanno nelle azioni dedicate
        // `fissaInizio` e `rendiRelativo`.
        if ($gantt->isRelativa()) {
            $data['mostra_in_calendario'] = false;
        }

        $gantt->fill($data)->save();

        return response()->json($this->riga($gantt->loadCount('lavorazioni')));
    }

    /**
     * Colloca nel tempo un diagramma a scala relativa.
     *
     * Traslazione, non riscrittura: durate, distanze e sovrapposizioni restano
     * quelle progettate. Da qui in poi il diagramma è a date reali e può essere
     * pubblicato e messo in calendario.
     */
    public function fissaInizio(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        if (! $gantt->isRelativa()) {
            throw ValidationException::withMessages([
                'scala' => ['Questo diagramma è già su date reali.'],
            ]);
        }

        $data = $request->validate([
            'inizio' => ['required', 'date'],
        ]);

        $spostate = $gantt->fissaInizio(Carbon::parse($data['inizio'])->startOfDay());

        return response()->json([
            'gantt' => $this->riga($gantt->loadCount('lavorazioni')),
            'lavorazioni_spostate' => $spostate,
        ]);
    }

    /**
     * Riporta un diagramma a giorni relativi.
     *
     * Serve quando la data di apertura salta, o quando un programma lavori va
     * riusato come modello per un altro cantiere. Non sposta niente: cambia il
     * punto da cui si contano i giorni.
     */
    public function rendiRelativo(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        if ($gantt->isRelativa()) {
            throw ValidationException::withMessages([
                'scala' => ['Questo diagramma è già a giorni relativi.'],
            ]);
        }

        $eraPubblicato = $gantt->rendiRelativo();

        return response()->json([
            'gantt' => $this->riga($gantt->loadCount('lavorazioni')),
            // Era pubblicato: la pagina resta, il calendario si svuota finché
            // non si fissa di nuovo l'inizio. Lo si dice a chi ha premuto.
            'calendario_svuotato' => $eraPubblicato,
        ]);
    }

    /**
     * Copia il programma nello stesso cantiere: lavorazioni, sotto-lavorazioni
     * e dipendenze. Promemoria, pubblicazione e calendario restano
     * all'originale (vedi `Gantt::duplica`).
     */
    public function duplica(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
        ]);

        $copia = $gantt->duplica($request->user(), $data['nome']);

        return response()->json($this->riga($copia->loadCount('lavorazioni')), 201);
    }

    public function destroy(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        // Le lavorazioni, le loro sotto-lavorazioni e le dipendenze se ne vanno
        // in cascata per vincolo di chiave esterna.
        $gantt->delete();

        return response()->json(null, 204);
    }

    /**
     * Lavorazioni del cantiere da mostrare nel calendario.
     *
     * Attraversa tutti i diagrammi con `mostra_in_calendario`: il calendario è
     * una vista d'insieme del cantiere, non di un singolo diagramma, ed è il
     * motivo per cui quel flag esiste — con più diagrammi (fasi, lotti, ipotesi
     * alternative) mostrarli tutti insieme sarebbe illeggibile.
     *
     * Restituisce una lista piatta: un calendario non ha modo di rappresentare
     * l'annidamento. Viaggia però il flag `sotto_lavorazione`, che basta a
     * rientrarle di un gradino nella casella del giorno.
     */
    public function calendario(Request $request, Cantiere $cantiere): JsonResponse
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('gantt'), 403, 'La pianificazione non è in uso su questo cantiere.');

        $lavorazioni = Lavorazione::query()
            ->whereHas('gantt', fn ($q) => $q
                ->where('cantiere_id', $cantiere->id)
                ->where('mostra_in_calendario', true))
            ->datate()
            ->with(['assegnatario', 'gantt:id,nome'])
            ->orderBy('data_inizio')
            ->get();

        // Una volta sola per tutta la risposta: il colore dipende dal cantiere,
        // che qui è uno solo.
        $colori = $cantiere->coloriAssegnatari();

        return response()->json($lavorazioni->map(fn (Lavorazione $l) => [
            'id' => $l->id,
            'nome' => $l->nome,
            'tipo' => $l->tipo,
            'data_inizio' => $l->data_inizio->toDateString(),
            'data_fine' => $l->data_fine->toDateString(),
            // Il calendario salta i giorni di pausa: una lavorazione ferma
            // quella settimana non è «in corso» per chi organizza il cantiere.
            'interruzioni' => $l->interruzioniPerApi(),
            'nome_primo_tratto' => $l->nome_primo_tratto,
            'confermata' => $l->confermata,
            'avanzamento' => $l->avanzamento,
            'sotto_lavorazione' => $l->isSottoLavorazione(),
            'gantt' => ['id' => $l->gantt_id, 'nome' => $l->gantt?->nome],
            'assegnatario' => $l->assegnatario === null ? null : [
                'nome' => $l->assegnatario->etichetta(),
                'colore' => $colori["{$l->assegnatario_type}:{$l->assegnatario_id}"]
                    ?? $l->assegnatario->colore,
            ],
        ]));
    }

    /**
     * Pubblica il diagramma: accende la pagina pubblica e, se ha date vere, il
     * feed .ics. Uno a giorni relativi ha la pagina e non il calendario.
     */
    public function pubblica(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $gantt->pubblica();

        return response()->json($this->riga($gantt, conToken: true));
    }

    /**
     * Lo stato del programma adesso: l'interfaccia lo tiene prima e dopo ogni
     * modifica, ed è quello che il Ctrl+Z rimette. Vedi `IstantaneaGantt`.
     */
    public function istantanea(Request $request, Gantt $gantt, IstantaneaGantt $istantanee): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        return response()->json($istantanee->scatta($gantt));
    }

    /**
     * Rimette il programma com'era in un'istantanea: annulla, o rifà.
     *
     * `attesa` è l'impronta dello stato che chi preme crede di trovare. Se
     * qualcun altro ha cambiato il programma nel frattempo risponde 409 e non
     * tocca niente, invece di cancellargli il lavoro.
     */
    public function ripristina(Request $request, Gantt $gantt, IstantaneaGantt $istantanee): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $dati = $request->validate([
            'istantanea' => ['required', 'array'],
            'istantanea.righe' => ['present', 'array'],
            'istantanea.dipendenze' => ['present', 'array'],
            'istantanea.promemoria' => ['present', 'array'],
            'attesa' => ['required', 'string', 'size:32'],
        ]);

        $istantanee->ripristina($gantt, $dati['istantanea'], $dati['attesa']);

        return response()->json($istantanee->scatta($gantt));
    }

    public function revocaPubblicazione(Request $request, Gantt $gantt): JsonResponse
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');

        $gantt->revocaPubblicazione();

        return response()->json($this->riga($gantt));
    }

    /**
     * Rappresentazione di un diagramma.
     *
     * Il token compare solo su richiesta esplicita (subito dopo la
     * pubblicazione): è una credenziale, non un attributo qualunque.
     */
    /**
     * Il responsabile dev'essere qualcuno che quel programma lo può modificare:
     * passarlo a chi lo legge soltanto vorrebbe dire mettergli in dashboard dei
     * ritardi su cui non può fare niente.
     */
    private function assicuraResponsabile(Gantt $gantt, int $id): void
    {
        $candidato = User::query()->where('organization_id', $gantt->cantiere->organization_id)->find($id);

        if (! $candidato
            || ! $gantt->cantiere->isVisibleTo($candidato)
            || ! $gantt->cantiere->puoModificare($candidato, Cantiere::PIANIFICAZIONE)) {
            throw ValidationException::withMessages([
                'responsabile_id' => 'Il responsabile dev\'essere una persona che può modificare la pianificazione di questo cantiere.',
            ]);
        }
    }

    private function riga(Gantt $gantt, bool $conToken = false): array
    {
        $gantt->loadMissing('responsabile:id,name');

        $riga = [
            'id' => $gantt->id,
            'cantiere_id' => $gantt->cantiere_id,
            'responsabile_id' => $gantt->responsabile_id,
            'responsabile' => $gantt->responsabile?->name,
            'nome' => $gantt->nome,
            'scala' => $gantt->scala,
            // Il giorno che l'interfaccia chiama "Giorno 1": le serve per
            // tradurre le date in distanze e viceversa.
            'data_zero' => $gantt->data_zero?->toDateString(),
            'mostra_in_calendario' => $gantt->mostra_in_calendario,
            'imprese_da_definire' => (bool) $gantt->imprese_da_definire,
            'pubblico' => $gantt->pubblico,
            // Se il feed .ics ha date da dare: con giorni relativi la
            // condivisione offre solo la pagina.
            'calendario' => $gantt->haCalendario(),
            'lavorazioni_count' => $gantt->lavorazioni_count ?? null,
        ];

        if ($conToken || $gantt->pubblico) {
            $riga['token_pubblico'] = $gantt->token_pubblico;
        }

        return $riga;
    }
}

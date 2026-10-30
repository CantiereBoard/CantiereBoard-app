<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\EtichettaDaFare;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Il kanban dello studio: le cose da fare in studio di tutti i cantieri che si
 * vedono, in colonna per stato.
 *
 * Non ha voci sue. Sono le stesse della scheda di ogni cantiere, e spostarne
 * una cambia lo stato di quella voce: chi la apre dal cantiere la trova dove
 * l'ha lasciata sulla lavagna. Due elenchi separati si scollerebbero al primo
 * «l'ho già fatto, ma solo di là».
 *
 * **Solo le voci di studio.** Quelle di cantiere si leggono sul posto, dalla
 * scheda del cantiere che si sta visitando, e su una lavagna della scrivania
 * sarebbero lavoro che da qui non si può fare.
 *
 * **Solo i cantieri attivi**, come la dashboard: un cantiere archiviato è
 * chiuso, e le sue voci rimaste aperte non sono più lavoro di nessuno.
 */
class KanbanController extends Controller
{
    /**
     * Quanto restano in vista le fatte. Una colonna «fatte» con dentro tutto lo
     * storico seppellirebbe le altre tre; due settimane bastano a ritrovare
     * quella spostata per sbaglio e a vedere cosa si è chiuso di recente.
     */
    private const GIORNI_FATTE = 14;

    public function index(Request $request): JsonResponse
    {
        $utente = $request->user();

        // Tutti i cantieri che si vedono: servono **solo** a disegnare la scelta
        // di quali tenere sulla lavagna. Le schede partono da `$cantieri`, che
        // gli spenti li ha già tolti — la stessa forma della dashboard, perché
        // una query che ripartisse da `$tutti` rimetterebbe in pagina proprio
        // quello che l'utente ha chiesto di non vedere.
        $tutti = Cantiere::visibiliA($utente)->attivi()->orderBy('nome')->pluck('nome', 'id');
        $spenti = $this->spenti($utente);
        $cantieri = $tutti->reject(fn (string $nome, $id) => in_array((int) $id, $spenti, true));

        $voci = CosaDaFare::query()
            ->whereIn('cantiere_id', $cantieri->keys())
            ->where('ambito', CosaDaFare::STUDIO)
            // Le rinviate a una data futura non ci sono: «nascondi fino al»
            // vuol dire che fino a quel giorno non se ne parla. Tornano da
            // sole quel giorno, nella colonna in cui erano.
            ->visibili()
            ->where(fn ($q) => $q
                ->whereNull('fatto_il')
                ->orWhere('fatto_il', '>=', now()->subDays(self::GIORNI_FATTE)))
            ->with(['autore:id,name', 'incaricato:id,name', 'esecutore:id,name', 'etichette'])
            ->withCount(['commenti', 'allegati'])
            ->get();

        // Le rinviate non si mostrano, ma si contano — e si contano con gli
        // stessi filtri della lavagna: «tre voci rinviate» sotto «Le mie» non
        // può contare quelle dei colleghi. Per questo arrivano solo i tre campi
        // che servono a filtrarle, non il loro contenuto.
        $rinviate = CosaDaFare::query()
            ->whereIn('cantiere_id', $cantieri->keys())
            ->where('ambito', CosaDaFare::STUDIO)
            ->daFare()
            ->nascoste()
            ->get(['cantiere_id', 'assegnato_a', 'user_id'])
            ->map(fn (CosaDaFare $c) => [
                'cantiere_id' => $c->cantiere_id,
                'assegnato_a' => $c->assegnato_a,
                'autore_id' => $c->user_id,
            ])
            ->all();

        // Quante voci aperte ha ogni cantiere, per la scelta dei cantieri: chi
        // decide se spegnerne uno vuole sapere quanto lavoro c'è sotto.
        $aperte = CosaDaFare::query()
            ->whereIn('cantiere_id', $tutti->keys())
            ->where('ambito', CosaDaFare::STUDIO)
            ->daFare()
            ->visibili()
            ->selectRaw('cantiere_id, count(*) as quante')
            ->groupBy('cantiere_id')
            ->pluck('quante', 'cantiere_id');

        $preferiti = array_map('intval', (array) $utente->preferenza('cantieri_preferiti', []));

        return response()->json([
            'colonne' => CosaDaFare::COLONNE,
            'voci' => $voci->map(fn (CosaDaFare $c) => $this->mostra($c, $cantieri))->values()->all(),
            'rinviate' => $rinviate,
            'giorni_fatte' => self::GIORNI_FATTE,
            // L'unico posto in cui un cantiere spento compare: per essere
            // riacceso.
            'elenco_cantieri' => $tutti
                ->map(fn (string $nome, $id) => [
                    'id' => (int) $id,
                    'nome' => $nome,
                    'acceso' => ! in_array((int) $id, $spenti, true),
                    'preferito' => in_array((int) $id, $preferiti, true),
                    'aperte' => (int) ($aperte[$id] ?? 0),
                ])
                ->values()
                ->all(),
        ]);
    }

    /** @return list<int> */
    private function spenti(User $utente): array
    {
        $spenti = $utente->preferenza('kanban_cantieri_spenti', []);

        return is_array($spenti) ? array_values(array_map('intval', $spenti)) : [];
    }

    /**
     * Sposta una voce in un'altra colonna.
     *
     * Lo può fare chiunque veda il cantiere, come la spunta nella scheda: la
     * lista è lavoro condiviso, e una voce che solo l'autore può far avanzare
     * resta ferma proprio quando l'ha presa in mano un collega.
     */
    public function sposta(Request $request, CosaDaFare $cosa): JsonResponse
    {
        $cantiere = $cosa->cantiere;

        abort_unless($cantiere && $cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cosa->ambito === CosaDaFare::STUDIO, 422, 'Sul kanban ci sono solo le cose da fare in studio.');

        $dati = $request->validate([
            'colonna' => ['required', Rule::in(CosaDaFare::COLONNE)],
        ]);

        $cosa->spostaIn($dati['colonna'], $request->user());
        $cosa->load(['autore:id,name', 'incaricato:id,name', 'esecutore:id,name', 'etichette']);
        $cosa->loadCount(['commenti', 'allegati']);

        return response()->json($this->mostra($cosa, collect([$cantiere->id => $cantiere->nome])));
    }

    /**
     * Una scheda della lavagna: abbastanza per decidere cosa farne senza
     * aprirla. Il resto — commenti, foto, descrizione intera — sta nella
     * scheda del cantiere, dove la scheda porta con un clic.
     *
     * @param  Collection<int, string>  $cantieri
     * @return array<string, mixed>
     */
    private function mostra(CosaDaFare $cosa, Collection $cantieri): array
    {
        return [
            'id' => $cosa->id,
            'cantiere_id' => $cosa->cantiere_id,
            'cantiere' => $cantieri[$cosa->cantiere_id] ?? null,
            'colonna' => $cosa->colonna(),
            'testo' => $cosa->testo,
            'descrizione' => $cosa->descrizione,
            'priorita' => $cosa->priorita,
            'autore' => $cosa->autore?->name,
            // Serve al filtro «Le mie»: una voce senza incaricato è di chi
            // l'ha scritta, come nella dashboard (`CosaDaFare::diCompetenzaDi`).
            'autore_id' => $cosa->user_id,
            'assegnato_a' => $cosa->assegnato_a,
            'incaricato' => $cosa->incaricato?->name,
            'creata_il' => $cosa->created_at?->toIso8601String(),
            'in_corso_dal' => $cosa->in_corso_dal?->toIso8601String(),
            'in_attesa_dal' => $cosa->in_attesa_dal?->toIso8601String(),
            'fatto_il' => $cosa->fatto_il?->toIso8601String(),
            'fatto_da' => $cosa->esecutore?->name,
            'etichette' => $cosa->etichette->map(fn (EtichettaDaFare $e) => [
                'id' => $e->id,
                'nome' => $e->nome,
                'icona' => $e->icona,
                'colore' => $e->colore,
            ])->all(),
            'commenti' => $cosa->commenti_count ?? 0,
            'foto' => $cosa->allegati_count ?? 0,
        ];
    }
}

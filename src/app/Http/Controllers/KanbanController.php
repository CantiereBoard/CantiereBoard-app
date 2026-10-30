<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\EtichettaDaFare;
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
        $cantieri = Cantiere::visibiliA($request->user())->attivi()->pluck('nome', 'id');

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

        $rinviate = CosaDaFare::query()
            ->whereIn('cantiere_id', $cantieri->keys())
            ->where('ambito', CosaDaFare::STUDIO)
            ->daFare()
            ->nascoste()
            ->count();

        return response()->json([
            'colonne' => CosaDaFare::COLONNE,
            'voci' => $voci->map(fn (CosaDaFare $c) => $this->mostra($c, $cantieri))->values()->all(),
            // Si dice quante sono, non quali: chi le ha rinviate lo ha fatto
            // per non vederle, ma deve sapere che esistono.
            'rinviate' => $rinviate,
            'giorni_fatte' => self::GIORNI_FATTE,
        ]);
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

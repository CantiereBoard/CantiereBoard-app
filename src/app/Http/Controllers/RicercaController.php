<?php

namespace App\Http\Controllers;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Impresa;
use App\Models\Tecnico;
use App\Models\Lavorazione;
use App\Models\Verbale;
use App\Support\Testo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ricerca globale: una sola casella per trovare qualunque cosa.
 *
 * Non sostituisce i filtri delle singole pagine, che servono a *restringere* un
 * elenco che si sta già guardando. Questa risponde a un'altra domanda — "dov'è
 * finito quel nome che ho in mente?" — e per questo attraversa i tipi invece di
 * approfondirne uno.
 *
 * Rispetta gli stessi confini di tutto il resto: lo scope sul tenant filtra a
 * monte, `visibiliA` toglie ciò che non è né proprio né condiviso, le
 * lavorazioni compaiono solo a chi ha il modulo pianificazione, e i verbali
 * solo dove il loro modulo è in uso — sul cantiere e per chi cerca.
 */
class RicercaController extends Controller
{
    /** Poche per categoria: è un accesso rapido, non un elenco da sfogliare. */
    private const PER_CATEGORIA = 6;

    /** Sotto i due caratteri qualunque ricerca restituirebbe mezzo archivio. */
    private const MINIMO = 2;

    public function __invoke(Request $request): JsonResponse
    {
        $termine = trim((string) $request->query('q', ''));

        if (mb_strlen($termine) < self::MINIMO) {
            return response()->json([
                'termine' => $termine,
                'troppo_corto' => $termine !== '',
                'gruppi' => [],
            ]);
        }

        $utente = $request->user();
        // «%» e «_» si cercano come caratteri, non come jolly: «__» non
        // deve rispondere con tutto quello che c'è.
        $come = '%'.addcslashes($termine, '%_\\').'%';

        $gruppi = [
            $this->gruppo('cantieri', 'Cantieri', '🏗', $this->cantieri($utente, $come)),
            $this->gruppo('imprese', 'Imprese', '🏢', $this->imprese($utente, $come)),
            $this->gruppo('artigiani', 'Artigiani', '🔧', $this->artigiani($utente, $come)),
            $this->gruppo('tecnici', 'Tecnici', '📐', $this->tecnici($utente, $come)),
        ];

        if ($utente->haModulo('gantt')) {
            $gruppi[] = $this->gruppo('lavorazioni', 'Lavorazioni', '📅', $this->lavorazioni($utente, $come));
        }

        $gruppi[] = $this->gruppo('verbali', 'Verbali', '📋', $this->verbali($utente, $come, $termine));

        return response()->json([
            'termine' => $termine,
            'troppo_corto' => false,
            'gruppi' => array_values(array_filter($gruppi, fn ($g) => $g['risultati'] !== [])),
        ]);
    }

    private function gruppo(string $chiave, string $titolo, string $icona, array $risultati): array
    {
        return compact('chiave', 'titolo', 'icona', 'risultati');
    }

    private function cantieri($utente, string $come): array
    {
        return Cantiere::visibiliA($utente)
            ->attivi()
            ->where(fn ($q) => $q
                ->where('nome', 'like', $come)
                ->orWhere('codice', 'like', $come)
                ->orWhere('comune', 'like', $come)
                ->orWhere('committente', 'like', $come))
            ->orderBy('nome')
            ->limit(self::PER_CATEGORIA)
            ->get()
            ->map(fn (Cantiere $c) => [
                'id' => $c->id,
                'titolo' => $c->nome,
                'dettaglio' => implode(' · ', array_filter([$c->comune, $c->committente])),
                'rotta' => 'cantiere',
                'parametri' => ['id' => $c->id],
                'query' => [],
            ])
            ->all();
    }

    private function imprese($utente, string $come): array
    {
        return Impresa::visibiliA($utente)
            ->attivi()
            ->where(fn ($q) => $q
                ->where('ragione_sociale', 'like', $come)
                ->orWhere('partita_iva', 'like', $come)
                ->orWhere('comune', 'like', $come)
                ->orWhereHas('referenti', fn ($r) => $r->where('nome', 'like', $come)))
            ->with('mansioni:id,nome')
            ->orderBy('ragione_sociale')
            ->limit(self::PER_CATEGORIA)
            ->get()
            ->map(fn (Impresa $i) => [
                'id' => $i->id,
                'titolo' => $i->ragione_sociale,
                'dettaglio' => implode(' · ', array_filter([
                    $i->comune,
                    $i->mansioni->pluck('nome')->implode(', ') ?: null,
                ])),
                'rotta' => 'imprese',
                'parametri' => [],
                'query' => [],
            ])
            ->all();
    }

    private function artigiani($utente, string $come): array
    {
        return Artigiano::visibiliA($utente)
            ->attivi()
            ->where(fn ($q) => $q
                ->where('cognome', 'like', $come)
                ->orWhere('nome', 'like', $come)
                ->orWhere('ragione_sociale', 'like', $come)
                ->orWhereHas('mansioni', fn ($m) => $m->where('nome', 'like', $come))
                ->orWhere('partita_iva', 'like', $come)
                ->orWhere('comune', 'like', $come))
            ->with('mansioni:id,nome')
            ->orderBy('cognome')
            ->limit(self::PER_CATEGORIA)
            ->get()
            ->map(fn (Artigiano $a) => [
                'id' => $a->id,
                'titolo' => $a->nominativo,
                'dettaglio' => implode(' · ', array_filter([
                    $a->ragione_sociale,
                    $a->mansioni->pluck('nome')->implode(', ') ?: null,
                ])),
                'rotta' => 'artigiani',
                'parametri' => [],
                'query' => [],
            ])
            ->all();
    }

    private function tecnici($utente, string $come): array
    {
        return Tecnico::visibiliA($utente)
            ->attivi()
            ->where(fn ($q) => $q
                ->where('cognome', 'like', $come)
                ->orWhere('nome', 'like', $come)
                ->orWhere('ruolo', 'like', $come)
                ->orWhere('studio', 'like', $come)
                ->orWhere('comune', 'like', $come))
            ->orderBy('cognome')
            ->limit(self::PER_CATEGORIA)
            ->get()
            ->map(fn (Tecnico $t) => [
                'id' => $t->id,
                'titolo' => $t->nominativo,
                'dettaglio' => implode(' · ', array_filter([$t->ruolo, $t->studio])),
                'rotta' => 'tecnici',
                'parametri' => [],
                'query' => [],
            ])
            ->all();
    }

    /**
     * I verbali, di tutte e due le specie, cercati anche **dentro il testo**.
     *
     * Di un verbale ci si ricorda quasi sempre una cosa detta — «quello in cui
     * abbiamo parlato del ponteggio» — e non il titolo, che spesso è solo
     * «Sopralluogo». Si cerca quindi nel titolo, nel testo, nei tag e nei punti
     * ripresi dalla lista note, e il risultato mostra il pezzo di frase in cui
     * la parola compare.
     *
     * Ogni specie risponde al suo modulo, come in `VerbaleController`: i
     * sopralluoghi a `sicurezza`, i verbali di cantiere a `verbali`. Un
     * verbale esce solo se quel modulo ce l'ha chi cerca **e** è in uso sul
     * suo cantiere: spento il modulo, la scheda sparisce e il risultato
     * porterebbe a una pagina che non c'è. Le bozze sì: sono di chi le sta
     * scrivendo, ed è proprio lui che le cerca.
     */
    private function verbali($utente, string $come, string $termine): array
    {
        $cantieri = Cantiere::visibiliA($utente)->attivi()->get(['id', 'moduli']);

        $perSpecie = [];

        foreach (Verbale::MODULO as $tipo => $modulo) {
            if (! $utente->haModulo($modulo)) {
                continue;
            }

            $ids = $cantieri->filter(fn (Cantiere $c) => $c->usaModulo($modulo))->pluck('id');

            if ($ids->isNotEmpty()) {
                $perSpecie[$tipo] = $ids;
            }
        }

        if ($perSpecie === []) {
            return [];
        }

        return Verbale::query()
            ->where(function ($q) use ($perSpecie) {
                foreach ($perSpecie as $tipo => $ids) {
                    $q->orWhere(fn ($q) => $q->where('tipo', $tipo)->whereIn('cantiere_id', $ids));
                }
            })
            ->where(fn ($q) => $q
                ->where('titolo', 'like', $come)
                ->orWhere('contenuto', 'like', $come)
                ->orWhere('tags', 'like', $come)
                ->orWhereHas('puntiNota', fn ($p) => $p->where('testo', 'like', $come)))
            ->with(['cantiere:id,nome', 'puntiNota:id,verbale_id,testo'])
            ->orderByDesc('data_verbale')
            ->orderByDesc('id')
            ->limit(self::PER_CATEGORIA)
            ->get()
            ->map(fn (Verbale $v) => [
                'id' => $v->id,
                'titolo' => $v->titolo ?: 'Verbale del '.$v->data_verbale->format('d/m/Y'),
                'dettaglio' => implode(' · ', array_filter([
                    $v->cantiere?->nome,
                    $v->isDiCantiere() ? 'di cantiere' : 'di sopralluogo',
                    $v->data_verbale->format('d/m/Y'),
                    $v->isInviato() ? null : 'bozza',
                ])),
                'estratto' => Testo::estratto($v->contenuto, $termine)
                    ?? Testo::estratto($v->puntiNota->pluck('testo')->implode(' · '), $termine),
                // Si atterra sulla linguetta della sua specie, con il verbale
                // già aperto: è lui che si cercava, non l'elenco.
                'rotta' => 'cantiere',
                'parametri' => ['id' => $v->cantiere_id],
                'query' => [
                    'scheda' => $v->isDiCantiere() ? 'verbali' : 'sicurezza',
                    'verbale' => $v->id,
                ],
            ])
            ->all();
    }

    /**
     * Le lavorazioni si cercano attraverso il cantiere: non hanno permessi
     * propri, quindi la visibilità è quella del cantiere che le contiene.
     */
    private function lavorazioni($utente, string $come): array
    {
        // Anche le lavorazioni seguono l'archivio del loro cantiere.
        $cantieriVisibili = Cantiere::visibiliA($utente)->attivi()->pluck('id');

        return Lavorazione::whereHas('gantt', fn ($q) => $q->whereIn('cantiere_id', $cantieriVisibili))
            ->where('nome', 'like', $come)
            ->with('gantt.cantiere:id,nome')
            ->orderBy('nome')
            ->limit(self::PER_CATEGORIA)
            ->get()
            ->map(fn (Lavorazione $l) => [
                'id' => $l->id,
                'titolo' => $l->nome,
                'dettaglio' => implode(' · ', array_filter([
                    $l->gantt?->cantiere?->nome,
                    $l->gantt?->nome,
                ])),
                // Si atterra sul cantiere, direttamente sulla sua linguetta di
                // pianificazione: la lavorazione non ha una pagina propria.
                'rotta' => 'cantiere',
                'parametri' => ['id' => $l->gantt?->cantiere_id],
                'query' => ['scheda' => 'pianificazione'],
            ])
            ->filter(fn ($r) => $r['parametri']['id'] !== null)
            ->values()
            ->all();
    }
}

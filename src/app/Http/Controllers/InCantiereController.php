<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «Sono in cantiere»: la scelta del cantiere in cui si è arrivati.
 *
 * È una pagina da telefono, aperta in piedi davanti al cancello: deve dire in
 * un colpo d'occhio quali cantieri ci sono, con la loro foto, e per ognuno con
 * che cappello ci si sta — direttore lavori o coordinatore — perché è quello a
 * decidere cosa serve sul posto.
 *
 * Non aggiunge dati: legge quelli che il cantiere ha già. Per questo non ha
 * niente da esportare né da cancellare insieme al cantiere.
 *
 * Mostra solo i cantieri in esecuzione: è lì che si va di persona.
 *
 * Le coordinate del cantiere, se ci sono, escono con il resto: la pagina le
 * confronta con la posizione del telefono e mette davanti il più vicino. Il
 * server la posizione non la vede: non gli serve e non deve tenerla.
 */
class InCantiereController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $utente = $request->user();

        // Le stesse due preferenze della dashboard: i preferiti salgono in
        // cima, gli spenti scendono in fondo. Gli spenti non spariscono, come
        // invece fanno dalla dashboard: lì spegnere vuol dire «non me lo
        // mettere davanti», qui chi apre la pagina è già sul posto, e un
        // cantiere che non si trova è peggio di uno di troppo.
        $preferiti = array_map('intval', (array) $utente->preferenza('cantieri_preferiti', []));
        $spenti = array_map('intval', (array) $utente->preferenza('cantieri_spenti', []));

        $cantieri = Cantiere::visibiliA($utente)
            ->attivi()
            // Solo i cantieri in esecuzione: in progettazione non c'è ancora
            // un cancello davanti a cui stare, e chiusi non ce n'è più.
            ->where('stato', 'esecuzione')
            ->with(['direttoreLavori', 'csp', 'cse', 'rup'])
            ->orderBy('nome')
            ->get()
            ->map(fn (Cantiere $c) => [
                'id' => $c->id,
                'nome' => $c->nome,
                'comune' => $c->comune,
                'indirizzo' => $c->indirizzo,
                // Per metterli in ordine di distanza: il conto lo fa il
                // telefono, così la sua posizione non lascia mai il browser.
                'latitudine' => $c->latitudine,
                'longitudine' => $c->longitudine,
                'foto_versione' => $c->foto_versione,
                'diretto' => $c->direttoDa($utente),
                'coordinato' => $c->coordinatoDa($utente),
                'preferito' => in_array($c->id, $preferiti, true),
                'acceso' => ! in_array($c->id, $spenti, true),
            ])
            ->sortBy(fn (array $c) => [! $c['acceso'], ! $c['preferito']])
            ->values();

        return response()->json($cantieri);
    }
}

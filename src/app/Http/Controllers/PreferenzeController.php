<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Le preferenze personali: come questo utente vuole vedere l'applicazione.
 *
 * Sono di chi le imposta e basta — non c'è niente da condividere e nessun
 * controllo di organizzazione.
 *
 * **Le chiavi valide sono elencate qui**, non accettate come arrivano: una
 * colonna JSON che prende qualunque cosa diventa in fretta un deposito di
 * roba che nessuno sa più se serva, e un posto dove un client può scrivere
 * quanto vuole.
 */
class PreferenzeController extends Controller
{
    /** chiave => regole di validazione del valore. */
    private const AMMESSE = [
        // Nella dashboard: mostrare o no le lavorazioni già scadute e non
        // ancora finite. Chi lavora su piani lunghi le ha sempre lì e le
        // considera rumore; chi segue commesse brevi le vuole in faccia.
        'mostra_lavorazioni_in_ritardo' => ['boolean'],

        // I cantieri che questa persona ha **spento** sulla propria dashboard.
        //
        // Si conservano gli spenti e non gli accesi, e la differenza si vede il
        // giorno in cui qualcuno condivide un cantiere nuovo: con l'elenco
        // degli accesi resterebbe invisibile finché non ci si accorge che
        // manca, cioè quando ormai è tardi. Con gli spenti il valore
        // predefinito è «si vede tutto», e resta scritta solo la scelta di
        // toglierne qualcuno.
        //
        // Gli id restano anche quando quel cantiere sparisce dalla vista — è
        // archiviato, o la condivisione è stata tolta: se un domani torna, torna
        // spento com'era stato lasciato. Il tetto serve solo a impedire che un
        // client scriva lì dentro quanto gli pare.
        'cantieri_spenti' => ['array', 'max:500'],

        // I cantieri che questa persona ha messo fra i preferiti: quelli su cui
        // torna ogni giorno. La dashboard ne fa i collegamenti rapidi.
        //
        // È una preferenza e non una colonna sul cantiere perché il preferito
        // è di chi lo segna: lo stesso cantiere è quello che uno apre dieci
        // volte al giorno e un altro guarda una volta al mese.
        'cantieri_preferiti' => ['array', 'max:500'],

        // I cantieri spenti **sul kanban**. Un elenco suo e non quello della
        // dashboard: la dashboard parla di scadenze e lavorazioni, il kanban
        // del lavoro di scrivania, e un cantiere fermo in cantiere può avere
        // ancora pratiche aperte in studio. Stessa regola degli spenti della
        // dashboard: si conserva chi si toglie, così un cantiere nuovo compare.
        'kanban_cantieri_spenti' => ['array', 'max:500'],

        // Dove si atterra aprendo l'applicazione: la dashboard personale o il
        // kanban dello studio. Chi lavora per lo più alla scrivania parte dalla
        // lavagna; chi segue i cantieri dalla dashboard, che parla anche di
        // scadenze e lavorazioni. Il kanban vale solo con il suo modulo: senza,
        // l'interfaccia torna alla dashboard.
        'pagina_iniziale' => ['string', 'in:dashboard,kanban'],
    ];

    /** Regole per gli elementi delle preferenze che sono elenchi. */
    private const AMMESSI_ELEMENTI = [
        'cantieri_spenti' => ['integer'],
        'cantieri_preferiti' => ['integer'],
        'kanban_cantieri_spenti' => ['integer'],
    ];

    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->preferenze ?? []);
    }

    public function update(Request $request): JsonResponse
    {
        $regole = [];

        foreach (self::AMMESSE as $chiave => $suo) {
            $regole[$chiave] = ['sometimes', ...$suo];
        }

        foreach (self::AMMESSI_ELEMENTI as $chiave => $suo) {
            $regole["{$chiave}.*"] = $suo;
        }

        $dati = $request->validate($regole);

        $utente = $request->user();

        // Merge e non sostituzione: chi cambia una casella non deve azzerare
        // le altre solo perché il suo client non le conosceva.
        $utente->preferenze = array_merge($utente->preferenze ?? [], $dati);
        $utente->save();

        return response()->json($utente->preferenze);
    }
}

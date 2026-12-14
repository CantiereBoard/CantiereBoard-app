<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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

        // Le ore del foglio della giornata: dove comincia e dove finisce la
        // scansione oraria. Chi entra in cantiere alle sette e chi riceve in
        // studio fino a sera non hanno la stessa giornata. La fine dopo
        // l'inizio la controlla `update()`, che vede tutte e due.
        'giornata_inizio' => ['integer', 'min:0', 'max:23'],
        'giornata_fine' => ['integer', 'min:1', 'max:24'],

        // Le schermate in cui questa persona ha **spento** le attività di
        // Nextcloud (e degli altri elenchi CalDAV collegati): la pagina delle
        // mie cose da fare, la dashboard, la giornata, il kanban. Una scelta
        // per schermata, perché sulla lavagna possono essere di troppo e nella
        // giornata servire. Si conservano le spente, come per i cantieri: il
        // valore predefinito è «si vedono».
        'caldav_spento' => ['array', 'max:10'],
    ];

    /** Regole per gli elementi delle preferenze che sono elenchi. */
    private const AMMESSI_ELEMENTI = [
        'cantieri_spenti' => ['integer'],
        'cantieri_preferiti' => ['integer'],
        'kanban_cantieri_spenti' => ['integer'],
        'caldav_spento' => ['string', 'in:pagina,dashboard,giornata,kanban'],
    ];

    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->preferenze ?? []);
    }

    /**
     * I cantieri preferiti col loro nome, per la barra in cima a ogni pagina.
     *
     * Le preferenze conservano solo gli id, e un id resta anche quando il
     * cantiere non si vede più — archiviato, o tolta la condivisione: qui
     * passano solo quelli che questa persona può ancora aprire. Gli spenti
     * della dashboard invece ci sono: spegnere vuol dire «non me lo mettere
     * fra le scadenze», non «non ci voglio più arrivare con un clic».
     */
    public function preferiti(Request $request): JsonResponse
    {
        $utente = $request->user();
        $id = array_map('intval', (array) $utente->preferenza('cantieri_preferiti', []));

        if ($id === []) {
            return response()->json([]);
        }

        return response()->json(
            Cantiere::visibiliA($utente)
                ->attivi()
                ->whereIn('id', $id)
                ->orderBy('nome')
                ->get(['id', 'nome'])
                ->map(fn (Cantiere $c) => ['id' => $c->id, 'nome' => $c->nome])
                ->values()
        );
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

        $inizio = $dati['giornata_inizio'] ?? $utente->preferenza('giornata_inizio', GiornataController::INIZIO_PREDEFINITO);
        $fine = $dati['giornata_fine'] ?? $utente->preferenza('giornata_fine', GiornataController::FINE_PREDEFINITA);

        if ((array_key_exists('giornata_inizio', $dati) || array_key_exists('giornata_fine', $dati)) && (int) $fine <= (int) $inizio) {
            throw ValidationException::withMessages(['giornata_fine' => ['La giornata deve finire dopo che è cominciata.']]);
        }

        // Merge e non sostituzione: chi cambia una casella non deve azzerare
        // le altre solo perché il suo client non le conosceva.
        $utente->preferenze = array_merge($utente->preferenze ?? [], $dati);
        $utente->save();

        return response()->json($utente->preferenze);
    }
}

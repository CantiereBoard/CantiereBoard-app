<?php

namespace App\Http\Controllers;

use App\Models\Tecnico;
use App\Services\FusioneAnagrafica;
use App\Services\MaestranzeSimili;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Le maestranze come insieme: evitare i doppioni, e rimediare a quelli che ci
 * sono già.
 *
 * Imprese, artigiani e tecnici hanno ognuno la sua pagina e il suo controller,
 * perché i loro campi sono diversi. Queste quattro cose invece sono le stesse
 * per tutti e tre — chi scrive un nome non sta pensando a quale delle tre
 * tabelle finirà — e stanno quindi insieme, come la scheda che apre un nome
 * (`SchedaAnagraficaController`).
 *
 * ## I quattro momenti
 *
 * - **`simili`**, mentre si scrive: propone quello che c'è già, perché il modo
 *   più economico di non creare un doppione è trovare l'originale.
 * - **`doppioni`**, prima di salvare: dice «forse è questa» quando il nome è
 *   diverso ma la cosa è la stessa. Avvisa, non impedisce: due ditte che si
 *   chiamano quasi uguale esistono, e un programma che rifiutasse di
 *   registrarle sarebbe un programma che ha sempre ragione per principio.
 * - **`confronto`**, per unire: i due valori di ogni campo, affiancati, perché
 *   chi unisce scelga. Non si decide da soli: fra due partite IVA diverse
 *   indovinare vuol dire scriverne una sbagliata e non dirlo a nessuno.
 * - **`unisci`** e **`sostituisci`**: i due rimedi. Vedi `FusioneAnagrafica`,
 *   che spiega perché sono due.
 *
 * ## Chi può
 *
 * Chi vede l'anagrafica e **può scrivere**. Le anagrafiche sono di tutta
 * l'organizzazione (vedi `VisibileATuttaLOrganizzazione`): non c'è un
 * proprietario a cui riservare l'eliminazione, e chiedere un amministratore per
 * togliere un doppione vorrebbe dire lasciare in giro i doppioni. Quello che
 * protegge non è il ruolo, è il fatto che prima di eliminare si vede scritto
 * cosa si porta via.
 */
class MaestranzeController extends Controller
{
    /**
     * I campi su cui si sceglie quando si unisce, con il nome che hanno a
     * schermo.
     *
     * Non sono tutti i `fillable`: `colore` e `user_id` non sono dati della
     * ditta — uno è una preferenza grafica, l'altro il legame con un account —
     * e metterli in un confronto fra due anagrafiche sarebbe una domanda a cui
     * nessuno sa rispondere.
     */
    private const CAMPI = [
        'comuni' => [
            'partita_iva' => 'Partita IVA',
            'codice_fiscale' => 'Codice fiscale',
            'indirizzo' => 'Indirizzo',
            'comune' => 'Comune',
            'pec' => 'PEC',
            'note' => 'Note',
        ],
        'impresa' => ['ragione_sociale' => 'Ragione sociale'],
        'artigiano' => [
            'nome' => 'Nome',
            'cognome' => 'Cognome',
            'ragione_sociale' => 'Ragione sociale',
        ],
        'tecnico' => [
            'titolo' => 'Titolo',
            'nome' => 'Nome',
            'cognome' => 'Cognome',
            'ruolo' => 'Ruolo',
            'studio' => 'Studio',
            'albo' => 'Albo',
        ],
    ];

    /** Quello che si propone mentre si scrive un nome. */
    public function simili(Request $request, string $tipo, MaestranzeSimili $simili): JsonResponse
    {
        $request->validate(['testo' => ['nullable', 'string', 'max:255']]);

        return response()->json([
            'simili' => $simili->suggerimenti($tipo, (string) $request->query('testo', '')),
        ]);
    }

    /**
     * Quello che potrebbe essere già in anagrafica, prima di salvare.
     *
     * È una lettura, ma arriva in POST: i campi da confrontare sono quelli del
     * modulo — nome, ragione sociale, partita IVA, codice fiscale — e metterli
     * in una query string vorrebbe dire scrivere la partita IVA di una ditta
     * nei log di tutti i proxy di mezzo.
     */
    public function doppioni(Request $request, string $tipo, MaestranzeSimili $simili): JsonResponse
    {
        $dati = $request->validate([
            'ragione_sociale' => ['nullable', 'string', 'max:255'],
            'nome' => ['nullable', 'string', 'max:255'],
            'cognome' => ['nullable', 'string', 'max:255'],
            'partita_iva' => ['nullable', 'string', 'max:50'],
            'codice_fiscale' => ['nullable', 'string', 'max:50'],
            'escludi' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'doppioni' => $simili->doppioni($tipo, $dati, $dati['escludi'] ?? null),
        ]);
    }

    /**
     * Dove compare una maestranza: quello che si legge prima di toglierla.
     *
     * Il conto per tipo di documento serve a `sostituisci`, dove si decide per
     * tipo e non documento per documento: davanti a quaranta allegati, decidere
     * uno per uno vuol dire non decidere.
     */
    public function utilizzo(Request $request, string $tipo, int $id, FusioneAnagrafica $fusione): JsonResponse
    {
        $anagrafica = $this->trova($request, $tipo, $id);

        $utilizzo = $fusione->utilizzo($tipo, $anagrafica);

        return response()->json($utilizzo + ['serve_sostituta' => $fusione->agganciata($utilizzo)]);
    }

    /**
     * I due valori di ogni campo, affiancati, con una proposta.
     *
     * La proposta è quella che non costa niente: dove una delle due è vuota si
     * tiene l'altra — un dato c'è o non c'è, e non è una scelta. Dove sono
     * diverse si propone quella della superstite e si segna `diverge`, che è il
     * campo su cui chi unisce deve posare l'occhio.
     */
    public function confronto(Request $request, string $tipo, int $id, FusioneAnagrafica $fusione): JsonResponse
    {
        $superstite = $this->trova($request, $tipo, $id);

        $request->validate(['con' => ['required', 'integer']]);

        // `different` confronterebbe con un **altro campo** della richiesta, non
        // con questo numero: un confronto fra due id si scrive a mano.
        $altro = (int) $request->query('con');

        abort_if($altro === $id, 422, 'Una scheda non si confronta con se stessa.');

        $assorbita = $this->trova($request, $tipo, $altro);

        $campi = [];

        foreach ($this->campiDi($tipo) as $campo => $etichetta) {
            $mio = $this->valore($superstite->{$campo});
            $suo = $this->valore($assorbita->{$campo});

            $campi[] = [
                'campo' => $campo,
                'etichetta' => $etichetta,
                'superstite' => $mio,
                'assorbita' => $suo,
                'proposta' => $mio ?? $suo,
                'diverge' => $mio !== null && $suo !== null && $mio !== $suo,
            ];
        }

        return response()->json([
            'superstite' => $this->intestazione($tipo, $superstite),
            'assorbita' => $this->intestazione($tipo, $assorbita),
            'campi' => $campi,
            // Cosa si porta dietro quella che sparisce: non si unisce alla
            // cieca, e il numero di documenti o di cantieri è spesso la ragione
            // per cui si decide quale delle due tenere.
            'utilizzo' => $fusione->utilizzo($tipo, $assorbita),
        ]);
    }

    /**
     * Le due schede diventano una: resta `{id}`, con i campi scelti.
     *
     * Contatti, mansioni e documenti si sommano senza chiedere niente: sono
     * della stessa ditta, e una ditta non ha troppi numeri di telefono.
     */
    public function unisci(Request $request, string $tipo, int $id, FusioneAnagrafica $fusione): JsonResponse
    {
        $superstite = $this->trova($request, $tipo, $id, scrittura: true);

        $campiAmmessi = $this->campiDi($tipo);

        // Le regole si scrivono campo per campo invece di usare `campi.*`: il
        // limite è quello della colonna — `note` è un testo lungo, il resto sta
        // in 255 — e un carattere di troppo deve diventare un messaggio, non
        // un errore del database. Con il jolly i due limiti si sommerebbero
        // sullo stesso campo, e vincerebbe il più stretto.
        $regole = ['assorbita_id' => ['required', 'integer'], 'campi' => ['sometimes', 'array']];

        foreach (array_keys($campiAmmessi) as $campo) {
            $regole["campi.{$campo}"] = ['nullable', 'string', $campo === 'note' ? 'max:20000' : 'max:255'];
        }

        $dati = $request->validate($regole);

        // Un campo che questa anagrafica non ha non si ignora in silenzio: chi
        // l'ha mandato crede di averlo scelto.
        $ignoti = array_diff(array_keys($request->input('campi', [])), array_keys($campiAmmessi));

        abort_if($ignoti !== [], 422, 'Campi che questa anagrafica non ha: '.implode(', ', $ignoti).'.');

        abort_if((int) $dati['assorbita_id'] === $id, 422, 'Una maestranza non si unisce a se stessa.');

        $assorbita = $this->trova($request, $tipo, (int) $dati['assorbita_id'], scrittura: true);

        $this->puoSparire($assorbita);

        try {
            $unita = $fusione->unisci($tipo, $assorbita, $superstite, $dati['campi'] ?? []);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->intestazione($tipo, $unita));
    }

    /**
     * Toglie una maestranza lasciando il suo posto a un'altra.
     *
     * In DELETE perché è un'eliminazione, non una creazione: il corpo porta
     * **con cosa** sostituirla e cosa fare dei suoi documenti, ma la cosa che
     * succede è che una scheda sparisce — ed è così che la legge anche il
     * registro delle attività.
     */
    public function sostituisci(Request $request, string $tipo, int $id, FusioneAnagrafica $fusione): JsonResponse
    {
        $assorbita = $this->trova($request, $tipo, $id, scrittura: true);

        $this->puoSparire($assorbita);

        $dati = $request->validate([
            'sostituta_id' => ['nullable', 'integer'],
            // Per tipo di documento, non per documento: `liberi` sono quelli
            // senza un tipo. Quello che non si nomina passa alla sostituta: il
            // silenzio cade dalla parte che si può correggere dopo.
            'documenti' => ['sometimes', 'array'],
            'documenti.*' => [Rule::in(['sposta', 'elimina'])],
        ]);

        abort_if(($dati['sostituta_id'] ?? null) === $id, 422, 'Una maestranza non si sostituisce con se stessa.');

        $sostituta = isset($dati['sostituta_id'])
            ? $this->trova($request, $tipo, (int) $dati['sostituta_id'], scrittura: true)
            : null;

        try {
            $fusione->sostituisciEdElimina($tipo, $assorbita, $sostituta, $dati['documenti'] ?? []);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(null, 204);
    }

    // --- I pezzi ------------------------------------------------------------

    /**
     * La scheda che sta per sparire, se può sparire.
     *
     * Un tecnico che rispecchia un accesso al gestionale non si elimina da qui:
     * la sua scheda nasce dall'account, e al prossimo giro tornerebbe comunque
     * — con il risultato di aver spostato i suoi incarichi su un altro e di
     * ritrovarsi la scheda vuota. È la stessa regola di
     * `TecnicoController::destroy`, e vale anche quando l'eliminazione si
     * chiama «unisci».
     */
    private function puoSparire(Model $anagrafica): void
    {
        if ($anagrafica instanceof Tecnico && $anagrafica->isInterno()) {
            abort(422, "Questo tecnico è una persona dello studio: la sua scheda segue il suo accesso, e non può essere quella che sparisce. Unisci nell'altro verso, oppure archiviala.");
        }
    }

    /**
     * L'anagrafica, se chi chiede la può vedere — e toccare, quando serve.
     *
     * Lo scope sul tenant è già addosso alla query: una maestranza di un altro
     * studio qui non esiste proprio, e `findOrFail` risponde 404 come per un id
     * inventato.
     */
    private function trova(Request $request, string $tipo, int $id, bool $scrittura = false): Model
    {
        abort_unless(in_array($tipo, FusioneAnagrafica::specie(), true), 404);

        if ($scrittura) {
            abort_unless($request->user()->puoScrivere(), 403, 'Non hai il permesso di modificare le anagrafiche.');
        }

        $anagrafica = FusioneAnagrafica::classe($tipo)::findOrFail($id);

        abort_unless($anagrafica->isVisibleTo($request->user()), 403, 'Anagrafica non accessibile.');

        return $anagrafica;
    }

    /** @return array<string, string> */
    private function campiDi(string $tipo): array
    {
        return self::CAMPI[$tipo] + self::CAMPI['comuni'];
    }

    /** Il vuoto scritto a mano e il vuoto vero sono la stessa cosa. */
    private function valore(mixed $grezzo): ?string
    {
        $valore = trim((string) $grezzo);

        return $valore === '' ? null : $valore;
    }

    /** @return array<string, mixed> */
    private function intestazione(string $tipo, Model $a): array
    {
        return [
            'tipo' => $tipo,
            'id' => $a->getKey(),
            'etichetta' => $a->etichetta(),
            'archiviato' => $a->isArchiviato(),
        ];
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Disegno;
use App\Models\GruppoLivelli;
use App\Models\LinkDisegno;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I link in sola lettura a una tavola.
 *
 * Due metà che non si parlano: quella dello studio — creare, elencare,
 * cambiare, revocare — dietro l'accesso e il modulo, e quella di chi riceve il
 * link, pubblica, che conosce solo il token. Stanno nello stesso controller
 * perché sono le due facce della stessa riga, e chi cambia la forma dello stato
 * deve vedere tutte e due le parti che la leggono.
 *
 * ## Il link segue la tavola
 *
 * Chi riceve il link vede gli appunti **come sono adesso** (il link ne tiene
 * gli id, non una copia) e, se il link segue l'ultima versione, la revisione
 * appena caricata. Quello che il link fissa è la scelta di chi lo manda:
 * quale versione, quali livelli, quali fogli, dove guardare — e quali livelli
 * chi riceve può accendere e spegnere da sé, gli «interruttori», e se può
 * misurare. E anche
 * quella si cambia, da `update()`, senza mandare un indirizzo nuovo.
 *
 * ## Cosa esce dalla pagina pubblica, e cosa no
 *
 * Esce la tavola (il file della versione scelta), il suo nome, il nome del
 * cantiere, l'unità e la calibrazione — senza, il metro parlerebbe in «unità
 * di disegno» — i fogli scelti con i loro tratti, e lo stato.
 *
 * Non escono, e non è una dimenticanza: gli id del disegno, del cantiere e dei
 * fogli, che sono riferimenti a un archivio che chi guarda non deve sapere che
 * esiste; chi ha caricato la tavola, chi ha scritto i fogli e chi ha creato il
 * link; gli altri fogli, i gruppi e le inquadrature, che sono il modo in cui
 * lo studio lavora sulla tavola; il file originale di un DWG, che chi riceve
 * un link da guardare non ha chiesto.
 */
class LinkDisegnoController extends Controller
{
    /** Quanti fogli di appunti può mostrare un link. */
    private const FOGLI_MASSIMI = 100;

    /**
     * Quanti livelli chi riceve il link può accendere e spegnere. Sono
     * pulsanti sopra la tavola, su un telefono: oltre una ventina non sono più
     * interruttori ma il pannello dei livelli, e il link smette di dire
     * «guarda questo».
     */
    public const INTERRUTTORI_MASSIMI = 20;

    /** Quanto può essere lungo il nome di un interruttore. */
    public const ETICHETTA_MASSIMA = 40;

    // --- Dentro lo studio ---------------------------------------------------

    /** I link attivi su una tavola, dal più recente. */
    public function index(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');

        return response()->json(
            $disegno->link()->with('utente:id,name')->latest()->latest('id')->get()
        );
    }

    /**
     * Crea un link con quello che si sta guardando adesso.
     *
     * Lo stato lo manda il browser: è lui che sa cosa è acceso e dove si sta
     * guardando.
     */
    public function store(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');
        // Un temporaneo sparisce da solo dopo un giorno: un link che smette di
        // funzionare domattina è peggio di nessun link.
        abort_if($disegno->temporaneo, 422, 'Questa tavola è aperta solo per guardarla: tienila fra quelle del cantiere prima di condividerla.');

        $data = $this->valida($request, $disegno, nuovo: true);

        $link = $disegno->link()->create([
            'user_id' => $request->user()->id,
            'token' => LinkDisegno::nuovoToken(),
            'nome' => $data['nome'] ?? null,
            'versione' => $data['versione'] ?? null,
            'stato' => $this->stato($data['stato']),
            'lucidi' => $this->lucidi($disegno, $data['lucidi']),
            'interruttori' => $interruttori = $this->interruttori($data['interruttori'] ?? []),
            'etichette' => $this->etichette($data['etichette'] ?? [], $interruttori),
            'misura' => (bool) ($data['misura'] ?? false),
        ]);

        return response()->json($link->load('utente:id,name'), 201);
    }

    /**
     * Cambia quello che il link mostra: il nome, la versione, gli interruttori,
     * oppure livelli, inquadratura e fogli tutti insieme («come vedo adesso»).
     *
     * Ogni parte è facoltativa perché arrivano da gesti diversi — la versione
     * da un elenco a tendina, lo stato da un pulsante — e chi manda l'una non
     * deve rimandare l'altra. L'indirizzo non cambia: chi l'ha ricevuto vede
     * la tavola nuova alla prossima apertura, o subito se ha la pagina aperta.
     */
    public function update(Request $request, LinkDisegno $link): JsonResponse
    {
        abort_unless($link->userCanWrite($request->user()), 403, 'Link non accessibile.');

        $disegno = $link->disegno;
        $data = $this->valida($request, $disegno, nuovo: false);

        if (array_key_exists('nome', $data)) {
            $link->nome = $data['nome'];
        }
        if (array_key_exists('versione', $data)) {
            $link->versione = $data['versione'];
        }
        if (isset($data['stato'])) {
            $link->stato = $this->stato($data['stato']);
        }
        if (isset($data['lucidi'])) {
            $link->lucidi = $this->lucidi($disegno, $data['lucidi']);
        }
        if (array_key_exists('interruttori', $data)) {
            $link->interruttori = $this->interruttori($data['interruttori'] ?? []);
        }
        // I nomi seguono gli interruttori: chi ne toglie uno ne perde anche il
        // nome, e chi cambia solo gli interruttori tiene quelli che restano.
        if (array_key_exists('etichette', $data) || array_key_exists('interruttori', $data)) {
            $link->etichette = $this->etichette(
                array_key_exists('etichette', $data) ? ($data['etichette'] ?? []) : ($link->etichette ?? []),
                $link->interruttori,
            );
        }
        if (array_key_exists('misura', $data)) {
            $link->misura = (bool) $data['misura'];
        }

        // Anche senza cambiamenti veri l'ora si sposta: è la firma con cui la
        // pagina aperta si accorge che deve ricaricare.
        $link->touch();

        return response()->json($link->load('utente:id,name'));
    }

    /** Revocare è cancellare: un link revocato non torna. */
    public function destroy(Request $request, LinkDisegno $link): JsonResponse
    {
        abort_unless($link->userCanWrite($request->user()), 403, 'Link non accessibile.');

        $link->delete();

        return response()->json(null, 204);
    }

    // --- Per chi ha il link -------------------------------------------------

    public function pubblico(string $token): JsonResponse
    {
        $link = $this->link($token);
        $disegno = $link->disegno;
        $versione = $this->versione($link);

        // I fogli scelti che esistono ancora, come sono adesso. Nell'ordine
        // del disegno, che è dal più recente.
        $lucidi = $disegno->lucidi()->whereIn('id', $link->lucidi ?? [])->get();

        return response()->json([
            'cantiere' => ['nome' => $disegno->cantiere->nome],
            'disegno' => [
                'nome' => $disegno->nome,
                'formato' => $versione->formato,
                // Lo stato dei livelli nel file della versione mostrata: è
                // quello che vale per i livelli che il link non nomina.
                'layers' => $versione->layers,
                'unita' => $disegno->unita,
                'calibrazione' => $disegno->calibrazione,
                // L'id è solo una chiave, in ordine: non è quello del lucido.
                'lucidi' => $lucidi->values()->map(fn ($l, int $i) => [
                    'id' => $i + 1,
                    'nome' => $l->nome,
                    'tratti' => $l->tratti,
                    'updated_at' => $l->updated_at,
                ])->all(),
            ],
            'versione' => [
                'numero' => $versione === $disegno ? $disegno->versione : $versione->numero,
                'del' => $versione === $disegno ? ($disegno->versione_del ?? $disegno->created_at) : $versione->caricata_il,
                'ultima' => $versione === $disegno,
                'segue_ultima' => $link->versione === null,
            ],
            'stato' => $link->stato,
            // I livelli che chi guarda può accendere e spegnere. Quelli che la
            // versione mostrata non ha li scarta la pagina, che i livelli li
            // legge dal file.
            'interruttori' => $link->interruttori ?? [],
            // Il nome da mostrare sui pulsanti, dove chi manda l'ha cambiato.
            'etichette' => $link->etichette ?? [],
            // Se c'è il pulsante del metro.
            'misura' => (bool) $link->misura,
            'firma' => $this->firma($link, $disegno, $lucidi),
        ]);
    }

    /**
     * Il file che il visualizzatore legge: il DXF derivato, o il PDF, della
     * versione scelta.
     *
     * Lo stesso file delle rotte interne, per la stessa ragione: il disco
     * `public` è raggiungibile dal web, e passare da qui vuol dire che un link
     * revocato chiude anche il file.
     */
    public function file(string $token): StreamedResponse
    {
        return DisegnoController::rispondiVista($this->versione($this->link($token)), [
            // Dietro c'è un token, e il file cambia con le versioni: niente
            // copie, né condivise né del browser.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Il link, se vale ancora.
     *
     * Spento come se non esistesse — 404 e non 403 — in tutti i casi in cui la
     * tavola non si deve più vedere: link revocato, cantiere archiviato, studio
     * sospeso, modulo spento (vedi `Cantiere::pubblicabile()`). Chi ha in mano
     * un link vecchio non deve poter distinguere un cantiere chiuso da un
     * indirizzo sbagliato.
     */
    private function link(string $token): LinkDisegno
    {
        $link = LinkDisegno::where('token', $token)->with('disegno.cantiere')->first();

        abort_if(
            $link === null
                || $link->disegno === null
                || $link->disegno->temporaneo
                || ! $link->disegno->cantiere?->pubblicabile('disegni'),
            404,
            'Questo link non è attivo.'
        );

        return $link;
    }

    /**
     * La versione da mostrare. Una versione eliminata non spegne il link: si
     * torna all'ultima, che è comunque la tavola (vedi `eliminaVersione`, che
     * di solito ha già rimesso il link a seguire l'ultima).
     */
    private function versione(LinkDisegno $link)
    {
        return $link->disegno->versioneNumero($link->versione) ?? $link->disegno;
    }

    /**
     * Un'impronta di quello che la pagina mostra: cambia se cambia il link, la
     * versione, un foglio scelto, l'unità o la calibrazione. La pagina aperta
     * la richiede ogni tanto, e quando cambia propone di ricaricare.
     */
    private function firma(LinkDisegno $link, Disegno $disegno, $lucidi): string
    {
        return substr(md5(json_encode([
            $link->updated_at?->toIso8601String(),
            $link->versione,
            $disegno->versione,
            $disegno->unita,
            $disegno->calibrazione,
            $lucidi->map(fn ($l) => [$l->id, $l->updated_at?->toIso8601String()])->all(),
        ])), 0, 16);
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request, Disegno $disegno, bool $nuovo): array
    {
        $richiesto = $nuovo ? 'required' : 'sometimes';

        $data = $request->validate([
            'nome' => ['sometimes', 'nullable', 'string', 'max:60'],
            // Null: segue l'ultima versione.
            'versione' => ['sometimes', 'nullable', 'integer', 'min:1'],

            'stato' => [$richiesto, 'array'],
            // Accesi e spenti: un livello che non compare in nessuno dei due
            // prende lo stato del file (vedi la migrazione).
            'stato.accesi' => ['present_with:stato', 'array'],
            'stato.accesi.*' => ['string', 'max:255'],
            'stato.spenti' => ['present_with:stato', 'array'],
            'stato.spenti.*' => ['string', 'max:255'],
            'stato.trasparenze' => ['nullable', 'array'],
            'stato.trasparenze.*' => ['integer', 'min:0', 'max:'.GruppoLivelli::TRASPARENZA_MASSIMA],
            'stato.colori' => ['required_with:stato', Rule::in(GruppoLivelli::COLORI)],
            'stato.livelli_a_colori' => ['nullable', 'array'],
            'stato.livelli_a_colori.*' => ['string', 'max:255'],
            // Il rettangolo inquadrato, in coordinate del disegno.
            'stato.vista' => ['required_with:stato', 'array'],
            'stato.vista.min_x' => ['required_with:stato', 'numeric'],
            'stato.vista.min_y' => ['required_with:stato', 'numeric'],
            'stato.vista.max_x' => ['required_with:stato', 'numeric', 'gt:stato.vista.min_x'],
            'stato.vista.max_y' => ['required_with:stato', 'numeric', 'gt:stato.vista.min_y'],

            // Gli id dei fogli salvati da mostrare.
            // `present` e non `required`, che rifiuterebbe un elenco vuoto: un
            // link senza appunti è un link come un altro.
            'lucidi' => [$nuovo ? 'present' : 'sometimes', 'array', 'max:'.self::FOGLI_MASSIMI],
            'lucidi.*' => ['integer'],

            // I nomi dei livelli che chi riceve può accendere e spegnere.
            'interruttori' => ['sometimes', 'nullable', 'array', 'max:'.self::INTERRUTTORI_MASSIMI],
            'interruttori.*' => ['string', 'max:255'],
            // Il nome con cui chi riceve vede un interruttore. Corto: sta su un
            // pulsante di una riga, su un telefono.
            'etichette' => ['sometimes', 'nullable', 'array', 'max:'.self::INTERRUTTORI_MASSIMI],
            'etichette.*.livello' => ['required', 'string', 'max:255'],
            'etichette.*.nome' => ['nullable', 'string', 'max:'.self::ETICHETTA_MASSIMA],
            // Se chi riceve può misurare.
            'misura' => ['sometimes', 'boolean'],
        ], [
            'etichette.*.nome.max' => 'Il nome di un pulsante sta in '.self::ETICHETTA_MASSIMA.' caratteri.',
            'interruttori.max' => 'Al massimo '.self::INTERRUTTORI_MASSIMI.' livelli da accendere e spegnere.',
            'stato.vista.max_x.gt' => 'L\'inquadratura è vuota.',
            'stato.vista.max_y.gt' => 'L\'inquadratura è vuota.',
        ]);

        if (($data['versione'] ?? null) !== null && $disegno->versioneNumero((int) $data['versione']) === null) {
            throw ValidationException::withMessages(['versione' => 'Questa versione della tavola non c\'è.']);
        }

        return $data;
    }

    /**
     * Lo stato nella forma in cui si conserva: solo le chiavi note, i numeri
     * come numeri e le trasparenze a zero tolte, come nei gruppi.
     *
     * @param  array<string, mixed>  $stato
     * @return array<string, mixed>
     */
    private function stato(array $stato): array
    {
        // La chiave come stringa e non `is_string`: il livello «0», che c'è
        // in ogni DXF, arriva a PHP come chiave intera, e scartarlo vorrebbe
        // dire perdere proprio la trasparenza del livello più comune.
        $trasparenze = array_filter(
            $stato['trasparenze'] ?? [],
            fn ($valore, $livello) => $valore > 0 && mb_strlen((string) $livello) <= 255,
            ARRAY_FILTER_USE_BOTH,
        );

        return [
            'accesi' => array_values(array_unique($stato['accesi'])),
            'spenti' => array_values(array_unique($stato['spenti'])),
            'trasparenze' => array_map('intval', $trasparenze) ?: null,
            'colori' => $stato['colori'],
            'livelli_a_colori' => array_values(array_unique($stato['livelli_a_colori'] ?? [])) ?: null,
            'vista' => [
                'min_x' => (float) $stato['vista']['min_x'],
                'min_y' => (float) $stato['vista']['min_y'],
                'max_x' => (float) $stato['vista']['max_x'],
                'max_y' => (float) $stato['vista']['max_y'],
            ],
        ];
    }

    /**
     * Solo i fogli di questa tavola: un id indovinato non deve portare nel
     * link gli appunti di un'altra.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function lucidi(Disegno $disegno, array $ids): array
    {
        return $disegno->lucidi()->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Gli interruttori nella forma in cui si conservano: una volta sola
     * ciascuno, nell'ordine scelto, e null se non ce ne sono.
     *
     * @param  list<string>  $nomi
     * @return list<string>|null
     */
    private function interruttori(array $nomi): ?array
    {
        return array_values(array_unique(array_map('strval', $nomi))) ?: null;
    }

    /**
     * I nomi degli interruttori nella forma in cui si conservano: solo per i
     * livelli che sono davvero interruttori, uno per livello, nell'ordine
     * degli interruttori, senza quelli vuoti o uguali al nome del livello.
     * Null se non ne resta nessuno.
     *
     * @param  list<array{livello: string, nome: ?string}>  $etichette
     * @param  list<string>|null  $interruttori
     * @return list<array{livello: string, nome: string}>|null
     */
    private function etichette(array $etichette, ?array $interruttori): ?array
    {
        $perLivello = [];

        foreach ($etichette as $e) {
            $livello = (string) ($e['livello'] ?? '');
            $nome = trim((string) ($e['nome'] ?? ''));

            if ($nome !== '' && $nome !== $livello) {
                $perLivello[$livello] = $nome;
            }
        }

        $risultato = [];

        foreach ($interruttori ?? [] as $livello) {
            if (isset($perLivello[$livello])) {
                $risultato[] = ['livello' => (string) $livello, 'nome' => $perLivello[$livello]];
            }
        }

        return $risultato ?: null;
    }
}

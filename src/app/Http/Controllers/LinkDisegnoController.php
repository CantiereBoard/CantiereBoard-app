<?php

namespace App\Http\Controllers;

use App\Models\Disegno;
use App\Models\GruppoLivelli;
use App\Models\LinkDisegno;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I link in sola lettura a una tavola.
 *
 * Due metà che non si parlano: quella dello studio — creare, elencare,
 * revocare — dietro l'accesso e il modulo, e quella di chi riceve il link,
 * pubblica, che conosce solo il token. Stanno nello stesso controller perché
 * sono le due facce della stessa riga, e chi cambia la forma dello stato deve
 * vedere tutte e due le parti che la leggono.
 *
 * ## Cosa esce dalla pagina pubblica, e cosa no
 *
 * Esce la tavola (il file che il visualizzatore legge), il suo nome, il nome
 * del cantiere, l'unità e la calibrazione — senza, il metro parlerebbe in
 * «unità di disegno» — e lo stato fotografato alla condivisione.
 *
 * Non escono, e non è una dimenticanza: l'id del disegno e del cantiere, che
 * sono riferimenti a un archivio che chi guarda non deve sapere che esiste;
 * chi ha caricato la tavola e chi ha creato il link; gli altri fogli di
 * appunti, i gruppi e le inquadrature, che sono il modo in cui lo studio
 * lavora sulla tavola; il file originale di un DWG, che chi riceve un link da
 * guardare non ha chiesto e che il mittente non ha scelto di mandare.
 */
class LinkDisegnoController extends Controller
{
    /** Quanti fogli di appunti può portarsi dietro un link. */
    private const FOGLI_MASSIMI = 50;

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
     * Crea un link con lo stato che si sta guardando adesso.
     *
     * Lo stato lo manda il browser, come per l'immagine e per il PDF degli
     * appunti: è lui che sa cosa è acceso e dove si sta guardando, e il foglio
     * di sessione esiste solo lì.
     */
    public function store(Request $request, Disegno $disegno): JsonResponse
    {
        abort_unless($disegno->userCanWrite($request->user()), 403, 'Disegno non accessibile in scrittura.');
        // Un temporaneo sparisce da solo dopo un giorno: un link che smette di
        // funzionare domattina è peggio di nessun link.
        abort_if($disegno->temporaneo, 422, 'Questa tavola è aperta solo per guardarla: tienila fra quelle del cantiere prima di condividerla.');

        $data = $this->valida($request);

        $link = $disegno->link()->create([
            'user_id' => $request->user()->id,
            'token' => LinkDisegno::nuovoToken(),
            'nome' => $data['nome'] ?? null,
            'stato' => $this->stato($data['stato']),
            'fogli' => array_map(fn (array $f) => [
                'nome' => $f['nome'],
                'tratti' => array_map(fn (array $t) => [
                    'colore' => $t['colore'],
                    'spessore' => (float) $t['spessore'],
                    'punti' => array_map('floatval', $t['punti']),
                ], $f['tratti']),
            ], $data['fogli']),
        ]);

        return response()->json($link->load('utente:id,name'), 201);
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

        return response()->json([
            'cantiere' => ['nome' => $disegno->cantiere->nome],
            'disegno' => [
                'nome' => $disegno->nome,
                'formato' => $disegno->formato,
                'unita' => $disegno->unita,
                'calibrazione' => $disegno->calibrazione,
                // Gli appunti nella forma dei lucidi, così il visualizzatore li
                // disegna con la strada di sempre. L'id è solo una chiave.
                'lucidi' => collect($link->fogli ?? [])
                    ->values()
                    ->map(fn (array $f, int $i) => ['id' => $i + 1, 'nome' => $f['nome'], 'tratti' => $f['tratti']])
                    ->all(),
            ],
            'stato' => $link->stato,
        ]);
    }

    /**
     * Il file che il visualizzatore legge: il DXF derivato, o il PDF.
     *
     * Lo stesso file delle rotte interne, per la stessa ragione: il disco
     * `public` è raggiungibile dal web, e passare da qui vuol dire che un link
     * revocato chiude anche il file.
     */
    public function file(string $token): StreamedResponse
    {
        $disegno = $this->link($token)->disegno;
        $percorso = $disegno->ePdf() ? $disegno->file_path : $disegno->dxf_path;

        abort_unless($percorso && Storage::disk('public')->exists($percorso), 404, 'Disegno non trovato.');

        return Storage::disk('public')->response($percorso, null, [
            'Content-Type' => $disegno->ePdf() ? 'application/pdf' : 'application/dxf',
            // Dietro c'è un token: una cache condivisa non deve tenerne copia.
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
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        return $request->validate([
            'nome' => ['nullable', 'string', 'max:60'],

            'stato' => ['required', 'array'],
            // I livelli accesi: la stessa forma di un gruppo.
            'stato.livelli' => ['present', 'array'],
            'stato.livelli.*' => ['string', 'max:255'],
            'stato.trasparenze' => ['nullable', 'array'],
            'stato.trasparenze.*' => ['integer', 'min:0', 'max:'.GruppoLivelli::TRASPARENZA_MASSIMA],
            'stato.colori' => ['required', Rule::in(GruppoLivelli::COLORI)],
            'stato.livelli_a_colori' => ['nullable', 'array'],
            'stato.livelli_a_colori.*' => ['string', 'max:255'],
            // Il rettangolo inquadrato, in coordinate del disegno.
            'stato.vista' => ['required', 'array'],
            'stato.vista.min_x' => ['required', 'numeric'],
            'stato.vista.min_y' => ['required', 'numeric'],
            'stato.vista.max_x' => ['required', 'numeric', 'gt:stato.vista.min_x'],
            'stato.vista.max_y' => ['required', 'numeric', 'gt:stato.vista.min_y'],

            // Gli appunti accesi, con gli stessi limiti di un lucido.
            'fogli' => ['present', 'array', 'max:'.self::FOGLI_MASSIMI],
            'fogli.*.nome' => ['required', 'string', 'max:60'],
            'fogli.*.tratti' => ['present', 'array', 'max:5000'],
            'fogli.*.tratti.*.colore' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'fogli.*.tratti.*.spessore' => ['required', 'numeric', 'gt:0'],
            'fogli.*.tratti.*.punti' => ['required', 'array', 'min:2', 'max:20000'],
            'fogli.*.tratti.*.punti.*' => ['numeric'],
        ], [
            'stato.vista.max_x.gt' => 'L\'inquadratura è vuota.',
            'stato.vista.max_y.gt' => 'L\'inquadratura è vuota.',
            'fogli.*.tratti.*.colore.regex' => 'Il colore di un tratto non è uno di quelli della penna.',
        ]);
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
            'livelli' => array_values(array_unique($stato['livelli'])),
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
}

<?php

namespace App\Http\Controllers;

use App\Models\TestoStudioSicurezza;
use App\Models\VoceLibreria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * La libreria dello studio per il PSC e il fascicolo: le lavorazioni e gli
 * interventi tipo, i testi ricorrenti, le misure di ciascun rischio.
 *
 * La modifica chi ha il modulo, non solo l'amministratore. Non è un elenco di
 * configurazione come le mansioni, che si rovinano se ognuno le allunga per
 * conto suo: è il lavoro dei coordinatori dello studio, che lo scrivono e lo
 * correggono mentre fanno i piani. Toglierglielo vorrebbe dire che le
 * correzioni restano nei singoli cantieri.
 */
class LibreriaSicurezzaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $studio = $this->testi($request)->pluck('testo', 'chiave');

        $testi = [];
        foreach (config('psc.documenti') as $documento => $definizione) {
            foreach ($definizione['capitoli'] as $capitolo) {
                foreach ($capitolo['sezioni'] ?? [] as $chiave => $sezione) {
                    // Le sezioni «specifico» non hanno un testo comune: sono
                    // proprio quelle che si scrivono cantiere per cantiere.
                    if ($sezione['tipo'] === 'specifico') {
                        continue;
                    }
                    $testi[] = [
                        'chiave' => "{$documento}.{$chiave}",
                        'documento' => $documento,
                        'capitolo' => $capitolo['titolo'],
                        'titolo' => $sezione['titolo'],
                        'tipo' => $sezione['tipo'],
                        'domanda' => $sezione['domanda'] ?? null,
                        'catalogo' => $sezione['testo'] ?? '',
                        'studio' => $studio["{$documento}.{$chiave}"] ?? null,
                    ];
                }
            }
        }

        $rischi = collect(config('psc.rischi'))->map(fn ($r, $k) => [
            'chiave' => $k,
            'nome' => $r['nome'],
            'catalogo' => $r['misure'],
            'studio' => $studio["rischio.{$k}"] ?? null,
        ])->values();

        return response()->json([
            'voci' => $this->voci($request)->with('creatore:id,name')->orderBy('tipo')->orderBy('categoria')->orderBy('nome')->get(),
            'testi' => $testi,
            'rischi' => $rischi,
            'stime' => config('psc.stime'),
            'campi_voce' => config('psc.campi_voce'),
            'etichetta_misure' => config('psc.etichetta_misure'),
            'documenti' => collect(config('psc.documenti'))->map(fn ($d) => ['nome' => $d['nome'], 'sigla' => $d['sigla'], 'voce' => $d['voce'], 'voci' => $d['voci']]),
        ]);
    }

    public function storeVoce(Request $request): JsonResponse
    {
        $data = $this->valida($request, nuova: true);
        $voce = VoceLibreria::create($data + [
            'organization_id' => $request->user()->organization_id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json($voce->load('creatore:id,name'), 201);
    }

    public function updateVoce(Request $request, VoceLibreria $voce): JsonResponse
    {
        $this->delloStudio($request, $voce);
        $voce->update($this->valida($request, nuova: false, tipo: $voce->tipo));

        return response()->json($voce->load('creatore:id,name'));
    }

    /**
     * Le copie nei cantieri restano: sono dei cantieri. Perdono solo il
     * ricordo di dove venivano (nullOnDelete sulla foreign key).
     */
    public function destroyVoce(Request $request, VoceLibreria $voce): JsonResponse
    {
        $this->delloStudio($request, $voce);
        $voce->delete();

        return response()->json(null, 204);
    }

    public const FORMATO = 'cantiereboard-libreria-sicurezza';

    /**
     * Le voci della libreria in un file JSON, da tenere da parte o da portare
     * in un altro studio. Solo le voci: i testi riscritti sono legati allo
     * scheletro del documento e lo studio li ha già.
     */
    public function esporta(Request $request): JsonResponse
    {
        $voci = $this->voci($request)->orderBy('tipo')->orderBy('categoria')->orderBy('nome')->get()
            ->map(fn (VoceLibreria $v) => $v->only(['tipo', 'categoria', 'nome', 'descrizione', 'rischi', 'altri_rischi', 'misure', 'campi']));

        return response()->json(
            ['formato' => self::FORMATO, 'versione' => 1, 'voci' => $voci],
            200,
            ['Content-Disposition' => 'attachment; filename="libreria-sicurezza.json"'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Aggiunge alla libreria le voci di un file esportato.
     *
     * **Solo aggiunte**: una voce che lo studio ha già — stessa specie, stesso
     * nome a meno di maiuscole e spazi — resta com'è, anche se il file ne porta
     * una versione diversa. La libreria è il lavoro dei coordinatori, e un
     * import non deve riscrivere una voce corretta a mano; chi vuole quella del
     * file elimina la propria e importa di nuovo. Così importare due volte lo
     * stesso file non fa doppioni.
     *
     * Rischi e campi passano dalla stessa pulizia delle voci scritte a mano:
     * una chiave che il catalogo non conosce si perde invece di finire nel
     * database.
     */
    public function importa(Request $request): JsonResponse
    {
        $request->validate([
            'voci' => ['required', 'array', 'max:2000'],
            'voci.*' => ['array'],
        ]);

        $chiave = fn (string $tipo, string $nome) => $tipo.'|'.Str::of($nome)->squish()->lower();
        $presenti = $this->voci($request)->get(['tipo', 'nome'])
            ->mapWithKeys(fn ($v) => [$chiave($v->tipo, $v->nome) => true])->all();

        $tipi = array_keys(config('psc.documenti'));
        $aggiunte = [];
        $saltate = 0;

        foreach ($request->input('voci') as $voce) {
            $tipo = $voce['tipo'] ?? null;
            $nome = Str::of((string) ($voce['nome'] ?? ''))->squish()->limit(255, '')->toString();

            if (! in_array($tipo, $tipi, true) || $nome === '' || isset($presenti[$chiave($tipo, $nome)])) {
                $saltate++;

                continue;
            }

            $testo = fn (string $campo, int $max) => is_string($voce[$campo] ?? null) && trim($voce[$campo]) !== ''
                ? Str::limit(trim($voce[$campo]), $max, '')
                : null;

            $data = PianoSicurezzaController::pulisciVoce([
                'tipo' => $tipo,
                'categoria' => Str::of((string) ($voce['categoria'] ?? ''))->squish()->limit(80, '')->toString() ?: null,
                'nome' => $nome,
                'descrizione' => $testo('descrizione', 20000),
                'rischi' => is_array($voce['rischi'] ?? null) ? $voce['rischi'] : null,
                'altri_rischi' => $testo('altri_rischi', 20000),
                'misure' => $testo('misure', 50000),
                'campi' => is_array($voce['campi'] ?? null) ? $voce['campi'] : null,
            ], $tipo);

            $aggiunte[] = VoceLibreria::create($data + [
                'organization_id' => $request->user()->organization_id,
                'created_by' => $request->user()->id,
            ])->load('creatore:id,name');
            $presenti[$chiave($tipo, $nome)] = true;
        }

        return response()->json(['aggiunte' => $aggiunte, 'saltate' => $saltate]);
    }

    /** Il testo dello studio per una sezione o un rischio; vuoto torna al catalogo. */
    public function aggiornaTesto(Request $request, string $chiave): JsonResponse
    {
        abort_unless($this->chiaveNota($chiave), 404);

        $testo = trim((string) $request->validate(['testo' => ['present', 'nullable', 'string', 'max:50000']])['testo']);

        if ($testo === '') {
            $this->testi($request)->where('chiave', $chiave)->delete();
        } else {
            $this->testi($request)->updateOrCreate(
                ['organization_id' => $request->user()->organization_id, 'chiave' => $chiave],
                ['testo' => $testo],
            );
        }

        return response()->json(['chiave' => $chiave, 'studio' => $testo === '' ? null : $testo]);
    }

    /**
     * La libreria è quella dello studio di chi guarda, anche per il
     * superadmin: lo scope sul tenant lui lo attraversa, e qui mescolerebbe le
     * librerie di tutti — e riscriverebbe il testo di un altro studio.
     */
    private function voci(Request $request)
    {
        return VoceLibreria::withoutGlobalScopes()->where('organization_id', $request->user()->organization_id);
    }

    private function testi(Request $request)
    {
        return TestoStudioSicurezza::withoutGlobalScopes()->where('organization_id', $request->user()->organization_id);
    }

    private function delloStudio(Request $request, VoceLibreria $voce): void
    {
        abort_unless($voce->organization_id === $request->user()->organization_id, 404);
    }

    private function chiaveNota(string $chiave): bool
    {
        [$parte, $resto] = array_pad(explode('.', $chiave, 2), 2, null);

        if ($parte === 'rischio') {
            return array_key_exists((string) $resto, config('psc.rischi'));
        }

        foreach (config("psc.documenti.{$parte}.capitoli", []) as $capitolo) {
            $sezione = $capitolo['sezioni'][$resto] ?? null;
            if ($sezione !== null && $sezione['tipo'] !== 'specifico') {
                return true;
            }
        }

        return false;
    }

    private function valida(Request $request, bool $nuova, ?string $tipo = null): array
    {
        $data = $request->validate([
            'tipo' => [$nuova ? 'required' : 'prohibited', Rule::in(array_keys(config('psc.documenti')))],
            'categoria' => ['sometimes', 'nullable', 'string', 'max:80'],
            'nome' => [$nuova ? 'required' : 'sometimes', 'string', 'max:255'],
            'descrizione' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'rischi' => ['sometimes', 'nullable', 'array'],
            'altri_rischi' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'misure' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'campi' => ['sometimes', 'nullable', 'array'],
        ]);

        if (array_key_exists('categoria', $data)) {
            $data['categoria'] = Str::of((string) $data['categoria'])->squish()->toString() ?: null;
        }

        return PianoSicurezzaController::pulisciVoce($data, $tipo ?? $data['tipo']);
    }
}

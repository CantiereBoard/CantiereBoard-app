<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\SpazioOccupato;
use App\Support\Moduli;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Gestione delle organizzazioni: il pannello di provisioning del SaaS.
 *
 * Riservato al superadmin, perché è l'unico ruolo che amministra
 * l'installazione invece di un tenant. Prima esisteva solo da riga di comando
 * (`org:crea`, `org:moduli`): i comandi restano, questo è lo stesso lavoro
 * fatto senza aprire una shell sul server.
 */
class OrganizationController extends Controller
{
    public function index(): JsonResponse
    {
        $organizzazioni = Organization::withCount('utenti')->orderBy('nome')->get();
        $usati = app(SpazioOccupato::class)->perOrganizzazioni();

        return response()->json($organizzazioni->map(fn (Organization $o) => $this->riga($o, $usati[$o->id] ?? 0)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->valida($request);

        $organizzazione = Organization::create([
            'nome' => $data['nome'],
            'slug' => $data['slug'] ?? $this->slugLibero($data['nome']),
            'piano' => $data['piano'] ?? null,
            'attiva' => $data['attiva'] ?? true,
            // Senza una quota scritta, quella di partenza della configurazione.
            'quota_spazio' => array_key_exists('quota_spazio', $data)
                ? $data['quota_spazio']
                : self::quotaDiPartenza(),
        ]);

        $this->sincronizzaModuli($organizzazione, $data['moduli'] ?? array_keys(Moduli::assegnabili()));

        // Gli elenchi di partenza (tipi di documento, mansioni, etichette,
        // categorie delle note): senza, il nuovo tenant partirebbe vuoto e
        // sembrerebbe rotto. Il seeder tocca solo chi non ne ha.
        $this->seminaElenchiIniziali($organizzazione);

        return response()->json($this->riga($organizzazione->loadCount('utenti'), 0), 201);
    }

    public function update(Request $request, Organization $organization): JsonResponse
    {
        $data = $this->valida($request, $organization);

        $organization->fill([
            'nome' => $data['nome'],
            'piano' => $data['piano'] ?? null,
            'attiva' => $data['attiva'] ?? $organization->attiva,
        ]);

        if (isset($data['slug'])) {
            $organization->slug = $data['slug'];
        }

        if (array_key_exists('quota_spazio', $data)) {
            $organization->quota_spazio = $data['quota_spazio'];
        }

        $organization->save();

        if (array_key_exists('moduli', $data)) {
            $this->sincronizzaModuli($organization, $data['moduli']);
        }

        return response()->json($this->riga(
            $organization->loadCount('utenti'),
            app(SpazioOccupato::class)->diOrganizzazione($organization->id),
        ));
    }

    public function destroy(Request $request, Organization $organization): JsonResponse
    {
        // Eliminare un tenant porta via in cascata utenti, cantieri, documenti
        // e diagrammi. Non è un'operazione da elenco: la sospensione esiste
        // proprio per non doverci arrivare.
        if ($organization->id === $request->user()->organization_id) {
            return response()->json([
                'message' => 'Non puoi eliminare l\'organizzazione a cui appartieni.',
            ], 422);
        }

        if ($organization->utenti()->exists()) {
            return response()->json([
                'message' => 'Questa organizzazione ha ancora degli utenti. Sospendila, oppure eliminali prima.',
            ], 422);
        }

        $organization->delete();

        // Il logo e ogni altro file dello studio: le righe se ne vanno in
        // cascata, i file sul disco no.
        Storage::disk('public')->deleteDirectory("organizzazioni/{$organization->id}");

        return response()->json(null, 204);
    }

    // --- Helper ------------------------------------------------------------

    private function valida(Request $request, ?Organization $esistente = null): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable', 'string', 'max:255', 'alpha_dash',
                Rule::unique('organizations', 'slug')->ignore($esistente?->id),
            ],
            'piano' => ['nullable', 'string', 'max:255'],
            'attiva' => ['boolean'],
            'moduli' => ['sometimes', 'array'],
            'moduli.*' => ['string', Rule::in(array_keys(Moduli::assegnabili()))],
            'quota_spazio' => ['sometimes', ...SpazioController::REGOLA_QUOTA],
        ], SpazioController::messaggiQuota());
    }

    /** La quota di un'organizzazione nuova, dalla configurazione: in byte, o nessuna. */
    private static function quotaDiPartenza(): ?int
    {
        $mb = config('spazio.quota_nuove_organizzazioni_mb');

        return is_numeric($mb) && (int) $mb > 0 ? (int) $mb * 1024 * 1024 : null;
    }

    /** Slug derivato dal nome, con un suffisso se è già preso. */
    private function slugLibero(string $nome): string
    {
        $base = Str::slug($nome) ?: 'organizzazione';
        $slug = $base;
        $n = 2;

        while (Organization::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$n}";
            $n++;
        }

        return $slug;
    }

    /**
     * Sostituisce i moduli concessi al tenant.
     *
     * Revoca senza cancellare la riga: la data di concessione originale è
     * un'informazione contabile, e riattivare un modulo non deve farla sparire.
     *
     * @param  list<string>  $chiavi
     */
    private function sincronizzaModuli(Organization $organizzazione, array $chiavi): void
    {
        $validi = array_values(array_filter(
            array_unique($chiavi),
            fn (string $c) => Moduli::esiste($c) && ! Moduli::isCore($c)
        ));

        $adesso = now();

        DB::table('module_organization')
            ->where('organization_id', $organizzazione->id)
            ->update(['attivo' => false, 'updated_at' => $adesso]);

        foreach ($validi as $modulo) {
            $riga = DB::table('module_organization')
                ->where('organization_id', $organizzazione->id)
                ->where('module', $modulo);

            if ($riga->exists()) {
                $riga->update(['attivo' => true, 'scade_il' => null, 'updated_at' => $adesso]);
            } else {
                DB::table('module_organization')->insert([
                    'organization_id' => $organizzazione->id,
                    'module' => $modulo,
                    'attivo' => true,
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ]);
            }
        }
    }

    /**
     * Copia gli elenchi di partenza nel nuovo tenant, prendendoli dal seeder
     * attraverso il comando: una sola definizione degli elenchi.
     */
    private function seminaElenchiIniziali(Organization $organizzazione): void
    {
        try {
            Artisan::call('db:seed', ['--force' => true]);
        } catch (Throwable $e) {
            // Il tenant esiste comunque: i tipi si possono aggiungere a mano o
            // rilanciando il seeder. Non è un motivo per far fallire la
            // creazione.
            Log::warning("[organizzazioni] seeder non riuscito per {$organizzazione->slug}: {$e->getMessage()}");
        }
    }

    private function riga(Organization $organizzazione, int $usato): array
    {
        return [
            'id' => $organizzazione->id,
            'nome' => $organizzazione->nome,
            'slug' => $organizzazione->slug,
            'piano' => $organizzazione->piano,
            'attiva' => $organizzazione->attiva,
            'utenti_count' => $organizzazione->utenti_count ?? null,
            'spazio' => ['usato' => $usato, 'quota' => $organizzazione->quota_spazio],
            // Solo quelli concedibili: i core sono impliciti e non si toccano.
            'moduli' => array_values(array_intersect(
                $organizzazione->moduliAttivi(),
                array_keys(Moduli::assegnabili())
            )),
        ];
    }
}

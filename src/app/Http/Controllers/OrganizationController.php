<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\NuovaOrganizzazione;
use App\Services\SpazioOccupato;
use App\Support\Moduli;
use App\Support\Piani;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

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

    /** I piani che si possono scegliere, per la tendina del pannello. */
    public function piani(): JsonResponse
    {
        return response()->json(Piani::elenco());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->valida($request);

        // Senza una quota scritta, quella di partenza della configurazione:
        // il servizio la mette da sé quando la chiave manca.
        $organizzazione = app(NuovaOrganizzazione::class)->crea(
            array_intersect_key($data, array_flip(['nome', 'slug', 'piano', 'attiva', 'quota_spazio'])),
            $data['moduli'] ?? null,
        );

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
            app(NuovaOrganizzazione::class)->sincronizzaModuli($organization, $data['moduli']);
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
            // Solo i piani configurati, perché un errore di battitura
            // («fre» per «free») toglieva i limiti senza che nessuno se ne
            // accorgesse. Fa eccezione l'etichetta che lo studio ha già: uno
            // studio con un piano scritto a mano prima della tendina deve
            // potersi modificare senza essere costretto a cambiarlo.
            'piano' => [
                'nullable', 'string', 'max:255',
                Rule::in([...Piani::chiavi(), ...array_filter([$esistente?->piano])]),
            ],
            'attiva' => ['boolean'],
            'moduli' => ['sometimes', 'array'],
            'moduli.*' => ['string', Rule::in(array_keys(Moduli::assegnabili()))],
            'quota_spazio' => ['sometimes', ...SpazioController::REGOLA_QUOTA],
        ], SpazioController::messaggiQuota());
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

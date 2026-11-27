<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Services\SpazioOccupato;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lo spazio occupato visto da chi lavora: il proprio, e quello dello studio.
 *
 * Le quote si cambiano altrove — quella di una persona dall'elenco utenti,
 * quella di uno studio dall'elenco delle organizzazioni — tranne una
 * scorciatoia: il super amministratore cambia quella del proprio studio anche
 * dalle impostazioni, dove la vede, senza passare dall'elenco dei clienti. È il
 * caso di ogni installazione per conto proprio, dove lo studio è uno solo.
 */
class SpazioController extends Controller
{
    public function __construct(protected SpazioOccupato $spazio) {}

    public function mio(Request $request): JsonResponse
    {
        $utente = $request->user();

        return response()->json([
            'mio' => [
                'usato' => $this->spazio->diUtente($utente),
                'quota' => $utente->quota_spazio,
            ],
            'studio' => $this->studio($utente),
        ]);
    }

    /**
     * La pagina del riepilogo: quanto c'è ancora, e dove è andato il resto.
     *
     * Ognuno vede i propri file divisi per tipo e per cantiere; chi amministra
     * vede anche quelli di tutto lo studio e quanto ha caricato ciascuno.
     */
    public function riepilogo(Request $request): JsonResponse
    {
        $utente = $request->user();
        $studio = $utente->organization;
        $usatoMio = $this->spazio->diUtente($utente);

        $risposta = [
            'mio' => [
                'usato' => $usatoMio,
                'quota' => $utente->quota_spazio,
                ...($studio !== null ? $this->spazio->riepilogo($studio->id, $utente) : ['per_tipo' => [], 'per_cantiere' => []]),
            ],
            'studio' => $this->studio($utente),
            'persone' => null,
        ];

        // Quanto si può ancora caricare: il più stretto dei due limiti.
        $liberi = array_filter([
            $utente->quota_spazio !== null ? max(0, $utente->quota_spazio - $usatoMio) : null,
            $risposta['studio'] && $risposta['studio']['quota'] !== null ? max(0, $risposta['studio']['quota'] - $risposta['studio']['usato']) : null,
        ], fn ($v) => $v !== null);
        $risposta['mio']['disponibile'] = $liberi ? min($liberi) : null;

        if ($studio !== null && $utente->amministra()) {
            $risposta['studio'] += $this->spazio->riepilogo($studio->id);

            $usati = $this->spazio->perUtenti($studio->id);
            $risposta['persone'] = $studio->utenti()
                ->orderBy('name')
                ->get(['id', 'name', 'quota_spazio'])
                ->map(fn ($p) => ['id' => $p->id, 'nome' => $p->name, 'usato' => $usati[$p->id] ?? 0, 'quota' => $p->quota_spazio])
                ->sortByDesc('usato')
                ->values()
                ->all();

            // I file di chi non c'è più, o caricati prima che si sapesse da chi.
            $risposta['senza_persona'] = max(0, $risposta['studio']['usato'] - array_sum($usati));
        }

        return response()->json($risposta);
    }

    /**
     * Lo studio di chi chiede: quanto occupa e su quanto. Lo vede ogni membro —
     * la barra nel menu dice a tutti quando lo spazio sta finendo, prima che un
     * caricamento venga rifiutato — ma la quota la cambia solo il super
     * amministratore.
     *
     * @return array{id: int, usato: int, quota: int|null, modificabile: bool}|null
     */
    protected function studio(User $utente): ?array
    {
        $studio = $utente->organization;

        return $studio !== null ? [
            'id' => $studio->id,
            'usato' => $this->spazio->diOrganizzazione($studio->id),
            'quota' => $studio->quota_spazio,
            'modificabile' => $utente->isSuperadmin(),
        ] : null;
    }

    /** Solo il super amministratore: la rotta sta nel suo gruppo. */
    public function quotaOrganizzazione(Request $request, Organization $organization): JsonResponse
    {
        $dati = $request->validate(['quota_spazio' => self::REGOLA_QUOTA], self::messaggiQuota());

        $organization->quota_spazio = $dati['quota_spazio'] ?? null;
        $organization->save();

        return response()->json([
            'id' => $organization->id,
            'usato' => $this->spazio->diOrganizzazione($organization->id),
            'quota' => $organization->quota_spazio,
            'modificabile' => true,
        ]);
    }

    /**
     * Una quota in byte, o niente per nessun limite. Almeno un megabyte: sotto
     * non ci sta una foto, e uno zero scritto per sbaglio bloccherebbe tutti.
     * Al massimo un petabyte, per restare negli interi di PHP e del database.
     */
    public const REGOLA_QUOTA = ['nullable', 'integer', 'min:1048576', 'max:1125899906842624'];

    /** I messaggi della regola, per chi la usa. @return array<string, string> */
    public static function messaggiQuota(string $campo = 'quota_spazio'): array
    {
        return [
            "{$campo}.min" => 'La quota è di almeno 1 MB. Per togliere il limite, lascia il campo vuoto.',
            "{$campo}.max" => 'Questa quota è troppo grande.',
            "{$campo}.integer" => 'La quota dev\'essere un numero.',
        ];
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Organization;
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
        $studio = $utente->organization;

        return response()->json([
            'mio' => [
                'usato' => $this->spazio->diUtente($utente),
                'quota' => $utente->quota_spazio,
            ],
            // Lo studio lo vede chi lo amministra; agli altri basta sapere se
            // il limite che li ferma è il loro o quello di tutti, e il
            // messaggio del caricamento rifiutato lo dice già.
            'studio' => $studio !== null && $utente->amministra() ? [
                'id' => $studio->id,
                'usato' => $this->spazio->diOrganizzazione($studio->id),
                'quota' => $studio->quota_spazio,
                'modificabile' => $utente->isSuperadmin(),
            ] : null,
        ]);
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

<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\VoceLibreria;
use Illuminate\Database\Seeder;

/**
 * La libreria di partenza del modulo PSC e fascicolo.
 *
 * Le voci che conteneva sono state tolte dalla storia del repository: sono
 * del coordinatore che le ha scritte, non dell'applicazione.
 *
 * **Una volta sola per studio**: lo segna `libreria_sicurezza_avviata` fra le
 * impostazioni dell'organizzazione.
 */
class LibreriaSicurezzaSeeder extends Seeder
{
    public const SEGNO = 'libreria_sicurezza_avviata';

    public function run(): void
    {
        foreach (Organization::orderBy('id')->get() as $organizzazione) {
            if ($organizzazione->impostazione(self::SEGNO)) {
                continue;
            }

            $giaPiena = VoceLibreria::withoutGlobalScopes()->where('organization_id', $organizzazione->id)->exists();

            if (! $giaPiena) {
                foreach (self::voci() as $voce) {
                    VoceLibreria::withoutGlobalScopes()->create($voce + ['organization_id' => $organizzazione->id]);
                }
            }

            $organizzazione->impostaChiave(self::SEGNO, true);
        }
    }

    /** @return list<array> */
    public static function voci(): array
    {
        return [];
    }
}

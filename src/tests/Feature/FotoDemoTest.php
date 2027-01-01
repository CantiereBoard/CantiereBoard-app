<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\PuntoFoto;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le foto della demo: di altri autori, con licenze che chiedono di citarli.
 *
 * Una foto aggiunta senza la sua riga nel README è una foto pubblicata senza
 * attribuzione, e una riga dimenticata dopo averla tolta è un riferimento a
 * vuoto: nessuna delle due cose si vede usando il programma.
 */
class FotoDemoTest extends TestCase
{
    private function cartella(): string
    {
        return database_path('seeders/Demo/foto');
    }

    /** @return list<string> */
    private function foto(): array
    {
        return array_map(fn (string $f) => basename($f, '.jpg'), glob($this->cartella().'/*.jpg') ?: []);
    }

    public function test_ogni_foto_ha_autore_licenza_e_collegamento_nel_readme(): void
    {
        preg_match_all(
            '/^\| `([a-z0-9-]+)\.jpg` \| [^|]+ \| \[[^|]+\]\(https:[^|]+\) \| \[[^|]+\]\(https?:[^|]+\) \| \[CC(?:0| BY| BY-SA) [0-9.]+\]\(https:\/\/creativecommons\.org\/[^|]+\) \|$/mu',
            (string) file_get_contents($this->cartella().'/README.md'), $righe,
        );

        $this->assertNotEmpty($this->foto());
        $this->assertEqualsCanonicalizing($this->foto(), $righe[1]);
    }

    public function test_le_foto_sono_piccole_e_il_seeder_le_usa_tutte(): void
    {
        $seeder = (string) file_get_contents(database_path('seeders/DemoSeeder.php'));

        foreach ($this->foto() as $nome) {
            $file = $this->cartella()."/{$nome}.jpg";
            $this->assertLessThanOrEqual(860, max(array_slice(getimagesize($file), 0, 2)), $nome);
            $this->assertLessThan(200 * 1024, filesize($file), $nome);
            $this->assertStringContainsString("'{$nome}'", $seeder);
        }
    }

    public function test_sulla_pianta_ci_sono_coni_e_giorni_abbastanza_per_la_linea_del_tempo(): void
    {
        DueStudi::prepara();

        $punti = PuntoFoto::query()->with('allegati')
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->get();
        $giorni = $punti->flatMap->allegati->map(fn ($a) => $a->scattata_il->toDateString());

        $this->assertGreaterThanOrEqual(10, $punti->whereNotNull('direzione')->count());
        $this->assertGreaterThanOrEqual(8, $giorni->unique()->count());
        $this->assertTrue($giorni->every(fn (string $g) => $g <= now()->toDateString()), 'Foto scattate nel futuro.');
        // Uno stesso posto rivisto in più giorni: è quello che la linea mostra.
        $this->assertTrue($punti->contains(fn (PuntoFoto $p) => $p->allegati->map(fn ($a) => $a->scattata_il->toDateString())->unique()->count() >= 3));
    }
}

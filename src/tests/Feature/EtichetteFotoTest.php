<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le etichette già usate nel cantiere, che le tavole chiedono per suggerirle
 * mentre si etichetta una foto: devono essere quelle della cronologia, né una
 * di più né una di meno.
 */
class EtichetteFotoTest extends TestCase
{
    private Cantiere $cantiere;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();

        $this->cantiere = Cantiere::withoutGlobalScopes()
            ->where('organization_id', DueStudi::studioA())
            ->get()
            ->first(fn (Cantiere $c) => $c->usaModulo('fotografie'))
            ?? $this->markTestSkipped('Nella demo nessun cantiere di A usa le fotografie.');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_le_etichette_del_cantiere_sono_quelle_della_cronologia(): void
    {
        $this->post("/api/cantieri/{$this->cantiere->id}/fotografie", [
            'foto' => [UploadedFile::fake()->image('getto.jpg', 40, 30)],
            'etichette' => ['Getto  Pilastri'],
        ])->assertSuccessful();

        $etichette = $this->getJson("/api/cantieri/{$this->cantiere->id}/fotografie/etichette")
            ->assertOk()
            ->json();

        $this->assertContains('getto pilastri', array_column($etichette, 'nome'));
        $this->assertSame(
            $this->getJson("/api/cantieri/{$this->cantiere->id}/fotografie")->json('etichette'),
            $etichette,
        );
    }

    /** @return list<string> le chiavi delle foto caricate, ognuna con le sue etichette */
    private function carica(array ...$etichette): array
    {
        return array_map(fn (array $e) => $this->post("/api/cantieri/{$this->cantiere->id}/fotografie", [
            'foto' => [UploadedFile::fake()->image('foto.jpg', 40, 30)],
            'etichette' => $e,
        ])->assertSuccessful()->json('foto.0.chiave'), $etichette);
    }

    /** @return array<string, list<string>> */
    private function etichettePerChiave(): array
    {
        return array_column($this->getJson("/api/cantieri/{$this->cantiere->id}/fotografie")->json('foto'), 'etichette', 'chiave');
    }

    public function test_su_molte_foto_si_aggiunge_e_si_toglie_senza_toccare_le_altre_etichette(): void
    {
        [$a, $b, $c] = $this->carica(['infissi'], ['getto', 'impianti'], ['getto']);

        $this->putJson("/api/cantieri/{$this->cantiere->id}/fotografie/etichette", [
            'foto' => [$a, $b, 'allegato-999999999'],
            'aggiungi' => [' Piano  Primo '],
            'togli' => ['getto'],
        ])->assertOk()->assertJsonPath('saltate', ['permesso' => 0, 'piene' => 0, 'sparite' => 1]);

        $dopo = $this->etichettePerChiave();
        $this->assertSame(['infissi', 'piano primo'], $dopo[$a]);
        $this->assertSame(['impianti', 'piano primo'], $dopo[$b]);
        $this->assertSame(['getto'], $dopo[$c]);
    }

    public function test_una_foto_gia_piena_di_etichette_si_salta(): void
    {
        $dodici = array_map(fn (int $n) => "etichetta {$n}", range(1, 12));
        [$piena, $libera] = $this->carica($dodici, []);

        $this->putJson("/api/cantieri/{$this->cantiere->id}/fotografie/etichette", [
            'foto' => [$piena, $libera],
            'aggiungi' => ['getto'],
        ])->assertOk()->assertJsonPath('saltate.piene', 1);

        $dopo = $this->etichettePerChiave();
        $this->assertSame($dodici, $dopo[$piena]);
        $this->assertSame(['getto'], $dopo[$libera]);
    }

    public function test_si_tolgono_insieme_solo_le_foto_caricate_dalla_linguetta(): void
    {
        [$a, $b, $resta] = $this->carica([], [], []);
        $altrove = collect($this->getJson("/api/cantieri/{$this->cantiere->id}/fotografie")->json('foto'))
            ->first(fn (array $f) => $f['fonte']['tipo'] !== 'cantiere');
        $this->assertNotNull($altrove, 'Nella demo serve una foto che venga da una nota, un punto o un verbale.');

        $this->deleteJson("/api/cantieri/{$this->cantiere->id}/fotografie", ['foto' => [$a, $b, $altrove['chiave']]])
            ->assertOk()
            ->assertJsonCount(2, 'eliminate');

        $dopo = $this->etichettePerChiave();
        $this->assertArrayNotHasKey($a, $dopo);
        $this->assertArrayNotHasKey($b, $dopo);
        $this->assertArrayHasKey($resta, $dopo);
        $this->assertArrayHasKey($altrove['chiave'], $dopo);
    }

    public function test_da_un_altro_studio_non_si_tocca_niente(): void
    {
        [$a] = $this->carica(['getto']);

        Sanctum::actingAs(DueStudi::utente('adminB'), ['*']);
        $this->putJson("/api/cantieri/{$this->cantiere->id}/fotografie/etichette", ['foto' => [$a], 'togli' => ['getto']])
            ->assertStatus(404);
        $this->deleteJson("/api/cantieri/{$this->cantiere->id}/fotografie", ['foto' => [$a]])->assertStatus(404);

        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $this->assertSame(['getto'], $this->etichettePerChiave()[$a] ?? null);
    }
}

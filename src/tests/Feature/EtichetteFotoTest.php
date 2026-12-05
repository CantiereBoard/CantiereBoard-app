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
}

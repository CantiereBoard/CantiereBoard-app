<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Services\AppuntiNelDxf;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le quote sui fogli di appunti delle tavole: come sulle foto, una linea da
 * un punto a un altro con la misura scritta da chi quota. Si conservano con i
 * soli campi del formato e finiscono nel DXF come linee e un testo.
 */
class QuoteNegliAppuntiTest extends TestCase
{
    private Disegno $disegno;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();

        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function quota(array $altro = []): array
    {
        return $altro + [
            'tipo' => 'quota', 'colore' => '#2e90fa', 'spessore' => 3, 'dimensione' => 25,
            'punti' => [100, 200, 2500, 200], 'valore' => '2,40 m',
        ];
    }

    public function test_una_quota_si_salva_con_i_suoi_campi_e_niente_altro(): void
    {
        $risposta = $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", [
            'nome' => 'Con una quota',
            // Un campo estraneo e uno del testo: non si salvano.
            'tratti' => [$this->quota(['intruso' => 'x', 'larghezza' => 400])],
        ])->assertCreated();

        $quota = $risposta->json('tratti.0');

        $this->assertEqualsCanonicalizing(
            ['tipo', 'colore', 'spessore', 'dimensione', 'punti', 'valore'],
            array_keys($quota),
        );
        $this->assertSame('2,40 m', $quota['valore']);
    }

    public function test_una_quota_senza_misura_o_con_piu_di_due_punti_si_rifiuta(): void
    {
        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", ['nome' => 'A', 'tratti' => [$this->quota(['valore' => ''])]])
            ->assertStatus(422)->assertJsonValidationErrors('tratti.0.valore');

        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", ['nome' => 'B', 'tratti' => [$this->quota(['punti' => [0, 0, 1, 1, 2, 2]])]])
            ->assertStatus(422)->assertJsonValidationErrors('tratti.0.punti');

        // Un tratto a mano libera resta libero di avere tutti i punti che vuole.
        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", [
            'nome' => 'C',
            'tratti' => [['colore' => '#d92d20', 'spessore' => 2, 'punti' => [0, 0, 1, 1, 2, 2]]],
        ])->assertCreated();
    }

    public function test_nel_dxf_una_quota_diventa_linee_e_un_testo_sul_livello_del_foglio(): void
    {
        $origine = tempnam(sys_get_temp_dir(), 'dxf-');
        $destinazione = tempnam(sys_get_temp_dir(), 'dxf-');
        file_put_contents($origine, implode("\n", [
            '0', 'SECTION', '2', 'TABLES', '0', 'TABLE', '2', 'LAYER', '0', 'ENDTAB', '0', 'ENDSEC',
            '0', 'SECTION', '2', 'ENTITIES', '0', 'ENDSEC', '0', 'EOF',
        ])."\n");

        try {
            app(AppuntiNelDxf::class)->scrivi($origine, [
                ['nome' => 'Sopralluogo', 'tratti' => [$this->quota()]],
            ], $destinazione);

            $dxf = file_get_contents($destinazione);
        } finally {
            @unlink($origine);
            @unlink($destinazione);
        }

        $this->assertSame(3, substr_count($dxf, "0\nLWPOLYLINE\n100\nAcDbEntity\n8\nAPPUNTI - Sopralluogo\n"), 'La linea e i due trattini.');
        $this->assertStringContainsString("0\nTEXT\n100\nAcDbEntity\n8\nAPPUNTI - Sopralluogo\n", $dxf);
        $this->assertStringContainsString("1\n2,40 m\n", $dxf);
        // Orizzontale: il testo sta a metà, sopra la linea.
        $this->assertMatchesRegularExpression("/\n11\n1300\n21\n2(0[1-9]|[1-9]\\d)/", $dxf);
    }
}

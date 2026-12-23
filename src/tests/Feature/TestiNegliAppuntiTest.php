<?php

namespace Tests\Feature;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\Disegno;
use App\Services\AppuntiFotoSvg;
use App\Services\AppuntiNelDxf;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * I testi battuti negli appunti: sui fogli delle tavole stanno accanto ai
 * tratti, con il loro riquadro, e finiscono nel DXF; sopra le foto il riquadro
 * si conserva, e l'SVG dell'archivio ci va a capo dentro.
 */
class TestiNegliAppuntiTest extends TestCase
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
            ->whereIn('cantiere_id', $this->cantieriA())
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function cantieriA()
    {
        return Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id');
    }

    private function testo(array $altro = []): array
    {
        return $altro + [
            'tipo' => 'testo', 'colore' => '#7a5af8', 'testo' => "Spostare il pilastro\nvedi nota 3",
            'x' => 1200.5, 'y' => 830, 'dimensione' => 25, 'larghezza' => 400,
        ];
    }

    public function test_un_foglio_tiene_testi_e_tratti_e_niente_altro(): void
    {
        $tratto = ['colore' => '#d92d20', 'spessore' => 4, 'punti' => [0, 0, 10, 10]];

        $risposta = $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", [
            'nome' => 'Con un testo',
            // Un campo che non è del formato, e uno dell'altro tipo: non si salvano.
            'tratti' => [$tratto, $this->testo(['intruso' => 'x', 'punti' => [1, 2]])],
        ])->assertCreated();

        $tratti = $risposta->json('tratti');

        $this->assertEquals($tratto, $tratti[0], 'Un tratto senza tipo resta com\'era.');
        $this->assertEqualsCanonicalizing(
            ['tipo', 'colore', 'testo', 'x', 'y', 'dimensione', 'larghezza'],
            array_keys($tratti[1]),
        );
        $this->assertSame("Spostare il pilastro\nvedi nota 3", $tratti[1]['testo'], 'Gli a capo battuti restano.');
    }

    public function test_un_tratto_seguito_da_un_testo_resta_un_elenco_in_ordine(): void
    {
        $tratto = ['colore' => '#d92d20', 'spessore' => 4, 'punti' => [0, 0, 10, 10]];

        $risposta = $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", [
            'nome' => 'Tratto e testo',
            'tratti' => [$tratto, $this->testo()],
        ])->assertCreated();

        // Un oggetto {"1": ..., "0": ...} fermava il visualizzatore su `map`.
        $this->assertTrue(array_is_list($risposta->json('tratti')), 'I segni tornano come elenco.');
        $this->assertStringStartsWith('[', DB::table('lucidi')->where('id', $risposta->json('id'))->value('tratti'));
        $this->assertEquals($tratto, $risposta->json('tratti.0'), 'E nell\'ordine in cui sono stati scritti.');

        // Un foglio già salvato storto si legge in fila.
        DB::table('lucidi')->where('id', $risposta->json('id'))
            ->update(['tratti' => json_encode(['1' => $this->testo(), '0' => $tratto])]);

        $letti = $this->getJson("/api/disegni/{$this->disegno->id}")->assertOk()->json('lucidi');
        $foglio = collect($letti)->firstWhere('id', $risposta->json('id'));

        $this->assertTrue(array_is_list($foglio['tratti']));
        $this->assertEquals($tratto, $foglio['tratti'][0]);
    }

    public function test_un_testo_senza_riquadro_o_vuoto_si_rifiuta(): void
    {
        $senza = $this->testo();
        unset($senza['larghezza']);

        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", ['nome' => 'A', 'tratti' => [$senza]])
            ->assertStatus(422)->assertJsonValidationErrors('tratti.0.larghezza');

        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", ['nome' => 'B', 'tratti' => [$this->testo(['testo' => ''])]])
            ->assertStatus(422)->assertJsonValidationErrors('tratti.0.testo');

        // Un tratto vero resta obbligato ad avere i suoi punti.
        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", ['nome' => 'C', 'tratti' => [['colore' => '#d92d20', 'spessore' => 2]]])
            ->assertStatus(422)->assertJsonValidationErrors('tratti.0.punti');
    }

    public function test_nel_dxf_un_testo_diventa_un_mtext_sul_livello_del_foglio(): void
    {
        $origine = tempnam(sys_get_temp_dir(), 'dxf-');
        $destinazione = tempnam(sys_get_temp_dir(), 'dxf-');
        file_put_contents($origine, implode("\n", [
            '0', 'SECTION', '2', 'TABLES', '0', 'TABLE', '2', 'LAYER', '0', 'ENDTAB', '0', 'ENDSEC',
            '0', 'SECTION', '2', 'ENTITIES', '0', 'ENDSEC', '0', 'EOF',
        ])."\n");

        try {
            app(AppuntiNelDxf::class)->scrivi($origine, [
                ['nome' => 'Sopralluogo', 'tratti' => [$this->testo(['testo' => "Muro {nuovo}\nda demolire"])]],
            ], $destinazione);

            $dxf = file_get_contents($destinazione);
        } finally {
            @unlink($origine);
            @unlink($destinazione);
        }

        $this->assertStringContainsString("0\nMTEXT\n100\nAcDbEntity\n8\nAPPUNTI - Sopralluogo\n", $dxf);
        $this->assertStringContainsString("10\n1200.5\n20\n830\n", $dxf);
        $this->assertStringContainsString("41\n400\n", $dxf, 'La larghezza del riquadro è quella dell\'MTEXT.');
        $this->assertStringContainsString("1\nMuro \\{nuovo\\}\\Pda demolire\n", $dxf, 'Graffe protette, a capo come \\P.');
    }

    public function test_sopra_una_foto_il_riquadro_del_testo_si_conserva(): void
    {
        // Una foto qualsiasi del cantiere, presa come la prende la cronologia.
        $foto = collect($this->getJson("/api/cantieri/{$this->disegno->cantiere_id}/fotografie")->assertOk()->json('foto'))
            ->firstWhere('tipo', 'allegato');
        $this->assertNotNull($foto, 'Il cantiere della demo ha delle foto.');
        $foto = Allegato::findOrFail($foto['id']);

        $elemento = ['tipo' => 'testo', 'colore' => '#d92d20', 'dimensione' => 40, 'x' => 100, 'y' => 100, 'larghezza' => 600, 'testo' => 'Crepa'];

        $this->putJson("/api/fotografie/allegato/{$foto->id}/appunti", [
            'appunti' => ['larghezza' => 1600, 'altezza' => 1200, 'elementi' => [$elemento]],
        ])->assertOk();

        $this->assertEquals(600, $foto->fresh()->appunti['elementi'][0]['larghezza']);

        $this->putJson("/api/fotografie/allegato/{$foto->id}/appunti", [
            'appunti' => ['larghezza' => 1600, 'altezza' => 1200, 'elementi' => [['larghezza' => 'tanta'] + $elemento]],
        ])->assertStatus(422);
    }

    public function test_l_svg_dell_archivio_va_a_capo_dentro_il_riquadro(): void
    {
        $righe = AppuntiFotoSvg::aCapo(str_repeat('parola ', 20)."\nfine", 300, 20);

        $this->assertGreaterThan(2, count($righe));
        $this->assertSame('fine', end($righe), 'L\'a capo battuto resta.');

        foreach ($righe as $riga) {
            $this->assertLessThanOrEqual(25, mb_strlen($riga), "«{$riga}» sfora il riquadro.");
        }

        // Un testo scritto prima dei riquadri va a capo al bordo della foto.
        $svg = app(AppuntiFotoSvg::class)->scrivi([
            'larghezza' => 400, 'altezza' => 300,
            'elementi' => [['tipo' => 'testo', 'colore' => '#d92d20', 'dimensione' => 20, 'x' => 100, 'y' => 10, 'testo' => str_repeat('parola ', 12)]],
        ], 'foto.jpg');

        $this->assertGreaterThan(1, substr_count($svg, '<tspan'));
    }
}

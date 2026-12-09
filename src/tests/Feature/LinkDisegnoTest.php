<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Il link in sola lettura a una tavola: chi ce l'ha vede la tavola com'era,
 * senza account; chi non ce l'ha, o ha un link revocato, non trova niente; e
 * dalla pagina pubblica non escono riferimenti all'archivio dello studio.
 */
class LinkDisegnoTest extends TestCase
{
    private Disegno $disegno;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();

        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->where('formato', '!=', Disegno::FORMATO_PDF)
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function come(User $utente): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($utente, ['*']);
    }

    /** @return array<string, mixed> */
    private function corpo(): array
    {
        return [
            'nome' => 'Impresa Rossi',
            'stato' => [
                'livelli' => ['MURI', '0'],
                'trasparenze' => ['0' => 40, 'MURI' => 0],
                'colori' => 'grigi',
                'livelli_a_colori' => ['MURI'],
                'vista' => ['min_x' => -5, 'min_y' => 2, 'max_x' => 120.5, 'max_y' => 80],
            ],
            'fogli' => [
                ['nome' => 'Questa sessione', 'tratti' => [['colore' => '#d32f2f', 'spessore' => 3, 'punti' => [1, 2, 3, 4]]]],
            ],
        ];
    }

    public function test_chi_ha_il_link_vede_la_tavola_com_era_e_niente_altro(): void
    {
        $this->come(DueStudi::utente('adminA'));
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();

        $this->assertSame('Impresa Rossi', $link['nome']);
        $this->assertArrayNotHasKey('stato', $link, 'L\'elenco non deve portarsi dietro i tratti.');
        $this->assertGreaterThanOrEqual(40, strlen($link['token']));

        $this->getJson("/api/disegni/{$this->disegno->id}/link")->assertOk()->assertJsonFragment(['token' => $link['token']]);

        // Da qui in poi nessuno è collegato.
        app('auth')->forgetGuards();
        $this->app['auth']->guard('sanctum')->forgetUser();

        $pagina = $this->getJson("/api/pub/disegni/{$link['token']}")->assertOk();
        $pagina->assertJsonPath('disegno.nome', $this->disegno->nome)
            ->assertJsonPath('stato.colori', 'grigi')
            ->assertJsonPath('stato.livelli', ['MURI', '0'])
            // Il livello «0» resta: è una chiave intera per PHP. Quello a zero no.
            ->assertJsonPath('stato.trasparenze', ['0' => 40])
            ->assertJsonPath('stato.vista.max_x', 120.5)
            ->assertJsonPath('disegno.lucidi.0.tratti.0.punti', [1, 2, 3, 4]);

        $json = (string) $pagina->getContent();
        $this->assertArrayNotHasKey('id', $pagina->json('disegno'));
        $this->assertArrayNotHasKey('id', $pagina->json('cantiere'));
        foreach (['cantiere_id', 'file_path', 'dxf_path', 'caricato_da', 'user_id', 'token'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $json);
        }

        $this->get("/api/pub/disegni/{$link['token']}/file")->assertOk();
    }

    public function test_un_link_revocato_o_inventato_non_porta_a_niente(): void
    {
        $this->come(DueStudi::utente('adminA'));
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();

        $this->getJson('/api/pub/disegni/'.str_repeat('x', 40))->assertNotFound();

        $this->deleteJson("/api/link-disegni/{$link['id']}")->assertNoContent();

        $this->getJson("/api/pub/disegni/{$link['token']}")->assertNotFound();
        $this->get("/api/pub/disegni/{$link['token']}/file")->assertNotFound();
    }

    public function test_un_cantiere_archiviato_spegne_i_suoi_link(): void
    {
        $this->come(DueStudi::utente('adminA'));
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();

        Cantiere::withoutGlobalScopes()->findOrFail($this->disegno->cantiere_id)->archivia();

        $this->getJson("/api/pub/disegni/{$link['token']}")->assertNotFound();
    }

    public function test_lo_stato_va_validato(): void
    {
        $this->come(DueStudi::utente('adminA'));

        $corpo = $this->corpo();
        $corpo['stato']['vista']['max_x'] = -10;
        $corpo['fogli'][0]['tratti'][0]['colore'] = 'red" onload="x';

        $this->postJson("/api/disegni/{$this->disegno->id}/link", $corpo)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stato.vista.max_x', 'fogli.0.tratti.0.colore']);
    }
}

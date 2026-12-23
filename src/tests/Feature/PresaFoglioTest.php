<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\Lucido;
use App\Services\PresaFoglio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Un foglio di appunti lo scrive una persona alla volta: chi lo prende lo
 * tiene finché lo rinnova, gli altri non lo salvano, non lo eliminano e non
 * lo uniscono, e la presa scade da sola.
 */
class PresaFoglioTest extends TestCase
{
    private Disegno $disegno;

    private Lucido $foglio;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();

        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->orderBy('id')
            ->firstOrFail();

        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $id = $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", [
            'nome' => 'Sopralluogo comune',
            'tratti' => [['colore' => '#d92d20', 'spessore' => 4, 'punti' => [0, 0, 10, 10]]],
        ])->assertCreated()->json('id');

        $this->foglio = Lucido::findOrFail($id);
        app(PresaFoglio::class)->lascia($this->foglio, DueStudi::utente('adminA'));
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function come(string $chi): void
    {
        Sanctum::actingAs(DueStudi::utente($chi), ['*']);
    }

    private function salva(array $tratti)
    {
        return $this->putJson("/api/lucidi/{$this->foglio->id}", ['nome' => 'Sopralluogo comune', 'tratti' => $tratti]);
    }

    public function test_chi_prende_il_foglio_lo_riceve_com_e_adesso(): void
    {
        $this->come('editorA');

        $risposta = $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertOk();

        $this->assertSame([0, 0, 10, 10], $risposta->json('tratti.0.punti'));
        $this->assertSame(PresaFoglio::DURATA, $risposta->json('presa_per'));
    }

    public function test_un_foglio_preso_non_lo_riscrive_ne_lo_toglie_un_altro(): void
    {
        $this->come('adminA');
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertOk();

        $this->come('editorA');
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")
            ->assertStatus(423)
            ->assertJsonPath('preso_da', DueStudi::utente('adminA')->name);
        $this->salva([])->assertStatus(423);
        $this->deleteJson("/api/lucidi/{$this->foglio->id}")->assertStatus(423);

        $altro = $this->postJson("/api/disegni/{$this->disegno->id}/lucidi", ['nome' => 'Mio', 'tratti' => []])->json('id');
        $this->postJson("/api/disegni/{$this->disegno->id}/lucidi/unisci", [
            'lucidi' => [$altro, $this->foglio->id], 'nome' => 'Unito',
        ])->assertStatus(423);

        $this->assertCount(1, $this->foglio->fresh()->tratti, 'Il foglio è rimasto com\'era.');

        // Chi lo tiene invece salva, e lasciarlo lo rende subito agli altri.
        $this->come('adminA');
        $this->salva([])->assertOk();
        $this->deleteJson("/api/lucidi/{$this->foglio->id}/presa")->assertNoContent();

        $this->come('editorA');
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertOk();
    }

    public function test_lasciare_il_foglio_di_un_altro_non_lo_libera(): void
    {
        $this->come('adminA');
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertOk();

        $this->come('editorA');
        $this->deleteJson("/api/lucidi/{$this->foglio->id}/presa")->assertNoContent();
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertStatus(423);
    }

    public function test_la_presa_scade_da_sola_e_salvare_la_prende(): void
    {
        $this->come('adminA');
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertOk();

        $this->travel(PresaFoglio::DURATA + 1)->seconds();

        // Una scheda aperta prima della presa non la chiede: salvando la prende.
        $this->come('editorA');
        $this->salva([])->assertOk();

        $this->come('adminA');
        $this->postJson("/api/lucidi/{$this->foglio->id}/presa")->assertStatus(423);
    }
}

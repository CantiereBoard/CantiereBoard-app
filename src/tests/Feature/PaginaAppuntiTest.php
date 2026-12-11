<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le pagine per appunti: un PDF che scrive il server, che sta fra i disegni e
 * di cui si cambia lo sfondo.
 *
 * Le cose che contano: il file è un PDF vero e si scarica; cambiare sfondo
 * riscrive il file **con la stessa pagina**, così gli appunti non si spostano,
 * e butta la miniatura che mostrava la carta di prima; una pagina per appunti
 * non prende versioni caricate; e il file se ne va con la pagina.
 */
class PaginaAppuntiTest extends TestCase
{
    private Cantiere $cantiere;

    /** @var list<string> i file scritti dalla prova, da togliere comunque */
    private array $scritti = [];

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();

        $this->cantiere = Cantiere::query()
            ->where('organization_id', DueStudi::studioA())
            ->whereHas('disegni')
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        Storage::disk('public')->delete($this->scritti);
        parent::tearDown();
    }

    private function crea(array $dati): Disegno
    {
        $id = $this->postJson("/api/cantieri/{$this->cantiere->id}/disegni/foglio", $dati)
            ->assertCreated()
            ->assertJsonPath('formato', 'pdf')
            ->json('id');

        $foglio = Disegno::findOrFail($id);
        $this->scritti[] = $foglio->file_path;

        return $foglio;
    }

    public function test_una_pagina_per_appunti_e_un_pdf_fra_i_disegni(): void
    {
        $foglio = $this->crea(['sfondo' => 'quadretti']);

        $this->assertSame('quadretti', $foglio->sfondo);
        $this->assertStringStartsWith('Appunti del ', $foglio->nome);
        $this->assertStringEndsWith('.pdf', $foglio->nome_file);
        $this->assertStringNotContainsString('/', $foglio->nome_file);

        $pdf = Storage::disk('public')->get($foglio->file_path);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('/MediaBox [0 0 595.28 841.89]', $pdf);

        $this->getJson("/api/cantieri/{$this->cantiere->id}/disegni")
            ->assertOk()
            ->assertJsonFragment(['id' => $foglio->id, 'sfondo' => 'quadretti']);
        $this->get("/api/disegni/{$foglio->id}/originale")->assertOk();
    }

    public function test_cambiare_sfondo_riscrive_il_file_con_la_stessa_pagina_e_toglie_la_miniatura(): void
    {
        $foglio = $this->crea(['sfondo' => 'bianco', 'orizzontale' => true, 'nome' => 'Conti del solaio']);
        $disco = Storage::disk('public');

        $miniatura = 'disegni/miniature/prova-foglio.png';
        $disco->put($miniatura, 'png');
        $this->scritti[] = $miniatura;
        $foglio->forceFill(['miniatura_path' => $miniatura])->save();

        $prima = $disco->get($foglio->file_path);

        $this->putJson("/api/disegni/{$foglio->id}/sfondo", ['sfondo' => 'puntini'])
            ->assertOk()
            ->assertJsonPath('sfondo', 'puntini')
            ->assertJsonPath('miniatura_versione', null);

        $dopo = $foglio->fresh();
        $nuovo = $disco->get($dopo->file_path);

        $this->assertSame($foglio->file_path, $dopo->file_path, 'Il file si riscrive al suo posto.');
        $this->assertNotSame($prima, $nuovo);
        $this->assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $nuovo, 'Resta orizzontale.');
        $this->assertSame(strlen($nuovo), $dopo->dimensione);
        $this->assertFalse($disco->exists($miniatura));

        $this->putJson("/api/disegni/{$foglio->id}/sfondo", ['sfondo' => 'a fiori'])
            ->assertUnprocessable()->assertJsonValidationErrors('sfondo');
    }

    public function test_rinominare_la_pagina_rinomina_anche_il_file(): void
    {
        $foglio = $this->crea(['sfondo' => 'righe']);

        $this->putJson("/api/disegni/{$foglio->id}", ['nome' => 'Sopralluogo 12/03'])
            ->assertOk()
            ->assertJsonPath('nome_file', 'Sopralluogo 12-03.pdf');
    }

    public function test_una_tavola_caricata_non_cambia_sfondo_e_una_pagina_non_prende_versioni(): void
    {
        $tavola = $this->cantiere->disegni()->whereNull('sfondo')->firstOrFail();

        $this->putJson("/api/disegni/{$tavola->id}/sfondo", ['sfondo' => 'righe'])->assertUnprocessable();

        $foglio = $this->crea(['sfondo' => 'righe']);
        $pdf = \Illuminate\Http\UploadedFile::fake()->createWithContent('altro.pdf', "%PDF-1.4\n%%EOF");

        $this->post("/api/disegni/{$foglio->id}/versioni", ['file' => $pdf], ['Accept' => 'application/json'])
            ->assertUnprocessable();
    }

    public function test_chi_ha_la_sola_lettura_non_crea_pagine_e_non_cambia_sfondo(): void
    {
        $foglio = $this->crea(['sfondo' => 'righe']);

        $lettore = DueStudi::utente('editorA');
        $lettore->forceFill(['role' => 'viewer'])->save();
        Sanctum::actingAs($lettore->fresh(), ['*']);

        $this->postJson("/api/cantieri/{$this->cantiere->id}/disegni/foglio", ['sfondo' => 'righe'])->assertForbidden();
        $this->putJson("/api/disegni/{$foglio->id}/sfondo", ['sfondo' => 'puntini'])->assertForbidden();
    }

    public function test_eliminando_la_pagina_se_ne_va_il_file(): void
    {
        $foglio = $this->crea(['sfondo' => 'puntini']);

        $this->deleteJson("/api/disegni/{$foglio->id}")->assertStatus(204);

        $this->assertFalse(Storage::disk('public')->exists($foglio->file_path));
    }
}

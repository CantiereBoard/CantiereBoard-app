<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use Database\Seeders\Demo\MaterialeDemo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le versioni di una tavola: la nuova prende il posto della vecchia, che resta
 * fra le precedenti con i suoi file; quello che sta sulla tavola resta dov'è;
 * una revisione di tipo o di unità diversa si rifiuta; e i file delle
 * versioni se ne vanno con la versione e con il disegno.
 *
 * Più il difetto dei gruppi che stava accanto: la trasparenza del livello «0»
 * si perdeva al salvataggio.
 */
class VersioniDisegnoTest extends TestCase
{
    private Disegno $disegno;

    private MaterialeDemo $materiale;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();

        $this->materiale = new MaterialeDemo;
        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->where('formato', Disegno::FORMATO_DXF)
            ->where('versione', '>', 1)
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        $this->materiale->pulisci();
        parent::tearDown();
    }

    public function test_una_versione_nuova_prende_il_posto_della_vecchia_e_tiene_quello_che_c_e_sopra(): void
    {
        $prima = $this->disegno->replicate();
        $numero = $this->disegno->versione;
        $lucidi = $this->disegno->lucidi()->count();

        $risposta = $this->post("/api/disegni/{$this->disegno->id}/versioni", [
            'file' => $this->materiale->piantaDxf('revisione.dxf'),
        ], ['Accept' => 'application/json'])->assertOk();

        $risposta->assertJsonPath('id', $this->disegno->id)
            ->assertJsonPath('versione', $numero + 1)
            ->assertJsonPath('versioni.0.numero', $numero)
            ->assertJsonPath('miniatura_versione', null);
        $this->assertCount($lucidi, $risposta->json('lucidi'));

        $vecchia = $this->disegno->versioni()->where('numero', $numero)->firstOrFail();
        $this->assertSame($prima->file_path, $vecchia->file_path);
        $this->assertTrue(Storage::disk('public')->exists($vecchia->dxf_path));
        $this->assertNotSame($prima->file_path, $this->disegno->fresh()->file_path);

        $this->get("/api/versioni-disegni/{$vecchia->id}/vista")->assertOk();
        $this->get("/api/versioni-disegni/{$vecchia->id}/originale")->assertOk();
    }

    public function test_una_versione_di_tipo_o_di_unita_diversa_si_rifiuta(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('pianta.pdf', "%PDF-1.4\n%%EOF");
        $this->post("/api/disegni/{$this->disegno->id}/versioni", ['file' => $pdf], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        // La stessa pianta, dichiarata in millimetri invece che in metri.
        $metri = $this->materiale->piantaDxf('in-metri.dxf');
        $contenuto = str_replace("\$INSUNITS\n70\n6\n", "\$INSUNITS\n70\n4\n", file_get_contents($metri->getRealPath()));
        $this->assertStringContainsString("\$INSUNITS\n70\n4\n", $contenuto);
        $millimetri = UploadedFile::fake()->createWithContent('in-millimetri.dxf', $contenuto);

        $quanti = count(Storage::disk('public')->allFiles('disegni'));
        $this->post("/api/disegni/{$this->disegno->id}/versioni", ['file' => $millimetri], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertSame($quanti, count(Storage::disk('public')->allFiles('disegni')), 'Una versione rifiutata non lascia file sul disco.');
        $this->assertSame($this->disegno->versione, $this->disegno->fresh()->versione);
    }

    public function test_togliere_una_versione_toglie_i_suoi_file_e_libera_i_link_fermi_su_di_lei(): void
    {
        $vecchia = $this->disegno->versioni()->firstOrFail();
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", [
            'versione' => $vecchia->numero,
            'stato' => ['accesi' => [], 'spenti' => [], 'colori' => 'originali', 'vista' => ['min_x' => 0, 'min_y' => 0, 'max_x' => 1, 'max_y' => 1]],
            'lucidi' => [],
        ])->assertCreated()->json();

        $this->deleteJson("/api/versioni-disegni/{$vecchia->id}")->assertStatus(204);

        $this->assertFalse(Storage::disk('public')->exists($vecchia->file_path));
        $this->assertNull($this->disegno->link()->findOrFail($link['id'])->versione);
    }

    public function test_eliminando_la_tavola_se_ne_vanno_anche_i_file_delle_versioni(): void
    {
        $percorsi = $this->disegno->versioni()->get()->flatMap(fn ($v) => array_filter([$v->file_path, $v->dxf_path]))->all();
        $this->assertNotEmpty($percorsi);

        $this->deleteJson("/api/disegni/{$this->disegno->id}")->assertStatus(204);

        foreach ($percorsi as $percorso) {
            $this->assertFalse(Storage::disk('public')->exists($percorso), "{$percorso} è rimasto sul disco.");
        }
    }

    public function test_la_trasparenza_del_livello_zero_resta_nel_gruppo(): void
    {
        $this->postJson("/api/disegni/{$this->disegno->id}/gruppi", [
            'nome' => 'Con lo zero',
            'livelli' => ['0', 'MURI'],
            'trasparenze' => ['0' => 40, 'MURI' => 20],
        ])->assertCreated()->assertJsonPath('trasparenze', ['0' => 40, 'MURI' => 20]);
    }
}

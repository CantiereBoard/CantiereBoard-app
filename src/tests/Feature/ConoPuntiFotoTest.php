<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;
use ZipArchive;

/**
 * Il cono ottico dei punti foto, scritto dall'app CantiereBoard Foto: si
 * salva, si normalizza, non si perde spostando il punto dal web, cambia la
 * firma che la tavola aperta controlla in tempo reale, e finisce in
 * wedge.json con la convenzione di Wedge.
 */
class ConoPuntiFotoTest extends TestCase
{
    private Disegno $disegno;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();
        Storage::fake('public');

        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->where('formato', 'pdf')
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->get()
            ->first(fn (Disegno $d) => Cantiere::withoutGlobalScopes()->find($d->cantiere_id)?->usaModulo('fotografie'))
            ?? $this->markTestSkipped('Nella demo nessuna tavola PDF di A in un cantiere con le fotografie.');

        // Il disco è finto: la tavola deve esserci perché l'esportazione la includa.
        Storage::disk('public')->put($this->disegno->file_path, "%PDF-1.4\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function creaPunto(array $campi = []): array
    {
        return $this->post("/api/disegni/{$this->disegno->id}/punti-foto", [
            'x' => 120.5,
            'y' => -300.25,
            'foto' => [UploadedFile::fake()->image('IMG_20261227_101500.jpg', 40, 30)],
            ...$campi,
        ], ['Accept' => 'application/json'])->assertCreated()->json();
    }

    public function test_il_cono_si_salva_e_la_direzione_si_normalizza(): void
    {
        $punto = $this->creaPunto(['direzione' => 450, 'apertura' => 55]);

        $this->assertEqualsWithDelta(90.0, $punto['direzione'], 1e-9);
        $this->assertEqualsWithDelta(55.0, $punto['apertura'], 1e-9);
        $this->assertFalse($punto['da_posizionare']);

        // Un punto posato dal web, senza cono, resta senza cono.
        $senza = $this->creaPunto();
        $this->assertNull($senza['direzione']);
    }

    public function test_spostare_il_punto_senza_direzione_non_la_cancella(): void
    {
        $punto = $this->creaPunto(['direzione' => -30, 'apertura' => 60, 'da_posizionare' => true]);

        $spostato = $this->postJson("/api/punti-foto/{$punto['id']}", ['x' => 10, 'y' => -20])->assertOk()->json();
        $this->assertEqualsWithDelta(-30.0, $spostato['direzione'], 1e-9);
        $this->assertTrue($spostato['da_posizionare']);

        $posizionato = $this->postJson("/api/punti-foto/{$punto['id']}", [
            'x' => 11, 'y' => -21, 'direzione' => 180, 'apertura' => 70, 'da_posizionare' => false,
        ])->assertOk()->json();
        $this->assertEqualsWithDelta(180.0, $posizionato['direzione'], 1e-9);
        $this->assertFalse($posizionato['da_posizionare']);
    }

    public function test_lo_stesso_caricamento_due_volte_fa_un_punto_solo(): void
    {
        $primo = $this->creaPunto(['chiave' => 'prova-1']);

        // La risposta si è persa e il telefono rimanda la stessa foto.
        $secondo = $this->post("/api/disegni/{$this->disegno->id}/punti-foto", [
            'x' => 120.5,
            'y' => -300.25,
            'chiave' => 'prova-1',
            'foto' => [UploadedFile::fake()->image('IMG_20261227_101500.jpg', 40, 30)],
        ], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertSame($primo['id'], $secondo['id']);
        $this->assertCount(1, $secondo['foto']);
        $this->assertNotSame($primo['id'], $this->creaPunto(['chiave' => 'prova-2'])['id']);
    }

    public function test_una_posizione_nuova_e_nelle_coordinate_del_file(): void
    {
        $punto = $this->creaPunto();
        $this->assertFalse($punto['coordinate_locali']);

        // Un punto posato dal web prima della correzione, riposizionato.
        DB::table('punti_foto')->where('id', $punto['id'])->update(['coordinate_locali' => true]);
        $solo = $this->postJson("/api/punti-foto/{$punto['id']}", ['titolo' => 'Bagno'])->assertOk()->json();
        $this->assertTrue($solo['coordinate_locali']);

        $spostato = $this->postJson("/api/punti-foto/{$punto['id']}", ['x' => 1, 'y' => 2])->assertOk()->json();
        $this->assertFalse($spostato['coordinate_locali']);
    }

    public function test_l_anteprima_si_perde_spostando_il_punto_e_si_rifa_solo_per_il_posto_giusto(): void
    {
        $punto = $this->creaPunto(['x' => 10, 'y' => 20, 'direzione' => 30]);
        $manda = fn (array $ritratto) => $this->post("/api/punti-foto/{$punto['id']}", [
            'anteprima' => UploadedFile::fake()->image('a.png', 32, 24),
            'ritratto' => $ritratto,
        ], ['Accept' => 'application/json'])->assertOk()->json('anteprima');

        $this->assertNull($manda(['x' => 11, 'y' => 20, 'direzione' => 30]), 'Il punto non è lì.');
        $this->assertNull($manda(['x' => 10, 'y' => 20]), 'Il punto ha un cono.');
        $prima = $manda(['x' => 10, 'y' => 20, 'direzione' => 30]);
        $this->assertNotNull($prima);
        $this->assertSame($prima, $manda(['x' => 10, 'y' => 20, 'direzione' => 30]), 'Ce n\'era già una.');
        $this->assertCount(1, Storage::disk('public')->files('punti-foto/anteprime'));

        // Il titolo, o la stessa posizione rimandata, non la toccano.
        $uguale = $this->postJson("/api/punti-foto/{$punto['id']}", ['titolo' => 'Bagno', 'x' => 10, 'y' => 20])->assertOk();
        $this->assertSame($prima, $uguale->json('anteprima'));

        $girato = $this->postJson("/api/punti-foto/{$punto['id']}", ['direzione' => 90])->assertOk();
        $this->assertNull($girato->json('anteprima'));
        $this->assertCount(0, Storage::disk('public')->files('punti-foto/anteprime'));
    }

    public function test_la_firma_cambia_quando_arriva_una_foto(): void
    {
        $prima = $this->getJson("/api/disegni/{$this->disegno->id}/punti-foto/firma")->assertOk()->json('firma');
        $this->assertSame($prima, $this->getJson("/api/disegni/{$this->disegno->id}/punti-foto/firma")->json('firma'));

        $this->creaPunto(['direzione' => 0]);

        $this->assertNotSame($prima, $this->getJson("/api/disegni/{$this->disegno->id}/punti-foto/firma")->json('firma'));
    }

    public function test_l_esportazione_per_wedge_porta_foto_tavola_e_posizioni(): void
    {
        $this->creaPunto(['direzione' => 90, 'apertura' => 50]);
        // Le foto ancora da posizionare non vanno a Wedge.
        $this->creaPunto(['direzione' => null, 'da_posizionare' => true]);

        $risposta = $this->get("/api/cantieri/{$this->disegno->cantiere_id}/fotografie/wedge")->assertOk();
        $percorso = $risposta->baseResponse->getFile()->getPathname();

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($percorso) === true);
        $json = json_decode($zip->getFromName('photos/wedge.json'), true);

        $this->assertSame('wedge-posizioni', $json['formato']);
        $this->assertSame('cantiereboard-pdf', $json['coordinate']);
        $this->assertCount(1, $json['foto']);

        $foto = $json['foto'][0];
        // Antiorario in CantiereBoard, orario in Wedge.
        $this->assertEqualsWithDelta(-90.0, $foto['angolo'], 1e-9);
        $this->assertEqualsWithDelta(50.0, $foto['apertura'], 1e-9);
        $this->assertEqualsWithDelta(120.5, $foto['cantiereboard']['x'], 1e-9);
        $this->assertNotFalse($zip->locateName("photos/{$foto['file']}"), 'La foto è nell\'archivio.');
        $this->assertNotFalse($zip->locateName("plans/{$foto['planimetria']}"), 'La tavola è nell\'archivio.');
        $zip->close();
    }
}

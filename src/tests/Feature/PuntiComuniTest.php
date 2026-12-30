<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\Riferimento;
use App\Models\RiferimentoTavola;
use App\Services\Trasformazione;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;
use ZipArchive;

/**
 * I punti comuni fra le tavole: una foto messa sul DXF si vede sul PDF dello
 * stesso piano, girata e scalata come la tavola, ed esce per Wedge già nelle
 * coordinate del PDF.
 */
class PuntiComuniTest extends TestCase
{
    /** Un DXF in metri, georeferenziato, e un PDF girato di 90 gradi a 2 punti per metro. */
    private const SUL_DXF = ['A' => ['x' => 500000, 'y' => 4600000], 'B' => ['x' => 500100, 'y' => 4600000], 'C' => ['x' => 500000, 'y' => 4600050]];
    private const SUL_PDF = ['A' => ['x' => 300, 'y' => -500], 'B' => ['x' => 300, 'y' => -300], 'C' => ['x' => 200, 'y' => -500]];

    private Disegno $dxf;

    private Disegno $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        $admin = DueStudi::utente('adminA');
        Sanctum::actingAs($admin, ['*']);
        DB::beginTransaction();
        Storage::fake('public');

        $cantiere = Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->orderBy('id')->get()
            ->first(fn (Cantiere $c) => $c->usaModulo('fotografie') && $c->usaModulo('disegni'));
        $tavola = fn (string $formato, ?string $unita) => Disegno::create([
            'cantiere_id' => $cantiere->id, 'user_id' => $admin->id, 'nome' => "Pianta {$formato}", 'formato' => $formato,
            'file_path' => "disegni/prova.{$formato}", 'nome_file' => "pianta.{$formato}", 'unita' => $unita, 'versione' => 1,
        ])->fresh();

        // Solo le foto di queste prove, non quelle della demo.
        DB::table('punti_foto')->where('cantiere_id', $cantiere->id)->delete();
        $this->dxf = $tavola('dxf', 'm');
        $this->pdf = $tavola('pdf', null);
        Storage::disk('public')->put($this->pdf->file_path, "%PDF-1.4\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function segna(Disegno $disegno, array $punti, array $altro = []): array
    {
        return $this->putJson("/api/disegni/{$disegno->id}/punti-comuni", ['nome' => 'Primo', 'punti' => $punti, ...$altro])->assertOk()->json();
    }

    private function allinea(array $riquadroDxf = []): int
    {
        $id = $this->segna($this->dxf, self::SUL_DXF, $riquadroDxf ? ['riquadro' => $riquadroDxf] : [])['salvato'];
        $this->segna($this->pdf, self::SUL_PDF, ['riferimento_id' => $id]);

        return $id;
    }

    private function fotografa(Disegno $disegno, array $campi): array
    {
        return $this->post("/api/disegni/{$disegno->id}/punti-foto", [
            'foto' => [UploadedFile::fake()->image('muro.jpg', 40, 30)], ...$campi,
        ], ['Accept' => 'application/json'])->assertCreated()->json();
    }

    private function wedge(string $parametri = ''): array
    {
        $file = $this->get("/api/cantieri/{$this->pdf->cantiere_id}/fotografie/wedge{$parametri}")->assertOk()->baseResponse->getFile();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file->getPathname()) === true);
        $json = json_decode($zip->getFromName('photos/wedge.json'), true);
        foreach ($json['foto'] as $foto) {
            $this->assertNotFalse($zip->locateName("photos/{$foto['file']}"));
            $this->assertNotFalse($zip->locateName("plans/{$foto['planimetria']}"));
        }
        $zip->close();

        return $json;
    }

    public function test_la_trasformazione_ritrova_scala_rotazione_e_scarto(): void
    {
        $t = Trasformazione::fra(self::SUL_DXF, self::SUL_PDF);
        $posto = $t->punto(500010, 4600020);
        $this->assertEqualsWithDelta(260, $posto['x'], 1e-6);
        $this->assertEqualsWithDelta(-480, $posto['y'], 1e-6);
        $this->assertEqualsWithDelta(-170, $t->direzione(100), 1e-9);
        $this->assertNull($t->direzione(null));
        $this->assertEqualsWithDelta(0, $t->scarto, 1e-6);

        // Un punto segnato male si vede; con due soli punti non si può sapere.
        $storto = self::SUL_PDF;
        $storto['C']['x'] += 30;
        $this->assertGreaterThan(5, Trasformazione::fra(self::SUL_DXF, $storto)->scarto);
        $this->assertNull(Trasformazione::fra(array_slice(self::SUL_DXF, 0, 2), $storto)->scarto);
        $this->assertNull(Trasformazione::fra(['A' => ['x' => 0, 'y' => 0]], self::SUL_PDF), 'Un punto solo non basta.');
        $this->assertNull(Trasformazione::fra(['A' => ['x' => 1, 'y' => 1], 'B' => ['x' => 1, 'y' => 1]], self::SUL_PDF));
    }

    public function test_una_foto_del_dxf_si_vede_sul_pdf_e_viceversa(): void
    {
        $this->allinea();
        $punto = $this->fotografa($this->dxf, ['x' => 500010, 'y' => 4600020, 'direzione' => 0, 'apertura' => 50]);
        $altro = $this->fotografa($this->pdf, ['x' => 300, 'y' => -300]);

        // L'app non li chiede, e non li deve vedere.
        $this->assertSame([$altro['id']], array_column($this->getJson("/api/disegni/{$this->pdf->id}/punti-foto")->json(), 'id'));

        $sulPdf = collect($this->getJson("/api/disegni/{$this->pdf->id}/punti-foto?riflessi=1")->assertOk()->json())->keyBy('id');
        $this->assertCount(2, $sulPdf);
        $this->assertArrayNotHasKey('riflesso', $sulPdf[$altro['id']]);
        $riflesso = $sulPdf[$punto['id']];
        $this->assertSame($this->dxf->id, $riflesso['riflesso']['disegno_id']);
        $this->assertEqualsWithDelta(260, $riflesso['x'], 1e-6);
        $this->assertEqualsWithDelta(-480, $riflesso['y'], 1e-6);
        $this->assertEqualsWithDelta(90, $riflesso['direzione'], 1e-9);

        $sulDxf = collect($this->getJson("/api/disegni/{$this->dxf->id}/punti-foto?riflessi=1")->json())->keyBy('id');
        $this->assertEqualsWithDelta(500100, $sulDxf[$altro['id']]['x'], 1e-6);
        $this->assertNull($sulDxf[$altro['id']]['direzione']);
    }

    public function test_il_riquadro_tiene_fuori_gli_altri_piani(): void
    {
        $this->allinea(['min_x' => 500000, 'min_y' => 4600000, 'max_x' => 500100, 'max_y' => 4600050]);
        $dentro = $this->fotografa($this->dxf, ['x' => 500010, 'y' => 4600020]);
        $this->fotografa($this->dxf, ['x' => 500210, 'y' => 4600020]);

        $ids = array_column($this->getJson("/api/disegni/{$this->pdf->id}/punti-foto?riflessi=1")->json(), 'id');
        $this->assertSame([$dentro['id']], $ids);
    }

    public function test_la_firma_si_accorge_delle_foto_e_dei_punti_delle_altre_tavole(): void
    {
        $firma = fn (string $p = '?riflessi=1') => $this->getJson("/api/disegni/{$this->pdf->id}/punti-foto/firma{$p}")->assertOk()->json('firma');
        $id = $this->allinea();
        $senza = $firma('');
        $prima = $firma();

        $this->fotografa($this->dxf, ['x' => 500010, 'y' => 4600020]);
        $dopo = $firma();
        $this->assertNotSame($prima, $dopo);
        $this->assertSame($senza, $firma(''));

        $this->segna($this->pdf, [...self::SUL_PDF, 'C' => ['x' => 201, 'y' => -500]], ['riferimento_id' => $id]);
        $this->assertNotSame($dopo, $firma());
    }

    public function test_l_esportazione_per_wedge_porta_le_foto_del_dxf_sul_pdf(): void
    {
        $this->fotografa($this->dxf, ['x' => 500010, 'y' => 4600020, 'direzione' => 0, 'apertura' => 50]);
        $riepilogo = fn (string $p = '') => $this->getJson("/api/cantieri/{$this->pdf->cantiere_id}/fotografie/wedge/riepilogo{$p}")->assertOk()->json();

        // Prima dei punti comuni la foto resta fuori, e lo si dice.
        $this->assertSame(0, $riepilogo()['foto']);
        $this->assertSame(['Pianta dxf'], $riepilogo()['escluse'][0]['tavole']);
        $this->assertCount(1, $this->wedge()['escluse']);

        $this->allinea();
        $this->fotografa($this->dxf, ['x' => 500010, 'y' => 4600020, 'da_posizionare' => true]);
        $this->assertSame(1, $riepilogo()['foto']);
        $this->assertSame('ancora da posizionare', $riepilogo()['escluse'][0]['motivo']);
        $this->assertSame(0, $riepilogo('?tavole[]=0')['foto'], 'Nessun PDF scelto.');

        $json = $this->wedge("?tavole[]={$this->pdf->id}");
        $this->assertSame(1, $json['versione']);
        $this->assertCount(1, $json['foto']);
        $foto = $json['foto'][0];
        $this->assertSame('pianta.pdf', $foto['planimetria']);
        $this->assertEqualsWithDelta(-90, $foto['angolo'], 1e-9);
        $this->assertEqualsWithDelta(50, $foto['apertura'], 1e-9);
        $this->assertEqualsWithDelta(260, $foto['cantiereboard']['x'], 1e-6);
        $this->assertEqualsWithDelta(-480, $foto['cantiereboard']['y'], 1e-6);
    }

    public function test_l_elenco_dice_quanto_tornano_i_punti_e_se_la_tavola_e_cambiata(): void
    {
        $this->allinea();
        $storto = [...self::SUL_PDF, 'C' => ['x' => 202, 'y' => -500]];
        $r = $this->segna($this->pdf, $storto, ['riferimento_id' => Riferimento::where('nome', 'Primo')->value('id'), 'note' => ['A' => 'Spigolo nord', 'B' => null]]);
        $primo = collect($r['riferimenti'])->firstWhere('nome', 'Primo');
        $this->assertSame(['A' => 'Spigolo nord'], $primo['note']);
        $this->assertFalse($primo['da_ricontrollare']);
        $altra = $primo['altre'][0];
        $this->assertTrue($altra['allineata']);
        // Un metro storto sul PDF: lo scarto si legge in metri, l'unità del DXF.
        $this->assertSame('m', $altra['unita']);
        $this->assertGreaterThan(0.1, $altra['scarto']);
        $this->assertLessThan(1.0, $altra['scarto']);

        $this->pdf->forceFill(['versione' => 2])->save();
        $dopo = collect($this->getJson("/api/disegni/{$this->pdf->id}/punti-comuni")->json('riferimenti'))->firstWhere('nome', 'Primo');
        $this->assertTrue($dopo['da_ricontrollare']);
    }

    public function test_si_rifiutano_i_punti_sbagliati_e_i_riferimenti_di_un_altro_cantiere(): void
    {
        $manda = fn (array $dati) => $this->putJson("/api/disegni/{$this->dxf->id}/punti-comuni", ['nome' => 'Nuovo', 'punti' => self::SUL_DXF, ...$dati]);

        $manda(['punti' => ['A' => ['x' => 1, 'y' => 1], 'B' => ['x' => 1, 'y' => 1]]])->assertStatus(422);
        $manda(['punti' => ['Z' => ['x' => 1, 'y' => 1]]])->assertStatus(422);
        $manda(['punti' => []])->assertStatus(422);
        $manda(['riquadro' => ['min_x' => 5, 'min_y' => 0, 'max_x' => 1, 'max_y' => 1]])->assertStatus(422);

        $altro = Cantiere::withoutGlobalScopes()->where('id', '!=', $this->dxf->cantiere_id)->value('id');
        $estraneo = Riferimento::create(['cantiere_id' => $altro, 'nome' => 'Estraneo']);
        $manda(['riferimento_id' => $estraneo->id])->assertStatus(422);
        $this->deleteJson("/api/disegni/{$this->dxf->id}/punti-comuni/{$estraneo->id}")->assertNotFound();

        $this->allinea();
        $manda(['nome' => 'Primo'])->assertStatus(422);
    }

    public function test_tolto_dall_ultima_tavola_il_riferimento_sparisce(): void
    {
        $id = $this->allinea();
        $this->deleteJson("/api/disegni/{$this->pdf->id}/punti-comuni/{$id}")->assertOk();
        $this->assertNotNull(Riferimento::find($id));

        // Una tavola eliminata si porta via i suoi punti.
        $this->segna($this->pdf, self::SUL_PDF, ['riferimento_id' => $id]);
        $this->pdf->eliminaConIFile();
        $this->assertSame(1, RiferimentoTavola::where('riferimento_id', $id)->count());

        $this->deleteJson("/api/disegni/{$this->dxf->id}/punti-comuni/{$id}")->assertOk();
        $this->assertNull(Riferimento::find($id));
    }
}

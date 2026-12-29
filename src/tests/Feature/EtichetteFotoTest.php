<?php

namespace Tests\Feature;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\CosaDaFare;
use App\Models\Disegno;
use App\Models\NotaCantiere;
use App\Models\PuntoFoto;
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

    /** Una foto attaccata a una nota, a una cosa da fare o a un punto, caricata da `$autore`. */
    private function fotoSu(string $tipo, int $id, int $autore): string
    {
        $foto = Allegato::create([
            'allegabile_type' => $tipo, 'allegabile_id' => $id, 'user_id' => $autore,
            'path' => 'prove/'.uniqid().'.jpg', 'nome' => 'foto.jpg', 'mime' => 'image/jpeg', 'dimensione' => 1, 'ordine' => 1,
        ]);

        return "allegato-{$foto->id}";
    }

    /** @return array<string, bool> chiave => se la cronologia la dice eliminabile */
    private function eliminabili(): array
    {
        return collect($this->getJson("/api/cantieri/{$this->cantiere->id}/fotografie")->assertOk()->json('foto'))
            ->mapWithKeys(fn (array $f) => [$f['chiave'] => $f['eliminabile'] ?? false])
            ->all();
    }

    public function test_ognuno_toglie_le_sue_foto_e_chi_amministra_tutte(): void
    {
        $admin = DueStudi::utente('adminA');
        $editor = DueStudi::utente('editorA');

        // L'editor vede il cantiere ma non ne è il proprietario.
        $this->cantiere->utenti()->syncWithoutDetaching([$editor->id => ['role' => 'member']]);
        $this->assertFalse($this->cantiere->isOwner($editor));

        $tavola = Disegno::withoutGlobalScopes()->where('cantiere_id', $this->cantiere->id)->where('temporaneo', false)->first()
            ?? $this->markTestSkipped('Nella demo il cantiere non ha tavole.');
        $punto = PuntoFoto::create(['cantiere_id' => $this->cantiere->id, 'disegno_id' => $tavola->id, 'user_id' => $admin->id, 'x' => 1, 'y' => 1]);
        $cosa = CosaDaFare::create(['cantiere_id' => $this->cantiere->id, 'user_id' => $admin->id, 'testo' => 'Prova', 'ambito' => CosaDaFare::CANTIERE]);
        $nota = NotaCantiere::create(['cantiere_id' => $this->cantiere->id, 'user_id' => $editor->id, 'testo' => 'Prova', 'data' => now()]);

        $sue = [
            $this->fotoSu('punto_foto', $punto->id, $editor->id),
            $this->fotoSu('cosa_da_fare', $cosa->id, $editor->id),
            $this->fotoSu('cantiere', $this->cantiere->id, $editor->id),
        ];
        $altrui = [
            $this->fotoSu('punto_foto', $punto->id, $admin->id),
            $this->fotoSu('cosa_da_fare', $cosa->id, $admin->id),
            $this->fotoSu('cantiere', $this->cantiere->id, $admin->id),
        ];
        // Una nota è datata e firmata: la foto non si toglie nemmeno a chi l'ha messa.
        $dellaNota = $this->fotoSu('nota', $nota->id, $editor->id);

        $tutte = ['foto' => [...$sue, ...$altrui, $dellaNota]];

        Sanctum::actingAs($editor, ['*']);
        $prima = $this->eliminabili();
        foreach ($sue as $chiave) {
            $this->assertTrue($prima[$chiave]);
        }
        foreach ([...$altrui, $dellaNota] as $chiave) {
            $this->assertFalse($prima[$chiave]);
        }
        $tolte = $this->deleteJson("/api/cantieri/{$this->cantiere->id}/fotografie", $tutte)->assertOk()->json('eliminate');
        $this->assertEqualsCanonicalizing($sue, $tolte);

        Sanctum::actingAs($admin, ['*']);
        $tolte = $this->deleteJson("/api/cantieri/{$this->cantiere->id}/fotografie", $tutte)->assertOk()->json('eliminate');
        $this->assertEqualsCanonicalizing($altrui, $tolte);
        $this->assertArrayHasKey($dellaNota, $this->eliminabili());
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

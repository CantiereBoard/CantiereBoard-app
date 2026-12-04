<?php

namespace Tests\Feature;

use App\Models\PianoSicurezza;
use App\Models\VocePiano;
use App\Services\ComposizionePiano;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le schede II-2 del fascicolo (docs/psc.md, «Le schede II-2»): gli
 * adeguamenti di un intervento quando l'opera cambia rispetto alla II-1.
 *
 * Si parte dal cantiere dello studio A che ha già un PSC (il modulo è acceso)
 * e gli si apre il fascicolo. Ogni prova rimette a posto il database da sola.
 */
class AdeguamentiFascicoloTest extends TestCase
{
    private PianoSicurezza $fascicolo;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();

        $cantiere = PianoSicurezza::where('tipo', PianoSicurezza::PSC)
            ->whereHas('cantiere', fn ($q) => $q->withoutGlobalScopes()->where('organization_id', DueStudi::studioA()))
            ->value('cantiere_id');
        $this->assertNotNull($cantiere, 'Nello studio A non c\'è un cantiere con il PSC: la prova non ha dove partire.');

        $id = $this->postJson("/api/cantieri/{$cantiere}/piani/fascicolo")->assertSuccessful()->json('piano.id');
        $this->fascicolo = PianoSicurezza::findOrFail($id);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function intervento(string $nome): int
    {
        return $this->postJson("/api/piani/{$this->fascicolo->id}/voci", ['nome' => $nome])->assertCreated()->json('id');
    }

    public function test_gli_adeguamenti_si_salvano_puliti_e_in_ordine_di_data(): void
    {
        $id = $this->intervento('Pulizia della copertura');

        $this->putJson("/api/voci-piano/{$id}", ['adeguamenti' => [
            ['data' => '2026-11-20', 'punto' => 'accessi', 'modifica' => '  Botola spostata sul lato nord. ', 'autore' => 'Ing. Rossi'],
            ['data' => '2026-10-02', 'modifica' => 'Linea vita allungata di 6 m.', 'dotazione' => 'Linea vita UNI 11578 tipo C, 24 m.'],
        ]])->assertOk()
            ->assertJsonPath('adeguamenti.0.data', '2026-10-02')
            ->assertJsonPath('adeguamenti.0.punto', null)
            ->assertJsonPath('adeguamenti.1.modifica', 'Botola spostata sul lato nord.')
            ->assertJsonPath('adeguamenti.1.dotazione', null);
    }

    public function test_un_adeguamento_senza_data_o_senza_modifica_si_rifiuta(): void
    {
        $id = $this->intervento('Pulizia della copertura');

        $this->putJson("/api/voci-piano/{$id}", ['adeguamenti' => [['modifica' => 'Botola spostata.']]])
            ->assertStatus(422)->assertJsonValidationErrors('adeguamenti.0.data');
        $this->putJson("/api/voci-piano/{$id}", ['adeguamenti' => [['data' => '2026-11-20', 'modifica' => '']]])
            ->assertStatus(422)->assertJsonValidationErrors('adeguamenti.0.modifica');
        $this->putJson("/api/voci-piano/{$id}", ['adeguamenti' => [['data' => '2026-11-20', 'modifica' => 'X', 'punto' => 'inventato']]])
            ->assertStatus(422)->assertJsonValidationErrors('adeguamenti.0.punto');
    }

    public function test_il_psc_non_ha_adeguamenti(): void
    {
        $psc = PianoSicurezza::where('cantiere_id', $this->fascicolo->cantiere_id)->where('tipo', PianoSicurezza::PSC)->firstOrFail();
        $voce = $psc->voci()->value('id') ?? $this->postJson("/api/piani/{$psc->id}/voci", ['nome' => 'Scavi'])->json('id');

        $this->putJson("/api/voci-piano/{$voce}", ['adeguamenti' => [['data' => '2026-11-20', 'modifica' => 'X']]])
            ->assertStatus(422)->assertJsonValidationErrors('adeguamenti');
    }

    public function test_la_scheda_ii_2_porta_il_numero_della_ii_1_che_adegua(): void
    {
        $this->intervento('Pulizia delle grondaie');
        $id = $this->intervento('Manutenzione della linea vita');
        $this->putJson("/api/voci-piano/{$id}", ['adeguamenti' => [
            ['data' => '2026-11-20', 'punto' => 'sicurezza_luoghi', 'modifica' => 'Aggiunto un ancoraggio sul colmo.', 'autore' => 'Ing. Rossi'],
        ]])->assertOk();

        $testi = collect(app(ComposizionePiano::class)->componi($this->fascicolo->fresh())['blocchi'])
            ->map(fn ($b) => $b['testo'] ?? json_encode($b['righe'] ?? []))->implode("\n");

        $this->assertStringContainsString('Scheda II-1.2 Manutenzione della linea vita', $testi);
        $this->assertStringContainsString('Scheda II-2.2 Manutenzione della linea vita', $testi);
        $this->assertStringContainsString('Adegua la scheda II-1.2.', $testi);
        $this->assertStringContainsString('Adeguamento del 20/11/2026', $testi);
        $this->assertStringContainsString('Sicurezza dei luoghi di lavoro', $testi);
        $this->assertStringNotContainsString('Scheda II-2.1', $testi, 'Un intervento senza adeguamenti ha avuto la sua scheda II-2.');
    }

    public function test_gli_adeguamenti_non_viaggiano_con_la_voce(): void
    {
        $id = $this->intervento('Pulizia della copertura');
        $this->putJson("/api/voci-piano/{$id}", ['adeguamenti' => [['data' => '2026-11-20', 'modifica' => 'Botola spostata.']]])->assertOk();

        // Ripresa nello stesso fascicolo come da un altro piano: arriva la
        // voce, non la storia della sua opera.
        $copia = $this->postJson("/api/piani/{$this->fascicolo->id}/voci", ['da_voce' => $id])->assertCreated();
        $this->assertSame([], $copia->json('adeguamenti'));

        $this->postJson("/api/voci-piano/{$id}/in-libreria", [])->assertSuccessful();
        $this->assertArrayNotHasKey('adeguamenti', VocePiano::findOrFail($id)->contenuto());
    }
}

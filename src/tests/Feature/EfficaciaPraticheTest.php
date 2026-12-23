<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\PraticaEdilizia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Quando una pratica diventa efficace: i giorni dal deposito, le
 * interruzioni per integrazioni che li allungano, la decadenza quando
 * l'integrazione non arriva entro il termine.
 */
class EfficaciaPraticheTest extends TestCase
{
    private Cantiere $cantiere;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();

        $this->cantiere = Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->orderBy('id')->firstOrFail();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::rollBack();
        parent::tearDown();
    }

    private function crea(array $dati)
    {
        return $this->postJson("/api/cantieri/{$this->cantiere->id}/pratiche", [
            'tipo' => 'SCIA alternativa al permesso di costruire',
            'data' => '2027-01-10',
            'giorni_efficacia' => 30,
            ...$dati,
        ]);
    }

    public function test_senza_interruzioni_e_efficace_trenta_giorni_dopo_il_deposito(): void
    {
        Carbon::setTestNow('2027-01-20');
        $this->crea([])->assertCreated()
            ->assertJsonPath('data_efficacia', '2027-02-09')
            ->assertJsonPath('stato', 'in_attesa');

        Carbon::setTestNow('2027-02-09');
        $this->assertSame('efficace', PraticaEdilizia::latest('id')->first()->efficacia()['stato']);
    }

    public function test_i_giorni_di_interruzione_spostano_la_data(): void
    {
        Carbon::setTestNow('2027-03-01');
        $this->crea(['interruzioni' => [
            ['richiesta_il' => '2027-01-25', 'termine_il' => '2027-02-24', 'integrata_il' => '2027-02-04'],
        ]])->assertCreated()
            ->assertJsonPath('giorni_sospensione', 10)
            ->assertJsonPath('data_efficacia', '2027-02-19')
            ->assertJsonPath('stato', 'efficace');
    }

    public function test_un_interruzione_aperta_ferma_la_data_e_dopo_il_termine_la_pratica_decade(): void
    {
        Carbon::setTestNow('2027-02-01');
        $this->crea(['interruzioni' => [
            ['richiesta_il' => '2027-01-25', 'termine_il' => '2027-02-24', 'nota' => 'Relazione geologica'],
        ]])->assertCreated()
            ->assertJsonPath('data_efficacia', null)
            ->assertJsonPath('stato', 'interrotta')
            ->assertJsonPath('integrare_entro', '2027-02-24');

        $pratica = PraticaEdilizia::latest('id')->first();

        // Il giorno del termine si può ancora integrare.
        Carbon::setTestNow('2027-02-24');
        $this->assertSame('interrotta', $pratica->efficacia()['stato']);

        Carbon::setTestNow('2027-02-25');
        $this->assertSame('decaduta', $pratica->efficacia()['stato']);
    }

    public function test_si_rifiutano_due_interruzioni_aperte_e_date_prima_della_richiesta(): void
    {
        $this->crea(['interruzioni' => [
            ['richiesta_il' => '2027-01-20'],
            ['richiesta_il' => '2027-01-25'],
        ]])->assertStatus(422)->assertJsonValidationErrors('interruzioni');

        $this->crea(['interruzioni' => [
            ['richiesta_il' => '2027-01-25', 'integrata_il' => '2027-01-20'],
        ]])->assertStatus(422)->assertJsonValidationErrors('interruzioni.0.integrata_il');
    }

    public function test_una_pratica_senza_termine_non_ha_stato(): void
    {
        $this->crea(['tipo' => 'Comunicazione di fine lavori', 'giorni_efficacia' => null])
            ->assertCreated()
            ->assertJsonPath('stato', null)
            ->assertJsonPath('interruzioni', []);
    }
}

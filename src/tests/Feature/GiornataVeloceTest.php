<?php

namespace Tests\Feature;

use App\Models\CalendarioPersonale;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * La giornata si apre senza aspettare ciò che non le serve: gli eventi dei
 * calendari esterni hanno una rotta loro, e la dashboard calcola solo i
 * riquadri chiesti.
 */
class GiornataVeloceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_il_foglio_non_legge_i_calendari_e_gli_eventi_si_chiedono_a_parte(): void
    {
        $this->getJson('/api/profilo/giornata')
            ->assertOk()
            ->assertJsonMissingPath('eventi')
            ->assertJsonStructure(['impegni', 'telefonate', 'rimasti', 'calendari']);

        $this->getJson('/api/profilo/giornata/eventi')
            ->assertOk()
            ->assertJsonStructure(['eventi', 'errori_calendari']);
    }

    public function test_gli_eventi_sono_solo_dei_propri_calendari(): void
    {
        // Un calendario dell'altro studio, guasto: se lo leggesse, il suo
        // errore comparirebbe fra quelli di chi guarda.
        CalendarioPersonale::create([
            'user_id' => DueStudi::utente('adminB')->id,
            'nome' => 'Altrui',
            'url' => 'https://esempio.invalid/altrui.ics',
            'colore' => '#7c4dbd',
            'attivo' => true,
        ]);

        $errori = $this->getJson('/api/profilo/giornata/eventi')->assertOk()->json('errori_calendari');
        $this->assertNotContains('Altrui', array_column($errori, 'nome'));
    }

    public function test_la_dashboard_calcola_solo_i_riquadri_chiesti(): void
    {
        $intera = $this->getJson('/api/mia-dashboard')->assertOk();
        $this->assertNotNull($intera->json('settimana'), 'Senza filtro la settimana deve esserci (modulo gantt attivo?)');

        $filtrata = $this->getJson('/api/mia-dashboard?riquadri=da_fare,promemoria')->assertOk();
        $this->assertNull($filtrata->json('settimana'));
        $this->assertNull($filtrata->json('lavorazioni'));
        $this->assertSame($intera->json('da_fare'), $filtrata->json('da_fare'));
        $this->assertSame($intera->json('promemoria'), $filtrata->json('promemoria'));
        // Interruttori e preferenze non sono riquadri: ci sono sempre.
        $this->assertSame($intera->json('elenco_cantieri'), $filtrata->json('elenco_cantieri'));
    }
}

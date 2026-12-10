<?php

namespace Tests\Feature;

use App\Models\ImpegnoGiornata;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Gli impegni non spuntati dei giorni passati si ripresentano sui fogli dopo:
 * solo quelli di chi guarda, solo quelli non fatti, e mai quelli che devono
 * ancora venire.
 */
class ImpegniRimastiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();
        ImpegnoGiornata::query()->delete();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function impegno(string $titolo, CarbonImmutable $data, bool $fatto = false, string $utente = 'adminA'): ImpegnoGiornata
    {
        return ImpegnoGiornata::create([
            'user_id' => DueStudi::utente($utente)->id,
            'data' => $data->toDateString(),
            'ora_inizio' => '09:00',
            'ora_fine' => '10:00',
            'titolo' => $titolo,
            'origine' => 'manuale',
            'fatto' => $fatto,
        ]);
    }

    private function rimasti(CarbonImmutable $giorno): array
    {
        $risposta = $this->getJson('/api/profilo/giornata?data='.$giorno->toDateString())->assertOk();

        return array_column($risposta->json('rimasti.voci'), 'titolo');
    }

    public function test_un_impegno_non_fatto_di_ieri_si_ripresenta_oggi_e_dopo(): void
    {
        $oggi = CarbonImmutable::today();
        $this->impegno('saltato', $oggi->subDay());
        $this->impegno('fatto', $oggi->subDays(2), fatto: true);
        $this->impegno('di oggi', $oggi);
        $this->impegno('altrui', $oggi->subDay(), utente: 'adminB');

        $this->assertSame(['saltato'], $this->rimasti($oggi));
        $this->assertSame(['saltato'], $this->rimasti($oggi->addDays(3)));
    }

    public function test_guardando_avanti_quello_che_deve_ancora_venire_non_e_rimasto_indietro(): void
    {
        $oggi = CarbonImmutable::today();
        $this->impegno('domani', $oggi->addDay());

        $this->assertSame([], $this->rimasti($oggi->addDays(5)));
    }

    public function test_su_un_giorno_passato_contano_solo_quelli_di_prima(): void
    {
        $oggi = CarbonImmutable::today();
        $this->impegno('vecchio', $oggi->subDays(5));
        $this->impegno('recente', $oggi->subDay());

        $this->assertSame(['vecchio'], $this->rimasti($oggi->subDays(3)));
        $this->assertSame(['recente', 'vecchio'], $this->rimasti($oggi));
    }
}

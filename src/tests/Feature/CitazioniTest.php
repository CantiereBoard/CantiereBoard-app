<?php

namespace Tests\Feature;

use App\Models\Impresa;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CantiereCondiviso;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Chi si può citare con @ (docs/citazioni.md): prima l'anagrafica del
 * cantiere, poi il resto della rubrica dello studio — ma la rubrica solo a chi
 * è dello studio.
 *
 * Che l'ospite non veda la rubrica di chi lo ospita lo controlla anche
 * OspitiTest, che cerca il segno di A in ogni lettura del cantiere condiviso;
 * qui si dice in chiaro, e si controlla il caso che quella prova non vede: che
 * chi è dello studio la rubrica la abbia davvero, e soltanto la sua.
 */
class CitazioniTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
    }

    public function test_dopo_il_cantiere_viene_la_rubrica_dello_studio(): void
    {
        $c = DueStudi::cantiereCondiviso();
        Sanctum::actingAs(User::where('email', 'olga@a.example')->firstOrFail(), ['*']);

        $elenco = collect($this->getJson("/api/cantieri/{$c}/citabili")->assertOk()->json());
        $fuori = $elenco->where('fuori', true);

        // L'impresa del cantiere c'è, una volta sola, e non come «fuori».
        $delCantiere = $elenco->where('nome', CantiereCondiviso::IMPRESA)->where('tipo', 'impresa');
        $this->assertCount(1, $delCantiere);
        $this->assertNull($delCantiere->first()['fuori'] ?? null);

        // Le imprese della demo di A, che sul cantiere condiviso non stanno.
        $this->assertNotEmpty($fuori->where('tipo', 'impresa'), 'La rubrica dello studio non è arrivata.');

        // Prima tutte quelle del cantiere, poi la rubrica.
        $primaFuori = $elenco->search(fn ($p) => ! empty($p['fuori']));
        $this->assertTrue($elenco->slice($primaFuori)->every(fn ($p) => ! empty($p['fuori'])), 'La rubrica si mescola a quelli del cantiere.');

        // Solo dello studio A.
        $studi = Impresa::withoutGlobalScopes()->whereIn('id', $fuori->where('tipo', 'impresa')->pluck('id'))->distinct()->pluck('organization_id')->all();
        $this->assertSame([DueStudi::studioA()], array_map('intval', $studi));
    }

    public function test_l_ospite_cita_solo_chi_sta_nel_cantiere(): void
    {
        $c = DueStudi::cantiereCondiviso();
        Sanctum::actingAs(DueStudi::utente('editorB'), ['*']);

        $elenco = collect($this->getJson("/api/cantieri/{$c}/citabili")->assertOk()->json());

        $this->assertNotEmpty($elenco->where('nome', CantiereCondiviso::IMPRESA));
        $this->assertEmpty($elenco->where('fuori', true), "All'ospite è arrivata la rubrica dello studio che lo ospita.");
    }
}

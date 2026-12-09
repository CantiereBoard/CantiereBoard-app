<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\Lucido;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Più fogli di appunti uniti in uno: i tratti finiscono tutti nel primo, gli
 * altri spariscono, e i link che li mostravano mostrano il foglio unito. Tutto
 * o niente: un'unione rifiutata non tocca nessun foglio.
 */
class UnioneAppuntiTest extends TestCase
{
    private Disegno $disegno;

    private Lucido $primo;

    private Lucido $secondo;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();

        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->whereHas('lucidi', null, '>=', 2)
            ->orderBy('id')
            ->firstOrFail();

        [$this->primo, $this->secondo] = $this->disegno->lucidi()->reorder('id')->take(2)->get()->all();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function unisci(array $corpo)
    {
        return $this->postJson("/api/disegni/{$this->disegno->id}/lucidi/unisci", $corpo);
    }

    public function test_i_tratti_vanno_nel_primo_foglio_e_gli_altri_spariscono(): void
    {
        $tratti = [...$this->secondo->tratti, ...$this->primo->tratti];
        $quanti = $this->disegno->lucidi()->count();

        // Il nome del foglio assorbito si può riprendere: se ne va con lui.
        $risposta = $this->unisci(['lucidi' => [$this->secondo->id, $this->primo->id], 'nome' => $this->primo->nome])
            ->assertOk();

        $this->assertCount($quanti - 1, $risposta->json());
        $this->assertNull(Lucido::find($this->primo->id));

        $unito = Lucido::findOrFail($this->secondo->id);
        $this->assertSame($this->primo->nome, $unito->nome);
        $this->assertEquals($tratti, $unito->tratti, 'I tratti vanno in coda nell\'ordine dato.');
    }

    public function test_i_link_che_mostravano_un_foglio_assorbito_mostrano_quello_unito(): void
    {
        $stato = ['accesi' => [], 'spenti' => [], 'colori' => 'originali', 'vista' => ['min_x' => 0, 'min_y' => 0, 'max_x' => 1, 'max_y' => 1]];
        $soloSecondo = $this->postJson("/api/disegni/{$this->disegno->id}/link", ['stato' => $stato, 'lucidi' => [$this->secondo->id]])->json('id');
        $tutti = $this->postJson("/api/disegni/{$this->disegno->id}/link", ['stato' => $stato, 'lucidi' => [$this->primo->id, $this->secondo->id]])->json('id');

        $this->unisci(['lucidi' => [$this->primo->id, $this->secondo->id], 'nome' => 'Sopralluoghi'])->assertOk();

        $this->assertSame([$this->primo->id], $this->disegno->link()->findOrFail($soloSecondo)->lucidi);
        $this->assertSame([$this->primo->id], $this->disegno->link()->findOrFail($tutti)->lucidi, 'Una volta sola, non due.');
    }

    public function test_un_unione_sbagliata_non_tocca_niente(): void
    {
        $altroDisegno = Lucido::where('disegno_id', '!=', $this->disegno->id)->value('id');

        $this->unisci(['lucidi' => [$this->primo->id], 'nome' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('lucidi');
        $this->unisci(['lucidi' => [$this->primo->id, $altroDisegno], 'nome' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('lucidi.1');
        $this->unisci(['lucidi' => [$this->primo->id, $this->primo->id], 'nome' => 'X'])->assertUnprocessable();

        // Troppi tratti insieme: il tetto di un foglio vale anche qui.
        $troppi = array_fill(0, 4000, ['colore' => '#d32f2f', 'spessore' => 0.05, 'punti' => [0, 0, 1, 1]]);
        $this->primo->update(['tratti' => $troppi]);
        $this->secondo->update(['tratti' => $troppi]);
        $this->unisci(['lucidi' => [$this->primo->id, $this->secondo->id], 'nome' => 'X'])
            ->assertUnprocessable()->assertJsonValidationErrors('lucidi');

        $this->assertNotNull(Lucido::find($this->secondo->id));
        $this->assertCount(4000, Lucido::findOrFail($this->primo->id)->tratti);

        // Il nome di un terzo foglio, che resta, è occupato.
        $terzo = $this->disegno->lucidi()->create(['nome' => 'Terzo', 'tratti' => [], 'user_id' => DueStudi::utente('adminA')->id]);
        $this->primo->update(['tratti' => []]);
        $this->unisci(['lucidi' => [$this->primo->id, $this->secondo->id], 'nome' => $terzo->nome])
            ->assertUnprocessable()->assertJsonValidationErrors('nome');
    }
}

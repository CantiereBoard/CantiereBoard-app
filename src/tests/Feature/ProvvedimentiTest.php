<?php

namespace Tests\Feature;

use App\Mail\VerbaleInviato;
use App\Models\Verbale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * I provvedimenti del CSE (docs/verbali.md, «I provvedimenti del CSE»): la
 * catena contestazione → segnalazione → comunicazione all'ASL, la sospensione
 * e la ripresa.
 *
 * Il seeder della demo ne crea una catena nello studio A — una contestazione
 * inviata senza adeguamento e la segnalazione in bozza — e da lì si parte.
 * Ogni prova rimette a posto il database da sola.
 */
class ProvvedimentiTest extends TestCase
{
    private Verbale $contestazione;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        Mail::fake();
        DB::beginTransaction();

        $this->contestazione = Verbale::where('tipo', Verbale::PROVVEDIMENTO)
            ->where('provvedimento', 'contestazione')
            ->whereHas('cantiere', fn ($q) => $q->withoutGlobalScopes()->where('organization_id', DueStudi::studioA()))
            ->firstOrFail();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_la_demo_ha_la_catena(): void
    {
        $c = $this->contestazione;

        $this->assertTrue($c->isInviato());
        $this->assertSame('non_adeguato', $c->esito);
        $this->assertSame('segnalazione', $c->seguiti()->value('provvedimento'));
        $this->assertNotEmpty($c->destinatari, 'La contestazione è partita senza destinatari.');
    }

    public function test_una_contestazione_non_parte_senza_impresa_ne_inosservanze(): void
    {
        $cantiere = $this->contestazione->cantiere_id;
        $base = ['tipo' => 'provvedimento', 'provvedimento' => 'contestazione', 'data_verbale' => today()->toDateString()];

        $id = $this->postJson("/api/cantieri/{$cantiere}/verbali", $base)->assertCreated()->json('id');

        $this->postJson("/api/verbali/{$id}/invia", $base)->assertStatus(422)->assertSee('imprese');

        $impresa = $this->contestazione->impresePresenti()->value('imprese.id');
        $this->postJson("/api/verbali/{$id}/invia", $base + ['imprese_presenti' => [$impresa]])
            ->assertStatus(422)->assertSee('inosservanz');

        $this->postJson("/api/verbali/{$id}/invia", $base + ['imprese_presenti' => [$impresa], 'inosservanze' => ['ordine']])
            ->assertOk()->assertJsonPath('stato', 'inviato');

        Mail::assertSent(VerbaleInviato::class);
    }

    public function test_la_contestazione_va_all_impresa_la_segnalazione_no(): void
    {
        $impresa = $this->contestazione->impresePresenti()->with('indirizziEmail')->firstOrFail();
        $indirizzi = $impresa->indirizzi();
        $this->assertNotEmpty($indirizzi, 'L\'impresa della demo non ha indirizzi: la prova non direbbe niente.');

        $this->assertNotEmpty(array_intersect($indirizzi, $this->contestazione->destinatari), 'La contestazione non è arrivata all\'impresa contestata.');

        $segnalazione = $this->contestazione->seguiti()->firstOrFail();
        $dati = [
            'tipo' => 'provvedimento', 'provvedimento' => 'segnalazione', 'data_verbale' => today()->toDateString(),
            'imprese_presenti' => [$impresa->id], 'inosservanze' => ['pos'], 'proposte' => ['allontanamento'],
            'precedente_id' => $this->contestazione->id,
        ];
        $inviata = $this->postJson("/api/verbali/{$segnalazione->id}/invia", $dati)->assertOk();

        $this->assertSame([], array_values(array_intersect($indirizzi, $inviata->json('destinatari'))), 'La segnalazione al committente è arrivata anche all\'impresa.');
    }

    public function test_l_esito_si_scrive_solo_dopo_l_invio_e_fra_quelli_della_specie(): void
    {
        $bozza = $this->contestazione->seguiti()->firstOrFail();
        $this->putJson("/api/verbali/{$bozza->id}/esito", ['esito' => 'adottati', 'esito_il' => today()->toDateString()])->assertStatus(422);

        $id = $this->contestazione->id;
        $this->putJson("/api/verbali/{$id}/esito", ['esito' => 'adottati', 'esito_il' => today()->toDateString()])->assertStatus(422);
        $this->putJson("/api/verbali/{$id}/esito", ['esito' => 'adeguato'])->assertStatus(422);
        $this->putJson("/api/verbali/{$id}/esito", ['esito' => 'adeguato', 'esito_il' => today()->toDateString()])
            ->assertOk()->assertJsonPath('esito', 'adeguato');
    }

    public function test_il_precedente_dev_essere_dello_stesso_cantiere(): void
    {
        $altro = Verbale::where('cantiere_id', '<>', $this->contestazione->cantiere_id)
            ->whereHas('cantiere', fn ($q) => $q->withoutGlobalScopes()->where('organization_id', DueStudi::studioA()))
            ->value('cantiere_id');
        $this->assertNotNull($altro);

        $this->postJson("/api/cantieri/{$altro}/verbali", [
            'tipo' => 'provvedimento', 'provvedimento' => 'segnalazione', 'data_verbale' => today()->toDateString(),
            'precedente_id' => $this->contestazione->id,
        ])->assertStatus(422)->assertJsonValidationErrors('precedente_id');
    }

    public function test_la_ripresa_chiude_la_sospensione(): void
    {
        $cantiere = $this->contestazione->cantiere_id;
        $impresa = $this->contestazione->impresePresenti()->value('imprese.id');
        $sospensione = [
            'tipo' => 'provvedimento', 'provvedimento' => 'sospensione', 'data_verbale' => today()->subDay()->toDateString(),
            'contenuto' => 'Ponteggio senza parapetti al terzo impalcato.', 'imprese_presenti' => [$impresa],
        ];
        $id = $this->postJson("/api/cantieri/{$cantiere}/verbali", $sospensione)->assertCreated()->json('id');
        $this->postJson("/api/verbali/{$id}/invia", $sospensione)->assertOk();

        $ripresa = [
            'tipo' => 'provvedimento', 'provvedimento' => 'ripresa', 'data_verbale' => today()->toDateString(),
            'imprese_presenti' => [$impresa], 'precedente_id' => $id,
        ];
        $idRipresa = $this->postJson("/api/cantieri/{$cantiere}/verbali", $ripresa)->assertCreated()->json('id');
        $this->postJson("/api/verbali/{$idRipresa}/invia", $ripresa)->assertOk();

        $chiusa = Verbale::findOrFail($id);
        $this->assertSame('ripresa', $chiusa->esito);
        $this->assertSame(today()->toDateString(), $chiusa->esito_il->toDateString());
    }

    public function test_il_pdf_porta_il_nome_del_provvedimento(): void
    {
        $risposta = $this->get("/api/verbali/{$this->contestazione->id}/pdf")->assertOk();

        $this->assertStringContainsString('contestazione scritta', (string) $risposta->headers->get('content-disposition'));
    }
}

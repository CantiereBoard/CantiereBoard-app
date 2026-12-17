<?php

namespace Tests\Feature;

use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\Lucido;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Il link in sola lettura a una tavola: chi ce l'ha la vede come la vuole chi
 * l'ha mandata — versione, livelli, fogli — e la segue: un foglio corretto si
 * vede corretto, uno eliminato sparisce. Chi non ce l'ha, o ha un link
 * revocato, non trova niente; e dalla pagina pubblica non escono riferimenti
 * all'archivio dello studio.
 */
class LinkDisegnoTest extends TestCase
{
    /** La pianta della demo: un DXF in due versioni, con due fogli di appunti. */
    private Disegno $disegno;

    private Lucido $foglio;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();

        $this->disegno = Disegno::query()
            ->where('temporaneo', false)
            ->where('formato', '!=', Disegno::FORMATO_PDF)
            ->where('versione', '>', 1)
            ->whereIn('cantiere_id', Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->select('id'))
            ->orderBy('id')
            ->firstOrFail();
        $this->foglio = $this->disegno->lucidi()->where('nome', 'like', 'Sopralluogo architrave%')->firstOrFail();

        $this->come(DueStudi::utente('adminA'));
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function come(?User $utente): void
    {
        app('auth')->forgetGuards();

        if ($utente) {
            Sanctum::actingAs($utente, ['*']);
        }
    }

    /** @return array<string, mixed> */
    private function corpo(array $altro = []): array
    {
        return $altro + [
            'nome' => 'Impresa Rossi',
            'stato' => [
                'accesi' => ['MURI', '0'],
                'spenti' => ['ARREDI'],
                'trasparenze' => ['0' => 40, 'MURI' => 0],
                'colori' => 'grigi',
                'livelli_a_colori' => ['MURI'],
                'vista' => ['min_x' => -5, 'min_y' => 2, 'max_x' => 120.5, 'max_y' => 80],
            ],
            'lucidi' => [$this->foglio->id],
        ];
    }

    /** La pagina pubblica, chiesta da chi non è collegato. */
    private function pubblica(string $token): array
    {
        $this->come(null);
        $json = $this->getJson("/api/pub/disegni/{$token}")->assertOk()->json();
        $this->come(DueStudi::utente('adminA'));

        return $json;
    }

    public function test_chi_ha_il_link_vede_la_tavola_scelta_e_niente_altro(): void
    {
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();

        $this->assertSame('Impresa Rossi', $link['nome']);
        $this->assertNull($link['versione'], 'Senza scelta il link segue l\'ultima versione.');
        $this->assertGreaterThanOrEqual(40, strlen($link['token']));

        $this->getJson("/api/disegni/{$this->disegno->id}/link")->assertOk()->assertJsonFragment(['token' => $link['token']]);

        $pagina = $this->pubblica($link['token']);

        $this->assertSame($this->disegno->nome, $pagina['disegno']['nome']);
        $this->assertSame('grigi', $pagina['stato']['colori']);
        $this->assertSame(['ARREDI'], $pagina['stato']['spenti']);
        // Il livello «0» resta: è una chiave intera per PHP. Quello a zero no.
        $this->assertSame([40], array_values($pagina['stato']['trasparenze']));
        $this->assertEquals(120.5, $pagina['stato']['vista']['max_x']);
        $this->assertSame([$this->foglio->nome], array_column($pagina['disegno']['lucidi'], 'nome'));
        $this->assertSame($this->disegno->versione, $pagina['versione']['numero']);
        $this->assertTrue($pagina['versione']['ultima']);

        $this->assertArrayNotHasKey('id', $pagina['cantiere']);
        $this->assertArrayNotHasKey('id', $pagina['disegno']);
        $json = json_encode($pagina);
        foreach (['cantiere_id', 'file_path', 'dxf_path', 'caricato_da', 'scritto_da', 'user_id', 'token'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $json);
        }

        $this->come(null);
        $this->get("/api/pub/disegni/{$link['token']}/file")->assertOk();
    }

    public function test_il_link_segue_gli_appunti_corretti_ed_eliminati(): void
    {
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();
        $prima = $this->pubblica($link['token']);

        // Il foglio si corregge: chi ha il link vede la correzione, e la
        // firma cambia, così la pagina aperta se ne accorge.
        $tratto = ['colore' => '#1570ef', 'spessore' => 0.05, 'punti' => [1, 1, 2, 2]];
        $this->travelTo(now()->addMinute());
        $this->putJson("/api/lucidi/{$this->foglio->id}", ['nome' => $this->foglio->nome, 'tratti' => [$tratto]])->assertOk();

        $dopo = $this->pubblica($link['token']);
        $this->assertEquals([$tratto['punti']], array_column($dopo['disegno']['lucidi'][0]['tratti'], 'punti'));
        $this->assertNotSame($prima['firma'], $dopo['firma']);

        // Il foglio si elimina: dal link sparisce.
        $this->deleteJson("/api/lucidi/{$this->foglio->id}")->assertStatus(204);
        $this->assertSame([], $this->pubblica($link['token'])['disegno']['lucidi']);
    }

    public function test_la_versione_si_sceglie_e_si_cambia_senza_cambiare_indirizzo(): void
    {
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo(['versione' => 1]))->assertCreated()->json();

        $pagina = $this->pubblica($link['token']);
        $this->assertSame(1, $pagina['versione']['numero']);
        $this->assertFalse($pagina['versione']['ultima']);
        $this->come(null);
        $this->get("/api/pub/disegni/{$link['token']}/file")->assertOk();
        $this->come(DueStudi::utente('adminA'));

        // Torna a seguire l'ultima, poi cambia livelli e fogli: stesso token.
        $this->putJson("/api/link-disegni/{$link['id']}", ['versione' => null])->assertOk()->assertJsonPath('token', $link['token']);
        $this->assertTrue($this->pubblica($link['token'])['versione']['ultima']);

        $nuovoStato = $this->corpo()['stato'];
        $nuovoStato['spenti'] = ['MURI'];
        $nuovoStato['accesi'] = ['ARREDI'];
        $this->putJson("/api/link-disegni/{$link['id']}", ['stato' => $nuovoStato, 'lucidi' => []])->assertOk();

        $pagina = $this->pubblica($link['token']);
        $this->assertSame(['MURI'], $pagina['stato']['spenti']);
        $this->assertSame([], $pagina['disegno']['lucidi']);

        $this->putJson("/api/link-disegni/{$link['id']}", ['versione' => 99])
            ->assertUnprocessable()->assertJsonValidationErrors('versione');
    }

    public function test_un_link_revocato_o_inventato_non_porta_a_niente(): void
    {
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();

        $this->getJson('/api/pub/disegni/'.str_repeat('x', 40))->assertNotFound();

        $this->deleteJson("/api/link-disegni/{$link['id']}")->assertStatus(204);

        $this->come(null);
        $this->getJson("/api/pub/disegni/{$link['token']}")->assertNotFound();
        $this->get("/api/pub/disegni/{$link['token']}/file")->assertNotFound();
    }

    public function test_un_cantiere_archiviato_spegne_i_suoi_link(): void
    {
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();

        Cantiere::withoutGlobalScopes()->findOrFail($this->disegno->cantiere_id)->archivia();

        $this->come(null);
        $this->getJson("/api/pub/disegni/{$link['token']}")->assertNotFound();
    }

    public function test_i_fogli_di_un_altra_tavola_non_entrano_nel_link(): void
    {
        $altro = Lucido::where('disegno_id', '!=', $this->disegno->id)->value('id');
        $this->assertNotNull($altro);

        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo(['lucidi' => [$altro, $this->foglio->id]]))
            ->assertCreated()->json();

        $this->assertSame([$this->foglio->id], $link['lucidi']);
    }

    public function test_gli_interruttori_si_scelgono_e_si_cambiano(): void
    {
        // Senza scelta il link non ne ha: resta «guarda questo».
        $semplice = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();
        $this->assertNull($semplice['interruttori']);
        $this->assertSame([], $this->pubblica($semplice['token'])['interruttori']);

        // Doppioni tolti, ordine tenuto, e il livello «0» resta una stringa.
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo(['interruttori' => ['ARREDI', '0', 'ARREDI']]))
            ->assertCreated()->json();
        $this->assertSame(['ARREDI', '0'], $link['interruttori']);
        $this->assertSame(['ARREDI', '0'], $this->pubblica($link['token'])['interruttori']);

        // Si cambiano dall'elenco senza cambiare indirizzo, e la firma cambia:
        // la pagina aperta se ne accorge.
        $firma = $this->pubblica($link['token'])['firma'];
        $this->travel(2)->seconds();
        $this->putJson("/api/link-disegni/{$link['id']}", ['interruttori' => ['MURI']])
            ->assertOk()->assertJsonPath('token', $link['token']);
        $pagina = $this->pubblica($link['token']);
        $this->assertSame(['MURI'], $pagina['interruttori']);
        $this->assertNotSame($firma, $pagina['firma']);

        // Un elenco vuoto li toglie tutti; cambiare altro non li tocca.
        $this->putJson("/api/link-disegni/{$link['id']}", ['interruttori' => []])->assertOk()->assertJsonPath('interruttori', null);
        $this->putJson("/api/link-disegni/{$semplice['id']}", ['interruttori' => ['MURI']])->assertOk();
        $this->putJson("/api/link-disegni/{$semplice['id']}", ['versione' => null])->assertOk()->assertJsonPath('interruttori', ['MURI']);

        $troppi = array_map(fn ($i) => "L{$i}", range(1, 21));
        $this->putJson("/api/link-disegni/{$link['id']}", ['interruttori' => $troppi])
            ->assertUnprocessable()->assertJsonValidationErrors('interruttori');
    }

    public function test_i_livelli_visibili_si_cambiano_su_un_link_gia_mandato(): void
    {
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo(['interruttori' => ['MURI']]))
            ->assertCreated()->json();

        // L'elenco porta lo stato: è da lì che si leggono le spunte.
        $elenco = $this->getJson("/api/disegni/{$this->disegno->id}/link")->assertOk()->json();
        $stato = collect($elenco)->firstWhere('id', $link['id'])['stato'];
        $this->assertSame(['ARREDI'], $stato['spenti']);

        // Si spegne MURI e si accende ARREDI rimandando lo stato com'era:
        // l'inquadratura e i colori non cambiano, gli appunti nemmeno.
        $stato['accesi'] = ['ARREDI', '0'];
        $stato['spenti'] = ['MURI'];
        $this->putJson("/api/link-disegni/{$link['id']}", ['stato' => $stato, 'interruttori' => ['ARREDI']])->assertOk();

        $pagina = $this->pubblica($link['token']);
        $this->assertSame(['MURI'], $pagina['stato']['spenti']);
        $this->assertSame(['ARREDI', '0'], $pagina['stato']['accesi']);
        $this->assertSame(['ARREDI'], $pagina['interruttori']);
        $this->assertEquals(120.5, $pagina['stato']['vista']['max_x']);
        $this->assertSame('grigi', $pagina['stato']['colori']);
        $this->assertSame([$this->foglio->nome], array_column($pagina['disegno']['lucidi'], 'nome'));
    }

    public function test_gli_interruttori_si_rinominano(): void
    {
        // Solo per i livelli che sono interruttori, e senza nomi vuoti o
        // uguali al livello; il livello «0» resta una stringa.
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo([
            'interruttori' => ['ARREDI', '0'],
            'etichette' => [
                ['livello' => '0', 'nome' => ' Base '],
                ['livello' => 'ARREDI', 'nome' => 'ARREDI'],
                ['livello' => 'MURI', 'nome' => 'Muri'],
            ],
        ]))->assertCreated()->json();
        $this->assertSame([['livello' => '0', 'nome' => 'Base']], $link['etichette']);
        $this->assertSame([['livello' => '0', 'nome' => 'Base']], $this->pubblica($link['token'])['etichette']);

        // Cambiare solo gli interruttori tiene i nomi di quelli che restano...
        $this->putJson("/api/link-disegni/{$link['id']}", ['interruttori' => ['0', 'MURI']])
            ->assertOk()->assertJsonPath('etichette', [['livello' => '0', 'nome' => 'Base']]);
        // ...e toglierli toglie anche i nomi.
        $this->putJson("/api/link-disegni/{$link['id']}", ['interruttori' => ['MURI']])
            ->assertOk()->assertJsonPath('etichette', null);

        $this->putJson("/api/link-disegni/{$link['id']}", ['etichette' => [['livello' => 'MURI', 'nome' => str_repeat('x', 41)]]])
            ->assertUnprocessable()->assertJsonValidationErrors('etichette.0.nome');
        $this->assertSame([], $this->pubblica($link['token'])['etichette']);
    }

    public function test_il_metro_c_e_solo_se_chi_manda_lo_concede(): void
    {
        // Di base no: il link è «guarda questo».
        $link = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo())->assertCreated()->json();
        $this->assertFalse($link['misura']);
        $this->assertFalse($this->pubblica($link['token'])['misura']);

        $conMetro = $this->postJson("/api/disegni/{$this->disegno->id}/link", $this->corpo(['misura' => true]))
            ->assertCreated()->json();
        $this->assertTrue($this->pubblica($conMetro['token'])['misura']);

        // Si cambia dall'elenco, e la firma cambia: la pagina aperta ricarica.
        $firma = $this->pubblica($link['token'])['firma'];
        $this->travel(2)->seconds();
        $this->putJson("/api/link-disegni/{$link['id']}", ['misura' => true])->assertOk()->assertJsonPath('misura', true);
        $pagina = $this->pubblica($link['token']);
        $this->assertTrue($pagina['misura']);
        $this->assertNotSame($firma, $pagina['firma']);

        // Cambiare altro non lo tocca.
        $this->putJson("/api/link-disegni/{$link['id']}", ['nome' => 'Altro'])->assertOk()->assertJsonPath('misura', true);
    }

    public function test_lo_stato_va_validato(): void
    {
        $corpo = $this->corpo();
        $corpo['stato']['vista']['max_x'] = -10;
        $corpo['stato']['colori'] = 'arcobaleno';

        $this->postJson("/api/disegni/{$this->disegno->id}/link", $corpo)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stato.vista.max_x', 'stato.colori']);
    }
}

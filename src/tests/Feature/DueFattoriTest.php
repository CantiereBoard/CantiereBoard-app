<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DueFattori;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * La verifica in due passaggi: i codici sono quelli delle app, l'accesso li
 * chiede solo a chi l'ha accesa, un codice vale una volta, i codici di
 * riserva anche, e chi amministra può toglierla.
 */
class DueFattoriTest extends TestCase
{
    private const PASSWORD = 'Prova-Due-Fattori-2026';

    private User $utente;

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();

        $this->utente = DueStudi::utente('editorA');
        $this->utente->password = self::PASSWORD;
        $this->utente->save();
        RateLimiter::clear('login:'.strtolower($this->utente->email));
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_i_codici_sono_quelli_dell_rfc_6238(): void
    {
        // Il vettore di prova dell'RFC 6238 per SHA1: seme «12345678901234567890»
        // in base32, all'istante 59 il codice a otto cifre è 94287082, cioè
        // 287082 a sei.
        $segreto = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $this->assertSame('287082', Totp::codice($segreto, Totp::passo(59)));
        $this->assertSame('081804', Totp::codice($segreto, Totp::passo(1111111109)));
        $this->assertSame(32, strlen(Totp::nuovoSegreto()));
    }

    public function test_senza_verifica_si_entra_con_la_sola_password(): void
    {
        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonStructure(['token']);
    }

    public function test_accesa_la_verifica_l_accesso_chiede_il_codice_e_lo_usa_una_volta(): void
    {
        $segreto = $this->accendi();

        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertExactJson(['serve_codice' => true]);

        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD, 'codice' => '000000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('codice');

        $codice = $this->codiceDopoUltimo($segreto);
        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD, 'codice' => $codice])
            ->assertOk()
            ->assertJsonStructure(['token']);

        // Lo stesso codice, una seconda volta, non apre più.
        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD, 'codice' => $codice])
            ->assertStatus(422);
    }

    public function test_la_password_sbagliata_non_rivela_se_serve_il_codice(): void
    {
        $this->accendi();

        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => 'sbagliata'])
            ->assertStatus(422)
            ->assertJsonMissing(['serve_codice' => true]);
    }

    public function test_un_codice_di_riserva_vale_una_volta_sola(): void
    {
        $this->accendi();
        $riserva = $this->riserva;

        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD, 'codice' => strtoupper($riserva[0])])
            ->assertOk()
            ->assertJsonStructure(['token']);
        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD, 'codice' => $riserva[0]])
            ->assertStatus(422);

        $this->assertSame(DueFattori::CODICI_RISERVA - 1, DueFattori::codiciRiservaRimasti($this->utente->fresh()));
    }

    public function test_un_attivazione_lasciata_a_meta_non_chiude_fuori(): void
    {
        Sanctum::actingAs($this->utente, ['*']);
        $this->postJson('/api/profilo/due-fattori/prepara')->assertOk();

        $this->postJson('/api/login', ['email' => $this->utente->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonStructure(['token']);
    }

    public function test_per_accenderla_servono_la_password_e_un_codice_giusto(): void
    {
        Sanctum::actingAs($this->utente, ['*']);
        $this->postJson('/api/profilo/due-fattori/prepara')->assertOk();
        $segreto = $this->utente->fresh()->due_fattori_segreto;
        $codice = Totp::codice($segreto, Totp::passo());

        $this->postJson('/api/profilo/due-fattori/attiva', ['password' => 'sbagliata', 'codice' => $codice])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/profilo/due-fattori/attiva', ['password' => self::PASSWORD, 'codice' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('codice');

        $this->assertFalse(DueFattori::attiva($this->utente->fresh()));
    }

    public function test_il_seme_non_esce_dal_profilo_ne_dall_elenco_utenti(): void
    {
        $segreto = $this->accendi();

        Sanctum::actingAs($this->utente, ['*']);
        $this->assertStringNotContainsString($segreto, $this->getJson('/api/me')->assertOk()->getContent());
        $this->assertTrue($this->getJson('/api/me')->json('due_fattori'));

        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $this->assertStringNotContainsString($segreto, $this->getJson('/api/users')->assertOk()->getContent());
    }

    public function test_spegnerla_chiede_un_codice(): void
    {
        $segreto = $this->accendi();
        Sanctum::actingAs($this->utente, ['*']);

        $this->postJson('/api/profilo/due-fattori/disattiva', ['password' => self::PASSWORD, 'codice' => '000000'])
            ->assertStatus(422);
        $this->assertTrue(DueFattori::attiva($this->utente->fresh()));

        $this->postJson('/api/profilo/due-fattori/disattiva', ['password' => self::PASSWORD, 'codice' => $this->codiceDopoUltimo($segreto)])
            ->assertOk();
        $this->assertFalse(DueFattori::attiva($this->utente->fresh()));
    }

    public function test_chi_amministra_la_toglie_ma_non_a_chi_sta_sopra(): void
    {
        $this->accendi();

        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $this->deleteJson("/api/users/{$this->utente->id}/due-fattori")->assertOk();
        $this->assertFalse(DueFattori::attiva($this->utente->fresh()));

        // Un amministratore di un altro studio no.
        $this->accendi();
        Sanctum::actingAs(DueStudi::utente('adminB'), ['*']);
        $this->deleteJson("/api/users/{$this->utente->id}/due-fattori")->assertForbidden();
        $this->assertTrue(DueFattori::attiva($this->utente->fresh()));
    }

    /** @var list<string> */
    private array $riserva = [];

    /** Accende la verifica dalle rotte, come farebbe la pagina. */
    private function accendi(): string
    {
        // Rilettura: l'utente in memoria è lo stesso oggetto su cui hanno
        // scritto le richieste fatte a suo nome, non quelle degli altri.
        $this->utente->refresh();
        Sanctum::actingAs($this->utente, ['*']);
        $this->postJson('/api/profilo/due-fattori/prepara')->assertOk();
        $segreto = $this->utente->fresh()->due_fattori_segreto;

        $this->riserva = $this->postJson('/api/profilo/due-fattori/attiva', [
            'password' => self::PASSWORD,
            'codice' => Totp::codice($segreto, Totp::passo()),
        ])->assertOk()->json('codici_riserva');

        $this->assertCount(DueFattori::CODICI_RISERVA, $this->riserva);
        $this->app['auth']->forgetGuards();

        return $segreto;
    }

    /**
     * Il primo codice che il server accetta ancora: quello di adesso è già
     * stato speso dall'attivazione, il successivo sta nella tolleranza.
     */
    private function codiceDopoUltimo(string $segreto): string
    {
        $ultimo = $this->utente->fresh()->due_fattori_ultimo_passo;

        return Totp::codice($segreto, max(Totp::passo(), ($ultimo ?? 0) + 1));
    }
}

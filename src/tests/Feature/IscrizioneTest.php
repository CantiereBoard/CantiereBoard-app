<?php

namespace Tests\Feature;

use App\Enums\Ruolo;
use App\Mail\AccessoUtente;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * L'iscrizione autonoma e i limiti del piano gratuito (config/piani.php).
 */
class IscrizioneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();
        Mail::fake();
        config(['piani.iscrizione_aperta' => true]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function iscrivi(array $dati = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/iscrizione', $dati + [
            'nome' => 'Ida Iscritta',
            'studio' => 'Studio Nuovo',
            'email' => 'ida@nuovo.example',
            'privacy' => true,
        ]);
    }

    public function test_chiusa_la_rotta_non_esiste_e_lo_stato_lo_dice(): void
    {
        config(['piani.iscrizione_aperta' => false]);

        $this->getJson('/api/iscrizione')->assertOk()->assertExactJson(['aperta' => false]);
        $this->iscrivi()->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'ida@nuovo.example']);
    }

    public function test_in_demo_resta_chiusa_anche_se_il_env_la_apre(): void
    {
        config(['demo.attiva' => true]);

        $this->getJson('/api/iscrizione')->assertExactJson(['aperta' => false]);
    }

    public function test_apre_uno_studio_gratuito_con_un_amministratore_che_sceglie_la_password(): void
    {
        $this->iscrivi()->assertCreated();

        $utente = User::where('email', 'ida@nuovo.example')->firstOrFail();
        $studio = $utente->organization;

        $this->assertSame('Studio Nuovo', $studio->nome);
        $this->assertSame('free', $studio->piano);
        $this->assertSame(Ruolo::Admin, $utente->ruoloReale());
        $this->assertNotEmpty($utente->moduliAttivi());

        // Elenchi di partenza come uno studio creato dal pannello.
        $this->assertTrue(DB::table('document_types')->where('organization_id', $studio->id)->exists());

        Mail::assertSent(AccessoUtente::class, fn (AccessoUtente $m) => $m->utente->is($utente)
            && $m->modo === AccessoUtente::MODO_ISCRIZIONE);

        // Senza il link non si entra: la password non la conosce nessuno.
        $this->postJson('/api/login', ['email' => 'ida@nuovo.example', 'password' => 'qualunque-cosa-123'])
            ->assertStatus(422);
    }

    public function test_un_email_gia_registrata_riceve_la_stessa_risposta_e_nessuno_studio(): void
    {
        $esistente = DueStudi::utente('adminB');
        $studi = Organization::count();

        $nuovo = $this->iscrivi()->json('messaggio');
        $ripetuto = $this->iscrivi(['email' => strtoupper($esistente->email)])->assertCreated()->json('messaggio');

        $this->assertSame(
            str_replace('ida@nuovo.example', '', $nuovo),
            str_replace(strtolower($esistente->email), '', $ripetuto),
        );
        $this->assertSame($studi + 1, Organization::count());
        $this->assertSame(DueStudi::studioB(), $esistente->fresh()->organization_id);
    }

    public function test_il_campo_esca_finge_di_riuscire_e_non_crea_niente(): void
    {
        $this->iscrivi(['sito' => 'http://spam.example'])->assertCreated();

        $this->assertDatabaseMissing('users', ['email' => 'ida@nuovo.example']);
        Mail::assertNothingSent();
    }

    public function test_senza_informativa_non_si_iscrive(): void
    {
        $this->iscrivi(['privacy' => false])->assertStatus(422)->assertJsonValidationErrors('privacy');
    }

    public function test_il_piano_gratuito_ferma_il_terzo_cantiere_e_il_secondo_utente(): void
    {
        $this->iscrivi()->assertCreated();
        $utente = User::where('email', 'ida@nuovo.example')->firstOrFail();
        Sanctum::actingAs($utente, ['*']);

        $this->postJson('/api/cantieri', ['nome' => 'Primo'])->assertCreated();
        $this->postJson('/api/cantieri', ['nome' => 'Secondo'])->assertCreated();
        $this->postJson('/api/cantieri', ['nome' => 'Terzo'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('piano');

        $this->postJson('/api/users', [
            'name' => 'Collega',
            'email' => 'collega@nuovo.example',
            'role' => Ruolo::Editor->value,
        ])->assertStatus(422)->assertJsonValidationErrors('piano');

        // Con il piano completo, i limiti cadono.
        $utente->organization->update(['piano' => 'completo']);
        $this->postJson('/api/cantieri', ['nome' => 'Terzo'])->assertCreated();
    }

    private function superadmin(): User
    {
        $superadmin = DueStudi::utente('adminA');
        $superadmin->role = Ruolo::Superadmin;
        Sanctum::actingAs($superadmin, ['*']);

        return $superadmin;
    }

    public function test_il_pannello_offre_i_piani_configurati(): void
    {
        $this->superadmin();

        $chiavi = array_column($this->getJson('/api/organizzazioni/piani')->assertOk()->json(), 'chiave');

        $this->assertSame(['free', 'completo'], $chiavi);
    }

    public function test_il_pannello_accetta_solo_un_piano_configurato(): void
    {
        $this->superadmin();
        $studio = Organization::findOrFail(DueStudi::studioB());

        $this->putJson("/api/organizzazioni/{$studio->id}", ['nome' => $studio->nome, 'piano' => 'fre'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('piano');

        $this->putJson("/api/organizzazioni/{$studio->id}", ['nome' => $studio->nome, 'piano' => 'completo'])->assertOk();
        $this->assertSame('completo', $studio->fresh()->piano);

        $this->putJson("/api/organizzazioni/{$studio->id}", ['nome' => $studio->nome, 'piano' => null])->assertOk();
        $this->assertNull($studio->fresh()->piano);

        $this->postJson('/api/organizzazioni', ['nome' => 'Studio Inventato', 'piano' => 'oro'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('piano');
    }

    public function test_un_etichetta_scritta_prima_della_tendina_si_conserva(): void
    {
        $this->superadmin();
        $studio = Organization::findOrFail(DueStudi::studioB());
        $studio->update(['piano' => 'base']);

        $this->putJson("/api/organizzazioni/{$studio->id}", ['nome' => 'Rinominato', 'piano' => 'base'])->assertOk();
        $this->assertSame('base', $studio->fresh()->piano);

        // Ma non si porta su un altro studio.
        $altro = Organization::findOrFail(DueStudi::studioA());
        $this->putJson("/api/organizzazioni/{$altro->id}", ['nome' => $altro->nome, 'piano' => 'base'])
            ->assertStatus(422);
    }

    public function test_uno_studio_senza_piano_non_ha_limiti(): void
    {
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        $this->assertNull(DueStudi::utente('adminA')->organization->piano);

        $this->postJson('/api/cantieri', ['nome' => 'Uno in più'])->assertCreated();
    }
}

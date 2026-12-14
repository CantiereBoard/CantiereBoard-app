<?php

namespace Tests\Feature;

use App\Enums\Ruolo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Un modulo si accende per una persona solo se è già acceso per il suo studio:
 * per l'amministratore dello studio, per il superadmin e per ogni altra strada
 * che passi da User::sincronizzaModuli.
 */
class ModuliUtenteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();

        // Lo studio B non ha la pianificazione.
        DB::table('module_organization')->where('organization_id', DueStudi::studioB())->where('module', 'gantt')->delete();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function superadmin(): User
    {
        $superadmin = DueStudi::utente('adminA');
        $superadmin->role = Ruolo::Superadmin;
        Sanctum::actingAs($superadmin, ['*']);

        return $superadmin;
    }

    private function dati(User $utente, array $moduli): array
    {
        return ['name' => $utente->name, 'email' => $utente->email, 'moduli' => $moduli];
    }

    public function test_l_amministratore_non_accende_un_modulo_che_lo_studio_non_ha(): void
    {
        Sanctum::actingAs(DueStudi::utente('adminB'), ['*']);
        $editor = DueStudi::utente('editorB');

        $this->putJson("/api/users/{$editor->id}", $this->dati($editor, ['gantt', 'fotografie']))
            ->assertStatus(422)->assertJsonValidationErrors('moduli');

        $this->putJson("/api/users/{$editor->id}", $this->dati($editor, ['fotografie']))->assertOk();
    }

    public function test_il_superadmin_non_accende_un_modulo_che_lo_studio_della_persona_non_ha(): void
    {
        $this->superadmin();
        $editor = DueStudi::utente('editorB');
        $nome = $editor->name;

        $this->putJson("/api/users/{$editor->id}", ['name' => 'Cambiato'] + $this->dati($editor, ['gantt']))
            ->assertStatus(422)->assertJsonValidationErrors('moduli');
        $this->assertSame($nome, $editor->fresh()->name, 'Un modulo rifiutato non lascia a metà la modifica.');

        $this->postJson('/api/users', [
            'name' => 'Nuova', 'email' => 'nuova@b.example', 'password' => 'Una-Password-Lunga-42!',
            'role' => Ruolo::Editor->value, 'organization_id' => DueStudi::studioB(), 'moduli' => ['gantt'],
        ])->assertStatus(422)->assertJsonValidationErrors('moduli');

        // Nello studio A la pianificazione c'è: lì si può.
        $editorA = DueStudi::utente('editorA');
        $this->putJson("/api/users/{$editorA->id}", $this->dati($editorA, ['gantt']))->assertOk();
    }

    public function test_le_opzioni_del_superadmin_dicono_i_moduli_di_ogni_studio(): void
    {
        $this->superadmin();

        $studi = collect($this->getJson('/api/users/opzioni')->assertOk()->json('organizzazioni'))->keyBy('id');

        $this->assertContains('gantt', $studi[DueStudi::studioA()]['moduli']);
        $this->assertNotContains('gantt', $studi[DueStudi::studioB()]['moduli']);
    }

    public function test_il_modello_non_registra_un_modulo_che_lo_studio_non_ha(): void
    {
        $editor = DueStudi::utente('editorB');
        $editor->sincronizzaModuli(['gantt', 'fotografie']);

        $this->assertSame(
            ['fotografie'],
            DB::table('module_user')->where('user_id', $editor->id)->pluck('module')->all()
        );
    }
}

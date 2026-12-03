<?php

namespace Tests\Feature;

use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Il freno della demo sulle modifiche per indirizzo IP (ProtezioneDemo).
 *
 * Nella demo entra chiunque, e ogni modifica è una riga in più nel database,
 * che sta sullo stesso disco della produzione: oltre un certo ritmo le
 * richieste che scrivono si respingono, quelle che leggono no.
 */
class ProtezioneDemoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        config(['demo.attiva' => true]);
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
    }

    public function test_oltre_il_tetto_le_modifiche_si_respingono_e_le_letture_no(): void
    {
        // Un corpo vuoto non passa la validazione e non scrive niente, ma
        // attraversa il middleware: per il conto vale come una modifica.
        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/api/cantieri', [])->assertStatus(422);
        }

        $this->postJson('/api/cantieri', [])
            ->assertStatus(429)
            ->assertJson(['demo' => true]);

        $this->getJson('/api/cantieri')->assertOk();
    }

    public function test_fuori_dalla_demo_il_tetto_non_c_e(): void
    {
        config(['demo.attiva' => false]);

        for ($i = 0; $i < 125; $i++) {
            $this->postJson('/api/cantieri', [])->assertStatus(422);
        }
    }
}

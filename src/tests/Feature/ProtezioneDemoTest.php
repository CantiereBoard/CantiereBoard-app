<?php

namespace Tests\Feature;

use App\Enums\Ruolo;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

    /**
     * Il router abbina il path decodificato: `%70assword` è `password`. Un
     * blocco che guardasse il path com'è arrivato si aggirerebbe codificando
     * una lettera, e chiunque potrebbe cambiare la password degli account
     * pubblici e chiudere fuori tutti fino a notte.
     */
    public function test_i_blocchi_valgono_anche_con_il_percorso_codificato(): void
    {
        $cantiere = DueStudi::cantiereCondiviso();

        foreach ([
            ['PUT', '/api/profilo/password'],
            ['PUT', '/api/profilo/%70assword'],
            ['POST', '/api/password/%72ichiedi'],
            ['POST', '/api/password/imp%6Fsta'],
            ['POST', '/api/profilo/%63anali'],
            ['POST', '/api/segnalazion%69'],
            ['POST', "/api/cantieri/{$cantiere}/token-%70ubblico"],
        ] as [$metodo, $indirizzo]) {
            $this->json($metodo, $indirizzo, [])
                ->assertStatus(403)
                ->assertJson(['demo' => true]);
        }
    }

    public function test_un_account_pubblico_non_si_tocca_neanche_con_l_id_codificato(): void
    {
        $editor = DueStudi::utente('editorA');
        config(['demo.account' => [['email' => $editor->email]]]);

        $codificato = implode('', array_map(fn ($cifra) => '%3'.$cifra, str_split((string) $editor->id)));

        foreach (["/api/users/{$editor->id}", "/api/users/{$codificato}"] as $indirizzo) {
            $this->putJson($indirizzo, ['name' => 'Preso'])->assertStatus(403)->assertJson(['demo' => true]);
            $this->deleteJson($indirizzo)->assertStatus(403)->assertJson(['demo' => true]);
            $this->postJson($indirizzo.'/reinvita')->assertStatus(403)->assertJson(['demo' => true]);
        }

        $this->assertNotSame('Preso', $editor->fresh()->name);
    }

    public function test_fuori_dalla_demo_il_tetto_non_c_e(): void
    {
        config(['demo.attiva' => false]);

        for ($i = 0; $i < 125; $i++) {
            $this->postJson('/api/cantieri', [])->assertStatus(422);
        }
    }

    /**
     * Ogni esportazione scrive sul disco uno zip grande fino alla quota dello
     * studio. Nella demo gli account sono di tutti, e senza un freno uno
     * script le chiederebbe a raffica.
     */
    public function test_nella_demo_le_esportazioni_hanno_un_tetto(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $cantiere = DueStudi::cantiereCondiviso();

        for ($i = 0; $i < 3; $i++) {
            $this->get("/api/cantieri/{$cantiere}/esporta")->assertOk();
        }

        $this->getJson("/api/cantieri/{$cantiere}/esporta")
            ->assertStatus(429)
            ->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'Troppe esportazioni di seguito.'));
    }

    /**
     * Il registro attività della demo lo legge chiunque entri come
     * amministratrice: il superadmin di chi gestisce la demo, che è una persona
     * vera, non ci deve comparire. Gli altri sì, come sempre.
     */
    public function test_il_superadmin_della_demo_resta_fuori_dal_registro(): void
    {
        $admin = DueStudi::utente('adminA');
        $righe = fn () => DB::table('audit_eventi')->where('user_id', $admin->id)->count();

        $prima = $righe();
        $this->postJson('/api/cantieri', [])->assertStatus(422);
        $this->assertSame($prima + 1, $righe(), 'Un account qualunque deve finire nel registro.');

        $superadmin = DueStudi::utente('adminA');
        $superadmin->role = Ruolo::Superadmin;
        Sanctum::actingAs($superadmin, ['*']);

        $this->postJson('/api/cantieri', [])->assertStatus(422);
        $this->assertSame($prima + 1, $righe(), 'Le modifiche del superadmin non vanno nel registro della demo.');
    }

    public function test_l_accesso_del_superadmin_della_demo_non_va_nel_registro(): void
    {
        $admin = DueStudi::utente('adminA');
        $accessi = fn () => DB::table('audit_eventi')->where('user_id', $admin->id)->where('azione', 'accesso')->count();
        $credenziali = ['email' => $admin->email, 'password' => config('demo.password')];

        $prima = $accessi();
        $this->postJson('/api/login', $credenziali)->assertOk();
        $this->assertSame($prima + 1, $accessi());

        DB::table('users')->where('id', $admin->id)->update(['role' => Ruolo::Superadmin->value]);
        try {
            $this->postJson('/api/login', $credenziali)->assertOk();
            $this->assertSame($prima + 1, $accessi());
        } finally {
            DB::table('users')->where('id', $admin->id)->update(['role' => Ruolo::Admin->value]);
        }
    }

    /**
     * Nella demo un visitatore non carica file, su nessuna rotta: una foto o
     * un PDF resterebbe sotto gli occhi di tutti fino alla notte. Il blocco
     * guarda la richiesta, non la rotta, e vale anche per i file che il
     * browser manda da solo (la miniatura di una tavola).
     */
    public function test_nella_demo_i_visitatori_non_caricano_file(): void
    {
        Storage::fake('public');
        $cantiere = DueStudi::cantiereCondiviso();
        $prima = count(Storage::disk('public')->allFiles());

        foreach ([
            ["/api/cantieri/{$cantiere}/fotografie", 'foto[]'],
            ["/api/cantieri/{$cantiere}/disegni", 'file'],
            ["/api/cantieri/{$cantiere}/foto", 'foto'],
            ['/api/una-rotta-che-non-esiste-ancora', 'file'],
        ] as [$indirizzo, $campo]) {
            $file = UploadedFile::fake()->image('foto.jpg', 40, 40);
            $dati = str_ends_with($campo, '[]') ? [substr($campo, 0, -2) => [$file]] : [$campo => $file];

            $risposta = $this->post($indirizzo, $dati, ['Accept' => 'application/json']);

            if ($indirizzo === '/api/una-rotta-che-non-esiste-ancora') {
                $this->assertNotSame(201, $risposta->status());

                continue;
            }

            $risposta->assertStatus(403)->assertJson(['demo' => true]);
        }

        $this->assertCount($prima, Storage::disk('public')->allFiles(), 'Nella demo nessun file deve arrivare sul disco.');

        // Le richieste senza file passano come prima.
        $this->postJson("/api/cantieri/{$cantiere}/note", [])->assertStatus(422);
    }

    public function test_nella_demo_il_superadmin_carica_lo_stesso(): void
    {
        Storage::fake('public');
        $cantiere = DueStudi::cantiereCondiviso();
        $superadmin = DueStudi::utente('adminA');
        $superadmin->role = Ruolo::Superadmin;
        Sanctum::actingAs($superadmin, ['*']);

        $this->post("/api/cantieri/{$cantiere}/fotografie", [
            'foto' => [UploadedFile::fake()->image('foto.jpg', 40, 40)],
        ], ['Accept' => 'application/json'])->assertStatus(201);
    }

    public function test_fuori_dalla_demo_i_file_si_caricano(): void
    {
        config(['demo.attiva' => false]);
        Storage::fake('public');
        $cantiere = DueStudi::cantiereCondiviso();

        $this->post("/api/cantieri/{$cantiere}/fotografie", [
            'foto' => [UploadedFile::fake()->image('foto.jpg', 40, 40)],
        ], ['Accept' => 'application/json'])->assertStatus(201);
    }
}

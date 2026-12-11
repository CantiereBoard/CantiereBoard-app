<?php

namespace Tests\Feature;

use App\Enums\Ruolo;
use App\Models\Cantiere;
use App\Models\Organization;
use App\Models\User;
use App\Support\Moduli;
use Database\Seeders\Demo\MaterialeDemo;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * `org:elimina`: uno studio se ne va con tutto, e solo con il suo.
 *
 * La prova principale non elenca cosa dovrebbe sparire — sarebbe l'elenco che
 * si dimentica di aggiornare quando arriva una funzione nuova. Fotografa
 * invece il disco e il numero di righe di ogni tabella, crea uno studio C
 * pieno come quello della demo, lo elimina, e pretende di ritrovare tutto
 * **esattamente** come prima: un file o una riga in più vuol dire qualcosa di
 * C rimasto orfano, uno in meno qualcosa di A o B portato via.
 */
class EliminazioneOrganizzazioneTest extends TestCase
{
    /**
     * Tabelle che cambiano da sole, senza che c'entri lo studio. I token li
     * cancella tutti il seeder della demo a fine giro: si controllano a parte.
     */
    private const VOLATILI = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'personal_access_tokens'];

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        (new MaterialeDemo)->pulisci();
        parent::tearDown();
    }

    public function test_lo_studio_eliminato_non_lascia_niente_e_non_porta_via_niente_degli_altri(): void
    {
        $tabelle = $this->righe();
        $file = $this->file();

        $c = $this->studioC();
        $this->assertNotSame($file, $this->file(), 'Lo studio C dovrebbe aver scritto dei file: la prova non proverebbe niente.');
        $persone = User::where('organization_id', $c->id)->pluck('id');
        User::find($persone->first())->createToken('prova');

        $this->assertSame(0, Artisan::call('org:elimina', ['slug' => [$c->slug], '--esegui' => true]), Artisan::output());

        $this->assertNull(Organization::find($c->id));
        $this->assertSame([], array_values(array_diff($this->file(), $file)), 'File di C rimasti sul disco.');
        $this->assertSame([], array_values(array_diff($file, $this->file())), 'File di A o B cancellati.');
        $this->assertSame($tabelle, $this->righe(), 'Righe rimaste orfane, o portate via ad altri studi.');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->whereIn('tokenable_id', $persone)->count(), 'Token delle persone di C rimasti validi.');
    }

    public function test_senza_esegui_non_scrive_niente(): void
    {
        $tabelle = $this->righe();
        $file = $this->file();

        $this->assertSame(0, Artisan::call('org:elimina', ['--tutte-tranne' => Organization::find(DueStudi::studioA())->slug]));
        $this->assertStringContainsString('Prova a vuoto', Artisan::output());

        $this->assertSame($tabelle, $this->righe());
        $this->assertSame($file, $this->file());
    }

    public function test_tutte_tranne_tiene_solo_lo_studio_indicato(): void
    {
        // Non con --esegui sui due studi delle prove, che servono intatti alle
        // altre: basta vedere che il piano prende tutti tranne quello.
        $a = Organization::find(DueStudi::studioA());
        Artisan::call('org:elimina', ['--tutte-tranne' => $a->slug]);
        $uscita = Artisan::output();

        $this->assertStringContainsString('Studio Prove B', $uscita);
        $this->assertStringNotContainsString("{$a->nome}</>", $uscita);
        $this->assertStringContainsString("Studi che restano (1): {$a->nome}", $uscita);
    }

    public function test_uno_studio_con_un_superadmin_non_si_elimina(): void
    {
        $b = Organization::find(DueStudi::studioB());
        User::where('organization_id', $b->id)->orderBy('id')->first()->update(['role' => Ruolo::Superadmin->value]);
        $cantieri = Cantiere::withoutGlobalScopes()->where('organization_id', $b->id)->count();

        $this->assertSame(1, Artisan::call('org:elimina', ['slug' => [$b->slug], '--esegui' => true]));
        $this->assertStringContainsString('superadmin', Artisan::output());

        $this->assertNotNull(Organization::find($b->id));
        $this->assertSame($cantieri, Cantiere::withoutGlobalScopes()->where('organization_id', $b->id)->count());
    }

    public function test_uno_slug_sbagliato_non_elimina_niente(): void
    {
        $this->assertSame(1, Artisan::call('org:elimina', ['slug' => ['non-esiste'], '--esegui' => true]));
        $this->assertSame(1, Artisan::call('org:elimina', ['--tutte-tranne' => 'non-esiste', '--esegui' => true]));
        $this->assertNotNull(Organization::find(DueStudi::studioB()));
    }

    /**
     * Uno studio pieno come quello della demo, più quello che il seeder non
     * fa: le persone di C ospiti in un cantiere di A e viceversa, un logo, un
     * timbro, una segnalazione con schermata.
     */
    private function studioC(): Organization
    {
        $c = Organization::create(['nome' => 'Studio Prove C', 'slug' => 'studio-prove-c', 'attiva' => true]);
        DB::table('module_organization')->insert(array_map(fn (string $m) => [
            'organization_id' => $c->id, 'module' => $m, 'attivo' => true, 'created_at' => now(), 'updated_at' => now(),
        ], array_keys(Moduli::assegnabili())));
        // Le categorie delle note e il resto della configurazione di base, come
        // per B in DueStudi.
        Artisan::call('db:seed', ['--force' => true]);

        (new DemoSeeder)->inStudio($c, [
            'admin' => ['nome' => 'Carla Amministratrice', 'email' => 'admin@c.example', 'ruolo' => Ruolo::Admin->value],
            'editor' => ['nome' => 'Ciro Utente', 'email' => 'editor@c.example', 'ruolo' => Ruolo::Editor->value],
        ])->run();

        $disco = Storage::disk('public');
        $adminC = User::where('email', 'admin@c.example')->firstOrFail();

        $disco->put("organizzazioni/{$c->id}/logo.png", 'logo');
        $c->impostaChiave(Organization::LOGO, "organizzazioni/{$c->id}/logo.png");

        $disco->put('timbri/c.png', 'timbro');
        DB::table('tecnici')->where('organization_id', $c->id)->limit(1)->update(['timbro_path' => 'timbri/c.png']);

        $disco->put('segnalazioni/c.png', 'schermata');
        DB::table('segnalazioni')->insert([
            'organization_id' => $c->id, 'user_id' => $adminC->id, 'tipo' => 'difetto', 'titolo' => 'Prova', 'descrizione' => 'Prova',
            'immagine_path' => 'segnalazioni/c.png', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $cantiereA = Cantiere::withoutGlobalScopes()->where('organization_id', DueStudi::studioA())->orderBy('id')->value('id');
        $cantiereC = Cantiere::withoutGlobalScopes()->where('organization_id', $c->id)->orderBy('id')->value('id');
        DB::table('cantiere_user')->insert([
            ['cantiere_id' => $cantiereA, 'user_id' => $adminC->id],
            ['cantiere_id' => $cantiereC, 'user_id' => DueStudi::utente('adminA')->id],
        ]);

        return $c;
    }

    /** @return array<string, int> tabella => righe */
    private function righe(): array
    {
        $righe = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $tabella) {
            if (! in_array($tabella, self::VOLATILI, true)) {
                $righe[$tabella] = DB::table($tabella)->count();
            }
        }

        ksort($righe);

        return $righe;
    }

    /** @return list<string> */
    private function file(): array
    {
        $file = Storage::disk('public')->allFiles();
        sort($file);

        return $file;
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditEvento;
use App\Models\Impresa;
use App\Models\InvitoCantiere;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CantiereCondiviso;
use Tests\Support\DueStudi;
use Tests\Support\PercorreLeRotte;
use Tests\TestCase;

/**
 * L'ospite: una persona di un altro studio che lavora su un cantiere che le è
 * stato condiviso (docs/ospiti.md).
 *
 * Che non veda niente altro dello studio che la ospita lo controlla
 * IsolamentoFraStudiTest, perché le persone di B che usa sono ospiti del
 * cantiere condiviso. Qui si controlla il resto: che nel cantiere ci lavori
 * davvero, e che non possa fare quello che spetta allo studio titolare.
 */
class OspitiTest extends TestCase
{
    use PercorreLeRotte;

    private string $chi = 'editorB';

    /**
     * Le letture del cantiere che restano chiuse all'ospite, con il motivo.
     * Sono quelle della rubrica e della gestione: l'ospite lavora nel
     * cantiere, non amministra lo studio che lo ospita.
     */
    private const CHIUSE_ALL_OSPITE = [
        'api/cantieri/{cantiere}/inviti' => 'gli inviti li gestisce lo studio titolare',
        'api/anagrafiche/{tipo}/{id}/utilizzo' => 'idem, per la fusione dei doppioni',
        'api/anagrafiche/{tipo}/{id}/confronto' => 'fusione dei doppioni: è rubrica',
        'api/imprese/{impresa}/conversione' => 'conversione impresa/artigiano: è rubrica',
        'api/artigiani/{artigiano}/conversione' => 'idem',
        'api/tecnici/{tecnico}/timbro' => 'timbro e firma del tecnico: è rubrica',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
    }

    /** @return array<string, array{string}> */
    public static function ospiti(): array
    {
        return ['amministratore di B' => ['adminB'], 'utente di B' => ['editorB']];
    }

    /**
     * Ogni lettura del cantiere condiviso, e di quello che contiene, si apre.
     * Le rotte vengono dal router come nelle prove dell'isolamento: una
     * pagina nuova del cantiere che si dimentica dell'ospite fa fallire
     * questa prova.
     */
    #[DataProvider('ospiti')]
    public function test_l_ospite_legge_tutto_il_cantiere_condiviso(string $chi): void
    {
        $this->chi = $chi;
        $chiuse = [];
        $fughe = [];
        $nonRiempite = [];
        $provate = 0;

        foreach ($this->rotte(['GET']) as [$metodo, $rotta]) {
            if ($rotta->parameterNames() === []) {
                continue;
            }

            $uri = $this->riempi($rotta, array_fill_keys($rotta->parameterNames(), 'X'), $nonRiempite);
            if ($uri === null) {
                continue;
            }

            if (isset(self::CHIUSE_ALL_OSPITE[$rotta->uri()])) {
                $this->assertContains($this->chiedi($metodo, $uri)->getStatusCode(), [403, 404], "{$uri} doveva restare chiusa all'ospite");

                continue;
            }

            $provate++;
            $risposta = $this->chiedi($metodo, $uri);
            $stato = $risposta->getStatusCode();

            // Il cantiere condiviso è senza segno: se una sua lettura lo
            // porta, è qualcosa di A che sta fuori dal cantiere (i colleghi
            // da citare, la rubrica da cui scegliere, ...).
            if (str_contains((string) $risposta->getContent(), DueStudi::SEGNO)) {
                $fughe[] = "{$metodo} {$uri}: ".mb_substr((string) $risposta->getContent(), max(0, strpos((string) $risposta->getContent(), DueStudi::SEGNO) - 120), 160);
            }

            // Il metro è la proprietaria: se a lei la stessa lettura risponde
            // 404 (una miniatura mai generata, un'area mai disegnata), è il
            // dato che manca, non l'accesso.
            if ($stato >= 400 && $stato !== 422) {
                $this->chi = 'olga';
                $diLei = $this->chiedi($metodo, $uri)->getStatusCode();
                $this->chi = $chi;

                if ($diLei < 400) {
                    $chiuse[] = "{$metodo} {$uri} -> {$stato} (alla proprietaria {$diLei}): ".mb_substr((string) $risposta->getContent(), 0, 200);
                }
            }
        }

        $this->assertGreaterThan(30, $provate, 'Troppe poche rotte provate sul cantiere condiviso.');
        $this->assertSame([], $chiuse, "Letture del cantiere condiviso che l'ospite non riesce a fare:\n".implode("\n", $chiuse));
        $this->assertSame([], $fughe, "Letture del cantiere condiviso che portano all'ospite altri dati di A:\n".implode("\n", $fughe));
    }

    public function test_l_ospite_lavora_nel_cantiere(): void
    {
        $c = DueStudi::cantiereCondiviso();
        $this->come('editorB');

        $this->postJson("/api/cantieri/{$c}/cose-da-fare", ['testo' => 'Portare il DURC', 'ambito' => 'cantiere'])->assertCreated();
        $gantt = DB::table('gantt')->where('cantiere_id', $c)->value('id');
        $this->postJson("/api/gantt/{$gantt}/lavorazioni", [
            'nome' => 'Getto', 'tipo' => 'lavorazione',
            'data_inizio' => today()->toDateString(), 'data_fine' => today()->addDays(2)->toDateString(),
        ])->assertCreated();

        $categoria = $this->getJson("/api/cantieri/{$c}/categorie-nota")->assertOk()->json('0.id');
        $this->post("/api/cantieri/{$c}/note", ['categoria_nota_id' => $categoria, 'testo' => 'Visto il getto'], ['Accept' => 'application/json'])->assertCreated();
        $this->post("/api/cantieri/{$c}/fotografie", ['foto' => [\Illuminate\Http\UploadedFile::fake()->image('getto.jpg', 80, 60)]], ['Accept' => 'application/json'])->assertSuccessful();
        $this->postJson("/api/cantieri/{$c}/verbali", [
            'tipo' => 'cantiere', 'titolo' => 'Sopralluogo dell\'ospite', 'data_verbale' => today()->toDateString(), 'contenuto' => 'Tutto in ordine.',
        ])->assertCreated();
        $this->post('/api/documents', [
            'titolo' => 'Verbale di consegna', 'documentable_type' => 'cantiere', 'documentable_id' => $c, 'cantiere_id' => $c,
            'file' => \Illuminate\Http\UploadedFile::fake()->create('consegna.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $show = $this->getJson("/api/cantieri/{$c}")->assertOk();
        $show->assertSee(CantiereCondiviso::IMPRESA);
        $this->assertTrue($show->json('permessi.ospite'));
        $this->assertFalse($show->json('permessi.gestire'));
        $this->assertFalse($show->json('permessi.condividere'));
        $this->assertSame('Studio Prove A', $show->json('studio'));

        $elenco = collect($this->getJson('/api/cantieri')->assertOk()->json())->firstWhere('id', $c);
        $this->assertSame('Studio Prove A', $elenco['studio_ospite'] ?? null);
    }

    public function test_le_operazioni_dell_ospite_vanno_nel_registro_dello_studio_titolare(): void
    {
        $c = DueStudi::cantiereCondiviso();
        $this->come('editorB');

        $this->postJson("/api/cantieri/{$c}/cose-da-fare", ['testo' => 'Una per il registro', 'ambito' => 'cantiere'])->assertCreated();

        $riga = AuditEvento::withoutGlobalScopes()->where('user_id', DueStudi::utente('editorB')->id)->latest('id')->firstOrFail();
        $this->assertSame(DueStudi::studioA(), (int) $riga->organization_id);
    }

    #[DataProvider('ospiti')]
    public function test_l_ospite_non_fa_quello_che_spetta_allo_studio_titolare(string $chi): void
    {
        $c = DueStudi::cantiereCondiviso();
        $olga = User::where('email', 'olga@a.example')->firstOrFail();
        $collega = User::where('email', 'collega@b.example')->first() ?? tap(new User, function (User $u) {
            $u->organization_id = DueStudi::studioB();
            $u->name = 'Carlo Collega';
            $u->email = 'collega@b.example';
            $u->password = 'x';
            $u->role = 'editor';
            $u->save();
        });
        $altroOspite = DueStudi::utente($chi === 'adminB' ? 'editorB' : 'adminB');
        $impresa = Impresa::withoutGlobalScopes()->where('ragione_sociale', CantiereCondiviso::IMPRESA)->firstOrFail();

        $this->come($chi);

        // Non fa entrare nessuno, nemmeno un collega del proprio studio.
        $this->postJson("/api/cantieri/{$c}/utenti", ['user_id' => $collega->id, 'capabilities' => []])->assertForbidden();
        $this->postJson("/api/cantieri/{$c}/inviti", ['email' => 'chiunque@altrove.example'])->assertForbidden();
        $this->getJson("/api/cantieri/{$c}/inviti")->assertForbidden();

        // Non cambia i permessi degli altri e non toglie il proprietario.
        $this->putJson("/api/cantieri/{$c}/utenti/{$altroOspite->id}", ['capabilities' => ['sicurezza']])->assertForbidden();
        $this->deleteJson("/api/cantieri/{$c}/utenti/{$olga->id}")->assertStatus(422);
        $this->postJson("/api/cantieri/{$c}/utenti/{$altroOspite->id}/proprieta")->assertForbidden();

        // Non elimina il cantiere e non ne cambia i moduli.
        $this->deleteJson("/api/cantieri/{$c}")->assertForbidden();

        // Le anagrafiche collegate le vede nel cantiere, ma non sono sue:
        // non si aprono dalla rubrica, non si modificano, non ci sono
        // nell'elenco.
        $this->putJson("/api/imprese/{$impresa->id}", ['ragione_sociale' => 'Cambiata'])->assertStatus(403);
        $this->getJson('/api/imprese')->assertOk()->assertDontSee(CantiereCondiviso::IMPRESA);
        // La scheda con i recapiti sì, senza le note interne dello studio.
        $impresa->update(['note' => 'Paga in ritardo']);
        $this->getJson("/api/anagrafiche/impresa/{$impresa->id}")->assertOk()->assertJsonPath('note', null);
        $this->getJson("/api/cantieri/{$c}")->assertOk()->assertDontSee('Paga in ritardo');

        // Può sempre uscire da solo.
        DB::beginTransaction();
        try {
            $this->deleteJson('/api/cantieri/'.$c.'/utenti/'.DueStudi::utente($chi)->id)->assertOk();
        } finally {
            DB::rollBack();
        }
    }

    public function test_un_ospite_non_diventa_proprietario(): void
    {
        $c = DueStudi::cantiereCondiviso();
        $this->come('olga');

        $this->postJson("/api/cantieri/{$c}/utenti/".DueStudi::utente('editorB')->id.'/proprieta')->assertStatus(422);
    }

    public function test_l_amministratore_dello_studio_titolare_gestisce_gli_ospiti(): void
    {
        $c = DueStudi::cantiereCondiviso();
        $this->come('adminA');

        DB::beginTransaction();
        try {
            // «condividi» a un ospite non si salva: non lo userebbe.
            $this->putJson("/api/cantieri/{$c}/utenti/".DueStudi::utente('editorB')->id, ['capabilities' => ['sicurezza', 'condividi']])->assertOk();
            $capacita = json_decode(DB::table('cantiere_user')->where('cantiere_id', $c)->where('user_id', DueStudi::utente('editorB')->id)->value('capabilities'), true);
            $this->assertSame(['sicurezza'], $capacita);
        } finally {
            DB::rollBack();
        }
    }

    // --- Gli inviti --------------------------------------------------------

    public function test_l_invito_non_rivela_se_l_email_ha_un_account(): void
    {
        $c = DueStudi::cantiereCondiviso();
        $this->come('olga');

        DB::beginTransaction();
        try {
            $altro = new User;
            $altro->organization_id = DueStudi::studioB();
            $altro->name = 'Ettore Esistente';
            $altro->email = 'ettore@b.example';
            $altro->password = 'x';
            $altro->role = 'editor';
            $altro->save();

            $esiste = $this->postJson("/api/cantieri/{$c}/inviti", ['email' => 'Ettore@B.example'])->assertCreated();
            $nonEsiste = $this->postJson("/api/cantieri/{$c}/inviti", ['email' => 'nessuno@nessuno.example'])->assertCreated();
            $conAccount = $this->postJson("/api/cantieri/{$c}/inviti", ['email' => DueStudi::utente('editorA')->email]);

            $this->assertSame(array_keys($esiste->json()), array_keys($nonEsiste->json()));
            // Un collega dello studio si condivide dall'elenco.
            $conAccount->assertStatus(422);
        } finally {
            DB::rollBack();
        }
    }

    public function test_un_invito_lo_vede_e_lo_accetta_solo_chi_lo_riceve(): void
    {
        $c = DueStudi::cantiereCondiviso();

        DB::beginTransaction();
        try {
            $nuovo = new User;
            $nuovo->organization_id = DueStudi::studioB();
            $nuovo->name = 'Nina Nuova';
            $nuovo->email = 'nina@b.example';
            $nuovo->password = 'x';
            $nuovo->role = 'editor';
            $nuovo->save();

            $this->come('olga');
            $invito = $this->postJson("/api/cantieri/{$c}/inviti", ['email' => 'NINA@b.example', 'capabilities' => ['sicurezza', 'condividi']])
                ->assertCreated()->json();
            // «condividi» non viaggia con l'invito.
            $this->assertSame(['sicurezza'], $invito['capabilities']);
            $this->getJson("/api/cantieri/{$c}/inviti")->assertOk()->assertSee('nina@b.example');

            // Un'altra persona non lo vede, non lo accetta, non lo rifiuta.
            $this->come('editorB');
            $this->getJson('/api/inviti')->assertOk()->assertDontSee('Cantiere condiviso');
            $this->postJson("/api/inviti/{$invito['id']}/accetta")->assertNotFound();
            $this->deleteJson("/api/inviti/{$invito['id']}")->assertNotFound();

            // Lei sì, e da quel momento il cantiere è fra i suoi.
            $this->come($nuovo);
            $this->getJson('/api/inviti')->assertOk()->assertSee('Cantiere condiviso')->assertSee('Studio Prove A');
            $this->getJson("/api/cantieri/{$c}")->assertNotFound();
            $this->postJson("/api/inviti/{$invito['id']}/accetta")->assertOk();
            $this->getJson("/api/cantieri/{$c}")->assertOk();
            $this->assertFalse(InvitoCantiere::whereKey($invito['id'])->exists());
        } finally {
            DB::rollBack();
        }
    }

    // --- Lo spostamento di un utente ---------------------------------------

    /**
     * Chi porta il suo cantiere in un altro studio si tira dietro gli ospiti,
     * non i colleghi né i loro inviti; chi è ospite resta ospite anche se
     * cambia studio (docs/spostare-un-utente.md).
     */
    public function test_lo_spostamento_di_un_utente_rispetta_gli_ospiti(): void
    {
        $c = DueStudi::cantiereCondiviso();
        $olga = User::where('email', 'olga@a.example')->firstOrFail();
        $ospiti = [DueStudi::utente('adminB')->id, DueStudi::utente('editorB')->id];

        DB::beginTransaction();
        try {
            $this->come('olga');
            $this->postJson("/api/cantieri/{$c}/inviti", ['email' => 'di-olga@altrove.example'])->assertCreated();
            $this->come('adminA');
            $this->postJson("/api/cantieri/{$c}/inviti", ['email' => 'di-collega@altrove.example'])->assertCreated();
            DB::table('cantiere_user')->insert(['cantiere_id' => $c, 'user_id' => DueStudi::utente('editorA')->id, 'role' => 'member']);

            $diOlga = DB::table('cantiere_inviti')->where('cantiere_id', $c)->where('invitato_da', $olga->id)->pluck('email')->all();
            $this->assertContains('di-olga@altrove.example', $diOlga);

            $studioC = \App\Models\Organization::forceCreate(['nome' => 'Studio Prove C', 'slug' => 'prove-c', 'attiva' => true]);
            app(\App\Services\SpostamentoUtente::class)->esegui($olga, $studioC);

            $membri = DB::table('cantiere_user')->where('cantiere_id', $c)->pluck('user_id')->all();
            $this->assertEqualsCanonicalizing([$olga->id, ...$ospiti], $membri, 'restano la proprietaria e gli ospiti, non il collega');
            $this->assertEqualsCanonicalizing($diOlga, DB::table('cantiere_inviti')->where('cantiere_id', $c)->pluck('email')->all(), 'partono gli inviti di chi si sposta, non quelli dei colleghi');

            // L'ospite che cambia studio resta ospite.
            $studioD = \App\Models\Organization::forceCreate(['nome' => 'Studio Prove D', 'slug' => 'prove-d', 'attiva' => true]);
            app(\App\Services\SpostamentoUtente::class)->esegui(DueStudi::utente('editorB'), $studioD);
            $this->come(DueStudi::utente('editorB')->fresh());
            $this->getJson("/api/cantieri/{$c}")->assertOk();
        } finally {
            DB::rollBack();
        }
    }

    private function come(string|User $chi): void
    {
        $utente = $chi instanceof User ? $chi : match ($chi) {
            'olga' => User::where('email', 'olga@a.example')->firstOrFail(),
            default => DueStudi::utente($chi),
        };

        app('auth')->forgetGuards();
        Sanctum::actingAs($utente, ['*']);
    }
}

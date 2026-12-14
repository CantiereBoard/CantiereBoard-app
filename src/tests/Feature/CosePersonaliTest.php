<?php

namespace Tests\Feature;

use App\Models\CosaPersonale;
use App\Models\ListaCaldav;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DueStudi;
use Tests\TestCase;

/**
 * Le mie cose da fare: le personali sono di chi le scrive, e gli elenchi
 * collegati si leggono e si scrivono sul server CalDAV.
 *
 * Il server è finto (Http::fake) ma risponde come Nextcloud: `.well-known`
 * che rimanda a `/remote.php/dav/`, il principal, la cartella dei calendari
 * con dentro un elenco di attività e un calendario di soli eventi. L'host è
 * un IP pubblico scritto per esteso, così `IndirizzoEsterno` lo lascia
 * passare senza chiedere al DNS.
 */
class CosePersonaliTest extends TestCase
{
    private const SERVER = 'https://93.184.216.34';

    private const ELENCO = '/remote.php/dav/calendars/mario/attivita/';

    /** I file dell'elenco finto: nome => [ics, etag]. */
    private array $file = [];

    /** Le richieste che hanno scritto, per guardarle dopo. */
    private array $scritture = [];

    private string $password = 'giusta';

    protected function setUp(): void
    {
        parent::setUp();
        DueStudi::prepara();
        Sanctum::actingAs(DueStudi::utente('adminA'), ['*']);
        DB::beginTransaction();
        Cache::flush();

        $this->file = [
            'bollette.ics' => [$this->ics('uid-bollette', "SUMMARY:Pagare le bollette\r\nDUE;VALUE=DATE:20261220\r\nPRIORITY:1\r\nX-NEXTCLOUD-PROVA:resta\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT1H\r\nDESCRIPTION:Promemoria\r\nEND:VALARM"), '"e1"'],
            'ricorrente.ics' => [$this->ics('uid-ricorrente', "SUMMARY:Backup\r\nRRULE:FREQ=WEEKLY"), '"e2"'],
            'fatta.ics' => [$this->ics('uid-fatta', "SUMMARY:Già fatta\r\nSTATUS:COMPLETED\r\nCOMPLETED:20261201T100000Z"), '"e3"'],
        ];

        Http::fake(fn (Request $r) => $this->server($r));
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_le_personali_sono_di_chi_le_scrive(): void
    {
        $id = $this->postJson('/api/profilo/da-fare/voci', ['titolo' => 'Chiamare il commercialista', 'scadenza' => '2026-12-31'])
            ->assertCreated()->json('id');

        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['fatta' => true])->assertOk()->assertJsonPath('fatta', true);
        $this->getJson('/api/profilo/da-fare')->assertOk()->assertJsonFragment(['titolo' => 'Chiamare il commercialista']);

        // Un collega dello stesso studio non la vede e non la tocca.
        Sanctum::actingAs(DueStudi::utente('editorA'), ['*']);
        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['titolo' => 'Rubata'])->assertNotFound();
        $this->deleteJson("/api/profilo/da-fare/voci/{$id}")->assertNotFound();
        $this->getJson('/api/profilo/da-fare')->assertOk()->assertJsonMissing(['titolo' => 'Chiamare il commercialista']);

        $this->assertSame('Chiamare il commercialista', CosaPersonale::withoutGlobalScopes()->find($id)->titolo);
    }

    public function test_collegare_nextcloud_trova_solo_gli_elenchi_di_attivita(): void
    {
        $collegamento = $this->collega();

        $this->assertCount(1, $collegamento['liste']);
        $this->assertSame('Attività', $collegamento['liste'][0]['nome']);
        $this->assertSame('#0082c9', $collegamento['liste'][0]['colore']);
        $this->assertArrayNotHasKey('password', $collegamento);
        $this->assertSame(self::SERVER.self::ELENCO, ListaCaldav::find($collegamento['liste'][0]['id'])->url);
    }

    public function test_una_password_sbagliata_non_salva_niente(): void
    {
        $this->password = 'altra';
        $prima = DB::table('collegamenti_caldav')->where('user_id', DueStudi::utente('adminA')->id)->count();

        $this->postJson('/api/profilo/da-fare/collegamenti', [
            'url' => self::SERVER, 'utente' => 'mario', 'password' => 'sbagliata',
        ])->assertStatus(422)->assertJsonPath('errors.url.0', fn ($m) => str_contains($m, 'password per applicazione'));

        $this->assertSame($prima, DB::table('collegamenti_caldav')->where('user_id', DueStudi::utente('adminA')->id)->count());
    }

    public function test_si_leggono_le_aperte_e_spuntarne_una_la_spunta_sul_server(): void
    {
        $lista = $this->collega()['liste'][0]['id'];

        $voci = $this->getJson("/api/profilo/da-fare/liste/{$lista}/voci")->assertOk()->json('voci');
        $titoli = array_column($voci, 'titolo');
        sort($titoli);
        $this->assertSame(['Backup', 'Pagare le bollette'], $titoli);

        $bollette = collect($voci)->firstWhere('titolo', 'Pagare le bollette');
        $this->assertSame('2026-12-20', $bollette['scadenza']);
        $this->assertSame('alta', $bollette['priorita']);

        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $bollette['href'], 'fatta' => true])
            ->assertOk()->assertJsonPath('fatta', true);

        $scrittura = end($this->scritture);
        $this->assertSame('PUT', $scrittura['metodo']);
        $this->assertSame('"e1"', $scrittura['if_match']);
        $ics = $this->file['bollette.ics'][0];
        $this->assertStringContainsString('STATUS:COMPLETED', $ics);
        $this->assertStringContainsString('PERCENT-COMPLETE:100', $ics);
        $this->assertMatchesRegularExpression('/COMPLETED:\d{8}T\d{6}Z/', $ics);
        // Quello che la pagina non conosce resta com'era.
        $this->assertStringContainsString('X-NEXTCLOUD-PROVA:resta', $ics);
        $this->assertStringContainsString('BEGIN:VALARM', $ics);

        // E si torna indietro.
        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $bollette['href'], 'fatta' => false])->assertOk();
        $ics = $this->file['bollette.ics'][0];
        $this->assertStringContainsString('STATUS:NEEDS-ACTION', $ics);
        $this->assertDoesNotMatchRegularExpression('/^COMPLETED:/m', $ics);
    }

    public function test_un_attivita_nuova_finisce_sul_server(): void
    {
        $lista = $this->collega()['liste'][0]['id'];

        $voce = $this->postJson("/api/profilo/da-fare/liste/{$lista}/voci", ['titolo' => 'Comprare il toner', 'scadenza' => '2027-01-10', 'priorita' => 'bassa'])
            ->assertCreated()->json();

        $this->assertStringStartsWith(self::SERVER.self::ELENCO, $voce['href']);
        $this->assertSame('*', end($this->scritture)['if_none_match']);
        $ics = $this->file[basename($voce['href'])][0];
        $this->assertStringContainsString('SUMMARY:Comprare il toner', $ics);
        $this->assertStringContainsString('DUE;VALUE=DATE:20270110', $ics);
        $this->assertStringContainsString('PRIORITY:9', $ics);
    }

    public function test_non_si_scrive_fuori_dall_elenco_ne_si_chiude_una_serie(): void
    {
        $lista = $this->collega()['liste'][0]['id'];
        $prima = count($this->scritture);

        foreach ([
            '/remote.php/dav/calendars/mario/personale/evento.ics',
            self::ELENCO.'../personale/evento.ics',
            self::ELENCO.'..%2Fpersonale%2Fevento.ics',
            'https://altrove.example'.self::ELENCO.'bollette.ics',
        ] as $href) {
            $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $href, 'fatta' => true])->assertStatus(422);
            $this->deleteJson("/api/profilo/da-fare/liste/{$lista}/voci?href=".urlencode($href))->assertStatus(422);
        }

        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => self::ELENCO.'ricorrente.ics', 'fatta' => true])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'si ripete'));

        $this->assertCount($prima, $this->scritture);
    }

    public function test_sul_kanban_una_personale_passa_da_una_colonna_all_altra(): void
    {
        $id = $this->postJson('/api/profilo/da-fare/voci', ['titolo' => 'Rinnovare la polizza'])
            ->assertCreated()->assertJsonPath('colonna', 'da_fare')->json('id');

        $inCorso = $this->putJson("/api/profilo/da-fare/voci/{$id}", ['colonna' => 'in_corso'])
            ->assertOk()->assertJsonPath('colonna', 'in_corso')->json('in_corso_dal');
        $this->assertNotNull($inCorso);

        // Rimetterla dov'è non azzera da quando ci sta.
        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['colonna' => 'in_corso'])->assertJsonPath('in_corso_dal', $inCorso);

        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['colonna' => 'in_attesa'])
            ->assertOk()->assertJsonPath('colonna', 'in_attesa')->assertJsonPath('in_corso_dal', null);
        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['colonna' => 'fatta'])
            ->assertOk()->assertJsonPath('fatta', true)->assertJsonPath('in_attesa_dal', null);
        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['colonna' => 'da_fare'])
            ->assertOk()->assertJsonPath('fatta', false)->assertJsonPath('colonna', 'da_fare');
        $this->putJson("/api/profilo/da-fare/voci/{$id}", ['colonna' => 'altrove'])->assertStatus(422);
    }

    public function test_sul_kanban_un_attivita_di_nextcloud_va_in_corso_ma_non_in_attesa(): void
    {
        $lista = $this->collega()['liste'][0]['id'];
        $href = self::ELENCO.'bollette.ics';

        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $href, 'colonna' => 'in_corso'])
            ->assertOk()->assertJsonPath('colonna', 'in_corso');
        $this->assertStringContainsString('STATUS:IN-PROCESS', $this->file['bollette.ics'][0]);

        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $href, 'colonna' => 'fatta'])
            ->assertOk()->assertJsonPath('colonna', 'fatta');
        $this->assertStringContainsString('STATUS:COMPLETED', $this->file['bollette.ics'][0]);

        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $href, 'colonna' => 'da_fare'])
            ->assertOk()->assertJsonPath('colonna', 'da_fare');
        $ics = $this->file['bollette.ics'][0];
        $this->assertStringContainsString('STATUS:NEEDS-ACTION', $ics);
        $this->assertDoesNotMatchRegularExpression('/^COMPLETED:/m', $ics);

        $scritte = count($this->scritture);
        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => $href, 'colonna' => 'in_attesa'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'in attesa'));
        // Una serie si può mettere in corso, non chiudere.
        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => self::ELENCO.'ricorrente.ics', 'colonna' => 'fatta'])
            ->assertStatus(422);
        $this->assertCount($scritte, $this->scritture);

        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => self::ELENCO.'ricorrente.ics', 'colonna' => 'in_corso'])
            ->assertOk()->assertJsonPath('colonna', 'in_corso');
    }

    public function test_la_giornata_accetta_un_impegno_nato_da_una_cosa_personale(): void
    {
        $id = $this->postJson('/api/profilo/da-fare/voci', ['titolo' => 'Chiamare la banca'])->assertCreated()->json('id');

        foreach ([['cosa_personale', $id], ['attivita_caldav', null]] as [$origine, $origineId]) {
            $this->postJson('/api/profilo/giornata/impegni', [
                'data' => '2026-12-15', 'ora_inizio' => '09:00', 'ora_fine' => '10:00',
                'titolo' => 'Chiamare la banca', 'origine' => $origine, 'origine_id' => $origineId,
            ])->assertCreated()->assertJsonPath('origine', $origine);
        }
    }

    public function test_le_attivita_di_nextcloud_si_spengono_schermata_per_schermata(): void
    {
        $this->getJson('/api/me')->assertOk()->assertJsonPath('caldav_spento', []);

        $this->putJson('/api/profilo/preferenze', ['caldav_spento' => ['kanban', 'dashboard']])->assertOk();
        $this->getJson('/api/me')->assertJsonPath('caldav_spento', ['kanban', 'dashboard']);

        $this->putJson('/api/profilo/preferenze', ['caldav_spento' => ['altrove']])->assertStatus(422);
    }

    public function test_l_elenco_di_un_altro_non_si_tocca(): void
    {
        $lista = $this->collega()['liste'][0]['id'];

        Sanctum::actingAs(DueStudi::utente('editorA'), ['*']);
        $this->getJson("/api/profilo/da-fare/liste/{$lista}/voci")->assertNotFound();
        $this->putJson("/api/profilo/da-fare/liste/{$lista}/voci", ['href' => self::ELENCO.'bollette.ics', 'fatta' => true])->assertNotFound();
        $this->putJson("/api/profilo/da-fare/liste/{$lista}", ['attiva' => false])->assertNotFound();
    }

    // ---------------------------------------------------------------------

    private function collega(): array
    {
        return $this->postJson('/api/profilo/da-fare/collegamenti', [
            'nome' => 'Nextcloud', 'url' => self::SERVER, 'utente' => 'mario', 'password' => 'giusta',
        ])->assertCreated()->json();
    }

    private function ics(string $uid, string $righe): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Nextcloud Tasks//IT\r\nBEGIN:VTODO\r\nUID:{$uid}\r\nDTSTAMP:20261201T090000Z\r\n{$righe}\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
    }

    /** Un Nextcloud in miniatura. */
    private function server(Request $r)
    {
        $percorso = (string) parse_url($r->url(), PHP_URL_PATH);
        $metodo = $r->method();

        if ($percorso === '/.well-known/caldav') {
            return Http::response('', 301, ['Location' => '/remote.php/dav/']);
        }

        [$utente, $password] = explode(':', base64_decode(substr($r->header('Authorization')[0] ?? '', 6)) ?: ':', 2) + [1 => ''];
        if ($utente !== 'mario' || $password !== $this->password) {
            return Http::response('', 401, ['WWW-Authenticate' => 'Basic realm="Nextcloud"']);
        }

        $ms = fn (string $dentro) => Http::response('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:cal="urn:ietf:params:xml:ns:caldav" xmlns:x1="http://apple.com/ns/ical/">'.$dentro.'</d:multistatus>', 207);
        $ok = fn (string $props) => "<d:propstat><d:prop>{$props}</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>";

        if ($metodo === 'PROPFIND' && $percorso === '/remote.php/dav/') {
            return $ms('<d:response><d:href>/remote.php/dav/</d:href>'.$ok('<d:current-user-principal><d:href>/remote.php/dav/principals/users/mario/</d:href></d:current-user-principal>').'</d:response>');
        }

        if ($metodo === 'PROPFIND' && $percorso === '/remote.php/dav/principals/users/mario/') {
            return $ms('<d:response><d:href>'.$percorso.'</d:href>'.$ok('<cal:calendar-home-set><d:href>/remote.php/dav/calendars/mario/</d:href></cal:calendar-home-set>').'</d:response>');
        }

        if ($metodo === 'PROPFIND' && $percorso === '/remote.php/dav/calendars/mario/') {
            return $ms(
                '<d:response><d:href>/remote.php/dav/calendars/mario/</d:href>'.$ok('<d:resourcetype><d:collection/></d:resourcetype>').'</d:response>'
                .'<d:response><d:href>'.self::ELENCO.'</d:href>'.$ok('<d:resourcetype><d:collection/><cal:calendar/></d:resourcetype><d:displayname>Attività</d:displayname><cal:supported-calendar-component-set><cal:comp name="VTODO"/></cal:supported-calendar-component-set><x1:calendar-color>#0082C9FF</x1:calendar-color>').'</d:response>'
                .'<d:response><d:href>/remote.php/dav/calendars/mario/personale/</d:href>'.$ok('<d:resourcetype><d:collection/><cal:calendar/></d:resourcetype><d:displayname>Personale</d:displayname><cal:supported-calendar-component-set><cal:comp name="VEVENT"/></cal:supported-calendar-component-set>').'</d:response>'
            );
        }

        if ($metodo === 'REPORT' && $percorso === self::ELENCO) {
            // Come Nextcloud: il filtro su COMPLETED si rispetta.
            $dentro = '';
            foreach ($this->file as $nome => [$ics, $etag]) {
                if (str_contains($ics, "\nCOMPLETED:")) continue;
                $dentro .= '<d:response><d:href>'.self::ELENCO.$nome.'</d:href>'.$ok('<d:getetag>'.htmlspecialchars($etag).'</d:getetag><cal:calendar-data>'.htmlspecialchars($ics).'</cal:calendar-data>').'</d:response>';
            }

            return $ms($dentro);
        }

        if (str_starts_with($percorso, self::ELENCO)) {
            $nome = substr($percorso, strlen(self::ELENCO));

            if ($metodo === 'GET') {
                return isset($this->file[$nome])
                    ? Http::response($this->file[$nome][0], 200, ['ETag' => $this->file[$nome][1]])
                    : Http::response('', 404);
            }

            if ($metodo === 'PUT' || $metodo === 'DELETE') {
                $this->scritture[] = [
                    'metodo' => $metodo,
                    'nome' => $nome,
                    'if_match' => $r->header('If-Match')[0] ?? null,
                    'if_none_match' => $r->header('If-None-Match')[0] ?? null,
                ];

                if ($metodo === 'DELETE') {
                    unset($this->file[$nome]);

                    return Http::response('', 204);
                }

                $etag = '"e'.(count($this->scritture) + 10).'"';
                $this->file[$nome] = [$r->body(), $etag];

                return Http::response('', 204, ['ETag' => $etag]);
            }
        }

        return Http::response('', 404);
    }
}

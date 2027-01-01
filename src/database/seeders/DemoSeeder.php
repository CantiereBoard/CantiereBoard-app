<?php

namespace Database\Seeders;

use App\Enums\Ruolo;
use App\Models\Allegato;
use App\Models\AuditEvento;
use App\Models\CategoriaNota;
use App\Models\CosaDaFare;
use App\Models\DocumentType;
use App\Models\Mansione;
use App\Models\NotaCantiere;
use App\Models\Organization;
use App\Models\Tecnico;
use App\Models\User;
use App\Models\Verbale;
use App\Support\Moduli;
use Carbon\CarbonImmutable;
use Database\Seeders\Demo\MaterialeDemo;
use Database\Seeders\Demo\MaterialeProprio;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Throwable;

/**
 * I dati della demo: uno studio, due persone, tre cantieri.
 *
 * ## Le date si contano da oggi
 *
 * Una copia salvata del database invecchierebbe: dopo un mese il Gantt sarebbe
 * tutto nel passato e i DURC tutti scaduti, e la demo mostrerebbe un programma
 * in cui non succede niente. Qui ogni data è «fra tanti giorni» o «tanti
 * giorni fa», e ogni mattina la demo racconta un cantiere a metà: lavorazioni
 * finite, una in corso, le prossime in calendario, un DURC che scade fra
 * qualche giorno e uno già scaduto, la nota di ieri.
 *
 * ## Si passa dalle API
 *
 * Cantieri, imprese, disegni, foto, note e il resto si creano chiamando le
 * stesse rotte che usa il browser, con il token di uno dei due utenti. Così i
 * file passano dalle stesse elaborazioni di un caricamento vero (il DXF
 * normalizzato, le foto ridotte e le miniature), le regole di validazione
 * valgono anche qui, e il proprietario di ogni cosa è chi l'ha creata. Se
 * un'API cambia in modo incompatibile, il ripristino notturno fallisce e lo
 * dice: la demo fa anche da prova del rilascio.
 *
 * Direttamente sul database si fa solo quello che le API non permettono,
 * oppure che in demo è bloccato: lo studio, gli utenti con la loro password
 * pubblica, i moduli concessi, le date di creazione retrodatate.
 *
 * I nomi sono inventati, le partite IVA mancano, le email usano il dominio
 * riservato `.example`: niente di quello che si vede deve poter corrispondere
 * a qualcuno.
 */
class DemoSeeder extends Seeder
{
    private MaterialeDemo $materiale;

    private ?MaterialeProprio $proprio = null;

    private CarbonImmutable $oggi;

    /** id utente => token in chiaro, per le chiamate alle API. */
    private array $token = [];

    private User $admin;

    private User $editor;

    /** Lo studio da riempire, se non è il primo: vedi inStudio(). */
    private ?Organization $studioScelto = null;

    private ?array $accountScelti = null;

    /**
     * Gli stessi dati in un altro studio, con altri due account.
     *
     * Serve alle prove automatiche dell'isolamento (tests/Support/DueStudi.php):
     * due studi con la stessa forma permettono di chiedere a ogni rotta, per
     * ogni specie di dato, se uno dei due riesce a vedere quelli dell'altro.
     * La demo non lo usa: lì lo studio è il primo e gli account quelli di
     * config/demo.php.
     *
     * @param  array{admin: array{nome: string, email: string, ruolo: string}, editor: array{nome: string, email: string, ruolo: string}}  $account
     */
    public function inStudio(Organization $studio, array $account): static
    {
        $this->studioScelto = $studio;
        $this->accountScelti = $account;

        return $this;
    }

    public function run(): void
    {
        $this->oggi = CarbonImmutable::today();
        $this->materiale = new MaterialeDemo;

        try {
            $this->studio();
            $tecnici = $this->tecnici();
            $anagrafiche = $this->anagrafiche();

            $cantieri = [
                'villa-aurora' => $this->villaAurora($tecnici, $anagrafiche),
                'palazzina' => $this->palazzina($tecnici, $anagrafiche),
                'scuola' => $this->scuola($tecnici, $anagrafiche),
            ];
            $this->coseDelloStudio($cantieri);

            // Il materiale di chi gestisce la demo, solo nella demo: le prove
            // dell'isolamento (inStudio) non devono dipendere da una cartella
            // che sta fuori dal repository.
            if ($this->studioScelto === null) {
                $this->materialeProprio($cantieri);
            }
        } finally {
            $this->materiale->pulisci();
            $this->proprio?->pulisci();
            // I token usati qui non devono restare validi, e il registro delle
            // attività non deve aprirsi con duecento righe scritte alle tre di
            // notte: il primo evento che il visitatore vede deve essere il suo.
            PersonalAccessToken::query()->delete();
            AuditEvento::query()->delete();
        }
    }

    // --- Lo studio e le persone ---------------------------------------------

    private function studio(): void
    {
        $studio = $this->studioScelto ?? Organization::orderBy('id')->firstOrFail();
        $studio->update([
            'nome' => $this->studioScelto?->nome ?? 'Studio Tecnico Ferri',
            'quota_spazio' => max(1, (int) config('demo.quota_mb')) * 1024 * 1024,
        ]);

        // Tutti i moduli tranne le segnalazioni, che in demo sono spente.
        $moduli = array_values(array_diff(array_keys(Moduli::assegnabili()), ['segnalazioni']));
        DB::table('module_organization')->where('organization_id', $studio->id)->delete();
        DB::table('module_organization')->insert(array_map(fn (string $m) => [
            'organization_id' => $studio->id,
            'module' => $m,
            'attivo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $moduli));

        $account = $this->accountScelti ?? config('demo.account');
        $this->admin = $this->utente($studio, $account['admin'], $moduli);
        // Il registro attività è dell'amministrazione: all'utente non serve.
        $this->editor = $this->utente($studio, $account['editor'], array_values(array_diff($moduli, ['audit'])));

        // Il superadmin di chi gestisce la demo sta in uno **studio suo**, vuoto
        // e senza moduli. Dentro lo studio della demo la sua email era sotto
        // gli occhi di ogni visitatore: nell'elenco degli utenti, nella
        // rubrica dei tecnici (ogni utente di uno studio ha la sua scheda),
        // fra le persone con cui condividere, nel registro a ogni accesso. Da
        // superadmin vede e gestisce lo stesso tutti gli studi; il registro
        // delle sue modifiche nella demo lo salta RegistraAttivita.
        $superadmin = config('demo.superadmin');
        if ($this->studioScelto === null && ! empty($superadmin['email']) && ! empty($superadmin['password'])) {
            $gestione = Organization::firstOrCreate(['slug' => 'gestione-demo'], ['nome' => 'Gestione della demo', 'attiva' => true]);

            $gestore = new User;
            $gestore->organization_id = $gestione->id;
            $gestore->name = 'Gestore della demo';
            $gestore->email = $superadmin['email'];
            $gestore->password = Hash::make($superadmin['password']);
            $gestore->role = Ruolo::Superadmin->value;
            $gestore->save();
        }
    }

    private function utente(Organization $studio, array $dati, array $moduli, ?string $password = null): User
    {
        $utente = new User;
        $utente->organization_id = $studio->id;
        $utente->name = $dati['nome'];
        $utente->email = $dati['email'];
        $utente->password = Hash::make($password ?? config('demo.password'));
        $utente->role = $dati['ruolo'];
        $utente->save();
        $utente->sincronizzaModuli($moduli);

        return $utente;
    }

    /** @return array<string, int> */
    private function tecnici(): array
    {
        // I due colleghi hanno già la propria scheda di tecnico, legata
        // all'account: la si completa.
        $giulia = Tecnico::perUtente($this->admin);
        $giulia->update(['titolo' => 'Arch.', 'ruolo' => 'Direttore dei lavori', 'albo' => 'Ordine degli Architetti, n. 0000', 'colore' => '#1f6feb']);
        $marco = Tecnico::perUtente($this->editor);
        $marco->update(['titolo' => 'Geom.', 'ruolo' => 'Assistente alla direzione lavori', 'albo' => 'Collegio dei Geometri, n. 0000', 'colore' => '#8250df']);

        $paolo = $this->api($this->admin, 'POST', 'tecnici', [
            'titolo' => 'Ing.', 'nome' => 'Paolo', 'cognome' => 'Neri',
            'ruolo' => 'Coordinatore per la sicurezza', 'studio' => 'Neri Ingegneria (esterno)',
            'pec' => 'paolo.neri@pec.example', 'colore' => '#bf3989',
            'indirizzi_email' => [['email' => 'paolo.neri@example.com', 'etichetta' => 'Studio']],
            'referenti' => [['nome' => 'Paolo Neri', 'ruolo' => 'CSP/CSE', 'telefono' => '+39 333 000 0101']],
        ]);

        return ['giulia' => $giulia->id, 'marco' => $marco->id, 'paolo' => $paolo['id']];
    }

    /** @return array{imprese: array<string, int>, artigiani: array<string, int>} */
    private function anagrafiche(): array
    {
        $mansione = fn (string $parola) => Mansione::withoutGlobalScopes()
            ->where('organization_id', $this->admin->organization_id)
            ->where('nome', 'like', "%{$parola}%")->value('id');

        $imprese = [];
        foreach ([
            'edil' => ['Edil Costruzioni Demo S.r.l.', 'Via dell\'Industria 5', 'Bologna', 'edilcostruzioni', [$mansione('Edile')], 'Mario Galli', 'Capocantiere'],
            'lumen' => ['Impianti Elettrici Lumen S.n.c.', 'Via Volta 22', 'Casalecchio di Reno', 'lumen-impianti', [$mansione('Elettric')], 'Anna Riva', 'Titolare'],
            'termo' => ['Termoidraulica Esempio & Figli', 'Via Fermi 9', 'San Lazzaro di Savena', 'termoidraulica', [$mansione('Idraulic')], 'Franco Testa', 'Titolare'],
            'ponteggi' => ['Ponteggi Alto Sicuro S.r.l.', 'Via del Lavoro 41', 'Modena', 'altosicuro', [$mansione('Ponteggi')], 'Elena Sarti', 'Preposto'],
        ] as $chiave => [$nome, $indirizzo, $comune, $dominio, $mansioni, $referente, $ruolo]) {
            $imprese[$chiave] = $this->api($this->admin, 'POST', 'imprese', [
                'ragione_sociale' => $nome,
                'indirizzo' => $indirizzo,
                'comune' => $comune,
                'pec' => "{$dominio}@pec.example",
                'indirizzi_email' => [['email' => "ufficio@{$dominio}.example", 'etichetta' => 'Ufficio']],
                'referenti' => [['nome' => $referente, 'ruolo' => $ruolo, 'telefono' => '+39 333 000 0'.str_pad((string) (200 + count($imprese)), 3, '0', STR_PAD_LEFT)]],
                'mansioni' => array_values(array_filter($mansioni)),
            ])['id'];
        }

        $artigiani = [];
        foreach ([
            'moretti' => ['Luca', 'Moretti', 'Cartongesso', 'Bologna'],
            'conti' => ['Sara', 'Conti', 'Pitture', 'Imola'],
        ] as $chiave => [$nome, $cognome, $parola, $comune]) {
            $artigiani[$chiave] = $this->api($this->admin, 'POST', 'artigiani', [
                'nome' => $nome,
                'cognome' => $cognome,
                'comune' => $comune,
                'indirizzi_email' => [['email' => strtolower("{$nome}.{$cognome}@example.com")]],
                'referenti' => [['nome' => "{$nome} {$cognome}", 'telefono' => '+39 333 000 03'.(10 + count($artigiani))]],
                'mansioni' => array_values(array_filter([$mansione($parola)])),
            ])['id'];
        }

        // I documenti dell'anagrafica, con scadenze scelte per far vedere i
        // tre stati: a posto, in scadenza, scaduto.
        $durc = $this->tipoDocumento('DURC', 'impresa');
        foreach (['edil' => 75, 'lumen' => 6, 'termo' => -4, 'ponteggi' => 120] as $chiave => $giorni) {
            $this->documento('impresa', $imprese[$chiave], $durc, "DURC {$chiave}", $giorni, null);
        }
        $this->documento('impresa', $imprese['edil'], $this->tipoDocumento('Visura camerale', 'impresa'), 'Visura camerale', null, null);
        $this->documento('artigiano', $artigiani['moretti'], $this->tipoDocumento('DURC', 'artigiano'), 'DURC Moretti', 40, null);

        return ['imprese' => $imprese, 'artigiani' => $artigiani];
    }

    // --- I cantieri ---------------------------------------------------------

    /**
     * Il cantiere a metà strada: ristrutturazione in corso da un mese e mezzo,
     * con tutto quello che si può guardare.
     */
    private function villaAurora(array $tecnici, array $anagrafiche): int
    {
        ['imprese' => $imp, 'artigiani' => $art] = $anagrafiche;

        $c = $this->api($this->admin, 'POST', 'cantieri', [
            'nome' => 'Ristrutturazione Villa Aurora',
            'codice' => 'C-'.$this->oggi->format('y').'-014',
            'indirizzo' => 'Via dei Tigli 14',
            'comune' => 'Bologna',
            'latitudine' => 44.4890,
            'longitudine' => 11.3260,
            'committente' => 'Famiglia Bianchi',
            'committente_email' => 'famiglia.bianchi@example.com',
            'direttore_lavori_tecnico_id' => $tecnici['giulia'],
            'csp_tecnico_id' => $tecnici['paolo'],
            'cse_tecnico_id' => $tecnici['paolo'],
            'descrizione' => 'Ristrutturazione completa di una villetta a due piani: demolizioni interne, nuovi impianti, cappotto termico e finiture.',
            'data_inizio' => $this->giorno(-45),
            'data_fine_presunta' => $this->giorno(75),
            'stato' => 'esecuzione',
        ])['id'];

        $this->collega($c, $tecnici, $imp, $art, ['edil' => 'affidataria', 'lumen' => 'esecutrice', 'termo' => 'esecutrice', 'ponteggi' => 'subappaltatrice'], ['moretti', 'conti'], ['giulia', 'paolo', 'marco']);
        $this->condividi($c, $this->editor);

        $this->api($this->admin, 'POST', "cantieri/{$c}/foto", [], [
            'foto' => $this->materiale->foto('copertina'),
        ]);

        // Documenti del cantiere e dell'impresa per questo cantiere.
        $this->documento('cantiere', $c, $this->tipoDocumento('Notifica preliminare', 'cantiere'), 'Notifica preliminare', null, $c);
        $this->documento('cantiere', $c, $this->tipoDocumento('PSC - Piano di Sicurezza e Coordinamento', 'cantiere'), 'PSC rev. 0', null, $c);
        $this->documento('impresa', $imp['edil'], $this->tipoDocumento('POS - Piano Operativo di Sicurezza', 'impresa'), 'POS Edil Costruzioni', null, $c);

        $this->gantt($c, 'Programma lavori', [
            ['Allestimento cantiere e ponteggi', -45, -41, 100, 'impresa', $imp['ponteggi']],
            ['Demolizioni interne e sgomberi', -40, -29, 100, 'impresa', $imp['edil']],
            ['Impianto elettrico sottotraccia', -26, -6, 100, 'impresa', $imp['lumen']],
            ['Impianto idrico e riscaldamento', -20, 3, 75, 'impresa', $imp['termo']],
            ['Massetti e sottofondi', 4, 12, 0, 'impresa', $imp['edil']],
            ['Cappotto termico', 6, 24, 0, 'impresa', $imp['edil']],
            ['Pareti e controsoffitti in cartongesso', 13, 27, 0, 'artigiano', $art['moretti']],
            ['Pavimenti e rivestimenti', 28, 44, 0, 'da_definire', 'Posatore da scegliere'],
            ['Tinteggiature', 45, 55, 0, 'artigiano', $art['conti']],
            ['Smontaggio ponteggi', 58, 60, 0, 'impresa', $imp['ponteggi']],
            ['Fine lavori', 75, 75, 0, null, null, 'milestone'],
        ]);

        // La tavola, con i punti fotografati sopra. In due versioni: la
        // prima con bagno e studio ancora un locale solo, poi la revisione con
        // il tramezzo, caricata sopra come versione nuova — è anche la prova,
        // a ogni ripristino, che la rotta delle versioni funziona.
        $tavola = $this->api($this->admin, 'POST', "cantieri/{$c}/disegni", [
            'nome' => 'Pianta piano terra - stato di progetto',
            'descrizione' => 'Tavola A.02, scala 1:100',
        ], ['file' => $this->materiale->piantaDxf('A02-pianta-piano-terra-rev0.dxf', primaVersione: true)]);
        $tavola = $this->api($this->admin, 'POST', "disegni/{$tavola['id']}/versioni", [],
            ['file' => $this->materiale->piantaDxf('A02-pianta-piano-terra.dxf')]);
        $this->miniatura($tavola['id'], $this->materiale->piantaMiniatura('A02-miniatura.png'));
        $this->appuntiSullaPianta($tavola['id']);

        $this->fotoSullaPianta($tavola['id']);

        // La cronologia delle foto del cantiere, distribuite nelle settimane:
        // quelle che non hanno un posto sulla pianta.
        foreach ([
            [-44, 'cantiere-materiali', 'allestimento'],
            [-38, 'cantiere-demolizioni', 'demolizioni'],
            [-31, 'cantiere-macerie', 'demolizioni'],
            [-12, 'cantiere-ponteggi', 'ponteggi'],
            [-9, 'cantiere-rotolo-tubi', 'riscaldamento'],
            [-9, 'cantiere-posa-radiante', 'riscaldamento'],
        ] as $i => [$giorni, $nome, $etichetta]) {
            $risposta = $this->api($this->editor, 'POST', "cantieri/{$c}/fotografie", [
                'etichette' => [$etichetta],
            ], ['foto' => [$this->materiale->foto($nome)]]);

            foreach ($risposta['foto'] ?? [] as $foto) {
                Allegato::whereKey($foto['id'])->update([
                    'scattata_il' => $this->oggi->addDays($giorni)->setTime(10 + $i, 15),
                    'created_at' => $this->oggi->addDays($giorni)->setTime(17, 40),
                ]);
            }
        }

        // Le note: il diario del cantiere, l'ultima di ieri.
        $appunto = $this->categoria('Appunto');
        $rilievo = $this->categoria('Rilievo');
        $this->nota($this->admin, $c, $appunto, -40, 'Consegna lavori fatta con il committente. Chiavi del cancello consegnate a Galli (Edil Costruzioni).');
        $this->nota($this->editor, $c, $rilievo, -27, 'Rilevato un architrave lesionato sulla porta tra cucina e soggiorno: da verificare con lo strutturista prima di procedere.');
        $this->nota($this->admin, $c, $appunto, -9, 'Il committente chiede di spostare il punto luce del soggiorno di 50 cm verso la finestra. Concordato con Lumen, nessun costo aggiuntivo.');
        $this->nota($this->editor, $c, $rilievo, -1, 'Prova di tenuta del riscaldamento a pavimento superata: 24 ore senza cali di pressione.', [
            $this->materiale->foto('manometro'),
        ]);

        // Le cose da fare, fra studio e cantiere, alcune già chiuse.
        $this->cosa($this->admin, $c, 'Verificare il DURC della termoidraulica (scaduto)', $this->editor, -4);
        $this->cosa($this->admin, $c, 'Ordinare i campioni dei pavimenti da far scegliere al committente', $this->editor, -6);
        $this->cosa($this->editor, $c, 'Chiedere allo strutturista il dettaglio del nuovo architrave', $this->admin, -26, true);
        $this->cosa($this->editor, $c, 'Foto dello stato dei massetti prima della posa', null, -2);
        $this->cosa($this->admin, $c, 'Programmare il sopralluogo del CSE per il cappotto', $this->admin, -1);

        // I verbali, di sicurezza e di cantiere: per ciascuno uno già inviato
        // e uno ancora in bozza, così si vedono tutti e due gli stati.
        $this->verbaleInviato([
            'tipo' => 'sicurezza',
            'titolo' => 'Sopralluogo CSE n. 3',
            'data_verbale' => $this->giorno(-21),
            'contenuto' => "Presenti in cantiere Edil Costruzioni, Lumen e la Termoidraulica.\n\nConclusa la demolizione dei tramezzi interni: macerie allontanate, aperture verso il vano scala protette con parapetti provvisori.\n\nLumen opera con il quadro di cantiere verificato e le prolunghe sollevate da terra: conforme.\n\nLa Termoidraulica inizia le tracce al piano primo: si ricorda l'uso degli otoprotettori e delle mascherine durante il taglio delle murature.",
            'imprese_presenti' => [$imp['edil'], $imp['lumen'], $imp['termo']],
        ], $c);
        $this->verbaleInviato([
            'tipo' => 'cantiere',
            'titolo' => 'Riunione di avvio degli impianti',
            'data_verbale' => $this->giorno(-28),
            'contenuto' => "Terminate le demolizioni nei tempi previsti.\n\nConcordata la sequenza degli impianti: prima le tracce elettriche di Lumen, poi idraulica e riscaldamento della Termoidraulica, in modo da non sovrapporre le squadre nelle stesse stanze.\n\nIl committente conferma la posizione dei sanitari nel bagno padronale come da tavola di progetto.",
            'imprese_presenti' => [$imp['edil'], $imp['lumen'], $imp['termo']],
        ], $c);
        $this->api($this->admin, 'POST', "cantieri/{$c}/verbali", [
            'tipo' => 'sicurezza',
            'titolo' => 'Sopralluogo CSE n. 4',
            'data_verbale' => $this->giorno(-7),
            'contenuto' => "Presenti in cantiere Edil Costruzioni e Lumen.\n\nPonteggio sul fronte nord: verificati ancoraggi e parapetti, conforme al PiMUS.\n\nSi ricorda alla Termoidraulica di trasmettere il DURC aggiornato entro la settimana: senza, non potrà accedere al cantiere.\n\nProssimo sopralluogo previsto all'avvio del cappotto termico.",
            'imprese_presenti' => [$imp['edil'], $imp['lumen']],
        ]);
        $this->api($this->admin, 'POST', "cantieri/{$c}/verbali", [
            'tipo' => 'cantiere',
            'titolo' => 'Riunione di avanzamento',
            'data_verbale' => $this->giorno(-14),
            'contenuto' => "Avanzamento in linea con il programma, con un ritardo di tre giorni sugli impianti idraulici recuperabile durante i massetti.\n\nIl committente conferma la scelta degli infissi presentata la settimana scorsa.",
            'imprese_presenti' => [$imp['edil'], $imp['termo']],
            'artigiani_presenti' => [$art['moretti']],
        ]);

        // Un provvedimento del CSE con il suo seguito: la contestazione alla
        // termoidraulica, inviata e rimasta senza adeguamento, e la
        // segnalazione al committente ancora in bozza. È la catena che la
        // linguetta Sicurezza mostra (docs/verbali.md).
        $contestazione = [
            'tipo' => 'provvedimento',
            'provvedimento' => 'contestazione',
            'titolo' => 'Lavorazioni senza DURC e senza POS aggiornato',
            'data_verbale' => $this->giorno(-6),
            'contenuto' => "Durante il sopralluogo del giorno la Termoidraulica Esempio & Figli operava al piano primo senza aver trasmesso il DURC aggiornato, già richiesto con il verbale di sopralluogo n. 4, e senza l'aggiornamento del POS per la posa dell'impianto di riscaldamento.",
            'imprese_presenti' => [$imp['termo']],
            'inosservanze' => ['pos', 'psc'],
            'termine_adeguamento' => $this->giorno(-3),
        ];
        $id = $this->api($this->admin, 'POST', "cantieri/{$c}/verbali", $contestazione)['id'];
        $this->api($this->admin, 'POST', "verbali/{$id}/invia", $contestazione);
        $this->api($this->admin, 'PUT', "verbali/{$id}/esito", [
            'esito' => 'non_adeguato',
            'esito_il' => $this->giorno(-2),
            'esito_note' => 'Al sopralluogo di verifica il POS aggiornato non era ancora arrivato.',
        ]);
        $this->api($this->admin, 'POST', "cantieri/{$c}/verbali", [
            'tipo' => 'provvedimento',
            'provvedimento' => 'segnalazione',
            'titolo' => 'Lavorazioni senza DURC e senza POS aggiornato',
            'data_verbale' => $this->giorno(-1),
            'contenuto' => "La Termoidraulica Esempio & Figli non si è adeguata entro il termine indicato nella contestazione.",
            'imprese_presenti' => [$imp['termo']],
            'inosservanze' => ['pos', 'psc'],
            'proposte' => ['sospensione_lavori'],
            'precedente_id' => $id,
        ]);

        return $c;
    }

    /** Il cantiere che sta per cominciare: progetto, planimetria, programma. */
    private function palazzina(array $tecnici, array $anagrafiche): int
    {
        ['imprese' => $imp] = $anagrafiche;

        $c = $this->api($this->admin, 'POST', 'cantieri', [
            'nome' => 'Nuova palazzina Via Roma',
            'codice' => 'C-'.$this->oggi->format('y').'-021',
            'indirizzo' => 'Via Roma 88',
            'comune' => 'Modena',
            'latitudine' => 44.6440,
            'longitudine' => 10.9280,
            'committente' => 'Immobiliare Esempio S.r.l.',
            'committente_email' => 'ufficiotecnico@immobiliare.example',
            'direttore_lavori_tecnico_id' => $tecnici['giulia'],
            'csp_tecnico_id' => $tecnici['paolo'],
            'cse_tecnico_id' => $tecnici['paolo'],
            'descrizione' => 'Nuova costruzione di una palazzina di sei alloggi su tre piani, con autorimesse interrate.',
            'data_inizio' => $this->giorno(20),
            'data_fine_presunta' => $this->giorno(400),
            'stato' => 'progettazione',
        ])['id'];

        $this->collega($c, $tecnici, $imp, [], ['edil' => 'affidataria', 'ponteggi' => 'subappaltatrice'], [], ['giulia', 'paolo']);
        $this->condividi($c, $this->editor, ['pianificazione']);

        $titolo = 'Nuova palazzina Via Roma - planimetria di cantiere';
        $planimetria = $this->api($this->admin, 'POST', "cantieri/{$c}/disegni", [
            'nome' => 'Planimetria generale di cantiere',
            'descrizione' => 'Layout con baracca, gru e accesso carrabile',
        ], ['file' => $this->materiale->planimetriaPdf('planimetria-cantiere.pdf', $titolo)]);
        $this->miniatura($planimetria['id'], $this->materiale->planimetriaMiniatura('planimetria-miniatura.png', $titolo));

        $this->gantt($c, 'Cronoprogramma preliminare', [
            ['Allestimento area e recinzione', 20, 26, 0, 'impresa', $imp['edil']],
            ['Scavi e sbancamenti', 27, 45, 0, 'impresa', $imp['edil']],
            ['Fondazioni e interrato', 46, 95, 0, 'impresa', $imp['edil']],
            ['Strutture in elevazione', 96, 200, 0, 'impresa', $imp['edil']],
            ['Ponteggi di facciata', 150, 330, 0, 'impresa', $imp['ponteggi']],
            ['Copertura', 201, 230, 0, 'da_definire', 'Impresa coperture'],
        ]);

        $this->nota($this->admin, $c, $this->categoria('Appunto'), -5, 'Il comune ha rilasciato il permesso di costruire. In attesa della notifica preliminare per fissare la data di inizio lavori.');
        $this->cosa($this->admin, $c, 'Inviare la notifica preliminare all\'ASL e all\'Ispettorato', $this->admin, -3);
        $this->cosa($this->editor, $c, 'Raccogliere i POS delle imprese prima dell\'inizio lavori', $this->editor, -2);

        return $c;
    }

    /** Il cantiere di Marco, piccolo e pubblico: un editor ha anche i suoi. */
    private function scuola(array $tecnici, array $anagrafiche): int
    {
        ['imprese' => $imp, 'artigiani' => $art] = $anagrafiche;

        $c = $this->api($this->editor, 'POST', 'cantieri', [
            'nome' => 'Manutenzione scuola primaria Collodi',
            'codice' => 'LP-'.$this->oggi->format('y').'-003',
            'indirizzo' => 'Via Collodi 3',
            'comune' => 'Imola',
            'latitudine' => 44.3530,
            'longitudine' => 11.7140,
            'committente' => 'Comune (esempio)',
            'lavoro_pubblico' => true,
            'rup_tecnico_id' => $tecnici['paolo'],
            'direttore_lavori_tecnico_id' => $tecnici['marco'],
            'descrizione' => 'Rifacimento dei servizi igienici del primo piano, da completare durante la chiusura estiva.',
            'data_inizio' => $this->giorno(-10),
            'data_fine_presunta' => $this->giorno(25),
            'stato' => 'esecuzione',
        ])['id'];

        $this->collega($c, $tecnici, $imp, $art, ['termo' => 'affidataria'], ['conti'], ['marco', 'paolo'], $this->editor);

        $this->gantt($c, 'Lavori servizi igienici', [
            ['Rimozione sanitari e rivestimenti', -10, -6, 100, 'impresa', $imp['termo']],
            ['Nuovi scarichi e adduzioni', -5, 8, 40, 'impresa', $imp['termo']],
            ['Rivestimenti e sanitari', 9, 18, 0, 'impresa', $imp['termo']],
            ['Tinteggiatura', 19, 23, 0, 'artigiano', $art['conti']],
        ], $this->editor);

        $this->nota($this->editor, $c, $this->categoria('Rilievo'), -8, 'Trovata una tubazione in ferro corrosa sotto il pavimento del bagno maschile: sostituita in giornata, documentato con foto.');
        $this->cosa($this->editor, $c, 'Verbale di sospensione per il collaudo dell\'impianto', $this->editor, -1);

        return $c;
    }

    // --- Il materiale di chi gestisce la demo --------------------------------

    /**
     * Disegni e foto da `Demo/materiale/` (vedi MaterialeProprio), in aggiunta
     * a quelli generati.
     *
     * Li carica chi il cantiere lo possiede: Giulia, e Marco per la scuola.
     * Una voce che non va si salta e lo si scrive nel log: un nome sbagliato
     * in un file scritto a mano non deve tenere la demo in manutenzione.
     *
     * @param  array<string, int>  $cantieri  chiave di materiale.json => id
     */
    private function materialeProprio(array $cantieri): void
    {
        $this->proprio = new MaterialeProprio;
        ['cantieri' => $materiale, 'problemi' => $problemi] = $this->proprio->leggi();

        foreach ($materiale as $chiave => ['disegni' => $disegni, 'foto' => $foto]) {
            $c = $cantieri[$chiave];
            $chi = $chiave === 'scuola' ? $this->editor : $this->admin;

            foreach ($disegni as $d) {
                $this->provaMateriale($problemi, basename($d['file']), fn () => $this->disegnoProprio($chi, $c, $d, $problemi));
            }

            foreach ($foto as $f) {
                $this->provaMateriale($problemi, basename($f['file']), function () use ($chi, $c, $f) {
                    $risposta = $this->api($chi, 'POST', "cantieri/{$c}/fotografie", array_filter([
                        'etichette' => $f['etichette'],
                    ]), ['foto' => [$this->proprio->file($f['file'])]]);

                    foreach ($risposta['foto'] ?? [] as $caricata) {
                        if ($f['giorni'] !== null) {
                            Allegato::whereKey($caricata['id'])->update([
                                'scattata_il' => $this->oggi->addDays($f['giorni'])->setTime(11, 20),
                                'created_at' => $this->oggi->addDays($f['giorni'])->setTime(17, 40),
                            ]);
                        }
                        $this->appuntiProprio($chi, $caricata['id'], $f['appunti']);
                    }
                });
            }
        }

        foreach ($problemi as $problema) {
            $this->command?->warn('Materiale della demo: '.$problema);
            logger()->warning('Materiale della demo: '.$problema);
        }
    }

    /**
     * La miniatura di una tavola. Di solito la fa il browser del primo che la
     * apre, ma nella demo i visitatori non caricano file, e l'elenco dei
     * disegni resterebbe di riquadri vuoti per sempre.
     */
    private function miniatura(int $disegno, UploadedFile $png): void
    {
        $this->api($this->admin, 'POST', "disegni/{$disegno}/miniatura", [], ['immagine' => $png]);
    }

    /**
     * Due fogli di appunti a mano salvati sulla pianta, come li lascerebbe chi
     * ci ha scritto sopra col dito durante un sopralluogo; il primo ripreso
     * più tardi, con il seguito aggiunto in coda. Le coordinate sono
     * quelle del disegno, in metri; anche lo spessore, che per questo è
     * qualche centimetro.
     */
    private function appuntiSullaPianta(int $disegno): void
    {
        $rosso = '#d92d20';
        $blu = '#1570ef';

        // Un tratto a mano: i punti di una curva, con un tremolio leggero
        // sempre uguale, così il segno non sembra tirato col righello.
        $mano = function (array $da, array $a, float $pancia = 0.0) {
            $punti = [];
            for ($i = 0; $i <= 16; $i++) {
                $t = $i / 16;
                $x = $da[0] + ($a[0] - $da[0]) * $t;
                $y = $da[1] + ($a[1] - $da[1]) * $t;
                $curva = sin(M_PI * $t) * $pancia + sin($i * 2.3) * 0.02;
                $lunghezza = hypot($a[0] - $da[0], $a[1] - $da[1]) ?: 1;
                array_push($punti, round($x - ($a[1] - $da[1]) / $lunghezza * $curva, 3), round($y + ($a[0] - $da[0]) / $lunghezza * $curva, 3));
            }

            return $punti;
        };
        $giro = function (float $cx, float $cy, float $rx, float $ry) {
            $punti = [];
            for ($i = 0; $i <= 26; $i++) {
                $angolo = 2 * M_PI * $i / 24 + 0.3;
                array_push($punti, round($cx + cos($angolo) * $rx * (1 + 0.03 * sin($i * 1.7)), 3), round($cy + sin($angolo) * $ry, 3));
            }

            return $punti;
        };
        $tratto = fn (string $colore, float $spessore, array $punti) => compact('colore', 'spessore', 'punti');

        // L'architrave lesionato fra cucina e soggiorno: un cerchio sulla
        // porta, una freccia e la scritta dei due segni a croce.
        $primi = [
            $tratto($rosso, 0.06, $giro(2.95, 5.05, 0.9, 0.55)),
            $tratto($rosso, 0.06, $mano([4.6, 6.4], [3.75, 5.45], 0.25)),
            $tratto($rosso, 0.06, $mano([3.75, 5.45], [4.15, 5.55])),
            $tratto($rosso, 0.06, $mano([3.75, 5.45], [3.8, 5.85])),
            $tratto($rosso, 0.05, $mano([4.75, 6.25], [5.25, 6.75])),
            $tratto($rosso, 0.05, $mano([4.75, 6.75], [5.25, 6.25])),
        ];
        $foglio = $this->api($this->editor, 'POST', "disegni/{$disegno}/lucidi", [
            'nome' => 'Sopralluogo architrave',
            'tratti' => $primi,
        ]);

        // Il seguito, aggiunto allo stesso foglio come fa il visualizzatore
        // con «Aggiungi a…»: il foglio si riscrive intero, con i tratti nuovi
        // in coda. Tornati a vedere la lesione, si è segnato dove continua sul
        // muro — una spezzata che scende a sinistra della porta — e la si è
        // sottolineata due volte. Va dritto alla stessa rotta del browser,
        // perché resti provata a ogni ripristino.
        $crepa = [];
        foreach ([[2.05, 5.6], [1.95, 5.85], [2.1, 6.05], [1.98, 6.3], [2.12, 6.5], [2.0, 6.75]] as [$x, $y]) {
            array_push($crepa, $x, $y);
        }
        $this->api($this->editor, 'PUT', "lucidi/{$foglio['id']}", [
            'nome' => $foglio['nome'],
            'tratti' => [
                ...$foglio['tratti'],
                $tratto($rosso, 0.05, $crepa),
                $tratto($rosso, 0.04, $mano([1.6, 6.95], [2.45, 6.95], 0.03)),
                $tratto($rosso, 0.04, $mano([1.65, 7.07], [2.4, 7.07], -0.03)),
            ],
        ]);

        // Il punto luce del soggiorno spostato di 50 cm verso la finestra.
        $this->api($this->admin, 'POST', "disegni/{$disegno}/lucidi", [
            'nome' => 'Punto luce soggiorno',
            'tratti' => [
                $tratto($blu, 0.05, $giro(3.2, 7.9, 0.22, 0.22)),
                $tratto($blu, 0.05, $mano([3.2, 8.15], [3.2, 8.75], 0.05)),
                $tratto($blu, 0.05, $mano([3.2, 8.75], [3.0, 8.5])),
                $tratto($blu, 0.05, $mano([3.2, 8.75], [3.4, 8.5])),
                $tratto($blu, 0.05, $giro(3.2, 8.95, 0.12, 0.12)),
            ],
        ]);
    }

    /**
     * Le foto scattate girando per casa, ognuna al suo posto sulla pianta e
     * quasi tutte con il cono ottico: dove stava chi scattava e dove guardava.
     *
     * Servono a far capire la **linea del tempo** sotto la tavola, quindi
     * contano le date più del numero. Sono raggruppate in una decina di
     * sopralluoghi, così ogni passo della linea accende più punti insieme, e
     * seguono il Gantt: stato di fatto, demolizioni, elettrico, riscaldamento.
     * Nessuna mostra lavori che il programma dà ancora da fare. Il bagno e il
     * soggiorno si rivedono più volte dallo stesso punto.
     *
     * Ogni cono guarda dove guarda la foto: se nell'immagine c'è la finestra,
     * davanti al cono c'è la finestra della pianta. Chi sposta un locale in
     * `MaterialeDemo::pianta()` ricontrolla anche questi.
     */
    private function fotoSullaPianta(int $disegno): void
    {
        // x, y in metri; direzione in gradi antiorari da +X; apertura del cono;
        // poi le foto: giorno, nome in Demo/foto, etichetta.
        $punti = [
            // Fuori.
            [5.0, -3.6, 90, 70, 'Fronte su strada', [[-44, 'esterno-recinzione', 'allestimento']]],
            [-1.9, 8.3, -12, 65, 'Fronte ovest: ponteggio', [[-41, 'esterno-ponteggio-ovest', 'ponteggi']]],
            [16.6, 9.9, 205, 60, 'Angolo nord-est: ponteggio', [[-41, 'esterno-ponteggio-angolo', 'ponteggi']]],

            // Soggiorno.
            [1.3, 5.6, 78, 60, 'Soggiorno: verso la finestra', [
                [-44, 'soggiorno-stato-di-fatto', 'stato di fatto'],
                [-6, 'soggiorno-radiante', 'riscaldamento'],
            ]],
            [4.1, 6.9, 238, 45, 'Soggiorno: appoggio lesionato sopra la porta', [[-27, 'soggiorno-architrave', 'strutture']]],
            [5.5, 9.2, 215, 60, 'Soggiorno: posa dei tubi radianti', [[-9, 'soggiorno-posa-tubi', 'riscaldamento']]],

            // Cucina e ingresso.
            [1.0, 4.4, -50, 70, 'Cucina: demolizioni', [[-38, 'cucina-demolizione', 'demolizioni']]],
            [5.3, 3.9, 180, 55, 'Cucina: vecchi tubi del riscaldamento', [[-17, 'cucina-saldatura', 'riscaldamento']]],
            [1.0, 1.7, 15, 60, 'Cucina: tubi sulla rete', [[-3, 'cucina-radiante', 'riscaldamento']]],
            // Due punti senza cono, come li posa chi tocca la tavola dal
            // computer: le foto sono primi piani, e non guardano un locale.
            [5.2, 0.9, null, null, 'Ingresso: vecchia scatola di derivazione', [[-27, 'ingresso-scatola', 'elettrico']]],
            [12.6, 5.6, null, null, 'Camera: solaio scoperto', [[-38, 'camera-solaio', 'strutture']]],

            // Camera.
            [9.7, 0.9, 82, 62, 'Camera: parete verso bagno e studio', [[-44, 'camera-stato-di-fatto', 'stato di fatto']]],
            [10.4, 3.0, 92, 62, 'Camera: circuiti verso bagno e studio', [[-6, 'camera-radiante', 'riscaldamento']]],
            [12.9, 3.4, 145, 50, 'Camera: collettore', [[-6, 'camera-collettore', 'riscaldamento']]],

            // Bagno: lo stesso punto, dalla porta alla finestra, in ogni fase.
            [8.9, 6.9, 92, 55, 'Bagno: dalla porta alla finestra', [
                [-44, 'bagno-1-stato-di-fatto', 'stato di fatto'],
                [-35, 'bagno-2-demolizione', 'demolizioni'],
                [-31, 'bagno-3-mattoni', 'demolizioni'],
                [-17, 'bagno-4-impianti', 'idrico'],
            ]],
            [7.7, 7.4, 190, 45, 'Bagno: angolo riportato al mattone', [[-31, 'bagno-angolo', 'demolizioni']]],
            [8.3, 9.1, -4, 40, 'Bagno: scatole elettriche', [[-21, 'bagno-elettrico', 'elettrico']]],

            // Studio.
            [13.2, 9.3, 262, 62, 'Studio: pareti raschiate', [[-35, 'studio-pareti', 'demolizioni']]],
            [11.7, 7.0, 80, 60, 'Studio: verso la finestra', [
                [-21, 'studio-in-lavorazione', 'elettrico'],
                [-6, 'studio-radiante', 'riscaldamento'],
            ]],
            [12.0, 9.3, 200, 45, 'Studio: scatole e corrugati', [[-17, 'studio-tracce', 'elettrico']]],
        ];

        foreach ($punti as $i => [$x, $y, $direzione, $apertura, $titolo, $foto]) {
            $id = null;
            $viste = [];

            foreach ($foto as [$giorni, $nome, $etichetta]) {
                // Il punto nasce con la prima foto; ai giri dopo ci si torna
                // e se ne aggiunge una, come fa chi è in cantiere.
                $punto = $id === null
                    ? $this->api($this->editor, 'POST', "disegni/{$disegno}/punti-foto", array_filter([
                        'x' => $x, 'y' => $y, 'titolo' => $titolo, 'etichette' => [$etichetta],
                        'direzione' => $direzione, 'apertura' => $apertura,
                    ], fn ($v) => $v !== null), ['foto' => [$this->materiale->foto($nome)]])
                    : $this->api($this->editor, 'POST', "punti-foto/{$id}/foto", ['etichette' => [$etichetta]],
                        ['foto' => [$this->materiale->foto($nome)]]);
                $id = $punto['id'];

                // Solo la foto appena arrivata: le altre hanno già il loro
                // giorno. I minuti seguono il giro per la casa.
                $nuove = array_diff(array_column($punto['foto'], 'id'), $viste);
                Allegato::whereKey($nuove)->update([
                    'scattata_il' => $this->oggi->addDays($giorni)->setTime(10, 5 + 2 * $i),
                    'created_at' => $this->oggi->addDays($giorni)->setTime(17, 10),
                ]);
                $viste = [...$viste, ...$nuove];
            }
        }
    }

    private function disegnoProprio(User $chi, int $cantiere, array $d, array &$problemi): void
    {
        $tavola = $this->api($chi, 'POST', "cantieri/{$cantiere}/disegni", array_filter([
            'nome' => $d['nome'],
            'descrizione' => $d['descrizione'],
        ], fn ($v) => $v !== null), ['file' => $this->proprio->file($d['file'])]);

        if ($d['miniatura'] !== null) {
            $this->provaMateriale($problemi, basename($d['miniatura']), fn () => $this->api($chi, 'POST', "disegni/{$tavola['id']}/miniatura", [], [
                'immagine' => $this->proprio->file($d['miniatura']),
            ]));
        }

        foreach ($d['punti'] as $p) {
            $this->provaMateriale($problemi, basename($d['file']).' (punto '.($p['titolo'] ?? "{$p['x']}, {$p['y']}").')', function () use ($chi, $tavola, $p) {
                $punto = $this->api($chi, 'POST', "disegni/{$tavola['id']}/punti-foto", array_filter([
                    'x' => $p['x'],
                    'y' => $p['y'],
                    'titolo' => $p['titolo'],
                    'etichette' => $p['etichette'],
                ], fn ($v) => $v !== null && $v !== []), $p['foto'] === [] ? [] : [
                    'foto' => array_map(fn (array $f) => $this->proprio->file($f['file']), $p['foto']),
                ]);

                if ($p['giorni'] !== null) {
                    $this->retrodata('punto_foto', $punto['id'], $p['giorni']);
                }

                // Le foto tornano nell'ordine in cui sono partite.
                foreach (array_values($punto['foto'] ?? []) as $i => $caricata) {
                    $this->appuntiProprio($chi, $caricata['id'], $p['foto'][$i]['appunti'] ?? null);
                }
            });
        }
    }

    private function appuntiProprio(User $chi, int $allegato, ?array $appunti): void
    {
        if ($appunti !== null) {
            $this->api($chi, 'PUT', "fotografie/allegato/{$allegato}/appunti", ['appunti' => $appunti]);
        }
    }

    /** Una voce del materiale: se l'API la rifiuta, si annota e si va avanti. */
    private function provaMateriale(array &$problemi, string $cosa, callable $fai): void
    {
        try {
            $fai();
        } catch (Throwable $e) {
            $problemi[] = "{$cosa}: ".$e->getMessage();
        }
    }

    /** Le cose dello studio, che non appartengono a nessun cantiere. */
    /**
     * Le cose da fare in studio: le sole che compaiono nel kanban e fra le
     * proposte della giornata, e lì soltanto per chi le deve fare. Quasi
     * tutte sono di Marco, così chi entra come editor trova la lavagna e il
     * lato della giornata pieni; sono sparse fra le colonne e le priorità
     * perché si vedano tutte.
     *
     * @param  array<string, int>  $cantieri
     */
    private function coseDelloStudio(array $cantieri): void
    {
        $this->cosaDiStudio($cantieri['villa-aurora'], 'Rinnovare la polizza RC professionale dello studio', 'media', null, -12);

        $this->cosaDiStudio($cantieri['villa-aurora'], 'Preparare il SAL n. 2 da mandare al committente', 'alta', $this->editor, -5, 'in_corso');
        $this->cosaDiStudio($cantieri['villa-aurora'], 'Chiedere a Lumen il preventivo per i punti luce aggiunti', 'media', $this->editor, -8, 'in_attesa');
        $this->cosaDiStudio($cantieri['palazzina'], 'Aggiornare il PSC con le fasi di scavo e sbancamento', 'alta', $this->editor, -3);
        $this->cosaDiStudio($cantieri['palazzina'], 'Controllare la notifica preliminare prima dell\'avvio', 'media', $this->editor, -2);
        $this->cosaDiStudio($cantieri['scuola'], 'Mandare al RUP il programma lavori aggiornato', 'alta', $this->editor, -1);
        $this->cosaDiStudio($cantieri['scuola'], 'Archiviare le foto dello stato di fatto dei bagni', 'bassa', $this->editor, -9);
        $this->cosaDiStudio($cantieri['villa-aurora'], 'Scrivere la relazione sull\'architrave per lo strutturista', 'media', $this->editor, -20, 'fatta');
    }

    // --- Pezzi riusati ------------------------------------------------------

    /**
     * Un colore per ogni figura che lavora nei cantieri della demo, tutti
     * diversi: senza, imprese e artigiani escono dello stesso colore e nel
     * Gantt e nel calendario non si distingue chi fa cosa. È lo stesso in
     * ogni cantiere, così un'impresa si riconosce passando dall'uno all'altro;
     * per i tecnici ripete quello della loro scheda.
     */
    private const COLORI = [
        'giulia' => '#1f6feb',
        'marco' => '#8250df',
        'paolo' => '#bf3989',
        'edil' => '#d4572a',
        'lumen' => '#d4a106',
        'termo' => '#1a7f64',
        'ponteggi' => '#8a5a2b',
        'moretti' => '#2f9e44',
        'conti' => '#0b8ec2',
    ];

    private function collega(int $cantiere, array $tecnici, array $imprese, array $artigiani, array $qualiImprese, array $qualiArtigiani, array $qualiTecnici, ?User $chi = null): void
    {
        $chi ??= $this->admin;

        foreach ($qualiImprese as $chiave => $ruolo) {
            $this->api($chi, 'POST', "cantieri/{$cantiere}/imprese", ['impresa_id' => $imprese[$chiave], 'ruolo' => $ruolo, 'colore' => self::COLORI[$chiave]]);
        }
        foreach ($qualiArtigiani as $chiave) {
            $this->api($chi, 'POST', "cantieri/{$cantiere}/artigiani", ['artigiano_id' => $artigiani[$chiave], 'colore' => self::COLORI[$chiave]]);
        }
        foreach ($qualiTecnici as $chiave) {
            $this->api($chi, 'POST', "cantieri/{$cantiere}/tecnici", ['tecnico_id' => $tecnici[$chiave], 'colore' => self::COLORI[$chiave]]);
        }
    }

    private function condividi(int $cantiere, User $con, array $capacita = ['pianificazione', 'sicurezza']): void
    {
        $this->api($this->admin, 'POST', "cantieri/{$cantiere}/utenti", ['user_id' => $con->id, 'capabilities' => $capacita]);
    }

    /**
     * Un diagramma a date reali. Ogni riga: nome, inizio e fine in giorni da
     * oggi, avanzamento, tipo e id dell'assegnatario (o il nome, per una
     * impresa da definire), e facoltativo il tipo di voce.
     */
    private function gantt(int $cantiere, string $nome, array $righe, ?User $chi = null): void
    {
        $chi ??= $this->admin;
        $gantt = $this->api($chi, 'POST', "cantieri/{$cantiere}/gantt", ['nome' => $nome, 'mostra_in_calendario' => true]);

        // Le imprese da definire sono un'opzione del diagramma, spenta alla
        // nascita: si accende solo dove una riga ne ha bisogno.
        if (in_array('da_definire', array_column($righe, 4), true)) {
            $this->api($chi, 'PUT', "gantt/{$gantt['id']}", ['nome' => $nome, 'mostra_in_calendario' => true, 'imprese_da_definire' => true]);
        }

        foreach ($righe as $riga) {
            [$voce, $da, $a, $avanzamento, $tipoAssegnatario, $assegnatario] = $riga;
            $milestone = ($riga[6] ?? null) === 'milestone';

            $dati = [
                'nome' => $voce,
                'tipo' => $milestone ? 'milestone' : 'lavorazione',
                'data_inizio' => $this->giorno($da),
                'data_fine' => $this->giorno($a),
                'avanzamento' => $avanzamento,
                // Quello che è già cominciato è confermato; il futuro lontano no.
                'confermata' => $da <= 14,
            ];

            if ($tipoAssegnatario === 'da_definire') {
                $dati += ['assegnatario_type' => 'da_definire', 'assegnatario_nome' => $assegnatario];
            } elseif ($tipoAssegnatario !== null) {
                $dati += ['assegnatario_type' => $tipoAssegnatario, 'assegnatario_id' => $assegnatario];
            }

            $this->api($chi, 'POST', "gantt/{$gantt['id']}/lavorazioni", $dati);
        }
    }

    private function documento(string $tipo, int $id, ?int $tipoDocumento, string $titolo, ?int $scadeFraGiorni, ?int $cantiere): void
    {
        $nomeFile = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $titolo)).'.pdf';

        $righe = [
            'Documento' => $titolo,
            'Intestatario' => match ($tipo) {
                'cantiere' => 'Cantiere',
                'impresa' => 'Impresa esecutrice',
                default => 'Lavoratore autonomo',
            },
            'Data di emissione' => $this->oggi->subDays(30)->format('d/m/Y'),
        ];
        if ($scadeFraGiorni !== null) {
            $righe['Valido fino al'] = $this->oggi->addDays($scadeFraGiorni)->format('d/m/Y');
        }

        $this->api($this->admin, 'POST', 'documents', array_filter([
            'document_type_id' => $tipoDocumento,
            'titolo' => $titolo,
            'documentable_type' => $tipo,
            'documentable_id' => $id,
            'cantiere_id' => $cantiere,
            'data_scadenza' => $scadeFraGiorni !== null ? $this->giorno($scadeFraGiorni) : null,
        ], fn ($v) => $v !== null), ['file' => $this->materiale->pdf($nomeFile, $titolo, $righe)]);
    }

    /**
     * Un verbale scritto e inviato il giorno della riunione: l'invio passa
     * dalla rotta vera, poi la data d'invio si riporta a quel giorno, se no
     * risulterebbero tutti partiti «stanotte».
     */
    private function verbaleInviato(array $dati, int $cantiere): void
    {
        $id = $this->api($this->admin, 'POST', "cantieri/{$cantiere}/verbali", $dati)['id'];
        $this->api($this->admin, 'POST', "verbali/{$id}/invia", $dati);

        Verbale::whereKey($id)->update([
            'inviato_at' => CarbonImmutable::parse($dati['data_verbale'])->setTime(18, 30),
        ]);
    }

    private function nota(User $chi, int $cantiere, int $categoria, int $giorni, string $testo, array $allegati = []): void
    {
        $nota = $this->api($chi, 'POST', "cantieri/{$cantiere}/note", [
            'categoria_nota_id' => $categoria,
            'testo' => $testo,
            'data' => $this->giorno($giorni),
        ], $allegati === [] ? [] : ['allegati' => $allegati]);

        NotaCantiere::whereKey($nota['id'])->update(['created_at' => $this->oggi->addDays($giorni)->setTime(18, 5)]);
        $this->retrodata('nota', $nota['id'], $giorni);
    }

    /**
     * Le foto della demo non hanno EXIF, e senza la data di scatto vale il
     * momento del caricamento: tutte «stanotte». Si riportano al giorno della
     * cosa a cui sono attaccate, così la cronologia racconta le settimane.
     */
    private function retrodata(string $tipo, int $id, int $giorni): void
    {
        Allegato::where('allegabile_type', $tipo)->where('allegabile_id', $id)->update([
            'scattata_il' => $this->oggi->addDays($giorni)->setTime(11, 20),
            'created_at' => $this->oggi->addDays($giorni)->setTime(17, 10),
        ]);
    }

    /** Una cosa da fare del cantiere: la priorità no, vale solo per quelle dello studio. */
    /** Una cosa da fare in studio, scritta da Giulia, ed eventualmente spostata sulla lavagna. */
    private function cosaDiStudio(int $cantiere, string $testo, string $priorita, ?User $incaricato, int $giorni, ?string $colonna = null): void
    {
        $cosa = $this->api($this->admin, 'POST', "cantieri/{$cantiere}/cose-da-fare", array_filter([
            'testo' => $testo,
            'ambito' => CosaDaFare::STUDIO,
            'priorita' => $priorita,
            'assegnato_a' => $incaricato?->id,
        ], fn ($v) => $v !== null));

        if ($colonna !== null) {
            $this->api($incaricato ?? $this->admin, 'PUT', "kanban/{$cosa['id']}", ['colonna' => $colonna]);
        }

        CosaDaFare::whereKey($cosa['id'])->update(['created_at' => $this->oggi->addDays($giorni)->setTime(9, 15)]);
    }

    private function cosa(User $chi, int $cantiere, string $testo, ?User $incaricato, int $giorni, bool $fatta = false): void
    {
        $cosa = $this->api($chi, 'POST', "cantieri/{$cantiere}/cose-da-fare", array_filter([
            'testo' => $testo,
            'ambito' => CosaDaFare::CANTIERE,
            'assegnato_a' => $incaricato?->id,
        ], fn ($v) => $v !== null));

        if ($fatta) {
            $this->api($chi, 'PUT', "cantieri/{$cantiere}/cose-da-fare/{$cosa['id']}/fatto", ['fatto' => true]);
        }

        CosaDaFare::whereKey($cosa['id'])->update(['created_at' => $this->oggi->addDays($giorni)->setTime(9, 30)]);
    }

    private function tipoDocumento(string $nome, string $ambito): ?int
    {
        return DocumentType::withoutGlobalScopes()
            ->where('organization_id', $this->admin->organization_id)
            ->where('nome', $nome)->where('scope', $ambito)
            ->value('id');
    }

    private function categoria(string $nome): int
    {
        return (int) CategoriaNota::withoutGlobalScopes()
            ->where('organization_id', $this->admin->organization_id)
            ->where('nome', $nome)->value('id');
    }

    private function giorno(int $daOggi): string
    {
        return $this->oggi->addDays($daOggi)->toDateString();
    }

    // --- La chiamata alle API -----------------------------------------------

    /**
     * Una richiesta alle API come se arrivasse dal browser di `$chi`.
     *
     * Passa dal kernel HTTP con tutti i middleware, l'autenticazione compresa:
     * il token è vero, creato qui e cancellato alla fine. Una risposta d'errore
     * ferma il seeder con il messaggio dell'API, così nel log del ripristino si
     * legge che cosa non è andato.
     *
     * @param  array<string, UploadedFile|list<UploadedFile>>  $file
     */
    private function api(User $chi, string $metodo, string $percorso, array $dati = [], array $file = []): array
    {
        $this->token[$chi->id] ??= $chi->createToken('demo-seeder')->plainTextToken;

        $richiesta = Request::create('/api/'.$percorso, $metodo, $dati, [], $file, [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token[$chi->id],
            'REMOTE_ADDR' => '127.0.0.1',
        ]);

        // Le guardie si ricordano l'utente della richiesta precedente: senza
        // dimenticarle, una chiamata «come Marco» dopo una «come Giulia»
        // risulterebbe di Giulia.
        app('auth')->forgetGuards();

        $risposta = app(Kernel::class)->handle($richiesta);
        $corpo = json_decode((string) $risposta->getContent(), true);

        if ($risposta->getStatusCode() >= 300) {
            throw new RuntimeException("{$metodo} /api/{$percorso} ha risposto {$risposta->getStatusCode()}: ".mb_substr((string) $risposta->getContent(), 0, 600));
        }

        return is_array($corpo) ? $corpo : [];
    }
}

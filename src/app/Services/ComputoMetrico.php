<?php

namespace App\Services;

use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\Gantt;
use App\Models\Impresa;
use App\Models\ImpresaDaDefinire;
use App\Models\Lavorazione;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * Il computo metrico che entra e che esce, in CSV.
 *
 * ## Un solo formato, nelle due direzioni
 *
 * Il file che si esporta è **esattamente** quello che si può reimportare. Non è
 * un vezzo di simmetria: è l'unico modo perché la domanda «che formato devo
 * usare?» abbia una risposta pratica — esporta un computo qualsiasi, guarda le
 * colonne, riempilo. Sei colonne, nessuna obbligatoria tranne il nome:
 *
 * | Colonna | Significato |
 * |---|---|
 * | Lavorazione | il nome. È l'unica indispensabile |
 * | Descrizione | il testo lungo, finisce nelle note |
 * | Inizio / Fine | date. Senza fine la lavorazione dura un giorno |
 * | Costo | l'importo |
 * | Impresa o artigiano | chi la esegue, **per nome** |
 *
 * ## Perché è tollerante in lettura e rigido in scrittura
 *
 * Un computo arriva da Excel, da PriMus, dal foglio di un collega: le
 * intestazioni si chiamano in dieci modi diversi, il separatore può essere `;`
 * o `,`, l'accento può essere latin-1 e l'importo può avere il simbolo
 * dell'euro davanti. Rifiutare un file per questo significherebbe farsi dire di
 * no da chi il computo ce l'ha già pronto. In scrittura invece si sceglie una
 * forma sola, quella che Excel in italiano apre senza fare domande.
 *
 * ## L'abbinamento dei nomi non lo indovina il sistema
 *
 * «Rossi srl» nel file e «Rossi S.r.l.» in anagrafica sono con ogni
 * probabilità la stessa impresa, ma «probabilmente» non basta per legarci
 * sopra delle lavorazioni. Il servizio **propone** l'abbinamento più
 * somigliante e lascia decidere a chi importa: vedi `nomiDaAbbinare()`.
 */
class ComputoMetrico
{
    /** Le intestazioni riconosciute, per campo. Confrontate senza accenti né spazi. */
    private const SINONIMI = [
        'nome' => ['lavorazione', 'nome', 'nomelavorazione', 'voce', 'titolo', 'descrizionebreve'],
        'descrizione' => ['descrizione', 'descrizionelavorazione', 'note', 'dettaglio', 'lavorazioneestesa'],
        'inizio' => ['inizio', 'datainizio', 'dal', 'dataavvio', 'partenza'],
        'fine' => ['fine', 'datafine', 'al', 'datatermine', 'termine', 'scadenza'],
        'costo' => ['costo', 'importo', 'prezzo', 'totale', 'valore', 'importototale'],
        'assegnatario' => ['impresaoartigiano', 'impresaartigiano', 'impresa', 'artigiano', 'esecutore', 'assegnatario', 'ditta', 'fornitore'],
        'livello' => ['livello', 'liv', 'lv', 'annidamento', 'sottovoce', 'sottolavorazione'],
    ];

    /**
     * Le colonne dell'export, nell'ordine.
     *
     * `Livello` sta per prima perché è quella che dà la forma al file: 1 è una
     * lavorazione, 2 una sotto-lavorazione della prima riga di livello 1 che le
     * sta sopra. Con la colonna davanti il rientro si vede aprendo il file, e
     * chi lo compila capisce cosa deve scriverci senza istruzioni.
     */
    private const INTESTAZIONI = [
        'Livello', 'Lavorazione', 'Descrizione', 'Inizio', 'Fine', 'Costo', 'Impresa o artigiano',
    ];

    /** Il separatore con cui *si esportava* l'annidamento prima della colonna. */
    private const VECCHIO_SEPARATORE = '›';

    // --- Lettura -----------------------------------------------------------

    /**
     * Legge il file e restituisce quello che ha capito, senza scrivere niente.
     *
     * @return array{righe: array<int, array<string, mixed>>, problemi: array<int, string>, colonne: array<string, string>}
     */
    public function leggi(UploadedFile $file): array
    {
        $testo = $this->testoUtf8(file_get_contents($file->getRealPath()) ?: '');
        $separatore = $this->separatore($testo);

        $flusso = fopen('php://temp', 'r+');
        fwrite($flusso, $testo);
        rewind($flusso);

        $intestazioni = fgetcsv($flusso, 0, $separatore);
        $colonne = $this->riconosciColonne($intestazioni ?: []);

        if (! isset($colonne['nome'])) {
            fclose($flusso);

            return [
                'righe' => [],
                'colonne' => [],
                'problemi' => [
                    'Non trovo la colonna con il nome della lavorazione. La prima riga del file '
                    .'deve contenere le intestazioni: '.implode(', ', self::INTESTAZIONI).'.',
                ],
            ];
        }

        $righe = [];
        $problemi = [];
        $numero = 1;

        while (($valori = fgetcsv($flusso, 0, $separatore)) !== false) {
            $numero++;

            // Le righe vuote non sono un errore: i fogli di calcolo ne
            // lasciano in fondo a decine.
            if ($valori === [null] || count(array_filter($valori, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }

            $riga = $this->riga($valori, $colonne, $numero, $problemi);

            if ($riga !== null) {
                $righe[] = $riga;
            }
        }

        fclose($flusso);

        return ['righe' => $righe, 'colonne' => $colonne, 'problemi' => $problemi];
    }

    /**
     * I nomi di impresa/artigiano trovati nel file, con l'anagrafica che
     * somiglia di più.
     *
     * Il suggerimento è **solo un suggerimento**: chi importa lo conferma o lo
     * cambia. Legare lavorazioni all'impresa sbagliata perché due nomi si
     * somigliano è un danno che si scopre tardi.
     *
     * @param  array<int, array<string, mixed>>  $righe
     * @return array<int, array<string, mixed>>
     */
    public function nomiDaAbbinare(array $righe, Cantiere $cantiere): array
    {
        $conteggi = [];

        foreach ($righe as $riga) {
            $nome = $riga['assegnatario'];

            if ($nome === null || $nome === '') {
                continue;
            }

            $conteggi[$nome] = ($conteggi[$nome] ?? 0) + 1;
        }

        if ($conteggi === []) {
            return [];
        }

        $imprese = Impresa::query()->orderBy('ragione_sociale')->get(['id', 'ragione_sociale']);
        $artigiani = Artigiano::query()->orderBy('cognome')->get(['id', 'nome', 'cognome']);

        // Le imprese da definire che il cantiere ha già, per nome: un
        // programma reimportato le ritrova con il loro colore invece di
        // proporre di crearle di nuovo. Il confronto è quello del salvataggio,
        // spazi pareggiati e maiuscole ignorate.
        $daDefinire = $cantiere->impreseDaDefinire()->pluck('nome')
            ->mapWithKeys(fn ($n) => [mb_strtolower($n) => true])->all();

        $risultato = [];

        foreach ($conteggi as $nome => $quante) {
            $giaDaDefinire = isset($daDefinire[mb_strtolower(ImpresaDaDefinire::normalizza($nome))]);
            $suggerimento = $this->piuSomigliante($nome, $imprese, $artigiani);

            $risultato[] = [
                'nome' => $nome,
                'righe' => $quante,
                // Un'impresa vera che somiglia vince sul segnaposto: se è già
                // in rubrica, il nome provvisorio non serve più.
                'suggerimento' => $suggerimento ?? ($giaDaDefinire ? ['tipo' => 'da-definire'] : null),
                'da_definire_esistente' => $giaDaDefinire,
            ];
        }

        return $risultato;
    }

    /**
     * Le anagrafiche fra cui scegliere, già pronte per un menu a tendina.
     *
     * Prima quelle **già associate al cantiere**: sono quasi sempre la risposta
     * giusta, e vederle in cima evita di scorrere l'anagrafica intera.
     *
     * @return array<string, mixed>
     */
    public function anagraficheDisponibili(Cantiere $cantiere): array
    {
        $suQuestoCantiere = [
            'imprese' => $cantiere->imprese()->orderBy('ragione_sociale')->get(['imprese.id', 'ragione_sociale'])
                ->map(fn ($i) => ['id' => $i->id, 'nome' => $i->ragione_sociale])->all(),
            'artigiani' => $cantiere->artigiani()->orderBy('cognome')->get(['artigiani.id', 'nome', 'cognome'])
                ->map(fn ($a) => ['id' => $a->id, 'nome' => $a->nominativo])->all(),
        ];

        return [
            'cantiere' => $suQuestoCantiere,
            'organizzazione' => [
                'imprese' => Impresa::query()->orderBy('ragione_sociale')->get(['id', 'ragione_sociale'])
                    ->map(fn ($i) => ['id' => $i->id, 'nome' => $i->ragione_sociale])->all(),
                'artigiani' => Artigiano::query()->orderBy('cognome')->get(['id', 'nome', 'cognome'])
                    ->map(fn ($a) => ['id' => $a->id, 'nome' => $a->nominativo])->all(),
            ],
        ];
    }

    // --- Scrittura ---------------------------------------------------------

    /**
     * Il computo di un diagramma, nello stesso formato che si può reimportare.
     *
     * Le sotto-lavorazioni escono con il **loro** nome e un 2 nella colonna
     * `Livello`: appartengono alla prima riga di livello 1 che sta sopra, come
     * in un indice.
     *
     * Prima uscivano come «Intonaci › Rasatura», e non tornavano indietro:
     * reimportando quel file la voce diventava una lavorazione di primo livello
     * chiamata «Intonaci › Rasatura». Oltre a essere un giro che non si
     * chiudeva, obbligava a riscrivere il nome del padre su ogni figlio e a
     * digitare un carattere che sulla tastiera non c'è.
     */
    public function esporta(Gantt $gantt): string
    {
        $lavorazioni = $gantt->lavorazioni()->with('assegnatario')->get();
        $perId = $lavorazioni->keyBy('id');

        // **L'ordine è il formato.** Con il livello in colonna, una figlia
        // appartiene alla prima riga di livello 1 che le sta sopra: se le righe
        // uscissero nel puro ordine del diagramma una figlia potrebbe finire
        // sotto la madre sbagliata. Si riordina quindi in modo esplicito —
        // ogni madre seguita dalle sue figlie — che è poi l'ordine in cui il
        // piano si legge a schermo.
        $ordinate = collect();

        foreach ($lavorazioni->whereNull('parent_id') as $madre) {
            $ordinate->push($madre);

            foreach ($lavorazioni->where('parent_id', $madre->id) as $figlia) {
                $ordinate->push($figlia);
            }
        }

        // Una figlia la cui madre non è in questo diagramma non esiste, ma se
        // esistesse sparirebbe in silenzio: meglio in fondo che persa.
        foreach ($lavorazioni as $l) {
            if (! $ordinate->contains('id', $l->id)) {
                $ordinate->push($l);
            }
        }

        $lavorazioni = $ordinate;

        $flusso = fopen('php://temp', 'r+');
        fputcsv($flusso, self::INTESTAZIONI, ';');

        foreach ($lavorazioni as $l) {
            $padre = $l->parent_id ? $perId->get($l->parent_id) : null;
            $assegnatario = $l->assegnatario;

            fputcsv($flusso, [
                $padre ? 2 : 1,
                $l->nome,
                $l->note,
                $l->data_inizio?->format('d/m/Y'),
                $l->isMilestone() ? null : $l->data_fine?->format('d/m/Y'),
                $l->importo === null ? '' : number_format((float) $l->importo, 2, ',', ''),
                $assegnatario?->etichetta(),
            ], ';');
        }

        rewind($flusso);
        $contenuto = stream_get_contents($flusso);
        fclose($flusso);

        // BOM: senza, Excel legge il file come latin-1 e gli accenti diventano
        // geroglifici.
        return "\u{FEFF}".$contenuto;
    }

    public function nomeFile(Gantt $gantt): string
    {
        $base = preg_replace('/[^A-Za-z0-9]+/', '-', $gantt->nome) ?: 'computo';

        return 'computo-'.trim(strtolower($base), '-').'-'.now()->format('Y-m-d').'.csv';
    }

    // --- Importazione ------------------------------------------------------

    /**
     * Crea le lavorazioni. Da chiamare dentro una transazione.
     *
     * `$abbinamenti` associa ogni nome trovato nel file a una scelta:
     * `impresa:12`, `artigiano:3`, `nuova-impresa`, `nuovo-artigiano`,
     * `da-definire` oppure `ignora`. Le anagrafiche scelte o create vengono **associate al
     * cantiere** se non lo sono già: una lavorazione assegnata a chi non
     * risulta lavorarci sarebbe rifiutata altrove nell'applicazione, e avere
     * due regole diverse sullo stesso fatto è il modo migliore per non
     * accorgersi di un errore.
     *
     * `da-definire` non tocca la rubrica: il nome del file diventa un'impresa
     * **da definire** del cantiere (vedi `ImpresaDaDefinire`), la stessa se
     * ce n'è già una con quel nome. Chi la sceglie sta dicendo che il
     * programma si scrive anche con le imprese non ancora trovate, quindi
     * l'opzione del diagramma si accende: spenta, il dialogo della lavorazione
     * non le proporrebbe e chi la riapre non saprebbe da dove vengono.
     *
     * @param  array<int, array<string, mixed>>  $righe
     * @param  array<string, string>  $abbinamenti
     * @return array{creata: int, assegnate: int, anagrafiche: int, imprese_da_definire: bool}
     */
    public function importa(Gantt $gantt, array $righe, array $abbinamenti): array
    {
        $cantiere = $gantt->cantiere;
        $risolti = $this->risolviAbbinamenti($cantiere, $righe, $abbinamenti);

        if (! $gantt->imprese_da_definire && in_array('da_definire', array_column($risolti, 'tipo'), true)) {
            $gantt->update(['imprese_da_definire' => true]);
        }

        $ordine = (int) $gantt->lavorazioni()->max('ordine');
        $creata = 0;
        $assegnate = 0;

        // L'ultima voce di primo livello vista: è la madre delle righe di
        // livello 2 che la seguono, come in un indice. Una riga di livello 2
        // che non ne abbia una sopra diventa di primo livello — è un file
        // scritto male, e perderla in silenzio sarebbe peggio.
        $madre = null;

        foreach ($righe as $riga) {
            $scelta = $riga['assegnatario'] === null ? null : ($risolti[$riga['assegnatario']] ?? null);

            $figlia = ($riga['livello'] ?? 1) >= 2 && $madre !== null;

            $lavorazione = new Lavorazione([
                'gantt_id' => $gantt->id,
                'parent_id' => $figlia ? $madre->id : null,
                'nome' => $riga['nome'],
                'note' => $riga['descrizione'],
                'data_inizio' => $riga['inizio'],
                // Senza fine la lavorazione dura un giorno: è la stessa regola
                // del dialogo, e due regole diverse sullo stesso fatto sarebbero
                // una sorpresa.
                'data_fine' => $riga['fine'] ?? $riga['inizio'],
                // Sul cantiere dove la gestione economica è spenta le cifre
                // del computo non entrano: si importano le lavorazioni, che
                // sono il resto del foglio e servono lo stesso.
                'importo' => $gantt->cantiere?->usaGestioneEconomica() === false ? null : $riga['costo'],
                'confermata' => true,
                'ordine' => ++$ordine,
                'assegnatario_type' => $scelta['tipo'] ?? null,
                'assegnatario_id' => $scelta['id'] ?? null,
            ]);

            $lavorazione->save();

            if (! $figlia) {
                $madre = $lavorazione;
            }

            $creata++;
            $assegnate += $scelta === null ? 0 : 1;
        }

        return [
            'creata' => $creata,
            'assegnate' => $assegnate,
            'anagrafiche' => count(array_unique(array_map(
                fn ($s) => "{$s['tipo']}:{$s['id']}",
                $risolti
            ))),
            'imprese_da_definire' => (bool) $gantt->imprese_da_definire,
        ];
    }

    /**
     * Da «nome nel file» a «impresa o artigiano vero», creando e associando
     * quello che serve.
     *
     * @param  array<int, array<string, mixed>>  $righe
     * @param  array<string, string>  $abbinamenti
     * @return array<string, array{tipo: string, id: int}>
     */
    private function risolviAbbinamenti(Cantiere $cantiere, array $righe, array $abbinamenti): array
    {
        $risolti = [];

        foreach (array_unique(array_filter(array_column($righe, 'assegnatario'))) as $nome) {
            $scelta = trim((string) ($abbinamenti[$nome] ?? 'ignora'));

            if ($scelta === '' || $scelta === 'ignora') {
                continue;
            }

            if ($scelta === 'da-definire') {
                // Niente rubrica e niente associazione: il segnaposto sta già
                // sul cantiere, ed è proprio quello che lo distingue.
                $risolti[$nome] = ['tipo' => 'da_definire', 'id' => ImpresaDaDefinire::perNome($cantiere, $nome)->id];

                continue;
            }

            if ($scelta === 'nuova-impresa') {
                $entita = Impresa::create(['ragione_sociale' => $nome]);
                $this->intestaA($entita, Impresa::CAPABILITIES);
                $tipo = 'impresa';
            } elseif ($scelta === 'nuovo-artigiano') {
                // Un nome solo non si divide a indovinare: finisce nel cognome,
                // che è la chiave con cui l'elenco è ordinato.
                $entita = Artigiano::create(['cognome' => $nome, 'nome' => '']);
                $this->intestaA($entita, Artigiano::CAPABILITIES);
                $tipo = 'artigiano';
            } else {
                [$tipo, $id] = array_pad(explode(':', $scelta, 2), 2, null);
                $entita = $tipo === 'impresa' ? Impresa::find($id) : Artigiano::find($id);

                if ($entita === null) {
                    continue;
                }
            }

            // Associata al cantiere se non lo è già: altrove l'applicazione
            // rifiuta un assegnatario che non ci lavora, e l'importazione non
            // può essere l'eccezione che crea dati che il resto considera
            // sbagliati.
            $relazione = $tipo === 'impresa' ? $cantiere->imprese() : $cantiere->artigiani();

            if (! $relazione->whereKey($entita->id)->exists()) {
                $relazione->attach($entita->id);
            }

            $risolti[$nome] = ['tipo' => $tipo, 'id' => $entita->id];
        }

        return $risolti;
    }

    /**
     * Intesta a chi sta importando l'anagrafica appena creata.
     *
     * Senza, l'impresa nascerebbe di nessuno: le anagrafiche sono condivise per
     * utente, e chi la crea da un'altra strada — il modulo di ImpresaController
     * — se la intesta sempre. L'importazione non può essere l'eccezione che
     * genera dati orfani.
     *
     * @param  array<int, string>  $capacita
     */
    private function intestaA($entita, array $capacita): void
    {
        $utente = auth()->user();

        if ($utente === null) {
            return;
        }

        $entita->utenti()->attach($utente->id, [
            'role' => 'owner',
            'capabilities' => $capacita,
        ]);
    }

    // --- Lettura: dettagli -------------------------------------------------

    /**
     * @param  array<int, string|null>  $valori
     * @param  array<string, string>  $colonne  campo => indice di colonna
     * @param  array<int, string>  $problemi
     * @return array<string, mixed>|null
     */
    /**
     * Il nome vero della voce e a che livello sta.
     *
     * Il livello lo dice la colonna `Livello`: 1 lavorazione, 2
     * sotto-lavorazione. Vuoto vale 1, che è il caso di chiunque arrivi con un
     * computo piatto fatto altrove.
     *
     * **Si riconosce anche il vecchio formato.** Fino a ieri le
     * sotto-lavorazioni uscivano come «Intonaci › Rasatura», e reimportando quel
     * file tornavano indietro come voci di primo livello con un nome assurdo:
     * era un giro che si apriva e non si chiudeva. I file esportati allora
     * esistono, quindi il separatore si legge ancora — se c'è, quello che sta
     * dopo l'ultimo è il nome e la voce è di secondo livello. Tollerante in
     * lettura, rigido in scrittura: vedi D35.
     *
     * @return array{0: string, 1: int}
     */
    private function nomeELivello(string $nome, ?string $livello): array
    {
        // Il separatore vecchio, o il maggiore che qualcuno scrive al suo posto.
        foreach ([self::VECCHIO_SEPARATORE, '>'] as $separatore) {
            $pezzi = explode($separatore, $nome);

            if (count($pezzi) > 1) {
                return [trim((string) array_pop($pezzi)), 2];
            }
        }

        if ($livello === null || trim($livello) === '') {
            return [$nome, 1];
        }

        // Qualunque cosa dica «più in basso di uno» vale 2: i numeri veri, ma
        // anche la crocetta di chi ha capito la colonna e non la sintassi.
        $numero = (int) filter_var($livello, FILTER_SANITIZE_NUMBER_INT);

        if ($numero >= 2) {
            return [$nome, 2];
        }

        if ($numero === 0 && preg_match('/^(x|si|sì|s|v)$/iu', trim($livello)) === 1) {
            return [$nome, 2];
        }

        return [$nome, 1];
    }

    private function riga(array $valori, array $colonne, int $numero, array &$problemi): ?array
    {
        $grezzo = [];

        foreach (array_keys(self::SINONIMI) as $campo) {
            $valore = isset($colonne[$campo]) ? trim((string) ($valori[$colonne[$campo]] ?? '')) : '';
            $grezzo[$campo] = $valore === '' ? null : $valore;
        }

        if ($grezzo['nome'] === null) {
            $problemi[] = "Riga {$numero}: manca il nome della lavorazione, la salto.";

            return null;
        }

        [$nome, $livello] = $this->nomeELivello($grezzo['nome'], $grezzo['livello']);

        $inizio = $this->data($grezzo['inizio']);
        $fine = $this->data($grezzo['fine']);

        if ($grezzo['inizio'] !== null && $inizio === null) {
            $problemi[] = "Riga {$numero}: non capisco la data di inizio «{$grezzo['inizio']}», la lascio vuota.";
        }

        if ($grezzo['fine'] !== null && $fine === null) {
            $problemi[] = "Riga {$numero}: non capisco la data di fine «{$grezzo['fine']}», la lascio vuota.";
        }

        // Una fine senza inizio non colloca niente: stessa regola del dialogo.
        if ($inizio === null && $fine !== null) {
            $problemi[] = "Riga {$numero}: c'è la fine ma non l'inizio, la lavorazione resta da collocare.";
            $fine = null;
        }

        if ($inizio !== null && $fine !== null && $fine < $inizio) {
            $problemi[] = "Riga {$numero}: la fine viene prima dell'inizio, tengo solo l'inizio.";
            $fine = null;
        }

        return [
            'riga' => $numero,
            'nome' => mb_substr($nome, 0, 255),
            'livello' => $livello,
            'descrizione' => $grezzo['descrizione'],
            'inizio' => $inizio,
            'fine' => $fine,
            'costo' => $this->importo($grezzo['costo']),
            'assegnatario' => $grezzo['assegnatario'],
        ];
    }

    /**
     * Le date come le scrive chi compila: 12/03/2026, 12-3-26, 2026-03-12.
     */
    private function data(?string $valore): ?string
    {
        if ($valore === null) {
            return null;
        }

        $valore = trim($valore);

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $valore, $p)) {
            [$anno, $mese, $giorno] = [(int) $p[1], (int) $p[2], (int) $p[3]];
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})$#', $valore, $p)) {
            [$giorno, $mese, $anno] = [(int) $p[1], (int) $p[2], (int) $p[3]];

            // "26" è il 2026: un computo con date del 1926 non esiste.
            if ($anno < 100) {
                $anno += 2000;
            }
        } else {
            return null;
        }

        return checkdate($mese, $giorno, $anno)
            ? sprintf('%04d-%02d-%02d', $anno, $mese, $giorno)
            : null;
    }

    /**
     * Gli importi come li scrive Excel in italiano — «1.234,56 €» — e come li
     * scrive tutto il resto del mondo: «1234.56».
     */
    private function importo(?string $valore): ?float
    {
        if ($valore === null) {
            return null;
        }

        $pulito = preg_replace('/[^0-9,.\-]/', '', $valore) ?? '';

        if ($pulito === '' || $pulito === '-') {
            return null;
        }

        $virgole = substr_count($pulito, ',');
        $punti = substr_count($pulito, '.');

        if ($virgole > 0 && $punti > 0) {
            // Ci sono entrambi: il decimale è quello più a destra.
            // «1.234,56» → virgola; «1,234.56» → punto.
            if (strrpos($pulito, ',') > strrpos($pulito, '.')) {
                $pulito = str_replace(',', '.', str_replace('.', '', $pulito));
            } else {
                $pulito = str_replace(',', '', $pulito);
            }
        } elseif ($virgole > 0 || $punti > 0) {
            $separatore = $virgole > 0 ? ',' : '.';
            $quanti = max($virgole, $punti);
            $decimali = strlen($pulito) - strrpos($pulito, $separatore) - 1;

            // Uno solo con **tre** cifre dopo è quasi sempre un separatore di
            // migliaia: «1.234» in un computo vale milleduecentotrentaquattro,
            // non uno e ventitré. Chi intende 1,5 scrive «1,5», non «1,500».
            $pulito = ($quanti > 1 || $decimali === 3)
                ? str_replace($separatore, '', $pulito)
                : str_replace($separatore, '.', $pulito);
        }

        return is_numeric($pulito) ? round((float) $pulito, 2) : null;
    }

    /** @param  array<int, string|null>  $intestazioni */
    private function riconosciColonne(array $intestazioni): array
    {
        $colonne = [];

        foreach ($intestazioni as $indice => $testo) {
            $normale = $this->normalizza((string) $testo);

            foreach (self::SINONIMI as $campo => $sinonimi) {
                // La prima colonna che corrisponde vince: un file con due
                // colonne «note» non deve far cambiare idea a metà.
                if (! isset($colonne[$campo]) && in_array($normale, $sinonimi, true)) {
                    $colonne[$campo] = $indice;
                    break;
                }
            }
        }

        return $colonne;
    }

    /** Minuscolo, senza accenti e senza tutto ciò che non è una lettera. */
    private function normalizza(string $testo): string
    {
        $testo = mb_strtolower(trim($testo));
        $testo = strtr($testo, [
            'à' => 'a', 'á' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'í' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ù' => 'u', 'ú' => 'u',
        ]);

        return preg_replace('/[^a-z0-9]/', '', $testo) ?? '';
    }

    /**
     * Il separatore, contato sulla prima riga: `;` in Italia, `,` altrove,
     * tabulazione se il file viene da un incolla.
     */
    private function separatore(string $testo): string
    {
        $prima = strtok($testo, "\r\n") ?: '';
        $conteggi = [
            ';' => substr_count($prima, ';'),
            ',' => substr_count($prima, ','),
            "\t" => substr_count($prima, "\t"),
        ];

        arsort($conteggi);
        $vincitore = array_key_first($conteggi);

        return $conteggi[$vincitore] > 0 ? $vincitore : ';';
    }

    /** Toglie il BOM e converte da latin-1 se il file non è UTF-8. */
    private function testoUtf8(string $contenuto): string
    {
        if (str_starts_with($contenuto, "\xEF\xBB\xBF")) {
            $contenuto = substr($contenuto, 3);
        }

        return mb_check_encoding($contenuto, 'UTF-8')
            ? $contenuto
            : mb_convert_encoding($contenuto, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * L'anagrafica il cui nome somiglia di più, se somiglia abbastanza.
     *
     * `similar_text` basta e avanza: i casi veri sono «Rossi srl» contro
     * «Rossi S.r.l.», non anagrammi. Sotto il 70% non si propone niente —
     * un suggerimento sbagliato che l'utente conferma di fretta è peggio di
     * nessun suggerimento.
     *
     * @return array{tipo: string, id: int}|null
     */
    private function piuSomigliante(string $nome, Collection $imprese, Collection $artigiani): ?array
    {
        $cercato = $this->normalizza($nome);
        $migliore = null;
        $punteggio = 70.0;

        foreach ($imprese as $impresa) {
            similar_text($cercato, $this->normalizza($impresa->ragione_sociale), $percentuale);

            if ($percentuale > $punteggio) {
                $punteggio = $percentuale;
                $migliore = ['tipo' => 'impresa', 'id' => $impresa->id];
            }
        }

        foreach ($artigiani as $artigiano) {
            similar_text($cercato, $this->normalizza($artigiano->nominativo), $percentuale);

            if ($percentuale > $punteggio) {
                $punteggio = $percentuale;
                $migliore = ['tipo' => 'artigiano', 'id' => $artigiano->id];
            }
        }

        return $migliore;
    }
}

<?php

namespace App\Services;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\Disegno;
use App\Models\Document;
use App\Models\FotoVerbale;
use App\Models\Gantt;
use App\Models\Lavorazione;
use App\Models\PuntoFoto;
use App\Models\Riferimento;
use App\Models\RevisionePiano;
use App\Models\User;
use App\Models\Verbale;
use App\Models\VerificaCantiere;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Tutto un cantiere dentro un archivio ZIP.
 *
 * Serve a due cose diverse che chiedono la stessa cosa: consegnare il fascicolo
 * al committente o al collega, e portarsi via i propri dati senza dipendere da
 * questo software. La seconda è la ragione per cui l'archivio non contiene
 * JSON o dump del database: dentro c'è **roba che si apre**.
 *
 * ```
 * <cantiere>/
 *   cantiere.html            la scheda: dati, imprese, pratiche, lavorazioni, note, da fare
 *   documenti/…              i file caricati, nelle cartelle di chi li porta
 *   verbali/…                un PDF per verbale
 *   note/<categoria>/…       foto e file attaccati alle note
 *   da-fare/…                le foto delle cose da fare e dei loro commenti
 *   pianificazione/…         un CSV per diagramma, più l'.ics dove ha senso
 *   disegni/…                le tavole come sono state caricate
 *   disegni/miniature/…      le loro miniature, che la scheda mostra
 *   disegni/versioni/…       le versioni precedenti delle tavole, «nome - vN»
 *   fotografie/<tavola>/…    le foto dei punti sulle tavole, un punto per cartella
 * ```
 *
 * Accanto a ogni foto su cui qualcuno ha scritto appunti o quote c'è
 * «<foto> - appunti.svg», che la mostra con sopra quello che è stato scritto.
 
 *
 * ## Perché HTML e non PDF per la scheda
 *
 * Il PDF impagina bene e si legge male su un telefono; l'HTML si apre con un
 * doppio clic su qualunque sistema, si stampa in PDF quando serve davvero, e
 * fra dieci anni sarà ancora leggibile. Il foglio di stile è dentro il file e
 * non ci sono immagini remote: un archivio che per mostrarsi ha bisogno della
 * rete non è un archivio.
 *
 * ## Perché CSV per le lavorazioni
 *
 * Il diagramma è già nella scheda in forma di tabella. Il CSV serve a chi deve
 * **rifarci i conti** — importi, durate, avanzamenti — e si apre in Excel, che
 * è dove quei conti si fanno. Separatore `;` e BOM UTF-8 perché è quello che
 * Excel in italiano si aspetta: senza, gli accenti diventano geroglifici e le
 * colonne finiscono tutte nella prima.
 */
class EsportazioneCantiere
{
    /** @var array<string, string> percorso nello zip => descrizione, per l'indice */
    private array $allegati = [];

    /** @var array<string, int> quante volte un nome è già stato usato */
    private array $nomiUsati = [];

    /**
     * Costruisce l'archivio e restituisce il percorso assoluto del file
     * temporaneo. **Chi lo riceve deve cancellarlo** — il controller lo fa con
     * `deleteFileAfterSend()`.
     */
    public function crea(Cantiere $cantiere, User $utente): string
    {
        $this->allegati = [];
        $this->nomiUsati = [];

        $cantiere->load([
            // Le tre figure: la scheda dell'archivio le scrive in testa, e
            // senza il caricamento anticipato sarebbero tre query a sorpresa
            // dentro il template.
            'direttoreLavori.indirizziEmail',
            'csp.indirizziEmail',
            'cse.indirizziEmail',
            // I contatti vanno nel fascicolo: chi lo riceve anni dopo deve
            // sapere a chi scrivere e chi chiamare per ognuno.
            'imprese' => fn ($q) => $q->orderBy('ragione_sociale')->with(['indirizziEmail', 'referenti']),
            'artigiani' => fn ($q) => $q->orderBy('cognome')->with(['indirizziEmail', 'referenti']),
            'tecnici' => fn ($q) => $q->orderBy('cognome')->with(['indirizziEmail', 'referenti']),
            'note.autore',
            'note.categoria',
            'note.allegati',
            'note.aggiornamenti.autore',
            'coseDaFare.autore',
            'coseDaFare.esecutore',
            'coseDaFare.incaricato',
            'coseDaFare.etichette',
            'coseDaFare.allegati',
            'coseDaFare.commenti.allegati',
            'praticheEdilizie',
            // La rubrica del cantiere va nel fascicolo come il resto: a chi lo
            // riapre fra due anni il numero del custode serve esattamente
            // quanto il nome dell'impresa.
            'contattiUtili.anagrafica.indirizziEmail',
            'contattiUtili.anagrafica.referenti',
            'preventivi.fornitore',
        ]);

        // I moduli di **chi esporta**, non quelli accesi sul cantiere: un
        // cantiere può avere la sicurezza spenta e i documenti già caricati, e
        // in un archivio è giusto che ci siano. Quello che non deve succedere
        // è che l'esportazione diventi la porta di servizio per leggere i dati
        // di un modulo che l'utente non ha.
        $moduli = $utente->moduliAttivi();

        $percorso = $this->fileTemporaneo($cantiere);
        $zip = new ZipArchive();

        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Non riesco a creare l'archivio in {$percorso}.");
        }

        $radice = $this->nomeCartella($cantiere);

        // I file per primi: la scheda ha bisogno di sapere cosa c'è dentro
        // l'archivio per elencarlo, e lo sa solo dopo averli aggiunti.
        if (in_array('sicurezza', $moduli, true)) {
            $this->aggiungiDocumenti($zip, $radice, $cantiere);
        }

        // I verbali sono di tre specie (sopralluogo e provvedimenti del CSE della
        // sicurezza, verbali DL del modulo verbali): si
        // esporta quello che il cantiere usa davvero, non l'una per l'altra.
        $specie = array_values(array_filter(
            [Verbale::SICUREZZA, Verbale::CANTIERE, Verbale::PROVVEDIMENTO],
            fn (string $tipo) => in_array(Verbale::MODULO[$tipo], $moduli, true),
        ));

        if ($specie !== []) {
            $this->aggiungiVerbali($zip, $radice, $cantiere, $specie);
        }

        if (in_array('psc', $moduli, true)) {
            $this->aggiungiPiani($zip, $radice, $cantiere);
        }

        $this->aggiungiFotoDaFare($zip, $radice, $cantiere);
        $this->aggiungiAllegatiNote($zip, $radice, $cantiere);

        // La foto del cantiere in cima all'archivio, accanto alla scheda che la
        // mostra: è la prima cosa che fa riconoscere un fascicolo aperto anni dopo.
        if ($cantiere->foto_path) {
            $this->aggiungiFile($zip, $radice, 'foto-cantiere.jpg', $cantiere->foto_path, 'Foto del cantiere');
        }

        // Come per la pianificazione: il metodo restituisce quello che ha messo
        // dentro, così la scheda può elencarlo senza rifare il conto dei moduli.
        $disegni = in_array('disegni', $moduli, true)
            ? $this->aggiungiDisegni($zip, $radice, $cantiere)
            : collect();

        // I punti delle fotografie stanno sulle tavole: servono tutti e due i
        // moduli, come per vederli.
        $puntiFoto = in_array('fotografie', $moduli, true) && in_array('disegni', $moduli, true)
            ? $this->aggiungiFotografie($zip, $radice, $cantiere)
            : collect();

        // Le foto caricate dalla linguetta Foto: non stanno su una tavola, e
        // basta il modulo fotografie.
        $fotoCantiere = in_array('fotografie', $moduli, true)
            ? $this->aggiungiFotoDelCantiere($zip, $radice, $cantiere)
            : collect();

        $diagrammi = in_array('gantt', $moduli, true)
            ? $this->aggiungiPianificazione($zip, $radice, $cantiere)
            : [];

        $zip->addFromString("{$radice}/cantiere.html", View::make('esportazione.cantiere', [
            'cantiere' => $cantiere,
            // Lo studio o il proprietario: vedi `Cantiere::intestazione()`.
            'intestazione' => $cantiere->intestazione(),
            'diagrammi' => $diagrammi,
            // Divise per categoria, nell'ordine dello studio, come a schermo.
            'note' => $cantiere->note
                ->sortBy(fn ($n) => [$n->categoria?->ordine ?? PHP_INT_MAX, $n->categoria?->nome ?? ''])
                ->groupBy(fn ($n) => $n->categoria?->nome ?? 'Senza categoria'),
            'pratiche' => $cantiere->praticheEdilizie,
            // Le verifiche ricorrenti sono della sicurezza: senza il modulo
            // la scheda non le elenca, come i verbali di sopralluogo.
            'verifiche' => in_array('sicurezza', $moduli, true) ? $this->verificheRicorrenti($cantiere) : collect(),
            'contatti' => $cantiere->contattiUtili,
            // Vuoti dove la gestione economica è spenta: la scheda non deve
            // nemmeno poterli elencare.
            'preventivi' => $cantiere->usaGestioneEconomica() ? $cantiere->preventivi : collect(),
            // La scheda deve poter togliere le colonne dei soldi, non solo
            // svuotarle: caselle vuote si leggono come dati mancanti.
            'economia' => $cantiere->usaGestioneEconomica(),
            // Quanto valgono i lavori in tutto: forfait più lavorazioni fuori
            // dai forfait. È l'unico numero della scheda che attraversa i
            // diagrammi, e sta in cima perché è quello che si cerca per primo.
            'importi' => $this->riepilogoImporti($cantiere, in_array('gantt', $moduli, true)),
            'disegni' => $disegni,
            'puntiFoto' => $puntiFoto,
            // Come le foto sulle tavole: senza i due moduli non si elencano.
            'riferimenti' => in_array('fotografie', $moduli, true) && in_array('disegni', $moduli, true)
                ? Riferimento::where('cantiere_id', $cantiere->id)->with('tavole.disegno:id,nome')->orderBy('nome')->get()
                : collect(),
            'fotoCantiere' => $fotoCantiere,
            'coseDaFare' => $cantiere->coseDaFare,
            'allegati' => $this->allegati,
            'generato' => now(),
        ])->render());

        $zip->close();

        return $percorso;
    }

    /**
     * Le verifiche ricorrenti, ciascuna con gli esiti dati nei verbali di
     * sopralluogo inviati, dal più recente: le bozze non sono ancora un fatto.
     */
    private function verificheRicorrenti(Cantiere $cantiere): Collection
    {
        return $cantiere->verificheRicorrenti()->get()->each(function (VerificaCantiere $verifica) {
            $verifica->setRelation('esitiInviati', $verifica->esiti()
                ->whereNotNull('esito')
                ->whereHas('verbale', fn ($q) => $q->where('stato', 'inviato'))
                ->with('verbale:id,data_verbale')
                ->get()
                ->sortByDesc(fn ($e) => [$e->verbale?->data_verbale?->toDateString(), $e->verbale_id])
                ->values());
        });
    }

    /** Il nome con cui il browser salverà l'archivio. */
    public function nomeFile(Cantiere $cantiere): string
    {
        return $this->nomeCartella($cantiere).'-'.now()->format('Y-m-d').'.zip';
    }

    // --- Documenti ---------------------------------------------------------

    /**
     * I file caricati, ordinati per chi li porta.
     *
     * Si parte da `tuttiIDocumenti()` — tutto ciò che ha `cantiere_id` — e si
     * aggiungono i documenti di imprese e artigiani che quel campo non ce
     * l'hanno: sono documenti dell'anagrafica (una visura, un DURC) che valgono
     * su ogni cantiere, e in un fascicolo di cantiere ci vogliono.
     */
    private function aggiungiDocumenti(ZipArchive $zip, string $radice, Cantiere $cantiere): void
    {
        $documenti = $cantiere->tuttiIDocumenti()->with('documentable', 'documentType')->get();

        foreach ($cantiere->imprese as $impresa) {
            $documenti = $documenti->merge($impresa->documenti()->with('documentType')->get());
        }

        foreach ($cantiere->artigiani as $artigiano) {
            $documenti = $documenti->merge($artigiano->documenti()->with('documentType')->get());
        }

        foreach ($documenti->unique('id') as $documento) {
            $this->aggiungiFile(
                $zip,
                "{$radice}/documenti/".$this->cartellaDi($documento),
                $documento->nome_file ?: 'documento',
                $documento->file_path,
                $documento->titolo ?: ($documento->documentType?->nome ?? 'documento'),
            );
        }
    }

    /**
     * Le foto attaccate alle cose da fare.
     *
     * Fuori dai moduli come le voci a cui appartengono: «rimettere il parapetto»
     * con la foto del parapetto mancante riguarda il cantiere, non un modo di
     * seguirlo.
     */
    private function aggiungiFotoDaFare(ZipArchive $zip, string $radice, Cantiere $cantiere): void
    {
        foreach ($cantiere->coseDaFare as $cosa) {
            foreach ($cosa->allegati as $allegato) {
                $this->aggiungiFoto($zip, "{$radice}/da-fare", $allegato->nome, $allegato, mb_substr($cosa->testo, 0, 80));
            }
        }

        // Anche quelle dei commenti: su una cosa da fare seguita per settimane
        // la foto che conta è spesso l'ultima, non quella con cui è nata.
        foreach ($cantiere->coseDaFare as $cosa) {
            foreach ($cosa->commenti as $commento) {
                foreach ($commento->allegati as $allegato) {
                    $this->aggiungiFoto(
                        $zip,
                        "{$radice}/da-fare",
                        $allegato->nome,
                        $allegato,
                        mb_substr($cosa->testo, 0, 60).' — '.$commento->created_at->format('d/m/Y'),
                    );
                }
            }
        }
    }

    /**
     * Foto e file delle note, in una cartella per categoria: i rilievi di un
     * cantiere si consegnano insieme, e chi li cerca apre una cartella sola.
     */
    private function aggiungiAllegatiNote(ZipArchive $zip, string $radice, Cantiere $cantiere): void
    {
        foreach ($cantiere->note as $nota) {
            $cartella = $this->pulisci(mb_strtolower($nota->categoria?->nome ?? 'senza categoria'));

            foreach ($nota->allegati as $allegato) {
                $this->aggiungiFoto(
                    $zip,
                    "{$radice}/note/{$cartella}",
                    $allegato->nome,
                    $allegato,
                    'Nota del '.$nota->data?->format('d/m/Y').($nota->testo !== '' ? ' — '.mb_substr($nota->testo, 0, 60) : ''),
                );
            }
        }
    }

    // --- Disegni -----------------------------------------------------------

    /**
     * Le tavole come sono state caricate.
     *
     * Del DWG si porta via anche il DXF che il visualizzatore usa: è la stessa
     * tavola in un formato aperto, che si apre con LibreCAD o QCAD senza avere
     * AutoCAD. Se invece l'originale era già un DXF il derivato non si aggiunge,
     * perché sarebbe lo stesso file due volte.
     *
     * Gruppi di livelli e inquadrature restano fuori: sono il modo in cui *si
     * guarda* una tavola dentro questo programma, non qualcosa che si apra
     * altrove — e un archivio serve a non dipendere da questo programma.
     *
     * Gli appunti presi a mano sulla tavola entrano invece nella scheda, ma
     * come elenco: quale foglio, di chi, di quando. Il disegno con sopra i
     * tratti lo sa comporre solo il browser, che è l'unico posto in cui la
     * tavola viene disegnata; qui si può dire che quegli appunti esistono e chi
     * li ha scritti, ed è già la differenza fra un archivio e un archivio che
     * tace. L'immagine se la porta via chi guarda, dal visualizzatore.
     *
     * I tratti non si leggono nemmeno: la `select` li lascia fuori apposta,
     * perché una tavola annotata a lungo sono megabyte di JSON che nessuno
     * stamperebbe comunque nella scheda.
     */
    private function aggiungiDisegni(ZipArchive $zip, string $radice, Cantiere $cantiere): Collection
    {
        // Senza i temporanei: una tavola che qualcuno sta solo guardando non è
        // un disegno del cantiere, e non finisce nell'archivio.
        $disegni = $cantiere->disegni()
            ->conservati()
            ->with([
                'utente:id,name',
                'lucidi' => fn ($q) => $q
                    ->select('id', 'disegno_id', 'user_id', 'nome', 'created_at', 'updated_at')
                    ->with('utente:id,name'),
                'versioni.utente:id,name',
            ])
            ->get();

        $disco = Storage::disk('public');

        foreach ($disegni as $disegno) {
            $this->aggiungiFile(
                $zip,
                "{$radice}/disegni",
                $disegno->nome_file ?: "disegno-{$disegno->id}.{$disegno->formato}",
                $disegno->file_path,
                $disegno->nome,
            );

            // La miniatura entra nell'archivio perché la scheda la mostra
            // accanto al nome: chi sfoglia il fascicolo senza un CAD riconosce
            // la tavola prima di aprirla. Fuori dall'indice degli allegati —
            // è un'illustrazione della scheda, non un documento — e con l'id
            // nel nome, così due tavole omonime non se la scambiano.
            $disegno->miniatura_in_archivio = null;

            if ($disegno->miniatura_path && $disco->exists($disegno->miniatura_path)) {
                $disegno->miniatura_in_archivio = "disegni/miniature/tavola-{$disegno->id}.png";
                $zip->addFile($disco->path($disegno->miniatura_path), "{$radice}/{$disegno->miniatura_in_archivio}");
            }

            if ($disegno->formato === Disegno::FORMATO_DWG && $disegno->dxf_path) {
                $this->aggiungiFile(
                    $zip,
                    "{$radice}/disegni",
                    $this->pulisci($disegno->nome).'.dxf',
                    $disegno->dxf_path,
                    "{$disegno->nome} (in DXF, formato aperto)",
                );
            }

            // Le versioni precedenti, a parte: chi apre `disegni/` deve
            // trovare le tavole come sono adesso, e la storia di ognuna sta
            // una cartella più in là, con il numero nel nome.
            foreach ($disegno->versioni as $versione) {
                $this->aggiungiFile(
                    $zip,
                    "{$radice}/disegni/versioni",
                    "{$this->pulisci($disegno->nome)} - v{$versione->numero}.{$versione->formato}",
                    $versione->file_path,
                    "{$disegno->nome}, versione {$versione->numero}",
                );
            }
        }

        return $disegni;
    }

    /** In che cartella va un documento: quella di chi lo porta. */
    /**
     * Le foto attaccate ai punti delle tavole, una cartella per tavola e una
     * per punto, con accanto il ritaglio della tavola che mostra dov'è il
     * punto: una foto di un pilastro senza sapere quale pilastro non serve a
     * chi riapre il fascicolo.
     *
     * Le etichette finiscono nella descrizione dell'indice e nella scheda: sono
     * il modo in cui quelle foto si cercavano.
     */
    private function aggiungiFotografie(ZipArchive $zip, string $radice, Cantiere $cantiere): Collection
    {
        $punti = PuntoFoto::where('cantiere_id', $cantiere->id)
            ->whereHas('disegno', fn ($q) => $q->where('temporaneo', false))
            ->with(['disegno:id,nome', 'allegati', 'autore:id,name'])
            ->orderBy('disegno_id')
            ->orderBy('id')
            ->get();

        $disco = Storage::disk('public');

        foreach ($punti->groupBy('disegno_id') as $delDisegno) {
            foreach ($delDisegno->values() as $i => $punto) {
                $punto->numero = $i + 1;
                $cartella = "{$radice}/fotografie/".$this->pulisci($punto->disegno->nome)
                    .'/punto '.$punto->numero.($punto->titolo ? ' - '.$this->pulisci($punto->titolo) : '');

                $punto->anteprima_in_archivio = null;

                if ($punto->anteprima_path && $disco->exists($punto->anteprima_path)) {
                    $punto->anteprima_in_archivio = "fotografie/anteprime/punto-{$punto->id}.png";
                    $zip->addFile($disco->path($punto->anteprima_path), "{$radice}/{$punto->anteprima_in_archivio}");
                }

                foreach ($punto->allegati as $foto) {
                    $etichette = $foto->etichette ? ' ['.implode(', ', $foto->etichette).']' : '';

                    $this->aggiungiFoto(
                        $zip,
                        $cartella,
                        $foto->nome,
                        $foto,
                        "Tavola {$punto->disegno->nome}, punto {$punto->numero}".($punto->titolo ? " ({$punto->titolo})" : '')
                            .($foto->scattata_il ? ', scattata il '.$foto->scattata_il->format('d/m/Y H:i') : '')
                            .$etichette,
                    );
                }
            }
        }

        return $punti;
    }

    /**
     * Le foto caricate direttamente nella linguetta Foto, in una cartella sola
     * accanto a quelle delle tavole, con data di scatto ed etichette
     * nell'indice come per i punti.
     *
     * @return Collection<int, Allegato>
     */
    private function aggiungiFotoDelCantiere(ZipArchive $zip, string $radice, Cantiere $cantiere): Collection
    {
        $foto = $cantiere->allegati()->get()->filter(fn (Allegato $a) => $a->isImmagine())->values();

        foreach ($foto as $una) {
            $this->aggiungiFoto(
                $zip,
                "{$radice}/fotografie/senza tavola",
                $una->nome,
                $una,
                'Foto del cantiere'
                    .($una->scattata_il ? ', scattata il '.$una->scattata_il->format('d/m/Y H:i') : '')
                    .($una->etichette ? ' ['.implode(', ', $una->etichette).']' : ''),
            );
        }

        return $foto;
    }

    private function cartellaDi(Document $documento): string
    {
        $entita = $documento->documentable;

        return match ($documento->documentable_type) {
            'impresa' => 'imprese/'.$this->pulisci($entita?->ragione_sociale ?? 'impresa'),
            'artigiano' => 'artigiani/'.$this->pulisci($entita?->nominativo ?? 'artigiano'),
            default => 'cantiere',
        };
    }

    // --- Verbali -----------------------------------------------------------

    /**
     * Un PDF per verbale, con lo stesso modello che finisce nelle email: chi
     * riceve l'archivio e chi ha ricevuto la mail devono leggere la stessa
     * cosa.
     *
     * Le bozze si esportano lo stesso ma dicono di esserlo nel nome: un verbale
     * non inviato è un appunto, e in un fascicolo consegnato a terzi la
     * differenza conta.
     */
    private function aggiungiVerbali(ZipArchive $zip, string $radice, Cantiere $cantiere, array $specie): void
    {
        // Foto e punti dalle note servono al PDF: senza il `with()` sarebbero
        // due query per verbale, e senza del tutto il PDF uscirebbe monco.
        $verbali = $cantiere->verbali()
            ->whereIn('tipo', $specie)
            ->with(['impresePresenti', 'artigianiPresenti', 'creatore', 'foto', 'puntiNota', 'esitiVerifiche', 'precedente'])
            ->orderBy('data_verbale')
            ->get();

        foreach ($verbali as $verbale) {
            // La specie nel nome del file: in un fascicolo consegnato a terzi,
            // un verbale di riunione e uno di sopralluogo non si confondono.
            $nome = $verbale->prefissoFile().'-'.($verbale->data_verbale?->format('Y-m-d') ?? 'senza-data')
                .($verbale->isInviato() ? '' : '-bozza').'.pdf';

            try {
                $pdf = Pdf::loadView('pdf.verbale', ['verbale' => $verbale])->output();
            } catch (Throwable $e) {
                // Un verbale che non si impagina non deve far fallire tutto
                // l'archivio: se ne prende nota e si va avanti.
                Log::warning("[esportazione] PDF del verbale {$verbale->id} non riuscito: {$e->getMessage()}");

                continue;
            }

            $percorso = $this->percorsoLibero("{$radice}/verbali", $nome);
            $zip->addFromString($percorso, $pdf);
            $this->allegati[$percorso] = $verbale->titolo
                ?: mb_strtolower($verbale->nomeSpecie());
        }

        $this->aggiungiFotoVerbali($zip, $radice, $verbali);
    }

    /**
     * Il PSC e il fascicolo dell'opera: ogni revisione emessa, così com'era
     * quando è stata consegnata, più la bozza di adesso.
     *
     * La bozza c'è anche quando esistono revisioni, e lo dice nel nome: quello
     * che è cambiato dopo l'ultima emissione è proprio la cosa che chi riceve
     * l'archivio deve poter vedere, e non deve scambiarla per un documento
     * consegnato.
     */
    private function aggiungiPiani(ZipArchive $zip, string $radice, Cantiere $cantiere): void
    {
        $composizione = app(ComposizionePiano::class);
        $stampa = app(StampaPiano::class);

        // L'immagine dell'area com'è stata caricata: nel PDF c'è già, ma chi
        // riceve l'archivio deve poterla riusare. Una sola, perché è del
        // cantiere e PSC e fascicolo la condividono.
        if ($inquadramento = $cantiere->inquadramento['percorso'] ?? null) {
            $this->aggiungiFile(
                $zip,
                "{$radice}/psc-e-fascicolo",
                'inquadramento-area.'.pathinfo($inquadramento, PATHINFO_EXTENSION),
                $inquadramento,
                "Inquadramento dell'area".(($d = $cantiere->inquadramento['didascalia'] ?? null) ? " — {$d}" : ''),
            );
        }

        // Timbro e firma di CSP e CSE, per le stesse ragioni: sono dei
        // tecnici, ma il PSC del cantiere li stampa.
        if ($cantiere->pianiSicurezza()->where('tipo', 'psc')->exists()) {
            foreach (['csp' => 'CSP', 'cse' => 'CSE'] as $ruolo => $sigla) {
                if ($timbro = $cantiere->{$ruolo}?->timbro_path) {
                    $this->aggiungiFile($zip, "{$radice}/psc-e-fascicolo", "timbro-e-firma-{$ruolo}.png", $timbro, "Timbro e firma del {$sigla}, ".$cantiere->{$ruolo}->etichetta());
                }
            }
        }

        foreach ($cantiere->pianiSicurezza()->with('revisioni')->get() as $piano) {

            $documenti = $piano->revisioni->sortBy('numero')->map(fn (RevisionePiano $r) => [
                'nome' => "{$piano->sigla()}-rev{$r->numero}-{$r->data->format('Y-m-d')}.pdf",
                'descrizione' => "{$piano->nome()}, revisione {$r->numero}",
                'contenuto' => fn () => $r->contenuto,
            ])->values()->all();

            $documenti[] = [
                'nome' => "{$piano->sigla()}-bozza-".now()->format('Y-m-d').'.pdf',
                'descrizione' => "{$piano->nome()}, bozza non emessa",
                'contenuto' => fn () => $composizione->componi($piano),
            ];

            foreach ($documenti as $documento) {
                try {
                    $pdf = $stampa->pdfBinario(($documento['contenuto'])());
                } catch (Throwable $e) {
                    // Come per i verbali: un piano che non si impagina non deve
                    // far fallire tutto l'archivio.
                    Log::warning("[esportazione] PDF del piano {$piano->id} non riuscito: {$e->getMessage()}");

                    continue;
                }

                $percorso = $this->percorsoLibero("{$radice}/psc-e-fascicolo", $this->pulisci($documento['nome'], true));
                $zip->addFromString($percorso, $pdf);
                $this->allegati[$percorso] = $documento['descrizione'];
            }
        }
    }

    /**
     * Le foto allegate ai verbali, come sono state caricate.
     *
     * Nel PDF ci sono già, rimpicciolite per stare in una pagina e in una mail.
     * Qui vanno gli **originali**: l'archivio del cantiere è quello che si
     * consegna, e una foto di un difetto rimpicciolita è una foto in cui quel
     * difetto forse non si vede più.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, \App\Models\Verbale>  $verbali
     */
    private function aggiungiFotoVerbali(ZipArchive $zip, string $radice, $verbali): void
    {
        foreach ($verbali as $verbale) {
            foreach ($verbale->foto as $foto) {
                $giorno = $verbale->data_verbale?->format('Y-m-d') ?? 'senza-data';

                $this->aggiungiFoto(
                    $zip,
                    "{$radice}/verbali/foto",
                    // Il numero davanti al nome: nel PDF la foto è «Foto 2», e
                    // chi apre la cartella deve ritrovare quella.
                    "{$giorno}-foto-{$foto->ordine}-".($foto->nome ?: 'foto.jpg'),
                    $foto,
                    trim(($foto->didascalia ?: '').' — verbale del '.$giorno, ' —'),
                );
            }
        }
    }

    // --- Importi -----------------------------------------------------------

    /**
     * Quanto valgono i lavori, già scritto come si legge.
     *
     * I conti li fa il cantiere — è l'unico posto dove stanno insieme forfait e
     * lavorazioni, e riscriverli qui vorrebbe dire due regole per lo stesso
     * numero. Qui si formatta soltanto, perché la scheda è HTML e non deve
     * saper contare.
     *
     * Senza il modulo pianificazione restano i soli forfait: i preventivi sono
     * del cantiere e li vede chiunque, le lavorazioni no. Il totale lo dice,
     * invece di presentare come completa una cifra parziale.
     *
     * @return array<string, string|int|bool>
     */
    private function riepilogoImporti(Cantiere $cantiere, bool $conPianificazione): array
    {
        $importi = $cantiere->importiLavori();

        if (! $conPianificazione) {
            $importi['a_misura'] = 0.0;
            $importi['totale'] = $importi['forfait'];
            $importi['lavorazioni_a_forfait'] = 0;
            $importi['lavorazioni_senza_importo'] = 0;
        }

        return [
            'forfait' => $this->euro($importi['forfait']),
            'a_misura' => $this->euro($importi['a_misura']),
            'totale' => $this->euro($importi['totale']),
            'preventivi' => $importi['preventivi'],
            'lavorazioni_a_forfait' => $importi['lavorazioni_a_forfait'],
            'lavorazioni_senza_importo' => $importi['lavorazioni_senza_importo'],
            'con_pianificazione' => $conPianificazione,
            // Su un cantiere dove di soldi non si è ancora parlato la sezione
            // non compare: tre zeri in fila non sono un'informazione, e in un
            // fascicolo consegnato a terzi si leggono come lavori a costo zero.
            //
            // E non compare affatto dove la gestione economica è spenta: lì è
            // una scelta di chi tiene il cantiere, e un archivio che tira fuori
            // le cifre nascoste a schermo tradirebbe proprio quella scelta.
            'valorizzato' => $cantiere->usaGestioneEconomica()
                && ($importi['totale'] > 0 || $importi['preventivi'] > 0),
        ];
    }

    // --- Pianificazione ----------------------------------------------------

    /**
     * Un CSV per diagramma, l'.ics dove ha senso, e i dati che servono alla
     * scheda.
     *
     * @return array<int, array<string, mixed>>
     */
    private function aggiungiPianificazione(ZipArchive $zip, string $radice, Cantiere $cantiere): array
    {
        $diagrammi = [];

        foreach ($cantiere->gantt()->with('responsabile:id,name')->orderBy('nome')->get() as $gantt) {
            $lavorazioni = $gantt->lavorazioni()->with('assegnatario', 'preventivo')->get();
            $righe = $this->righeDi($gantt, $lavorazioni);

            $base = $this->pulisci($gantt->nome);
            $percorsoCsv = $this->percorsoLibero("{$radice}/pianificazione", "{$base}.csv");

            $zip->addFromString($percorsoCsv, $this->csv($righe));
            $this->allegati[$percorsoCsv] = "lavorazioni di «{$gantt->nome}», apribile in Excel";

            // Un cronoprogramma a giorni relativi non ha date vere: le sue
            // sono un'ancora convenzionale, e spedirle in un calendario
            // significherebbe consegnare date inventate.
            if ($gantt->scala === Gantt::SCALA_REALE) {
                $datate = $lavorazioni->filter(fn (Lavorazione $l) => $l->haDate());

                if ($datate->isNotEmpty()) {
                    $percorsoIcs = $this->percorsoLibero("{$radice}/pianificazione", "{$base}.ics");
                    $zip->addFromString($percorsoIcs, app(GeneratoreIcs::class)->perGantt($gantt, $datate));
                    $this->allegati[$percorsoIcs] = "calendario di «{$gantt->nome}», da importare in Outlook o Google Calendar";
                }
            }

            $diagrammi[] = [
                'gantt' => $gantt,
                'righe' => $righe,
                'totale' => $this->euro($this->somma($righe, 'importo_valore')),
                'maturato' => $this->euro($this->somma($righe, 'maturato_valore')),
                'senza_importo' => count(array_filter(
                    $righe,
                    fn ($r) => $r['importo_valore'] === null && $r['forfait'] === null
                )),
                // Le lavorazioni comprese in un forfait non mancano di un
                // importo: ce l'hanno altrove, e il loro valore è già contato
                // nel riepilogo del cantiere. Contarle qui fra le incomplete
                // farebbe sembrare un piano finito un piano a metà.
                'a_forfait' => count(array_filter($righe, fn ($r) => $r['forfait'] !== null)),
            ];
        }

        return $diagrammi;
    }

    /**
     * Le lavorazioni appiattite nell'ordine del diagramma, già formattate.
     *
     * @return array<int, array<string, mixed>>
     */
    private function righeDi(Gantt $gantt, $lavorazioni): array
    {
        $perPadre = $lavorazioni->groupBy('parent_id');
        $righe = [];

        foreach ($lavorazioni->whereNull('parent_id') as $lavorazione) {
            $righe[] = $this->riga($gantt, $lavorazione, 0);

            foreach ($perPadre->get($lavorazione->id, collect()) as $figlia) {
                $righe[] = $this->riga($gantt, $figlia, 1);
            }
        }

        return $righe;
    }

    /** @return array<string, mixed> */
    private function riga(Gantt $gantt, Lavorazione $l, int $livello): array
    {
        // Dove la gestione economica è spenta le cifre non escono nemmeno nel
        // CSV: restano nel database, ma l'archivio è quello che si consegna, e
        // consegnare quello che a schermo è nascosto sarebbe un tradimento
        // della scelta di chi tiene il cantiere.
        $economia = $gantt->cantiere?->usaGestioneEconomica() ?? true;

        $importo = ($economia && $l->importo !== null) ? (float) $l->importo : null;
        $maturato = $importo === null ? null : $importo * $l->avanzamento / 100;
        $assegnatario = $l->assegnatario;
        // Una lavorazione a forfait non ha un importo suo e non ne avrà mai
        // uno: al posto della cifra va detto **dentro cosa** sta, o la casella
        // vuota si legge come «non lo sappiamo ancora», che è un'altra cosa.
        $forfait = $economia ? $l->preventivo?->oggetto : null;

        return [
            'nome' => $l->nome,
            'livello' => $livello,
            'tipo' => $l->isMilestone() ? 'milestone' : 'lavorazione',
            'assegnatario' => $assegnatario?->etichetta(),
            'periodo' => $this->periodo($gantt, $l),
            'inizio' => $l->data_inizio?->format('d/m/Y'),
            'fine' => $l->isMilestone() ? null : $l->data_fine?->format('d/m/Y'),
            // I giorni in cui si lavora: una lavorazione ferma due settimane in
            // mezzo non dura quelle due settimane in più.
            'durata' => $l->isMilestone() || ! $l->haDate() ? null : $l->giorniLavorati(),
            'interruzioni' => $this->interruzioni($gantt, $l),
            'avanzamento' => $l->avanzamento,
            'confermata' => $l->confermata ? 'sì' : 'da confermare',
            // Quella che aspetta una decisione: nel fascicolo si legge accanto
            // allo stato, che è dove si guarda per sapere a che punto è.
            'da_programmare' => $l->da_programmare ? 'da programmare' : '',
            'note' => $l->note,
            'importo' => $economia ? ($forfait === null ? $this->euro($importo) : 'a forfait') : '',
            'maturato' => $economia ? ($forfait === null ? $this->euro($maturato) : '—') : '',
            'forfait' => $forfait,
            // I valori grezzi restano accanto a quelli formattati: servono ai
            // totali, e rifarli dalle stringhe sarebbe assurdo.
            'importo_valore' => $importo,
            'maturato_valore' => $maturato,
        ];
    }

    /**
     * Le pause, scritte come il periodo: date vere o numeri di giorno.
     * Una stringa vuota quando non ce ne sono, perché la colonna si legge.
     */
    private function interruzioni(Gantt $gantt, Lavorazione $l): string
    {
        $relativa = $gantt->scala === Gantt::SCALA_RELATIVA;

        $pause = $l->interruzioniDate();
        // Il nome di ogni pezzo accanto alla pausa da cui riparte, e quello del
        // primo in testa: si legge come la lavorazione va, un pezzo dopo l'altro.
        $primo = $pause === [] ? null : Lavorazione::nomeTratto($l->nome_primo_tratto);

        return collect($pause)
            ->map(function (array $p) use ($gantt, $relativa) {
                $poi = $p['nome'] === null ? '' : ", poi «{$p['nome']}»";

                if ($relativa) {
                    if ($gantt->data_zero === null) {
                        return '—'.$poi;
                    }

                    $dal = (int) $gantt->data_zero->diffInDays($p['dal']) + 1;
                    $al = (int) $gantt->data_zero->diffInDays($p['al']) + 1;

                    return "ferma dal giorno {$dal} al {$al}{$poi}";
                }

                return 'ferma dal '.$p['dal']->format('d/m/Y').' al '.$p['al']->format('d/m/Y').$poi;
            })
            ->when($primo !== null, fn ($c) => $c->prepend("prima «{$primo}»"))
            ->implode('; ');
    }

    /** Date vere oppure numeri di giorno, come nell'interfaccia. */
    private function periodo(Gantt $gantt, Lavorazione $l): string
    {
        if (! $l->haDate()) {
            return 'da collocare';
        }

        if ($gantt->scala === Gantt::SCALA_RELATIVA) {
            if ($gantt->data_zero === null) {
                return '—';
            }

            // Carbon 3 restituisce un float da `diffInDays`: senza il cast il
            // giorno verrebbe scritto «Giorno 5.0».
            $zero = $gantt->data_zero;
            $dal = (int) $zero->diffInDays($l->data_inizio) + 1;

            if ($l->isMilestone()) {
                return "Giorno {$dal}";
            }

            $al = (int) $zero->diffInDays($l->data_fine) + 1;

            return "Giorno {$dal} → {$al}";
        }

        return $l->isMilestone()
            ? $l->data_inizio->format('d/m/Y')
            : $l->data_inizio->format('d/m/Y').' → '.$l->data_fine->format('d/m/Y');
    }

    /**
     * CSV per Excel italiano: separatore `;` e BOM UTF-8.
     *
     * Senza il BOM Excel legge il file come latin-1 e gli accenti diventano
     * geroglifici; con la virgola come separatore mette tutto nella prima
     * colonna, perché in italiano la virgola è il separatore decimale.
     *
     * @param  array<int, array<string, mixed>>  $righe
     */
    private function csv(array $righe): string
    {
        $intestazioni = [
            'Lavorazione', 'Livello', 'Tipo', 'Assegnata a', 'Periodo', 'Inizio', 'Fine',
            'Giorni di lavoro', 'Interruzioni', 'Avanzamento %', 'Stato', 'Da programmare', 'Importo', 'Maturato', 'Preventivo a forfait', 'Note',
        ];

        $flusso = fopen('php://temp', 'r+');
        fputcsv($flusso, $intestazioni, ';');

        foreach ($righe as $r) {
            fputcsv($flusso, [
                self::testoCsv($r['nome']),
                $r['livello'] > 0 ? 'sotto-lavorazione' : 'principale',
                $r['tipo'],
                self::testoCsv($r['assegnatario']),
                $r['periodo'],
                $r['inizio'],
                $r['fine'],
                $r['durata'],
                $r['interruzioni'],
                $r['avanzamento'],
                $r['confermata'],
                $r['da_programmare'],
                // Numero grezzo con la virgola decimale: così Excel lo somma
                // invece di trattarlo come testo.
                $r['importo_valore'] === null ? '' : number_format($r['importo_valore'], 2, ',', ''),
                $r['maturato_valore'] === null ? '' : number_format($r['maturato_valore'], 2, ',', ''),
                // La colonna resta vuota per le lavorazioni a prezzo proprio:
                // chi somma la colonna Importo in Excel deve poter vedere a
                // colpo d'occhio quali righe quella somma non la comprende.
                self::testoCsv($r['forfait']),
                self::testoCsv($r['note']),
            ], ';');
        }

        rewind($flusso);
        $contenuto = stream_get_contents($flusso);
        fclose($flusso);

        return "\u{FEFF}".$contenuto;
    }

    /**
     * Un testo scritto da un utente, reso innocuo per Excel.
     *
     * Una cella che comincia con `=`, `+`, `-` o `@` Excel la prende per una
     * formula e la esegue all'apertura: il nome di una lavorazione scritto
     * apposta poteva far partire un collegamento esterno sul computer di chi
     * apre l'archivio. L'apostrofo davanti è il modo di Excel per dire
     * «questo è testo», e nella cella non si vede.
     *
     * Solo sulle colonne di testo libero: gli importi negativi cominciano con
     * `-` e devono restare numeri.
     */
    private static function testoCsv(mixed $valore): mixed
    {
        if (is_string($valore) && $valore !== '' && in_array($valore[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$valore;
        }

        return $valore;
    }

    // --- Utilità -----------------------------------------------------------

    /**
     * Una foto, e accanto i suoi appunti se qualcuno ci ha scritto sopra.
     *
     * Gli appunti diventano un SVG che richiama la foto per nome e ci disegna
     * sopra tratti, testi e quote: si apre con un doppio clic in qualunque
     * browser, e l'originale resta com'era, accanto. Vedi `AppuntiFotoSvg`.
     * Il nome è quello della foto con « - appunti.svg» in coda, così nella
     * cartella i due file stanno vicini.
     */
    private function aggiungiFoto(ZipArchive $zip, string $cartella, ?string $nome, Allegato|FotoVerbale $foto, string $descrizione): void
    {
        $percorso = $this->aggiungiFile($zip, $cartella, (string) $nome, $foto->path, $descrizione);

        if ($percorso === null || ! Allegato::conAppunti($foto->appunti)) {
            return;
        }

        $nomeFoto = basename($percorso);
        $percorsoSvg = $this->percorsoLibero($cartella, pathinfo($nomeFoto, PATHINFO_FILENAME).' - appunti.svg');

        $zip->addFromString($percorsoSvg, app(AppuntiFotoSvg::class)->scrivi($foto->appunti, $nomeFoto));
        $this->allegati[$percorsoSvg] = "Appunti e quote sopra «{$nomeFoto}» — si apre col browser, con la foto accanto";
    }

    /** @return string|null il percorso nell'archivio, o null se il file sul disco non c'è */
    private function aggiungiFile(ZipArchive $zip, string $cartella, string $nome, string $percorsoDisco, string $descrizione): ?string
    {
        $disco = Storage::disk('public');

        if (! $disco->exists($percorsoDisco)) {
            // Un file sparito dal disco non deve interrompere l'esportazione:
            // resta scritto nell'indice che manca, che è più utile di un
            // archivio che non si scarica.
            $this->allegati["{$cartella}/{$nome}"] = "{$descrizione} — FILE MANCANTE SUL SERVER";

            return null;
        }

        $percorso = $this->percorsoLibero($cartella, $this->pulisci($nome, true));
        $zip->addFile($disco->path($percorsoDisco), $percorso);
        $this->allegati[$percorso] = $descrizione;

        return $percorso;
    }

    /**
     * Due documenti possono chiamarsi entrambi "DURC.pdf": il secondo
     * diventa "DURC (2).pdf" invece di sostituire il primo in silenzio.
     */
    private function percorsoLibero(string $cartella, string $nome): string
    {
        $chiave = mb_strtolower("{$cartella}/{$nome}");

        if (! isset($this->nomiUsati[$chiave])) {
            $this->nomiUsati[$chiave] = 1;

            return "{$cartella}/{$nome}";
        }

        $progressivo = ++$this->nomiUsati[$chiave];
        $estensione = pathinfo($nome, PATHINFO_EXTENSION);
        $base = pathinfo($nome, PATHINFO_FILENAME);

        return "{$cartella}/{$base} ({$progressivo})".($estensione ? ".{$estensione}" : '');
    }

    /**
     * Nome utilizzabile come file o cartella su qualunque sistema.
     *
     * Windows rifiuta `\ / : * ? " < > |`, e uno slash dentro un nome creerebbe
     * una cartella che nessuno ha chiesto — comprese quelle che risalgono con
     * `..`, che in un archivio scompattato da terzi è una vecchia conoscenza.
     */
    private function pulisci(string $testo, bool $conEstensione = false): string
    {
        if ($conEstensione) {
            $estensione = pathinfo($testo, PATHINFO_EXTENSION);
            $base = $this->pulisci(pathinfo($testo, PATHINFO_FILENAME));

            return $estensione ? "{$base}.".preg_replace('/[^A-Za-z0-9]/', '', $estensione) : $base;
        }

        $pulito = preg_replace('#[\\\\/:*?"<>|]+#', '-', $testo) ?? '';
        $pulito = trim(preg_replace('/\s+/', ' ', $pulito) ?? '', ' .');

        return mb_substr($pulito, 0, 80) ?: 'senza-nome';
    }

    private function nomeCartella(Cantiere $cantiere): string
    {
        return Str::slug($cantiere->nome) ?: "cantiere-{$cantiere->id}";
    }

    /**
     * Toglie gli archivi rimasti indietro, e dice quanti.
     *
     * Di norma il file se ne va appena spedito (`deleteFileAfterSend()`), ma
     * non se il browser chiude la connessione a metà, o se la costruzione si
     * interrompe per un errore o per il tempo massimo: in quei casi PHP si
     * ferma prima di arrivare a cancellarlo. Un'ora è più di quanto serva a
     * costruire e scaricare l'archivio più grosso. Gira ogni ora (routes/console.php).
     */
    public static function pulisciAvanzati(int $minuti = 60): int
    {
        $tolti = 0;
        $limite = time() - $minuti * 60;

        foreach (glob(storage_path('app/esportazioni').'/*.zip') ?: [] as $file) {
            if ((@filemtime($file) ?: PHP_INT_MAX) < $limite && @unlink($file)) {
                $tolti++;
            }
        }

        return $tolti;
    }

    private function fileTemporaneo(Cantiere $cantiere): string
    {
        $cartella = storage_path('app/esportazioni');

        if (! is_dir($cartella) && ! mkdir($cartella, 0775, true) && ! is_dir($cartella)) {
            throw new RuntimeException("Non riesco a creare {$cartella}.");
        }

        return $cartella.'/'.$this->nomeCartella($cantiere).'-'.Str::random(8).'.zip';
    }

    private function euro(?float $valore): string
    {
        return $valore === null ? '—' : number_format($valore, 2, ',', '.').' €';
    }

    /** @param  array<int, array<string, mixed>>  $righe */
    private function somma(array $righe, string $chiave): ?float
    {
        $valori = array_filter(array_column($righe, $chiave), fn ($v) => $v !== null);

        return $valori === [] ? null : array_sum($valori);
    }
}

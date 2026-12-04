<?php

namespace App\Services;

use App\Models\Cantiere;
use App\Models\PianoSicurezza;
use App\Models\TestoStudioSicurezza;
use App\Models\VocePiano;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Compone il PSC o il fascicolo di un cantiere in un documento da stampare.
 *
 * Il risultato non è HTML né Word: è un elenco di **blocchi** — un titolo, un
 * testo, una tabella, una coppia etichetta/valore — che StampaPiano rende in
 * PDF e in Word allo stesso modo. Una forma intermedia sola vuol dire che i due
 * formati non possono dire cose diverse, e che una revisione si congela
 * salvando proprio questo elenco: si ristampa uguale anche fra dieci anni,
 * qualunque cosa sia cambiata intanto nella libreria o nel cantiere.
 *
 * ## Da dove viene ogni testo
 *
 * Per le sezioni ricorrenti vince il primo testo che c'è fra: quello riscritto
 * per il cantiere, quello dello studio, quello del catalogo (config/psc.php).
 * `testiEffettivi()` fa la stessa risoluzione per l'interfaccia, che deve
 * mostrare quale dei tre si sta leggendo.
 *
 * ## Forma dei blocchi
 *
 *   ['tipo' => 'titolo', 'livello' => 1|2|3, 'testo' => '...']
 *   ['tipo' => 'testo', 'testo' => '...']          paragrafi ed elenchi «- »
 *   ['tipo' => 'nota', 'testo' => '...']           cosa manca ancora
 *   ['tipo' => 'campi', 'righe' => [[etichetta, valore], ...]]
 *   ['tipo' => 'tabella', 'colonne' => [...], 'righe' => [[...], ...], 'larghezze' => [...]]
 *   ['tipo' => 'immagine', 'percorso' => '...', 'didascalia' => ?string]   disco public
 *   ['tipo' => 'interruzione']                     pagina nuova
 */
class ComposizionePiano
{
    /** I testi riscritti dallo studio, per chiave: letti una volta sola. */
    private array $testiStudio = [];

    /**
     * @return array{tipo: string, nome: string, sigla: string, cantiere: array, revisione: ?array, composto_il: string, blocchi: list<array>}
     */
    public function componi(PianoSicurezza $piano, ?array $revisione = null): array
    {
        $piano->loadMissing(['cantiere.imprese', 'cantiere.artigiani', 'cantiere.tecnici', 'cantiere.rup', 'voci.lavorazione.assegnatario']);
        $cantiere = $piano->cantiere;
        $this->testiStudio = $this->caricaTestiStudio($cantiere->organization_id);

        $blocchi = [];

        foreach (config("psc.documenti.{$piano->tipo}.capitoli", []) as $capitolo) {
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 1, 'testo' => $capitolo['titolo']];
            $prefisso = $this->prefisso($capitolo['titolo']);

            foreach ($this->scheletro($capitolo) as $chiave => $posto) {
                if ($posto['gruppo'] !== null) {
                    $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $posto['gruppo']];
                }
                if ($posto['titolo'] !== null) {
                    $blocchi[] = ['tipo' => 'titolo', 'livello' => $posto['livello'], 'testo' => $posto['titolo']];
                }
                $blocchi[] = $this->bloccoSezione($piano, $chiave, $capitolo['sezioni'][$chiave]);
            }

            if (isset($capitolo['automatico'])) {
                array_push($blocchi, ...$this->automatico($capitolo['automatico'], $piano, $cantiere, $prefisso));
            }
        }

        return [
            'tipo' => $piano->tipo,
            'nome' => $piano->nome(),
            'sigla' => $piano->sigla(),
            'cantiere' => [
                'nome' => $cantiere->nome,
                'codice' => $cantiere->codice,
                'indirizzo' => $this->indirizzo($cantiere),
                'committente' => $cantiere->committente,
            ],
            'revisione' => $revisione,
            // Per la bozza, le revisioni già emesse: la copertina le elenca
            // sopra la riga «bozza», così chi stampa la bozza vede da quale
            // emissione è partita.
            'emesse' => $revisione === null
                ? $piano->revisioni()->orderBy('numero')->get(['numero', 'data', 'motivo'])
                    ->map(fn ($r) => ['numero' => $r->numero, 'data' => $r->data->toDateString(), 'motivo' => $r->motivo])->all()
                : [],
            'composto_il' => now()->toDateString(),
            'blocchi' => $blocchi,
        ];
    }

    /**
     * Le sezioni del documento con il testo che vale e da dove viene, per
     * l'interfaccia: «testo dello studio», «riscritto per il cantiere».
     *
     * @return list<array>
     */
    public function sezioni(PianoSicurezza $piano): array
    {
        $this->testiStudio = $this->caricaTestiStudio($piano->cantiere->organization_id);
        $righe = [];

        foreach (config("psc.documenti.{$piano->tipo}.capitoli", []) as $capitolo) {
            $scheletro = $this->scheletro($capitolo);

            foreach ($capitolo['sezioni'] ?? [] as $chiave => $sezione) {
                $delCantiere = $piano->sezioni[$chiave] ?? [];
                $base = $this->testoBase($piano->tipo, $chiave, $sezione);

                $righe[] = [
                    'chiave' => $chiave,
                    'capitolo' => $capitolo['titolo'],
                    // Il titolo numerato com'è nel documento, «B.6.3 Lavori in
                    // prossimità…», e il gruppo sotto cui sta, se ne ha uno.
                    'titolo' => $scheletro[$chiave]['titolo'] ?? $sezione['titolo'],
                    'gruppo' => $scheletro[$chiave]['nome_gruppo'],
                    'tipo' => $sezione['tipo'],
                    'domanda' => $sezione['domanda'] ?? null,
                    'assente' => $sezione['assente'] ?? null,
                    'traccia' => $sezione['traccia'] ?? null,
                    'presente' => $delCantiere['presente'] ?? null,
                    // Il testo riscritto per il cantiere, se c'è, e quello su
                    // cui ripiega: l'interfaccia li mostra tutti e due, perché
                    // «torna al testo dello studio» deve far vedere cosa torna.
                    'testo_cantiere' => $delCantiere['testo'] ?? null,
                    'testo_base' => $base['testo'],
                    'origine_base' => $base['origine'],
                ];
            }
        }

        return $righe;
    }

    /**
     * Le misure di ciascun rischio come le stamperebbe questo piano, con la
     * loro origine.
     *
     * @return array<string, array{testo_cantiere: ?string, testo_base: string, origine_base: string}>
     */
    public function testiRischi(PianoSicurezza $piano): array
    {
        $this->testiStudio = $this->caricaTestiStudio($piano->cantiere->organization_id);
        $righe = [];

        foreach (config('psc.rischi', []) as $chiave => $rischio) {
            $studio = $this->testiStudio["rischio.{$chiave}"] ?? null;
            $righe[$chiave] = [
                'testo_cantiere' => $piano->testi_rischi[$chiave] ?? null,
                'testo_base' => $studio ?? $rischio['misure'],
                'origine_base' => $studio !== null ? 'studio' : 'catalogo',
            ];
        }

        return $righe;
    }

    // ------------------------------------------------------------------
    // Sezioni
    // ------------------------------------------------------------------

    private function bloccoSezione(PianoSicurezza $piano, string $chiave, array $sezione): array
    {
        $delCantiere = $piano->sezioni[$chiave] ?? [];
        $scritto = $this->pieno($delCantiere['testo'] ?? null);

        if ($sezione['tipo'] === 'domanda') {
            $presente = $delCantiere['presente'] ?? null;

            // Senza risposta vale «no»: il punto si stampa lo stesso, col
            // titolo e con la frase che dice che nel cantiere non c'è. Un PSC
            // che salta un punto dell'indice non dice se è stato valutato.
            if ($presente !== true) {
                return ['tipo' => 'testo', 'testo' => $sezione['assente']];
            }
        }

        if ($sezione['tipo'] === 'specifico') {
            if ($scritto !== null) {
                return ['tipo' => 'testo', 'testo' => $scritto];
            }

            return isset($sezione['assente'])
                ? ['tipo' => 'testo', 'testo' => $sezione['assente']]
                : ['tipo' => 'nota', 'testo' => 'Da compilare: '.($sezione['traccia'] ?? $sezione['titolo'])];
        }

        return ['tipo' => 'testo', 'testo' => $scritto ?? $this->testoBase($piano->tipo, $chiave, $sezione)['testo']];
    }

    /**
     * Dove cade ogni sezione di un capitolo: il suo titolo numerato, il
     * livello, e il titolo del gruppo da stampare prima, se la sezione ne apre
     * uno. Lo usano il documento e l'interfaccia, perché dicano gli stessi
     * numeri.
     *
     * @return array<string, array{titolo: ?string, livello: int, gruppo: ?string, nome_gruppo: ?string, paragrafo: int}>
     */
    private function scheletro(array $capitolo): array
    {
        $prefisso = $this->prefisso($capitolo['titolo']);
        $n = fn (string $numero, string $titolo) => $prefisso !== null ? "{$prefisso}.{$numero} {$titolo}" : $titolo;
        $gruppi = $capitolo['gruppi'] ?? [];

        $posti = [];
        $paragrafo = 0;
        $corrente = null;
        $sotto = 0;

        foreach ($capitolo['sezioni'] ?? [] as $chiave => $sezione) {
            $g = $sezione['gruppo'] ?? null;
            $apre = null;

            if ($g !== $corrente) {
                $corrente = $g;
                if ($g !== null) {
                    $paragrafo++;
                    $sotto = 0;
                    $apre = $n((string) $paragrafo, $gruppi[$g]['titolo']);
                }
            }

            // Un'introduzione fuori dai gruppi si stampa sotto il titolo del
            // capitolo, prima del primo punto, senza un numero suo.
            if ($g === null && ! empty($sezione['introduzione'])) {
                $posti[$chiave] = ['titolo' => null, 'livello' => 2, 'gruppo' => null, 'nome_gruppo' => null, 'paragrafo' => $paragrafo];

                continue;
            }

            if ($g === null) {
                $paragrafo++;
                $posti[$chiave] = ['titolo' => $n((string) $paragrafo, $sezione['titolo']), 'livello' => 2, 'gruppo' => null, 'nome_gruppo' => null, 'paragrafo' => $paragrafo];

                continue;
            }

            $nomeGruppo = $n((string) $paragrafo, $gruppi[$g]['titolo']);

            if (! empty($sezione['introduzione'])) {
                $posti[$chiave] = ['titolo' => null, 'livello' => 3, 'gruppo' => $apre, 'nome_gruppo' => $nomeGruppo, 'paragrafo' => $paragrafo];
            } elseif ($gruppi[$g]['numerati'] ?? true) {
                $sotto++;
                $posti[$chiave] = ['titolo' => $n("{$paragrafo}.{$sotto}", $sezione['titolo']), 'livello' => 3, 'gruppo' => $apre, 'nome_gruppo' => $nomeGruppo, 'paragrafo' => $paragrafo];
            } else {
                $posti[$chiave] = ['titolo' => $sezione['titolo'], 'livello' => 4, 'gruppo' => $apre, 'nome_gruppo' => $nomeGruppo, 'paragrafo' => $paragrafo];
            }
        }

        return $posti;
    }

    /** @return array{testo: string, origine: string} */
    private function testoBase(string $documento, string $chiave, array $sezione): array
    {
        $studio = $this->testiStudio["{$documento}.{$chiave}"] ?? null;

        if ($studio !== null) {
            return ['testo' => $studio, 'origine' => 'studio'];
        }

        return ['testo' => (string) ($sezione['testo'] ?? ''), 'origine' => 'catalogo'];
    }

    // ------------------------------------------------------------------
    // Capitoli composti dai dati
    // ------------------------------------------------------------------

    private function automatico(string $quale, PianoSicurezza $piano, Cantiere $cantiere, ?string $prefisso): array
    {
        return match ($quale) {
            'anagrafica' => $this->anagrafica($piano, $cantiere, $prefisso),
            'lavorazioni' => $this->lavorazioni($piano, $prefisso),
            'interferenze' => $this->interferenze($piano),
            'firme' => $this->firme($cantiere),
            'interventi' => $this->interventi($piano),
            'adeguamenti' => $this->adeguamenti($piano),
            'dotazioni' => $this->dotazioni($piano),
            'documentazione' => $this->documentazione($piano),
            default => [],
        };
    }

    private function anagrafica(PianoSicurezza $piano, Cantiere $cantiere, ?string $prefisso): array
    {
        $dati = $piano->dati ?? [];
        $n = fn (int $i, string $titolo) => $prefisso !== null ? "{$prefisso}.{$i} {$titolo}" : $titolo;

        // I tre punti dell'indice del modello: dove si trova il cantiere, chi
        // ha compiti di sicurezza, cos'è l'opera.
        $luogo = [
            // Il nome del cantiere è un'etichetta del portale: nel piano il
            // cantiere è il suo indirizzo, e il nome serve solo se quello manca.
            $this->indirizzo($cantiere) === null ? ['Cantiere', $cantiere->nome] : null,
            ['Indirizzo', $this->indirizzo($cantiere)],
        ];

        $opera = [
            ['Natura dell\'opera', $dati['natura_opera'] ?? null],
            ['Appalto', $cantiere->lavoro_pubblico ? 'lavoro pubblico' : 'lavoro privato'],
            ['Inizio dei lavori', $this->data($cantiere->data_inizio)],
            ['Fine presunta dei lavori', $this->data($cantiere->data_fine_presunta)],
            ['Durata presunta', isset($dati['durata_giorni']) ? $dati['durata_giorni'].' giorni naturali consecutivi' : null],
            ['Ammontare presunto dei lavori', isset($dati['importo']) ? $this->euro((float) $dati['importo']) : null],
            ['Numero massimo presunto di lavoratori', $dati['max_lavoratori'] ?? null],
            ['Entità presunta del cantiere', isset($dati['uomini_giorno']) ? $dati['uomini_giorno'].' uomini-giorno' : null],
        ];

        // Nei lavori pubblici il responsabile dei lavori è il RUP (art. 89
        // c. 1 lett. c D.Lgs. 81/2008): se nel piano non ne è scritto un
        // altro, la riga lo dice da sé invece di restare «da individuare».
        $pubblico = (bool) $cantiere->lavoro_pubblico;
        $responsabile = $this->pieno($dati['responsabile_lavori'] ?? null)
            ?? ($pubblico && $cantiere->rup_nome ? "{$cantiere->rup_nome} (RUP)" : null);

        $soggetti = array_values(array_filter([
            ['Committente', $cantiere->committente],
            $pubblico ? ['Responsabile unico del progetto (RUP)', $cantiere->rup_nome] : null,
            ['Responsabile dei lavori', $responsabile],
            ['Coordinatore per la progettazione (CSP)', $cantiere->csp_nome],
            ['Coordinatore per l\'esecuzione (CSE)', $cantiere->cse_nome],
            ['Direttore dei lavori', $cantiere->direttore_lavori_nome],
        ]));

        // Gli altri tecnici del cantiere, senza le figure già scritte sopra:
        // scegliere una figura la associa al cantiere, e senza questo filtro
        // il CSE compariva due volte, la seconda come «CSE» fra i tecnici.
        $figure = array_filter(array_map(
            fn ($relazione) => $cantiere->getAttribute(Cantiere::colonnaFigura($relazione)),
            array_keys(Cantiere::FIGURE),
        ));

        foreach ($cantiere->tecnici->where('pivot.attivo', '!=', false) as $tecnico) {
            if (in_array($tecnico->id, $figure)) {
                continue;
            }
            $soggetti[] = [$tecnico->pivot->descrizione ?: 'Tecnico', $tecnico->etichetta()];
        }

        $blocchi = [
            ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(1, 'Indirizzo del cantiere')],
            ['tipo' => 'campi', 'righe' => $this->compilati(array_values(array_filter($luogo)))],
        ];

        // L'inquadramento dell'area — foto aerea, mappa, CTR — sotto
        // l'indirizzo. Il blocco porta il percorso del file e non l'immagine:
        // una revisione congelata la ritrova finché il file c'è, e il file
        // resta finché una revisione lo cita (vedi InquadramentoArea).
        // È del cantiere, non del piano: PSC e fascicolo mostrano la stessa.
        if (($immagine = $cantiere->inquadramento) && ! empty($immagine['percorso'])) {
            $blocchi[] = ['tipo' => 'immagine', 'percorso' => $immagine['percorso'], 'didascalia' => $immagine['didascalia'] ?? null];
        }

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(2, 'Individuazione dei soggetti con compiti di sicurezza')];
        $blocchi[] = ['tipo' => 'campi', 'righe' => $this->compilati($soggetti, 'da individuare')];

        // Le imprese stanno fra i soggetti, come nel modello, che per i loro
        // referenti rimanda alle firme di accettazione.
        $imprese = $this->maestranze($cantiere);
        $blocchi[] = $imprese !== []
            ? ['tipo' => 'tabella', 'colonne' => ['Impresa', 'Ruolo'], 'righe' => $imprese, 'larghezze' => [65, 35]]
            : ['tipo' => 'nota', 'testo' => 'Le imprese non sono ancora individuate: saranno indicate nelle firme di accettazione.'];

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(3, "Descrizione sintetica dell'opera")];
        $blocchi[] = ['tipo' => 'campi', 'righe' => $this->compilati($opera)];

        $descrizione = $this->pieno($dati['descrizione'] ?? null) ?? $this->pieno($cantiere->descrizione);
        $blocchi[] = $descrizione !== null
            ? ['tipo' => 'testo', 'testo' => $descrizione]
            : ['tipo' => 'nota', 'testo' => 'Da compilare: descrizione sintetica dei lavori.'];

        return $blocchi;
    }

    private function lavorazioni(PianoSicurezza $piano, ?string $prefisso): array
    {
        $voci = $piano->voci->values();
        $catalogo = config('psc.rischi');
        $campi = config('psc.campi_voce.psc');
        $n = fn (string $i, string $titolo) => $prefisso !== null ? "{$prefisso}.{$i} {$titolo}" : $titolo;

        $blocchi = [['tipo' => 'titolo', 'livello' => 2, 'testo' => $n('1', 'Suddivisione dei lavori in fasi e sottofasi')]];

        // Le fasi senza date: il PSC dice cosa si fa e in che ordine, i tempi
        // li dà il cronoprogramma, che cambia senza che il piano si riemetta.
        $blocchi[] = $voci->isEmpty()
            ? ['tipo' => 'nota', 'testo' => 'Da compilare: nessuna lavorazione inserita.']
            : [
                'tipo' => 'tabella',
                'colonne' => ['Fase', 'Lavorazione', 'Stima'],
                'righe' => $voci->map(fn (VocePiano $v, int $i) => [
                    (string) ($i + 1),
                    $v->nome,
                    $this->stima($v->stimaEffettiva()),
                ])->all(),
                'larghezze' => [10, 70, 20],
            ];

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n('2', 'Analisi delle lavorazioni')];

        if ($voci->isEmpty()) {
            $blocchi[] = ['tipo' => 'nota', 'testo' => 'Da compilare: nessuna lavorazione inserita.'];
        }

        foreach ($voci as $i => $voce) {
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 3, 'testo' => 'Fase '.($i + 1).': '.$voce->nome];
            array_push($blocchi, ...$this->corpoVoce($voce, $campi, 'psc'));

            $blocchi[] = ['tipo' => 'campi', 'righe' => [['Stima del rischio della fase', $this->stima($voce->stimaEffettiva())]]];
        }

        // Per ogni rischio, le lavorazioni che lo spuntano.
        $dove = [];
        foreach ($voci as $i => $voce) {
            foreach (array_keys($voce->rischiNoti()) as $chiave) {
                $dove[$chiave][] = [(string) ($i + 1), $voce->nome];
            }
        }

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n('3', 'Rischi particolari e relative misure di sicurezza')];

        // Prima i paragrafi dell'indice del modello, tutti; poi gli altri
        // rischi del catalogo, solo se qualche lavorazione li ha.
        $particolari = config('psc.rischi_particolari', []);
        $elenco = $particolari;
        foreach ($catalogo as $chiave => $rischio) {
            if (! isset($elenco[$chiave]) && isset($dove[$chiave])) {
                $elenco[$chiave] = $rischio['nome'];
            }
        }

        $testi = $this->testiRischi($piano);
        $k = 0;
        foreach ($elenco as $chiave => $titolo) {
            $k++;
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 3, 'testo' => $n("3.{$k}", $titolo)];

            if (! isset($dove[$chiave])) {
                $blocchi[] = ['tipo' => 'testo', 'testo' => str_starts_with($titolo, 'Lavori')
                    ? 'Nel cantiere in oggetto non sono previste lavorazioni di questo tipo.'
                    : 'Nel cantiere in oggetto il rischio non è presente o non è significativo.'];

                continue;
            }

            // Le lavorazioni in tabellina con il numero di fase dell'analisi,
            // così da qui si ritrova la scheda della lavorazione.
            $blocchi[] = ['tipo' => 'tabella', 'colonne' => ['Fase', 'Lavorazioni interessate'], 'righe' => $dove[$chiave], 'larghezze' => [10, 90]];
            $blocchi[] = ['tipo' => 'testo', 'testo' => $this->pieno($testi[$chiave]['testo_cantiere'] ?? null) ?? $testi[$chiave]['testo_base'] ?? ''];
        }

        return $blocchi;
    }

    /**
     * La tabella delle interferenze del capitolo E: quella scritta per il
     * cantiere, o finché non è stata scritta quella proposta dal Gantt.
     *
     * Le date non ci sono: il piano dice quali lavorazioni si incontrano e
     * come le si coordina, il quando lo tiene il cronoprogramma.
     *
     * Non ha un titolo suo: sta in coda all'E.2, dopo le misure generali,
     * come nel modello.
     */
    private function interferenze(PianoSicurezza $piano): array
    {
        $blocchi = [];
        $imprevisto = ['tipo' => 'testo', 'testo' => "Qualora in corso d'opera si presentino interferenze non previste, le stesse sono comunicate preventivamente al CSE e da lui autorizzate."];

        $scritte = $piano->dati['interferenze'] ?? null;
        $righe = is_array($scritte) ? $scritte : $this->proposteInterferenze($piano);
        $azioni = config('psc.azioni_interferenza');

        if ($righe === []) {
            $blocchi[] = ['tipo' => 'testo', 'testo' => 'Non sono previste lavorazioni contemporanee che richiedano azioni di coordinamento.'];
            $blocchi[] = $imprevisto;

            return $blocchi;
        }

        $blocchi[] = ['tipo' => 'testo', 'testo' => 'Si evidenziano le seguenti interferenze e le relative misure di prevenzione:'];
        $blocchi[] = [
            'tipo' => 'tabella',
            'colonne' => ['Lavorazione', 'Contemporanea a', 'Azione di coordinamento', 'Misure e DPI', 'Imprese'],
            'righe' => array_map(fn ($r) => [
                (string) ($r['a'] ?? ''),
                (string) ($r['b'] ?? ''),
                $azioni[$r['tipo'] ?? ''] ?? 'Da definire',
                (string) ($r['misure'] ?? ''),
                (string) ($r['imprese'] ?? ''),
            ], $righe),
            'larghezze' => [20, 20, 16, 30, 14],
        ];
        $blocchi[] = $imprevisto;

        return $blocchi;
    }

    /**
     * Le coppie di lavorazioni collegate al Gantt che lavorano negli stessi
     * giorni, come righe da proporre per la tabella delle interferenze.
     *
     * È un aiuto e non un giudizio: due lavorazioni nello stesso periodo
     * possono stare in zone diverse del cantiere, e lo sfasamento spaziale lo
     * sa solo chi scrive. Per questo l'azione resta da scegliere.
     *
     * @return list<array{a: string, b: string, tipo: string, misure: string, imprese: string}>
     */
    public function proposteInterferenze(PianoSicurezza $piano): array
    {
        $piano->loadMissing('voci.lavorazione.assegnatario');

        $collegate = $piano->voci
            ->filter(fn (VocePiano $v) => $v->lavorazione?->data_inizio && $v->lavorazione?->data_fine)
            ->values();

        $righe = [];
        for ($a = 0; $a < $collegate->count(); $a++) {
            for ($b = $a + 1; $b < $collegate->count(); $b++) {
                $la = $collegate[$a]->lavorazione;
                $lb = $collegate[$b]->lavorazione;

                // Si incrociano i pezzi in cui si lavora davvero, non le
                // barre intere: due lavorazioni che si danno il cambio
                // durante una pausa non sono contemporanee.
                $incontro = false;
                foreach ($la->tratti() as $ta) {
                    foreach ($lb->tratti() as $tb) {
                        if ($ta['dal']->max($tb['dal'])->lte($ta['al']->min($tb['al']))) {
                            $incontro = true;
                            break 2;
                        }
                    }
                }

                if (! $incontro) {
                    continue;
                }

                $righe[] = [
                    'a' => $collegate[$a]->nome,
                    'b' => $collegate[$b]->nome,
                    'tipo' => '',
                    'misure' => '',
                    'imprese' => collect([$la->assegnatario?->etichetta(), $lb->assegnatario?->etichetta()])->filter()->unique()->implode(', '),
                ];
            }
        }

        return $righe;
    }

    private function firme(Cantiere $cantiere): array
    {
        // Firmano chi ha redatto il piano e chi lo deve applicare: committente
        // e RUP lo ricevono, non lo accettano.
        $righe = [
            ['Coordinatore per la progettazione', (string) $cantiere->csp_nome, ''],
            ['Coordinatore per l\'esecuzione', (string) $cantiere->cse_nome, ''],
        ];

        foreach ($this->maestranze($cantiere) as [$nome, $ruolo]) {
            $righe[] = [ucfirst($ruolo), $nome, ''];
        }

        // Righe vuote per le imprese che arriveranno: il PSC si firma anche da
        // chi entra in cantiere dopo l'emissione.
        for ($i = 0; $i < 3; $i++) {
            $righe[] = ['', '', ''];
        }

        return [
            ['tipo' => 'testo', 'testo' => "Con la sottoscrizione il presente piano, con le appendici elencate in fondo, si intende letto, compreso e accettato in ogni sua parte. I datori di lavoro delle imprese esecutrici dichiarano di averlo messo a disposizione del proprio rappresentante dei lavoratori per la sicurezza almeno dieci giorni prima dell'inizio dei lavori."],
            [
                'tipo' => 'tabella', 'colonne' => ['Ruolo', 'Nominativo', 'Data e firma'], 'righe' => $righe, 'larghezze' => [30, 40, 30], 'alte' => true,
                // Timbro e firma dei coordinatori, se nella loro scheda c'è:
                // per riga, il percorso del PNG che va nell'ultima colonna.
                // Il blocco porta il percorso e non l'immagine, così una
                // revisione emessa resta con il timbro con cui è uscita (vedi
                // TimbroTecnico).
                'firme' => array_filter([
                    0 => $cantiere->csp?->timbro_path,
                    1 => $cantiere->cse?->timbro_path,
                ]),
            ],
        ];
    }

    private function interventi(PianoSicurezza $piano): array
    {
        $voci = $piano->voci;

        if ($voci->isEmpty()) {
            return [['tipo' => 'nota', 'testo' => 'Da compilare: nessun intervento di manutenzione inserito.']];
        }

        $campi = config('psc.campi_voce.fascicolo');
        $blocchi = [];

        foreach ($voci->values() as $i => $voce) {
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => 'Scheda II-1.'.($i + 1).' '.$voce->nome];
            array_push($blocchi, ...$this->corpoVoce($voce, $campi, 'fascicolo'));
        }

        return $blocchi;
    }

    /**
     * Le schede II-2: per ogni intervento che ne ha, i suoi adeguamenti in
     * ordine di data. La II-2 porta il numero della II-1 che adegua, cioè la
     * posizione dell'intervento: chi legge le mette una accanto all'altra.
     */
    private function adeguamenti(PianoSicurezza $piano): array
    {
        $punti = config('psc.punti_critici');
        $blocchi = [];

        foreach ($piano->voci->values() as $i => $voce) {
            $righe = $voce->adeguamenti ?? [];
            if ($righe === []) {
                continue;
            }

            $numero = $i + 1;
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => "Scheda II-2.{$numero} {$voce->nome}"];
            $blocchi[] = ['tipo' => 'testo', 'testo' => "Adegua la scheda II-1.{$numero}."];

            foreach ($righe as $r) {
                $blocchi[] = ['tipo' => 'titolo', 'livello' => 3, 'testo' => 'Adeguamento del '.Carbon::parse($r['data'])->format('d/m/Y')];
                $campi = array_values(array_filter([
                    ($r['autore'] ?? null) ? ['Redatto da', $r['autore']] : null,
                    ($r['punto'] ?? null) && isset($punti[$r['punto']]) ? ['Punto critico', $punti[$r['punto']]] : null,
                ]));
                if ($campi !== []) {
                    $blocchi[] = ['tipo' => 'campi', 'righe' => $campi];
                }

                foreach ([
                    'modifica' => "Modifica intervenuta nell'opera",
                    'dotazione' => "Misure preventive e protettive in dotazione dell'opera",
                    'ausiliarie' => 'Misure preventive e protettive ausiliarie',
                ] as $chiave => $etichetta) {
                    if (($testo = $this->pieno($r[$chiave] ?? null)) !== null) {
                        $blocchi[] = ['tipo' => 'titolo', 'livello' => 4, 'testo' => $etichetta];
                        $blocchi[] = ['tipo' => 'testo', 'testo' => $testo];
                    }
                }
            }
        }

        // Un fascicolo appena scritto dal CSP non ha adeguamenti, e non gli
        // manca niente: non è una nota «da compilare».
        return $blocchi !== []
            ? $blocchi
            : [['tipo' => 'testo', 'testo' => 'Nessun adeguamento registrato.']];
    }

    private function dotazioni(PianoSicurezza $piano): array
    {
        $righe = collect($piano->dati['dotazioni'] ?? [])
            ->filter(fn ($r) => $this->pieno($r['misura'] ?? null) !== null)
            ->map(fn ($r) => [$r['misura'] ?? '', $r['ubicazione'] ?? '', $r['verifiche'] ?? '', $r['periodicita'] ?? ''])
            ->values()->all();

        return $righe !== []
            ? [['tipo' => 'tabella', 'colonne' => ['Misura in dotazione', 'Ubicazione', 'Verifiche e controlli', 'Periodicità'], 'righe' => $righe, 'larghezze' => [30, 25, 30, 15]]]
            : [['tipo' => 'nota', 'testo' => "Da compilare: ancoraggi, linee vita, parapetti, accessi e le altre misure che restano installate sull'opera."]];
    }

    private function documentazione(PianoSicurezza $piano): array
    {
        $gruppi = [
            'contesto' => 'Scheda III-1. Elaborati relativi al contesto e alla manutenzione',
            'struttura' => 'Scheda III-2. Elaborati relativi alla struttura architettonica e statica',
            'impianti' => 'Scheda III-3. Elaborati relativi agli impianti',
        ];

        $righe = collect($piano->dati['documentazione'] ?? [])
            ->filter(fn ($r) => $this->pieno($r['elaborato'] ?? null) !== null);

        if ($righe->isEmpty()) {
            return [['tipo' => 'nota', 'testo' => "Da compilare: gli elaborati dell'opera (architettonici, strutturali, impianti), chi li ha redatti e dove sono conservati."]];
        }

        $blocchi = [];
        foreach ($gruppi as $chiave => $titolo) {
            $delGruppo = $righe->filter(fn ($r) => ($r['gruppo'] ?? 'contesto') === $chiave);
            if ($delGruppo->isEmpty()) {
                continue;
            }
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $titolo];
            $blocchi[] = [
                'tipo' => 'tabella',
                'colonne' => ['Elaborato', 'Autore', 'Data', 'Collocazione'],
                'righe' => $delGruppo->map(fn ($r) => [$r['elaborato'] ?? '', $r['autore'] ?? '', $r['data'] ?? '', $r['collocazione'] ?? ''])->values()->all(),
                'larghezze' => [40, 22, 13, 25],
            ];
        }

        return $blocchi;
    }

    /** Descrizione, rischi, misure e campi propri: il corpo comune delle voci. */
    private function corpoVoce(VocePiano $voce, array $campi, string $documento): array
    {
        $stime = config('psc.stime');
        $catalogo = config('psc.rischi');
        $blocchi = [];
        $valori = $voce->campi ?? [];

        $etichetta = fn (string $testo) => ['tipo' => 'titolo', 'livello' => 4, 'testo' => $testo];

        if ($this->pieno($voce->descrizione) !== null) {
            $blocchi[] = $etichetta($documento === 'psc' ? 'Descrizione della lavorazione' : "Descrizione dell'intervento");
            $blocchi[] = ['tipo' => 'testo', 'testo' => $voce->descrizione];
        }

        if ($documento === 'psc' && ($contesto = $this->pieno($valori['contesto'] ?? null)) !== null) {
            $blocchi[] = $etichetta($campi['contesto']);
            $blocchi[] = ['tipo' => 'testo', 'testo' => $contesto];
        }

        if ($documento === 'fascicolo' && ($periodo = $this->pieno($valori['periodicita'] ?? null)) !== null) {
            $blocchi[] = ['tipo' => 'campi', 'righe' => [[$campi['periodicita'], $periodo]]];
        }

        $blocchi[] = $etichetta($documento === 'psc' ? 'Analisi dei rischi' : 'Rischi individuati');
        $rischi = $voce->rischiNoti();
        if ($rischi !== []) {
            $blocchi[] = [
                'tipo' => 'tabella',
                'colonne' => ['Rischio', 'Stima'],
                'righe' => collect($rischi)->map(fn ($s, $k) => [$catalogo[$k]['nome'], $stime[$s]])->values()->all(),
                'larghezze' => [80, 20],
            ];
        }
        if (($altri = $this->pieno($voce->altri_rischi)) !== null) {
            $blocchi[] = ['tipo' => 'testo', 'testo' => $altri];
        }
        if ($rischi === [] && $altri === null) {
            $blocchi[] = ['tipo' => 'nota', 'testo' => 'Da compilare: nessun rischio individuato.'];
        }

        $blocchi[] = $etichetta(config("psc.etichetta_misure.{$documento}"));
        $blocchi[] = ($misure = $this->pieno($voce->misure)) !== null
            ? ['tipo' => 'testo', 'testo' => $misure]
            : ['tipo' => 'nota', 'testo' => 'Da compilare.'];

        foreach ($campi as $chiave => $nome) {
            if (in_array($chiave, ['contesto', 'periodicita'], true)) {
                continue;
            }

            $valore = $this->pieno($valori[$chiave] ?? null);

            // L'impresa di una lavorazione collegata al Gantt, se non è scritta:
            // è la stessa informazione, e scriverla due volte la fa divergere.
            if ($chiave === 'impresa' && $valore === null) {
                $valore = $voce->lavorazione?->assegnatario?->etichetta();
            }

            if ($valore === null) {
                continue;
            }

            if ($chiave === 'impresa') {
                $blocchi[] = ['tipo' => 'campi', 'righe' => [[$nome, $valore]]];
            } else {
                $blocchi[] = $etichetta($nome);
                $blocchi[] = ['tipo' => 'testo', 'testo' => $valore];
            }
        }

        return $blocchi;
    }

    // ------------------------------------------------------------------
    // Piccole cose
    // ------------------------------------------------------------------

    private function caricaTestiStudio(int $organizzazione): array
    {
        return TestoStudioSicurezza::withoutGlobalScopes()
            ->where('organization_id', $organizzazione)
            ->pluck('testo', 'chiave')
            ->all();
    }

    /** La lettera del capitolo — «B» da «B. Contesto ambientale» — se ce l'ha. */
    private function prefisso(string $titolo): ?string
    {
        return preg_match('/^([A-Z])\.\s/u', $titolo, $m) ? $m[1] : null;
    }

    /** Le imprese e i lavoratori autonomi del cantiere, come [nome, ruolo]. */
    private function maestranze(Cantiere $cantiere): array
    {
        $righe = [];
        $ordine = ['affidataria' => 0, 'esecutrice' => 1, 'subappaltatrice' => 2, 'altro' => 3];

        $imprese = $cantiere->imprese
            ->filter(fn ($i) => $i->pivot->attivo !== false && $i->pivot->attivo !== 0)
            ->sortBy(fn ($i) => $ordine[$i->pivot->ruolo] ?? 9);

        foreach ($imprese as $impresa) {
            $ruolo = match ($impresa->pivot->ruolo) {
                'affidataria' => 'impresa affidataria',
                'subappaltatrice' => 'impresa subappaltatrice',
                'altro' => 'impresa',
                default => 'impresa esecutrice',
            };
            $righe[] = [$impresa->etichetta(), $ruolo];
        }

        foreach ($cantiere->artigiani->filter(fn ($a) => $a->pivot->attivo !== false && $a->pivot->attivo !== 0) as $artigiano) {
            $righe[] = [$artigiano->etichetta(), 'lavoratore autonomo'];
        }

        return $righe;
    }

    private function stima(?int $stima): string
    {
        return $stima === null ? '—' : $stima.' – '.config("psc.stime.{$stima}");
    }

    private function indirizzo(Cantiere $cantiere): ?string
    {
        return collect([$cantiere->indirizzo, $cantiere->comune])->filter()->implode(', ') ?: null;
    }

    private function data(?CarbonInterface $data): ?string
    {
        return $data?->format('d/m/Y');
    }

    private function euro(float $valore): string
    {
        return '€ '.number_format($valore, 2, ',', '.');
    }

    private function pieno(mixed $testo): ?string
    {
        if (! is_string($testo) && ! is_numeric($testo)) {
            return null;
        }

        $testo = trim((string) $testo);

        return $testo === '' ? null : $testo;
    }

    /** Le righe etichetta/valore con un valore; le altre dicono cosa manca. */
    private function compilati(array $righe, string $vuoto = 'da compilare'): array
    {
        return array_map(fn ($r) => [$r[0], $this->pieno($r[1]) ?? "({$vuoto})"], $righe);
    }
}

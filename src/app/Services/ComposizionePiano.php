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
            $numero = 0;

            foreach ($capitolo['sezioni'] ?? [] as $chiave => $sezione) {
                $numero++;
                $titolo = $prefisso !== null ? "{$prefisso}.{$numero} {$sezione['titolo']}" : $sezione['titolo'];
                $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $titolo];
                $blocchi[] = $this->bloccoSezione($piano, $chiave, $sezione);
            }

            if (isset($capitolo['automatico'])) {
                array_push($blocchi, ...$this->automatico($capitolo['automatico'], $piano, $cantiere, $prefisso, $numero));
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
            foreach ($capitolo['sezioni'] ?? [] as $chiave => $sezione) {
                $delCantiere = $piano->sezioni[$chiave] ?? [];
                $base = $this->testoBase($piano->tipo, $chiave, $sezione);

                $righe[] = [
                    'chiave' => $chiave,
                    'capitolo' => $capitolo['titolo'],
                    'titolo' => $sezione['titolo'],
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

            // Né sì né no: nel documento resta la domanda, perché un PSC che
            // tace su una linea aerea non dice che non c'è.
            if ($presente === null) {
                return ['tipo' => 'nota', 'testo' => 'Da valutare: '.$sezione['domanda']];
            }

            if ($presente === false) {
                return ['tipo' => 'testo', 'testo' => $sezione['assente']];
            }
        }

        if ($sezione['tipo'] === 'specifico') {
            return $scritto !== null
                ? ['tipo' => 'testo', 'testo' => $scritto]
                : ['tipo' => 'nota', 'testo' => 'Da compilare: '.($sezione['traccia'] ?? $sezione['titolo'])];
        }

        return ['tipo' => 'testo', 'testo' => $scritto ?? $this->testoBase($piano->tipo, $chiave, $sezione)['testo']];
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

    private function automatico(string $quale, PianoSicurezza $piano, Cantiere $cantiere, ?string $prefisso, int $numero): array
    {
        return match ($quale) {
            'anagrafica' => $this->anagrafica($piano, $cantiere, $prefisso),
            'lavorazioni' => $this->lavorazioni($piano, $prefisso),
            'interferenze' => $this->interferenze($piano, $prefisso, $numero),
            'firme' => $this->firme($cantiere),
            'interventi' => $this->interventi($piano),
            'dotazioni' => $this->dotazioni($piano),
            'documentazione' => $this->documentazione($piano),
            default => [],
        };
    }

    private function anagrafica(PianoSicurezza $piano, Cantiere $cantiere, ?string $prefisso): array
    {
        $dati = $piano->dati ?? [];
        $n = fn (int $i, string $titolo) => $prefisso !== null ? "{$prefisso}.{$i} {$titolo}" : $titolo;

        $opera = [
            ['Cantiere', $cantiere->nome],
            ['Indirizzo', $this->indirizzo($cantiere)],
            ['Natura dell\'opera', $dati['natura_opera'] ?? null],
            ['Appalto', $cantiere->lavoro_pubblico ? 'lavoro pubblico' : null],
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
            ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(1, "Descrizione dell'opera")],
            ['tipo' => 'campi', 'righe' => $this->compilati($opera)],
        ];

        $descrizione = $this->pieno($dati['descrizione'] ?? null) ?? $this->pieno($cantiere->descrizione);
        $blocchi[] = $descrizione !== null
            ? ['tipo' => 'testo', 'testo' => $descrizione]
            : ['tipo' => 'nota', 'testo' => 'Da compilare: descrizione sintetica dei lavori.'];

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(2, 'Soggetti con compiti di sicurezza')];
        $blocchi[] = ['tipo' => 'campi', 'righe' => $this->compilati($soggetti, 'da individuare')];

        $imprese = $this->maestranze($cantiere);
        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(3, 'Imprese e lavoratori autonomi')];
        $blocchi[] = $imprese !== []
            ? ['tipo' => 'tabella', 'colonne' => ['Impresa', 'Ruolo'], 'righe' => $imprese, 'larghezze' => [65, 35]]
            : ['tipo' => 'nota', 'testo' => 'Le imprese non sono ancora individuate: saranno indicate nelle firme di accettazione.'];

        return $blocchi;
    }

    private function lavorazioni(PianoSicurezza $piano, ?string $prefisso): array
    {
        $voci = $piano->voci;
        $stime = config('psc.stime');
        $catalogo = config('psc.rischi');
        $campi = config('psc.campi_voce.psc');
        $n = fn (int $i, string $titolo) => $prefisso !== null ? "{$prefisso}.{$i} {$titolo}" : $titolo;

        $blocchi = [['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(1, 'Suddivisione dei lavori in fasi')]];

        if ($voci->isEmpty()) {
            $blocchi[] = ['tipo' => 'nota', 'testo' => 'Da compilare: nessuna lavorazione inserita.'];

            return $blocchi;
        }

        $blocchi[] = [
            'tipo' => 'tabella',
            'colonne' => ['Fase', 'Lavorazione', 'Periodo', 'Stima'],
            'righe' => $voci->values()->map(fn (VocePiano $v, int $i) => [
                (string) ($i + 1),
                $v->nome,
                $this->periodo($v) ?? '',
                $this->stima($v->stimaEffettiva()),
            ])->all(),
            'larghezze' => [8, 52, 25, 15],
        ];

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(2, 'Analisi delle lavorazioni')];

        foreach ($voci->values() as $i => $voce) {
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 3, 'testo' => 'Fase '.($i + 1).': '.$voce->nome];
            array_push($blocchi, ...$this->corpoVoce($voce, $campi, 'psc'));

            $blocchi[] = ['tipo' => 'campi', 'righe' => [['Stima del rischio della fase', $this->stima($voce->stimaEffettiva())]]];
        }

        // I rischi particolari: i soli che compaiono in almeno una
        // lavorazione. Un capitolo con ventitré rischi di cui venti non
        // c'entrano si salta, e insieme ai venti si salta anche quello che
        // conta.
        $presenti = [];
        foreach ($voci as $voce) {
            foreach ($voce->rischiNoti() as $chiave => $stima) {
                $presenti[$chiave] = max($presenti[$chiave] ?? 0, $stima);
            }
        }

        $blocchi[] = ['tipo' => 'titolo', 'livello' => 2, 'testo' => $n(3, 'Rischi particolari e relative misure di sicurezza')];

        if ($presenti === []) {
            $blocchi[] = ['tipo' => 'nota', 'testo' => 'Nessun rischio individuato nelle lavorazioni.'];

            return $blocchi;
        }

        $testi = $this->testiRischi($piano);
        $k = 0;
        foreach ($catalogo as $chiave => $rischio) {
            if (! isset($presenti[$chiave])) {
                continue;
            }
            $k++;
            $blocchi[] = ['tipo' => 'titolo', 'livello' => 3, 'testo' => ($prefisso !== null ? "{$prefisso}.3.{$k} " : '').$rischio['nome']];
            $blocchi[] = ['tipo' => 'testo', 'testo' => $this->pieno($testi[$chiave]['testo_cantiere']) ?? $testi[$chiave]['testo_base']];
            $blocchi[] = ['tipo' => 'campi', 'righe' => [['Stima più alta nelle lavorazioni', $stime[$presenti[$chiave]]]]];
        }

        return $blocchi;
    }

    /**
     * Le sovrapposizioni nel tempo fra lavorazioni collegate al Gantt.
     *
     * È un aiuto e non un giudizio: due lavorazioni nello stesso periodo
     * possono stare in zone diverse del cantiere, e lo sfasamento spaziale lo
     * sa solo chi scrive. Per questo l'elenco sta dopo i criteri e dice
     * «da verificare», non «interferenza».
     */
    private function interferenze(PianoSicurezza $piano, ?string $prefisso, int $numero): array
    {
        $titolo = ($prefisso !== null ? "{$prefisso}.".($numero + 1).' ' : '').'Lavorazioni contemporanee da cronoprogramma';
        $blocchi = [['tipo' => 'titolo', 'livello' => 2, 'testo' => $titolo]];

        $collegate = $piano->voci
            ->filter(fn (VocePiano $v) => $v->lavorazione?->data_inizio && $v->lavorazione?->data_fine)
            ->values();

        if ($collegate->isEmpty()) {
            $blocchi[] = ['tipo' => 'nota', 'testo' => 'Nessuna lavorazione è collegata al diagramma di Gantt: le sovrapposizioni si valutano sul cronoprogramma allegato.'];

            return $blocchi;
        }

        $righe = [];
        for ($a = 0; $a < $collegate->count(); $a++) {
            for ($b = $a + 1; $b < $collegate->count(); $b++) {
                $la = $collegate[$a]->lavorazione;
                $lb = $collegate[$b]->lavorazione;

                // Si incrociano i pezzi in cui si lavora davvero, non le
                // barre intere: due lavorazioni che si danno il cambio
                // durante una pausa non sono contemporanee, e il piano non
                // deve chiedere misure per un'interferenza che non c'è.
                $periodi = [];
                foreach ($la->tratti() as $ta) {
                    foreach ($lb->tratti() as $tb) {
                        $inizio = $ta['dal']->max($tb['dal']);
                        $fine = $ta['al']->min($tb['al']);

                        if ($inizio->lte($fine)) {
                            $periodi[] = $this->data($inizio).' – '.$this->data($fine);
                        }
                    }
                }

                if ($periodi === []) {
                    continue;
                }

                $righe[] = [
                    $collegate[$a]->nome,
                    $collegate[$b]->nome,
                    implode('; ', $periodi),
                    collect([$la->assegnatario?->etichetta(), $lb->assegnatario?->etichetta()])->filter()->unique()->implode(', '),
                ];
            }
        }

        $blocchi[] = $righe !== []
            ? ['tipo' => 'tabella', 'colonne' => ['Lavorazione', 'Contemporanea a', 'Periodo', 'Imprese'], 'righe' => $righe, 'larghezze' => [28, 28, 24, 20]]
            : ['tipo' => 'testo', 'testo' => 'Secondo il cronoprogramma le lavorazioni non si sovrappongono nel tempo.'];

        return $blocchi;
    }

    private function firme(Cantiere $cantiere): array
    {
        $righe = array_values(array_filter([
            ['Committente', (string) $cantiere->committente, ''],
            $cantiere->lavoro_pubblico ? ['Responsabile unico del progetto', (string) $cantiere->rup_nome, ''] : null,
            ['Coordinatore per la progettazione', (string) $cantiere->csp_nome, ''],
            ['Coordinatore per l\'esecuzione', (string) $cantiere->cse_nome, ''],
        ]));

        foreach ($this->maestranze($cantiere) as [$nome, $ruolo]) {
            $righe[] = [ucfirst($ruolo), $nome, ''];
        }

        // Righe vuote per le imprese che arriveranno: il PSC si firma anche da
        // chi entra in cantiere dopo l'emissione.
        for ($i = 0; $i < 3; $i++) {
            $righe[] = ['', '', ''];
        }

        return [
            ['tipo' => 'testo', 'testo' => "I sottoscritti dichiarano di aver preso visione del presente piano e di accettarne i contenuti. I datori di lavoro delle imprese esecutrici dichiarano di averlo messo a disposizione del proprio rappresentante dei lavoratori per la sicurezza almeno dieci giorni prima dell'inizio dei lavori."],
            ['tipo' => 'tabella', 'colonne' => ['Ruolo', 'Nominativo', 'Data e firma'], 'righe' => $righe, 'larghezze' => [30, 40, 30], 'alte' => true],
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

    private function periodo(VocePiano $voce): ?string
    {
        $l = $voce->lavorazione;

        if (! $l?->data_inizio || ! $l?->data_fine) {
            return null;
        }

        return $this->data($l->data_inizio).' – '.$this->data($l->data_fine);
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

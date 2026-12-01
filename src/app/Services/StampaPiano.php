<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\SimpleType\Jc;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rende in PDF o in Word un documento composto da ComposizionePiano.
 *
 * Due formati e non uno solo per due usi diversi: il PDF è quello che si
 * consegna, il Word è quello che si ritocca. Un coordinatore che non può
 * aggiungere una riga prima di mandare il piano finisce per copiare tutto in
 * Word a mano, e da quel momento il piano vero è quello fuori dal programma.
 *
 * Il Word però NON torna indietro: le correzioni fatte lì restano lì. Va
 * detto, e l'interfaccia lo dice accanto al pulsante.
 *
 * I due rendering leggono gli stessi blocchi e si comportano allo stesso modo
 * su ciascuno: chi aggiunge una specie di blocco la aggiunge a tutti e due.
 */
class StampaPiano
{
    public function pdf(array $documento, string $nomeFile): Response
    {
        return response($this->pdfBinario($documento), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$nomeFile.'.pdf"',
        ]);
    }

    /** Il PDF come stringa: serve anche all'archivio del cantiere. */
    public function pdfBinario(array $documento): string
    {
        // Il font incorporato solo per i caratteri usati: intero, DejaVu porta
        // più di un megabyte in ogni PDF, e un piano con le sue revisioni
        // finisce in mail e nell'archivio del cantiere.
        $pdf = Pdf::loadView('pdf.piano', ['documento' => $documento])
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true);

        // Il numero di pagina lo scrive dompdf dopo l'impaginazione: in HTML il
        // totale non si conosce ancora.
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $piede = $this->intestazione($documento).' — pagina {PAGE_NUM} di {PAGE_COUNT}';
        $canvas->page_text(42, $canvas->get_height() - 28, $piede, $font, 7, [0.45, 0.5, 0.55]);

        return $dompdf->output();
    }

    public function word(array $documento, string $nomeFile): Response
    {
        $word = new PhpWord;
        $word->setDefaultFontName('Calibri');
        $word->setDefaultFontSize(10);
        $word->getSettings()->setThemeFontLang(new \PhpOffice\PhpWord\Style\Language('it-IT'));

        $blu = '0F2231';
        $word->addTitleStyle(1, ['size' => 15, 'bold' => true, 'color' => $blu], ['spaceBefore' => 240, 'spaceAfter' => 120, 'keepNext' => true]);
        $word->addTitleStyle(2, ['size' => 12, 'bold' => true, 'color' => $blu], ['spaceBefore' => 200, 'spaceAfter' => 80, 'keepNext' => true]);
        $word->addTitleStyle(3, ['size' => 11, 'bold' => true], ['spaceBefore' => 160, 'spaceAfter' => 60, 'keepNext' => true]);
        $word->addParagraphStyle('corpo', ['spaceAfter' => 80, 'lineHeight' => 1.15]);
        $word->addTableStyle('griglia', ['borderSize' => 4, 'borderColor' => 'B8C0CA', 'cellMargin' => 60]);

        $sezione = $word->addSection([
            'marginLeft' => Converter::cmToTwip(2),
            'marginRight' => Converter::cmToTwip(2),
            'marginTop' => Converter::cmToTwip(2),
            'marginBottom' => Converter::cmToTwip(2),
        ]);
        // addPreserveText legge come codice di campo di Word tutto quello che
        // sta fra graffe: {PAGE} e {NUMPAGES} sì, ma anche un nome di cantiere
        // come «Villa {INCLUDEPICTURE "http://…"}», che diventerebbe un campo
        // attivo in ogni copia del Word. Nel testo scritto da qualcuno le
        // graffe diventano tonde.
        $sezione->addFooter()->addPreserveText(
            htmlspecialchars(strtr($this->intestazione($documento), '{}', '()')).' — pagina {PAGE} di {NUMPAGES}',
            ['size' => 7, 'color' => '737F8C'],
        );

        $larghezzaUtile = Converter::cmToTwip(17);

        // La copertina.
        $sezione->addTextBreak(4);
        $sezione->addText(htmlspecialchars($documento['nome']), ['size' => 22, 'bold' => true, 'color' => $blu], ['alignment' => Jc::CENTER]);
        $sezione->addText('D.Lgs. 81/2008', ['size' => 10, 'color' => '737F8C'], ['alignment' => Jc::CENTER, 'spaceAfter' => 480]);
        $sezione->addText(htmlspecialchars(self::denominazione($documento)), ['size' => 16, 'bold' => true], ['alignment' => Jc::CENTER]);
        foreach (array_filter([$documento['cantiere']['committente'] ? 'Committente: '.$documento['cantiere']['committente'] : null]) as $riga) {
            $sezione->addText(htmlspecialchars($riga), ['size' => 11], ['alignment' => Jc::CENTER]);
        }
        $sezione->addTextBreak(3);
        $this->tabellaRevisioniWord($sezione, $documento, $larghezzaUtile);
        $sezione->addPageBreak();

        foreach ($documento['blocchi'] as $blocco) {
            match ($blocco['tipo']) {
                'titolo' => $blocco['livello'] <= 3
                    ? $sezione->addTitle(htmlspecialchars($blocco['testo']), $blocco['livello'])
                    : $sezione->addText(htmlspecialchars($blocco['testo']), ['bold' => true, 'color' => '44505D'], ['spaceBefore' => 100, 'spaceAfter' => 40, 'keepNext' => true]),
                'testo' => $this->testoWord($sezione, $blocco['testo']),
                'nota' => $sezione->addText(htmlspecialchars($blocco['testo']), ['italic' => true, 'color' => 'B4541A'], 'corpo'),
                'campi' => $this->campiWord($sezione, $blocco['righe'], $larghezzaUtile),
                'tabella' => $this->tabellaWord($sezione, $blocco, $larghezzaUtile),
                'immagine' => $this->immagineWord($sezione, $blocco),
                'interruzione' => $sezione->addPageBreak(),
                default => null,
            };
        }

        $file = tempnam(sys_get_temp_dir(), 'piano');
        IOFactory::createWriter($word, 'Word2007')->save($file);

        return response()->download($file, $nomeFile.'.docx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend();
    }

    /**
     * Un testo diviso in paragrafi ed elenchi.
     *
     * Le regole sono quelle scritte in config/psc.php e nient'altro: una riga
     * vuota chiude un paragrafo, una riga che comincia con «- » è una voce di
     * elenco. Più di così non si rende uguale in PDF e in Word.
     *
     * @return list<array{0: 'p'|'elenco', 1: string|list<string>}>
     */
    public static function paragrafi(string $testo): array
    {
        $parti = [];
        $paragrafo = [];
        $elenco = [];

        $chiudi = function () use (&$parti, &$paragrafo, &$elenco) {
            if ($paragrafo !== []) {
                $parti[] = ['p', implode("\n", $paragrafo)];
                $paragrafo = [];
            }
            if ($elenco !== []) {
                $parti[] = ['elenco', $elenco];
                $elenco = [];
            }
        };

        foreach (preg_split('/\R/u', $testo) as $riga) {
            $riga = rtrim($riga);

            if (trim($riga) === '') {
                $chiudi();

                continue;
            }

            if (preg_match('/^\s*[-•]\s+(.*)$/u', $riga, $m)) {
                if ($paragrafo !== []) {
                    $parti[] = ['p', implode("\n", $paragrafo)];
                    $paragrafo = [];
                }
                $elenco[] = $m[1];

                continue;
            }

            if ($elenco !== []) {
                $parti[] = ['elenco', $elenco];
                $elenco = [];
            }
            $paragrafo[] = $riga;
        }

        $chiudi();

        return $parti;
    }

    /** La riga che sta in fondo a ogni pagina: cosa, di che cantiere, che revisione. */
    public function intestazione(array $documento): string
    {
        $revisione = $documento['revisione']
            ? 'rev. '.$documento['revisione']['numero'].' del '.date('d/m/Y', strtotime($documento['revisione']['data']))
            : 'bozza del '.date('d/m/Y', strtotime($documento['composto_il']));

        return $documento['sigla'].' — '.self::denominazione($documento).' — '.$revisione;
    }

    /**
     * Il cantiere come lo dice il documento: l'indirizzo, o il nome se manca.
     * Si ricava qui e non nella composizione perché le revisioni già emesse
     * portano nome e indirizzo separati, e si ristampano con la stessa regola.
     */
    public static function denominazione(array $documento): string
    {
        $c = $documento['cantiere'];

        return $c['indirizzo'] ?: (string) $c['nome'];
    }

    private function testoWord($sezione, string $testo): void
    {
        foreach (self::paragrafi($testo) as [$specie, $contenuto]) {
            if ($specie === 'elenco') {
                foreach ($contenuto as $voce) {
                    $sezione->addListItem(htmlspecialchars($voce), 0, null, null, ['spaceAfter' => 40]);
                }

                continue;
            }

            $run = $sezione->addTextRun('corpo');
            foreach (explode("\n", $contenuto) as $i => $riga) {
                if ($i > 0) {
                    $run->addTextBreak();
                }
                $run->addText(htmlspecialchars($riga));
            }
        }
    }

    /** L'immagine larga quanto la pagina, ma non più alta di 19 cm. */
    private function immagineWord($sezione, array $blocco): void
    {
        $disco = Storage::disk('public');

        if (! $disco->exists($blocco['percorso']) || ($misure = @getimagesize($disco->path($blocco['percorso']))) === false) {
            $sezione->addText('Immagine non più disponibile sul server.', ['italic' => true, 'color' => 'B4541A'], 'corpo');
        } else {
            // In punti: 17 cm di larghezza utile, 19 di altezza al massimo.
            $scala = min(17 / 2.54 * 72 / $misure[0], 19 / 2.54 * 72 / $misure[1]);
            $sezione->addImage($disco->path($blocco['percorso']), [
                'width' => (int) round($misure[0] * $scala),
                'height' => (int) round($misure[1] * $scala),
                'alignment' => Jc::CENTER,
            ]);
        }

        if (! empty($blocco['didascalia'])) {
            $sezione->addText(htmlspecialchars($blocco['didascalia']), ['size' => 8, 'color' => '5B6673'], ['alignment' => Jc::CENTER, 'spaceAfter' => 120]);
        }
    }

    private function campiWord($sezione, array $righe, int $larghezza): void
    {
        $tabella = $sezione->addTable(['cellMargin' => 40]);
        foreach ($righe as [$etichetta, $valore]) {
            $tabella->addRow();
            $tabella->addCell((int) ($larghezza * 0.38))->addText(htmlspecialchars((string) $etichetta), ['color' => '6B7785', 'size' => 9]);
            $tabella->addCell((int) ($larghezza * 0.62))->addText(htmlspecialchars((string) $valore));
        }
        $sezione->addTextBreak(1, ['size' => 4]);
    }

    private function tabellaWord($sezione, array $blocco, int $larghezza): void
    {
        $tabella = $sezione->addTable('griglia');
        $larghezze = $blocco['larghezze'] ?? array_fill(0, count($blocco['colonne']), 100 / max(1, count($blocco['colonne'])));

        $tabella->addRow(null, ['tblHeader' => true]);
        foreach ($blocco['colonne'] as $i => $colonna) {
            $tabella->addCell((int) ($larghezza * $larghezze[$i] / 100), ['bgColor' => 'EEF1F5'])
                ->addText(htmlspecialchars($colonna), ['bold' => true, 'size' => 9]);
        }

        foreach ($blocco['righe'] as $r => $riga) {
            $tabella->addRow(! empty($blocco['alte']) ? Converter::cmToTwip(1.2) : null);
            foreach ($riga as $i => $valore) {
                $cella = $tabella->addCell((int) ($larghezza * $larghezze[$i] / 100));
                $firma = $i === count($riga) - 1 ? ($blocco['firme'][$r] ?? null) : null;

                if ($firma === null) {
                    $cella->addText(htmlspecialchars((string) $valore), ['size' => 9]);

                    continue;
                }

                // Timbro e firma del coordinatore: vedi TimbroTecnico.
                if ((string) $valore !== '') {
                    $cella->addText(htmlspecialchars((string) $valore), ['size' => 9]);
                }
                if ($misure = TimbroTecnico::misure($firma, 48, 24)) {
                    $cella->addImage(Storage::disk('public')->path($firma), [
                        // Da millimetri a punti.
                        'width' => (int) round($misure[0] / 25.4 * 72),
                        'height' => (int) round($misure[1] / 25.4 * 72),
                        'alignment' => Jc::CENTER,
                    ]);
                } else {
                    $cella->addText('Firma non più disponibile sul server.', ['italic' => true, 'color' => 'B4541A', 'size' => 9]);
                }
            }
        }
        $sezione->addTextBreak(1, ['size' => 4]);
    }

    private function tabellaRevisioniWord($sezione, array $documento, int $larghezza): void
    {
        $righe = self::righeRevisioni($documento);

        $tabella = $sezione->addTable('griglia');
        $tabella->addRow();
        foreach (['Rev.', 'Data', 'Motivo'] as $i => $colonna) {
            $tabella->addCell((int) ($larghezza * [12, 20, 68][$i] / 100), ['bgColor' => 'EEF1F5'])
                ->addText($colonna, ['bold' => true, 'size' => 9]);
        }
        foreach ($righe as $riga) {
            $tabella->addRow();
            foreach ($riga as $i => $valore) {
                $tabella->addCell((int) ($larghezza * [12, 20, 68][$i] / 100))->addText(htmlspecialchars((string) $valore), ['size' => 9]);
            }
        }
    }

    /**
     * La tabella delle revisioni in copertina: la storia del documento fino a
     * questa emissione, o la bozza se non è emesso.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function righeRevisioni(array $documento): array
    {
        $revisione = $documento['revisione'];

        $bozza = ['—', date('d/m/Y', strtotime($documento['composto_il'])), 'Bozza non emessa'];

        if ($revisione === null) {
            return [$bozza, ...self::righe($documento['emesse'] ?? [])];
        }

        return self::righe([...($revisione['storia'] ?? []), $revisione]);
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private static function righe(array $revisioni): array
    {
        return collect($revisioni)
            ->sortByDesc('numero')
            ->map(fn ($r) => [(string) $r['numero'], date('d/m/Y', strtotime($r['data'])), (string) ($r['motivo'] ?? '')])
            ->values()->all();
    }
}

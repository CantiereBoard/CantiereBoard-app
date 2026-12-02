<?php

namespace App\Http\Controllers;

use App\Models\Gantt;
use App\Models\Lavorazione;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Il cronoprogramma in PDF: una tabella delle lavorazioni e il diagramma a
 * fogli, con il cartiglio su ogni pagina.
 *
 * **Il diagramma lo disegna il browser, il resto il server**, come per il PDF
 * degli appunti sulle tavole. L'SVG del diagramma esiste già (`ganttImmagine.js`)
 * ed è lo stesso dell'esportazione in immagine: rifarlo qui in PHP vorrebbe dire
 * un terzo disegno degli stessi dati da tenere allineato agli altri due. Il
 * server ha invece quello che al browser manca o che deve valere per tutti: il
 * nome dello studio, il cartiglio, la tabella, la numerazione delle pagine.
 *
 * L'SVG entra nella pagina **come vettore**, non come fotografia: dompdf lo
 * disegna con le sue forme e i suoi testi, e il foglio si stampa nitido a
 * qualunque ingrandimento. Per lo stesso motivo il contenuto si controlla: è
 * un file che arriva dal browser e che una libreria interpreta, e si ammettono
 * solo forme e testo — niente riferimenti esterni, niente dichiarazioni, niente
 * script.
 */
class StampaGanttController extends Controller
{
    /** Formati di carta e orientamento: sempre orizzontale, il tempo corre in larghezza. */
    private const CARTE = ['a3', 'a4'];

    /**
     * Dove va la legenda delle imprese: in piede a ogni pagina (com'è sempre
     * stata, e resta il default per chi non lo dice), su una pagina sua in
     * coda — da stampare a parte e appendere accanto ai fogli — o da nessuna
     * parte.
     */
    private const LEGENDE = ['piede', 'pagina', 'nessuna'];

    /** Il peso complessivo dei fogli, in byte. */
    private const SVG_MASSIMO = 30_000_000;

    public function stampa(Request $request, Gantt $gantt): Response
    {
        abort_unless($gantt->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');

        $data = $request->validate([
            'carta' => ['required', 'in:'.implode(',', self::CARTE)],
            'tabella' => ['boolean'],
            // Logo, nome e sottotitolo dello studio nel cartiglio, e la riga
            // «stampato il … da …»: di serie ci sono, chi non le dice le trova.
            'intestazione' => ['boolean'],
            'firma_stampa' => ['boolean'],
            'legenda' => ['nullable', 'in:'.implode(',', self::LEGENDE)],
            // I fogli segnano le interferenze: la legenda deve dire cos'è il
            // rettangolo rosso, o chi riceve il foglio lo legge come un errore.
            'interferenze' => ['boolean'],
            // Un cronoprogramma di tre anni con cento righe fa una trentina di
            // fogli: duecento sono già un tetto che nessun cantiere tocca, e
            // fermano una richiesta che punti a riempire la memoria del PHP.
            'fogli' => ['present', 'array', 'max:200'],
            'fogli.*.svg' => ['required', 'string', 'max:2000000', 'starts_with:<svg'],
            'fogli.*.etichetta' => ['required', 'string', 'max:160'],
            'fogli.*.larghezza_mm' => ['required', 'numeric', 'min:10', 'max:420'],
        ]);

        // Il tetto di ogni foglio da solo lascia passare duecento fogli da 2 MB:
        // 400 MB di SVG dati a dompdf. Trenta fogli veri stanno larghi in 30 MB.
        if (array_sum(array_map(fn ($f) => strlen($f['svg']), $data['fogli'])) > self::SVG_MASSIMO) {
            throw ValidationException::withMessages([
                'fogli' => ['Il diagramma è troppo grande per un PDF: prova con meno righe o con il foglio A3.'],
            ]);
        }

        foreach ($data['fogli'] as $i => $foglio) {
            if (! $this->svgInnocuo($foglio['svg'])) {
                throw ValidationException::withMessages([
                    "fogli.{$i}.svg" => ['Il diagramma contiene qualcosa che non è un disegno.'],
                ]);
            }
        }

        $cantiere = $gantt->cantiere;
        $lavorazioni = $gantt->lavorazioni()->with('assegnatario')->get();
        $colori = $cantiere->coloriAssegnatari();
        $relativa = $gantt->scala === Gantt::SCALA_RELATIVA;

        $pdf = Pdf::loadView('pdf.gantt', [
            'gantt' => $gantt,
            'cantiere' => $cantiere,
            // Lo studio, o il proprietario se il cantiere è personale: lo
            // decide il cantiere e non chi stampa. Vedi `Cantiere::intestazione()`.
            'studio' => $cantiere->intestazione(),
            'righe' => ($data['tabella'] ?? true) ? $this->righe($gantt, $lavorazioni) : [],
            'legenda' => ($data['legenda'] ?? 'piede') === 'nessuna' ? [] : $this->legenda($lavorazioni, $colori, $data['interferenze'] ?? false),
            'legendaAParte' => ($data['legenda'] ?? 'piede') === 'pagina',
            'fogli' => array_map(fn (array $f) => [
                'immagine' => 'data:image/svg+xml;base64,'.base64_encode($f['svg']),
                'etichetta' => $f['etichetta'],
                'larghezza' => (float) $f['larghezza_mm'],
            ], $data['fogli']),
            'relativa' => $relativa,
            'intestazione' => $data['intestazione'] ?? true,
            'firmaStampa' => $data['firma_stampa'] ?? true,
            'utente' => $request->user(),
            'quando' => now(),
            'carta' => $data['carta'],
        ])->setPaper($data['carta'], 'landscape');

        // La numerazione va scritta dopo l'impaginazione: prima nessuno sa
        // quante pagine verranno.
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(
            $canvas->get_width() - 110,
            $canvas->get_height() - 24,
            'Pagina {PAGE_NUM} di {PAGE_COUNT}',
            $font,
            8,
            [0.42, 0.47, 0.52],
        );

        $nome = trim(preg_replace('~[\\\\/:*?"<>|]+~', '', "{$cantiere->nome} - cronoprogramma {$gantt->nome}"));

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.addcslashes($nome, '"\\').'.pdf"',
        ]);
    }

    /**
     * Solo forme e testo.
     *
     * Non è un sanitizzatore — non serve, l'SVG che si accetta è quello che il
     * nostro codice produce — ma un elenco di cose che lì dentro non ci sono
     * mai: se compaiono, il file non viene da noi. Niente `DOCTYPE` o entità
     * (che un parser XML espanderebbe), niente immagini o collegamenti (che
     * dompdf andrebbe a cercare), niente script né contenuti HTML incorporati.
     */
    private function svgInnocuo(string $svg): bool
    {
        return ! preg_match('/<!|<\?|<image|<script|<foreignObject|<use|href|url\s*\(|@import/i', $svg);
    }

    /**
     * La tabella che apre il documento: si legge anche quando il diagramma è
     * enorme, ed è quella che un'impresa consulta per sapere quando tocca a lei.
     *
     * Nello stesso ordine del diagramma, con le sotto-lavorazioni sotto il padre.
     *
     * @return list<array<string, mixed>>
     */
    private function righe(Gantt $gantt, $lavorazioni): array
    {
        $perPadre = $lavorazioni->groupBy('parent_id');
        $righe = [];
        $numero = 0;

        foreach ($lavorazioni->whereNull('parent_id') as $l) {
            $righe[] = $this->riga($gantt, $l, (string) ++$numero, 0);

            foreach ($perPadre->get($l->id, collect())->values() as $i => $figlia) {
                $righe[] = $this->riga($gantt, $figlia, $numero.'.'.($i + 1), 1);
            }
        }

        return $righe;
    }

    /** @return array<string, mixed> */
    private function riga(Gantt $gantt, Lavorazione $l, string $numero, int $livello): array
    {
        return [
            'numero' => $numero,
            'livello' => $livello,
            'nome' => $l->nome,
            'milestone' => $l->isMilestone(),
            'assegnatario' => $l->assegnatario?->etichetta(),
            'inizio' => $this->quando($gantt, $l->data_inizio),
            'fine' => $l->isMilestone() ? null : $this->quando($gantt, $l->data_fine),
            'giorni' => $l->isMilestone() ? null : $l->giorniLavorati(),
            'interruzioni' => array_map(
                fn (array $p) => $this->quando($gantt, $p['dal']).' – '.$this->quando($gantt, $p['al'])
                    .($p['nome'] === null ? '' : ", poi «{$p['nome']}»"),
                $l->interruzioniDate(),
            ),
            // Il nome del primo pezzo, prima delle pause: vuoto se non è
            // interrotta, o se il primo pezzo un nome suo non ce l'ha.
            'primo_tratto' => $l->tratti()[0]['nome'] ?? null,
            'avanzamento' => $l->avanzamento,
            'confermata' => $l->confermata,
        ];
    }

    /** Una data come la mostra il diagramma: vera, o «G. 12» nella scala relativa. */
    private function quando(Gantt $gantt, $data): ?string
    {
        if ($data === null) {
            return null;
        }

        if ($gantt->scala === Gantt::SCALA_RELATIVA) {
            return $gantt->data_zero === null
                ? '—'
                : 'G. '.((int) $gantt->data_zero->diffInDays($data) + 1);
        }

        return $data->format('d/m/Y');
    }

    /**
     * Chi fa cosa, con il suo colore: senza, un foglio stampato in bianco e
     * nero si legge ancora, uno a colori senza legenda no.
     *
     * In coda, se i fogli le segnano, la voce delle interferenze: un quadrato
     * vuoto, perché sul diagramma il rettangolo si disegna attorno alle barre.
     * Lo stesso rosso e la stessa parola dell'immagine (`VOCE_INTERFERENZE`).
     *
     * @return list<array{nome: string, colore: string, contorno?: bool}>
     */
    private function legenda($lavorazioni, array $colori, bool $interferenze = false): array
    {
        $voci = $lavorazioni
            ->filter(fn (Lavorazione $l) => $l->assegnatario !== null)
            ->map(fn (Lavorazione $l) => [
                'nome' => $l->assegnatario->etichetta(),
                'colore' => $colori["{$l->assegnatario_type}:{$l->assegnatario_id}"] ?? $l->assegnatario->colore ?? '#7a8794',
            ])
            ->unique('nome')
            ->sortBy('nome')
            ->values()
            ->all();

        if ($interferenze) {
            $voci[] = ['nome' => 'Lavorazioni contemporanee (interferenze)', 'colore' => '#d62828', 'contorno' => true];
        }

        return $voci;
    }
}

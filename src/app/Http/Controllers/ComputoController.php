<?php

namespace App\Http\Controllers;

use App\Models\Gantt;
use App\Services\ComputoMetrico;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Il computo metrico che entra e che esce.
 *
 * L'importazione è in **due passi** e non uno, di proposito: il primo legge il
 * file e mostra cosa ha capito, il secondo scrive. In mezzo c'è la domanda che
 * il sistema non può decidere da solo — a quale impresa in anagrafica
 * corrisponde «Rossi srl» scritto nel file.
 *
 * Il file viene mandato **due volte**, una per passo. Costa una rilettura e
 * compra una cosa che vale di più: il server è l'unico a interpretare il
 * contenuto. Rimandare indietro le righe già lette e riprenderle per buone
 * significherebbe accettare che qualcuno le cambi per strada.
 */
class ComputoController extends Controller
{
    /** Un computo è un elenco di voci, non un archivio: 2 MB sono già tanti. */
    private const REGOLE_FILE = ['required', 'file', 'max:2048', 'mimes:csv,txt'];

    public function __construct(private readonly ComputoMetrico $computo) {}

    /**
     * Primo passo: cosa c'è nel file, e quali nomi vanno abbinati.
     */
    public function anteprima(Request $request, Gantt $gantt): JsonResponse
    {
        $this->suo($request, $gantt);
        $this->modificabile($request, $gantt);
        $request->validate(['file' => self::REGOLE_FILE]);

        $letto = $this->computo->leggi($request->file('file'));

        return response()->json([
            'righe' => $letto['righe'],
            'problemi' => $letto['problemi'],
            // Quali colonne ha riconosciuto: chi ha sbagliato intestazione lo
            // scopre qui, non dopo aver importato duecento voci senza costo.
            'colonne' => array_keys($letto['colonne']),
            'nomi' => $this->computo->nomiDaAbbinare($letto['righe'], $gantt->cantiere),
            'anagrafiche' => $this->computo->anagraficheDisponibili($gantt->cantiere),
        ]);
    }

    /**
     * Secondo passo: scrive.
     *
     * Tutto dentro una transazione: un computo importato a metà è peggio di un
     * computo non importato, perché nessuno sa dove si è fermato.
     */
    public function importa(Request $request, Gantt $gantt): JsonResponse
    {
        $this->suo($request, $gantt);
        $this->modificabile($request, $gantt);

        $dati = $request->validate([
            'file' => self::REGOLE_FILE,
            // nome nel file => 'impresa:12' | 'artigiano:3' | 'nuova-impresa'
            //                | 'nuovo-artigiano' | 'da-definire' | 'ignora'
            'abbinamenti' => ['array'],
            'abbinamenti.*' => ['string', 'max:80'],
        ]);

        $letto = $this->computo->leggi($request->file('file'));

        if ($letto['righe'] === []) {
            return response()->json([
                'messaggio' => 'Non ho trovato nessuna lavorazione da importare.',
                'problemi' => $letto['problemi'],
            ], 422);
        }

        $esito = DB::transaction(fn () => $this->computo->importa(
            $gantt,
            $letto['righe'],
            $dati['abbinamenti'] ?? [],
        ));

        return response()->json($esito + ['problemi' => $letto['problemi']]);
    }

    /** Il computo del diagramma, nello stesso formato che si può reimportare. */
    public function esporta(Request $request, Gantt $gantt): StreamedResponse
    {
        $this->suo($request, $gantt);

        $contenuto = $this->computo->esporta($gantt);

        return response()->streamDownload(
            fn () => print($contenuto),
            $this->computo->nomeFile($gantt),
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /** Importare un computo scrive lavorazioni: serve il permesso sulla pianificazione. */
    private function modificabile(Request $request, Gantt $gantt): void
    {
        abort_unless($gantt->userCanWrite($request->user()), 403, 'Non puoi modificare la pianificazione di questo cantiere: chiedi al proprietario il permesso.');
    }

    private function suo(Request $request, Gantt $gantt): void
    {
        abort_unless($gantt->cantiere?->isVisibleTo($request->user()), 403, 'Diagramma non accessibile.');
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Services\TestoDocumento;
use Illuminate\Console\Command;

/**
 * Legge il testo dei documenti che non sono ancora stati letti.
 *
 * Al caricamento il testo si legge subito (`DocumentController::store`), ma
 * restano indietro tre gruppi: i documenti caricati prima che la lettura
 * esistesse, quelli caricati mentre il server non aveva `pdftotext`, e quelli
 * troppo lunghi da leggere dentro la richiesta. Gira ogni ora: il primo giro
 * dopo il rilascio si porta in pari da solo.
 *
 * Senza scope sul tenant: è il server che lavora, per tutti gli studi.
 */
class DocumentiEstraiTesto extends Command
{
    protected $signature = 'documenti:estrai-testo
        {--tutti : rilegge anche i documenti già letti}';

    protected $description = 'Estrae il testo dei PDF caricati, per poterci cercare dentro';

    /** Qui il tempo non lo misura nginx: un PDF enorme può prenderselo. */
    private const TIMEOUT = 120;

    public function handle(TestoDocumento $testo): int
    {
        if (! $testo->disponibile()) {
            $this->warn('pdftotext non è installato su questa macchina: nessun documento letto.');

            return self::SUCCESS;
        }

        $query = Document::withoutGlobalScopes()->select(['id', 'file_path']);

        if (! $this->option('tutti')) {
            $query->whereNull('testo');
        }

        $letti = 0;
        $rimasti = 0;

        // A blocchi per id: il testo appena salvato toglie le righe dalla
        // condizione, e un `chunk` a pagine ne salterebbe metà.
        $query->chunkById(100, function ($documenti) use ($testo, &$letti, &$rimasti) {
            foreach ($documenti as $documento) {
                $testo->estrai($documento, self::TIMEOUT) ? $letti++ : $rimasti++;
            }
        });

        $this->info("Documenti letti: {$letti}.".($rimasti ? " Da riprendere: {$rimasti}." : ''));

        return self::SUCCESS;
    }
}

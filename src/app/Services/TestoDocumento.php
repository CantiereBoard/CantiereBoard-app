<?php

namespace App\Services;

use App\Models\Document;
use App\Support\ProgrammaEsterno;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Il testo dentro un documento caricato, per poterlo cercare.
 *
 * Lo legge `pdftotext` (Poppler), chiamato come programma esterno per la stessa
 * ragione di licenza di `dwg2dxf`: vedi `config/documenti.php`.
 *
 * Solo i PDF con del testo dentro. Una scansione è un'immagine, e leggerla
 * vorrebbe dire un OCR — un altro programma, lento, che sbaglia proprio i nomi
 * e i numeri che uno cerca. Quei documenti restano trovabili per nome.
 *
 * Il risultato va in `documents.testo`: nullo finché non è stato letto, vuoto
 * se è stato letto e non c'era niente (vedi la migrazione che l'ha aggiunta).
 */
class TestoDocumento
{
    /**
     * Fin dove si tiene. Un capitolato di mille pagine sono qualche milione di
     * caratteri; oltre, la ricerca diventa lenta per tutti e quello che si
     * perde in fondo non vale il prezzo.
     */
    private const MASSIMO = 3_000_000;

    /**
     * Quanto si legge dall'uscita di pdftotext prima di fermarlo, in byte.
     * Il quadruplo del tetto: il testo grezzo ha a capo e spazi in fila che
     * `pulisci()` poi stringe. Senza un tetto qui, un PDF piccolo con flussi
     * che si espandono in centinaia di MB di testo riempiva la memoria del PHP
     * prima ancora di arrivare al taglio.
     */
    private const GREZZO_MASSIMO = 12_000_000;

    /** Oltre, il testo supererebbe comunque MASSIMO: non vale leggerle. */
    private const PAGINE_MASSIME = 3000;

    /**
     * Legge il testo del documento e lo salva.
     *
     * Non lancia mai: chi la chiama sta caricando un documento, e un PDF che
     * non si lascia leggere non è una ragione per rifiutarlo.
     *
     * @param  int|null  $timeout  secondi; null vuol dire quelli della
     *                             configurazione, pensati per il caricamento
     * @return bool false se il documento resta da leggere — manca il lettore,
     *              o ci ha messo troppo — e va ripreso più tardi
     */
    public function estrai(Document $documento, ?int $timeout = null): bool
    {
        $percorso = $documento->file_path
            ? Storage::disk('public')->path($documento->file_path)
            : null;

        if ($percorso === null || ! is_file($percorso) || ! $this->eUnPdf($percorso)) {
            $this->salva($documento, '');

            return true;
        }

        $binario = $this->percorsoBinario();

        if ($binario === null) {
            return false;
        }

        // `-` scrive sul flusso d'uscita invece che in un file accanto al PDF;
        // `-nopgbrk` toglie il carattere di salto pagina, che altrimenti
        // spezzerebbe a metà una frase che va a cavallo di due pagine.
        $secondi = (int) ($timeout ?? config('documenti.timeout', 20));
        $processo = ProgrammaEsterno::processo(
            [$binario, '-q', '-enc', 'UTF-8', '-nopgbrk', '-l', (string) self::PAGINE_MASSIME, $percorso, '-'],
            memoriaMb: (int) config('documenti.memoria_mb', 1024),
            // Scrive sul flusso d'uscita, non su file: il limite è solo una
            // rete se un giorno qualcuno togliesse il `-`.
            fileMb: 64,
            cpuSecondi: $secondi + 5,
        );
        $processo->setTimeout((float) $secondi);

        // A pezzi, e non con run(): run() tiene tutta l'uscita in memoria.
        $grezzo = '';
        $troncato = false;

        try {
            $processo->start();

            foreach ($processo->getIterator(Process::ITER_SKIP_ERR) as $pezzo) {
                $grezzo .= $pezzo;

                if (strlen($grezzo) > self::GREZZO_MASSIMO) {
                    $troncato = true;
                    break;
                }
            }

            $troncato ? $processo->stop(0) : $processo->wait();
        } catch (ProcessTimedOutException) {
            // Al caricamento si riprova dopo, con più tempo; dal comando
            // pianificato, che il tempo l'ha già avuto, ci si arrende.
            if ($timeout === null) {
                return false;
            }

            Log::warning("[testo] il documento {$documento->id} non si legge in {$timeout} secondi");
            $this->salva($documento, '');

            return true;
        }

        // Un PDF cifrato o rovinato fa uscire pdftotext con un errore: non
        // c'è niente da cercare, e riprovarlo darebbe lo stesso risultato.
        // Fermato perché troppo lungo non è un errore: si tiene l'inizio.
        $this->salva($documento, $troncato || $processo->isSuccessful() ? $this->pulisci($grezzo) : '');

        return true;
    }

    /** Se questa macchina sa leggere i PDF. */
    public function disponibile(): bool
    {
        return $this->percorsoBinario() !== null;
    }

    /**
     * Si guarda il file e non il tipo dichiarato: il tipo lo dice il browser
     * di chi carica, e certi telefoni mandano un PDF come
     * `application/octet-stream`.
     */
    private function eUnPdf(string $percorso): bool
    {
        $file = @fopen($percorso, 'rb');

        if ($file === false) {
            return false;
        }

        $inizio = (string) fread($file, 1024);
        fclose($file);

        return str_contains($inizio, '%PDF-');
    }

    /**
     * Tutto su una riga, con uno spazio solo fra le parole.
     *
     * Il testo si cerca, non si legge: un PDF va a capo dove capita, e «Mario
     * Rossi» spezzato su due righe deve trovarsi lo stesso. I caratteri di
     * controllo e le sequenze non UTF-8 se ne vanno, perché il database li
     * rifiuterebbe con tutta la riga.
     */
    private function pulisci(string $testo): string
    {
        $testo = mb_scrub($testo, 'UTF-8');
        $testo = preg_replace('~[\p{Cc}\p{Z}\s]+~u', ' ', $testo) ?? '';

        return mb_substr(trim($testo), 0, self::MASSIMO);
    }

    /**
     * Senza toccare `updated_at` e senza eventi: leggere il testo non è una
     * modifica del documento, e chi guarda quando è stato cambiato non deve
     * vederlo «aggiornato» dal giro notturno.
     */
    private function salva(Document $documento, string $testo): void
    {
        $documento->timestamps = false;
        $documento->forceFill(['testo' => $testo])->saveQuietly();
        $documento->timestamps = true;
    }

    /** Come per `dwg2dxf`: un percorso assoluto, o un nome da cercare nel PATH. */
    private function percorsoBinario(): ?string
    {
        $configurato = (string) config('documenti.pdftotext', 'pdftotext');

        if ($configurato === '') {
            return null;
        }

        if (str_contains($configurato, '/')) {
            return is_executable($configurato) ? $configurato : null;
        }

        $ricerca = new Process(['which', $configurato]);
        $ricerca->run();

        $percorso = trim($ricerca->getOutput());

        return $ricerca->isSuccessful() && $percorso !== '' ? $percorso : null;
    }
}

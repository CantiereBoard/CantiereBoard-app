<?php

namespace App\Services;

use App\Support\ProgrammaEsterno;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Da DWG a DXF, attraverso GNU LibreDWG.
 *
 * DWG è il formato nativo di AutoCAD, proprietario e non documentato: nel
 * browser non si legge, e l'unica implementazione libera che sappia aprirlo è
 * LibreDWG. Il passaggio obbligato è quindi DWG → DXF → visualizzatore.
 *
 * LibreDWG viene chiamata come **programma esterno** e non collegata al codice.
 * È una scelta di licenza prima ancora che di architettura: LibreDWG è GPL-3.0,
 * e un processo separato è aggregazione — quello che CantiereBoard può
 * concedere in licenza commerciale non cambia. Una build WebAssembly della
 * stessa libreria dentro il bundle JavaScript sarebbe invece un collegamento,
 * e si porterebbe dietro la GPL.
 *
 * Il binario può non esserci: è un'installazione facoltativa, e senza di lui il
 * modulo continua a funzionare con i DXF. Per questo `disponibile()` esiste ed è
 * chiamata prima di accettare un caricamento.
 */
class ConversioneDwg
{
    /**
     * C'è un convertitore su questa macchina?
     *
     * Il risultato non viene tenuto in cache: è una domanda che si fa una volta
     * per caricamento, e una cache renderebbe necessario svuotarla dopo aver
     * installato il binario — cioè proprio nel momento in cui uno si aspetta
     * che le cose comincino a funzionare.
     */
    public function disponibile(): bool
    {
        return $this->percorsoBinario() !== null;
    }

    /**
     * Converte un DWG nel DXF corrispondente.
     *
     * @param  string  $dwg  percorso assoluto del file da leggere
     * @param  string  $dxf  percorso assoluto del file da scrivere
     *
     * @throws RuntimeException se il convertitore manca, scade il tempo o il
     *                          disegno non è leggibile
     */
    public function converti(string $dwg, string $dxf): void
    {
        $binario = $this->percorsoBinario();

        if ($binario === null) {
            throw new RuntimeException(
                'Questo server non ha il convertitore DWG. Esporta il disegno in DXF dal tuo CAD e carica quello.'
            );
        }

        // -y sovrascrive: il file di destinazione è un temporaneo che potrebbe
        // essere avanzato da un tentativo precedente, e senza questo LibreDWG
        // si rifiuterebbe di scriverci sopra.
        //
        // Con i limiti di ProgrammaEsterno: il DWG arriva da chi lo carica, e
        // LibreDWG ha già avuto la sua parte di errori di memoria sui file
        // costruiti apposta.
        $timeout = (int) config('disegni.timeout', 55);
        $processo = ProgrammaEsterno::processo(
            [$binario, '-y', '-o', $dxf, $dwg],
            memoriaMb: (int) config('disegni.memoria_mb', 2048),
            fileMb: (int) config('disegni.dxf_massimo_mb', 1024),
            cpuSecondi: $timeout + 5,
        );
        $processo->setTimeout((float) $timeout);

        try {
            $processo->run();
        } catch (ProcessTimedOutException) {
            $this->togli($dxf);

            throw new RuntimeException(
                'La conversione del disegno ha superato il tempo massimo. Prova a caricarlo già in DXF.'
            );
        }

        // LibreDWG esce con 1 solo per gli errori critici: sui disegni che
        // legge a metà — un oggetto recente che non conosce, una sezione
        // corrotta — esce con 0 e scrive comunque un DXF utilizzabile. Fidarsi
        // del codice di uscita è quindi giusto: essere più severi vorrebbe dire
        // rifiutare disegni che si vedono benissimo.
        if (! $processo->isSuccessful()) {
            $this->togli($dxf);

            throw new RuntimeException($this->spiegazione($processo));
        }

        // Un'uscita pulita senza file scritto non dovrebbe capitare, ma se
        // capita è meglio dirlo qui che lasciare a valle un DXF vuoto da
        // interpretare.
        if (! is_file($dxf) || filesize($dxf) === 0) {
            $this->togli($dxf);

            throw new RuntimeException('La conversione non ha prodotto nessun disegno leggibile.');
        }
    }

    /**
     * Il DXF lasciato a metà da una conversione fallita. Fermata dal limite
     * sulla grandezza dei file può pesare un giga, e non tutti i chiamanti lo
     * cancellano quando arriva l'eccezione: se ne occupa chi l'ha scritto.
     */
    private function togli(string $dxf): void
    {
        if (is_file($dxf)) {
            @unlink($dxf);
        }
    }

    /**
     * Il percorso del binario, oppure null se non è raggiungibile.
     *
     * La configurazione può contenere un percorso assoluto (installazione
     * fuori standard) o il solo nome, da cercare nel PATH.
     */
    protected function percorsoBinario(): ?string
    {
        $configurato = (string) config('disegni.dwg2dxf', 'dwg2dxf');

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

    /**
     * Il messaggio da mostrare a chi ha caricato il disegno.
     *
     * L'errore di LibreDWG («READ ERROR 0x…») non dice niente a un tecnico di
     * cantiere, ma la causa è quasi sempre la stessa e ha un rimedio pratico:
     * salvare da CAD in una versione più vecchia, o esportare in DXF.
     */
    protected function spiegazione(Process $processo): string
    {
        $dettaglio = trim($processo->getErrorOutput());

        $messaggio = 'Non riesco a leggere questo DWG.';

        if (str_contains($dettaglio, 'READ ERROR')) {
            $messaggio .= ' Può essere salvato in una versione di AutoCAD troppo recente:'
                .' riprova salvandolo come DWG 2018 o più vecchio, oppure esportalo in DXF.';
        }

        return $messaggio;
    }
}

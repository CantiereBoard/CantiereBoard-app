<?php

namespace App\Services;

use RuntimeException;

/**
 * I tratteggi troppo fitti diventano riempimenti pieni.
 *
 * ## Il problema, misurato
 *
 * Una tavola di 2 950 entità — piccola — ci metteva **settantadue secondi** ad
 * aprirsi, e il tempo era tutto nella costruzione della scena. Togliendo un
 * tipo di entità alla volta è venuto fuori che gli 81 tratteggi valevano
 * 67 secondi su 67: senza di loro la stessa tavola si costruiva in un decimo
 * di secondo.
 *
 * I colpevoli erano tratteggi con motivo `CONCRETE3` a **scala 0,003**.
 * `CONCRETE3` è fatto di 304 righe di motivo, e a quella scala il passo fra
 * una riga e l'altra diventa 0,00015 unità di disegno: il visualizzatore si
 * mette a generare **oltre un milione di segmenti per un solo tratteggio**.
 *
 * ## Perché renderli pieni non è una resa
 *
 * A quella densità le righe cadono a frazioni di pixel l'una dall'altra: quello
 * che si vede è **già** una macchia piena. Confrontando le due rese della stessa
 * tavola, 45 pixel su 525 096 risultano diversi — lo 0,009%. Si spendevano
 * settanta secondi per disegnare qualcosa di indistinguibile da un riempimento.
 *
 * La soglia è alta di proposito: un tratteggio normale — `ANSI31` a scala 1 su
 * un muro — ne produce qualche centinaio di righe e non viene toccato. Ci
 * cascano solo i casi in cui la scala del motivo è sbagliata di ordini di
 * grandezza, che nascono da un disegno impostato in metri con i motivi pensati
 * per i millimetri.
 *
 * ## Cosa non si tocca
 *
 * Si riscrive **solo il file derivato**, quello che il browser legge. Il DWG o
 * il DXF caricato resta byte per byte quello che è: chi lo riscarica per
 * aprirlo in CAD si ritrova i suoi tratteggi veri. È la stessa distinzione per
 * cui i livelli congelati vengono scongelati qui e non là — vedi
 * `TabellaLayerDxf`.
 */
class TratteggiDxf
{
    /**
     * Oltre quante righe un tratteggio diventa pieno.
     *
     * Ventimila righe su un contorno grande quanto lo schermo vogliono dire una
     * riga ogni frazione di pixel: da lì in su non c'è più un motivo da vedere,
     * c'è una campitura. Sotto, il motivo si riconosce e va lasciato stare.
     */
    protected const MASSIMO_RIGHE = 20000;

    /** Codici di gruppo dentro un record HATCH. */
    protected const CODICE_SOTTOCLASSE = '100';
    protected const CODICE_PIENO = '70';
    protected const CODICE_SCALA = '41';
    protected const CODICE_PASSO_X = '45';
    protected const CODICE_PASSO_Y = '46';
    protected const CODICE_X = '10';
    protected const CODICE_Y = '20';
    protected const CODICE_Z = '30';
    protected const CODICE_RAGGIO = '40';

    /**
     * Copia un DXF rendendo pieni i tratteggi troppo fitti.
     *
     * @return int quanti ne sono stati cambiati
     *
     * @throws RuntimeException se i file non si aprono
     */
    public function normalizza(string $origine, string $destinazione): int
    {
        $in = @fopen($origine, 'rb');
        $out = @fopen($destinazione, 'wb');

        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }

            throw new RuntimeException('Non riesco a riscrivere il disegno.');
        }

        try {
            return $this->percorri($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Il file si attraversa a coppie di righe, come in `TabellaLayerDxf`.
     *
     * La differenza è che un tratteggio **non si può decidere mentre lo si
     * legge**: la scala sta in fondo all'entità, dopo il contorno, e il numero
     * di righe si sa solo avendo tutt'e due. Quindi le entità HATCH si mettono
     * da parte per intero e si scrivono alla fine; tutto il resto passa dritto,
     * riga per riga, senza occupare memoria.
     *
     * @param  resource  $in
     * @param  resource  $out
     */
    protected function percorri($in, $out): int
    {
        $cambiati = 0;

        /** @var list<array{0: string, 1: string}>|null $tratteggio righe messe da parte */
        $tratteggio = null;

        while (($rigaCodice = fgets($in)) !== false) {
            $rigaValore = fgets($in);

            // Coppia spaiata: il file finisce a metà. Si ricopia quel che c'è.
            if ($rigaValore === false) {
                $cambiati += $this->scarica($out, $tratteggio);
                $tratteggio = null;
                fwrite($out, $rigaCodice);
                break;
            }

            $codice = trim($rigaCodice);
            $valore = trim($rigaValore);

            // Qualunque record nuovo chiude quello aperto: è il momento in cui
            // di un tratteggio si sa tutto.
            if ($codice === '0') {
                $cambiati += $this->scarica($out, $tratteggio);
                $tratteggio = $valore === 'HATCH' ? [] : null;
            }

            if ($tratteggio !== null) {
                $tratteggio[] = [$rigaCodice, $rigaValore];

                continue;
            }

            fwrite($out, $rigaCodice);
            fwrite($out, $rigaValore);
        }

        $cambiati += $this->scarica($out, $tratteggio);

        return $cambiati;
    }

    /**
     * Scrive un tratteggio messo da parte, pieno se era troppo fitto.
     *
     * @param  resource  $out
     * @param  list<array{0: string, 1: string}>|null  $tratteggio
     * @return int 1 se è stato reso pieno
     */
    protected function scarica($out, ?array $tratteggio): int
    {
        if ($tratteggio === null) {
            return 0;
        }

        $daRiempire = $this->troppoFitto($tratteggio);
        $fatto = false;

        foreach ($tratteggio as [$rigaCodice, $rigaValore]) {
            // Il primo `70` dopo la sottoclasse è il flag «riempimento pieno».
            // Si cambia solo quello: i `70` che vengono dopo appartengono ad
            // altri record, e toccarli cambierebbe il disegno.
            if ($daRiempire && ! $fatto && trim($rigaCodice) === self::CODICE_PIENO) {
                fwrite($out, $rigaCodice);
                fwrite($out, $this->conValore($rigaValore, 1));
                $fatto = true;

                continue;
            }

            fwrite($out, $rigaCodice);
            fwrite($out, $rigaValore);
        }

        return $fatto ? 1 : 0;
    }

    /**
     * Quante righe produrrebbe questo tratteggio, e sono troppe?
     *
     * La stima è la stessa che fa il visualizzatore: per ogni riga di motivo,
     * quante volte il suo passo — moltiplicato per la scala — sta dentro
     * l'ingombro del contorno.
     *
     * @param  list<array{0: string, 1: string}>  $tratteggio
     */
    protected function troppoFitto(array $tratteggio): bool
    {
        $sottoclasseVista = false;
        $pieno = null;
        $scala = 1.0;
        $passi = [];
        $raggio = 0.0;

        $minX = $minY = INF;
        $maxX = $maxY = -INF;

        $ultime = count($tratteggio);

        for ($i = 0; $i < $ultime; $i++) {
            $codice = trim($tratteggio[$i][0]);
            $valore = trim($tratteggio[$i][1]);

            if ($codice === self::CODICE_SOTTOCLASSE) {
                $sottoclasseVista = $sottoclasseVista || $valore === 'AcDbHatch';

                continue;
            }

            if ($codice === self::CODICE_PIENO && $pieno === null && $sottoclasseVista) {
                $pieno = $valore === '1';

                // Già pieno: non c'è niente da fare, e nemmeno da calcolare.
                if ($pieno) {
                    return false;
                }

                continue;
            }

            if ($codice === self::CODICE_SCALA) {
                $scala = abs((float) $valore);

                continue;
            }

            if ($codice === self::CODICE_PASSO_X) {
                // Il passo fra due righe parallele del motivo: le due componenti
                // arrivano appaiate, 45 e subito dopo 46.
                $dx = (float) $valore;
                $dy = ($i + 1 < $ultime && trim($tratteggio[$i + 1][0]) === self::CODICE_PASSO_Y)
                    ? (float) trim($tratteggio[$i + 1][1])
                    : 0.0;

                $passo = sqrt($dx * $dx + $dy * $dy);

                if ($passo > 0) {
                    $passi[] = $passo;
                }

                continue;
            }

            if ($codice === self::CODICE_RAGGIO) {
                // I contorni ad arco danno solo il centro come 10/20: il raggio
                // allarga l'ingombro, e senza si sottovaluterebbe.
                $raggio = max($raggio, abs((float) $valore));

                continue;
            }

            if ($codice === self::CODICE_X
                && $i + 1 < $ultime
                && trim($tratteggio[$i + 1][0]) === self::CODICE_Y) {

                // Il punto di elevazione dell'entità ha anche la quota: non è un
                // vertice del contorno, e sta quasi sempre nell'origine — dove
                // il disegno non c'è.
                $conQuota = $i + 2 < $ultime && trim($tratteggio[$i + 2][0]) === self::CODICE_Z;

                if (! $conQuota) {
                    $x = (float) $valore;
                    $y = (float) trim($tratteggio[$i + 1][1]);

                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }

        if ($passi === [] || $scala <= 0 || $minX === INF) {
            return false;
        }

        $larghezza = ($maxX - $minX) + 2 * $raggio;
        $altezza = ($maxY - $minY) + 2 * $raggio;
        $diagonale = sqrt($larghezza * $larghezza + $altezza * $altezza);

        if ($diagonale <= 0) {
            return false;
        }

        $righe = 0.0;

        foreach ($passi as $passo) {
            $righe += $diagonale / ($passo * $scala);

            // Appena si sfonda si smette di contare: su un motivo da trecento
            // righe la somma diventa altrimenti un numero senza senso da
            // leggere in un log.
            if ($righe > self::MASSIMO_RIGHE) {
                return true;
            }
        }

        return false;
    }

    /**
     * La stessa riga con un valore diverso, conservando l'incolonnamento.
     *
     * Come in `TabellaLayerDxf`: un file che si continua a leggere con gli
     * stessi strumenti di prima è più facile da controllare.
     */
    protected function conValore(string $riga, int $nuovo): string
    {
        $corpo = rtrim($riga, "\r\n");
        $fine = substr($riga, strlen($corpo));

        return str_pad((string) $nuovo, strlen($corpo), ' ', STR_PAD_LEFT).($fine ?: "\n");
    }
}

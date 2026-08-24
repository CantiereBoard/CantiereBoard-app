<?php

namespace App\Services;

use RuntimeException;

/**
 * La tabella dei livelli di un DXF: si legge, e si riscrive tutta accesa.
 *
 * Il visualizzatore usato dal frontend costruisce la scena **saltando i livelli
 * congelati**: la loro geometria non entra proprio in memoria. In un CAD è
 * ragionevole — un livello congelato non viene rigenerato — ma qui vorrebbe
 * dire che «scongela» non può funzionare, perché non c'è niente da riaccendere
 * senza rileggere il file da capo.
 *
 * La soluzione è separare il disegno dal suo stato: il DXF derivato viene
 * scritto con tutti i livelli accesi e scongelati, e lo stato che avevano nel
 * file originale torna da qui e finisce nel database. All'apertura il
 * visualizzatore carica tutto e l'interfaccia applica lo stato: il disegno si
 * presenta come l'ha lasciato il progettista, ma ogni livello si può accendere.
 *
 * Attenzione al bit 2 di `70`. Vale «congelato nelle nuove finestre», che in
 * AutoCAD **non** nasconde niente nello spazio modello, ma la libreria che
 * legge il DXF lo tratta come un congelamento vero. Va spento anche quello,
 * altrimenti livelli perfettamente visibili in CAD sparirebbero qui — e come
 * stato non va registrato, perché non è quello che il progettista vede.
 */
class TabellaLayerDxf
{
    /** Il DXF binario comincia con questa firma. */
    protected const FIRMA_BINARIO = "AutoCAD Binary DXF";

    /** Codici di gruppo che ci interessano dentro un record LAYER. */
    protected const CODICE_NOME = '2';
    protected const CODICE_FLAG = '70';
    protected const CODICE_COLORE = '62';

    /**
     * `$INSUNITS` dice in che unità vanno letti i numeri del disegno.
     *
     * Ci sono solo quelle che si incontrano davvero in edilizia. Le altre — mils,
     * micropollici, anni luce (il DXF li prevede) — valgono null come il codice
     * 0 «senza unità»: meglio dire «unità di disegno» che scrivere una sigla che
     * non significa niente per chi la legge.
     */
    protected const UNITA = [
        1 => 'in',
        2 => 'ft',
        4 => 'mm',
        5 => 'cm',
        6 => 'm',
        7 => 'km',
        10 => 'yd',
    ];

    /** Bit di `70`: congelato, congelato nelle nuove finestre, bloccato. */
    protected const FLAG_CONGELATO = 1;
    protected const FLAG_CONGELATO_NUOVE_FINESTRE = 2;
    protected const FLAG_BLOCCATO = 4;

    /**
     * Copia un DXF accendendo e scongelando tutti i livelli, e restituisce
     * quello che c'era da sapere sul file: lo stato dei livelli e l'unità di
     * misura.
     *
     * Le due cose si leggono nella stessa passata perché il file si attraversa
     * comunque tutto, e riaprirlo per un solo numero dell'intestazione sarebbe
     * lavoro doppio su decine di megabyte.
     *
     * @return array{livelli: list<array{nome: string, colore: int, acceso: bool, congelato: bool, bloccato: bool}>, unita: ?string}
     *
     * @throws RuntimeException se il file non è un DXF testuale leggibile
     */
    public function normalizza(string $origine, string $destinazione): array
    {
        $this->assicuraTestuale($origine);

        $in = @fopen($origine, 'rb');
        $out = @fopen($destinazione, 'wb');

        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }

            throw new RuntimeException('Non riesco a leggere il disegno convertito.');
        }

        try {
            return $this->percorri($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Il DXF testuale è fatto di coppie di righe: il codice di gruppo e il suo
     * valore. Si scorre a coppie, si riscrive tutto identico e si interviene
     * solo dentro i record LAYER della tabella LAYER — gli stessi codici 62 e
     * 70 compaiono anche sulle entità e su altre tabelle, e toccarli lì
     * cambierebbe il disegno invece che la sua presentazione.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @return list<array<string, mixed>>
     */
    protected function percorri($in, $out): array
    {
        $livelli = [];

        $unita = null;          // l'unità dichiarata da $INSUNITS
        $attesaUnita = false;   // la prossima coppia porta il suo valore
        $sezione = null;        // la SECTION in cui ci troviamo
        $tabella = null;        // la TABLE in cui ci troviamo
        $attesa = null;         // 'sezione' o 'tabella': cosa dirà il prossimo codice 2
        $corrente = null;       // il record LAYER in costruzione

        while (($rigaCodice = fgets($in)) !== false) {
            $rigaValore = fgets($in);

            // Coppia spaiata: il file finisce a metà. Si ricopia quel che c'è e
            // ci si ferma — quel che si è già letto resta valido.
            if ($rigaValore === false) {
                fwrite($out, $rigaCodice);
                break;
            }

            $codice = trim($rigaCodice);
            // Il nome di un livello si prende com'è: gli spazi in mezzo sono
            // legittimi, e un nome ripulito non combacerebbe più con quello che
            // il visualizzatore conosce. La versione senza spazi ai bordi serve
            // alle parole chiave della struttura e ai numeri, dove non contano.
            $valore = rtrim($rigaValore, "\r\n");
            $valoreSecco = trim($valore);

            // Le variabili dell'intestazione arrivano in due coppie: prima il
            // nome con codice 9, poi il valore con il codice che gli compete.
            if ($attesaUnita) {
                $unita = self::UNITA[(int) $valoreSecco] ?? null;
                $attesaUnita = false;
            } elseif ($codice === '9' && $valoreSecco === '$INSUNITS') {
                $attesaUnita = true;
            }

            if ($codice === '0') {
                // Qualunque record nuovo chiude quello aperto.
                if ($corrente !== null) {
                    $livelli[] = $corrente;
                    $corrente = null;
                }

                // Dove siamo: SECTION e TABLE dichiarano il proprio nome nel
                // codice 2 che segue, quindi qui si prende nota di aspettarlo.
                if ($valoreSecco === 'SECTION') {
                    $attesa = 'sezione';
                } elseif ($valoreSecco === 'TABLE') {
                    $attesa = 'tabella';
                } elseif ($valoreSecco === 'ENDTAB') {
                    $tabella = null;
                } elseif ($valoreSecco === 'ENDSEC') {
                    $sezione = null;
                    $tabella = null;
                }

                if ($valoreSecco === 'LAYER' && $sezione === 'TABLES' && $tabella === 'LAYER') {
                    // Il colore 7 è il predefinito del DXF: bianco o nero
                    // secondo lo sfondo. Vale per i rari livelli senza codice 62.
                    $corrente = [
                        'nome' => '',
                        'colore' => 7,
                        'acceso' => true,
                        'congelato' => false,
                        'bloccato' => false,
                    ];
                }

                fwrite($out, $rigaCodice);
                fwrite($out, $rigaValore);

                continue;
            }

            if ($codice === self::CODICE_NOME) {
                if ($attesa === 'sezione') {
                    $sezione = $valoreSecco;
                    $attesa = null;
                } elseif ($attesa === 'tabella') {
                    $tabella = $valoreSecco;
                    $attesa = null;
                } elseif ($corrente !== null) {
                    $corrente['nome'] = $valore;
                }

                fwrite($out, $rigaCodice);
                fwrite($out, $rigaValore);

                continue;
            }

            if ($corrente !== null && $codice === self::CODICE_FLAG) {
                $flag = (int) $valoreSecco;

                $corrente['congelato'] = (bool) ($flag & self::FLAG_CONGELATO);
                $corrente['bloccato'] = (bool) ($flag & self::FLAG_BLOCCATO);

                $senzaGelo = $flag & ~(self::FLAG_CONGELATO | self::FLAG_CONGELATO_NUOVE_FINESTRE);

                fwrite($out, $rigaCodice);
                fwrite($out, $this->conValore($rigaValore, $senzaGelo));

                continue;
            }

            if ($corrente !== null && $codice === self::CODICE_COLORE) {
                $colore = (int) $valoreSecco;

                // Il DXF non ha un campo «spento»: lo dice il segno del colore.
                $corrente['acceso'] = $colore >= 0;
                $corrente['colore'] = abs($colore);

                fwrite($out, $rigaCodice);
                fwrite($out, $this->conValore($rigaValore, abs($colore)));

                continue;
            }

            fwrite($out, $rigaCodice);
            fwrite($out, $rigaValore);
        }

        if ($corrente !== null) {
            $livelli[] = $corrente;
        }

        return [
            // I livelli senza nome non esistono in un DXF valido; se ne salta
            // fuori uno è un record monco, e non c'è niente da accendere.
            'livelli' => array_values(array_filter($livelli, fn (array $l) => $l['nome'] !== '')),
            'unita' => $unita,
        ];
    }

    /**
     * La stessa riga con un valore diverso.
     *
     * L'allineamento si conserva perché i DXF scritti dai CAD incolonnano i
     * valori, e un file che si continua a leggere con gli stessi strumenti di
     * prima è più facile da controllare quando qualcosa non torna.
     */
    protected function conValore(string $riga, int $nuovo): string
    {
        $corpo = rtrim($riga, "\r\n");
        $fine = substr($riga, strlen($corpo));

        return str_pad((string) $nuovo, strlen($corpo), ' ', STR_PAD_LEFT).($fine ?: "\n");
    }

    /**
     * Il DXF esiste anche in forma binaria, e nessuno dei due lati di questa
     * catena lo legge: né questa funzione né il visualizzatore. È raro — lo
     * producono certe esportazioni automatiche — ma va detto con parole che
     * indichino il rimedio, perché il rimedio c'è ed è banale.
     */
    protected function assicuraTestuale(string $percorso): void
    {
        $inizio = @file_get_contents($percorso, false, null, 0, strlen(self::FIRMA_BINARIO));

        if ($inizio === false) {
            throw new RuntimeException('Non riesco a leggere il file del disegno.');
        }

        if ($inizio === self::FIRMA_BINARIO) {
            throw new RuntimeException(
                'Questo è un DXF binario, che il visualizzatore non legge.'
                .' Riesportalo dal tuo CAD scegliendo il DXF ASCII (o "DXF" senza specificare binario).'
            );
        }
    }
}

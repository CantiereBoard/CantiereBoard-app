<?php

namespace App\Services;

use App\Models\Lucido;
use RuntimeException;

/**
 * Scrive i fogli di appunti dentro un DXF, come layer veri.
 *
 * ## Perché si può fare senza far niente di complicato
 *
 * I tratti sono già salvati in **coordinate del disegno** — `lucidi.tratti` è
 * `[{colore, spessore, punti: [x, y, x, y, …]}]`, e quelle x e y sono le stesse
 * del CAD. Non c'è nessuna riproiezione da fare: ogni foglio diventa un
 * `LAYER`, ogni tratto una `LWPOLYLINE` su quel layer, e chi apre il file in
 * CAD si ritrova gli appunti accanto al disegno, con il loro interruttore.
 *
 * ## Perché non un DWG
 *
 * LibreDWG sa scrivere DWG, ma il suo stesso README dice che «write support
 * only works for earlier versions until r2004» e che `dxf2dwg` fa «r2000 only
 * so far». Un DWG del 2018 tornerebbe indietro di vent'anni di formato,
 * passando per uno scrittore che gli autori chiamano sperimentale. Su un
 * disegno che poi si riapre in CAD non vale il rischio: da un DWG si esce in
 * DXF, e l'originale resta scaricabile intatto.
 *
 * ## Il colore
 *
 * Il codice 62 vuole l'indice ACI, una tavolozza di 255 colori in cui il rosso
 * dell'inchiostro non cade esatto. Il 420 invece è il colore vero a 24 bit, lo
 * capiscono tutti i CAD dal 2004 in poi, e l'appunto resta del colore con cui è
 * stato scritto. Il 62 si scrive comunque — vale 1, il rosso della tavolozza —
 * perché un lettore vecchio guarda solo quello e senza non disegnerebbe niente.
 */
class AppuntiNelDxf
{
    /** Il prefisso dei layer creati: si riconoscono a colpo d'occhio nel CAD. */
    protected const PREFISSO = 'APPUNTI - ';

    /**
     * Copia un DXF aggiungendogli i fogli di appunti.
     *
     * @param  list<array{nome: string, tratti: list<array<string, mixed>>}>  $fogli
     *
     * @throws RuntimeException se i file non si aprono
     */
    public function scrivi(string $origine, array $fogli, string $destinazione): void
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
            $this->percorri($in, $out, $this->ripuliti($fogli));
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Attraversa il file a coppie di righe e infila le cose nuove nei due punti
     * in cui vanno: i layer in coda alla tabella LAYER, le entità in coda alla
     * sezione ENTITIES.
     *
     * Si scorre e si riscrive come in `TabellaLayerDxf` e `TratteggiDxf`, ed è
     * la terza passata della stessa forma: il file non entra mai in memoria
     * tutto insieme, che su una tavola da quaranta megabyte è la differenza fra
     * funzionare e no.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @param  list<array{nome: string, tratti: list<array<string, mixed>>}>  $fogli
     */
    protected function percorri($in, $out, array $fogli): void
    {
        $sezione = null;     // la SECTION in cui ci troviamo
        $tabella = null;     // la TABLE in cui ci troviamo
        $attesa = null;      // 'sezione' o 'tabella': cosa dirà il prossimo codice 2

        while (($rigaCodice = fgets($in)) !== false) {
            $rigaValore = fgets($in);

            // Coppia spaiata: il file finisce a metà. Si ricopia quel che c'è.
            if ($rigaValore === false) {
                fwrite($out, $rigaCodice);
                break;
            }

            $codice = trim($rigaCodice);
            $valore = trim($rigaValore);

            if ($codice === '0') {
                // I layer nuovi vanno **prima** dell'ENDTAB della tabella
                // LAYER: dopo sarebbero fuori dalla tabella e nessun CAD li
                // leggerebbe.
                if ($valore === 'ENDTAB' && $sezione === 'TABLES' && $tabella === 'LAYER') {
                    foreach ($fogli as $foglio) {
                        $this->scriviLayer($out, $foglio);
                    }
                }

                // E le entità prima dell'ENDSEC della sezione ENTITIES.
                if ($valore === 'ENDSEC' && $sezione === 'ENTITIES') {
                    foreach ($fogli as $foglio) {
                        foreach ($foglio['tratti'] as $tratto) {
                            if (($tratto['tipo'] ?? null) === 'testo') {
                                $this->scriviTesto($out, $foglio['nome'], $tratto);
                            } elseif (($tratto['tipo'] ?? null) === 'quota') {
                                $this->scriviQuota($out, $foglio['nome'], $tratto);
                            } else {
                                $this->scriviTratto($out, $foglio['nome'], $tratto);
                            }
                        }
                    }
                }

                if ($valore === 'SECTION') {
                    $attesa = 'sezione';
                } elseif ($valore === 'TABLE') {
                    $attesa = 'tabella';
                } elseif ($valore === 'ENDTAB') {
                    $tabella = null;
                } elseif ($valore === 'ENDSEC') {
                    $sezione = null;
                    $tabella = null;
                }
            } elseif ($codice === '2') {
                if ($attesa === 'sezione') {
                    $sezione = $valore;
                    $attesa = null;
                } elseif ($attesa === 'tabella') {
                    $tabella = $valore;
                    $attesa = null;
                }
            }

            fwrite($out, $rigaCodice);
            fwrite($out, $rigaValore);
        }
    }

    /** Un record LAYER: nome, acceso, colore predefinito, linea continua. */
    protected function scriviLayer($out, array $foglio): void
    {
        $this->coppie($out, [
            ['0', 'LAYER'],
            ['100', 'AcDbSymbolTableRecord'],
            ['100', 'AcDbLayerTableRecord'],
            ['2', self::PREFISSO.$foglio['nome']],
            // 0 = né congelato né bloccato: chi apre il file deve trovarli
            // accesi, o si chiederebbe dove sono finiti gli appunti.
            ['70', '0'],
            ['62', '1'],
            ['6', 'CONTINUOUS'],
        ]);
    }

    /**
     * Un tratto: una polilinea aperta con i suoi vertici.
     *
     * `43` è la larghezza costante della polilinea, ed è lo spessore con cui il
     * tratto è stato scritto — in unità di disegno, che è proprio come lo
     * conserva il lucido. Così in CAD l'appunto ha il peso che aveva a schermo.
     */
    protected function scriviTratto($out, string $nomeFoglio, array $tratto): void
    {
        $punti = $tratto['punti'];
        $vertici = intdiv(count($punti), 2);

        if ($vertici < 1) {
            return;
        }

        $righe = [
            ['0', 'LWPOLYLINE'],
            ['100', 'AcDbEntity'],
            ['8', self::PREFISSO.$nomeFoglio],
            ['100', 'AcDbPolyline'],
            ['90', (string) $vertici],
            // 0 = aperta: un tratto a mano libera non si richiude da sé.
            ['70', '0'],
            ['43', $this->numero($tratto['spessore'] ?? 0)],
            ['62', '1'],
            ['420', (string) $this->coloreVero($tratto['colore'] ?? null)],
        ];

        for ($i = 0; $i < $vertici; $i++) {
            $righe[] = ['10', $this->numero($punti[$i * 2])];
            $righe[] = ['20', $this->numero($punti[$i * 2 + 1])];
        }

        $this->coppie($out, $righe);
    }

    /**
     * Un testo: un MTEXT, che è il testo su più righe del CAD.
     *
     * Il punto è l'angolo in alto a sinistra del riquadro (attacco 1), e la
     * larghezza del riquadro va nel 41: a capo ci va il CAD da sé, dove serve
     * col suo carattere, che non è quello del browser. L'altezza del 40 è
     * quella delle maiuscole, che in un carattere senza grazie è circa sette
     * decimi della grandezza con cui il testo si scrive a schermo.
     *
     * Gli a capo battuti diventano `\P`, e le graffe e la barra rovescia si
     * proteggono: per l'MTEXT sono comandi di formattazione, e un «{» scritto
     * da chi annota romperebbe il resto del testo. Il testo va a pezzi di 250
     * caratteri, perché il codice 1 da solo ne regge tanti e non di più.
     */
    protected function scriviTesto($out, string $nomeFoglio, array $testo): void
    {
        $contenuto = str_replace(
            ['\\', '{', '}', "\r\n", "\n"],
            ['\\\\', '\\{', '\\}', '\\P', '\\P'],
            (string) ($testo['testo'] ?? ''),
        );

        if (trim($contenuto) === '') {
            return;
        }

        $righe = [
            ['0', 'MTEXT'],
            ['100', 'AcDbEntity'],
            ['8', self::PREFISSO.$nomeFoglio],
            ['62', '1'],
            ['420', (string) $this->coloreVero($testo['colore'] ?? null)],
            ['100', 'AcDbMText'],
            ['10', $this->numero($testo['x'] ?? 0)],
            ['20', $this->numero($testo['y'] ?? 0)],
            ['30', '0'],
            ['40', $this->numero(((float) ($testo['dimensione'] ?? 1)) * 0.7)],
            ['41', $this->numero($testo['larghezza'] ?? 0)],
            ['71', '1'],
            ['72', '5'],
        ];

        $pezzi = mb_str_split($contenuto, 250);
        $ultimo = array_pop($pezzi);

        foreach ($pezzi as $pezzo) {
            $righe[] = ['3', $pezzo];
        }

        $righe[] = ['1', $ultimo];

        $this->coppie($out, $righe);
    }

    /**
     * Una quota: la linea con i due trattini di estremità e la misura scritta
     * sopra, a metà, nel verso della linea.
     *
     * Non una DIMENSION del CAD: quella si scrive da sé il valore misurato, e
     * la quota di un appunto porta quello che ha scritto chi quotava — che è
     * la cosa da confrontare col disegno, non da rimpiazzare. Linee e TEXT
     * sono quello che ogni lettore legge uguale. I trattini sono obliqui a
     * 45°, come le quote architettoniche: le frecce piene, che a schermo ci
     * sono, in CAD sarebbero due solidi in più per lo stesso segno.
     */
    protected function scriviQuota($out, string $nomeFoglio, array $quota): void
    {
        [$x1, $y1, $x2, $y2] = array_map('floatval', array_pad(array_values($quota['punti'] ?? []), 4, 0));
        $lunghezza = hypot($x2 - $x1, $y2 - $y1);

        if ($lunghezza <= 0) {
            return;
        }

        $spessore = (float) ($quota['spessore'] ?? 0);
        $d = (float) ($quota['dimensione'] ?? 1);
        $colore = (string) $this->coloreVero($quota['colore'] ?? null);
        $ux = ($x2 - $x1) / $lunghezza;
        $uy = ($y2 - $y1) / $lunghezza;
        // La normale a sinistra della linea: con le y che salgono, è «sopra».
        $nx = -$uy;
        $ny = $ux;
        $t = max($d * 0.45, $spessore * 4);
        // Il trattino obliquo: mezzo lungo la linea e mezzo di traverso.
        $ox = ($ux + $nx) * $t * 0.7071;
        $oy = ($uy + $ny) * $t * 0.7071;

        foreach ([[$x1, $y1, $x2, $y2], [$x1 - $ox, $y1 - $oy, $x1 + $ox, $y1 + $oy], [$x2 - $ox, $y2 - $oy, $x2 + $ox, $y2 + $oy]] as $s) {
            $this->scriviTratto($out, $nomeFoglio, [
                'colore' => $quota['colore'] ?? null,
                'spessore' => $spessore,
                'punti' => $s,
            ]);
        }

        $valore = trim(str_replace(["\r", "\n"], ' ', (string) ($quota['valore'] ?? '')));

        if ($valore === '') {
            return;
        }

        // Mai a testa in giù, come a schermo: fra -90 (escluso) e 90 (compreso).
        $angolo = rad2deg(atan2($y2 - $y1, $x2 - $x1));
        if ($angolo > 90) {
            $angolo -= 180;
        } elseif ($angolo <= -90) {
            $angolo += 180;
        }

        // Il testo si appoggia sopra la linea, a metà: con il verso rimesso a
        // diritto, «sopra» è la normale dell'angolo che si scrive.
        $r = deg2rad($angolo);
        $scosta = $spessore * 1.5 + $d * 0.25;
        $cx = ($x1 + $x2) / 2 - sin($r) * $scosta;
        $cy = ($y1 + $y2) / 2 + cos($r) * $scosta;

        $this->coppie($out, [
            ['0', 'TEXT'],
            ['100', 'AcDbEntity'],
            ['8', self::PREFISSO.$nomeFoglio],
            ['62', '1'],
            ['420', $colore],
            ['100', 'AcDbText'],
            ['10', $this->numero($cx)],
            ['20', $this->numero($cy)],
            ['30', '0'],
            ['40', $this->numero($d * 0.7)],
            ['1', mb_substr($valore, 0, 250)],
            ['50', $this->numero($angolo)],
            // Centrato sulla linea e appoggiato sulla base: il punto che
            // conta è il secondo, l'11/21.
            ['72', '1'],
            ['11', $this->numero($cx)],
            ['21', $this->numero($cy)],
            ['31', '0'],
            ['100', 'AcDbText'],
            ['73', '0'],
        ]);
    }

    /**
     * Il colore a 24 bit del codice 420.
     *
     * L'inchiostro arriva come `#rrggbb`. Un valore che non si capisce diventa
     * rosso: un appunto senza colore è comunque un appunto, e lasciarlo nero lo
     * confonderebbe con il disegno sotto.
     */
    protected function coloreVero(?string $colore): int
    {
        $pulito = ltrim((string) $colore, '#');

        return preg_match('/^[0-9a-f]{6}$/i', $pulito) ? (int) hexdec($pulito) : 0xD6342C;
    }

    /**
     * Un numero come lo vuole il DXF: punto decimale e niente notazione
     * esponenziale, che certi lettori non digeriscono.
     */
    protected function numero($valore): string
    {
        return rtrim(rtrim(number_format((float) $valore, 6, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * I fogli da scrivere davvero: quelli con un nome e almeno un tratto.
     *
     * Un foglio vuoto darebbe un layer senza niente dentro, che in CAD è una
     * riga in più nell'elenco dei livelli e nient'altro. E due fogli con lo
     * stesso nome darebbero due layer omonimi, che è un DXF non valido: il
     * secondo prende un numero in coda.
     *
     * @param  list<array{nome: string, tratti: list<array<string, mixed>>}>  $fogli
     * @return list<array{nome: string, tratti: list<array<string, mixed>>}>
     */
    protected function ripuliti(array $fogli): array
    {
        $usati = [];
        $buoni = [];

        foreach ($fogli as $foglio) {
            // In fila come li salva un foglio (vedi `Lucido::inFila`): dalla
            // validazione arrivano a volte con gli indici fuori ordine.
            $tratti = array_values(array_filter(
                Lucido::inFila($foglio['tratti'] ?? []),
                fn ($t) => is_array($t) && (
                    (($t['tipo'] ?? null) === 'testo' && trim((string) ($t['testo'] ?? '')) !== '')
                    || (! empty($t['punti']) && count($t['punti']) >= 2)
                ),
            ));

            if ($tratti === []) {
                continue;
            }

            $nome = $this->nomeValido($foglio['nome'] ?? '');
            $base = $nome;
            $n = 1;

            while (isset($usati[mb_strtolower($nome)])) {
                $nome = $base.' ('.(++$n).')';
            }

            $usati[mb_strtolower($nome)] = true;
            $buoni[] = ['nome' => $nome, 'tratti' => $tratti];
        }

        return $buoni;
    }

    /**
     * Un nome di layer che il DXF accetta.
     *
     * Il formato vieta `< > / \ " : ; ? * | = '` e i nomi vuoti. I fogli di
     * appunti si chiamano come vuole chi li scrive — «Sopralluogo 12/09» ha una
     * barra dentro — e un carattere proibito rende il file illeggibile invece
     * che brutto.
     */
    protected function nomeValido(string $nome): string
    {
        $pulito = trim(preg_replace('~[<>/\\\\":;?*|=\']+~u', '-', $nome));

        // 255 è il limite del formato; i nomi veri stanno in 60 (il campo del
        // lucido), ma il foglio di sessione arriva da un elenco più libero.
        return mb_substr($pulito, 0, 200) ?: 'senza nome';
    }

    /** @param  resource  $out */
    protected function coppie($out, array $righe): void
    {
        foreach ($righe as [$codice, $valore]) {
            fwrite($out, $codice."\n".$valore."\n");
        }
    }
}

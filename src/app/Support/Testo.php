<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Testo scritto da qualcuno, pronto da mettere in una pagina.
 *
 * Esiste per la scheda del cantiere esportata: chi apre l'archivio deve
 * ritrovare la stessa lista che vedeva a schermo, e a schermo gli indirizzi
 * dentro una cosa da fare si toccano. La regola di riconoscimento è la stessa
 * di `resources/js/lib/collegamenti.js` — due implementazioni perché i due
 * posti stampano in due linguaggi, e vanno cambiate insieme.
 */
class Testo
{
    /**
     * Un indirizzo: `http(s)://…`, qualcosa che comincia per `www.`, oppure una
     * mail. Niente domini nudi — «vedi art. 26 D.Lgs.81» diventerebbe un link a
     * un sito che non esiste.
     */
    private const COLLEGAMENTO = '~https?://[^\s<>"\'«»\x{E000}\x{E001}]+|www\.[^\s<>"\'«»\x{E000}\x{E001}]+|[\w.%+-]+@[\w-]+(?:\.[\w-]+)+~iu';

    /**
     * Dove comincia e dove finisce il nome di una citazione, mentre il testo
     * passa per le altre regole: due caratteri dell'area privata di Unicode,
     * che nessuno scrive, che `e()` lascia stare e che l'indirizzo non si
     * mangia (vedi sopra). Alla fine diventano il grassetto.
     */
    private const CITATO_DA = "\u{E000}";

    private const CITATO_A = "\u{E001}";

    /** Segni che stanno dopo un indirizzo, non dentro. */
    private const CODA = '.,;:!?»"\'’)]';

    /**
     * Grassetto oppure corsivo. Il contenuto non comincia e non finisce con
     * uno spazio: «2 * 3 * 4» è una moltiplicazione, non una parola in corsivo.
     */
    private const ENFASI = '~\*\*(\S|\S.*?\S)\*\*(?!\*)|\*([^\s*]|[^\s*].*?[^\s*])\*(?!\*)~u';

    /**
     * Un titolo: `# Testo`, oppure `#Testo` attaccato se dopo il cancelletto
     * c'è una lettera e la riga ha almeno due parole — «#3 rata» e «#urgente»
     * restano testo. Da `####` in giù si legge come `###`.
     */
    private const TITOLO = '~^\s*(#{1,6})(?:\s+(\S.*?)|(\p{L}[^\s#]*\s+\S.*?))(?:\s+#+)?\s*$~u';

    private const PUNTATO = '~^\s*[-*•]\s+(\S.*)$~u';

    /** Fino a tre cifre: «2026. Anno di…» è una frase, non una voce d'elenco. */
    private const NUMERATO = '~^\s*(\d{1,3})[.)]\s+(\S.*)$~u';

    /**
     * Una persona citata con @: `@[Mario Rossi](tecnico:12)`.
     *
     * Il nome viaggia insieme al riferimento perché il testo resti leggibile
     * anche dove il riferimento non serve a niente — un PDF, una mail, la
     * scheda esportata — e perché una persona tolta dal cantiere non lasci un
     * buco nella frase. La stessa forma sta in `resources/js/lib/citazioni.js`.
     */
    public const CITAZIONE = '~@\[([^\]\n]{1,120})\]\((impresa|artigiano|tecnico|contatto):(\d{1,10})\)~u';

    /**
     * Le citazioni ridotte a «@Nome»: per il testo semplice che il server
     * manda fuori — un estratto, una pagina pubblica — dove non c'è né una
     * scheda da aprire né un grassetto. Dove si stampa HTML, la @ si toglie
     * (vedi `citazioniInGrassetto()`).
     */
    public static function citazioniInChiaro(?string $testo): ?string
    {
        if ($testo === null || $testo === '') {
            return $testo;
        }

        return preg_replace(self::CITAZIONE, '@$1', $testo) ?? $testo;
    }

    /**
     * Le citazioni ridotte al nome in grassetto, il resto escato: per il PDF
     * del verbale e per la scheda esportata.
     *
     * Su carta la @ non dice niente — è il segno con cui si cita scrivendo,
     * non una parte del nome — e «@Edilcasa srl» in un verbale firmato sembra
     * un refuso. Il grassetto fa vedere lo stesso chi è chiamato in causa.
     */
    public static function citazioniInGrassetto(?string $testo): HtmlString
    {
        if ($testo === null || $testo === '') {
            return new HtmlString('');
        }

        return new HtmlString(self::grassetti(e(self::segnaCitazioni($testo))));
    }

    /**
     * Le citazioni ridotte al nome fra i due segni privati.
     *
     * Dal nome si tolgono gli asterischi: dentro un grassetto o un corsivo
     * scritti a mano spezzerebbero il segno a metà.
     */
    private static function segnaCitazioni(string $testo): string
    {
        $testo = str_replace([self::CITATO_DA, self::CITATO_A], '', $testo);

        return preg_replace_callback(
            self::CITAZIONE,
            fn (array $m) => self::CITATO_DA.str_replace('*', '', $m[1]).self::CITATO_A,
            $testo,
        ) ?? $testo;
    }

    /** I segni privati, in HTML già escato, diventati grassetto. */
    private static function grassetti(string $html): string
    {
        return str_replace([self::CITATO_DA, self::CITATO_A], ['<strong class="citato">', '</strong>'], $html);
    }

    /**
     * Il pezzo di testo intorno alla prima volta che compare `$termine`.
     *
     * Serve ai risultati di una ricerca: chi trova un verbale o un PDF lungo
     * venti pagine deve vedere *perché* è uscito, senza aprirlo. Il testo si
     * appiattisce su una riga, si taglia a parole intere e si segnano con i
     * puntini i lati dove continua.
     *
     * Il termine si cerca come lo cerca il database — senza badare a
     * maiuscole e accenti, «venerdi» trova «venerdì» — perché un risultato
     * uscito senza il suo estratto sembra uscito per sbaglio. Null solo se
     * il termine qui non si trova davvero (stava nel nome, non nel testo).
     */
    public static function estratto(?string $testo, string $termine, int $raggio = 70): ?string
    {
        $termine = trim($termine);

        if ($testo === null || $testo === '' || $termine === '') {
            return null;
        }

        $testo = self::citazioniInChiaro($testo);
        $piatto = preg_replace('~\s+~u', ' ', $testo) ?? $testo;
        $dove = mb_strpos(self::piega($piatto), self::piega($termine));

        if ($dove === false) {
            return null;
        }

        $lunghezza = mb_strlen($piatto);
        $inizio = max(0, $dove - $raggio);
        $fine = min($lunghezza, $dove + mb_strlen($termine) + $raggio);
        $pezzo = mb_substr($piatto, $inizio, $fine - $inizio);

        // A parole intere: una parola tagliata a metà sui bordi si toglie,
        // purché resti qualcosa intorno al termine.
        if ($inizio > 0 && ($spazio = mb_strpos($pezzo, ' ')) !== false && $spazio < $dove - $inizio) {
            $pezzo = mb_substr($pezzo, $spazio + 1);
        }

        if ($fine < $lunghezza && ($spazio = mb_strrpos($pezzo, ' ')) !== false
            && $spazio > mb_strpos(self::piega($pezzo), self::piega($termine)) + mb_strlen($termine)) {
            $pezzo = mb_substr($pezzo, 0, $spazio);
        }

        return ($inizio > 0 ? '…' : '').trim($pezzo).($fine < $lunghezza ? '…' : '');
    }

    /**
     * Minuscolo e senza accenti, **un carattere per uno**: le posizioni nel
     * testo piegato valgono anche in quello vero, ed è lì che si taglia.
     *
     * Una tabella e non `Normalizer`, che vuole l'estensione intl: le lettere
     * accentate di un documento italiano sono queste, e quelle che mancano
     * restano come sono — al peggio manca un estratto, non un risultato.
     */
    private static function piega(string $testo): string
    {
        static $tabella = null;

        $tabella ??= array_combine(
            mb_str_split('àáâãäåèéêëìíîïòóôõöùúûüýÿñç'),
            mb_str_split('aaaaaaeeeeiiiiooooouuuuyync'),
        );

        return strtr(mb_strtolower($testo), $tabella);
    }

    /**
     * Una nota con la sua formattazione semplice.
     *
     * Cinque cose sole: i titoli (`#`, `##`, `###`), `**grassetto**`,
     * `*corsivo*`, gli elenchi puntati
     * (`-`, `*`, `•`) e numerati (`1.`, `1)`), e gli indirizzi cliccabili. È
     * la stessa regola di `resources/js/lib/formattazione.js`, che la applica
     * a schermo: qui serve alla scheda esportata e al PDF del verbale, e le
     * due vanno cambiate insieme.
     *
     * Come per i collegamenti, ogni pezzo di testo passa da `e()` prima di
     * diventare HTML: i soli tag che escono da qui sono quelli scritti qui.
     */
    public static function formattato(?string $testo): HtmlString
    {
        if ($testo === null || trim($testo) === '') {
            return new HtmlString('');
        }

        $testo = self::segnaCitazioni($testo);

        // [tipo, righe o voci già in HTML, numero di partenza o livello]
        $blocchi = [];
        $aperto = false;

        foreach (preg_split('~\R~u', $testo) ?: [$testo] as $riga) {
            if (trim($riga) === '') {
                // La riga vuota chiude il blocco: quello che segue è un altro
                // paragrafo, o un altro elenco.
                $aperto = false;

                continue;
            }

            if (preg_match(self::TITOLO, $riga, $m)) {
                // Un titolo sta sempre da solo: anche due di fila restano due.
                $contenuto = ($m[2] ?? '') !== '' ? $m[2] : $m[3];
                $blocchi[] = ['titolo', [self::enfasi($contenuto)], min(strlen($m[1]), 3)];
                $aperto = false;

                continue;
            }

            if (preg_match(self::PUNTATO, $riga, $m)) {
                [$tipo, $contenuto, $da] = ['puntato', $m[1], null];
            } elseif (preg_match(self::NUMERATO, $riga, $m)) {
                [$tipo, $contenuto, $da] = ['numerato', $m[2], (int) $m[1]];
            } else {
                [$tipo, $contenuto, $da] = ['paragrafo', trim($riga), null];
            }

            $ultimo = array_key_last($blocchi);

            if ($aperto && $ultimo !== null && $blocchi[$ultimo][0] === $tipo) {
                $blocchi[$ultimo][1][] = self::enfasi($contenuto);
            } else {
                $blocchi[] = [$tipo, [self::enfasi($contenuto)], $da];
            }

            $aperto = true;
        }

        $html = '';

        foreach ($blocchi as [$tipo, $voci, $da]) {
            $html .= match ($tipo) {
                // Gli a capo dentro un paragrafo si tengono: chi va a capo in
                // una nota lo fa apposta.
                'paragrafo' => '<p>'.implode('<br>', $voci).'</p>',
                // `#` diventa un h4, come a schermo: la nota non grida più
                // forte della pagina che la contiene.
                'titolo' => sprintf('<h%1$d class="titolo">%2$s</h%1$d>', $da + 3, $voci[0]),
                'puntato' => '<ul><li>'.implode('</li><li>', $voci).'</li></ul>',
                // Un elenco che riprende da 4 deve dire 4.
                'numerato' => sprintf('<ol start="%d"><li>', $da).implode('</li><li>', $voci).'</li></ol>',
            };
        }

        return new HtmlString(self::grassetti($html));
    }

    /**
     * Una riga con grassetto e corsivo, anche uno dentro l'altro.
     *
     * Prima l'enfasi e poi gli indirizzi, dentro ciascun pezzo: al contrario,
     * gli asterischi di «**https://esempio.it**» finirebbero nell'indirizzo.
     */
    private static function enfasi(string $riga): string
    {
        if (! preg_match(self::ENFASI, $riga, $m, PREG_OFFSET_CAPTURE)) {
            return self::collegamenti($riga);
        }

        [$trovato, $inizio] = $m[0];

        // Il corsivo è il secondo gruppo: c'è solo quando il primo non ha
        // trovato niente.
        $dentro = isset($m[2]) && $m[2][1] !== -1
            ? '<em>'.self::enfasi($m[2][0]).'</em>'
            : '<strong>'.self::enfasi($m[1][0]).'</strong>';

        return self::enfasi(substr($riga, 0, $inizio))
            .$dentro
            .self::enfasi(substr($riga, $inizio + strlen($trovato)));
    }

    /**
     * Il testo con gli indirizzi resi cliccabili.
     *
     * Tutto passa da `e()` **prima** di diventare HTML, pezzo per pezzo: il
     * testo lo scrivono le persone, e una cosa da fare che scrive un tag nella
     * scheda esportata sarebbe un buco aperto in un file che si apre a mano
     * fuori dall'applicazione.
     */
    public static function conCollegamenti(?string $testo): HtmlString
    {
        if ($testo === null || $testo === '') {
            return new HtmlString('');
        }

        return new HtmlString(self::grassetti(self::collegamenti(self::segnaCitazioni($testo))));
    }

    /** Il lavoro di `conCollegamenti()`, su un testo con le citazioni già segnate. */
    private static function collegamenti(string $testo): string
    {
        // Su un testo che non è UTF-8 valido il motore si ferma e non trova
        // niente: si stampa il testo così com'è, escato, invece di lasciare la
        // scheda a metà.
        if (preg_match_all(self::COLLEGAMENTO, $testo, $trovati, PREG_OFFSET_CAPTURE) === false) {
            return e($testo);
        }

        $html = '';
        $da = 0;

        foreach ($trovati[0] as [$trovato, $inizio]) {
            [$indirizzo, $coda] = self::separaCoda($trovato);

            if ($indirizzo === '') {
                continue;
            }

            $dove = self::dove($indirizzo);

            // La mail non apre una pagina: mandarla in una scheda nuova
            // lascerebbe aperta una scheda vuota.
            $scheda = str_starts_with($dove, 'mailto:')
                ? ''
                : ' target="_blank" rel="noopener noreferrer"';

            $html .= e(substr($testo, $da, $inizio - $da));
            $html .= sprintf('<a href="%s"%s>%s</a>', e($dove), $scheda, e($indirizzo));
            $html .= e($coda);

            $da = $inizio + strlen($trovato);
        }

        $html .= e(substr($testo, $da));

        return $html;
    }

    /**
     * Separa l'indirizzo dalla punteggiatura che lo segue.
     *
     * «Guarda su https://esempio.it/pratica.» finisce con un punto che è della
     * frase, non dell'indirizzo. La parentesi chiusa fa eccezione quando la sua
     * aperta sta dentro l'indirizzo: certi portali le usano davvero.
     *
     * @return array{0: string, 1: string}
     */
    private static function separaCoda(string $trovato): array
    {
        $indirizzo = $trovato;
        $coda = '';

        while ($indirizzo !== '') {
            // `mb_substr` e non `substr`: l'ultimo carattere può occupare più
            // di un byte — '»' e '’' sono due — e tagliarne uno solo lascerebbe
            // mezzo carattere in fondo all'indirizzo.
            $ultimo = mb_substr($indirizzo, -1);

            if (! str_contains(self::CODA, $ultimo)) {
                break;
            }

            if ($ultimo === ')' && substr_count($indirizzo, '(') >= substr_count($indirizzo, ')')) {
                break;
            }

            $coda = $ultimo.$coda;
            $indirizzo = mb_substr($indirizzo, 0, -1);
        }

        return [$indirizzo, $coda];
    }

    /**
     * Dove porta un indirizzo scritto a mano.
     *
     * Solo `http`, `https` e `mailto`: sono i tre schemi che il riconoscimento
     * sa produrre, e nessun testo può quindi diventare un `javascript:`.
     */
    private static function dove(string $indirizzo): string
    {
        if (preg_match('~^https?://~i', $indirizzo)) {
            return $indirizzo;
        }

        if (preg_match('~^www\.~i', $indirizzo)) {
            return "https://{$indirizzo}";
        }

        return "mailto:{$indirizzo}";
    }
}

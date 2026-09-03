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
    private const COLLEGAMENTO = '~https?://[^\s<>"\'«»]+|www\.[^\s<>"\'«»]+|[\w.%+-]+@[\w-]+(?:\.[\w-]+)+~iu';

    /** Segni che stanno dopo un indirizzo, non dentro. */
    private const CODA = '.,;:!?»"\'’)]';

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

        // Su un testo che non è UTF-8 valido il motore si ferma e non trova
        // niente: si stampa il testo così com'è, escato, invece di lasciare la
        // scheda a metà.
        if (preg_match_all(self::COLLEGAMENTO, $testo, $trovati, PREG_OFFSET_CAPTURE) === false) {
            return new HtmlString(e($testo));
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

        return new HtmlString($html);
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

import { spezzaCitazioni } from './citazioni';

/**
 * Riconosce gli indirizzi dentro un testo scritto a mano.
 *
 * Su una cosa da fare l'indirizzo ci finisce spesso — il portale della pratica,
 * la mail del committente, il documento condiviso — e finché resta scritto in
 * chiaro va selezionato e incollato a mano, che è proprio il lavoro che la voce
 * dovrebbe far risparmiare.
 *
 * ## Perché si spezza invece di riscrivere l'HTML
 *
 * Il modo breve sarebbe sostituire gli indirizzi con dei `<a>` e stampare il
 * risultato con `v-html`. Ma il testo lo scrivono le persone, e con `v-html`
 * chiunque potrebbe scrivere una cosa da fare che esegue codice nel browser di
 * un collega. Qui invece si restituiscono **pezzi**, e a stamparli è Vue con la
 * sua escatura: un testo che assomiglia a un tag resta un testo.
 */

/**
 * Un indirizzo: `http(s)://…`, qualcosa che comincia per `www.`, oppure una
 * mail. Niente domini nudi — «vedi art. 26 D.Lgs.81» diventerebbe un link a un
 * sito che non esiste.
 */
const COLLEGAMENTO = /https?:\/\/[^\s<>"'«»]+|www\.[^\s<>"'«»]+|[\w.%+-]+@[\w-]+(?:\.[\w-]+)+/gi;

/** Segni che stanno dopo un indirizzo, non dentro. */
const CODA = '.,;:!?»"\'’)]';

/**
 * Separa l'indirizzo dalla punteggiatura che lo segue.
 *
 * «Guarda su https://esempio.it/pratica.» finisce con un punto che è della
 * frase, non dell'indirizzo. La parentesi chiusa fa eccezione quando la sua
 * aperta sta dentro l'indirizzo: certi portali le usano davvero.
 *
 * @returns {[string, string]} l'indirizzo e ciò che lo segue
 */
function separaCoda(trovato) {
    let indirizzo = trovato;
    let coda = '';

    while (indirizzo.length > 0) {
        const ultimo = indirizzo.at(-1);

        if (!CODA.includes(ultimo)) break;

        if (ultimo === ')' && (indirizzo.match(/\(/g) ?? []).length >= (indirizzo.match(/\)/g) ?? []).length) {
            break;
        }

        coda = ultimo + coda;
        indirizzo = indirizzo.slice(0, -1);
    }

    return [indirizzo, coda];
}

/**
 * Dove porta un indirizzo scritto a mano.
 *
 * Solo `http`, `https` e `mailto`: sono i tre schemi che il riconoscimento sa
 * produrre, e nessun testo può quindi diventare un `javascript:`.
 */
function dove(indirizzo) {
    if (/^https?:\/\//i.test(indirizzo)) return indirizzo;
    if (/^www\./i.test(indirizzo)) return `https://${indirizzo}`;

    return `mailto:${indirizzo}`;
}

/**
 * Spezza un testo in pezzi da stampare: quelli con `href` sono collegamenti,
 * quelli con `citazione` sono persone citate con @ (vedi citazioni.js).
 *
 * Le citazioni per prime: dentro una citazione non si cercano indirizzi, e un
 * indirizzo non può contenere una citazione.
 *
 * @param {string} testo
 * @returns {Array<{testo: string, href: string|null, citazione?: object}>}
 */
export function spezzaConLink(testo) {
    return spezzaCitazioni(testo).flatMap((pezzo) => (pezzo.citazione
        ? [{ testo: pezzo.testo, href: null, citazione: pezzo.citazione }]
        : soloLink(pezzo.testo)));
}

function soloLink(testo) {
    if (!testo) return [];

    const pezzi = [];
    let da = 0;

    for (const trovato of testo.matchAll(COLLEGAMENTO)) {
        const [indirizzo, coda] = separaCoda(trovato[0]);

        // Un indirizzo rimasto senza niente davanti alla punteggiatura non è un
        // indirizzo: si lascia il testo com'è.
        if (indirizzo === '') continue;

        if (trovato.index > da) {
            pezzi.push({ testo: testo.slice(da, trovato.index), href: null });
        }

        pezzi.push({ testo: indirizzo, href: dove(indirizzo) });

        if (coda !== '') pezzi.push({ testo: coda, href: null });

        da = trovato.index + trovato[0].length;
    }

    if (da < testo.length) pezzi.push({ testo: testo.slice(da), href: null });

    return pezzi;
}

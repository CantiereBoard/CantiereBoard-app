import { spezzaCitazioni } from './citazioni';
import { linkChiamata, suTelefono } from './recapiti';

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
 * indirizzo non può contenere una citazione. I numeri di telefono per ultimi,
 * e solo sul telefono: su un computer `tel:` apre Skype o Teams (vedi
 * recapiti.js), mentre dal cellulare un numero scritto in una nota è proprio
 * la cosa che si vuole chiamare.
 *
 * @param {string} testo
 * @param {{telefoni?: boolean}} [opzioni] se rendere chiamabili i numeri
 * @returns {Array<{testo: string, href: string|null, citazione?: object}>}
 */
export function spezzaConLink(testo, { telefoni = suTelefono } = {}) {
    return spezzaCitazioni(testo).flatMap((pezzo) => {
        if (pezzo.citazione) return [{ testo: pezzo.testo, href: null, citazione: pezzo.citazione }];

        const link = soloLink(pezzo.testo);

        return telefoni
            ? link.flatMap((l) => (l.href === null ? soloTelefoni(l.testo) : [l]))
            : link;
    });
}

/**
 * Un candidato numero di telefono: un `+` o `00` facoltativo, poi gruppi di
 * cifre separati al più da uno spazio, un punto o un trattino — come la gente
 * li detta: «333 123 4567», «0471.123456», «+39 06-1234567».
 *
 * Né lettere né cifre attaccate ai due lati: «prot. 20241234» o un codice
 * misto non devono spezzarsi a metà. La barra non separa: «01/02/2026» è una
 * data.
 */
const CANDIDATO_TELEFONO = /(?<![\w+])(?:\+|00)?\d+(?:[ .-]?\d+)+(?![\w])/g;

/** Una data o un orario scritti coi punti o coi trattini: «01.02.2026», «08.30». */
const DATA = /^\d{1,2}[.-]\d{1,2}(?:[.-]\d{2,4})?$/;

/**
 * Le parole che, subito prima, dicono che quel numero è un codice e non un
 * telefono: una partita IVA ha undici cifre e comincia spesso per 0, proprio
 * come un fisso.
 */
const PRIMA_DI_UN_CODICE = /(?:iva|p\.?\s?i\.?|c\.?\s?f\.?|fiscale|cig|cup|prot\.?|n\.|nr\.?|num\.?|codice|cod\.?|matricola|iban|pratica|rif\.?)\s*[:.]?\s*$/i;

/**
 * Se un candidato è davvero un numero da chiamare.
 *
 * Con il prefisso internazionale si crede a chi l'ha scritto (8–15 cifre).
 * Senza, si guarda la forma dei numeri italiani: il cellulare comincia per 3
 * e ha nove o dieci cifre, il fisso comincia per 0 e ne ha da sei a undici.
 * Il primo gruppo deve avere almeno due cifre: «lotto 3 12345678» non è un
 * cellulare.
 */
function sembraTelefono(candidato, prima) {
    if (DATA.test(candidato)) return false;
    if (PRIMA_DI_UN_CODICE.test(prima)) return false;

    const internazionale = candidato.startsWith('+') || candidato.startsWith('00');
    const cifre = candidato.replace(/\D/g, '').replace(/^00/, '');

    if (internazionale) {
        if (cifre.startsWith('39')) return italiano(cifre.slice(2), candidato.replace(/^(?:\+|00)39[ .-]?/, ''));

        return cifre.length >= 8 && cifre.length <= 15;
    }

    return italiano(cifre, candidato);
}

function italiano(cifre, scritto) {
    const primoGruppo = scritto.match(/^\d+/)?.[0] ?? '';

    if (primoGruppo.length < 2) return false;

    return /^3\d{8,9}$/.test(cifre) || /^0\d{5,10}$/.test(cifre);
}

/** Spezza un testo già privo di indirizzi rendendo chiamabili i numeri. */
function soloTelefoni(testo) {
    if (!testo) return [];

    const pezzi = [];
    let da = 0;

    for (const trovato of testo.matchAll(CANDIDATO_TELEFONO)) {
        const numero = trovato[0];

        if (!sembraTelefono(numero, testo.slice(Math.max(0, trovato.index - 20), trovato.index))) continue;

        if (trovato.index > da) pezzi.push({ testo: testo.slice(da, trovato.index), href: null });

        pezzi.push({ testo: numero, href: linkChiamata(numero) });

        da = trovato.index + numero.length;
    }

    if (da < testo.length) pezzi.push({ testo: testo.slice(da), href: null });

    return pezzi;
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

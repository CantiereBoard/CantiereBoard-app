/**
 * Il riquadro di un testo scritto sopra una foto o sopra una tavola.
 *
 * Un testo ha un punto (l'angolo in alto a sinistra), una grandezza dei
 * caratteri e una **larghezza**: le righe vanno a capo da sole dentro quella,
 * e quelle battute a capo da chi scrive restano dove sono. Prima la larghezza
 * non c'era, e una frase lunga scritta vicino al bordo usciva dalla foto: si
 * leggeva a metà, e nell'immagine esportata mancava il pezzo.
 *
 * Tutto è nelle unità di chi lo usa (pixel della foto, unità del disegno):
 * le misure sono proporzionali alla grandezza dei caratteri, e il conto non
 * deve sapere dove finirà.
 *
 * Le parole si misurano con la tela del browser, nello stesso carattere con
 * cui l'SVG le scrive (`sans-serif`, seminero): misurare a stima avrebbe dato
 * righe che a schermo sforano o restano corte. Fuori dal browser — l'SVG
 * dell'archivio, che compone il server — si va a stima (vedi
 * `App\Services\AppuntiFotoSvg::aCapo()`), ed è l'unico posto in cui le righe
 * possono cadere un poco diverse.
 */

/** Dove sta la prima riga e quanto dista la successiva, in grandezze di carattere. */
export const PRIMA_RIGA = 0.85;
export const INTERLINEA = 1.2;

/** Sotto questa larghezza un riquadro non contiene più nemmeno una parola corta. */
export const LARGHEZZA_MINIMA = 3;

const RIFERIMENTO = 100;
let pennello = null;
const misure = new Map();

/** Quanto è larga una stringa scritta a grandezza `dimensione`. */
export function larghezzaDi(testo, dimensione) {
    if (!testo) return 0;

    let w = misure.get(testo);

    if (w === undefined) {
        if (!pennello) {
            pennello = document.createElement('canvas').getContext('2d');
            pennello.font = `600 ${RIFERIMENTO}px sans-serif`;
        }

        w = pennello ? pennello.measureText(testo).width : testo.length * RIFERIMENTO * 0.58;

        // Le misure si ricordano, ma non all'infinito: chi scrive ne fa una a
        // ogni tasto, e dopo un pomeriggio sarebbero migliaia di stringhe.
        if (misure.size > 4000) misure.clear();
        misure.set(testo, w);
    }

    return (w * dimensione) / RIFERIMENTO;
}

/**
 * Le righe del testo dentro la larghezza data: a capo fra le parole, e dentro
 * una parola sola se da sola non ci sta (un codice, un indirizzo lungo).
 * Senza larghezza restano solo gli a capo battuti, come prima.
 */
export function aCapo(testo, larghezza, dimensione) {
    const battute = String(testo ?? '').split('\n');

    if (!larghezza || !(larghezza > 0)) return battute;

    const righe = [];

    for (const battuta of battute) {
        const parole = battuta.split(/(\s+)/).filter((p) => p !== '');
        let riga = '';

        for (const parola of parole) {
            const prova = riga + parola;

            if (!riga || larghezzaDi(prova.trimEnd(), dimensione) <= larghezza) {
                riga = prova;
            } else if (/^\s+$/.test(parola)) {
                // Lo spazio dove la riga si spezza non va né qui né sotto.
                righe.push(riga.trimEnd());
                riga = '';
            } else {
                righe.push(riga.trimEnd());
                riga = parola;
            }

            // Una parola che da sola non ci sta si spezza a lettere.
            while (larghezzaDi(riga.trimEnd(), dimensione) > larghezza && riga.trim().length > 1) {
                let taglio = riga.length - 1;

                while (taglio > 1 && larghezzaDi(riga.slice(0, taglio), dimensione) > larghezza) taglio--;

                righe.push(riga.slice(0, taglio));
                riga = riga.slice(taglio);
            }
        }

        righe.push(riga.trimEnd());
    }

    return righe;
}

const ricordate = new WeakMap();

/**
 * Le righe di un elemento `{ testo, dimensione, larghezza? }`, ricordate per
 * oggetto come i tracciati dei tratti: un testo cambiato è un oggetto nuovo.
 * `limite` è la larghezza da usare se l'elemento non ne ha una sua — quella
 * che resta fino al bordo della foto, per i testi scritti prima del riquadro.
 */
export function righeDi(el, limite = null) {
    const chiave = `${limite}`;
    let fatte = ricordate.get(el);

    if (!fatte || fatte.chiave !== chiave) {
        fatte = { chiave, righe: aCapo(el.testo, el.larghezza ?? limite, el.dimensione) };
        ricordate.set(el, fatte);
    }

    return fatte.righe;
}

/** Il rettangolo occupato: `{ x, y, l, a }`, con la larghezza del riquadro o delle righe. */
export function riquadroDi(el, limite = null) {
    const righe = righeDi(el, limite);
    const l = el.larghezza ?? Math.max(...righe.map((r) => larghezzaDi(r, el.dimensione)), el.dimensione);

    return { x: el.x, y: el.y, l, a: altezzaDi(righe.length, el.dimensione) };
}

/** L'altezza di `quante` righe: dalla cima della prima al fondo dell'ultima. */
export function altezzaDi(quante, dimensione) {
    return dimensione * (INTERLINEA * Math.max(quante, 1) - (INTERLINEA - 1) / 2);
}

/** La linea di base della riga `j`, a partire dalla cima del riquadro. */
export function basaleDi(j, dimensione) {
    return dimensione * (PRIMA_RIGA + INTERLINEA * j);
}

import { spezzaConLink } from './collegamenti';

/**
 * La formattazione semplice delle note: un minimo di markdown, e basta.
 *
 * Chi scrive una nota di cantiere ogni tanto ha bisogno di far risaltare una
 * parola o di mettere tre cose in elenco, e senza un modo per farlo finisce a
 * scrivere in maiuscolo. Si riconoscono quindi cinque cose sole:
 *
 * - `**grassetto**` e `*corsivo*`, anche uno dentro l'altro;
 * - le righe che cominciano con `#`, `##` o `###` — un titolo;
 * - le righe che cominciano con `-`, `*` o `•` — un elenco puntato;
 * - le righe che cominciano con `1.` o `1)` — un elenco numerato;
 * - gli indirizzi, che diventano collegamenti come nelle cose da fare.
 *
 * Niente tabelle, immagini o HTML: una nota resta un appunto, e ogni
 * segno in più è un modo in più di ritrovarsi un testo scritto anni fa che
 * all'improvviso si legge diverso.
 *
 * Come `collegamenti.js`, restituisce **pezzi** e non HTML: a stamparli è Vue
 * con la sua escatura, e un testo che assomiglia a un tag resta un testo. La
 * stessa regola sta in `App\Support\Testo::formattato()` per le pagine che
 * stampa il server — la scheda esportata, il PDF del verbale — e le due vanno
 * cambiate insieme.
 */

/**
 * Grassetto oppure corsivo. Il contenuto non comincia e non finisce con uno
 * spazio: «2 * 3 * 4» è una moltiplicazione, non una parola in corsivo.
 */
const ENFASI = /\*\*(\S|\S.*?\S)\*\*(?!\*)|\*([^\s*]|[^\s*].*?[^\s*])\*(?!\*)/;

/**
 * Un titolo: `# Testo`, con lo spazio come vuole il markdown. Si accetta anche
 * `#Testo` attaccato, perché è come lo scrive chi il markdown non lo conosce,
 * ma solo se dopo il cancelletto c'è una lettera e la riga ha almeno due
 * parole: «#3 rata» resta un numero e «#urgente» un'etichetta.
 * Da `####` in giù si legge come `###` — tre livelli bastano a un appunto.
 */
const TITOLO = /^\s*(#{1,6})(?:\s+(\S.*?)|(\p{L}[^\s#]*\s+\S.*?))(?:\s+#+)?\s*$/u;

const PUNTATO = /^\s*[-*•]\s+(\S.*)$/;

/** Fino a tre cifre: «2026. Anno di…» è una frase, non la voce duemilaventisei. */
const NUMERATO = /^\s*(\d{1,3})[.)]\s+(\S.*)$/;

/**
 * Una riga in pezzi: `{ testo, grassetto, corsivo, href }`.
 *
 * Prima l'enfasi e poi gli indirizzi, dentro ciascun pezzo: al contrario,
 * gli asterischi di «**https://esempio.it**» finirebbero dentro l'indirizzo.
 */
function pezziDi(riga, stile = { grassetto: false, corsivo: false }) {
    const trovato = ENFASI.exec(riga);

    if (!trovato) {
        return spezzaConLink(riga).map((pezzo) => ({ ...pezzo, ...stile }));
    }

    const dentro = trovato[1] !== undefined
        ? pezziDi(trovato[1], { ...stile, grassetto: true })
        : pezziDi(trovato[2], { ...stile, corsivo: true });

    return [
        ...pezziDi(riga.slice(0, trovato.index), stile),
        ...dentro,
        ...pezziDi(riga.slice(trovato.index + trovato[0].length), stile),
    ];
}

/**
 * Il testo in blocchi da stampare, nell'ordine in cui sono scritti.
 *
 * - `{ tipo: 'paragrafo', righe: [pezzi, …] }` — righe consecutive, con i loro
 *   a capo: chi va a capo in una nota lo fa apposta;
 * - `{ tipo: 'titolo', livello, righe: [pezzi] }` — `livello` da 1 a 3, e un
 *   titolo sta sempre da solo;
 * - `{ tipo: 'puntato', voci: [pezzi, …] }`;
 * - `{ tipo: 'numerato', da, voci: [pezzi, …] }` — `da` è il numero scritto
 *   sulla prima voce, perché un elenco che riprende da 4 deve dire 4.
 *
 * @param {string} testo
 */
export function blocchiFormattati(testo) {
    const blocchi = [];

    const aggiungi = (tipo, pezzi, extra = {}) => {
        const ultimo = blocchi.at(-1);
        const lista = tipo === 'paragrafo' ? 'righe' : 'voci';

        if (ultimo && ultimo.tipo === tipo && !ultimo.chiuso) {
            ultimo[lista].push(pezzi);
        } else {
            blocchi.push({ tipo, [lista]: [pezzi], ...extra });
        }
    };

    for (const riga of String(testo ?? '').split(/\r?\n/)) {
        if (riga.trim() === '') {
            // La riga vuota chiude il blocco: quello che segue è un altro
            // paragrafo, o un altro elenco.
            if (blocchi.length) blocchi.at(-1).chiuso = true;
            continue;
        }

        const titolo = TITOLO.exec(riga);
        const puntato = titolo ? null : PUNTATO.exec(riga);
        const numerato = titolo || puntato ? null : NUMERATO.exec(riga);

        if (titolo) {
            // Due titoli di fila sono due titoli, non uno su due righe.
            if (blocchi.length) blocchi.at(-1).chiuso = true;
            blocchi.push({
                tipo: 'titolo',
                livello: Math.min(titolo[1].length, 3),
                righe: [pezziDi(titolo[2] ?? titolo[3])],
                chiuso: true,
            });
        } else if (puntato) {
            aggiungi('puntato', pezziDi(puntato[1]));
        } else if (numerato) {
            aggiungi('numerato', pezziDi(numerato[2]), { da: Number(numerato[1]) });
        } else {
            aggiungi('paragrafo', pezziDi(riga.trim()));
        }
    }

    return blocchi;
}

/**
 * Se il testo usa davvero la formattazione: un titolo, un elenco, un
 * grassetto o un corsivo. Serve all'anteprima mentre si scrive, che per un
 * appunto di testo semplice ripeterebbe solo quello che c'è già nella casella.
 *
 * @param {string} testo
 */
export function haFormattazione(testo) {
    return blocchiFormattati(testo).some((b) => b.tipo !== 'paragrafo'
        || b.righe.some((riga) => riga.some((p) => p.grassetto || p.corsivo)));
}

/**
 * Esportazione del diagramma di Gantt come immagine.
 *
 * Il diagramma sullo schermo è HTML e CSS, e non esiste un modo affidabile di
 * fotografarlo: le soluzioni che ci provano (html2canvas e simili) reimplementano
 * un motore di rendering e sbagliano proprio sulle cose che qui contano —
 * bordi tratteggiati, sovrapposizioni, testo troncato.
 *
 * Quindi l'immagine non è una fotografia ma un **secondo disegno**, in SVG,
 * fatto dagli stessi dati. Costa un po' di codice ripetuto ma dà un risultato
 * prevedibile, vettoriale, stampabile e senza dipendenze aggiunte.
 *
 * L'SVG contiene solo forme e testo — niente immagini esterne, niente
 * foreignObject — ed è questo che permette di rasterizzarlo in PNG senza che
 * il canvas venga marcato come "sporco" e diventi illeggibile.
 */

import { etichettaTratto, tratti } from './interruzioni';
import { periodiConInterferenze } from './interferenze';

const GIORNO_MS = 86_400_000;

const ALTEZZA_RIGA = 30;
const ALTEZZA_MESI = 24;
const ALTEZZA_SETTIMANE = 20;
const ALTEZZA_GIORNI = 20;
// I numeri dei giorni girati in verticale: ci stanno fino a quattro cifre.
const ALTEZZA_GIORNI_RUOTATI = 30;
const DIMENSIONE_GIORNI = 9;
const LARGHEZZA_NOMI = 230;
const MARGINE = 16;
const ALTEZZA_TITOLO = 42;

const COLORE_TESTO = '#1c2733';
const COLORE_TENUE = '#6b7280';
const COLORE_BORDO = '#e2e6ec';
const COLORE_GRIGLIA = '#f1f4f7';
const COLORE_FESTIVO = '#fafbfc';
// Lo stesso rosso del rettangolo a schermo.
const COLORE_INTERFERENZA = '#d62828';

function aGiorno(valore) {
    const [a, m, g] = String(valore).slice(0, 10).split('-').map(Number);
    return Date.UTC(a, m - 1, g);
}

/** `&`, `<` e `>` dentro un nome romperebbero l'XML. */
function esc(testo) {
    return String(testo ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

/**
 * Tronca un'etichetta che non entra nello spazio disponibile.
 * L'SVG non sa fare `text-overflow`, quindi il taglio va deciso qui: la stima
 * a 0,58 em per carattere è grossolana ma sta sempre dalla parte giusta con i
 * caratteri di sistema.
 */
function tronca(testo, larghezza, dimensione) {
    const massimo = Math.floor(larghezza / (dimensione * 0.58));

    return testo.length <= massimo ? testo : `${testo.slice(0, Math.max(1, massimo - 1))}…`;
}

/**
 * Quanto occuperà una scritta, all'incirca.
 *
 * Lo stesso fattore che usa `tronca` qui sopra: 0.58 volte il corpo per
 * carattere. Non è la misura vera — quella la darebbe il canvas — ma le due
 * funzioni devono stimare **allo stesso modo**, o una troncherebbe ciò che
 * l'altra ha deciso che ci stava.
 */
function larghezzaStimata(testo, dimensione) {
    return (testo ?? '').length * dimensione * 0.58;
}

/**
 * Costruisce l'SVG del diagramma.
 *
 * @param {object} opzioni
 * @param {Array}  opzioni.righe          [{ lavorazione, livello }]
 * @param {number} opzioni.pixelPerGiorno larghezza di un giorno
 * @param {string} opzioni.scala          'reale' | 'relativa'
 * @param {string} opzioni.dataZero       giorno che vale "Giorno 1"
 * @param {string} opzioni.titolo         intestazione dell'immagine
 * @param {Array}  [opzioni.interferenze] rettangoli di `rettangoliInterferenze`, sull'intero programma
 * @param {number} [opzioni.rigaIniziale] quale riga del programma è la prima di `righe`
 * @returns {string|null} l'SVG, o null se non c'è niente di collocato nel tempo
 */
export function costruisciSvg({
    righe, pixelPerGiorno, scala, dataZero, titolo, sottotitolo = null, finestra = null, legenda = null,
    interferenze = null, rigaIniziale = 0,
}) {
    const relativa = scala === 'relativa';
    const estremi = finestra ?? estremiDa(righe, relativa, dataZero);

    if (!estremi) return null;

    const { dal, al } = estremi;
    const totaleGiorni = Math.round((al - dal) / GIORNO_MS);

    if (totaleGiorni <= 0) return null;

    // Nell'immagine i giorni si mostrano solo se restano leggibili: il PNG non
    // si può ingrandire come lo schermo.
    const mostraGiorni = pixelPerGiorno >= 14;

    const numeroGiorno = (tempo) => (dataZero
        ? Math.round((tempo - aGiorno(dataZero)) / GIORNO_MS) + 1
        : 1);

    // Dal giorno 100 in su, nella scala relativa, tre cifre non stanno in una
    // colonna di 14 px e si toccano con quelle accanto: si girano in verticale.
    // Vale per tutto il foglio, non per i soli numeri lunghi, o la riga
    // cambierebbe verso a metà.
    const cifre = relativa
        ? Math.max(String(numeroGiorno(dal)).length, String(numeroGiorno(al - GIORNO_MS)).length)
        : 2;
    const ruotaGiorni = mostraGiorni && cifre * DIMENSIONE_GIORNI * 0.62 > pixelPerGiorno - 2;
    const altezzaGiorni = ruotaGiorni ? ALTEZZA_GIORNI_RUOTATI : ALTEZZA_GIORNI;

    const altezzaTestata = ALTEZZA_MESI
        + (relativa ? ALTEZZA_SETTIMANE : 0)
        + (mostraGiorni ? altezzaGiorni : 0);

    const larghezzaTempo = totaleGiorni * pixelPerGiorno;
    const larghezza = LARGHEZZA_NOMI + larghezzaTempo + MARGINE * 2;
    const altezzaCorpo = righe.length * ALTEZZA_RIGA;
    // Senza titolo il suo spazio non si tiene: nel PDF lo dice il cartiglio,
    // e una fascia bianca in cima a ogni foglio ruberebbe righe.
    const altezzaTitolo = titolo ? ALTEZZA_TITOLO : 0;
    // La legenda va sotto il diagramma, a capo quando le voci non stanno in
    // una riga: la sua altezza si conosce solo dopo averle disposte.
    const fasciaLegenda = legenda?.length
        ? disponiLegenda(legenda, larghezza - MARGINE * 2)
        : null;
    const altezzaLegenda = fasciaLegenda ? fasciaLegenda.altezza + 14 : 0;
    const altezza = altezzaTitolo + altezzaTestata + altezzaCorpo + altezzaLegenda + MARGINE * 2;

    const x0 = MARGINE + LARGHEZZA_NOMI;
    const y0 = MARGINE + altezzaTitolo + altezzaTestata;

    const giorni = Array.from({ length: totaleGiorni }, (_, i) => {
        const tempo = dal + i * GIORNO_MS;
        const data = new Date(tempo);
        const settimana = data.getUTCDay();

        return {
            i,
            data,
            relativo: numeroGiorno(tempo),
            festivo: settimana === 0 || settimana === 6,
        };
    });

    const parti = [];

    parti.push(`<rect width="${larghezza}" height="${altezza}" fill="#ffffff"/>`);

    if (titolo) {
        parti.push(testo(MARGINE, MARGINE + 17, esc(titolo), {
            dimensione: 15, peso: 700, colore: COLORE_TESTO,
        }));
    }

    // Su un'esportazione spezzata dice quale foglio è e che periodo copre:
    // senza, tre fogli identici nell'aspetto sono indistinguibili.
    if (titolo && sottotitolo) {
        parti.push(testo(MARGINE, MARGINE + 31, esc(sottotitolo), {
            dimensione: 11, peso: 400, colore: COLORE_TENUE,
        }));
    }

    // --- Intestazione ----------------------------------------------------

    const yTestata = MARGINE + altezzaTitolo;
    parti.push(...intestazione({
        giorni, relativa, x0, y: yTestata, pixelPerGiorno, mostraGiorni, ruotaGiorni, altezzaGiorni,
    }));

    // --- Griglia ---------------------------------------------------------

    giorni.forEach((g) => {
        const x = x0 + g.i * pixelPerGiorno;

        if (g.festivo) {
            parti.push(`<rect x="${x}" y="${y0}" width="${pixelPerGiorno}" height="${altezzaCorpo}" fill="${COLORE_FESTIVO}"/>`);
        }

        parti.push(`<line x1="${x}" y1="${y0}" x2="${x}" y2="${y0 + altezzaCorpo}" stroke="${COLORE_GRIGLIA}" stroke-width="1"/>`);
    });

    // I giorni con interferenze, tinti per tutta l'altezza come a schermo:
    // sotto le barre, ritagliati al foglio.
    periodiConInterferenze(interferenze ?? []).forEach((p) => {
        const da = Math.max(p.dal, dal);
        const a = Math.min(p.al, al - GIORNO_MS);

        if (da > a) return;

        const px = x0 + ((da - dal) / GIORNO_MS) * pixelPerGiorno;
        const pw = ((a - da) / GIORNO_MS + 1) * pixelPerGiorno;

        parti.push(`<rect x="${px}" y="${y0}" width="${pw}" height="${altezzaCorpo}" fill="${COLORE_INTERFERENZA}" fill-opacity=".09"/>`);
    });

    // --- Righe -----------------------------------------------------------

    righe.forEach((riga, i) => {
        const y = y0 + i * ALTEZZA_RIGA;
        const l = riga.lavorazione;

        parti.push(`<line x1="${MARGINE}" y1="${y}" x2="${x0 + larghezzaTempo}" y2="${y}" stroke="${COLORE_GRIGLIA}" stroke-width="1"/>`);

        const rientro = riga.livello > 0 ? 14 : 0;
        const etichetta = (riga.livello > 0 ? '└─ ' : '') + l.nome;

        // Attenuato quando la lavorazione non è collocata: sul foglio stampato
        // una riga senza barra deve dire «manca la data», non «l'ho persa».
        const collocata = Boolean(l.data_inizio);

        parti.push(testo(
            MARGINE + rientro,
            y + ALTEZZA_RIGA / 2 + 4,
            esc(tronca(etichetta, LARGHEZZA_NOMI - rientro - 8, 11.5)),
            {
                dimensione: 11.5,
                peso: riga.livello > 0 ? 400 : 600,
                colore: collocata ? COLORE_TESTO : COLORE_TENUE,
            }
        ));

        if (!l.data_inizio) return;

        const inizio = aGiorno(l.data_inizio);
        const fine = aGiorno(l.data_fine);

        // Fuori dalla finestra di questo foglio: la riga resta (con il suo
        // nome, così i fogli si affiancano) ma la barra non c'è.
        if (fine < dal || inizio > al - GIORNO_MS) return;

        // Ritagliata al foglio: una barra che continua oltre il bordo va
        // tagliata, non fatta sbordare fuori dal disegno.
        const inizioVisibile = Math.max(inizio, dal);
        const fineVisibile = Math.min(fine, al - GIORNO_MS);

        const bx = x0 + ((inizioVisibile - dal) / GIORNO_MS) * pixelPerGiorno;
        const bw = Math.max(((fineVisibile - inizioVisibile) / GIORNO_MS + 1) * pixelPerGiorno, 4);
        const altezzaBarra = riga.livello > 0 ? 12 : 18;
        const by = y + (ALTEZZA_RIGA - altezzaBarra) / 2;
        // Il colore esplicito viene prima dell'assegnatario: una pratica
        // edilizia non ha un'impresa incaricata ma ha un colore suo, e sul
        // foglio dev'essere lo stesso che si vede a schermo.
        const colore = l.colore ?? l.assegnatario?.colore ?? '#7a8794';

        // Una milestone è un rombo centrato sul giorno: sul foglio come sullo
        // schermo, altrimenti l'immagine racconterebbe un piano diverso da
        // quello che l'utente ha davanti.
        if (l.tipo === 'milestone') {
            const lato = riga.livello > 0 ? 11 : 14;
            const cx = bx + pixelPerGiorno / 2;
            const cy = y + ALTEZZA_RIGA / 2;
            const r = lato * Math.SQRT2 / 2;   // dal lato alla mezza diagonale

            parti.push(
                `<polygon points="${cx},${cy - r} ${cx + r},${cy} ${cx},${cy + r} ${cx - r},${cy}"`
                + ` fill="${l.confermata ? colore : 'none'}" stroke="${colore}" stroke-width="1.5"`
                + (l.confermata ? '' : ' stroke-dasharray="3 2"')
                + '/>'
            );

            // Il nome a destra della punta, come sullo schermo; solo se ci sta
            // fino al bordo del foglio, per la stessa ragione delle barre.
            const dimensione = riga.livello > 0 ? 9 : 10.5;
            const xNome = cx + r + 5;

            if (xNome + larghezzaStimata(l.nome, dimensione) <= x0 + larghezzaTempo) {
                parti.push(testo(xNome, cy + 3.5, esc(l.nome), { dimensione, peso: 600, colore }));
            }

            return;
        }

        // La barra a pezzi: uno per ogni tratto di lavoro, con un filo
        // tratteggiato nelle pause, come a schermo. Senza interruzioni è un
        // pezzo solo e il disegno è quello di sempre.
        const segmenti = tratti(l).map((t) => ({
            inizio: aGiorno(t.dal),
            fine: aGiorno(t.al),
            nome: t.nome,
        }));
        const giorniDi = (sg) => (sg.fine - sg.inizio) / GIORNO_MS + 1;
        let fatti = (segmenti.reduce((somma, sg) => somma + giorniDi(sg), 0) * (l.avanzamento ?? 0)) / 100;
        let primoPezzo = null;
        let primoPezzoX = 0;
        let primoNome = null;   // il nome del primo pezzo che cade in questo foglio

        segmenti.forEach((sg, k) => {
            // L'avanzamento si consuma sui giorni di lavoro, anche su quelli
            // che cadono fuori da questo foglio.
            const fattiQui = Math.max(0, Math.min(giorniDi(sg), fatti));
            fatti -= fattiQui;

            const successivo = segmenti[k + 1];

            if (successivo) {
                const daPausa = Math.max(sg.fine + GIORNO_MS, dal);
                const aPausa = Math.min(successivo.inizio, al);

                if (aPausa > daPausa) {
                    const px = x0 + ((daPausa - dal) / GIORNO_MS) * pixelPerGiorno;
                    const pw = ((aPausa - daPausa) / GIORNO_MS) * pixelPerGiorno;
                    const py = by + altezzaBarra / 2;

                    parti.push(`<line x1="${px}" y1="${py}" x2="${px + pw}" y2="${py}" stroke="${colore}" stroke-width="1.5" stroke-dasharray="3 2" opacity=".7"/>`);
                }
            }

            if (sg.fine < dal || sg.inizio > al - GIORNO_MS) return;

            const da = Math.max(sg.inizio, dal);
            const a = Math.min(sg.fine, al - GIORNO_MS);
            const px = x0 + ((da - dal) / GIORNO_MS) * pixelPerGiorno;
            const pw = Math.max(((a - da) / GIORNO_MS + 1) * pixelPerGiorno, 4);

            // Il primo pezzo del foglio porta il nome della barra, più sotto;
            // i successivi, se hanno un nome loro, lo scrivono dentro di sé.
            const nomeQui = primoPezzo !== null && k > 0 ? sg.nome : '';

            if (primoPezzo === null) {
                primoPezzo = pw;
                primoPezzoX = px;
                primoNome = segmenti.length > 1 ? sg.nome : null;
            }

            parti.push(
                `<rect x="${px}" y="${by}" width="${pw}" height="${altezzaBarra}" rx="3"`
                + ` fill="${l.confermata ? colore : 'none'}" stroke="${colore}" stroke-width="1.5"`
                + (l.confermata ? '' : ' stroke-dasharray="4 3"')
                + '/>'
            );

            // La parte fatta, ritagliata a questo foglio: comincia dove
            // comincia il pezzo e si ferma dopo i giorni che gli spettano.
            if (fattiQui > 0 && l.confermata) {
                const fineFatto = Math.min(sg.inizio + fattiQui * GIORNO_MS, al);
                const fw = ((fineFatto - da) / GIORNO_MS) * pixelPerGiorno;

                if (fw > 0) {
                    parti.push(`<rect x="${px}" y="${by}" width="${Math.min(fw, pw)}" height="${altezzaBarra}" rx="3" fill="rgba(0,0,0,.22)"/>`);
                }
            }

            if (nomeQui && pw > 30) {
                const dimensionePezzo = riga.livello > 0 ? 9 : 10.5;

                parti.push(testo(px + 5, by + altezzaBarra / 2 + 3.5,
                    esc(tronca(nomeQui, pw - 10, dimensionePezzo)),
                    { dimensione: dimensionePezzo, peso: 600, colore: l.confermata ? '#ffffff' : colore }));
            }
        });

        // Sul primo pezzo il nome della lavorazione, e accanto quello del
        // pezzo se ne ha uno.
        const nome = etichettaTratto(l, { nome: primoNome }, 0);

        // Il nome dentro la barra deve stare nel primo pezzo: scritto sopra una
        // pausa sarebbe bianco sul bianco del foglio.
        const spazioDentro = segmenti.length > 1 ? (primoPezzo ?? 0) : bw;

        // Il nome: dentro la barra se ci sta, altrimenti **a destra**, come
        // sullo schermo. Fuori si scrive col colore della lavorazione: il bianco
        // che si legge sul pieno sarebbe invisibile sul foglio.
        const dimensione = riga.livello > 0 ? 9 : 10.5;
        const servono = larghezzaStimata(nome, dimensione);

        if (servono <= spazioDentro - 10) {
            parti.push(testo(bx + 5, by + altezzaBarra / 2 + 3.5, esc(nome),
                { dimensione, peso: 600, colore: l.confermata ? '#ffffff' : colore }));
        } else if (bx + bw + 6 + larghezzaStimata(l.nome, dimensione) <= x0 + larghezzaTempo) {
            // Fuori solo se c'è posto fino al bordo del foglio: una scritta
            // tagliata dal margine è peggio di una troncata con criterio.
            // Fuori, in fondo alla barra, va il solo nome della lavorazione:
            // quello del primo pezzo lì si leggerebbe come il nome della fine,
            // e lo scrive il pezzo dentro di sé.
            parti.push(testo(bx + bw + 6, by + altezzaBarra / 2 + 3.5, esc(l.nome),
                { dimensione, peso: 600, colore }));

            if (primoNome && primoPezzo > 30) {
                parti.push(testo(primoPezzoX + 5, by + altezzaBarra / 2 + 3.5,
                    esc(tronca(primoNome, primoPezzo - 10, dimensione)),
                    { dimensione, peso: 600, colore: l.confermata ? '#ffffff' : colore }));
            }
        } else if (spazioDentro > 46) {
            parti.push(testo(bx + 5, by + altezzaBarra / 2 + 3.5,
                esc(tronca(l.nome, spazioDentro - 10, dimensione)),
                { dimensione, peso: 600, colore: l.confermata ? '#ffffff' : colore }));
        }
    });

    // --- Interferenze -------------------------------------------------------
    //
    // I rettangoli di `rettangoliInterferenze`, calcolati sull'intero programma
    // e non su questo foglio: un foglio del PDF ha solo una parte delle righe,
    // e due lavorazioni che si incontrano a cavallo di due fogli vanno segnate
    // su tutti e due. `rigaIniziale` dice quale riga del programma è la prima
    // qui; il rettangolo si ritaglia alle righe e ai giorni del foglio.

    (interferenze ?? []).forEach((r) => {
        const prima = Math.max(r.prima - rigaIniziale, 0);
        const ultima = Math.min(r.ultima - rigaIniziale, righe.length - 1);
        const da = Math.max(r.dal, dal);
        const a = Math.min(r.al, al - GIORNO_MS);

        if (prima > ultima || da > a) return;

        const rx = x0 + ((da - dal) / GIORNO_MS) * pixelPerGiorno;
        const rw = ((a - da) / GIORNO_MS + 1) * pixelPerGiorno;
        const ry = y0 + prima * ALTEZZA_RIGA + 2;
        const rh = (ultima - prima + 1) * ALTEZZA_RIGA - 4;

        parti.push(`<rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" rx="2"`
            + ` fill="${COLORE_INTERFERENZA}" fill-opacity=".07" stroke="${COLORE_INTERFERENZA}" stroke-width="2.6"/>`);
    });

    parti.push(`<line x1="${MARGINE}" y1="${y0 + altezzaCorpo}" x2="${x0 + larghezzaTempo}" y2="${y0 + altezzaCorpo}" stroke="${COLORE_BORDO}" stroke-width="1"/>`);
    parti.push(`<line x1="${x0}" y1="${MARGINE + altezzaTitolo}" x2="${x0}" y2="${y0 + altezzaCorpo}" stroke="${COLORE_BORDO}" stroke-width="1"/>`);

    if (fasciaLegenda) {
        parti.push(...disegnaLegenda(fasciaLegenda, MARGINE, y0 + altezzaCorpo + 14));
    }

    return `<svg xmlns="http://www.w3.org/2000/svg" width="${larghezza}" height="${altezza}"`
        + ` viewBox="0 0 ${larghezza} ${altezza}" font-family="system-ui, -apple-system, Segoe UI, Roboto, sans-serif">`
        + parti.join('')
        + '</svg>';
}

/**
 * Chi esegue cosa, con il suo colore: le voci della legenda.
 *
 * Una per assegnatario, in ordine alfabetico, come nel PDF
 * (`StampaGanttController::legenda`). Le pratiche edilizie non ci sono: non
 * hanno un'impresa, e il loro rombo porta già il nome accanto.
 *
 * @param {Array} righe [{ lavorazione, livello }]
 * @returns {Array<{nome:string, colore:string}>}
 */
export function vociLegenda(righe) {
    const perNome = new Map();

    righe.forEach(({ lavorazione }) => {
        const a = lavorazione.assegnatario;

        if (a?.nome && !perNome.has(a.nome)) {
            perNome.set(a.nome, { nome: a.nome, colore: a.colore ?? '#7a8794' });
        }
    });

    return [...perNome.values()].sort((x, y) => x.nome.localeCompare(y.nome, 'it'));
}

/** La voce di legenda del rettangolo delle interferenze, in coda alle imprese. */
export const VOCE_INTERFERENZE = { nome: 'Lavorazioni contemporanee (interferenze)', colore: COLORE_INTERFERENZA, contorno: true };

const LEGENDA_DIMENSIONE = 11;
const LEGENDA_RIGA = 18;
const LEGENDA_QUADRATO = 10;
const LEGENDA_PAROLA = 'Legenda';

/**
 * Dispone le voci della legenda in righe larghe al più `larghezza`, andando a
 * capo come un testo. Le righe dopo la prima cominciano sotto la prima voce,
 * non sotto la parola «Legenda»: così la colonna di sinistra resta pulita.
 */
function disponiLegenda(voci, larghezza) {
    const rientro = larghezzaStimata(LEGENDA_PAROLA, LEGENDA_DIMENSIONE) + 14;
    const spazio = Math.max(60, larghezza - rientro);
    const righe = [[]];
    let x = 0;

    voci.forEach((voce) => {
        const testoMassimo = spazio - LEGENDA_QUADRATO - 5;
        const nome = tronca(voce.nome, testoMassimo, LEGENDA_DIMENSIONE);
        const occupa = LEGENDA_QUADRATO + 5 + larghezzaStimata(nome, LEGENDA_DIMENSIONE) + 18;

        if (x > 0 && x + occupa - 18 > spazio) {
            righe.push([]);
            x = 0;
        }

        righe[righe.length - 1].push({ nome, colore: voce.colore, contorno: voce.contorno, x: rientro + x });
        x += occupa;
    });

    return { righe, altezza: righe.length * LEGENDA_RIGA };
}

function disegnaLegenda({ righe }, x, y) {
    const parti = [testo(x, y + 10, LEGENDA_PAROLA, {
        dimensione: LEGENDA_DIMENSIONE, peso: 700, colore: COLORE_TENUE,
    })];

    righe.forEach((riga, r) => {
        const yRiga = y + r * LEGENDA_RIGA;

        riga.forEach((voce) => {
            // Una voce a contorno è un segno sul diagramma e non un'impresa:
            // il quadrato vuoto dice che si disegna attorno, non che è pieno.
            parti.push(voce.contorno
                ? `<rect x="${x + voce.x + 0.8}" y="${yRiga + 1.8}" width="${LEGENDA_QUADRATO - 1.6}" height="${LEGENDA_QUADRATO - 1.6}" rx="2" fill="none" stroke="${esc(voce.colore)}" stroke-width="1.6"/>`
                : `<rect x="${x + voce.x}" y="${yRiga + 1}" width="${LEGENDA_QUADRATO}" height="${LEGENDA_QUADRATO}" rx="2" fill="${esc(voce.colore)}"/>`);
            parti.push(testo(x + voce.x + LEGENDA_QUADRATO + 5, yRiga + 10, esc(voce.nome), {
                dimensione: LEGENDA_DIMENSIONE, peso: 400, colore: COLORE_TESTO,
            }));
        });
    });

    return parti;
}

/**
 * La legenda da sola, in un'immagine a parte: un elenco in colonna, da
 * mettere accanto a un diagramma esportato senza o da appendere vicino ai
 * fogli stampati.
 *
 * @returns {string|null} l'SVG, o null se nessuna lavorazione ha un incaricato
 */
export function costruisciSvgLegenda({ voci, titolo = null }) {
    if (!voci.length) return null;

    const RIGA = 24;
    const DIMENSIONE = 12.5;
    const altezzaTitolo = titolo ? 50 : 28;
    const larghezzaTesti = Math.max(
        larghezzaStimata('Legenda delle imprese', 15),
        titolo ? larghezzaStimata(titolo, 11) : 0,
        ...voci.map((v) => 14 + 8 + larghezzaStimata(v.nome, DIMENSIONE)),
    );
    const larghezza = Math.ceil(Math.max(240, larghezzaTesti + MARGINE * 2));
    const altezza = altezzaTitolo + voci.length * RIGA + MARGINE * 2;

    const parti = [
        `<rect width="${larghezza}" height="${altezza}" fill="#ffffff"/>`,
        testo(MARGINE, MARGINE + 17, 'Legenda delle imprese', { dimensione: 15, peso: 700, colore: COLORE_TESTO }),
    ];

    if (titolo) {
        parti.push(testo(MARGINE, MARGINE + 33, esc(titolo), { dimensione: 11, peso: 400, colore: COLORE_TENUE }));
    }

    voci.forEach((voce, i) => {
        const y = MARGINE + altezzaTitolo + i * RIGA;

        parti.push(`<rect x="${MARGINE}" y="${y + 3}" width="14" height="14" rx="3" fill="${esc(voce.colore)}"/>`);
        parti.push(testo(MARGINE + 22, y + 14.5, esc(voce.nome), { dimensione: DIMENSIONE, peso: 400, colore: COLORE_TESTO }));
    });

    return `<svg xmlns="http://www.w3.org/2000/svg" width="${larghezza}" height="${altezza}"`
        + ` viewBox="0 0 ${larghezza} ${altezza}" font-family="system-ui, -apple-system, Segoe UI, Roboto, sans-serif">`
        + parti.join('')
        + '</svg>';
}

/**
 * Estremi temporali dell'intero diagramma, con il respiro ai lati.
 * Restituisce null se nessuna lavorazione è collocata nel tempo.
 */
function estremiDa(righe, relativa, dataZero) {
    const datate = righe.filter((r) => r.lavorazione.data_inizio && r.lavorazione.data_fine);

    if (!datate.length) return null;

    let dal = Math.min(...datate.map((r) => aGiorno(r.lavorazione.data_inizio))) - 2 * GIORNO_MS;

    // Nella scala relativa l'asse non comincia mai prima del Giorno 1: il
    // margine di cortesia produrrebbe caselle numerate 0 e -1.
    if (relativa && dataZero) dal = Math.max(dal, aGiorno(dataZero));

    const al = Math.max(...datate.map((r) => aGiorno(r.lavorazione.data_fine))) + 3 * GIORNO_MS;

    return { dal, al };
}

/**
 * Divide il periodo in fogli da tre mesi.
 *
 * I tagli cadono su confini di mese, non ogni 90 giorni esatti: fogli che
 * cominciano a metà mese sono impossibili da rileggere affiancati, ed è
 * esattamente quello che si fa con un cronoprogramma stampato.
 *
 * Nella scala relativa il mese vale quattro settimane, come nell'intestazione:
 * un foglio copre dunque dodici settimane esatte e i tagli cadono a inizio
 * settimana.
 *
 * @returns {Array<{dal:number, al:number, etichetta:string}>}
 */
export function finestreTrimestrali({ righe, scala, dataZero }) {
    return finestre({ righe, scala, dataZero, mesi: 3 });
}

/**
 * Come `finestreTrimestrali`, ma di `mesi` mesi l'una: il PDF su A4 ne mette
 * due per foglio, perché tre in larghezza su un A4 rimpicciolirebbero i nomi
 * fino a non leggerli.
 */
export function finestre({ righe, scala, dataZero, mesi = 3 }) {
    const relativa = scala === 'relativa';
    const estremi = estremiDa(righe, relativa, dataZero);

    if (!estremi) return [];

    const tagli = relativa
        ? tagliRelativi(estremi, dataZero, mesi)
        : tagliDiCalendario(estremi, mesi);

    return tagli
        .map(({ dal, al }) => ({
            dal: Math.max(dal, estremi.dal),
            al: Math.min(al, estremi.al),
        }))
        // Un foglio senza nemmeno una barra è carta sprecata: capita in coda,
        // dove il margine di cortesia sconfina di qualche giorno nel trimestre
        // successivo.
        .filter((f) => f.al > f.dal && contieneLavorazioni(righe, f))
        .map((f) => ({
            ...f,
            // L'etichetta descrive il periodo **effettivamente disegnato**, non
            // il trimestre nominale: un foglio che comincia a febbraio non deve
            // dire "gennaio".
            etichetta: relativa ? etichettaRelativa(f, dataZero) : etichettaReale(f),
        }));
}

/** Vero se almeno una lavorazione si affaccia dentro la finestra. */
function contieneLavorazioni(righe, { dal, al }) {
    return righe.some((r) => {
        const l = r.lavorazione;
        if (!l.data_inizio || !l.data_fine) return false;

        return aGiorno(l.data_fine) >= dal && aGiorno(l.data_inizio) < al;
    });
}

/** Tagli ogni dodici settimane a partire dal Giorno 1. */
function tagliRelativi({ dal, al }, dataZero, mesi = 3) {
    const zero = dataZero ? aGiorno(dataZero) : dal;
    const PASSO = mesi * 28 * GIORNO_MS;
    const tagli = [];

    let inizio = zero + Math.floor((dal - zero) / PASSO) * PASSO;

    while (inizio < al) {
        tagli.push({ dal: inizio, al: inizio + PASSO });
        inizio += PASSO;
    }

    return tagli;
}

/** Tagli sui trimestri di calendario: gennaio, aprile, luglio, ottobre. */
function tagliDiCalendario({ dal, al }, mesi = 3) {
    const primo = new Date(dal);
    let anno = primo.getUTCFullYear();
    let mese = Math.floor(primo.getUTCMonth() / mesi) * mesi;
    const tagli = [];

    while (Date.UTC(anno, mese, 1) < al) {
        tagli.push({ dal: Date.UTC(anno, mese, 1), al: Date.UTC(anno, mese + mesi, 1) });

        mese += mesi;
        if (mese > 11) { mese -= 12; anno += 1; }
    }

    return tagli;
}

function etichettaReale({ dal, al }) {
    const primo = new Date(dal);
    const ultimo = new Date(al - GIORNO_MS);

    const da = nomeMese(primo.getUTCFullYear(), primo.getUTCMonth());
    const a = nomeMese(ultimo.getUTCFullYear(), ultimo.getUTCMonth());

    return da === a ? da : `${da} – ${a}`;
}

function etichettaRelativa({ dal, al }, dataZero) {
    const zero = dataZero ? aGiorno(dataZero) : dal;
    const meseDi = (tempo) => Math.floor((tempo - zero) / (28 * GIORNO_MS)) + 1;

    const da = meseDi(dal);
    const a = meseDi(al - GIORNO_MS);

    return da === a ? `Mese ${da}` : `Mesi ${da}–${a}`;
}

function nomeMese(anno, mese) {
    return new Date(Date.UTC(anno, mese, 1))
        .toLocaleDateString('it-IT', { month: 'long', year: 'numeric', timeZone: 'UTC' });
}

/**
 * Il diagramma spezzato in fogli da tre mesi.
 *
 * Ogni foglio ripete **tutte** le righe con i loro nomi, comprese quelle che in
 * quel periodo non hanno lavorazioni: è ciò che permette di affiancare i fogli
 * e leggerli come un unico diagramma. Le barre che attraversano il confine sono
 * ritagliate al bordo e ricompaiono sul foglio successivo.
 *
 * @returns {Array<{svg:string, etichetta:string, indice:number, totale:number}>}
 */
export function costruisciSvgSpezzato(opzioni) {
    const finestre = finestreTrimestrali(opzioni);

    return finestre
        .map((finestra, i) => ({
            svg: costruisciSvg({
                ...opzioni,
                finestra,
                sottotitolo: `Foglio ${i + 1} di ${finestre.length} · ${finestra.etichetta}`,
            }),
            etichetta: finestra.etichetta,
            indice: i + 1,
            totale: finestre.length,
        }))
        .filter((f) => f.svg !== null);
}

/**
 * Le carte del PDF: quanto spazio c'è per il diagramma, in millimetri, e
 * quanti mesi ci stanno in larghezza restando leggibili.
 *
 * Le misure sono quelle della pagina meno margini, cartiglio e piede di
 * `pdf/gantt.blade.php`, con un po' di respiro: se il disegno risultasse più
 * alto dello spazio, dompdf lo porterebbe alla pagina dopo lasciando un foglio
 * con il solo titolo.
 */
const CARTE = {
    a3: { larghezza: 400, altezza: 238, mesi: 3 },
    a4: { larghezza: 277, altezza: 150, mesi: 2 },
};

/** I giorni bastano a leggere la data di ogni barra: sotto i 14 px non ci stanno. */
const PIXEL_PER_GIORNO_PDF = 14;

/**
 * I fogli del diagramma per il PDF.
 *
 * Due tagli, come si fa con un cronoprogramma da appendere:
 *
 * - **nel tempo**, a confini di mese (tre per foglio su A3, due su A4);
 * - **nelle righe**, quando non ci stanno tutte in altezza: il foglio dopo
 *   riprende dalla riga successiva, con la stessa testata dei mesi.
 *
 * La **scala è la stessa per tutti i fogli**: un millimetro vale lo stesso
 * numero di giorni su ognuno, e i fogli si affiancano. Un trimestre corto in
 * coda al programma esce più stretto, non stirato.
 *
 * Un pezzo di righe che in quel periodo non ha nemmeno una barra non si stampa:
 * l'etichetta di ogni foglio dice quali righe e quale periodo contiene, quindi
 * il buco non si confonde con una pagina persa.
 *
 * @returns {Array<{svg:string, etichetta:string, larghezza_mm:number}>}
 */
export function costruisciFogliPdf({ righe, scala, dataZero, carta = 'a3', interferenze = null }) {
    const formato = CARTE[carta] ?? CARTE.a3;
    const relativa = scala === 'relativa';
    const periodi = finestre({ righe, scala, dataZero, mesi: formato.mesi });

    if (!periodi.length) return [];

    // La larghezza di un periodo pieno decide la scala di tutti.
    const giorniMassimi = relativa ? formato.mesi * 28 : formato.mesi * 31;
    const larghezzaPiena = LARGHEZZA_NOMI + MARGINE * 2 + giorniMassimi * PIXEL_PER_GIORNO_PDF;
    const mmPerPx = formato.larghezza / larghezzaPiena;

    // Nella scala relativa i giorni possono uscire girati, più alti: le righe
    // per foglio si contano su quella testata, uguale per tutti i fogli.
    const testata = ALTEZZA_MESI + (relativa ? ALTEZZA_SETTIMANE + ALTEZZA_GIORNI_RUOTATI : ALTEZZA_GIORNI);
    const righePerFoglio = Math.max(
        1,
        Math.floor((formato.altezza / mmPerPx - testata - MARGINE * 2) / ALTEZZA_RIGA),
    );

    const pezzi = [];
    for (let da = 0; da < righe.length; da += righePerFoglio) {
        pezzi.push({ da, a: Math.min(da + righePerFoglio, righe.length) });
    }

    const fogli = [];

    periodi.forEach((periodo) => {
        pezzi.forEach(({ da, a }) => {
            const blocco = righe.slice(da, a);

            if (!contieneLavorazioni(blocco, periodo)) return;

            const svg = costruisciSvg({
                righe: blocco,
                pixelPerGiorno: PIXEL_PER_GIORNO_PDF,
                scala,
                dataZero,
                titolo: null,
                finestra: periodo,
                interferenze,
                rigaIniziale: da,
            });

            if (!svg) return;

            const larghezzaPx = Number(svg.match(/width="([\d.]+)"/)[1]);

            fogli.push({
                svg,
                etichetta: pezzi.length > 1
                    ? `${periodo.etichetta} · righe ${da + 1}–${a} di ${righe.length}`
                    : periodo.etichetta,
                larghezza_mm: Math.round(larghezzaPx * mmPerPx * 10) / 10,
            });
        });
    });

    return fogli;
}

function testo(x, y, contenuto, { dimensione, peso, colore, ancora = 'start' }) {
    return `<text x="${x}" y="${y}" font-size="${dimensione}" font-weight="${peso}"`
        + ` fill="${colore}" text-anchor="${ancora}">${contenuto}</text>`;
}

/** Le righe dell'intestazione, accorpando i giorni con la stessa etichetta. */
function intestazione({ giorni, relativa, x0, y, pixelPerGiorno, mostraGiorni, ruotaGiorni, altezzaGiorni }) {
    const parti = [];

    const accorpa = (chiaveDi) => {
        const blocchi = [];

        giorni.forEach((g) => {
            const chiave = chiaveDi(g);
            const ultimo = blocchi[blocchi.length - 1];

            if (ultimo && ultimo.chiave === chiave) ultimo.giorni += 1;
            else blocchi.push({ chiave, giorni: 1, da: g.i });
        });

        return blocchi;
    };

    const disegna = (blocchi, yRiga, altezzaRiga, dimensione, parola) => {
        // La parola va sul primo blocco che la contiene per intero: ai bordi
        // i blocchi sono tagliati e ci finirebbe troncata.
        const servono = parola ? (parola.length + 4) * dimensione * 0.58 : 0;
        const conLaParola = parola
            ? blocchi.findIndex((b) => b.giorni * pixelPerGiorno >= servono)
            : -1;

        blocchi.forEach((b, i) => {
            const x = x0 + b.da * pixelPerGiorno;
            const w = b.giorni * pixelPerGiorno;
            const etichetta = i === conLaParola ? `${parola} ${b.chiave}` : String(b.chiave);

            parti.push(`<line x1="${x}" y1="${yRiga}" x2="${x}" y2="${yRiga + altezzaRiga}" stroke="${COLORE_BORDO}" stroke-width="1"/>`);

            if (w > 18) {
                parti.push(testo(x + w / 2, yRiga + altezzaRiga / 2 + 3.5,
                    esc(tronca(etichetta, w - 4, dimensione)),
                    { dimensione, peso: 600, colore: COLORE_TENUE, ancora: 'middle' }));
            }
        });
    };

    let corrente = y;

    disegna(
        accorpa((g) => (relativa
            ? Math.floor((g.relativo - 1) / 28) + 1
            : g.data.toLocaleDateString('it-IT', { month: 'long', year: 'numeric', timeZone: 'UTC' }))),
        corrente, ALTEZZA_MESI, 11, relativa ? 'Mese' : null
    );
    corrente += ALTEZZA_MESI;

    if (relativa) {
        disegna(accorpa((g) => Math.floor((g.relativo - 1) / 7) + 1),
            corrente, ALTEZZA_SETTIMANE, 10, 'Settimana');
        corrente += ALTEZZA_SETTIMANE;
    }

    if (mostraGiorni) {
        giorni.forEach((g) => {
            const x = x0 + g.i * pixelPerGiorno;
            const numero = relativa ? g.relativo : g.data.getUTCDate();

            if (ruotaGiorni) {
                // Si legge dal basso in alto, come le etichette girate dei
                // disegni; il centro della colonna resta al centro del testo.
                const cx = x + pixelPerGiorno / 2 + 3;
                const cy = corrente + altezzaGiorni / 2;
                parti.push(`<text x="${cx}" y="${cy}" font-size="${DIMENSIONE_GIORNI}" font-weight="400"`
                    + ` fill="${COLORE_TENUE}" text-anchor="middle" transform="rotate(-90 ${cx} ${cy})">${numero}</text>`);
            } else {
                parti.push(testo(x + pixelPerGiorno / 2, corrente + altezzaGiorni / 2 + 3, numero,
                    { dimensione: DIMENSIONE_GIORNI, peso: 400, colore: COLORE_TENUE, ancora: 'middle' }));
            }
        });
    }

    return parti;
}

/** Fa scaricare un file al browser. */
function scarica(blob, nomeFile) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');

    a.href = url;
    a.download = nomeFile;
    a.click();

    URL.revokeObjectURL(url);
}

export function scaricaSvg(svg, nomeFile) {
    scarica(new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }), `${nomeFile}.svg`);
}

/**
 * Rasterizza l'SVG in PNG.
 *
 * Il fattore di scala serve alla stampa: a 2× il testo resta nitido anche
 * ingrandendo, senza che il file diventi ingestibile.
 */
export function scaricaPng(svg, nomeFile, scala = 2) {
    return new Promise((risolvi, rifiuta) => {
        const blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const img = new Image();

        img.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width = img.width * scala;
            canvas.height = img.height * scala;

            const ctx = canvas.getContext('2d');
            // Lo sfondo bianco è già nell'SVG, ma un PNG senza di esso avrebbe
            // trasparenza dove il disegno non arriva.
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

            canvas.toBlob((png) => {
                URL.revokeObjectURL(url);
                if (!png) return rifiuta(new Error('Conversione in PNG non riuscita.'));
                scarica(png, `${nomeFile}.png`);
                risolvi();
            }, 'image/png');
        };

        img.onerror = () => {
            URL.revokeObjectURL(url);
            rifiuta(new Error('Lettura del disegno non riuscita.'));
        };

        img.src = url;
    });
}

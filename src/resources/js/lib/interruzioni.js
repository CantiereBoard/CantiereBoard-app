/**
 * Le interruzioni di una lavorazione: i giorni in cui è ferma, dentro la barra.
 *
 * L'API le manda come date (`[{ dal, al }]`, estremi compresi) e garantisce che
 * stiano strettamente dentro la lavorazione, ordinate e senza accavallarsi: qui
 * si fanno solo i conti che servono a disegnarle. Lo usano il diagramma a
 * schermo, l'immagine e il PDF, il calendario e il dialogo — ognuno ha bisogno
 * di sapere la stessa cosa, «quando si lavora davvero», e la deve sapere allo
 * stesso modo.
 */

const GIORNO_MS = 86_400_000;

/** "YYYY-MM-DD" in millisecondi UTC: i conti in giorni non devono sentire l'ora legale. */
export function aGiorno(valore) {
    const [a, m, g] = String(valore).slice(0, 10).split('-').map(Number);

    return Date.UTC(a, m - 1, g);
}

function aData(tempo) {
    return new Date(tempo).toISOString().slice(0, 10);
}

/** Le pause, se ce ne sono e se la lavorazione può averne. */
export function interruzioni(lavorazione) {
    if (!lavorazione?.data_inizio || lavorazione.tipo === 'milestone') return [];

    return Array.isArray(lavorazione.interruzioni) ? lavorazione.interruzioni : [];
}

/**
 * I pezzi in cui si lavora: la barra meno le pause.
 *
 * @returns {Array<{dal: string, al: string}>} date "YYYY-MM-DD", estremi compresi
 */
export function tratti(lavorazione) {
    if (!lavorazione?.data_inizio || !lavorazione?.data_fine) return [];

    const pause = interruzioni(lavorazione);
    const risultato = [];
    let cursore = aGiorno(lavorazione.data_inizio);

    pause.forEach((p) => {
        risultato.push({ dal: aData(cursore), al: aData(aGiorno(p.dal) - GIORNO_MS) });
        cursore = aGiorno(p.al) + GIORNO_MS;
    });

    risultato.push({ dal: aData(cursore), al: String(lavorazione.data_fine).slice(0, 10) });

    return risultato;
}

/** Se in quel giorno ("YYYY-MM-DD") si lavora. */
export function lavoraIl(lavorazione, data) {
    const giorno = String(data).slice(0, 10);

    return tratti(lavorazione).some((t) => giorno >= t.dal && giorno <= t.al);
}

/** Giorni di lavoro effettivi, pause escluse. */
export function giorniLavorati(lavorazione) {
    return tratti(lavorazione)
        .reduce((somma, t) => somma + (aGiorno(t.al) - aGiorno(t.dal)) / GIORNO_MS + 1, 0);
}

/** Giorni di calendario fermi. */
export function giorniFermi(lavorazione) {
    return interruzioni(lavorazione)
        .reduce((somma, p) => somma + (aGiorno(p.al) - aGiorno(p.dal)) / GIORNO_MS + 1, 0);
}

/**
 * I pezzi di barra in pixel, relativi al bordo sinistro della barra.
 *
 * Il diagramma e l'immagine disegnano la barra intera e poi ci ricavano dentro
 * i pezzi: chi trascina tiene in mano la barra, non un pezzo, e il nome sta
 * sulla barra.
 *
 * `scartoInizio` serve durante il trascinamento del bordo sinistro: la barra
 * si allarga a sinistra, ma le pause restano dove sono sul calendario (il
 * server farà lo stesso), quindi rispetto al bordo si spostano.
 *
 * @returns {{ pezzi: Array<{x:number, w:number}>, buchi: Array<{x:number, w:number}> }}
 */
export function geometriaTratti(lavorazione, pixelPerGiorno, larghezza, scartoInizio = 0) {
    const pause = interruzioni(lavorazione);

    if (!pause.length) return { pezzi: [{ x: 0, w: larghezza }], buchi: [] };

    const inizio = aGiorno(lavorazione.data_inizio);
    const buchi = pause
        .map((p) => ({
            x: ((aGiorno(p.dal) - inizio) / GIORNO_MS) * pixelPerGiorno - scartoInizio,
            w: ((aGiorno(p.al) - aGiorno(p.dal)) / GIORNO_MS + 1) * pixelPerGiorno,
        }))
        // Durante un ridimensionamento la barra può passare sopra una pausa:
        // quel che esce si taglia, come farà il server al salvataggio.
        .map((b) => {
            const x = Math.max(b.x, pixelPerGiorno);
            const fine = Math.min(b.x + b.w, larghezza - pixelPerGiorno);

            return { x, w: fine - x };
        })
        .filter((b) => b.w > 0);

    const pezzi = [];
    let cursore = 0;

    buchi.forEach((b) => {
        pezzi.push({ x: cursore, w: b.x - cursore });
        cursore = b.x + b.w;
    });

    pezzi.push({ x: cursore, w: larghezza - cursore });

    return { pezzi: pezzi.filter((p) => p.w > 0), buchi };
}

/**
 * Quanto del pezzo è già fatto, dato l'avanzamento sull'intera lavorazione.
 *
 * L'avanzamento si stende sui **giorni di lavoro**, non sulla barra: a metà
 * di una lavorazione ferma un mese, il segno del fatto deve arrivare a metà
 * del lavoro, non a metà della pausa.
 *
 * @returns {Array<number>} per ogni pezzo, la larghezza in pixel della parte fatta
 */
export function avanzamentoPerPezzo(pezzi, avanzamento) {
    const totale = pezzi.reduce((s, p) => s + p.w, 0);
    let resto = (totale * (avanzamento ?? 0)) / 100;

    return pezzi.map((p) => {
        const fatto = Math.max(0, Math.min(p.w, resto));
        resto -= fatto;

        return fatto;
    });
}

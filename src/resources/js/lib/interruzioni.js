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

/** Un nome di pezzo ripulito: gli spazi soli non sono un nome. */
function nomeTratto(nome) {
    const pulito = typeof nome === 'string' ? nome.trim() : '';

    return pulito || null;
}

/**
 * I pezzi in cui si lavora: la barra meno le pause.
 *
 * Ogni pezzo può avere un nome suo — il montaggio e lo smontaggio di un
 * ponteggio, il rinzaffo e la finitura di un intonaco: il primo lo porta la
 * lavorazione (`nome_primo_tratto`), gli altri la pausa che li precede, perché
 * è il nome del lavoro con cui si riprende. Senza pause il pezzo è uno e il
 * nome è quello della lavorazione.
 *
 * @returns {Array<{dal: string, al: string, nome: string|null}>} date "YYYY-MM-DD", estremi compresi
 */
export function tratti(lavorazione) {
    if (!lavorazione?.data_inizio || !lavorazione?.data_fine) return [];

    const pause = interruzioni(lavorazione);
    const risultato = [];
    let cursore = aGiorno(lavorazione.data_inizio);
    let nome = pause.length ? nomeTratto(lavorazione.nome_primo_tratto) : null;

    pause.forEach((p) => {
        risultato.push({ dal: aData(cursore), al: aData(aGiorno(p.dal) - GIORNO_MS), nome });
        cursore = aGiorno(p.al) + GIORNO_MS;
        nome = nomeTratto(p.nome);
    });

    risultato.push({ dal: aData(cursore), al: String(lavorazione.data_fine).slice(0, 10), nome });

    return risultato;
}

/**
 * Cosa scrivere su un pezzo: il suo nome; sul primo, il nome della lavorazione
 * e poi quello del pezzo, perché è lì che si legge di che barra si tratta.
 */
export function etichettaTratto(lavorazione, tratto, indice) {
    if (indice === 0) {
        return tratto?.nome ? `${lavorazione.nome} · ${tratto.nome}` : lavorazione.nome;
    }

    return tratto?.nome ?? '';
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

/**
 * La lavorazione dopo aver mosso o tirato **un solo pezzo**.
 *
 * `tipo` dice cosa si muove del pezzo `indice`: 'sposta' tutto il pezzo,
 * 'inizio' o 'fine' un suo estremo. Le pause attorno si allungano o si
 * accorciano di conseguenza; il primo e l'ultimo pezzo, spostandosi, portano
 * con sé l'inizio o la fine della lavorazione.
 *
 * Il gesto si ferma ai vicini invece di scavalcarli: un pezzo spinto fino a
 * toccare il successivo si fonde con lui e la pausa sparisce — è il modo di
 * toglierla trascinando — ma non gli passa sopra, che vorrebbe dire due
 * tratti di lavoro accavallati. E non si rovescia: tirato oltre l'altro suo
 * estremo resta di un giorno.
 *
 * @returns {{data_inizio: string, data_fine: string, interruzioni: Array<{dal: string, al: string, nome: string|null}>, nome_primo_tratto: string|null}}
 */
export function modificaTratto(lavorazione, indice, tipo, giorni) {
    const pezzi = tratti(lavorazione).map((t) => ({
        dal: aGiorno(t.dal) / GIORNO_MS,
        al: aGiorno(t.al) / GIORNO_MS,
        nome: t.nome,
    }));
    const pezzo = pezzi[indice];

    if (pezzo) {
        const prima = pezzi[indice - 1];
        const dopo = pezzi[indice + 1];
        const minimo = prima ? prima.al + 1 : -Infinity;
        const massimo = dopo ? dopo.dal - 1 : Infinity;

        if (tipo === 'sposta') {
            const d = Math.min(Math.max(giorni, minimo - pezzo.dal), massimo - pezzo.al);
            pezzo.dal += d;
            pezzo.al += d;
        } else if (tipo === 'inizio') {
            pezzo.dal = Math.min(Math.max(pezzo.dal + giorni, minimo), pezzo.al);
        } else if (tipo === 'fine') {
            pezzo.al = Math.max(Math.min(pezzo.al + giorni, massimo), pezzo.dal);
        }
    }

    // Ogni pausa si porta il nome del pezzo che la segue. Due pezzi che si
    // toccano diventano uno, e tiene il nome del primo dei due — è lui che è
    // stato allungato fino all'altro — o quello del secondo se il primo non ne
    // aveva: un nome dato non si perde per un trascinamento.
    const interruzioni = [];
    let nomePrimo = pezzi[0].nome;
    let ultima = null;

    for (let i = 1; i < pezzi.length; i++) {
        if (pezzi[i].dal - pezzi[i - 1].al > 1) {
            ultima = {
                dal: aData((pezzi[i - 1].al + 1) * GIORNO_MS),
                al: aData((pezzi[i].dal - 1) * GIORNO_MS),
                nome: pezzi[i].nome,
            };
            interruzioni.push(ultima);
        } else if (ultima) {
            ultima.nome ??= pezzi[i].nome;
        } else {
            nomePrimo ??= pezzi[i].nome;
        }
    }

    return {
        data_inizio: aData(pezzi[0].dal * GIORNO_MS),
        data_fine: aData(pezzi[pezzi.length - 1].al * GIORNO_MS),
        interruzioni,
        // Va col resto: è cambiato se il primo pezzo ha ingoiato il secondo.
        nome_primo_tratto: interruzioni.length ? nomePrimo : null,
    };
}

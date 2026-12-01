/**
 * Le interferenze di un programma: quali lavorazioni lavorano negli stessi
 * giorni, e come segnarle sul diagramma.
 *
 * Il criterio è quello della proposta di interferenze del PSC sul server
 * (`ComposizionePiano::proposteInterferenze`): si incrociano i tratti di lavoro
 * e non le barre intere, perché due lavorazioni che si danno il cambio durante
 * una pausa non sono contemporanee. Restano fuori le milestone, che non durano,
 * e la coppia padre-figlia: il padre contiene le sue sotto-lavorazioni per
 * costruzione, e segnarle direbbe una cosa ovvia su ogni riga.
 *
 * È un aiuto e non un giudizio: due lavorazioni nello stesso periodo possono
 * stare in zone diverse del cantiere, e questo lo sa solo chi pianifica.
 *
 * Lo usano il diagramma a schermo, l'immagine e il PDF: devono segnare le
 * stesse cose.
 */
import { aGiorno, tratti } from './interruzioni';

const GIORNO_MS = 86_400_000;

/**
 * Le coppie di righe che lavorano insieme, una voce per ogni periodo in comune.
 *
 * @param {Array<{lavorazione: object, livello: number}>} righe
 * @returns {Array<{a: number, b: number, dal: number, al: number}>} indici di riga; giorni in ms UTC, estremi compresi
 */
export function coppieContemporanee(righe) {
    const padreDi = new Map();
    const candidate = [];
    let padre = null;

    righe.forEach((riga, indice) => {
        const l = riga.lavorazione;

        if (riga.livello === 0) padre = l.id;
        else padreDi.set(l.id, padre);

        if (!l.data_inizio || !l.data_fine || l.tipo === 'milestone') return;

        candidate.push({ indice, id: l.id, tratti: tratti(l).map((t) => [aGiorno(t.dal), aGiorno(t.al)]) });
    });

    const coppie = [];

    for (let i = 0; i < candidate.length; i++) {
        for (let j = i + 1; j < candidate.length; j++) {
            const A = candidate[i];
            const B = candidate[j];

            if (padreDi.get(A.id) === B.id || padreDi.get(B.id) === A.id) continue;

            for (const [da, aa] of A.tratti) {
                for (const [db, ab] of B.tratti) {
                    const dal = Math.max(da, db);
                    const al = Math.min(aa, ab);

                    if (dal <= al) coppie.push({ a: A.indice, b: B.indice, dal, al });
                }
            }
        }
    }

    return coppie;
}

/**
 * Con chi lavora ogni lavorazione: per il suggerimento sulla barra.
 *
 * @returns {Map<number|string, string[]>} id della lavorazione → nomi delle altre
 */
export function compagnePerLavorazione(righe, coppie = coppieContemporanee(righe)) {
    const mappa = new Map();
    const aggiungi = (da, a) => {
        const id = righe[da].lavorazione.id;

        if (!mappa.has(id)) mappa.set(id, new Set());
        mappa.get(id).add(righe[a].lavorazione.nome);
    };

    coppie.forEach(({ a, b }) => {
        aggiungi(a, b);
        aggiungi(b, a);
    });

    return new Map([...mappa].map(([id, nomi]) => [id, [...nomi]]));
}

/**
 * I rettangoli da disegnare: uno per ogni gruppo di lavorazioni che lavorano
 * insieme, alto dalla prima all'ultima riga del gruppo e largo quanto i giorni
 * in cui il gruppo resta lo stesso.
 *
 * Il gruppo si fa giorno per giorno: due lavorazioni sono nello stesso gruppo
 * se lavorano insieme, anche passando per una terza. Così due coppie che si
 * sovrappongono in punti lontani del diagramma restano due rettangoli, invece
 * di uno solo alto quanto il piano che comprenderebbe righe estranee.
 *
 * @returns {Array<{dal: number, al: number, prima: number, ultima: number}>} giorni in ms UTC compresi; indici di riga
 */
export function rettangoliInterferenze(righe, coppie = coppieContemporanee(righe)) {
    // Per ogni giorno, le coppie che in quel giorno lavorano insieme.
    const perGiorno = new Map();

    coppie.forEach((c) => {
        for (let g = c.dal; g <= c.al; g += GIORNO_MS) {
            if (!perGiorno.has(g)) perGiorno.set(g, []);
            perGiorno.get(g).push(c);
        }
    });

    const chiusi = [];
    let aperti = new Map();   // chiave del gruppo → rettangolo che arriva a ieri

    [...perGiorno.keys()].sort((x, y) => x - y).forEach((g) => {
        const gruppi = gruppiDelGiorno(perGiorno.get(g));
        const ancora = new Map();

        gruppi.forEach((indici) => {
            const chiave = indici.join(',');
            const ieri = aperti.get(chiave);

            if (ieri && ieri.al === g - GIORNO_MS) {
                ieri.al = g;
                ancora.set(chiave, ieri);
                aperti.delete(chiave);
            } else {
                ancora.set(chiave, { dal: g, al: g, prima: indici[0], ultima: indici[indici.length - 1] });
            }
        });

        chiusi.push(...aperti.values());
        aperti = ancora;
    });

    chiusi.push(...aperti.values());

    return chiusi.sort((x, y) => x.dal - y.dal || x.prima - y.prima);
}

/**
 * I periodi in cui c'è almeno un'interferenza, da tingere nella griglia: i
 * giorni dei rettangoli, fusi quando si toccano o si accavallano.
 *
 * @param {Array<{dal: number, al: number}>} rettangoli quelli di `rettangoliInterferenze`
 * @returns {Array<{dal: number, al: number}>} giorni in ms UTC, estremi compresi
 */
export function periodiConInterferenze(rettangoli) {
    const periodi = [];

    [...rettangoli].sort((x, y) => x.dal - y.dal).forEach(({ dal, al }) => {
        const ultimo = periodi[periodi.length - 1];

        if (ultimo && dal <= ultimo.al + GIORNO_MS) ultimo.al = Math.max(ultimo.al, al);
        else periodi.push({ dal, al });
    });

    return periodi;
}

/** Le righe di un giorno raccolte in gruppi connessi, ognuno ordinato. */
function gruppiDelGiorno(coppie) {
    const capo = new Map();
    const trova = (x) => {
        while (capo.get(x) !== x) x = capo.get(x);
        return x;
    };

    coppie.forEach(({ a, b }) => {
        if (!capo.has(a)) capo.set(a, a);
        if (!capo.has(b)) capo.set(b, b);
        capo.set(trova(a), trova(b));
    });

    const gruppi = new Map();

    [...capo.keys()].forEach((x) => {
        const c = trova(x);
        if (!gruppi.has(c)) gruppi.set(c, []);
        gruppi.get(c).push(x);
    });

    return [...gruppi.values()].map((g) => g.sort((x, y) => x - y));
}

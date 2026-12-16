/**
 * La punta delle direttrici e delle multidirettrici, come l'ha scelta chi ha
 * disegnato: un punto, un cerchio vuoto, un trattino obliquo, un blocco suo.
 *
 * Nel DXF la punta è un **blocco**, indicato per handle: dallo stile di quota
 * (DIMLDRBLK, codice 341, anche come modifica sul singolo oggetto) per le
 * direttrici, dall'entità stessa (342, o 341 dentro la singola linea) per le
 * multidirettrici. L'handle è quello del BLOCK_RECORD, e nella sezione BLOCKS
 * il blocco lo porta come proprietario (330): da lì si risale al nome.
 *
 * I blocchi delle punte sono disegnati in scala unitaria, con la punta
 * nell'origine e il corpo verso le X negative: si inseriscono sulla punta,
 * ruotati lungo il primo tratto e scalati della dimensione della freccia. Come
 * fanno i CAD, la linea si ferma dove finisce il blocco (a una dimensione di
 * distanza dalla punta), così una punta vuota resta vuota — tranne per le
 * punte «a zero» (trattini, punto piccolo, nessuna), su cui la linea arriva.
 *
 * Senza un blocco — o con uno che il file non contiene — resta la freccia
 * chiusa e piena, che è la predefinita.
 */
import { Vector2 } from 'three';
import { Entity } from 'dxf-viewer/src/DxfScene.js';
import codiciStileQuota from 'dxf-viewer/src/parser/DimStyleCodes.js';

// La libreria legge dallo stile di quota solo le variabili che le servono per
// le quote: le si insegna anche quella della punta delle direttrici, sia nella
// tabella DIMSTYLE sia nelle modifiche sul singolo oggetto.
codiciStileQuota.set(341, 'DIMLDRBLK');

const PUNTE_A_ZERO = new Set(['_ARCHTICK', '_OBLIQUE', '_DOTSMALL', '_SMALL', '_INTEGRAL', '_NONE']);

const nomiPerHandle = new WeakMap();

/** Il nome del blocco a cui punta un handle, o null. */
function bloccoDaHandle(scena, handle) {
    if (handle === undefined || handle === null) return null;

    const h = String(handle).trim().toUpperCase();
    if (h === '' || h === '0' || !scena.blocks) return null;

    // Le variabili d'intestazione ($DIMLDRBLK) portano il nome, non l'handle.
    if (scena.blocks.has(String(handle).trim())) return String(handle).trim();

    let nomi = nomiPerHandle.get(scena.blocks);
    if (!nomi) {
        nomi = new Map();
        for (const blocco of scena.blocks.values()) {
            const { name, ownerHandle, handle: proprio } = blocco.data;
            if (ownerHandle) nomi.set(String(ownerHandle).toUpperCase(), name);
            if (proprio && !nomi.has(String(proprio).toUpperCase())) nomi.set(String(proprio).toUpperCase(), name);
        }
        nomiPerHandle.set(scena.blocks, nomi);
    }

    const nome = nomi.get(h);

    return nome && scena.blocks.has(nome) ? nome : null;
}

/**
 * Una direttrice con la sua punta sul primo vertice. `blocco` è l'handle del
 * blocco della punta (o niente, per la freccia piena); `dimensione` 0 o
 * `conPunta` falso danno la sola linea.
 *
 * Il blocco della punta si inserisce subito nella scena; la linea e la
 * freccia piena escono come pezzi da disegnare.
 */
export function* direttriceConPunta(scena, vertici, { dimensione, blocco, conPunta = true, layer, color, blockCtx }) {
    let punti = vertici;

    if (punti.length < 2) return;

    const nome = conPunta && dimensione > 0 ? bloccoDaHandle(scena, blocco) : null;

    if (nome) {
        inserisciPunta(scena, nome, punti[0], punti[1], dimensione, layer, color, blockCtx);

        if (!PUNTE_A_ZERO.has(nome.toUpperCase())) punti = accorcia(punti, dimensione);
    }

    if (punti.length >= 2) {
        yield new Entity({ type: Entity.Type.POLYLINE, vertices: punti, layer, color });
    }

    if (conPunta && !nome) yield* freccia(vertici[0], vertici[1], dimensione, layer, color);
}

function inserisciPunta(scena, nome, punta, da, dimensione, layer, color, blockCtx) {
    const angolo = Math.atan2(punta.y - da.y, punta.x - da.x) * 180 / Math.PI;

    scena._ProcessInsert({
        name: nome,
        position: { x: punta.x, y: punta.y },
        xScale: dimensione,
        yScale: dimensione,
        rotation: angolo,
        layer,
        color,
    }, blockCtx);
}

/** La spezzata senza il primo `lunghezza` di percorso. */
function accorcia(punti, lunghezza) {
    let resto = lunghezza;

    for (let i = 0; i < punti.length - 1; i++) {
        const tratto = punti[i].distanceTo(punti[i + 1]);

        if (tratto > resto) {
            const inizio = punti[i].clone().lerp(punti[i + 1], resto / tratto);

            return [inizio, ...punti.slice(i + 1)];
        }

        resto -= tratto;
    }

    return [];
}

/**
 * La freccia chiusa e piena, la punta su `punta` e il corpo verso `da`: lunga
 * `lunghezza`, larga un terzo, come quella predefinita dei CAD.
 */
export function* freccia(punta, da, lunghezza, layer, color) {
    const d = new Vector2().subVectors(da, punta);
    const tratto = d.length();

    if (!(lunghezza > 0) || tratto < 1e-12) return;

    // Su una direttrice più corta della freccia, la freccia non la supera.
    const l = Math.min(lunghezza, tratto);
    d.divideScalar(tratto);
    const n = new Vector2(-d.y, d.x).multiplyScalar(l / 6);
    const base = punta.clone().addScaledVector(d, l);

    yield new Entity({
        type: Entity.Type.TRIANGLES,
        vertices: [punta.clone(), base.clone().add(n), base.clone().sub(n)],
        indices: [0, 1, 2],
        layer,
        color,
    });
}

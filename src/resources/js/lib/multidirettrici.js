/**
 * Le multidirettrici (MULTILEADER): il lettore e il disegno. Vedi direttrici.js
 * per il perché.
 *
 * Nel DXF una multidirettrice è un'entità sola con dentro delle sezioni
 * annidate, aperte e chiuse da stringhe:
 *
 *   300 CONTEXT_DATA{        il contesto: testo, posizione, scala, frecce
 *     302 LEADER{            un ramo: punto d'attacco e pianerottolo
 *       304 LEADER_LINE{     una linea del ramo: i suoi vertici
 *       305 }
 *     303 }
 *   301 }
 *
 * e gli stessi codici numerici vogliono dire cose diverse dentro e fuori dalle
 * sezioni: il 10 è il punto base del contenuto nel contesto, l'ultimo punto
 * del ramo dentro LEADER, un vertice dentro LEADER_LINE; il 304 è il testo nel
 * contesto e l'apertura di una linea dentro un ramo. Per questo il lettore
 * tiene il conto di dove si trova, invece di leggere i codici in fila.
 *
 * La multidirettrice arriva alla libreria come un MTEXT (con `direttrici`
 * attaccate): il suo testo così carica i caratteri dei font come gli altri, e
 * quando la libreria disegna il testo il disegno passa anche di qui.
 */
import { Vector2 } from 'three';
import { DxfScene, Entity } from 'dxf-viewer/src/DxfScene.js';
import * as aiuti from 'dxf-viewer/src/parser/ParseHelpers.js';

export function LettoreMultiLeader() {}

LettoreMultiLeader.ForEntityName = 'MULTILEADER';

LettoreMultiLeader.prototype.parseEntity = function (scanner, curr) {
    const comune = { type: 'MTEXT' };
    const contesto = { rami: [] };
    const proprie = {};
    let ramo = null;
    let linea = null;
    let dove = 'entita';

    curr = scanner.next();

    while (curr !== 'EOF') {
        if (curr.code === 0) break;

        const { code, value } = curr;

        if (dove === 'linea') {
            if (code === 305) {
                dove = 'ramo';
            } else if (code === 10) {
                linea.push(aiuti.parsePoint(scanner));
            }
        } else if (dove === 'ramo') {
            if (code === 303) {
                dove = 'contesto';
            } else if (code === 304) {
                linea = [];
                ramo.linee.push(linea);
                dove = 'linea';
            } else if (code === 10) {
                ramo.ultimo = aiuti.parsePoint(scanner);
            } else if (code === 11) {
                ramo.pianerottolo = aiuti.parsePoint(scanner);
            } else if (code === 40) {
                ramo.lunghezzaPianerottolo = value;
            } else if (code === 291) {
                ramo.conPianerottolo = vero(value);
            }
        } else if (dove === 'contesto') {
            switch (code) {
            case 301: dove = 'entita'; break;
            case 302:
                ramo = { linee: [] };
                contesto.rami.push(ramo);
                dove = 'ramo';
                break;
            case 40: contesto.scala = value; break;
            case 41: contesto.altezzaTesto = value; break;
            case 140: contesto.freccia = value; break;
            case 290: contesto.conTesto = vero(value); break;
            case 304: contesto.testo = (contesto.testo ?? '') + value; break;
            case 12: contesto.posizioneTesto = aiuti.parsePoint(scanner); break;
            case 13: contesto.direzioneTesto = aiuti.parsePoint(scanner); break;
            case 43: contesto.larghezzaTesto = value; break;
            case 45: contesto.interlinea = value; break;
            case 171: contesto.attacco = value; break;
            case 90: contesto.coloreTesto = value; break;
            default: break;
            }
        } else if (code === 300) {
            dove = 'contesto';
        } else {
            switch (code) {
            case 170: proprie.tipoLinea = value; break;
            case 91: proprie.coloreLinea = value; break;
            case 291: proprie.conPianerottolo = vero(value); break;
            case 41: proprie.lunghezzaPianerottolo = value; break;
            case 42: proprie.freccia = value; break;
            case 172: proprie.contenuto = value; break;
            case 92: proprie.coloreTesto = value; break;
            case 292: proprie.cornice = vero(value); break;
            case 100:
            case 270:
                break;
            default:
                aiuti.checkCommonEntityProperties(comune, curr, scanner);
                break;
            }
        }

        curr = scanner.next();
    }

    // Il testo: solo se la multidirettrice ne ha uno. Una con un blocco come
    // contenuto ha solo le linee — il blocco non si disegna, ma la freccia
    // dice comunque dove punta.
    const conTesto = contesto.conTesto !== false && (proprie.contenuto ?? 2) === 2;

    return Object.assign(comune, {
        text: conTesto ? (contesto.testo ?? '') : '',
        position: contesto.posizioneTesto ?? { x: 0, y: 0 },
        height: contesto.altezzaTesto,
        width: contesto.larghezzaTesto > 0 ? contesto.larghezzaTesto : undefined,
        direction: contesto.direzioneTesto,
        attachmentPoint: contesto.attacco ?? 1,
        lineSpacing: contesto.interlinea,
        // La cornice del testo la disegna corniceTesti.js, come per un MTEXT.
        sfondo: proprie.cornice ? 16 : 0,
        coloreTestoMl: colore(contesto.coloreTesto ?? proprie.coloreTesto),
        direttrici: {
            rami: contesto.rami,
            // 0 vuol dire linee invisibili: la nota resta, le linee no.
            visibili: (proprie.tipoLinea ?? 1) !== 0,
            freccia: contesto.freccia ?? proprie.freccia ?? 0,
            pianerottolo: proprie.conPianerottolo !== false,
            lunghezzaPianerottolo: proprie.lunghezzaPianerottolo,
            coloreLinea: colore(proprie.coloreLinea),
        },
    });
};

/**
 * I codici dal 290 al 299 il lettore della libreria li dà già come booleani
 * (`false`, non `0`): confrontarli con zero li faceva sempre veri, e ogni
 * multidirettrice usciva con la cornice. Si accettano tutte e due le forme.
 */
function vero(valore) {
    return valore === true || (typeof valore === 'number' && valore !== 0) || valore === '1';
}

/**
 * I colori delle multidirettrici sono scritti come i colori interni di
 * AutoCAD: il byte alto dice il metodo (0xC2 un RGB, 0xC3 un indice), il resto
 * il valore. DaLayer e DaBlocco danno null: vale il colore dell'entità.
 */
function colore(grezzo) {
    if (grezzo === undefined || grezzo === null) return null;

    const metodo = (grezzo >>> 24) & 0xff;

    if (metodo === 0xc2) return grezzo & 0xffffff;
    if (metodo === 0xc3) return aiuti.getAcadColor(grezzo & 0xff) ?? null;

    return null;
}

// --- Il disegno ----------------------------------------------------------------

const scomponiMText = DxfScene.prototype._DecomposeMText;

DxfScene.prototype._DecomposeMText = function* (entity, blockCtx) {
    if (!entity.direttrici) {
        yield* scomponiMText.call(this, entity, blockCtx);

        return;
    }

    const layer = this._GetEntityLayer(entity, blockCtx);
    const proprio = this._GetEntityColor(entity, blockCtx);
    const d = entity.direttrici;

    if (d.visibili) {
        const coloreLinee = d.coloreLinea ?? proprio;

        for (const ramo of d.rami) {
            for (const linea of ramo.linee) {
                // Il percorso: i vertici della linea e poi il punto d'attacco
                // del ramo, che il DXF scrive a parte.
                const punti = linea.map((p) => new Vector2(p.x, p.y));
                if (ramo.ultimo) punti.push(new Vector2(ramo.ultimo.x, ramo.ultimo.y));

                if (punti.length < 2) continue;

                yield new Entity({ type: Entity.Type.POLYLINE, vertices: punti, layer, color: coloreLinee });
                yield* freccia(punti[0], punti[1], d.freccia, layer, coloreLinee);
            }

            // Il pianerottolo: il tratto orizzontale fra il punto d'attacco e
            // il testo.
            const lunghezza = ramo.lunghezzaPianerottolo ?? d.lunghezzaPianerottolo ?? 0;
            if (d.pianerottolo && ramo.ultimo && ramo.pianerottolo && lunghezza > 0) {
                const da = new Vector2(ramo.ultimo.x, ramo.ultimo.y);
                const a = da.clone().addScaledVector(new Vector2(ramo.pianerottolo.x, ramo.pianerottolo.y), lunghezza);

                yield new Entity({ type: Entity.Type.POLYLINE, vertices: [da, a], layer, color: coloreLinee });
            }
        }
    }

    if (entity.text) {
        const testo = entity.coloreTestoMl === null ? entity : { ...entity, color: entity.coloreTestoMl, colorIndex: undefined };
        yield* scomponiMText.call(this, testo, blockCtx);
    }
};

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

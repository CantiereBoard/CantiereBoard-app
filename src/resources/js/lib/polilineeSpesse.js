/**
 * Lo spessore delle polilinee, che dxf-viewer legge e poi non disegna.
 *
 * Una polilinea con spessore — un muro tracciato a 30 cm, una freccia che si
 * assottiglia, il bordo di un cartiglio — nel DXF è una linea con una larghezza
 * accanto: il codice 43 per la larghezza costante di una LWPOLYLINE, i codici
 * 40 e 41 per inizio e fine di ogni tratto. dxf-viewer la disegna sempre come
 * una linea di un pixel: nel suo sorgente il pezzo che dovrebbe farlo è un
 * segnaposto («until shaped polylines rendering implemented»), e per le
 * polilinee vecchio stile (POLYLINE con i suoi VERTEX) il lettore butta via
 * anche i numeri.
 *
 * Qui si rimedia in due punti, tutti e due nel lavoratore che legge il file:
 *
 * 1. **Il lettore** di POLYLINE e VERTEX si avvolge, e mentre legge si
 *    annotano i codici 40 e 41 che lui consuma senza salvarli. Avvolgerlo e
 *    non riscriverlo vuol dire che tutto il resto della lettura resta quello
 *    della libreria.
 * 2. **La scena**: una polilinea che ha uno spessore diventa una striscia di
 *    triangoli pieni, larga quanto dice il file e misurata in unità del
 *    disegno — ingrandendo si allarga, come in un CAD. Gli spigoli sono a
 *    punta (giunzione «a mitra»), come li disegna AutoCAD; solo dove la punta
 *    andrebbe lontanissima, su un angolo molto acuto, si taglia.
 *
 * Le polilinee senza spessore non passano di qui: le disegna la libreria come
 * ha sempre fatto, e così le linee normali non cambiano di un pixel.
 *
 * Si tocca la pancia della libreria (moduli interni e metodi con il trattino):
 * è legata alla 1.0.48 del lockfile. Aggiornando dxf-viewer va riprovato un
 * disegno con polilinee spesse — vedi docs/disegni.md.
 */
import { Vector2 } from 'three';
import { DxfScene, Entity } from 'dxf-viewer/src/DxfScene.js';
import LettoreVertex from 'dxf-viewer/src/parser/entities/vertex.js';
import LettorePolyline from 'dxf-viewer/src/parser/entities/polyline.js';

/** Quanto può allungarsi una punta, in multipli della mezza larghezza. */
const LIMITE_PUNTA = 4;

// --- 1. Il lettore ---------------------------------------------------------

/**
 * Esegue `leggi` annotando i codici 40 e 41 che passano sotto il lettore.
 *
 * Con `soloTesta` ci si ferma al primo gruppo 0: per una POLYLINE i 40 e 41
 * dell'intestazione sono le larghezze predefinite, mentre quelli che vengono
 * dopo sono dei suoi VERTEX — che li annotano per conto loro.
 */
function conLarghezze(scanner, leggi, soloTesta) {
    const prossimo = scanner.next;
    const larghezze = {};
    let inTesta = true;

    scanner.next = function (...argomenti) {
        const gruppo = prossimo.apply(scanner, argomenti);

        if (inTesta && gruppo && gruppo !== 'EOF') {
            if (gruppo.code === 0 && soloTesta) inTesta = false;
            else if (gruppo.code === 40) larghezze.inizio = gruppo.value;
            else if (gruppo.code === 41) larghezze.fine = gruppo.value;
        }

        return gruppo;
    };

    try {
        return [leggi(), larghezze];
    } finally {
        scanner.next = prossimo;
    }
}

const leggiVertex = LettoreVertex.prototype.parseEntity;
LettoreVertex.prototype.parseEntity = function (scanner, curr) {
    const [vertice, larghezze] = conLarghezze(scanner, () => leggiVertex.call(this, scanner, curr), false);

    if (larghezze.inizio !== undefined) vertice.startWidth = larghezze.inizio;
    if (larghezze.fine !== undefined) vertice.endWidth = larghezze.fine;

    return vertice;
};

const leggiPolyline = LettorePolyline.prototype.parseEntity;
LettorePolyline.prototype.parseEntity = function (scanner, curr) {
    const [polilinea, larghezze] = conLarghezze(scanner, () => leggiPolyline.call(this, scanner, curr), true);

    if (larghezze.inizio !== undefined) polilinea.startWidth = larghezze.inizio;
    if (larghezze.fine !== undefined) polilinea.endWidth = larghezze.fine;

    return polilinea;
};

// --- 2. La scena -----------------------------------------------------------

const scomponiOriginale = DxfScene.prototype._DecomposePolyline;

DxfScene.prototype._DecomposePolyline = function* (entity, blockCtx = null) {
    // Le maglie, le 3D e le curve interpolate restano alla libreria: lo
    // spessore lì non ha senso, o non c'è.
    if (entity.isPolyfaceMesh || entity.is3dPolyline || entity.is3dPolygonMesh
        || entity.includesCurveFitVertices || entity.includesSplineFitVertices
        || !haSpessore(entity)) {
        yield* scomponiOriginale.call(this, entity, blockCtx);

        return;
    }

    yield* polilineaSpessa.call(this, entity, blockCtx);
};

function haSpessore(entity) {
    return (entity.width ?? 0) > 0
        || (entity.startWidth ?? 0) > 0
        || (entity.endWidth ?? 0) > 0
        || (entity.vertices ?? []).some((v) => (v.startWidth ?? 0) > 0 || (v.endWidth ?? 0) > 0);
}

/**
 * La striscia. Si lavora in tre passi: i tratti (con gli archi già spezzati
 * in tratti corti e la larghezza che varia lungo l'arco), gli angoli della
 * striscia di ogni tratto, e le giunzioni fra un tratto e il successivo.
 */
function* polilineaSpessa(entity, blockCtx) {
    const vertici = this._MirrorEntityVertices(entity, entity.vertices);
    const quanti = vertici.length;

    if (quanti < 2) return;

    const chiusa = Boolean(entity.shape);
    const colore = this._GetEntityColor(entity, blockCtx);
    const livello = this._GetEntityLayer(entity, blockCtx);
    const tratti = [];

    // La larghezza di ogni vertice: la sua, quella predefinita della
    // polilinea, quella costante. In quest'ordine, come in AutoCAD.
    const larghezza = (v, chi) => v[chi] ?? entity[chi] ?? entity.width ?? 0;

    for (let i = 0; i < (chiusa ? quanti : quanti - 1); i++) {
        const a = vertici[i];
        const b = vertici[(i + 1) % quanti];
        const w0 = larghezza(a, 'startWidth');
        const w1 = larghezza(a, 'endWidth');

        // L'arco si spezza con lo stesso passo della libreria, così una
        // polilinea spessa curva quanto la sua gemella sottile.
        const punti = [new Vector2(a.x, a.y)];
        if (a.bulge) this._GenerateBulgeVertices(punti, a, b, a.bulge);
        else punti.push(new Vector2(b.x, b.y));

        let lunghezza = 0;
        for (let k = 1; k < punti.length; k++) lunghezza += punti[k].distanceTo(punti[k - 1]);

        let percorsa = 0;
        for (let k = 1; k < punti.length; k++) {
            const tratto = punti[k].distanceTo(punti[k - 1]);

            if (tratto < 1e-12) continue;

            const t0 = lunghezza > 0 ? percorsa / lunghezza : 0;
            percorsa += tratto;
            const t1 = lunghezza > 0 ? percorsa / lunghezza : 1;

            tratti.push({
                a: punti[k - 1],
                b: punti[k],
                ha: (w0 + (w1 - w0) * t0) / 2,
                hb: (w0 + (w1 - w0) * t1) / 2,
            });
        }
    }

    if (!tratti.length) return;

    // Gli angoli della striscia: a sinistra (L) e a destra (R) di ogni estremo.
    for (const t of tratti) {
        const d = new Vector2().subVectors(t.b, t.a).normalize();
        const n = new Vector2(-d.y, d.x);

        t.La = t.a.clone().addScaledVector(n, t.ha);
        t.Lb = t.b.clone().addScaledVector(n, t.hb);
        t.Ra = t.a.clone().addScaledVector(n, -t.ha);
        t.Rb = t.b.clone().addScaledVector(n, -t.hb);
    }

    // Le giunzioni: dove due tratti si incontrano, i bordi si prolungano fino
    // a incontrarsi. Sul lato esterno chiude lo spigolo, su quello interno
    // toglie la sovrapposizione.
    const pieghe = [];
    const giunti = chiusa ? tratti.length : tratti.length - 1;

    for (let k = 0; k < giunti; k++) {
        const t = tratti[k];
        const u = tratti[(k + 1) % tratti.length];
        const mezza = Math.max(t.hb, u.ha);

        if (mezza <= 0) continue;

        // La punta solo dove i due tratti hanno la stessa larghezza nel vertice.
        // Dove la larghezza salta — il gambo di una freccia largo 2 che
        // diventa una punta larga 6 — i bordi prolungati si incontrano dentro
        // il tratto dopo, e la punta mangiava la base della freccia. Lì i due
        // tratti si accostano e basta, come in AutoCAD.
        if (Math.abs(t.hb - u.ha) > 1e-9 * mezza) continue;

        for (const [fine, inizio, primo, secondo] of [['Lb', 'La', 'La', 'Lb'], ['Rb', 'Ra', 'Ra', 'Rb']]) {
            const punta = incrocio(t[primo], t[fine], u[inizio], u[secondo]);

            if (punta && punta.distanceTo(t.b) <= LIMITE_PUNTA * mezza) {
                t[fine] = punta;
                u[inizio] = punta.clone();
            } else {
                // Angolo troppo acuto, o tratti in fila: si chiude con uno
                // smusso, un triangolo fra il vertice e i due bordi.
                pieghe.push(t.b, t[fine], u[inizio]);
            }
        }
    }

    // I triangoli. I tratti con larghezza zero a tutti e due gli estremi
    // sarebbero strisce invisibili: quelli tornano linee sottili.
    const posizioni = [];
    const indici = [];
    const sottili = [];

    for (const t of tratti) {
        if (t.ha <= 0 && t.hb <= 0) {
            sottili.push(t.a, t.b);
            continue;
        }

        const base = posizioni.length;
        posizioni.push(t.La, t.Lb, t.Rb, t.Ra);
        indici.push(base, base + 1, base + 2, base, base + 2, base + 3);
    }

    for (let i = 0; i < pieghe.length; i += 3) {
        const base = posizioni.length;
        posizioni.push(pieghe[i], pieghe[i + 1], pieghe[i + 2]);
        indici.push(base, base + 1, base + 2);
    }

    if (indici.length) {
        yield new Entity({
            type: Entity.Type.TRIANGLES,
            vertices: posizioni,
            indices: indici,
            layer: livello,
            color: colore,
        });
    }

    if (sottili.length) {
        yield new Entity({
            type: Entity.Type.LINE_SEGMENTS,
            vertices: sottili,
            layer: livello,
            color: colore,
        });
    }
}

/** Dove si incontrano la retta per p1-p2 e quella per p3-p4; null se parallele. */
function incrocio(p1, p2, p3, p4) {
    const d1x = p2.x - p1.x;
    const d1y = p2.y - p1.y;
    const d2x = p4.x - p3.x;
    const d2y = p4.y - p3.y;
    const den = d1x * d2y - d1y * d2x;

    if (Math.abs(den) < 1e-12 * Math.hypot(d1x, d1y) * Math.hypot(d2x, d2y)) return null;

    const t = ((p3.x - p1.x) * d2y - (p3.y - p1.y) * d2x) / den;

    return new Vector2(p1.x + d1x * t, p1.y + d1y * t);
}

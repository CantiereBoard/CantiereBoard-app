/**
 * La cornice dei testi multilinea (MTEXT con «Cornice testo» acceso).
 *
 * Nel DXF la cornice non è una geometria: è un bit del codice 90 del testo
 * (16, «text frame»), e il CAD la disegna attorno all'ingombro delle righe.
 * dxf-viewer quel codice non lo legge, e la cornice spariva: restava il testo
 * nudo, e una tavola che usa le cornici per i cartellini dei locali o per le
 * note da evidenziare perdeva proprio il segno che le distingue.
 *
 * Due interventi, nel lavoratore che legge il file:
 *
 * 1. il lettore degli MTEXT si avvolge e annota i codici 90 (le opzioni dello
 *    sfondo, cornice compresa) e 45 (il margine, in multipli dell'altezza);
 * 2. quando la libreria compone il testo, se ha la cornice si misura
 *    l'ingombro dei caratteri che ha appena prodotto — nel sistema del testo,
 *    così una nota ruotata ha la cornice ruotata con lei — e si aggiunge un
 *    rettangolo chiuso dello stesso colore e sullo stesso layer.
 *
 * Il margine: il CAD stacca la cornice dal testo di (fattore − 1) / 2 volte
 * l'altezza, con fattore 1,5 se il file non lo dice.
 */
import { Vector2 } from 'three';
import { DxfScene, Entity } from 'dxf-viewer/src/DxfScene.js';
import LettoreMText from 'dxf-viewer/src/parser/entities/mtext.js';

/** Il bit del codice 90 che vuol dire «con cornice». */
const CORNICE = 16;

const leggiMText = LettoreMText.prototype.parseEntity;

LettoreMText.prototype.parseEntity = function (scanner, curr) {
    const prossimo = scanner.next;
    const codici = {};

    scanner.next = function (...argomenti) {
        const gruppo = prossimo.apply(scanner, argomenti);

        if (gruppo && gruppo !== 'EOF' && (gruppo.code === 90 || gruppo.code === 45)) {
            codici[gruppo.code] = gruppo.value;
        }

        return gruppo;
    };

    let testo;
    try {
        testo = leggiMText.call(this, scanner, curr);
    } finally {
        scanner.next = prossimo;
    }

    if (codici[90] !== undefined) testo.sfondo = codici[90];
    if (codici[45] !== undefined) testo.margineCornice = codici[45];

    return testo;
};

const scomponiMText = DxfScene.prototype._DecomposeMText;

DxfScene.prototype._DecomposeMText = function* (entity, blockCtx) {
    if (!((entity.sfondo ?? 0) & CORNICE)) {
        yield* scomponiMText.call(this, entity, blockCtx);

        return;
    }

    // L'angolo del testo, come lo calcola la libreria: la direzione vince
    // sulla rotazione, che è in gradi.
    const gradi = entity.direction
        ? Math.atan2(entity.direction.y, entity.direction.x) * 180 / Math.PI
        : (entity.rotation ?? 0);
    const angolo = gradi * Math.PI / 180;
    const cos = Math.cos(-angolo);
    const sin = Math.sin(-angolo);
    const origine = entity.position ?? { x: 0, y: 0 };

    let minX = Infinity;
    let minY = Infinity;
    let maxX = -Infinity;
    let maxY = -Infinity;

    for (const pezzo of scomponiMText.call(this, entity, blockCtx)) {
        for (const v of pezzo.vertices ?? []) {
            // Nel sistema del testo: si toglie la rotazione attorno al punto
            // di inserimento.
            const dx = v.x - origine.x;
            const dy = v.y - origine.y;
            const x = dx * cos - dy * sin;
            const y = dx * sin + dy * cos;

            if (x < minX) minX = x;
            if (x > maxX) maxX = x;
            if (y < minY) minY = y;
            if (y > maxY) maxY = y;
        }

        yield pezzo;
    }

    // Un testo vuoto non ha niente da incorniciare.
    if (!Number.isFinite(minX)) return;

    const altezza = entity.height ?? (maxY - minY);
    const margine = altezza * (Math.max(1, entity.margineCornice ?? 1.5) - 1) / 2;
    const cosR = Math.cos(angolo);
    const sinR = Math.sin(angolo);
    const nelDisegno = (x, y) => new Vector2(
        origine.x + x * cosR - y * sinR,
        origine.y + x * sinR + y * cosR,
    );

    yield new Entity({
        type: Entity.Type.POLYLINE,
        vertices: [
            nelDisegno(minX - margine, minY - margine),
            nelDisegno(maxX + margine, minY - margine),
            nelDisegno(maxX + margine, maxY + margine),
            nelDisegno(minX - margine, maxY + margine),
        ],
        layer: this._GetEntityLayer(entity, blockCtx),
        color: this._GetEntityColor(entity, blockCtx),
        shape: true,
    });
};

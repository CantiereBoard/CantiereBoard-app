/**
 * Le direttrici (LEADER) e le multidirettrici (MULTILEADER), che dxf-viewer non
 * conosce affatto: il suo lettore le scarta come entità sconosciute, e sulla
 * tavola restavano le note senza la freccia che dice a cosa si riferiscono — o,
 * per le multidirettrici, sparivano anche le note.
 *
 * Si aggiungono qui, nel lavoratore che legge il file, due lettori e il modo di
 * disegnarle:
 *
 * - **LEADER**: una spezzata con la punta sul primo vertice (punte.js). Il testo non è
 *   suo, è un MTEXT a parte che la libreria disegna già. La dimensione della
 *   freccia viene dallo stile di quota (DIMASZ × DIMSCALE), con le modifiche
 *   fatte sul singolo oggetto, attraverso lo stesso risolutore che la libreria
 *   usa per le quote.
 * - **MULTILEADER**: un oggetto solo con dentro le linee, le frecce, il
 *   pianerottolo e il testo. Il lettore lo smonta nelle sue sezioni annidate
 *   (CONTEXT_DATA, LEADER, LEADER_LINE) e lo consegna alla libreria **come un
 *   MTEXT** con le direttrici attaccate: così il suo testo passa per la stessa
 *   strada degli altri — compreso il caricamento dei caratteri dei font, che la
 *   libreria fa solo per i tipi di testo che conosce — e quando si disegna il
 *   testo si disegnano anche linee e frecce.
 *
 * Le curve (direttrici «spline») si disegnano spezzate sui vertici: è il
 * percorso di riferimento, e basta a far capire dove punta la nota.
 */
import { Vector2 } from 'three';
import { DxfScene } from 'dxf-viewer/src/DxfScene.js';
import DxfParser from 'dxf-viewer/src/parser/DxfParser.js';
import * as aiuti from 'dxf-viewer/src/parser/ParseHelpers.js';
// Il lettore delle multidirettrici sta in un file suo: è lungo, e cambia per
// ragioni sue. Qui serve solo a registrarlo.
import { LettoreMultiLeader } from './multidirettrici';
import { direttriceConPunta } from './punte';

// --- I lettori ---------------------------------------------------------------

function LettoreLeader() {}

LettoreLeader.ForEntityName = 'LEADER';

LettoreLeader.prototype.parseEntity = function (scanner, curr) {
    const entity = { type: curr.value, vertices: [] };
    curr = scanner.next();

    while (curr !== 'EOF') {
        if (curr.code === 0) break;

        switch (curr.code) {
        case 3: entity.styleName = curr.value; break;
        case 71: entity.conFreccia = curr.value !== 0; break;
        case 72: entity.curva = curr.value === 1; break;
        case 10: entity.vertices.push(aiuti.parsePoint(scanner)); break;
        case 210: entity.extrusionDirection = aiuti.parsePoint(scanner); break;
        case 100: break;
        default: aiuti.checkCommonEntityProperties(entity, curr, scanner); break;
        }

        curr = scanner.next();
    }

    return entity;
};

// I lettori si registrano insieme a quelli della libreria: ogni nuovo
// lettore di DXF li riceve, perché la registrazione passa di qui.
const registra = DxfParser.prototype.registerEntityHandler;

DxfParser.prototype.registerEntityHandler = function (tipo) {
    registra.call(this, tipo);

    if (!this._entityHandlers.LEADER) {
        registra.call(this, LettoreLeader);
        registra.call(this, LettoreMultiLeader);
    }
};

// --- Il disegno --------------------------------------------------------------

const smistaOriginale = DxfScene.prototype._ProcessDxfEntity;

DxfScene.prototype._ProcessDxfEntity = function (entity, blockCtx = null) {
    if (entity.type !== 'LEADER') {
        smistaOriginale.call(this, entity, blockCtx);

        return;
    }

    for (const pezzo of direttrice.call(this, entity, blockCtx)) {
        this._ProcessEntity(pezzo, blockCtx);
    }
};

function* direttrice(entity, blockCtx) {
    const punti = (entity.vertices ?? []).map((v) => new Vector2(v.x, v.y));

    if (punti.length < 2) return;

    const layer = this._GetEntityLayer(entity, blockCtx);
    const color = this._GetEntityColor(entity, blockCtx);

    const stile = entity.styleName ? this.dimStyles.get(entity.styleName) : null;
    const dimensione = (this._GetDimStyleValue('DIMASZ', entity, stile) ?? 2.5)
        * (this._GetDimStyleValue('DIMSCALE', entity, stile) || 1);

    yield* direttriceConPunta(this, punti, {
        dimensione,
        blocco: this._GetDimStyleValue('DIMLDRBLK', entity, stile),
        conPunta: entity.conFreccia !== false,
        layer,
        color,
        blockCtx,
    });
}

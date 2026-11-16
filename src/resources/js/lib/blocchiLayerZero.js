/**
 * I blocchi disegnati sul layer 0 prendono il layer dell'inserimento.
 *
 * È la convenzione di tutti i CAD, ed è il motivo per cui le biblioteche di
 * blocchi si disegnano sul layer 0: una porta inserita sul layer «PORTE» deve
 * essere del colore di «PORTE», e spegnere «PORTE» la deve spegnere. Lo stesso
 * blocco inserito su «ARREDI» diventa degli arredi.
 *
 * dxf-viewer lo fa solo per le entità del blocco che non dichiarano un layer.
 * Quelle che dichiarano esplicitamente il layer «0» — cioè quasi tutte, perché è
 * così che i CAD le scrivono — restavano sul layer 0, con il suo colore: le
 * porte uscivano tutte bianche o nere, qualunque fosse il layer su cui erano
 * state messe.
 *
 * La correzione è dire alla libreria che, **dentro un blocco**, il layer 0 vale
 * come nessun layer: da lì in poi colore «DaLayer» e accensione li prende
 * dall'inserimento, con la strada che usa già. Un'entità del blocco con un
 * colore suo (rosso fisso) lo tiene, come nel CAD. Fuori dai blocchi il layer
 * 0 resta un layer come gli altri.
 */
import { DxfScene, ColorCode } from 'dxf-viewer/src/DxfScene.js';

const sulLayerZero = (entity, blockCtx) => Boolean(blockCtx) && entity?.layer === '0';

const layerOriginale = DxfScene.prototype._GetEntityLayer;

DxfScene.prototype._GetEntityLayer = function (entity, blockCtx = null) {
    if (sulLayerZero(entity, blockCtx)) return null;

    return layerOriginale.call(this, entity, blockCtx);
};

const coloreOriginale = DxfScene.prototype._GetEntityColor;

DxfScene.prototype._GetEntityColor = function (entity, blockCtx = null) {
    // «DaLayer» esplicito (256) o sottinteso: la libreria lo risolverebbe
    // subito con il colore del layer 0. Lasciato aperto, lo risolve
    // l'inserimento con il colore del suo layer.
    if (sulLayerZero(entity, blockCtx) && (entity.colorIndex === 256 || entity.colorIndex === undefined)
        && (entity.color === undefined || entity.colorIndex === 256)) {
        return ColorCode.BY_LAYER;
    }

    return coloreOriginale.call(this, entity, blockCtx);
};

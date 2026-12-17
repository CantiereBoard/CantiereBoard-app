/**
 * I tipi di linea — tratteggiata, d'asse, nascosta — che dxf-viewer ignora.
 *
 * La libreria disegna **tutte le linee continue**: lo dice il suo README
 * («all lines are rendered in continuous style for now») e nel sorgente il
 * metodo che dovrebbe risolvere il tipo di linea restituisce sempre zero. Su
 * una tavola di cantiere vuol dire perdere un'informazione: il filo di un muro
 * da demolire, un sottoservizio interrato, una linea d'asse diventavano linee
 * qualunque. E il lettore non legge nemmeno il tipo di linea dei layer.
 *
 * Qui si rimedia nel lavoratore che legge il file, in tre punti:
 *
 * 1. **Il lettore**: della tabella dei layer si annota il codice 6, il tipo
 *    di linea, che la libreria scarta. Si fa con una passata a parte sulla
 *    sola sezione TABLES, che sta in testa al file ed è piccola.
 * 2. **Quale motivo**: per ogni entità si risolve il tipo di linea come fa il
 *    CAD — il suo, o quello del layer se è «DaLayer» — e la lunghezza dei
 *    tratti si moltiplica per `$LTSCALE` e per la scala dell'entità
 *    (codice 48). `$CELTSCALE` non serve: vale per le entità nuove, ed è già
 *    scritta nel 48 di ognuna.
 * 3. **La scena**: le linee che la libreria produrrebbe per quell'entità si
 *    spezzano in tratti, prima di entrare nella scena. Restano linee normali,
 *    con il loro colore e il loro layer: accendere, spegnere e colorare i
 *    livelli continua a funzionare senza saperne niente.
 *
 * Il motivo si percorre come in AutoCAD: su una polilinea ricomincia a ogni
 * vertice, a meno che la polilinea non abbia «generazione tipo di linea»
 * (il bit 128) — allora corre continuo da un capo all'altro. Una linea troppo
 * corta per contenere un motivo intero si disegna continua, come fa il CAD.
 *
 * Cosa resta continuo, di proposito:
 *
 * - le entità di un **blocco** con tipo «DaBlocco», o «DaLayer» sul layer 0:
 *   il loro tipo dipende dall'inserimento, ma la libreria costruisce il blocco
 *   una volta sola e lo riusa per tutti gli inserimenti;
 * - i motivi **così fitti** da essere comunque una linea piena a schermo: oltre
 *   un certo numero di tratti per linea, o oltre un tetto per tutta la tavola,
 *   si lascia la linea continua invece di riempire la memoria del telefono.
 *   È la stessa ragione di `TratteggiDxf` per le campiture.
 *
 * Le polilinee con **spessore** si tagliano allo stesso modo, e ogni tratto
 * diventa un pezzo di striscia piena disegnato da polilineeSpesse.js.
 *
 * I simboli e i testi dentro i tipi di linea complessi (codici 74/75) non si
 * disegnano: al loro posto resta lo spazio che il motivo gli riserva.
 *
 * Si tocca la pancia della libreria (moduli interni e metodi con il trattino):
 * è legata alla 1.0.48 del lockfile. Aggiornando dxf-viewer va riprovata una
 * tavola con linee tratteggiate — vedi docs/disegni.md.
 */
import { Vector2 } from 'three';
import { DxfScene, Entity } from 'dxf-viewer/src/DxfScene.js';
import DxfParser from 'dxf-viewer/src/parser/DxfParser.js';

/** Oltre quante ripetizioni del motivo una linea resta continua. */
const MASSIMO_RIPETIZIONI = 5000;

/** Oltre quanti tratti in tutta la tavola le linee restano continue. */
const MASSIMO_TRATTI = 2000000;

/** Le entità che hanno un tipo di linea. Le altre non passano di qui. */
const CURVE = new Set(['LINE', 'POLYLINE', 'LWPOLYLINE', 'ARC', 'CIRCLE', 'ELLIPSE', 'SPLINE']);

// --- 1. Il lettore ---------------------------------------------------------

/**
 * Il tipo di linea di ogni layer, letto dalla tabella LAYER.
 *
 * Si scorre il testo a coppie di righe dall'inizio, e ci si ferma alla fine
 * della sezione TABLES: le entità, che sono quasi tutto il file, non si
 * guardano nemmeno.
 *
 * @return {Map<string, string>} nome del layer → nome del tipo di linea
 */
export function tipiDeiLayer(testo) {
    const tipi = new Map();
    let pos = 0;
    let inLayer = false;
    let nome = null;
    let tipo = null;

    const riga = () => {
        if (pos >= testo.length) return null;
        let fine = testo.indexOf('\n', pos);
        if (fine < 0) fine = testo.length;
        const r = testo.slice(pos, fine).trim();
        pos = fine + 1;

        return r;
    };

    const chiudi = () => {
        if (inLayer && nome !== null && tipo) tipi.set(nome, tipo);
        nome = null;
        tipo = null;
    };

    for (;;) {
        const codice = riga();
        const valore = riga();

        if (codice === null || valore === null) break;

        if (codice === '0') {
            chiudi();
            if (valore === 'ENDSEC' && tipi.size) break;
            inLayer = valore === 'LAYER';
            continue;
        }

        if (!inLayer) {
            // Si è arrivati ai blocchi o alle entità: le tabelle sono finite.
            if (codice === '2' && (valore === 'ENTITIES' || valore === 'BLOCKS')) break;
            continue;
        }

        if (codice === '2') nome = valore;
        else if (codice === '6') tipo = valore;
    }

    chiudi();

    return tipi;
}

const leggiOriginale = DxfParser.prototype._parse;

DxfParser.prototype._parse = function (testo) {
    const dxf = leggiOriginale.call(this, testo);
    const layers = dxf?.tables?.layer?.layers;

    if (layers && typeof testo === 'string') {
        for (const [nome, tipo] of tipiDeiLayer(testo)) {
            if (layers[nome]) layers[nome].lineType = tipo;
        }
    }

    return dxf;
};

// --- 2. Quale motivo -------------------------------------------------------

const costruisciOriginale = DxfScene.prototype.Build;

DxfScene.prototype.Build = function (dxf, ...resto) {
    this.motiviLinea = new Map();
    this.trattiGenerati = 0;
    this.scalaTipiLinea = Math.abs(Number(dxf?.header?.$LTSCALE)) || 1;

    for (const tipo of Object.values(dxf?.tables?.lineType?.lineTypes ?? {})) {
        if (tipo?.name && Array.isArray(tipo.pattern) && tipo.pattern.length) {
            this.motiviLinea.set(tipo.name.toUpperCase(), tipo.pattern.map(Number));
        }
    }

    return costruisciOriginale.call(this, dxf, ...resto);
};

/**
 * Il motivo di un'entità, già in unità di disegno; null se è continua.
 *
 * @return {?number[]} lunghezze: positive i tratti, negative gli spazi, zero i punti
 */
function motivoDi(scena, entity, blockCtx) {
    if (!scena.motiviLinea?.size) return null;

    let nome = (entity.lineType ?? '').toUpperCase();

    if (nome === 'BYBLOCK') return null;

    if (nome === '' || nome === 'BYLAYER') {
        const layer = entity.layer ?? null;

        // Dentro un blocco, il layer 0 è quello dell'inserimento: qui non si sa.
        if (blockCtx && (layer === null || layer === '0')) return null;

        nome = (scena.layers.get(layer ?? '0')?.lineType ?? '').toUpperCase();
    }

    const motivo = scena.motiviLinea.get(nome);

    // Un motivo senza spazi è una linea continua scritta in un altro modo.
    if (!motivo || !motivo.some((l) => l < 0)) return null;

    const scala = scena.scalaTipiLinea * (Math.abs(Number(entity.lineTypeScale)) || 1);
    const scalato = motivo.map((l) => l * scala);
    const periodo = scalato.reduce((s, l) => s + Math.abs(l), 0);

    if (!(periodo > 0) || !Number.isFinite(periodo)) return null;

    return scalato;
}

// --- 3. La scena -----------------------------------------------------------

const smistaOriginale = DxfScene.prototype._ProcessDxfEntity;

DxfScene.prototype._ProcessDxfEntity = function (entity, blockCtx = null) {
    const prima = this.motivoCorrente;
    this.motivoCorrente = CURVE.has(entity.type) ? motivoDi(this, entity, blockCtx) : null;

    try {
        smistaOriginale.call(this, entity, blockCtx);
    } finally {
        this.motivoCorrente = prima;
    }
};

const scomponiPolilinea = DxfScene.prototype._DecomposePolyline;

DxfScene.prototype._DecomposePolyline = function* (entity, blockCtx = null) {
    // Il motivo corre continuo, o la polilinea non è una semplice spezzata
    // piana: la si lascia alla libreria, e i tratti si fanno sul percorso
    // intero.
    if (!this.motivoCorrente
        || entity.isPolyfaceMesh || entity.is3dPolyline || entity.is3dPolygonMesh
        || entity.includesCurveFitVertices || entity.includesSplineFitVertices) {
        yield* scomponiPolilinea.call(this, entity, blockCtx);

        return;
    }

    if (haSpessore(entity)) {
        yield* polilineaSpessaTratteggiata.call(this, entity, blockCtx, this.motivoCorrente);

        return;
    }

    if (entity.hasContinuousLinetypePattern) {
        yield* scomponiPolilinea.call(this, entity, blockCtx);

        return;
    }

    // Il motivo ricomincia a ogni vertice: ogni lato è un percorso a sé.
    const vertici = this._MirrorEntityVertices(entity, entity.vertices);
    const quanti = vertici.length;
    const layer = this._GetEntityLayer(entity, blockCtx);
    const color = this._GetEntityColor(entity, blockCtx);

    for (let i = 0; i < (entity.shape ? quanti : quanti - 1); i++) {
        const a = vertici[i];
        const b = vertici[(i + 1) % quanti];
        const punti = [new Vector2(a.x, a.y)];

        if (a.bulge) this._GenerateBulgeVertices(punti, a, b, a.bulge);
        else punti.push(new Vector2(b.x, b.y));

        if (punti.length < 2) continue;

        yield new Entity({ type: Entity.Type.POLYLINE, vertices: punti, layer, color });
    }
};

/**
 * Una polilinea con spessore e un tipo di linea: una striscia a pezzi.
 *
 * La striscia la disegna polilineeSpesse.js, e qui non la si rifà: si taglia
 * la polilinea nei tratti del motivo, ognuno con la larghezza che la
 * polilinea ha in quel punto, e ogni tratto si consegna a lei come una
 * polilinea spessa a sé. I capi dei tratti sono dritti, come in AutoCAD; gli
 * angoli dentro un tratto restano a punta.
 *
 * Gli archi si spezzano prima in corde, con il passo della libreria, e la
 * larghezza che varia lungo un lato si distribuisce sulla lunghezza dell'arco.
 * I punti del motivo (gli zeri) su una striscia non si disegnano.
 */
function* polilineaSpessaTratteggiata(entity, blockCtx, motivo) {
    const vertici = this._MirrorEntityVertices(entity, entity.vertices);
    const quanti = vertici.length;

    if (quanti < 2) return;

    const larghezza = (v, chi) => v[chi] ?? entity[chi] ?? entity.width ?? 0;
    const lati = [];

    for (let i = 0; i < (entity.shape ? quanti : quanti - 1); i++) {
        const a = vertici[i];
        const b = vertici[(i + 1) % quanti];
        const w0 = larghezza(a, 'startWidth');
        const w1 = larghezza(a, 'endWidth');
        const punti = [new Vector2(a.x, a.y)];

        if (a.bulge) this._GenerateBulgeVertices(punti, a, b, a.bulge);
        else punti.push(new Vector2(b.x, b.y));

        let lunghezza = 0;
        for (let k = 1; k < punti.length; k++) lunghezza += punti[k].distanceTo(punti[k - 1]);

        const lato = [];
        let percorsa = 0;

        for (let k = 1; k < punti.length; k++) {
            const l = punti[k].distanceTo(punti[k - 1]);

            if (l < 1e-12) continue;

            const t0 = lunghezza > 0 ? percorsa / lunghezza : 0;
            percorsa += l;
            const t1 = lunghezza > 0 ? percorsa / lunghezza : 1;

            lato.push({ a: punti[k - 1], b: punti[k], wa: w0 + (w1 - w0) * t0, wb: w0 + (w1 - w0) * t1, l });
        }

        if (lato.length) lati.push(lato);
    }

    // Con «generazione tipo di linea» il motivo corre su tutta la polilinea,
    // altrimenti ricomincia a ogni lato.
    const percorsi = entity.hasContinuousLinetypePattern ? [lati.flat()] : lati;

    // La polilinea che polilineeSpesse.js riceve: la stessa entità, con i
    // vertici del pezzo. Le coordinate sono già specchiate, l'estrusione non
    // deve rispecchiarle; le larghezze stanno tutte sui vertici.
    const pezzo = (tratti) => ({
        ...entity,
        extrusionDirection: undefined,
        shape: false,
        bulge: undefined,
        vertices: [
            ...tratti.map((t) => ({ x: t.a.x, y: t.a.y, startWidth: t.wa, endWidth: t.wb })),
            { x: tratti[tratti.length - 1].b.x, y: tratti[tratti.length - 1].b.y, startWidth: 0, endWidth: 0 },
        ],
    });

    for (const percorso of percorsi) {
        const pezzi = tagliaStriscia(this, percorso, motivo);

        for (const tratti of pezzi ?? [percorso]) {
            if (tratti.length) yield* scomponiPolilinea.call(this, pezzo(tratti), blockCtx);
        }
    }
}

/**
 * I tratti del motivo lungo una catena di lati con larghezza.
 *
 * @return {?Array<Array<{a, b, wa, wb, l}>>} i pezzi; null se la catena resta continua
 */
function tagliaStriscia(scena, catena, motivo) {
    const periodo = motivo.reduce((s, l) => s + Math.abs(l), 0);
    const totale = catena.reduce((s, t) => s + t.l, 0);

    if (totale < periodo || totale / periodo > MASSIMO_RIPETIZIONI) return null;

    const stima = Math.ceil(totale / periodo) * motivo.length;

    if ((scena.trattiGenerati ?? 0) + stima > MASSIMO_TRATTI) return null;

    scena.trattiGenerati = (scena.trattiGenerati ?? 0) + stima;

    // Il punto, e la larghezza, a una distanza `d` dentro il lato `t`.
    const dentro = (t, d) => {
        const f = t.l > 0 ? Math.min(1, Math.max(0, d / t.l)) : 0;

        return {
            p: new Vector2(t.a.x + (t.b.x - t.a.x) * f, t.a.y + (t.b.y - t.a.y) * f),
            w: t.wa + (t.wb - t.wa) * f,
        };
    };

    // Il pezzo di catena fra le distanze `da` e `fino`.
    const ritaglia = (da, fino) => {
        const tratti = [];
        let inizio = 0;

        for (const t of catena) {
            const fine = inizio + t.l;

            if (fine > da && inizio < fino) {
                const p = dentro(t, Math.max(da, inizio) - inizio);
                const q = dentro(t, Math.min(fino, fine) - inizio);
                const l = p.p.distanceTo(q.p);

                if (l > 1e-12) tratti.push({ a: p.p, b: q.p, wa: p.w, wb: q.w, l });
            }

            if (fine >= fino) break;
            inizio = fine;
        }

        return tratti;
    };

    const pezzi = [];
    let d = 0;

    while (d < totale) {
        for (const elemento of motivo) {
            if (d >= totale) break;

            if (elemento > 0) pezzi.push(ritaglia(d, Math.min(totale, d + elemento)));
            d += Math.abs(elemento);
        }
    }

    return pezzi;
}

function haSpessore(entity) {
    return (entity.width ?? 0) > 0
        || (entity.startWidth ?? 0) > 0
        || (entity.endWidth ?? 0) > 0
        || (entity.vertices ?? []).some((v) => (v.startWidth ?? 0) > 0 || (v.endWidth ?? 0) > 0);
}

const elaboraOriginale = DxfScene.prototype._ProcessEntity;

DxfScene.prototype._ProcessEntity = function (entity, blockCtx = null) {
    const motivo = this.motivoCorrente;

    if (!motivo || (entity.type !== Entity.Type.LINE_SEGMENTS && entity.type !== Entity.Type.POLYLINE)) {
        elaboraOriginale.call(this, entity, blockCtx);

        return;
    }

    const percorsi = [];

    if (entity.type === Entity.Type.LINE_SEGMENTS) {
        for (let i = 0; i + 1 < entity.vertices.length; i += 2) {
            percorsi.push([entity.vertices[i], entity.vertices[i + 1]]);
        }
    } else {
        const v = entity.vertices;
        percorsi.push(entity.shape && v.length > 2 ? [...v, v[0]] : v);
    }

    const segmenti = [];
    const punti = [];
    const continui = [];

    for (const percorso of percorsi) {
        if (!tratteggia(this, percorso, motivo, segmenti, punti)) {
            continui.push(percorso);
        }
    }

    const comune = { layer: entity.layer, color: entity.color, lineType: entity.lineType };

    if (segmenti.length) {
        elaboraOriginale.call(this, new Entity({ type: Entity.Type.LINE_SEGMENTS, vertices: segmenti, ...comune }), blockCtx);
    }

    if (punti.length) {
        elaboraOriginale.call(this, new Entity({ type: Entity.Type.POINTS, vertices: punti, ...comune }), blockCtx);
    }

    for (const percorso of continui) {
        elaboraOriginale.call(this, new Entity({ type: Entity.Type.POLYLINE, vertices: percorso, ...comune }), blockCtx);
    }
};

/**
 * Spezza un percorso nei tratti del motivo.
 *
 * I tratti si aggiungono a `segmenti` (a coppie di vertici) e i punti del
 * motivo a `punti`. Il motivo parte dal primo vertice con il suo primo
 * elemento e corre lungo il percorso senza ricominciare ai vertici intermedi:
 * è così che un arco, già spezzato in corde dalla libreria, resta tratteggiato
 * come un arco e non come tante corde.
 *
 * @return {boolean} false se il percorso va lasciato continuo
 */
export function tratteggia(scena, percorso, motivo, segmenti, punti) {
    const quanti = percorso.length;

    if (quanti < 2) return false;

    const periodo = motivo.reduce((s, l) => s + Math.abs(l), 0);
    const lunghezze = new Array(quanti - 1);
    let totale = 0;

    for (let i = 1; i < quanti; i++) {
        const dx = percorso[i].x - percorso[i - 1].x;
        const dy = percorso[i].y - percorso[i - 1].y;
        lunghezze[i - 1] = Math.hypot(dx, dy);
        totale += lunghezze[i - 1];
    }

    // Troppo corta per un motivo intero, o così fitta da essere piena: come
    // nel CAD, una linea continua.
    if (totale < periodo || totale / periodo > MASSIMO_RIPETIZIONI) return false;

    const stima = Math.ceil(totale / periodo) * motivo.length;

    if ((scena.trattiGenerati ?? 0) + stima > MASSIMO_TRATTI) return false;

    scena.trattiGenerati = (scena.trattiGenerati ?? 0) + stima;

    // Il punto a una certa distanza dall'inizio del percorso. `lato` e
    // `inizioLato` avanzano soltanto: le distanze arrivano in ordine.
    let lato = 0;
    let inizioLato = 0;

    const punto = (d) => {
        while (lato < quanti - 2 && inizioLato + lunghezze[lato] < d) {
            inizioLato += lunghezze[lato];
            lato++;
        }

        const a = percorso[lato];
        const b = percorso[lato + 1];
        const t = lunghezze[lato] > 0 ? Math.min(1, Math.max(0, (d - inizioLato) / lunghezze[lato])) : 0;

        return new Vector2(a.x + (b.x - a.x) * t, a.y + (b.y - a.y) * t);
    };

    // Un tratto da `da` ad `a` lungo il percorso: se gira un angolo del
    // percorso, passa anche dai vertici, così segue la curva.
    const tratto = (da, fino) => {
        let precedente = punto(da);

        while (lato < quanti - 2 && inizioLato + lunghezze[lato] < fino) {
            const vertice = percorso[lato + 1];
            const v = new Vector2(vertice.x, vertice.y);
            segmenti.push(precedente, v);
            precedente = v;
            inizioLato += lunghezze[lato];
            lato++;
        }

        segmenti.push(precedente, punto(fino));
    };

    let d = 0;

    while (d < totale) {
        for (const elemento of motivo) {
            if (d >= totale) break;

            if (elemento > 0) {
                tratto(d, Math.min(totale, d + elemento));
                d += elemento;
            } else if (elemento < 0) {
                d -= elemento;
            } else {
                punti.push(punto(d));
            }
        }
    }

    return true;
}

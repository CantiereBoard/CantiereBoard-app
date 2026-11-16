/**
 * Trasparenza dei livelli e colori del disegno, per i DWG e i DXF.
 *
 * dxf-viewer non sa né l'una né l'altra cosa, e la ragione è nel modo in cui
 * risparmia: i materiali sono **condivisi per colore**, non per livello. Tutte
 * le linee rosse della tavola — muri, quote, arredi — usano lo stesso
 * materiale, e cambiarne l'opacità renderebbe trasparenti tutte insieme.
 *
 * Quindi un livello che deve apparire diverso riceve **materiali suoi**: copie
 * di quelli originali, con lo shader che accetta l'opacità e il colore già
 * convertito in grigio o in nero. Le copie sono in cache per (materiale
 * originale, opacità, modo dei colori): dieci livelli trasparenti al 50%
 * condividono le stesse, e la tavola non si riempie di materiali.
 *
 * Il materiale originale resta appeso all'oggetto (`userData`) e torna al suo
 * posto quando il livello ritorna normale: opaco e a colori un livello non
 * paga niente, nemmeno la fusione con lo sfondo.
 *
 * Tocca solo gli oggetti dei livelli (`vista.layers`): gli appunti, il metro e
 * le altre cose disegnate sopra la tavola restano come sono. Un appunto rosso
 * resta rosso anche sul disegno in monocromo, ed è proprio quello che serve.
 */
import * as three from 'three';

/** Le tre maniere di colorare il disegno. Le stesse chiavi del server. */
export const MODI_COLORE = {
    originali: 'Colori',
    grigi: 'Grigi',
    monocromo: 'Mono',
};

const cache = new Map();

/**
 * La riga dello shader di dxf-viewer che fissa l'opacità a 1.
 *
 * Per forma e non per testo esatto: a seconda della versione la libreria
 * scrive `vec4(color, 1.0)` o `vec4(LinearToSRGB(color), 1.0)`, e cercare la
 * riga com'era in una versione lasciava le trasparenze senza effetto nell'altra
 * — in silenzio, con i grigi che invece funzionavano. Quello che conta è solo
 * l'ultimo argomento.
 */
const OPACO = /fragColor\s*=\s*vec4\((.*),\s*1\.0\s*\);/;

/**
 * Applica a ogni livello la sua trasparenza e a tutti il modo dei colori.
 *
 * @param {object} vista  il DxfViewer
 * @param {Map<string, number>} trasparenze  livello → percentuale (0 = opaco)
 * @param {'originali'|'grigi'|'monocromo'} colori
 * @param {Set<string>} aColori  i livelli che restano a colori anche in grigi o monocromo
 */
export function applicaAspettoDxf(vista, trasparenze, colori, aColori = new Set()) {
    if (!vista?.layers) return;

    // Anche il livello di riserva della libreria, che non è in `layers`: ci
    // finisce quello che sta su un livello che il file non dichiara, e senza
    // resterebbe a colori su una tavola in monocromo.
    const strati = [...vista.layers];
    if (vista.defaultLayer && ![...vista.layers.values()].includes(vista.defaultLayer)) {
        strati.push([vista.defaultLayer.name, vista.defaultLayer]);
    }

    for (const [nome, livello] of strati) {
        const opacita = 1 - Math.min(90, Math.max(0, trasparenze.get(nome) ?? 0)) / 100;
        const modo = aColori.has(nome) ? 'originali' : colori;

        for (const oggetto of livello.objects ?? []) {
            const originale = oggetto.userData.materialeOriginale ?? oggetto.material;

            if (opacita >= 1 && modo === 'originali') {
                if (oggetto.userData.materialeOriginale) {
                    oggetto.material = originale;
                    delete oggetto.userData.materialeOriginale;
                }
                continue;
            }

            oggetto.userData.materialeOriginale = originale;
            oggetto.material = materialeVariato(originale, opacita, modo);
        }
    }
}

function materialeVariato(originale, opacita, colori) {
    const chiave = `${originale.uuid}|${opacita.toFixed(2)}|${colori}`;
    const pronto = cache.get(chiave);

    if (pronto) return pronto;

    const copia = originale.clone();

    // Lo shader del frammento di dxf-viewer è uno solo, per linee, campiture,
    // testi e punti: se una versione futura lo cambiasse e la riga non ci
    // fosse più, il livello resta opaco ma il colore si converte comunque.
    if (OPACO.test(copia.fragmentShader ?? '')) {
        copia.fragmentShader = copia.fragmentShader
            .replace('uniform vec3 color;', 'uniform vec3 color;\nuniform float opacita;')
            .replace(OPACO, 'fragColor = vec4($1, opacita);');
        copia.uniforms.opacita = { value: opacita };
        copia.transparent = opacita < 1;
    }

    const colore = originale.uniforms?.color?.value;

    if (colore) {
        copia.uniforms.color = { value: convertiColore(colore, colori) };
    }

    copia.needsUpdate = true;
    cache.set(chiave, copia);

    return copia;
}

/**
 * Il colore in grigio o in nero.
 *
 * Il grigio è la luminanza, con i pesi di Rec. 709 sulle componenti che
 * dxf-viewer passa allo shader: quelle che danno il colore che si vede.
 * Il monocromo è nero pieno, come una stampa con il pennino monocromatico:
 * è il modo di leggere una tavola in cui il colore distingue i livelli ma
 * nasconde le linee chiare.
 */
function convertiColore(colore, colori) {
    if (colori === 'monocromo') return new three.Color(0, 0, 0);

    if (colori === 'grigi') {
        const l = 0.2126 * colore.r + 0.7152 * colore.g + 0.0722 * colore.b;

        return new three.Color(l, l, l);
    }

    return colore.clone();
}

/** Libera i materiali copiati: si chiama quando si chiude il disegno. */
export function liberaAspetto() {
    for (const materiale of cache.values()) materiale.dispose();
    cache.clear();
}

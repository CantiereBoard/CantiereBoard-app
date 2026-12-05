/**
 * Il disegno degli appunti sopra una foto: tratti, testi e quote.
 *
 * Serve a chi li scrive (`AppuntiFoto`) e a chi li mostra sopra la miniatura
 * e la foto aperta (`SegniFoto`). È lo stesso di
 * `App\Services\AppuntiFotoSvg`, che li mette nell'archivio del cantiere: chi
 * cambia la forma di una quota qui la cambia anche là.
 *
 * Tracciati e geometrie si ricordano per oggetto: un segno cambiato va
 * sostituito con un oggetto nuovo, non modificato sul posto.
 */
import { reactive } from 'vue';
import api from './api';

const tracciati = new WeakMap();

/** Curve per i punti di mezzo, come per i tratti sulle tavole. */
export function tracciato(p) {
    let d = `M${n(p[0])} ${n(p[1])}`;
    const quanti = p.length / 2;

    for (let i = 1; i < quanti - 1; i++) {
        d += ` Q${n(p[2 * i])} ${n(p[2 * i + 1])} ${n((p[2 * i] + p[2 * i + 2]) / 2)} ${n((p[2 * i + 1] + p[2 * i + 3]) / 2)}`;
    }

    return `${d} L${n(p[p.length - 2])} ${n(p[p.length - 1])}`;
}

export function tracciatoDi(e) {
    if (!tracciati.has(e)) tracciati.set(e, tracciato(e.punti));

    return tracciati.get(e);
}

/** Due decimali: abbastanza per un pixel, e il JSON resta corto. */
export function n(v) {
    return Math.round(v * 100) / 100;
}

/** Le misure di una quota: vedi `AppuntiFotoSvg::geometriaQuota()`. */
export function geometriaQuota(q) {
    const [x1, y1, x2, y2] = q.punti;
    const lunghezza = Math.hypot(x2 - x1, y2 - y1);

    if (!lunghezza) return null;

    const s = q.spessore;
    const d = q.dimensione;
    const ux = (x2 - x1) / lunghezza;
    const uy = (y2 - y1) / lunghezza;
    const nx = -uy;
    const ny = ux;
    const freccia = Math.min(Math.max(s * 4, d * 0.5), lunghezza / 3);
    const mezza = freccia * 0.35;
    const trattino = Math.max(freccia, d * 0.45);

    // Mai a testa in giù, e le verticali si leggono dal basso in alto, come
    // sulle tavole: l'angolo sta fra -90 (compreso) e 90 (escluso).
    let angolo = Math.atan2(y2 - y1, x2 - x1) * 180 / Math.PI;
    if (angolo >= 90) angolo -= 180;
    else if (angolo < -90) angolo += 180;

    const segmenti = [
        [x1, y1, x2, y2],
        [x1 - nx * trattino, y1 - ny * trattino, x1 + nx * trattino, y1 + ny * trattino],
        [x2 - nx * trattino, y2 - ny * trattino, x2 + nx * trattino, y2 + ny * trattino],
    ];

    return {
        linee: segmenti.map(([a, b, c, e]) => `M${n(a)} ${n(b)} L${n(c)} ${n(e)}`).join(' '),
        frecce: [
            [x1, y1, x1 + ux * freccia + nx * mezza, y1 + uy * freccia + ny * mezza, x1 + ux * freccia - nx * mezza, y1 + uy * freccia - ny * mezza],
            [x2, y2, x2 - ux * freccia + nx * mezza, y2 - uy * freccia + ny * mezza, x2 - ux * freccia - nx * mezza, y2 - uy * freccia - ny * mezza],
        ].map((f) => `${n(f[0])},${n(f[1])} ${n(f[2])},${n(f[3])} ${n(f[4])},${n(f[5])}`),
        trasforma: `translate(${n((x1 + x2) / 2)} ${n((y1 + y2) / 2)}) rotate(${n(angolo)})`,
        testoY: n(-(s * 1.5 + d * 0.25)),
    };
}

const geometrie = new WeakMap();

export function geometriaDi(q) {
    if (!geometrie.has(q)) geometrie.set(q, geometriaQuota(q));

    return geometrie.get(q);
}

export function righe(testo) {
    return testo.split('\n');
}

/**
 * Gli appunti delle foto che li mostrano sopra: la cronologia, il pannello di
 * un punto.
 *
 * Non vengono con l'elenco delle foto, che resterebbe pesante anche per chi
 * non li guarda: si chiedono foto per foto, quando la miniatura entra in vista
 * o la foto si apre, una volta sola e poche per volta.
 *
 * `appunti[chiave]` è `undefined` finché non arrivano, poi il foglio
 * (`{ larghezza, altezza, elementi }`) o `null` se la foto non ne ha.
 */
export function usaAppuntiFoto({ insieme = 3 } = {}) {
    const appunti = reactive({});
    const chieste = new Set();
    const coda = [];
    let inCorso = 0;

    // Le foto di un punto sono sempre allegati, e non lo dicono.
    const tipoDi = (f) => f.tipo ?? 'allegato';
    const chiave = (f) => `${tipoDi(f)}/${f.id}`;

    function avanti() {
        while (inCorso < insieme && coda.length) {
            const f = coda.shift();
            const k = chiave(f);
            inCorso++;

            api.get(`/fotografie/${tipoDi(f)}/${f.id}/appunti`)
                .then(({ data }) => { appunti[k] = data.appunti?.elementi?.length ? data.appunti : null; })
                // Si riproverà alla prossima occasione: senza appunti la foto si vede lo stesso.
                .catch(() => { chieste.delete(k); })
                .finally(() => {
                    inCorso--;
                    avanti();
                });
        }
    }

    /** Li chiede, se la foto ne ha e non sono già arrivati o in arrivo. */
    function carica(f, subito = false) {
        if (!f?.con_appunti) return;

        const k = chiave(f);

        if (chieste.has(k)) return;

        chieste.add(k);
        coda[subito ? 'unshift' : 'push'](f);
        avanti();
    }

    /** Quelli appena salvati dall'editor: non serve richiederli. */
    function aggiorna(f, foglio) {
        const k = chiave(f);
        chieste.add(k);
        appunti[k] = foglio?.elementi?.length ? foglio : null;
    }

    function di(f) {
        return f?.con_appunti ? appunti[chiave(f)] ?? null : null;
    }

    return { carica, aggiorna, di };
}

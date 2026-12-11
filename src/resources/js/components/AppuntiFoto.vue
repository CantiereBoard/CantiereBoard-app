<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import api from '../lib/api';
import { geometriaQuota, n, tracciato } from '../lib/segniFoto';
import { LARGHEZZA_MINIMA, riquadroDi } from '../lib/riquadroTesto';
import { COLORI_APPUNTI } from '../lib/coloriAppunti';
import SegniFoto from './SegniFoto.vue';

/**
 * Appunti e quote sopra una foto.
 *
 * Come il lucido sopra una tavola: si scrive **sopra** la foto, che resta il
 * file scattato. Tre cose si possono lasciare:
 *
 * - **tratti** a mano, con la penna — cerchiare la crepa, la freccia verso il
 *   tubo;
 * - **testi** battuti, dove si tocca — «da rifare», «quota sotto trave»;
 * - **quote**: una linea di quotatura da un punto a un altro, con le frecce e
 *   il valore scritto sopra. Il valore lo scrive chi quota: una foto non ha
 *   una scala, e la misura vera è quella presa col metro in cantiere.
 *
 * Tutto sta in **pixel della foto** (`larghezza` × `altezza`, le misure vere
 * dell'immagine): così ogni segno resta sul suo pezzo di muro a qualunque
 * grandezza la foto venga mostrata, sul telefono come sul monitor. Spessori e
 * caratteri si scelgono in pixel dello schermo, cioè come si vedono mentre si
 * scrive, e si salvano in pixel della foto: sono inchiostro sulla foto, e
 * ingrandendo crescono con lei.
 *
 * Gli appunti si salvano sulla foto e li vede chiunque la veda. Chi non li può
 * salvare — la sola lettura, o una foto della sicurezza senza il permesso — ci
 * scrive lo stesso, per sé: restano qui finché non chiude, e si esportano.
 * Come per le tavole, un appunto che non si può portare fuori di qui è un
 * appunto che va riscritto in una mail.
 *
 * Il disegno di ogni segno è lo stesso di `App\Services\AppuntiFotoSvg`, che
 * li mette nell'archivio del cantiere: chi cambia la forma di una quota qui la
 * cambia anche là.
 */
const props = defineProps({
    // { tipo: 'allegato' | 'verbale', id, nome }
    foto: { type: Object, required: true },
    // L'object URL della foto intera, già scaricata col token.
    src: { type: String, default: null },
    // Da dove viene la foto, per la testata: «Tavola A01 — pilastro P3».
    titolo: { type: String, default: '' },
});

const emit = defineEmits(['chiudi', 'salvati']);

// Il bianco solo qui: sopra una foto scura è il colore che si legge.
const COLORI = [...COLORI_APPUNTI, { nome: 'Bianco', valore: '#ffffff' }];

/** In pixel dello schermo: quello che si vede mentre si scrive. */
const SPESSORI = [2, 4, 8];
const GRANDEZZE = [
    { nome: 'Piccolo', valore: 14 },
    { nome: 'Medio', valore: 20 },
    { nome: 'Grande', valore: 30 },
];

const STRUMENTI = [
    { chiave: 'mano', icona: '✋', nome: 'Sposta e ingrandisci' },
    { chiave: 'penna', icona: '✏️', nome: 'Penna' },
    { chiave: 'testo', icona: '🔤', nome: 'Testo: tocca dove scriverlo' },
    { chiave: 'quota', icona: '📏', nome: 'Quota: tira la linea, poi scrivi la misura' },
    { chiave: 'gomma', icona: '🧽', nome: 'Gomma: toglie il segno intero' },
];

const strumento = ref('mano');
const colore = ref(COLORI[0].valore);
const spessore = ref(4);
const grandezza = ref(20);

const elementi = ref([]);
const modificabili = ref(false);
const caricando = ref(true);
const sporco = ref(false);
const salvando = ref(false);
const esportando = ref(false);
const messaggio = ref('');
const errore = ref('');

/** Le misure vere della foto, lette quando l'immagine arriva. */
const larghezza = ref(0);
const altezza = ref(0);
/** Gli appunti arrivati dal server, in attesa delle misure della foto. */
let salvati = null;

const palco = ref(null);
const svg = ref(null);
const immagine = ref(null);
const campo = ref(null);

// --- Vista: la foto adattata al palco, poi ingrandita e spostata ------------

const palcoL = ref(0);
const palcoA = ref(0);
const zoom = ref(1);
const tx = ref(0);
const ty = ref(0);

/** La foto intera dentro il palco, come `object-fit: contain`. */
const adattata = computed(() => {
    if (!larghezza.value || !palcoL.value) return { l: 0, a: 0, x: 0, y: 0 };

    const k = Math.min(palcoL.value / larghezza.value, palcoA.value / altezza.value);
    const l = larghezza.value * k;
    const a = altezza.value * k;

    return { l, a, x: (palcoL.value - l) / 2, y: (palcoA.value - a) / 2 };
});

const stileFoglio = computed(() => ({
    left: `${adattata.value.x}px`,
    top: `${adattata.value.y}px`,
    width: `${adattata.value.l}px`,
    height: `${adattata.value.a}px`,
    transform: `translate(${tx.value}px, ${ty.value}px) scale(${zoom.value})`,
}));

/** Quanti pixel della foto stanno in un pixel dello schermo, adesso. */
function fotoPerPixel() {
    return adattata.value.l ? larghezza.value / (adattata.value.l * zoom.value) : 1;
}

let osservatore = null;

function misuraPalco() {
    if (!palco.value) return;

    palcoL.value = palco.value.clientWidth;
    palcoA.value = palco.value.clientHeight;
}

function adatta() {
    zoom.value = 1;
    tx.value = 0;
    ty.value = 0;
}

/** Ingrandisce tenendo fermo il punto dello schermo che sta sotto (cx, cy). */
function ingrandisci(fattore, cx, cy) {
    const r = palco.value.getBoundingClientRect();
    const nuovo = Math.min(20, Math.max(1, zoom.value * fattore));
    // Il punto sotto il cursore, nel foglio non ingrandito.
    const lx = (cx - r.left - adattata.value.x - tx.value) / zoom.value;
    const ly = (cy - r.top - adattata.value.y - ty.value) / zoom.value;

    zoom.value = nuovo;
    tx.value = cx - r.left - adattata.value.x - lx * nuovo;
    ty.value = cy - r.top - adattata.value.y - ly * nuovo;

    if (nuovo === 1) adatta();
}

function rotella(e) {
    e.preventDefault();
    ingrandisci(Math.exp(-e.deltaY * 0.0015), e.clientX, e.clientY);
}

// --- Caricamento --------------------------------------------------------

const base = computed(() => `/fotografie/${props.foto.tipo}/${props.foto.id}/appunti`);

onMounted(async () => {
    misuraPalco();
    osservatore = new ResizeObserver(misuraPalco);
    osservatore.observe(palco.value);
    window.addEventListener('keydown', tastiera);

    try {
        const { data } = await api.get(base.value);
        salvati = data.appunti;
        modificabili.value = data.modificabili;
        componi();
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a leggere gli appunti di questa foto.';
    } finally {
        caricando.value = false;
    }
});

onBeforeUnmount(() => {
    osservatore?.disconnect();
    window.removeEventListener('keydown', tastiera);
});

function fotoArrivata() {
    larghezza.value = immagine.value.naturalWidth;
    altezza.value = immagine.value.naturalHeight;
    componi();
}

/**
 * Mette sulla foto gli appunti arrivati, quando ci sono sia loro sia le misure.
 *
 * Se la foto si mostra a una grandezza diversa da quella su cui sono stati
 * scritti — non dovrebbe, ma un browser che non gira le foto secondo l'EXIF
 * scambia larghezza e altezza — si riportano in scala invece di finire fuori
 * dalla foto.
 */
function componi() {
    if (!salvati || !larghezza.value) return;

    const kx = larghezza.value / salvati.larghezza;
    const ky = altezza.value / salvati.altezza;
    const k = Math.sqrt(kx * ky);

    elementi.value = (salvati.elementi ?? []).map((e) => {
        const copia = { ...e };

        if (e.punti) copia.punti = e.punti.map((v, i) => (i % 2 ? v * ky : v * kx));
        if (e.x !== undefined) { copia.x = e.x * kx; copia.y = e.y * ky; }
        if (e.spessore) copia.spessore = e.spessore * k;
        if (e.dimensione) copia.dimensione = e.dimensione * k;

        return copia;
    });
    salvati = null;
}

// --- Il segno che si sta facendo --------------------------------------------

/** Il tratto o la quota in corso, già pronti da disegnare. */
const vivo = ref(null);
let puntiVivi = null;
let fotogramma = 0;

/** Il testo o il valore che si sta scrivendo nella barra in basso. */
const scrittura = ref(null);   // { tipo, indice, elemento, testo }

const puntatori = new Map();
let gesto = null;

/** Da coordinate dello schermo a pixel della foto. */
function inFoto(e) {
    const r = svg.value.getBoundingClientRect();

    return {
        x: ((e.clientX - r.left) / r.width) * larghezza.value,
        y: ((e.clientY - r.top) / r.height) * altezza.value,
    };
}

function giu(e) {
    if (!larghezza.value) return;

    // Toccare la foto mentre si scrive conferma quello che si è scritto: è
    // il gesto di chi passa al segno dopo. Il tocco non comincia altro —
    // tranne sul riquadro del testo, che si allarga dal pallino e si sposta
    // trascinandolo.
    if (scrittura.value) {
        const presa = scrittura.value.tipo === 'testo' ? presaRiquadro(e) : null;

        if (presa) {
            palco.value.setPointerCapture?.(e.pointerId);
            puntatori.set(e.pointerId, { x: e.clientX, y: e.clientY });
            // Si parte da dove il riquadro si vede, che in fondo alla foto è
            // più in alto di dove lo si è toccato la prima volta.
            gesto = { tipo: presa, x: e.clientX, y: e.clientY, inizio: inFoto(e), elemento: testoVivo.value };

            return;
        }

        confermaScrittura();

        return;
    }

    palco.value.setPointerCapture?.(e.pointerId);
    puntatori.set(e.pointerId, { x: e.clientX, y: e.clientY });

    // Due dita: si sposta e si ingrandisce, qualunque sia lo strumento. Il
    // segno cominciato col primo dito si butta: era l'inizio del pizzico.
    if (puntatori.size === 2) {
        vivo.value = null;
        puntiVivi = null;
        const [a, b] = [...puntatori.values()];
        gesto = {
            tipo: 'pizzico',
            distanza: Math.hypot(a.x - b.x, a.y - b.y) || 1,
            centro: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 },
            zoom: zoom.value,
            tx: tx.value,
            ty: ty.value,
        };

        return;
    }

    if (puntatori.size > 2) return;

    if (strumento.value === 'mano' || e.button === 1) {
        gesto = { tipo: 'sposta', x: e.clientX, y: e.clientY, tx: tx.value, ty: ty.value };

        return;
    }

    if (e.button !== 0 && e.pointerType === 'mouse') return;

    const p = inFoto(e);
    gesto = { tipo: strumento.value, x: e.clientX, y: e.clientY, inizio: p };

    if (strumento.value === 'penna') {
        puntiVivi = [p.x, p.y];
        vivo.value = { tipo: 'tratto', colore: colore.value, spessore: spessore.value * fotoPerPixel(), d: tracciato(puntiVivi) };
    } else if (strumento.value === 'quota') {
        vivo.value = nuovaQuota(p, p);
    } else if (strumento.value === 'gomma') {
        cancellaSotto(e);
    }
}

function muovi(e) {
    if (!puntatori.has(e.pointerId)) return;

    puntatori.set(e.pointerId, { x: e.clientX, y: e.clientY });

    if (!gesto) return;

    if (gesto.tipo === 'pizzico' && puntatori.size === 2) {
        const [a, b] = [...puntatori.values()];
        const r = palco.value.getBoundingClientRect();
        const centro = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
        const nuovo = Math.min(20, Math.max(1, gesto.zoom * (Math.hypot(a.x - b.x, a.y - b.y) / gesto.distanza)));
        const lx = (gesto.centro.x - r.left - adattata.value.x - gesto.tx) / gesto.zoom;
        const ly = (gesto.centro.y - r.top - adattata.value.y - gesto.ty) / gesto.zoom;

        zoom.value = nuovo;
        tx.value = centro.x - r.left - adattata.value.x - lx * nuovo;
        ty.value = centro.y - r.top - adattata.value.y - ly * nuovo;
    } else if (gesto.tipo === 'sposta') {
        tx.value = gesto.tx + e.clientX - gesto.x;
        ty.value = gesto.ty + e.clientY - gesto.y;
    } else if (gesto.tipo === 'penna' && puntiVivi) {
        // Gli eventi persi fra un fotogramma e l'altro: senza, una curva
        // veloce esce come una spezzata.
        const campioni = e.getCoalescedEvents?.() ?? [e];
        const minimo = 0.75 * fotoPerPixel();

        for (const c of campioni.length ? campioni : [e]) {
            const p = inFoto(c);
            const ux = puntiVivi[puntiVivi.length - 2];
            const uy = puntiVivi[puntiVivi.length - 1];

            if (Math.hypot(p.x - ux, p.y - uy) >= minimo) puntiVivi.push(p.x, p.y);
        }

        ridisegnaVivo();
    } else if (gesto.tipo === 'quota') {
        vivo.value = nuovaQuota(gesto.inizio, inFoto(e));
    } else if (gesto.tipo === 'gomma') {
        cancellaSotto(e);
    } else if ((gesto.tipo === 'allarga' || gesto.tipo === 'trascina') && scrittura.value) {
        muoviRiquadro(gesto, inFoto(e));
    }
}

function su(e) {
    if (!puntatori.has(e.pointerId)) return;

    puntatori.delete(e.pointerId);

    if (!gesto) return;

    // Finito il pizzico, il dito che resta non comincia un segno.
    if (gesto.tipo === 'pizzico') {
        if (puntatori.size === 0) gesto = null;

        return;
    }

    // Il riquadro sistemato: si torna a scrivere.
    if (gesto.tipo === 'allarga' || gesto.tipo === 'trascina') {
        gesto = null;
        mettiFuoco();

        return;
    }

    const fermo = Math.hypot(e.clientX - gesto.x, e.clientY - gesto.y) < 8;
    const p = inFoto(e);

    if (gesto.tipo === 'penna' && puntiVivi) {
        aggiungi({
            tipo: 'tratto',
            colore: colore.value,
            spessore: n(spessore.value * fotoPerPixel()),
            punti: semplifica(puntiVivi, 0.4 * fotoPerPixel()).map(n),
        });
    } else if (gesto.tipo === 'quota') {
        if (fermo) {
            // Un tocco su una quota la riapre, per correggere il valore.
            const i = sotto(e, ['quota']);
            if (i !== null) apriScrittura('quota', i);
        } else {
            scrittura.value = { tipo: 'quota', indice: null, elemento: nuovaQuota(gesto.inizio, p), testo: '' };
            mettiFuoco();
        }
    } else if (gesto.tipo === 'testo' && fermo) {
        const i = sotto(e, ['testo']);

        if (i !== null) apriScrittura('testo', i);
        else {
            scrittura.value = { tipo: 'testo', indice: null, elemento: nuovoTesto(p), testo: '' };
            mettiFuoco();
        }
    }

    gesto = null;
    puntiVivi = null;

    if (!scrittura.value) vivo.value = null;
    else if (scrittura.value.tipo === 'quota' && scrittura.value.indice === null) vivo.value = { ...scrittura.value.elemento, valore: '…' };
    else vivo.value = null;
}

/**
 * Un testo nuovo, col riquadro che va dal punto toccato al bordo della foto:
 * è lo spazio che c'è, e il testo ci va a capo dentro invece di uscirne.
 * Toccando troppo vicino al bordo il riquadro si sposta a sinistra quanto
 * basta a tenere almeno qualche parola per riga.
 */
function nuovoTesto(p) {
    const dimensione = n(grandezza.value * fotoPerPixel());
    const minimo = Math.min(dimensione * 8, larghezza.value);
    const x = Math.min(p.x, larghezza.value - minimo);

    return {
        tipo: 'testo',
        colore: colore.value,
        dimensione,
        x: n(Math.max(0, x)),
        y: n(p.y),
        larghezza: n(larghezza.value - Math.max(0, x)),
    };
}

/** Il pallino che allarga il riquadro: a metà del lato destro. */
function manigliaDi(r) {
    return { x: r.x + r.l, y: r.y + r.a / 2 };
}

/**
 * Cosa si è preso del riquadro del testo che si sta scrivendo: il pallino
 * (`allarga`), il riquadro (`trascina`) o niente. Il pallino ha un margine
 * largo quanto un dito, il riquadro no: toccare appena fuori dal testo vuol
 * dire aver finito di scriverlo.
 */
function presaRiquadro(e) {
    const r = riquadroVivo.value;

    if (!r) return null;

    const p = inFoto(e);
    const m = manigliaDi(r);
    const k = fotoPerPixel();

    if (Math.hypot(p.x - m.x, p.y - m.y) <= 18 * k) return 'allarga';
    if (p.x >= r.x - 4 * k && p.x <= r.x + r.l + 4 * k && p.y >= r.y - 4 * k && p.y <= r.y + r.a + 4 * k) return 'trascina';

    return null;
}

/**
 * Allarga o sposta il riquadro, senza farlo uscire dalla foto: la larghezza
 * si ferma al bordo destro, e spostandolo non si porta oltre i bordi.
 */
function muoviRiquadro(g, p) {
    const el = g.elemento;
    const s = scrittura.value;

    if (g.tipo === 'allarga') {
        const l = Math.min(Math.max(p.x - el.x, el.dimensione * LARGHEZZA_MINIMA), larghezza.value - el.x);

        s.elemento = { ...s.elemento, larghezza: n(l) };

        return;
    }

    const r = riquadroDi({ ...el, testo: s.testo || ' ' });
    const x = Math.min(Math.max(el.x + p.x - g.inizio.x, 0), Math.max(larghezza.value - r.l, 0));
    const y = Math.min(Math.max(el.y + p.y - g.inizio.y, 0), Math.max(altezza.value - r.a, 0));

    s.elemento = { ...s.elemento, x: n(x), y: n(y) };
}

/**
 * Il testo come andrà sulla foto: dentro i bordi anche in basso. Un testo di
 * molte righe scritto in fondo alla foto sale quanto serve, invece di finire
 * tagliato sotto il bordo.
 */
function testoDentro(el) {
    const l = Math.min(el.larghezza ?? larghezza.value - el.x, larghezza.value - el.x);
    const dentro = { ...el, larghezza: n(Math.max(l, Math.min(el.dimensione * LARGHEZZA_MINIMA, larghezza.value))) };
    const r = riquadroDi(dentro);

    if (r.y + r.a > altezza.value) dentro.y = n(Math.max(0, altezza.value - r.a));

    return dentro;
}

/** Il riquadro del testo che si sta scrivendo, con quello che c'è scritto adesso. */
const testoVivo = computed(() => {
    const s = scrittura.value;

    // Già dentro i bordi, come andrà alla conferma: un testo in fondo alla
    // foto sale mentre lo si batte, invece di uscire e rientrare dopo.
    return s?.tipo === 'testo' ? testoDentro({ ...s.elemento, testo: s.testo }) : null;
});

const riquadroVivo = computed(() => {
    if (!testoVivo.value) return null;

    const r = riquadroDi({ ...testoVivo.value, testo: testoVivo.value.testo || ' ' });

    return { ...r, a: Math.max(r.a, testoVivo.value.dimensione * 1.2) };
});

/** I segni a schermo: il testo che si sta correggendo si vede nel suo riquadro, non due volte. */
const elementiMostrati = computed(() => {
    const s = scrittura.value;

    return s?.tipo === 'testo' && s.indice !== null ? elementi.value.filter((_, i) => i !== s.indice) : elementi.value;
});

/** Colore e grandezza scelti mentre si scrive un testo valgono per quel testo. */
function scegliColore(valore) {
    colore.value = valore;

    if (scrittura.value?.tipo === 'testo') scrittura.value.elemento = { ...scrittura.value.elemento, colore: valore };
}

function scegliGrandezza(valore) {
    grandezza.value = valore;

    if (scrittura.value?.tipo === 'testo') {
        scrittura.value.elemento = { ...scrittura.value.elemento, dimensione: n(valore * fotoPerPixel()) };
        mettiFuoco();
    }
}

function nuovaQuota(a, b) {
    return {
        tipo: 'quota',
        colore: colore.value,
        spessore: n(spessore.value * fotoPerPixel()),
        dimensione: n(grandezza.value * fotoPerPixel()),
        punti: [n(a.x), n(a.y), n(b.x), n(b.y)],
        valore: '',
    };
}

/** Il tratto in corso si ridisegna una volta per fotogramma, non per campione. */
function ridisegnaVivo() {
    if (fotogramma) return;

    fotogramma = requestAnimationFrame(() => {
        fotogramma = 0;

        if (puntiVivi && vivo.value) vivo.value = { ...vivo.value, d: tracciato(puntiVivi) };
    });
}

/** Butta i punti che non cambiano la forma (Ramer-Douglas-Peucker, iterativo). */
function semplifica(p, tolleranza) {
    const quanti = p.length / 2;

    if (quanti <= 2) return p.slice();

    const tieni = new Uint8Array(quanti);
    tieni[0] = 1;
    tieni[quanti - 1] = 1;
    const pila = [[0, quanti - 1]];

    while (pila.length) {
        const [a, b] = pila.pop();
        let massimo = 0;
        let indice = -1;

        for (let i = a + 1; i < b; i++) {
            const d = distanzaSegmento(p[2 * i], p[2 * i + 1], p[2 * a], p[2 * a + 1], p[2 * b], p[2 * b + 1]);
            if (d > massimo) { massimo = d; indice = i; }
        }

        if (massimo > tolleranza) {
            tieni[indice] = 1;
            pila.push([a, indice], [indice, b]);
        }
    }

    const fuori = [];
    for (let i = 0; i < quanti; i++) if (tieni[i]) fuori.push(p[2 * i], p[2 * i + 1]);

    return fuori;
}

function distanzaSegmento(px, py, ax, ay, bx, by) {
    const dx = bx - ax;
    const dy = by - ay;
    const l2 = dx * dx + dy * dy;
    const t = l2 ? Math.max(0, Math.min(1, ((px - ax) * dx + (py - ay) * dy) / l2)) : 0;

    return Math.hypot(px - (ax + t * dx), py - (ay + t * dy));
}

/** L'indice del segno più in alto sotto il dito, fra quelli dei tipi dati. */
function sotto(e, tipi = ['tratto', 'testo', 'quota']) {
    const p = inFoto(e);
    const raggio = 10 * fotoPerPixel();

    for (let i = elementi.value.length - 1; i >= 0; i--) {
        const el = elementi.value[i];

        if (tipi.includes(el.tipo) && colpito(el, p, raggio)) return i;
    }

    return null;
}

function colpito(el, p, raggio) {
    if (el.tipo === 'testo') {
        const r = riquadroDi(el, el.larghezza ? null : larghezza.value - el.x);

        return p.x >= r.x - raggio && p.x <= r.x + r.l + raggio
            && p.y >= r.y - raggio && p.y <= r.y + r.a + raggio;
    }

    const q = el.punti;
    const tolleranza = raggio + el.spessore / 2;

    if (q.length === 2) return Math.hypot(p.x - q[0], p.y - q[1]) <= tolleranza;

    for (let i = 0; i + 3 < q.length; i += 2) {
        if (distanzaSegmento(p.x, p.y, q[i], q[i + 1], q[i + 2], q[i + 3]) <= tolleranza) return true;
    }

    return false;
}

function cancellaSotto(e) {
    const i = sotto(e);

    if (i === null) return;

    ricorda();
    elementi.value.splice(i, 1);
    sporco.value = true;
}

// --- Testi e valori delle quote ---------------------------------------------

function apriScrittura(tipo, indice) {
    const el = elementi.value[indice];
    // Una copia: il riquadro si allarga e si sposta mentre si scrive, e
    // l'originale resta com'era finché non si conferma.
    const elemento = { ...el };

    // Un testo scritto prima dei riquadri andava a capo al bordo della foto:
    // il suo riquadro è quello.
    if (tipo === 'testo' && !elemento.larghezza) elemento.larghezza = n(larghezza.value - el.x);

    scrittura.value = { tipo, indice, elemento, testo: tipo === 'quota' ? el.valore : el.testo };
    mettiFuoco();
}

function mettiFuoco() {
    nextTick(() => campo.value?.focus());
}

function confermaScrittura() {
    const s = scrittura.value;

    if (!s) return;

    const testo = s.tipo === 'testo' ? s.testo.replace(/\s+$/, '').replace(/^\n+/, '') : s.testo.trim();

    if (s.tipo === 'testo') s.elemento = testoDentro({ ...s.elemento, testo });

    if (s.indice === null) {
        if (testo) aggiungi({ ...s.elemento, [s.tipo === 'quota' ? 'valore' : 'testo']: testo });
    } else if (!testo) {
        ricorda();
        elementi.value.splice(s.indice, 1);
        sporco.value = true;
    } else {
        ricorda();
        // Un oggetto nuovo e non una modifica sul posto: tracciati e
        // geometrie sono ricordati per oggetto.
        elementi.value.splice(s.indice, 1, { ...s.elemento, [s.tipo === 'quota' ? 'valore' : 'testo']: testo });
        sporco.value = true;
    }

    chiudiScrittura();
}

function eliminaScritto() {
    if (scrittura.value?.indice === null) return chiudiScrittura();

    const cosa = scrittura.value.tipo === 'quota' ? 'questa quota' : 'questo testo';
    if (!confirm(`Togliere ${cosa} dagli appunti?`)) return;

    ricorda();
    elementi.value.splice(scrittura.value.indice, 1);
    sporco.value = true;
    chiudiScrittura();
}

function chiudiScrittura() {
    scrittura.value = null;
    vivo.value = null;
}

function tastoScrittura(e) {
    if (e.key === 'Escape') {
        e.stopPropagation();
        chiudiScrittura();
    } else if (e.key === 'Enter' && (scrittura.value.tipo === 'quota' || e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        confermaScrittura();
    }
}

// --- Modifiche, annulla, salvataggio ---------------------------------------

/** Le versioni di prima, per «annulla». Bastano le ultime cinquanta. */
const storia = ref([]);

function ricorda() {
    storia.value.push(elementi.value.slice());

    if (storia.value.length > 50) storia.value.shift();
}

function aggiungi(el) {
    ricorda();
    elementi.value.push(el);
    sporco.value = true;
}

function annulla() {
    if (!storia.value.length) return;

    elementi.value = storia.value.pop();
    sporco.value = true;
}

function togliTutto() {
    if (!elementi.value.length || !confirm('Togliere tutti gli appunti da questa foto?')) return;

    ricorda();
    elementi.value = [];
    sporco.value = true;
}

async function salva() {
    if (!modificabili.value || salvando.value) return;

    salvando.value = true;
    errore.value = '';

    try {
        const { data } = await api.put(base.value, {
            appunti: elementi.value.length
                ? { larghezza: larghezza.value, altezza: altezza.value, elementi: elementi.value }
                : null,
        });
        sporco.value = false;
        annuncia(data.con_appunti ? 'Appunti salvati sulla foto.' : 'Appunti tolti dalla foto.');
        emit('salvati', data.con_appunti, data.appunti);
    } catch (e) {
        const errori = e.response?.data?.errors;
        errore.value = (errori && Object.values(errori)[0]?.[0]) || e.response?.data?.message || 'Non riesco a salvare gli appunti.';
    } finally {
        salvando.value = false;
    }
}

function chiudi() {
    if (sporco.value && elementi.value.length + storia.value.length > 0
        && !confirm(modificabili.value
            ? 'Gli appunti non sono salvati. Chiudere lo stesso?'
            : 'Questi appunti non si possono salvare: chiudendo si perdono. Chiudere lo stesso?')) return;

    emit('chiudi');
}

function tastiera(e) {
    if (scrittura.value) return;

    if (e.key === 'Escape') {
        e.stopPropagation();
        chiudi();
    } else if ((e.ctrlKey || e.metaKey) && e.key === 'z') {
        e.preventDefault();
        annulla();
    }
}

let spegni = 0;

function annuncia(testo) {
    messaggio.value = testo;
    clearTimeout(spegni);
    spegni = setTimeout(() => { messaggio.value = ''; }, 3500);
}

// --- Esportazione -------------------------------------------------------

const nomeBase = computed(() => (props.foto.nome || 'foto').replace(/\.[^.]+$/, ''));

/**
 * La foto con sopra gli appunti, su una tela, al più `lato` pixel sul lato lungo.
 *
 * Gli appunti non si ridisegnano a mano sulla tela: si fotografa lo stesso SVG
 * che sta a schermo, tolto il segno in corso. Così quello che si scarica è per
 * forza quello che si vedeva, testi con l'alone compresi.
 */
async function componiTela(lato) {
    const k = Math.min(1, lato / Math.max(larghezza.value, altezza.value));
    const tela = document.createElement('canvas');
    tela.width = Math.round(larghezza.value * k);
    tela.height = Math.round(altezza.value * k);

    const ctx = tela.getContext('2d');
    ctx.drawImage(immagine.value, 0, 0, tela.width, tela.height);

    const copia = svg.value.cloneNode(true);
    copia.querySelectorAll('[data-vivo]').forEach((x) => x.remove());
    copia.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
    copia.setAttribute('width', tela.width);
    copia.setAttribute('height', tela.height);
    copia.removeAttribute('class');
    copia.removeAttribute('style');

    const indirizzo = URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(copia)], { type: 'image/svg+xml' }));

    try {
        const sopra = new Image();
        await new Promise((ok, ko) => {
            sopra.onload = ok;
            sopra.onerror = ko;
            sopra.src = indirizzo;
        });
        ctx.drawImage(sopra, 0, 0, tela.width, tela.height);
    } finally {
        URL.revokeObjectURL(indirizzo);
    }

    return tela;
}

/** L'immagine a piena grandezza, fino a 6000 pixel: è la foto, non un'anteprima. */
async function esportaImmagine() {
    if (esportando.value || !larghezza.value) return;

    esportando.value = true;

    try {
        const tela = await componiTela(6000);
        const blob = await new Promise((ok) => tela.toBlob(ok, 'image/jpeg', 0.92));
        scarica(URL.createObjectURL(blob), `${nomeBase.value} - appunti.jpg`);
        annuncia('Immagine scaricata.');
    } catch {
        errore.value = 'Non riesco a comporre l\'immagine.';
    } finally {
        esportando.value = false;
    }
}

/**
 * Il PDF lo compone il server, che ha il cartiglio. La foto va rimpicciolita
 * prima di mandarla: su un A4 2400 pixel sono già più di quanto la stampa
 * sappia mostrare, e una foto da cinquanta megapixel non deve viaggiare.
 */
async function esportaPdf() {
    if (esportando.value || !larghezza.value) return;

    esportando.value = true;

    try {
        const tela = await componiTela(2400);
        const risposta = await api.post(
            `${base.value}/pdf`,
            { immagine: tela.toDataURL('image/jpeg', 0.88) },
            { responseType: 'blob' },
        );
        scarica(URL.createObjectURL(risposta.data), `${nomeBase.value} - appunti.pdf`);
        annuncia('PDF scaricato.');
    } catch {
        errore.value = 'Non riesco a comporre il PDF.';
    } finally {
        esportando.value = false;
    }
}

function scarica(indirizzo, nome) {
    const a = document.createElement('a');
    a.href = indirizzo;
    a.download = nome;
    a.click();
    setTimeout(() => URL.revokeObjectURL(indirizzo), 1000);
}

// Cambiando strumento si chiude quello che si stava scrivendo.
watch(strumento, () => { if (scrittura.value) confermaScrittura(); });

const conTesto = computed(() => ['testo', 'quota'].includes(strumento.value));
const conSpessore = computed(() => ['penna', 'quota'].includes(strumento.value));
const conColore = computed(() => ['penna', 'testo', 'quota'].includes(strumento.value));
</script>

<template>
    <div class="appunti-foto">
        <header class="barra">
            <div class="titolo">
                <strong>{{ foto.nome || 'Foto' }}</strong>
                <span v-if="titolo" class="tenue">{{ titolo }}</span>
            </div>

            <div class="gruppo strumenti" role="toolbar" aria-label="Strumenti">
                <button
                    v-for="s in STRUMENTI"
                    :key="s.chiave"
                    type="button"
                    :class="{ scelto: strumento === s.chiave }"
                    :title="s.nome"
                    :aria-pressed="strumento === s.chiave"
                    @click="strumento = s.chiave"
                >{{ s.icona }}</button>
            </div>

            <div v-if="conColore" class="gruppo">
                <button
                    v-for="c in COLORI"
                    :key="c.valore"
                    type="button"
                    class="colore"
                    :class="{ scelto: colore === c.valore }"
                    :style="{ background: c.valore }"
                    :title="c.nome"
                    :aria-label="c.nome"
                    @click="scegliColore(c.valore)"
                ></button>
            </div>

            <div v-if="conSpessore" class="gruppo">
                <button
                    v-for="s in SPESSORI"
                    :key="s"
                    type="button"
                    :class="{ scelto: spessore === s }"
                    :title="`Spessore ${s}`"
                    @click="spessore = s"
                ><span class="spessore" :style="{ height: `${s}px` }"></span></button>
            </div>

            <div v-if="conTesto" class="gruppo">
                <button
                    v-for="g in GRANDEZZE"
                    :key="g.valore"
                    type="button"
                    :class="{ scelto: grandezza === g.valore }"
                    :title="`Testo ${g.nome.toLowerCase()}`"
                    :style="{ fontSize: `${g.valore * 0.65}px` }"
                    @click="scegliGrandezza(g.valore)"
                >A</button>
            </div>

            <div class="gruppo">
                <button type="button" title="Annulla l'ultimo segno (Ctrl+Z)" :disabled="!storia.length" @click="annulla">↶</button>
                <button type="button" title="Togli tutti gli appunti" :disabled="!elementi.length" @click="togliTutto">🗑</button>
                <button type="button" title="Torna alla foto intera" :disabled="zoom === 1" @click="adatta">⤢</button>
            </div>

            <div class="gruppo destra">
                <button type="button" class="testo" :disabled="esportando || !larghezza" title="Scarica la foto con gli appunti in JPEG" @click="esportaImmagine">⬇ Immagine</button>
                <button type="button" class="testo" :disabled="esportando || !larghezza" title="Scarica un PDF con la foto, gli appunti e il cartiglio" @click="esportaPdf">⬇ PDF</button>
                <button v-if="modificabili" type="button" class="testo primario" :disabled="!sporco || salvando" @click="salva">
                    {{ salvando ? 'Salvo…' : (sporco ? 'Salva' : 'Salvato') }}
                </button>
                <button type="button" title="Chiudi (Esc)" @click="chiudi">✕</button>
            </div>
        </header>

        <p v-if="!caricando && !modificabili && !errore" class="avviso">
            Non puoi salvare gli appunti su questa foto: puoi scriverci per te ed esportarli, ma chiudendo se ne vanno.
        </p>
        <p v-if="errore" class="avviso errore">{{ errore }}</p>

        <div
            ref="palco"
            class="palco"
            :class="`con-${strumento}`"
            @pointerdown="giu"
            @pointermove="muovi"
            @pointerup="su"
            @pointercancel="su"
            @wheel="rotella"
            @contextmenu.prevent
        >
            <span v-if="!src || caricando" class="caricamento">Carico la foto…</span>

            <div v-show="larghezza" class="foglio" :style="stileFoglio">
                <img v-if="src" ref="immagine" :src="src" :alt="foto.nome" draggable="false" @load="fotoArrivata" />

                <!-- Gli appunti: solo attributi, niente classi, perché lo
                     stesso SVG viene fotografato per l'esportazione e lì
                     il foglio di stile della pagina non arriva. -->
                <svg
                    v-if="larghezza"
                    ref="svg"
                    class="sopra"
                    :viewBox="`0 0 ${larghezza} ${altezza}`"
                    preserveAspectRatio="none"
                >
                    <SegniFoto :elementi="elementiMostrati" :limite="larghezza" />

                    <!-- Il segno in corso e quello che si sta scrivendo:
                         l'esportazione li toglie. -->
                    <g v-if="vivo" data-vivo="1">
                        <path v-if="vivo.tipo === 'tratto'" :d="vivo.d" fill="none" :stroke="vivo.colore" :stroke-width="vivo.spessore"
                              stroke-linecap="round" stroke-linejoin="round" />
                        <g v-else-if="vivo.tipo === 'quota' && geometriaQuota(vivo)">
                            <path :d="geometriaQuota(vivo).linee" fill="none" stroke="#ffffff" stroke-opacity="0.85"
                                  :stroke-width="vivo.spessore * 2.4" stroke-linecap="round" />
                            <path :d="geometriaQuota(vivo).linee" fill="none" :stroke="vivo.colore" :stroke-width="vivo.spessore" stroke-linecap="round" />
                            <polygon v-for="(f, k) in geometriaQuota(vivo).frecce" :key="k" :points="f" :fill="vivo.colore" />
                            <text v-if="vivo.valore" :transform="geometriaQuota(vivo).trasforma" x="0" :y="geometriaQuota(vivo).testoY"
                                  text-anchor="middle" font-family="sans-serif" font-weight="700" :font-size="vivo.dimensione"
                                  :fill="vivo.colore" stroke="#ffffff" :stroke-width="vivo.dimensione * 0.18"
                                  paint-order="stroke">{{ vivo.valore }}</text>
                        </g>
                    </g>
                    <!-- Il testo che si sta scrivendo, nel suo riquadro: si
                         vede andare a capo mentre si batte, e il pallino a
                         destra lo allarga o lo stringe. -->
                    <g v-if="riquadroVivo" data-vivo="1">
                        <SegniFoto v-if="testoVivo.testo" :elementi="[testoVivo]" />
                        <rect :x="riquadroVivo.x" :y="riquadroVivo.y" :width="riquadroVivo.l" :height="riquadroVivo.a"
                              fill="none" stroke="#ffffff" :stroke-width="3 * fotoPerPixel()" />
                        <rect :x="riquadroVivo.x" :y="riquadroVivo.y" :width="riquadroVivo.l" :height="riquadroVivo.a"
                              fill="none" stroke="#2a6fb0" :stroke-width="1.5 * fotoPerPixel()"
                              :stroke-dasharray="`${6 * fotoPerPixel()} ${4 * fotoPerPixel()}`" />
                        <circle :cx="manigliaDi(riquadroVivo).x" :cy="manigliaDi(riquadroVivo).y" :r="8 * fotoPerPixel()"
                                fill="#ffffff" stroke="#2a6fb0" :stroke-width="2.5 * fotoPerPixel()" />
                    </g>
                </svg>
            </div>
        </div>

        <!-- Il testo o la misura si scrivono qui sotto e non sopra la foto:
             sul telefono la tastiera copre metà schermo, e un campo che
             galleggia sulla foto finirebbe sotto. -->
        <form v-if="scrittura" class="scrittura" @submit.prevent="confermaScrittura">
            <label>{{ scrittura.tipo === 'quota' ? 'Misura' : 'Testo' }}</label>
            <input
                v-if="scrittura.tipo === 'quota'"
                ref="campo"
                v-model="scrittura.testo"
                type="text"
                maxlength="40"
                placeholder="es. 2,40 m"
                @keydown="tastoScrittura"
            />
            <textarea
                v-else
                ref="campo"
                v-model="scrittura.testo"
                rows="2"
                maxlength="500"
                placeholder="Cosa scrivere sulla foto: Invio va a capo, Ctrl+Invio conferma"
                @keydown="tastoScrittura"
            ></textarea>
            <small v-if="scrittura.tipo === 'testo'" class="tenue suggerimento">
                Il testo va a capo dentro il riquadro: trascinalo per spostarlo, tira il pallino per allargarlo o stringerlo.
            </small>
            <button type="submit" class="primario">Fatto</button>
            <button type="button" @click="chiudiScrittura">Annulla</button>
            <button v-if="scrittura.indice !== null" type="button" title="Togli" @click="eliminaScritto">🗑</button>
        </form>

        <p v-if="messaggio" class="annuncio" role="status">{{ messaggio }}</p>
    </div>
</template>

<style scoped>
.appunti-foto {
    position: fixed; inset: 0; z-index: 1100; background: #12161b;
    display: flex; flex-direction: column; color: #e8ecf0;
}

.barra {
    display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px;
    padding: 8px 10px; background: #1c232b; border-bottom: 1px solid #2c3540;
}
.titolo { display: flex; flex-direction: column; min-width: 0; max-width: 260px; margin-right: 6px; }
.titolo strong, .titolo .tenue { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tenue { color: #9aa6b2; font-size: 12px; }
.gruppo { display: flex; gap: 3px; align-items: center; }
.gruppo.destra { margin-left: auto; }
.barra button {
    min-width: 36px; height: 36px; border-radius: 6px; border: 1px solid #364250;
    background: #252e38; color: #e8ecf0; font-size: 17px; cursor: pointer;
    display: inline-flex; align-items: center; justify-content: center; padding: 0 8px;
}
.barra button.testo { font-size: 13.5px; }
.barra button:disabled { opacity: .4; cursor: default; }
.barra button.scelto { background: #2a6fb0; border-color: #5c9bd6; }
.barra button.primario:not(:disabled) { background: #12b76a; border-color: #12b76a; color: #fff; }
.barra button.colore { min-width: 26px; width: 26px; height: 26px; border-radius: 50%; border: 2px solid #364250; padding: 0; }
.barra button.colore.scelto { border-color: #fff; box-shadow: 0 0 0 2px #2a6fb0; }
.spessore { display: block; width: 18px; background: currentColor; border-radius: 4px; }

.avviso { margin: 0; padding: 6px 12px; font-size: 12.5px; background: #2b2412; color: #f5d68a; }
.avviso.errore { background: #3a1714; color: #ffb4ab; }

.palco { position: relative; flex: 1; overflow: hidden; touch-action: none; user-select: none; }
.palco.con-mano { cursor: grab; }
.palco.con-penna, .palco.con-quota { cursor: crosshair; }
.palco.con-testo { cursor: text; }
.palco.con-gomma { cursor: cell; }
.foglio { position: absolute; transform-origin: 0 0; }
.foglio img { width: 100%; height: 100%; display: block; pointer-events: none; -webkit-user-drag: none; }
.sopra { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; pointer-events: none; }
.caricamento { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: #9aa6b2; }

.scrittura {
    display: flex; flex-wrap: wrap; gap: 8px; align-items: center;
    padding: 10px 12px; background: #1c232b; border-top: 1px solid #2c3540;
}
.scrittura label { font-weight: 600; font-size: 13px; }
.scrittura input, .scrittura textarea {
    flex: 1; min-width: 180px; font: inherit; font-size: 15px; padding: 7px 9px;
    border-radius: 6px; border: 1px solid #364250; background: #fff; color: #101828;
}
.scrittura textarea { resize: vertical; }
.scrittura .suggerimento { flex-basis: 100%; order: 10; }
.scrittura button {
    height: 36px; padding: 0 14px; border-radius: 6px; border: 1px solid #364250;
    background: #252e38; color: #e8ecf0; cursor: pointer;
}
.scrittura button.primario { background: #2a6fb0; border-color: #2a6fb0; }

.annuncio {
    position: absolute; left: 50%; bottom: 18px; transform: translateX(-50%); margin: 0;
    background: rgba(18, 22, 27, .92); border: 1px solid #364250; padding: 7px 14px; border-radius: 999px;
    font-size: 13px; pointer-events: none;
}

@media (max-width: 720px) {
    .titolo { max-width: 100%; flex-basis: 100%; }
    .gruppo.destra { margin-left: 0; }
}
</style>

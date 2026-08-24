<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { DxfViewer } from 'dxf-viewer';
import * as three from 'three';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import fontUrl from '../../fonts/LiberationSans-Regular.ttf?url';

/**
 * Un disegno da guardare: si sposta, si ingrandisce, e i livelli si accendono.
 *
 * Il DXF non si scarica da un indirizzo statico ma dall'API con il token, come
 * le foto: arriva come blob e diventa un object URL che il visualizzatore
 * legge. È il prezzo di tenere i disegni dietro ai permessi del cantiere.
 *
 * Lo stato dei livelli non sta nel file — il DXF che arriva qui è stato scritto
 * apposta con tutti i livelli accesi, altrimenti quelli congelati non sarebbero
 * nemmeno caricati e non ci sarebbe modo di scongelarli. Lo stato vero arriva
 * dal record del disegno, in `disegno.layers`, e viene applicato qui.
 */
const props = defineProps({
    disegno: { type: Object, required: true },
});

const emit = defineEmits([
    'salva-gruppo', 'aggiorna-gruppo', 'elimina-gruppo',
    'salva-inquadratura', 'elimina-inquadratura',
]);

const auth = useAuthStore();

const contenitore = ref(null);
const tela = ref(null);
const pannello = ref(true);
const aSchermoIntero = ref(false);
/** { tipo: 'gruppo' | 'inquadratura', nome, id } mentre si dà un nome a qualcosa. */
const battesimo = ref(null);
const caricamento = ref(false);
const avanzamento = ref('');
const errore = ref('');
const livelli = ref([]);

/** Il visualizzatore e l'object URL non sono reattivi: nessuno li mostra. */
let vista = null;
let urlDisegno = null;

const spenti = computed(() => livelli.value.filter((l) => !l.acceso).length);

// --- Metro -------------------------------------------------------------

/**
 * Lo strumento in mano: null, 'metro' oppure 'spegni'.
 *
 * Uno solo alla volta, e per questo è un valore e non due interruttori: con due
 * booleani il primo clic in modalità metro potrebbe anche spegnere un livello,
 * che è esattamente il genere di sorpresa che fa chiudere un programma.
 */
const strumento = ref(null);
const misurando = computed(() => strumento.value === 'metro');
/** { a, b } in coordinate del disegno; `b` nullo finché il secondo punto non è posato. */
const misura = ref(null);
/** Il vertice a cui il puntatore si aggancerebbe, se ce n'è uno abbastanza vicino. */
const aggancio = ref(null);
/** Dove sta il puntatore, per il tratto che segue il dito prima del secondo clic. */
const cursore = ref(null);
/** Cambia a ogni spostamento della vista: è quello che fa ricalcolare le proiezioni. */
const inquadratura = ref(0);

/** L'indice dei vertici agganciabili: costruito alla bisogna, non a ogni clic. */
let punti = null;
let celle = null;
let latoCella = 0;
let indiceDaRifare = true;
/** Da dove è cominciato il gesto: serve a distinguere un clic da un trascinamento. */
let inizioGesto = null;

/**
 * Il colore di sfondo è bianco, come un foglio.
 *
 * Nei CAD lo sfondo è nero perché ci si lavora per ore e i colori dei livelli
 * sono pensati per risaltare lì; ma qui il disegno si guarda accanto a
 * documenti e tabelle su fondo chiaro, e soprattutto si stampa con lo schermo
 * davanti. `colorCorrection` scurisce i colori troppo chiari per farli
 * sopravvivere al cambio di sfondo — senza, il giallo su bianco sparisce.
 */
const opzioni = {
    clearColor: new three.Color('#ffffff'),
    autoResize: true,
    colorCorrection: true,
    sceneOptions: { wireframeMesh: true },
};

function creaLavoratore() {
    return new Worker(new URL('../lib/dxfWorker.js', import.meta.url), { type: 'module' });
}

onMounted(async () => {
    vista = new DxfViewer(tela.value, opzioni);

    // Senza WebGL non c'è niente da fare, e conviene dirlo con parole proprie:
    // succede su qualche tablet vecchio da cantiere e nei browser con
    // l'accelerazione disattivata, e l'errore generico manderebbe a cercare un
    // problema nel disegno, che invece va benissimo.
    if (!vista.HasRenderer()) {
        errore.value = 'Questo browser non riesce a disegnare in 3D (WebGL). '
            + 'Prova con un altro browser, oppure scarica il file originale.';

        return;
    }

    // Il metro ascolta la tela: i punti si posano al rilascio del dito, il
    // tratto segue il puntatore, e ogni spostamento della vista rimanda a
    // schermo il segmento nel posto giusto del disegno.
    vista.Subscribe('pointerdown', iniziaGesto);
    vista.Subscribe('pointerup', chiudiGesto);
    vista.Subscribe('viewChanged', segnaInquadratura);
    vista.GetCanvas().addEventListener('pointermove', seguiPuntatore);
    window.addEventListener('keydown', tastiera);
    document.addEventListener('fullscreenchange', segnaSchermoIntero);

    await carica();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', tastiera);
    document.removeEventListener('fullscreenchange', segnaSchermoIntero);

    if (vista) {
        vista.GetCanvas()?.removeEventListener('pointermove', seguiPuntatore);
        vista.Destroy();
        vista = null;
    }

    liberaUrl();
});

function segnaInquadratura() {
    inquadratura.value++;
}

watch(() => props.disegno.id, carica);

function liberaUrl() {
    if (urlDisegno) {
        URL.revokeObjectURL(urlDisegno);
        urlDisegno = null;
    }
}

async function carica() {
    if (!vista) return;

    caricamento.value = true;
    errore.value = '';
    livelli.value = [];
    azzeraMisura();
    indiceDaRifare = true;

    try {
        const risposta = await api.get(`/disegni/${props.disegno.id}/dxf`, { responseType: 'blob' });

        liberaUrl();
        urlDisegno = URL.createObjectURL(risposta.data);

        await vista.Load({
            url: urlDisegno,
            // Senza un font il testo delle tavole non verrebbe disegnato
            // affatto: quote e cartigli sparirebbero e resterebbero le linee.
            fonts: [fontUrl],
            progressCbk: mostraAvanzamento,
            workerFactory: creaLavoratore,
        });

        componiLivelli();
    } catch (e) {
        errore.value = e.response?.status === 403
            ? 'Non hai accesso a questo disegno.'
            : 'Non riesco a mostrare questo disegno.';
    } finally {
        caricamento.value = false;
        avanzamento.value = '';
    }
}

function mostraAvanzamento(fase) {
    avanzamento.value = {
        font: 'Carico i caratteri…',
        fetch: 'Scarico il disegno…',
        parse: 'Leggo il disegno…',
        prepare: 'Preparo il disegno…',
    }[fase] ?? '';
}

/**
 * L'elenco dei livelli: quelli che il disegno ha davvero, con lo stato che
 * avevano nel file.
 *
 * Solo i livelli con qualcosa dentro. Un DXF ne porta spesso una ventina
 * ereditati dal modello di studio e mai usati, e una fila di interruttori che
 * non accendono niente fa solo dubitare che funzionino.
 */
function componiLivelli() {
    const nelFile = new Map((props.disegno.layers ?? []).map((l) => [l.nome, l]));

    livelli.value = vista.GetLayers(true)
        .map((l) => {
            const stato = nelFile.get(l.name);

            return {
                nome: l.name,
                etichetta: l.displayName || l.name,
                colore: coloreCss(l.color),
                // Nel file spento e congelato sono due stati distinti, ma
                // davanti agli occhi fanno la stessa identica cosa: qui
                // diventano un interruttore solo, e il livello parte spento se
                // il progettista l'aveva lasciato in uno dei due modi.
                acceso: stato ? stato.acceso && !stato.congelato : true,
                bloccato: stato ? stato.bloccato : false,
            };
        })
        .sort((a, b) => a.etichetta.localeCompare(b.etichetta, 'it', { numeric: true }));

    // Solo quelli da nascondere: gli altri sono già accesi e nella scena, e
    // applicarli uno per uno vorrebbe dire un ridisegno per livello — su una
    // tavola con cinquanta livelli, cinquanta ridisegni per non cambiare nulla.
    livelli.value.filter((l) => !l.acceso).forEach(applica);
    vista.Render();
}

function coloreCss(numero) {
    return `#${(numero ?? 0).toString(16).padStart(6, '0')}`;
}

/**
 * Spegnere un livello lo toglie dalla scena, non lo rende soltanto invisibile.
 *
 * È quello che fa un CAD quando congela un livello: smette di rigenerarlo. Su
 * una tavola pesante si sente, e riaccenderlo non costa comunque niente perché
 * la geometria resta in memoria — cambia solo se è appesa alla scena.
 *
 * Il file non si tocca: è un modo di guardare, non una modifica.
 */
function applica(livello) {
    if (!vista) return;

    // Cambia l'insieme dei vertici agganciabili: il metro non deve agganciarsi
    // a uno spigolo appena spento, né ignorarne uno appena riacceso.
    indiceDaRifare = true;

    fuoriDallaScena(livello);
    // ShowLayer resta come rete: se una versione futura della libreria cambiasse
    // la struttura interna, il livello si nasconderebbe comunque.
    vista.ShowLayer(livello.nome, livello.acceso);
}

function fuoriDallaScena(livello) {
    // Qui si tocca la pancia della libreria (`layers`), che non espone un modo
    // pubblico per togliere un livello dalla scena.
    const interno = vista.layers?.get(livello.nome);
    const scena = vista.GetScene();

    if (!interno?.objects || !scena) return;

    for (const oggetto of interno.objects) {
        if (!livello.acceso) {
            scena.remove(oggetto);
        } else if (!oggetto.parent) {
            scena.add(oggetto);
        }
    }
}

function commuta(livello) {
    livello.acceso = !livello.acceso;
    applica(livello);
    vista.Render();
}

/** Tutti accesi: il modo più rapido per ritrovare qualcosa che si è perso. */
function accendiTutti() {
    for (const livello of livelli.value) {
        livello.acceso = true;
        applica(livello);
    }

    vista.Render();
}

/** Il disegno come l'ha lasciato chi l'ha fatto. */
function comeNelFile() {
    componiLivelli();
}

/** Isola un livello: quello acceso, gli altri spenti. */
function isola(scelto) {
    mostraSolo([scelto.nome]);
}

/**
 * Lascia accesi i livelli indicati e spegne tutto il resto.
 *
 * È il gesto che stanno sotto sia «solo» sia i gruppi: la differenza è
 * unicamente quanti nomi arrivano.
 */
function mostraSolo(nomi) {
    const elenco = new Set(nomi);

    for (const livello of livelli.value) {
        livello.acceso = elenco.has(livello.nome);
        applica(livello);
    }

    vista.Render();
}

// --- Spegnere toccando --------------------------------------------------

/** L'ultimo livello spento col tocco, per poterlo riaccendere subito. */
const spentoDiRecente = ref(null);

/**
 * Che livello c'è sotto il dito.
 *
 * Non basta cercare il vertice più vicino: un muro lungo dieci metri ha i suoi
 * vertici agli estremi, e chi lo tocca a metà lo tocca lontano da entrambi. Si
 * misura quindi la distanza dai **segmenti**, e per le campiture — che sono
 * triangoli — si guarda se il punto ci sta dentro.
 *
 * Si scorre tutta la geometria a ogni tocco, senza indice. Sono pochi
 * millisecondi su una tavola grande, succede una volta per clic, e un indice in
 * più andrebbe tenuto allineato a ogni accensione di livello.
 */
function livelloSotto(punto, raggio) {
    let migliore = null;
    let minima = raggio * raggio;

    for (const [nome, strato] of vista.layers) {
        for (const oggetto of strato.objects) {
            if (!oggetto.visible || !oggetto.parent) continue;

            const attributi = oggetto.geometry?.attributes;
            const posizione = attributi?.position;

            if (!posizione || posizione.itemSize !== 2) continue;
            // I blocchi ripetuti hanno coordinate locali: quello che si vede a
            // schermo non sta dove dice il buffer.
            if (attributi.instanceTransform || attributi.instanceTransform0) continue;

            const p = posizione.array;
            const indici = oggetto.geometry.index?.array ?? null;

            if (oggetto.isMesh) {
                const quanti = indici ? indici.length : posizione.count;

                for (let i = 0; i + 2 < quanti; i += 3) {
                    const [a, b, c] = indici
                        ? [indici[i] * 2, indici[i + 1] * 2, indici[i + 2] * 2]
                        : [i * 2, (i + 1) * 2, (i + 2) * 2];

                    if (dentroTriangolo(punto, p[a], p[a + 1], p[b], p[b + 1], p[c], p[c + 1])) {
                        return nome;
                    }
                }

                continue;
            }

            const quanti = indici ? indici.length : posizione.count;

            for (let i = 0; i + 1 < quanti; i += 2) {
                const [a, b] = indici ? [indici[i] * 2, indici[i + 1] * 2] : [i * 2, (i + 1) * 2];
                const d = distanzaDaSegmento(punto, p[a], p[a + 1], p[b], p[b + 1]);

                if (d <= minima) {
                    minima = d;
                    migliore = nome;
                }
            }
        }
    }

    return migliore;
}

/** Distanza al quadrato da un segmento: la radice non serve per confrontare. */
function distanzaDaSegmento(p, x1, y1, x2, y2) {
    const dx = x2 - x1;
    const dy = y2 - y1;
    const lunghezza = dx * dx + dy * dy;

    let t = lunghezza > 0 ? ((p.x - x1) * dx + (p.y - y1) * dy) / lunghezza : 0;
    t = Math.max(0, Math.min(1, t));

    const sx = p.x - (x1 + t * dx);
    const sy = p.y - (y1 + t * dy);

    return sx * sx + sy * sy;
}

function dentroTriangolo(p, x1, y1, x2, y2, x3, y3) {
    const segno = (ax, ay, bx, by, cx, cy) => (ax - cx) * (by - cy) - (bx - cx) * (ay - cy);

    const a = segno(p.x, p.y, x1, y1, x2, y2);
    const b = segno(p.x, p.y, x2, y2, x3, y3);
    const c = segno(p.x, p.y, x3, y3, x1, y1);

    return !((a < 0 || b < 0 || c < 0) && (a > 0 || b > 0 || c > 0));
}

function spegniQuelloToccato(punto) {
    // Dodici pixel, come l'aggancio del metro: un dito su un tablet non è
    // preciso, e chiedere di centrare una linea spessa un pixel vorrebbe dire
    // farla sbagliare quasi sempre.
    const nome = livelloSotto(punto, unitaPerPixel() * 12);

    if (!nome) {
        spentoDiRecente.value = { nome: null };

        return;
    }

    const livello = livelli.value.find((l) => l.nome === nome);

    if (!livello) return;

    livello.acceso = false;
    applica(livello);
    vista.Render();

    // Toccare la cosa sbagliata è facile: senza un modo immediato di tornare
    // indietro tocca ritrovare la riga giusta in un elenco di cinquanta.
    spentoDiRecente.value = { nome };
}

function riaccendiUltimo() {
    const livello = livelli.value.find((l) => l.nome === spentoDiRecente.value?.nome);

    if (livello) {
        livello.acceso = true;
        applica(livello);
        vista.Render();
    }

    spentoDiRecente.value = null;
}

// --- Gruppi di livelli --------------------------------------------------

const gruppi = computed(() => props.disegno.gruppi ?? []);
const inquadrature = computed(() => props.disegno.inquadrature ?? []);

/** I livelli accesi in questo momento, in ordine: è quello che si salva. */
const accesi = computed(() => livelli.value.filter((l) => l.acceso).map((l) => l.nome));

/**
 * Il gruppo che si sta guardando, se quello che è acceso combacia con uno.
 *
 * Serve a evidenziarlo: senza, dopo due clic non si sa più se si sta guardando
 * «l'idraulica» o qualcosa che le somiglia. Il confronto ignora i livelli del
 * gruppo che questa tavola non ha — la sezione ha meno roba della pianta, e un
 * gruppo ereditato resta valido lo stesso.
 */
const gruppoAttivo = computed(() => {
    const presenti = new Set(livelli.value.map((l) => l.nome));
    const acceso = new Set(accesi.value);

    return gruppi.value.find((g) => {
        const attesi = g.livelli.filter((n) => presenti.has(n));

        return attesi.length === acceso.size && attesi.every((n) => acceso.has(n));
    })?.id ?? null;
});

function applicaGruppo(gruppo) {
    mostraSolo(gruppo.livelli);
}

function chiediNome(tipo, gruppo = null) {
    battesimo.value = {
        tipo,
        id: gruppo?.id ?? null,
        nome: gruppo?.nome ?? '',
    };
}

function confermaNome() {
    const nome = battesimo.value.nome.trim();

    if (!nome) return;

    if (battesimo.value.tipo === 'gruppo') {
        // Un gruppo esistente si risalva con i livelli accesi adesso: è il modo
        // in cui si corregge, visto che è così che è nato.
        if (battesimo.value.id) emit('aggiorna-gruppo', { id: battesimo.value.id, nome, livelli: accesi.value });
        else emit('salva-gruppo', { nome, livelli: accesi.value });
    } else {
        emit('salva-inquadratura', { nome, ...inquadraturaCorrente() });
    }

    battesimo.value = null;
}

// --- Inquadrature --------------------------------------------------------

/**
 * Il rettangolo che si sta guardando, in coordinate del disegno.
 *
 * L'origine si riaggiunge perché il visualizzatore lavora traslato — sposta
 * tutto vicino allo zero per non perdere precisione sui numeri grandi di un
 * CAD — e quella traslazione dipende dal file. Salvarla renderebbe
 * l'inquadratura inservibile su ogni altra tavola.
 */
function inquadraturaCorrente() {
    const camera = vista.GetCamera();
    const origine = vista.GetOrigin();
    const larghezza = (camera.right - camera.left) / camera.zoom;
    const altezza = (camera.top - camera.bottom) / camera.zoom;

    return {
        min_x: camera.position.x - larghezza / 2 + origine.x,
        max_x: camera.position.x + larghezza / 2 + origine.x,
        min_y: camera.position.y - altezza / 2 + origine.y,
        max_y: camera.position.y + altezza / 2 + origine.y,
    };
}

function applicaInquadratura(inquadratura) {
    const origine = vista?.GetOrigin();

    if (!origine) return;

    // Nessun margine: il rettangolo salvato è già quello che si vuole vedere.
    vista.FitView(
        inquadratura.min_x - origine.x, inquadratura.max_x - origine.x,
        inquadratura.min_y - origine.y, inquadratura.max_y - origine.y,
        0,
    );
    vista.Render();
}

// --- Schermo intero ------------------------------------------------------

/**
 * Una tavola sta stretta in mezza pagina, e in cantiere si guarda da un
 * telefono. A schermo intero ci va tutto il visualizzatore — barra e livelli
 * compresi — perché spegnere un livello mentre si guarda un particolare è
 * proprio quello che si fa.
 */
async function commutaSchermoIntero() {
    try {
        if (document.fullscreenElement) await document.exitFullscreen();
        else await contenitore.value?.requestFullscreen();
    } catch (e) {
        // Su iPhone il browser non lo concede: il pulsante resta, non succede
        // niente, e non è il caso di spaventare nessuno con un errore.
    }
}

function segnaSchermoIntero() {
    aSchermoIntero.value = Boolean(document.fullscreenElement);
}

// --- Metro: conversioni, aggancio, misura ------------------------------

/**
 * Da pixel della tela a coordinate del disegno, e ritorno.
 *
 * Passano dalla camera invece che da un conto fatto a mano perché la rotellina
 * cambia `zoom` senza toccare i bordi della camera: un conto basato solo su
 * quelli sbaglierebbe tutto appena si ingrandisce.
 */
function versoDisegno(px, py) {
    const t = vista.GetCanvas();
    const v = new three.Vector3(
        (px / t.clientWidth) * 2 - 1,
        -(py / t.clientHeight) * 2 + 1,
        1,
    ).unproject(vista.GetCamera());

    return { x: v.x, y: v.y };
}

function versoSchermo(punto) {
    const t = vista.GetCanvas();
    const v = new three.Vector3(punto.x, punto.y, 0).project(vista.GetCamera());

    return {
        x: ((v.x + 1) / 2) * t.clientWidth,
        y: ((1 - v.y) / 2) * t.clientHeight,
    };
}

/**
 * L'indice dei vertici a cui il metro si aggancia.
 *
 * Le coordinate si prendono dalla geometria già caricata nella scena, non dal
 * DXF: quello, dopo la lettura, il visualizzatore lo butta via — e tenerlo
 * vorrebbe dire il doppio della memoria per un disegno grande.
 *
 * Restano fuori i blocchi ripetuti (porte, sanitari, arredi): la loro geometria
 * è in coordinate locali e va composta con la trasformazione di ogni copia. Su
 * una pianta l'ossatura — muri, spigoli, polilinee — è quasi sempre geometria
 * piena, e quella si aggancia.
 *
 * Una griglia e non un semplice elenco perché l'aggancio si calcola anche
 * mentre il dito si muove: su una tavola da duecentomila vertici scorrerli
 * tutti a ogni movimento farebbe scattare il puntatore.
 */
function costruisciIndice() {
    const coordinate = [];

    for (const strato of vista.layers.values()) {
        for (const oggetto of strato.objects) {
            // Spento o congelato: agganciarsi a uno spigolo che non si vede
            // sarebbe un misura presa alla cieca.
            if (!oggetto.visible || !oggetto.parent) continue;

            const attributi = oggetto.geometry?.attributes;
            const posizione = attributi?.position;

            if (!posizione || posizione.itemSize !== 2) continue;
            if (attributi.instanceTransform || attributi.instanceTransform0) continue;

            const a = posizione.array;
            for (let i = 0; i + 1 < a.length; i += 2) coordinate.push(a[i], a[i + 1]);
        }
    }

    punti = Float64Array.from(coordinate);
    celle = new Map();

    const limiti = vista.GetBounds();
    const diagonale = limiti
        ? Math.hypot(limiti.maxX - limiti.minX, limiti.maxY - limiti.minY)
        : 1;

    latoCella = Math.max(diagonale / 256, Number.MIN_VALUE);

    for (let i = 0; i < punti.length; i += 2) {
        const chiave = `${Math.floor(punti[i] / latoCella)},${Math.floor(punti[i + 1] / latoCella)}`;
        const dentro = celle.get(chiave);

        if (dentro) dentro.push(i);
        else celle.set(chiave, [i]);
    }

    indiceDaRifare = false;
}

/** Il vertice più vicino entro il raggio, oppure null: si misura anche a mano libera. */
function agganciaVicino(punto, raggio) {
    if (indiceDaRifare) costruisciIndice();
    if (!celle || celle.size === 0) return null;

    const passo = Math.max(1, Math.ceil(raggio / latoCella));
    const cx = Math.floor(punto.x / latoCella);
    const cy = Math.floor(punto.y / latoCella);

    let migliore = null;
    let minima = raggio * raggio;

    for (let dx = -passo; dx <= passo; dx++) {
        for (let dy = -passo; dy <= passo; dy++) {
            const dentro = celle.get(`${cx + dx},${cy + dy}`);
            if (!dentro) continue;

            for (const i of dentro) {
                const sx = punti[i] - punto.x;
                const sy = punti[i + 1] - punto.y;
                const d = sx * sx + sy * sy;

                if (d <= minima) {
                    minima = d;
                    migliore = { x: punti[i], y: punti[i + 1] };
                }
            }
        }
    }

    return migliore;
}

/** Quanto vale, in unità del disegno, un pixel dello schermo alla vista corrente. */
function unitaPerPixel() {
    const camera = vista.GetCamera();

    return (camera.right - camera.left) / camera.zoom / vista.GetCanvas().clientWidth;
}

function prendi(quale) {
    strumento.value = strumento.value === quale ? null : quale;

    // Il metro si prende e si posa: posandolo si porta via anche la misura,
    // altrimenti resterebbe disegnata sopra la tavola senza più un modo di
    // toglierla che non sia riaprire il disegno.
    if (strumento.value !== 'metro') azzeraMisura();

    indiceDaRifare = true;
    spentoDiRecente.value = null;
}

function azzeraMisura() {
    misura.value = null;
    aggancio.value = null;
    cursore.value = null;
}

function seguiPuntatore(e) {
    if (!misurando.value || !vista) return;

    const t = vista.GetCanvas();
    const rettangolo = t.getBoundingClientRect();
    const punto = versoDisegno(e.clientX - rettangolo.left, e.clientY - rettangolo.top);

    cursore.value = punto;
    aggancio.value = agganciaVicino(punto, unitaPerPixel() * 12);
}

function iniziaGesto(e) {
    if (!strumento.value) return;
    inizioGesto = { x: e.detail.domEvent.clientX, y: e.detail.domEvent.clientY };
}

/**
 * Il punto si posa al rilascio e solo se il dito non si è spostato: con il
 * tasto sinistro si trascina anche il disegno, e posare un vertice a ogni
 * spostamento renderebbe impossibile inquadrare mentre si misura.
 */
function chiudiGesto(e) {
    if (!strumento.value || !inizioGesto) return;

    const spostamento = Math.hypot(
        e.detail.domEvent.clientX - inizioGesto.x,
        e.detail.domEvent.clientY - inizioGesto.y,
    );

    inizioGesto = null;

    if (spostamento > 4) return;

    if (strumento.value === 'spegni') {
        spegniQuelloToccato(e.detail.position);

        return;
    }

    const punto = aggancio.value ?? e.detail.position;

    if (!misura.value || misura.value.b) misura.value = { a: punto, b: null };
    else misura.value = { a: misura.value.a, b: punto };
}

function tastiera(e) {
    if (e.key === 'Escape' && strumento.value) prendi(strumento.value);
}

/** Il segmento da disegnare sopra la tavola, in pixel. */
const segmento = computed(() => {
    inquadratura.value;

    if (!misura.value || !vista?.HasRenderer()) return null;

    const fine = misura.value.b ?? aggancio.value ?? cursore.value;

    if (!fine) return null;

    const a = versoSchermo(misura.value.a);
    const b = versoSchermo(fine);

    return { a, b, meta: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 } };
});

const segnoAggancio = computed(() => {
    inquadratura.value;

    return misurando.value && aggancio.value && vista?.HasRenderer()
        ? versoSchermo(aggancio.value)
        : null;
});

const distanza = computed(() => {
    if (!misura.value) return null;

    const fine = misura.value.b ?? aggancio.value ?? cursore.value;

    if (!fine) return null;

    return Math.hypot(fine.x - misura.value.a.x, fine.y - misura.value.a.y);
});

/**
 * La misura scritta come la direbbe una persona.
 *
 * Un disegno in millimetri misura 4500, ma in cantiere quella distanza è
 * «4,50 m»: sotto il metro restano i millimetri, sopra si passa ai metri.
 * Senza `$INSUNITS` nel file non si può fare nessuna di queste scelte, e dirlo
 * è più onesto che scegliere un'unità a caso.
 */
const misuraScritta = computed(() => {
    const valore = distanza.value;

    if (valore === null) return '';

    const unita = props.disegno.unita;

    if (!unita) return `${numero(valore, 2)} unità di disegno`;
    if (unita === 'mm' && valore >= 1000) return `${numero(valore / 1000, 2)} m`;
    if (unita === 'cm' && valore >= 100) return `${numero(valore / 100, 2)} m`;

    return `${numero(valore, unita === 'mm' ? 0 : 2)} ${unita}`;
});

function numero(valore, decimali) {
    return new Intl.NumberFormat('it-IT', {
        minimumFractionDigits: decimali,
        maximumFractionDigits: decimali,
    }).format(valore);
}

// --- Inquadratura ------------------------------------------------------

function zoomEstensioni() {
    const limiti = vista?.GetBounds();
    const origine = vista?.GetOrigin();

    if (!limiti || !origine) return;

    vista.FitView(
        limiti.minX - origine.x, limiti.maxX - origine.x,
        limiti.minY - origine.y, limiti.maxY - origine.y,
    );
    vista.Render();
}

/**
 * I pulsanti dell'ingrandimento esistono per il telefono e per il portatile
 * senza rotellina: con il mouse si usa la rotella, con due dita si pizzica.
 */
function zoom(fattore) {
    const camera = vista?.GetCamera();

    if (!camera) return;

    vista.SetView(
        { x: camera.position.x, y: camera.position.y },
        (camera.right - camera.left) * fattore,
    );
    vista.Render();
}
</script>

<template>
    <div class="visualizzatore" ref="contenitore" :class="{ intero: aSchermoIntero }">
        <div class="barra">
            <button class="btn btn-light btn-sm" @click="zoomEstensioni" title="Inquadra tutto il disegno">⤢ Tutto</button>
            <button class="btn btn-light btn-sm" @click="zoom(1 / 1.4)" title="Ingrandisci">+</button>
            <button class="btn btn-light btn-sm" @click="zoom(1.4)" title="Rimpicciolisci">−</button>

            <button
                class="btn btn-sm"
                :class="strumento === 'metro' ? 'btn-attivo' : 'btn-light'"
                title="Misura una distanza fra due punti"
                @click="prendi('metro')"
            >📏 Misura</button>

            <button
                class="btn btn-sm"
                :class="strumento === 'spegni' ? 'btn-attivo' : 'btn-light'"
                title="Tocca un elemento del disegno per spegnere il livello a cui appartiene"
                @click="prendi('spegni')"
            >🎯 Spegni</button>

            <span v-if="misurando && distanza !== null" class="lettura">
                {{ misuraScritta }}
                <button class="azzera" title="Ricomincia" @click="azzeraMisura">×</button>
            </span>

            <span v-else-if="misurando" class="muted separatore">
                Tocca due punti. Vicino a uno spigolo il metro ci si aggancia da sé.
            </span>

            <span v-else-if="strumento === 'spegni' && spentoDiRecente" class="lettura">
                <template v-if="spentoDiRecente.nome">
                    Spento «{{ spentoDiRecente.nome }}»
                    <button class="azzera" title="Riaccendilo" @click="riaccendiUltimo">↩ annulla</button>
                </template>
                <template v-else>Qui non c'è niente da spegnere.</template>
            </span>

            <span v-else-if="strumento === 'spegni'" class="muted separatore">
                Tocca un elemento: si spegne il livello a cui appartiene.
            </span>

            <span v-else class="muted separatore">Trascina per spostarti, rotella o due dita per ingrandire.</span>

            <button class="btn btn-light btn-sm" @click="commutaSchermoIntero"
                    :title="aSchermoIntero ? 'Esci da schermo intero' : 'Schermo intero'">
                {{ aSchermoIntero ? '✕ Riduci' : '⛶ Schermo intero' }}
            </button>

            <button class="btn btn-light btn-sm" @click="pannello = !pannello">
                {{ pannello ? 'Nascondi livelli' : 'Livelli' }}
                <span v-if="spenti" class="pill">{{ spenti }} spenti</span>
            </button>
        </div>

        <div class="area" :class="{ 'in-misura': strumento !== null }">
            <div class="tela" ref="tela"></div>

            <!-- Il metro si disegna sopra la tela, non dentro la scena: in WebGL
                 una linea è spessa un pixel e basta, mentre qui il tratto ha lo
                 spessore che serve e il numero resta leggibile a ogni
                 ingrandimento. -->
            <svg v-if="segmento || segnoAggancio" class="metro">
                <template v-if="segmento">
                    <line :x1="segmento.a.x" :y1="segmento.a.y" :x2="segmento.b.x" :y2="segmento.b.y"
                          class="tratto-sotto" />
                    <line :x1="segmento.a.x" :y1="segmento.a.y" :x2="segmento.b.x" :y2="segmento.b.y"
                          class="tratto" />
                    <circle :cx="segmento.a.x" :cy="segmento.a.y" r="4" class="estremo" />
                    <circle :cx="segmento.b.x" :cy="segmento.b.y" r="4" class="estremo" />
                </template>

                <rect v-if="segnoAggancio" :x="segnoAggancio.x - 5" :y="segnoAggancio.y - 5"
                      width="10" height="10" class="aggancio" />
            </svg>

            <div v-if="segmento && distanza !== null" class="etichetta-misura"
                 :style="{ left: `${segmento.meta.x}px`, top: `${segmento.meta.y}px` }">
                {{ misuraScritta }}
            </div>

            <div v-if="caricamento || errore" class="velo">
                <span v-if="errore" class="errore">{{ errore }}</span>
                <span v-else class="muted">{{ avanzamento || 'Apro il disegno…' }}</span>
            </div>

            <aside v-show="pannello" class="livelli">
                <div class="livelli-testa">
                    <strong>Livelli</strong>
                    <span class="muted">{{ livelli.length }}</span>
                </div>

                <div class="livelli-azioni">
                    <button class="btn btn-light btn-sm" @click="accendiTutti">Accendi tutti</button>
                    <button class="btn btn-light btn-sm" @click="comeNelFile">Come nel file</button>
                </div>

                <!-- Gruppi: la scorciatoia per guardare la tavola da un
                     mestiere alla volta. Applicarli non tocca niente, quindi
                     funzionano anche per chi ha la sola lettura; salvarli e
                     cancellarli no. -->
                <div class="scorciatoie">
                    <div class="titoletto">
                        Gruppi
                        <button v-if="auth.canWrite && livelli.length" class="aggiungi"
                                title="Salva i livelli accesi adesso come gruppo"
                                @click="chiediNome('gruppo')">+ salva</button>
                    </div>

                    <p v-if="!gruppi.length" class="muted vuoto">
                        Accendi i livelli che ti servono e salvali con un nome.
                    </p>

                    <div class="pastiglie">
                        <span v-for="g in gruppi" :key="g.id" class="scorciatoia"
                              :class="{ attiva: gruppoAttivo === g.id }">
                            <button class="applica" :title="g.livelli.join(', ')" @click="applicaGruppo(g)">{{ g.nome }}</button>
                            <button v-if="auth.canWrite" class="rifai" title="Risalva con i livelli accesi adesso"
                                    @click="chiediNome('gruppo', g)">⟳</button>
                            <button v-if="auth.canWrite" class="togli" title="Elimina il gruppo"
                                    @click="emit('elimina-gruppo', g.id)">×</button>
                        </span>
                    </div>
                </div>

                <!-- Inquadrature: i pezzi di disegno a cui si torna. -->
                <div class="scorciatoie">
                    <div class="titoletto">
                        Inquadrature
                        <button v-if="auth.canWrite" class="aggiungi"
                                title="Salva quello che stai guardando adesso"
                                @click="chiediNome('inquadratura')">+ salva</button>
                    </div>

                    <p v-if="!inquadrature.length" class="muted vuoto">
                        Inquadra un particolare e salvalo per ritrovarlo.
                    </p>

                    <div class="pastiglie">
                        <span v-for="i in inquadrature" :key="i.id" class="scorciatoia">
                            <button class="applica" @click="applicaInquadratura(i)">{{ i.nome }}</button>
                            <button v-if="auth.canWrite" class="togli" title="Elimina l'inquadratura"
                                    @click="emit('elimina-inquadratura', i.id)">×</button>
                        </span>
                    </div>
                </div>

                <form v-if="battesimo" class="battesimo" @submit.prevent="confermaNome">
                    <input v-model="battesimo.nome" :placeholder="battesimo.tipo === 'gruppo' ? 'Es. Idraulica' : 'Es. Bagno primo piano'"
                           maxlength="60" autofocus />
                    <button class="btn btn-sm">Salva</button>
                    <button type="button" class="btn btn-light btn-sm" @click="battesimo = null">Annulla</button>
                </form>

                <p v-if="!livelli.length && !caricamento" class="muted vuoto">
                    Questo disegno non ha livelli con qualcosa dentro.
                </p>

                <ul>
                    <li v-for="livello in livelli" :key="livello.nome" :class="{ nascosto: !livello.acceso }">
                        <button
                            class="interruttore"
                            :title="livello.acceso ? 'Spegni il livello' : 'Accendi il livello'"
                            @click="commuta(livello)"
                        >{{ livello.acceso ? '💡' : '🌑' }}</button>

                        <span class="pastiglia" :style="{ background: livello.colore }"></span>

                        <span class="nome" :title="livello.etichetta">{{ livello.etichetta }}</span>

                        <span v-if="livello.bloccato" class="muted lucchetto" title="Bloccato nel disegno originale">🔒</span>

                        <button class="solo" title="Mostra solo questo livello" @click="isola(livello)">solo</button>
                    </li>
                </ul>
            </aside>
        </div>
    </div>
</template>

<style scoped>
.visualizzatore { display: flex; flex-direction: column; gap: 8px; }

.barra { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.separatore { flex: 1; font-size: .85rem; }

/* Il disegno vuole spazio: su schermo intero prende quasi tutta l'altezza
   utile, sul telefono si accontenta ma resta il pezzo di pagina più grande. */
.area {
    position: relative;
    display: flex;
    height: min(70vh, 720px);
    min-height: 320px;
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
    background: #fff;
}

.tela { flex: 1; min-width: 0; }

/* Il mirino dice che si sta misurando: senza, il primo clic sembra non fare
   niente finché non se ne fa un secondo. */
.area.in-misura .tela { cursor: crosshair; }

.metro {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    /* Non deve rubare il puntatore: sotto ci si sposta e si ingrandisce. */
    pointer-events: none;
}

/* Due tratti sovrapposti: uno bianco più largo sotto, così la misura si legge
   anche sopra un disegno fitto di linee nere. */
.tratto-sotto { stroke: #fff; stroke-width: 5; stroke-linecap: round; opacity: .85; }
.tratto { stroke: var(--rosso); stroke-width: 1.6; stroke-linecap: round; }
.estremo { fill: var(--rosso); stroke: #fff; stroke-width: 1.5; }
.aggancio { fill: none; stroke: var(--rosso); stroke-width: 2; }

.etichetta-misura {
    position: absolute;
    transform: translate(-50%, -140%);
    background: var(--rosso);
    color: #fff;
    padding: 2px 7px;
    border-radius: 6px;
    font-size: .82rem;
    font-weight: 600;
    white-space: nowrap;
    pointer-events: none;
}

.lettura {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex: 1;
    font-weight: 600;
    color: var(--rosso);
}

.azzera {
    border: 0;
    background: none;
    cursor: pointer;
    color: var(--rosso);
    font-size: 1.05rem;
    line-height: 1;
}

/* Le scorciatoie: gruppi e inquadrature. */
.scorciatoie { padding: 6px 12px 0; }

.titoletto {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    font-size: .74rem;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #8b95a1;
    margin-bottom: 4px;
}

.aggiungi, .rifai, .togli, .applica {
    border: 0;
    background: none;
    cursor: pointer;
    font: inherit;
}

.aggiungi { color: var(--primary); font-size: .78rem; text-transform: none; letter-spacing: 0; }

.pastiglie { display: flex; flex-wrap: wrap; gap: 4px; }

.scorciatoia {
    display: inline-flex;
    align-items: center;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    overflow: hidden;
}

.scorciatoia.attiva { border-color: var(--primary); background: #eef3fa; }

.applica { padding: 2px 8px; font-size: .8rem; color: inherit; }
.scorciatoia.attiva .applica { color: var(--primary); font-weight: 600; }

.rifai, .togli { padding: 2px 5px; font-size: .78rem; color: #8b95a1; }
.rifai:hover, .togli:hover { color: var(--rosso); }

.battesimo { display: flex; gap: 4px; padding: 8px 12px 0; }
.battesimo input { flex: 1; min-width: 0; padding: 4px 7px; font-size: .82rem; }

/* Schermo intero: il visualizzatore prende tutto, e la tela con lui. */
.visualizzatore.intero {
    background: #fff;
    padding: 10px;
    height: 100vh;
    box-sizing: border-box;
}

.visualizzatore.intero .area { height: 100%; flex: 1; }

/* Il pulsante del metro quando è preso in mano. */
.btn-attivo {
    background: var(--rosso);
    border-color: var(--rosso);
    color: #fff;
}

.velo {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(255, 255, 255, .85);
    pointer-events: none;
}

.errore { color: var(--rosso); }

.livelli {
    width: 260px;
    flex: none;
    border-left: 1px solid var(--border);
    background: #fcfcfd;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

.livelli-testa {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 10px 12px;
    border-bottom: 1px solid var(--border);
}

.livelli-azioni { display: flex; gap: 6px; padding: 8px 12px; flex-wrap: wrap; }

.vuoto { padding: 0 12px; font-size: .88rem; }

.livelli ul { list-style: none; margin: 0; padding: 0 4px 8px; overflow-y: auto; }

.livelli li {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 3px 6px;
    border-radius: 6px;
}

.livelli li:hover { background: #eef1f5; }
.livelli li.nascosto .nome { color: #9aa3ad; text-decoration: line-through; }

.interruttore {
    border: 0;
    background: none;
    cursor: pointer;
    font-size: .95rem;
    line-height: 1;
    padding: 3px;
}

.pastiglia {
    width: 10px;
    height: 10px;
    border-radius: 2px;
    border: 1px solid rgba(0, 0, 0, .25);
    flex: none;
}

.nome {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: .86rem;
}

.lucchetto { font-size: .75rem; }

.solo {
    border: 0;
    background: none;
    color: var(--primary);
    cursor: pointer;
    font-size: .75rem;
    opacity: 0;
}

.livelli li:hover .solo, .solo:focus { opacity: 1; }

/* Sul telefono il pannello dei livelli non può stare accanto al disegno:
   toglierebbe metà della tavola. Si sovrappone, e si chiude quando serve. */
@media (max-width: 720px) {
    .livelli {
        position: absolute;
        top: 0;
        right: 0;
        bottom: 0;
        width: 78%;
        max-width: 300px;
        box-shadow: -6px 0 16px rgba(0, 0, 0, .12);
        z-index: 3;
    }

    .solo { opacity: 1; }
}
</style>

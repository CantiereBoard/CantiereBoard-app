<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { DxfViewer } from 'dxf-viewer';
import * as three from 'three';
import api from '../lib/api';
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

const tela = ref(null);
const pannello = ref(true);
const caricamento = ref(false);
const avanzamento = ref('');
const errore = ref('');
const livelli = ref([]);

/** Il visualizzatore e l'object URL non sono reattivi: nessuno li mostra. */
let vista = null;
let urlDisegno = null;

const spenti = computed(() => livelli.value.filter((l) => !l.acceso || l.congelato).length);

// --- Metro -------------------------------------------------------------

const misurando = ref(false);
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

    await carica();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', tastiera);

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
                acceso: stato ? stato.acceso : true,
                congelato: stato ? stato.congelato : false,
                bloccato: stato ? stato.bloccato : false,
            };
        })
        .sort((a, b) => a.etichetta.localeCompare(b.etichetta, 'it', { numeric: true }));

    // Solo quelli da nascondere: gli altri sono già accesi e nella scena, e
    // applicarli uno per uno vorrebbe dire un ridisegno per livello — su una
    // tavola con cinquanta livelli, cinquanta ridisegni per non cambiare nulla.
    livelli.value.filter((l) => !l.acceso || l.congelato).forEach(applica);
    vista.Render();
}

function coloreCss(numero) {
    return `#${(numero ?? 0).toString(16).padStart(6, '0')}`;
}

/**
 * Spento e congelato nascondono tutti e due, ma non nello stesso modo.
 *
 * Spento è un interruttore della luce: gli oggetti restano nella scena,
 * invisibili, e riaccenderli non costa niente. Congelato li toglie proprio
 * dalla scena, che è quello che fa un CAD quando congela un livello — non lo
 * rigenera più — e su una tavola pesante si sente: il disegno che resta si
 * muove più fluido.
 *
 * Nessuno dei due tocca il file: sono modi di guardare, non modifiche.
 */
function applica(livello) {
    if (!vista) return;

    // Cambia l'insieme dei vertici agganciabili: il metro non deve agganciarsi
    // a uno spigolo appena spento, né ignorarne uno appena riacceso.
    indiceDaRifare = true;

    fuoriDallaScena(livello);
    vista.ShowLayer(livello.nome, livello.acceso && !livello.congelato);
}

function fuoriDallaScena(livello) {
    // Qui si tocca la pancia della libreria (`layers`), che non espone un modo
    // pubblico per togliere un livello dalla scena. Se una versione futura
    // cambiasse quella struttura non si romperebbe niente di visibile: il
    // livello resterebbe comunque nascosto da ShowLayer, e si perderebbe solo
    // il guadagno di velocità.
    const interno = vista.layers?.get(livello.nome);
    const scena = vista.GetScene();

    if (!interno?.objects || !scena) return;

    for (const oggetto of interno.objects) {
        if (livello.congelato) {
            scena.remove(oggetto);
        } else if (!oggetto.parent) {
            scena.add(oggetto);
        }
    }
}

function commuta(livello, campo) {
    livello[campo] = !livello[campo];
    applica(livello);
    vista.Render();
}

/** Tutti accesi e scongelati: il modo più rapido per ritrovare qualcosa. */
function accendiTutti() {
    for (const livello of livelli.value) {
        livello.acceso = true;
        livello.congelato = false;
        applica(livello);
    }

    vista.Render();
}

/** Il disegno come l'ha lasciato chi l'ha fatto. */
function comeNelFile() {
    componiLivelli();
}

/**
 * Isola un livello: quello acceso, gli altri spenti.
 *
 * Spenti e non congelati, perché isolare è un gesto che si annulla subito dopo
 * — si guarda una cosa e si torna indietro — e riaccendere dev'essere immediato.
 */
function isola(scelto) {
    for (const livello of livelli.value) {
        livello.acceso = livello === scelto;
        livello.congelato = false;
        applica(livello);
    }

    vista.Render();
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

function commutaMetro() {
    misurando.value = !misurando.value;

    // Il metro si prende e si posa: chiudendolo si porta via anche la misura,
    // altrimenti resterebbe disegnata sopra la tavola senza più un modo di
    // toglierla che non sia riaprirlo.
    if (!misurando.value) azzeraMisura();
    else indiceDaRifare = true;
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
    if (!misurando.value) return;
    inizioGesto = { x: e.detail.domEvent.clientX, y: e.detail.domEvent.clientY };
}

/**
 * Il punto si posa al rilascio e solo se il dito non si è spostato: con il
 * tasto sinistro si trascina anche il disegno, e posare un vertice a ogni
 * spostamento renderebbe impossibile inquadrare mentre si misura.
 */
function chiudiGesto(e) {
    if (!misurando.value || !inizioGesto) return;

    const spostamento = Math.hypot(
        e.detail.domEvent.clientX - inizioGesto.x,
        e.detail.domEvent.clientY - inizioGesto.y,
    );

    inizioGesto = null;

    if (spostamento > 4) return;

    const punto = aggancio.value ?? e.detail.position;

    if (!misura.value || misura.value.b) misura.value = { a: punto, b: null };
    else misura.value = { a: misura.value.a, b: punto };
}

function tastiera(e) {
    if (e.key === 'Escape' && misurando.value) commutaMetro();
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
    <div class="visualizzatore">
        <div class="barra">
            <button class="btn btn-light btn-sm" @click="zoomEstensioni" title="Inquadra tutto il disegno">⤢ Tutto</button>
            <button class="btn btn-light btn-sm" @click="zoom(1 / 1.4)" title="Ingrandisci">+</button>
            <button class="btn btn-light btn-sm" @click="zoom(1.4)" title="Rimpicciolisci">−</button>

            <button
                class="btn btn-sm"
                :class="misurando ? 'btn-attivo' : 'btn-light'"
                title="Misura una distanza fra due punti"
                @click="commutaMetro"
            >📏 Misura</button>

            <span v-if="misurando && distanza !== null" class="lettura">
                {{ misuraScritta }}
                <button class="azzera" title="Ricomincia" @click="azzeraMisura">×</button>
            </span>

            <span v-else-if="misurando" class="muted separatore">
                Tocca due punti. Vicino a uno spigolo il metro ci si aggancia da sé.
            </span>

            <span v-else class="muted separatore">Trascina per spostarti, rotella o due dita per ingrandire.</span>

            <button class="btn btn-light btn-sm" @click="pannello = !pannello">
                {{ pannello ? 'Nascondi livelli' : 'Livelli' }}
                <span v-if="spenti" class="pill">{{ spenti }} spenti</span>
            </button>
        </div>

        <div class="area" :class="{ 'in-misura': misurando }">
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

                <p v-if="!livelli.length && !caricamento" class="muted vuoto">
                    Questo disegno non ha livelli con qualcosa dentro.
                </p>

                <ul>
                    <li v-for="livello in livelli" :key="livello.nome" :class="{ nascosto: !livello.acceso || livello.congelato }">
                        <button
                            class="interruttore"
                            :title="livello.acceso ? 'Spegni il livello' : 'Accendi il livello'"
                            @click="commuta(livello, 'acceso')"
                        >{{ livello.acceso ? '💡' : '🌑' }}</button>

                        <button
                            class="interruttore"
                            :title="livello.congelato ? 'Scongela il livello' : 'Congela il livello'"
                            @click="commuta(livello, 'congelato')"
                        >{{ livello.congelato ? '❄️' : '☀️' }}</button>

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

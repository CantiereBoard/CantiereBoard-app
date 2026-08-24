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

    await carica();
});

onBeforeUnmount(() => {
    if (vista) {
        vista.Destroy();
        vista = null;
    }

    liberaUrl();
});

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

            <span class="muted separatore">Trascina per spostarti, rotella o due dita per ingrandire.</span>

            <button class="btn btn-light btn-sm" @click="pannello = !pannello">
                {{ pannello ? 'Nascondi livelli' : 'Livelli' }}
                <span v-if="spenti" class="pill">{{ spenti }} spenti</span>
            </button>
        </div>

        <div class="area">
            <div class="tela" ref="tela"></div>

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

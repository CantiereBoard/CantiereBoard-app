<script setup>
import { ref, computed, onMounted, onBeforeUnmount, defineAsyncComponent } from 'vue';
import { useRoute } from 'vue-router';
import api from '../lib/api';

// Il visualizzatore si porta dietro three e dxf-viewer: un peso che si scarica
// solo quando c'è davvero una tavola da mostrare, non per dire che il link è
// scaduto.
const VisualizzatoreDisegno = defineAsyncComponent(() => import('../components/VisualizzatoreDisegno.vue'));

/**
 * Una tavola mandata con un link in sola lettura.
 *
 * Chi la apre è quasi sempre in cantiere con il telefono: l'impresa a cui il
 * direttore lavori ha mandato il particolare, il committente. La pagina è la
 * tavola e basta — una riga col nome sopra, il disegno sotto a tutto schermo —
 * e ci si sposta con le dita; il metro, un pulsante in un angolo, c'è solo se
 * chi l'ha mandata lo concede. I livelli e gli appunti
 * sono quelli che ha scelto chi l'ha mandata, e da qui non si cambiano: il
 * link dice «guarda questo», non «esplora la tavola». L'eccezione sono gli
 * interruttori: i pochi livelli che chi manda il link lascia accendere e
 * spegnere, in una riga bassa sopra la tavola.
 *
 * Niente testata e piede delle altre pagine pubbliche (vedi `meta.nuda` nel
 * router): su un telefono si mangerebbero un terzo dello schermo. Il marchio
 * resta, piccolo, nella riga del nome.
 *
 * Il link non è una fotografia: la pagina aperta richiede ogni tanto lo stato
 * e ne confronta la firma. Se sono cambiati solo gli appunti li rimpiazza al
 * volo — chi guarda resta dov'è e vede la correzione. Se è cambiata la
 * versione, o chi ha mandato il link ha cambiato livelli e inquadratura,
 * ricaricare vuol dire ripartire dalla vista del link: lo si propone con una
 * riga in alto invece di farlo sotto le dita di chi sta misurando.
 */
const route = useRoute();

const dati = ref(null);
const errore = ref('');
const caricamento = ref(true);

/** Cambia a ogni ricarica voluta: il visualizzatore riparte da capo. */
const giro = ref(0);
/** I dati nuovi, quando sono cambiati la versione o la vista del link. */
const inArrivo = ref(null);
/** «Appunti aggiornati», per qualche secondo. */
const notizia = ref('');

const sorgente = computed(() => `/pub/disegni/${route.params.token}/file?v=${dati.value?.versione.numero ?? ''}`);
const condiviso = computed(() => dati.value && {
    stato: dati.value.stato,
    interruttori: dati.value.interruttori ?? [],
    etichette: dati.value.etichette ?? [],
    misura: !!dati.value.misura,
});

const quando = computed(() => dati.value?.versione.del
    ? new Date(dati.value.versione.del).toLocaleDateString('it-IT', { day: 'numeric', month: 'short', year: 'numeric' })
    : '');

const OGNI = 45_000;
let orologio = null;
let zittisci = null;

async function chiedi() {
    return (await api.get(`/pub/disegni/${route.params.token}`)).data;
}

function titolo() {
    document.title = `${dati.value.disegno.nome} — ${dati.value.cantiere.nome}`;
}

/**
 * Quello che decide se basta rimpiazzare gli appunti o serve ripartire: tutto
 * tranne gli appunti.
 */
function impronta(d) {
    return JSON.stringify([d.versione.numero, d.stato, d.interruttori, d.etichette, d.misura, d.disegno.unita, d.disegno.calibrazione, d.disegno.nome]);
}

async function controlla() {
    if (!dati.value || document.visibilityState !== 'visible') return;

    let nuovi;

    try {
        nuovi = await chiedi();
    } catch (e) {
        // Revocato mentre lo si guarda: lo si dice, e si smette di chiedere.
        if (e.response?.status === 404) {
            ferma();
            dati.value = null;
            errore.value = 'Questo link non è più attivo. Chiedi un indirizzo nuovo a chi te lo ha mandato.';
        }

        // Un guasto di rete non è una notizia: si riprova al prossimo giro.
        return;
    }

    if (nuovi.firma === dati.value.firma || nuovi.firma === inArrivo.value?.firma) return;

    if (impronta(nuovi) === impronta(dati.value)) {
        dati.value.disegno.lucidi = nuovi.disegno.lucidi;
        dati.value.firma = nuovi.firma;
        notizia.value = 'Appunti aggiornati';
        clearTimeout(zittisci);
        zittisci = setTimeout(() => { notizia.value = ''; }, 4000);
    } else {
        inArrivo.value = nuovi;
    }
}

function aggiorna() {
    if (!inArrivo.value) return;

    dati.value = inArrivo.value;
    inArrivo.value = null;
    notizia.value = '';
    giro.value++;
    titolo();
}

function quandoTorna() {
    if (document.visibilityState === 'visible') controlla();
}

function ferma() {
    clearInterval(orologio);
    document.removeEventListener('visibilitychange', quandoTorna);
}

onMounted(async () => {
    try {
        dati.value = await chiedi();
        titolo();
        orologio = setInterval(controlla, OGNI);
        // Il telefono rimesso in tasca e ripreso un'ora dopo: si guarda subito,
        // non al prossimo giro.
        document.addEventListener('visibilitychange', quandoTorna);
    } catch (e) {
        errore.value = e.response?.status === 404
            ? 'Questo link non è più attivo. Chiedi un indirizzo nuovo a chi te lo ha mandato.'
            : 'Non è stato possibile aprire la tavola. Riprova fra poco.';
    } finally {
        caricamento.value = false;
    }
});

onBeforeUnmount(() => {
    ferma();
    clearTimeout(zittisci);
});
</script>

<template>
    <div class="pub-disegno">
        <header class="testa">
            <div class="titolo">
                <strong>{{ dati?.disegno.nome ?? 'Tavola' }}</strong>
                <small v-if="dati">
                    {{ dati.cantiere.nome }} · v{{ dati.versione.numero }}<template v-if="quando"> del {{ quando }}</template><template v-if="!dati.versione.ultima"> · non è l'ultima</template> · sola lettura
                </small>
            </div>
            <a href="https://cantiereboard.it" target="_blank" rel="noopener" class="marchio" title="CantiereBoard">
                <img src="/brand/logo-full.svg" alt="CantiereBoard" />
            </a>
        </header>

        <div v-if="caricamento" class="stato muted">Apro la tavola…</div>
        <p v-else-if="errore" class="stato muted">{{ errore }}</p>

        <div v-if="inArrivo" class="arrivo" role="status">
            <span>{{ inArrivo.versione.numero !== dati?.versione.numero ? (inArrivo.versione.ultima ? `È arrivata la versione ${inArrivo.versione.numero} della tavola.` : `Ora il link mostra la versione ${inArrivo.versione.numero}.`) : 'La tavola è stata aggiornata.' }}</span>
            <button type="button" class="btn btn-sm" @click="aggiorna">Aggiorna</button>
        </div>
        <div v-if="notizia" class="notizia" role="status">{{ notizia }}</div>

        <VisualizzatoreDisegno v-if="dati && !caricamento && !errore" :key="giro" class="vetro"
                               :disegno="dati.disegno" :condiviso="condiviso" :sorgente="sorgente" />
    </div>
</template>

<style scoped>
/* Alta quanto lo schermo visibile: `dvh` e non `vh`, perché sul telefono `vh`
   conta anche la barra del browser e il fondo della tavola finirebbe sotto. */
.pub-disegno {
    height: 100vh;
    height: 100dvh;
    display: flex;
    flex-direction: column;
    background: #fff;
    overflow: hidden;
}

.testa {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 10px;
    border-bottom: 1px solid var(--border);
}

.titolo { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.2; }
.titolo strong, .titolo small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.titolo small { color: #6b7785; font-size: .78rem; }

.marchio { flex: none; display: block; }
/* Per larghezza, come nella cornice pubblica: il file porta con sé un'altezza
   fissa, e dimensionato per altezza il browser lo schiaccia. */
.marchio img { display: block; width: 110px; height: auto; }

.stato { padding: 24px 16px; text-align: center; }

.vetro { flex: 1; min-height: 0; }

.pub-disegno { position: relative; }
.arrivo {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 10px;
    background: #fff6e0;
    border-bottom: 1px solid #f0d9a0;
    font-size: .88rem;
}
.arrivo span { flex: 1; min-width: 0; }
.notizia {
    position: absolute;
    bottom: 20px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 5;
    background: rgba(30, 40, 50, .85);
    color: #fff;
    border-radius: 14px;
    padding: 4px 12px;
    font-size: .82rem;
    pointer-events: none;
}

@media (max-width: 420px) {
    .marchio img { width: 84px; }
}
</style>

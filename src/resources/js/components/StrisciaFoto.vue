<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { usaImmaginiProtette, vInVista } from '../lib/immaginiProtette';
import { usaAppuntiFoto } from '../lib/segniFoto';
import { formatDataOra } from '../lib/format';
import api from '../lib/api';
import AppuntiSopraFoto from './AppuntiSopraFoto.vue';

/**
 * Tutte le foto della tavola aperta, in una striscia sotto il disegno.
 *
 * Sopra le miniature stanno le etichette e la linea del tempo: scorrendola si
 * vedono le foto di un giorno solo, qui e sulla tavola. Il filtro è del
 * visualizzatore (vedi `usaFiltroFoto`), perché i segni devono seguirlo.
 *
 * L'altezza non cambia filtrando: la tavola sopra, a schermo intero, si
 * ridimensionerebbe a ogni scatto della linea.
 */
const props = defineProps({
    // Quello che restituisce `usaFiltroFoto`.
    filtro: { type: Object, required: true },
});

const emit = defineEmits(['vai-al-punto', 'apri-punto', 'punto-aggiornato']);

const { tutte, visibili, etichette, etichetteScelte, giorni, giorno, attivo, commutaEtichetta, scegliGiorno, azzera } = props.filtro;

const { url, errori, carica, caricaSubito } = usaImmaginiProtette();
const appunti = usaAppuntiFoto();

/** Chiusa resta la riga in cima: su un telefono la tavola vuole lo spazio. */
const CHIAVE_CHIUSA = 'disegno.striscia-foto-chiusa';
const chiusa = ref(leggiChiusa());

function leggiChiusa() {
    try {
        return window.localStorage.getItem(CHIAVE_CHIUSA) === '1';
    } catch {
        return false;
    }
}

function commutaChiusa() {
    chiusa.value = !chiusa.value;

    try {
        window.localStorage.setItem(CHIAVE_CHIUSA, chiusa.value ? '1' : '0');
    } catch {
        // Senza localStorage vale per questa visita.
    }
}

// --- La linea del tempo --------------------------------------------------

/** Dove sta il cursore: 0 è «tutte le date», poi un passo per giorno. */
const passo = computed(() => giorni.value.findIndex((g) => g.giorno === giorno.value) + 1);

function vaiAlPasso(n) {
    scegliGiorno(giorni.value[n - 1]?.giorno ?? null);
}

function nomeGiorno(g, opzioni = { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }) {
    const [a, m, d] = g.split('-').map(Number);

    return new Date(a, m - 1, d).toLocaleDateString('it-IT', opzioni);
}

const scrittaGiorno = computed(() => (giorno.value ? nomeGiorno(giorno.value) : 'Tutte le date'));

const conteggio = computed(() => (attivo.value
    ? `${visibili.value.length} di ${tutte.value.length} foto`
    : `${tutte.value.length} foto`));

// Cambiato il filtro si riparte dalla prima: restare a metà di un elenco
// diverso non vuol dire niente.
const fila = ref(null);
watch([giorno, etichetteScelte], () => { if (fila.value) fila.value.scrollLeft = 0; });

function miniatura(f) {
    return `/fotografie/allegato/${f.id}/miniatura`;
}

function inVista(f) {
    carica(miniatura(f));
    appunti.carica(f.foto);
}

// --- La foto grande ------------------------------------------------------

// Per id e non per posizione: mentre si guarda ne possono arrivare altre.
const idAperta = ref(null);
const errore = ref('');
const eliminando = ref(false);
const indice = computed(() => visibili.value.findIndex((f) => f.id === idAperta.value));
const aperta = computed(() => visibili.value[indice.value] ?? null);

function intera(f) {
    return `/allegati/${f.id}`;
}

function apri(f) {
    idAperta.value = f.id;
    errore.value = '';
    caricaSubito(intera(f));
    appunti.carica(f.foto, true);
}

function scorri(quanto) {
    const altra = visibili.value[indice.value + quanto];
    if (altra) apri(altra);
}

function sullaTavola() {
    const { punto } = aperta.value;
    idAperta.value = null;
    emit('vai-al-punto', punto);
}

function apriPunto() {
    const { punto } = aperta.value;
    idAperta.value = null;
    emit('apri-punto', punto);
}

/**
 * Via la foto aperta: di chi l'ha caricata, del proprietario del cantiere e di
 * chi amministra (`eliminabile` lo dice il server). Si passa alla vicina, così
 * chi ne toglie più d'una non riapre ogni volta.
 */
async function elimina() {
    const { id, foto, punto } = aperta.value;

    if (eliminando.value || !confirm(`Eliminare «${foto.nome}»? La foto si cancella.`)) return;

    eliminando.value = true;
    errore.value = '';

    try {
        const { data } = await api.delete(`/punti-foto/${punto.id}/foto/${id}`);

        // Nel frattempo si può essere andati avanti: si sposta solo chi è ancora qui.
        if (idAperta.value === id) {
            const vicina = visibili.value[indice.value + 1] ?? visibili.value[indice.value - 1];
            if (vicina) apri(vicina);
            else idAperta.value = null;
        }

        emit('punto-aggiornato', data);
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a eliminare la foto.';
    } finally {
        eliminando.value = false;
    }
}

function tastiera(e) {
    if (!aperta.value || !['Escape', 'ArrowLeft', 'ArrowRight'].includes(e.key)) return;

    // In cattura e fermato qui: lo stesso Esc, arrivando al visualizzatore,
    // poserebbe lo strumento o uscirebbe dallo schermo intero.
    e.stopPropagation();
    e.preventDefault();

    if (e.key === 'Escape') idAperta.value = null;
    else scorri(e.key === 'ArrowRight' ? 1 : -1);
}

window.addEventListener('keydown', tastiera, true);
onBeforeUnmount(() => window.removeEventListener('keydown', tastiera, true));
</script>

<template>
    <section class="striscia" aria-label="Foto della tavola">
        <div class="riga">
            <button type="button" class="titolo" :aria-expanded="!chiusa"
                    :title="chiusa ? 'Mostra le foto della tavola' : 'Riduci la striscia delle foto'" @click="commutaChiusa">
                <span class="freccia" :class="{ chiusa }" aria-hidden="true">▾</span> 📷 {{ conteggio }}
            </button>

            <div class="tempo" role="group" aria-label="Linea del tempo">
                <button type="button" class="btn btn-light btn-sm" title="Giorno prima" aria-label="Giorno prima"
                        :disabled="passo === 0" @click="vaiAlPasso(passo - 1)">◀</button>
                <input type="range" min="0" :max="giorni.length" step="1" :value="passo"
                       aria-label="Giorno delle foto" :aria-valuetext="scrittaGiorno"
                       @input="vaiAlPasso(Number($event.target.value))" />
                <button type="button" class="btn btn-light btn-sm" title="Giorno dopo" aria-label="Giorno dopo"
                        :disabled="passo === giorni.length" @click="vaiAlPasso(passo + 1)">▶</button>
                <strong class="giorno">{{ scrittaGiorno }}</strong>
            </div>

            <button type="button" class="btn btn-light btn-sm" :class="{ nascosto: !attivo }" :disabled="!attivo"
                    title="Togli i filtri e mostra tutte le foto" @click="azzera">✕ Tutte</button>
        </div>

        <template v-if="!chiusa">
            <div v-if="etichette.length" class="etichette" role="group" aria-label="Filtra per etichetta">
                <button v-for="e in etichette" :key="e.nome" type="button" class="etichetta"
                        :class="{ scelta: etichetteScelte.includes(e.nome) }"
                        :aria-pressed="etichetteScelte.includes(e.nome)"
                        @click="commutaEtichetta(e.nome)">{{ e.nome }} <small>{{ e.quante }}</small></button>
            </div>

            <div ref="fila" class="fila">
                <button v-for="f in visibili" :key="f.id" v-in-vista="() => inVista(f)" type="button" class="francobollo"
                        :title="`${f.punto.titolo || 'Punto senza titolo'} — ${formatDataOra(f.quando)}`" @click="apri(f)">
                    <img v-if="url[miniatura(f)]" :src="url[miniatura(f)]" :alt="f.foto.nome" />
                    <span v-else class="muted">{{ errori[miniatura(f)] ? '📷' : '…' }}</span>
                    <AppuntiSopraFoto v-if="url[miniatura(f)] && appunti.di(f.foto)" :appunti="appunti.di(f.foto)" copri />
                    <span class="data">{{ formatDataOra(f.quando) }}</span>
                </button>
                <p v-if="!visibili.length" class="muted">Nessuna foto con queste etichette.</p>
            </div>
        </template>

        <!-- Nel body, come la foto grande della cronologia; `modal-backdrop`
             la porta sopra la tavola a schermo intero. -->
        <Teleport to="body">
            <div v-if="aperta" class="modal-backdrop foto-grande" role="dialog" aria-modal="true"
                 :aria-label="aperta.foto.nome" @click.self="idAperta = null">
                <div class="palco" @click.self="idAperta = null">
                    <div v-if="url[intera(aperta)]" class="cornice">
                        <img :src="url[intera(aperta)]" :alt="aperta.foto.nome" />
                        <AppuntiSopraFoto v-if="appunti.di(aperta.foto)" :appunti="appunti.di(aperta.foto)" />
                    </div>
                    <span v-else>{{ errori[intera(aperta)] ? 'Non riesco a caricare questa foto.' : 'Carico la foto…' }}</span>
                </div>
                <div class="didascalia">
                    <span>
                        <strong>{{ aperta.punto.titolo || 'Punto senza titolo' }}</strong>
                        · {{ formatDataOra(aperta.quando) }}
                        <template v-if="aperta.foto.etichette?.length"> · {{ aperta.foto.etichette.join(', ') }}</template>
                        <template v-if="errore"><br><span role="alert">⚠ {{ errore }}</span></template>
                    </span>
                    <div class="comandi">
                        <button type="button" class="btn btn-light btn-sm" aria-label="Foto precedente" :disabled="indice === 0" @click="scorri(-1)">←</button>
                        <span>{{ indice + 1 }} / {{ visibili.length }}</span>
                        <button type="button" class="btn btn-light btn-sm" aria-label="Foto successiva" :disabled="indice === visibili.length - 1" @click="scorri(1)">→</button>
                        <button type="button" class="btn btn-light btn-sm" title="Chiudi e porta la vista sul punto" @click="sullaTavola">📍 Sulla tavola</button>
                        <button type="button" class="btn btn-light btn-sm" title="Etichette, appunti e altre foto del punto" @click="apriPunto">Apri il punto</button>
                        <button v-if="aperta.foto.eliminabile" type="button" class="btn btn-danger btn-sm" title="Elimina questa foto" :disabled="eliminando" @click="elimina">🗑 Elimina</button>
                        <button type="button" class="btn btn-light btn-sm" @click="idAperta = null">✕ Chiudi</button>
                    </div>
                </div>
            </div>
        </Teleport>
    </section>
</template>

<style scoped>
.striscia {
    flex: none; min-width: 0; display: flex; flex-direction: column; gap: 6px;
    padding: 6px 8px; border: 1px solid var(--border); border-radius: 10px; background: #fff;
}
.riga { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
.titolo { border: 0; background: none; padding: 4px 0; font: inherit; font-weight: 600; color: inherit; cursor: pointer; white-space: nowrap; }
.freccia { display: inline-block; transition: transform .15s; }
.freccia.chiusa { transform: rotate(-90deg); }

.tempo { flex: 1 1 320px; min-width: 0; display: flex; align-items: center; gap: 6px; }
.tempo input { flex: 1; min-width: 60px; width: auto; margin: 0; padding: 0; accent-color: var(--primary); }
/* Largo sempre uguale, o il cursore si sposterebbe sotto il dito a ogni giorno. */
.giorno { flex: none; width: 11.5em; font-size: .85rem; text-align: right; }
.nascosto { visibility: hidden; }

/* Le etichette su una riga che scorre: a capo ruberebbero la tavola. */
.etichette { display: flex; gap: 5px; overflow-x: auto; padding-bottom: 2px; }
.etichetta {
    flex: none; border: 1px solid var(--border); border-radius: 999px; background: #fff; color: inherit;
    padding: 4px 10px; font: inherit; font-size: .8rem; cursor: pointer;
}
.etichetta small { opacity: .65; }
.etichetta.scelta { background: var(--primary); border-color: var(--primary); color: #fff; }

.fila { display: flex; gap: 6px; height: 98px; overflow-x: auto; overflow-y: hidden; overscroll-behavior-x: contain; }
.fila p { margin: auto; }
.francobollo {
    position: relative; flex: none; width: 112px; height: 84px; padding: 0; overflow: hidden;
    display: flex; align-items: center; justify-content: center;
    border: 1px solid var(--border); border-radius: 6px; background: #f4f6f8; cursor: zoom-in;
}
.francobollo img { width: 100%; height: 100%; object-fit: cover; }
.data {
    position: absolute; left: 0; right: 0; bottom: 0; padding: 2px 4px;
    background: rgba(15, 34, 49, .68); color: #fff; font-size: 10.5px; white-space: nowrap; pointer-events: none;
}

.foto-grande { flex-direction: column; align-items: stretch; gap: 10px; padding: 12px; background: rgba(0, 0, 0, .88); color: #fff; overflow: hidden; }
.palco { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; }
.cornice { position: relative; line-height: 0; }
.cornice img { display: block; max-width: calc(100vw - 24px); max-height: calc(100vh - 130px); max-height: calc(100dvh - 130px); }
.didascalia { flex: none; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; font-size: .88rem; }
.comandi { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }

@media (max-width: 720px) {
    /* La linea del tempo su una riga sua, e «Tutte» accanto al conteggio. */
    .riga { justify-content: space-between; }
    .tempo { order: 1; flex-basis: 100%; }
}
@media (max-width: 480px) {
    .giorno { width: 9.5em; font-size: .78rem; }
}
/* Un telefono di traverso: la tavola resta la parte più grande. */
@media (max-height: 520px) {
    .fila { height: 68px; }
    .francobollo { width: 76px; height: 56px; }
    .data { font-size: 9px; padding: 1px 2px; }
}
</style>

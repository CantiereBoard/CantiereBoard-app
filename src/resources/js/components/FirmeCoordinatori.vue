<script setup>
/**
 * Timbro e firma di CSP e CSE: un PNG ciascuno, che il PSC stampa nella
 * tabella delle firme dell'ultima pagina. Vedi FirmePiano sul server.
 */
import { reactive, watch, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { messaggioDi } from '../lib/sicurezza';

const props = defineProps({
    pianoId: { type: [Number, String], required: true },
    // { csp: { nome, versione } | null, cse: … }
    valore: { type: Object, default: null },
    modificabile: { type: Boolean, default: false },
});

const emit = defineEmits(['aggiornato']);

const RUOLI = {
    csp: 'Coordinatore per la progettazione (CSP)',
    cse: "Coordinatore per l'esecuzione (CSE)",
};

const stato = reactive(Object.fromEntries(Object.keys(RUOLI).map((r) => [r, { anteprima: null, caricando: false, errore: '' }])));

async function caricaAnteprima(ruolo) {
    const s = stato[ruolo];
    if (s.anteprima) URL.revokeObjectURL(s.anteprima);
    s.anteprima = null;
    const firma = props.valore?.[ruolo];
    if (!firma) return;
    try {
        const { data } = await api.get(`/piani/${props.pianoId}/firme/${ruolo}`, { responseType: 'blob', params: { v: firma.versione } });
        s.anteprima = URL.createObjectURL(data);
    } catch {
        s.anteprima = null;
    }
}

for (const ruolo of Object.keys(RUOLI)) {
    watch(() => props.valore?.[ruolo]?.versione, () => caricaAnteprima(ruolo), { immediate: true });
}
onBeforeUnmount(() => Object.values(stato).forEach((s) => s.anteprima && URL.revokeObjectURL(s.anteprima)));

async function invia(ruolo, evento) {
    const file = evento.target.files[0];
    evento.target.value = '';
    if (!file) return;
    const s = stato[ruolo];
    s.caricando = true;
    s.errore = '';
    try {
        const modulo = new FormData();
        modulo.append('immagine', file);
        const { data } = await api.post(`/piani/${props.pianoId}/firme/${ruolo}`, modulo);
        emit('aggiornato', data.firme);
    } catch (e) {
        s.errore = await messaggioDi(e);
    } finally {
        s.caricando = false;
    }
}

async function togli(ruolo) {
    if (!confirm('Togliere timbro e firma dal PSC? Le revisioni già emesse li conservano.')) return;
    stato[ruolo].errore = '';
    try {
        const { data } = await api.delete(`/piani/${props.pianoId}/firme/${ruolo}`);
        emit('aggiornato', data.firme);
    } catch (e) {
        stato[ruolo].errore = await messaggioDi(e);
    }
}
</script>

<template>
    <div class="firme-coordinatori">
        <p class="muted spiega">
            Un PNG per coordinatore con timbro e firma insieme, meglio se con lo sfondo trasparente: il PSC lo stampa
            nella tabella delle firme, nell'ultima pagina, al posto della casella vuota.
        </p>
        <div class="griglia">
            <div v-for="(etichetta, ruolo) in RUOLI" :key="ruolo" class="firma">
                <label>{{ etichetta }}</label>
                <div class="riquadro">
                    <img v-if="stato[ruolo].anteprima" :src="stato[ruolo].anteprima" alt="Timbro e firma" />
                    <span v-else-if="valore?.[ruolo]" class="muted">Anteprima non disponibile.</span>
                    <span v-else class="muted">Nessuna firma: nel documento la casella resta vuota.</span>
                </div>
                <div v-if="modificabile" class="comandi">
                    <label class="btn btn-light btn-sm" :class="{ disabilitato: stato[ruolo].caricando }">
                        {{ stato[ruolo].caricando ? 'Carico…' : (valore?.[ruolo] ? 'Sostituisci' : 'Carica PNG') }}
                        <input type="file" accept="image/png" hidden :disabled="stato[ruolo].caricando" @change="invia(ruolo, $event)" />
                    </label>
                    <button v-if="valore?.[ruolo]" type="button" class="btn btn-light btn-sm" :disabled="stato[ruolo].caricando" @click="togli(ruolo)">Togli</button>
                </div>
                <small v-if="stato[ruolo].errore" class="error">{{ stato[ruolo].errore }}</small>
            </div>
        </div>
    </div>
</template>

<style scoped>
.spiega { font-size: .84rem; margin: 0 0 6px; }
.griglia { display: flex; gap: 18px; flex-wrap: wrap; }
.firma { flex: 1; min-width: 240px; display: flex; flex-direction: column; gap: 4px; }
.riquadro {
    height: 110px; display: flex; align-items: center; justify-content: center;
    border: 1px dashed var(--border); border-radius: 4px; padding: 6px; text-align: center; font-size: .84rem;
    /* La scacchiera fa vedere se lo sfondo è davvero trasparente. */
    background: repeating-conic-gradient(#f3f4f6 0 25%, #fff 0 50%) 0 0 / 16px 16px;
}
.riquadro img { max-width: 100%; max-height: 100%; }
.comandi { display: flex; gap: 6px; flex-wrap: wrap; }
.comandi label { margin: 0; cursor: pointer; }
.disabilitato { opacity: .6; pointer-events: none; }
</style>

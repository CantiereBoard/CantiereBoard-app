<script setup>
/**
 * Timbro e firma di un tecnico, in un unico PNG: il PSC lo stampa nella
 * tabella delle firme dove il tecnico è CSP o CSE. Sta sul tecnico (vedi
 * TimbroTecnico sul server), quindi si carica una volta e vale per tutti i
 * suoi cantieri: lo si gestisce dalla sua scheda e dai dati del PSC.
 */
import { ref, watch, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { messaggioDi } from '../lib/sicurezza';

const props = defineProps({
    tecnicoId: { type: [Number, String], required: true },
    // L'impronta del file, null se non c'è un timbro.
    versione: { type: String, default: null },
    modificabile: { type: Boolean, default: false },
});

const emit = defineEmits(['aggiornato']);

const anteprima = ref(null);
const caricando = ref(false);
const errore = ref('');

async function caricaAnteprima() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);
    anteprima.value = null;
    if (!props.versione) return;
    try {
        const { data } = await api.get(`/tecnici/${props.tecnicoId}/timbro`, { responseType: 'blob', params: { v: props.versione } });
        anteprima.value = URL.createObjectURL(data);
    } catch {
        anteprima.value = null;
    }
}

watch(() => [props.tecnicoId, props.versione], caricaAnteprima, { immediate: true });
onBeforeUnmount(() => { if (anteprima.value) URL.revokeObjectURL(anteprima.value); });

async function invia(evento) {
    const file = evento.target.files[0];
    evento.target.value = '';
    if (!file) return;
    caricando.value = true;
    errore.value = '';
    try {
        const modulo = new FormData();
        modulo.append('immagine', file);
        const { data } = await api.post(`/tecnici/${props.tecnicoId}/timbro`, modulo);
        emit('aggiornato', data.timbro_versione);
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        caricando.value = false;
    }
}

async function togli() {
    if (!confirm('Togliere timbro e firma da questo tecnico? Sparisce da tutti i suoi PSC non ancora emessi; le revisioni già emesse li conservano.')) return;
    errore.value = '';
    try {
        const { data } = await api.delete(`/tecnici/${props.tecnicoId}/timbro`);
        emit('aggiornato', data.timbro_versione);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}
</script>

<template>
    <div class="timbro-tecnico">
        <div class="riquadro">
            <img v-if="anteprima" :src="anteprima" alt="Timbro e firma" />
            <span v-else-if="versione" class="muted">Anteprima non disponibile.</span>
            <span v-else class="muted">Nessun timbro: nel PSC la casella della firma resta vuota.</span>
        </div>
        <div v-if="modificabile" class="comandi">
            <label class="btn btn-light btn-sm" :class="{ disabilitato: caricando }">
                {{ caricando ? 'Carico…' : (versione ? 'Sostituisci' : 'Carica PNG') }}
                <input type="file" accept="image/png" hidden :disabled="caricando" @change="invia" />
            </label>
            <button v-if="versione" type="button" class="btn btn-light btn-sm" :disabled="caricando" @click="togli">Togli</button>
        </div>
        <small v-if="errore" class="error">{{ errore }}</small>
    </div>
</template>

<style scoped>
.timbro-tecnico { display: flex; flex-direction: column; gap: 4px; }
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

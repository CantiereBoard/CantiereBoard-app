<script setup>
/**
 * L'immagine dell'area del cantiere — foto aerea, mappa, stralcio della CTR —
 * che PSC e fascicolo stampano sotto l'indirizzo.
 *
 * Una per cantiere: si carica dalla scheda dei dati del cantiere, e i due
 * documenti la mostrano in sola lettura con un rimando a quella scheda. Chi
 * scrive PSC e fascicolo non deve caricarla due volte, né tenerle allineate.
 */
import { ref, watch, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { messaggioDi } from '../lib/sicurezza';

const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
    // { didascalia, nome, versione } oppure null.
    valore: { type: Object, default: null },
    modificabile: { type: Boolean, default: false },
    // Dentro PSC e fascicolo: si guarda soltanto, e si rimanda alla scheda.
    solaLettura: { type: Boolean, default: false },
});

const emit = defineEmits(['aggiornato']);

const anteprima = ref(null);
const didascalia = ref('');
const caricando = ref(false);
const errore = ref('');
const avviso = ref('');
const input = ref(null);

async function caricaAnteprima() {
    if (anteprima.value) URL.revokeObjectURL(anteprima.value);
    anteprima.value = null;
    didascalia.value = props.valore?.didascalia ?? '';
    if (!props.valore) return;
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/inquadramento`, {
            responseType: 'blob',
            params: { v: props.valore.versione },
        });
        anteprima.value = URL.createObjectURL(data);
    } catch {
        anteprima.value = null;
    }
}

watch(() => props.valore?.versione, caricaAnteprima, { immediate: true });
watch(() => props.valore?.didascalia, (d) => { didascalia.value = d ?? ''; });
onBeforeUnmount(() => { if (anteprima.value) URL.revokeObjectURL(anteprima.value); });

async function invia(file) {
    caricando.value = true;
    errore.value = '';
    try {
        const modulo = new FormData();
        if (file) modulo.append('immagine', file);
        modulo.append('didascalia', didascalia.value ?? '');
        const { data } = await api.post(`/cantieri/${props.cantiereId}/inquadramento`, modulo);
        emit('aggiornato', data.inquadramento);
        avviso.value = file ? 'Immagine caricata.' : 'Didascalia salvata.';
        setTimeout(() => { avviso.value = ''; }, 2500);
    } catch (e) {
        errore.value = await messaggioDi(e);
    } finally {
        caricando.value = false;
        if (input.value) input.value.value = '';
    }
}

async function togli() {
    if (!confirm("Togliere l'immagine dell'area da PSC e fascicolo? Le revisioni già emesse la conservano.")) return;
    errore.value = '';
    try {
        await api.delete(`/cantieri/${props.cantiereId}/inquadramento`);
        emit('aggiornato', null);
    } catch (e) {
        errore.value = await messaggioDi(e);
    }
}
</script>

<template>
    <div class="inquadramento-area">
        <p class="muted spiega">
            <template v-if="solaLettura">
                Nel documento va sotto l'indirizzo del cantiere, nel capitolo A. È la stessa per PSC e fascicolo:
                si carica una volta sola, nella
                <router-link :to="{ query: { scheda: 'cantiere' } }">scheda del cantiere</router-link>.
            </template>
            <template v-else>
                Una foto aerea, una mappa o uno stralcio della CTR: PSC e fascicolo la stampano sotto l'indirizzo
                del cantiere. JPEG, PNG o WebP; una CTR in PDF va prima esportata come immagine.
            </template>
        </p>

        <div class="riga">
            <img v-if="anteprima" :src="anteprima" alt="Inquadramento dell'area" />
            <div v-else-if="valore" class="muted">Anteprima non disponibile.</div>
            <div v-else-if="solaLettura" class="muted">Nessuna immagine caricata.</div>

            <div v-if="solaLettura" class="campi">
                <div v-if="valore?.didascalia" class="muted">{{ valore.didascalia }}</div>
            </div>
            <div v-else-if="modificabile" class="campi">
                <label>Didascalia</label>
                <input v-model="didascalia" maxlength="500" placeholder="Es. Stralcio CTR 1:5000, elemento 123456 — in rosso l'area di cantiere" />
                <div class="comandi">
                    <label class="btn btn-light btn-sm" :class="{ disabilitato: caricando }">
                        {{ caricando ? 'Carico…' : (valore ? 'Sostituisci immagine' : 'Carica immagine') }}
                        <input ref="input" type="file" accept="image/jpeg,image/png,image/webp" hidden :disabled="caricando"
                               @change="$event.target.files[0] && invia($event.target.files[0])" />
                    </label>
                    <button v-if="valore" type="button" class="btn btn-light btn-sm" :disabled="caricando" @click="invia(null)">Salva didascalia</button>
                    <button v-if="valore" type="button" class="btn btn-light btn-sm" :disabled="caricando" @click="togli">Togli</button>
                </div>
                <small v-if="avviso" class="muted">{{ avviso }}</small>
                <small v-if="errore" class="error">{{ errore }}</small>
            </div>
            <div v-else-if="valore?.didascalia" class="campi muted">{{ valore.didascalia }}</div>
        </div>
    </div>
</template>

<style scoped>
.spiega { font-size: .84rem; margin: 0 0 6px; }
.riga { display: flex; gap: 14px; align-items: flex-start; flex-wrap: wrap; }
.riga img { max-width: 320px; max-height: 240px; border: 1px solid var(--border); border-radius: 4px; }
.campi { flex: 1; min-width: 260px; display: flex; flex-direction: column; gap: 4px; }
.campi input { width: 100%; box-sizing: border-box; }
.comandi { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 4px; }
.comandi label { margin: 0; cursor: pointer; }
.disabilitato { opacity: .6; pointer-events: none; }
</style>

<script setup>
import { ref, watch, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';

/**
 * La foto di un cantiere, piccola e quadrata.
 *
 * Non sta a un indirizzo pubblico: si chiede all'API con il token e diventa un
 * object URL, che va revocato a mano. La si chiede **solo quando entra nello
 * schermo**: in un elenco di cento cantieri, cento richieste alla prima
 * apertura sarebbero un prezzo pagato per righe che nessuno ha ancora guardato.
 *
 * La versione sta nell'indirizzo: una foto cambiata ha un indirizzo nuovo, e la
 * vecchia in cache del browser non si fa vedere al suo posto.
 *
 * Senza foto resta un quadrato con l'iniziale del cantiere: le righe restano
 * allineate, e una casella vuota sembrerebbe una foto che non si è caricata.
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
    versione: { type: String, default: null },
    nome: { type: String, default: '' },
    dimensione: { type: Number, default: 40 },
});

const url = ref(null);
const radice = ref(null);
let osservatore = null;
let richiesta = 0;

function libera() {
    if (url.value) URL.revokeObjectURL(url.value);
    url.value = null;
}

async function carica() {
    const mia = ++richiesta;

    if (!props.versione) {
        libera();
        return;
    }

    try {
        const risposta = await api.get(`/cantieri/${props.cantiereId}/foto`, {
            params: { v: props.versione },
            responseType: 'blob',
        });

        // Una risposta arrivata dopo che la versione è cambiata di nuovo è
        // vecchia: la si butta invece di sovrascrivere quella giusta.
        if (mia !== richiesta) return;

        libera();
        url.value = URL.createObjectURL(risposta.data);
    } catch {
        if (mia === richiesta) libera();
    }
}

onMounted(() => {
    if (!('IntersectionObserver' in window)) {
        carica();
        return;
    }

    osservatore = new IntersectionObserver((voci) => {
        if (voci.some((v) => v.isIntersecting)) {
            osservatore.disconnect();
            osservatore = null;
            carica();
        }
    }, { rootMargin: '200px' });

    osservatore.observe(radice.value);
});

// Una foto caricata o tolta dalla scheda si vede subito, senza aspettare di
// uscire e rientrare dallo schermo.
watch(() => props.versione, () => {
    if (!osservatore) carica();
});

onBeforeUnmount(() => {
    osservatore?.disconnect();
    libera();
});
</script>

<template>
    <span
        ref="radice"
        class="miniatura"
        :style="{ width: `${dimensione}px`, height: `${dimensione}px`, fontSize: `${Math.round(dimensione * 0.42)}px` }"
    >
        <img v-if="url" :src="url" alt="" />
        <span v-else aria-hidden="true">{{ (nome || '?').trim().charAt(0).toUpperCase() }}</span>
    </span>
</template>

<style scoped>
.miniatura {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
    overflow: hidden;
    border-radius: 8px;
    background: #e8edf3;
    color: #8a96a3;
    font-weight: 700;
    line-height: 1;
}

.miniatura img { width: 100%; height: 100%; object-fit: cover; display: block; }
</style>

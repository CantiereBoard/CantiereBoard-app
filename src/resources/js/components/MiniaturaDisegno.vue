<script setup>
import { ref, watch, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';

/**
 * La miniatura di una tavola: quello che la fa riconoscere nell'elenco.
 *
 * I nomi delle tavole si somigliano — «Pianta PT rev B», «Pianta PT rev C» — e
 * il modo più svelto di trovare quella giusta è vederla. L'immagine l'ha
 * composta il visualizzatore, la prima volta che la tavola è stata aperta o
 * quando qualcuno ha scelto un'inquadratura apposta: qui la si mostra e basta.
 *
 * Come la foto del cantiere non sta a un indirizzo pubblico — si chiede
 * all'API con il token e diventa un object URL da revocare a mano — e la si
 * chiede **solo quando entra nello schermo**. La versione sta nell'indirizzo:
 * una miniatura rifatta ha un indirizzo nuovo, e la vecchia in cache non si fa
 * vedere al suo posto.
 *
 * L'immagine sta **dentro** la casella senza essere ritagliata: chi ha scelto
 * un'inquadratura vuole ritrovare quella, e una tavola larga tagliata ai lati
 * non sarebbe più la stessa. La casella è bianca come il foglio, quindi le
 * fasce che avanzano non si vedono.
 *
 * Senza miniatura resta la casella con la sigla del formato: le righe restano
 * allineate, e una casella vuota sembrerebbe un'immagine che non si è caricata.
 */
const props = defineProps({
    disegnoId: { type: [Number, String], required: true },
    versione: { type: String, default: null },
    formato: { type: String, default: '' },
    larghezza: { type: Number, default: 120 },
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
        const risposta = await api.get(`/disegni/${props.disegnoId}/miniatura`, {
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

// Una miniatura appena fatta o appena cambiata si vede subito, senza aspettare
// di uscire e rientrare dallo schermo.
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
        class="miniatura-disegno"
        :style="{ width: `${larghezza}px`, height: `${Math.round(larghezza * 0.75)}px` }"
    >
        <img v-if="url" :src="url" alt="" />
        <span v-else aria-hidden="true">{{ formato.toUpperCase() }}</span>
    </span>
</template>

<style scoped>
.miniatura-disegno {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
    overflow: hidden;
    border: 1px solid var(--border, #d7dde3);
    border-radius: 6px;
    background: #ffffff;
    color: #a3adb8;
    font-size: .72rem;
    font-weight: 700;
    letter-spacing: .04em;
    line-height: 1;
}

.miniatura-disegno img { width: 100%; height: 100%; object-fit: contain; display: block; }
</style>

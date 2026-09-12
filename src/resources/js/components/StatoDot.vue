<script setup>
import { computed } from 'vue';
import { STATI_DOCUMENTO } from '../lib/statiDocumento';

/**
 * Il puntino che dice come sta un documento.
 *
 * Disegna **lo stesso puntino ovunque** — la checklist del cantiere, la
 * dashboard personale, la pagina delle scadenze — perché prima ogni schermata
 * si faceva il suo: la dashboard con dei pallini colorati a mano nel CSS della
 * pagina, il cantiere con questo componente, e i due non volevano dire la
 * stessa cosa. Il vocabolario sta in `lib/statiDocumento.js` e da lì lo prende
 * anche la legenda, così non possono divergere.
 */
const props = defineProps({
    stato: { type: String, required: true },
    /** Con l'etichetta accanto, per gli elenchi in cui il colore da solo non basta. */
    label: { type: Boolean, default: false },
});

const voce = computed(() => STATI_DOCUMENTO[props.stato] ?? null);
const testo = computed(() => voce.value?.nome ?? props.stato);
</script>

<template>
    <span class="stato">
        <span class="dot" :class="`dot-${stato}`" :title="voce?.spiegazione ?? testo"></span>
        <span v-if="label">{{ testo }}</span>
    </span>
</template>

<style scoped>
.stato { display: inline-flex; align-items: center; gap: 6px; }
</style>

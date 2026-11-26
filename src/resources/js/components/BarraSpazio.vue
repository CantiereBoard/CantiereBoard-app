<script setup>
import { computed } from 'vue';
import { formatDimensione } from '../lib/format';

/**
 * Quanto spazio è occupato, e su quanto.
 *
 * Senza quota dice solo quanto è occupato: una barra senza fondo non
 * significherebbe niente. Con la quota la barra si scalda avvicinandosi al
 * limite — gialla dall'80%, rossa dal 95% — perché chi la guarda deve capire
 * se è il momento di fare spazio prima che un caricamento venga rifiutato.
 */
const props = defineProps({
    usato: { type: Number, default: 0 },
    quota: { type: Number, default: null },
    compatta: { type: Boolean, default: false },
});

const percentuale = computed(() => (props.quota ? Math.min(100, (props.usato / props.quota) * 100) : 0));

const livello = computed(() => {
    if (!props.quota) return '';
    if (percentuale.value >= 95) return 'pieno';
    if (percentuale.value >= 80) return 'quasi';
    return '';
});
</script>

<template>
    <div class="barra-spazio" :class="{ compatta }">
        <div class="testo">
            <strong>{{ formatDimensione(usato) }}</strong>
            <template v-if="quota"> di {{ formatDimensione(quota) }}</template>
            <span v-else class="muted"> · senza limite</span>
        </div>
        <div v-if="quota" class="pista" role="progressbar" :aria-valuenow="Math.round(percentuale)" aria-valuemin="0" aria-valuemax="100">
            <div class="riempimento" :class="livello" :style="{ width: `${percentuale}%` }"></div>
        </div>
    </div>
</template>

<style scoped>
.barra-spazio { min-width: 140px; }
.testo { font-size: 13.5px; }
.compatta { min-width: 0; width: 110px; }
.compatta .testo { font-size: 12px; white-space: nowrap; }

.pista {
    height: 6px;
    margin-top: 4px;
    background: var(--border, #e5e7eb);
    border-radius: 3px;
    overflow: hidden;
}

.riempimento {
    height: 100%;
    background: var(--verde, #16a34a);
    border-radius: 3px;
}

.riempimento.quasi { background: var(--arancione, #d97706); }
.riempimento.pieno { background: var(--rosso, #dc2626); }
</style>

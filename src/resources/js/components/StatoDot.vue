<script setup>
import { computed } from 'vue';

const props = defineProps({
    stato: { type: String, required: true },
    label: { type: Boolean, default: false },
});

const testi = {
    verde: 'Caricato',
    rosso: 'Mancante',
    arancione: 'Scaduto',
    grigio: 'Facoltativo',
};

const testo = computed(() => testi[props.stato] || props.stato);
</script>

<template>
    <span class="stato">
        <span class="dot" :class="`dot-${stato}`" :title="testo"></span>
        <span v-if="label">{{ testo }}</span>
    </span>
</template>

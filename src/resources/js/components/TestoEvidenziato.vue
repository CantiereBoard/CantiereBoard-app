<script setup>
import { computed } from 'vue';
import { pezzi } from '../lib/ricerca';

/**
 * Un testo con la parola cercata evidenziata, ovunque compaia.
 *
 * Senza termine è il testo e basta: lo stesso componente serve la pagina
 * quando si cerca e quando no.
 */
const props = defineProps({
    testo: { type: String, default: '' },
    termine: { type: String, default: '' },
});

const parti = computed(() => pezzi(props.testo, props.termine));
</script>

<template>
    <template v-for="(p, i) in parti" :key="i"><mark v-if="p.trovato" class="evidenziato">{{ p.testo }}</mark><template v-else>{{ p.testo }}</template></template>
</template>

<style scoped>
.evidenziato {
    background: #fde68a;
    color: inherit;
    border-radius: 2px;
    padding: 0 1px;
}
</style>

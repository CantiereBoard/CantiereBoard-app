<script setup>
import { computed, watch } from 'vue';
import { useAuthStore } from '../stores/auth';

/**
 * Il filtro per organizzazione delle pagine di catalogo (mansioni, etichette).
 *
 * Lo vede solo il superadmin, ed è l'unico che ne ha bisogno: chiunque altro
 * sta dentro una sola organizzazione e vedrebbe un menu con una voce sola.
 * Anche per lui compare solo se le organizzazioni presenti nell'elenco sono
 * più d'una — su un'installazione con un solo studio non c'è niente da
 * separare.
 *
 * Un menu a tendina e non le etichette accese/spente usate per le mansioni:
 * lì si scelgono più cose insieme, qui se ne guarda una alla volta, e la
 * tendina lo dice da sé. Regge anche un'installazione con venti studi, dove
 * venti etichette in fila sarebbero una riga da leggere tutta.
 *
 * Le organizzazioni sono ricavate dalle voci già caricate e non da una
 * chiamata a parte: l'elenco che il filtro deve tagliare è quello, e chiedere
 * altrove quali studi esistono farebbe comparire nella tendina nomi che poi
 * non selezionano niente.
 */
const props = defineProps({
    /** Le righe dell'elenco, ognuna con la sua `organizzazione`. */
    voci: { type: Array, default: () => [] },
    /** Id dell'organizzazione scelta, null = tutte (v-model). */
    modelValue: { type: Number, default: null },
});

const emit = defineEmits(['update:modelValue']);

const auth = useAuthStore();

const organizzazioni = computed(() => {
    const viste = new Map();

    for (const voce of props.voci) {
        if (voce.organizzazione) viste.set(voce.organizzazione.id, voce.organizzazione);
    }

    return [...viste.values()].sort((a, b) => a.nome.localeCompare(b.nome));
});

const mostra = computed(() => auth.isSuperadmin && organizzazioni.value.length > 1);

// Se l'organizzazione scelta sparisce dall'elenco — l'ultima sua voce
// eliminata, o il filtro nascosto perché ne resta una sola — la scelta torna
// a «tutte», altrimenti la pagina resterebbe vuota senza dire perché.
watch(organizzazioni, (elenco) => {
    if (props.modelValue === null) return;
    if (!mostra.value || !elenco.some((o) => o.id === props.modelValue)) emit('update:modelValue', null);
});
</script>

<template>
    <div v-if="mostra" class="card filtro-org">
        <label for="filtro-organizzazione">Organizzazione</label>
        <select
            id="filtro-organizzazione"
            :value="modelValue ?? ''"
            @change="emit('update:modelValue', $event.target.value === '' ? null : Number($event.target.value))"
        >
            <option value="">Tutte ({{ voci.length }})</option>
            <option v-for="o in organizzazioni" :key="o.id" :value="o.id">{{ o.nome }}</option>
        </select>
    </div>
</template>

<style scoped>
.filtro-org {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 16px;
}

label {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #6b7683;
}

select { width: auto; }
</style>

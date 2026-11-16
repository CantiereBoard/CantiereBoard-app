<script setup>
import { ref } from 'vue';
import SchedaAnagrafica from './SchedaAnagrafica.vue';

/**
 * Una persona citata con @ dentro un testo: si tocca e si hanno i recapiti.
 *
 * Più evidente di un nome qualunque (`NomeAnagrafica`), e non per vezzo: chi
 * rilegge una nota cerca proprio le persone citate, e una citazione deve
 * staccarsi dalla frase quanto basta per trovarla con l'occhio.
 */
defineProps({
    tipo: { type: String, required: true },
    id: { type: Number, required: true },
    nome: { type: String, required: true },
});

const aperta = ref(false);
</script>

<template>
    <button type="button" class="citazione" :title="`Recapiti di ${nome}`" @click.stop="aperta = true">@{{ nome }}</button>
    <Teleport to="body">
        <SchedaAnagrafica v-if="aperta" :tipo="tipo" :id="id" :nome="nome" @close="aperta = false" />
    </Teleport>
</template>

<style scoped>
.citazione {
    display: inline;
    border: 0;
    margin: 0;
    padding: 0 3px;
    border-radius: 4px;
    background: #e7f0fb;
    color: var(--primary);
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}

.citazione:hover,
.citazione:focus-visible { background: #d3e3f6; }
</style>

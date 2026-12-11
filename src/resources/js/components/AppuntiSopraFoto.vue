<script setup>
import SegniFoto from './SegniFoto.vue';

/**
 * Gli appunti stesi sopra una foto che si guarda, senza toccarli.
 *
 * Va messo in un contenitore posizionato, sopra un'immagine che lo riempie:
 * il foglio ha le misure della foto, e si adatta come lei — `copri` per una
 * miniatura ritagliata (`object-fit: cover`), altrimenti intera.
 */
defineProps({
    // { larghezza, altezza, elementi }, come li salva AppuntiFoto.
    appunti: { type: Object, required: true },
    copri: { type: Boolean, default: false },
});
</script>

<template>
    <svg
        class="appunti-sopra"
        :viewBox="`0 0 ${appunti.larghezza} ${appunti.altezza}`"
        :preserveAspectRatio="copri ? 'xMidYMid slice' : 'xMidYMid meet'"
        aria-hidden="true"
    >
        <SegniFoto :elementi="appunti.elementi" :limite="appunti.larghezza" />
    </svg>
</template>

<style scoped>
.appunti-sopra { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; }
</style>

<script setup>
import { onMounted, onBeforeUnmount } from 'vue';

/**
 * Messaggio che compare sopra tutto il resto.
 *
 * Nasce da un difetto concreto: gli errori di validazione stavano in fondo al
 * modulo, e in un pannello che scorre finivano fuori vista proprio nel momento
 * in cui servivano. Un messaggio che l'utente può non vedere non è un
 * messaggio.
 */
const props = defineProps({
    testo: { type: String, required: true },
    tipo: { type: String, default: 'errore' },   // 'errore' | 'ok'
    // Gli errori restano finché non li si chiude: sparire da soli mentre uno
    // sta ancora leggendo è peggio che restare.
    durata: { type: Number, default: 0 },
});

const emit = defineEmits(['chiudi']);

let timer = null;

onMounted(() => {
    if (props.durata > 0) {
        timer = setTimeout(() => emit('chiudi'), props.durata);
    }
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="avviso-fluttuante" :class="tipo" role="alert" aria-live="assertive">
        <span class="icona">{{ tipo === 'ok' ? '✓' : '⚠' }}</span>
        <span class="testo">{{ testo }}</span>
        <button class="chiudi" aria-label="Chiudi" @click="emit('chiudi')">×</button>
    </div>
</template>

<style scoped>
.avviso-fluttuante {
    position: fixed;
    top: 18px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 100;   /* sopra il pannello laterale e le modali */

    display: flex;
    align-items: flex-start;
    gap: 10px;
    max-width: min(520px, calc(100vw - 32px));
    padding: 13px 16px;
    border-radius: 10px;
    box-shadow: 0 8px 28px rgba(15, 25, 40, .28);
    font-size: 14px;
    line-height: 1.45;
}

.avviso-fluttuante.errore {
    background: #fbe5e3;
    border: 1px solid #f0b6b0;
    color: #8f2118;
}

.avviso-fluttuante.ok {
    background: #e3f6ea;
    border: 1px solid #a8dcbd;
    color: #14713a;
}

.icona { flex: 0 0 auto; font-weight: 700; }
.testo { flex: 1; }

.chiudi {
    flex: 0 0 auto;
    background: none;
    border: 0;
    font-size: 20px;
    line-height: 1;
    color: inherit;
    opacity: .65;
    cursor: pointer;
    padding: 0 2px;
}

.chiudi:hover { opacity: 1; }
</style>

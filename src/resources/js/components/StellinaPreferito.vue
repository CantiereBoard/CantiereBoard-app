<script setup>
import { onMounted } from 'vue';
import { usaPreferiti } from '../lib/preferiti';

/**
 * La stellina di un cantiere preferito.
 *
 * Preferito vuol dire «ci torno ogni giorno»: la dashboard ne fa i collegamenti
 * rapidi. È una scelta personale — lo stesso cantiere è quello che uno apre
 * dieci volte al giorno e un altro guarda una volta al mese — e infatti sta
 * nelle preferenze di chi la mette.
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
    nome: { type: String, default: '' },
});

const { carica, preferito, commuta } = usaPreferiti();

onMounted(carica);
</script>

<template>
    <button
        type="button"
        class="stellina"
        :class="{ accesa: preferito(cantiereId) }"
        :aria-pressed="preferito(cantiereId)"
        :title="preferito(cantiereId)
            ? `Togli «${nome}» dai preferiti`
            : `Metti «${nome}» fra i preferiti: comparirà nei collegamenti rapidi della dashboard`"
        @click.stop="commuta(cantiereId)"
    >{{ preferito(cantiereId) ? '★' : '☆' }}</button>
</template>

<style scoped>
/* Spenta resta grigia e discreta: in un elenco di trenta righe trenta stelle
   gialle non indicherebbero più niente. */
.stellina {
    border: 0;
    background: transparent;
    color: #c3cad1;
    font-size: 1.15rem;
    line-height: 1;
    padding: 2px 4px;
    cursor: pointer;
}

.stellina:hover { color: var(--arancio-marchio); }
.stellina.accesa { color: var(--arancio-marchio); }
</style>

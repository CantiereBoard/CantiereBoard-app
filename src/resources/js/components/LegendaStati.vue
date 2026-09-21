<script setup>
import { STATI_DOCUMENTO, ORDINE_STATI, nomeStato } from '../lib/statiDocumento';
import StatoDot from './StatoDot.vue';

/**
 * Cosa vogliono dire i puntini.
 *
 * Serve perché sono cinque e due di loro — «in scadenza» e «scaduto» — sono la
 * stessa cosa a due momenti diversi: la differenza è tutta nel colore, e un
 * colore senza didascalia è un indovinello. Il passaggio al tooltip lo risolve
 * per chi ha il mouse, cioè non per chi guarda il cantiere dal telefono.
 *
 * È un componente e non un pezzo di HTML copiato nelle tre pagine che ne hanno
 * bisogno: una legenda che diverge da un'altra legenda è peggio di nessuna
 * legenda.
 */
defineProps({
    /** In riga sotto una tabella, o a colonna in una barra laterale. */
    colonna: { type: Boolean, default: false },
    /**
     * Quali voci mostrare, se non tutte.
     *
     * La dashboard personale elenca solo documenti mancanti, scaduti o in
     * scadenza: spiegarle lì anche «valido» e «facoltativo» vorrebbe dire descrivere
     * puntini che in quella pagina non compaiono, che è il modo di far saltare
     * la legenda a chi legge.
     */
    stati: { type: Array, default: () => ORDINE_STATI },
});
</script>

<template>
    <div class="legenda" :class="{ colonna }">
        <span v-for="stato in stati" :key="stato" class="voce" :title="STATI_DOCUMENTO[stato]?.spiegazione">
            <StatoDot :stato="stato" />
            <span>{{ nomeStato(stato) }}</span>
        </span>
    </div>
</template>

<style scoped>
.legenda {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 16px;
    font-size: .82rem;
    color: #6b7785;
}

.legenda.colonna { flex-direction: column; gap: 4px; }
.voce { display: inline-flex; align-items: center; gap: 5px; }
</style>

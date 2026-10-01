<script setup>
import { computed } from 'vue';
import Recapito from './Recapito.vue';

/**
 * I contatti di un'anagrafica nella cella stretta di un elenco.
 *
 * Prima erano una stringa — «info@tizio.it (+2)» — e quella stringa non si
 * poteva usare: per scrivere a quell'indirizzo bisognava selezionarlo con il
 * mouse e incollarlo nella posta. Adesso sono il primo indirizzo e il primo
 * numero, ognuno con le sue azioni, e il conteggio di quanti ne restano.
 *
 * Il primo di ciascuno e non tutti: la colonna è larga quanto è larga, e la
 * scheda dell'anagrafica — che si apre dal nome, in questa stessa riga — li
 * mostra per intero.
 */
const props = defineProps({
    /** L'anagrafica con `indirizzi_email` e `referenti`. */
    entita: { type: Object, default: null },
});

const email = computed(() => (props.entita?.indirizzi_email ?? [])[0]?.email ?? null);

const telefono = computed(() => (props.entita?.referenti ?? []).find((r) => r.telefono)?.telefono ?? null);

/** Quanti recapiti restano fuori dalla cella. */
const altri = computed(() => {
    const indirizzi = (props.entita?.indirizzi_email ?? []).length;
    const numeri = (props.entita?.referenti ?? []).filter((r) => r.telefono).length;
    const mostrati = (email.value ? 1 : 0) + (telefono.value ? 1 : 0);

    return Math.max(0, indirizzi + numeri - mostrati);
});
</script>

<template>
    <span v-if="!email && !telefono" class="muted">—</span>

    <span v-else class="riassunto">
        <span v-if="email" class="riga">
            <Recapito tipo="email" :valore="email" />
            <small v-if="altri && !telefono" class="muted">+{{ altri }}</small>
        </span>
        <span v-if="telefono" class="riga">
            <Recapito tipo="telefono" :valore="telefono" />
            <small v-if="altri" class="muted">+{{ altri }}</small>
        </span>
    </span>
</template>

<style scoped>
/* In colonna e non in fila: in una cella stretta un indirizzo lungo e un numero
   accanto si spezzerebbero a metà parola. */
.riassunto { display: inline-flex; flex-direction: column; align-items: flex-start; gap: 2px; }

/* Il «+2» sta in fondo all'ultima riga e non per conto suo: da solo sembrava
   un terzo recapito. */
.riga { display: inline-flex; align-items: center; gap: 5px; }
</style>

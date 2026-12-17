<script setup>
import { computed } from 'vue';
import { spezzaConLink } from '../lib/collegamenti';
import Citazione from './Citazione.vue';

/**
 * Un testo scritto da qualcuno, con gli indirizzi resi cliccabili.
 *
 * Il testo passa da `spezzaConLink` e finisce nel template a pezzi: a stamparlo
 * è Vue, che lo esce come qualunque interpolazione. Nessun `v-html` — il testo
 * lo scrivono le persone, e una cosa da fare non deve poter eseguire codice nel
 * browser di un collega.
 *
 * Il collegamento si apre in una scheda nuova: chi tocca un indirizzo dentro
 * una lista di lavoro non vuole perdere il posto in cui stava. La mail e il
 * telefono no — `mailto:` e `tel:` non aprono una pagina, e la scheda vuota
 * resterebbe lì aperta.
 */
const props = defineProps({
    testo: { type: String, default: '' },
});

const pezzi = computed(() => spezzaConLink(props.testo).map((pezzo) => ({
    ...pezzo,
    schedaNuova: pezzo.href !== null && !/^(mailto|tel):/.test(pezzo.href),
})));
</script>

<template>
    <!-- Tutto su una riga: uno spazio fra i tag diventerebbe uno spazio nel
         testo, e un indirizzo si staccherebbe dalla parola che lo precede. -->
    <span
        class="con-link"
    ><template v-for="(pezzo, i) in pezzi" :key="i"><a
        v-if="pezzo.href"
        :href="pezzo.href"
        :target="pezzo.schedaNuova ? '_blank' : null"
        :rel="pezzo.schedaNuova ? 'noopener noreferrer' : null"
        @click.stop
    >{{ pezzo.testo }}</a><Citazione
        v-else-if="pezzo.citazione" v-bind="pezzo.citazione"
    /><template v-else>{{ pezzo.testo }}</template></template></span>
</template>

<style scoped>
/* Sottolineato, a differenza dei collegamenti del menu: qui sta in mezzo a una
   frase, e senza sottolineatura si distingue solo per il colore — cioè non si
   distingue per chi quel colore non lo vede.

   E va a capo dove capita invece di allargare la riga: in un elenco stretto —
   il telefono, il riquadro della dashboard — un indirizzo lungo sfonderebbe. */
.con-link a {
    color: var(--primary);
    text-decoration: underline;
    overflow-wrap: anywhere;
}
</style>

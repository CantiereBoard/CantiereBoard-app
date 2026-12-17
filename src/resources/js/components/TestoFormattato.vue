<script setup>
import { computed, h } from 'vue';
import { blocchiFormattati } from '../lib/formattazione';
import Citazione from './Citazione.vue';

/**
 * Una nota con la sua formattazione semplice: titoli, grassetto, corsivo,
 * elenchi e indirizzi cliccabili.
 *
 * Come `TestoConLink`, niente `v-html`: il testo arriva già spezzato da
 * `blocchiFormattati` e a stamparlo è Vue, pezzo per pezzo. Una nota la può
 * scrivere chiunque veda il cantiere, e non deve poter eseguire codice nel
 * browser di un collega.
 */
const props = defineProps({
    testo: { type: String, default: '' },
});

const blocchi = computed(() => blocchiFormattati(props.testo));

/**
 * Un pezzo di riga. È una funzione di render e non un template perché
 * grassetto e corsivo si avvolgono uno sull'altro, e in un template ogni
 * combinazione andrebbe scritta a mano — con gli spazi fra i tag che
 * diventano spazi nel testo.
 */
const Pezzo = (p) => {
    const pezzo = p.pezzo;
    const schedaNuova = pezzo.href !== null && !/^(mailto|tel):/.test(pezzo.href);

    let nodo = pezzo.citazione ? h(Citazione, { ...pezzo.citazione }) : pezzo.href
        ? h('a', {
            href: pezzo.href,
            target: schedaNuova ? '_blank' : null,
            rel: schedaNuova ? 'noopener noreferrer' : null,
            onClick: (e) => e.stopPropagation(),
        }, pezzo.testo)
        : pezzo.testo;

    if (pezzo.corsivo) nodo = h('em', null, nodo);
    if (pezzo.grassetto) nodo = h('strong', null, nodo);

    return nodo;
};

Pezzo.props = ['pezzo'];
</script>

<template>
    <div class="testo-formattato">
        <template v-for="(blocco, b) in blocchi" :key="b">
            <!-- `#` diventa un h4: dentro una scheda che ha già i suoi titoli, una
                 nota non deve gridare più forte della pagina che la contiene. -->
            <component
                :is="`h${blocco.livello + 3}`"
                v-if="blocco.tipo === 'titolo'"
                class="titolo"
            ><Pezzo v-for="(pezzo, i) in blocco.righe[0]" :key="i" :pezzo="pezzo" /></component>

            <p v-else-if="blocco.tipo === 'paragrafo'"><template
                v-for="(riga, r) in blocco.righe" :key="r"
            ><br v-if="r > 0" /><Pezzo v-for="(pezzo, i) in riga" :key="i" :pezzo="pezzo" /></template></p>

            <component
                :is="blocco.tipo === 'numerato' ? 'ol' : 'ul'"
                v-else
                :start="blocco.tipo === 'numerato' ? blocco.da : null"
            >
                <li v-for="(voce, v) in blocco.voci" :key="v"><Pezzo
                    v-for="(pezzo, i) in voce" :key="i" :pezzo="pezzo"
                /></li>
            </component>
        </template>
    </div>
</template>

<style scoped>
/* Gli a capo li mettono i <br>: con `pre-line` ereditato da chi ospita il
   testo, gli spazi del template diventerebbero righe vuote. */
.testo-formattato { white-space: normal; }

/* Paragrafi ed elenchi stretti: è un appunto, non un documento. Il primo e
   l'ultimo non aggiungono margine, così la nota occupa lo stesso spazio di
   quando era testo semplice. */
.testo-formattato p,
.testo-formattato ul,
.testo-formattato ol { margin: 0 0 6px; }

.testo-formattato ul,
.testo-formattato ol { padding-left: 22px; }

/* Titoli appena più grandi del testo: separano i pezzi di una nota lunga,
   non la trasformano in un documento. */
.testo-formattato .titolo { margin: 10px 0 4px; line-height: 1.3; font-weight: 700; }
.testo-formattato h4.titolo { font-size: 1.2em; }
.testo-formattato h5.titolo { font-size: 1.08em; }
.testo-formattato h6.titolo { font-size: 1em; }
.testo-formattato > .titolo:first-child { margin-top: 0; }

.testo-formattato > :last-child { margin-bottom: 0; }

.testo-formattato a {
    color: var(--primary);
    text-decoration: underline;
    overflow-wrap: anywhere;
}
</style>

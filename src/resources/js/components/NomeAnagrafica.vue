<script setup>
import { ref, computed } from 'vue';
import SchedaAnagrafica from './SchedaAnagrafica.vue';

/**
 * Il nome di un'impresa, di un artigiano o di un tecnico, cliccabile.
 *
 * Ovunque compaia uno di quei nomi, chi legge ha la stessa domanda dopo:
 * «e adesso chi chiamo?». Questo componente rende il nome un punto di
 * partenza invece che una parola morta, e apre la scheda con i recapiti
 * senza far cambiare pagina.
 *
 * ## Due accortezze che sembrano dettagli
 *
 * **`@click.stop`**: quasi sempre il nome sta dentro qualcosa di già
 * cliccabile — una riga di tabella che apre il cantiere, una barra del Gantt
 * che apre la lavorazione. Senza fermare l'evento, un clic farebbe due cose
 * insieme, e quella che si vede è l'altra.
 *
 * **Il modale sta dentro un `Teleport`**: il nome vive spesso dentro una
 * tabella con `overflow` o dentro un altro modale, e un riquadro disegnato lì
 * finirebbe tagliato o sotto. Appeso al `body` sta sopra e intero.
 *
 * Senza `id` — succede con le figure del cantiere scritte a mano, prima che
 * l'anagrafica dei tecnici esistesse — il nome resta testo semplice: non c'è
 * nessuna scheda da aprire, e un bottone che non fa niente è peggio.
 */
const props = defineProps({
    tipo: { type: String, default: null }, // impresa | artigiano | tecnico
    id: { type: [String, Number], default: null },
    nome: { type: String, default: '' },
    /** Il pallino del colore davanti al nome, come nel Gantt. */
    colore: { type: String, default: null },
    /**
     * Solo il segno, senza il nome.
     *
     * Serve dove il nome è già il bersaglio di un'altra azione e non si può
     * togliergliela: la spunta «presente in cantiere» di un verbale, per
     * esempio, dove cliccare il nome significa spuntare. Lì la scheda si apre
     * da un segno accanto, che è l'unico modo di avere due azioni senza che
     * una rubi l'altra.
     */
    icona: { type: Boolean, default: false },
});

const aperta = ref(false);

// Solo le anagrafiche hanno una scheda. Un'impresa da definire (`da_definire`)
// è un nome provvisorio del programma lavori: nessuno da chiamare, ancora.
const ANAGRAFICHE = ['impresa', 'artigiano', 'tecnico'];

const apribile = computed(() => ANAGRAFICHE.includes(props.tipo) && !!props.id && !!props.nome);
</script>

<template>
    <button
        v-if="apribile && icona"
        type="button"
        class="segno"
        :title="`Scheda e recapiti di ${nome}`"
        :aria-label="`Scheda e recapiti di ${nome}`"
        @click.stop="aperta = true"
    >ⓘ</button>

    <button
        v-else-if="apribile"
        type="button"
        class="nome-anagrafica"
        :title="`Scheda e recapiti di ${nome}`"
        @click.stop="aperta = true"
    >
        <span v-if="colore" class="pallino" :style="{ background: colore }"></span>{{ nome }}
    </button>

    <span v-else-if="!icona"><span v-if="colore" class="pallino" :style="{ background: colore }"></span>{{ nome }}</span>

    <Teleport to="body">
        <SchedaAnagrafica
            v-if="aperta"
            :tipo="tipo"
            :id="id"
            :nome="nome"
            @close="aperta = false"
        />
    </Teleport>
</template>

<style scoped>
/* La variante a sola icona: piccola e grigia, si fa trovare senza pesare in
   una riga che ha già una casella e un nome. */
.segno {
    border: 0;
    background: none;
    padding: 0 2px;
    font-size: 13px;
    line-height: 1;
    color: #9aa3ad;
    cursor: pointer;
}

.segno:hover,
.segno:focus-visible { color: var(--primary); }

/* Si vede che si può aprire, ma non urla: questi nomi compaiono a decine in
   una tabella, e un elenco tutto blu e sottolineato diventa illeggibile. Il
   segno arriva al passaggio del mouse, come per i collegamenti interni. */
.nome-anagrafica {
    display: inline;
    border: 0;
    background: none;
    padding: 0;
    margin: 0;
    font: inherit;
    color: inherit;
    text-align: left;
    cursor: pointer;
    border-bottom: 1px dotted #b9c2cb;
}

.nome-anagrafica:hover,
.nome-anagrafica:focus-visible {
    color: var(--primary);
    border-bottom-color: var(--primary);
}

.pallino {
    display: inline-block;
    width: 9px;
    height: 9px;
    margin-right: 5px;
    border-radius: 50%;
    vertical-align: baseline;
}
</style>

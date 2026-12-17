<script setup>
import { ref, computed } from 'vue';

/**
 * La scelta dei livelli che chi riceve un link può accendere e spegnere.
 *
 * Un elenco di caselle, con il colore del livello accanto al nome come nel
 * pannello dei livelli: è così che chi condivide li riconosce. Sopra una
 * dozzina compare il filtro, perché una tavola di cantiere ne ha anche
 * duecento e lo scorrimento da solo non basta.
 *
 * Il valore è l'elenco dei nomi, nell'ordine dei livelli: è anche l'ordine in
 * cui chi riceve vede i pulsanti.
 *
 * Sotto ogni livello scelto c'è il nome con cui lo vedrà chi riceve il link
 * (`etichette`, livello → nome): «A-ARRD-FURN» è un nome per chi l'ha
 * disegnato e un codice per l'impresa in cantiere. Vuoto, resta quello del
 * livello.
 */
const props = defineProps({
    livelli: { type: Array, required: true },
    modelValue: { type: Array, default: () => [] },
    massimo: { type: Number, default: 20 },
    etichette: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['update:modelValue', 'update:etichette']);

function rinomina(nome, testo) {
    emit('update:etichette', { ...props.etichette, [nome]: testo });
}

const filtro = ref('');

const scelti = computed(() => new Set(props.modelValue));

const visibili = computed(() => {
    const cerca = filtro.value.trim().toLocaleLowerCase('it');

    return cerca
        ? props.livelli.filter((l) => l.etichetta.toLocaleLowerCase('it').includes(cerca))
        : props.livelli;
});

/**
 * Livelli scelti che questa versione della tavola non ha: restano nel link —
 * la versione che il link mostra può essere un'altra — ma si dicono, perché
 * in questo elenco non si vedono.
 */
const assenti = computed(() => {
    const presenti = new Set(props.livelli.map((l) => l.nome));

    return props.modelValue.filter((n) => !presenti.has(n));
});

function commuta(nome) {
    const nuovi = new Set(props.modelValue);

    if (nuovi.has(nome)) nuovi.delete(nome);
    else if (nuovi.size < props.massimo) nuovi.add(nome);

    // Nell'ordine dei livelli, con in coda quelli che questa versione non ha.
    emit('update:modelValue', [
        ...props.livelli.map((l) => l.nome).filter((n) => nuovi.has(n)),
        ...assenti.value.filter((n) => nuovi.has(n)),
    ]);
}

function togliAssenti() {
    const via = new Set(assenti.value);

    emit('update:modelValue', props.modelValue.filter((n) => !via.has(n)));
}
</script>

<template>
    <div class="scelta-interruttori">
        <div class="testa">
            <span class="muted">{{ modelValue.length }} di {{ massimo }} al massimo</span>
            <button v-if="modelValue.length" type="button" class="btn btn-light btn-sm"
                    @click="emit('update:modelValue', [])">Nessuno</button>
        </div>

        <input v-if="livelli.length > 12" v-model="filtro" type="search" class="filtro"
               placeholder="Cerca un livello" aria-label="Cerca un livello" />

        <ul class="elenco">
            <li v-for="l in visibili" :key="l.nome">
                <label :class="{ pieno: !scelti.has(l.nome) && modelValue.length >= massimo }">
                    <input type="checkbox" :checked="scelti.has(l.nome)"
                           :disabled="!scelti.has(l.nome) && modelValue.length >= massimo"
                           @change="commuta(l.nome)" />
                    <span class="pallino" :style="{ background: l.colore }"></span>
                    <span class="nome">{{ l.etichetta }}</span>
                    <small v-if="!l.acceso" class="muted">spento</small>
                </label>
                <input v-if="scelti.has(l.nome)" class="rinomina" :value="etichette[l.nome] ?? ''"
                       maxlength="40" :placeholder="`Nome sul pulsante: ${l.etichetta}`"
                       :aria-label="`Nome con cui si vede il livello ${l.etichetta}`"
                       @input="rinomina(l.nome, $event.target.value)" @keydown.enter.prevent />
            </li>
            <li v-if="!visibili.length" class="muted vuoto">Nessun livello con questo nome.</li>
        </ul>

        <p v-if="assenti.length" class="muted assenti">
            {{ assenti.length === 1 ? 'Un livello scelto non c\'è' : `${assenti.length} livelli scelti non ci sono` }}
            in questa versione: {{ assenti.join(', ') }}.
            <button type="button" class="btn btn-light btn-sm" @click="togliAssenti">Toglili</button>
        </p>
    </div>
</template>

<style scoped>
.scelta-interruttori { display: flex; flex-direction: column; gap: 6px; width: 100%; }
.testa { display: flex; align-items: center; justify-content: space-between; font-size: .8rem; }
.filtro { width: 100%; }
.elenco {
    list-style: none;
    margin: 0;
    padding: 4px;
    max-height: 200px;
    overflow-y: auto;
    border: 1px solid var(--border);
    border-radius: 6px;
}
/* Etichette e caselle hanno uno stile globale da modulo (blocco, larghe
   quanto la riga): qui sono righe di un elenco. */
.elenco label { display: flex; align-items: center; gap: 6px; padding: 3px 4px; margin: 0; cursor: pointer; font-size: .86rem; font-weight: 400; color: inherit; }
.elenco input { flex: none; width: auto; margin: 0; padding: 0; }
.elenco .rinomina { display: block; width: calc(100% - 26px); margin: 0 0 4px 26px; padding: 3px 7px; font-size: .82rem; }
.elenco label.pieno { opacity: .5; cursor: default; }
.pallino { flex: none; width: 10px; height: 10px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .25); }
.nome { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.vuoto { padding: 4px; font-size: .85rem; }
.assenti { font-size: .8rem; margin: 0; }
</style>

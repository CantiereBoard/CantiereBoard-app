<script setup>
import { ref, computed } from 'vue';

/**
 * La scelta dei livelli di un link: quali vede chi lo riceve, e quali di
 * questi può accendere e spegnere da sé.
 *
 * Due caselle per livello, con il colore del livello accanto al nome come nel
 * pannello dei livelli: è così che chi condivide li riconosce. La prima è la
 * visibilità (`accesi`, i nomi dei livelli che il link mostra), la seconda il
 * pulsante (`modelValue`, gli interruttori). Il pulsante si mette solo su un
 * livello visibile, e spegnere un livello toglie anche il suo pulsante:
 * un livello nascosto da chi manda il link resta nascosto. Un interruttore su
 * un livello spento, di un link fatto prima che le due cose si separassero,
 * resta finché non lo si toglie.
 *
 * Sopra una dozzina compare il filtro, perché una tavola di cantiere ne ha
 * anche duecento e lo scorrimento da solo non basta.
 *
 * Gli interruttori sono in ordine di livello: è anche l'ordine in cui chi
 * riceve vede i pulsanti.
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
    accesi: { type: Array, required: true },
});

const emit = defineEmits(['update:modelValue', 'update:etichette', 'update:accesi']);

const visibili = computed(() => new Set(props.accesi));

/** Fra i livelli di questa versione: `accesi` può nominarne di altre. */
const quantiVisibili = computed(() => props.livelli.filter((l) => visibili.value.has(l.nome)).length);

function commutaVisibile(nome) {
    if (visibili.value.has(nome)) {
        emit('update:accesi', props.accesi.filter((n) => n !== nome));
        // Un livello nascosto non ha pulsante: lo accenderebbe chi riceve.
        if (scelti.value.has(nome)) emit('update:modelValue', props.modelValue.filter((n) => n !== nome));
    } else {
        emit('update:accesi', [...props.accesi, nome]);
    }
}

function tuttiVisibili(si) {
    const nomi = new Set(filtrati.value.map((l) => l.nome));

    if (si) {
        emit('update:accesi', [...new Set([...props.accesi, ...nomi])]);
    } else {
        emit('update:accesi', props.accesi.filter((n) => !nomi.has(n)));
        emit('update:modelValue', props.modelValue.filter((n) => !nomi.has(n)));
    }
}

function rinomina(nome, testo) {
    emit('update:etichette', { ...props.etichette, [nome]: testo });
}

const filtro = ref('');

const scelti = computed(() => new Set(props.modelValue));

const filtrati = computed(() => {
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
            <span class="muted">{{ quantiVisibili }} di {{ livelli.length }} visibili · pulsanti {{ modelValue.length }} di {{ massimo }} al massimo</span>
            <span class="comandi">
                <button type="button" class="btn btn-light btn-sm" @click="tuttiVisibili(true)">Mostra tutti</button>
                <button type="button" class="btn btn-light btn-sm" @click="tuttiVisibili(false)">Nascondi tutti</button>
                <button v-if="modelValue.length" type="button" class="btn btn-light btn-sm"
                        @click="emit('update:modelValue', [])">Nessun pulsante</button>
            </span>
        </div>

        <input v-if="livelli.length > 12" v-model="filtro" type="search" class="filtro"
               placeholder="Cerca un livello" aria-label="Cerca un livello" />

        <ul class="elenco">
            <li class="intestazione muted" aria-hidden="true">
                <span class="colonna">Vede</span><span class="colonna">Pulsante</span>
            </li>
            <li v-for="l in filtrati" :key="l.nome">
                <div class="riga">
                    <span class="colonna">
                        <input type="checkbox" :checked="visibili.has(l.nome)"
                               :aria-label="`Chi riceve il link vede il livello ${l.etichetta}`"
                               @change="commutaVisibile(l.nome)" />
                    </span>
                    <span class="colonna" :class="{ pieno: !scelti.has(l.nome) && (!visibili.has(l.nome) || modelValue.length >= massimo) }">
                        <input type="checkbox" :checked="scelti.has(l.nome)"
                               :disabled="!scelti.has(l.nome) && (!visibili.has(l.nome) || modelValue.length >= massimo)"
                               :title="!visibili.has(l.nome) && !scelti.has(l.nome) ? 'Prima rendilo visibile' : 'Un pulsante per accenderlo e spegnerlo'"
                               :aria-label="`Pulsante per accendere e spegnere il livello ${l.etichetta}`"
                               @change="commuta(l.nome)" />
                    </span>
                    <span class="pallino" :style="{ background: l.colore }"></span>
                    <span class="nome" :class="{ nascosto: !visibili.has(l.nome) }">{{ l.etichetta }}</span>
                </div>
                <input v-if="scelti.has(l.nome)" class="rinomina" :value="etichette[l.nome] ?? ''"
                       maxlength="40" :placeholder="`Nome sul pulsante: ${l.etichetta}`"
                       :aria-label="`Nome con cui si vede il livello ${l.etichetta}`"
                       @input="rinomina(l.nome, $event.target.value)" @keydown.enter.prevent />
            </li>
            <li v-if="!filtrati.length" class="muted vuoto">Nessun livello con questo nome.</li>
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
.testa { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 4px; font-size: .8rem; }
.comandi { display: flex; gap: 4px; flex-wrap: wrap; }
.filtro { width: 100%; }
.elenco {
    list-style: none;
    margin: 0;
    padding: 4px;
    max-height: 260px;
    overflow-y: auto;
    border: 1px solid var(--border);
    border-radius: 6px;
}
/* Le caselle hanno uno stile globale da modulo (blocco, larghe quanto la
   riga): qui sono colonne di un elenco. */
.riga, .intestazione { display: flex; align-items: center; gap: 6px; padding: 3px 4px; font-size: .86rem; }
.intestazione { font-size: .72rem; padding-bottom: 0; }
.colonna { flex: none; width: 52px; display: flex; justify-content: center; }
.elenco input[type="checkbox"] { flex: none; width: auto; margin: 0; padding: 0; cursor: pointer; }
.elenco .rinomina { display: block; width: calc(100% - 132px); margin: 0 0 4px 132px; padding: 3px 7px; font-size: .82rem; }
.pieno { opacity: .4; }
.pieno input[type="checkbox"] { cursor: default; }
.nascosto { opacity: .55; }
.pallino { flex: none; width: 10px; height: 10px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .25); }
.nome { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.vuoto { padding: 4px; font-size: .85rem; }
.assenti { font-size: .8rem; margin: 0; }
</style>

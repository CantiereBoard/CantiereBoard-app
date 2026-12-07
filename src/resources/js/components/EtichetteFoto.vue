<script setup>
import { computed, nextTick, ref, watch } from 'vue';

/**
 * Le etichette di una foto: si leggono come pastiglie, si cambiano scrivendo.
 *
 * Parole libere, non un elenco dello studio: le foto si etichettano sul posto,
 * col telefono, e chiedere prima a un amministratore di creare «getto pilastri»
 * vorrebbe dire non etichettarle. Per non riempirsi di sinonimi e di errori di
 * battitura c'è l'elenco di quelle già usate nel cantiere, che compare sotto
 * il campo mentre si scrive.
 *
 * L'elenco è nostro e non un <datalist>: Firefox per Android il datalist non
 * lo mostra affatto, Chrome per telefono lo nasconde sopra la tastiera, e
 * tutti e due cercano solo dall'inizio della parola — «pilastri» non
 * troverebbe «getto pilastri».
 *
 * Il server le mette in minuscolo e toglie i doppioni: qui si fa lo stesso,
 * così quello che si vede prima di salvare è quello che resta.
 */
const props = defineProps({
    etichette: { type: Array, default: () => [] },
    modificabili: { type: Boolean, default: false },
    // Aperte per scrivere fin da subito, senza il pulsante ✎: è il caso delle
    // foto che si stanno per caricare.
    aperte: { type: Boolean, default: false },
    suggerimenti: { type: Array, default: () => [] },
});

const emit = defineEmits(['cambiate']);

const inModifica = ref(props.aperte);
const testo = ref('');
const elencoAperto = ref(false);
const evidenziato = ref(-1);

watch(() => props.aperte, (v) => { if (v) inModifica.value = true; });

function pulisci(parola) {
    return parola.trim().replace(/\s+/g, ' ').toLowerCase();
}

/**
 * Quelle che fanno al caso di quello che si sta scrivendo: prima chi comincia
 * così, poi chi lo contiene altrove. A campo vuoto le prime dell'elenco, per
 * vedere che parole si usano già. Quelle già messe non si ripropongono.
 */
const proposte = computed(() => {
    const cercato = pulisci(testo.value.split(',').pop() ?? '');
    const libere = [...new Set(props.suggerimenti.map(pulisci))]
        .filter((s) => s && !props.etichette.includes(s) && s !== cercato);

    if (!cercato) return libere.slice(0, 8);

    const dallInizio = libere.filter((s) => s.startsWith(cercato));
    const dentro = libere.filter((s) => !s.startsWith(cercato) && s.includes(cercato));

    return [...dallInizio, ...dentro].slice(0, 8);
});

watch(proposte, () => { evidenziato.value = -1; });

function aggiungi() {
    const nuove = testo.value.split(',').map(pulisci).filter(Boolean);

    testo.value = '';

    if (!nuove.length) return;

    emit('cambiate', [...new Set([...props.etichette, ...nuove])]);
}

/** Una proposta scelta: prende il posto di quello che si stava scrivendo. */
function scegli(proposta) {
    const prima = testo.value.split(',').slice(0, -1);
    testo.value = [...prima, proposta].join(',');
    aggiungi();
    elencoAperto.value = true;
    campo.value?.focus();
}

function tasto(e) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!proposte.value.length) return;
        e.preventDefault();
        elencoAperto.value = true;
        // Si gira fra «nessuna» (-1) e le proposte, in tondo.
        const posti = proposte.value.length + 1;
        const passo = e.key === 'ArrowDown' ? 1 : -1;
        evidenziato.value = ((evidenziato.value + 1 + passo + posti) % posti) - 1;
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (elencoAperto.value && evidenziato.value >= 0) scegli(proposte.value[evidenziato.value]);
        else aggiungi();
    } else if (e.key === ',') {
        e.preventDefault();
        aggiungi();
    } else if (e.key === 'Escape') {
        elencoAperto.value = false;
    }
}

function togli(etichetta) {
    if (!confirm(`Togliere l'etichetta «${etichetta}» dalla foto?`)) return;
    emit('cambiate', props.etichette.filter((e) => e !== etichetta));
}

const campo = ref(null);

async function apri() {
    inModifica.value = true;
    await nextTick();
    campo.value?.focus();
}

function chiudi() {
    elencoAperto.value = false;
    aggiungi();

    if (!props.aperte) inModifica.value = false;
}
</script>

<template>
    <div class="etichette-foto">
        <span v-for="e in etichette" :key="e" class="pastiglia">
            {{ e }}
            <button v-if="modificabili && inModifica" type="button" title="Togli" @click="togli(e)">×</button>
        </span>

        <template v-if="modificabili">
            <template v-if="inModifica">
                <span class="campo">
                    <input
                        ref="campo"
                        v-model="testo"
                        type="text"
                        maxlength="120"
                        autocomplete="off"
                        autocapitalize="none"
                        role="combobox"
                        aria-autocomplete="list"
                        :aria-expanded="elencoAperto && proposte.length > 0"
                        placeholder="etichetta, invio"
                        @focus="elencoAperto = true"
                        @input="elencoAperto = true"
                        @keydown="tasto"
                        @blur="chiudi"
                    />
                    <!-- mousedown.prevent: il tocco non deve togliere il fuoco al
                         campo, se no la blur salverebbe il testo a metà. -->
                    <ul v-if="elencoAperto && proposte.length" class="proposte" role="listbox">
                        <li
                            v-for="(p, i) in proposte"
                            :key="p"
                            role="option"
                            :aria-selected="i === evidenziato"
                            :class="{ evidenziata: i === evidenziato }"
                            @mousedown.prevent
                            @click="scegli(p)"
                        >{{ p }}</li>
                    </ul>
                </span>
            </template>
            <button v-else type="button" class="modifica" title="Cambia le etichette" @click="apri">
                {{ etichette.length ? '✎' : '+ etichetta' }}
            </button>
        </template>
    </div>
</template>

<style scoped>
.etichette-foto { display: flex; flex-wrap: wrap; gap: 4px; align-items: center; }
.pastiglia {
    display: inline-flex; align-items: center; gap: 3px;
    background: #eef1f5; color: #44505d; border-radius: 999px;
    padding: 1px 8px; font-size: 11.5px; line-height: 1.6;
}
.pastiglia button { border: 0; background: none; padding: 0; cursor: pointer; color: inherit; font-size: 13px; line-height: 1; }
.campo { position: relative; display: inline-block; }
input { width: 9em; padding: 2px 6px; font-size: 12px; min-height: 0; }
.proposte {
    position: absolute; top: 100%; left: 0; z-index: 30;
    min-width: 100%; max-width: 18em; margin: 2px 0 0; padding: 3px 0;
    list-style: none; background: #fff; border: 1px solid #d5dbe2; border-radius: 6px;
    box-shadow: 0 4px 12px rgba(0, 0, 0, .12);
}
.proposte li {
    padding: 6px 10px; font-size: 13px; cursor: pointer;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.proposte li:hover, .proposte li.evidenziata { background: #eef1f5; }
.modifica { border: 0; background: none; color: var(--blu, #2a6fb0); cursor: pointer; font-size: 12px; padding: 0 2px; }
</style>

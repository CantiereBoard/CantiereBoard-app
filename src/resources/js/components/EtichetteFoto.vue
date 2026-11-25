<script setup>
import { nextTick, ref, watch } from 'vue';

/**
 * Le etichette di una foto: si leggono come pastiglie, si cambiano scrivendo.
 *
 * Parole libere, non un elenco dello studio: le foto si etichettano sul posto,
 * col telefono, e chiedere prima a un amministratore di creare «getto pilastri»
 * vorrebbe dire non etichettarle. Per non riempirsi di sinonimi c'è l'elenco
 * di quelle già usate nel cantiere, che compare mentre si scrive.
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
const elencoId = `etichette-${Math.random().toString(36).slice(2, 9)}`;

watch(() => props.aperte, (v) => { if (v) inModifica.value = true; });

function pulisci(parola) {
    return parola.trim().replace(/\s+/g, ' ').toLowerCase();
}

function aggiungi() {
    const nuove = testo.value.split(',').map(pulisci).filter(Boolean);

    testo.value = '';

    if (!nuove.length) return;

    emit('cambiate', [...new Set([...props.etichette, ...nuove])]);
}

function togli(etichetta) {
    emit('cambiate', props.etichette.filter((e) => e !== etichetta));
}

const campo = ref(null);

async function apri() {
    inModifica.value = true;
    await nextTick();
    campo.value?.focus();
}

function chiudi() {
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
                <input
                    ref="campo"
                    v-model="testo"
                    type="text"
                    maxlength="120"
                    :list="elencoId"
                    placeholder="etichetta, invio"
                    @keydown.enter.prevent="aggiungi"
                    @keydown="(e) => { if (e.key === ',') { e.preventDefault(); aggiungi(); } }"
                    @blur="chiudi"
                />
                <datalist :id="elencoId">
                    <option v-for="s in suggerimenti" :key="s" :value="s" />
                </datalist>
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
input { width: 9em; padding: 2px 6px; font-size: 12px; min-height: 0; }
.modifica { border: 0; background: none; color: var(--blu, #2a6fb0); cursor: pointer; font-size: 12px; padding: 0 2px; }
</style>

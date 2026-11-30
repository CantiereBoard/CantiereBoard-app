<script setup>
import { ref, watch } from 'vue';

/**
 * Un importo in euro scritto come lo si legge: 1.250.000,50.
 *
 * Mentre si scrive le cifre si raggruppano a tre a tre col punto e la virgola
 * separa i centesimi; il valore che esce è un numero (o null se il campo è
 * vuoto), com'è salvato. Il punto del tastierino numerico vale come virgola,
 * perché è lì che la mano lo cerca per i decimali.
 */
const props = defineProps({
    modelValue: { type: [Number, String], default: null },
    id: { type: String, default: undefined },
    placeholder: { type: String, default: '0,00' },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const testo = ref('');

/** Raggruppa la parte intera a tre cifre col punto. */
function raggruppa(intera) {
    return intera.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

/** Dal numero salvato a quello che si mostra: i centesimi solo se ci sono. */
function mostra(valore) {
    if (valore === null || valore === undefined || valore === '') return '';
    const n = Number(valore);
    if (!Number.isFinite(n)) return '';
    const [intera, decimali] = n.toFixed(2).split('.');
    return raggruppa(intera) + (decimali === '00' ? '' : `,${decimali}`);
}

/** Da quello che si è scritto al numero, o null se non c'è niente. */
function valore(t) {
    const pulito = t.replace(/\./g, '').replace(',', '.');
    if (pulito === '' || pulito === '.') return null;
    const n = Number(pulito);
    return Number.isFinite(n) ? n : null;
}

/** Tiene cifre e una sola virgola, al più due decimali, senza zeri in testa. */
function normalizza(t) {
    let [intera, ...resto] = t.replace(/[^\d,]/g, '').split(',');
    const haVirgola = resto.length > 0;
    const decimali = resto.join('').slice(0, 2);
    intera = intera.replace(/^0+(?=\d)/, '');
    if (intera === '' && haVirgola) intera = '0';
    return raggruppa(intera) + (haVirgola ? `,${decimali}` : '');
}

testo.value = mostra(props.modelValue);

watch(() => props.modelValue, (nuovo) => {
    if (valore(testo.value) !== (nuovo === '' || nuovo === null || nuovo === undefined ? null : Number(nuovo))) {
        testo.value = mostra(nuovo);
    }
});

function scrivi(e) {
    const campo = e.target;
    const prima = campo.value;
    const cursore = campo.selectionStart ?? prima.length;
    // Quante cifre e virgole stanno prima del cursore: dopo la riformattazione
    // il cursore va rimesso dopo lo stesso numero di caratteri che contano.
    const contano = prima.slice(0, cursore).replace(/[^\d,]/g, '').length;

    const nuovo = normalizza(prima);
    testo.value = nuovo;
    campo.value = nuovo;

    let pos = 0;
    for (let visti = 0; pos < nuovo.length && visti < contano; pos++) {
        if (/[\d,]/.test(nuovo[pos])) visti++;
    }
    campo.setSelectionRange(pos, pos);

    emit('update:modelValue', valore(nuovo));
}

function tasto(e) {
    if (e.code !== 'NumpadDecimal' && e.key !== '.') return;
    // Il punto lo mette il campo da solo: chi lo batte vuole i decimali.
    e.preventDefault();
    const campo = e.target;
    if (campo.value.includes(',')) return;
    const inizio = campo.selectionStart ?? campo.value.length;
    const fine = campo.selectionEnd ?? inizio;
    campo.value = campo.value.slice(0, inizio) + ',' + campo.value.slice(fine);
    campo.setSelectionRange(inizio + 1, inizio + 1);
    scrivi(e);
}

/** Uscendo dal campo, i centesimi si completano: «12,5» diventa «12,50». */
function esci() {
    testo.value = mostra(valore(testo.value));
}
</script>

<template>
    <input
        :id="id"
        :value="testo"
        type="text"
        inputmode="decimal"
        autocomplete="off"
        class="campo-euro"
        :placeholder="placeholder"
        :disabled="disabled"
        @input="scrivi"
        @keydown="tasto"
        @blur="esci"
    />
</template>

<style scoped>
.campo-euro { text-align: right; font-variant-numeric: tabular-nums; }
</style>

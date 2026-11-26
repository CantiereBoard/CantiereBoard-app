<script setup>
import { ref, watch } from 'vue';

/**
 * Una quota di spazio: un numero e la sua unità, oppure niente.
 *
 * Il valore che esce è in byte, com'è salvato; quello che si scrive è in MB o
 * GB, com'è pensato. Vuoto vuol dire nessun limite: è la scelta di partenza di
 * tutti, e dev'essere il modo ovvio di tornarci.
 */
const props = defineProps({
    modelValue: { type: Number, default: null },
    id: { type: String, default: undefined },
});

const emit = defineEmits(['update:modelValue']);

const MB = 1024 * 1024;
const GB = 1024 * MB;

const numero = ref('');
const unita = ref(GB);

/** Dal valore in byte a quello che si mostra: GB se è un numero tondo o quasi, MB altrimenti. */
function leggi(byte) {
    if (!byte) {
        numero.value = '';
        return;
    }

    if (byte >= GB && Math.abs(byte / GB - Math.round((byte / GB) * 10) / 10) < 1e-9) {
        unita.value = GB;
        numero.value = String(Math.round((byte / GB) * 10) / 10).replace('.', ',');
    } else {
        unita.value = MB;
        numero.value = String(Math.round((byte / MB) * 10) / 10).replace('.', ',');
    }
}

leggi(props.modelValue);

watch(() => props.modelValue, (nuovo) => {
    if (nuovo !== calcola()) leggi(nuovo);
});

function calcola() {
    const n = Number(String(numero.value).replace(',', '.'));
    return numero.value === '' || !Number.isFinite(n) || n <= 0 ? null : Math.round(n * unita.value);
}

function aggiorna() {
    emit('update:modelValue', calcola());
}
</script>

<template>
    <div class="campo-quota">
        <input :id="id" v-model="numero" type="text" inputmode="decimal" placeholder="senza limite" @input="aggiorna" />
        <select v-model="unita" aria-label="Unità" @change="aggiorna">
            <option :value="MB">MB</option>
            <option :value="GB">GB</option>
        </select>
    </div>
</template>

<style scoped>
.campo-quota { display: flex; gap: 6px; max-width: 260px; }
.campo-quota input { flex: 1; min-width: 0; }
.campo-quota select { width: auto; }
</style>

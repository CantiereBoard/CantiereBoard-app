<script setup>
import { ref, watch, onBeforeUnmount } from 'vue';
import api from '../lib/api';

/**
 * Il campo del nome che propone quello che c'è già.
 *
 * Il modo più economico di non creare un doppione è trovare l'originale, e
 * l'unico momento in cui si può è mentre si scrive: dopo, le due schede ci sono
 * già e qualcuno deve unirle. Chi scrive «Edil» deve vedere subito «Edil Rossi
 * srl» con sotto il suo comune, e riconoscerla.
 *
 * Il suggerimento **non compila**: lo si sceglie e il componente dice al padre
 * «è questa» (`scelta`). Riempire il campo e basta sarebbe peggio di niente —
 * si finirebbe per salvare una seconda scheda con lo stesso nome esatto, che è
 * il doppione nella sua forma più difficile da notare.
 *
 * Gli archiviati ci sono. Un doppione nasce proprio perché quello che c'era non
 * si vedeva più nell'elenco, e proporre di ripristinarlo è meglio che lasciarne
 * creare un altro.
 */
const props = defineProps({
    tipo: { type: String, required: true },
    modelValue: { type: String, default: '' },
    etichetta: { type: String, default: 'Nome' },
    obbligatorio: { type: Boolean, default: false },
    // L'id in modifica: una scheda non si suggerisce a se stessa.
    escludi: { type: Number, default: null },
});

const emit = defineEmits(['update:modelValue', 'scelta']);

const simili = ref([]);
const aperto = ref(false);
let attesa = null;
// Il numero della richiesta: una risposta che arriva tardi non deve
// sovrascrivere l'elenco di una ricerca più recente.
let turno = 0;

async function cerca(testo) {
    if ((testo ?? '').trim().length < 2) {
        simili.value = [];

        return;
    }

    const mio = ++turno;

    try {
        const { data } = await api.get(`/anagrafiche/${props.tipo}/simili`, { params: { testo } });

        if (mio !== turno) return;

        simili.value = (data.simili ?? []).filter((s) => s.id !== props.escludi);
        aperto.value = simili.value.length > 0;
    } catch {
        // Un suggerimento che non arriva non è un errore da mostrare: il campo
        // resta un campo, e si scrive comunque.
        simili.value = [];
    }
}

function scrivi(valore) {
    emit('update:modelValue', valore);

    clearTimeout(attesa);
    // Mezzo secondo: abbastanza per non interrogare a ogni lettera, poco
    // abbastanza da arrivare mentre si sta ancora scrivendo quel nome.
    attesa = setTimeout(() => cerca(valore), 450);
}

function scegli(voce) {
    aperto.value = false;
    emit('scelta', voce);
}

/**
 * Chiude l'elenco, ma non subito: uscendo dal campo per andare a cliccare una
 * voce, il blur arriva **prima** del click, e un elenco che si chiude di colpo
 * fa sparire la voce da sotto il dito.
 */
function chiudiDopoIlClick() {
    setTimeout(() => { aperto.value = false; }, 150);
}

// Cambiando scheda l'elenco di prima non vuol dire più niente.
watch(() => props.escludi, () => { simili.value = []; aperto.value = false; });

onBeforeUnmount(() => clearTimeout(attesa));
</script>

<template>
    <div class="campo">
        <label>{{ etichetta }}<template v-if="obbligatorio"> *</template></label>
        <input
            :value="modelValue"
            :required="obbligatorio"
            autocomplete="off"
            @input="scrivi($event.target.value)"
            @focus="aperto = simili.length > 0"
            @blur="chiudiDopoIlClick"
        />

        <ul v-if="aperto" class="simili">
            <li class="intestazione">Forse cercavi una di queste</li>
            <li v-for="s in simili" :key="s.id">
                <button type="button" @click="scegli(s)">
                    <span class="nome">
                        {{ s.etichetta }}
                        <span v-if="s.archiviato" class="pill">in archivio</span>
                    </span>
                    <span class="dettaglio">
                        {{ [s.ragione_sociale !== s.etichetta ? s.ragione_sociale : null, s.comune, s.partita_iva]
                            .filter(Boolean).join(' · ') || 'nessun altro dato' }}
                    </span>
                </button>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.campo { position: relative; }

.simili {
    position: absolute;
    z-index: 20;
    left: 0;
    right: 0;
    margin: 2px 0 0;
    padding: 0;
    list-style: none;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 8px;
    box-shadow: 0 8px 22px rgba(15, 34, 49, .14);
    max-height: 260px;
    overflow-y: auto;
}

.intestazione {
    padding: 7px 12px 5px;
    font-size: .76rem;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #8793a0;
}

.simili button {
    display: block;
    width: 100%;
    padding: 7px 12px;
    border: 0;
    background: none;
    text-align: left;
    cursor: pointer;
}

.simili button:hover { background: #f3f6f9; }

.nome { display: block; font-weight: 600; font-size: .92rem; }
.dettaglio { display: block; font-size: .8rem; color: #78848f; }
.pill { font-size: .7rem; margin-left: 4px; }
</style>

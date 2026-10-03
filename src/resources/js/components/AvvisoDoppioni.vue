<script setup>
import { ref, watch, onBeforeUnmount } from 'vue';
import api from '../lib/api';

/**
 * «Questa forse ce l'hai già»: l'avviso dentro al modulo, prima di salvare.
 *
 * Il campo con i suggerimenti (`CampoNomeMaestranza`) prende i nomi che
 * cominciano come quello che si sta scrivendo. Questo prende l'altro caso, che
 * è il più frequente e il più costoso: il nome è scritto **diverso** — parole
 * scambiate, forma giuridica, un errore di battitura — ma la ditta è la stessa.
 * E prende la partita IVA, che non somiglia: o è quella o non lo è.
 *
 * ## Avvisa, non impedisce
 *
 * Due ditte che si chiamano quasi uguale esistono davvero — due fratelli, due
 * società dello stesso gruppo — e un programma che rifiutasse di registrarle
 * sarebbe un programma che ha sempre ragione per principio. Qui si scrive cosa
 * c'è e perché somiglia; chi salva decide.
 *
 * L'unica cosa che fa oltre a dirlo è offrire la strada breve: **apri quella**,
 * che è quasi sempre quello che serviva.
 */
const props = defineProps({
    tipo: { type: String, required: true },
    // I campi del modulo, così come sono adesso.
    campi: { type: Object, required: true },
    // L'id in modifica: una scheda non è doppione di sé.
    escludi: { type: Number, default: null },
});

const emit = defineEmits(['apri']);

const doppioni = ref([]);
let attesa = null;
let turno = 0;

async function controlla() {
    const corpo = {
        ragione_sociale: props.campi.ragione_sociale || null,
        nome: props.campi.nome || null,
        cognome: props.campi.cognome || null,
        partita_iva: props.campi.partita_iva || null,
        codice_fiscale: props.campi.codice_fiscale || null,
        escludi: props.escludi,
    };

    // Con un modulo ancora vuoto non c'è niente da confrontare.
    if (!corpo.ragione_sociale && !corpo.cognome && !corpo.nome && !corpo.partita_iva && !corpo.codice_fiscale) {
        doppioni.value = [];

        return;
    }

    const mio = ++turno;

    try {
        const { data } = await api.post(`/anagrafiche/${props.tipo}/doppioni`, corpo);

        if (mio === turno) doppioni.value = data.doppioni ?? [];
    } catch {
        doppioni.value = [];
    }
}

watch(
    () => [props.campi.ragione_sociale, props.campi.nome, props.campi.cognome,
        props.campi.partita_iva, props.campi.codice_fiscale].join('\u0000'),
    () => {
        clearTimeout(attesa);
        // Più lungo del debounce dei suggerimenti: questo avviso compare sotto
        // ai campi e li fa scorrere, e uno che appare e sparisce a ogni lettera
        // sposta il modulo sotto le dita di chi scrive.
        attesa = setTimeout(controlla, 700);
    },
    { immediate: true }
);

onBeforeUnmount(() => clearTimeout(attesa));
</script>

<template>
    <div v-if="doppioni.length" class="avviso" :class="{ certo: doppioni.some((d) => d.certezza === 'certa') }">
        <strong>
            {{ doppioni.some((d) => d.certezza === 'certa')
                ? 'Questa è già in anagrafica'
                : 'Forse questa è già in anagrafica' }}
        </strong>

        <ul>
            <li v-for="d in doppioni" :key="d.id">
                <span class="nome">
                    {{ d.etichetta }}
                    <span v-if="d.archiviato" class="pill">in archivio</span>
                </span>
                <span class="perche">{{ d.motivo }}</span>
                <span v-if="[d.comune, d.partita_iva].filter(Boolean).length" class="dettaglio">
                    {{ [d.comune, d.partita_iva].filter(Boolean).join(' · ') }}
                </span>
                <button type="button" class="btn btn-light btn-sm" @click="emit('apri', d)">Apri questa</button>
            </li>
        </ul>

        <small>
            Se è un'altra ditta salva pure: due nomi che si somigliano non sono
            sempre la stessa cosa.
        </small>
    </div>
</template>

<style scoped>
.avviso {
    margin: -6px 0 12px;
    padding: 10px 12px;
    border-left: 3px solid var(--arancione);
    border-radius: 0 6px 6px 0;
    background: #fcefd9;
    font-size: .86rem;
    color: #5d4a1f;
}

/* Stessa partita IVA o stesso nome esatto: non è un sospetto. */
.avviso.certo {
    border-left-color: var(--rosso, #c0392b);
    background: #fae7e4;
    color: #6b2b22;
}

.avviso ul { margin: 6px 0 6px; padding: 0; list-style: none; }

.avviso li {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 4px 8px;
    padding: 5px 0;
    border-top: 1px solid rgba(0, 0, 0, .08);
}

.avviso li:first-child { border-top: 0; }

.nome { font-weight: 600; }
.perche { font-size: .82rem; opacity: .85; }
.dettaglio { font-size: .8rem; opacity: .7; }
/* Il pulsante va a fondo riga: la riga si legge, poi si decide. */
.avviso li button { margin-left: auto; }
.pill { font-size: .7rem; }
small { display: block; opacity: .8; }
</style>

<script setup>
import { ref, watch } from 'vue';

/**
 * Barra di ricerca e filtri per le pagine di elenco.
 *
 * Un componente solo per cantieri, imprese e artigiani: le tre pagine cercano
 * cose diverse ma con lo stesso gesto, e tre implementazioni finirebbero per
 * comportarsi in tre modi leggermente diversi.
 */
const props = defineProps({
    // Testo cercato (v-model:q)
    q: { type: String, default: '' },
    // Mansioni disponibili; vuoto = la pagina non filtra per mansione
    mansioni: { type: Array, default: () => [] },
    // Id delle mansioni attive (v-model:mansioniAttive)
    mansioniAttive: { type: Array, default: () => [] },
    segnaposto: { type: String, default: 'Cerca…' },
    // Quanti risultati sta mostrando l'elenco, per il riepilogo
    risultati: { type: Number, default: null },
});

const emit = defineEmits(['update:q', 'update:mansioniAttive']);

const testo = ref(props.q);
let attesa = null;

// La ricerca parte quando si smette di scrivere, non a ogni tasto: una
// richiesta per lettera è rumore per il server e sfarfallio per chi guarda.
watch(testo, (valore) => {
    clearTimeout(attesa);
    attesa = setTimeout(() => emit('update:q', valore.trim()), 300);
});

// Se il valore cambia da fuori (pulizia dei filtri) il campo si allinea.
watch(() => props.q, (valore) => {
    if (valore !== testo.value.trim()) testo.value = valore;
});

function commuta(id) {
    const attive = props.mansioniAttive.includes(id)
        ? props.mansioniAttive.filter((m) => m !== id)
        : [...props.mansioniAttive, id];

    emit('update:mansioniAttive', attive);
}

function pulisci() {
    testo.value = '';
    emit('update:q', '');
    emit('update:mansioniAttive', []);
}

const filtrato = () => testo.value !== '' || props.mansioniAttive.length > 0;
</script>

<template>
    <div class="card filtri">
        <div class="riga-cerca">
            <input v-model="testo" type="search" :placeholder="segnaposto" />
            <button v-if="filtrato()" class="btn btn-light btn-sm" @click="pulisci">Azzera</button>
        </div>

        <div v-if="mansioni.length" class="mansioni">
            <span class="muted etichetta">Mansione</span>
            <button
                v-for="m in mansioni"
                :key="m.id"
                class="tag"
                :class="{ attivo: mansioniAttive.includes(m.id) }"
                @click="commuta(m.id)"
            >{{ m.nome }}</button>
        </div>

        <p v-if="filtrato() && risultati !== null" class="muted riepilogo">
            {{ risultati }}
            {{ risultati === 1 ? 'risultato' : 'risultati' }}
            <template v-if="mansioniAttive.length > 1">
                · le mansioni valgono come «almeno una di queste»
            </template>
        </p>
    </div>
</template>

<style scoped>
.filtri { padding: 14px 16px; }

.riga-cerca {
    display: flex;
    gap: 10px;
    align-items: center;
}

.mansioni {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-top: 12px;
}

.etichetta {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    margin-right: 2px;
}

/* Le mansioni sono etichette, non un menu: si accendono e si spengono a vista,
   e più di una alla volta. */
.tag {
    padding: 4px 11px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    font-size: 12.5px;
    color: #44505d;
    cursor: pointer;
}

.tag:hover { border-color: var(--primary); }

.tag.attivo {
    background: var(--primary);
    border-color: var(--primary);
    color: #fff;
    font-weight: 600;
}

.riepilogo { margin: 10px 0 0; font-size: 12.5px; }
</style>

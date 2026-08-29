<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';

/**
 * Una figura del cantiere: direttore lavori, CSP, CSE.
 *
 * Due campi — nome ed email — più una scorciatoia per riempirli con un collega
 * invece di riscriverne i dati ogni volta.
 *
 * **L'elenco riempie i campi, non li lega.** Quello che resta scritto sul
 * cantiere è sempre e solo un nome e un'email: il coordinatore è spesso un
 * professionista esterno che un account qui non ce l'ha, e quando invece è un
 * collega quello che serve è comunque il suo recapito. Un riferimento all'utente
 * avrebbe aggiunto la domanda «e se viene eliminato?» in cambio di niente.
 *
 * Ne segue che dopo aver scelto **la tendina torna vuota**: non è uno stato, è
 * un gesto. Lasciarla sul nome scelto racconterebbe una bugia appena si corregge
 * l'email a mano.
 */
const props = defineProps({
    etichetta: { type: String, required: true },
    nome: { type: String, default: '' },
    email: { type: String, default: '' },
    aiuto: { type: String, default: '' },
});

const emit = defineEmits(['update:nome', 'update:email']);

const colleghi = ref([]);
const scelto = ref('');

/**
 * L'elenco si chiede una volta sola per tutta la pagina.
 *
 * Il modulo del cantiere ne mostra tre di questi riquadri: senza la promessa
 * condivisa sarebbero tre richieste identiche in fila.
 */
let richiesta = null;

function elencoUtenti() {
    if (!richiesta) {
        richiesta = api.get('/users')
            .then((r) => (Array.isArray(r.data) ? r.data : []))
            .catch(() => []);
    }

    return richiesta;
}

onMounted(async () => {
    colleghi.value = await elencoUtenti();
});

function scegli(id) {
    const utente = colleghi.value.find((u) => String(u.id) === String(id));

    scelto.value = '';

    if (!utente) return;

    emit('update:nome', utente.name ?? '');
    emit('update:email', utente.email ?? '');
}
</script>

<template>
    <div class="figura">
        <label>{{ etichetta }}</label>

        <select v-if="colleghi.length" :value="scelto" class="scelta"
                :title="`Riempi i campi con i dati di un utente della tua organizzazione`"
                @change="scegli($event.target.value)">
            <option value="">Prendi da un utente…</option>
            <option v-for="u in colleghi" :key="u.id" :value="u.id">{{ u.name }}</option>
        </select>

        <input :value="nome" placeholder="Nome e cognome"
               @input="emit('update:nome', $event.target.value)" />

        <input :value="email" type="email" placeholder="email@esempio.it"
               @input="emit('update:email', $event.target.value)" />

        <small v-if="aiuto" class="muted">{{ aiuto }}</small>
    </div>
</template>

<style scoped>
.figura { display: flex; flex-direction: column; gap: 4px; }
/* «CSP — coordinatore per la progettazione» va a capo e «Direttore lavori» no:
   senza un'altezza minima i campi delle tre colonne partirebbero sfalsati. */
.figura > label { display: block; min-height: 2.6em; }
.figura input, .figura .scelta { width: 100%; }
/* La tendina è una scorciatoia, non il campo principale: si vede che è di
   servizio. */
.figura .scelta { font-size: .85rem; color: #6b7785; }
</style>

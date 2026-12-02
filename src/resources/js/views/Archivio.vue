<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatData } from '../lib/format';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';

const auth = useAuthStore();

/**
 * Quello che è stato messo da parte: cantieri chiusi, imprese con cui non si
 * lavora più.
 *
 * Non è un cestino. Le righe qui dentro sono dati validi a tutti gli effetti —
 * i documenti si conservano, i verbali restano — semplicemente non ingombrano
 * più gli elenchi di tutti i giorni.
 */
const sezioni = [
    { chiave: 'cantieri', titolo: 'Cantieri', icona: '🏗', rotta: 'cantiere', tipo: null },
    { chiave: 'imprese', titolo: 'Imprese', icona: '🏢', rotta: null, tipo: 'impresa' },
    { chiave: 'artigiani', titolo: 'Artigiani', icona: '🔧', rotta: null, tipo: 'artigiano' },
    { chiave: 'tecnici', titolo: 'Tecnici', icona: '📐', rotta: null, tipo: 'tecnico' },
];

const dati = ref({ cantieri: [], imprese: [], artigiani: [], tecnici: [] });
const caricamento = ref(true);
const avviso = ref('');

function etichetta(riga, chiave) {
    if (chiave === 'cantieri') return riga.nome;
    if (chiave === 'imprese') return riga.ragione_sociale;
    // Artigiani e tecnici: cognome e nome, come in ogni elenco di persone.
    return `${riga.cognome} ${riga.nome}`;
}

function dettaglio(riga, chiave) {
    if (chiave === 'cantieri') return [riga.comune, riga.committente].filter(Boolean).join(' · ');
    if (chiave === 'imprese') return [riga.comune, riga.partita_iva].filter(Boolean).join(' · ');
    if (chiave === 'tecnici') return [riga.ruolo, riga.studio, riga.comune].filter(Boolean).join(' · ');
    return [(riga.mansioni ?? []).map((m) => m.nome).join(', '), riga.comune].filter(Boolean).join(' · ');
}

async function carica() {
    const risposte = await Promise.all(
        sezioni.map((s) => api.get(`/${s.chiave}`, { params: { archiviati: 1 } }))
    );

    sezioni.forEach((s, i) => { dati.value[s.chiave] = risposte[i].data; });
    caricamento.value = false;
}
onMounted(carica);

// Il taglio del superadmin. Le quattro sezioni si filtrano insieme, con una
// tendina sola: sono quattro elenchi di una pagina, non quattro pagine, e
// quattro filtri uguali in fila sarebbero solo quattro modi di dimenticarne
// uno acceso. Le voci della tendina vengono da tutte e quattro, perché uno
// studio può avere in archivio solo imprese.
//
// Qui il proprietario non si filtra, a differenza degli elenchi correnti: i
// tecnici non ne hanno uno — li vede tutto lo studio — e sceglierne uno
// svuoterebbe quella sezione senza che si capisca perché.
const organizzazioneScelta = ref(null);

const tutteLeVoci = computed(() => sezioni.flatMap((s) => dati.value[s.chiave]));

const visibili = computed(() => Object.fromEntries(sezioni.map((s) => [
    s.chiave,
    filtraPerOrganizzazione(dati.value[s.chiave], organizzazioneScelta.value),
])));

const vuoto = computed(() => sezioni.every((s) => visibili.value[s.chiave].length === 0));

async function ripristina(chiave, riga) {
    try {
        await api.delete(`/${chiave}/${riga.id}/archivia`);
        avviso.value = `«${etichetta(riga, chiave)}» è tornato negli elenchi correnti.`;
        await carica();
    } catch (e) {
        alert(e.response?.data?.message || 'Ripristino non riuscito.');
    }
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Archivio</h1>
                <p class="subtitle" style="margin:0;">
                    Cantieri chiusi e anagrafiche non più in uso. Non sono eliminati:
                    documenti, verbali e pianificazioni restano al loro posto, e
                    ripristinandoli tornano negli elenchi com'erano.
                </p>
            </div>
        </div>

        <FiltroOrganizzazione v-model="organizzazioneScelta" :voci="tutteLeVoci" />

        <p v-if="avviso" class="avviso">{{ avviso }}</p>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <div v-else-if="vuoto" class="card empty">
            L'archivio è vuoto. Trovi il pulsante «Archivia» nelle schede dei cantieri e
            negli elenchi di imprese, artigiani e tecnici.
        </div>

        <template v-else>
            <div v-for="s in sezioni" :key="s.chiave">
                <template v-if="visibili[s.chiave].length">
                    <h2>{{ s.icona }} {{ s.titolo }} <span class="muted">({{ visibili[s.chiave].length }})</span></h2>

                    <div class="card" style="padding:0;">
                        <table>
                            <thead>
                                <tr><th>Nome</th><th>Dettagli</th><th>Archiviato il</th><th aria-label="Azioni"></th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="riga in visibili[s.chiave]" :key="riga.id">
                                    <td>
                                        <!-- Il cantiere resta apribile: archiviare non
                                             chiude la porta, toglie dagli elenchi. -->
                                        <router-link v-if="s.rotta" :to="{ name: s.rotta, params: { id: riga.id } }">
                                            <strong>{{ etichetta(riga, s.chiave) }}</strong>
                                        </router-link>
                                        <!-- Le anagrafiche non hanno una pagina propria a cui
                                             portare: il nome apre la loro scheda. -->
                                        <strong v-else>
                                            <NomeAnagrafica
                                                :tipo="s.tipo"
                                                :id="riga.id"
                                                :nome="etichetta(riga, s.chiave)"
                                            />
                                        </strong>
                                    </td>
                                    <td data-label="Dettagli" class="muted">{{ dettaglio(riga, s.chiave) || '—' }}</td>
                                    <td data-label="Archiviato il">{{ formatData(riga.archiviato_il) }}</td>
                                    <td style="text-align:right; white-space:nowrap;">
                                        <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="ripristina(s.chiave, riga)">
                                            Ripristina
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>
        </template>
    </div>
</template>

<style scoped>
.avviso {
    padding: 10px 14px;
    margin: 0 0 14px;
    background: #e3f6ea;
    border-left: 3px solid var(--verde);
    border-radius: 0 6px 6px 0;
    font-size: 13.5px;
}
</style>

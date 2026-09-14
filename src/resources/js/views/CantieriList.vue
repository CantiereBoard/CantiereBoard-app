<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import FiguraCantiere from '../components/FiguraCantiere.vue';
import { useAuthStore } from '../stores/auth';
import FiltriElenco from '../components/FiltriElenco.vue';

const router = useRouter();
const auth = useAuthStore();
const cantieri = ref([]);
// L'anagrafica dei tecnici, per le tre figure del cantiere: i colleghi dello
// studio ci sono già, gli esterni si aggiungono dal menu stesso.
const tecnici = ref([]);
// Filtri dell'elenco: viaggiano al server invece di essere applicati qui,
// così restano corretti anche quando le righe non ci stanno tutte in memoria.
const ricerca = ref('');
const showModal = ref(false);
const saving = ref(false);
const form = ref(blank());

function blank() {
    return {
        nome: '', codice: '', indirizzo: '', comune: '',
        committente: '', committente_email: '',
        // Le tre figure sono persone dell'anagrafica dei tecnici: qui
        // viaggia il loro id, e sceglierle le porta dentro al cantiere.
        direttore_lavori_tecnico_id: null, csp_tecnico_id: null, cse_tecnico_id: null,
        data_inizio: '', stato: 'progettazione',
    };
}


/**
 * Il nome dell'organizzazione, per dire con precisione dove arriva la
 * condivisione: l'anagrafica è comune ai cantieri **di questa organizzazione**,
 * non del mondo. Su un'installazione singola è comunque il nome che l'utente
 * riconosce.
 */
const organizzazione = computed(() => auth.organization?.nome ?? 'questa organizzazione');

async function load() {
    const params = { q: ricerca.value || undefined };

    cantieri.value = (await api.get('/cantieri', { params })).data;
}

// Ogni cambio di filtro ricarica: il debounce sta nel componente dei filtri.
watch(ricerca, load);

onMounted(async () => {
    await load();
    tecnici.value = await api.get('/tecnici').then((r) => r.data).catch(() => []);
});

function apri() { form.value = blank(); showModal.value = true; }

async function salva() {
    saving.value = true;
    try {
        const { data } = await api.post('/cantieri', form.value);
        showModal.value = false;
        router.push({ name: 'cantiere', params: { id: data.id } });
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Cantieri</h1>
                <p class="subtitle" style="margin:0;">
                    <template v-if="auth.isAdmin">
                        Tutti i cantieri di <strong>{{ organizzazione }}</strong>.
                    </template>
                    <template v-else>
                        I cantieri di <strong>{{ organizzazione }}</strong> che hai creato
                        o che ti sono stati condivisi.
                    </template>
                </p>
            </div>
            <button class="btn" @click="apri">+ Nuovo cantiere</button>
        </div>

        <FiltriElenco
            v-model:q="ricerca"
            
            
            segnaposto="Cerca per nome, codice, comune, committente…"
            :risultati="cantieri.length"
        />

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nome</th><th>Comune</th><th>Committente</th><th>Stato</th></tr>
                </thead>
                <tbody>
                    <tr v-for="c in cantieri" :key="c.id" @click="router.push({ name: 'cantiere', params: { id: c.id } })" style="cursor:pointer;">
                        <td><strong>{{ c.nome }}</strong><div class="muted" v-if="c.codice">{{ c.codice }}</div></td>
                        <td data-label="Comune" :class="{ vuota: !c.comune }">{{ c.comune || '—' }}</td>
                        <td data-label="Committente" :class="{ vuota: !c.committente }">{{ c.committente || '—' }}</td>
                        <td data-label="Stato"><span class="pill">{{ c.stato }}</span></td>
                    </tr>
                    <tr v-if="!cantieri.length"><td colspan="4" class="empty">Nessun cantiere corrisponde ai filtri.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>Nuovo cantiere</h3>
                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="form.nome" required />
                </div>
                <div class="form-row">
                    <div><label>Codice</label><input v-model="form.codice" /></div>
                    <div><label>Stato</label>
                        <select v-model="form.stato">
                            <option value="progettazione">Progettazione</option>
                            <option value="esecuzione">Esecuzione</option>
                            <option value="chiuso">Chiuso</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div><label>Indirizzo</label><input v-model="form.indirizzo" /></div>
                    <div><label>Comune</label><input v-model="form.comune" /></div>
                </div>
                <div class="form-row">
                    <div><label>Committente</label><input v-model="form.committente" /></div>
                    <div><label>Email committente</label><input v-model="form.committente_email" type="email" /></div>
                </div>
                <!-- Le tre figure del cantiere, scelte dall'anagrafica: il
                     direttore lavori è spesso un collega — e in anagrafica c'è
                     già — il coordinatore spesso un esterno, che si aggiunge
                     dal menu senza uscire di qui. -->
                <div class="form-row tre">
                    <FiguraCantiere etichetta="Direttore lavori" incarico="direttore lavori" :tecnici="tecnici"
                                    v-model="form.direttore_lavori_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                    <FiguraCantiere etichetta="CSP — coordinatore per la progettazione" incarico="CSP" :tecnici="tecnici"
                                    v-model="form.csp_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                    <FiguraCantiere etichetta="CSE — coordinatore per l'esecuzione" incarico="CSE" :tecnici="tecnici"
                                    aiuto="Può essere la stessa persona del CSP."
                                    v-model="form.cse_tecnico_id"
                                    @aggiunto="tecnici.push($event)" />
                </div>
                <div class="form-row">
                    <div><label>Data inizio</label><input v-model="form.data_inizio" type="date" /></div>
                    <div></div>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">{{ saving ? 'Salvataggio…' : 'Crea cantiere' }}</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
/* Le tre figure del cantiere stanno in fila su uno schermo largo e in colonna
   su un telefono: sono tre riquadri di tre campi, e affiancarli a forza li
   renderebbe illeggibili. */
.form-row.tre { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; align-items: start; }
@media (max-width: 900px) { .form-row.tre { grid-template-columns: 1fr; } }
</style>

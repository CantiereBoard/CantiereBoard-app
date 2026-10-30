<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';

const auth = useAuthStore();
const tipi = ref([]);
const showModal = ref(false);
const saving = ref(false);
const form = ref(blank());

function blank() {
    return { id: null, nome: '', scope: 'impresa', obbligatorio: true, richiede_scadenza: false, descrizione: '' };
}

const scopeLabels = { cantiere: 'Cantiere', impresa: 'Impresa', artigiano: 'Artigiano' };

// Il taglio del superadmin. È la pagina dove serve di più: i tipi di partenza
// sono gli stessi per ogni studio, e senza filtro le tre tabelle mostrano lo
// stesso DURC ripetuto una volta per organizzazione, senza modo di distinguerle.
const organizzazioneScelta = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(tipi.value, organizzazioneScelta.value));

const gruppi = computed(() => {
    const g = { cantiere: [], impresa: [], artigiano: [] };
    for (const t of visibili.value) g[t.scope].push(t);
    return g;
});

async function load() {
    tipi.value = (await api.get('/document-types')).data;
}
onMounted(load);

function nuovo() { form.value = blank(); showModal.value = true; }
function modifica(t) { form.value = { ...t }; showModal.value = true; }

async function salva() {
    saving.value = true;
    try {
        if (form.value.id) {
            await api.put(`/document-types/${form.value.id}`, form.value);
        } else {
            await api.post('/document-types', form.value);
        }
        showModal.value = false;
        await load();
    } catch (e) {
        // Prima un errore restava senza parole: il modale non si chiudeva e
        // basta. Il caso tipico è un nome già usato per la stessa voce.
        const errs = e.response?.data?.errors;
        alert(errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Salvataggio non riuscito.'));
    } finally {
        saving.value = false;
    }
}

async function elimina(t) {
    if (!confirm(`Eliminare il tipo documento "${t.nome}"? Verranno rimossi anche i documenti caricati di questo tipo.`)) return;
    await api.delete(`/document-types/${t.id}`);
    await load();
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Tipi di documento</h1>
                <p class="subtitle" style="margin:0;">Definisci i documenti richiesti e se sono obbligatori.</p>
            </div>
            <!-- L'elenco lo legge chiunque lavori alla sicurezza, lo cambia un
                 amministratore: eliminare un tipo si porta via i documenti
                 di quel tipo in tutti i cantieri dello studio. -->
            <button v-if="auth.isAdmin" class="btn" @click="nuovo">+ Nuovo tipo</button>
        </div>

        <FiltroOrganizzazione v-model="organizzazioneScelta" :voci="tipi" />

        <div v-for="(lista, scope) in gruppi" :key="scope" class="card">
            <h3 style="margin-top:0;">{{ scopeLabels[scope] }}</h3>
            <table>
                <thead>
                    <tr><th>Nome</th><th>Obbligatorio</th><th>Scadenza</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="t in lista" :key="t.id">
                        <td><strong>{{ t.nome }}</strong><div class="muted" v-if="t.descrizione">{{ t.descrizione }}</div></td>
                        <td data-label="Obbligatorio">
                            <span v-if="t.obbligatorio" class="badge badge-rosso">Obbligatorio</span>
                            <span v-else class="badge badge-grigio">Facoltativo</span>
                        </td>
                        <td data-label="Scadenza">{{ t.richiede_scadenza ? 'Sì' : 'No' }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <template v-if="auth.isAdmin">
                                <button class="btn btn-light btn-sm" @click="modifica(t)">Modifica</button>
                                <button class="btn btn-danger btn-sm" @click="elimina(t)">Elimina</button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!lista.length"><td colspan="4" class="empty">Nessun tipo definito.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica tipo documento' : 'Nuovo tipo documento' }}</h3>
                <div class="form-field"><label>Nome *</label><input v-model="form.nome" required /></div>
                <div class="form-field">
                    <label>Si applica a *</label>
                    <select v-model="form.scope">
                        <option value="cantiere">Cantiere</option>
                        <option value="impresa">Impresa</option>
                        <option value="artigiano">Artigiano</option>
                    </select>
                </div>
                <div class="form-row">
                    <div>
                        <label>Obbligatorio</label>
                        <select v-model="form.obbligatorio">
                            <option :value="true">Sì</option>
                            <option :value="false">No</option>
                        </select>
                    </div>
                    <div>
                        <label>Richiede scadenza</label>
                        <select v-model="form.richiede_scadenza">
                            <option :value="true">Sì</option>
                            <option :value="false">No</option>
                        </select>
                    </div>
                </div>
                <div class="form-field"><label>Descrizione</label><textarea v-model="form.descrizione" rows="2"></textarea></div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">Salva</button>
                </div>
            </form>
        </div>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';
import ShareModal from '../components/ShareModal.vue';

const condividi = ref(null); // artigiano da condividere

const artigiani = ref([]);
const showModal = ref(false);
const saving = ref(false);
const form = ref(blank());

function blank() {
    return { id: null, nome: '', cognome: '', attivita: '', partita_iva: '', codice_fiscale: '', email: '', pec: '', telefono: '', indirizzo: '', comune: '', note: '' };
}

async function load() {
    artigiani.value = (await api.get('/artigiani')).data;
}
onMounted(load);

function nuovo() { form.value = blank(); showModal.value = true; }
function modifica(a) { form.value = { ...a }; showModal.value = true; }

async function salva() {
    saving.value = true;
    try {
        if (form.value.id) {
            await api.put(`/artigiani/${form.value.id}`, form.value);
        } else {
            await api.post('/artigiani', form.value);
        }
        showModal.value = false;
        await load();
    } finally {
        saving.value = false;
    }
}

async function elimina(a) {
    if (!confirm(`Eliminare l'artigiano "${a.cognome} ${a.nome}"? Verranno eliminati anche i suoi documenti.`)) return;
    try {
        await api.delete(`/artigiani/${a.id}`);
        await load();
    } catch (e) {
        alert(e.response?.data?.message || 'Eliminazione non riuscita.');
    }
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Artigiani</h1>
                <p class="subtitle" style="margin:0;">Lavoratori autonomi - anagrafica condivisa tra i cantieri.</p>
            </div>
            <button class="btn" @click="nuovo">+ Nuovo artigiano</button>
        </div>

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nominativo</th><th>Attività</th><th>P. IVA</th><th>Contatti</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="a in artigiani" :key="a.id">
                        <td><strong>{{ a.cognome }} {{ a.nome }}</strong></td>
                        <td data-label="Attività">{{ a.attivita || '—' }}</td>
                        <td data-label="P. IVA">{{ a.partita_iva || '—' }}</td>
                        <td data-label="Contatti" class="muted">{{ a.email || a.telefono || '—' }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="condividi = a">Condividi</button>
                            <button class="btn btn-light btn-sm" @click="modifica(a)">Modifica</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(a)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!artigiani.length"><td colspan="5" class="empty">Nessun artigiano registrato.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica artigiano' : 'Nuovo artigiano' }}</h3>
                <div class="form-row">
                    <div><label>Cognome *</label><input v-model="form.cognome" required /></div>
                    <div><label>Nome *</label><input v-model="form.nome" required /></div>
                </div>
                <div class="form-field"><label>Attività / mestiere</label><input v-model="form.attivita" /></div>
                <div class="form-row">
                    <div><label>Partita IVA</label><input v-model="form.partita_iva" /></div>
                    <div><label>Codice fiscale</label><input v-model="form.codice_fiscale" /></div>
                </div>
                <div class="form-row">
                    <div><label>Email</label><input v-model="form.email" type="email" /></div>
                    <div><label>Telefono</label><input v-model="form.telefono" /></div>
                </div>
                <div class="form-row">
                    <div><label>Indirizzo</label><input v-model="form.indirizzo" /></div>
                    <div><label>Comune</label><input v-model="form.comune" /></div>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">Salva</button>
                </div>
            </form>
        </div>

        <ShareModal v-if="condividi" resource="artigiani" :id="condividi.id" with-capabilities
                    :title="`${condividi.cognome} ${condividi.nome}`" @close="condividi = null" />
    </div>
</template>

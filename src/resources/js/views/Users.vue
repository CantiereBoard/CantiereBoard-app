<script setup>
import { ref, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
const users = ref([]);
const showModal = ref(false);
const saving = ref(false);
const errore = ref('');
const form = ref(blank());

function blank() {
    return { id: null, name: '', email: '', password: '', is_admin: false };
}

async function load() {
    users.value = (await api.get('/users')).data;
}
onMounted(load);

function nuovo() { errore.value = ''; form.value = blank(); showModal.value = true; }
function modifica(u) { errore.value = ''; form.value = { ...u, password: '' }; showModal.value = true; }

async function salva() {
    saving.value = true;
    errore.value = '';
    try {
        if (form.value.id) {
            await api.put(`/users/${form.value.id}`, form.value);
        } else {
            await api.post('/users', form.value);
        }
        showModal.value = false;
        await load();
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        saving.value = false;
    }
}

async function elimina(u) {
    if (!confirm(`Eliminare l'utente "${u.name}"?`)) return;
    try {
        await api.delete(`/users/${u.id}`);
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
                <h1>Utenti</h1>
                <p class="subtitle" style="margin:0;">Gestione degli account che possono accedere al gestionale.</p>
            </div>
            <button class="btn" @click="nuovo">+ Nuovo utente</button>
        </div>

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nome</th><th>Email</th><th>Ruolo</th><th aria-label="Azioni"></th></tr>
                </thead>
                <tbody>
                    <tr v-for="u in users" :key="u.id">
                        <td><strong>{{ u.name }}</strong><span v-if="u.id === auth.user?.id" class="muted"> (tu)</span></td>
                        <td data-label="Email">{{ u.email }}</td>
                        <td data-label="Ruolo">
                            <span v-if="u.is_admin" class="badge badge-verde">Amministratore</span>
                            <span v-else class="badge badge-grigio">Utente</span>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="modifica(u)">Modifica</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(u)" :disabled="u.id === auth.user?.id">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!users.length"><td colspan="4" class="empty">Nessun utente.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica utente' : 'Nuovo utente' }}</h3>
                <div class="form-field"><label>Nome *</label><input v-model="form.name" required /></div>
                <div class="form-field"><label>Email *</label><input v-model="form.email" type="email" required /></div>
                <div class="form-field">
                    <label>Password {{ form.id ? '(lascia vuoto per non cambiarla)' : '*' }}</label>
                    <input v-model="form.password" type="password" :required="!form.id" autocomplete="new-password" />
                </div>
                <div class="form-field">
                    <label>Ruolo</label>
                    <select v-model="form.is_admin">
                        <option :value="false">Utente</option>
                        <option :value="true">Amministratore</option>
                    </select>
                </div>
                <p v-if="errore" class="error">{{ errore }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">Salva</button>
                </div>
            </form>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();
const users = ref([]);
// Ruoli e moduli che *questo* amministratore può concedere: li decide il
// backend in base al proprio ruolo e al piano dell'organizzazione, così il
// frontend non deve replicarne le regole.
const ruoliDisponibili = ref([]);
const moduliDisponibili = ref([]);
const showModal = ref(false);
const saving = ref(false);
const errore = ref('');
const form = ref(blank());

function blank() {
    return { id: null, name: '', email: '', password: '', role: 'editor', moduli: [] };
}

const ruoloScelto = computed(
    () => ruoliDisponibili.value.find((r) => r.valore === form.value.role) ?? null
);

async function load() {
    const [elenco, opzioni] = await Promise.all([
        api.get('/users'),
        api.get('/users/opzioni'),
    ]);
    users.value = elenco.data;
    ruoliDisponibili.value = opzioni.data.ruoli;
    moduliDisponibili.value = opzioni.data.moduli;
}
onMounted(load);

function nomeModulo(chiave) {
    return moduliDisponibili.value.find((m) => m.chiave === chiave)?.nome ?? chiave;
}

function nuovo() {
    errore.value = '';
    form.value = blank();
    // Il ruolo predefinito deve essere fra quelli assegnabili: se un domani
    // 'editor' non lo fosse, ripieghiamo sul primo disponibile.
    if (!ruoliDisponibili.value.some((r) => r.valore === form.value.role)) {
        form.value.role = ruoliDisponibili.value[0]?.valore ?? '';
    }
    showModal.value = true;
}

function modifica(u) {
    errore.value = '';
    form.value = {
        ...u,
        password: '',
        // Solo i moduli che l'amministratore può effettivamente gestire: quelli
        // core, impliciti, non vanno rimandati indietro.
        moduli: (u.moduli ?? []).filter(
            (m) => moduliDisponibili.value.some((d) => d.chiave === m)
        ),
    };
    showModal.value = true;
}

async function salva() {
    saving.value = true;
    errore.value = '';
    try {
        const payload = {
            name: form.value.name,
            email: form.value.email,
            role: form.value.role,
            moduli: form.value.moduli,
        };
        if (form.value.password) {
            payload.password = form.value.password;
        }

        if (form.value.id) {
            await api.put(`/users/${form.value.id}`, payload);
        } else {
            await api.post('/users', payload);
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
                <p class="subtitle" style="margin:0;">
                    Account, ruoli e moduli abilitati<template v-if="auth.organization"> per {{ auth.organization.nome }}</template>.
                </p>
            </div>
            <button class="btn" @click="nuovo">+ Nuovo utente</button>
        </div>

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nome</th><th>Email</th><th>Ruolo</th><th>Moduli</th><th aria-label="Azioni"></th></tr>
                </thead>
                <tbody>
                    <tr v-for="u in users" :key="u.id">
                        <td><strong>{{ u.name }}</strong><span v-if="u.id === auth.user?.id" class="muted"> (tu)</span></td>
                        <td data-label="Email">{{ u.email }}</td>
                        <td data-label="Ruolo">
                            <span class="badge" :class="u.is_admin ? 'badge-verde' : 'badge-grigio'">
                                {{ u.role_label }}
                            </span>
                        </td>
                        <td data-label="Moduli">
                            <span v-for="m in (u.moduli ?? []).filter((k) => k !== 'core')" :key="m" class="pill" style="margin-right:4px;">
                                {{ nomeModulo(m) }}
                            </span>
                            <span v-if="!(u.moduli ?? []).filter((k) => k !== 'core').length" class="muted">nessuno</span>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <!-- gestibile: il backend dice se questo amministratore
                                 può agire sulla riga (mai su pari grado o superiori). -->
                            <template v-if="u.gestibile">
                                <button class="btn btn-light btn-sm" @click="modifica(u)">Modifica</button>
                                <button class="btn btn-danger btn-sm" @click="elimina(u)" :disabled="u.id === auth.user?.id">Elimina</button>
                            </template>
                            <span v-else class="muted">—</span>
                        </td>
                    </tr>
                    <tr v-if="!users.length"><td colspan="5" class="empty">Nessun utente.</td></tr>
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
                    <select v-model="form.role">
                        <option v-for="r in ruoliDisponibili" :key="r.valore" :value="r.valore">
                            {{ r.etichetta }}
                        </option>
                    </select>
                    <small v-if="ruoloScelto" class="muted">{{ ruoloScelto.descrizione }}</small>
                </div>
                <div class="form-field">
                    <label>Moduli abilitati</label>
                    <label v-for="m in moduliDisponibili" :key="m.chiave" class="modulo-check">
                        <input type="checkbox" :value="m.chiave" v-model="form.moduli" />
                        <span>
                            <strong>{{ m.icona }} {{ m.nome }}</strong>
                            <small class="muted">{{ m.descrizione }}</small>
                        </span>
                    </label>
                    <small v-if="!moduliDisponibili.length" class="muted">
                        Nessun modulo disponibile per questa organizzazione.
                    </small>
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

<style scoped>
.modulo-check {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin: 6px 0;
    font-weight: 400;
    cursor: pointer;
}

.modulo-check input {
    margin-top: 3px;
    width: auto;
}

.modulo-check small {
    display: block;
    font-size: 12px;
}
</style>

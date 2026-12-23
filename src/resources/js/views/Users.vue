<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import NotaSpostamentoUtente from '../components/NotaSpostamentoUtente.vue';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import Recapito from '../components/Recapito.vue';
import BarraSpazio from '../components/BarraSpazio.vue';
import CampoQuota from '../components/CampoQuota.vue';
import IconeModuli from '../components/IconeModuli.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';
import { formatDimensione } from '../lib/format';

const auth = useAuthStore();
const users = ref([]);
// Ruoli e moduli che *questo* amministratore può concedere: li decide il
// backend in base al proprio ruolo e al piano dell'organizzazione, così il
// frontend non deve replicarne le regole.
const ruoliDisponibili = ref([]);
const moduliDisponibili = ref([]);
const organizzazioniDisponibili = ref([]);
const avviso = ref('');
const showModal = ref(false);
const saving = ref(false);
const errore = ref('');
const form = ref(blank());

function blank() {
    return { id: null, name: '', email: '', password: '', role: 'editor', moduli: [], organization_id: null, quota_spazio: null };
}

// I moduli fra cui scegliere per la persona nel form: solo quelli già accesi
// per il suo studio. Per l'amministratore di uno studio coincidono con quelli
// che arrivano dal backend; il superadmin riceve l'intero catalogo e lo si
// stringe sull'organizzazione della persona (scelta alla creazione, la sua in
// modifica).
const moduliDelForm = computed(() => {
    if (!auth.isSuperadmin) {
        return moduliDisponibili.value;
    }
    const id = form.value.id
        ? form.value.organizzazione?.id
        : (form.value.organization_id ?? auth.organization?.id);
    const studio = organizzazioniDisponibili.value.find((o) => o.id === id);
    if (!studio) {
        return moduliDisponibili.value;
    }
    return moduliDisponibili.value.filter((m) => studio.moduli.includes(m.chiave));
});

// Cambiando organizzazione in un utente nuovo, le spunte dei moduli che il
// nuovo studio non ha cadono: resterebbero nascoste e il salvataggio fallirebbe.
watch(moduliDelForm, (disponibili) => {
    form.value.moduli = form.value.moduli.filter((m) => disponibili.some((d) => d.chiave === m));
});

const ruoloScelto = computed(
    () => ruoliDisponibili.value.find((r) => r.valore === form.value.role) ?? null
);

// Il taglio del superadmin, che qui vede le persone di tutti gli studi. Un
// filtro per utente non ha senso: la riga *è* l'utente.
const organizzazioneScelta = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(users.value, organizzazioneScelta.value));

// Lo spazio arriva solo a chi amministra: senza, la colonna non c'è.
const conSpazio = computed(() => users.value.some((u) => u.spazio));

// Lo spazio dello studio, per dire accanto alla quota di una persona quanto
// può valere al massimo. Il superadmin vede più studi: lì non lo si mostra.
const studio = ref(null);

async function load() {
    const [elenco, opzioni] = await Promise.all([
        api.get('/users'),
        api.get('/users/opzioni'),
    ]);
    users.value = elenco.data;
    ruoliDisponibili.value = opzioni.data.ruoli;
    moduliDisponibili.value = opzioni.data.moduli;
    organizzazioniDisponibili.value = opzioni.data.organizzazioni ?? [];

    try {
        studio.value = (await api.get('/profilo/spazio')).data.studio;
    } catch (e) {
        studio.value = null;
    }
}
onMounted(load);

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
        quota_spazio: u.spazio?.quota ?? null,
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
            quota_spazio: form.value.quota_spazio,
        };
        if (form.value.password) {
            payload.password = form.value.password;
        }

        // L'organizzazione si sceglie solo alla creazione: spostare un utente
        // fra tenant porterebbe con sé cantieri e condivisioni, e non è
        // un'operazione da elenco.
        if (!form.value.id && form.value.organization_id) {
            payload.organization_id = form.value.organization_id;
        }

        if (form.value.id) {
            await api.put(`/users/${form.value.id}`, payload);
            avviso.value = '';
        } else {
            const { data } = await api.post('/users', payload);
            avviso.value = data.invitato
                ? `Invito inviato a ${data.email}: sceglierà da sé la password.`
                : '';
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

async function reinvita(u) {
    if (!confirm(`Mandare a ${u.email} un link per impostare la password?`)) return;

    try {
        const { data } = await api.post(`/users/${u.id}/reinvita`);
        avviso.value = data.messaggio;
    } catch (e) {
        const errs = e.response?.data?.errors;
        alert(errs ? Object.values(errs).flat().join(' ') : 'Invio non riuscito.');
    }
}

// Per chi ha perso il telefono e i codici di riserva: dopo, entra con la sola
// password e se la riaccende da sé.
async function togliDueFattori(u) {
    if (!confirm(`Togliere a ${u.name} la verifica in due passaggi? Potrà entrare con la sola password e riaccenderla dalle impostazioni.`)) return;
    try {
        await api.delete(`/users/${u.id}/due-fattori`);
        u.due_fattori = false;
        avviso.value = `Verifica in due passaggi tolta a ${u.name}.`;
    } catch (e) {
        alert(e.response?.data?.message || 'Non riesco a toglierla.');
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

        <FiltroOrganizzazione v-model="organizzazioneScelta" :voci="users" />

        <div v-if="studio && !auth.isSuperadmin" class="card spazio-studio">
            <span>Spazio dello studio</span>
            <BarraSpazio :usato="studio.usato" :quota="studio.quota" />
        </div>

        <p v-if="avviso" class="avviso">{{ avviso }}</p>

        <!-- Solo per il super amministratore: vedi il componente. -->
        <NotaSpostamentoUtente />

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr>
                        <th>Nome</th><th>Email</th>
                        <th v-if="auth.isSuperadmin">Organizzazione</th>
                        <th>Ruolo</th><th>Moduli</th><th v-if="conSpazio">Spazio</th><th aria-label="Azioni"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="u in visibili" :key="u.id">
                        <td><strong>{{ u.name }}</strong><span v-if="u.id === auth.user?.id" class="muted"> (tu)</span></td>
                        <td data-label="Email"><Recapito tipo="email" :valore="u.email" /></td>
                        <td v-if="auth.isSuperadmin" data-label="Organizzazione">
                            {{ u.organizzazione?.nome ?? '—' }}
                        </td>
                        <td data-label="Ruolo">
                            <span class="badge" :class="u.is_admin ? 'badge-verde' : 'badge-grigio'">
                                {{ u.role_label }}
                            </span>
                        </td>
                        <td data-label="Moduli">
                            <IconeModuli :chiavi="u.moduli ?? []" :catalogo="moduliDisponibili" />
                        </td>
                        <td v-if="conSpazio" data-label="Spazio">
                            <BarraSpazio v-if="u.spazio" :usato="u.spazio.usato" :quota="u.spazio.quota" compatta />
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <!-- gestibile: il backend dice se questo amministratore
                                 può agire sulla riga (mai su pari grado o superiori). -->
                            <template v-if="u.gestibile">
                                <button class="btn btn-light btn-sm" @click="modifica(u)">Modifica</button>
                                <!-- Non tocca la password attuale: serve a chi non ha mai
                                     ricevuto l'invito o se l'è fatto scadere. -->
                                <button class="btn btn-light btn-sm" @click="reinvita(u)">Invia accesso</button>
                                <button v-if="u.due_fattori" class="btn btn-light btn-sm" title="Per chi ha perso il telefono e i codici di riserva"
                                        @click="togliDueFattori(u)">Togli 2FA</button>
                                <button class="btn btn-danger btn-sm" @click="elimina(u)" :disabled="u.id === auth.user?.id">Elimina</button>
                            </template>
                            <span v-else class="muted">—</span>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length"><td :colspan="(auth.isSuperadmin ? 6 : 5) + (conSpazio ? 1 : 0)" class="empty">Nessun utente.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica utente' : 'Nuovo utente' }}</h3>
                <div class="form-field"><label>Nome *</label><input v-model="form.name" required /></div>
                <div class="form-field"><label>Email *</label><input v-model="form.email" type="email" required /></div>
                <!-- Organizzazione: solo il superadmin la sceglie, e solo alla
                     creazione. -->
                <div v-if="auth.isSuperadmin && !form.id && organizzazioniDisponibili.length" class="form-field">
                    <label>Organizzazione</label>
                    <select v-model="form.organization_id">
                        <option :value="null">{{ auth.organization?.nome }} (la tua)</option>
                        <option v-for="o in organizzazioniDisponibili" :key="o.id" :value="o.id">
                            {{ o.nome }}
                        </option>
                    </select>
                </div>

                <div class="form-field">
                    <label>
                        Password
                        <template v-if="form.id">(lascia vuoto per non cambiarla)</template>
                        <template v-else>(lascia vuoto per invitarlo via email)</template>
                    </label>
                    <input v-model="form.password" type="password" autocomplete="new-password" />
                    <small v-if="!form.id" class="muted">
                        Lasciandolo vuoto l'utente riceve un link e sceglie da sé la
                        password: è la strada da preferire, perché nessuno — nemmeno tu —
                        finisce per conoscerla.
                    </small>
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
                    <label v-for="m in moduliDelForm" :key="m.chiave" class="modulo-check">
                        <input type="checkbox" :value="m.chiave" v-model="form.moduli" />
                        <span>
                            <strong>{{ m.icona }} {{ m.nome }}</strong>
                            <small class="muted">{{ m.descrizione }}</small>
                        </span>
                    </label>
                    <small v-if="!moduliDelForm.length" class="muted">
                        Nessun modulo attivo per questa organizzazione: vanno accesi
                        prima per lo studio.
                    </small>
                </div>
                <div class="form-field">
                    <label for="quota-utente">Spazio per i suoi file</label>
                    <CampoQuota id="quota-utente" v-model="form.quota_spazio" />
                    <small class="muted">
                        Quanto può caricare fra foto, documenti e disegni. Vuoto, nessun
                        limite oltre a quello dello studio<template v-if="studio?.quota && !auth.isSuperadmin">
                        ({{ formatDimensione(studio.quota) }})</template>.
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

.spazio-studio {
    display: flex;
    align-items: center;
    gap: 16px;
    max-width: 480px;
    padding: 10px 14px;
}

.spazio-studio > span { font-weight: 600; white-space: nowrap; }
.spazio-studio > div { flex: 1; }

.avviso {
    padding: 10px 14px;
    margin: 0 0 14px;
    background: #e3f6ea;
    border-left: 3px solid var(--verde);
    border-radius: 0 6px 6px 0;
    font-size: 13.5px;
}
</style>

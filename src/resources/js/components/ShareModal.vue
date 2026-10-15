<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import Recapito from './Recapito.vue';
import { useAuthStore } from '../stores/auth';

const props = defineProps({
    // Solo 'cantieri': imprese e artigiani non si condividono più uno per uno,
    // li vede tutta l'organizzazione. La prop resta perché il componente non ha
    // ragione di sapere che oggi ne esiste uno solo.
    resource: { type: String, required: true },
    id: { type: [String, Number], required: true },
    title: { type: String, default: '' },
    // Abilita ruolo/capabilities (solo per i cantieri)
    withCapabilities: { type: Boolean, default: false },
});
// `changed` quando qualcosa è cambiato davvero, perché chi ospita la modale
// ricarichi i suoi permessi; `uscito` quando chi guarda si è tolto da solo, e
// la pagina dietro non la può più vedere.
const emit = defineEmits(['close', 'changed', 'uscito']);

const auth = useAuthStore();

// Capacità assegnabili (estensibile in futuro).
const CAPS = [
    { key: 'condividi', label: 'Può condividere con altri utenti' },
];

const tuttiUtenti = ref([]);
const condivisi = ref([]);
const selezionato = ref('');
const nuoveCapacita = ref([]); // capability per il nuovo utente
const loading = ref(true);
const errore = ref('');

async function load() {
    const [usersRes, entityRes] = await Promise.all([
        api.get('/users'),
        api.get(`/${props.resource}/${props.id}`),
    ]);
    tuttiUtenti.value = usersRes.data;
    condivisi.value = entityRes.data.utenti || [];
    loading.value = false;
}
onMounted(load);

const me = computed(() => condivisi.value.find((u) => u.id === auth.user?.id));
const sonoOwner = computed(() => auth.isAdmin || me.value?.pivot?.role === 'owner');
const possoCondividere = computed(() => {
    // Un utente di sola lettura non condivide nulla: il backend lo bloccherebbe
    // comunque, ma mostrargli i comandi sarebbe solo una promessa mancata.
    if (!auth.canWrite) return false;
    if (!props.withCapabilities) return true; // imprese/artigiani: chiunque abbia accesso
    return sonoOwner.value || (me.value?.pivot?.capabilities || []).includes('condividi');
});

const disponibili = computed(() =>
    tuttiUtenti.value.filter((u) => !condivisi.value.some((c) => c.id === u.id))
);

const sonoProprietario = (u) => u.pivot?.role === 'owner';

/**
 * Se il pulsante «Revoca» va mostrato su questa riga. Lo stesso criterio del
 * backend: il proprietario non si toglie mai; sé stessi sempre; gli altri solo
 * se si è proprietari, si amministra o si ha la spunta «condividi».
 */
function possoRevocare(u) {
    if (!auth.canWrite) return false;
    if (!props.withCapabilities) return u.id !== auth.user?.id;
    if (sonoProprietario(u)) return false;
    if (u.id === auth.user?.id) return true;
    return possoCondividere.value;
}

/** Passare la proprietà spetta al proprietario, o a chi amministra. */
function possoCedereA(u) {
    return props.withCapabilities && auth.canWrite && sonoOwner.value && !sonoProprietario(u);
}

function haCap(u, key) {
    if (u.pivot?.role === 'owner') return true;
    return (u.pivot?.capabilities || []).includes(key);
}

/** Ogni chiamata passa da qui: un 403 o un 422 si deve leggere, non sparire. */
async function esegui(azione) {
    errore.value = '';
    try {
        await azione();
        return true;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Operazione non riuscita.';
        return false;
    }
}

async function aggiungi() {
    if (!selezionato.value) return;
    const payload = { user_id: selezionato.value };
    if (props.withCapabilities) payload.capabilities = [...nuoveCapacita.value];
    if (!await esegui(() => api.post(`/${props.resource}/${props.id}/utenti`, payload))) return;
    selezionato.value = '';
    nuoveCapacita.value = [];
    emit('changed');
    await load();
}

async function toggleCap(u, key) {
    const attuali = new Set(u.pivot?.capabilities || []);
    if (attuali.has(key)) attuali.delete(key); else attuali.add(key);
    await esegui(() => api.put(`/${props.resource}/${props.id}/utenti/${u.id}`, { capabilities: [...attuali] }));
    emit('changed');
    await load();
}

async function rimuovi(u) {
    const ioStesso = u.id === auth.user?.id;
    const domanda = ioStesso
        ? `Uscire da «${props.title}»? Non lo vedrai più finché qualcuno non te lo condivide di nuovo.`
        : `Togliere a ${u.name} l'accesso a «${props.title}»?`;
    if (!confirm(domanda)) return;

    if (!await esegui(() => api.delete(`/${props.resource}/${props.id}/utenti/${u.id}`))) return;

    // Chi amministra vede il cantiere anche senza esserci dentro: per lui
    // uscire è solo una riga in meno.
    if (ioStesso && !auth.isAdmin) {
        emit('uscito');
        return;
    }

    emit('changed');
    await load();
}

async function cediA(u) {
    if (!confirm(`Passare a ${u.name} la proprietà di «${props.title}»? Tu resterai fra i membri, con il permesso di gestire le condivisioni, e non potrai più riprendertela da solo.`)) return;
    if (!await esegui(() => api.post(`/${props.resource}/${props.id}/utenti/${u.id}/proprieta`))) return;
    emit('changed');
    await load();
}
</script>

<template>
    <div class="modal-backdrop" @click.self="emit('close')">
        <div class="modal">
            <h3>Condivisione</h3>
            <p class="muted" style="margin-top:-6px;">{{ title }}</p>

            <div v-if="loading" class="empty">Caricamento…</div>
            <template v-else>
                <p v-if="errore" class="error">{{ errore }}</p>

                <label>Utenti con accesso</label>
                <div class="card" style="padding:8px; margin-bottom:12px;">
                    <div v-for="u in condivisi" :key="u.id" class="share-row">
                        <div>
                            {{ u.name }} <span class="muted"><Recapito tipo="email" :valore="u.email" /></span>
                            <span v-if="withCapabilities && u.pivot?.role === 'owner'" class="badge badge-verde" style="margin-left:6px;">Proprietario</span>
                            <span v-else-if="withCapabilities" class="badge badge-grigio" style="margin-left:6px;">Membro</span>
                            <span v-else-if="u.is_admin" class="pill" style="margin-left:6px;">admin</span>

                            <!-- Capabilities del membro (modificabili dal proprietario) -->
                            <div v-if="withCapabilities && u.pivot?.role !== 'owner'" class="caps">
                                <label v-for="c in CAPS" :key="c.key" class="cap-line">
                                    <input type="checkbox"
                                           :checked="haCap(u, c.key)"
                                           :disabled="!sonoOwner"
                                           @change="toggleCap(u, c.key)" />
                                    {{ c.label }}
                                </label>
                            </div>
                            <div v-else-if="withCapabilities" class="muted cap-owner">Tutte le capacità</div>
                        </div>
                        <div class="azioni">
                            <button v-if="possoCedereA(u)" class="btn btn-light btn-sm" @click="cediA(u)">
                                Rendi proprietario
                            </button>
                            <button v-if="possoRevocare(u)" class="btn btn-light btn-sm" @click="rimuovi(u)">
                                {{ u.id === auth.user?.id ? 'Esci' : 'Revoca' }}
                            </button>
                        </div>
                    </div>
                    <div v-if="!condivisi.length" class="muted" style="padding:6px;">Nessun utente associato.</div>
                </div>

                <template v-if="possoCondividere">
                    <label>Aggiungi un utente</label>
                    <div style="display:flex; gap:8px;">
                        <select v-model="selezionato" style="flex:1;">
                            <option value="">— seleziona —</option>
                            <option v-for="u in disponibili" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
                        </select>
                        <button class="btn" @click="aggiungi">Condividi</button>
                    </div>
                    <div v-if="withCapabilities" class="caps" style="margin-top:8px;">
                        <label v-for="c in CAPS" :key="c.key" class="cap-line">
                            <input type="checkbox" :value="c.key" v-model="nuoveCapacita" />
                            {{ c.label }}
                        </label>
                        <div class="muted" style="font-size:.8rem;">Lascia deselezionato per condividere con restrizioni.</div>
                    </div>
                </template>
                <p v-else class="muted">Non hai il permesso di condividere questa risorsa.</p>
            </template>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('close')">Chiudi</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.share-row { display: flex; justify-content: space-between; align-items: flex-start; padding: 8px 6px; border-bottom: 1px solid var(--border); }
.share-row:last-child { border-bottom: none; }
.caps { margin-top: 4px; }
.cap-line { display: flex; align-items: center; gap: 6px; font-weight: 400; font-size: .85rem; margin: 2px 0; }
.cap-line input { width: auto; }
.cap-owner { font-size: .8rem; margin-top: 2px; }
.azioni { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
</style>

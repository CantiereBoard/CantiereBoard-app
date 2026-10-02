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
const emit = defineEmits(['close']);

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

function haCap(u, key) {
    if (u.pivot?.role === 'owner') return true;
    return (u.pivot?.capabilities || []).includes(key);
}

async function aggiungi() {
    if (!selezionato.value) return;
    const payload = { user_id: selezionato.value };
    if (props.withCapabilities) payload.capabilities = [...nuoveCapacita.value];
    await api.post(`/${props.resource}/${props.id}/utenti`, payload);
    selezionato.value = '';
    nuoveCapacita.value = [];
    await load();
}

async function toggleCap(u, key) {
    const attuali = new Set(u.pivot?.capabilities || []);
    if (attuali.has(key)) attuali.delete(key); else attuali.add(key);
    await api.put(`/${props.resource}/${props.id}/utenti/${u.id}`, { capabilities: [...attuali] });
    await load();
}

async function rimuovi(userId) {
    await api.delete(`/${props.resource}/${props.id}/utenti/${userId}`);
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
                        <button class="btn btn-light btn-sm"
                                @click="rimuovi(u.id)"
                                :disabled="(withCapabilities && u.pivot?.role === 'owner') || (!withCapabilities && u.id === auth.user?.id)">
                            Revoca
                        </button>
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
</style>

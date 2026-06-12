<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';

const props = defineProps({
    resource: { type: String, required: true }, // 'cantieri' | 'imprese' | 'artigiani'
    id: { type: [String, Number], required: true },
    title: { type: String, default: '' },
});
const emit = defineEmits(['close']);

const auth = useAuthStore();
const tuttiUtenti = ref([]);
const condivisiConIds = ref([]);
const condivisi = ref([]);
const selezionato = ref('');
const loading = ref(true);

async function load() {
    const [usersRes, entityRes] = await Promise.all([
        api.get('/users'),
        api.get(`/${props.resource}/${props.id}`),
    ]);
    tuttiUtenti.value = usersRes.data;
    condivisi.value = entityRes.data.utenti || [];
    condivisiConIds.value = condivisi.value.map((u) => u.id);
    loading.value = false;
}
onMounted(load);

// Utenti selezionabili: quelli non ancora associati
const disponibili = computed(() =>
    tuttiUtenti.value.filter((u) => !condivisiConIds.value.includes(u.id))
);

async function aggiungi() {
    if (!selezionato.value) return;
    await api.post(`/${props.resource}/${props.id}/utenti`, { user_id: selezionato.value });
    selezionato.value = '';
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
                            {{ u.name }} <span class="muted">{{ u.email }}</span>
                            <span v-if="u.is_admin" class="pill" style="margin-left:6px;">admin</span>
                        </div>
                        <button class="btn btn-light btn-sm"
                                @click="rimuovi(u.id)"
                                :disabled="u.id === auth.user?.id">Revoca</button>
                    </div>
                    <div v-if="!condivisi.length" class="muted" style="padding:6px;">Nessun utente associato.</div>
                </div>

                <label>Aggiungi un utente</label>
                <div style="display:flex; gap:8px;">
                    <select v-model="selezionato" style="flex:1;">
                        <option value="">— seleziona —</option>
                        <option v-for="u in disponibili" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
                    </select>
                    <button class="btn" @click="aggiungi">Condividi</button>
                </div>
            </template>

            <div class="modal-actions">
                <button type="button" class="btn btn-light" @click="emit('close')">Chiudi</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.share-row { display: flex; justify-content: space-between; align-items: center; padding: 6px; border-bottom: 1px solid var(--border); }
.share-row:last-child { border-bottom: none; }
</style>

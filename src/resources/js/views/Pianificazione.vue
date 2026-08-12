<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';

const cantieri = ref([]);
const caricamento = ref(true);
const filtro = ref('');

onMounted(async () => {
    // Solo i cantieri su cui la pianificazione è in uso: elencarne altri
    // porterebbe a una pagina che risponde 403.
    cantieri.value = (await api.get('/cantieri', { params: { modulo: 'gantt' } })).data;
    caricamento.value = false;
});

const visibili = computed(() => {
    const q = filtro.value.trim().toLowerCase();
    if (!q) return cantieri.value;

    return cantieri.value.filter((c) => `${c.nome} ${c.comune ?? ''} ${c.committente ?? ''}`
        .toLowerCase()
        .includes(q));
});
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Pianificazione</h1>
                <p class="subtitle" style="margin:0;">
                    Scegli il cantiere di cui pianificare le lavorazioni. Sono gli stessi
                    cantieri dell'anagrafica: quelli su cui carichi anche i documenti.
                </p>
            </div>
        </div>

        <div class="card" style="margin-bottom:16px;">
            <input v-model="filtro" placeholder="Cerca per nome, comune o committente…" />
        </div>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <div v-else-if="!cantieri.length" class="card empty">
            Nessun cantiere con la pianificazione attiva. Creane uno dall'anagrafica
            <router-link :to="{ name: 'cantieri' }">Cantieri</router-link>, poi torna qui
            per pianificarne le lavorazioni.
        </div>

        <div v-else class="griglia">
            <router-link
                v-for="c in visibili"
                :key="c.id"
                :to="{ name: 'pianificazione-cantiere', params: { id: c.id } }"
                class="scheda"
            >
                <strong>{{ c.nome }}</strong>
                <span class="muted">{{ [c.comune, c.committente].filter(Boolean).join(' · ') || '—' }}</span>
                <span class="conteggi">
                    <span class="pill">{{ c.imprese_count }} imprese</span>
                    <span class="pill">{{ c.artigiani_count }} artigiani</span>
                </span>
            </router-link>

            <p v-if="!visibili.length" class="empty">Nessun cantiere corrisponde alla ricerca.</p>
        </div>
    </div>
</template>

<style scoped>
.griglia {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    gap: 14px;
}

.scheda {
    display: flex;
    flex-direction: column;
    gap: 5px;
    padding: 16px 18px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 10px;
    color: inherit;
    transition: border-color .15s, box-shadow .15s;
}

.scheda:hover {
    border-color: var(--primary);
    box-shadow: 0 2px 10px rgba(0, 0, 0, .06);
}

.conteggi { display: flex; gap: 6px; margin-top: 4px; }
</style>

<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';

// Il superadmin vede l'elenco di tutte le organizzazioni, perché amministra
// l'installazione: senza il nome dello studio accanto, le mansioni di partenza
// replicate per ogni tenant sembrano scritte più volte, e senza il filtro
// vanno cercate a occhio in mezzo a quelle degli altri.
const auth = useAuthStore();
const organizzazione = ref(null);

const mansioni = ref([]);

// Il filtro riceve sempre l'elenco intero: è da lì che ricava gli studi fra
// cui scegliere, e da una lista già tagliata ne vedrebbe uno solo.
const visibili = computed(() => (organizzazione.value === null
    ? mansioni.value
    : mansioni.value.filter((m) => m.organizzazione?.id === organizzazione.value)));
const caricamento = ref(true);
const form = ref(null);
const salvando = ref(false);
const errore = ref('');

async function carica() {
    mansioni.value = (await api.get('/mansioni')).data;
    caricamento.value = false;
}
onMounted(carica);

function nuova() {
    errore.value = '';
    form.value = { id: null, nome: '' };
}

function modifica(m) {
    errore.value = '';
    form.value = { id: m.id, nome: m.nome };
}

async function salva() {
    salvando.value = true;
    errore.value = '';

    try {
        if (form.value.id) await api.put(`/mansioni/${form.value.id}`, { nome: form.value.nome });
        else await api.post('/mansioni', { nome: form.value.nome });

        form.value = null;
        await carica();
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvando.value = false;
    }
}

async function elimina(m) {
    const usata = m.imprese_count + m.artigiani_count;
    const avviso = usata
        ? `La mansione "${m.nome}" è assegnata a ${usata} fra imprese e artigiani: eliminandola resteranno senza questa etichetta. Procedere?`
        : `Eliminare la mansione "${m.nome}"?`;

    if (!confirm(avviso)) return;

    await api.delete(`/mansioni/${m.id}`);
    await carica();
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Mansioni</h1>
                <p class="subtitle" style="margin:0;">
                    I mestieri con cui etichettare imprese e artigiani. Servono a
                    ritrovarli in fretta: nelle rispettive pagine si filtra per mansione.
                </p>
            </div>
            <button class="btn" @click="nuova">+ Nuova mansione</button>
        </div>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <FiltroOrganizzazione v-else v-model="organizzazione" :voci="mansioni" />

        <div v-if="!caricamento" class="card" style="padding:0;">
            <table>
                <thead>
                    <tr>
                        <th>Mansione</th>
                        <th v-if="auth.isSuperadmin">Organizzazione</th>
                        <th>Imprese</th><th>Artigiani</th>
                        <th aria-label="Azioni"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="m in visibili" :key="m.id">
                        <td><strong>{{ m.nome }}</strong></td>
                        <td v-if="auth.isSuperadmin" data-label="Organizzazione">
                            {{ m.organizzazione?.nome ?? '—' }}
                        </td>
                        <td data-label="Imprese">{{ m.imprese_count }}</td>
                        <td data-label="Artigiani">{{ m.artigiani_count }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="modifica(m)">Rinomina</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(m)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length">
                        <td :colspan="auth.isSuperadmin ? 5 : 4" class="empty">
                            <template v-if="mansioni.length">Nessuna mansione in questa organizzazione.</template>
                            <template v-else>Nessuna mansione. Creane una per cominciare a etichettare.</template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="form" class="modal-backdrop" @click.self="form = null">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Rinomina mansione' : 'Nuova mansione' }}</h3>
                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="form.nome" required autofocus placeholder="Idraulico, Elettricista, Cartongesso…" />
                    <small v-if="form.id" class="muted">
                        Rinominandola cambia l'etichetta ovunque sia già assegnata.
                    </small>
                </div>
                <p v-if="errore" class="error">{{ errore }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="form = null">Annulla</button>
                    <button class="btn" :disabled="salvando">{{ salvando ? 'Salvataggio…' : 'Salva' }}</button>
                </div>
            </form>
        </div>
    </div>
</template>

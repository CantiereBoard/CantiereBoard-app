<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';

/**
 * Le categorie delle note di cantiere, come le vede un amministratore.
 *
 * Ogni nota ne ha una, e la scheda del cantiere mostra le note divise per
 * categoria, in quest'ordine: in cima la pila che lo studio guarda di più.
 * L'elenco è dello studio, come le etichette delle cose da fare, perché un
 * elenco che ognuno allunga per conto proprio si riempie di sinonimi.
 */

/** Le più probabili, per non costringere a cercare l'emoji altrove. */
const ICONE = ['📝', '📏', '📷', '⚠️', '🦺', '📞', '🤝', '🧱', '💡', '🔧', '📋', '🗓'];

/** Gli stessi colori delle etichette: distinguibili anche di fianco. */
const COLORI = ['#4a7788', '#2f6f4f', '#8a5a2b', '#7a3e6c', '#b4462f', '#3d5a99', '#6b6f2f', '#4d4f57'];

// Il superadmin vede le categorie di tutti gli studi: il nome accanto e il
// filtro servono a non scambiare le due di partenza replicate per ogni studio
// per doppioni. Vedi la stessa scelta in EtichetteDaFare.vue.
const auth = useAuthStore();
const organizzazione = ref(null);

const categorie = ref([]);

const visibili = computed(() => (organizzazione.value === null
    ? categorie.value
    : categorie.value.filter((c) => c.organizzazione?.id === organizzazione.value)));

/** Le categorie dello stesso studio, in ordine: le frecce spostano dentro quelle. */
function stessoStudio(c) {
    return categorie.value.filter((x) => x.organizzazione?.id === c.organizzazione?.id);
}

const caricamento = ref(true);
const form = ref(null);
const salvando = ref(false);
const errore = ref('');

async function carica() {
    categorie.value = (await api.get('/categorie-nota')).data;
    caricamento.value = false;
}
onMounted(carica);

function nuova() {
    errore.value = '';
    form.value = { id: null, nome: '', icona: '📝', colore: COLORI[0] };
}

function modifica(c) {
    errore.value = '';
    form.value = { id: c.id, nome: c.nome, icona: c.icona || '', colore: c.colore, ordine: c.ordine };
}

async function salva() {
    salvando.value = true;
    errore.value = '';

    const corpo = {
        nome: form.value.nome,
        icona: form.value.icona || null,
        colore: form.value.colore,
        ordine: form.value.ordine,
    };

    try {
        if (form.value.id) await api.put(`/categorie-nota/${form.value.id}`, corpo);
        else await api.post('/categorie-nota', corpo);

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

async function elimina(c) {
    // In uso non si elimina: ogni nota ne deve avere una. Lo si dice subito,
    // invece di far confermare per sentirsi dire di no.
    if (c.usi) {
        alert(`La categoria "${c.nome}" ha ${c.usi} ${c.usi === 1 ? 'nota' : 'note'}: non si può eliminare, ma si può rinominare.`);
        return;
    }

    if (!confirm(`Eliminare la categoria "${c.nome}"?`)) return;

    try {
        await api.delete(`/categorie-nota/${c.id}`);
    } catch (e) {
        alert(e.response?.data?.message || 'Eliminazione non riuscita.');
    }
    await carica();
}

/**
 * Sposta una categoria di un posto, scambiandola con la vicina.
 *
 * Si riscrive l'ordine di tutte quelle dello studio, da 1 in su: una creata
 * dopo e una arrivata dalla migrazione potrebbero avere lo stesso numero, e
 * scambiare due numeri uguali non sposterebbe niente.
 */
async function sposta(c, verso) {
    const elenco = [...stessoStudio(c)];
    const i = elenco.findIndex((x) => x.id === c.id);
    const j = i + verso;
    if (j < 0 || j >= elenco.length) return;

    [elenco[i], elenco[j]] = [elenco[j], elenco[i]];

    try {
        await Promise.all(elenco.map((x, k) => api.put(`/categorie-nota/${x.id}`, {
            nome: x.nome, icona: x.icona, colore: x.colore, ordine: k + 1,
        })));
    } catch (e) {
        alert(e.response?.data?.message || 'Non sono riuscito a cambiare l\'ordine.');
    }
    await carica();
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Categorie delle note</h1>
                <p class="subtitle" style="margin:0;">
                    Di che nota si tratta: appunto, rilievo… Chi scrive una nota di
                    cantiere ne deve scegliere una, e le note si leggono divise per
                    categoria, in quest'ordine. L'elenco lo decidi tu: poche categorie
                    condivise dividono il taccuino, un elenco che si allunga da solo si
                    riempie di sinonimi.
                </p>
            </div>
            <button class="btn" @click="nuova">+ Nuova categoria</button>
        </div>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <FiltroOrganizzazione v-else v-model="organizzazione" :voci="categorie" />

        <div v-if="!caricamento" class="card" style="padding:0;">
            <table>
                <thead>
                    <tr>
                        <th>Categoria</th>
                        <th v-if="auth.isSuperadmin">Organizzazione</th>
                        <th>In uso su</th>
                        <th aria-label="Azioni"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="c in visibili" :key="c.id">
                        <td>
                            <span class="etichetta" :style="{ background: c.colore }">
                                <span v-if="c.icona">{{ c.icona }}</span> {{ c.nome }}
                            </span>
                        </td>
                        <td v-if="auth.isSuperadmin" data-label="Organizzazione">
                            {{ c.organizzazione?.nome ?? '—' }}
                        </td>
                        <td data-label="In uso su">{{ c.usi }} {{ c.usi === 1 ? 'nota' : 'note' }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" title="Più in alto" aria-label="Più in alto"
                                    :disabled="stessoStudio(c)[0]?.id === c.id" @click="sposta(c, -1)">↑</button>
                            <button class="btn btn-light btn-sm" title="Più in basso" aria-label="Più in basso"
                                    :disabled="stessoStudio(c).at(-1)?.id === c.id" @click="sposta(c, 1)">↓</button>
                            <button class="btn btn-light btn-sm" @click="modifica(c)">Modifica</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(c)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length">
                        <td :colspan="auth.isSuperadmin ? 4 : 3" class="empty">
                            <template v-if="categorie.length">Nessuna categoria in questa organizzazione.</template>
                            <template v-else>
                                Nessuna categoria: senza, non si possono scrivere note. Creane
                                almeno una — appunto, rilievo.
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="form" class="modal-backdrop" @click.self="form = null">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica categoria' : 'Nuova categoria' }}</h3>

                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="form.nome" required maxlength="40" autofocus
                           placeholder="Appunto, Rilievo, Sicurezza…" />
                    <small v-if="form.id" class="muted">
                        Rinominandola cambia il nome della pila su tutte le note che già ci stanno.
                    </small>
                </div>

                <div class="form-field">
                    <label>Icona</label>
                    <div class="scelte">
                        <button v-for="i in ICONE" :key="i" type="button"
                                class="scelta-icona" :class="{ scelta: form.icona === i }"
                                @click="form.icona = i">{{ i }}</button>
                    </div>
                    <input v-model="form.icona" maxlength="16" placeholder="oppure incollane un'altra…" />
                </div>

                <div class="form-field">
                    <label>Colore</label>
                    <div class="scelte">
                        <button v-for="c in COLORI" :key="c" type="button"
                                class="scelta-colore" :class="{ scelta: form.colore === c }"
                                :style="{ background: c }" :aria-label="c"
                                @click="form.colore = c"></button>
                        <input v-model="form.colore" type="color" class="pennello" aria-label="Colore libero" />
                    </div>
                </div>

                <p class="muted" style="margin:0;">
                    Anteprima:
                    <span class="etichetta" :style="{ background: form.colore }">
                        <span v-if="form.icona">{{ form.icona }}</span> {{ form.nome || 'Categoria' }}
                    </span>
                </p>

                <p v-if="errore" class="error">{{ errore }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="form = null">Annulla</button>
                    <button class="btn" :disabled="salvando">{{ salvando ? 'Salvataggio…' : 'Salva' }}</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
.etichetta {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 10px;
    border-radius: 999px;
    color: #fff;
    font-size: .8rem;
    font-weight: 600;
}

.scelte { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }

.scelta-icona {
    font-size: 1.1rem;
    line-height: 1;
    padding: 6px 8px;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 8px;
    cursor: pointer;
}

.scelta-colore {
    width: 28px;
    height: 28px;
    border-radius: 999px;
    border: 2px solid transparent;
    cursor: pointer;
}

.scelta-icona.scelta, .scelta-colore.scelta { border-color: #1f2a36; }

.pennello { width: 44px; height: 28px; padding: 0; border-radius: 8px; }
</style>

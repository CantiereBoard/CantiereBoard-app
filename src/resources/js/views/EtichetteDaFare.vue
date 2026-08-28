<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';

/**
 * Le etichette delle cose da fare in studio, come le vede un amministratore.
 *
 * Poche voci condivise da tutta l'organizzazione: chi guarda la lista alla
 * scrivania sceglie cosa fare adesso in base al genere di lavoro — una
 * telefonata sta in tre minuti, un disegno vuole mezza giornata — e per
 * riconoscerlo a colpo d'occhio servono un'emoji e un colore, non una parola
 * da leggere.
 */

/** Le più probabili, per non costringere a cercare l'emoji altrove. */
const ICONE = ['📞', '✉️', '📐', '🏛', '💶', '📋', '🔍', '🖨', '📎', '⚠️', '🗓', '🤝'];

/** Colori distinguibili anche di fianco, in una riga di etichette piccole. */
const COLORI = ['#4a7788', '#2f6f4f', '#8a5a2b', '#7a3e6c', '#b4462f', '#3d5a99', '#6b6f2f', '#4d4f57'];

// Il superadmin vede l'elenco di tutte le organizzazioni, perché amministra
// l'installazione: senza il nome dello studio accanto, le sei etichette di
// partenza replicate per ogni tenant sembrano sei etichette scritte due volte,
// e senza il filtro vanno cercate a occhio in mezzo a quelle degli altri.
const auth = useAuthStore();
const organizzazione = ref(null);

const etichette = ref([]);

// Il filtro riceve sempre l'elenco intero: è da lì che ricava gli studi fra
// cui scegliere, e da una lista già tagliata ne vedrebbe uno solo.
const visibili = computed(() => (organizzazione.value === null
    ? etichette.value
    : etichette.value.filter((e) => e.organizzazione?.id === organizzazione.value)));
const caricamento = ref(true);
const form = ref(null);
const salvando = ref(false);
const errore = ref('');

async function carica() {
    etichette.value = (await api.get('/etichette-da-fare')).data;
    caricamento.value = false;
}
onMounted(carica);

function nuova() {
    errore.value = '';
    form.value = { id: null, nome: '', icona: '📞', colore: COLORI[0] };
}

function modifica(e) {
    errore.value = '';
    form.value = { id: e.id, nome: e.nome, icona: e.icona || '', colore: e.colore };
}

async function salva() {
    salvando.value = true;
    errore.value = '';

    const corpo = {
        nome: form.value.nome,
        icona: form.value.icona || null,
        colore: form.value.colore,
    };

    try {
        if (form.value.id) await api.put(`/etichette-da-fare/${form.value.id}`, corpo);
        else await api.post('/etichette-da-fare', corpo);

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

async function elimina(e) {
    const avviso = e.usi
        ? `L'etichetta "${e.nome}" è su ${e.usi} cose da fare: eliminandola resteranno senza. Procedere?`
        : `Eliminare l'etichetta "${e.nome}"?`;

    if (!confirm(avviso)) return;

    await api.delete(`/etichette-da-fare/${e.id}`);
    await carica();
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Etichette da fare</h1>
                <p class="subtitle" style="margin:0;">
                    Il genere di lavoro delle cose da fare <strong>in studio</strong>:
                    telefonata, mail, disegno, pratica… Le sceglie chi scrive la voce,
                    ma l'elenco lo decidi tu: poche etichette condivise si usano, un
                    elenco che si allunga da solo si riempie di sinonimi.
                </p>
            </div>
            <button class="btn" @click="nuova">+ Nuova etichetta</button>
        </div>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <FiltroOrganizzazione v-else v-model="organizzazione" :voci="etichette" />

        <div v-if="!caricamento" class="card" style="padding:0;">
            <table>
                <thead>
                    <tr>
                        <th>Etichetta</th>
                        <th v-if="auth.isSuperadmin">Organizzazione</th>
                        <th>In uso su</th>
                        <th aria-label="Azioni"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="e in visibili" :key="e.id">
                        <td>
                            <span class="etichetta" :style="{ background: e.colore }">
                                <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                            </span>
                        </td>
                        <td v-if="auth.isSuperadmin" data-label="Organizzazione">
                            {{ e.organizzazione?.nome ?? '—' }}
                        </td>
                        <td data-label="In uso su">{{ e.usi }} {{ e.usi === 1 ? 'voce' : 'voci' }}</td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="modifica(e)">Modifica</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(e)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length">
                        <td :colspan="auth.isSuperadmin ? 4 : 3" class="empty">
                            <template v-if="etichette.length">Nessuna etichetta in questa organizzazione.</template>
                            <template v-else>
                                Nessuna etichetta. Creane qualcuna — telefonata, mail, disegno —
                                e compariranno fra le cose da fare in studio.
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="form" class="modal-backdrop" @click.self="form = null">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica etichetta' : 'Nuova etichetta' }}</h3>

                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="form.nome" required maxlength="40" autofocus
                           placeholder="Telefonata, Mail, Disegno…" />
                    <small v-if="form.id" class="muted">
                        Rinominandola cambia l'etichetta ovunque sia già messa.
                    </small>
                </div>

                <div class="form-field">
                    <label>Icona</label>
                    <div class="scelte">
                        <button v-for="i in ICONE" :key="i" type="button"
                                class="scelta-icona" :class="{ scelta: form.icona === i }"
                                @click="form.icona = i">{{ i }}</button>
                    </div>
                    <!-- Il campo libero resta: l'elenco qui sopra copre i casi
                         frequenti, non tutti quelli che uno studio può avere. -->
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
                        <span v-if="form.icona">{{ form.icona }}</span> {{ form.nome || 'Etichetta' }}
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

/* Il bordo scuro dice quale è scelto senza spostare niente di posto. */
.scelta-icona.scelta, .scelta-colore.scelta { border-color: #1f2a36; }

.pennello { width: 44px; height: 28px; padding: 0; border-radius: 8px; }
</style>

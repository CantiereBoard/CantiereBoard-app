<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import ShareModal from '../components/ShareModal.vue';
import ConversioneAnagrafica from '../components/ConversioneAnagrafica.vue';
import FiltriElenco from '../components/FiltriElenco.vue';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';

import ContattiAnagrafica from '../components/ContattiAnagrafica.vue';
import { contattiPerModulo } from '../lib/contatti';
import RiassuntoContatti from '../components/RiassuntoContatti.vue';

const auth = useAuthStore();

const condividi = ref(null);
// L'anagrafica che si sta convertendo nell'altra specie, null = nessuna.
const conversione = ref(null);

async function conclusaConversione() {
    conversione.value = null;
    await load();
}
 // artigiano da condividere

const artigiani = ref([]);
// Filtri dell'elenco: viaggiano al server invece di essere applicati qui,
// così restano corretti anche quando le righe non ci stanno tutte in memoria.
const ricerca = ref('');
const mansioniAttive = ref([]);
const mansioni = ref([]);
const showModal = ref(false);
const saving = ref(false);
const form = ref(blank());

function blank() {
    return { id: null, nome: '', cognome: '', ragione_sociale: '', partita_iva: '', codice_fiscale: '', pec: '', indirizzo: '', comune: '', note: '', mansioni: [], indirizzi_email: [], referenti: [] };
}



/** Gli studi presenti nell'elenco: servono solo a scrivere il nome in cima. */
const elencoOrganizzazioni = computed(() => {
    const viste = new Map();

    for (const voce of artigiani.value) {
        if (voce.organizzazione) viste.set(voce.organizzazione.id, voce.organizzazione);
    }

    return [...viste.values()];
});
/**
 * Il nome dell'organizzazione, per dire con precisione dove arriva la
 * condivisione: l'anagrafica è comune ai cantieri **di questa organizzazione**,
 * non del mondo. Su un'installazione singola è comunque il nome che l'utente
 * riconosce.
 *
 * Il superadmin fa eccezione: la pagina gli mostra le righe di tutti gli
 * studi, e scriverci il nome del suo direbbe una cosa falsa proprio in cima
 * a un elenco che lo smentisce riga per riga. Scelto uno studio nel filtro,
 * il nome torna a essere quello.
 */
const organizzazione = computed(() => {
    if (auth.isSuperadmin) {
        const scelto = elencoOrganizzazioni.value.find((o) => o.id === organizzazioneScelta.value);

        return scelto?.nome ?? 'tutte le organizzazioni';
    }

    return auth.organization?.nome ?? 'questa organizzazione';
});

async function load() {
    const params = { q: ricerca.value || undefined };

    if (mansioniAttive.value.length) {
        // Un'etichetta sola può valere per più studi: si mandano tutti i suoi id.
        params.mansioni = mansioniAttive.value.flatMap(
            (id) => mansioniPerNome.value.find((m) => m.id === id)?.ids ?? [id]
        );
    }

    artigiani.value = (await api.get('/artigiani', { params })).data;
}

// Ogni cambio di filtro ricarica: il debounce sta nel componente dei filtri.
// Il taglio del superadmin, come nelle imprese.
const organizzazioneScelta = ref(null);
const proprietarioScelto = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(
    artigiani.value, organizzazioneScelta.value, proprietarioScelto.value
));


/**
 * Le mansioni fra cui scegliere, raggruppate per nome.
 *
 * Il catalogo di partenza è lo stesso per ogni studio, quindi il superadmin
 * vedeva «Elettricista» ripetuto una volta per organizzazione, e sceglierne
 * uno filtrava le artigiani di quel solo studio. Un'etichetta per nome, che si
 * porta dietro tutti gli id omonimi: il filtro accetta più id e vale come
 * «almeno una di queste».
 *
 * Scelto uno studio, restano le sue.
 */
const mansioniPerNome = computed(() => {
    const dentro = organizzazioneScelta.value === null
        ? mansioni.value
        : mansioni.value.filter((m) => m.organizzazione?.id === organizzazioneScelta.value);

    const per = new Map();

    for (const m of dentro) {
        const voce = per.get(m.nome) ?? { id: m.id, nome: m.nome, ids: [] };
        voce.ids.push(m.id);
        per.set(m.nome, voce);
    }

    return [...per.values()];
});

// Cambiando studio una mansione scelta può non esserci più: si toglie, o
// l'elenco resterebbe vuoto per un filtro che non si vede più.
watch(organizzazioneScelta, () => {
    const presenti = mansioniPerNome.value.map((m) => m.id);

    mansioniAttive.value = mansioniAttive.value.filter((id) => presenti.includes(id));
});

watch(ricerca, load);
watch(mansioniAttive, load);

onMounted(async () => {
    mansioni.value = (await api.get('/mansioni')).data;
    await load();
});

function nuovo() { form.value = blank(); showModal.value = true; }
function modifica(a) {
    form.value = { ...a, mansioni: (a.mansioni ?? []).map((m) => m.id), ...contattiPerModulo(a) };
    showModal.value = true;
}

async function salva() {
    saving.value = true;
    try {
        if (form.value.id) {
            await api.put(`/artigiani/${form.value.id}`, form.value);
        } else {
            await api.post('/artigiani', form.value);
        }
        showModal.value = false;
        await load();
    } finally {
        saving.value = false;
    }
}

async function archivia(a) {
    if (!confirm(`Archiviare «${`${a.cognome} ${a.nome}`}»? Sparirà dagli elenchi correnti ma non viene eliminato: lo ritrovi nell'Archivio e puoi ripristinarlo.`)) return;

    await api.post(`/artigiani/${a.id}/archivia`);
    await load();
}

async function elimina(a) {
    if (!confirm(`Eliminare l'artigiano "${a.cognome} ${a.nome}"? Verranno eliminati anche i suoi documenti.`)) return;
    try {
        await api.delete(`/artigiani/${a.id}`);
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
                <h1>Artigiani</h1>
                <p class="subtitle" style="margin:0;">
                    Lavoratori autonomi. Anagrafica di <strong>{{ organizzazione }}</strong>:
                    un artigiano si registra una volta sola e si riusa su tutti i cantieri
                    dell'organizzazione.
                    <template v-if="!auth.isAdmin">
                        Qui vedi quelli che hai creato o che ti sono stati condivisi.
                    </template>
                </p>
            </div>
            <button class="btn" @click="nuovo">+ Nuovo artigiano</button>
        </div>

        <FiltriElenco
            v-model:q="ricerca"
            v-model:mansioni-attive="mansioniAttive"
            :mansioni="mansioniPerNome"
            segnaposto="Cerca per nome, mansione, partita IVA, comune…"
            :risultati="visibili.length"
        />

        <FiltroOrganizzazione
            v-model="organizzazioneScelta"
            v-model:proprietario="proprietarioScelto"
            :voci="artigiani"
            con-proprietario
        />

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nominativo</th><th>Mansioni</th><th>P. IVA</th><th>Contatti</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="a in visibili" :key="a.id">
                        <td>
                            <strong>{{ a.cognome }} {{ a.nome }}</strong>
                            <div v-if="a.ragione_sociale" class="muted piccolo">{{ a.ragione_sociale }}</div>
                        </td>
                        <td data-label="Mansioni">
                            <span v-for="m in (a.mansioni ?? [])" :key="m.id" class="pill" style="margin:0 4px 3px 0; display:inline-block;">
                                {{ m.nome }}
                            </span>
                            <span v-if="!(a.mansioni ?? []).length" class="muted">—</span>
                        </td>
                        <td data-label="P. IVA">{{ a.partita_iva || '—' }}</td>
                        <td data-label="Contatti"><RiassuntoContatti :entita="a" /></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="condividi = a">Condividi</button>
                            <button class="btn btn-light btn-sm" @click="modifica(a)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(a)">Archivia</button>
                            <!-- Inserita nel posto sbagliato, o cambiata:
                                 vedi ConversioneAnagrafica. -->
                            <button class="btn btn-light btn-sm" @click="conversione = a">Converti in impresa</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(a)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length"><td colspan="5" class="empty">Nessun artigiano corrisponde ai filtri.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica artigiano' : 'Nuovo artigiano' }}</h3>
                <div class="form-row">
                    <div><label>Cognome *</label><input v-model="form.cognome" required /></div>
                    <div><label>Nome *</label><input v-model="form.nome" required /></div>
                </div>
                <!-- Anche un artigiano fattura con la sua ditta individuale. Il
                     nominativo però resta quello della persona: è così che lo
                     si cerca e così che compare nel gantt e nel computo. -->
                <div class="form-field">
                    <label>Ragione sociale</label>
                    <input v-model="form.ragione_sociale" placeholder="la ditta individuale, se ce l'ha" />
                </div>
                <div class="form-row">
                    <div><label>Partita IVA</label><input v-model="form.partita_iva" /></div>
                    <div><label>Codice fiscale</label><input v-model="form.codice_fiscale" /></div>
                </div>
                <!-- Più indirizzi e più referenti: vedi ContattiAnagrafica. -->
                <ContattiAnagrafica v-model:indirizzi="form.indirizzi_email" v-model:referenti="form.referenti" />
                <div class="form-field"><label>PEC</label><input v-model="form.pec" type="email" /></div>
                <div class="form-row">
                    <div><label>Indirizzo</label><input v-model="form.indirizzo" /></div>
                    <div><label>Comune</label><input v-model="form.comune" /></div>
                </div>
                <div class="form-field">
                    <label>Mansioni</label>
                    <div class="scelta-mansioni">
                        <button
                            v-for="m in mansioni"
                            :key="m.id"
                            type="button"
                            class="tag"
                            :class="{ attivo: form.mansioni.includes(m.id) }"
                            @click="form.mansioni = form.mansioni.includes(m.id)
                                ? form.mansioni.filter((x) => x !== m.id)
                                : [...form.mansioni, m.id]"
                        >{{ m.nome }}</button>
                    </div>
                    <small v-if="!mansioni.length" class="muted">
                        Nessuna mansione definita. Le gestisce un amministratore dalla
                        pagina Mansioni.
                    </small>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">Salva</button>
                </div>
            </form>
        </div>

        <ConversioneAnagrafica
            v-if="conversione"
            tipo="artigiano"
            :entita="conversione"
            @convertita="conclusaConversione"
            @chiudi="conversione = null"
        />

        <ShareModal v-if="condividi" resource="artigiani" :id="condividi.id" with-capabilities
                    :title="`${condividi.cognome} ${condividi.nome}`" @close="condividi = null" />
    </div>
</template>

<style scoped>
/* Le mansioni si scelgono a vista, come etichette da accendere: un menu a
   selezione multipla nasconderebbe quali sono attive. */
.scelta-mansioni {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.tag {
    padding: 5px 12px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    font-size: 12.5px;
    color: #44505d;
    cursor: pointer;
}

.tag:hover { border-color: var(--primary); }

/* La ditta sotto al nominativo: si legge se serve, non ruba la riga. */
.piccolo { font-size: .84rem; }

.tag.attivo {
    background: var(--primary);
    border-color: var(--primary);
    color: #fff;
    font-weight: 600;
}
</style>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import ConversioneAnagrafica from '../components/ConversioneAnagrafica.vue';
import CampoNomeMaestranza from '../components/CampoNomeMaestranza.vue';
import AvvisoDoppioni from '../components/AvvisoDoppioni.vue';
import UnisciMaestranze from '../components/UnisciMaestranze.vue';
import EliminaMaestranza from '../components/EliminaMaestranza.vue';
import FiltriElenco from '../components/FiltriElenco.vue';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';

import ContattiAnagrafica from '../components/ContattiAnagrafica.vue';
import { contattiPerModulo } from '../lib/contatti';
import RiassuntoContatti from '../components/RiassuntoContatti.vue';

const auth = useAuthStore();

// L'anagrafica che si sta convertendo nell'altra specie, null = nessuna.
const conversione = ref(null);

async function conclusaConversione() {
    conversione.value = null;
    await load();
}
 // artigiano da condividere

const artigiani = ref([]);
// Gli archiviati stanno in fondo alla stessa pagina, in una sezione chiusa:
// come nelle imprese.
const archiviati = ref([]);
const mostraArchivio = ref(false);

// L'artigiano che si sta unendo a un altro, e quello che si sta togliendo.
const unione = ref(null);
const eliminazione = ref(null);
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

    // Due chiamate: l'elenco corrente e l'archivio sono due insiemi distinti
    // lato server, e così i filtri valgono per entrambi.
    const [correnti, archivio] = await Promise.all([
        api.get('/artigiani', { params }),
        api.get('/artigiani', { params: { ...params, archiviati: 1 } }),
    ]);

    artigiani.value = correnti.data;
    archiviati.value = archivio.data;
}

// Ogni cambio di filtro ricarica: il debounce sta nel componente dei filtri.
// Il taglio del superadmin, come nelle imprese.
const organizzazioneScelta = ref(null);
const proprietarioScelto = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(
    artigiani.value, organizzazioneScelta.value, proprietarioScelto.value
));

const archiviatiVisibili = computed(() => filtraPerOrganizzazione(
    archiviati.value, organizzazioneScelta.value, proprietarioScelto.value
));

/** Fra chi scegliere quando si unisce o si sostituisce: tutti, archivio compreso. */
const tutti = computed(() => [...artigiani.value, ...archiviati.value]);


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

async function ripristina(a) {
    await api.delete(`/artigiani/${a.id}/archivia`);
    await load();
}

/** Dal modulo alla scheda che già c'era: vedi ImpreseList. */
async function apriEsistente(doppione) {
    const presente = tutti.value.find((a) => a.id === doppione.id);

    if (!presente) return;

    if (presente.archiviato_il) await ripristina(presente);

    modifica(tutti.value.find((a) => a.id === doppione.id) ?? presente);
}

async function conclusa() {
    unione.value = null;
    eliminazione.value = null;
    await load();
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
                    dell'organizzazione. La vedono tutti i colleghi: è la rubrica
                    dello studio, non la tua.
                </p>
            </div>
            <button v-if="auth.canWrite" class="btn" @click="nuovo">+ Nuovo artigiano</button>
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
                        <td class="azioni">
                            <template v-if="auth.canWrite">
                            <button class="btn btn-light btn-sm" @click="modifica(a)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(a)">Archivia</button>
                            <!-- Inserita nel posto sbagliato, o cambiata:
                                 vedi ConversioneAnagrafica. -->
                            <button class="btn btn-light btn-sm" @click="conversione = a">Converti in impresa</button>
                            <!-- Lo stesso artigiano scritto due volte: si
                                 uniscono invece di eliminarne uno. -->
                            <button class="btn btn-light btn-sm" @click="unione = a">Unisci</button>
                            <button class="btn btn-danger btn-sm" @click="eliminazione = a">Elimina</button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length && !archiviatiVisibili.length"><td colspan="5" class="empty">Nessun artigiano corrisponde ai filtri.</td></tr>
                    <tr v-else-if="!visibili.length"><td colspan="5" class="empty">Nessun artigiano attivo corrisponde ai filtri: guarda in archivio, qui sotto.</td></tr>

                    <!-- L'archivio in fondo alla stessa tabella, chiuso: vedi
                         ImpreseList. -->
                    <tr v-if="archiviatiVisibili.length" class="riga-archivio">
                        <td colspan="5">
                            <button type="button" class="apri-archivio" @click="mostraArchivio = !mostraArchivio">
                                {{ mostraArchivio ? '▾' : '▸' }}
                                In archivio ({{ archiviatiVisibili.length }})
                            </button>
                        </td>
                    </tr>
                    <tr v-for="a in (mostraArchivio ? archiviatiVisibili : [])" :key="`arch-${a.id}`" class="archiviata">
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
                        <td class="azioni">
                            <template v-if="auth.canWrite">
                            <button class="btn btn-light btn-sm" @click="ripristina(a)">Ripristina</button>
                            <button class="btn btn-light btn-sm" @click="unione = a">Unisci</button>
                            <button class="btn btn-danger btn-sm" @click="eliminazione = a">Elimina</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica artigiano' : 'Nuovo artigiano' }}</h3>
                <!-- Il cognome propone chi c'è già: è da lì che si cerca una
                     persona in un elenco. Vedi CampoNomeMaestranza. -->
                <div class="form-row">
                    <CampoNomeMaestranza
                        v-model="form.cognome"
                        tipo="artigiano"
                        etichetta="Cognome"
                        obbligatorio
                        :escludi="form.id"
                        @scelta="apriEsistente"
                    />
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
                <!-- E qui l'altro caso: nome scritto diverso, persona uguale. -->
                <AvvisoDoppioni tipo="artigiano" :campi="form" :escludi="form.id" @apri="apriEsistente" />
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

        <UnisciMaestranze
            v-if="unione"
            tipo="artigiano"
            :entita="unione"
            :candidate="tutti"
            @unite="conclusa"
            @chiudi="unione = null"
        />

        <EliminaMaestranza
            v-if="eliminazione"
            tipo="artigiano"
            :entita="eliminazione"
            :candidate="tutti"
            @eliminata="conclusa"
            @chiudi="eliminazione = null"
        />

    </div>
</template>

<style scoped>
/* I pulsanti di riga vanno a capo invece di sbordare: sono cinque, e su una
   riga sola l'ultimo — che è «Elimina» — finiva fuori dalla scheda. */
.azioni {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 4px;
}

/* La riga che apre l'archivio: un separatore, non una voce dell'elenco. */
.riga-archivio td { background: #f3f6f9; padding: 0; }

.apri-archivio {
    width: 100%;
    padding: 8px 12px;
    border: 0;
    background: none;
    text-align: left;
    font-size: .85rem;
    font-weight: 600;
    color: #5a6672;
    cursor: pointer;
}

/* Archiviato: si legge, ma non chiede attenzione come gli altri. */
.archiviata > td { opacity: .62; }
.archiviata > td:last-child { opacity: 1; }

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

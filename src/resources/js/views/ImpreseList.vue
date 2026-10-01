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
import Recapito from '../components/Recapito.vue';

const auth = useAuthStore();

const condividi = ref(null);
// L'anagrafica che si sta convertendo nell'altra specie, null = nessuna.
const conversione = ref(null);

async function conclusaConversione() {
    conversione.value = null;
    await load();
}
 // impresa da condividere

const imprese = ref([]);
// Filtri dell'elenco: viaggiano al server invece di essere applicati qui,
// così restano corretti anche quando le righe non ci stanno tutte in memoria.
const ricerca = ref('');
const mansioniAttive = ref([]);
const mansioni = ref([]);
const showModal = ref(false);
const saving = ref(false);
const form = ref(blank());

function blank() {
    return { id: null, ragione_sociale: '', partita_iva: '', codice_fiscale: '', pec: '', indirizzo: '', comune: '', note: '', mansioni: [], indirizzi_email: [], referenti: [] };
}



/** Gli studi presenti nell'elenco: servono solo a scrivere il nome in cima. */
const elencoOrganizzazioni = computed(() => {
    const viste = new Map();

    for (const voce of imprese.value) {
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

    imprese.value = (await api.get('/imprese', { params })).data;
}

// Il taglio del superadmin, che vede le anagrafiche di tutti gli studi.
const organizzazioneScelta = ref(null);
const proprietarioScelto = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(
    imprese.value, organizzazioneScelta.value, proprietarioScelto.value
));


/**
 * Le mansioni fra cui scegliere, raggruppate per nome.
 *
 * Il catalogo di partenza è lo stesso per ogni studio, quindi il superadmin
 * vedeva «Elettricista» ripetuto una volta per organizzazione, e sceglierne
 * uno filtrava le imprese di quel solo studio. Un'etichetta per nome, che si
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

// Ogni cambio di filtro ricarica: il debounce sta nel componente dei filtri.
watch(ricerca, load);
watch(mansioniAttive, load);

onMounted(async () => {
    mansioni.value = (await api.get('/mansioni')).data;
    await load();
});

function nuovo() { form.value = blank(); showModal.value = true; }
function modifica(i) {
    // Le mansioni arrivano come oggetti dalla relazione; il modulo lavora
    // con i soli id, che è ciò che il backend si aspetta indietro.
    form.value = { ...i, mansioni: (i.mansioni ?? []).map((m) => m.id), ...contattiPerModulo(i) };
    showModal.value = true;
}

async function salva() {
    saving.value = true;
    try {
        if (form.value.id) {
            await api.put(`/imprese/${form.value.id}`, form.value);
        } else {
            await api.post('/imprese', form.value);
        }
        showModal.value = false;
        await load();
    } finally {
        saving.value = false;
    }
}

async function archivia(i) {
    if (!confirm(`Archiviare «${i.ragione_sociale}»? Sparirà dagli elenchi correnti ma non viene eliminato: lo ritrovi nell'Archivio e puoi ripristinarlo.`)) return;

    await api.post(`/imprese/${i.id}/archivia`);
    await load();
}

async function elimina(i) {
    if (!confirm(`Eliminare l'impresa "${i.ragione_sociale}"? Verranno eliminati anche i suoi documenti.`)) return;
    try {
        await api.delete(`/imprese/${i.id}`);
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
                <h1>Imprese</h1>
                <p class="subtitle" style="margin:0;">
                    Anagrafica di <strong>{{ organizzazione }}</strong>: un'impresa si
                    registra una volta sola e si riusa su tutti i cantieri
                    dell'organizzazione.
                    <template v-if="!auth.isAdmin">
                        Qui vedi quelle che hai creato o che ti sono state condivise.
                    </template>
                </p>
            </div>
            <button class="btn" @click="nuovo">+ Nuova impresa</button>
        </div>

        <FiltriElenco
            v-model:q="ricerca"
            v-model:mansioni-attive="mansioniAttive"
            :mansioni="mansioniPerNome"
            segnaposto="Cerca per ragione sociale, partita IVA, comune, referente…"
            :risultati="visibili.length"
        />

        <FiltroOrganizzazione
            v-model="organizzazioneScelta"
            v-model:proprietario="proprietarioScelto"
            :voci="imprese"
            con-proprietario
        />

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Ragione sociale</th><th>P. IVA</th><th>Mansioni</th><th>Referente</th><th>Contatti</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="i in visibili" :key="i.id">
                        <td><strong>{{ i.ragione_sociale }}</strong></td>
                        <td data-label="P. IVA">{{ i.partita_iva || '—' }}</td>
                        <td data-label="Mansioni">
                            <span v-for="m in (i.mansioni ?? [])" :key="m.id" class="pill" style="margin:0 4px 3px 0; display:inline-block;">
                                {{ m.nome }}
                            </span>
                            <span v-if="!(i.mansioni ?? []).length" class="muted">—</span>
                        </td>
                        <td data-label="Referente">
                            <template v-if="i.referenti?.length">
                                <!-- Il nome e il numero sono due cose: prima si cerca a
                                     occhio il nome, poi si telefona. Prima il numero
                                     compariva solo se il referente non aveva un nome. -->
                                <span class="referente">
                                    <span v-if="i.referenti[0].nome">
                                        {{ i.referenti[0].nome }}
                                        <span v-if="i.referenti.length > 1" class="muted">(+{{ i.referenti.length - 1 }})</span>
                                    </span>
                                    <Recapito v-if="i.referenti[0].telefono" tipo="telefono"
                                              :valore="i.referenti[0].telefono" />
                                </span>
                            </template>
                            <template v-else>—</template>
                        </td>
                        <td data-label="Contatti"><RiassuntoContatti :entita="i" /></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="condividi = i">Condividi</button>
                            <button class="btn btn-light btn-sm" @click="modifica(i)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(i)">Archivia</button>
                            <!-- Inserita nel posto sbagliato, o cambiata:
                                 vedi ConversioneAnagrafica. -->
                            <button class="btn btn-light btn-sm" @click="conversione = i">Converti in artigiano</button>
                            <button class="btn btn-danger btn-sm" @click="elimina(i)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length"><td colspan="6" class="empty">Nessuna impresa corrisponde ai filtri.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica impresa' : 'Nuova impresa' }}</h3>
                <div class="form-field"><label>Ragione sociale *</label><input v-model="form.ragione_sociale" required /></div>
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
            tipo="impresa"
            :entita="conversione"
            @convertita="conclusaConversione"
            @chiudi="conversione = null"
        />

        <ShareModal v-if="condividi" resource="imprese" :id="condividi.id" with-capabilities
                    :title="condividi.ragione_sociale" @close="condividi = null" />
    </div>
</template>

<style scoped>
/* Il nome sopra, il numero sotto: incollati sulla stessa riga si leggevano
   come un'unica stringa. */
.referente { display: inline-flex; flex-direction: column; align-items: flex-start; gap: 2px; }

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

.tag.attivo {
    background: var(--primary);
    border-color: var(--primary);
    color: #fff;
    font-weight: 600;
}
</style>

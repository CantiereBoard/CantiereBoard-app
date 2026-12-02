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
import Recapito from '../components/Recapito.vue';

const auth = useAuthStore();

// L'anagrafica che si sta convertendo nell'altra specie, null = nessuna.
const conversione = ref(null);

async function conclusaConversione() {
    conversione.value = null;
    await load();
}
 // impresa da condividere

const imprese = ref([]);
// Gli archiviati stanno in fondo alla stessa pagina, in una sezione chiusa: non
// sono lavoro di tutti i giorni, ma cercarli in un'altra pagina quando si sta
// riordinando l'anagrafica vuol dire perdere il filo. Vedi la sezione in fondo.
const archiviate = ref([]);
const mostraArchivio = ref(false);

// L'impresa che si sta unendo a un'altra, e quella che si sta togliendo.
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

    // Due chiamate perché l'elenco corrente e l'archivio sono due insiemi
    // distinti lato server (vedi ImpresaController::index): così i filtri
    // valgono per entrambi senza che il browser debba separarli.
    const [correnti, archivio] = await Promise.all([
        api.get('/imprese', { params }),
        api.get('/imprese', { params: { ...params, archiviati: 1 } }),
    ]);

    imprese.value = correnti.data;
    archiviate.value = archivio.data;
}

// Il taglio del superadmin, che vede le anagrafiche di tutti gli studi.
const organizzazioneScelta = ref(null);
const proprietarioScelto = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(
    imprese.value, organizzazioneScelta.value, proprietarioScelto.value
));

const archiviateVisibili = computed(() => filtraPerOrganizzazione(
    archiviate.value, organizzazioneScelta.value, proprietarioScelto.value
));

/**
 * Fra chi scegliere quando si unisce o si sostituisce: tutte, archiviate
 * comprese.
 *
 * L'archivio ci sta dentro di proposito — un doppione nasce proprio perché
 * quello che c'era non si vedeva più — e i filtri dell'elenco no: si sta
 * cercando una scheda precisa, e una mansione spuntata in cima alla pagina non
 * c'entra niente con quella ricerca.
 */
const tutte = computed(() => [...imprese.value, ...archiviate.value]);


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

async function ripristina(i) {
    await api.delete(`/imprese/${i.id}/archivia`);
    await load();
}

/**
 * Dal modulo alla scheda che già c'era.
 *
 * È la scorciatoia dell'avviso dei doppioni: chi stava creando «Edil Rossi»
 * scopre che c'è, e quasi sempre quello che voleva era aprirla — non crearne
 * un'altra e unirle dopo. Se è in archivio si ripristina da sola: averla
 * cercata vuol dire che serve.
 */
async function apriEsistente(doppione) {
    const presente = tutte.value.find((i) => i.id === doppione.id);

    if (!presente) return;

    if (presente.archiviato_il) await ripristina(presente);

    const aggiornata = tutte.value.find((i) => i.id === doppione.id) ?? presente;

    modifica(aggiornata);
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
                <h1>Imprese</h1>
                <p class="subtitle" style="margin:0;">
                    Anagrafica di <strong>{{ organizzazione }}</strong>: un'impresa si
                    registra una volta sola e si riusa su tutti i cantieri
                    dell'organizzazione. La vedono tutti i colleghi: è la rubrica
                    dello studio, non la tua.
                </p>
            </div>
            <button v-if="auth.canWrite" class="btn" @click="nuovo">+ Nuova impresa</button>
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
                        <td class="azioni">
                            <template v-if="auth.canWrite">
                            <button class="btn btn-light btn-sm" @click="modifica(i)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(i)">Archivia</button>
                            <!-- Inserita nel posto sbagliato, o cambiata:
                                 vedi ConversioneAnagrafica. -->
                            <button class="btn btn-light btn-sm" @click="conversione = i">Converti in artigiano</button>
                            <!-- La stessa ditta scritta due volte: si uniscono
                                 invece di eliminarne una, o i documenti di una
                                 delle due andrebbero persi. -->
                            <button class="btn btn-light btn-sm" @click="unione = i">Unisci</button>
                            <button class="btn btn-danger btn-sm" @click="eliminazione = i">Elimina</button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!visibili.length && !archiviateVisibili.length"><td colspan="6" class="empty">Nessuna impresa corrisponde ai filtri.</td></tr>
                    <tr v-else-if="!visibili.length"><td colspan="6" class="empty">Nessuna impresa attiva corrisponde ai filtri: guarda in archivio, qui sotto.</td></tr>

                    <!-- L'archivio in fondo alla stessa tabella, chiuso: quando
                         si riordina l'anagrafica serve averlo sotto gli occhi,
                         ma non deve allungare la lista di ogni giorno. -->
                    <tr v-if="archiviateVisibili.length" class="riga-archivio">
                        <td colspan="6">
                            <button type="button" class="apri-archivio" @click="mostraArchivio = !mostraArchivio">
                                {{ mostraArchivio ? '▾' : '▸' }}
                                In archivio ({{ archiviateVisibili.length }})
                            </button>
                        </td>
                    </tr>
                    <tr v-for="i in (mostraArchivio ? archiviateVisibili : [])" :key="`arch-${i.id}`" class="archiviata">
                        <td><strong>{{ i.ragione_sociale }}</strong></td>
                        <td data-label="P. IVA">{{ i.partita_iva || '—' }}</td>
                        <td data-label="Mansioni">
                            <span v-for="m in (i.mansioni ?? [])" :key="m.id" class="pill" style="margin:0 4px 3px 0; display:inline-block;">
                                {{ m.nome }}
                            </span>
                            <span v-if="!(i.mansioni ?? []).length" class="muted">—</span>
                        </td>
                        <td data-label="Referente">
                            <span v-if="i.referenti?.length" class="referente">
                                <span v-if="i.referenti[0].nome">{{ i.referenti[0].nome }}</span>
                                <Recapito v-if="i.referenti[0].telefono" tipo="telefono" :valore="i.referenti[0].telefono" />
                            </span>
                            <template v-else>—</template>
                        </td>
                        <td data-label="Contatti"><RiassuntoContatti :entita="i" /></td>
                        <td class="azioni">
                            <template v-if="auth.canWrite">
                            <button class="btn btn-light btn-sm" @click="ripristina(i)">Ripristina</button>
                            <button class="btn btn-light btn-sm" @click="unione = i">Unisci</button>
                            <button class="btn btn-danger btn-sm" @click="eliminazione = i">Elimina</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica impresa' : 'Nuova impresa' }}</h3>
                <!-- Il nome propone quello che c'è già: trovare l'originale è
                     il modo più economico di non creare un doppione. -->
                <div class="form-field">
                    <CampoNomeMaestranza
                        v-model="form.ragione_sociale"
                        tipo="impresa"
                        etichetta="Ragione sociale"
                        obbligatorio
                        :escludi="form.id"
                        @scelta="apriEsistente"
                    />
                </div>
                <div class="form-row">
                    <div><label>Partita IVA</label><input v-model="form.partita_iva" /></div>
                    <div><label>Codice fiscale</label><input v-model="form.codice_fiscale" /></div>
                </div>
                <!-- E qui l'altro caso: nome scritto diverso, ditta uguale. -->
                <AvvisoDoppioni tipo="impresa" :campi="form" :escludi="form.id" @apri="apriEsistente" />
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

        <UnisciMaestranze
            v-if="unione"
            tipo="impresa"
            :entita="unione"
            :candidate="tutte"
            @unite="conclusa"
            @chiudi="unione = null"
        />

        <EliminaMaestranza
            v-if="eliminazione"
            tipo="impresa"
            :entita="eliminazione"
            :candidate="tutte"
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

/* Archiviata: si legge, ma non chiede attenzione come le altre. */
.archiviata > td { opacity: .62; }
.archiviata > td:last-child { opacity: 1; }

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

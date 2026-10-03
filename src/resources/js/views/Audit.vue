<script setup>
import { ref, computed, onMounted } from 'vue';
import api from '../lib/api';
import Recapito from '../components/Recapito.vue';
import { useAuthStore } from '../stores/auth';

/**
 * Il registro delle attività dell'organizzazione.
 *
 * Due domande, due riquadri, e non è una divisione estetica: sono due elenchi
 * che non si sovrappongono. «Chi ha fatto cosa» guarda gli eventi, e vede solo
 * chi scrive; «chi c'è ancora» guarda le persone, e vede anche chi passa le
 * giornate a consultare senza toccare niente. Un utente che non compare mai in
 * basso può essere attivissimo, e si scopre solo in alto.
 */
const auth = useAuthStore();

const utenti = ref([]);
// Gli studi fra cui scegliere, per il solo superadmin. Vengono dal loro
// elenco e non dalle righe caricate, come invece fanno gli altri filtri
// dell'applicazione: qui gli eventi arrivano sessanta per volta, e la tendina
// si riempirebbe di volta in volta con gli studi capitati nell'ultimo blocco.
const organizzazioni = ref([]);
const eventi = ref([]);
const altri = ref(false);
const caricando = ref(true);
const inCoda = ref(false);

const filtri = ref({ organizzazione: '', utente: '', azione: '', dal: '', al: '' });

const AZIONI = [
    { valore: '', etichetta: 'Tutte le azioni' },
    { valore: 'accesso', etichetta: 'Accessi' },
    { valore: 'creato', etichetta: 'Creazioni' },
    { valore: 'modificato', etichetta: 'Modifiche' },
    { valore: 'eliminato', etichetta: 'Eliminazioni' },
    // Due anagrafiche che diventano una: un POST che però fa sparire una
    // scheda, e il registro lo segna col suo nome. Vedi RegistraAttivita.
    { valore: 'unito', etichetta: 'Unioni' },
];

/** I filtri vuoti non vanno mandati: `?utente=` diventerebbe una stringa. */
const parametri = computed(() => {
    const p = {};

    for (const [chiave, valore] of Object.entries(filtri.value)) {
        if (valore !== '' && valore !== null) p[chiave] = valore;
    }

    return p;
});

async function caricaEventi({ seguito = false } = {}) {
    const p = { ...parametri.value };

    if (seguito && eventi.value.length) {
        p.prima_di = eventi.value[eventi.value.length - 1].id;
    }

    const { data } = await api.get('/audit/eventi', { params: p });

    eventi.value = seguito ? [...eventi.value, ...data.eventi] : data.eventi;
    altri.value = data.altri;
}

/**
 * Le persone da mostrare e fra cui filtrare: quelle dello studio scelto.
 *
 * Il filtro dell'organizzazione lo applica il server, qui come sugli eventi:
 * tagliare nel browser un elenco che arriva a blocchi mostrerebbe una manciata
 * di righe facendo credere che non ce ne siano altre.
 */
async function caricaUtenti() {
    const p = filtri.value.organizzazione ? { organizzazione: filtri.value.organizzazione } : {};

    utenti.value = (await api.get('/audit/utenti', { params: p })).data;
}

/** Cambiato studio, la persona scelta può non essere più fra quelle in elenco. */
async function cambiaOrganizzazione() {
    filtri.value.utente = '';
    caricando.value = true;

    try {
        await Promise.all([caricaUtenti(), caricaEventi()]);
    } finally {
        caricando.value = false;
    }
}

onMounted(async () => {
    try {
        if (auth.isSuperadmin) {
            organizzazioni.value = (await api.get('/organizzazioni')).data;
        }

        await caricaUtenti();
        await caricaEventi();
    } finally {
        caricando.value = false;
    }
});

/** Cambiare un filtro riparte dalla cima: il cursore vecchio non vale più. */
async function applicaFiltri() {
    caricando.value = true;

    try {
        await caricaEventi();
    } finally {
        caricando.value = false;
    }
}

async function altriEventi() {
    inCoda.value = true;

    try {
        await caricaEventi({ seguito: true });
    } finally {
        inCoda.value = false;
    }
}

function quando(iso) {
    if (!iso) return '';

    return new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
}

/**
 * «due giorni fa» invece della data.
 *
 * Qui la domanda è «da quanto manca», e una data costringe chi legge a fare la
 * sottrazione a mente su ogni riga.
 */
function daQuanto(iso) {
    if (!iso) return 'mai';

    const giorni = Math.floor((Date.now() - new Date(iso).getTime()) / 86_400_000);

    if (giorni <= 0) return 'oggi';
    if (giorni === 1) return 'ieri';
    if (giorni < 30) return `${giorni} giorni fa`;
    if (giorni < 60) return 'più di un mese fa';

    return `${Math.floor(giorni / 30)} mesi fa`;
}

/** Chi manca da oltre un mese si segnala: è la riga che porta a fare qualcosa. */
function assente(iso) {
    if (!iso) return true;

    return Date.now() - new Date(iso).getTime() > 30 * 86_400_000;
}

/** «Creato in cantieri 12» invece di «POST /api/cantieri/12/note». */
function descrizione(e) {
    if (e.azione === 'accesso') return 'Accesso al gestionale';

    const verbo = { creato: 'Creato', modificato: 'Modificato', eliminato: 'Eliminato', unito: 'Unito' }[e.azione] ?? e.azione;
    const dove = e.risorsa
        ? `${e.risorsa}${e.risorsa_id ? ` n. ${e.risorsa_id}` : ''}`
        : 'qualcosa';

    return `${verbo} in ${dove}`;
}
</script>

<template>
    <div>
        <h1>Registro attività</h1>
        <p class="subtitle" style="margin-top:0;">
            <template v-if="auth.isSuperadmin">
                Tutte le organizzazioni dell'installazione.
            </template>
            <template v-else>
                Cosa fanno le persone della tua organizzazione, e da quanto non si fanno vedere.
            </template>
        </p>

        <!-- Le persone per prime: è l'elenco corto, quello che si guarda a
             colpo d'occhio, e risponde alla domanda che di solito porta qui. -->
        <div class="card">
            <h2 style="margin-top:0;">Ultima volta attivi</h2>
            <p class="muted" style="margin-top:0;">
                Non è l'ultimo accesso: si aggiorna a ogni pagina visitata, anche senza
                toccare niente. Una sessione resta aperta per settimane, e la data
                dell'accesso direbbe che è fermo da allora chi invece lavora ogni giorno.
            </p>

            <div class="tabella">
                <table>
                    <thead>
                        <tr>
                            <th>Persona</th>
                            <th>Ruolo</th>
                            <th v-if="auth.isSuperadmin">Organizzazione</th>
                            <th>Vista l'ultima volta</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="u in utenti" :key="u.id" :class="{ assente: assente(u.ultima_attivita_il) }">
                            <td data-label="Persona">
                                <strong>{{ u.nome }}</strong>
                                <small class="muted"><Recapito tipo="email" :valore="u.email" /></small>
                            </td>
                            <td data-label="Ruolo"><span class="pill">{{ u.ruolo }}</span></td>
                            <td v-if="auth.isSuperadmin" data-label="Organizzazione">
                                {{ u.organizzazione ?? '—' }}
                            </td>
                            <td data-label="Vista l'ultima volta" class="nowrap">
                                {{ daQuanto(u.ultima_attivita_il) }}
                                <small v-if="u.ultima_attivita_il" class="muted">
                                    {{ quando(u.ultima_attivita_il) }}
                                </small>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <h2 style="margin-top:0;">Cosa è successo</h2>
            <p class="muted" style="margin-top:0;">
                Solo quello che cambia qualcosa — creazioni, modifiche, eliminazioni — più
                gli accessi. Le semplici consultazioni non finiscono qui: sarebbero
                cinquanta righe per ogni scheda aperta, e direbbero soltanto che
                qualcuno ha guardato.
            </p>

            <div class="filtri">
                <!-- Una tendina come le altre e non il riquadro usato negli
                     elenchi: lì il filtro è dell'intera pagina e sta in cima,
                     qui è uno dei filtri di questo riquadro e lavora insieme
                     agli altri, sul server. -->
                <select v-if="auth.isSuperadmin && organizzazioni.length > 1"
                        v-model="filtri.organizzazione" @change="cambiaOrganizzazione">
                    <option value="">Tutte le organizzazioni</option>
                    <option v-for="o in organizzazioni" :key="o.id" :value="o.id">{{ o.nome }}</option>
                </select>

                <select v-model="filtri.utente" @change="applicaFiltri">
                    <option value="">Tutte le persone</option>
                    <option v-for="u in utenti" :key="u.id" :value="u.id">{{ u.nome }}</option>
                </select>

                <select v-model="filtri.azione" @change="applicaFiltri">
                    <option v-for="a in AZIONI" :key="a.valore" :value="a.valore">{{ a.etichetta }}</option>
                </select>

                <label>Dal <input v-model="filtri.dal" type="date" @change="applicaFiltri" /></label>
                <label>Al <input v-model="filtri.al" type="date" @change="applicaFiltri" /></label>
            </div>

            <div v-if="caricando" class="empty">Caricamento…</div>

            <p v-else-if="!eventi.length" class="muted" style="margin:0;">
                Nessun evento con questi filtri.
            </p>

            <template v-else>
                <div class="tabella">
                    <table>
                        <thead>
                            <tr>
                                <th>Quando</th>
                                <th>Chi</th>
                                <th>Cosa</th>
                                <th v-if="auth.isSuperadmin">Organizzazione</th>
                                <th>Dettaglio</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="e in eventi" :key="e.id" :class="{ fallito: !e.riuscito }">
                                <td data-label="Quando" class="nowrap">{{ quando(e.quando) }}</td>
                                <td data-label="Chi">{{ e.utente }}</td>
                                <td data-label="Cosa">
                                    {{ descrizione(e) }}
                                    <span v-if="!e.riuscito" class="badge badge-rosso">respinto {{ e.esito }}</span>
                                </td>
                                <td v-if="auth.isSuperadmin" data-label="Organizzazione">
                                    {{ e.organizzazione ?? '—' }}
                                </td>
                                <td data-label="Dettaglio" class="dettaglio">
                                    <code>{{ e.metodo }} /{{ e.percorso }}</code>
                                    <small v-if="e.ip" class="muted">{{ e.ip }}</small>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="altri" style="margin-top:14px; text-align:center;">
                    <button class="btn btn-light" :disabled="inCoda" @click="altriEventi">
                        {{ inCoda ? 'Caricamento…' : 'Carica i precedenti' }}
                    </button>
                </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
/* Le tabelle qui hanno cinque colonne e un percorso che non si accorcia:
   scorrono dentro la scheda invece di allargare la pagina. */
.tabella { overflow-x: auto; }
.tabella table { font-size: 14px; }
.tabella .nowrap { white-space: nowrap; }
.tabella small { display: block; font-size: 11.5px; }

.filtri {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    margin-bottom: 14px;
    font-size: 13px;
}

.filtri label { display: flex; align-items: center; gap: 6px; }
.filtri select, .filtri input { font-size: 13px; }

/* Chi manca da oltre un mese: un utente che non entra più è o una persona che
   se n'è andata senza che nessuno abbia chiuso l'account, o qualcuno che non
   riesce a entrare. In tutti e due i casi va vista. */
tr.assente td:first-child { border-left: 3px solid var(--arancione, #d98324); }
tr.assente { background: #fffaf3; }

/* Un tentativo respinto non è rumore: è il motivo per cui il registro registra
   anche i fallimenti. */
tr.fallito { background: #fdf5f5; }

.dettaglio code { font-size: 11.5px; word-break: break-all; }
</style>

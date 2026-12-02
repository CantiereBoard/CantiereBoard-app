<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import FiltriElenco from '../components/FiltriElenco.vue';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';

import ContattiAnagrafica from '../components/ContattiAnagrafica.vue';
import { contattiPerModulo } from '../lib/contatti';
import RiassuntoContatti from '../components/RiassuntoContatti.vue';
import CampoNomeMaestranza from '../components/CampoNomeMaestranza.vue';
import AvvisoDoppioni from '../components/AvvisoDoppioni.vue';
import UnisciMaestranze from '../components/UnisciMaestranze.vue';
import EliminaMaestranza from '../components/EliminaMaestranza.vue';
import TimbroTecnico from '../components/TimbroTecnico.vue';

/**
 * L'anagrafica dei tecnici: progettisti, strutturisti, geologi, collaudatori,
 * il geometra delle pratiche.
 *
 * **I colleghi dello studio ci sono già**: ce n'è uno per ogni accesso, e ce li
 * mette il programma. Qui si aggiungono gli **esterni** — il geologo, lo
 * strutturista, il collaudatore — che un accesso non ce l'hanno e non devono
 * averlo per comparire in un cronoprogramma o per essere il CSE di un cantiere.
 *
 * Per questo il modulo non chiede «è un collega?»: se lo è, è già qui. E per
 * questo non c'è la condivisione, che sulle altre due anagrafiche c'è: questo
 * elenco lo vede tutta l'organizzazione.
 */
const auth = useAuthStore();

const tecnici = ref([]);
// Gli archiviati in fondo alla stessa pagina, in una sezione chiusa: come nelle
// altre due anagrafiche.
const archiviati = ref([]);
const mostraArchivio = ref(false);

// Il tecnico che si sta unendo a un altro, e quello che si sta togliendo.
const unione = ref(null);
const eliminazione = ref(null);
const ricerca = ref('');
// '' = tutti, '1' = le persone dello studio, '0' = i professionisti esterni.
// Sono due elenchi diversi nella testa di chi cerca: «chi di noi segue questo?»
// e «chi era il geologo che avevamo usato?».
const provenienza = ref('');
const showModal = ref(false);
const saving = ref(false);
const errore = ref('');
const form = ref(blank());

function blank() {
    return {
        id: null, titolo: '', nome: '', cognome: '', ruolo: '', studio: '', albo: '',
        // Lo stesso grigio-azzurro neutro con cui nascono le altre anagrafiche.
        colore: '#4a7788',
        partita_iva: '', codice_fiscale: '', pec: '',
        indirizzo: '', comune: '', note: '', indirizzi_email: [], referenti: [],
    };
}

/** Gli studi presenti nell'elenco: servono solo a scrivere il nome in cima. */
const elencoOrganizzazioni = computed(() => {
    const viste = new Map();

    for (const voce of tecnici.value) {
        if (voce.organizzazione) viste.set(voce.organizzazione.id, voce.organizzazione);
    }

    return [...viste.values()];
});

/**
 * Il nome dello studio, per dire di chi è l'anagrafica.
 *
 * Il superadmin fa eccezione: la pagina gli mostra i tecnici di tutti gli
 * studi, e scriverci il nome del suo direbbe una cosa falsa proprio in cima a
 * un elenco che lo smentisce riga per riga. Scelto uno studio nel filtro, il
 * nome torna a essere quello.
 */
const organizzazione = computed(() => {
    if (auth.isSuperadmin) {
        const scelto = elencoOrganizzazioni.value.find((o) => o.id === organizzazioneScelta.value);

        return scelto?.nome ?? 'tutte le organizzazioni';
    }

    return auth.organization?.nome ?? 'questa organizzazione';
});

/**
 * La propria scheda per prima, le altre in ordine di cognome.
 *
 * Su questa pagina si viene quasi sempre per due motivi: aggiungere un esterno,
 * o sistemare la propria scheda — l'incarico, i recapiti, il colore con cui si
 * vedono le proprie voci nei diagrammi. Cercarsi in mezzo a trenta colleghi per
 * fare la seconda cosa è tempo perso, e l'ordine alfabetico non aiuta chi ha un
 * cognome che comincia per V.
 *
 * L'ordine degli altri è quello che manda il server: qui si sposta una riga
 * sola, senza riordinare niente.
 */
// Il taglio del superadmin. I tecnici non hanno un proprietario — li vede
// tutta l'organizzazione — quindi qui c'è solo lo studio.
const organizzazioneScelta = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(tecnici.value, organizzazioneScelta.value));

const archiviatiVisibili = computed(() => filtraPerOrganizzazione(archiviati.value, organizzazioneScelta.value));

/** Fra chi scegliere quando si unisce o si sostituisce: tutti, archivio compreso. */
const tutti = computed(() => [...tecnici.value, ...archiviati.value]);

const tecniciOrdinati = computed(() => {
    const mio = visibili.value.findIndex((t) => t.user_id && t.user_id === auth.user?.id);

    return mio <= 0 ? visibili.value : [visibili.value[mio], ...visibili.value.filter((_, i) => i !== mio)];
});

const sonoIo = (t) => !!t.user_id && t.user_id === auth.user?.id;

/**
 * Gli incarichi che questo tecnico ha sui cantieri e che non sono quello
 * abituale: «anche: CSE, strutture».
 *
 * Lo stesso professionista è direttore lavori di una villa, CSE di un
 * condominio e strutturista su un capannone: una colonna sola con un incarico
 * solo racconterebbe un terzo della verità.
 */
function altriIncarichi(t) {
    const abituale = (t.ruolo ?? '').trim().toLowerCase();

    return [...new Set((t.incarichi ?? [])
        .map((i) => i.incarico)
        .filter((i) => i && i.trim().toLowerCase() !== abituale))];
}

async function load() {
    const params = {
        q: ricerca.value || undefined,
        interni: provenienza.value === '' ? undefined : provenienza.value,
    };

    // Due chiamate: l'elenco corrente e l'archivio sono due insiemi distinti
    // lato server, e così i filtri valgono per entrambi.
    const [correnti, archivio] = await Promise.all([
        api.get('/tecnici', { params }),
        api.get('/tecnici', { params: { ...params, archiviati: 1 } }),
    ]);

    tecnici.value = correnti.data;
    archiviati.value = archivio.data;
}

watch([ricerca, provenienza], load);

onMounted(load);

function nuovo() { form.value = blank(); errore.value = ''; showModal.value = true; }

function modifica(t) {
    form.value = { ...blank(), ...t, ...contattiPerModulo(t) };
    errore.value = '';
    showModal.value = true;
}

function timbroAggiornato(versione) {
    form.value.timbro_versione = versione;
    const riga = tutti.value.find((t) => t.id === form.value.id);
    if (riga) riga.timbro_versione = versione;
}

async function salva() {
    saving.value = true;
    errore.value = '';
    try {
        if (form.value.id) {
            await api.put(`/tecnici/${form.value.id}`, form.value);
        } else {
            await api.post('/tecnici', form.value);
        }
        showModal.value = false;
        await load();
    } catch (e) {
        const dati = e.response?.data;
        errore.value = dati?.errors ? Object.values(dati.errors).flat().join(' ')
            : (dati?.message || 'Salvataggio non riuscito.');
    } finally {
        saving.value = false;
    }
}

async function archivia(t) {
    if (!confirm(`Archiviare «${t.cognome} ${t.nome}»? Sparirà dagli elenchi correnti ma non viene eliminato: lo ritrovi nell'Archivio e puoi ripristinarlo.`)) return;

    await api.post(`/tecnici/${t.id}/archivia`);
    await load();
}

async function ripristina(t) {
    await api.delete(`/tecnici/${t.id}/archivia`);
    await load();
}

/** Dal modulo alla scheda che già c'era: vedi ImpreseList. */
async function apriEsistente(doppione) {
    const presente = tutti.value.find((t) => t.id === doppione.id);

    if (!presente) return;

    if (presente.archiviato_il) await ripristina(presente);

    modifica(tutti.value.find((t) => t.id === doppione.id) ?? presente);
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
                <h1>Tecnici</h1>
                <p class="subtitle" style="margin:0;">
                    Chi sul cantiere porta una firma invece di una squadra: progettisti,
                    strutture, impianti, geologi, collaudi, pratiche. È l'anagrafica di
                    <strong>{{ organizzazione }}</strong> e la vedono tutti.
                    Le <strong>persone dello studio ci sono già</strong> — una per ogni
                    accesso al gestionale — e qui si aggiungono i professionisti esterni.
                    L'incarico scritto qui è quello abituale: <strong>su ogni cantiere può
                    essere un altro</strong>, e si indica dalla scheda del cantiere.
                </p>
            </div>
            <button v-if="auth.canWrite" class="btn" @click="nuovo">+ Nuovo tecnico esterno</button>
        </div>

        <FiltriElenco
            v-model:q="ricerca"
            segnaposto="Cerca per nome, incarico, studio, comune…"
            :risultati="tecniciOrdinati.length"
        />

        <FiltroOrganizzazione v-model="organizzazioneScelta" :voci="tecnici" />

        <div class="provenienza">
            <button class="tag" :class="{ attivo: provenienza === '' }" @click="provenienza = ''">Tutti</button>
            <button class="tag" :class="{ attivo: provenienza === '1' }" @click="provenienza = '1'">Dello studio</button>
            <button class="tag" :class="{ attivo: provenienza === '0' }" @click="provenienza = '0'">Esterni</button>
        </div>

        <div class="card" style="padding:0;">
            <table>
                <thead>
                    <tr><th>Nominativo</th><th>Incarico abituale</th><th>Studio</th><th>Contatti</th><th></th></tr>
                </thead>
                <tbody>
                    <tr v-for="t in tecniciOrdinati" :key="t.id" :class="{ mia: sonoIo(t) }">
                        <td>
                            <span class="pallino" :style="{ background: t.colore }"></span>
                            <!-- Il titolo prima, smorzato: in un elenco
                                 ordinato per cognome è un'informazione, non
                                 la chiave con cui si cerca. -->
                            <span v-if="t.titolo" class="muted titolo">{{ t.titolo }}</span>
                            <strong>{{ t.cognome }} {{ t.nome }}</strong>
                            <!-- Interno o esterno è la prima cosa che si vuole
                                 sapere di un tecnico: dice a chi si telefona e
                                 chi invece è già qui dentro. -->
                            <span v-if="sonoIo(t)" class="pill io" title="Questa è la tua scheda: sei tu che hai fatto l'accesso">
                                sei tu
                            </span>
                            <span v-else-if="t.user_id" class="pill" title="Ha un accesso al gestionale: la scheda segue il suo nome utente">
                                dello studio
                            </span>
                            <div v-if="t.albo" class="muted">{{ t.albo }}</div>
                        </td>
                        <td data-label="Incarico abituale" :class="{ vuota: !t.ruolo && !altriIncarichi(t).length }">
                            {{ t.ruolo || '—' }}
                            <!-- Quello che fa davvero sui cantieri, quando è
                                 un'altra cosa: la scheda li elenca per intero. -->
                            <div v-if="altriIncarichi(t).length" class="muted altri-incarichi">
                                anche: {{ altriIncarichi(t).join(', ') }}
                            </div>
                        </td>
                        <td data-label="Studio" :class="{ vuota: !t.studio }">{{ t.studio || '—' }}</td>
                        <td data-label="Contatti"><RiassuntoContatti :entita="t" /></td>
                        <td class="azioni">
                            <template v-if="auth.canWrite">
                            <button class="btn btn-light btn-sm" @click="modifica(t)">Modifica</button>
                            <button class="btn btn-light btn-sm" @click="archivia(t)">Archivia</button>
                            <!-- Chi è dello studio non si elimina da qui: la sua
                                 scheda rispecchia un accesso, e tornerebbe. Si
                                 archivia, oppure si toglie l'accesso. -->
                            <!-- «Unisci» c'è anche per chi è dello studio: la
                                 sua scheda può essere la superstite, e assorbire
                                 il doppione esterno scritto a mano prima che
                                 avesse un accesso. Quella che sparisce non può
                                 essere la sua, e il server lo rifiuta. -->
                            <button class="btn btn-light btn-sm" @click="unione = t">Unisci</button>
                            <button v-if="!t.user_id" class="btn btn-danger btn-sm" @click="eliminazione = t">
                                Elimina
                            </button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!tecniciOrdinati.length && !archiviatiVisibili.length"><td colspan="5" class="empty">Nessun tecnico corrisponde ai filtri.</td></tr>
                    <tr v-else-if="!tecniciOrdinati.length"><td colspan="5" class="empty">Nessun tecnico attivo corrisponde ai filtri: guarda in archivio, qui sotto.</td></tr>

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
                    <tr v-for="t in (mostraArchivio ? archiviatiVisibili : [])" :key="`arch-${t.id}`" class="archiviata">
                        <td>
                            <span v-if="t.titolo" class="muted titolo">{{ t.titolo }}</span>
                            <strong>{{ t.cognome }} {{ t.nome }}</strong>
                            <span v-if="t.user_id" class="pill">dello studio</span>
                            <div v-if="t.albo" class="muted">{{ t.albo }}</div>
                        </td>
                        <td data-label="Incarico abituale" :class="{ vuota: !t.ruolo }">{{ t.ruolo || '—' }}</td>
                        <td data-label="Studio" :class="{ vuota: !t.studio }">{{ t.studio || '—' }}</td>
                        <td data-label="Contatti"><RiassuntoContatti :entita="t" /></td>
                        <td class="azioni">
                            <template v-if="auth.canWrite">
                            <button class="btn btn-light btn-sm" @click="ripristina(t)">Ripristina</button>
                            <button class="btn btn-light btn-sm" @click="unione = t">Unisci</button>
                            <button v-if="!t.user_id" class="btn btn-danger btn-sm" @click="eliminazione = t">Elimina</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <form class="modal" @submit.prevent="salva">
                <h3>{{ form.id ? 'Modifica tecnico' : 'Nuovo tecnico esterno' }}</h3>

                <p v-if="!form.id" class="muted" style="margin-top:0;">
                    Per i colleghi dello studio non serve: hanno già una scheda, una per
                    ogni accesso al gestionale.
                </p>

                <!-- Il cognome propone chi c'è già: è da lì che si cerca una
                     persona in un elenco. Vedi CampoNomeMaestranza. -->
                <div class="form-row tre-campi">
                    <div><label>Titolo</label><input v-model="form.titolo" placeholder="Ing." /></div>
                    <CampoNomeMaestranza
                        v-model="form.cognome"
                        tipo="tecnico"
                        etichetta="Cognome"
                        obbligatorio
                        :escludi="form.id"
                        @scelta="apriEsistente"
                    />
                    <div><label>Nome</label><input v-model="form.nome" /></div>
                </div>
                <!-- E qui l'altro caso: nome scritto diverso, persona uguale. -->
                <AvvisoDoppioni tipo="tecnico" :campi="form" :escludi="form.id" @apri="apriEsistente" />
                <div class="form-row">
                    <div>
                        <label>Incarico abituale</label>
                        <input v-model="form.ruolo" placeholder="progettista, strutture, pratiche…" />
                        <small class="muted">Quello che fa di solito. Su un cantiere dove fa altro,
                            l'incarico si scrive nella scheda di quel cantiere.</small>
                    </div>
                    <div><label>Studio o società</label><input v-model="form.studio" /></div>
                </div>
                <div class="form-row">
                    <div>
                        <label>Albo</label>
                        <input v-model="form.albo" placeholder="Ordine degli ingegneri di … n. 1234" />
                    </div>
                    <div><label>Colore nel Gantt</label><input v-model="form.colore" type="color" /></div>
                </div>
                <div class="form-row">
                    <div><label>Partita IVA</label><input v-model="form.partita_iva" /></div>
                    <div><label>Codice fiscale</label><input v-model="form.codice_fiscale" /></div>
                </div>
                <!-- Più indirizzi e più referenti: vedi ContattiAnagrafica. -->
                <ContattiAnagrafica v-model:indirizzi="form.indirizzi_email" v-model:referenti="form.referenti" />
                <div class="form-row">
                    <div><label>PEC</label><input v-model="form.pec" type="email" /></div>
                    <div><label>Comune</label><input v-model="form.comune" /></div>
                </div>
                <div class="form-field"><label>Indirizzo</label><input v-model="form.indirizzo" /></div>
                <div class="form-field"><label>Note</label><textarea v-model="form.note" rows="2"></textarea></div>

                <!-- Si salva subito, non con «Salva»: è un file, e lo stesso
                     timbro si carica anche dai dati del PSC. -->
                <div v-if="form.id" class="form-field">
                    <label>Timbro e firma <span class="muted">(un PNG solo, per i PSC in cui è CSP o CSE)</span></label>
                    <TimbroTecnico :tecnico-id="form.id" :versione="form.timbro_versione" modificabile @aggiornato="timbroAggiornato" />
                </div>
                <small v-else class="muted" style="display:block; margin-bottom:10px;">Timbro e firma si caricano dopo aver salvato la scheda.</small>

                <!-- Di sola lettura: l'incarico su un cantiere si cambia dalla
                     scheda di quel cantiere, dove si vede accanto a chi altro
                     ci lavora. -->
                <div v-if="form.id && (form.incarichi ?? []).length" class="form-field">
                    <label>Sui cantieri</label>
                    <ul class="incarichi">
                        <li v-for="i in form.incarichi" :key="i.cantiere_id">
                            <router-link :to="{ name: 'cantiere', params: { id: i.cantiere_id } }">{{ i.cantiere }}</router-link>
                            <span v-if="i.incarico" class="pill">{{ i.incarico }}</span>
                            <span v-else class="muted">senza incarico indicato</span>
                            <span v-if="!i.attivo" class="muted">· non più attivo</span>
                        </li>
                    </ul>
                    <small class="muted">L'incarico su un cantiere si cambia dalla scheda di quel cantiere.</small>
                </div>

                <p v-if="errore" class="error">{{ errore }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="showModal = false">Annulla</button>
                    <button class="btn" :disabled="saving">Salva</button>
                </div>
            </form>
        </div>

        <UnisciMaestranze
            v-if="unione"
            tipo="tecnico"
            :entita="unione"
            :candidate="tutti"
            @unite="conclusa"
            @chiudi="unione = null"
        />

        <EliminaMaestranza
            v-if="eliminazione"
            tipo="tecnico"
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

/* Titolo, cognome e nome su una riga sola: sono un dato solo spezzato in tre,
   e separarli in righe diverse li farebbe sembrare tre domande. */
.form-row.tre-campi { grid-template-columns: 90px 1fr 1fr; }
@media (max-width: 700px) { .form-row.tre-campi { grid-template-columns: 1fr; } }

/* Studio ed esterni: due elenchi diversi nella stessa pagina, e si passa
   dall'uno all'altro senza scrivere niente. */
.provenienza { display: flex; gap: 6px; flex-wrap: wrap; margin: -6px 0 16px; }

.tag {
    padding: 4px 11px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    font-size: 12.5px;
    color: #44505d;
    cursor: pointer;
}

.tag:hover { border-color: var(--primary); }
.tag.attivo { background: var(--primary); border-color: var(--primary); color: #fff; font-weight: 600; }

/* Il colore con cui compare nel diagramma, accanto al nome: è la stessa
   pastiglia che si vede sulle barre, e qui dice quale sarà. */
.pallino {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    margin-right: 7px;
    vertical-align: baseline;
}

.pill { margin-left: 6px; }
.titolo { margin-right: 4px; }

/* La propria riga, in cima: un filo di sfondo perché si veda che è lì per un
   motivo e non per ordine alfabetico. */
.mia > td { background: #eef3f9; }
.pill.io { background: var(--primary); color: #fff; font-weight: 600; }
.altri-incarichi { font-size: .8rem; }

.incarichi { list-style: none; margin: 0 0 6px; padding: 0; }
.incarichi li { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 3px 0; }
</style>

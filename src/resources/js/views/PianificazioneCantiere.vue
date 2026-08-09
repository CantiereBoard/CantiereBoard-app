<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import DiagrammaGantt from '../components/DiagrammaGantt.vue';
import CalendarioLavorazioni from '../components/CalendarioLavorazioni.vue';
import LavorazioneDialog from '../components/LavorazioneDialog.vue';

const props = defineProps({
    id: { type: [String, Number], required: true },
    // Vero quando la pianificazione è una linguetta della scheda cantiere:
    // titolo e ritorno all'elenco li mette già la pagina che la ospita.
    incorporato: { type: Boolean, default: false },
});

const auth = useAuthStore();

const cantiere = ref(null);
const diagrammi = ref([]);
const attivoId = ref(null);
const albero = ref([]);
const caricamento = ref(true);
const caricamentoLavorazioni = ref(false);
// Messaggio effimero sotto il diagramma: dice quante lavorazioni collegate ha
// trascinato con sé l'ultimo spostamento.
const avviso = ref('');

// 'diagramma' | 'calendario' — due letture dello stesso cantiere.
const vista = ref('diagramma');
const eventi = ref([]);
const caricamentoCalendario = ref(false);

// Larghezza di un giorno: tre livelli, sufficienti a passare da una settimana
// a un anno senza perdere la leggibilità.
const ZOOM = [
    { etichetta: 'Mese', px: 8 },
    { etichetta: 'Settimana', px: 16 },
    { etichetta: 'Giorno', px: 30 },
];
const zoom = ref(1);

const dialogo = ref(null);       // { lavorazione, padreIniziale }
const rinomina = ref(null);      // diagramma in corso di rinomina
const nuovoNome = ref('');
const nuovo = ref(null);         // form del nuovo diagramma
const fissaggio = ref(false);    // modale "fissa la data di inizio"
const dataInizioScelta = ref('');

const attivo = computed(() => diagrammi.value.find((g) => g.id === attivoId.value) ?? null);

/** Imprese e artigiani del cantiere, normalizzati per il menu di assegnazione. */
const assegnatari = computed(() => {
    if (!cantiere.value) return [];

    return [
        ...(cantiere.value.imprese ?? []).map((i) => ({
            tipo: 'impresa', id: i.id, nome: i.ragione_sociale, colore: i.colore,
        })),
        ...(cantiere.value.artigiani ?? []).map((a) => ({
            tipo: 'artigiano', id: a.id, nome: a.nominativo, colore: a.colore,
        })),
    ];
});

/** L'albero appiattito in righe, che è ciò che il diagramma sa disegnare. */
const righe = computed(() => {
    const risultato = [];

    for (const l of albero.value) {
        risultato.push({ lavorazione: l, livello: 0 });
        for (const figlia of l.sotto_lavorazioni ?? []) {
            risultato.push({ lavorazione: figlia, livello: 1 });
        }
    }

    return risultato;
});

/** Le stesse lavorazioni in lista piatta: serve ai menu del dialogo. */
const piatte = computed(() => righe.value.map((r) => r.lavorazione));

const senzaDate = computed(() => piatte.value.filter((l) => !l.data_inizio));

const urlFeed = computed(() => (
    attivo.value?.token_pubblico
        ? `${window.location.origin}/calendario/${attivo.value.token_pubblico}.ics`
        : null
));

async function caricaTutto() {
    caricamento.value = true;
    try {
        const [datiCantiere, datiDiagrammi] = await Promise.all([
            api.get(`/cantieri/${props.id}`),
            api.get(`/cantieri/${props.id}/gantt`),
        ]);

        cantiere.value = datiCantiere.data;
        diagrammi.value = datiDiagrammi.data;

        // Si apre sul primo diagramma: chi entra vuole vedere qualcosa, non
        // dover scegliere.
        if (diagrammi.value.length && !attivoId.value) {
            attivoId.value = diagrammi.value[0].id;
        }
    } finally {
        caricamento.value = false;
    }
}
onMounted(caricaTutto);

async function caricaLavorazioni() {
    if (!attivoId.value) {
        albero.value = [];
        return;
    }

    caricamentoLavorazioni.value = true;
    try {
        albero.value = (await api.get(`/gantt/${attivoId.value}/lavorazioni`)).data;
    } finally {
        caricamentoLavorazioni.value = false;
    }
}
watch(attivoId, caricaLavorazioni, { immediate: true });

function apriCreazione() {
    nuovo.value = {
        nome: diagrammi.value.length ? '' : 'Programma lavori',
        scala: 'reale',
    };
}

async function creaDiagramma() {
    const { data } = await api.post(`/cantieri/${props.id}/gantt`, nuovo.value);
    diagrammi.value.push(data);
    attivoId.value = data.id;
    nuovo.value = null;
}

/**
 * Colloca nel tempo un diagramma a giorni relativi.
 *
 * Il backend trasla tutto conservando durate e distanze: quello che si è
 * progettato resta identico, cambia solo dove comincia.
 */
async function fissaInizio() {
    if (!dataInizioScelta.value) return;

    const { data } = await api.post(`/gantt/${attivo.value.id}/fissa-inizio`, {
        inizio: dataInizioScelta.value,
    });

    Object.assign(attivo.value, data.gantt);
    fissaggio.value = false;
    dataInizioScelta.value = '';
    avviso.value = data.lavorazioni_spostate > 0
        ? `Diagramma collocato nel tempo: ${data.lavorazioni_spostate} lavorazioni hanno ora date reali.`
        : 'Diagramma collocato nel tempo.';

    await caricaLavorazioni();
}

async function salvaRinomina() {
    await api.put(`/gantt/${rinomina.value.id}`, {
        nome: nuovoNome.value,
        mostra_in_calendario: rinomina.value.mostra_in_calendario,
    });
    rinomina.value.nome = nuovoNome.value;
    rinomina.value = null;
}

async function eliminaDiagramma(g) {
    if (!confirm(`Eliminare il diagramma "${g.nome}" e tutte le sue lavorazioni?`)) return;

    await api.delete(`/gantt/${g.id}`);
    diagrammi.value = diagrammi.value.filter((d) => d.id !== g.id);
    attivoId.value = diagrammi.value[0]?.id ?? null;
}

async function pubblica() {
    const { data } = await api.post(`/gantt/${attivo.value.id}/pubblica`);
    Object.assign(attivo.value, data);
}

async function revoca() {
    if (!confirm('Revocare la pubblicazione? Chi ha già sottoscritto il calendario smetterà di ricevere aggiornamenti.')) return;

    const { data } = await api.delete(`/gantt/${attivo.value.id}/pubblica`);
    Object.assign(attivo.value, data, { token_pubblico: null });
}

function copiaFeed() {
    navigator.clipboard?.writeText(urlFeed.value);
}

/** Somma giorni a una data "YYYY-MM-DD" restando su UTC. */
function sposta(data, giorni) {
    const [a, m, g] = data.split('-').map(Number);
    const quando = new Date(Date.UTC(a, m - 1, g + giorni));

    return quando.toISOString().slice(0, 10);
}

/**
 * Salva lo spostamento arrivato dal trascinamento nel diagramma.
 *
 * La `PUT` richiede l'oggetto intero, non solo le date: si ricostruisce dalla
 * lavorazione che abbiamo già in mano. Dopo il salvataggio si ricarica sempre
 * tutto, perché il backend può aver spostato anche altre lavorazioni lungo le
 * dipendenze — quante, lo dice `lavorazioni_spostate`.
 */
async function spostaDaDiagramma({ lavorazione, giorniInizio, giorniFine }) {
    avviso.value = '';

    try {
        const { data } = await api.put(`/lavorazioni/${lavorazione.id}`, {
            nome: lavorazione.nome,
            data_inizio: sposta(lavorazione.data_inizio, giorniInizio),
            data_fine: sposta(lavorazione.data_fine, giorniFine),
            avanzamento: lavorazione.avanzamento ?? 0,
            note: lavorazione.note || null,
            confermata: !!lavorazione.confermata,
            parent_id: lavorazione.parent_id,
            assegnatario_type: lavorazione.assegnatario?.tipo ?? null,
            assegnatario_id: lavorazione.assegnatario?.id ?? null,
        });

        if (data.lavorazioni_spostate > 0) {
            avviso.value = data.lavorazioni_spostate === 1
                ? 'Anche 1 lavorazione collegata è slittata di conseguenza.'
                : `Anche ${data.lavorazioni_spostate} lavorazioni collegate sono slittate di conseguenza.`;
        }
    } catch (e) {
        avviso.value = e.response?.data?.message || 'Spostamento non riuscito.';
    }

    await caricaLavorazioni();
}

function apriNuova(padreIniziale = null) {
    dialogo.value = { lavorazione: null, padreIniziale };
}

function apriEsistente(lavorazione) {
    dialogo.value = { lavorazione, padreIniziale: null };
}

async function dopoSalvataggio() {
    dialogo.value = null;
    await caricaLavorazioni();

    // Il calendario attraversa tutti i diagrammi: una modifica qui lo cambia
    // anche se riguarda un altro diagramma.
    if (vista.value === 'calendario') await caricaCalendario();
}

// --- Vista calendario ----------------------------------------------------

async function caricaCalendario() {
    caricamentoCalendario.value = true;
    try {
        eventi.value = (await api.get(`/cantieri/${props.id}/calendario`)).data;
    } finally {
        caricamentoCalendario.value = false;
    }
}

function cambiaVista(nuova) {
    vista.value = nuova;
    if (nuova === 'calendario') caricaCalendario();
}

/**
 * Dal calendario si torna al diagramma della lavorazione cliccata.
 *
 * Il calendario mescola lavorazioni di diagrammi diversi, quindi prima si passa
 * al diagramma giusto e poi si apre la lavorazione, che a quel punto è fra
 * quelle caricate.
 */
async function apriDalCalendario(evento) {
    vista.value = 'diagramma';

    if (attivoId.value !== evento.gantt.id) {
        attivoId.value = evento.gantt.id;
        await caricaLavorazioni();
    }

    const trovata = piatte.value.find((l) => l.id === evento.id);
    if (trovata) apriEsistente(trovata);
}
</script>

<template>
    <div v-if="caricamento" class="empty">Caricamento…</div>

    <!-- Con il pannello aperto la pagina si stringe invece di finirci sotto:
         serve a poter continuare a leggere il diagramma mentre si inserisce. -->
    <div v-else-if="cantiere" :class="{ 'con-pannello': dialogo }">
        <template v-if="!incorporato">
            <router-link :to="{ name: 'pianificazione' }" class="muted">← Tutti i cantieri</router-link>

            <div class="toolbar" style="margin-top:8px;">
                <div>
                    <h1>{{ cantiere.nome }}</h1>
                    <p class="subtitle" style="margin:0;">
                        Pianificazione ·
                        <router-link :to="{ name: 'cantiere', params: { id: cantiere.id } }">
                            vai alla scheda del cantiere
                        </router-link>
                    </p>
                </div>
                <button v-if="auth.canWrite" class="btn" @click="apriCreazione">+ Nuovo diagramma</button>
            </div>
        </template>

        <div v-else class="toolbar" style="margin-bottom:14px;">
            <p class="subtitle" style="margin:0;">
                Diagrammi di Gantt e lavorazioni di questo cantiere.
            </p>
            <button v-if="auth.canWrite" class="btn btn-sm" @click="apriCreazione">+ Nuovo diagramma</button>
        </div>

        <div v-if="!diagrammi.length" class="card empty">
            Questo cantiere non ha ancora diagrammi.
            <template v-if="auth.canWrite">Creane uno per iniziare a pianificare le lavorazioni.</template>
        </div>

        <template v-else>
            <!-- Selettore dei diagrammi -->
            <div class="schede-diagrammi">
                <button
                    v-for="g in diagrammi"
                    :key="g.id"
                    class="scheda-diagramma"
                    :class="{ attiva: g.id === attivoId }"
                    @click="attivoId = g.id"
                >
                    {{ g.nome }}
                    <span v-if="g.scala === 'relativa'" class="pill" title="Giorni relativi, senza date">⏱</span>
                    <span v-if="g.pubblico" class="pill" title="Calendario pubblicato">🔗</span>
                </button>
            </div>

            <div v-if="attivo" class="card barra-strumenti">
                <div class="gruppo">
                    <div class="zoom">
                        <button class="btn btn-sm" :class="vista === 'diagramma' ? '' : 'btn-light'"
                                @click="cambiaVista('diagramma')">Diagramma</button>
                        <button class="btn btn-sm" :class="vista === 'calendario' ? '' : 'btn-light'"
                                @click="cambiaVista('calendario')">Calendario</button>
                    </div>

                    <template v-if="vista === 'diagramma'">
                        <label class="muted">Scala</label>
                        <div class="zoom">
                            <button
                                v-for="(z, i) in ZOOM"
                                :key="z.etichetta"
                                class="btn btn-sm"
                                :class="i === zoom ? '' : 'btn-light'"
                                @click="zoom = i"
                            >{{ z.etichetta }}</button>
                        </div>
                    </template>
                </div>

                <div class="gruppo" v-if="auth.canWrite">
                    <button class="btn btn-sm" @click="apriNuova()">+ Lavorazione</button>
                    <button class="btn btn-light btn-sm" @click="rinomina = attivo; nuovoNome = attivo.nome">
                        Rinomina
                    </button>
                    <button class="btn btn-danger btn-sm" @click="eliminaDiagramma(attivo)">Elimina</button>
                </div>
            </div>

            <!-- Diagramma -->
            <!-- Diagramma -->
            <template v-if="vista === 'diagramma'">
                <div v-if="caricamentoLavorazioni" class="empty">Caricamento lavorazioni…</div>
                <DiagrammaGantt
                    v-else
                    :righe="righe"
                    :pixel-per-giorno="ZOOM[zoom].px"
                    :modificabile="auth.canWrite"
                    :scala="attivo.scala"
                    :data-zero="attivo.data_zero"
                    @apri="apriEsistente"
                    @sposta="spostaDaDiagramma"
                />

                <p v-if="avviso" class="avviso">{{ avviso }}</p>
                <p v-else-if="auth.canWrite && righe.length" class="muted suggerimento">
                    Trascina una barra per spostarla, i suoi bordi per allungarla o
                    accorciarla. Chi dipende da lei slitta di conseguenza.
                </p>
            </template>

            <!-- Calendario: attraversa tutti i diagrammi del cantiere marcati
                 con "includi nel calendario", non solo quello selezionato. -->
            <template v-else>
                <div v-if="caricamentoCalendario" class="empty">Caricamento calendario…</div>
                <CalendarioLavorazioni v-else :lavorazioni="eventi" @apri="apriDalCalendario" />
                <p class="muted suggerimento">
                    Il calendario riunisce le lavorazioni di tutti i diagrammi inclusi nel
                    calendario. Per escluderne uno, togli la spunta da <em>Rinomina</em>.
                </p>
            </template>

            <!-- Lavorazioni senza date: non stanno nel diagramma, ma esistono -->
            <div v-if="senzaDate.length" class="card" style="margin-top:16px;">
                <h2 style="margin-top:0;">Da collocare nel tempo</h2>
                <p class="muted" style="margin-top:0;">
                    <template v-if="attivo?.scala === 'relativa'">
                        Queste lavorazioni non hanno ancora un giorno di inizio, quindi non
                        compaiono nel diagramma.
                    </template>
                    <template v-else>
                        Queste lavorazioni non hanno ancora date, quindi non compaiono nel
                        diagramma né nel calendario.
                    </template>
                </p>
                <ul class="da-collocare">
                    <li v-for="l in senzaDate" :key="l.id">
                        <button class="collegamento" @click="apriEsistente(l)">{{ l.nome }}</button>
                        <span v-if="l.assegnatario" class="pill">{{ l.assegnatario.nome }}</span>
                    </li>
                </ul>
            </div>

            <!-- Diagramma a giorni relativi: collocarlo nel tempo -->
            <div v-if="attivo && attivo.scala === 'relativa' && auth.canWrite" class="card" style="margin-top:16px;">
                <h2 style="margin-top:0;">⏱ Cronoprogramma a giorni relativi</h2>
                <p class="muted" style="margin-top:0;">
                    Questo diagramma non ha date: parte dal <strong>Giorno 1</strong>, cioè
                    dall'apertura del cantiere, e mostra durate e sovrapposizioni senza
                    impegnarsi su un calendario. È quello che serve in programmazione
                    preliminare e nel cronoprogramma allegato al piano di sicurezza.
                </p>
                <p class="muted">
                    Quando la data di inizio sarà nota potrai <strong>fissarla</strong>: il
                    piano viene traslato, non riscritto, quindi durate, distanze e
                    sovrapposizioni restano esattamente quelle progettate. Da quel momento
                    il diagramma avrà date reali e potrà essere pubblicato e messo in
                    calendario.
                </p>
                <button class="btn" @click="fissaggio = true">Fissa la data di inizio</button>
            </div>

            <!-- Pubblicazione del calendario -->
            <div v-if="attivo && auth.canWrite && attivo.scala !== 'relativa'" class="card" style="margin-top:16px;">
                <h2 style="margin-top:0;">Calendario pubblico</h2>

                <template v-if="!attivo.pubblico">
                    <p class="muted" style="margin-top:0;">
                        Pubblicando il diagramma ottieni un indirizzo <code>.ics</code> da
                        incollare in Nextcloud, iOS, Android, Outlook o Thunderbird: le
                        lavorazioni compariranno nel calendario e si aggiorneranno da sole.
                        L'indirizzo non è indovinabile, ma chi lo riceve può vederlo senza
                        autenticarsi.
                    </p>
                    <button class="btn" @click="pubblica">Pubblica il calendario</button>
                </template>

                <template v-else>
                    <p class="muted" style="margin-top:0;">Indirizzo da incollare nel tuo calendario:</p>
                    <div class="feed">
                        <code>{{ urlFeed }}</code>
                        <button class="btn btn-light btn-sm" @click="copiaFeed">Copia</button>
                    </div>
                    <p class="muted" style="font-size:.85rem;">
                        Revocando la pubblicazione l'indirizzo viene azzerato: chi lo aveva
                        non rientra nemmeno ripubblicando.
                    </p>
                    <button class="btn btn-danger btn-sm" @click="revoca">Revoca</button>
                </template>
            </div>
        </template>

        <!-- Nuovo diagramma -->
        <div v-if="nuovo" class="modal-backdrop" @click.self="nuovo = null">
            <form class="modal" @submit.prevent="creaDiagramma">
                <h3>Nuovo diagramma</h3>

                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="nuovo.nome" required autofocus placeholder="Programma lavori" />
                </div>

                <div class="form-field">
                    <label>Su cosa si basa il tempo</label>

                    <label class="scelta" :class="{ attiva: nuovo.scala === 'reale' }">
                        <input type="radio" value="reale" v-model="nuovo.scala" />
                        <span>
                            <strong>📅 Date reali</strong>
                            <small class="muted">
                                Ogni lavorazione ha un giorno di inizio e di fine sul
                                calendario. Il diagramma può essere pubblicato come feed
                                <code>.ics</code> e confluire nel calendario del cantiere.
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: nuovo.scala === 'relativa' }">
                        <input type="radio" value="relativa" v-model="nuovo.scala" />
                        <span>
                            <strong>⏱ Giorni relativi, dal Giorno 1</strong>
                            <small class="muted">
                                Non serve sapere quando aprirà il cantiere: si indicano
                                giorno di inizio e durata, e si vede subito cosa si
                                accavalla. È il cronoprogramma preliminare e quello del
                                piano di sicurezza. La data vera si potrà fissare dopo,
                                senza rifare il piano.
                            </small>
                        </span>
                    </label>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="nuovo = null">Annulla</button>
                    <button class="btn">Crea</button>
                </div>
            </form>
        </div>

        <!-- Fissa la data di inizio -->
        <div v-if="fissaggio" class="modal-backdrop" @click.self="fissaggio = false">
            <form class="modal" @submit.prevent="fissaInizio">
                <h3>Fissa la data di inizio</h3>
                <p class="muted" style="margin-top:0;">
                    Indica il giorno in cui apre il cantiere: diventerà il
                    <strong>Giorno 1</strong> e tutte le lavorazioni si sposteranno di
                    conseguenza, conservando durate e sovrapposizioni.
                </p>
                <div class="form-field">
                    <label>Data di apertura del cantiere *</label>
                    <input v-model="dataInizioScelta" type="date" required autofocus />
                </div>
                <p class="muted" style="font-size:.85rem;">
                    L'operazione non si annulla da sola: per tornare a un piano senza date
                    servirebbe rifare il diagramma.
                </p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="fissaggio = false">Annulla</button>
                    <button class="btn">Fissa l'inizio</button>
                </div>
            </form>
        </div>

        <!-- Rinomina diagramma -->
        <div v-if="rinomina" class="modal-backdrop" @click.self="rinomina = null">
            <form class="modal" @submit.prevent="salvaRinomina">
                <h3>Diagramma</h3>
                <div class="form-field">
                    <label>Nome *</label>
                    <input v-model="nuovoNome" required />
                </div>
                <label class="riga-check">
                    <input v-model="rinomina.mostra_in_calendario" type="checkbox" />
                    <span>Includi le sue lavorazioni nel calendario</span>
                </label>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="rinomina = null">Annulla</button>
                    <button class="btn">Salva</button>
                </div>
            </form>
        </div>

        <LavorazioneDialog
            v-if="dialogo"
            :gantt-id="attivoId"
            :lavorazione="dialogo.lavorazione"
            :padre-iniziale="dialogo.padreIniziale"
            :altre="piatte"
            :assegnatari="assegnatari"
            :scala="attivo?.scala"
            :data-zero="attivo?.data_zero"
            @salvata="dopoSalvataggio"
            @eliminata="dopoSalvataggio"
            @chiudi="dialogo = null"
        />
    </div>
</template>

<style scoped>
.schede-diagrammi {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}

.scheda-diagramma {
    padding: 8px 14px;
    border: 1px solid var(--border);
    border-radius: 8px 8px 0 0;
    background: #f0f3f6;
    cursor: pointer;
    font-size: 13.5px;
    font-weight: 600;
    color: #5d6873;
}

.scheda-diagramma.attiva {
    background: #fff;
    color: var(--primary);
    border-bottom-color: #fff;
}

.barra-strumenti {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
    margin-bottom: 14px;
    padding: 12px 16px;
}

.gruppo { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.zoom { display: flex; gap: 4px; }

/* Larghezza del pannello (420px) più il suo respiro. */
.con-pannello { padding-right: 440px; }

@media (max-width: 560px) {
    /* Su schermo stretto il pannello è un foglio dal basso: la pagina non si
       stringe, si copre e basta. */
    .con-pannello { padding-right: 0; }
}

.avviso {
    margin: 10px 0 0;
    padding: 9px 13px;
    background: #e8f2fb;
    border-left: 3px solid var(--primary);
    border-radius: 0 6px 6px 0;
    font-size: 13.5px;
}

.suggerimento { margin: 10px 0 0; font-size: 12.5px; }

.da-collocare { list-style: none; margin: 0; padding: 0; }

.da-collocare li {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 0;
    border-top: 1px solid #f1f4f7;
}

.collegamento {
    background: none;
    border: 0;
    padding: 0;
    color: var(--primary);
    font: inherit;
    cursor: pointer;
    text-align: left;
}

.collegamento:hover { text-decoration: underline; }

.feed {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 10px 12px;
    background: #f4f6f9;
    border-radius: 8px;
}

.feed code { font-size: 12.5px; word-break: break-all; }

.riga-check {
    display: flex;
    align-items: center;
    gap: 9px;
    margin: 4px 0 0;
    font-weight: 400;
    cursor: pointer;
}

.riga-check input { width: auto; }

/* Le due scale temporali sono una scelta che va spiegata, non un menu a
   tendina: da essa dipende come si inseriscono tutte le lavorazioni. */
.scelta {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 14px;
    margin: 6px 0;
    border: 1px solid var(--border);
    border-radius: 8px;
    font-weight: 400;
    cursor: pointer;
}

.scelta.attiva {
    border-color: var(--primary);
    background: #f5f8fc;
}

.scelta input { width: auto; margin-top: 3px; }
.scelta small { display: block; margin-top: 3px; }
</style>

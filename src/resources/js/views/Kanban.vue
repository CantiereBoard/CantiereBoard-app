<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { priorita as descrivi, pesoPriorita } from '../lib/priorita';
import TestoConLink from '../components/TestoConLink.vue';
import SceltaCantieri from '../components/SceltaCantieri.vue';
import { useCosePersonali, colonnaVietata, messaggioErrore } from '../lib/cosePersonali';
import InterruttoreCaldav from '../components/InterruttoreCaldav.vue';

/**
 * Il kanban dello studio: le cose da fare in studio di tutti i cantieri, in
 * colonna per stato.
 *
 * Le schede sono le voci vere della scheda di ogni cantiere: spostarne una ne
 * cambia lo stato anche là. Si sposta trascinando col mouse, o dal menu «Sposta
 * in» della scheda — il trascinamento non funziona col dito, e la lavagna deve
 * servire anche dal telefono.
 *
 * Accanto alle voci dello studio ci sono **le mie cose da fare personali**, se
 * si ha quel modulo: le personali e le attività degli elenchi collegati
 * (Nextcloud). Sono solo di chi guarda, quindi stanno sotto «Le mie» e «Tutto
 * lo studio», mai sotto il nome di un collega. Spostarle le scrive dove stanno
 * — su Nextcloud, per quelle collegate — e lo può fare anche chi ha la sola
 * lettura: sono sue.
 */
const auth = useAuthStore();
const conPersonali = auth.hasModule('cose_personali');
const personali = useCosePersonali('kanban');

const COLONNE = [
    { chiave: 'da_fare', nome: 'Da fare' },
    { chiave: 'in_corso', nome: 'In corso' },
    { chiave: 'in_attesa', nome: 'In attesa' },
    { chiave: 'fatta', nome: 'Fatte' },
];

const dati = ref(null);
const caricando = ref(true);
const errore = ref('');

// I filtri: chi la deve fare e su quale cantiere. Si parte da «Le mie» —
// assegnate a me, o scritte da me e non ancora date a nessuno, la stessa
// regola della dashboard — perché è il caso di tutti i giorni: le voci dei
// colleghi sono una scelta in più, per chi distribuisce il lavoro.
const filtroPersona = ref('mie');

/** Se una voce tocca a me: vedi `CosaDaFare::diCompetenzaDi` sul server. */
function mia(v) {
    const io = auth.user?.id;

    return v.assegnato_a === io || (!v.assegnato_a && v.autore_id === io);
}
const filtroCantiere = ref('');
const cerca = ref('');

// La colonna delle fatte parte chiusa: dopo due settimane di lavoro conta più
// schede delle altre tre insieme, e a colpo d'occhio la lavagna sembrerebbe
// piena di cose già sistemate. Chiusa mostra quante sono e accetta ancora le
// schede trascinate; si apre quando serve ritrovarne una. Ogni volta che si
// torna sulla lavagna riparte chiusa: è la vista di tutti i giorni.
const fatteAperte = ref(false);

function chiusa(chiave) {
    return chiave === 'fatta' && !fatteAperte.value;
}

async function carica() {
    try {
        dati.value = (await api.get('/kanban')).data;
        errore.value = '';
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a caricare il kanban.';
    }
}

onMounted(async () => {
    if (conPersonali) personali.carica();

    try {
        await carica();
    } finally {
        caricando.value = false;
    }
});

/** Quanto restano in vista le fatte: lo decide il server per lo studio, e vale anche per le personali. */
const giorniFatte = computed(() => dati.value?.giorni_fatte ?? 14);

const vociStudio = computed(() => (dati.value?.voci ?? []).map((v) => Object.assign(v, { chiave: `s-${v.id}`, tipo: 'studio' })));

/**
 * Le personali nella forma delle schede dello studio. Le fatte da più dei
 * giorni della lavagna restano fuori, come quelle dello studio.
 */
const vociPersonali = computed(() => {
    const limite = new Date(Date.now() - giorniFatte.value * 86_400_000).toISOString();

    return personali.voci.value
        .filter((v) => !v.fatta || !v.fatta_il || v.fatta_il >= limite)
        .map((v) => ({
            chiave: v.chiave,
            tipo: v.tipo,
            personale: v,
            colonna: v.colonna ?? (v.fatta ? 'fatta' : 'da_fare'),
            testo: v.titolo,
            descrizione: v.note,
            priorita: v.priorita,
            creata_il: v.creata_il,
            in_corso_dal: v.in_corso_dal,
            in_attesa_dal: v.in_attesa_dal,
            fatto_il: v.fatta_il,
            etichette: [],
        }));
});

const voci = computed(() => [...vociStudio.value, ...vociPersonali.value]);

/**
 * Se una voce passa il filtro su chi la deve fare.
 *
 * Sta da sola perché serve tre volte: alle schede, al conteggio delle rinviate
 * e all'elenco dei cantieri del filtro — che devono rispondere tutti alla
 * stessa domanda, o il menu propone un cantiere che sotto «Le mie» è vuoto.
 */
function passaPersona(v) {
    // Le personali sono di chi guarda: sue, e parte di tutto lo studio.
    if (v.personale) return filtroPersona.value === 'mie' || filtroPersona.value === 'tutte';
    if (filtroPersona.value === 'mie') return mia(v);
    if (filtroPersona.value === 'nessuno') return !v.assegnato_a;
    if (/^\d+$/.test(filtroPersona.value)) return v.assegnato_a === Number(filtroPersona.value);

    return true;
}

/**
 * I cantieri del filtro: quelli che hanno almeno una scheda **per chi si sta
 * guardando**. Un cantiere che sotto «Le mie» non ha niente non va proposto:
 * sceglierlo darebbe una lavagna vuota senza dire perché.
 */
const cantieri = computed(() => {
    const visti = new Map();
    for (const v of vociStudio.value) if (passaPersona(v)) visti.set(v.cantiere_id, v.cantiere);

    return [...visti].map(([id, nome]) => ({ id, nome })).sort((a, b) => (a.nome ?? '').localeCompare(b.nome ?? ''));
});

// Cambiando persona il cantiere scelto può non avere più schede: si torna a
// tutti i cantieri invece di lasciare una lavagna vuota.
watch(filtroPersona, () => {
    if (filtroCantiere.value === 'personali') {
        if (!personaliInVista.value) filtroCantiere.value = '';
    } else if (filtroCantiere.value && !cantieri.value.some((c) => String(c.id) === filtroCantiere.value)) {
        filtroCantiere.value = '';
    }
});

/** Se fra i filtri ha senso proporre «Le mie personali». */
const personaliInVista = computed(() => vociPersonali.value.some((v) => passaPersona(v)));

/** Le rinviate che i filtri di adesso lascerebbero passare: le altre non sono affar di questa vista. */
const rinviate = computed(() => (dati.value?.rinviate ?? []).filter((v) => passaPersona(v)
    && filtroCantiere.value !== 'personali'
    && (!filtroCantiere.value || v.cantiere_id === Number(filtroCantiere.value))).length);

// --- Quali cantieri sulla lavagna ----------------------------------------

/**
 * Spegne e riaccende i cantieri sul kanban.
 *
 * Gli interruttori cambiano subito e la lavagna si ricarica dopo, come nella
 * dashboard; l'elenco degli spenti è però suo — `kanban_cantieri_spenti` —
 * perché un cantiere fermo in cantiere può avere ancora pratiche in studio.
 */
async function cambiaCantieri(spenti) {
    (dati.value?.elenco_cantieri ?? []).forEach((c) => { c.acceso = !spenti.includes(c.id); });
    if (filtroCantiere.value && spenti.includes(Number(filtroCantiere.value))) filtroCantiere.value = '';

    try {
        await api.put('/profilo/preferenze', { kanban_cantieri_spenti: spenti });
        await carica();
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a salvare la scelta dei cantieri.';
        await carica();
    }
}

/** Le persone a cui è assegnato qualcosa, per il filtro. */
const persone = computed(() => {
    const viste = new Map();
    for (const v of voci.value) if (v.assegnato_a) viste.set(v.assegnato_a, v.incaricato);

    return [...viste].map(([id, nome]) => ({ id, nome })).sort((a, b) => (a.nome ?? '').localeCompare(b.nome ?? ''));
});

const filtrate = computed(() => {
    const testo = cerca.value.trim().toLowerCase();

    return voci.value.filter((v) => {
        if (filtroCantiere.value === 'personali') {
            if (!v.personale) return false;
        } else if (filtroCantiere.value && (v.personale || v.cantiere_id !== Number(filtroCantiere.value))) {
            return false;
        }
        if (!passaPersona(v)) return false;
        if (testo && !`${v.testo} ${v.descrizione ?? ''} ${v.cantiere ?? v.personale?.fonte ?? ''}`.toLowerCase().includes(testo)) return false;

        return true;
    });
});

/**
 * Le schede di ogni colonna. Nelle aperte prima le più urgenti, poi le più
 * vecchie: è l'ordine in cui si prendono in mano. Nelle fatte prima le ultime
 * chiuse, che sono quelle che si cercano.
 */
const perColonna = computed(() => {
    const gruppi = Object.fromEntries(COLONNE.map((c) => [c.chiave, []]));

    for (const v of filtrate.value) (gruppi[v.colonna] ?? gruppi.da_fare).push(v);

    for (const [chiave, elenco] of Object.entries(gruppi)) {
        elenco.sort(chiave === 'fatta'
            ? (a, b) => String(b.fatto_il).localeCompare(String(a.fatto_il))
            : (a, b) => (pesoPriorita(a.priorita) - pesoPriorita(b.priorita))
                || String(a.creata_il).localeCompare(String(b.creata_il)));
    }

    return gruppi;
});

// --- Spostare una scheda -------------------------------------------------

/**
 * Porta una scheda in un'altra colonna.
 *
 * La scheda si sposta subito e il server conferma dopo: aspettare il giro per
 * vederla muoversi fa trascinare due volte. Se il server rifiuta torna dov'era.
 */
/** Le personali sono di chi guarda: le sposta anche chi ha la sola lettura. */
function puoSpostare(voce) {
    return voce.personale ? true : auth.canWrite;
}

async function sposta(voce, colonna) {
    if (!puoSpostare(voce) || voce.colonna === colonna) return;

    if (voce.personale) {
        try {
            await personali.sposta(voce.personale, colonna);
        } catch (e) {
            errore.value = messaggioErrore(e, 'Spostamento non riuscito.');
        }

        return;
    }

    const prima = { ...voce };
    Object.assign(voce, { colonna });

    try {
        const { data } = await api.put(`/kanban/${voce.id}`, { colonna });
        Object.assign(voce, data);
    } catch (e) {
        Object.assign(voce, prima);
        errore.value = e.response?.data?.message || 'Spostamento non riuscito.';
    }
}

const trascinata = ref(null);
const sopra = ref(null);

function inizia(evento, voce) {
    trascinata.value = voce;
    evento.dataTransfer.effectAllowed = 'move';
    // Firefox non trascina niente senza un dato attaccato.
    evento.dataTransfer.setData('text/plain', voce.testo);
}

function rilascia(colonna) {
    const voce = trascinata.value;
    trascinata.value = null;
    sopra.value = null;
    if (voce) sposta(voce, colonna);
}

// --- Come si legge una scheda --------------------------------------------

function daQuanto(iso) {
    if (!iso) return '';

    const giorni = Math.floor((Date.now() - new Date(iso)) / 86_400_000);

    if (giorni <= 0) return 'da oggi';
    if (giorni === 1) return 'da ieri';
    if (giorni < 30) return `da ${giorni} giorni`;

    const mesi = Math.round(giorni / 30.44);

    return mesi === 1 ? 'da un mese' : `da ${mesi} mesi`;
}

function giorno(iso) {
    return iso ? new Date(iso).toLocaleDateString('it-IT') : '';
}

function scadenzaDi(p) {
    if (!p.scadenza) return '';
    const ora = p.scadenza.length > 10 ? ` alle ${p.scadenza.slice(11, 16)}` : '';

    return `scade il ${giorno(`${p.scadenza.slice(0, 10)}T12:00:00`)}${ora}`;
}

/** La riga di stato sotto il testo: da quando è lì, che è quello che fa muovere. */
function statoDi(voce) {
    if (voce.personale) {
        const p = voce.personale;
        if (voce.colonna === 'fatta') return voce.fatto_il ? `fatta il ${giorno(voce.fatto_il)}` : 'fatta';
        // Le attività di Nextcloud non dicono da quando sono in corso: si dice
        // la scadenza, che per una cosa personale è il dato che fa muovere.
        if (voce.colonna === 'in_corso' && voce.in_corso_dal) return `in corso ${daQuanto(voce.in_corso_dal)}`;
        if (voce.colonna === 'in_attesa' && voce.in_attesa_dal) return `in attesa ${daQuanto(voce.in_attesa_dal)}`;

        return scadenzaDi(p) || (voce.creata_il ? `scritta ${daQuanto(voce.creata_il)}` : '');
    }

    if (voce.colonna === 'in_corso') return `in corso ${daQuanto(voce.in_corso_dal)}`;
    if (voce.colonna === 'in_attesa') return `in attesa ${daQuanto(voce.in_attesa_dal)}`;
    if (voce.colonna === 'fatta') return `fatta il ${giorno(voce.fatto_il)}${voce.fatto_da ? ` da ${voce.fatto_da}` : ''}`;

    return `scritta ${daQuanto(voce.creata_il)}${voce.autore ? ` da ${voce.autore}` : ''}`;
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1 style="margin-bottom:4px;">Kanban dello studio</h1>
                <p class="subtitle" style="margin:0;">
                    Le cose da fare in studio di tutti i cantieri<template v-if="conPersonali">, e le tue personali</template>.
                    <template v-if="auth.canWrite || conPersonali">Trascina una scheda per cambiarne lo stato.</template>
                </p>
            </div>
        </div>

        <p v-if="errore" class="error">{{ errore }}</p>

        <div v-if="caricando" class="empty">Caricamento…</div>

        <template v-else-if="dati">
            <div class="filtri">
                <select v-model="filtroPersona" aria-label="Di chi">
                    <option value="mie">Le mie</option>
                    <option value="tutte">Tutto lo studio</option>
                    <option value="nessuno">Senza incaricato</option>
                    <option v-for="p in persone" :key="p.id" :value="String(p.id)">{{ p.nome }}</option>
                </select>
                <select v-model="filtroCantiere" aria-label="Cantiere">
                    <option value="">Tutti i cantieri</option>
                    <option v-if="personaliInVista || filtroCantiere === 'personali'" value="personali">Le mie cose personali</option>
                    <option v-for="c in cantieri" :key="c.id" :value="String(c.id)">{{ c.nome }}</option>
                </select>
                <input v-model="cerca" type="search" placeholder="Cerca…" aria-label="Cerca" />
                <!-- Quali cantieri stanno sulla lavagna: una scelta che resta,
                     a differenza dei filtri qui accanto che valgono finché si
                     resta sulla pagina. -->
                <InterruttoreCaldav v-if="conPersonali && personali.liste.value.length"
                                    :accese="personali.caldavAccese.value" @cambia="personali.commutaCaldav" />
                <SceltaCantieri
                    v-if="dati.elenco_cantieri.length > 1"
                    :cantieri="dati.elenco_cantieri"
                    dove="sul kanban"
                    conta-cosa="voci aperte in studio"
                    @cambia="cambiaCantieri"
                />
            </div>

            <p v-for="e in personali.errori.value" :key="e.fonte" class="muted errore-lista">
                {{ e.fonte }}: {{ e.errore }}
            </p>

            <p class="muted" style="margin:0 0 12px;">
                Le fatte restano in vista {{ dati.giorni_fatte }} giorni.
                <template v-if="rinviate">
                    {{ rinviate === 1
                        ? 'Una voce è rinviata a una data futura e tornerà da sola quel giorno.'
                        : `${rinviate} voci sono rinviate a una data futura e torneranno da sole quel giorno.` }}
                </template>
            </p>

            <div class="lavagna" :class="{ 'fatte-chiuse': !fatteAperte }">
                <section
                    v-for="col in COLONNE"
                    :key="col.chiave"
                    class="colonna"
                    :class="[`colonna-${col.chiave}`, { sopra: sopra === col.chiave, chiusa: chiusa(col.chiave) }]"
                    @dragover.prevent="sopra = col.chiave"
                    @dragleave.self="sopra = null"
                    @drop.prevent="rilascia(col.chiave)"
                >
                    <h2 v-if="col.chiave !== 'fatta'">
                        {{ col.nome }}
                        <span class="conta">{{ perColonna[col.chiave].length }}</span>
                    </h2>
                    <h2 v-else>
                        <button
                            type="button"
                            class="apri-chiudi"
                            :aria-expanded="fatteAperte"
                            :title="fatteAperte ? 'Chiudi la colonna delle fatte' : 'Mostra le fatte'"
                            @click="fatteAperte = !fatteAperte"
                        >
                            <span class="freccia" aria-hidden="true">{{ fatteAperte ? '▸' : '◂' }}</span>
                            <span class="nome">{{ col.nome }}</span>
                            <span class="conta">{{ perColonna[col.chiave].length }}</span>
                        </button>
                    </h2>

                    <template v-if="!chiusa(col.chiave)">
                        <article
                            v-for="voce in perColonna[col.chiave]"
                            :key="voce.chiave"
                            class="scheda"
                            :class="[voce.priorita ? `bordo-${voce.priorita}` : null, { trascinata: trascinata?.chiave === voce.chiave, personale: voce.personale }]"
                            :draggable="puoSpostare(voce)"
                            @dragstart="inizia($event, voce)"
                            @dragend="trascinata = null; sopra = null"
                        >
                            <div class="testa">
                                <span v-if="descrivi(voce.priorita)" class="priorita" :class="descrivi(voce.priorita).classe">
                                    {{ descrivi(voce.priorita).nome }}
                                </span>
                                <router-link v-if="voce.personale" :to="{ name: 'mie-cose-da-fare' }" class="cantiere fonte"
                                             :title="voce.tipo === 'caldav' ? 'Un elenco collegato: lo spostamento si scrive anche là' : 'Una delle tue cose da fare personali'">
                                    <span class="pallino-fonte" :style="{ background: voce.personale.colore || 'var(--primary)' }"></span>
                                    {{ voce.personale.fonte }}
                                </router-link>
                                <router-link v-else :to="{ name: 'cantiere', params: { id: voce.cantiere_id } }" class="cantiere">
                                    {{ voce.cantiere }}
                                </router-link>
                            </div>

                            <div class="testo"><TestoConLink :testo="voce.testo" /></div>

                            <div v-if="voce.etichette.length" class="etichette">
                                <span v-for="e in voce.etichette" :key="e.id" class="etichetta" :style="{ background: e.colore }">
                                    <span v-if="e.icona">{{ e.icona }}</span> {{ e.nome }}
                                </span>
                            </div>

                            <div class="piede">
                                <span class="muted">
                                    {{ statoDi(voce) }}
                                    <template v-if="voce.incaricato"> · 👤 {{ voce.incaricato }}</template>
                                    <template v-if="voce.commenti"> · 💬 {{ voce.commenti }}</template>
                                    <template v-if="voce.foto"> · 📷 {{ voce.foto }}</template>
                                </span>
                                <select
                                    v-if="puoSpostare(voce)"
                                    class="sposta"
                                    :value="voce.colonna"
                                    aria-label="Sposta in"
                                    @change="sposta(voce, $event.target.value)"
                                >
                                    <option v-for="c in COLONNE" :key="c.chiave" :value="c.chiave"
                                            :disabled="voce.personale && !!colonnaVietata(voce.personale, c.chiave)">{{ c.nome }}</option>
                                </select>
                            </div>
                        </article>

                        <p v-if="!perColonna[col.chiave].length" class="vuota">Nessuna voce</p>
                    </template>
                </section>
            </div>
        </template>
    </div>
</template>

<style scoped>
.filtri { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 10px; }
.filtri select, .filtri input { width: auto; min-width: 160px; max-width: 100%; }

/* Quattro colonne affiancate sulla scrivania; sul telefono una sotto l'altra,
   perché una lavagna da scorrere di lato col dito non si legge. */
.lavagna {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    align-items: start;
}

/* Chiusa, la colonna delle fatte è una striscia stretta col nome in verticale:
   lo spazio va alle tre colonne del lavoro aperto. */
.lavagna.fatte-chiuse { grid-template-columns: repeat(3, minmax(0, 1fr)) 48px; }

@media (max-width: 1000px) {
    .lavagna,
    .lavagna.fatte-chiuse { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    /* Su due colonne la striscia verticale lascerebbe un buco: diventa una
       barra larga quanto la lavagna, in fondo. */
    .colonna.chiusa { grid-column: 1 / -1; }
}

@media (max-width: 640px) {
    .lavagna,
    .lavagna.fatte-chiuse { grid-template-columns: 1fr; }
}

.colonna {
    background: #f1f4f8;
    border-radius: 10px;
    padding: 10px;
    min-height: 120px;
    border: 2px solid transparent;
    transition: border-color .12s;
}

.colonna.sopra { border-color: var(--primary); }
.colonna.chiusa { min-height: 0; padding: 6px; }

.apri-chiudi {
    all: unset;
    box-sizing: border-box;
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
    cursor: pointer;
    color: inherit;
    font: inherit;
}

.apri-chiudi:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; border-radius: 6px; }
.freccia { font-size: .8rem; }

@media (min-width: 1001px) {
    .colonna.chiusa h2 { margin: 0; }
    .colonna.chiusa .apri-chiudi {
        flex-direction: column;
        padding: 6px 0;
        min-height: 160px;
    }
    .colonna.chiusa .nome { writing-mode: vertical-rl; transform: rotate(180deg); }
}

@media (max-width: 1000px) {
    .colonna.chiusa h2 { margin: 2px 4px; }
    .colonna-fatta .freccia { transform: rotate(-90deg); }
}

.colonna h2 {
    font-size: .95rem;
    margin: 2px 4px 10px;
    display: flex;
    align-items: center;
    gap: 8px;
}

.colonna-in_corso h2 { color: #1d5fa8; }
.colonna-in_attesa h2 { color: #5d6873; }
.colonna-fatta h2 { color: var(--verde); }

.conta {
    background: #fff;
    border-radius: 999px;
    padding: 0 8px;
    font-size: .78rem;
    color: #5d6873;
}

.scheda {
    background: #fff;
    border-radius: 8px;
    padding: 10px 12px;
    margin-bottom: 8px;
    box-shadow: 0 1px 2px rgba(20, 30, 45, .08);
    border-left: 4px solid #d6dce3;
    cursor: grab;
}

.scheda.trascinata { opacity: .45; }
.scheda.bordo-alta { border-left-color: var(--rosso); }
.scheda.bordo-media { border-left-color: var(--arancione); }
.scheda.bordo-bassa { border-left-color: #c3cad2; }
.colonna-fatta .scheda .testo { color: #6b7785; text-decoration: line-through; }

.testa { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 4px; }
.cantiere { font-size: .78rem; font-weight: 600; color: var(--primary); text-decoration: none; }
.cantiere:hover { text-decoration: underline; }
.fonte { display: inline-flex; align-items: center; gap: 5px; }
.pallino-fonte { width: 8px; height: 8px; border-radius: 50%; flex: none; }
/* Le personali si riconoscono anche senza leggere l'intestazione. */
.scheda.personale { background: #fbfcfe; box-shadow: 0 0 0 1px #e3e8ef inset, 0 1px 2px rgba(20, 30, 45, .06); }
.errore-lista { margin: 0 0 6px; font-size: .84rem; color: var(--rosso); }

.testo { font-size: .92rem; line-height: 1.35; overflow-wrap: anywhere; }

.etichette { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
.etichetta {
    font-size: .72rem;
    padding: 1px 7px;
    border-radius: 999px;
    color: #1f2a37;
}

.piede {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-top: 8px;
}

.piede .muted { font-size: .76rem; }

.sposta {
    width: auto;
    font-size: .76rem;
    padding: 2px 4px;
    flex: none;
}

.vuota { color: #8b95a1; font-size: .82rem; text-align: center; margin: 14px 0; }
</style>

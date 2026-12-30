<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import api from '../lib/api';
import { usaImmaginiProtette, vInVista } from '../lib/immaginiProtette';
import { usaAppuntiFoto } from '../lib/segniFoto';
import AppuntiFoto from './AppuntiFoto.vue';
import AppuntiSopraFoto from './AppuntiSopraFoto.vue';
import EsportaWedge from './EsportaWedge.vue';
import EtichetteFoto from './EtichetteFoto.vue';

/**
 * La cronologia delle foto del cantiere.
 *
 * Tutte, da dovunque vengano — i punti sulle tavole, le note, le cose da fare
 * e i loro commenti, i verbali — in ordine di **scatto**: una foto caricata la
 * sera racconta la mattina, e una cronologia per data di caricamento metterebbe
 * il getto del lunedì dopo il disarmo del venerdì.
 *
 * Ognuna dice da dove viene e ci porta (il collegamento apre la linguetta
 * giusta sulla cosa giusta), e quelle attaccate a un punto mostrano accanto il
 * pezzo di tavola con il segno: una foto di un pilastro senza sapere quale
 * pilastro non serve a molto.
 *
 * Se ne caricano anche qui, con **📷 Aggiungi foto**: si attaccano al cantiere
 * e basta, per le foto che non hanno una nota o un punto dove stare — lo
 * stato dei luoghi, il giro della settimana.
 *
 * Chi ha caricato una foto, il proprietario e chi amministra la possono
 * togliere da qui, anche se sta su una tavola o su una cosa da fare. Quelle di
 * note, commenti e verbali no: seguono il documento che le porta.
 *
 * Gli appunti scritti sopra una foto si vedono subito, sulla miniatura e
 * sulla foto aperta: chi ha cerchiato la crepa voleva che la si notasse. Si
 * spengono con un tasto, quando coprono quello che si vuole guardare.
 *
 * Con **☑ Seleziona** se ne scelgono molte — una a una, con Maiusc da una
 * all'altra, un giorno intero o tutte quelle in vista — per mettere o togliere
 * etichette in un colpo, o cancellare quelle che si possono togliere.
 *
 * Si filtra qui e non sul server: le foto di un cantiere sono al massimo
 * qualche migliaio di righe corte, e un filtro che risponde subito si usa;
 * uno che aspetta la rete, in cantiere, no. Le immagini invece si scaricano
 * solo quando entrano in vista, e in miniatura.
 */
const props = defineProps({
    cantiereId: { type: Number, required: true },
});

const { url, errori, carica, caricaSubito } = usaImmaginiProtette({ insieme: 5 });
const appunti = usaAppuntiFoto();

const foto = ref([]);
const etichetteCantiere = ref([]);
const puoScrivere = ref(false);
const caricando = ref(true);
const errore = ref('');

const filtroEtichette = ref([]);
const filtroFonte = ref('');
const recentiPrima = ref(true);
const aperta = ref(null);   // indice in `visibili` della foto a tutto schermo
const annotando = ref(null);   // la foto su cui si scrivono appunti e quote
const mostraAppunti = ref(true);
const esportandoWedge = ref(false);

// Il caricamento dalla linguetta: le foto scelte e le etichette della serie.
const aggiungendo = ref(false);
const scelte = ref([]);
const etichetteNuove = ref([]);
const inCaricamento = ref(false);
const erroreCaricamento = ref('');
const sceltaFile = ref(null);

/** Da dove può venire una foto: per il filtro e per l'icona accanto. */
const FONTI = {
    punto: { icona: '📐', nome: 'Punti sulle tavole' },
    nota: { icona: '📝', nome: 'Note' },
    cosa_da_fare: { icona: '✅', nome: 'Da fare' },
    commento: { icona: '💬', nome: 'Commenti alle cose da fare' },
    verbale: { icona: '📋', nome: 'Verbali' },
    cantiere: { icona: '📷', nome: 'Caricate qui' },
};

onMounted(async () => {
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/fotografie`);
        foto.value = data.foto;
        etichetteCantiere.value = data.etichette;
        puoScrivere.value = data.puo_scrivere;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a caricare le foto.';
    } finally {
        caricando.value = false;
    }
});

/** Le provenienze che ci sono davvero: un filtro su una fonte vuota non serve. */
const fontiPresenti = computed(() => Object.keys(FONTI).filter((f) => foto.value.some((x) => x.fonte.tipo === f)));

const visibili = computed(() => {
    const elenco = foto.value.filter((f) => (!filtroFonte.value || f.fonte.tipo === filtroFonte.value)
        && filtroEtichette.value.every((e) => f.etichette.includes(e)));

    // Il server le manda dalla più recente.
    return recentiPrima.value ? elenco : [...elenco].reverse();
});

/** Le foto divise per giorno di scatto, nell'ordine scelto. */
const giorni = computed(() => {
    const gruppi = [];

    visibili.value.forEach((f, indice) => {
        const giorno = (f.quando ?? '').slice(0, 10);
        const ultimo = gruppi[gruppi.length - 1];

        if (ultimo?.giorno === giorno) ultimo.foto.push({ f, indice });
        else gruppi.push({ giorno, foto: [{ f, indice }] });
    });

    return gruppi;
});

const suggerimenti = computed(() => etichetteCantiere.value.map((e) => e.nome));

function nomeGiorno(giorno) {
    if (!giorno) return 'Senza data';

    const [a, m, g] = giorno.split('-').map(Number);

    return new Date(a, m - 1, g).toLocaleDateString('it-IT', {
        weekday: 'long', day: 'numeric', month: 'long', year: 'numeric',
    });
}

function ora(iso) {
    return iso ? new Date(iso).toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }) : '';
}

function commutaEtichetta(nome) {
    filtroEtichette.value = filtroEtichette.value.includes(nome)
        ? filtroEtichette.value.filter((e) => e !== nome)
        : [...filtroEtichette.value, nome];
}

function miniatura(f) {
    return `/fotografie/${f.tipo}/${f.id}/miniatura`;
}

/** La miniatura è entrata in vista: lei, e gli appunti da metterle sopra. */
function inVista(f) {
    carica(miniatura(f));
    appunti.carica(f);
}

const qualcunaConAppunti = computed(() => foto.value.some((f) => f.con_appunti));

function anteprimaPunto(f) {
    return f.punto?.anteprima ? `/punti-foto/${f.punto.id}/anteprima?v=${f.punto.anteprima}` : null;
}

/** Il collegamento alla cosa da cui viene: la linguetta giusta, sull'oggetto giusto. */
function collegamento(f) {
    if (!f.fonte.collegamento) return null;

    return { name: 'cantiere', params: { id: props.cantiereId }, query: f.fonte.collegamento };
}

/**
 * Il conteggio dei filtri si rifà qui: ricaricare tutto per due parole
 * vorrebbe dire riscaricare l'elenco intero.
 */
function ricontaEtichette() {
    const conteggi = {};
    foto.value.forEach((x) => x.etichette.forEach((e) => { conteggi[e] = (conteggi[e] ?? 0) + 1; }));
    etichetteCantiere.value = Object.keys(conteggi).sort().map((nome) => ({ nome, quante: conteggi[nome] }));
    filtroEtichette.value = filtroEtichette.value.filter((e) => conteggi[e]);
}

async function etichetteCambiate(f, nuove) {
    try {
        const { data } = await api.put(`/fotografie/${f.tipo}/${f.id}/etichette`, { etichette: nuove });
        f.etichette = data.etichette;
        ricontaEtichette();
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a salvare le etichette.';
    }
}

// --- Caricare foto da qui ---------------------------------------------

function messaggio(e, ripiego) {
    const errori = e.response?.data?.errors;

    return (errori && Object.values(errori)[0]?.[0]) || e.response?.data?.message || ripiego;
}

function apriCaricamento() {
    aggiungendo.value = true;
    erroreCaricamento.value = '';
}

function chiudiCaricamento() {
    aggiungendo.value = false;
    scelte.value = [];
    etichetteNuove.value = [];
    erroreCaricamento.value = '';
    if (sceltaFile.value) sceltaFile.value.value = '';
}

function scegli(evento) {
    scelte.value = [...evento.target.files];
}

/** Dove va una foto nell'elenco, che il server manda dalla più recente. */
function chiaveOrdine(f) {
    return `${f.quando ?? ''}${String(f.id).padStart(12, '0')}`;
}

async function caricaFoto() {
    if (!scelte.value.length) return;

    inCaricamento.value = true;
    erroreCaricamento.value = '';

    try {
        const modulo = new FormData();
        scelte.value.forEach((f) => modulo.append('foto[]', f));
        etichetteNuove.value.forEach((e) => modulo.append('etichette[]', e));

        const { data } = await api.post(`/cantieri/${props.cantiereId}/fotografie`, modulo);

        // Al loro posto nella cronologia, che è di scatto: una foto di ieri
        // caricata oggi va fra quelle di ieri.
        foto.value = [...foto.value, ...data.foto].sort((a, b) => chiaveOrdine(b).localeCompare(chiaveOrdine(a)));
        ricontaEtichette();
        chiudiCaricamento();
    } catch (e) {
        erroreCaricamento.value = messaggio(e, 'Non riesco a caricare le foto.');
    } finally {
        inCaricamento.value = false;
    }
}

async function eliminaFoto(f) {
    const daDove = { punto: ' anche dalla tavola', cosa_da_fare: ' anche dalla cosa da fare' }[f.fonte.tipo] ?? '';

    if (!confirm(`Togliere «${f.nome}»? La foto si cancella${daDove}.`)) return;

    // La foto grande copre la pagina, errore compreso.
    aperta.value = null;
    errore.value = '';

    try {
        // La stessa rotta di quando se ne tolgono molte: vale da dovunque
        // venga la foto, e salta in silenzio quelle che non si possono toccare.
        const { data } = await api.delete(`/cantieri/${props.cantiereId}/fotografie`, { data: { foto: [f.chiave] } });

        if (!data.eliminate.includes(f.chiave)) {
            errore.value = 'Questa foto non si può togliere: forse non c\'è già più. Ricarica la pagina.';
            return;
        }

        foto.value = foto.value.filter((x) => x.chiave !== f.chiave);
        ricontaEtichette();
    } catch (e) {
        errore.value = messaggio(e, 'Non riesco a togliere la foto.');
    }
}

// --- Scegliere più foto e lavorarci insieme ------------------------------

const selezionando = ref(false);
const selezione = ref(new Set());   // le chiavi delle foto scelte
const operando = ref(false);
const erroreSelezione = ref('');
const esitoSelezione = ref('');
let ultimaToccata = null;   // da dove parte l'intervallo con Maiusc

const selezionate = computed(() => visibili.value.filter((f) => selezione.value.has(f.chiave)));
const eliminabili = computed(() => selezionate.value.filter((f) => f.eliminabile));

/** Le etichette delle foto scelte, e quante di loro ce l'hanno. */
const etichetteSelezione = computed(() => {
    const conteggi = {};
    selezionate.value.forEach((f) => f.etichette.forEach((e) => { conteggi[e] = (conteggi[e] ?? 0) + 1; }));

    return Object.keys(conteggi).sort().map((nome) => ({ nome, quante: conteggi[nome] }));
});

// Una foto che un filtro nasconde esce dalla selezione: togliere un'etichetta
// o cancellare foto che non si vedono sarebbe una brutta sorpresa.
watch(visibili, (elenco) => {
    if (!selezione.value.size) return;

    const inVistaOra = new Set(elenco.map((f) => f.chiave));
    selezione.value = new Set([...selezione.value].filter((c) => inVistaOra.has(c)));
});

function iniziaSelezione() {
    selezionando.value = true;
    erroreSelezione.value = '';
    esitoSelezione.value = '';
}

function fineSelezione() {
    selezionando.value = false;
    selezione.value = new Set();
    ultimaToccata = null;
}

function scegliFoto(f, evento) {
    const nuova = new Set(selezione.value);
    const da = visibili.value.findIndex((x) => x.chiave === ultimaToccata);

    if (evento.shiftKey && da >= 0) {
        const a = visibili.value.indexOf(f);
        visibili.value.slice(Math.min(da, a), Math.max(da, a) + 1).forEach((x) => nuova.add(x.chiave));
    } else if (!nuova.delete(f.chiave)) {
        nuova.add(f.chiave);
    }

    ultimaToccata = f.chiave;
    selezione.value = nuova;
}

function tutteScelte(elenco) {
    return elenco.length > 0 && elenco.every((f) => selezione.value.has(f.chiave));
}

/** Un giorno, o tutte quelle in vista: se ci sono già tutte si tolgono. */
function commutaGruppo(elenco) {
    const togliere = tutteScelte(elenco);
    const nuova = new Set(selezione.value);
    elenco.forEach((f) => (togliere ? nuova.delete(f.chiave) : nuova.add(f.chiave)));
    selezione.value = nuova;
}

/** Perché qualche foto è rimasta com'era: in silenzio sembrerebbe un guasto. */
function raccontaSaltate({ permesso, piene, sparite }) {
    return [
        permesso && `${permesso} non modificabili con i tuoi permessi`,
        piene && `${piene} con troppe etichette`,
        sparite && `${sparite} non più disponibili`,
    ].filter(Boolean).join(', ');
}

async function cambiaEtichette(modifica) {
    if (operando.value || !selezionate.value.length) return;

    operando.value = true;
    erroreSelezione.value = '';
    esitoSelezione.value = '';

    try {
        const { data } = await api.put(`/cantieri/${props.cantiereId}/fotografie/etichette`, {
            foto: selezionate.value.map((f) => f.chiave),
            ...modifica,
        });

        const nuove = new Map(data.foto.map((x) => [x.chiave, x.etichette]));
        foto.value.forEach((f) => { if (nuove.has(f.chiave)) f.etichette = nuove.get(f.chiave); });
        ricontaEtichette();

        const saltate = raccontaSaltate(data.saltate);
        esitoSelezione.value = `${data.foto.length} foto aggiornate${saltate ? ` — saltate: ${saltate}` : ''}.`;
    } catch (e) {
        erroreSelezione.value = messaggio(e, 'Non riesco a salvare le etichette.');
    } finally {
        operando.value = false;
    }
}

function togliEtichetta({ nome, quante }) {
    if (!confirm(`Togliere l'etichetta «${nome}» da ${quante} foto?`)) return;
    cambiaEtichette({ togli: [nome] });
}

async function eliminaSelezionate() {
    const quali = eliminabili.value;
    const altre = selezionate.value.length - quali.length;

    if (operando.value || !quali.length) return;
    if (!confirm(`Togliere ${quali.length} foto? Si cancellano.`
        + (altre ? `\n\nLe altre ${altre} restano: vengono da note, commenti o verbali, oppure le ha caricate qualcun altro.` : ''))) return;

    operando.value = true;
    erroreSelezione.value = '';
    esitoSelezione.value = '';

    try {
        const { data } = await api.delete(`/cantieri/${props.cantiereId}/fotografie`, {
            data: { foto: quali.map((f) => f.chiave) },
        });

        const via = new Set(data.eliminate);
        foto.value = foto.value.filter((f) => !via.has(f.chiave));
        ricontaEtichette();
        esitoSelezione.value = `${via.size} foto tolte.`;
    } catch (e) {
        erroreSelezione.value = messaggio(e, 'Non riesco a togliere le foto.');
    } finally {
        operando.value = false;
    }
}

// --- La foto a tutto schermo -------------------------------------------

const fotoAperta = computed(() => (aperta.value === null ? null : visibili.value[aperta.value] ?? null));

function apri(indice) {
    aperta.value = indice;
    caricaSubito(visibili.value[indice].file);
    appunti.carica(visibili.value[indice], true);
    // La successiva si prepara mentre si guarda questa: scorrendo arriva subito.
    const dopo = visibili.value[indice + 1];
    if (dopo) {
        carica(dopo.file);
        appunti.carica(dopo);
    }
}

/** Appunti e quote sopra la foto: si apre sulla foto intera, che serve comunque. */
function apriAppunti(f) {
    annotando.value = f;
    caricaSubito(f.file);
}

function scorri(passo) {
    if (aperta.value === null) return;

    const nuovo = aperta.value + passo;

    if (nuovo >= 0 && nuovo < visibili.value.length) apri(nuovo);
}

function salvati(f, con, foglio) {
    f.con_appunti = con;
    appunti.aggiorna(f, foglio);
}

function tastiera(e) {
    // Esc esce dalla selezione, ma non mentre si scrive un'etichetta: lì
    // chiude l'elenco dei suggerimenti.
    if (selezionando.value && e.key === 'Escape' && e.target.tagName !== 'INPUT') fineSelezione();

    // Con gli appunti aperti Esc e le frecce sono loro.
    if (aperta.value === null || annotando.value) return;

    if (e.key === 'Escape') aperta.value = null;
    else if (e.key === 'ArrowRight') scorri(1);
    else if (e.key === 'ArrowLeft') scorri(-1);
}

window.addEventListener('keydown', tastiera);
onBeforeUnmount(() => window.removeEventListener('keydown', tastiera));
</script>

<template>
    <div class="cronologia-foto">
        <p v-if="caricando" class="muted">Carico le foto…</p>
        <p v-else-if="errore" class="errore">{{ errore }}</p>

        <template v-else>
            <!-- Caricare foto da qui: si attaccano al cantiere e basta. -->
            <div v-if="puoScrivere && aggiungendo" class="card caricamento-foto">
                <label class="etichetta">Aggiungi foto al cantiere</label>
                <input ref="sceltaFile" type="file" accept="image/*" multiple @change="scegli" />
                <div v-if="scelte.length" class="serie">
                    <span class="muted">{{ scelte.length }} {{ scelte.length === 1 ? 'foto scelta' : 'foto scelte' }}, con le etichette:</span>
                    <EtichetteFoto
                        :etichette="etichetteNuove"
                        modificabili
                        aperte
                        :suggerimenti="suggerimenti"
                        @cambiate="etichetteNuove = $event"
                    />
                </div>
                <p v-if="erroreCaricamento" class="errore">{{ erroreCaricamento }}</p>
                <div class="riga azioni">
                    <button type="button" class="btn btn-light btn-sm" :disabled="inCaricamento" @click="chiudiCaricamento">Annulla</button>
                    <button type="button" class="btn btn-sm" :disabled="inCaricamento || !scelte.length" @click="caricaFoto">
                        {{ inCaricamento ? 'Caricamento…' : 'Carica le foto' }}
                    </button>
                </div>
            </div>

            <div v-if="!foto.length" class="card vuoto">
                <p>Su questo cantiere non c'è ancora nessuna foto.</p>
                <p class="muted">
                    Qui compaiono tutte quelle caricate nel cantiere: nelle note, nelle cose
                    da fare, nei verbali e sui punti delle tavole — per metterne una su una
                    tavola, apri i <strong>Disegni</strong> e usa <strong>📷 Punto foto</strong>.
                    <template v-if="puoScrivere">Oppure caricale qui, con <strong>📷 Aggiungi foto</strong>.</template>
                </p>
                <button v-if="puoScrivere && !aggiungendo" type="button" class="btn btn-sm" @click="apriCaricamento">📷 Aggiungi foto</button>
            </div>

            <template v-else>
                <div class="card filtri">
                    <div class="riga">
                        <select v-model="filtroFonte">
                            <option value="">Da ovunque ({{ foto.length }})</option>
                            <option v-for="f in fontiPresenti" :key="f" :value="f">
                                {{ FONTI[f].icona }} {{ FONTI[f].nome }}
                            </option>
                        </select>
                        <button type="button" class="btn btn-light btn-sm" @click="recentiPrima = !recentiPrima">
                            {{ recentiPrima ? '↓ Dalle più recenti' : '↑ Dalla prima' }}
                        </button>
                        <span class="muted conteggio">
                            {{ visibili.length }} foto
                        </span>
                        <button
                            v-if="qualcunaConAppunti"
                            type="button"
                            class="btn btn-light btn-sm"
                            :title="mostraAppunti ? 'Nascondi gli appunti sopra le foto' : 'Mostra gli appunti sopra le foto'"
                            @click="mostraAppunti = !mostraAppunti"
                        >✏️ {{ mostraAppunti ? 'Nascondi appunti' : 'Mostra appunti' }}</button>
                        <button v-if="puoScrivere && !aggiungendo" type="button" class="btn btn-sm" @click="apriCaricamento">
                            📷 Aggiungi foto
                        </button>
                        <button v-if="puoScrivere && !selezionando" type="button" class="btn btn-light btn-sm" @click="iniziaSelezione">
                            ☑ Seleziona
                        </button>
                        <button v-if="fontiPresenti.includes('punto')" type="button" class="btn btn-light btn-sm"
                                title="Le foto sulle tavole, con i PDF, pronte da aprire in Wedge" @click="esportandoWedge = true">
                            ⬇ Per Wedge
                        </button>
                    </div>

                    <div v-if="etichetteCantiere.length" class="riga etichette">
                        <button
                            v-for="e in etichetteCantiere"
                            :key="e.nome"
                            type="button"
                            class="filtro-etichetta"
                            :class="{ scelta: filtroEtichette.includes(e.nome) }"
                            @click="commutaEtichetta(e.nome)"
                        >{{ e.nome }} <span class="muted">{{ e.quante }}</span></button>
                    </div>
                </div>

                <!-- Cosa fare delle foto scelte: resta in vista scorrendo, perché
                     si sceglie in fondo e si agisce da qui. -->
                <div v-if="selezionando" class="card barra-selezione">
                    <div class="riga">
                        <strong>{{ selezionate.length }} {{ selezionate.length === 1 ? 'foto scelta' : 'foto scelte' }}</strong>
                        <button type="button" class="btn btn-light btn-sm" :disabled="!visibili.length" @click="commutaGruppo(visibili)">
                            {{ tutteScelte(visibili) ? 'Nessuna' : `Tutte (${visibili.length})` }}
                        </button>
                        <button
                            v-if="eliminabili.length"
                            type="button"
                            class="btn btn-danger btn-sm"
                            :disabled="operando"
                            @click="eliminaSelezionate"
                        >🗑 Togli {{ eliminabili.length }} foto</button>
                        <button type="button" class="btn btn-sm fine" @click="fineSelezione">Fine</button>
                    </div>

                    <div v-if="selezionate.length" class="riga">
                        <span class="muted piccolo">Etichette:</span>
                        <span v-for="e in etichetteSelezione" :key="e.nome" class="etichetta-comune">
                            {{ e.nome }} <span class="muted">{{ e.quante }}/{{ selezionate.length }}</span>
                            <button type="button" :title="`Togli «${e.nome}» dalle foto scelte`" :disabled="operando" @click="togliEtichetta(e)">×</button>
                        </span>
                        <!-- Sempre vuoto: quello che si scrive va subito sulle foto, e
                             ricompare fra le pastiglie qui accanto. -->
                        <EtichetteFoto
                            :etichette="[]"
                            modificabili
                            :suggerimenti="suggerimenti"
                            @cambiate="cambiaEtichette({ aggiungi: $event })"
                        />
                    </div>
                    <span v-else class="muted piccolo">Tocca le foto da scegliere. Con Maiusc si prendono tutte quelle in mezzo.</span>

                    <p v-if="erroreSelezione" class="errore esito">{{ erroreSelezione }}</p>
                    <p v-else-if="esitoSelezione" class="muted piccolo esito">{{ esitoSelezione }}</p>
                </div>

                <p v-if="!visibili.length" class="muted">Nessuna foto con questi filtri.</p>

                <section v-for="g in giorni" :key="g.giorno" class="giorno">
                    <h3>{{ nomeGiorno(g.giorno) }} <span class="muted">· {{ g.foto.length }}</span>
                        <button v-if="selezionando" type="button" class="scegli-giorno" @click="commutaGruppo(g.foto.map((x) => x.f))">
                            {{ tutteScelte(g.foto.map((x) => x.f)) ? 'togli il giorno' : 'scegli il giorno' }}
                        </button>
                    </h3>

                    <div class="griglia">
                        <article v-for="{ f, indice } in g.foto" :key="f.chiave" class="voce" :class="{ scelta: selezione.has(f.chiave) }">
                            <button
                                v-in-vista="() => inVista(f)"
                                type="button"
                                class="francobollo"
                                :class="{ 'da-scegliere': selezionando }"
                                :title="f.nome"
                                :aria-pressed="selezionando ? selezione.has(f.chiave) : undefined"
                                @click="selezionando ? scegliFoto(f, $event) : apri(indice)"
                            >
                                <img v-if="url[miniatura(f)]" :src="url[miniatura(f)]" :alt="f.nome" loading="lazy" />
                                <span v-else-if="errori[miniatura(f)]" class="muted">📷<br>{{ f.nome }}</span>
                                <AppuntiSopraFoto
                                    v-if="mostraAppunti && url[miniatura(f)] && appunti.di(f)"
                                    :appunti="appunti.di(f)"
                                    copri
                                />
                                <span v-if="selezionando" class="casella" aria-hidden="true">{{ selezione.has(f.chiave) ? '✓' : '' }}</span>
                                <span v-if="f.con_appunti" class="con-appunti" title="Sopra questa foto ci sono appunti o quote">✏️</span>
                            </button>

                            <div class="dettagli">
                                <div class="muted piccolo quando">
                                    <span>{{ ora(f.quando) }}<template v-if="f.autore"> · {{ f.autore }}</template></span>
                                    <button v-if="f.eliminabile && !selezionando" type="button" class="togli" title="Elimina questa foto" @click="eliminaFoto(f)">🗑</button>
                                </div>

                                <RouterLink v-if="collegamento(f)" :to="collegamento(f)" class="fonte" :title="`Apri: ${f.fonte.etichetta}`">
                                    <span>{{ FONTI[f.fonte.tipo]?.icona }}</span>
                                    <span>
                                        <strong>{{ f.fonte.etichetta }}</strong>
                                        <span v-if="f.fonte.dettaglio" class="dettaglio">{{ f.fonte.dettaglio }}</span>
                                    </span>
                                    <span class="vai">›</span>
                                </RouterLink>
                                <div v-else class="fonte">
                                    <span>{{ FONTI[f.fonte.tipo]?.icona }}</span>
                                    <span><strong>{{ f.fonte.etichetta }}</strong></span>
                                </div>

                                <!-- Dove sta sulla tavola: il ritaglio attorno al punto, con
                                     il segno e il cono. Finché non c'è (le foto dell'app lo
                                     hanno da quando qualcuno apre la tavola) non si mette
                                     niente: il collegamento alla tavola è già qui sopra. -->
                                <RouterLink v-if="anteprimaPunto(f) && !errori[anteprimaPunto(f)]" :to="collegamento(f)" class="punto"
                                            :title="`Apri la tavola ${f.punto.disegno} sul punto`">
                                    <img
                                        v-if="url[anteprimaPunto(f)]"
                                        :src="url[anteprimaPunto(f)]"
                                        alt="Il punto sulla tavola"
                                    />
                                    <span v-else v-in-vista="() => carica(anteprimaPunto(f))" class="muted piccolo">Carico la tavola…</span>
                                </RouterLink>

                                <p v-if="f.didascalia" class="didascalia">{{ f.didascalia }}</p>

                                <EtichetteFoto
                                    :etichette="f.etichette"
                                    :modificabili="puoScrivere"
                                    :suggerimenti="suggerimenti"
                                    @cambiate="etichetteCambiate(f, $event)"
                                />
                            </div>
                        </article>
                    </div>
                </section>
            </template>
        </template>

        <!-- La foto intera. Le frecce scorrono, Esc o un tocco fuori chiude. -->
        <div v-if="fotoAperta" class="grande" @click.self="aperta = null">
            <button type="button" class="freccia sinistra" :disabled="aperta === 0" @click="scorri(-1)">‹</button>
            <figure>
                <div v-if="url[fotoAperta.file]" class="cornice">
                    <img :src="url[fotoAperta.file]" :alt="fotoAperta.nome" @click="aperta = null" />
                    <AppuntiSopraFoto v-if="mostraAppunti && appunti.di(fotoAperta)" :appunti="appunti.di(fotoAperta)" />
                </div>
                <span v-else class="caricamento">Carico la foto…</span>
                <figcaption>
                    {{ nomeGiorno((fotoAperta.quando ?? '').slice(0, 10)) }}, {{ ora(fotoAperta.quando) }}
                    · {{ fotoAperta.fonte.etichetta }}
                    <RouterLink v-if="collegamento(fotoAperta)" :to="collegamento(fotoAperta)" @click="aperta = null">apri ›</RouterLink>
                    <button v-if="fotoAperta.con_appunti" type="button" class="annota" @click="mostraAppunti = !mostraAppunti">
                        {{ mostraAppunti ? '🙈 Nascondi appunti' : '👁 Mostra appunti' }}
                    </button>
                    <button type="button" class="annota" @click="apriAppunti(fotoAperta)">
                        ✏️ {{ fotoAperta.con_appunti ? 'Modifica gli appunti' : 'Appunti e quote' }}
                    </button>
                    <button v-if="fotoAperta.eliminabile" type="button" class="annota" @click="eliminaFoto(fotoAperta)">🗑 Elimina</button>
                </figcaption>
            </figure>
            <button type="button" class="freccia destra" :disabled="aperta >= visibili.length - 1" @click="scorri(1)">›</button>
        </div>

        <EsportaWedge v-if="esportandoWedge" :cantiere-id="cantiereId" @chiudi="esportandoWedge = false" />

        <AppuntiFoto
            v-if="annotando"
            :foto="{ tipo: annotando.tipo, id: annotando.id, nome: annotando.nome }"
            :src="url[annotando.file]"
            :titolo="annotando.fonte.etichetta"
            @salvati="(con, foglio) => salvati(annotando, con, foglio)"
            @chiudi="annotando = null"
        />
    </div>
</template>

<style scoped>
/* Una colonna sola, larga quanto la pagina. La classe non si chiama
   `foto-cantiere`: è già quella della miniatura del cantiere in
   CantiereDetail, e lo stile con ambito di un genitore vale anche sulla radice
   del figlio. Il suo `align-items: center` stringeva tutto al centro. */
.cronologia-foto { display: flex; flex-direction: column; width: 100%; }
.filtri { display: flex; flex-direction: column; gap: 10px; }
.riga { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.riga select { width: auto; }
.conteggio { margin-left: auto; }
.filtro-etichetta {
    border: 1px solid var(--bordo, #d7dce3); background: #fff; border-radius: 999px;
    padding: 3px 10px; font-size: 12.5px; cursor: pointer;
}
.filtro-etichetta.scelta { background: var(--blu-scuro, #0f2231); border-color: var(--blu-scuro, #0f2231); color: #fff; }
.filtro-etichetta.scelta .muted { color: rgba(255, 255, 255, .7); }

.barra-selezione {
    position: sticky; top: 8px; z-index: 20; display: flex; flex-direction: column; gap: 8px;
    padding: 12px 18px; box-shadow: 0 4px 14px rgba(15, 34, 49, .12);
}
.barra-selezione .fine { margin-left: auto; }
.barra-selezione .esito { margin: 0; }
.etichetta-comune {
    display: inline-flex; align-items: center; gap: 4px; background: #eef1f5; color: #44505d;
    border-radius: 999px; padding: 2px 10px; font-size: 12.5px;
}
.etichetta-comune button { border: 0; background: none; padding: 0 2px; cursor: pointer; color: inherit; font-size: 15px; line-height: 1; }
.scegli-giorno { border: 0; background: none; color: var(--blu, #2a6fb0); cursor: pointer; font-size: 12.5px; margin-left: 6px; }

.giorno h3 { font-size: 15px; margin: 22px 0 10px; }
/* «Mercoledì 25 novembre»: maiuscolo il giorno, non il mese. */
.giorno h3::first-letter { text-transform: uppercase; }
.griglia { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 14px; }

.voce {
    background: #fff; border: 1px solid var(--bordo, #e2e6ec); border-radius: 8px;
    overflow: hidden; display: flex; flex-direction: column;
}
.francobollo {
    width: 100%; aspect-ratio: 4 / 3; border: 0; padding: 0; background: #eef1f4;
    cursor: zoom-in; display: flex; align-items: center; justify-content: center;
    font-size: 12px; text-align: center; overflow: hidden;
}
.francobollo { position: relative; }
.francobollo.da-scegliere { cursor: pointer; }
.voce.scelta { border-color: var(--primary); box-shadow: 0 0 0 2px var(--primary); }
.casella {
    position: absolute; top: 6px; left: 6px; width: 24px; height: 24px; border-radius: 6px;
    background: rgba(255, 255, 255, .92); border: 2px solid var(--primary); color: #fff;
    display: flex; align-items: center; justify-content: center; font-size: 15px; font-weight: 700;
}
.voce.scelta .casella { background: var(--primary); }
.francobollo img { width: 100%; height: 100%; object-fit: cover; }
.con-appunti {
    position: absolute; top: 6px; right: 6px; background: rgba(255, 255, 255, .92);
    border-radius: 999px; padding: 1px 6px; font-size: 13px;
}

.dettagli { padding: 8px 10px 10px; display: flex; flex-direction: column; gap: 6px; }
.piccolo { font-size: 12px; }
.fonte {
    display: flex; gap: 6px; align-items: flex-start; text-decoration: none; color: inherit;
    font-size: 13px; line-height: 1.3;
}
.fonte strong { display: block; font-weight: 600; }
.fonte .dettaglio { display: block; color: var(--testo-tenue, #6b7785); font-size: 12px; }
.fonte .vai { margin-left: auto; color: var(--blu, #2a6fb0); font-size: 18px; line-height: 1; }
.fonte:hover strong { text-decoration: underline; }
.punto img { width: 100%; max-width: 320px; border: 1px solid var(--bordo, #e2e6ec); border-radius: 5px; display: block; }
.didascalia { margin: 0; font-size: 13px; }

.vuoto p { margin: 0 0 6px; }
.caricamento-foto { display: flex; flex-direction: column; gap: 8px; }
.caricamento-foto .etichetta { font-weight: 600; font-size: 13px; }
.caricamento-foto .serie { display: flex; flex-direction: column; gap: 6px; }
.caricamento-foto .azioni { justify-content: flex-end; }
.quando { display: flex; align-items: center; gap: 6px; }
.togli {
    margin-left: auto; background: none; border: 0; cursor: pointer; font-size: 14px;
    padding: 0 2px; opacity: .65;
}
.togli:hover { opacity: 1; }
.errore { color: var(--rosso, #c0392b); }

.grande {
    position: fixed; inset: 0; z-index: 1000; background: rgba(0, 0, 0, .9);
    display: flex; align-items: center; justify-content: center; gap: 8px;
}
.grande figure { margin: 0; display: flex; flex-direction: column; align-items: center; gap: 8px; max-width: 88vw; }
.grande .cornice { position: relative; line-height: 0; }
.grande .cornice img { display: block; }
.grande img { max-width: 88vw; max-height: 84vh; object-fit: contain; cursor: zoom-out; }
.grande figcaption { color: #e8ecf0; font-size: 13px; text-align: center; }
.grande figcaption a { color: #9cc7ff; }
.annota {
    margin-left: 10px; background: rgba(255, 255, 255, .14); color: #fff; border: 1px solid rgba(255, 255, 255, .3);
    border-radius: 999px; padding: 4px 12px; font-size: 13px; cursor: pointer;
}
.caricamento { color: #fff; }
.freccia {
    background: rgba(255, 255, 255, .12); color: #fff; border: 0; border-radius: 50%;
    width: 44px; height: 44px; font-size: 26px; cursor: pointer; flex: none;
}
.freccia:disabled { opacity: .25; cursor: default; }

/* Sul telefono in cima c'è la testata, che è fissa e starebbe sopra la barra. */
@media (max-width: 768px) { .barra-selezione { top: 76px; } }

@media (max-width: 720px) {
    .griglia { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); }
    .freccia { position: absolute; bottom: 16px; }
    .freccia.sinistra { left: 16px; }
    .freccia.destra { right: 16px; }
}
</style>

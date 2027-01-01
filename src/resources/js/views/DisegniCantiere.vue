<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount, defineAsyncComponent } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatDataOra, formatDimensione } from '../lib/format';
import Avviso from '../components/Avviso.vue';
import MiniaturaDisegno from '../components/MiniaturaDisegno.vue';
import PuntiComuni from '../components/PuntiComuni.vue';
import PuntoFoto from '../components/PuntoFoto.vue';
import { useRoute } from 'vue-router';
import { puoUscire } from '../lib/uscitaTavola';
import TestoConLink from '../components/TestoConLink.vue';

/**
 * Il visualizzatore si scarica solo quando si apre un disegno.
 *
 * Si porta dietro three.js e il lettore di DXF: oltre un megabyte di codice che
 * non ha senso far scaricare a chi apre l'applicazione per guardare le
 * scadenze, tanto più che il modulo disegni non ce l'hanno tutti. Con
 * l'importazione asincrona diventa un pezzo a parte, che arriva al primo
 * disegno aperto e resta in cache per quelli dopo.
 */
const VisualizzatoreDisegno = defineAsyncComponent(
    () => import('../components/VisualizzatoreDisegno.vue')
);

/**
 * I disegni di un cantiere: l'elenco delle tavole e quella che si sta guardando.
 *
 * Si guarda e basta. Chi disegna lo fa nel proprio CAD, e un secondo posto dove
 * modificare le tavole vorrebbe dire due versioni dello stesso disegno che
 * divergono senza che nessuno se ne accorga. Qui si carica, si guarda, si
 * scarica l'originale per lavorarci altrove.
 *
 * Una tavola aggiornata si carica come **versione nuova** della stessa: gli
 * appunti, i gruppi, le inquadrature e i link restano dove sono, e cadono al
 * loro posto purché il file sia esportato con la stessa origine, scala e
 * unità. La versione di prima non si perde: resta fra le precedenti, da
 * guardare e da scaricare, perché in cantiere qualcuno può star lavorando
 * ancora su quella.
 */
const props = defineProps({
    id: { type: [String, Number], required: true },
    // Se sul cantiere si usano anche le fotografie: i punti sulle tavole.
    conFotografie: { type: Boolean, default: false },
});

const route = useRoute();

const auth = useAuthStore();

const disegni = ref([]);
const converteDwg = ref(true);
const caricando = ref(true);
const avviso = ref(null);

// Il disegno aperto, completo dello stato dei livelli.
const aperto = ref(null);

/**
 * La tavola aperta prende il posto dell'elenco, non gli si mette sotto.
 *
 * Sotto, con un elenco lungo, finiva fuori dallo schermo: si toccava «Apri», non
 * cambiava niente di visibile, e si pensava che il pulsante non funzionasse.
 * Al posto dell'elenco si vede subito; chiudendola si torna alla riga da cui
 * si era partiti, non in cima a trenta tavole.
 */
const radice = ref(null);
let ultimaGuardata = null;

watch(aperto, async (adesso) => {
    await nextTick();

    if (adesso) {
        ultimaGuardata = adesso.id;
        radice.value?.scrollIntoView({ block: 'start' });
    } else if (ultimaGuardata !== null) {
        radice.value?.querySelector(`tr[data-disegno="${ultimaGuardata}"]`)?.scrollIntoView({ block: 'center' });
    }
});
const inApertura = ref(false);

// --- Versioni della tavola aperta ---------------------------------------

/** Il numero della versione precedente che si sta guardando; null è la corrente. */
const versioneAperta = ref(null);

watch(() => aperto.value?.id, () => { versioneAperta.value = null; });

const versioneVista = computed(() => (versioneAperta.value === null
    ? null
    : aperto.value?.versioni?.find((v) => v.numero === versioneAperta.value) ?? null));

/**
 * La tavola da dare al visualizzatore: per una versione precedente il formato
 * e i livelli sono quelli del suo file, il resto — appunti, gruppi, unità —
 * è della tavola, ed è proprio il punto.
 */
const disegnoVisto = computed(() => (versioneVista.value
    ? { ...aperto.value, formato: versioneVista.value.formato, layers: versioneVista.value.layers }
    : aperto.value));

const sorgenteVista = computed(() => (versioneVista.value ? `/versioni-disegni/${versioneVista.value.id}/vista` : null));

/** Il caricamento della versione nuova: { file } mentre lo si compila. */
const nuovaVersione = ref(null);
const caricandoVersione = ref(false);
const pannelloVersioni = ref(false);

/** La versione nuova dev'essere dello stesso tipo: PDF con PDF, CAD con CAD. */
const formatiVersione = computed(() => (aperto.value?.formato === 'pdf'
    ? '.pdf'
    : (converteDwg.value ? '.dwg,.dxf' : '.dxf')));

async function caricaVersione() {
    if (!nuovaVersione.value?.file || caricandoVersione.value) return;
    // La tavola si riapre sulla versione nuova: prima gli appunti in sospeso.
    if (!(await puoUscire())) return;

    caricandoVersione.value = true;
    avviso.value = null;

    const modulo = new FormData();
    modulo.append('file', nuovaVersione.value.file);

    try {
        const { data } = await api.post(`/disegni/${aperto.value.id}/versioni`, modulo);

        aggiornaRiga(data.id, data);
        versioneAperta.value = null;
        nuovaVersione.value = null;
        avviso.value = { testo: `Caricata la versione ${data.versione}: appunti, gruppi e link sono passati a lei.`, tipo: 'ok' };
    } catch (e) {
        nuovaVersione.value.errore = e.response?.data?.errors?.file?.[0]
            || e.response?.data?.message
            || 'Caricamento non riuscito.';
    } finally {
        caricandoVersione.value = false;
    }
}

async function scaricaVersione(versione) {
    try {
        const risposta = await api.get(`/versioni-disegni/${versione.id}/originale`, { responseType: 'blob' });
        const url = URL.createObjectURL(risposta.data);
        const link = document.createElement('a');

        link.href = url;
        link.download = versione.nome_file;
        link.click();

        URL.revokeObjectURL(url);
    } catch (e) {
        avviso.value = { testo: 'Non riesco a scaricare il file.', tipo: 'errore' };
    }
}

/** Passare a un'altra versione riapre la tavola: si chiede come per uscire. */
async function guardaVersione(numero) {
    if (numero === versioneAperta.value) return true;
    if (!(await puoUscire())) return false;

    versioneAperta.value = numero;

    return true;
}

async function sceltaVersione(evento) {
    const valore = evento.target.value === '' ? null : Number(evento.target.value);

    // Rifiutato: il menu torna a dire la versione che si sta guardando.
    if (!(await guardaVersione(valore))) evento.target.value = versioneAperta.value ?? '';
}

async function eliminaVersione(versione) {
    if (!confirm(`Elimino la versione ${versione.numero}? Il suo file sparisce, e i link fermi su di lei passano all'ultima.`)) return;

    try {
        await api.delete(`/versioni-disegni/${versione.id}`);

        if (versioneAperta.value === versione.numero) versioneAperta.value = null;
        aggiornaRiga(aperto.value.id, { versioni: aperto.value.versioni.filter((v) => v.id !== versione.id) });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a eliminare la versione.'), tipo: 'errore' };
    }
}

// Il modulo di caricamento, aperto solo quando serve.
const nuovo = ref(null);
const salvando = ref(false);

// --- Pagina per appunti ------------------------------------------------

/**
 * Una pagina bianca, a righe, a quadretti o a puntini, per prendere appunti a
 * mano: il conto fatto in cantiere, lo schizzo del particolare che sulla
 * tavola non c'è. Non si carica niente — il PDF lo scrive il server — e da lì
 * è una tavola come le altre: sta nell'elenco, si apre, ci si scrive sopra con
 * gli appunti, si scarica e finisce nello ZIP del cantiere.
 *
 * `{ nome, sfondo, orizzontale }` mentre lo si compila. Lo sfondo scelto qui
 * non è definitivo: si cambia dal foglio aperto, quando si vuole.
 */
const nuovoFoglio = ref(null);
const creandoFoglio = ref(false);

const SFONDI = [
    { valore: 'bianco', nome: 'Bianco' },
    { valore: 'righe', nome: 'Righe' },
    { valore: 'quadretti', nome: 'Quadretti' },
    { valore: 'puntini', nome: 'Puntini' },
];

function apriFoglio() {
    nuovo.value = null;
    nuovoFoglio.value = { nome: '', sfondo: 'quadretti', orizzontale: false };
}

async function creaFoglio() {
    creandoFoglio.value = true;
    avviso.value = null;

    try {
        const { data } = await api.post(`/cantieri/${props.id}/disegni/foglio`, {
            // Vuoto lascia al server il nome con la data, che è il suo.
            nome: nuovoFoglio.value.nome.trim() || null,
            sfondo: nuovoFoglio.value.sfondo,
            orizzontale: nuovoFoglio.value.orizzontale,
        });

        disegni.value = [data, ...disegni.value];
        nuovoFoglio.value = null;

        // Si crea per scriverci: si apre subito, con la penna in mano.
        await apri(data);
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a creare la pagina.'), tipo: 'errore' };
    } finally {
        creandoFoglio.value = false;
    }
}

/** Il foglio aperto ha cambiato carta: l'elenco lo deve sapere. */
function sfondoCambiato({ id, sfondo, dimensione }) {
    aggiornaRiga(id, { sfondo, dimensione });
}

// La rinomina avviene nella riga stessa: aprire una finestra per cambiare una
// parola è un giro lungo per un gesto corto.
const inModifica = ref(null);

/**
 * L'eredità: prendersi gruppi e inquadrature di un'altra tavola.
 *
 * { destinazione, da, gruppi: [id], inquadrature: [id] } — `destinazione` nulla
 * mentre si compila il caricamento, perché il disegno non esiste ancora.
 */
const eredita = ref(null);

/** Solo le tavole che hanno qualcosa da dare: le altre sarebbero righe vuote. */
const sorgenti = computed(() => disegni.value.filter(
    (d) => (d.gruppi?.length || d.inquadrature?.length) && d.id !== eredita.value?.destinazione
));

const sorgente = computed(() => disegni.value.find((d) => d.id === eredita.value?.da) ?? null);

/**
 * Cosa si può caricare.
 *
 * Il PDF c'è sempre: lo legge il browser e non ha bisogno di niente sul
 * server. Il DWG invece dipende dal convertitore, e dove non c'è non va
 * nemmeno offerto — vedi `converte_dwg`.
 */
const formati = computed(() => (converteDwg.value ? '.dwg,.dxf,.pdf' : '.dxf,.pdf'));

/** Solo un DWG passa dal convertitore, e solo per lui l'attesa va spiegata. */
const daConvertire = computed(() => /\.dwg$/i.test(nuovo.value?.file?.name ?? ''));

onMounted(carica);

// --- Disegno temporaneo: aperto per guardarlo, senza tenerlo ------------

/**
 * Capita di ricevere una tavola e volerla solo guardare, senza che finisca fra
 * i disegni del cantiere. Il file passa dalla stessa strada di tutti gli altri
 * — è l'unico modo di leggere un DWG, che si converte sul server — ma nasce
 * marcato come temporaneo: lo vede solo chi l'ha aperto, non entra in elenco, e
 * il server lo cancella con il suo file appena lo si chiude.
 *
 * Finché è aperto si può decidere di tenerlo: vedi `conserva()`.
 */
const selettoreTemporaneo = ref(null);
const aprendoTemporaneo = ref(false);

// Il modulo «salva fra i disegni», aperto sopra la tavola temporanea.
const daConservare = ref(null);
const conservando = ref(false);

async function apriTemporaneo(evento) {
    const file = evento.target.files[0] ?? null;

    // Svuotato subito: scegliere due volte lo stesso file deve riaprirlo, e
    // un campo che lo ricorda non farebbe partire il `change`.
    evento.target.value = '';

    if (!file) return;

    aprendoTemporaneo.value = true;
    avviso.value = null;

    const modulo = new FormData();
    modulo.append('file', file);
    modulo.append('temporaneo', '1');

    try {
        const { data } = await api.post(`/cantieri/${props.id}/disegni`, modulo);

        await apri(data);
    } catch (e) {
        avviso.value = {
            testo: e.response?.data?.errors?.file?.[0]
                || e.response?.data?.message
                || 'Non riesco ad aprire questo file.',
            tipo: 'errore',
        };
    } finally {
        aprendoTemporaneo.value = false;
    }
}

function apriConserva() {
    daConservare.value = { nome: aperto.value.nome, descrizione: '' };
}

async function conserva() {
    conservando.value = true;

    try {
        const { data } = await api.post(`/disegni/${aperto.value.id}/conserva`, {
            nome: daConservare.value.nome,
            descrizione: daConservare.value.descrizione || null,
        });

        // Da qui è un disegno come gli altri: entra in elenco, e la tavola
        // aperta resta aperta — con i livelli e gli appunti dov'erano.
        disegni.value = [{ ...data, gruppi: aperto.value.gruppi, inquadrature: aperto.value.inquadrature }, ...disegni.value];
        aperto.value = { ...aperto.value, ...data };
        daConservare.value = null;
        avviso.value = { testo: 'Disegno salvato fra quelli del cantiere.', tipo: 'ok' };
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare il disegno.'), tipo: 'errore' };
    } finally {
        conservando.value = false;
    }
}

/**
 * Chiude la tavola. Su una temporanea con degli appunti salvati si chiede
 * prima: sono l'unica cosa che chiudendo si perde senza averla sotto gli occhi.
 */
async function chiudi() {
    if (!(await puoUscire())) return;

    if (aperto.value?.temporaneo && aperto.value.lucidi?.length
        && !confirm('Questo disegno è temporaneo: chiudendolo si perdono anche gli appunti che ci hai salvato sopra. Chiudo?')) {
        return;
    }

    aperto.value = null;
}

// Un temporaneo se ne va quando smette di essere la tavola aperta — chiuso, o
// sostituito da un'altra. Guardare `aperto` invece di ricordarselo in ogni
// punto che lo cambia: sono tanti, e ne basterebbe uno dimenticato per
// lasciare un file sul server.
watch(aperto, (adesso, prima) => {
    if (prima?.temporaneo && prima.id !== adesso?.id) {
        daConservare.value = null;
        api.delete(`/disegni/${prima.id}`).catch(() => {});
    }
});

onBeforeUnmount(() => {
    if (aperto.value?.temporaneo) api.delete(`/disegni/${aperto.value.id}`).catch(() => {});
});

/**
 * La scheda che si chiude o la pagina che si ricarica.
 *
 * `fetch` con `keepalive` e non axios: una richiesta normale viene abbandonata
 * insieme alla pagina. Se nemmeno questa arriva — il browser ucciso di colpo —
 * ci pensa il server, che i temporanei vecchi di un giorno li toglie da sé.
 */
function allaChiusuraDellaPagina() {
    if (!aperto.value?.temporaneo) return;

    fetch(`/api/disegni/${aperto.value.id}`, {
        method: 'DELETE',
        keepalive: true,
        headers: {
            Authorization: `Bearer ${localStorage.getItem('bcse_token') ?? ''}`,
            Accept: 'application/json',
        },
    }).catch(() => {});
}

window.addEventListener('pagehide', allaChiusuraDellaPagina);
onBeforeUnmount(() => window.removeEventListener('pagehide', allaChiusuraDellaPagina));

// --- Punti delle fotografie ---------------------------------------------

/**
 * I punti della tavola aperta, e quello aperto nel pannello.
 *
 * Si chiedono a parte e non con il disegno: sono di un altro modulo, e una
 * tavola si deve aprire anche dove le fotografie sono spente.
 */
const puntiFoto = ref([]);
const pannelloPunto = ref(null);   // { punto, soloFoto } oppure { nuovo: { x, y, anteprima } }
const puntoEvidenziato = ref(null);

/** Anche le foto delle altre tavole con dei punti comuni, al loro posto su questa. */
const CON_RIFLESSI = { params: { riflessi: 1 } };
const leggiPunti = async (id) => (await api.get(`/disegni/${id}/punti-foto`, CON_RIFLESSI)).data;

// --- Punti comuni con le altre tavole -----------------------------------

/** Quello che il pannello dei punti comuni fa vedere sulla tavola; null è chiuso. */
const puntiComuni = ref(null);
const pannelloComuni = ref(null);
const visualizzatore = ref(null);

function commutaPuntiComuni() {
    // I punti stanno sulla tavola attuale: il pulsante non c'è su una versione vecchia.
    puntiComuni.value = puntiComuni.value ? null : { punti: {}, riquadro: null, daSegnare: null };
}

async function rileggiPunti() {
    const id = aperto.value?.id;

    try {
        const freschi = await leggiPunti(id);
        if (aperto.value?.id === id) puntiFoto.value = freschi;
    } catch {
        // Ci pensa la firma, al prossimo giro.
    }
}

/**
 * Il punto come lo ridà il server, tenendo il posto che ha su questa tavola:
 * salvando il titolo di una foto messa altrove tornano le coordinate di là.
 */
function suQuestaTavola(punto) {
    const prima = puntiFoto.value.find((p) => p.id === punto.id);

    return prima?.riflesso
        ? { ...punto, x: prima.x, y: prima.y, direzione: prima.direzione, riflesso: prima.riflesso }
        : punto;
}

/**
 * Le etichette da suggerire: quelle di tutto il cantiere — note, verbali,
 * altre tavole — più quelle messe adesso su questa, che il server ancora
 * non ci ha ridato.
 */
const etichetteCantiere = ref([]);
const etichetteUsate = computed(() => [...new Set([
    ...etichetteCantiere.value,
    ...puntiFoto.value.flatMap((p) => p.foto.flatMap((f) => f.etichette ?? [])),
])].sort());

async function caricaEtichetteCantiere() {
    try {
        const { data } = await api.get(`/cantieri/${props.id}/fotografie/etichette`);
        etichetteCantiere.value = data.map((e) => e.nome);
    } catch {
        // Senza, si suggeriscono quelle della tavola: si scrive lo stesso.
    }
}

watch(aperto, async (adesso, prima) => {
    if (adesso?.id === prima?.id) return;

    puntiFoto.value = [];
    pannelloPunto.value = null;
    puntiComuni.value = null;

    if (!props.conFotografie || !adesso || adesso.temporaneo) return;

    if (!etichetteCantiere.value.length) caricaEtichetteCantiere();

    try {
        puntiFoto.value = await leggiPunti(adesso.id);

        // Arrivati dalla cronologia delle foto: il punto si apre da sé.
        const chiesto = puntiFoto.value.find((p) => p.id === puntoEvidenziato.value);
        if (chiesto) pannelloPunto.value = { punto: chiesto };
    } catch {
        // Il 403 vuol dire «fotografie non in uso qui»: la tavola resta com'è.
    }
});

/**
 * Le foto che arrivano dal telefono, in tempo reale.
 *
 * Chi è in cantiere scatta con l'app CantiereBoard Foto e chi tiene il tablet
 * deve vedersele comparire sulla tavola senza ricaricare. Ogni pochi secondi
 * si chiede la **firma** dei punti (due conteggi lato server, pochi byte) e
 * solo quando cambia si rilegge l'elenco. Con la scheda nascosta non si chiede
 * niente: il controllo riparte appena la scheda torna in primo piano.
 */
const OGNI_QUANTO_FIRMA = 5000;
let firmaPunti = null;
let timerFirma = null;

async function controllaFirmaPunti() {
    const tavola = aperto.value;
    if (!props.conFotografie || !tavola || tavola.temporaneo || document.hidden) return;

    try {
        const { firma } = (await api.get(`/disegni/${tavola.id}/punti-foto/firma`, CON_RIFLESSI)).data;
        // La prima firma della tavola è il punto di partenza, non un cambiamento.
        if (firmaPunti !== null && firma !== firmaPunti && aperto.value?.id === tavola.id) {
            const aggiornati = await leggiPunti(tavola.id);
            puntiFoto.value = aggiornati;
            // Il pannello aperto si aggiorna solo se le sue foto sono cambiate:
            // chi sta scrivendo appunti su una foto non deve vedersi rifare il
            // pannello sotto le dita per un punto spostato altrove.
            const nelPannello = pannelloPunto.value?.punto;
            if (nelPannello) {
                const fresco = aggiornati.find((p) => p.id === nelPannello.id);
                const ids = (p) => (p.foto ?? []).map((f) => f.id).join(',');
                if (fresco && ids(fresco) !== ids(nelPannello)) {
                    pannelloPunto.value = { ...pannelloPunto.value, punto: fresco };
                }
            }
        }
        firmaPunti = firma;
    } catch {
        // Rete assente o fotografie spente: si riprova al giro dopo.
    }
}

watch(aperto, () => { firmaPunti = null; });
onMounted(() => { timerFirma = setInterval(controllaFirmaPunti, OGNI_QUANTO_FIRMA); });
onBeforeUnmount(() => clearInterval(timerFirma));

function puntoSalvato(salvato, appenaCreato) {
    const punto = suQuestaTavola(salvato);
    const altri = puntiFoto.value.filter((p) => p.id !== punto.id);
    puntiFoto.value = [...altri, punto];
    pannelloPunto.value = { punto };

    if (appenaCreato) puntoEvidenziato.value = punto.id;
}

/** L'anteprima fatta in sottofondo dal visualizzatore: il pannello non si tocca. */
function puntoAggiornato(punto) {
    puntiFoto.value = puntiFoto.value.map((p) => (p.id === punto.id ? suQuestaTavola(punto) : p));
}

function puntoEliminato(id) {
    puntiFoto.value = puntiFoto.value.filter((p) => p.id !== id);
    pannelloPunto.value = null;
}

async function carica() {
    caricando.value = true;

    try {
        const { data } = await api.get(`/cantieri/${props.id}/disegni`);
        disegni.value = data.disegni;
        converteDwg.value = data.converte_dwg;

        // Un collegamento può chiedere una tavola, e un punto su di lei.
        const chiesto = Number(route.query.disegno);
        if (chiesto && !aperto.value && disegni.value.some((d) => d.id === chiesto)) {
            puntoEvidenziato.value = Number(route.query.punto) || null;
            apri({ id: chiesto });
        }
    } catch (e) {
        // Il 403 qui vuol dire «il modulo non è in uso su questo cantiere»:
        // non è un errore da mostrare, è una parte di pagina che non c'è.
        if (e.response?.status !== 403) {
            avviso.value = { testo: 'Non riesco a caricare i disegni.', tipo: 'errore' };
        }
    } finally {
        caricando.value = false;
    }
}

async function apri(disegno) {
    if (aperto.value && aperto.value.id !== disegno.id && !(await puoUscire())) return;

    inApertura.value = true;

    try {
        const { data } = await api.get(`/disegni/${disegno.id}`);
        aperto.value = data;
    } catch (e) {
        avviso.value = { testo: 'Non riesco ad aprire questo disegno.', tipo: 'errore' };
    } finally {
        inApertura.value = false;
    }
}

function apriCaricamento() {
    nuovoFoglio.value = null;
    nuovo.value = { file: null, nome: '', descrizione: '' };
    // Al caricamento l'eredità si compila prima che il disegno esista: la
    // destinazione si saprà solo dopo, e resta nulla fin lì.
    eredita.value = { destinazione: null, da: null, gruppi: [], inquadrature: [] };
}

function apriEredita(disegno) {
    eredita.value = { destinazione: disegno.id, da: null, gruppi: [], inquadrature: [] };
}

/**
 * Scegliendo la tavola di origine si spunta tutto.
 *
 * Chi eredita quasi sempre vuole tutto: la revisione nuova della pianta è la
 * stessa pianta. Togliere due spunte è meno lavoro che metterne otto.
 */
function scegliSorgente(id) {
    const da = disegni.value.find((d) => d.id === Number(id));

    eredita.value.da = da?.id ?? null;
    eredita.value.gruppi = (da?.gruppi ?? []).map((g) => g.id);
    eredita.value.inquadrature = (da?.inquadrature ?? []).map((i) => i.id);
}

function commutaScelta(elenco, id) {
    const dentro = eredita.value[elenco];

    eredita.value[elenco] = dentro.includes(id) ? dentro.filter((x) => x !== id) : [...dentro, id];
}

/** Applica l'eredità a un disegno e riporta il risultato dove serve. */
async function applicaEredita(disegnoId) {
    if (!eredita.value?.da) return null;

    const { data } = await api.post(`/disegni/${disegnoId}/eredita`, {
        da: eredita.value.da,
        gruppi: eredita.value.gruppi,
        inquadrature: eredita.value.inquadrature,
    });

    aggiornaRiga(disegnoId, { gruppi: data.gruppi, inquadrature: data.inquadrature });

    return data.presi;
}

/** Tiene allineati l'elenco e la tavola aperta, che sono due copie della stessa riga. */
function aggiornaRiga(id, campi) {
    disegni.value = disegni.value.map((d) => (d.id === id ? { ...d, ...campi } : d));

    if (aperto.value?.id === id) aperto.value = { ...aperto.value, ...campi };
}

// --- Gruppi e inquadrature della tavola aperta -------------------------

async function salvaGruppo(gruppo) {
    try {
        const { data } = await api.post(`/disegni/${aperto.value.id}/gruppi`, gruppo);

        aggiornaRiga(aperto.value.id, { gruppi: [...(aperto.value.gruppi ?? []), data] });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare il gruppo.'), tipo: 'errore' };
    }
}

async function aggiornaGruppo({ id, ...gruppo }) {
    try {
        const { data } = await api.put(`/gruppi-livelli/${id}`, gruppo);

        aggiornaRiga(aperto.value.id, {
            gruppi: (aperto.value.gruppi ?? []).map((g) => (g.id === id ? data : g)),
        });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare il gruppo.'), tipo: 'errore' };
    }
}

async function eliminaGruppo(id) {
    try {
        await api.delete(`/gruppi-livelli/${id}`);

        aggiornaRiga(aperto.value.id, { gruppi: (aperto.value.gruppi ?? []).filter((g) => g.id !== id) });
    } catch (e) {
        avviso.value = { testo: 'Non riesco a eliminare il gruppo.', tipo: 'errore' };
    }
}

async function salvaInquadratura(dati) {
    try {
        const { data } = await api.post(`/disegni/${aperto.value.id}/inquadrature`, dati);

        aggiornaRiga(aperto.value.id, { inquadrature: [...(aperto.value.inquadrature ?? []), data] });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare l\'inquadratura.'), tipo: 'errore' };
    }
}

async function aggiornaInquadratura({ id, ...inquadratura }) {
    try {
        const { data } = await api.put(`/inquadrature/${id}`, inquadratura);

        aggiornaRiga(aperto.value.id, {
            inquadrature: (aperto.value.inquadrature ?? []).map((i) => (i.id === id ? data : i)),
        });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare l\'inquadratura.'), tipo: 'errore' };
    }
}

async function eliminaInquadratura(id) {
    try {
        await api.delete(`/inquadrature/${id}`);

        aggiornaRiga(aperto.value.id, {
            inquadrature: (aperto.value.inquadrature ?? []).filter((i) => i.id !== id),
        });
    } catch (e) {
        avviso.value = { testo: 'Non riesco a eliminare l\'inquadratura.', tipo: 'errore' };
    }
}

/**
 * L'unità di misura della tavola, scelta dal metro.
 *
 * Sta sul disegno e non nel browser di chi misura: è un fatto del file — quella
 * pianta *è* in millimetri — e scoprirlo una volta deve bastare per tutti
 * quelli che la apriranno dopo.
 */
async function impostaUnita(unita) {
    try {
        const { data } = await api.put(`/disegni/${aperto.value.id}`, { unita });

        aggiornaRiga(aperto.value.id, { unita: data.unita });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare l\'unità di misura.'), tipo: 'errore' };
    }
}

/**
 * Quante unità di disegno fanno un'unità vera.
 *
 * Serve alle planimetrie PDF, dove le coordinate sono punti del foglio
 * stampato: si misura qualcosa di noto, si dice quant'è, e da lì in poi il
 * metro parla in metri. Resta sulla tavola e vale per chiunque la apra dopo —
 * è una proprietà del disegno, non di chi lo sta guardando.
 */
async function impostaCalibrazione(calibrazione) {
    try {
        const { data } = await api.put(`/disegni/${aperto.value.id}`, { calibrazione });

        aggiornaRiga(aperto.value.id, { calibrazione: data.calibrazione });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a salvare la calibrazione.'), tipo: 'errore' };
    }
}

/**
 * La miniatura è cambiata: la riga dell'elenco la deve far vedere subito.
 *
 * L'ha già salvata il visualizzatore, che è l'unico a poterla comporre; qui
 * arriva solo la versione nuova. Con l'id e non con la tavola aperta: quella
 * automatica si compone in sottofondo, e nel frattempo se ne può aver aperta
 * un'altra.
 *
 * Quella di una pagina per appunti si rifà alla chiusura, e arriva come
 * promessa: il visualizzatore la manda finché c'è ancora, la versione arriva
 * a tavola chiusa. Se non è venuta (niente da fotografare, rete giù) la riga
 * resta com'era.
 */
function miniaturaCambiata({ id, versione, attesa }) {
    if (attesa) {
        attesa.then((nuova) => {
            if (nuova !== undefined) aggiornaRiga(id, { miniatura_versione: nuova });
        });

        return;
    }

    aggiornaRiga(id, { miniatura_versione: versione });
}

// --- Appunti a mano sulla tavola aperta --------------------------------

/**
 * I fogli di appunti li disegna il visualizzatore, di salvarli si occupa la
 * pagina: stessa divisione di gruppi e inquadrature. Quello che arriva qui sono
 * già tratti in coordinate del disegno, pronti da mandare.
 *
 * Il foglio di sessione passa di qui quando diventa un foglio salvato: con un
 * nome scelto, o da solo col nome della data (`automatico`). Come per
 * l'aggiornamento, `fatto` dice com'è andata prima che l'elenco si ricomponga,
 * e il salvataggio automatico fallito non apre un avviso: lo dice la barra.
 * Il disegno arriva con la richiesta perché la tavola può essere già chiusa.
 */
async function salvaLucido({ disegno, nome, tratti, automatico = false, fatto }) {
    const disegnoId = disegno ?? aperto.value?.id;

    if (!disegnoId) return;

    try {
        const { data } = await api.post(`/disegni/${disegnoId}/lucidi`, { nome, tratti });

        fatto?.(true);

        if (aperto.value?.id === disegnoId) {
            aggiornaRiga(disegnoId, { lucidi: [data, ...(aperto.value.lucidi ?? [])] });
        }
    } catch (e) {
        fatto?.(false);
        if (!automatico) avviso.value = { testo: messaggio(e, 'Non riesco a salvare gli appunti.'), tipo: 'errore' };
    }
}

/**
 * `fatto` dice al visualizzatore com'è andata, **prima** che l'elenco si
 * ricomponga: è così che sa quali tratti sono salvati e quali sono arrivati
 * dopo. Un salvataggio automatico fallito non apre un avviso a ogni
 * tentativo: lo dice l'etichetta in barra, e si riprova da solo.
 */
async function aggiornaLucido({ id, nome, tratti, automatico = false, fatto }) {
    // La tavola può essere già chiusa quando arriva la risposta: il
    // salvataggio parte anche all'uscita, ed è giusto che arrivi lo stesso.
    const disegnoId = aperto.value?.id;

    try {
        const { data } = await api.put(`/lucidi/${id}`, { nome, tratti });

        fatto?.(true);

        if (aperto.value?.id === disegnoId) {
            aggiornaRiga(disegnoId, {
                lucidi: (aperto.value.lucidi ?? []).map((l) => (l.id === id ? data : l)),
            });
        }
    } catch (e) {
        // Il foglio lo sta scrivendo un altro: lo dice il visualizzatore, che
        // sposta quello che si era scritto su un foglio nuovo.
        const preso = e.response?.status === 423 ? e.response.data : null;

        fatto?.(false, preso);
        if (!automatico && !preso) avviso.value = { testo: messaggio(e, 'Non riesco a salvare gli appunti.'), tipo: 'errore' };
    }
}

/**
 * Il foglio com'è adesso sul server, arrivato prendendolo per scriverci:
 * prende il posto della copia dell'elenco, che può essere di prima che un
 * collega ci scrivesse.
 */
function lucidoFresco(data) {
    if (!aperto.value) return;

    aggiornaRiga(aperto.value.id, {
        lucidi: (aperto.value.lucidi ?? []).map((l) => (l.id === data.id ? data : l)),
    });
}

async function eliminaLucido(id) {
    try {
        await api.delete(`/lucidi/${id}`);

        aggiornaRiga(aperto.value.id, { lucidi: (aperto.value.lucidi ?? []).filter((l) => l.id !== id) });
    } catch (e) {
        avviso.value = { testo: messaggio(e, 'Non riesco a eliminare gli appunti.'), tipo: 'errore' };
    }
}

/**
 * Più fogli in uno: lo fa il server tutto insieme, e risponde con i fogli
 * della tavola come sono dopo — quello unito al posto dei suoi pezzi.
 */
async function unisciLucidi({ lucidi, nome }) {
    try {
        const { data } = await api.post(`/disegni/${aperto.value.id}/lucidi/unisci`, { lucidi, nome });

        aggiornaRiga(aperto.value.id, { lucidi: data });
    } catch (e) {
        avviso.value = {
            testo: e.response?.data?.errors?.lucidi?.[0] || messaggio(e, 'Non riesco a unire gli appunti.'),
            tipo: 'errore',
        };
        // Il «unisco…» nel pannello non deve restare lì a dire che sta
        // ancora lavorando: si rimanda l'elenco com'era.
        aggiornaRiga(aperto.value.id, { lucidi: [...(aperto.value.lucidi ?? [])] });
    }
}

/** Il messaggio scritto dal server se c'è, il nostro se non c'è. */
function messaggio(e, ripiego) {
    return e.response?.data?.errors?.nome?.[0] || e.response?.data?.message || ripiego;
}

async function confermaEredita() {
    const presi = await applicaEredita(eredita.value.destinazione).catch(() => null);

    avviso.value = presi
        ? { testo: `Ereditati ${presi.gruppi} gruppi e ${presi.inquadrature} inquadrature.`, tipo: 'ok' }
        : { testo: 'Non riesco a ereditare da quella tavola.', tipo: 'errore' };

    eredita.value = null;
}

function scegliFile(evento) {
    const file = evento.target.files[0] ?? null;
    nuovo.value.file = file;

    // Il nome del file è quasi sempre una sigla («TAV_03_REV_B»): si propone,
    // perché è meglio di niente, ma resta lì da riscrivere.
    if (file && !nuovo.value.nome) {
        nuovo.value.nome = file.name.replace(/\.(dwg|dxf|pdf)$/i, '');
    }
}

async function salva() {
    if (!nuovo.value.file) return;

    salvando.value = true;
    avviso.value = null;

    const modulo = new FormData();
    modulo.append('file', nuovo.value.file);
    modulo.append('nome', nuovo.value.nome);

    if (nuovo.value.descrizione) {
        modulo.append('descrizione', nuovo.value.descrizione);
    }

    try {
        const { data } = await api.post(`/cantieri/${props.id}/disegni`, modulo);
        disegni.value = [data, ...disegni.value];

        // L'eredità arriva subito dopo, e non dentro il caricamento: se il file
        // è passato, il disegno c'è comunque — anche se copiare i gruppi
        // fallisse, e in quel caso si rifà dal pannello senza ricaricare nulla.
        const presi = await applicaEredita(data.id).catch(() => null);

        nuovo.value = null;
        eredita.value = null;
        avviso.value = {
            testo: presi
                ? `Disegno caricato, con ${presi.gruppi} gruppi e ${presi.inquadrature} inquadrature ereditati.`
                : 'Disegno caricato.',
            tipo: 'ok',
        };

        // Chi carica un disegno lo vuole vedere: è il modo più rapido per
        // accorgersi che è la tavola sbagliata.
        await apri(data);
    } catch (e) {
        // Il messaggio della conversione fallita è scritto per essere letto —
        // dice cosa fare — e va mostrato tale e quale.
        avviso.value = {
            testo: e.response?.data?.errors?.file?.[0]
                || e.response?.data?.message
                || 'Caricamento non riuscito.',
            tipo: 'errore',
        };
    } finally {
        salvando.value = false;
    }
}

function iniziaModifica(disegno) {
    inModifica.value = { id: disegno.id, nome: disegno.nome, descrizione: disegno.descrizione || '' };
}

async function salvaModifica() {
    try {
        const { data } = await api.put(`/disegni/${inModifica.value.id}`, {
            nome: inModifica.value.nome,
            descrizione: inModifica.value.descrizione || null,
        });

        disegni.value = disegni.value.map((d) => (d.id === data.id ? { ...d, ...data } : d));

        if (aperto.value?.id === data.id) {
            aperto.value = { ...aperto.value, nome: data.nome, descrizione: data.descrizione };
        }

        inModifica.value = null;
    } catch (e) {
        avviso.value = { testo: 'Non riesco a salvare il nome.', tipo: 'errore' };
    }
}

async function elimina(disegno) {
    if (!confirm(`Elimino «${disegno.nome}»? Sparisce anche il file caricato.`)) return;

    try {
        await api.delete(`/disegni/${disegno.id}`);
        disegni.value = disegni.value.filter((d) => d.id !== disegno.id);

        if (aperto.value?.id === disegno.id) {
            aperto.value = null;
        }
    } catch (e) {
        avviso.value = { testo: 'Non riesco a eliminare il disegno.', tipo: 'errore' };
    }
}

/**
 * L'originale si scarica con il token, come ogni altro allegato: passa
 * dall'API e non da un indirizzo statico, quindi serve il giro del blob.
 */
async function scaricaOriginale(disegno) {
    try {
        const risposta = await api.get(`/disegni/${disegno.id}/originale`, { responseType: 'blob' });
        const url = URL.createObjectURL(risposta.data);
        const link = document.createElement('a');

        link.href = url;
        link.download = disegno.nome_file;
        link.click();

        URL.revokeObjectURL(url);
    } catch (e) {
        avviso.value = { testo: 'Non riesco a scaricare il file.', tipo: 'errore' };
    }
}
</script>

<template>
    <div ref="radice">
        <Avviso v-if="avviso" :testo="avviso.testo" :tipo="avviso.tipo" :durata="avviso.tipo === 'ok' ? 3000 : 0"
                @chiudi="avviso = null" />

        <div v-show="!aperto && !inApertura" class="card">
            <div class="toolbar" style="margin-bottom:6px;">
                <h3 style="margin:0;">Disegni</h3>
                <div v-if="auth.canWrite && !nuovo && !nuovoFoglio" style="display:flex; gap:6px; flex-wrap:wrap;">
                    <!-- Solo per guardarlo: niente nome da dare, niente riga in
                         elenco. Il campo del file è nascosto e lo apre il
                         pulsante, perché qui non c'è un modulo da compilare. -->
                    <button class="btn btn-light btn-sm" :disabled="aprendoTemporaneo"
                            title="Apre un file per consultarlo, senza aggiungerlo ai disegni del cantiere"
                            @click="selettoreTemporaneo.click()">
                        {{ aprendoTemporaneo ? 'Apro…' : 'Apri senza salvare' }}
                    </button>
                    <input ref="selettoreTemporaneo" type="file" :accept="formati" hidden @change="apriTemporaneo" />
                    <button class="btn btn-light btn-sm" title="Una pagina bianca, a righe, a quadretti o a puntini su cui scrivere a mano"
                            @click="apriFoglio">+ Pagina per appunti</button>
                    <button class="btn btn-sm" @click="apriCaricamento">+ Carica disegno</button>
                </div>
            </div>

            <form v-if="nuovoFoglio" class="caricamento" @submit.prevent="creaFoglio">
                <div class="form-field">
                    <label>Nome</label>
                    <input v-model="nuovoFoglio.nome" maxlength="255" placeholder="Se lo lasci vuoto: «Appunti del» e la data" />
                </div>

                <div class="form-field">
                    <label>Sfondo <span class="muted">(si cambia anche dopo, dal foglio aperto)</span></label>
                    <div class="sfondi">
                        <label v-for="f in SFONDI" :key="f.valore" class="sfondo" :class="{ scelto: nuovoFoglio.sfondo === f.valore }">
                            <input v-model="nuovoFoglio.sfondo" type="radio" name="sfondo" :value="f.valore" />
                            <span class="carta" :class="[`carta-${f.valore}`, { coricata: nuovoFoglio.orizzontale }]"></span>
                            {{ f.nome }}
                        </label>
                    </div>
                </div>

                <div class="form-field">
                    <label>Foglio</label>
                    <div class="verso">
                        <label><input v-model="nuovoFoglio.orizzontale" type="radio" :value="false" /> A4 verticale</label>
                        <label><input v-model="nuovoFoglio.orizzontale" type="radio" :value="true" /> A4 orizzontale</label>
                    </div>
                </div>

                <div style="display:flex; gap:8px;">
                    <button class="btn" :disabled="creandoFoglio">{{ creandoFoglio ? 'Creo…' : 'Crea e apri' }}</button>
                    <button type="button" class="btn btn-light" :disabled="creandoFoglio" @click="nuovoFoglio = null">Annulla</button>
                </div>
            </form>

            <p v-if="aprendoTemporaneo" class="muted nota">
                Apro il file: un DWG grande può metterci qualche decina di secondi, perché va convertito.
            </p>

            <form v-if="nuovo" class="caricamento" @submit.prevent="salva">
                <div class="form-field">
                    <label>File * <span class="muted">({{ converteDwg ? 'DWG, DXF o PDF' : 'DXF o PDF' }}, fino a 50 MB)</span></label>
                    <input type="file" :accept="formati" required @change="scegliFile" />
                    <p v-if="!converteDwg" class="muted nota">
                        Questo server non converte i DWG. Dal tuo CAD: <em>Salva con nome</em> → DXF,
                        e carica quello — oppure stampa in PDF.
                    </p>
                    <!-- Detto qui e non nella documentazione: è il momento in
                         cui si sceglie che cosa esportare dal CAD, e da lì in
                         poi il file è quello che è. -->
                    <p class="muted nota">
                        Una planimetria <strong>PDF</strong> si guarda, si misura e ci si scrive
                        sopra come le altre. Porta i livelli solo se chi l'ha esportata li ha
                        inclusi, e si misura dopo averla calibrata su una distanza nota.
                    </p>
                </div>

                <div class="form-field">
                    <label>Nome</label>
                    <input v-model="nuovo.nome" placeholder="Es. Pianta piano terra" />
                </div>

                <div class="form-field">
                    <label>Descrizione</label>
                    <textarea v-model="nuovo.descrizione" rows="2" placeholder="Facoltativa"></textarea>
                </div>

                <!-- Prendersi il lavoro già fatto su un'altra tavola. Compare solo
                     se c'è qualcosa da prendere: un elenco vuoto sarebbe una
                     promessa non mantenuta. -->
                <div v-if="eredita && sorgenti.length" class="eredita">
                    <label>Eredita da un'altra tavola</label>

                    <select :value="eredita.da ?? ''" @change="scegliSorgente($event.target.value)">
                        <option value="">Niente, comincio da zero</option>
                        <option v-for="d in sorgenti" :key="d.id" :value="d.id">
                            {{ d.nome }} ({{ d.gruppi?.length ?? 0 }} gruppi, {{ d.inquadrature?.length ?? 0 }} inquadrature)
                        </option>
                    </select>

                    <div v-if="sorgente" class="scelte">
                        <div v-if="sorgente.gruppi?.length">
                            <span class="muted piccolo">Gruppi</span>
                            <label v-for="g in sorgente.gruppi" :key="g.id" class="scelta">
                                <input type="checkbox" :checked="eredita.gruppi.includes(g.id)"
                                       @change="commutaScelta('gruppi', g.id)" />
                                {{ g.nome }}
                            </label>
                        </div>

                        <div v-if="sorgente.inquadrature?.length">
                            <span class="muted piccolo">Inquadrature</span>
                            <label v-for="i in sorgente.inquadrature" :key="i.id" class="scelta">
                                <input type="checkbox" :checked="eredita.inquadrature.includes(i.id)"
                                       @change="commutaScelta('inquadrature', i.id)" />
                                {{ i.nome }}
                            </label>
                        </div>
                    </div>
                </div>

                <div style="display:flex; gap:8px;">
                    <button class="btn" :disabled="salvando || !nuovo.file">
                        {{ salvando ? (daConvertire ? 'Carico e converto…' : 'Carico…') : 'Carica' }}
                    </button>
                    <button type="button" class="btn btn-light" :disabled="salvando" @click="nuovo = null">Annulla</button>
                </div>

                <p v-if="salvando && daConvertire" class="muted nota">
                    Un DWG grande può metterci qualche decina di secondi: si converte adesso, una volta sola.
                </p>
            </form>

            <p v-if="caricando" class="muted">Carico…</p>

            <p v-else-if="!disegni.length" class="muted">
                Nessun disegno.
                <template v-if="auth.canWrite">Carica la prima tavola per guardarla senza aprire il CAD.</template>
            </p>

            <table v-else>
                <thead>
                    <tr>
                        <th>Disegno</th>
                        <th>Formato</th>
                        <th>Caricato da</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="d in disegni" :key="d.id" :data-disegno="d.id" :class="{ corrente: aperto?.id === d.id }">
                        <td>
                            <div class="tavola">
                                <!-- La miniatura apre la tavola come il nome:
                                     è la cosa che si guarda per prima, ed è lì
                                     che va il dito. -->
                                <a href="#" class="tavola-miniatura" :title="`Apri «${d.nome}»`" @click.prevent="apri(d)">
                                    <MiniaturaDisegno :disegno-id="d.id" :versione="d.miniatura_versione" :formato="d.formato" />
                                </a>
                                <div class="tavola-testo">
                                    <template v-if="inModifica?.id === d.id">
                                        <input v-model="inModifica.nome" @keyup.enter="salvaModifica" @keyup.esc="inModifica = null" />
                                        <a href="#" style="margin-left:6px; font-size:.82rem;" @click.prevent="salvaModifica">Salva</a>
                                    </template>
                                    <template v-else>
                                        <a href="#" @click.prevent="apri(d)"><strong>{{ d.nome }}</strong></a>
                                        <div v-if="d.descrizione" class="muted piccolo"><TestoConLink :testo="d.descrizione" /></div>
                                        <div class="muted piccolo">{{ d.nome_file }} · {{ formatDimensione(d.dimensione) }}</div>
                                    </template>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span v-if="d.sfondo" class="pill" title="Pagina per appunti">APPUNTI</span>
                            <span v-else class="pill">{{ d.formato.toUpperCase() }}</span>
                        </td>
                        <td class="muted">
                            <!-- Senza firma per due ragioni diverse — chi ha
                                 caricato è stato eliminato, oppure il disegno è
                                 di prima che il nome si registrasse — e non
                                 sapendo quale delle due è meglio non inventare. -->
                            <div>{{ d.caricato_da ?? 'non indicato' }}</div>
                            <div class="piccolo">
                                {{ formatDataOra(d.versione_del ?? d.created_at) }}<template v-if="d.versione > 1"> · v{{ d.versione }}</template>
                            </div>
                        </td>
                        <td class="azioni-riga">
                            <button class="btn btn-light btn-sm" @click="apri(d)">Apri</button>
                            <button class="btn btn-light btn-sm" @click="scaricaOriginale(d)">Scarica</button>
                            <template v-if="auth.canWrite">
                                <button class="btn btn-light btn-sm" @click="iniziaModifica(d)">Rinomina</button>
                                <button class="btn btn-light btn-sm" @click="elimina(d)">Elimina</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="inApertura" class="card muted">Apro il disegno…</div>

        <div v-if="aperto" class="card">
            <div class="toolbar" style="margin-bottom:8px;">
                <div>
                    <h3 style="margin:0;">{{ aperto.nome }}</h3>
                    <div v-if="aperto.descrizione" class="muted piccolo"><TestoConLink :testo="aperto.descrizione" /></div>
                    <div v-if="versioneVista" class="muted piccolo">
                        Versione {{ versioneVista.numero }}<template v-if="versioneVista.caricata_da">, caricata da {{ versioneVista.caricata_da }}</template>
                        il {{ formatDataOra(versioneVista.caricata_il) }}
                    </div>
                    <div v-else class="muted piccolo">
                        <template v-if="aperto.versione > 1">Versione {{ aperto.versione }} ·</template>
                        <template v-if="aperto.caricato_da">Caricato da {{ aperto.caricato_da }} il</template>
                        <template v-else>Caricato il</template>
                        {{ formatDataOra(aperto.versione_del ?? aperto.created_at) }}
                    </div>
                </div>
                <div class="azioni-tavola">
                    <!-- Le versioni si scelgono qui, sopra la tavola: è la
                         stessa tavola, e gli appunti le seguono. -->
                    <select v-if="aperto.versioni?.length" :value="versioneAperta ?? ''" class="scegli-versione"
                            aria-label="Versione da guardare" @change="sceltaVersione">
                        <option value="">v{{ aperto.versione }} (attuale)</option>
                        <option v-for="v in aperto.versioni" :key="v.id" :value="v.numero">v{{ v.numero }}</option>
                    </select>
                    <button v-if="aperto.versioni?.length" class="btn btn-light btn-sm"
                            title="Le versioni precedenti, da scaricare o eliminare"
                            @click="pannelloVersioni = true">Versioni…</button>
                    <button v-if="auth.canWrite && !aperto.temporaneo && !aperto.sfondo" class="btn btn-light btn-sm"
                            title="Carica la revisione di questa tavola: appunti, gruppi e link restano"
                            @click="nuovaVersione = { file: null, errore: '' }">⬆ Nuova versione</button>
                    <button v-if="auth.canWrite && !aperto.temporaneo && disegni.length > 1" class="btn btn-light btn-sm"
                            title="Prendi gruppi e inquadrature da un'altra tavola"
                            @click="apriEredita(aperto)">Eredita…</button>
                    <button class="btn btn-light btn-sm" title="Chiudi la tavola e torna all'elenco" @click="chiudi">← Tutti i disegni</button>
                </div>
            </div>

            <!-- Detto sopra la tavola e non in un avviso che sparisce: finché
                 il disegno è temporaneo, chi lo guarda deve sapere che
                 chiudendolo non lo ritrova. -->
            <div v-if="aperto.temporaneo" class="temporaneo">
                <template v-if="!daConservare">
                    <span>
                        <strong>Disegno temporaneo.</strong> Lo vedi solo tu e non è fra i disegni
                        del cantiere: quando lo chiudi sparisce.
                    </span>
                    <button class="btn btn-sm" @click="apriConserva">Salva fra i disegni</button>
                </template>

                <form v-else class="conserva" @submit.prevent="conserva">
                    <input v-model="daConservare.nome" required maxlength="255" placeholder="Nome, es. Pianta piano terra" />
                    <input v-model="daConservare.descrizione" placeholder="Descrizione (facoltativa)" />
                    <button class="btn btn-sm" :disabled="conservando || !daConservare.nome.trim()">
                        {{ conservando ? 'Salvo…' : 'Salva' }}
                    </button>
                    <button type="button" class="btn btn-light btn-sm" :disabled="conservando"
                            @click="daConservare = null">Annulla</button>
                </form>
            </div>

            <p v-if="versioneVista" class="vecchia">
                Stai guardando la versione {{ versioneVista.numero }}. Appunti, gruppi e inquadrature sono
                quelli della tavola: se la revisione ha spostato qualcosa, qui li vedi su un disegno che non è più quello.
                <a href="#" @click.prevent="guardaVersione(null)">Torna all'attuale</a>
            </p>

            <PuntiComuni
                v-if="puntiComuni && !versioneVista"
                :key="aperto.id"
                ref="pannelloComuni"
                :disegno="aperto"
                :punti-vecchi="puntiFoto.filter((p) => p.coordinate_locali)"
                :origine="() => visualizzatore?.origine?.() ?? null"
                @mostra="puntiComuni = $event"
                @cambiati="rileggiPunti"
                @chiudi="puntiComuni = null"
            />

            <!-- La chiave rimonta il visualizzatore quando si passa a un'altra
                 tavola, o a un'altra versione: una scena vecchia mezza
                 smontata è peggio di un'attesa. -->
            <VisualizzatoreDisegno
                ref="visualizzatore"
                :key="`${aperto.id}-${aperto.versione}-${versioneAperta ?? 'attuale'}`"
                :disegno="disegnoVisto"
                :sorgente="sorgenteVista"
                :versione="versioneAperta"
                @salva-gruppo="salvaGruppo"
                @aggiorna-gruppo="aggiornaGruppo"
                @elimina-gruppo="eliminaGruppo"
                @salva-inquadratura="salvaInquadratura"
                @aggiorna-inquadratura="aggiornaInquadratura"
                @elimina-inquadratura="eliminaInquadratura"
                @imposta-unita="impostaUnita"
                @imposta-calibrazione="impostaCalibrazione"
                @miniatura="miniaturaCambiata"
                @sfondo="sfondoCambiato"
                @salva-lucido="salvaLucido"
                @aggiorna-lucido="aggiornaLucido"
                @elimina-lucido="eliminaLucido"
                @unisci-lucidi="unisciLucidi"
                @lucido-fresco="lucidoFresco"
                :punti-foto="conFotografie && !aperto.temporaneo ? puntiFoto : null"
                :punto-evidenziato="puntoEvidenziato"
                @posa-punto-foto="pannelloPunto = { nuovo: $event }"
                @apri-punto-foto="(punto, soloFoto) => (pannelloPunto = { punto, soloFoto })"
                @punto-aggiornato="puntoAggiornato"
                :punti-comuni="versioneVista ? null : puntiComuni"
                @punti-comuni="commutaPuntiComuni"
                @segna-comune="pannelloComuni?.segna($event)"
                @riquadra-comune="pannelloComuni?.riquadra($event)"
                @smetti-comune="pannelloComuni?.smetti()"
            />

            <PuntoFoto
                v-if="pannelloPunto"
                :key="pannelloPunto.punto?.id ?? 'nuovo'"
                :disegno-id="aperto.id"
                :punto="pannelloPunto.punto ?? null"
                :nuovo="pannelloPunto.nuovo ?? null"
                :solo-foto="pannelloPunto.soloFoto ?? null"
                :puo-scrivere="auth.canWrite"
                :suggerimenti="etichetteUsate"
                @salvato="puntoSalvato"
                @eliminato="puntoEliminato"
                @chiudi="pannelloPunto = null"
            />
        </div>

        <!-- La versione nuova: si spiega prima cosa serve perché gli appunti
             restino al loro posto, perché dopo è tardi per accorgersene. -->
        <div v-if="nuovaVersione && aperto" class="modal-backdrop" @click.self="!caricandoVersione && (nuovaVersione = null)">
            <form class="modal" @submit.prevent="caricaVersione">
                <h3>Nuova versione di «{{ aperto.nome }}»</h3>
                <p class="muted nota">
                    La revisione prende il posto dell'attuale, che resta fra le versioni precedenti.
                    Appunti, gruppi, inquadrature e link passano alla nuova: perché gli appunti cadano
                    al loro posto, esportala con <strong>la stessa origine, scala e unità</strong> della
                    versione {{ aperto.versione }}<template v-if="aperto.formato === 'pdf'">, con lo stesso formato di pagina</template>.
                </p>
                <input type="file" :accept="formatiVersione" required
                       @change="nuovaVersione.file = $event.target.files[0] ?? null; nuovaVersione.errore = ''" />
                <p v-if="nuovaVersione.errore" class="error">{{ nuovaVersione.errore }}</p>
                <div style="display:flex; gap:8px; margin-top:10px;">
                    <button class="btn" :disabled="!nuovaVersione.file || caricandoVersione">
                        {{ caricandoVersione ? 'Carico…' : 'Carica la versione' }}
                    </button>
                    <button type="button" class="btn btn-light" :disabled="caricandoVersione" @click="nuovaVersione = null">Annulla</button>
                </div>
            </form>
        </div>

        <div v-if="pannelloVersioni && aperto" class="modal-backdrop" @click.self="pannelloVersioni = false">
            <div class="modal">
                <h3>Versioni di «{{ aperto.nome }}»</h3>
                <div class="versione-riga">
                    <span class="versione-chi">
                        <span><strong>v{{ aperto.versione }}</strong> · attuale</span>
                        <small class="muted">{{ aperto.caricato_da ?? 'non indicato' }} · {{ formatDataOra(aperto.versione_del ?? aperto.created_at) }}</small>
                    </span>
                    <button class="btn btn-light btn-sm" @click="scaricaOriginale(aperto)">Scarica</button>
                </div>
                <div v-for="v in aperto.versioni" :key="v.id" class="versione-riga">
                    <span class="versione-chi">
                        <span><strong>v{{ v.numero }}</strong> · {{ v.nome_file }}</span>
                        <small class="muted">{{ v.caricata_da ?? 'non indicato' }} · {{ formatDataOra(v.caricata_il) }}<template v-if="v.dimensione"> · {{ formatDimensione(v.dimensione) }}</template></small>
                    </span>
                    <button class="btn btn-light btn-sm" @click="pannelloVersioni = false; guardaVersione(v.numero)">Guarda</button>
                    <button class="btn btn-light btn-sm" @click="scaricaVersione(v)">Scarica</button>
                    <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="eliminaVersione(v)">Elimina</button>
                </div>
                <div style="display:flex; justify-content:flex-end; margin-top:10px;">
                    <button type="button" class="btn btn-light" @click="pannelloVersioni = false">Chiudi</button>
                </div>
            </div>
        </div>

        <!-- L'eredità su una tavola già caricata: stessa scelta, altra strada.
             Capita di accorgersi dopo che il lavoro era già fatto altrove. -->
        <div v-if="eredita && eredita.destinazione" class="modal-backdrop" @click.self="eredita = null">
            <form class="modal" @submit.prevent="confermaEredita">
                <h3>Eredita da un'altra tavola</h3>

                <p v-if="!sorgenti.length" class="muted">
                    Nessun'altra tavola di questo cantiere ha gruppi o inquadrature da passare.
                </p>

                <div v-else class="eredita">
                    <select :value="eredita.da ?? ''" @change="scegliSorgente($event.target.value)">
                        <option value="">Scegli la tavola</option>
                        <option v-for="d in sorgenti" :key="d.id" :value="d.id">
                            {{ d.nome }} ({{ d.gruppi?.length ?? 0 }} gruppi, {{ d.inquadrature?.length ?? 0 }} inquadrature)
                        </option>
                    </select>

                    <div v-if="sorgente" class="scelte">
                        <div v-if="sorgente.gruppi?.length">
                            <span class="muted piccolo">Gruppi</span>
                            <label v-for="g in sorgente.gruppi" :key="g.id" class="scelta">
                                <input type="checkbox" :checked="eredita.gruppi.includes(g.id)"
                                       @change="commutaScelta('gruppi', g.id)" />
                                {{ g.nome }}
                            </label>
                        </div>

                        <div v-if="sorgente.inquadrature?.length">
                            <span class="muted piccolo">Inquadrature</span>
                            <label v-for="i in sorgente.inquadrature" :key="i.id" class="scelta">
                                <input type="checkbox" :checked="eredita.inquadrature.includes(i.id)"
                                       @change="commutaScelta('inquadrature', i.id)" />
                                {{ i.nome }}
                            </label>
                        </div>
                    </div>

                    <p class="muted nota">
                        I nomi che questa tavola ha già restano com'erano: ereditare aggiunge, non sovrascrive.
                    </p>
                </div>

                <div style="display:flex; gap:8px;">
                    <button class="btn" :disabled="!eredita.da">Eredita</button>
                    <button type="button" class="btn btn-light" @click="eredita = null">Annulla</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
/* L'avviso del disegno temporaneo: giallo tenue, lo stesso tono degli altri
   «attenzione» dell'applicazione, e sempre lì finché il disegno non è salvato. */
.temporaneo {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 12px;
    margin-bottom: 10px;
    padding: 8px 12px;
    border-radius: 6px;
    background: #fcefd9;
    font-size: .9rem;
}

.conserva { display: flex; flex-wrap: wrap; gap: 6px; flex: 1; }
.conserva input { flex: 1 1 180px; min-width: 0; }

.caricamento { border-bottom: 1px dashed var(--border); padding-bottom: 12px; margin-bottom: 12px; }

.eredita { margin: 10px 0; }
.eredita > label { display: block; font-size: .85rem; margin-bottom: 4px; }
.eredita select { width: 100%; }

.scelte { display: flex; flex-wrap: wrap; gap: 16px; margin-top: 8px; }
.scelta { display: flex; align-items: center; gap: 5px; font-size: .85rem; }
.scelta input { width: auto; }
.nota { font-size: .85rem; margin: 6px 0 0; }

/* Le carte fra cui scegliere, disegnate in piccolo: si sceglie guardando. */
.sfondi { display: flex; flex-wrap: wrap; gap: 10px; }
.sfondo {
    position: relative; display: flex; flex-direction: column; align-items: center; gap: 4px;
    padding: 6px 8px; border: 2px solid transparent; border-radius: 8px;
    font-size: .82rem; cursor: pointer;
}
.sfondo.scelto { border-color: var(--primary, #2563eb); }
.sfondo input { position: absolute; opacity: 0; pointer-events: none; }
.carta {
    display: block; width: 42px; height: 58px;
    background-color: #fff; border: 1px solid #c9d1da; border-radius: 2px;
    box-shadow: 0 1px 2px rgba(0, 0, 0, .08);
}
.carta.coricata { width: 58px; height: 42px; }
.carta-righe { background-image: repeating-linear-gradient(to bottom, transparent 0 6px, #b5c9df 6px 7px); }
.carta-quadretti {
    background-image:
        linear-gradient(to right, #c4d3e3 1px, transparent 1px),
        linear-gradient(to bottom, #c4d3e3 1px, transparent 1px);
    background-size: 5px 5px;
}
.carta-puntini {
    background-image: radial-gradient(circle, #8c99a8 0.8px, transparent 1.2px);
    background-size: 5px 5px;
}
.verso { display: flex; gap: 16px; font-size: .9rem; }
.verso label { display: flex; align-items: center; gap: 4px; white-space: nowrap; font-weight: normal; margin: 0; }
.verso input { width: auto; margin: 0; }
.piccolo { font-size: .82rem; }
.tavola { display: flex; align-items: center; gap: 12px; }
.tavola-miniatura { flex: none; line-height: 0; }
.tavola-testo { min-width: 0; }
.azioni-riga { white-space: nowrap; }
.azioni-riga .btn { margin-left: 4px; }
tr.corrente { background: #eef3fa; }

.azioni-tavola { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; }
.scegli-versione { width: auto; font-size: .85rem; padding: 3px 6px; }
.vecchia { margin: 0 0 8px; padding: 6px 10px; border-radius: 6px; background: #fcefd9; font-size: .85rem; }
.versione-riga { display: flex; align-items: center; gap: 6px; padding: 6px 0; border-top: 1px solid var(--border); }
.versione-chi { flex: 1; min-width: 0; display: flex; flex-direction: column; font-size: .9rem; }
.versione-chi small { font-size: .78rem; }
</style>

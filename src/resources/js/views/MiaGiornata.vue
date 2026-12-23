<script setup>
/**
 * La mia giornata: il foglio dell'agenda di un giorno, ora per ora.
 *
 * Il foglio sta tutto nello schermo, senza scorrere: è un foglio da guardare
 * intero, come quello di un'agenda di carta, e un'ora che finisce sotto il
 * bordo è un'ora che non si vede. Le posizioni sono in percentuale della
 * giornata, così l'altezza la decide la finestra.
 *
 * Tre strati, dal basso (vedi GiornataController):
 *
 * - **le lavorazioni di oggi** nei cantieri, a tutta altezza e in trasparenza:
 *   non hanno ore, occupano la giornata, e ognuna ha una colonna sua;
 * - **gli eventi dei calendari personali**, tratteggiati alle loro ore;
 * - **gli impegni**, i soli che si toccano: si trascinano, si allungano dal
 *   bordo basso, si aprono con un clic. Stanno sulla parte sinistra del foglio
 *   e lasciano scoperta la destra, dove si leggono gli eventi che c'erano già.
 *
 * Le proposte di lato vengono dalla dashboard, che sa già cosa tocca a chi
 * guarda: si trascinano sul foglio all'ora voluta, o si mettono con il «+» nel
 * primo posto libero.
 *
 * **Le telefonate** non stanno fra gli impegni: hanno un riquadro loro, di
 * lato sopra le proposte, perché sono un elenco da spuntare più che un tratto
 * di giornata, e spesso un'ora non ce l'hanno. Quelle con l'ora lasciano sul
 * foglio solo un segno ☎ al bordo destro, che non occupa posto: si vede
 * quando cadono senza che rubino spazio agli impegni.
 *
 * **Gli impegni rimasti indietro** — dei giorni prima, non spuntati — stanno
 * in cima al lato, sopra le telefonate, finché non li si spunta o li si porta
 * sul foglio che si guarda: un impegno saltato non deve sparire con il suo
 * giorno.
 *
 * **Le mie cose da fare personali** — le personali e le attività di Nextcloud
 * — hanno una scheda loro fra le proposte, se si ha quel modulo: le aperte,
 * prima quelle che scadono prima. Un'attività che scade a un'ora di questo
 * giorno si propone a quell'ora.
 */
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../lib/api';
import Avviso from '../components/Avviso.vue';
import { useAuthStore } from '../stores/auth';
import { useCosePersonali, confrontaPersonali } from '../lib/cosePersonali';
import InterruttoreCaldav from '../components/InterruttoreCaldav.vue';
import TestoConLink from '../components/TestoConLink.vue';

const route = useRoute();
const router = useRouter();

const PASSO = 15;            // minuti: la griglia su cui cadono gli impegni
const DURATA_NUOVO = 60;     // un impegno nuovo dura un'ora
const LARGHEZZA_IMPEGNI = 72; // % del foglio occupata dagli impegni

// ---------------------------------------------------------------------
// Date e ore
// ---------------------------------------------------------------------

function oggiLocale() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function spostaGiorno(data, quanti) {
    const [a, m, g] = data.split('-').map(Number);
    const d = new Date(a, m - 1, g + quanti);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function minuti(ora) {
    const [h, m] = String(ora).split(':').map(Number);
    return h * 60 + (m || 0);
}

function aOra(min) {
    const m = Math.max(0, Math.min(1439, Math.round(min)));
    return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

/**
 * I minuti di un istante «YYYY-MM-DDTHH:MM» dentro un giorno: un evento
 * cominciato ieri parte da mezzanotte, uno che finisce domani arriva a
 * mezzanotte.
 */
function minutiNelGiorno(istante, giorno) {
    const [d, t] = istante.split('T');
    if (d < giorno) return 0;
    if (d > giorno) return 1440;
    return minuti(t);
}

const giorno = ref(typeof route.query.data === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.data)
    ? route.query.data
    : oggiLocale());

const etichettaGiorno = computed(() => {
    const [a, m, g] = giorno.value.split('-').map(Number);
    const testo = new Date(a, m - 1, g).toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    return testo.charAt(0).toUpperCase() + testo.slice(1);
});

const eOggi = computed(() => giorno.value === oggiLocale());
/** Un giorno già passato: le date ISO si confrontano come stringhe. */
const ePassato = computed(() => giorno.value < oggiLocale());

// ---------------------------------------------------------------------
// Dati
// ---------------------------------------------------------------------

const caricamento = ref(true);
const avviso = ref(null);
const foglio = ref({ ore: { inizio: 8, fine: 19 }, impegni: [], rimasti: { voci: [], totale: 0 }, telefonate: [], lavorazioni: null, calendari: [] });
const dashboard = ref(null);

/**
 * Gli eventi dei calendari personali arrivano a parte e dopo: a cache scaduta
 * il server li scarica da fuori, e il foglio non deve aspettarli. Restano
 * quelli del giorno finché arrivano quelli nuovi, e una risposta di un giorno
 * che non si guarda più si butta.
 */
const esterni = ref({ eventi: [], errori_calendari: [] });

async function caricaFoglio() {
    const chiesto = giorno.value;
    try {
        const { data } = await api.get('/profilo/giornata', { params: { data: chiesto } });
        if (chiesto === giorno.value) foglio.value = data;
    } catch (e) {
        avviso.value = { testo: e.response?.data?.message || 'Non riesco a leggere il foglio della giornata.', tipo: 'errore' };
    }
}

async function caricaEventi() {
    const chiesto = giorno.value;
    try {
        const { data } = await api.get('/profilo/giornata/eventi', { params: { data: chiesto } });
        if (chiesto === giorno.value) esterni.value = data;
    } catch (e) {
        // Senza eventi il foglio si usa lo stesso: è uno strato da guardare.
        if (chiesto === giorno.value) esterni.value = { eventi: [], errori_calendari: [] };
    }
}

async function caricaProposte() {
    try {
        // Solo i riquadri che diventano proposte: il calendario della
        // settimana costa e qui non si guarda.
        dashboard.value = (await api.get('/mia-dashboard', { params: { riquadri: 'da_fare,documenti,promemoria,lavorazioni,da_programmare,aggiornamento' } })).data;
    } catch (e) {
        // Il foglio si usa anche senza proposte: si scrivono a mano.
        dashboard.value = null;
    }
}

/** Si aspetta solo il foglio: proposte ed eventi lo raggiungono quando arrivano. */
async function carica() {
    caricamento.value = true;
    caricaEventi();
    if (!dashboard.value) caricaProposte();
    await caricaFoglio();
    caricamento.value = false;
}

function ricaricaGiorno() {
    caricaFoglio();
    caricaEventi();
}

function vaiA(data) {
    giorno.value = data;
    router.replace({ query: data === oggiLocale() ? {} : { data } });
}

watch(giorno, ricaricaGiorno);

// ---------------------------------------------------------------------
// La finestra delle ore
// ---------------------------------------------------------------------

/**
 * Le ore che il foglio mostra: quelle scelte nelle impostazioni, allargate
 * quanto basta a far vedere un impegno messo prima o dopo. Gli eventi dei
 * calendari invece non allargano niente — la cena delle nove non deve
 * stirare il foglio di lavoro: stanno nell'elenco «fuori orario».
 */
const finestra = computed(() => {
    let dal = foglio.value.ore.inizio * 60;
    let al = foglio.value.ore.fine * 60;

    for (const i of foglio.value.impegni) {
        dal = Math.min(dal, Math.floor(minuti(i.ora_inizio) / 60) * 60);
        al = Math.max(al, Math.ceil(minuti(i.ora_fine) / 60) * 60);
    }

    // Una telefonata con l'ora allarga il foglio come un impegno: un segno
    // che cade fuori non si vedrebbe.
    for (const t of foglio.value.telefonate) {
        if (!t.ora) continue;
        dal = Math.min(dal, Math.floor(minuti(t.ora) / 60) * 60);
        al = Math.max(al, Math.min(Math.floor(minuti(t.ora) / 60) * 60 + 60, 1440));
    }

    return { dal, al, durata: al - dal };
});

const righeOre = computed(() => {
    const ore = [];
    for (let m = finestra.value.dal; m <= finestra.value.al; m += 60) ore.push(m);
    return ore;
});

function percentuale(min) {
    return ((min - finestra.value.dal) / finestra.value.durata) * 100;
}

function stilePeriodo(dal, al) {
    const inizio = Math.max(dal, finestra.value.dal);
    const fine = Math.min(al, finestra.value.al);
    return { top: `${percentuale(inizio)}%`, height: `${Math.max(percentuale(fine) - percentuale(inizio), 1.2)}%` };
}

// L'ora di adesso, che scorre: una linea sola, rossa, come in ogni agenda.
const adesso = ref(Date.now());
let orologio = null;
const minutoAdesso = computed(() => {
    const d = new Date(adesso.value);
    return d.getHours() * 60 + d.getMinutes();
});

// ---------------------------------------------------------------------
// Gli strati di sotto: lavorazioni ed eventi
// ---------------------------------------------------------------------

const lavorazioni = computed(() => foglio.value.lavorazioni ?? []);

/** Oltre otto colonne le bande non si leggono più: le altre vanno in una. */
const bande = computed(() => {
    const tutte = lavorazioni.value;
    if (tutte.length <= 8) return tutte.map((l) => ({ ...l, altre: null }));
    return [...tutte.slice(0, 7).map((l) => ({ ...l, altre: null })), { id: 'altre', nome: `altre ${tutte.length - 7}`, altre: tutte.slice(7) }];
});

function trasparente(colore, alfa) {
    const c = /^#[0-9a-f]{6}$/i.test(colore ?? '') ? colore : '#7a8794';
    const n = parseInt(c.slice(1), 16);
    return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alfa})`;
}

const eventiTuttoIlGiorno = computed(() => esterni.value.eventi.filter((e) => e.tutto_il_giorno));

const eventiOrari = computed(() => esterni.value.eventi
    .filter((e) => !e.tutto_il_giorno)
    .map((e) => ({ ...e, dal: minutiNelGiorno(e.inizio, giorno.value), al: minutiNelGiorno(e.fine, giorno.value) })));

const eventiNelFoglio = computed(() => eventiOrari.value.filter((e) => e.al > finestra.value.dal && e.dal < finestra.value.al));
const eventiFuori = computed(() => eventiOrari.value.filter((e) => e.al <= finestra.value.dal || e.dal >= finestra.value.al));

// ---------------------------------------------------------------------
// Gli impegni, in colonne quando si sovrappongono
// ---------------------------------------------------------------------

/** Lo spostamento in corso, disegnato prima di essere salvato. */
const trascinamento = ref(null);

function periodoDi(i) {
    if (trascinamento.value?.id === i.id) return { dal: trascinamento.value.dal, al: trascinamento.value.al };
    return { dal: minuti(i.ora_inizio), al: minuti(i.ora_fine) };
}

/**
 * La disposizione classica delle agende: gli impegni che si accavallano si
 * dividono la larghezza, ognuno nella prima colonna libera del suo gruppo.
 */
const disposizione = computed(() => {
    const voci = foglio.value.impegni
        .map((i) => ({ impegno: i, ...periodoDi(i) }))
        .sort((a, b) => a.dal - b.dal || b.al - a.al);

    const risultato = [];
    let gruppo = [];
    let fineGruppo = -1;

    const chiudi = () => {
        const colonne = [];
        for (const v of gruppo) {
            let c = colonne.findIndex((fine) => fine <= v.dal);
            if (c === -1) { c = colonne.length; colonne.push(0); }
            colonne[c] = v.al;
            v.colonna = c;
        }
        gruppo.forEach((v) => { v.colonne = colonne.length; risultato.push(v); });
        gruppo = [];
    };

    for (const v of voci) {
        if (v.dal >= fineGruppo && gruppo.length) chiudi();
        gruppo.push(v);
        fineGruppo = Math.max(fineGruppo, v.al);
    }
    if (gruppo.length) chiudi();

    return risultato;
});

function stileImpegno(v) {
    const larghezza = LARGHEZZA_IMPEGNI / v.colonne;
    return {
        ...stilePeriodo(v.dal, v.al),
        left: `${v.colonna * larghezza}%`,
        width: `calc(${larghezza}% - 4px)`,
    };
}

// ---------------------------------------------------------------------
// Scrivere
// ---------------------------------------------------------------------

function errore(e, ripiego) {
    const errs = e.response?.data?.errors;
    return errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || ripiego);
}

async function crea(dati) {
    try {
        const { data } = await api.post('/profilo/giornata/impegni', { data: giorno.value, origine: 'manuale', ...dati });
        foglio.value.impegni = [...foglio.value.impegni, data];
        return data;
    } catch (e) {
        avviso.value = { testo: errore(e, 'Impegno non salvato.'), tipo: 'errore' };
        return null;
    }
}

async function salva(impegno, campi) {
    try {
        const { data } = await api.put(`/profilo/giornata/impegni/${impegno.id}`, campi);
        Object.assign(impegno, data);
        return true;
    } catch (e) {
        avviso.value = { testo: errore(e, 'Modifica non salvata.'), tipo: 'errore' };
        return false;
    }
}

async function elimina(impegno) {
    if (!confirm(`Eliminare l'impegno «${impegno.titolo || 'senza titolo'}»?`)) return;

    try {
        await api.delete(`/profilo/giornata/impegni/${impegno.id}`);
        foglio.value.impegni = foglio.value.impegni.filter((i) => i.id !== impegno.id);
        editor.value = null;
    } catch (e) {
        avviso.value = { testo: errore(e, 'Impegno non eliminato.'), tipo: 'errore' };
    }
}

async function svuota() {
    const quanti = foglio.value.impegni.length;
    if (!quanti) return;
    if (!confirm(`Cancellare tutto il foglio di ${etichettaGiorno.value.toLowerCase()}? ${quanti === 1 ? 'Se ne va 1 impegno' : `Se ne vanno ${quanti} impegni`}. Telefonate, cose da fare, scadenze e calendari non cambiano.`)) return;

    try {
        await api.delete('/profilo/giornata', { params: { data: giorno.value } });
        foglio.value.impegni = [];
        avviso.value = { testo: 'Foglio svuotato.', tipo: 'ok' };
    } catch (e) {
        avviso.value = { testo: errore(e, 'Non riesco a svuotare il foglio.'), tipo: 'errore' };
    }
}

/**
 * Il primo posto libero lungo `durata`: da adesso se il foglio è quello di
 * oggi, dall'inizio della giornata altrimenti. Se non c'è, l'impegno va in
 * fondo e si sovrappone: meglio un impegno da spostare che uno perso.
 */
function primoPostoLibero(durata = DURATA_NUOVO) {
    const { dal, al } = finestra.value;
    let da = dal;
    if (eOggi.value) da = Math.max(dal, Math.ceil(minutoAdesso.value / PASSO) * PASSO);

    const occupati = foglio.value.impegni.map((i) => [minuti(i.ora_inizio), minuti(i.ora_fine)]);

    for (let t = da; t + durata <= al; t += PASSO) {
        if (!occupati.some(([a, b]) => t < b && t + durata > a)) return t;
    }

    return Math.max(dal, al - durata);
}

async function aggiungi(proposta, inizio = null) {
    const durata = proposta.durata ?? DURATA_NUOVO;
    const dal = inizio ?? proposta.dal ?? primoPostoLibero(durata);
    const al = Math.min(dal + durata, Math.max(finestra.value.al, dal + PASSO), 1439);

    await crea({
        titolo: proposta.titolo,
        ora_inizio: aOra(dal),
        ora_fine: aOra(al),
        origine: proposta.origine,
        origine_id: proposta.origine_id ?? null,
        cantiere_id: proposta.cantiere_id ?? null,
        note: proposta.note ?? null,
    });
}

// Scrittura veloce in cima alle proposte: un titolo e, se si vuole, l'ora.
const veloce = ref({ titolo: '', ora: '' });

async function aggiungiVeloce() {
    const titolo = veloce.value.titolo.trim();
    if (!titolo) return;

    await aggiungi({ titolo, origine: 'manuale' }, veloce.value.ora ? minuti(veloce.value.ora) : null);
    veloce.value = { titolo: '', ora: '' };
}

// ---------------------------------------------------------------------
// Il pannello dell'impegno
// ---------------------------------------------------------------------

const editor = ref(null);   // { impegno | null, titolo, ora_inizio, ora_fine, note, fatto, origine }

function apriNuovo(dal, al = null, titolo = '', origine = 'manuale') {
    editor.value = {
        impegno: null,
        titolo,
        ora_inizio: aOra(dal),
        ora_fine: aOra(Math.min(al ?? dal + DURATA_NUOVO, 1439)),
        note: '',
        fatto: false,
        origine,
    };
}

/**
 * Un evento del calendario si mette in agenda con un clic: si apre il
 * pannello già compilato con le sue ore, e si conferma. Senza conferma un
 * clic distratto sul tratteggio riempirebbe il foglio di doppioni.
 */
function apriDaEvento(e) {
    apriNuovo(Math.max(e.dal, finestra.value.dal), Math.min(e.al, finestra.value.al), e.titolo, 'evento');
}

function apri(impegno) {
    editor.value = { impegno, titolo: impegno.titolo, ora_inizio: impegno.ora_inizio, ora_fine: impegno.ora_fine, note: impegno.note ?? '', fatto: impegno.fatto };
}

async function salvaEditor() {
    const e = editor.value;
    const campi = { titolo: e.titolo, ora_inizio: e.ora_inizio, ora_fine: e.ora_fine, note: e.note || null, fatto: e.fatto };

    if (e.ora_fine <= e.ora_inizio) {
        avviso.value = { testo: "L'impegno deve finire dopo l'inizio.", tipo: 'errore' };
        return;
    }

    const fatto = e.impegno ? await salva(e.impegno, campi) : !!(await crea({ ...campi, origine: e.origine }));
    if (fatto) editor.value = null;
}

/**
 * Rimanda l'impegno al giorno dopo, alle stesse ore: quello che non si è
 * fatto oggi si ritrova domattina sul foglio, senza riscriverlo.
 *
 * Da un giorno passato invece lo porta a oggi: un impegno rimasto indietro
 * di una settimana, spostato al giorno dopo, finirebbe ancora nel passato —
 * e andrebbe rimandato sette volte per ritrovarlo. Porta con sé
 * anche quello che si è appena cambiato nel pannello — rimandare non deve
 * voler dire perdere una correzione.
 */
async function posticipa() {
    const e = editor.value;
    if (!e?.impegno) return;

    if (e.ora_fine <= e.ora_inizio) {
        avviso.value = { testo: "L'impegno deve finire dopo l'inizio.", tipo: 'errore' };
        return;
    }

    const oggi = oggiLocale();
    const verso = ePassato.value ? oggi : spostaGiorno(giorno.value, 1);
    const campi = { data: verso, titolo: e.titolo, ora_inizio: e.ora_inizio, ora_fine: e.ora_fine, note: e.note || null, fatto: e.fatto };

    if (!(await salva(e.impegno, campi))) return;

    foglio.value.impegni = foglio.value.impegni.filter((i) => i.id !== e.impegno.id);
    editor.value = null;
    const quando = verso === oggi ? 'oggi' : (eOggi.value ? 'domani' : formatGiorno(verso));
    avviso.value = { testo: `«${e.titolo}» ${verso === oggi ? 'riportato' : 'rimandato'} a ${quando}.`, tipo: 'ok' };
}

// ---------------------------------------------------------------------
// Gli impegni rimasti indietro
// ---------------------------------------------------------------------

function togliDaiRimasti(impegno) {
    const r = foglio.value.rimasti;
    r.voci = r.voci.filter((i) => i.id !== impegno.id);
    r.totale = Math.max(0, r.totale - 1);
}

/** Spuntato dall'elenco: era fatto, solo non segnato. Resta nel suo giorno. */
async function rimastoFatto(impegno) {
    try {
        await api.put(`/profilo/giornata/impegni/${impegno.id}`, { fatto: true });
        togliDaiRimasti(impegno);
    } catch (e) {
        avviso.value = { testo: errore(e, 'Modifica non salvata.'), tipo: 'errore' };
    }
}

/**
 * Portato sul foglio che si guarda, alle stesse ore: se lì c'è già qualcosa
 * si sovrappone, e lo si sposta trascinandolo — meglio che sceglierne un'ora
 * a caso.
 */
async function portaQui(impegno) {
    try {
        const { data } = await api.put(`/profilo/giornata/impegni/${impegno.id}`, { data: giorno.value });
        togliDaiRimasti(impegno);
        foglio.value.impegni = [...foglio.value.impegni, data];
    } catch (e) {
        avviso.value = { testo: errore(e, 'Impegno non spostato.'), tipo: 'errore' };
    }
}

// ---------------------------------------------------------------------
// Le telefonate
// ---------------------------------------------------------------------

/**
 * Da fare prima delle fatte; fra quelle da fare, prima quelle con l'ora in
 * ordine di ora, poi quelle «quando capita» come sono state scritte.
 */
const telefonate = computed(() => [...foglio.value.telefonate].sort((a, b) =>
    (a.fatto - b.fatto)
    || ((a.ora === null) - (b.ora === null))
    || String(a.ora ?? '').localeCompare(String(b.ora ?? ''))
    || a.id - b.id));

const telefonateDaFare = computed(() => foglio.value.telefonate.filter((t) => !t.fatto).length);

const telefonateNelFoglio = computed(() => foglio.value.telefonate.filter((t) => t.ora));

/** Rimasta indietro: l'ora è passata, o il giorno, e non è stata fatta. */
function inRitardo(t) {
    if (t.fatto) return false;
    if (ePassato.value) return true;
    return eOggi.value && t.ora !== null && minuti(t.ora) < minutoAdesso.value;
}

/** Il numero come lo vuole un link `tel:`: cifre e il «+» davanti. */
function hrefTelefono(numero) {
    return `tel:${String(numero).replace(/[^\d+]/g, '')}`;
}

async function creaTelefonata(dati) {
    try {
        const { data } = await api.post('/profilo/giornata/telefonate', { data: giorno.value, ...dati });
        foglio.value.telefonate = [...foglio.value.telefonate, data];
        return data;
    } catch (e) {
        avviso.value = { testo: errore(e, 'Telefonata non salvata.'), tipo: 'errore' };
        return null;
    }
}

async function salvaTelefonata(telefonata, campi) {
    try {
        const { data } = await api.put(`/profilo/giornata/telefonate/${telefonata.id}`, campi);
        Object.assign(telefonata, data);
        return true;
    } catch (e) {
        avviso.value = { testo: errore(e, 'Modifica non salvata.'), tipo: 'errore' };
        return false;
    }
}

async function eliminaTelefonata(telefonata) {
    if (!confirm(`Eliminare la telefonata a «${telefonata.chi}»?`)) return;

    try {
        await api.delete(`/profilo/giornata/telefonate/${telefonata.id}`);
        foglio.value.telefonate = foglio.value.telefonate.filter((t) => t.id !== telefonata.id);
        editorTel.value = null;
    } catch (e) {
        avviso.value = { testo: errore(e, 'Telefonata non eliminata.'), tipo: 'errore' };
    }
}

// Scrittura veloce in cima al riquadro: chi chiamare e, se si vuole, l'ora.
const telVeloce = ref({ chi: '', ora: '' });

async function aggiungiTelVeloce() {
    const chi = telVeloce.value.chi.trim();
    if (!chi) return;

    if (await creaTelefonata({ chi, ora: telVeloce.value.ora || null })) telVeloce.value = { chi: '', ora: '' };
}

const editorTel = ref(null);   // { telefonata | null, chi, numero, ora, note, fatto, cantiere_id }

function apriNuovaTelefonata(dati = {}) {
    editorTel.value = { telefonata: null, chi: '', numero: '', ora: '', note: '', fatto: false, cantiere_id: null, ...dati };
}

function apriTelefonata(t) {
    editorTel.value = { telefonata: t, chi: t.chi, numero: t.numero ?? '', ora: t.ora ?? '', note: t.note ?? '', fatto: t.fatto, cantiere_id: t.cantiere_id };
}

function campiTelefonata(e) {
    return { chi: e.chi, numero: e.numero || null, ora: e.ora || null, note: e.note || null, fatto: e.fatto };
}

async function salvaEditorTel() {
    const e = editorTel.value;
    const fatto = e.telefonata
        ? await salvaTelefonata(e.telefonata, campiTelefonata(e))
        : !!(await creaTelefonata({ ...campiTelefonata(e), cantiere_id: e.cantiere_id }));
    if (fatto) editorTel.value = null;
}

/** Come per gli impegni: al giorno dopo, o a oggi da un giorno passato. */
async function posticipaTelefonata() {
    const e = editorTel.value;
    if (!e?.telefonata) return;

    const oggi = oggiLocale();
    const verso = ePassato.value ? oggi : spostaGiorno(giorno.value, 1);

    if (!(await salvaTelefonata(e.telefonata, { ...campiTelefonata(e), data: verso }))) return;

    foglio.value.telefonate = foglio.value.telefonate.filter((t) => t.id !== e.telefonata.id);
    editorTel.value = null;
    const quando = verso === oggi ? 'oggi' : (eOggi.value ? 'domani' : formatGiorno(verso));
    avviso.value = { testo: `Telefonata a «${e.chi}» ${verso === oggi ? 'riportata' : 'rimandata'} a ${quando}.`, tipo: 'ok' };
}

/**
 * Una proposta lasciata sul riquadro diventa una telefonata: la cosa da fare
 * «sentire l'impresa per il ponteggio» è quasi sempre questo. Si apre il
 * pannello, perché il numero e l'ora li sa solo chi chiama.
 */
const sopraTel = ref(false);

function passaSopraTel(ev) {
    if (!ev.dataTransfer.types.includes('application/x-giornata')) return;
    ev.preventDefault();
    ev.dataTransfer.dropEffect = 'copy';
    sopraTel.value = true;
}

function lasciaSuTel(ev) {
    sopraTel.value = false;
    const dati = ev.dataTransfer.getData('application/x-giornata');
    if (!dati) return;
    ev.preventDefault();

    const p = JSON.parse(dati);
    apriNuovaTelefonata({ chi: p.titolo, cantiere_id: p.cantiere_id ?? null, note: p.dettaglio ?? '' });
}

// ---------------------------------------------------------------------
// Trascinare: impegni sul foglio, proposte dal lato
// ---------------------------------------------------------------------

const grigliaEl = ref(null);

/** Il minuto della giornata sotto il puntatore, sulla griglia dei quarti d'ora. */
function minutoSotto(clientY) {
    const r = grigliaEl.value.getBoundingClientRect();
    const quota = Math.min(Math.max((clientY - r.top) / r.height, 0), 1);
    return finestra.value.dal + Math.round((quota * finestra.value.durata) / PASSO) * PASSO;
}

function iniziaTrascina(ev, impegno, modo) {
    if (ev.button !== 0) return;
    ev.preventDefault();
    ev.stopPropagation();

    const r = grigliaEl.value.getBoundingClientRect();
    const dal = minuti(impegno.ora_inizio);
    const al = minuti(impegno.ora_fine);

    trascinamento.value = { id: impegno.id, impegno, modo, y0: ev.clientY, altezza: r.height, dal0: dal, al0: al, dal, al, mosso: false };

    window.addEventListener('pointermove', muovi);
    window.addEventListener('pointerup', lascia, { once: true });
}

function muovi(ev) {
    const t = trascinamento.value;
    if (!t) return;

    if (Math.abs(ev.clientY - t.y0) > 4) t.mosso = true;

    const delta = Math.round((((ev.clientY - t.y0) / t.altezza) * finestra.value.durata) / PASSO) * PASSO;
    const { dal: min, al: max } = finestra.value;

    if (t.modo === 'sposta') {
        const durata = t.al0 - t.dal0;
        t.dal = Math.min(Math.max(t.dal0 + delta, min), max - durata);
        t.al = t.dal + durata;
    } else {
        t.al = Math.min(Math.max(t.al0 + delta, t.dal0 + PASSO), max);
    }
}

/**
 * Un gesto appena finito. Il browser, dopo il rilascio, manda un clic
 * all'antenato comune di dove il gesto è cominciato e dove è finito: se nel
 * frattempo l'impegno ha cambiato colonna, quell'antenato è il foglio, e il
 * clic aprirebbe un impegno nuovo che nessuno ha chiesto.
 */
let appenaTrascinato = false;

async function lascia() {
    window.removeEventListener('pointermove', muovi);
    const t = trascinamento.value;
    if (!t) return;

    if (t.mosso) {
        appenaTrascinato = true;
        setTimeout(() => { appenaTrascinato = false; }, 0);
    }

    if (!t.mosso) {
        trascinamento.value = null;
        if (t.modo === 'sposta') apri(t.impegno);
        return;
    }

    if (t.dal !== t.dal0 || t.al !== t.al0) {
        // Si disegna già nella posizione nuova; se il server dice no torna
        // dov'era.
        const prima = { ora_inizio: t.impegno.ora_inizio, ora_fine: t.impegno.ora_fine };
        Object.assign(t.impegno, { ora_inizio: aOra(t.dal), ora_fine: aOra(t.al) });
        trascinamento.value = null;
        if (!(await salva(t.impegno, { ora_inizio: aOra(t.dal), ora_fine: aOra(t.al) }))) Object.assign(t.impegno, prima);
    } else {
        trascinamento.value = null;
    }
}

function clicSulFoglio(ev) {
    if (trascinamento.value || appenaTrascinato) return;
    apriNuovo(Math.min(minutoSotto(ev.clientY), finestra.value.al - PASSO));
}

// Dal lato al foglio: la proposta viaggia nel dataTransfer come JSON.
const sopra = ref(null);   // il minuto su cui cadrebbe, per disegnare la guida

function prendi(ev, proposta) {
    ev.dataTransfer.effectAllowed = 'copy';
    ev.dataTransfer.setData('application/x-giornata', JSON.stringify(proposta));
    ev.dataTransfer.setData('text/plain', proposta.titolo);
}

function passaSopra(ev) {
    if (!ev.dataTransfer.types.includes('application/x-giornata')) return;
    ev.preventDefault();
    ev.dataTransfer.dropEffect = 'copy';
    sopra.value = Math.min(minutoSotto(ev.clientY), finestra.value.al - PASSO);
}

async function lasciaQui(ev) {
    const dati = ev.dataTransfer.getData('application/x-giornata');
    const dal = sopra.value;
    sopra.value = null;
    if (!dati) return;
    ev.preventDefault();

    await aggiungi(JSON.parse(dati), dal);
}

// ---------------------------------------------------------------------
// Le proposte
// ---------------------------------------------------------------------

/** Già sul foglio: la stessa cosa non si propone due volte nello stesso giorno. */
const giaInAgenda = computed(() => new Set(foglio.value.impegni
    .filter((i) => i.origine !== 'manuale' && i.origine_id)
    .map((i) => `${i.origine}:${i.origine_id}`)));

/** Le attività di Nextcloud non hanno un id nostro: sul foglio le riconosce il titolo. */
const caldavInAgenda = computed(() => new Set(foglio.value.impegni
    .filter((i) => i.origine === 'attivita_caldav')
    .map((i) => i.titolo)));

function inAgenda(p) {
    if (p.origine === 'attivita_caldav') return caldavInAgenda.value.has(p.titolo);

    return p.origine_id && giaInAgenda.value.has(`${p.origine}:${p.origine_id}`);
}

const PRIORITA = { alta: 'Alta', media: 'Media', bassa: 'Bassa' };

const coseDaFare = computed(() => {
    const d = dashboard.value?.da_fare;
    if (!d) return [];

    return [...(d.studio ?? []), ...(d.studio_medie ?? []), ...(d.studio_basse ?? [])].map((c) => ({
        chiave: `cosa:${c.id}`,
        titolo: c.testo,
        dettaglio: c.cantiere,
        priorita: c.priorita,
        origine: 'cosa_da_fare',
        origine_id: c.id,
        cantiere_id: c.cantiere_id,
    }));
});

function formatGiorno(data) {
    return new Date(`${data}T12:00:00`).toLocaleDateString('it-IT', { day: 'numeric', month: 'short' });
}

const scadenze = computed(() => {
    const d = dashboard.value;
    if (!d) return [];
    const voci = [];

    for (const doc of [...(d.documenti?.scaduti ?? []), ...(d.documenti?.in_scadenza ?? [])]) {
        voci.push({
            chiave: `doc:${doc.id}`,
            titolo: `${doc.titolo}${doc.di ? ` — ${doc.di}` : ''}`,
            dettaglio: `${doc.giorni < 0 ? 'scaduto' : 'scade'} il ${formatGiorno(doc.data_scadenza)}${doc.cantiere ? ` · ${doc.cantiere}` : ''}`,
            urgente: doc.giorni < 0,
            origine: 'documento',
            origine_id: doc.id,
            cantiere_id: doc.cantiere_id,
        });
    }

    for (const p of d.promemoria ?? []) {
        const quando = p.notifica_il ? new Date(p.notifica_il) : null;
        const stessoGiorno = quando && `${quando.getFullYear()}-${String(quando.getMonth() + 1).padStart(2, '0')}-${String(quando.getDate()).padStart(2, '0')}` === giorno.value;
        voci.push({
            chiave: `prom:${p.id}`,
            titolo: p.nota ? `${p.lavorazione}: ${p.nota}` : `Promemoria: ${p.lavorazione}`,
            dettaglio: `${quando ? quando.toLocaleString('it-IT', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''}${p.cantiere ? ` · ${p.cantiere}` : ''}`,
            origine: 'promemoria',
            origine_id: p.id,
            cantiere_id: p.cantiere_id,
            // Un promemoria di oggi va all'ora sua.
            dal: stessoGiorno ? Math.floor((quando.getHours() * 60 + quando.getMinutes()) / PASSO) * PASSO : undefined,
        });
    }

    for (const l of d.lavorazioni?.in_ritardo ?? []) {
        voci.push({
            chiave: `rit:${l.id}`,
            titolo: `Rimettere in pari «${l.nome}»`,
            dettaglio: `in ritardo dal ${formatGiorno(l.data)}${l.cantiere ? ` · ${l.cantiere}` : ''}`,
            urgente: true,
            origine: 'lavorazione',
            origine_id: l.id,
            cantiere_id: l.cantiere_id,
        });
    }

    for (const l of d.da_programmare ?? []) {
        voci.push({
            chiave: `prog:${l.id}`,
            titolo: `Programmare «${l.nome}»`,
            dettaglio: l.cantiere,
            origine: 'lavorazione',
            origine_id: l.id,
            cantiere_id: l.cantiere_id,
        });
    }

    if (d.aggiornamento) {
        voci.push({
            chiave: 'aggiornamento',
            titolo: `Aggiornamento CSP/CSE: mancano ${d.aggiornamento.mancano} crediti`,
            dettaglio: 'il conto dei 40 crediti nei cinque anni',
            urgente: !d.aggiornamento.in_regola,
            origine: 'aggiornamento',
            origine_id: null,
        });
    }

    return voci;
});

const inCantiere = computed(() => lavorazioni.value.map((l) => ({
    chiave: `lav:${l.id}`,
    titolo: l.nome,
    dettaglio: [l.cantiere, l.assegnatario].filter(Boolean).join(' · '),
    colore: l.colore,
    origine: 'lavorazione',
    origine_id: l.id,
    cantiere_id: l.cantiere_id,
})));

const dalCalendario = computed(() => esterni.value.eventi.map((e, n) => {
    const dal = e.tutto_il_giorno ? undefined : minutiNelGiorno(e.inizio, giorno.value);
    const al = e.tutto_il_giorno ? undefined : minutiNelGiorno(e.fine, giorno.value);
    return {
        chiave: `ev:${n}`,
        titolo: e.titolo,
        dettaglio: `${e.tutto_il_giorno ? 'tutto il giorno' : `${aOra(dal)}–${aOra(al)}`} · ${e.calendario}`,
        colore: e.colore,
        origine: 'evento',
        dal,
        durata: dal !== undefined ? Math.max(al - dal, PASSO) : undefined,
    };
}));

// --- Le mie cose da fare personali --------------------------------------

const auth = useAuthStore();
const conPersonali = auth.hasModule('cose_personali');
const personali = useCosePersonali('giornata');

const dallePersonali = computed(() => personali.voci.value
    .filter((v) => !v.fatta)
    .sort(confrontaPersonali)
    .map((v) => {
        const giornoScadenza = v.scadenza?.slice(0, 10);
        const ora = v.scadenza?.length > 10 ? v.scadenza.slice(11, 16) : null;
        const scade = giornoScadenza
            ? `${giornoScadenza < giorno.value ? 'scaduta' : 'scade'} ${giornoScadenza === giorno.value ? 'oggi' : `il ${formatGiorno(giornoScadenza)}`}${ora ? ` alle ${ora}` : ''}`
            : null;

        return {
            chiave: `pers:${v.chiave}`,
            titolo: v.titolo,
            dettaglio: [v.fonte, scade].filter(Boolean).join(' · '),
            priorita: v.priorita,
            colore: v.colore,
            urgente: !!giornoScadenza && giornoScadenza <= giorno.value,
            note: v.note,
            // Le personali hanno un id; le attività di Nextcloud no, e si
            // riconoscono sul foglio dal titolo (vedi `inAgenda`).
            origine: v.tipo === 'personale' ? 'cosa_personale' : 'attivita_caldav',
            origine_id: v.tipo === 'personale' ? v.id : null,
            dal: ora && giornoScadenza === giorno.value ? Math.floor(minuti(ora) / PASSO) * PASSO : undefined,
        };
    }));

const sezioneAperta = ref('cose');

// ---------------------------------------------------------------------

onMounted(() => {
    carica();
    if (conPersonali) personali.carica();
    orologio = setInterval(() => { adesso.value = Date.now(); }, 60_000);
});

onBeforeUnmount(() => {
    clearInterval(orologio);
    window.removeEventListener('pointermove', muovi);
});
</script>

<template>
    <div class="giornata">
        <Avviso v-if="avviso" :testo="avviso.testo" :tipo="avviso.tipo" @chiudi="avviso = null" />

        <header class="testata">
            <div class="titolo">
                <h1>La mia giornata</h1>
                <span class="data">{{ etichettaGiorno }}</span>
            </div>
            <div class="comandi">
                <button type="button" class="btn btn-light btn-sm" title="Il giorno prima" @click="vaiA(spostaGiorno(giorno, -1))">◀</button>
                <button type="button" class="btn btn-light btn-sm" :disabled="eOggi" @click="vaiA(oggiLocale())">Oggi</button>
                <button type="button" class="btn btn-light btn-sm" title="Il giorno dopo" @click="vaiA(spostaGiorno(giorno, 1))">▶</button>
                <button type="button" class="btn btn-sm" @click="apriNuovo(primoPostoLibero())">+ Impegno</button>
                <button type="button" class="btn btn-sm" @click="apriNuovaTelefonata()">+ Telefonata</button>
                <button type="button" class="btn btn-sm btn-danger" :disabled="!foglio.impegni.length" @click="svuota">
                    Svuota il foglio
                </button>
            </div>
        </header>

        <div v-if="caricamento" class="empty">Caricamento…</div>

        <div v-else class="corpo">
            <section class="foglio card">
                <!-- Quello che non ha ore: le lavorazioni di oggi, ognuna
                     sopra la sua banda, e gli eventi di tutto il giorno. -->
                <div v-if="bande.length || eventiTuttoIlGiorno.length" class="sopra-foglio">
                    <div v-if="bande.length" class="etichette-bande">
                        <span class="gancio-ore"></span>
                        <div class="bande-titoli">
                            <span v-for="b in bande" :key="b.id" class="banda-titolo"
                                  :style="{ background: trasparente(b.colore, .18), borderColor: trasparente(b.colore, .6) }"
                                  :title="b.altre ? b.altre.map((l) => `${l.nome} — ${l.cantiere}`).join('\n') : `${b.nome} — ${b.cantiere}${b.assegnatario ? ` · ${b.assegnatario}` : ''}`">
                                <strong>{{ b.milestone ? '◆ ' : '' }}{{ b.nome }}</strong>
                                <small v-if="!b.altre">{{ b.cantiere }}</small>
                            </span>
                        </div>
                    </div>
                    <div v-if="eventiTuttoIlGiorno.length" class="tutto-il-giorno">
                        <span class="gancio-ore">tutto il giorno</span>
                        <div class="chips">
                            <span v-for="(e, n) in eventiTuttoIlGiorno" :key="n" class="chip-evento"
                                  :style="{ background: trasparente(e.colore, .16), borderColor: trasparente(e.colore, .6) }"
                                  :title="e.calendario">{{ e.titolo }}</span>
                        </div>
                    </div>
                </div>

                <div class="area">
                    <div class="colonna-ore">
                        <span v-for="m in righeOre" :key="m" class="ora" :style="{ top: `${percentuale(m)}%` }">{{ aOra(m) }}</span>
                    </div>

                    <div ref="grigliaEl" class="griglia" @click.self="clicSulFoglio"
                         @dragover="passaSopra" @dragleave="sopra = null" @drop="lasciaQui">
                        <!-- Le righe delle ore e delle mezz'ore. -->
                        <div v-for="m in righeOre" :key="`r${m}`" class="riga-ora" :style="{ top: `${percentuale(m)}%` }"></div>
                        <div v-for="m in righeOre.slice(0, -1)" :key="`h${m}`" class="riga-mezza" :style="{ top: `${percentuale(m + 30)}%` }"></div>

                        <!-- 1. Le lavorazioni del giorno, a tutta altezza. -->
                        <div v-for="(b, n) in bande" :key="`b${b.id}`" class="banda"
                             :style="{ left: `${(n * 100) / bande.length}%`, width: `${100 / bande.length}%`, background: trasparente(b.colore, .07), borderColor: trasparente(b.colore, .25) }"></div>

                        <!-- 2. Gli eventi dei calendari personali. -->
                        <div v-for="(e, n) in eventiNelFoglio" :key="`e${n}`" class="evento"
                             :style="{ ...stilePeriodo(e.dal, e.al), '--colore': e.colore, '--velo': trasparente(e.colore, .14), '--righe': trasparente(e.colore, .22) }"
                             :title="`${e.titolo}${e.luogo ? ` — ${e.luogo}` : ''} (${e.calendario}) — clic per metterlo in agenda`"
                             @click.stop="apriDaEvento(e)">
                            <span class="evento-testo">{{ aOra(e.dal) }} {{ e.titolo }}</span>
                        </div>

                        <!-- La guida di dove cadrà la proposta che si sta trascinando. -->
                        <div v-if="sopra !== null" class="guida" :style="stilePeriodo(sopra, sopra + DURATA_NUOVO)">{{ aOra(sopra) }}</div>

                        <!-- 3. Gli impegni. -->
                        <div v-for="v in disposizione" :key="v.impegno.id" class="impegno"
                             :class="{ fatto: v.impegno.fatto, mosso: trascinamento?.id === v.impegno.id, corto: v.al - v.dal < 45 }"
                             :style="stileImpegno(v)"
                             @pointerdown="iniziaTrascina($event, v.impegno, 'sposta')">
                            <label class="spunta" title="Fatto" @pointerdown.stop @click.stop>
                                <input type="checkbox" :checked="v.impegno.fatto" @change="salva(v.impegno, { fatto: $event.target.checked })" />
                            </label>
                            <div class="impegno-testo">
                                <span class="impegno-ore">{{ aOra(v.dal) }}–{{ aOra(v.al) }}</span>
                                <strong>{{ v.impegno.titolo }}</strong>
                                <small v-if="v.impegno.cantiere" class="impegno-cantiere">{{ v.impegno.cantiere }}</small>
                            </div>
                            <span class="allunga" title="Allunga o accorcia" @pointerdown="iniziaTrascina($event, v.impegno, 'allunga')"></span>
                        </div>

                        <!-- Le telefonate con l'ora: un segno al bordo destro,
                             che non occupa il foglio. -->
                        <button v-for="t in telefonateNelFoglio" :key="`t${t.id}`" type="button" class="segno-telefonata"
                                :class="{ fatto: t.fatto, ritardo: inRitardo(t) }"
                                :style="{ top: `${percentuale(minuti(t.ora))}%` }"
                                :title="`Telefonata a ${t.chi}${t.numero ? ` — ${t.numero}` : ''}`"
                                @pointerdown.stop @click.stop="apriTelefonata(t)">
                            ☎ {{ t.ora }} {{ t.chi }}
                        </button>

                        <div v-if="eOggi && minutoAdesso >= finestra.dal && minutoAdesso <= finestra.al"
                             class="adesso" :style="{ top: `${percentuale(minutoAdesso)}%` }"></div>
                    </div>
                </div>

                <p v-if="eventiFuori.length" class="fuori muted">
                    Fuori orario:
                    <span v-for="(e, n) in eventiFuori" :key="n">{{ aOra(e.dal) }} {{ e.titolo }}{{ n < eventiFuori.length - 1 ? ' · ' : '' }}</span>
                </p>
                <p v-for="e in esterni.errori_calendari" :key="e.id" class="errore-calendario">
                    ⚠ «{{ e.nome }}»: {{ e.errore }}
                    <router-link :to="{ name: 'impostazioni' }">Impostazioni</router-link>
                </p>
            </section>

            <div class="lato">
            <section v-if="foglio.rimasti?.totale" class="rimasti card">
                <h2 class="rimasti-titolo">
                    ⚠ Rimasti indietro
                    <span class="conta">{{ foglio.rimasti.totale }} non {{ foglio.rimasti.totale === 1 ? 'fatto' : 'fatti' }}</span>
                </h2>
                <ul class="elenco-rimasti">
                    <li v-for="i in foglio.rimasti.voci" :key="i.id" :title="i.note || ''">
                        <label class="spunta" title="Era fatto: segnalo">
                            <input type="checkbox" @change="rimastoFatto(i)" />
                        </label>
                        <button type="button" class="rimasto-quando" :title="`Apri il foglio del ${formatGiorno(i.data)}`" @click="vaiA(i.data)">
                            {{ formatGiorno(i.data) }}<small>{{ i.ora_inizio }}</small>
                        </button>
                        <div class="voce-testo">
                            <strong>{{ i.titolo }}</strong>
                            <small v-if="i.cantiere" class="muted">{{ i.cantiere }}</small>
                        </div>
                        <button type="button" class="metti" :title="`Porta sul foglio ${eOggi ? 'di oggi' : 'di questo giorno'}, alle stesse ore`" @click="portaQui(i)">→</button>
                    </li>
                    <li v-if="foglio.rimasti.totale > foglio.rimasti.voci.length" class="vuoto muted">
                        e altri {{ foglio.rimasti.totale - foglio.rimasti.voci.length }} più vecchi
                    </li>
                </ul>
            </section>

            <section class="telefonate card" :class="{ sopra: sopraTel }"
                     @dragover="passaSopraTel" @dragleave="sopraTel = false" @drop="lasciaSuTel">
                <h2 class="telefonate-titolo">
                    ☎ Telefonate
                    <span v-if="foglio.telefonate.length" class="conta">{{ telefonateDaFare }} da fare</span>
                </h2>
                <form class="veloce" @submit.prevent="aggiungiTelVeloce">
                    <input v-model="telVeloce.chi" placeholder="Chi chiamare…" maxlength="255" />
                    <input v-model="telVeloce.ora" type="time" step="300" title="Ora (facoltativa: senza, la fai quando capita)" />
                    <button class="btn btn-sm" :disabled="!telVeloce.chi.trim()">+</button>
                </form>
                <ul class="elenco-telefonate">
                    <li v-for="t in telefonate" :key="t.id" :class="{ fatto: t.fatto, ritardo: inRitardo(t) }" @click="apriTelefonata(t)">
                        <label class="spunta" title="Fatta" @click.stop>
                            <input type="checkbox" :checked="t.fatto" @change="salvaTelefonata(t, { fatto: $event.target.checked })" />
                        </label>
                        <span class="tel-ora" :class="{ libera: !t.ora }">{{ t.ora ?? 'quando capita' }}</span>
                        <div class="voce-testo">
                            <strong>{{ t.chi }}</strong>
                            <small v-if="t.note || t.cantiere" class="muted"><TestoConLink :testo="[t.note, t.cantiere].filter(Boolean).join(' · ')" /></small>
                        </div>
                        <a v-if="t.numero" class="numero" :href="hrefTelefono(t.numero)" :title="`Chiama ${t.numero}`" @click.stop>{{ t.numero }}</a>
                    </li>
                    <li v-if="!telefonate.length" class="vuoto muted">Nessuna telefonata. Scrivila qui sopra, o trascina qui una cosa da fare.</li>
                </ul>
            </section>

            <aside class="proposte card">
                <form class="veloce" @submit.prevent="aggiungiVeloce">
                    <input v-model="veloce.titolo" placeholder="Scrivi un impegno…" maxlength="255" />
                    <input v-model="veloce.ora" type="time" step="900" title="Ora (facoltativa: senza, va nel primo posto libero)" />
                    <button class="btn btn-sm" :disabled="!veloce.titolo.trim()">+</button>
                </form>
                <p class="muted suggerimento">Trascina una voce sul foglio all'ora che vuoi, o usa il + per metterla nel primo posto libero.</p>

                <nav class="schede">
                    <button type="button" :class="{ attiva: sezioneAperta === 'cose' }" @click="sezioneAperta = 'cose'">
                        Cose da fare <span class="conta">{{ coseDaFare.length }}</span>
                    </button>
                    <button v-if="conPersonali" type="button" :class="{ attiva: sezioneAperta === 'personali' }" @click="sezioneAperta = 'personali'">
                        Personali <span class="conta">{{ dallePersonali.length }}</span>
                    </button>
                    <button type="button" :class="{ attiva: sezioneAperta === 'scadenze' }" @click="sezioneAperta = 'scadenze'">
                        Scadenze <span class="conta">{{ scadenze.length }}</span>
                    </button>
                    <button v-if="foglio.lavorazioni !== null" type="button" :class="{ attiva: sezioneAperta === 'cantiere' }" @click="sezioneAperta = 'cantiere'">
                        In cantiere <span class="conta">{{ inCantiere.length }}</span>
                    </button>
                    <button type="button" :class="{ attiva: sezioneAperta === 'calendari' }" @click="sezioneAperta = 'calendari'">
                        Calendari <span class="conta">{{ dalCalendario.length }}</span>
                    </button>
                </nav>

                <InterruttoreCaldav v-if="sezioneAperta === 'personali' && personali.liste.value.length" class="interruttore-proposte"
                                    :accese="personali.caldavAccese.value" @cambia="personali.commutaCaldav" />

                <template v-for="[sezione, voci, vuoto] in [
                    ['cose', coseDaFare, 'Nessuna cosa da fare in studio che tocchi a te.'],
                    ['personali', dallePersonali, personali.errori.value.length ? personali.errori.value.map((e) => `${e.fonte}: ${e.errore}`).join(' ') : 'Nessuna cosa da fare personale aperta.'],
                    ['scadenze', scadenze, 'Nessuna scadenza in vista.'],
                    ['cantiere', inCantiere, 'Nessuna lavorazione in corso oggi nei tuoi cantieri.'],
                    ['calendari', dalCalendario, foglio.calendari.length ? 'Nessun evento in questo giorno.' : 'Nessun calendario personale: ti iscrivi dalle Impostazioni.'],
                ]" :key="sezione">
                    <ul v-if="sezioneAperta === sezione" class="voci">
                        <li v-for="p in voci" :key="p.chiave" :draggable="!inAgenda(p)" :class="{ presa: inAgenda(p), urgente: p.urgente }"
                            :style="p.colore ? { borderLeftColor: p.colore } : null"
                            @dragstart="prendi($event, p)">
                            <span v-if="p.priorita" class="priorita" :class="p.priorita" :title="`Priorità ${PRIORITA[p.priorita]?.toLowerCase()}`"></span>
                            <div class="voce-testo">
                                <span>{{ p.titolo }}</span>
                                <small v-if="p.dettaglio" class="muted"><TestoConLink :testo="p.dettaglio" /></small>
                            </div>
                            <span v-if="inAgenda(p)" class="gia" title="Già sul foglio">✓</span>
                            <button v-else type="button" class="metti" title="Metti nel primo posto libero" @click="aggiungi(p)">+</button>
                        </li>
                        <li v-if="!voci.length" class="vuoto muted">
                            {{ vuoto }}
                            <router-link v-if="sezione === 'calendari' && !foglio.calendari.length" :to="{ name: 'impostazioni' }">Vai</router-link>
                        </li>
                    </ul>
                </template>
            </aside>
            </div>
        </div>

        <!-- Il pannello di un impegno: nuovo o da modificare. -->
        <div v-if="editor" class="velo" @click.self="editor = null">
            <form class="pannello card" @submit.prevent="salvaEditor">
                <h3>{{ editor.impegno ? 'Impegno' : 'Nuovo impegno' }}</h3>
                <div class="form-field">
                    <label>Cosa *</label>
                    <input v-model="editor.titolo" required maxlength="255" autofocus />
                </div>
                <div class="ore-editor">
                    <div class="form-field">
                        <label>Dalle</label>
                        <input v-model="editor.ora_inizio" type="time" step="300" required />
                    </div>
                    <div class="form-field">
                        <label>Alle</label>
                        <input v-model="editor.ora_fine" type="time" step="300" required />
                    </div>
                </div>
                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="editor.note" rows="3"></textarea>
                </div>
                <label class="riga-check">
                    <input v-model="editor.fatto" type="checkbox" /> Fatto
                </label>
                <p v-if="editor.impegno?.cantiere_id" class="muted">
                    Dal cantiere
                    <router-link :to="{ name: 'cantiere', params: { id: editor.impegno.cantiere_id } }">{{ editor.impegno.cantiere }}</router-link>
                </p>
                <div class="modal-actions">
                    <button v-if="editor.impegno" type="button" class="btn btn-danger" style="margin-right:auto;" @click="elimina(editor.impegno)">Elimina</button>
                    <button v-if="editor.impegno" type="button" class="btn btn-light"
                            :title="ePassato ? 'Porta l\'impegno a oggi, alle stesse ore' : 'Sposta l\'impegno al giorno dopo, alle stesse ore'"
                            @click="posticipa">
                        {{ ePassato ? 'A oggi' : (eOggi ? 'A domani' : 'Al giorno dopo') }} →
                    </button>
                    <button type="button" class="btn btn-light" @click="editor = null">Annulla</button>
                    <button class="btn">Salva</button>
                </div>
            </form>
        </div>

        <!-- Il pannello di una telefonata: nuova o da modificare. -->
        <div v-if="editorTel" class="velo" @click.self="editorTel = null">
            <form class="pannello card" @submit.prevent="salvaEditorTel">
                <h3>{{ editorTel.telefonata ? 'Telefonata' : 'Nuova telefonata' }}</h3>
                <div class="form-field">
                    <label>Chi chiamare *</label>
                    <input v-model="editorTel.chi" required maxlength="255" autofocus />
                </div>
                <div class="ore-editor">
                    <div class="form-field">
                        <label>Numero</label>
                        <input v-model="editorTel.numero" type="tel" maxlength="40" />
                    </div>
                    <div class="form-field">
                        <label>Ora <small class="muted">(facoltativa)</small></label>
                        <div class="ora-facoltativa">
                            <input v-model="editorTel.ora" type="time" step="300" />
                            <button v-if="editorTel.ora" type="button" class="btn btn-light btn-sm" title="Senza ora: quando capita" @click="editorTel.ora = ''">✕</button>
                        </div>
                    </div>
                </div>
                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="editorTel.note" rows="3" placeholder="Di cosa parlare, com'è andata…"></textarea>
                </div>
                <label class="riga-check">
                    <input v-model="editorTel.fatto" type="checkbox" /> Fatta
                </label>
                <p v-if="editorTel.telefonata?.cantiere_id" class="muted">
                    Dal cantiere
                    <router-link :to="{ name: 'cantiere', params: { id: editorTel.telefonata.cantiere_id } }">{{ editorTel.telefonata.cantiere }}</router-link>
                </p>
                <div class="modal-actions">
                    <button v-if="editorTel.telefonata" type="button" class="btn btn-danger" style="margin-right:auto;" @click="eliminaTelefonata(editorTel.telefonata)">Elimina</button>
                    <button v-if="editorTel.telefonata" type="button" class="btn btn-light"
                            :title="ePassato ? 'Porta la telefonata a oggi' : 'Sposta la telefonata al giorno dopo'"
                            @click="posticipaTelefonata">
                        {{ ePassato ? 'A oggi' : (eOggi ? 'A domani' : 'Al giorno dopo') }} →
                    </button>
                    <button type="button" class="btn btn-light" @click="editorTel = null">Annulla</button>
                    <button class="btn">Salva</button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
.giornata { display: flex; flex-direction: column; gap: 12px; }

.testata { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.titolo h1 { margin: 0; }
.titolo .data { color: #5d6873; font-weight: 600; }
.comandi { display: flex; gap: 6px; flex-wrap: wrap; }

.corpo { display: grid; grid-template-columns: minmax(0, 1fr) 330px; gap: 14px; align-items: start; }

/* --- Il foglio --------------------------------------------------------- */

.foglio { padding: 12px 14px; display: flex; flex-direction: column; margin: 0; }

.sopra-foglio { display: flex; flex-direction: column; gap: 6px; margin-bottom: 6px; }
.etichette-bande, .tutto-il-giorno { display: flex; gap: 6px; align-items: stretch; }
.gancio-ore { flex: 0 0 48px; font-size: 10px; color: #8a96a3; text-align: right; line-height: 1.1; align-self: center; }
.bande-titoli { flex: 1; display: flex; gap: 2px; min-width: 0; }
.banda-titolo {
    flex: 1 1 0; min-width: 0; padding: 3px 6px; border: 1px solid; border-radius: 6px;
    display: flex; flex-direction: column; font-size: 11px; line-height: 1.25; overflow: hidden;
}
.banda-titolo strong, .banda-titolo small { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.banda-titolo small { color: #5d6873; }
/* min-width e overflow-wrap per la stessa ragione: un titolo che è un
   indirizzo web, senza spazi, non deve uscire dal foglio. */
.chips { flex: 1; min-width: 0; display: flex; flex-wrap: wrap; gap: 4px; }
.chip-evento { max-width: 100%; padding: 2px 8px; border: 1px dashed; border-radius: 999px; font-size: 12px; overflow-wrap: anywhere; }

/* L'altezza la dà la finestra: il foglio si vede tutto, dalla prima
   all'ultima ora, senza scorrere. Sotto un minimo si scorre la pagina —
   su un telefono in orizzontale un foglio di dieci pixel l'ora non si
   legge. */
.area { display: flex; gap: 6px; height: max(calc(100vh - 250px), 420px); }
.colonna-ore { position: relative; flex: 0 0 48px; }
.ora { position: absolute; right: 0; transform: translateY(-50%); font-size: 11px; color: #7a8794; font-variant-numeric: tabular-nums; }
.ora:first-child { transform: none; }
.ora:last-child { transform: translateY(-100%); }

.griglia { position: relative; flex: 1; border: 1px solid var(--border); border-radius: 6px; overflow: hidden; background: #fff; cursor: copy; }
.riga-ora, .riga-mezza { position: absolute; left: 0; right: 0; height: 0; border-top: 1px solid #e6eaef; pointer-events: none; }
.riga-mezza { border-top-style: dashed; border-color: #f0f2f5; }

.banda { position: absolute; top: 0; bottom: 0; border-left: 1px solid; pointer-events: none; }

/* Gli eventi esterni: tratteggiati, per dire «c'è già, ma non è tuo». Il
   testo sta a destra, nella parte che gli impegni lasciano scoperta. */
.evento {
    position: absolute; left: 0; right: 0; pointer-events: auto;
    border-left: 3px solid var(--colore);
    background: repeating-linear-gradient(135deg, var(--velo) 0 6px, var(--righe) 6px 9px);
    display: flex; justify-content: flex-end; overflow: hidden; cursor: copy;
}
.evento-testo { width: calc(100% - 72%); padding: 2px 6px; font-size: 11px; color: #3b4652; text-align: right; overflow: hidden; text-overflow: ellipsis; }

.guida { position: absolute; left: 0; width: 72%; border: 2px dashed var(--primary); border-radius: 6px; background: rgba(31, 58, 95, .06); font-size: 11px; color: var(--primary); padding: 2px 6px; pointer-events: none; }

/* Gli impegni: un poco trasparenti, perché sotto si continui a vedere cosa
   si sta coprendo. */
.impegno {
    position: absolute; display: flex; gap: 6px; align-items: flex-start;
    padding: 3px 6px 6px; margin-left: 2px;
    background: rgba(232, 240, 251, .88); border: 1px solid #a9c2e3; border-left: 4px solid var(--primary);
    border-radius: 6px; box-shadow: 0 1px 3px rgba(15, 25, 40, .12);
    font-size: 12px; line-height: 1.3; overflow: hidden; cursor: grab; user-select: none; z-index: 2;
    /* Sul telefono il dito trascina l'impegno invece di scorrere la pagina;
       fuori dagli impegni la pagina scorre come sempre. */
    touch-action: none;
}
.impegno.mosso { cursor: grabbing; box-shadow: 0 6px 18px rgba(15, 25, 40, .25); z-index: 3; opacity: .95; }
.impegno.fatto { background: rgba(236, 246, 239, .85); border-color: #b6dcc3; border-left-color: var(--verde); }
.impegno.fatto strong { text-decoration: line-through; color: #5d6873; }
.impegno.corto { flex-direction: row; align-items: center; padding-bottom: 3px; }
.impegno.corto .impegno-testo { flex-direction: row; gap: 6px; white-space: nowrap; }
.impegno-testo { display: flex; flex-direction: column; min-width: 0; flex: 1; }
.impegno-testo strong { overflow: hidden; text-overflow: ellipsis; }
.impegno-ore { font-size: 10.5px; color: #4b5a6a; font-variant-numeric: tabular-nums; }
.impegno-cantiere { color: #5d6873; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.spunta input { width: auto; margin: 2px 0 0; cursor: pointer; accent-color: var(--verde); }
.allunga { position: absolute; left: 0; right: 0; bottom: 0; height: 7px; cursor: ns-resize; }
.allunga:hover { background: rgba(31, 58, 95, .15); }

/* Le telefonate sul foglio: un segno al bordo destro, sopra gli eventi, che
   indica l'ora senza occupare un tratto di giornata. */
.segno-telefonata {
    position: absolute; right: 2px; transform: translateY(-50%); z-index: 3;
    max-width: calc(28% - 6px); padding: 1px 7px; border: 1px solid #e0b25a; border-radius: 999px;
    background: #fff6e0; color: #6b4a00; font-size: 11px; line-height: 1.4; cursor: pointer;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-variant-numeric: tabular-nums;
}
.segno-telefonata:hover { background: #ffe9b8; }
.segno-telefonata.fatto { opacity: .55; text-decoration: line-through; }
.segno-telefonata.ritardo { border-color: var(--rosso); color: var(--rosso); }

.adesso { position: absolute; left: 0; right: 0; border-top: 2px solid var(--rosso); pointer-events: none; z-index: 4; }
.adesso::before { content: ''; position: absolute; left: -4px; top: -5px; width: 8px; height: 8px; border-radius: 50%; background: var(--rosso); }

.fuori { margin: 8px 0 0; font-size: 12px; }
.errore-calendario { margin: 6px 0 0; font-size: 12px; color: var(--rosso); }

/* --- Le proposte ------------------------------------------------------- */

/* La colonna di lato: telefonate sopra, proposte sotto, insieme nello
   schermo. Le telefonate prendono al massimo poco meno di metà altezza. */
.lato { position: sticky; top: 12px; max-height: calc(100vh - 140px); display: flex; flex-direction: column; gap: 14px; min-width: 0; }

/* --- Gli impegni rimasti indietro ------------------------------------- */
/* Il lato ha solo un'altezza massima: le percentuali non varrebbero, per
   questo i tetti sono in vh. Rimasti e telefonate non si stringono: cede
   spazio solo la colonna delle proposte, che scorre per conto suo. */

.rimasti { margin: 0; padding: 12px; display: flex; flex-direction: column; flex: 0 0 auto; max-height: calc((100vh - 140px) * .25); min-height: 0; border-top: 3px solid var(--rosso); }
.rimasti-titolo { margin: 0 0 8px; font-size: 15px; display: flex; align-items: baseline; gap: 8px; }
.rimasti-titolo .conta { font-size: 12px; font-weight: 400; color: #5d6873; }
.elenco-rimasti { list-style: none; margin: 0; padding: 0; overflow-y: auto; display: flex; flex-direction: column; gap: 4px; }
.elenco-rimasti li {
    display: flex; align-items: center; gap: 8px; padding: 5px 8px;
    border: 1px solid var(--border); border-radius: 6px; background: #fff7f6; font-size: 13px;
}
.elenco-rimasti li.vuoto { border-style: dashed; font-size: 12.5px; background: #fff; }
.rimasto-quando {
    flex: 0 0 auto; display: flex; flex-direction: column; align-items: flex-start; min-width: 44px;
    border: 0; background: none; padding: 0; cursor: pointer;
    font-size: 12px; font-weight: 700; color: var(--rosso); font-variant-numeric: tabular-nums;
}
.rimasto-quando small { font-weight: 400; color: #6b7681; }
.rimasto-quando:hover { text-decoration: underline; }

/* --- Le telefonate ----------------------------------------------------- */

.telefonate { margin: 0; padding: 12px; display: flex; flex-direction: column; flex: 0 0 auto; max-height: calc((100vh - 140px) * .35); min-height: 0; border-top: 3px solid #e0b25a; }
.telefonate.sopra { outline: 2px dashed var(--primary); outline-offset: -2px; }
.telefonate-titolo { margin: 0 0 8px; font-size: 15px; display: flex; align-items: baseline; gap: 8px; }
.telefonate-titolo .conta { font-size: 12px; font-weight: 400; color: #5d6873; }
.elenco-telefonate { list-style: none; margin: 8px 0 0; padding: 0; overflow-y: auto; display: flex; flex-direction: column; gap: 4px; }
.elenco-telefonate li {
    display: flex; align-items: center; gap: 8px; padding: 5px 8px;
    border: 1px solid var(--border); border-radius: 6px; background: #fffdf7; font-size: 13px; cursor: pointer;
}
.elenco-telefonate li:hover { border-color: #e0b25a; }
.elenco-telefonate li.fatto { opacity: .6; }
.elenco-telefonate li.fatto strong { text-decoration: line-through; }
.elenco-telefonate li.ritardo .tel-ora { color: var(--rosso); font-weight: 700; }
.elenco-telefonate li.vuoto { cursor: default; border-style: dashed; font-size: 12.5px; background: #fff; }
.tel-ora { flex: 0 0 auto; font-size: 12px; font-variant-numeric: tabular-nums; color: #6b4a00; min-width: 38px; }
.tel-ora.libera { font-size: 10.5px; color: #8a96a3; font-style: italic; min-width: 0; }
.numero { flex: 0 0 auto; font-size: 12px; white-space: nowrap; font-variant-numeric: tabular-nums; }
.ora-facoltativa { display: flex; gap: 6px; align-items: center; }
.ora-facoltativa input { flex: 1; min-width: 0; }

.proposte { margin: 0; padding: 12px; display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
.veloce { display: flex; gap: 6px; }
.veloce input:first-child { flex: 1; min-width: 0; }
.veloce input[type="time"] { width: 96px; }
.suggerimento { font-size: 11.5px; margin: 6px 0 10px; line-height: 1.35; }

.interruttore-proposte { margin: 0 0 8px 2px; }
.schede { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 8px; }
.schede button { border: 1px solid var(--border); background: #fff; border-radius: 999px; padding: 3px 10px; font-size: 12px; cursor: pointer; color: #3b4652; }
.schede button.attiva { background: var(--primary); border-color: var(--primary); color: #fff; }
.conta { opacity: .7; margin-left: 2px; }

.voci { list-style: none; margin: 0; padding: 0; overflow-y: auto; display: flex; flex-direction: column; gap: 5px; }
.voci li {
    display: flex; align-items: center; gap: 8px; padding: 6px 8px;
    border: 1px solid var(--border); border-left: 3px solid #c5ced8; border-radius: 6px;
    background: #fff; font-size: 13px; cursor: grab;
}
.voci li:hover { border-color: #b5c3d3; }
.voci li.urgente { border-left-color: var(--rosso); }
.voci li.presa { opacity: .55; cursor: default; }
.voci li.vuoto { cursor: default; border-style: dashed; font-size: 12.5px; }
.voce-testo { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.voce-testo span { overflow-wrap: anywhere; }
.voce-testo small { font-size: 11px; }
.priorita { flex: 0 0 8px; width: 8px; height: 8px; border-radius: 50%; background: #9aa5b1; }
.priorita.alta { background: var(--rosso); }
.priorita.media { background: var(--arancione); }
.metti { flex: 0 0 26px; height: 26px; border-radius: 50%; border: 1px solid var(--border); background: #fff; color: var(--primary); font-weight: 700; cursor: pointer; }
.metti:hover { background: var(--primary); color: #fff; border-color: var(--primary); }
.gia { color: var(--verde); font-weight: 700; }

/* --- Il pannello dell'impegno ------------------------------------------ */

.velo { position: fixed; inset: 0; background: rgba(15, 25, 40, .35); display: flex; align-items: center; justify-content: center; z-index: 50; padding: 16px; }
.pannello { width: 420px; max-width: 100%; margin: 0; }
.pannello h3 { margin-top: 0; }
.ore-editor { display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; }
.riga-check { display: flex; align-items: center; gap: 8px; font-weight: 400; margin: 4px 0 10px; }
.riga-check input { width: auto; margin: 0; }

@media (max-width: 980px) {
    /* minmax(0, 1fr) e non 1fr, come sopra: 1fr vuol dire «almeno quanto
       il contenuto più largo», e i titoli delle bande, che stanno su una riga
       sola, sommati facevano la colonna più larga del telefono. La pagina
       intera si allargava, e il telefono la rimpiccioliva per farcela stare. */
    .corpo { grid-template-columns: minmax(0, 1fr); }
    .lato { position: static; max-height: none; }
    .telefonate, .rimasti { max-height: none; }
    .voci { max-height: 50vh; }
}
</style>

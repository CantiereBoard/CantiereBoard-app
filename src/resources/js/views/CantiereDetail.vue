<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import QrcodeVue from 'qrcode.vue';
import api from '../lib/api';
import { formatData as fmtData, formatEuro } from '../lib/format';
import { alleggerisci } from '../lib/foto';
import StatoDot from '../components/StatoDot.vue';
import LegendaStati from '../components/LegendaStati.vue';
import { conteggioStato } from '../lib/statiDocumento';
import ShareModal from '../components/ShareModal.vue';
import { useAuthStore } from '../stores/auth';
import { useRoute, useRouter } from 'vue-router';
import PianificazioneCantiere from './PianificazioneCantiere.vue';
import DisegniCantiere from './DisegniCantiere.vue';
import FotoCantiere from '../components/FotoCantiere.vue';
import FiguraCantiere from '../components/FiguraCantiere.vue';
import CampoPosizione from '../components/CampoPosizione.vue';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';
import ContattiUtili from '../components/ContattiUtili.vue';
import Recapito from '../components/Recapito.vue';
import SceltaAnagrafica from '../components/SceltaAnagrafica.vue';
import MiniaturaCantiere from '../components/MiniaturaCantiere.vue';
import StellinaPreferito from '../components/StellinaPreferito.vue';
import CoseDaFare from '../components/CoseDaFare.vue';
import Verbali from '../components/Verbali.vue';
import PianoSicurezza from '../components/PianoSicurezza.vue';
import InquadramentoArea from '../components/InquadramentoArea.vue';
import VerificheRicorrenti from '../components/VerificheRicorrenti.vue';
import NoteCantiere from '../components/NoteCantiere.vue';
import { puoUscire } from '../lib/uscitaTavola';
import TestoConLink from '../components/TestoConLink.vue';

const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const condividi = ref(false);
const generandoToken = ref(false);
const mostraQr = ref(false);
const qrWrap = ref(null);

function urlPubblico(token) {
    return `${window.location.origin}/pub/${token}`;
}

function scaricaQr() {
    const canvas = qrWrap.value?.querySelector('canvas');
    if (!canvas) return;
    const a = document.createElement('a');
    a.href = canvas.toDataURL('image/png');
    a.download = `qr-cantiere-${props.id}.png`;
    a.click();
}

async function generaToken() {
    // Rigenerare fa al vecchio link quello che gli fa la revoca: smette di
    // funzionare, e con lui il QR code già stampato e appeso in cantiere. Merita
    // lo stesso avviso — anzi di più, perché «Rigenera» suona come un
    // rinfrescare innocuo. La prima generazione invece non rompe niente, e lì
    // chiedere conferma sarebbe solo un clic in più.
    if (checklist.value.cantiere.token_pubblico
        && !confirm('Rigenerare il link pubblico? Il vecchio link e il suo QR code smetteranno di funzionare, e il nuovo andrà mandato di nuovo a chi deve vedere i documenti.')) {
        return;
    }

    generandoToken.value = true;
    try {
        const res = await api.post(`/cantieri/${props.id}/token-pubblico`);
        checklist.value.cantiere.token_pubblico = res.data.token_pubblico;
    } finally {
        generandoToken.value = false;
    }
}

async function revocaToken() {
    if (!confirm('Revocare il link pubblico? Chi ha il vecchio link non potrà più accedere.')) return;
    await api.delete(`/cantieri/${props.id}/token-pubblico`);
    checklist.value.cantiere.token_pubblico = null;
}

async function copiaLink(token) {
    await navigator.clipboard.writeText(urlPubblico(token));
}

const props = defineProps({ id: { type: [String, Number], required: true } });

const checklist = ref(null);
// Il cantiere in sé, indipendente dai moduli: regge intestazione e anagrafica
// anche per chi non ha la sicurezza.
const cantiere = ref(null);
const loading = ref(true);

/**
 * Le linguette disponibili dipendono dai moduli attivi.
 *
 * L'anagrafica c'è sempre: è il cantiere in quanto tale, e senza di lei chi ha
 * solo la pianificazione non avrebbe da nessuna parte dove associare le imprese
 * a cui assegnare le lavorazioni.
 */
// Moduli in uso su QUESTO cantiere, già incrociati dal backend con quelli
// dell'utente: la linguetta non compare né se il modulo è spento sul cantiere
// né se chi guarda non ce l'ha.
const moduliDelCantiere = computed(() => cantiere.value?.moduli_usati ?? []);

function usa(modulo) {
    return auth.hasModule(modulo) && moduliDelCantiere.value.includes(modulo);
}

/**
 * Le linguette, nell'ordine in cui si usano.
 *
 * Una linguetta per *cosa si sta facendo*, non per dove stanno i dati: chi apre
 * un cantiere per aggiungere un'impresa non deve scorrere oltre le note, e chi
 * scrive una nota non deve passare davanti al pulsante che elimina tutto.
 *
 * Le impostazioni stanno in fondo e ci vanno solo il proprietario e chi
 * amministra: sono le cose che si fanno una volta ogni tanto.
 */
const schede = computed(() => [
    { chiave: 'cantiere', etichetta: '🏗 Cantiere', attiva: true },
    // La chiave resta 'maestranze' — è quella che gira nei collegamenti — ma
    // l'etichetta no: qui dentro ci sono anche i tecnici, che maestranze non
    // sono.
    { chiave: 'maestranze', etichetta: '👷 Chi ci lavora', attiva: true },
    { chiave: 'note', etichetta: '📝 Note', attiva: true },
    { chiave: 'da-fare', etichetta: '✅ Da fare', attiva: true },
    { chiave: 'sicurezza', etichetta: '🦺 Sicurezza', attiva: usa('sicurezza') },
    // I verbali di cantiere hanno una scheda loro e non stanno con quelli di
    // sopralluogo: sono due elenchi che si guardano in momenti diversi e per
    // ragioni diverse. Vedi il modulo `verbali` in config/modules.php.
    //
    // «Verbali DL» e non «Verbali»: accanto c'è la Sicurezza, che ha i suoi, e
    // la sigla dice di chi sono questi — della direzione lavori — senza dover
    // aprire la linguetta per scoprirlo.
    { chiave: 'verbali', etichetta: '📋 Verbali DL', attiva: usa('verbali') },
    // Accanto alla sicurezza e non dentro: il PSC lo scrive chi coordina, la
    // sicurezza la segue chiunque. Vedi il modulo `psc` in config/modules.php.
    { chiave: 'psc', etichetta: '📘 PSC e fascicolo', attiva: usa('psc') },
    { chiave: 'pianificazione', etichetta: '📅 Pianificazione', attiva: usa('gantt') },
    { chiave: 'disegni', etichetta: '📐 Disegni', attiva: usa('disegni') },
    // Tutte le foto del cantiere in ordine di scatto, da dovunque vengano.
    { chiave: 'foto', etichetta: '📷 Foto', attiva: usa('fotografie') },
    { chiave: 'impostazioni', etichetta: '⚙️ Impostazioni', attiva: puoConfigurare.value || puoEliminare.value },
].filter((s) => s.attiva));

// --- Scelta dei moduli usati su questo cantiere ------------------------

/**
 * Come vestire la data di scadenza di un documento.
 *
 * Gli stessi due colori dei puntini, e per la stessa ragione: la data e il
 * puntino parlano dello stesso documento, e vederli di colore diverso fa
 * dubitare di tutti e due.
 */
/**
 * «3 mancanti», «1 scaduto», «3 mancanti · 1 scaduto».
 *
 * Si nomina solo quello che c'è: spegnendo un'impresa i suoi scaduti vanno a
 * zero e restano i mancanti del cantiere, e un'etichetta che dicesse «· 0
 * scaduti» farebbe cercare uno scaduto che non esiste.
 */
const riassuntoGuai = computed(() => {
    const r = checklist.value?.riepilogo;
    if (!r) return '';

    return [
        r.mancanti_obbligatori ? conteggioStato(r.mancanti_obbligatori, 'mancante') : null,
        r.scaduti ? conteggioStato(r.scaduti, 'scaduto') : null,
    ].filter(Boolean).join(' · ');
});

function badgeScadenza(documento) {
    if (!documento?.data_scadenza) return '';
    if (documento.scaduto) return 'badge badge-rosso';

    return documento.in_scadenza ? 'badge badge-arancione' : '';
}

const puoConfigurare = computed(() => cantiere.value?.permessi?.configurare === true);

/**
 * Chi guarda è di un altro studio e ci lavora da ospite (docs/ospiti.md).
 * La rubrica che vede è quella del suo studio, non di quello titolare: le
 * anagrafiche e le figure del cantiere non le può scegliere, e non gliele si
 * propone.
 */
const ospite = computed(() => cantiere.value?.permessi?.ospite === true);

/**
 * Se chi guarda può modificare la sicurezza di questo cantiere: caricare e
 * togliere documenti, cambiarne le scadenze, sollecitare, pubblicare il link.
 * Lo concede il proprietario dalla condivisione, a ciascuno; chi non ce l'ha
 * vede tutto ma non tocca niente, e il server lo rifiuterebbe comunque.
 */
const puoSicurezza = computed(() => auth.canWrite && cantiere.value?.permessi?.sicurezza !== false);
const configurazione = ref(null);   // copia in modifica dell'elenco
const economiaScelta = ref(true);   // la gestione economica, mentre si modifica
const salvandoModuli = ref(false);

/**
 * Se su questo cantiere si parla di soldi.
 *
 * Spenta, spariscono i preventivi a forfait e gli importi delle lavorazioni.
 * Non tutti i cantieri passano dallo stesso ufficio: chi segue i lavori per un
 * condominio non gestisce le cifre, e un totale in euro in ogni schermata è
 * rumore — o peggio, un numero mostrato a chi non doveva vederlo.
 *
 * Il valore mancante vale «accesa»: è quello dei cantieri di prima.
 */
const conEconomia = computed(() => cantiere.value?.gestione_economica !== false);

// --- Con che intestazione si presenta il cantiere ----------------------

/**
 * Dello studio o personale del proprietario: decide chi compare in testa alle
 * mail, al cronoprogramma stampato e alla scheda esportata. L'anteprima la
 * manda il server già risolta, con il nome e il logo che usciranno davvero.
 */
const salvandoIntestazione = ref(false);

async function scegliIntestazione(personale) {
    if (cantiere.value.intestazione_personale === personale) return;

    salvandoIntestazione.value = true;

    try {
        const { data } = await api.put(`/cantieri/${props.id}/intestazione`, { personale });
        cantiere.value.intestazione_personale = data.intestazione_personale;
        cantiere.value.intestazione = data.intestazione;
    } catch (e) {
        alert(e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvandoIntestazione.value = false;
    }
}

/** Solo i moduli che chi sta guardando ha davvero: non si accende l'invisibile. */
const moduliScegliibili = computed(
    () => auth.moduliDettaglio.filter((m) => !m.core)
);

function apriConfigurazione() {
    configurazione.value = [...moduliDelCantiere.value];
    economiaScelta.value = conEconomia.value;
}

function commutaModulo(chiave) {
    configurazione.value = configurazione.value.includes(chiave)
        ? configurazione.value.filter((m) => m !== chiave)
        : [...configurazione.value, chiave];
}

async function salvaModuli() {
    salvandoModuli.value = true;

    try {
        const { data } = await api.put(`/cantieri/${props.id}/moduli`, {
            moduli: configurazione.value,
            gestione_economica: economiaScelta.value,
        });

        cantiere.value.moduli_usati = data.moduli_usati;
        cantiere.value.gestione_economica = data.gestione_economica;
        configurazione.value = null;

        // Un modulo appena riacceso non ha ancora i suoi dati; uno appena
        // spento li deve lasciare andare.
        await caricaDipendentiDaiModuli();

        // La linguetta aperta potrebbe essere appena sparita.
        if (!schede.value.some((s) => s.chiave === scheda.value)) {
            scheda.value = schede.value[0]?.chiave ?? 'cantiere';
        }
    } catch (e) {
        alert(e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvandoModuli.value = false;
    }
}

const scheda = ref('cantiere');

/**
 * Lasciare la linguetta dei disegni smonta la tavola aperta senza passare
 * dal router: gli appunti non salvati si chiedono qui (vedi `uscitaTavola`).
 */
async function cambiaScheda(chiave) {
    if (scheda.value === 'disegni' && chiave !== 'disegni' && !(await puoUscire())) return;

    scheda.value = chiave;
}

// Nella linguetta PSC e fascicolo, quale dei due documenti è aperto.
const pianoAperto = ref('psc');

/**
 * Dalla ricerca globale si può arrivare su questa stessa pagina — un altro
 * verbale dello stesso cantiere — e allora non c'è un nuovo montaggio che
 * legga la linguetta dall'indirizzo: la si segue da qui.
 */
watch(() => route.query.scheda, (chiesta) => {
    if (chiesta && chiesta !== scheda.value && schede.value.some((s) => s.chiave === chiesta)) {
        scheda.value = String(chiesta);
    }
});

/**
 * Il verbale chiesto, una volta aperto, esce dall'indirizzo: ricaricando la
 * pagina dopo averlo chiuso non deve riaprirsi da solo.
 */
function dimenticaVerbaleChiesto() {
    if (route.query.verbale === undefined) return;

    const { verbale, ...resto } = route.query;
    router.replace({ query: resto });
}

// La linguetta aperta sta nell'indirizzo: ricaricando si torna dov'eri, e un
// collegamento a una scheda precisa funziona. `replace` e non `push`, perché
// cambiare linguetta non è una navigazione da ripercorrere col tasto indietro.
watch(scheda, (valore) => {
    if (valore && route.query.scheda !== valore) {
        router.replace({ query: { ...route.query, scheda: valore } });
    }

    // Tornando qui dalla pianificazione l'importo dei lavori può essere
    // cambiato — è lì che si danno i prezzi alle lavorazioni — e un totale
    // vecchio è peggio di nessun totale. Una chiamata sola, e solo quando si
    // riapre la linguetta che lo mostra.
    if (valore === 'cantiere' && importi.value) {
        loadPreventivi();
    }
});

// Eliminazione del cantiere: modale a sé perché è l'unica azione
// dell'applicazione che distrugge irreversibilmente anche il lavoro altrui.
const eliminazione = ref(false);
const confermaNome = ref('');
const eliminando = ref(false);

const puoEliminare = computed(() => cantiere.value?.permessi?.eliminare === true);
// Il nome digitato deve corrispondere: su un'azione irreversibile che porta via
// verbali e pianificazione di tutti, un clic distratto non deve bastare.
const confermaValida = computed(
    () => confermaNome.value.trim() === (cantiere.value?.nome ?? '').trim()
);

async function archiviaCantiere() {
    if (!confirm(`Archiviare «${cantiere.value.nome}»? Sparirà dagli elenchi correnti, anche per chi lo condivide, ma non viene eliminato: documenti, verbali e pianificazione restano, e lo ritrovi nell'Archivio.`)) return;

    await api.post(`/cantieri/${props.id}/archivia`);
    router.push({ name: 'cantieri' });
}

async function eliminaCantiere() {
    if (!confermaValida.value) return;

    eliminando.value = true;

    try {
        await api.delete(`/cantieri/${props.id}`);
        router.push({ name: 'cantieri' });
    } catch (e) {
        alert(e.response?.data?.message || 'Eliminazione non riuscita.');
        eliminando.value = false;
    }
}

/** Chi è associato al cantiere, dall'anagrafica e non dalla checklist. */
const impreseAssociate = computed(() => cantiere.value?.imprese ?? []);
const artigianiAssociate = computed(() => cantiere.value?.artigiani ?? []);
const tecniciAssociati = computed(() => cantiere.value?.tecnici ?? []);

/**
 * Chi ricopre una figura ufficiale, per id del tecnico.
 *
 * Si ricava dai dati del cantiere e non dalla descrizione dell'associazione: la
 * descrizione è una nota libera che si può cambiare, la figura è una scelta che
 * sta scritta sulla scheda. Ricavandola, le due non possono smentirsi.
 */
const figureDelCantiere = computed(() => {
    const mappa = {};

    for (const [campo, etichetta] of [
        ['direttore_lavori_tecnico_id', 'direttore lavori'],
        ['csp_tecnico_id', 'CSP'],
        ['cse_tecnico_id', 'CSE'],
        ['rup_tecnico_id', 'RUP'],
    ]) {
        const id = cantiere.value?.[campo];
        if (id) (mappa[id] ??= []).push(etichetta);
    }

    return mappa;
});

/** Le cariche ufficiali di un tecnico su questo cantiere. */
function caricheDi(t) {
    return figureDelCantiere.value[t.id] ?? [];
}

const stessaCosa = (a, b) => String(a ?? '').trim().toLowerCase() === String(b ?? '').trim().toLowerCase();

/**
 * L'incarico e la nota si mostrano solo se aggiungono qualcosa.
 *
 * Il CSE di un cantiere ha «CSE» come carica, e quasi sempre anche come
 * incarico in anagrafica e come nota dell'associazione — perché ce l'ha scritto
 * il programma quando è stato scelto. Mostrarli tutti e tre vorrebbe dire
 * scrivere «CSE CSE CSE» accanto a un nome.
 */
function mostraRuolo(t) {
    return t.ruolo && !caricheDi(t).some((f) => stessaCosa(f, t.ruolo));
}

function mostraDescrizione(t) {
    const nota = t.pivot?.descrizione;

    return nota && !stessaCosa(nota, t.ruolo) && !caricheDi(t).some((f) => stessaCosa(f, nota));
}

// Anagrafiche disponibili per l'associazione
const impreseDisponibili = ref([]);
const artigianiDisponibili = ref([]);
const tecniciDisponibili = ref([]);
/**
 * Tavolozza da cui proporre il colore di una nuova associazione.
 *
 * Tinte distanti fra loro: il colore serve a distinguere le barre del Gantt, e
 * due sfumature vicine non distinguono niente. La proposta è il primo colore
 * non ancora usato su questo cantiere, così aggiungendo imprese di seguito non
 * si ottengono tre volte lo stesso.
 */
const TAVOLOZZA = [
    '#c0392b', '#2980b9', '#27ae60', '#e67e22', '#8e44ad',
    '#16a085', '#d35400', '#2c3e50', '#c2185b', '#7f8c8d',
];

const nuovaImpresa = ref({ impresa_id: '', ruolo: 'esecutrice', descrizione: '', colore: TAVOLOZZA[0] });
const nuovoArtigiano = ref({ artigiano_id: '', descrizione: '', colore: TAVOLOZZA[1] });
const nuovoTecnico = ref({ tecnico_id: '', descrizione: '', colore: TAVOLOZZA[2] });

/**
 * Le tre anagrafiche nella forma che vuole la scelta con autocompletamento.
 *
 * `cerca` porta dentro quello con cui una voce si nomina a voce oltre al nome:
 * le mansioni di un artigiano, l'incarico e lo studio di un tecnico, il comune e
 * la partita IVA di un'impresa. «Elettricista» trova l'artigiano anche se il
 * nome non lo si ricorda.
 */
const vociImprese = computed(() => impreseDisponibili.value.map((i) => ({
    id: i.id,
    etichetta: i.ragione_sociale,
    dettaglio: [i.comune, (i.mansioni ?? []).map((m) => m.nome).join(', ')].filter(Boolean).join(' · '),
    cerca: [i.comune, i.partita_iva, ...(i.mansioni ?? []).map((m) => m.nome)].filter(Boolean).join(' '),
})));

const vociArtigiani = computed(() => artigianiDisponibili.value.map((a) => ({
    id: a.id,
    etichetta: `${a.cognome} ${a.nome}`.trim(),
    dettaglio: [a.ragione_sociale, (a.mansioni ?? []).map((m) => m.nome).join(', ')].filter(Boolean).join(' · '),
    cerca: [a.nome, a.ragione_sociale, a.comune, ...(a.mansioni ?? []).map((m) => m.nome)].filter(Boolean).join(' '),
})));

const vociTecnici = computed(() => tecniciDisponibili.value.map((t) => ({
    id: t.id,
    etichetta: `${t.cognome} ${t.nome}`.trim(),
    dettaglio: [t.titolo, t.ruolo, t.studio].filter(Boolean).join(' · '),
    cerca: [t.titolo, t.nome, t.ruolo, t.studio].filter(Boolean).join(' '),
})));

/**
 * Le stesse voci, tutte insieme, per i contatti utili: lì l'anagrafica si
 * sceglie fra le tre senza doverlo dire prima, perché chi cerca un numero ha in
 * mente un nome e non la tabella in cui sta. L'id porta il tipo con sé.
 */
const vociContatti = computed(() => [
    ...vociImprese.value.map((v) => ({ ...v, id: `impresa:${v.id}`, dettaglio: ['impresa', v.dettaglio].filter(Boolean).join(' · ') })),
    ...vociArtigiani.value.map((v) => ({ ...v, id: `artigiano:${v.id}`, dettaglio: ['artigiano', v.dettaglio].filter(Boolean).join(' · ') })),
    ...vociTecnici.value.map((v) => ({ ...v, id: `tecnico:${v.id}`, dettaglio: ['tecnico', v.dettaglio].filter(Boolean).join(' · ') })),
]);

// Se l'ultima ricerca in ciascuna scelta non ha trovato niente: comanda la nota
// che rimanda all'anagrafica.
const impresaNonTrovata = ref(false);
const artigianoNonTrovato = ref(false);
const tecnicoNonTrovato = ref(false);

/** Colore effettivo di un'associazione: quello del cantiere, o l'anagrafica. */
function coloreDi(riga) {
    return riga.pivot?.colore || riga.colore || '#7a8794';
}

const coloriInUso = computed(() => [
    ...impreseAssociate.value.map(coloreDi),
    ...artigianiAssociate.value.map(coloreDi),
    ...tecniciAssociati.value.map(coloreDi),
]);

function coloreProposto() {
    return TAVOLOZZA.find((c) => !coloriInUso.value.includes(c)) ?? TAVOLOZZA[0];
}

/** Salva il colore di una singola associazione, senza toccare la descrizione. */
async function salvaColore(risorsa, riga, valore) {
    try {
        await api.put(`/cantieri/${props.id}/${risorsa}/${riga.id}`, { colore: valore });
        riga.pivot = { ...(riga.pivot ?? {}), colore: valore };
    } catch (e) {
        alert(e.response?.data?.message || 'Colore non salvato.');
        await loadCantiere();
    }
}

// Modale upload (documento tipizzato della checklist)
const upload = ref(null); // { documentable_type, documentable_id, document_type_id, nome }
const uploadForm = ref({ file: null, data_scadenza: '', note: '' });
const uploading = ref(false);

// Modale allegato libero (senza tipo predefinito)
const allegato = ref(null); // { documentable_type, documentable_id, label }
const allegatoForm = ref({ titolo: '', file: null, data_scadenza: '', note: '' });
const salvandoAllegato = ref(false);

/**
 * Il cantiere in quanto anagrafica condivisa: nome, stato, imprese e artigiani
 * associati. Non dipende da nessun modulo, ed è ciò che tiene in piedi la
 * pagina anche per chi ha solo la pianificazione.
 */
async function loadCantiere() {
    cantiere.value = (await api.get(`/cantieri/${props.id}`)).data;
}

/**
 * La checklist documentale è del modulo sicurezza, e il modulo dev'essere in
 * uso **su questo cantiere**: guardare solo i moduli dell'utente non basta,
 * perché il proprietario può averlo spento qui.
 *
 * Il 403 viene comunque assorbito: fra il caricamento e il clic qualcuno può
 * aver cambiato la scelta, e in quel caso «non c'è» è la risposta giusta, non
 * un errore da mostrare.
 */
async function loadChecklist() {
    if (!usa('sicurezza')) {
        checklist.value = null;
        return;
    }

    checklist.value = await senzaVeto(api.get(`/cantieri/${props.id}/checklist`));
}

/**
 * Esegue una richiesta che dipende da un modulo, trattando il 403 come
 * «questa parte non è in uso qui» invece che come un guasto. Senza, un solo
 * 403 farebbe fallire l'intero caricamento della pagina.
 */
async function senzaVeto(promessa) {
    try {
        return (await promessa).data;
    } catch (e) {
        if (e.response?.status === 403) return null;
        throw e;
    }
}

/** Ricarica ciò che cambia quando si associa o si toglie un'anagrafica. */
async function ricarica() {
    // In sequenza: la checklist può partire solo dopo aver saputo quali moduli
    // usa il cantiere.
    await loadCantiere();
    await loadChecklist();
}

/** Tutto ciò che dipende dai moduli scelti per questo cantiere. */
async function caricaDipendentiDaiModuli() {
    await loadChecklist();
}

async function loadAnagrafiche() {
    impreseDisponibili.value = (await api.get('/imprese')).data;
    artigianiDisponibili.value = (await api.get('/artigiani')).data;
    tecniciDisponibili.value = (await api.get('/tecnici')).data;
}

// --- Esportazione ------------------------------------------------------

const esportando = ref(false);

/**
 * Scarica il cantiere intero come ZIP.
 *
 * Passa da axios e non da un semplice link perché la rotta è autenticata con
 * un token in un'intestazione: un `<a href>` partirebbe senza, e si prenderebbe
 * un 401. Il prezzo è che l'archivio si carica in memoria prima di finire su
 * disco, ed è il motivo per cui il pulsante dice che ci può volere un momento.
 */
async function esportaCantiere() {
    esportando.value = true;

    try {
        const risposta = await api.get(`/cantieri/${props.id}/esporta`, { responseType: 'blob' });

        // Il nome del file lo decide il server: è lì che si sa cosa c'è dentro.
        const intestazione = risposta.headers['content-disposition'] ?? '';
        const trovato = /filename[^;=\n]*=(?:UTF-8'')?"?([^";\n]*)"?/i.exec(intestazione);
        const nome = trovato ? decodeURIComponent(trovato[1]) : 'cantiere.zip';

        const url = URL.createObjectURL(risposta.data);
        const a = document.createElement('a');
        a.href = url;
        a.download = nome;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    } catch (e) {
        // Chiesta come blob, anche la risposta d'errore arriva come blob: il
        // messaggio (per esempio quello del freno sulle esportazioni) va
        // tirato fuori a mano.
        let messaggio = e.response?.data?.message;
        if (!messaggio && e.response?.data instanceof Blob) {
            try {
                messaggio = JSON.parse(await e.response.data.text()).message;
            } catch {
                // non era JSON: resta il messaggio generico
            }
        }
        alert(messaggio || 'Esportazione non riuscita.');
    } finally {
        esportando.value = false;
    }
}

// --- Pratiche edilizie ---------------------------------------------------
//
// Il fascicolo amministrativo del cantiere: i titoli con cui i lavori sono
// autorizzati. Sta nella scheda generale e non in un modulo perché riguarda il
// cantiere in quanto tale, come le note.

const pratiche = ref([]);
const pratica = ref(null);          // quella aperta nel modulo, nuova o esistente
const salvandoPratica = ref(false);

/**
 * I titoli che ricorrono, come suggerimenti e non come vincolo.
 *
 * È una `datalist`: chi scrive «CILA» la trova al primo tasto, chi ha bisogno
 * di una sigla che qui non c'è la scrive comunque. Un menu chiuso avrebbe
 * costretto a una modifica del codice a ogni variante locale, e le
 * denominazioni cambiano da regione a regione.
 */
const TIPI_PRATICA = [
    'CILA',
    'CILAS',
    'SCIA',
    'SCIA alternativa al permesso di costruire',
    'Permesso di costruire',
    'Permesso di costruire in deroga',
    'CIL',
    'Comunicazione di inizio lavori',
    'Comunicazione di fine lavori',
    'Variante',
    'Autorizzazione paesaggistica',
    'Autorizzazione sismica',
    'Deposito sismico',
    'Denuncia opere in cemento armato',
    'Segnalazione certificata di agibilità',
    'Aggiornamento catastale',
];

/**
 * I giorni dopo cui una pratica diventa efficace, proposti quando si sceglie
 * il tipo. Solo dove il termine è lo stesso dappertutto: per il resto il campo
 * resta vuoto e lo riempie chi conosce il proprio ufficio.
 */
const GIORNI_EFFICACIA_DI_SERIE = {
    'SCIA alternativa al permesso di costruire': 30,
};

function propostaGiorni() {
    const proposta = GIORNI_EFFICACIA_DI_SERIE[pratica.value?.tipo?.trim()];
    if (proposta !== undefined && (pratica.value.giorni_efficacia === null || pratica.value.giorni_efficacia === '')) {
        pratica.value.giorni_efficacia = proposta;
    }
}

function aggiungiInterruzione() {
    pratica.value.interruzioni.push({
        richiesta_il: new Date().toISOString().slice(0, 10),
        termine_il: '',
        integrata_il: '',
        nota: '',
    });
}

/** Come lo stato calcolato dal server si dice in una riga dell'elenco. */
function statoPratica(p) {
    switch (p.stato) {
        case 'in_attesa': return { classe: 'attesa', testo: `efficace dal ${fmtData(p.data_efficacia)}` };
        case 'efficace': return { classe: 'efficace', testo: `efficace dal ${fmtData(p.data_efficacia)}` };
        case 'interrotta': return {
            classe: 'interrotta',
            testo: p.integrare_entro ? `interrotta: integrare entro il ${fmtData(p.integrare_entro)}` : 'interrotta per integrazioni',
        };
        case 'decaduta': return { classe: 'decaduta', testo: `decaduta: integrazione non fatta entro il ${fmtData(p.integrare_entro)}` };
        default: return null;
    }
}

const errorePratica = ref('');

async function loadPratiche() {
    pratiche.value = (await api.get(`/cantieri/${props.id}/pratiche`)).data;
}

/** L'ordine del server, da rifare in locale quando si cambia una data. */
function ordinaPratiche() {
    pratiche.value.sort((a, b) => (a.data === b.data ? a.id - b.id : a.data < b.data ? -1 : 1));
}

function apriNuovaPratica() {
    pratica.value = {
        tipo: '',
        // Oggi come primo tentativo: la pratica si registra quasi sempre il
        // giorno in cui la si deposita, e correggere una data è più veloce che
        // sceglierla da zero.
        data: new Date().toISOString().slice(0, 10),
        // Spenta di serie: la maggior parte delle pratiche sono adempimenti
        // d'ufficio, e accenderle tutte riempirebbe il diagramma di rombi
        // nascondendo le lavorazioni, che sono il motivo per cui lo si guarda.
        mostra_nel_gantt: false,
        giorni_efficacia: null,
        interruzioni: [],
        protocollo_comune: '',
        protocollo_suap: '',
        descrizione: '',
    };
    errorePratica.value = '';
}

function apriPratica(p) {
    // Copia e non riferimento: annullando il modulo, le modifiche a metà non
    // devono restare nella riga dell'elenco. Le interruzioni una per una,
    // perché sono oggetti anche loro.
    pratica.value = {
        ...p,
        interruzioni: (p.interruzioni ?? []).map((i) => ({
            richiesta_il: i.richiesta_il, termine_il: i.termine_il ?? '', integrata_il: i.integrata_il ?? '', nota: i.nota ?? '',
        })),
    };
    errorePratica.value = '';
}

const praticaValida = computed(
    () => !!pratica.value?.tipo?.trim() && !!pratica.value?.data
);

async function salvaPratica() {
    if (!praticaValida.value || salvandoPratica.value) return;

    salvandoPratica.value = true;

    try {
        const corpo = {
            tipo: pratica.value.tipo,
            data: pratica.value.data,
            mostra_nel_gantt: !!pratica.value.mostra_nel_gantt,
            protocollo_comune: pratica.value.protocollo_comune || null,
            protocollo_suap: pratica.value.protocollo_suap || null,
            descrizione: pratica.value.descrizione || null,
            giorni_efficacia: pratica.value.giorni_efficacia === '' || pratica.value.giorni_efficacia === null
                ? null : Number(pratica.value.giorni_efficacia),
            interruzioni: pratica.value.interruzioni.map((i) => ({
                richiesta_il: i.richiesta_il,
                termine_il: i.termine_il || null,
                integrata_il: i.integrata_il || null,
                nota: i.nota || null,
            })),
        };
        errorePratica.value = '';

        if (pratica.value.id) {
            const { data } = await api.put(`/cantieri/${props.id}/pratiche/${pratica.value.id}`, corpo);
            const i = pratiche.value.findIndex((x) => x.id === data.id);
            if (i !== -1) pratiche.value[i] = data;
        } else {
            const { data } = await api.post(`/cantieri/${props.id}/pratiche`, corpo);
            pratiche.value.push(data);
        }

        ordinaPratiche();
        pratica.value = null;
    } catch (e) {
        const errs = e.response?.data?.errors;
        errorePratica.value = errs ? [...new Set(Object.values(errs).flat())].join(' ') : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvandoPratica.value = false;
    }
}

async function eliminaPratica(p) {
    if (!confirm(`Eliminare la pratica «${p.tipo}» del ${fmtData(p.data)}?`)) return;

    await api.delete(`/cantieri/${props.id}/pratiche/${p.id}`);
    pratiche.value = pratiche.value.filter((x) => x.id !== p.id);
}

// --- Preventivi a forfait ------------------------------------------------
//
// L'altro modo di dare un prezzo ai lavori. Un forfait è una cifra pattuita con
// un'impresa o un artigiano per un pacchetto di lavorazioni: da lì in poi quelle
// lavorazioni non hanno un prezzo proprio, sono dentro quella cifra.
//
// Sta nella scheda generale come le pratiche: l'accordo economico è del
// cantiere, e si legge anche senza il modulo pianificazione.

const preventivi = ref([]);
const preventivo = ref(null);       // quello aperto nel modulo, nuovo o esistente
const salvandoPreventivo = ref(false);
// Forfait, lavorazioni a prezzo proprio e totale: arriva calcolato dal server,
// perché mette insieme i preventivi e le lavorazioni di tutti i diagrammi.
const importi = ref(null);

/** Chi può fare un preventivo: le imprese e gli artigiani di questo cantiere. */
const fornitori = computed(() => [
    ...impreseAssociate.value.map((i) => ({
        chiave: `impresa:${i.id}`, nome: i.ragione_sociale,
    })),
    ...artigianiAssociate.value.map((a) => ({
        chiave: `artigiano:${a.id}`, nome: `${a.nominativo} (artigiano)`,
    })),
]);

async function loadPreventivi() {
    // Spenta la gestione economica il server risponde 403, ed è giusto: qui non
    // si chiede nemmeno, o ogni apertura della scheda lascerebbe un errore
    // rosso in console per una funzione che qualcuno ha scelto di non usare.
    if (!conEconomia.value) {
        preventivi.value = [];

        return;
    }

    const { data } = await api.get(`/cantieri/${props.id}/preventivi`);

    preventivi.value = data.preventivi;
    importi.value = data.riepilogo;
}

function apriNuovoPreventivo() {
    preventivo.value = {
        oggetto: '',
        importo: '',
        // Un solo fornitore in elenco è già la risposta: proporlo evita una
        // scelta che non è una scelta.
        fornitore: fornitori.value.length === 1 ? fornitori.value[0].chiave : '',
        riferimento: '',
        data: new Date().toISOString().slice(0, 10),
        note: '',
    };
}

function apriPreventivo(p) {
    // Copia e non riferimento: annullando il modulo, le modifiche a metà non
    // devono restare nella riga dell'elenco.
    preventivo.value = {
        ...p,
        fornitore: `${p.fornitore.tipo}:${p.fornitore.id}`,
    };
}

const preventivoValido = computed(() => (
    !!preventivo.value?.oggetto?.trim()
    && !!preventivo.value?.fornitore
    && Number(preventivo.value?.importo) > 0
));

async function salvaPreventivo() {
    if (!preventivoValido.value || salvandoPreventivo.value) return;

    salvandoPreventivo.value = true;

    try {
        const [tipo, id] = preventivo.value.fornitore.split(':');

        const corpo = {
            oggetto: preventivo.value.oggetto,
            importo: Number(preventivo.value.importo),
            fornitore_type: tipo,
            fornitore_id: Number(id),
            riferimento: preventivo.value.riferimento || null,
            data: preventivo.value.data || null,
            note: preventivo.value.note || null,
        };

        const { data } = preventivo.value.id
            ? await api.put(`/cantieri/${props.id}/preventivi/${preventivo.value.id}`, corpo)
            : await api.post(`/cantieri/${props.id}/preventivi`, corpo);

        if (preventivo.value.id) {
            const i = preventivi.value.findIndex((x) => x.id === data.preventivo.id);
            if (i !== -1) preventivi.value[i] = data.preventivo;
        } else {
            preventivi.value.unshift(data.preventivo);
        }

        // Il riepilogo torna con la risposta: ricalcolarlo qui vorrebbe dire
        // riscrivere nel browser una regola che sta già sul server, e le due
        // finirebbero prima o poi per non dire più la stessa cosa.
        importi.value = data.riepilogo;
        preventivo.value = null;
    } catch (e) {
        alert(
            Object.values(e.response?.data?.errors ?? {}).flat().join(' ')
            || e.response?.data?.message
            || 'Salvataggio non riuscito.'
        );
    } finally {
        salvandoPreventivo.value = false;
    }
}

async function eliminaPreventivo(p) {
    // Le lavorazioni collegate non spariscono: perdono il prezzo. Dirlo prima
    // evita di scoprirlo guardando un totale che è calato senza motivo.
    const avvertenza = p.lavorazioni
        ? ` ${p.lavorazioni} ${p.lavorazioni === 1 ? 'lavorazione resterà' : 'lavorazioni resteranno'} senza importo.`
        : '';

    if (!confirm(`Eliminare il preventivo «${p.oggetto}»?${avvertenza}`)) return;

    const { data } = await api.delete(`/cantieri/${props.id}/preventivi/${p.id}`);

    preventivi.value = preventivi.value.filter((x) => x.id !== p.id);
    importi.value = data.riepilogo;
}

onMounted(async () => {
    // Il cantiere per primo: dice quali moduli sono in uso, e senza quella
    // risposta le chiamate dei moduli partirebbero alla cieca prendendosi un
    // 403 legittimo.
    await loadCantiere();
    await Promise.all([
        caricaDipendentiDaiModuli(), loadAnagrafiche(), loadPratiche(), loadPreventivi(),
    ]);

    loading.value = false;

    // La linguetta chiesta nell'indirizzo ha la precedenza: è così che
    // funzionano i collegamenti diretti, compresi quelli della ricerca globale.
    const chiesta = String(route.query.scheda ?? '');

    if (schede.value.some((s) => s.chiave === chiesta)) {
        scheda.value = chiesta;
        return;
    }

    // Altrimenti si apre sempre sul cantiere: è l'unica linguetta che c'è
    // comunque, ed è il contesto da cui si decide dove andare. Aprire su un
    // modulo darebbe per scontato quale interessi, e cambierebbe da cantiere a
    // cantiere a seconda di quali sono attivi.
    scheda.value = 'cantiere';
});

async function associaImpresa() {
    if (!nuovaImpresa.value.impresa_id) return;
    await api.post(`/cantieri/${props.id}/imprese`, nuovaImpresa.value);
    nuovaImpresa.value = { impresa_id: '', ruolo: 'esecutrice', descrizione: '', colore: coloreProposto() };
    await ricarica();
}

async function rimuoviImpresa(impresaId) {
    if (!confirm('Rimuovere l\'impresa da questo cantiere? I documenti collegati verranno eliminati.')) return;
    await api.delete(`/cantieri/${props.id}/imprese/${impresaId}`);
    await ricarica();
}

async function associaArtigiano() {
    if (!nuovoArtigiano.value.artigiano_id) return;
    await api.post(`/cantieri/${props.id}/artigiani`, nuovoArtigiano.value);
    nuovoArtigiano.value = { artigiano_id: '', descrizione: '', colore: coloreProposto() };
    await ricarica();
}

async function rimuoviArtigiano(artigianoId) {
    if (!confirm('Rimuovere l\'artigiano da questo cantiere? I documenti collegati verranno eliminati.')) return;
    await api.delete(`/cantieri/${props.id}/artigiani/${artigianoId}`);
    await ricarica();
}

async function associaTecnico() {
    if (!nuovoTecnico.value.tecnico_id) return;
    await api.post(`/cantieri/${props.id}/tecnici`, nuovoTecnico.value);
    nuovoTecnico.value = { tecnico_id: '', descrizione: '', colore: coloreProposto() };
    await ricarica();
}

/**
 * Togliere un tecnico non tocca nessun documento, al contrario delle altre due
 * anagrafiche: i tecnici non ne portano. Le lavorazioni che gli erano assegnate
 * restano dove sono, e quella è la ragione dell'avviso.
 */
async function rimuoviTecnico(tecnicoId) {
    if (!confirm('Rimuovere il tecnico da questo cantiere? Le lavorazioni che gli sono assegnate restano, ma senza di lui.')) return;
    await api.delete(`/cantieri/${props.id}/tecnici/${tecnicoId}`);
    await ricarica();
}

// Sottotitolo (descrizione breve) di impresa/artigiano nel cantiere — modifica inline
const editDescr = ref(null);   // chiave "tipo:id" della sezione in modifica
const descrValue = ref('');

function chiaveSezione(sezione) { return `${sezione.tipo}:${sezione.entita.id}`; }
function iniziaDescr(sezione) {
    editDescr.value = chiaveSezione(sezione);
    descrValue.value = sezione.entita.descrizione || '';
}
function annullaDescr() { editDescr.value = null; }
/**
 * Accende e spegne un'impresa (o un artigiano) su questo cantiere.
 *
 * La spunta cambia subito e la checklist si ricarica dopo: aspettare il giro
 * completo per vedere la casella muoversi fa premere due volte, e la seconda
 * pressione rimette le cose com'erano. Il riepilogo in testa alla pagina è
 * l'altra metà della risposta, e quello arriva col ricarico.
 */
async function commutaAttivo(sezione) {
    const risorsa = sezione.tipo === 'impresa' ? 'imprese' : 'artigiani';
    const nuovo = !sezione.attivo;

    sezione.attivo = nuovo;

    try {
        await api.put(`/cantieri/${props.id}/${risorsa}/${sezione.entita.id}`, { attivo: nuovo });
        await loadChecklist();
    } catch {
        sezione.attivo = !nuovo;
        alert('Non sono riuscito a cambiare la spunta.');
    }
}

async function salvaDescr(sezione) {
    const risorsa = sezione.tipo === 'impresa' ? 'imprese' : 'artigiani';
    try {
        await api.put(`/cantieri/${props.id}/${risorsa}/${sezione.entita.id}`, { descrizione: descrValue.value.trim() || null });
        editDescr.value = null;
        await loadChecklist();
    } catch {
        alert('Aggiornamento della descrizione non riuscito.');
    }
}

function apriUpload(sezione, casella) {
    upload.value = {
        documentable_type: sezione.tipo,
        documentable_id: sezione.entita.id,
        document_type_id: casella.document_type.id,
        nome: casella.document_type.nome,
    };
    uploadForm.value = { file: null, data_scadenza: '', note: '' };
}

function onFile(e) {
    uploadForm.value.file = e.target.files[0];
}

async function salvaUpload() {
    if (!uploadForm.value.file) return;
    uploading.value = true;
    try {
        const fd = new FormData();
        fd.append('document_type_id', upload.value.document_type_id);
        fd.append('documentable_type', upload.value.documentable_type);
        fd.append('documentable_id', upload.value.documentable_id);
        fd.append('cantiere_id', props.id);
        fd.append('file', uploadForm.value.file);
        if (uploadForm.value.data_scadenza) fd.append('data_scadenza', uploadForm.value.data_scadenza);
        if (uploadForm.value.note) fd.append('note', uploadForm.value.note);
        await api.post('/documents', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        upload.value = null;
        await loadChecklist();
    } finally {
        uploading.value = false;
    }
}

// --- La mail che chiede i documenti scaduti o in scadenza ----------------

/**
 * Se a questa impresa o artigiano c'è qualcosa da chiedere: un documento
 * obbligatorio mancante, scaduto o in scadenza, fra quelli della checklist o
 * fra gli allegati con una data. Chi è spento non ne ha — le sue scadenze
 * hanno smesso di contare.
 */
function daSollecitare(sezione) {
    if (sezione.tipo === 'cantiere' || sezione.attivo === false) return false;

    return sezione.documenti.some((c) => ['mancante', 'scaduto', 'in_scadenza'].includes(c.stato))
        || (sezione.allegati ?? []).some((a) => a.scaduto || a.in_scadenza);
}

/**
 * L'anteprima: il testo dello studio composto con i dati veri, da rileggere e
 * ritoccare. Niente parte finché non si preme «Invia».
 */
const sollecito = ref(null);   // { sezione, dati, scelti, oggetto, corpo, inviando, errore }

async function apriSollecito(sezione) {
    sollecito.value = { sezione, dati: null, scelti: [], oggetto: '', corpo: '', inviando: false, errore: null };

    try {
        const { data } = await api.get(`/cantieri/${props.id}/sollecito-documenti/${sezione.tipo}/${sezione.entita.id}`);
        // Spuntati in partenza gli indirizzi di chi deve i documenti, come per
        // i verbali: chi non ha una scelta li riceve tutti. Tecnici e
        // committenti sono proposti, e si spuntano se servono.
        const scelti = data.destinatari.filter((g) => g.spuntato).flatMap((g) => g.indirizzi);
        Object.assign(sollecito.value, { dati: data, scelti, oggetto: data.oggetto, corpo: data.corpo });
    } catch (e) {
        sollecito.value.errore = e.response?.data?.message || 'Non riesco a preparare la mail.';
    }
}

const destinatariSollecito = computed(() => sollecito.value?.scelti ?? []);

async function inviaSollecito() {
    const s = sollecito.value;
    s.inviando = true;
    s.errore = null;

    try {
        const { data } = await api.post(`/cantieri/${props.id}/sollecito-documenti/${s.sezione.tipo}/${s.sezione.entita.id}`, {
            destinatari: destinatariSollecito.value,
            oggetto: s.oggetto,
            corpo: s.corpo,
        });
        sollecito.value = null;
        alert(data.message);
    } catch (e) {
        const errori = e.response?.data?.errors;
        s.errore = (errori && Object.values(errori)[0]?.[0]) || e.response?.data?.message || 'Invio non riuscito.';
    } finally {
        s.inviando = false;
    }
}

function apriAllegato(sezione) {
    allegato.value = {
        documentable_type: sezione.tipo,
        documentable_id: sezione.entita.id,
        label: sezione.entita.label,
    };
    allegatoForm.value = { titolo: '', file: null, data_scadenza: '', note: '' };
}

function onFileAllegato(e) {
    allegatoForm.value.file = e.target.files[0];
}

async function salvaAllegato() {
    if (!allegatoForm.value.file || !allegatoForm.value.titolo) return;
    salvandoAllegato.value = true;
    try {
        const fd = new FormData();
        fd.append('titolo', allegatoForm.value.titolo);
        fd.append('documentable_type', allegato.value.documentable_type);
        fd.append('documentable_id', allegato.value.documentable_id);
        fd.append('cantiere_id', props.id);
        fd.append('file', allegatoForm.value.file);
        if (allegatoForm.value.data_scadenza) fd.append('data_scadenza', allegatoForm.value.data_scadenza);
        if (allegatoForm.value.note) fd.append('note', allegatoForm.value.note);
        await api.post('/documents', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        allegato.value = null;
        await loadChecklist();
    } finally {
        salvandoAllegato.value = false;
    }
}

async function scaricaDocumento(docId, nomeFile) {
    const res = await api.get(`/documents/${docId}/download`, { responseType: 'blob' });
    const url = window.URL.createObjectURL(res.data);
    const a = document.createElement('a');
    a.href = url;
    a.download = nomeFile || 'documento';
    a.click();
    window.URL.revokeObjectURL(url);
}

async function eliminaDocumento(docId) {
    if (!confirm('Eliminare questo documento?')) return;
    await api.delete(`/documents/${docId}`);
    await loadChecklist();
}

// Modifica inline della scadenza di un documento (click sulla data o sul trattino)
const editScad = ref(null);   // id del documento in modifica
const scadValue = ref('');

function iniziaScad(doc) {
    if (!puoSicurezza.value) return;
    editScad.value = doc.id;
    scadValue.value = doc.data_scadenza ? doc.data_scadenza.slice(0, 10) : '';
}
function annullaScad() { editScad.value = null; }
async function salvaScad(doc) {
    try {
        await api.put(`/documents/${doc.id}`, { data_scadenza: scadValue.value || null });
        editScad.value = null;
        await loadChecklist();
    } catch {
        alert('Aggiornamento della scadenza non riuscito.');
    }
}

const ruoloLabels = { affidataria: 'Affidataria', esecutrice: 'Esecutrice', subappaltatrice: 'Subappaltatrice', altro: 'Altro' };

// ---- Modifica dati del cantiere (inclusi contatti committente / DL) ----
const modificaCantiere = ref(null); // form di modifica, null = chiuso
const salvandoCantiere = ref(false);
const erroreModificaCantiere = ref('');

async function apriModificaCantiere() {
    // Carica il cantiere completo (i campi email non sono nel payload pubblico).
    const { data: c } = await api.get(`/cantieri/${props.id}`);
    modificaCantiere.value = {
        nome: c.nome, codice: c.codice, indirizzo: c.indirizzo, comune: c.comune,
        latitudine: c.latitudine, longitudine: c.longitudine,
        committente: c.committente, committente_email: c.committente_email,
        // Le tre figure sono persone dell'anagrafica: quello che viaggia è
        // il loro id. Nome ed email arrivano ancora dalla risposta, ma di
        // sola lettura — si cambiano scegliendo un altro tecnico.
        direttore_lavori_tecnico_id: c.direttore_lavori_tecnico_id,
        csp_tecnico_id: c.csp_tecnico_id,
        cse_tecnico_id: c.cse_tecnico_id,
        lavoro_pubblico: !!c.lavoro_pubblico,
        rup_tecnico_id: c.rup_tecnico_id,
        descrizione: c.descrizione,
        data_inizio: c.data_inizio ? c.data_inizio.slice(0, 10) : '',
        data_fine_presunta: c.data_fine_presunta ? c.data_fine_presunta.slice(0, 10) : '',
        stato: c.stato,
    };
}

// ---- La foto del cantiere ----
const caricandoFoto = ref(false);
const erroreFoto = ref('');

async function caricaFotoCantiere(evento) {
    const file = evento.target.files?.[0];
    // Svuotato subito: senza, scegliere di nuovo lo stesso file non farebbe
    // partire niente.
    evento.target.value = '';

    if (!file) return;

    caricandoFoto.value = true;
    erroreFoto.value = '';

    try {
        const dati = new FormData();
        // Il server ne tiene un quadrato di 400 pixel: spedire i venti
        // megabyte dello scatto originale non serve a niente. Vedi `alleggerisci`.
        dati.append('foto', await alleggerisci(file));
        const { data } = await api.post(`/cantieri/${props.id}/foto`, dati);
        cantiere.value.foto_versione = data.foto_versione;
    } catch (e) {
        erroreFoto.value = e.response?.data?.errors?.foto?.[0] || e.response?.data?.message || 'Non sono riuscito a caricare la foto.';
    } finally {
        caricandoFoto.value = false;
    }
}

async function togliFotoCantiere() {
    if (!confirm('Togliere la foto del cantiere?')) return;

    caricandoFoto.value = true;
    erroreFoto.value = '';

    try {
        await api.delete(`/cantieri/${props.id}/foto`);
        cantiere.value.foto_versione = null;
    } catch (e) {
        erroreFoto.value = 'Non sono riuscito a togliere la foto.';
    } finally {
        caricandoFoto.value = false;
    }
}

async function salvaCantiere() {
    salvandoCantiere.value = true;
    erroreModificaCantiere.value = '';
    try {
        await api.put(`/cantieri/${props.id}`, modificaCantiere.value);
        modificaCantiere.value = null;
        // Ricarica intera e non solo la checklist: scegliere una figura la
        // associa al cantiere, e quell'associazione dev'essere già lì quando si
        // torna a guardare chi ci lavora.
        await ricarica();
    } catch (e) {
        erroreModificaCantiere.value = e.response?.data?.message || 'Le modifiche non sono state salvate.';
    } finally {
        salvandoCantiere.value = false;
    }
}


</script>

<template>
    <div v-if="loading" class="empty">Caricamento…</div>
    <div v-else-if="cantiere">
        <router-link :to="{ name: 'cantieri' }" class="muted">← Tutti i cantieri</router-link>
        <div class="toolbar" style="margin-top:8px;">
            <div>
                <h1>
                    {{ cantiere.nome }}
                    <StellinaPreferito :cantiere-id="cantiere.id" :nome="cantiere.nome" />
                </h1>
                <p class="subtitle" style="margin:0;">
                    Stato cantiere: <span class="pill">{{ cantiere.stato }}</span>
                    <span v-if="ospite" class="badge badge-arancione" style="margin-left:8px;"
                          :title="`Il cantiere è di ${cantiere.studio}: ci lavori da ospite, e vedi solo questo cantiere`">
                        Cantiere di {{ cantiere.studio }} · sei ospite
                    </span>
                </p>
            </div>
            <div style="display:flex; align-items:center; gap:10px;">
                <!-- Lo stato dei documenti lo legge chi li deve tenere in
                     regola, il CSP o il CSE: gli altri lo trovano comunque
                     nella scheda Sicurezza. -->
                <template v-if="checklist && cantiere.coordinato">
                    <span v-if="checklist.riepilogo.in_regola" class="badge badge-verde">Documentazione in regola</span>
                    <span v-else class="badge badge-rosso">{{ riassuntoGuai }}</span>
                    <!-- Le scadenze vicine stanno a parte e in arancione: il
                         cantiere resta in regola — quei documenti valgono
                         ancora — ma è adesso che si rinnovano. -->
                    <span v-if="checklist.riepilogo.in_scadenza" class="badge badge-arancione">
                        {{ conteggioStato(checklist.riepilogo.in_scadenza, 'in_scadenza') }}
                    </span>
                </template>
                <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="apriModificaCantiere">Modifica cantiere</button>
                <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="condividi = true">Condividi cantiere</button>
            </div>
        </div>

        <!-- Linguette: lo stesso cantiere visto dai moduli attivi.
             Con un modulo solo la barra sarebbe una scelta fittizia, quindi
             compare da due in su. -->
        <div v-if="schede.length > 1" class="linguette">
            <button
                v-for="s in schede"
                :key="s.chiave"
                class="linguetta"
                :class="{ attiva: scheda === s.chiave }"
                @click="cambiaScheda(s.chiave)"
            >{{ s.etichetta }}</button>
        </div>

        <!-- ====================== CANTIERE ====================== -->
        <!-- I dati del cantiere in chiaro: prima stavano solo dentro il modulo
             di modifica, e per rileggere l'indirizzo o il nome del direttore
             lavori bisognava aprire una finestra che si è lì per lì tentati di
             salvare. -->
        <div v-show="scheda === 'cantiere'">
            <div class="card">
                <div class="toolbar" style="margin-bottom:6px;">
                    <h3 style="margin:0;">Dati del cantiere</h3>
                    <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="apriModificaCantiere">Modifica</button>
                </div>

                <!-- La foto che fa riconoscere il cantiere nell'elenco: si
                     cambia da qui, dove si guardano i suoi dati. -->
                <div class="foto-cantiere">
                    <MiniaturaCantiere :cantiere-id="cantiere.id" :versione="cantiere.foto_versione" :nome="cantiere.nome" :dimensione="96" />
                    <div v-if="auth.canWrite" class="foto-cantiere-azioni">
                        <label class="btn btn-light btn-sm come-pulsante">
                            {{ caricandoFoto ? 'Carico…' : (cantiere.foto_versione ? 'Cambia foto' : '📷 Aggiungi una foto') }}
                            <input type="file" accept="image/*" class="nascosto" :disabled="caricandoFoto" @change="caricaFotoCantiere" />
                        </label>
                        <button v-if="cantiere.foto_versione" type="button" class="btn btn-light btn-sm" :disabled="caricandoFoto"
                                @click="togliFotoCantiere">Togli</button>
                        <small class="muted">Serve a riconoscere il cantiere a colpo d'occhio nell'elenco.</small>
                        <small v-if="erroreFoto" class="error">{{ erroreFoto }}</small>
                    </div>
                </div>

                <dl class="dati">
                    <div v-if="cantiere.codice"><dt>Codice</dt><dd>{{ cantiere.codice }}</dd></div>
                    <div><dt>Stato</dt><dd><span class="pill">{{ cantiere.stato }}</span></dd></div>
                    <div v-if="cantiere.indirizzo || cantiere.comune">
                        <dt>Indirizzo</dt>
                        <dd>{{ [cantiere.indirizzo, cantiere.comune].filter(Boolean).join(' — ') }}</dd>
                    </div>
                    <div v-if="cantiere.latitudine !== null && cantiere.longitudine !== null">
                        <dt>Posizione</dt>
                        <dd>
                            <a :href="`https://www.openstreetmap.org/?mlat=${cantiere.latitudine}&mlon=${cantiere.longitudine}#map=18/${cantiere.latitudine}/${cantiere.longitudine}`"
                               target="_blank" rel="noopener">{{ cantiere.latitudine }}, {{ cantiere.longitudine }}</a>
                        </dd>
                    </div>
                    <div v-if="cantiere.committente">
                        <dt>Committente</dt>
                        <dd>
                            {{ cantiere.committente }}
                            <Recapito class="muted" tipo="email" :valore="cantiere.committente_email" se-vuoto="" />
                        </dd>
                    </div>
                    <div v-if="cantiere.direttore_lavori_nome">
                        <dt>Direttore lavori</dt>
                        <dd>
                            <NomeAnagrafica tipo="tecnico" :id="cantiere.direttore_lavori_tecnico_id" :nome="cantiere.direttore_lavori_nome" />
                            <Recapito class="muted" tipo="email" :valore="cantiere.direttore_lavori_email" se-vuoto="" />
                        </dd>
                    </div>
                    <div v-if="cantiere.csp_nome">
                        <dt>CSP</dt>
                        <dd>
                            <NomeAnagrafica tipo="tecnico" :id="cantiere.csp_tecnico_id" :nome="cantiere.csp_nome" />
                            <Recapito class="muted" tipo="email" :valore="cantiere.csp_email" se-vuoto="" />
                        </dd>
                    </div>
                    <div v-if="cantiere.cse_nome">
                        <dt>CSE</dt>
                        <dd>
                            <NomeAnagrafica tipo="tecnico" :id="cantiere.cse_tecnico_id" :nome="cantiere.cse_nome" />
                            <Recapito class="muted" tipo="email" :valore="cantiere.cse_email" se-vuoto="" />
                        </dd>
                    </div>
                    <div v-if="cantiere.lavoro_pubblico">
                        <dt>RUP</dt>
                        <dd>
                            <template v-if="cantiere.rup_nome">
                                <NomeAnagrafica tipo="tecnico" :id="cantiere.rup_tecnico_id" :nome="cantiere.rup_nome" />
                                <Recapito class="muted" tipo="email" :valore="cantiere.rup_email" se-vuoto="" />
                            </template>
                            <span v-else class="muted">lavoro pubblico, RUP da indicare</span>
                        </dd>
                    </div>
                    <div v-if="cantiere.data_inizio || cantiere.data_fine_presunta">
                        <dt>Durata prevista</dt>
                        <dd>
                            {{ cantiere.data_inizio ? fmtData(cantiere.data_inizio) : '—' }}
                            → {{ cantiere.data_fine_presunta ? fmtData(cantiere.data_fine_presunta) : '—' }}
                        </dd>
                    </div>
                    <div v-if="cantiere.descrizione" class="larga">
                        <dt>Descrizione</dt><dd class="testo"><TestoConLink :testo="cantiere.descrizione" /></dd>
                    </div>
                </dl>

                <!-- L'immagine dell'area per PSC e fascicolo: è una sola, quindi
                     sta con i dati del cantiere e non dentro ciascun documento.
                     Solo dove i due documenti sono in uso, perché serve a loro. -->
                <template v-if="usa('psc')">
                    <h4 style="margin:16px 0 6px;">Inquadramento dell'area</h4>
                    <InquadramentoArea
                        :cantiere-id="cantiere.id"
                        :valore="cantiere.inquadramento_area"
                        :modificabile="puoSicurezza"
                        @aggiornato="(v) => (cantiere.inquadramento_area = v)"
                    />
                </template>
            </div>

            <!-- Il fascicolo amministrativo. In ordine di data crescente: le
                 pratiche sono una catena — la variante si appoggia al titolo
                 iniziale, la fine lavori a quella che l'ha preceduta — e si
                 leggono nell'ordine in cui sono successe. -->
            <div class="card">
                <div class="toolbar" style="margin-bottom:6px;">
                    <h3 style="margin:0;">Pratiche edilizie</h3>
                    <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="apriNuovaPratica">
                        + Pratica
                    </button>
                </div>

                <p v-if="!pratiche.length" class="muted" style="margin:0;">
                    Nessuna pratica registrata. Qui vanno i titoli con cui i lavori sono
                    autorizzati — CILA, SCIA, permesso di costruire, varianti, fine lavori —
                    con la loro data e i numeri di protocollo.
                </p>

                <div v-else class="pratiche-tabella">
                    <table>
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Tipo</th>
                                <th>Efficacia</th>
                                <th>Prot. Comune</th>
                                <th>Prot. SUAP</th>
                                <th>Descrizione</th>
                                <th v-if="auth.canWrite"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in pratiche" :key="p.id">
                                <td data-label="Data" class="nowrap">{{ fmtData(p.data) }}</td>
                                <td data-label="Tipo">
                                    <strong>{{ p.tipo }}</strong>
                                    <!-- Il rombo è la stessa forma che si vedrà
                                         nel diagramma: chi lo riconosce qui non
                                         deve chiedersi da dove esce là. -->
                                    <span v-if="p.mostra_nel_gantt" class="rombo-gantt"
                                          title="Mostrata come milestone nel Gantt">◆</span>
                                </td>
                                <td data-label="Efficacia">
                                    <span v-if="statoPratica(p)" class="stato-pratica" :class="statoPratica(p).classe">{{ statoPratica(p).testo }}</span>
                                    <span v-else class="muted">—</span>
                                    <small v-if="p.giorni_sospensione" class="muted sospensione">
                                        +{{ p.giorni_sospensione }} gg di interruzione
                                    </small>
                                </td>
                                <td data-label="Prot. Comune">
                                    <span v-if="p.protocollo_comune">{{ p.protocollo_comune }}</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td data-label="Prot. SUAP">
                                    <span v-if="p.protocollo_suap">{{ p.protocollo_suap }}</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td data-label="Descrizione" class="testo">
                                    <span v-if="p.descrizione"><TestoConLink :testo="p.descrizione" /></span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td v-if="auth.canWrite" class="azioni-riga">
                                    <button class="btn btn-light btn-sm" @click="apriPratica(p)">Modifica</button>
                                    <button class="btn btn-light btn-sm" @click="eliminaPratica(p)">Elimina</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- I preventivi a forfait e, sopra di loro, quanto valgono i
                 lavori in tutto. Il totale sta qui e non nella pianificazione
                 perché mette insieme due cose che nella pianificazione non
                 stanno insieme: le cifre pattuite e i prezzi delle singole
                 lavorazioni. -->
            <div v-if="conEconomia" class="card">
                <div class="toolbar" style="margin-bottom:6px;">
                    <h3 style="margin:0;">Preventivi a forfait</h3>
                    <button
                        v-if="auth.canWrite"
                        class="btn btn-light btn-sm"
                        :disabled="!fornitori.length"
                        :title="fornitori.length ? '' : 'Associa prima un\'impresa o un artigiano al cantiere'"
                        @click="apriNuovoPreventivo"
                    >
                        + Preventivo
                    </button>
                </div>

                <!-- Il motivo per cui il pulsante è spento va scritto: il solo
                     tooltip non lo vede nessuno, e da telefono non esiste. -->
                <p v-if="auth.canWrite && !fornitori.length" class="muted" style="margin:0 0 8px;">
                    Per aggiungere un preventivo associa prima al cantiere l'impresa o
                    l'artigiano che l'ha fatto, nella sezione «Chi lavora su questo cantiere».
                </p>

                <div v-if="importi" class="riepilogo-importi">
                    <div class="voce">
                        <span class="etichetta">Importo lavori</span>
                        <strong>{{ formatEuro(importi.totale) }}</strong>
                    </div>
                    <div class="voce">
                        <span class="etichetta">A forfait</span>
                        <strong>{{ formatEuro(importi.forfait) }}</strong>
                        <small class="muted">
                            {{ importi.preventivi }}
                            {{ importi.preventivi === 1 ? 'preventivo' : 'preventivi' }}
                        </small>
                    </div>
                    <div class="voce">
                        <span class="etichetta">Lavorazioni a prezzo proprio</span>
                        <strong>{{ formatEuro(importi.a_misura) }}</strong>
                        <small class="muted">fuori dai forfait, tutti i diagrammi</small>
                    </div>

                    <p v-if="importi.lavorazioni_senza_importo" class="muted avvertenza">
                        {{ importi.lavorazioni_senza_importo }}
                        {{ importi.lavorazioni_senza_importo === 1 ? 'lavorazione non ha' : 'lavorazioni non hanno' }}
                        ancora un importo né un forfait, quindi non
                        {{ importi.lavorazioni_senza_importo === 1 ? 'è compresa' : 'sono comprese' }}
                        nel totale.
                    </p>
                </div>

                <p v-if="!preventivi.length" class="muted" style="margin:0;">
                    Nessun preventivo a forfait. Qui va la cifra pattuita con un'impresa o
                    un artigiano per un pacchetto di lavori — «tutto l'impianto elettrico,
                    42.000 €». Le lavorazioni comprese in un forfait si agganciano al
                    preventivo invece di avere un prezzo loro, così gli stessi soldi non
                    vengono contati due volte.
                </p>

                <div v-else class="tabella-scorrevole">
                    <table>
                        <thead>
                            <tr>
                                <th>Oggetto</th>
                                <th>Impresa o artigiano</th>
                                <th>Riferimento</th>
                                <th>Data</th>
                                <th class="numero">Importo</th>
                                <th class="numero">Lavorazioni</th>
                                <th v-if="auth.canWrite"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in preventivi" :key="p.id">
                                <td data-label="Oggetto">
                                    <strong>{{ p.oggetto }}</strong>
                                    <div v-if="p.note" class="muted testo"><TestoConLink :testo="p.note" /></div>
                                </td>
                                <td data-label="Impresa o artigiano">
                                    <NomeAnagrafica
                                        v-if="p.fornitore.nome"
                                        :tipo="p.fornitore.tipo"
                                        :id="p.fornitore.id"
                                        :nome="p.fornitore.nome"
                                    />
                                    <!-- L'anagrafica può essere stata eliminata: l'accordo
                                         resta e la cifra conta ancora, ma chi legge deve
                                         vedere che il nome manca. -->
                                    <span v-else class="muted">anagrafica eliminata</span>
                                </td>
                                <td data-label="Riferimento">
                                    <span v-if="p.riferimento">{{ p.riferimento }}</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td data-label="Data" class="nowrap">
                                    <span v-if="p.data">{{ fmtData(p.data) }}</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td class="numero" data-label="Importo">{{ formatEuro(p.importo) }}</td>
                                <td class="numero" data-label="Lavorazioni">
                                    <span v-if="p.lavorazioni">{{ p.lavorazioni }}</span>
                                    <span v-else class="muted">nessuna</span>
                                </td>
                                <td v-if="auth.canWrite" class="azioni-riga">
                                    <button class="btn btn-light btn-sm" @click="apriPreventivo(p)">Modifica</button>
                                    <button class="btn btn-light btn-sm" @click="eliminaPreventivo(p)">Elimina</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="toolbar" style="margin-bottom:6px;">
                    <h3 style="margin:0;">Condiviso con</h3>
                    <button v-if="auth.canWrite" class="btn btn-light btn-sm" @click="condividi = true">Gestisci</button>
                </div>
                <p v-if="!(cantiere.utenti || []).length" class="muted" style="margin:0;">
                    Solo tu. Condividilo per far lavorare qualcun altro su questo cantiere.
                </p>
                <ul v-else class="condivisi">
                    <!-- Chi legge un elenco di persone ci cerca prima sé stesso,
                         e su un cantiere condiviso con omonimi o con indirizzi
                         di servizio il proprio nome non basta a riconoscersi. -->
                    <li v-for="u in cantiere.utenti" :key="u.id">
                        {{ u.name }} <span class="muted"><Recapito tipo="email" :valore="u.email" /></span>
                        <span v-if="u.id === auth.user?.id" class="badge badge-grigio">me stesso</span>
                        <span v-if="u.studio" class="badge badge-arancione">ospite · {{ u.studio }}</span>
                    </li>
                </ul>
            </div>
        </div>

        <!-- ===================== MAESTRANZE ===================== -->
        <div v-show="scheda === 'maestranze'">
            <div class="card">
                <h3 style="margin-top:0;">Chi lavora su questo cantiere</h3>

                <p v-if="!impreseAssociate.length && !artigianiAssociate.length && !tecniciAssociati.length" class="muted">
                    Nessuna impresa, artigiano o tecnico associato. Aggiungili qui sotto:
                    serviranno per i documenti nella scheda Sicurezza e per assegnare le
                    lavorazioni nella scheda Pianificazione.
                </p>

                <ul v-else class="associati">
                    <li v-for="i in impreseAssociate" :key="`impresa-${i.id}`">
                        <!-- Il colore si cambia da qui: è dove si guarda l'elenco
                             delle imprese, ed è lì che ci si accorge che due si
                             confondono nel diagramma. -->
                        <input
                            type="color"
                            class="colore"
                            :disabled="!auth.canWrite"
                            :value="coloreDi(i)"
                            title="Colore delle sue lavorazioni nel Gantt e nel calendario"
                            @change="salvaColore('imprese', i, $event.target.value)"
                        />
                        <NomeAnagrafica class="associato-nome" tipo="impresa" :id="i.id" :nome="i.ragione_sociale" />
                        <span v-if="i.pivot?.ruolo" class="pill">{{ i.pivot.ruolo }}</span>
                        <span v-if="i.pivot?.descrizione" class="muted"><TestoConLink :testo="i.pivot.descrizione" /></span>
                        <button v-if="auth.canWrite" class="btn btn-danger btn-sm" @click="rimuoviImpresa(i.id)">Rimuovi</button>
                    </li>
                    <li v-for="a in artigianiAssociate" :key="`artigiano-${a.id}`">
                        <input
                            type="color"
                            class="colore"
                            :disabled="!auth.canWrite"
                            :value="coloreDi(a)"
                            title="Colore delle sue lavorazioni nel Gantt e nel calendario"
                            @change="salvaColore('artigiani', a, $event.target.value)"
                        />
                        <NomeAnagrafica class="associato-nome" tipo="artigiano" :id="a.id" :nome="a.nominativo" />
                        <span class="pill">artigiano</span>
                        <span v-if="a.pivot?.descrizione" class="muted"><TestoConLink :testo="a.pivot.descrizione" /></span>
                        <button v-if="auth.canWrite" class="btn btn-danger btn-sm" @click="rimuoviArtigiano(a.id)">Rimuovi</button>
                    </li>
                    <!-- I tecnici: nell'elenco la pastiglia dice il loro
                         incarico e non la parola «tecnico», perché fra un
                         progettista e un collaudatore la differenza è quella.
                         Le tre figure del cantiere portano in più la loro, che
                         viene dalla scheda e non da qui. -->
                    <li v-for="t in tecniciAssociati" :key="`tecnico-${t.id}`">
                        <input
                            type="color"
                            class="colore"
                            :disabled="!auth.canWrite"
                            :value="coloreDi(t)"
                            title="Colore delle sue voci nel Gantt e nel calendario"
                            @change="salvaColore('tecnici', t, $event.target.value)"
                        />
                        <NomeAnagrafica class="associato-nome" tipo="tecnico" :id="t.id" :nome="t.nominativo_esteso" />
                        <span v-for="f in caricheDi(t)" :key="f" class="pill carica">{{ f }}</span>
                        <span v-if="mostraRuolo(t)" class="pill">{{ t.ruolo }}</span>
                        <span v-if="mostraDescrizione(t)" class="muted"><TestoConLink :testo="t.pivot.descrizione" /></span>
                        <!-- Chi è una figura del cantiere non si toglie da qui:
                             lo si cambia dalla scheda, che è il posto dove
                             quella scelta è stata fatta. Togliendolo di soppiatto
                             tornerebbe al primo salvataggio. -->
                        <span v-if="caricheDi(t).length" class="muted nota-figura">
                            si cambia dai dati del cantiere
                        </span>
                        <button v-else-if="auth.canWrite" class="btn btn-danger btn-sm" @click="rimuoviTecnico(t.id)">Rimuovi</button>
                    </li>
                </ul>
            </div>

        <!-- Associazione anagrafiche. Non per l'ospite: sceglierebbe dalla
             rubrica del suo studio, che qui non vale. -->
        <div v-if="auth.canWrite && !ospite" class="card">
            <h3 style="margin-top:0;">Associa imprese, artigiani e tecnici</h3>
            <div class="form-row">
                <div>
                    <div class="riga-associa" style="display:flex; gap:8px; align-items:flex-end;">
                        <div style="flex:1;">
                            <label>Impresa</label>
                            <SceltaAnagrafica v-model="nuovaImpresa.impresa_id" :voci="vociImprese"
                                              v-model:senza-risultati="impresaNonTrovata"
                                              segnaposto="Scrivi o scegli un'impresa…" />
                        </div>
                        <div>
                            <label>Ruolo</label>
                            <select v-model="nuovaImpresa.ruolo">
                                <option value="affidataria">Affidataria</option>
                                <option value="esecutrice">Esecutrice</option>
                                <option value="subappaltatrice">Subappaltatrice</option>
                                <option value="altro">Altro</option>
                            </select>
                        </div>
                        <div>
                            <label>Colore</label>
                            <input v-model="nuovaImpresa.colore" type="color" class="colore" />
                        </div>
                        <button class="btn" @click="associaImpresa">Aggiungi</button>
                    </div>
                    <!-- Qui e non dentro la scelta: sotto la riga intera non
                         sposta il ruolo, il colore e il bottone accanto. -->
                    <p v-if="impresaNonTrovata" class="nota-anagrafica">
                        Nessuna impresa trovata. Se non c'è ancora, va aggiunta prima
                        nell'anagrafica, dalla sezione
                        <router-link :to="{ name: 'imprese' }">Imprese</router-link>.
                    </p>
                    <input v-model="nuovaImpresa.descrizione" maxlength="50" placeholder="Descrizione breve (facoltativa, max 50)" style="margin-top:8px;" />
                </div>
                <div>
                    <div class="riga-associa" style="display:flex; gap:8px; align-items:flex-end;">
                        <div style="flex:1;">
                            <label>Artigiano</label>
                            <SceltaAnagrafica v-model="nuovoArtigiano.artigiano_id" :voci="vociArtigiani"
                                              v-model:senza-risultati="artigianoNonTrovato"
                                              segnaposto="Scrivi o scegli un artigiano…" />
                        </div>
                        <div>
                            <label>Colore</label>
                            <input v-model="nuovoArtigiano.colore" type="color" class="colore" />
                        </div>
                        <button class="btn" @click="associaArtigiano">Aggiungi</button>
                    </div>
                    <p v-if="artigianoNonTrovato" class="nota-anagrafica">
                        Nessun artigiano trovato. Se non c'è ancora, va aggiunto prima
                        nell'anagrafica, dalla sezione
                        <router-link :to="{ name: 'artigiani' }">Artigiani</router-link>.
                    </p>
                    <input v-model="nuovoArtigiano.descrizione" maxlength="50" placeholder="Descrizione breve (facoltativa, max 50)" style="margin-top:8px;" />
                </div>
            </div>

            <!-- I tecnici su una riga loro: non sono maestranze, e la
                 descrizione breve qui è l'incarico su questo cantiere —
                 «strutture», «pratica SUAP» — che non è per forza quello che
                 fanno altrove. -->
            <div class="form-row">
                <div>
                    <div class="riga-associa" style="display:flex; gap:8px; align-items:flex-end;">
                        <div style="flex:1;">
                            <label>Tecnico</label>
                            <SceltaAnagrafica v-model="nuovoTecnico.tecnico_id" :voci="vociTecnici"
                                              v-model:senza-risultati="tecnicoNonTrovato"
                                              segnaposto="Scrivi o scegli un tecnico…" />
                        </div>
                        <div>
                            <label>Colore</label>
                            <input v-model="nuovoTecnico.colore" type="color" class="colore" />
                        </div>
                        <button class="btn" @click="associaTecnico">Aggiungi</button>
                    </div>
                    <!-- I colleghi dello studio in anagrafica ci sono già: chi
                         manca è un esterno, e lo si dice. -->
                    <p v-if="tecnicoNonTrovato" class="nota-anagrafica">
                        Nessun tecnico trovato. Se è un professionista esterno che non c'è
                        ancora, va aggiunto prima nell'anagrafica, dalla sezione
                        <router-link :to="{ name: 'tecnici' }">Tecnici</router-link>.
                    </p>
                    <input v-model="nuovoTecnico.descrizione" maxlength="50" placeholder="Incarico su questo cantiere (facoltativo, max 50)" style="margin-top:8px;" />
                </div>
                <div></div>
            </div>
            <p class="muted">
                Le anagrafiche si gestiscono nelle sezioni Imprese, Artigiani e Tecnici. Il colore
                vale <strong>solo su questo cantiere</strong>: è con quello che si vedranno
                le loro lavorazioni nel Gantt e nel calendario, e la stessa impresa può
                averne uno diverso altrove.
            </p>
        </div>

        <!-- La rubrica del cantiere: chi c'entra senza lavorarci. Sta qui,
             sotto a chi lavora, perché è la stessa domanda — «chi c'è dietro a
             questo cantiere» — e perché è qui che uno viene a cercare un
             numero di telefono. -->
        <ContattiUtili
            :cantiere-id="props.id"
            :voci="vociContatti"
            :modificabile="auth.canWrite"
            @aggiornati="loadCantiere"
        />
        </div>

        <!-- ======================== NOTE ======================== -->
        <div v-show="scheda === 'note'">
            <NoteCantiere :cantiere-id="props.id" />
        </div>

        <!-- ====================== DA FARE ======================= -->
        <!-- v-if e non v-show: il componente carica le proprie voci quando
             viene montato, e con v-show le chiederebbe aprendo la scheda anche
             a chi va dritto in Pianificazione. -->
        <CoseDaFare v-if="scheda === 'da-fare'" :cantiere-id="props.id" />

        <!-- ====================== VERBALI ======================= -->
        <!-- v-if e non v-show, come le cose da fare: il componente chiede i
             propri verbali quando viene montato, e con v-show li chiederebbe
             anche a chi va dritto in Pianificazione. -->
        <Verbali
            v-if="scheda === 'verbali'"
            tipo="cantiere"
            :cantiere-id="props.id"
            :cantiere="cantiere"
            :modificabile="auth.canWrite"
            :da-aprire="route.query.verbale ?? null"
            @aperto="dimenticaVerbaleChiesto"
        />

        <!-- =================== PSC E FASCICOLO =================== -->
        <!-- v-if come i verbali: ciascun piano chiede i suoi dati quando
             viene montato. I due documenti stanno uno sotto l'altro nella
             stessa linguetta, scelti con il selettore: sono dello stesso
             coordinatore e si scrivono insieme. -->
        <div v-if="scheda === 'psc'">
            <div class="scelta-piano">
                <button type="button" :class="{ attiva: pianoAperto === 'psc' }" @click="pianoAperto = 'psc'">Piano di sicurezza e coordinamento</button>
                <button type="button" :class="{ attiva: pianoAperto === 'fascicolo' }" @click="pianoAperto = 'fascicolo'">Fascicolo dell'opera</button>
            </div>
            <PianoSicurezza :key="pianoAperto" :cantiere-id="props.id" :tipo="pianoAperto" />
        </div>

        <!-- ==================== IMPOSTAZIONI ==================== -->
        <!-- Moduli, archiviazione ed eliminazione: cose che si fanno una volta
             ogni tanto e che non devono stare fra i piedi mentre si lavora. -->
        <div v-show="scheda === 'impostazioni'">
            <!-- Moduli usati su questo cantiere: scelta del proprietario. -->
            <div v-if="puoConfigurare && moduliScegliibili.length" class="card">
                <div class="toolbar" style="margin-bottom:6px;">
                    <h3 style="margin:0;">Moduli usati su questo cantiere</h3>
                    <button v-if="!configurazione" class="btn btn-light btn-sm" @click="apriConfigurazione">
                        Modifica
                    </button>
                </div>

                <p class="muted" style="margin-top:0;">
                    Non tutti i cantieri si seguono allo stesso modo: qui scegli quali
                    parti usare. Spegnerne una nasconde la sua linguetta
                    <strong>a tutti quelli con cui il cantiere è condiviso</strong>; i dati
                    restano e riaccendendola tornano com'erano.
                </p>

                <template v-if="!configurazione">
                    <span v-for="m in moduliScegliibili" :key="m.chiave" class="pill" style="margin-right:6px;">
                        {{ m.icona }} {{ m.nome }} —
                        {{ moduliDelCantiere.includes(m.chiave) ? 'in uso' : 'non usato' }}
                    </span>
                    <span class="pill" style="margin-right:6px;">
                        💶 Gestione economica — {{ conEconomia ? 'in uso' : 'non usata' }}
                    </span>
                </template>

                <template v-else>
                    <label v-for="m in moduliScegliibili" :key="m.chiave" class="scelta-modulo">
                        <input
                            type="checkbox"
                            :checked="configurazione.includes(m.chiave)"
                            @change="commutaModulo(m.chiave)"
                        />
                        <span>
                            <strong>{{ m.icona }} {{ m.nome }}</strong>
                            <small class="muted">{{ m.descrizione }}</small>
                        </span>
                    </label>

                    <!-- La gestione economica sta con i moduli e non fra i dati
                         del cantiere: è la stessa decisione — cosa si usa qui —
                         e la prende la stessa persona. Non è però un modulo:
                         non si concede a nessuno, e vive dentro la
                         pianificazione che resta accesa. -->
                    <label class="scelta-modulo">
                        <input type="checkbox" v-model="economiaScelta" />
                        <span>
                            <strong>💶 Gestione economica e preventivi</strong>
                            <small class="muted">
                                Gli importi delle lavorazioni e i preventivi a forfait.
                                Spenta, spariscono da tutte le schermate e dall'archivio
                                esportato — i dati restano e riaccendendola tornano.
                            </small>
                        </span>
                    </label>

                    <div style="display:flex; gap:10px; margin-top:12px;">
                        <button class="btn" :disabled="salvandoModuli" @click="salvaModuli">
                            {{ salvandoModuli ? 'Salvataggio…' : 'Salva' }}
                        </button>
                        <button class="btn btn-light" @click="configurazione = null">Annulla</button>
                    </div>
                </template>
            </div>

            <!-- Di chi è il cantiere sui documenti: scelta del proprietario,
                 come i moduli, perché cambia quello che ricevono committente e
                 imprese chiunque mandi il documento. -->
            <div v-if="puoConfigurare" class="card">
                <h3 style="margin-top:0;">Intestazione dei documenti</h3>
                <p class="muted" style="margin-top:0;">
                    Chi compare in testa alle mail di verbali, solleciti e promemoria, nel
                    cartiglio del cronoprogramma stampato e nella scheda del cantiere
                    esportato. Un incarico personale porta logo e nome del proprietario
                    del cantiere invece di quelli dello studio.
                </p>

                <div class="scelte-intestazione">
                    <label class="scelta-modulo">
                        <input type="radio" name="intestazione" :checked="!cantiere.intestazione_personale"
                               :disabled="salvandoIntestazione" @change="scegliIntestazione(false)" />
                        <span>
                            <strong>Dello studio</strong>
                            <small class="muted">Logo e nome impostati per tutto lo studio.</small>
                        </span>
                    </label>
                    <label class="scelta-modulo">
                        <input type="radio" name="intestazione" :checked="cantiere.intestazione_personale"
                               :disabled="salvandoIntestazione" @change="scegliIntestazione(true)" />
                        <span>
                            <strong>Personale</strong>
                            <small class="muted">
                                L'intestazione di {{ cantiere.intestazione?.proprietario ?? 'chi possiede il cantiere' }},
                                che ciascuno imposta nelle proprie Impostazioni.
                            </small>
                        </span>
                    </label>
                </div>

                <div v-if="cantiere.intestazione?.nome" class="anteprima-intestazione">
                    <small class="muted">Sui documenti esce così:</small>
                    <div class="riga">
                        <img v-if="cantiere.intestazione.logo" :src="cantiere.intestazione.logo" alt="" />
                        <div>
                            <strong>{{ cantiere.intestazione.nome }}</strong>
                            <div v-if="cantiere.intestazione.sottotitolo" class="muted">{{ cantiere.intestazione.sottotitolo }}</div>
                        </div>
                    </div>
                </div>
                <p v-if="cantiere.intestazione_personale && !cantiere.intestazione?.personale" class="muted">
                    Il cantiere non ha più un proprietario: finché non ne ha uno, esce con
                    l'intestazione dello studio.
                </p>
            </div>

            <!-- Prima di archiviare o eliminare: portarsi via tutto. -->
            <div class="card">
                <h3 style="margin-top:0;">Scarica tutto il cantiere</h3>
                <p class="muted" style="margin-top:0;">
                    Un archivio ZIP con dentro la scheda del cantiere, chi ci ha
                    lavorato, le note, i documenti caricati, i verbali in PDF e la
                    pianificazione — le lavorazioni in un foglio di calcolo e il calendario
                    in formato <code>.ics</code>.
                </p>
                <p class="muted">
                    Serve per consegnare il fascicolo al committente e per avere i propri
                    dati fuori da qui: dentro c'è roba che si apre, non un dump del
                    database. Contiene quello che vedi tu: se non hai un modulo, la sua
                    parte non c'è.
                </p>
                <button class="btn" :disabled="esportando" @click="esportaCantiere">
                    {{ esportando ? 'Preparazione…' : '⬇ Scarica ZIP' }}
                </button>
                <small v-if="esportando" class="muted" style="display:block; margin-top:6px;">
                    Con molti documenti può volerci qualche momento.
                </small>
            </div>

            <!-- Eliminazione: in fondo e visivamente separata, perché non è
                 un'azione da sfiorare per sbaglio mentre si fa altro. -->
            <div v-if="puoEliminare" class="card">
                <h3 style="margin-top:0;">Archivia il cantiere</h3>
                <p class="muted" style="margin-top:0;">
                    A lavori conclusi, toglie il cantiere dagli elenchi correnti senza
                    perdere niente: documenti, verbali e pianificazione restano al loro
                    posto e la scheda si può ancora aprire dall'Archivio. È quasi sempre
                    quello che serve, invece di eliminare — e se il fascicolo va consegnato
                    a qualcuno, scaricalo prima con il pulsante qui sopra.
                </p>
                <button class="btn" @click="archiviaCantiere">📦 Archivia</button>
            </div>

            <div v-if="puoEliminare" class="card pericolo">
                <h3 style="margin-top:0;">Elimina il cantiere</h3>
                <p class="muted" style="margin-top:0;">
                    L'operazione <strong>non si può annullare</strong>. Insieme al cantiere
                    spariscono, anche per gli altri utenti con cui è condiviso:
                </p>
                <ul class="muted elenco-perdite">
                    <li>i suoi <strong>documenti propri</strong>, con i file caricati;</li>
                    <li>i <strong>verbali</strong> — di sopralluogo e di cantiere — con le loro foto;</li>
                    <li>i <strong>diagrammi di Gantt</strong> con tutte le lavorazioni;</li>
                    <li>le associazioni con imprese, artigiani e tecnici, e le condivisioni.</li>
                </ul>
                <p class="muted">
                    Restano invece in anagrafica le imprese, gli artigiani e i tecnici —
                    con i documenti di chi ne porta: perdono solo il riferimento a questo
                    cantiere.
                </p>
                <button class="btn btn-danger" @click="eliminazione = true; confermaNome = ''">
                    Elimina questo cantiere
                </button>
            </div>
        </div>

        <!-- ====================== SICUREZZA ====================== -->
        <!-- v-if e non v-show: il contenuto dereferenzia `checklist`, e v-show
             renderizzerebbe comunque il DOM anche per chi non ha il modulo. -->
        <div v-if="checklist && scheda === 'sicurezza'">

        <!-- Gestione link pubblico -->
        <div class="card" style="margin-bottom:20px;">
            <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                <div>
                    <strong style="font-size:.95rem;">Link pubblico</strong>
                    <p class="muted" style="margin:2px 0 0;">Chiunque abbia il link può visualizzare il cantiere e scaricare i documenti.</p>
                </div>
                <div v-if="!checklist.cantiere.token_pubblico && puoSicurezza">
                    <button class="btn btn-light btn-sm" @click="generaToken" :disabled="generandoToken">
                        {{ generandoToken ? 'Generazione…' : 'Genera link pubblico' }}
                    </button>
                </div>
                <div v-else style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <a :href="urlPubblico(checklist.cantiere.token_pubblico)" target="_blank"
                       class="muted" style="font-size:.82rem; word-break:break-all;">
                        {{ urlPubblico(checklist.cantiere.token_pubblico) }}
                    </a>
                    <button class="btn btn-light btn-sm" @click="copiaLink(checklist.cantiere.token_pubblico)">Copia</button>
                    <button class="btn btn-light btn-sm" @click="mostraQr = !mostraQr">{{ mostraQr ? 'Nascondi QR' : 'QR code' }}</button>
                    <template v-if="puoSicurezza">
                        <button class="btn btn-light btn-sm" @click="generaToken" :disabled="generandoToken">Rigenera</button>
                        <button class="btn btn-danger btn-sm" @click="revocaToken">Revoca</button>
                    </template>
                </div>
            </div>

            <!-- QR code del link pubblico -->
            <div v-if="checklist.cantiere.token_pubblico && mostraQr"
                 style="margin-top:16px; padding-top:16px; border-top:1px solid var(--border); display:flex; flex-direction:column; align-items:center; gap:10px;">
                <div ref="qrWrap" style="background:#fff; padding:12px; border:1px solid var(--border); border-radius:10px;">
                    <QrcodeVue :value="urlPubblico(checklist.cantiere.token_pubblico)" :size="180" level="M" />
                </div>
                <button class="btn btn-light btn-sm" @click="scaricaQr">Scarica QR (PNG)</button>
            </div>
        </div>

        <!-- Le verifiche ricorrenti: cosa controllare a ogni sopralluogo.
             Sopra i verbali perché è lì che se ne dà l'esito. -->
        <VerificheRicorrenti :cantiere-id="props.id" :modificabile="puoSicurezza" />

        <!-- I verbali di sopralluogo. Stessa scheda della sicurezza, perché
             è di quella che parlano; il componente è lo stesso dei verbali di
             cantiere e cambia solo la specie. -->
        <Verbali
            tipo="sicurezza"
            :cantiere-id="props.id"
            :cantiere="cantiere"
            :modificabile="puoSicurezza"
            :da-aprire="route.query.verbale ?? null"
            @aperto="dimenticaVerbaleChiesto"
        />

        <!-- I provvedimenti del CSE subito sotto i sopralluoghi: di solito
             nascono da quello che un sopralluogo ha visto. Elenco a sé, perché
             chi cerca la contestazione all'impresa non vuole scorrere dieci
             sopralluoghi per trovarla. -->
        <Verbali
            tipo="provvedimento"
            :cantiere-id="props.id"
            :cantiere="cantiere"
            :modificabile="puoSicurezza"
            :da-aprire="route.query.verbale ?? null"
            @aperto="dimenticaVerbaleChiesto"
        />

        <!-- La legenda dei puntini, una volta sola sopra le sezioni: sono
             cinque, e «in scadenza» e «scaduto» sono la stessa cosa a due
             momenti diversi — la differenza è tutta nel colore, e un colore
             senza didascalia è un indovinello. Il passaggio del mouse lo
             risolve per chi ha il mouse, cioè non per chi guarda il cantiere
             dal telefono. -->
        <div class="card legenda-documenti">
            <strong class="piccolo">Cosa vogliono dire i puntini</strong>
            <LegendaStati />
        </div>

        <!-- Sezioni checklist -->
        <div v-for="(sezione, idx) in checklist.sezioni" :key="idx" class="card"
             :class="{ 'sezione-spenta': sezione.attivo === false }">
            <div class="toolbar" style="margin-bottom:8px;">
                <div>
                    <h3 style="margin:0;">
                        <span class="pill" style="margin-right:8px;">{{ sezione.tipo }}</span>
                        <NomeAnagrafica
                            :tipo="sezione.tipo === 'cantiere' ? null : sezione.tipo"
                            :id="sezione.entita.id"
                            :nome="sezione.entita.label"
                        />
                        <span v-if="sezione.entita.ragione_sociale" class="muted"> · {{ sezione.entita.ragione_sociale }}</span>
                        <span v-if="sezione.entita.ruolo" class="muted"> · {{ ruoloLabels[sezione.entita.ruolo] }}</span>
                        <!-- Scritto, non solo smorzato: il grigio si vede se si
                             ha un termine di paragone sotto gli occhi, e una
                             sezione spenta in fondo alla pagina non ce l'ha. -->
                        <span v-if="sezione.attivo === false" class="pill pill-spento">non attivo in cantiere</span>
                    </h3>
                    <!-- Sottotitolo: descrizione breve dell'impresa/artigiano nel cantiere -->
                    <div v-if="sezione.tipo !== 'cantiere'" style="margin-top:3px;">
                        <span v-if="editDescr === chiaveSezione(sezione)" style="display:inline-flex; align-items:center; gap:6px;">
                            <input v-model="descrValue" maxlength="50" placeholder="Descrizione (max 50)"
                                   @keyup.enter="salvaDescr(sezione)" @keyup.esc="annullaDescr" style="max-width:280px;" />
                            <a href="#" @click.prevent="salvaDescr(sezione)" style="font-size:.82rem;">Salva</a>
                            <a href="#" @click.prevent="annullaDescr" class="muted" style="font-size:.82rem;">✕</a>
                        </span>
                        <span v-else-if="auth.canWrite" @click="iniziaDescr(sezione)" style="cursor:pointer;" title="Clicca per modificare la descrizione">
                            <span v-if="sezione.entita.descrizione" class="muted" style="font-size:.9rem;">{{ sezione.entita.descrizione }}</span>
                            <span v-else class="muted" style="font-size:.82rem; font-style:italic;">+ aggiungi descrizione</span>
                        </span>
                        <span v-else-if="sezione.entita.descrizione" class="muted" style="font-size:.9rem;">{{ sezione.entita.descrizione }}</span>
                    </div>
                </div>
                <div class="azioni-sezione">
                    <button v-if="puoSicurezza && daSollecitare(sezione)" class="btn btn-light btn-sm"
                            title="Prepara una mail con i documenti mancanti, scaduti e in scadenza, da rileggere prima di inviarla"
                            @click="apriSollecito(sezione)">
                        <svg class="icona-mail" viewBox="0 0 24 24" aria-hidden="true">
                            <rect x="3" y="5" width="18" height="14" rx="2" />
                            <path d="m3.5 6.5 8.5 6.5 8.5-6.5" />
                        </svg>
                        Chiedi i documenti
                    </button>
                    <!-- Spegnere non è rimuovere, ed è il punto: chi ha finito
                         resta scritto sul cantiere — lavorazioni e verbali lo
                         nominano — ma le sue scadenze smettono di suonare. -->
                    <label v-if="sezione.tipo !== 'cantiere'" class="attivo"
                           :title="sezione.attivo
                               ? 'Le sue scadenze compaiono nella dashboard e nei conti del cantiere'
                               : 'Resta sul cantiere, ma le sue scadenze non compaiono più'">
                        <input type="checkbox" :checked="sezione.attivo" :disabled="!auth.canWrite" @change="commutaAttivo(sezione)" />
                        <span>Attivo in cantiere</span>
                    </label>
                    <button v-if="auth.canWrite && sezione.tipo === 'impresa'" class="btn btn-light btn-sm" @click="rimuoviImpresa(sezione.entita.id)">Rimuovi dal cantiere</button>
                    <button v-else-if="auth.canWrite && sezione.tipo === 'artigiano'" class="btn btn-light btn-sm" @click="rimuoviArtigiano(sezione.entita.id)">Rimuovi dal cantiere</button>
                </div>
            </div>

            <table>
                <thead>
                    <tr><th style="width:30px;" aria-label="Stato"></th><th>Documento</th><th>File</th><th>Scadenza</th><th v-if="puoSicurezza" aria-label="Azioni"></th></tr>
                </thead>
                <tbody>
                    <tr v-for="casella in sezione.documenti" :key="casella.document_type.id">
                        <td data-label="Stato"><StatoDot :stato="casella.stato" :spento="sezione.attivo === false" /></td>
                        <td data-label="Documento">
                            {{ casella.document_type.nome }}
                            <span v-if="casella.document_type.obbligatorio" class="muted"> *</span>
                        </td>
                        <td data-label="File">
                            <a v-if="casella.documento" href="#" @click.prevent="scaricaDocumento(casella.documento.id, casella.documento.nome_file)">
                                {{ casella.documento.nome_file }}
                            </a>
                            <span v-else class="muted">—</span>
                        </td>
                        <td data-label="Scadenza">
                            <template v-if="casella.documento">
                                <span v-if="editScad === casella.documento.id" style="display:inline-flex; align-items:center; gap:6px;">
                                    <input type="date" v-model="scadValue"
                                           @change="salvaScad(casella.documento)" @keyup.esc="annullaScad"
                                           style="max-width:160px;" />
                                    <a href="#" @click.prevent="annullaScad" class="muted" title="Annulla">✕</a>
                                </span>
                                <span v-else @click="iniziaScad(casella.documento)"
                                      :style="{ cursor: puoSicurezza ? 'pointer' : 'default' }"
                                      :title="puoSicurezza ? 'Clicca per modificare la scadenza' : null"
                                      :class="badgeScadenza(casella.documento)">
                                    <template v-if="casella.documento.data_scadenza">{{ fmtData(casella.documento.data_scadenza) }}</template>
                                    <span v-else class="muted">—</span>
                                </span>
                            </template>
                            <span v-else class="muted">—</span>
                        </td>
                        <td v-if="puoSicurezza" style="text-align:right; white-space:nowrap;">
                            <button class="btn btn-light btn-sm" @click="apriUpload(sezione, casella)">
                                {{ casella.documento ? 'Sostituisci' : 'Carica' }}
                            </button>
                            <button v-if="casella.documento" class="btn btn-danger btn-sm" @click="eliminaDocumento(casella.documento.id)">Elimina</button>
                        </td>
                    </tr>
                    <tr v-if="!sezione.documenti.length"><td colspan="5" class="empty">Nessun tipo di documento definito per questa categoria.</td></tr>
                </tbody>
            </table>

            <!-- Allegati liberi della sezione -->
            <div class="allegati">
                <div class="allegati-head">
                    <strong>Allegati liberi</strong>
                    <button v-if="puoSicurezza" class="btn btn-light btn-sm" @click="apriAllegato(sezione)">+ Aggiungi allegato</button>
                </div>
                <table v-if="sezione.allegati && sezione.allegati.length">
                    <tbody>
                        <tr v-for="a in sezione.allegati" :key="a.id">
                            <td><strong>{{ a.titolo }}</strong><div class="muted" v-if="a.note"><TestoConLink :testo="a.note" /></div></td>
                            <td data-label="File">
                                <a href="#" @click.prevent="scaricaDocumento(a.id, a.nome_file)">{{ a.nome_file }}</a>
                            </td>
                            <td data-label="Scadenza">
                                <span v-if="editScad === a.id" style="display:inline-flex; align-items:center; gap:6px;">
                                    <input type="date" v-model="scadValue"
                                           @change="salvaScad(a)" @keyup.esc="annullaScad"
                                           style="max-width:160px;" />
                                    <a href="#" @click.prevent="annullaScad" class="muted" title="Annulla">✕</a>
                                </span>
                                <span v-else @click="iniziaScad(a)" :style="{ cursor: puoSicurezza ? 'pointer' : 'default' }" :title="puoSicurezza ? 'Clicca per modificare la scadenza' : null"
                                      :class="badgeScadenza(a)">
                                    <template v-if="a.data_scadenza">{{ fmtData(a.data_scadenza) }}</template>
                                    <span v-else class="muted">—</span>
                                </span>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <button v-if="puoSicurezza" class="btn btn-danger btn-sm" @click="eliminaDocumento(a.id)">Elimina</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div v-else class="muted" style="font-size:.85rem; padding:4px 2px;">Nessun allegato libero.</div>
            </div>
        </div>

        </div>

        <!-- ==================== PIANIFICAZIONE ==================== -->
        <!-- La pianificazione non ha una pagina propria: è un aspetto del
             cantiere, e si guarda da qui. -->
        <div v-if="scheda === 'pianificazione'">
            <PianificazioneCantiere :id="id" />
        </div>

        <!-- ====================== DISEGNI ====================== -->
        <!-- v-if e non v-show: il visualizzatore tiene una scena WebGL e i
             livelli di una tavola in memoria, e non ha senso che resti montato
             mentre si guarda un'altra linguetta. -->
        <div v-if="scheda === 'disegni'">
            <DisegniCantiere :id="id" :con-fotografie="usa('fotografie')" />
        </div>

        <!-- ====================== FOTO ====================== -->
        <!-- v-if come i disegni: la cronologia scarica miniature, e non ha
             senso che lo faccia mentre si guarda un'altra linguetta. -->
        <FotoCantiere v-if="scheda === 'foto'" :cantiere-id="Number(id)" />

        <!-- Modale upload -->
        <div v-if="upload" class="modal-backdrop" @click.self="upload = null">
            <form class="modal" @submit.prevent="salvaUpload">
                <h3>Carica documento</h3>
                <p class="muted" style="margin-top:-6px;">{{ upload.nome }}</p>
                <div class="form-field">
                    <label>File *</label>
                    <input type="file" @change="onFile" required />
                </div>
                <div class="form-field">
                    <label>Data di scadenza (facoltativa)</label>
                    <input type="date" v-model="uploadForm.data_scadenza" />
                </div>
                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="uploadForm.note" rows="2"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="upload = null">Annulla</button>
                    <button class="btn" :disabled="uploading">{{ uploading ? 'Caricamento…' : 'Carica' }}</button>
                </div>
            </form>
        </div>

        <!-- La mail che chiede i documenti: l'anteprima si rilegge e si
             ritocca, e parte quello che si ha davanti. -->
        <div v-if="sollecito" class="modal-backdrop" @click.self="!sollecito.inviando && (sollecito = null)">
            <form class="modal sollecito" @submit.prevent="inviaSollecito">
                <h3>Chiedi i documenti</h3>
                <p class="muted" style="margin-top:-6px;">{{ sollecito.sezione.entita.label }}</p>

                <p v-if="!sollecito.dati && !sollecito.errore" class="muted">Preparo la mail…</p>

                <template v-if="sollecito.dati">
                    <!-- Prima chi deve i documenti, poi tecnici e committenti del
                         cantiere: una riga per persona, una spunta per indirizzo. -->
                    <div class="form-field">
                        <label>A</label>
                        <div class="indirizzi-sollecito">
                            <div v-for="g in sollecito.dati.destinatari" :key="`${g.ruolo}-${g.chi}`" class="gruppo-sollecito">
                                <div class="chi-sollecito">
                                    <strong>{{ g.chi }}</strong> <span class="muted">· {{ g.ruolo }}</span>
                                </div>
                                <label v-for="mail in g.indirizzi" :key="mail" class="spunta">
                                    <input type="checkbox" :value="mail" v-model="sollecito.scelti" />
                                    <span>{{ mail }}</span>
                                </label>
                                <small v-if="!g.indirizzi.length" class="muted">
                                    Nessun indirizzo email in anagrafica: aggiungilo alla sua scheda per poterle scrivere.
                                </small>
                            </div>
                        </div>
                        <small class="muted">
                            In copia, visibile a tutti: <strong>{{ sollecito.dati.copia }}</strong>.
                        </small>
                    </div>
                    <div class="form-field">
                        <label>Oggetto</label>
                        <input v-model="sollecito.oggetto" type="text" maxlength="200" required />
                    </div>
                    <div class="form-field">
                        <label>Testo</label>
                        <textarea v-cresce v-model="sollecito.corpo" rows="8" maxlength="10000" required></textarea>
                        <small class="muted">
                            Il testo di partenza è quello dello studio, nelle Impostazioni: qui lo cambi solo per questa mail.
                        </small>
                    </div>
                </template>

                <p v-if="sollecito.errore" class="errore-sollecito">{{ sollecito.errore }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" :disabled="sollecito.inviando" @click="sollecito = null">Annulla</button>
                    <button v-if="sollecito.dati" class="btn" :disabled="sollecito.inviando || !destinatariSollecito.length">
                        {{ sollecito.inviando ? 'Invio…' : 'Invia' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Modale allegato libero -->
        <div v-if="allegato" class="modal-backdrop" @click.self="allegato = null">
            <form class="modal" @submit.prevent="salvaAllegato">
                <h3>Aggiungi allegato</h3>
                <p class="muted" style="margin-top:-6px;">{{ allegato.label }}</p>
                <div class="form-field">
                    <label>Titolo *</label>
                    <input v-model="allegatoForm.titolo" required placeholder="Es. Verbale sopralluogo" />
                </div>
                <div class="form-field">
                    <label>File *</label>
                    <input type="file" @change="onFileAllegato" required />
                </div>
                <div class="form-field">
                    <label>Data di scadenza (facoltativa)</label>
                    <input type="date" v-model="allegatoForm.data_scadenza" />
                </div>
                <div class="form-field">
                    <label>Note</label>
                    <textarea v-model="allegatoForm.note" rows="2"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="allegato = null">Annulla</button>
                    <button class="btn" :disabled="salvandoAllegato">{{ salvandoAllegato ? 'Caricamento…' : 'Carica allegato' }}</button>
                </div>
            </form>
        </div>

        <!-- Modale modifica dati cantiere -->
        <div v-if="modificaCantiere" class="modal-backdrop" @click.self="modificaCantiere = null">
            <form class="modal" style="max-width:640px;" @submit.prevent="salvaCantiere">
                <h3>Modifica cantiere</h3>
                <div class="form-field"><label>Nome *</label><input v-model="modificaCantiere.nome" required /></div>
                <div class="form-row">
                    <div><label>Codice</label><input v-model="modificaCantiere.codice" /></div>
                    <div><label>Stato</label>
                        <select v-model="modificaCantiere.stato">
                            <option value="progettazione">Progettazione</option>
                            <option value="esecuzione">Esecuzione</option>
                            <option value="chiuso">Chiuso</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div><label>Indirizzo</label><input v-model="modificaCantiere.indirizzo" /></div>
                    <div><label>Comune</label><input v-model="modificaCantiere.comune" /></div>
                </div>
                <CampoPosizione v-model:latitudine="modificaCantiere.latitudine" v-model:longitudine="modificaCantiere.longitudine" />
                <div class="form-row">
                    <div><label>Committente</label><input v-model="modificaCantiere.committente" /></div>
                    <div><label>Email committente</label><input v-model="modificaCantiere.committente_email" type="email" /></div>
                </div>
                <!-- Un'opera pubblica ha una figura in più, il RUP: si sceglie come
                     le altre, e nel PSC e nel fascicolo è anche il responsabile
                     dei lavori. La riga compare solo se serve. -->
                <div class="form-row pubblico">
                    <div>
                        <label class="spunta-pubblico"><input type="checkbox" v-model="modificaCantiere.lavoro_pubblico" /> Lavoro pubblico</label>
                        <small class="muted">Appalto di un ente pubblico: aggiunge il RUP.</small>
                    </div>
                    <FiguraCantiere v-if="modificaCantiere.lavoro_pubblico && !ospite" etichetta="RUP — responsabile unico del progetto" incarico="RUP"
                                    :tecnici="tecniciDisponibili" aiuto="Nel PSC e nel fascicolo è anche il responsabile dei lavori."
                                    v-model="modificaCantiere.rup_tecnico_id"
                                    @aggiunto="tecniciDisponibili.push($event)" />
                </div>
                <!-- Le tre figure si scelgono dall'anagrafica dei tecnici, e
                     chi si sceglie entra fra chi lavora su questo cantiere.
                     Vedi FiguraCantiere. -->
                <p v-if="ospite" class="muted">
                    Direttore lavori, coordinatori e RUP li sceglie lo studio titolare del cantiere.
                </p>
                <div v-else class="form-row tre">
                    <FiguraCantiere etichetta="Direttore lavori" incarico="direttore lavori" :tecnici="tecniciDisponibili"
                                    v-model="modificaCantiere.direttore_lavori_tecnico_id"
                                    @aggiunto="tecniciDisponibili.push($event)" />
                    <FiguraCantiere etichetta="CSP — coordinatore per la progettazione" incarico="CSP" :tecnici="tecniciDisponibili"
                                    v-model="modificaCantiere.csp_tecnico_id"
                                    @aggiunto="tecniciDisponibili.push($event)" />
                    <FiguraCantiere etichetta="CSE — coordinatore per l'esecuzione" incarico="CSE" :tecnici="tecniciDisponibili"
                                    aiuto="Può essere la stessa persona del CSP."
                                    v-model="modificaCantiere.cse_tecnico_id"
                                    @aggiunto="tecniciDisponibili.push($event)" />
                </div>
                <div class="form-row">
                    <div><label>Data inizio</label><input type="date" v-model="modificaCantiere.data_inizio" /></div>
                    <div><label>Fine prevista</label><input type="date" v-model="modificaCantiere.data_fine_presunta" /></div>
                </div>
                <div class="form-field"><label>Descrizione</label><textarea v-model="modificaCantiere.descrizione" rows="2"></textarea></div>
                <p v-if="erroreModificaCantiere" class="error">{{ erroreModificaCantiere }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="modificaCantiere = null; erroreModificaCantiere = ''">Annulla</button>
                    <button class="btn" :disabled="salvandoCantiere">{{ salvandoCantiere ? 'Salvataggio…' : 'Salva' }}</button>
                </div>
            </form>
        </div>

        <!-- Conferma dell'eliminazione -->
        <!-- Pratica edilizia: stesso modulo per la nuova e per la modifica.
             A differenza di una nota, una pratica si modifica: il numero di
             protocollo torna dall'ufficio giorni dopo il deposito, e va
             aggiunto alla riga che c'è già invece di rifarla. -->
        <div v-if="pratica" class="modal-backdrop" @click.self="pratica = null">
            <form class="modal" @submit.prevent="salvaPratica">
                <h3>{{ pratica.id ? 'Modifica pratica' : 'Nuova pratica edilizia' }}</h3>

                <div class="form-row">
                    <div>
                        <label>Tipo di pratica</label>
                        <input v-model="pratica.tipo" list="tipi-pratica" required
                               placeholder="CILA, SCIA, permesso di costruire…" @change="propostaGiorni" />
                        <datalist id="tipi-pratica">
                            <option v-for="t in TIPI_PRATICA" :key="t" :value="t"></option>
                        </datalist>
                    </div>
                    <div>
                        <label>Data di deposito</label>
                        <input v-model="pratica.data" type="date" required />
                    </div>
                </div>

                <!-- Quando diventa efficace e le interruzioni. La data di
                     efficacia non si scrive: la calcola il server dal deposito,
                     dai giorni e dalle interruzioni, così non resta indietro
                     quando se ne aggiunge una. -->
                <div class="form-row">
                    <div>
                        <label>Efficace dopo (giorni dal deposito)</label>
                        <input v-model="pratica.giorni_efficacia" type="number" min="0" max="3650"
                               placeholder="vuoto se non ha un termine; 0 se vale subito" />
                    </div>
                    <div></div>
                </div>

                <div class="interruzioni">
                    <div class="interruzioni-testata">
                        <strong>Interruzioni per integrazioni</strong>
                        <button type="button" class="btn btn-light btn-sm" @click="aggiungiInterruzione">+ Richiesta di integrazione</button>
                    </div>
                    <p v-if="!pratica.interruzioni.length" class="muted">
                        Se l'ufficio chiede integrazioni, la pratica si ferma: i giorni fino all'integrazione
                        spostano in avanti la data di efficacia. Se l'integrazione non arriva entro il termine,
                        la pratica risulta decaduta.
                    </p>
                    <div v-for="(i, n) in pratica.interruzioni" :key="n" class="interruzione">
                        <div>
                            <label>Richiesta il</label>
                            <input v-model="i.richiesta_il" type="date" required />
                        </div>
                        <div>
                            <label>Integrare entro</label>
                            <input v-model="i.termine_il" type="date" />
                        </div>
                        <div>
                            <label>Integrata il</label>
                            <input v-model="i.integrata_il" type="date" />
                        </div>
                        <button type="button" class="btn btn-light btn-sm togli" title="Togli questa interruzione"
                                @click="pratica.interruzioni.splice(n, 1)">✕</button>
                        <input v-model="i.nota" class="nota" placeholder="Che cosa è stato chiesto (facoltativo)" maxlength="500" />
                    </div>
                </div>

                <div class="form-row">
                    <div>
                        <label>Protocollo Comune</label>
                        <input v-model="pratica.protocollo_comune" placeholder="lasciare vuoto se non ancora assegnato" />
                    </div>
                    <div>
                        <label>Protocollo SUAP</label>
                        <input v-model="pratica.protocollo_suap" placeholder="solo se passa dallo sportello unico" />
                    </div>
                </div>

                <label>Descrizione</label>
                <textarea v-model="pratica.descrizione" rows="3"
                          placeholder="Oggetto della pratica, tecnico incaricato, note"></textarea>

                <!-- Il ponte fra il fascicolo e il programma lavori. Sta qui e
                     non nella pianificazione perché è una proprietà della
                     pratica: chi la registra sa se quella data scandisce il
                     cantiere o è un passaggio d'ufficio, e chi guarda il Gantt
                     non lo saprebbe. -->
                <label class="spunta-gantt">
                    <input type="checkbox" v-model="pratica.mostra_nel_gantt" />
                    <span>
                        Mostra come milestone nel Gantt
                        <small class="muted">
                            La data compare come rombo nei diagrammi a date reali di questo
                            cantiere, accanto alle lavorazioni. Resta una pratica: non si
                            trascina e non entra nei computi.
                        </small>
                    </span>
                </label>

                <p v-if="errorePratica" class="error">{{ errorePratica }}</p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="pratica = null">Annulla</button>
                    <button class="btn" :disabled="!praticaValida || salvandoPratica">
                        {{ salvandoPratica ? 'Salvataggio…' : 'Salva' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Il preventivo a forfait. L'importo è obbligatorio e non può essere
             zero: la cifra *è* l'accordo, e un forfait senza cifra lascerebbe
             le lavorazioni agganciate fuori da ogni totale senza dirlo. -->
        <div v-if="preventivo" class="modal-backdrop" @click.self="preventivo = null">
            <form class="modal" @submit.prevent="salvaPreventivo">
                <h3>{{ preventivo.id ? 'Modifica preventivo' : 'Nuovo preventivo a forfait' }}</h3>

                <label>Oggetto</label>
                <input v-model="preventivo.oggetto" required
                       placeholder="Che lavori comprende: impianto elettrico, opere murarie…" />

                <div class="form-row">
                    <div>
                        <label>Impresa o artigiano</label>
                        <select v-model="preventivo.fornitore" required>
                            <option value="">— scegli —</option>
                            <option v-for="f in fornitori" :key="f.chiave" :value="f.chiave">
                                {{ f.nome }}
                            </option>
                        </select>
                    </div>
                    <div>
                        <label>Importo (€)</label>
                        <input v-model="preventivo.importo" type="number" min="0.01" step="0.01"
                               required placeholder="0,00" />
                    </div>
                </div>

                <div class="form-row">
                    <div>
                        <label>Riferimento</label>
                        <input v-model="preventivo.riferimento" placeholder="numero dell'offerta, se ne ha uno" />
                    </div>
                    <div>
                        <label>Data</label>
                        <input v-model="preventivo.data" type="date" />
                    </div>
                </div>

                <label>Note</label>
                <textarea v-model="preventivo.note" rows="3"
                          placeholder="Cosa comprende e cosa no, condizioni, esclusioni"></textarea>

                <p class="muted" style="margin:0;">
                    Le lavorazioni comprese in questo forfait si agganciano qui dalla
                    pianificazione, aprendo la lavorazione: al posto dell'importo si
                    sceglie il preventivo. Il totale non cambia al variare di quante sono
                    — la cifra è pattuita.
                </p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="preventivo = null">Annulla</button>
                    <button class="btn" :disabled="!preventivoValido || salvandoPreventivo">
                        {{ salvandoPreventivo ? 'Salvataggio…' : 'Salva' }}
                    </button>
                </div>
            </form>
        </div>

        <div v-if="eliminazione" class="modal-backdrop" @click.self="eliminazione = false">
            <form class="modal" @submit.prevent="eliminaCantiere">
                <h3>Eliminare «{{ cantiere.nome }}»?</h3>
                <p class="muted" style="margin-top:0;">
                    Non si torna indietro. Per confermare, scrivi il nome del cantiere
                    esattamente com'è:
                </p>
                <div class="form-field">
                    <label>Nome del cantiere</label>
                    <input v-model="confermaNome" autofocus :placeholder="cantiere.nome" />
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="eliminazione = false">Annulla</button>
                    <button class="btn btn-danger" :disabled="!confermaValida || eliminando">
                        {{ eliminando ? 'Eliminazione…' : 'Elimina definitivamente' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Dopo un cambio di condivisione si ricarica il cantiere: l'elenco
             «Condiviso con» e i permessi (un passaggio di proprietà toglie le
             impostazioni a chi l'ha ceduta). Chi è uscito da solo torna
             all'elenco: questa pagina non la può più vedere. -->
        <ShareModal v-if="condividi" resource="cantieri" :id="id" with-capabilities
                    :title="cantiere.nome" @close="condividi = false" @changed="loadCantiere"
                    @uscito="router.push({ name: 'cantieri' })" />
    </div>
</template>

<style scoped>
.scelta-piano { display: inline-flex; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; margin-bottom: 10px; background: #fff; }
.scelta-piano button { border: 0; background: none; padding: 7px 14px; cursor: pointer; font-size: .9rem; color: #44505d; }
.scelta-piano button.attiva { background: var(--primary); color: #fff; }
.legenda-documenti { display: flex; flex-direction: column; gap: 8px; }
.legenda-documenti .piccolo { font-size: .85rem; }

/* Una sezione spenta.
   Si smorza quello che segnala — i puntini (ci pensa `StatoDot`) e le date in
   pastiglia — e non il resto: il nome, la spunta e i pulsanti devono restare
   leggibili, perché è da lì che la si riaccende. Un riquadro sbiadito per
   intero si legge come «rotto», non come «per ora non mi riguarda». */
.sezione-spenta table .badge { opacity: .38; }

.pill-spento {
    margin-left: 8px;
    background: #eef0f2;
    color: #5d6873;
    font-weight: 500;
}

/* La spunta sta accanto a «Rimuovi dal cantiere» perché sono la stessa
   domanda a due gradi: questa impresa qui ci lavora ancora? */
.azioni-sezione { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }

/* L'anteprima della mail: larga quanto basta a leggere il testo a righe intere. */
.modal.sollecito { max-width: 640px; }
.sollecito textarea { font-family: inherit; line-height: 1.5; }
.indirizzi-sollecito { display: flex; flex-direction: column; gap: 8px; margin-bottom: 6px; }
.gruppo-sollecito { display: flex; flex-direction: column; gap: 3px; }
.chi-sollecito { font-size: .9rem; }
.indirizzi-sollecito .spunta { padding-left: 2px; }

/* L'icona del bottone: disegnata a tratto, alta quanto il testo, e del suo
   colore. Il carattere ✉ veniva diverso su ogni sistema, e piccolo. */
.icona-mail {
    width: 17px;
    height: 17px;
    flex: none;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
    vertical-align: -3px;
    margin-right: 5px;
}
/* Come le spunte dei presenti nei verbali: la casella accanto all'indirizzo,
   non un campo largo quanto il modale. */
.indirizzi-sollecito .spunta { font-weight: 400; display: flex; align-items: center; gap: 6px; margin: 0; }
.indirizzi-sollecito .spunta input { width: auto; flex: 0 0 auto; }
.errore-sollecito { color: var(--rosso); margin: 8px 0 0; }

.attivo {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: .86rem;
    color: #5d6873;
    cursor: pointer;
    white-space: nowrap;
}
.attivo input { margin: 0; cursor: pointer; }

/* Le tre figure del cantiere: in fila su uno schermo largo, in colonna su un
   telefono. Sono tre riquadri di tre campi, affiancarli a forza li renderebbe
   illeggibili. */
.spunta-pubblico { display: flex; align-items: center; gap: 6px; font-weight: 600; margin: 22px 0 2px; }
/* Lo stile dei campi del modulo allarga ogni input a tutta riga: la spunta
   no, sta accanto alla sua scritta. */
.spunta-pubblico input { width: auto; flex: none; margin: 0; }
.form-row.tre { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; align-items: start; }
@media (max-width: 900px) { .form-row.tre { grid-template-columns: 1fr; } }
/* --- Riepilogo del cantiere --- */

.dati {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 12px 24px;
    margin: 0;
}

.dati > div { min-width: 0; }
.dati > div.larga { grid-column: 1 / -1; }

.dati dt {
    font-size: .78rem;
    letter-spacing: .04em;
    text-transform: uppercase;
    color: #6b7280;
    margin-bottom: 2px;
}

.dati dd { margin: 0; font-size: 14px; }
.dati dd a { margin-left: 6px; }
.dati dd.testo { white-space: pre-line; line-height: 1.5; }

.condivisi { list-style: none; margin: 0; padding: 0; font-size: 14px; }
.condivisi li { padding: 3px 0; }
.condivisi .muted { margin-left: 8px; }
.condivisi .badge { margin-left: 8px; }

/* Sei linguette su uno schermo stretto vanno a capo comunque: rimpicciolirle
   evita che occupino tre righe prima ancora del contenuto. */
@media (max-width: 640px) {
    .linguetta { padding: 8px 10px; font-size: .85rem; }
}

/* --- Pratiche edilizie --- */

/* La tabella ha sei colonne e i numeri di protocollo non si accorciano: su
   schermo stretto scorre dentro la scheda invece di allargare la pagina. */
.pratiche-tabella { overflow-x: auto; }
.pratiche-tabella table { font-size: 14px; }
.pratiche-tabella .nowrap { white-space: nowrap; }
.pratiche-tabella .testo { white-space: pre-line; }
.stato-pratica { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12.5px; white-space: nowrap; }
.stato-pratica.attesa { background: #eef3f9; color: #1f3a5f; }
.stato-pratica.efficace { background: #e3f4e8; color: #1f6b3a; }
.stato-pratica.interrotta { background: #fff4d6; color: #7a5600; }
.stato-pratica.decaduta { background: #fde4e1; color: #a12a1c; font-weight: 600; }
.sospensione { display: block; font-size: 11.5px; margin-top: 2px; }
.interruzioni { border: 1px solid var(--border); border-radius: 8px; padding: 8px 10px; margin: 6px 0 10px; }
.interruzioni-testata { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.interruzioni p { margin: 6px 0 0; font-size: .85rem; }
.interruzione { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) auto; gap: 6px 8px; align-items: end; padding-top: 8px; margin-top: 8px; border-top: 1px dashed var(--border); }
.interruzione label { font-size: .8rem; }
.interruzione .nota { grid-column: 1 / -1; }
.interruzione .togli { margin-bottom: 2px; }
@media (max-width: 560px) {
    .interruzione { grid-template-columns: minmax(0, 1fr); }
    .interruzione .togli { justify-self: end; }
}

/* Il rombo delle pratiche portate nel diagramma: lo stesso segno che il Gantt
   usa per le milestone, nel colore istituzionale con cui le disegna. */
.rombo-gantt {
    margin-left: 5px;
    font-size: 11px;
    color: var(--primary);
    vertical-align: 1px;
}

/* La spunta del Gantt nel modulo della pratica: la casella accanto alla
   frase, e sotto la frase la conseguenza. Un `label` di riga la
   scriverebbe in grassetto sopra la casella, come fosse un campo. */
.spunta-gantt {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    margin-top: 12px;
    font-weight: 400;
}

.spunta-gantt input { width: auto; margin-top: 3px; }
.spunta-gantt small { display: block; margin-top: 2px; font-size: .8rem; }

/* Le stesse regole della tabella delle pratiche: una tabella che deborda
   scorre da sola invece di allargare la pagina. */
.tabella-scorrevole { overflow-x: auto; }
.tabella-scorrevole table { font-size: 14px; }
.tabella-scorrevole .nowrap { white-space: nowrap; }
.tabella-scorrevole .testo { white-space: pre-line; }
.tabella-scorrevole .numero { text-align: right; }

/* Il riepilogo degli importi: tre cifre in fila, che vanno una sotto l'altra
   quando lo schermo non le tiene. Il totale è la prima perché è quella che si
   cerca; le altre due dicono da dove viene. */
.riepilogo-importi {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 32px;
    margin-bottom: 12px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--bordo, #e3e6ea);
}

.riepilogo-importi .voce {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.riepilogo-importi .etichetta {
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--muted, #7a8794);
}

.riepilogo-importi strong { font-size: 18px; }

.riepilogo-importi .avvertenza {
    flex-basis: 100%;
    margin: 0;
    font-size: 13px;
}

.azioni-riga {
    white-space: nowrap;
    text-align: right;
}

.azioni-riga .btn + .btn { margin-left: 6px; }

/* Linguette: lo stesso cantiere visto dai moduli attivi. */
.linguette {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin: 16px 0 14px;
    border-bottom: 1px solid var(--border);
}

.linguetta {
    padding: 9px 16px;
    border: 1px solid var(--border);
    border-bottom: 0;
    border-radius: 8px 8px 0 0;
    background: #eef1f5;
    color: #5d6873;
    font-size: 13.5px;
    font-weight: 600;
    cursor: pointer;
    /* Scende di un pixel per coprire il bordo del contenitore: è ciò che dà
       l'effetto della linguetta agganciata al contenuto. */
    margin-bottom: -1px;
}

.linguetta.attiva {
    background: #fff;
    color: var(--primary);
    border-bottom: 1px solid #fff;
}

/* La carica ufficiale si distingue dall'incarico libero: è una nomina, non una
   descrizione, e sul cantiere pesa di più. */
.associati .pill.carica {
    background: var(--primary);
    color: #fff;
    font-weight: 600;
}

.nota-figura { font-size: 11.5px; font-style: italic; }

/* Sul telefono il campo di ricerca va su una riga sua: accanto a ruolo, colore
   e bottone restava largo pochi pixel, e in un campo in cui si scrive non si
   leggeva nemmeno quello che si stava scrivendo. */
@media (max-width: 640px) {
    .riga-associa { flex-wrap: wrap; }
    .riga-associa > :first-child { flex: 1 1 100% !important; }
}

/* Quando la ricerca non trova niente: dice dove si aggiunge quello che manca,
   invece di lasciare un bottone «Aggiungi» che non fa niente. */
.nota-anagrafica {
    margin: 8px 0 0;
    padding: 8px 10px;
    border-left: 3px solid var(--arancione);
    border-radius: 0 6px 6px 0;
    background: #fcefd9;
    font-size: .84rem;
    color: #5d4a1f;
}

.nota-anagrafica a { font-weight: 600; }

/* La foto in testa ai dati del cantiere, con le azioni accanto. */
.foto-cantiere { display: flex; align-items: center; gap: 14px; margin: 4px 0 14px; }
.foto-cantiere-azioni { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; }
.foto-cantiere-azioni small { flex-basis: 100%; }
.come-pulsante { display: inline-flex; align-items: center; cursor: pointer; margin: 0; }
.nascosto { display: none; }

/* Elenco delle imprese e degli artigiani associati al cantiere. */
.associati { list-style: none; margin: 0; padding: 0; }

.associati li {
    display: flex;
    align-items: center;
    gap: 9px;
    flex-wrap: wrap;
    padding: 9px 0;
    border-top: 1px solid #f1f4f7;
}

.associati li:first-child { border-top: 0; }

.associato-nome { font-weight: 600; }

/* Il colore con cui il modulo pianificazione dipinge le loro lavorazioni:
   si vede e si cambia nello stesso punto. */
.colore {
    width: 26px;
    height: 26px;
    padding: 0;
    border: 1px solid var(--border);
    border-radius: 6px;
    flex: 0 0 auto;
    cursor: pointer;
    background: none;
}

.associati li .btn { margin-left: auto; }

/* Riquadro dell'eliminazione: si distingue dagli altri prima ancora di
   leggerlo, così non lo si scorre per errore. */
.pericolo {
    border-color: #f3c9c5;
    background: #fffafa;
    margin-top: 24px;
}

.pericolo h3 { color: var(--rosso); }

.scelta-modulo {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    margin: 8px 0;
    font-weight: 400;
    cursor: pointer;
}

.scelta-modulo input { width: auto; margin-top: 3px; }
.scelta-modulo small { display: block; font-size: 12.5px; }
.anteprima-intestazione { margin-top: 12px; padding: 10px 12px; border: 1px solid #e2e6ec; border-radius: 8px; background: #fafbfc; }
.anteprima-intestazione .riga { display: flex; align-items: center; gap: 12px; margin-top: 6px; }
.anteprima-intestazione img { max-height: 44px; max-width: 160px; }

.elenco-perdite {
    margin: 0 0 12px;
    padding-left: 20px;
    line-height: 1.7;
}
</style>

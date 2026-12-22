<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { linguaAttiva } from '../i18n';
import { formatData, formatDataOra } from '../lib/format';
import { usaFoto } from '../lib/foto';
import NomeAnagrafica from './NomeAnagrafica.vue';
import Recapito from './Recapito.vue';
import TestoFormattato from './TestoFormattato.vue';
import Citazione from './Citazione.vue';
import { spezzaCitazioni } from '../lib/citazioni';
import TestoConLink from './TestoConLink.vue';

/**
 * I verbali di un cantiere, di una specie sola.
 *
 * Lo stesso componente serve i **verbali di sopralluogo** (modulo sicurezza) e
 * i **verbali di cantiere** (modulo verbali): la forma è la stessa — una data,
 * chi c'era, un testo, le foto, i destinatari — e cambia chi li legge e perché.
 * Due componenti identici resterebbero identici finché qualcuno non aggiorna
 * solo uno dei due.
 *
 * Quello che cambia davvero è dentro `SPECIE`, e sono poche righe: come si
 * chiamano, cosa suggerisce il campo vuoto, e se si possono riprendere punti
 * dalla lista note — che ha senso in una riunione di cantiere e non in un
 * sopralluogo sulla sicurezza.
 */
const props = defineProps({
    cantiereId: { type: [Number, String], required: true },
    tipo: { type: String, required: true },
    // Il cantiere per intero: arriva già caricato con le sue imprese, i suoi
    // artigiani e i contatti dei tecnici, e da qui escono tre cose — chi si
    // può spuntare come presente, chi riceverà il verbale, e la rubrica per
    // l'autocompletamento dei destinatari aggiuntivi.
    cantiere: { type: Object, default: () => ({}) },
    // Chi non può scriverli li apre solo per leggerli: per i sopralluoghi
    // serve il permesso sulla sicurezza del cantiere.
    modificabile: { type: Boolean, default: true },
    // Il verbale da aprire appena l'elenco è arrivato: lo chiede la ricerca
    // globale, che porta a un verbale e non a una linguetta da sfogliare.
    daAprire: { type: [Number, String], default: null },
});

const emit = defineEmits(['aperto']);

const imprese = computed(() => props.cantiere.imprese ?? []);
const artigiani = computed(() => props.cantiere.artigiani ?? []);

const SPECIE = {
    sicurezza: {
        titolo: 'Verbali di sopralluogo',
        spiegazione: 'Il verbale viene inviato sempre a committente, direttore lavori, CSE e imprese presenti.',
        // Sopra il campo dei destinatari aggiuntivi: la stessa frase, più
        // l'invito a usare il campo che le sta sotto.
        destinatari: 'Il verbale viene inviato sempre a committente, direttore lavori, CSE e imprese presenti. '
            + 'Se vuoi aggiungere altri destinatari inseriscili qui:',
        vuoto: 'Nessun verbale. Creane uno per registrare un sopralluogo.',
        esempioTitolo: 'Es. Sopralluogo settimanale',
        conNote: false,
        // Le verifiche ricorrenti del cantiere: il sopralluogo è l'unico
        // posto in cui se ne dà l'esito.
        conVerifiche: true,
    },
    cantiere: {
        // Lo stesso nome della linguetta che li apre.
        titolo: 'Verbali DL',
        // Il CSE no: una riunione sui tempi e sulle varianti non è materia sua
        // (vedi VerbaleController::destinatari).
        spiegazione: 'Il verbale viene inviato sempre a committente, direttore lavori e imprese presenti.',
        destinatari: 'Il verbale viene inviato sempre a committente, direttore lavori e imprese presenti. '
            + 'Se vuoi aggiungere altri destinatari inseriscili qui:',
        vuoto: 'Nessun verbale. Creane uno per registrare una riunione o una visita.',
        esempioTitolo: 'Es. Riunione di coordinamento',
        conNote: true,
        conVerifiche: false,
    },
    // I provvedimenti del CSE (art. 92 D.Lgs. 81/2008): contestazione,
    // segnalazione al committente, comunicazione all'ASL, sospensione,
    // ripresa. Stessa forma dei verbali, qualche campo in più, e un esito da
    // registrare dopo l'invio. Vedi App\Support\ProvvedimentiCse.
    provvedimento: {
        titolo: 'Provvedimenti del CSE',
        spiegazione: 'Contestazioni scritte, segnalazioni al committente, comunicazioni all\'ASL, sospensioni per pericolo grave e imminente: la traccia di quello che il coordinatore ha fatto, e in che ordine, che l\'organo di vigilanza chiede di vedere.',
        destinatari: 'Se vuoi aggiungere altri destinatari inseriscili qui:',
        vuoto: 'Nessun provvedimento. Quando un\'impresa non rispetta il PSC, si comincia da una contestazione scritta.',
        esempioTitolo: 'Es. Parapetti mancanti al secondo piano',
        conNote: false,
        conVerifiche: false,
        conProvvedimento: true,
        nuovo: '+ Nuovo provvedimento',
    },
};

const specie = computed(() => SPECIE[props.tipo] ?? SPECIE.sicurezza);

// --- I provvedimenti del CSE ------------------------------------------------

/**
 * Il catalogo arriva dal server (`ProvvedimentiCse`): è la legge, e una copia
 * qui finirebbe per dire un'altra cosa al primo ritocco.
 */
const catalogo = ref(null);

async function caricaCatalogo() {
    if (!specie.value.conProvvedimento || catalogo.value) return;

    try {
        catalogo.value = (await api.get('/provvedimenti-cse/catalogo')).data;
    } catch (e) {
        catalogo.value = { specie: [], esiti: {}, proposte: [], inosservanze: [] };
    }
}

const specieProvvedimento = computed(() => Object.fromEntries((catalogo.value?.specie ?? []).map((x) => [x.chiave, x])));
const nomeProvvedimento = (k) => specieProvvedimento.value[k]?.nome ?? 'Provvedimento';
const esitiDi = (k) => catalogo.value?.esiti?.[k] ?? [];
const nomeEsito = (k, e) => esitiDi(k).find((x) => x.chiave === e)?.nome ?? e;

/** Su quale provvedimento si sta lavorando, e che cosa chiede. */
const prov = computed(() => verbale.value?.provvedimento ?? null);
const conInosservanze = computed(() => ['contestazione', 'segnalazione', 'comunicazione'].includes(prov.value));
const conInteressati = computed(() => prov.value !== 'segnalazione' && prov.value !== 'comunicazione');

/** I provvedimenti a cui questo può fare seguito: gli altri di questo cantiere. */
const possibiliPrecedenti = computed(() => verbali.value.filter((v) => v.id !== verbale.value?.id));

/** L'esito che si sta scrivendo sotto un provvedimento inviato: id => campi. */
const esitoInCorso = ref({});

function apriEsito(v) {
    esitoInCorso.value = {
        ...esitoInCorso.value,
        [v.id]: { esito: v.esito ?? '', esito_il: v.esito_il ?? new Date().toISOString().slice(0, 10), esito_note: v.esito_note ?? '' },
    };
}

async function salvaEsito(v) {
    const campi = esitoInCorso.value[v.id];
    errore.value = '';

    try {
        await api.put(`/verbali/${v.id}/esito`, {
            esito: campi.esito || null,
            esito_il: campi.esito ? campi.esito_il : null,
            esito_note: campi.esito_note || null,
        });
        annullaEsito(v);
        await carica();
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

function annullaEsito(v) {
    const { [v.id]: _, ...resto } = esitoInCorso.value;
    esitoInCorso.value = resto;
}

/** Il passo dopo che l'esito propone, se non è già stato scritto. */
function seguitoProposto(v) {
    const seguito = esitiDi(v.provvedimento).find((x) => x.chiave === v.esito)?.seguito
        ?? (v.provvedimento === 'sospensione' && !v.esito ? 'ripresa' : null);

    if (!seguito || (v.seguiti ?? []).some((x) => x.provvedimento === seguito)) return null;

    return seguito;
}

/**
 * Un provvedimento nuovo che discende da questo: la segnalazione dalla
 * contestazione, la ripresa dalla sospensione. Si porta dietro le imprese
 * interessate e le inosservanze, che sono le stesse — riscriverle è il modo
 * di sbagliarne una.
 */
function nuovoSeguito(v, quale) {
    nuovo();
    Object.assign(verbale.value, {
        provvedimento: quale,
        precedente_id: v.id,
        titolo: v.titolo || '',
        imprese_presenti: (v.imprese_presenti || []).map((i) => i.id),
        artigiani_presenti: (v.artigiani_presenti || []).map((a) => a.id),
        inosservanze: [...(v.inosservanze || [])],
    });
    // Il seguito appena proposto non è ancora una bozza: lo diventa alla
    // prima modifica di chi lo scrive.
    fissaPartenza();
}

const verbali = ref([]);
const verbale = ref(null);      // il form aperto, null = chiuso
const note = ref([]);           // le note del cantiere, per i punti da riprendere
const tagInput = ref('');
const emailInput = ref('');
const salvando = ref(false);
const inviando = ref(false);
const caricandoFoto = ref(false);
const fotoInCorso = ref(''); // «2 di 5» mentre ne partono più d'una
const scaricando = ref(null);   // l'id del verbale il cui PDF si sta preparando
const errore = ref('');

/** Se il menu dei suggerimenti è aperto: si apre scrivendo e col tasto giù. */
const suggerimentiAperti = ref(false);

/**
 * Le persone citate con @ nel contenuto, una volta sola ciascuna.
 *
 * Il contenuto si legge in un campo di testo anche quando il verbale è chiuso,
 * e lì una citazione resta scritta per intero e non si tocca: le persone
 * citate si ripetono sotto, toccabili, così i recapiti sono a un tocco anche
 * rileggendo un verbale di mesi fa.
 */
const citati = computed(() => {
    const visti = new Map();

    for (const p of spezzaCitazioni(verbale.value?.contenuto ?? '')) {
        if (p.citazione) visti.set(`${p.citazione.tipo}:${p.citazione.id}:${p.citazione.nome}`, p.citazione);
    }

    return [...visti.values()];
});

/**
 * Le imprese e gli artigiani citati nel contenuto che il verbale non lo
 * ricevono: si propone di aggiungerli ai destinatari.
 *
 * Chi viene chiamato in causa in un verbale di solito lo deve leggere, e
 * l'impresa citata perché non era in riunione è proprio quella che altrimenti
 * resta fuori. Si propone e non si aggiunge da sé: citare qualcuno non vuol
 * dire per forza mandargli il verbale.
 *
 * Solo chi sta nell'anagrafica del cantiere: è da lì che si hanno gli
 * indirizzi. Sparisce appena uno dei suoi indirizzi riceve il verbale, per
 * regola o perché aggiunto a mano.
 */
const citatiDaProporre = computed(() => {
    if (!verbale.value || verbale.value.readonly) return [];

    const aggiunti = new Set((verbale.value.email_extra ?? []).map((e) => e.trim().toLowerCase()));
    const riceve = (email) => {
        const e = email.trim().toLowerCase();

        return aggiunti.has(e) || giaDestinatari.value.has(e);
    };
    const visti = new Set();
    const proposti = [];

    for (const c of citati.value) {
        const chiave = `${c.tipo}:${c.id}`;

        if (visti.has(chiave)) continue;
        visti.add(chiave);

        const elenco = c.tipo === 'impresa' ? imprese.value : c.tipo === 'artigiano' ? artigiani.value : null;
        const scheda = elenco?.find((x) => x.id === c.id);
        const indirizzi = (scheda?.indirizzi_email ?? []).filter((r) => typeof r.email === 'string' && r.email.includes('@'));

        if (!indirizzi.length || indirizzi.some((r) => riceve(r.email))) continue;

        proposti.push({
            chiave,
            nome: c.tipo === 'impresa' ? etichettaImpresa(scheda) : etichettaArtigiano(scheda),
            indirizzi,
        });
    }

    return proposti;
});

function aggiungiCitato(email) {
    if (!verbale.value.email_extra.includes(email)) verbale.value.email_extra.push(email);
}

/** Il riferimento alla textarea del contenuto: serve a infilarci i richiami. */
const areaContenuto = ref(null);

/**
 * Le anteprime delle foto.
 *
 * Le foto non stanno a un indirizzo pubblico: si prendono dall'API con il
 * token e diventano object URL, che vanno revocati a mano — se ne occupa
 * `usaFoto`. Qui si caricano **tutte** aprendo il verbale, e non a richiesta
 * come nelle cose da fare: il numero della foto è quello con cui la si richiama
 * nel testo, e sceglierlo senza vedere le foto è indovinare. Il server manda la
 * copia rimpicciolita, quindi sono qualche centinaio di kilobyte l'una.
 */
const { urls: anteprime, commuta: caricaAnteprima, dimentica: scordaAnteprima } = usaFoto();

function mostraAnteprime(id, foto) {
    for (const f of foto) {
        if (!anteprime.value[f.id]) caricaAnteprima(f.id, `/verbali/${id}/foto/${f.id}`);
    }
}

const etichettaImpresa = (i) => i.ragione_sociale || i.label || `impresa ${i.id}`;
const etichettaArtigiano = (a) => (a.label || `${a.cognome ?? ''} ${a.nome ?? ''}`).trim() || `artigiano ${a.id}`;

async function carica() {
    try {
        const { data } = await api.get(`/cantieri/${props.cantiereId}/verbali`, { params: { tipo: props.tipo } });
        verbali.value = data;
    } catch (e) {
        // Chi non ha il modulo su questo cantiere non deve vedere un errore
        // rosso: la scheda semplicemente non ha niente da mostrargli.
        verbali.value = [];
    }
}

async function caricaNote() {
    if (!specie.value.conNote) return;

    try {
        note.value = (await api.get(`/cantieri/${props.cantiereId}/note`)).data;
    } catch (e) {
        note.value = [];
    }
}

// --- Le verifiche ricorrenti --------------------------------------------

/** L'elenco del cantiere, ripreso ogni volta che si apre un verbale. */
const verificheCantiere = ref([]);

async function caricaVerifiche() {
    try {
        verificheCantiere.value = (await api.get(`/cantieri/${props.cantiereId}/verifiche`)).data.verifiche;
    } catch (e) {
        verificheCantiere.value = [];
    }
}

/**
 * Le righe delle verifiche nel modulo del verbale.
 *
 * Su una bozza sono quelle dell'elenco del cantiere di adesso, con l'esito
 * già dato se c'è, più quelle già compilate la cui verifica è stata tolta
 * dall'elenco nel frattempo: chi le aveva scritte non le perde. Su un verbale
 * inviato restano solo quelle registrate, con il testo di allora.
 */
async function preparaVerifiche(v) {
    if (!specie.value.conVerifiche) return;

    const salvati = v.esiti_salvati ?? [];
    const riga = (e, extra = {}) => ({
        chiave: `e${e.id}`, verifica_id: e.verifica_id, esito_id: e.id,
        descrizione: e.descrizione, esito: e.esito, commento: e.commento ?? '', ...extra,
    });

    if (v.readonly) {
        v.verifiche = salvati.map((e) => riga(e));
        return;
    }

    await caricaVerifiche();

    // Il verbale potrebbe essere stato chiuso, o un altro aperto, mentre
    // l'elenco arrivava.
    if (verbale.value?.chiaveApertura !== v.chiaveApertura) return;

    // L'elenco che arriva cambia il payload ma non è una modifica di chi
    // scrive: se prima non c'era niente da salvare, non c'è nemmeno adesso.
    const eraPulito = !sporco();

    const perVerifica = new Map(salvati.filter((e) => e.verifica_id !== null).map((e) => [e.verifica_id, e]));
    const inElenco = new Set(verificheCantiere.value.map((x) => x.id));

    verbale.value.verifiche = [
        ...verificheCantiere.value.map((x) => {
            const e = perVerifica.get(x.id);
            return {
                chiave: `v${x.id}`, verifica_id: x.id, esito_id: e?.id ?? null,
                descrizione: x.descrizione, esito: e?.esito ?? null, commento: e?.commento ?? '',
                ultimo: x.ultimo_esito,
            };
        }),
        ...salvati.filter((e) => e.verifica_id === null || !inElenco.has(e.verifica_id))
            .map((e) => riga(e, { verifica_id: null, tolta: true })),
    ];

    if (eraPulito) ultimoSalvato = istantanea();
}

/** Un secondo tocco sullo stesso esito lo toglie: nessuno dei due è obbligatorio. */
function scegliEsito(r, esito) {
    r.esito = r.esito === esito ? null : esito;
}

let aperture = 0;

onMounted(async () => {
    caricaNote();
    caricaCatalogo();
    await carica();
    apriRichiesto();
});

// Una seconda ricerca dalla stessa pagina cambia solo il verbale chiesto: il
// componente resta montato, e l'elenco va ripreso perché il verbale potrebbe
// essere nato dopo.
watch(() => props.daAprire, async (id) => {
    if (id === null || id === undefined || id === '') return;
    await carica();
    apriRichiesto();
});

/**
 * Apre il verbale chiesto, come lo aprirebbe il suo pulsante nell'elenco:
 * in modifica la bozza di chi può scriverla, in lettura tutto il resto. Se non
 * c'è — cancellato nel frattempo — resta l'elenco, che è già una risposta.
 */
function apriRichiesto() {
    if (props.daAprire === null || props.daAprire === undefined || props.daAprire === '') return;

    const v = verbali.value.find((x) => String(x.id) === String(props.daAprire));

    // Solo se è suo: sulla linguetta Sicurezza stanno sia i sopralluoghi sia
    // i provvedimenti, e il primo dei due elenchi che arriva non deve
    // dimenticare la richiesta prima che l'altro l'abbia cercata.
    if (!v) return;

    apri(v, v.stato === 'inviato' || !props.modificabile);
    emit('aperto');
}

function vuoto() {
    return {
        id: null,
        data_verbale: new Date().toISOString().slice(0, 10),
        titolo: '',
        contenuto: '',
        tags: [],
        email_extra: [],
        indirizzi_scelti: {},
        imprese_presenti: [],
        artigiani_presenti: [],
        punti_nota: [],
        foto: [],
        stato: 'bozza',
        readonly: false,
        destinatari: [],
        inviato_at: null,
        // null finché l'elenco del cantiere non è arrivato: un salvataggio in
        // quel momento non deve cancellare gli esiti già scritti.
        verifiche: null,
        esiti_salvati: [],
        provvedimento: specie.value.conProvvedimento ? 'contestazione' : null,
        inosservanze: [],
        proposte: [],
        termine_adeguamento: null,
        precedente_id: null,
        chiaveApertura: ++aperture,
    };
}

function nuovo() {
    tagInput.value = '';
    emailInput.value = '';
    errore.value = '';
    verbale.value = vuoto();
    fissaPartenza();
    preparaVerifiche(verbale.value);
    // Le note possono essere cambiate da quando si è aperta la scheda: chi apre
    // un verbale per riprenderle vuole quelle di adesso.
    caricaNote();
}

function apri(v, soloLettura) {
    tagInput.value = '';
    emailInput.value = '';
    errore.value = '';

    verbale.value = {
        id: v.id,
        data_verbale: v.data_verbale,
        titolo: v.titolo || '',
        contenuto: v.contenuto || '',
        tags: [...(v.tags || [])],
        email_extra: [...(v.email_extra || [])],
        indirizzi_scelti: JSON.parse(JSON.stringify(v.indirizzi_scelti || {})),
        imprese_presenti: (v.imprese_presenti || []).map((i) => i.id),
        artigiani_presenti: (v.artigiani_presenti || []).map((a) => a.id),
        punti_nota: (v.punti_nota || []).map((p) => p.nota_id).filter((id) => id !== null),
        foto: [...(v.foto || [])],
        // I punti come sono stati salvati: sono l'istantanea, e su un verbale
        // inviato è l'unica cosa che resta se la nota è stata cancellata.
        punti_salvati: [...(v.punti_nota || [])],
        stato: v.stato,
        readonly: soloLettura || v.stato === 'inviato',
        // Chi l'ha ricevuto davvero: l'elenco lo fissa il server al momento
        // dell'invio, e da lì in poi è un fatto, non una previsione.
        destinatari: [...(v.destinatari || [])],
        inviato_at: v.inviato_at,
        verifiche: null,
        esiti_salvati: [...(v.esiti_verifiche || [])],
        provvedimento: v.provvedimento ?? null,
        inosservanze: [...(v.inosservanze || [])],
        proposte: [...(v.proposte || [])],
        termine_adeguamento: v.termine_adeguamento ?? null,
        precedente_id: v.precedente_id ?? null,
        chiaveApertura: ++aperture,
    };

    fissaPartenza();
    preparaVerifiche(verbale.value);
    mostraAnteprime(v.id, v.foto || []);
    caricaNote();
}

function aggiungiTag() {
    const t = tagInput.value.trim();
    if (t && !verbale.value.tags.includes(t)) verbale.value.tags.push(t);
    tagInput.value = '';
}

function rimuoviTag(t) {
    if (!confirm(`Togliere il tag «${t}» da questo verbale?`)) return;
    verbale.value.tags = verbale.value.tags.filter((x) => x !== t);
}

function aggiungiEmail() {
    const e = emailInput.value.trim();
    if (e && !verbale.value.email_extra.includes(e)) verbale.value.email_extra.push(e);
    emailInput.value = '';
}

function rimuoviEmail(e) {
    if (!confirm(`Togliere ${e} dai destinatari?`)) return;
    verbale.value.email_extra = verbale.value.email_extra.filter((x) => x !== e);
}

// --- La rubrica del cantiere -------------------------------------------

/**
 * Tutti gli indirizzi che il cantiere conosce: i tecnici e le anagrafiche.
 *
 * Serve perché il caso vero è questo: l'impresa dei serramenti non era in
 * riunione — quindi non si spunta fra i presenti — ma il verbale lo deve
 * ricevere lo stesso, e il suo indirizzo sta già nell'anagrafica. Batterlo a
 * mano vuol dire andarselo a cercare in un'altra scheda e sbagliarlo.
 */
const rubrica = computed(() => {
    const c = props.cantiere ?? {};

    // Un'anagrafica con tre indirizzi dà tre voci: nella rubrica si sceglie un
    // indirizzo, e l'etichetta dice quale — «amministrazione», «verbali».
    const perIndirizzo = (nome, ruolo, indirizzi) => (indirizzi ?? []).map((r) => ({
        nome,
        ruolo: r.etichetta ? `${ruolo} · ${r.etichetta}` : ruolo,
        email: r.email,
    }));

    const voci = [
        { nome: c.committente, ruolo: 'committente', email: c.committente_email },
        ...perIndirizzo(c.direttore_lavori_nome, 'direttore lavori', c.direttore_lavori?.indirizzi_email),
        ...perIndirizzo(c.csp_nome, 'CSP', c.csp?.indirizzi_email),
        ...perIndirizzo(c.cse_nome, 'CSE', c.cse?.indirizzi_email),
        ...imprese.value.flatMap((i) => perIndirizzo(etichettaImpresa(i), 'impresa', i.indirizzi_email)),
        ...artigiani.value.flatMap((a) => perIndirizzo(etichettaArtigiano(a), 'artigiano', a.indirizzi_email)),
        // I contatti utili del cantiere: l'amministratore di condominio, il
        // committente tecnico, chiunque sia stato annotato lì con un indirizzo.
        // Stanno nella rubrica e non fra i destinatari automatici, ed è
        // voluto: a un ufficio tecnico il verbale si manda quando serve, e
        // mandarglieli tutti e' il modo di farglieli smettere di leggere.
        ...(c.contatti_utili ?? []).map((k) => ({
            nome: k.etichetta,
            ruolo: k.ruolo || 'contatto del cantiere',
            email: k.recapito_email,
        })),
    ];

    // Un contatto senza indirizzo non è un destinatario: nella rubrica di un
    // verbale non ha niente da fare.
    const validi = voci.filter((v) => typeof v.email === 'string' && v.email.includes('@'));

    // Lo stesso indirizzo può stare su due righe dell'anagrafica — il
    // direttore lavori che è anche il CSE, per dire. Una voce sola, o il menu
    // offrirebbe due volte la stessa cosa.
    const visti = new Set();

    return validi.filter((v) => {
        const chiave = v.email.trim().toLowerCase();

        if (visti.has(chiave)) return false;

        visti.add(chiave);

        return true;
    }).map((v) => ({ ...v, email: v.email.trim(), nome: v.nome || v.email.trim() }));
});

/**
 * Chi riceverà il verbale comunque, senza bisogno di aggiungerlo.
 *
 * È la stessa regola del server (`VerbaleController::destinatari`), tradotta
 * qui per poterla **mostrare**: chi è già dentro non si offre come aggiunta, e
 * lo si dice invece di lasciarlo sparire dall'elenco senza spiegazione.
 *
 * Cambia mentre si spuntano i presenti, ed è giusto: togliendo un'impresa dai
 * presenti il suo indirizzo torna disponibile fra le aggiunte.
 */
const giaDestinatari = computed(() => {
    const c = props.cantiere ?? {};

    // Il committente riceve tutto tranne la comunicazione all'ASL, che parla
    // di lui.
    const conCommittente = verbale.value?.provvedimento !== 'comunicazione';
    const indirizzi = [
        conCommittente ? c.committente_email : null,
        ...soggettiDestinatari.value.flatMap((s) => indirizziCheRicevono(s)),
    ];

    return new Set(indirizzi
        .filter((e) => typeof e === 'string' && e.includes('@'))
        .map((e) => e.trim().toLowerCase()));
});

// --- A quali indirizzi di ciascuno --------------------------------------

/**
 * Chi riceve il verbale per anagrafica: direttore lavori, CSE sui soli
 * sopralluoghi, imprese presenti. È la regola di
 * `VerbaleController::destinatari()` — qui serve a chiedere, per chi ha più
 * indirizzi, a quali mandarlo.
 *
 * Lo stesso tecnico può essere direttore lavori e CSE: una voce sola, o la
 * domanda si farebbe due volte per la stessa persona.
 */
const soggettiDestinatari = computed(() => {
    const c = props.cantiere ?? {};
    const soggetti = [];

    const aggiungi = (chiave, nome, ruolo, indirizzi) => {
        const gia = soggetti.find((x) => x.chiave === chiave);

        if (gia) {
            gia.ruolo = `${gia.ruolo} e ${ruolo}`;
            return;
        }

        soggetti.push({ chiave, nome, ruolo, indirizzi: indirizzi ?? [] });
    };

    // I provvedimenti hanno regole loro (VerbaleController::destinatariProvvedimento).
    if (specie.value.conProvvedimento) {
        const p = verbale.value?.provvedimento;

        if (p !== 'segnalazione' && p !== 'comunicazione') {
            const interessate = new Set(verbale.value?.imprese_presenti ?? []);
            const interessati = new Set(verbale.value?.artigiani_presenti ?? []);

            for (const i of imprese.value.filter((x) => interessate.has(x.id))) {
                aggiungi(`impresa:${i.id}`, etichettaImpresa(i), 'impresa interessata', i.indirizzi_email);
            }
            for (const a of artigiani.value.filter((x) => interessati.has(x.id))) {
                aggiungi(`artigiano:${a.id}`, etichettaArtigiano(a), 'lavoratore autonomo interessato', a.indirizzi_email);
            }
        }

        if (p === 'segnalazione' && c.lavoro_pubblico && c.rup) {
            aggiungi(`tecnico:${c.rup.id}`, c.rup_nome, 'RUP', c.rup.indirizzi_email);
        }

        if (p !== 'comunicazione' && c.direttore_lavori) {
            aggiungi(`tecnico:${c.direttore_lavori.id}`, c.direttore_lavori_nome, 'direttore lavori', c.direttore_lavori.indirizzi_email);
        }

        if (c.cse) aggiungi(`tecnico:${c.cse.id}`, c.cse_nome, 'CSE', c.cse.indirizzi_email);

        return soggetti;
    }

    if (c.direttore_lavori) {
        aggiungi(`tecnico:${c.direttore_lavori.id}`, c.direttore_lavori_nome, 'direttore lavori', c.direttore_lavori.indirizzi_email);
    }

    if (!specie.value.conNote && c.cse) {
        aggiungi(`tecnico:${c.cse.id}`, c.cse_nome, 'CSE', c.cse.indirizzi_email);
    }

    const presenti = new Set(verbale.value?.imprese_presenti ?? []);

    for (const i of imprese.value.filter((x) => presenti.has(x.id))) {
        aggiungi(`impresa:${i.id}`, etichettaImpresa(i), 'impresa presente', i.indirizzi_email);
    }

    return soggetti;
});

/** Gli indirizzi a cui arriverà, con la scelta fatta: se nessuna, tutti. */
function indirizziCheRicevono(soggetto) {
    const tutti = soggetto.indirizzi.map((r) => r.email);
    const scelti = verbale.value?.indirizzi_scelti?.[soggetto.chiave];

    if (!scelti) return tutti;

    const voluti = new Set(scelti.map((e) => e.toLowerCase()));
    const rimasti = tutti.filter((e) => voluti.has(e.toLowerCase()));

    return rimasti.length ? rimasti : tutti;
}

function aTutti(soggetto) {
    return !verbale.value.indirizzi_scelti[soggetto.chiave];
}

/**
 * «Tutti» toglie la scelta; «solo alcuni» parte da tutti spuntati, e si
 * tolgono quelli che non servono: è più facile togliere l'amministrazione che
 * ricordarsi di rimettere il capocantiere.
 */
function scegliTutti(soggetto, tutti) {
    const scelte = { ...verbale.value.indirizzi_scelti };

    if (tutti) {
        delete scelte[soggetto.chiave];
    } else {
        scelte[soggetto.chiave] = soggetto.indirizzi.map((r) => r.email);
    }

    verbale.value.indirizzi_scelti = scelte;
}

function scelto(soggetto, email) {
    return (verbale.value.indirizzi_scelti[soggetto.chiave] ?? []).includes(email);
}

/**
 * L'ultimo indirizzo rimasto non si toglie: «a nessuno» non è una delle due
 * risposte, e un'impresa presente che resta senza verbale perché si è tolto un
 * segno di spunta di troppo è l'errore che questa domanda serve a evitare.
 */
function commutaIndirizzo(soggetto, email) {
    const attuali = verbale.value.indirizzi_scelti[soggetto.chiave] ?? [];
    const nuovi = attuali.includes(email) ? attuali.filter((e) => e !== email) : [...attuali, email];

    if (!nuovi.length) return;

    verbale.value.indirizzi_scelti = { ...verbale.value.indirizzi_scelti, [soggetto.chiave]: nuovi };
}

/**
 * I suggerimenti da mostrare mentre si scrive.
 *
 * Chi è già stato aggiunto a mano sparisce; chi riceve comunque resta, ma
 * spento e con scritto perché — toglierlo lascerebbe l'utente a chiedersi dove
 * sia finita l'impresa che vede nell'anagrafica.
 */
const suggerimenti = computed(() => {
    if (!verbale.value) return [];

    const cercato = emailInput.value.trim().toLowerCase();
    const aggiunti = new Set((verbale.value.email_extra ?? []).map((e) => e.toLowerCase()));

    return rubrica.value
        .filter((v) => !aggiunti.has(v.email.toLowerCase()))
        .filter((v) => cercato === ''
            || v.email.toLowerCase().includes(cercato)
            || v.nome.toLowerCase().includes(cercato)
            || v.ruolo.toLowerCase().includes(cercato))
        .map((v) => ({ ...v, gia: giaDestinatari.value.has(v.email.toLowerCase()) }));
});

function scegliDallaRubrica(voce) {
    if (voce.gia) return;

    if (!verbale.value.email_extra.includes(voce.email)) {
        verbale.value.email_extra.push(voce.email);
    }

    emailInput.value = '';
    suggerimentiAperti.value = false;
}

/**
 * Mette o toglie un punto ripreso dalle note.
 *
 * L'ordine è quello in cui si scelgono, non quello della lista: chi prepara una
 * riunione mette i punti nell'ordine in cui vuole trattarli.
 */
function commutaPunto(id) {
    const scelti = verbale.value.punti_nota;

    verbale.value.punti_nota = scelti.includes(id)
        ? scelti.filter((x) => x !== id)
        : [...scelti, id];
}

const notePerId = computed(() => Object.fromEntries(note.value.map((n) => [n.id, n])));

/** I punti scelti, nell'ordine in cui saranno nel verbale. */
const puntiScelti = computed(() => (verbale.value?.punti_nota ?? [])
    .map((id) => notePerId.value[id])
    .filter(Boolean));

function payload() {
    const v = verbale.value;
    const corpo = {
        tipo: props.tipo,
        data_verbale: v.data_verbale,
        titolo: v.titolo || null,
        contenuto: v.contenuto || null,
        tags: v.tags,
        email_extra: v.email_extra,
        // Solo le scelte di chi riceve davvero: un'impresa tolta dai presenti
        // non si porta dietro una scelta che non vale più.
        indirizzi_scelti: Object.fromEntries(soggettiDestinatari.value
            .filter((sg) => v.indirizzi_scelti[sg.chiave])
            .map((sg) => [sg.chiave, v.indirizzi_scelti[sg.chiave]])),
        imprese_presenti: v.imprese_presenti,
        artigiani_presenti: v.artigiani_presenti,
    };

    // I punti solo dove hanno senso: il server li rifiuta su un sopralluogo, e
    // mandarli vuoti eviterebbe il rifiuto ma non l'equivoco.
    if (specie.value.conNote) corpo.punti_nota = v.punti_nota;

    if (specie.value.conProvvedimento) {
        Object.assign(corpo, {
            provvedimento: v.provvedimento,
            inosservanze: v.inosservanze,
            proposte: v.proposte,
            termine_adeguamento: v.termine_adeguamento || null,
            precedente_id: v.precedente_id || null,
        });
    }

    // Solo quando l'elenco è arrivato: senza la chiave il server lascia gli
    // esiti come sono, con una lista vuota li cancellerebbe.
    if (specie.value.conVerifiche && Array.isArray(v.verifiche)) {
        corpo.verifiche = v.verifiche.map((r) => ({
            verifica_id: r.verifica_id,
            esito_id: r.esito_id,
            esito: r.esito,
            commento: r.commento?.trim() || null,
        }));
    }

    return corpo;
}

// --- Il salvataggio automatico -----------------------------------------------

/**
 * La bozza si salva da sé mentre si scrive.
 *
 * Un verbale si scrive in riunione o in cantiere, spesso dal telefono: una
 * telefonata che porta via l'app, un tocco su un'altra linguetta, il browser
 * che chiude la scheda in fondo — e mezz'ora di appunti se ne va. Qui ogni
 * modifica parte verso il server poco dopo l'ultimo tasto, e comunque quando il
 * modulo si chiude, quando la pagina cambia e quando l'app va in secondo piano.
 *
 * Sul server e non nel browser: la bozza è la stessa che «Salva» avrebbe
 * scritto, la si ritrova da un altro dispositivo, e non c'è una seconda copia
 * che a un certo punto dice una cosa diversa da quella vera.
 *
 * Chi è sporco lo dice il confronto fra il payload di adesso e quello
 * dell'ultimo salvataggio riuscito: un verbale aperto e richiuso senza toccare
 * niente non viene riscritto, e uno nuovo lasciato com'era non nasce.
 */
const ATTESA_AUTOMATICO = 2000;

/** Il payload dell'ultimo salvataggio riuscito, per sapere se c'è altro da salvare. */
let ultimoSalvato = null;
let timerAutomatico = null;

/**
 * I salvataggi passano uno alla volta, in fila: il primo di un verbale nuovo lo
 * crea, e il secondo deve sapere con che id per non crearne un altro.
 */
let coda = Promise.resolve();

/** Lo stato da mostrare accanto ai pulsanti: 'salvando', 'salvato', 'errore' o ''. */
const statoAutomatico = ref('');
const salvatoAlle = ref(null);
const erroreAutomatico = ref('');

const istantanea = () => JSON.stringify(payload());

function sporco() {
    return Boolean(verbale.value && !verbale.value.readonly && istantanea() !== ultimoSalvato);
}

/** Il punto di partenza: quello che c'è adesso non è una modifica da salvare. */
function fissaPartenza() {
    ultimoSalvato = verbale.value && !verbale.value.readonly ? istantanea() : null;
    clearTimeout(timerAutomatico);
    statoAutomatico.value = '';
    salvatoAlle.value = null;
    erroreAutomatico.value = '';
}

function inCoda(lavoro) {
    const turno = coda.then(lavoro);

    // La fila va avanti anche se un salvataggio fallisce.
    coda = turno.catch(() => {});

    return turno;
}

/**
 * Manda la bozza così com'è adesso, se è cambiata.
 *
 * `urgente` è per quando la pagina potrebbe sparire subito dopo: la richiesta
 * parte con `keepalive`, che il browser porta a termine anche a scheda chiusa.
 * Restituisce il verbale come l'ha salvato il server, o null se non c'era
 * niente da salvare.
 */
function salvaAutomatico({ urgente = false } = {}) {
    clearTimeout(timerAutomatico);

    return inCoda(async () => {
        const v = verbale.value;

        if (!v || v.readonly || !sporco()) return null;

        const chiave = v.chiaveApertura;
        const corpo = payload();
        const fotografia = JSON.stringify(corpo);
        const url = v.id ? `/verbali/${v.id}` : `/cantieri/${props.cantiereId}/verbali`;
        const metodo = v.id ? 'put' : 'post';

        statoAutomatico.value = 'salvando';

        try {
            const salvato = urgente
                ? await inviaConKeepalive(metodo, url, fotografia)
                : (await api[metodo](url, corpo)).data;

            // Il modulo potrebbe essere stato chiuso, o un altro verbale
            // aperto, mentre la richiesta viaggiava.
            if (verbale.value?.chiaveApertura === chiave) {
                ultimoSalvato = fotografia;
                statoAutomatico.value = 'salvato';
                salvatoAlle.value = new Date();
                erroreAutomatico.value = '';

                if (!verbale.value.id && salvato?.id) {
                    verbale.value.id = salvato.id;
                    // Il verbale appena nato compare nell'elenco sotto.
                    carica();
                }
            }

            return salvato;
        } catch (e) {
            if (verbale.value?.chiaveApertura === chiave) {
                statoAutomatico.value = 'errore';
                erroreAutomatico.value = messaggioDi(e);
            }

            throw e;
        }
    });
}

/**
 * La stessa richiesta di `api`, fatta con fetch e `keepalive`: axios non lo
 * sa fare, e una XHR partita mentre la scheda si chiude il browser la tronca.
 * Le intestazioni sono quelle che aggiunge `lib/api.js`.
 */
async function inviaConKeepalive(metodo, url, corpo) {
    const intestazioni = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'Accept-Language': linguaAttiva(),
    };
    const token = localStorage.getItem('bcse_token');
    const modalita = localStorage.getItem('cb_modalita');

    if (token) intestazioni.Authorization = `Bearer ${token}`;
    if (modalita) intestazioni['X-Modalita'] = modalita;

    const risposta = await fetch(`/api${url}`, {
        method: metodo.toUpperCase(),
        headers: intestazioni,
        body: corpo,
        // Il browser rifiuta keepalive oltre i 64 KB: un verbale lunghissimo
        // parte come richiesta normale, che almeno ci prova.
        keepalive: corpo.length < 60000,
    });
    const dati = await risposta.json().catch(() => null);

    if (!risposta.ok) {
        const errore = new Error('Salvataggio non riuscito');
        errore.response = { status: risposta.status, data: dati };
        throw errore;
    }

    return dati;
}

// Ogni modifica rimette il conto alla rovescia: si salva quando si smette di
// scrivere, non a ogni lettera.
watch(
    () => (verbale.value && !verbale.value.readonly ? istantanea() : null),
    (adesso) => {
        if (adesso === null || adesso === ultimoSalvato) return;

        clearTimeout(timerAutomatico);
        timerAutomatico = setTimeout(() => salvaAutomatico().catch(() => {}), ATTESA_AUTOMATICO);
    },
);

// L'app che va in secondo piano — un'altra app sul telefono, un'altra scheda,
// la scheda che si chiude — è l'ultimo momento sicuro per salvare.
function quandoSiNasconde() {
    if (document.visibilityState === 'hidden' && sporco()) salvaAutomatico({ urgente: true }).catch(() => {});
}

onMounted(() => document.addEventListener('visibilitychange', quandoSiNasconde));

// Cambiare pagina o linguetta smonta il componente: quello che non era ancora
// partito parte adesso.
onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', quandoSiNasconde);
    if (sporco()) salvaAutomatico({ urgente: true }).catch(() => {});
});

/**
 * Chiude il modulo. Le modifiche non si buttano: si salvano, come farebbe il
 * salvataggio automatico di lì a un attimo. Se il server dice di no si resta
 * aperti con il motivo, a meno che chi scrive non voglia davvero lasciar
 * perdere.
 */
async function chiudi() {
    if (sporco()) {
        try {
            await salvaAutomatico();
            await carica();
        } catch (e) {
            if (!confirm(`Le ultime modifiche non sono state salvate: ${messaggioDi(e)}\n\nChiudere lo stesso e perderle?`)) {
                errore.value = messaggioDi(e);
                return;
            }
        }
    }

    verbale.value = null;
}

async function salvaBozza() {
    salvando.value = true;
    errore.value = '';

    try {
        // In fila con il salvataggio automatico: un verbale nuovo va creato
        // una volta sola.
        clearTimeout(timerAutomatico);
        const salvato = await inCoda(async () => (verbale.value.id
            ? (await api.put(`/verbali/${verbale.value.id}`, payload())).data
            : (await api.post(`/cantieri/${props.cantiereId}/verbali`, payload())).data));

        await carica();

        // Il form resta aperto sul verbale appena creato: senza, chi ha appena
        // scritto una bozza per allegarci le foto dovrebbe riaprirla a mano.
        apri(salvato, false);
        statoAutomatico.value = 'salvato';
        salvatoAlle.value = new Date();
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        salvando.value = false;
    }
}

async function chiudiSalvando() {
    await salvaBozza();
    if (!errore.value) verbale.value = null;
}

async function salvaEInvia() {
    const cosa = specie.value.conProvvedimento ? 'il provvedimento' : 'il verbale';
    if (!confirm(`Inviare ${cosa}? Verrà salvato e inviato ai destinatari, e non sarà più modificabile.`)) return;

    inviando.value = true;
    errore.value = '';
    clearTimeout(timerAutomatico);

    try {
        // Tutto in fila: un salvataggio automatico non deve infilarsi fra la
        // creazione e l'invio, né scrivere su un verbale già partito.
        await inCoda(async () => {
            let id = verbale.value.id;

            if (!id) {
                const { data } = await api.post(`/cantieri/${props.cantiereId}/verbali`, payload());
                id = data.id;
                verbale.value.id = id;
            }

            await api.post(`/verbali/${id}/invia`, payload());
            // Partito: da qui il salvataggio automatico non ha più niente da fare.
            verbale.value.readonly = true;
        });
        verbale.value = null;
        await carica();
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        inviando.value = false;
    }
}

async function elimina(v) {
    if (!confirm('Eliminare questo verbale? Se ne vanno anche le sue foto.')) return;

    try {
        await api.delete(`/verbali/${v.id}`);
        await carica();
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

/**
 * Scarica il PDF del verbale, quello che parte allegato alla mail.
 *
 * Passa dall'API con il token e non da un collegamento diretto: il verbale è di
 * un cantiere, e un indirizzo che chiunque può provare non va bene. Il nome del
 * file lo decide il server — è lì che si sa di che verbale si tratta e se è una
 * bozza.
 */
async function scaricaPdf(v) {
    scaricando.value = v.id;
    errore.value = '';

    try {
        const risposta = await api.get(`/verbali/${v.id}/pdf`, { responseType: 'blob' });

        const intestazione = risposta.headers['content-disposition'] ?? '';
        const trovato = /filename[^;=\n]*=(?:UTF-8'')?"?([^";\n]*)"?/i.exec(intestazione);
        const nome = trovato ? decodeURIComponent(trovato[1]) : 'verbale.pdf';

        const url = URL.createObjectURL(risposta.data);
        const a = document.createElement('a');

        a.href = url;
        a.download = nome;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    } catch (e) {
        errore.value = messaggioDi(e);
    } finally {
        scaricando.value = null;
    }
}

// --- Foto ---------------------------------------------------------------

/**
 * Aggiunge le foto scelte, anche più d'una in un colpo.
 *
 * Partono **una alla volta**, nell'ordine in cui sono state scelte: ognuna
 * prende il numero dopo l'ultima, e il numero è quello con cui il testo la
 * richiama — mandarle insieme lo lascerebbe al caso. Se una non passa, quelle
 * già arrivate restano e le altre non partono: si sa quali mancano.
 */
async function aggiungiFoto(evento) {
    const scelte = Array.from(evento.target.files ?? []);
    evento.target.value = '';

    if (!scelte.length || !verbale.value?.id) return;

    caricandoFoto.value = true;
    errore.value = '';

    try {
        for (const [i, file] of scelte.entries()) {
            fotoInCorso.value = scelte.length > 1 ? `${i + 1} di ${scelte.length}` : '';

            const modulo = new FormData();
            modulo.append('foto', file);

            const { data } = await api.post(`/verbali/${verbale.value.id}/foto`, modulo);
            verbale.value.foto = data.foto;
        }
        mostraAnteprime(verbale.value.id, verbale.value.foto);
        await carica();
    } catch (e) {
        errore.value = messaggioDi(e);
        mostraAnteprime(verbale.value.id, verbale.value.foto);
    } finally {
        caricandoFoto.value = false;
        fotoInCorso.value = '';
    }
}

async function salvaDidascalia(foto) {
    try {
        const { data } = await api.put(`/verbali/${verbale.value.id}/foto/${foto.id}`, {
            didascalia: foto.didascalia || null,
        });
        verbale.value.foto = data.foto;
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

async function eliminaFoto(foto) {
    if (!confirm(`Eliminare la foto ${foto.ordine}? Le foto dopo di lei cambiano numero, `
        + 'e i richiami già scritti nel testo vanno controllati.')) return;

    try {
        const { data } = await api.delete(`/verbali/${verbale.value.id}/foto/${foto.id}`);
        scordaAnteprima(foto.id);
        verbale.value.foto = data.foto;
        await carica();
    } catch (e) {
        errore.value = messaggioDi(e);
    }
}

/**
 * Infila «[foto N]» nel testo, dove sta il cursore.
 *
 * È il richiamo che nel PDF resta scritto lì mentre la foto sta in fondo,
 * numerata: è come sono fatti i verbali su carta, e regge anche con dodici
 * foto. Scriverlo a mano si può — è solo testo — ma il pulsante evita di
 * sbagliare numero.
 */
function inserisciRichiamo(foto) {
    const area = areaContenuto.value;
    const marca = `[foto ${foto.ordine}]`;
    const testo = verbale.value.contenuto ?? '';

    if (!area) {
        verbale.value.contenuto = `${testo}${marca}`;

        return;
    }

    const da = area.selectionStart ?? testo.length;
    const a = area.selectionEnd ?? da;

    verbale.value.contenuto = testo.slice(0, da) + marca + testo.slice(a);

    // Il cursore resta dopo il richiamo, così si continua a scrivere.
    requestAnimationFrame(() => {
        area.focus();
        area.setSelectionRange(da + marca.length, da + marca.length);
    });
}

function messaggioDi(e) {
    const errori = e.response?.data?.errors;

    return errori
        ? Object.values(errori).flat().join(' ')
        : (e.response?.data?.message || 'Operazione non riuscita.');
}
</script>

<template>
    <div class="card">
        <div class="toolbar" style="margin-bottom:6px;">
            <h3 style="margin:0;">{{ specie.titolo }}</h3>
            <button v-if="modificabile" class="btn btn-sm" @click="nuovo">{{ specie.nuovo ?? '+ Nuovo verbale' }}</button>
        </div>

        <p class="muted" style="margin:0 0 10px; font-size:.86rem;">{{ specie.spiegazione }}</p>

        <p v-if="errore && !verbale" class="error">{{ errore }}</p>

        <div v-if="!verbali.length" class="muted" style="font-size:.9rem; padding:4px 2px;">
            {{ specie.vuoto }}
        </div>

        <ul v-else class="elenco-verbali">
            <li v-for="v in verbali" :key="v.id">
                <div class="testa">
                    <strong v-if="v.provvedimento" class="nome-provvedimento">{{ nomeProvvedimento(v.provvedimento) }} · </strong>
                    <strong>{{ formatData(v.data_verbale) }}</strong>
                    <span v-if="v.titolo"> · {{ v.titolo }}</span>
                    <span :class="v.stato === 'inviato' ? 'badge badge-verde' : 'badge badge-grigio'" style="margin-left:8px;">
                        {{ v.stato === 'inviato' ? 'Inviato' : 'Bozza' }}
                    </span>

                    <div class="segni">
                        <span v-for="t in (v.tags || [])" :key="t" class="pill">{{ t }}</span>
                        <span v-if="v.foto?.length" class="pill">📷 {{ v.foto.length }}</span>
                        <span v-if="v.punti_nota?.length" class="pill">📝 {{ v.punti_nota.length }} dalle note</span>
                        <span v-if="v.esiti_verifiche?.some((e) => e.esito === 'negativo')" class="pill pill-negativa"
                              title="Verifiche ricorrenti con esito negativo">
                            ✗ {{ v.esiti_verifiche.filter((e) => e.esito === 'negativo').length }} verifiche negative
                        </span>
                        <span v-else-if="v.esiti_verifiche?.length" class="pill" title="Verifiche ricorrenti registrate">
                            ✓ {{ v.esiti_verifiche.length }} verifiche
                        </span>
                        <span v-for="i in (v.provvedimento ? v.imprese_presenti : [])" :key="`i${i.id}`" class="pill">{{ etichettaImpresa(i) }}</span>
                        <span v-for="a in (v.provvedimento ? v.artigiani_presenti : [])" :key="`a${a.id}`" class="pill">{{ etichettaArtigiano(a) }}</span>
                    </div>

                    <!-- La catena: è quello che l'organo di vigilanza chiede
                         di vedere, e si legge senza aprire niente. -->
                    <div v-if="v.precedente" class="muted piccolo catena">
                        ↳ fa seguito a: {{ nomeProvvedimento(v.precedente.provvedimento).toLowerCase() }} del {{ formatData(v.precedente.data_verbale) }}
                    </div>
                    <div v-for="sg in (v.seguiti || [])" :key="sg.id" class="muted piccolo catena">
                        → seguito da: {{ nomeProvvedimento(sg.provvedimento).toLowerCase() }} del {{ formatData(sg.data_verbale) }}<template v-if="sg.stato !== 'inviato'"> (bozza)</template>
                    </div>

                    <!-- L'esito, dopo l'invio: com'è andata. Non tocca il
                         documento spedito. -->
                    <template v-if="v.provvedimento && v.stato === 'inviato' && esitiDi(v.provvedimento).length">
                        <div v-if="v.esito && !esitoInCorso[v.id]" class="esito-provvedimento" :class="{ negativo: esitiDi(v.provvedimento).find((x) => x.chiave === v.esito)?.seguito }">
                            {{ nomeEsito(v.provvedimento, v.esito) }} · {{ formatData(v.esito_il) }}
                            <span v-if="v.esito_note" class="muted"> — {{ v.esito_note }}</span>
                            <button v-if="modificabile" type="button" class="btn-link piccolo" @click="apriEsito(v)">cambia</button>
                        </div>
                        <div v-else-if="!esitoInCorso[v.id]" class="esito-provvedimento attesa">
                            In attesa di esito<template v-if="v.termine_adeguamento"> · termine {{ formatData(v.termine_adeguamento) }}</template>
                            <button v-if="modificabile" type="button" class="btn-link piccolo" @click="apriEsito(v)">registra l'esito</button>
                        </div>
                        <div v-else class="esito-modulo">
                            <select v-model="esitoInCorso[v.id].esito">
                                <option value="">— nessun esito —</option>
                                <option v-for="e in esitiDi(v.provvedimento)" :key="e.chiave" :value="e.chiave">{{ e.nome }}</option>
                            </select>
                            <input v-if="esitoInCorso[v.id].esito" v-model="esitoInCorso[v.id].esito_il" type="date" aria-label="Data dell'esito" />
                            <input v-model="esitoInCorso[v.id].esito_note" maxlength="5000" placeholder="Note (facoltative): la risposta ricevuta, il protocollo…" />
                            <button type="button" class="btn btn-sm" @click="salvaEsito(v)">Salva</button>
                            <button type="button" class="btn btn-light btn-sm" @click="annullaEsito(v)">Annulla</button>
                        </div>
                    </template>

                    <button v-if="v.provvedimento && v.stato === 'inviato' && modificabile && seguitoProposto(v)" type="button"
                            class="btn btn-light btn-sm seguito" @click="nuovoSeguito(v, seguitoProposto(v))">
                        → Scrivi la {{ nomeProvvedimento(seguitoProposto(v)).toLowerCase() }}
                    </button>
                </div>

                <div class="azioni-verbale">
                    <button v-if="v.stato !== 'inviato' && modificabile" class="btn btn-light btn-sm" @click="apri(v, false)">Modifica</button>
                    <button v-else class="btn btn-light btn-sm" @click="apri(v, true)">Vedi</button>

                    <!-- Il PDF anche delle bozze: un verbale non inviato si
                         stampa per portarselo in riunione, ed è proprio allora
                         che serve. Che sia una bozza lo dice il nome del file. -->
                    <button class="btn btn-light btn-sm" :disabled="scaricando === v.id"
                            title="Scarica il PDF del verbale, lo stesso che parte per mail"
                            @click="scaricaPdf(v)">
                        {{ scaricando === v.id ? '…' : '⬇ PDF' }}
                    </button>

                    <button v-if="modificabile" class="btn btn-danger btn-sm" @click="elimina(v)">Elimina</button>
                </div>
            </li>
        </ul>
    </div>

    <!-- Il verbale: creazione, modifica o sola lettura -->
    <div v-if="verbale" class="modal-backdrop" @click.self="chiudi">
        <form class="modal" style="max-width:700px;" @submit.prevent="chiudiSalvando">
            <h3>
                <template v-if="specie.conProvvedimento">{{ verbale.readonly ? nomeProvvedimento(verbale.provvedimento) : (verbale.id ? 'Modifica provvedimento' : 'Nuovo provvedimento') }}</template>
                <template v-else>{{ verbale.readonly ? specie.titolo.replace(/^Verbali/, 'Verbale') : (verbale.id ? 'Modifica verbale' : 'Nuovo verbale') }}</template>
            </h3>

            <div class="form-row">
                <div>
                    <label>{{ specie.conProvvedimento ? 'Data *' : 'Data verbale *' }}</label>
                    <input type="date" v-model="verbale.data_verbale" :disabled="verbale.readonly" required />
                </div>
                <div>
                    <label>Titolo (facoltativo)</label>
                    <input v-model="verbale.titolo" :disabled="verbale.readonly" :placeholder="specie.esempioTitolo" />
                </div>
            </div>

            <!-- ---------- Il provvedimento: quale, a seguito di cosa, perché ---------- -->
            <template v-if="specie.conProvvedimento">
                <div class="form-field">
                    <label>Provvedimento *</label>
                    <select v-model="verbale.provvedimento" :disabled="verbale.readonly" required>
                        <option v-for="x in catalogo?.specie ?? []" :key="x.chiave" :value="x.chiave">{{ x.nome }}</option>
                    </select>
                    <p v-if="specieProvvedimento[prov]" class="muted piccolo" style="margin:4px 0 0;">
                        {{ specieProvvedimento[prov].spiegazione }}
                        <em>({{ specieProvvedimento[prov].riferimento }})</em>
                        Il PDF si apre con la formula di legge e chiude con lo spazio per la firma.
                    </p>
                </div>

                <div class="form-row">
                    <div>
                        <label>Fa seguito a</label>
                        <select v-model="verbale.precedente_id" :disabled="verbale.readonly">
                            <option :value="null">— nessuno —</option>
                            <option v-for="x in possibiliPrecedenti" :key="x.id" :value="x.id">
                                {{ nomeProvvedimento(x.provvedimento) }} del {{ formatData(x.data_verbale) }}{{ x.titolo ? ` · ${x.titolo}` : '' }}
                            </option>
                        </select>
                    </div>
                    <div v-if="prov === 'contestazione'">
                        <label>Adeguarsi entro</label>
                        <input type="date" v-model="verbale.termine_adeguamento" :disabled="verbale.readonly" />
                        <small class="muted">Vuoto: «immediatamente».</small>
                    </div>
                </div>

                <p v-if="prov === 'segnalazione' && !verbale.precedente_id" class="avviso-provvedimento piccolo">
                    La legge chiede che la segnalazione venga «previa contestazione scritta» alle imprese: se la
                    contestazione c'è, collegala qui sopra.
                </p>
                <p v-if="prov === 'comunicazione'" class="avviso-provvedimento piccolo">
                    Scrivi più sotto, fra i destinatari aggiuntivi, gli indirizzi dell'ASL (SPISAL) e dell'Ispettorato
                    territoriale del lavoro. Molte caselle PEC rifiutano la posta normale: se serve la PEC,
                    scarica il PDF, mandalo dalla tua casella PEC e poi invia qui, così resta registrato.
                </p>

                <div v-if="conInosservanze || verbale.inosservanze.length" class="form-field">
                    <label>Inosservanze{{ conInosservanze ? ' *' : '' }}</label>
                    <div v-for="g in catalogo?.inosservanze ?? []" :key="g.gruppo" class="gruppo-inosservanze">
                        <div class="muted colonnina">{{ g.gruppo }}</div>
                        <label v-for="x in g.voci" :key="x.chiave" class="spunta">
                            <input type="checkbox" :value="x.chiave" v-model="verbale.inosservanze" :disabled="verbale.readonly" />
                            {{ x.nome }}
                        </label>
                    </div>
                </div>

                <div v-if="prov === 'segnalazione'" class="form-field">
                    <label>Si propone *</label>
                    <label v-for="x in catalogo?.proposte ?? []" :key="x.chiave" class="spunta">
                        <input type="checkbox" :value="x.chiave" v-model="verbale.proposte" :disabled="verbale.readonly" />
                        {{ x.nome }}
                    </label>
                </div>
            </template>

            <div v-if="!specie.conProvvedimento || conInteressati" class="form-field">
                <label>{{ specie.conProvvedimento ? 'Imprese e lavoratori autonomi interessati' : 'Presenti in cantiere' }}</label>
                <div class="due-colonne">
                    <div>
                        <div class="muted colonnina">Imprese</div>
                        <div v-if="!imprese.length" class="muted piccolo">Nessuna impresa associata.</div>
                        <!-- Il segno ⓘ sta FUORI dalla label: dentro, cliccarlo
                             spunterebbe anche il presente, e le due azioni si
                             ruberebbero il clic a vicenda. -->
                        <div v-for="i in imprese" :key="i.id" class="riga-spunta">
                            <label class="spunta">
                                <input type="checkbox" :value="i.id" v-model="verbale.imprese_presenti" :disabled="verbale.readonly" />
                                {{ etichettaImpresa(i) }}
                            </label>
                            <NomeAnagrafica icona tipo="impresa" :id="i.id" :nome="etichettaImpresa(i)" />
                        </div>
                    </div>
                    <div>
                        <div class="muted colonnina">Artigiani</div>
                        <div v-if="!artigiani.length" class="muted piccolo">Nessun artigiano associato.</div>
                        <div v-for="a in artigiani" :key="a.id" class="riga-spunta">
                            <label class="spunta">
                                <input type="checkbox" :value="a.id" v-model="verbale.artigiani_presenti" :disabled="verbale.readonly" />
                                {{ etichettaArtigiano(a) }}
                            </label>
                            <NomeAnagrafica icona tipo="artigiano" :id="a.id" :nome="etichettaArtigiano(a)" />
                        </div>
                    </div>
                </div>
            </div>

            <div v-if="!verbale.readonly" class="form-field">
                <label>Destinatari aggiuntivi (email)</label>
                <p class="muted piccolo" style="margin:0 0 6px;">{{ specie.destinatari }}</p>
                <div style="margin-bottom:6px;">
                    <span v-for="e in verbale.email_extra" :key="e" class="pill" style="margin:0 4px 4px 0; display:inline-block;">
                        {{ e }}<a href="#" @click.prevent="rimuoviEmail(e)" style="margin-left:4px;">×</a>
                    </span>
                    <span v-if="!verbale.email_extra.length" class="muted piccolo">Nessun indirizzo aggiuntivo.</span>
                </div>
                <!-- Si scrive un indirizzo qualunque, oppure si pesca da chi il
                     cantiere già conosce: l'impresa che non era in riunione ma
                     che il verbale lo deve ricevere ha l'indirizzo in
                     anagrafica, e andarselo a cercare in un'altra scheda è il
                     modo migliore per sbagliarlo. -->
                <div class="rubrica">
                    <div class="riga-rubrica">
                        <input
                            v-model="emailInput"
                            type="text"
                            placeholder="nome@dominio.it, o cerca nell'anagrafica del cantiere"
                            @focus="suggerimentiAperti = true"
                            @input="suggerimentiAperti = true"
                            @keydown.down.prevent="suggerimentiAperti = true"
                            @keydown.esc="suggerimentiAperti = false"
                            @keydown.enter.prevent="aggiungiEmail"
                        />
                        <button type="button" class="btn btn-light" @click="aggiungiEmail">Aggiungi</button>
                    </div>

                    <ul v-if="suggerimentiAperti && suggerimenti.length" class="suggerimenti">
                        <li v-for="v in suggerimenti" :key="v.email" :class="{ spento: v.gia }">
                            <button type="button" :disabled="v.gia" @click="scegliDallaRubrica(v)">
                                <span class="chi">
                                    <strong>{{ v.nome }}</strong>
                                    <small class="muted">{{ v.ruolo }} · {{ v.email }}</small>
                                </span>
                                <small v-if="v.gia" class="muted perche">lo riceve già</small>
                            </button>
                        </li>
                    </ul>

                    <p v-if="suggerimentiAperti && !suggerimenti.length && rubrica.length" class="muted piccolo">
                        Nessun contatto del cantiere corrisponde. L'indirizzo si può
                        scrivere comunque a mano.
                    </p>
                </div>
            </div>

            <!-- A chi arriva, per chi riceve il verbale in quanto figura o
                 impresa presente. Per chi ha più indirizzi in anagrafica si
                 chiede a quali mandarlo: l'amministrazione di un'impresa non
                 vuole i verbali, il capocantiere sì. -->
            <div v-if="!verbale.readonly && soggettiDestinatari.length" class="form-field">
                <label>{{ specie.conProvvedimento ? 'A chi arriva il provvedimento' : 'A chi arriva il verbale' }}</label>
                <p class="muted piccolo" style="margin:0 0 6px;">
                    {{ prov === 'comunicazione' ? 'Oltre' : 'Oltre al committente e' }} ai destinatari aggiuntivi qui sopra. Dove un'anagrafica
                    ha più indirizzi, scegli se mandarlo a tutti o solo ad alcuni.
                </p>

                <ul class="soggetti">
                    <li v-for="sg in soggettiDestinatari" :key="sg.chiave" class="soggetto">
                        <div class="soggetto-testa">
                            <strong>
                                <NomeAnagrafica
                                    :tipo="sg.chiave.split(':')[0]"
                                    :id="sg.chiave.split(':')[1]"
                                    :nome="sg.nome || 'senza nome'"
                                />
                            </strong>
                            <small class="muted">{{ sg.ruolo }}</small>
                        </div>

                        <p v-if="!sg.indirizzi.length" class="senza-indirizzo piccolo">
                            Nessun indirizzo in anagrafica: non riceverà il verbale.
                        </p>

                        <p v-else-if="sg.indirizzi.length === 1" class="muted piccolo" style="margin:2px 0 0;">
                            <Recapito tipo="email" :valore="sg.indirizzi[0].email" />
                        </p>

                        <template v-else>
                            <div class="scelta-tutti">
                                <label class="spunta">
                                    <input type="radio" :name="`tutti-${sg.chiave}`" :checked="aTutti(sg)"
                                           @change="scegliTutti(sg, true)" />
                                    A tutti gli indirizzi ({{ sg.indirizzi.length }})
                                </label>
                                <label class="spunta">
                                    <input type="radio" :name="`tutti-${sg.chiave}`" :checked="!aTutti(sg)"
                                           @change="scegliTutti(sg, false)" />
                                    Solo ad alcuni
                                </label>
                            </div>

                            <div v-if="!aTutti(sg)" class="indirizzi-scelta">
                                <label v-for="r in sg.indirizzi" :key="r.email" class="spunta">
                                    <input type="checkbox" :checked="scelto(sg, r.email)"
                                           :disabled="scelto(sg, r.email) && verbale.indirizzi_scelti[sg.chiave].length === 1"
                                           @change="commutaIndirizzo(sg, r.email)" />
                                    {{ r.email }}<small v-if="r.etichetta" class="muted"> · {{ r.etichetta }}</small>
                                </label>
                            </div>
                            <p v-else class="muted piccolo" style="margin:2px 0 0;">
                                {{ sg.indirizzi.map((r) => r.email).join(', ') }}
                            </p>
                        </template>
                    </li>
                </ul>
            </div>

            <div class="form-field">
                <label>{{ specie.conProvvedimento ? (prov === 'sospensione' ? 'Lavorazioni sospese e pericolo riscontrato' : prov === 'ripresa' ? 'Adeguamenti verificati' : 'Descrizione dei fatti') : 'Contenuto del verbale' }}</label>
                <textarea ref="areaContenuto" v-cresce v-citazioni="cantiereId" v-model="verbale.contenuto" :disabled="verbale.readonly"
                          rows="8" :placeholder="specie.conProvvedimento ? 'Che cosa, dove, quando: quello che si è visto e perché è un\'inosservanza…' : 'Scrivi qui il verbale…'"></textarea>
                <p v-if="citati.length" class="citati">
                    <span class="muted piccolo">Persone citate:</span>
                    <Citazione v-for="c in citati" :key="`${c.tipo}${c.id}${c.nome}`" v-bind="c" />
                </p>
                <div v-for="p in citatiDaProporre" :key="p.chiave" class="citato-da-aggiungere piccolo">
                    <span><strong>{{ p.nome }}</strong> compare nel verbale ma non lo riceve. Aggiungere ai destinatari:</span>
                    <button v-for="r in p.indirizzi" :key="r.email" type="button" class="btn btn-light btn-sm"
                            :title="r.etichetta || ''" @click="aggiungiCitato(r.email)">
                        + {{ r.email }}
                    </button>
                </div>
                <p v-if="!citati.length && !verbale.readonly" class="muted piccolo" style="margin:4px 0 0;">
                    Scrivi @ per citare qualcuno dell'anagrafica del cantiere: rileggendo, un tocco sul nome dà i recapiti.
                </p>
                <p v-if="verbale.foto.length && !verbale.readonly" class="muted piccolo" style="margin:4px 0 0;">
                    Con «↳ [foto n]», più sotto, infili il richiamo a una foto dove sta il cursore.
                </p>
            </div>

            <!-- ---------- Le verifiche ricorrenti ---------- -->
            <!-- Il sopralluogo è l'unico posto in cui se ne dà l'esito. Nel
                 verbale finiscono solo quelle su cui si è scritto qualcosa. -->
            <div v-if="specie.conVerifiche" class="form-field">
                <label>Verifiche ricorrenti</label>

                <p v-if="verbale.verifiche === null" class="muted piccolo">Carico le verifiche…</p>

                <template v-else-if="verbale.readonly">
                    <p v-if="!verbale.verifiche.length" class="muted piccolo">Nessuna verifica registrata in questo verbale.</p>
                    <div v-for="r in verbale.verifiche" :key="r.chiave" class="verifica">
                        <div class="verifica-testo">{{ r.descrizione }}</div>
                        <span v-if="r.esito" class="esito" :class="r.esito">{{ r.esito === 'positivo' ? '✓ Esito positivo' : '✗ Esito negativo' }}</span>
                        <div v-if="r.commento" class="muted piccolo verifica-commento"><TestoConLink :testo="r.commento" /></div>
                    </div>
                </template>

                <template v-else>
                    <p v-if="!verbale.verifiche.length" class="muted piccolo">
                        Questo cantiere non ha verifiche ricorrenti: si aggiungono nella linguetta Sicurezza,
                        sopra i verbali.
                    </p>
                    <p v-else class="muted piccolo" style="margin:0 0 6px;">
                        Esito e commento sono facoltativi. Nel verbale compaiono solo le verifiche su cui
                        scrivi qualcosa; un secondo tocco sull'esito lo toglie.
                    </p>

                    <div v-for="r in verbale.verifiche" :key="r.chiave" class="verifica">
                        <div class="verifica-testo">
                            {{ r.descrizione }}
                            <small v-if="r.tolta" class="muted"> · tolta dall'elenco del cantiere</small>
                            <small v-else-if="r.ultimo" class="muted">
                                · l'ultima volta {{ r.ultimo.esito === 'positivo' ? 'positivo' : 'negativo' }}<template v-if="r.ultimo.data">, {{ formatData(r.ultimo.data) }}</template>
                            </small>
                        </div>
                        <div class="esiti">
                            <button type="button" class="btn btn-sm esito-btn positivo" :class="{ scelto: r.esito === 'positivo' }"
                                    :aria-pressed="r.esito === 'positivo'" @click="scegliEsito(r, 'positivo')">✓ Esito positivo</button>
                            <button type="button" class="btn btn-sm esito-btn negativo" :class="{ scelto: r.esito === 'negativo' }"
                                    :aria-pressed="r.esito === 'negativo'" @click="scegliEsito(r, 'negativo')">✗ Esito negativo</button>
                        </div>
                        <input v-model="r.commento" maxlength="2000" class="verifica-commento" placeholder="Commenti (facoltativi)" />
                    </div>
                </template>
            </div>

            <!-- ---------- I punti presi dalle note ---------- -->
            <div v-if="specie.conNote" class="form-field">
                <label>Punti dalla lista note</label>
                <p class="muted piccolo" style="margin:0 0 6px;">
                    Le note del cantiere sono il taccuino dove le cose si appuntano man mano;
                    la riunione è dove si tirano le somme. Un punto ripreso qui arriva nel
                    verbale con chi l'aveva scritto e quando, e si vede che viene da lì.
                </p>

                <template v-if="verbale.readonly">
                    <p v-if="!verbale.punti_salvati?.length" class="muted piccolo">Nessun punto ripreso dalle note.</p>
                    <div v-for="p in verbale.punti_salvati" :key="p.id" class="punto">
                        <TestoFormattato class="punto-testo" :testo="p.testo" />
                        <small class="muted">
                            Dalla lista note · {{ p.autore ?? 'utente eliminato' }}
                            <template v-if="p.scritta_il"> · {{ formatData(p.scritta_il) }}</template>
                        </small>
                    </div>
                </template>

                <template v-else>
                    <p v-if="!note.length" class="muted piccolo">
                        Su questo cantiere non ci sono note da riprendere.
                    </p>

                    <ul v-else class="note-scelta">
                        <li v-for="n in note" :key="n.id">
                            <label class="spunta">
                                <input type="checkbox" :checked="verbale.punti_nota.includes(n.id)"
                                       @change="commutaPunto(n.id)" />
                                <span>
                                    <TestoFormattato v-if="n.testo" class="punto-testo" :testo="n.testo" />
                                    <span v-else class="muted">📎 {{ n.allegati.map((x) => x.nome).join(', ') }}</span>
                                    <small class="muted">
                                        <template v-if="n.categoria">{{ n.categoria.icona }} {{ n.categoria.nome }} · </template>
                                        {{ n.autore ?? 'utente eliminato' }}
                                        <template v-if="n.data"> · {{ formatData(n.data) }}</template>
                                    </small>
                                </span>
                            </label>
                        </li>
                    </ul>

                    <p v-if="puntiScelti.length" class="muted piccolo" style="margin:8px 0 0;">
                        Nel verbale finiranno in quest'ordine:
                        <template v-for="(p, i) in puntiScelti" :key="p.id">{{ i + 1 }}.
                            {{ p.testo.slice(0, 40) }}{{ p.testo.length > 40 ? '…' : '' }}<template
                                v-if="i < puntiScelti.length - 1">, </template></template>
                    </p>
                </template>
            </div>

            <!-- ---------- Le foto ---------- -->
            <div class="form-field">
                <label>Foto</label>

                <p v-if="!verbale.id" class="muted piccolo">
                    Per poter allegare fotografie serve prima una bozza del verbale: si salva da sola
                    appena scrivi qualcosa, oppure clicca «Salva».
                </p>

                <template v-else>
                    <p class="muted piccolo" style="margin:0 0 6px;">
                        Nel PDF stanno in fondo, numerate e due per riga. Il numero è quello con cui
                        le richiami nel testo.
                    </p>

                    <div v-if="!verbale.foto.length" class="muted piccolo">Nessuna foto allegata.</div>

                    <div v-for="f in verbale.foto" :key="f.id" class="foto">
                        <img v-if="anteprime[f.id]" :src="anteprime[f.id]" :alt="`Foto ${f.ordine}`" />
                        <div v-else class="foto-attesa">…</div>
                        <div class="foto-corpo">
                            <strong class="piccolo">Foto {{ f.ordine }}</strong>
                            <input v-model="f.didascalia" :disabled="verbale.readonly"
                                   maxlength="255" placeholder="Didascalia (facoltativa)"
                                   @change="salvaDidascalia(f)" />
                            <div v-if="!verbale.readonly" class="foto-azioni">
                                <button type="button" class="btn btn-light btn-sm" @click="inserisciRichiamo(f)">
                                    ↳ [foto {{ f.ordine }}]
                                </button>
                                <button type="button" class="btn btn-danger btn-sm" @click="eliminaFoto(f)">Elimina</button>
                            </div>
                        </div>
                    </div>

                    <label v-if="!verbale.readonly" class="btn btn-light btn-sm come-pulsante" style="margin-top:8px;">
                        {{ caricandoFoto ? `Carico${fotoInCorso ? ` ${fotoInCorso}` : ''}…` : '📷 Aggiungi foto' }}
                        <input type="file" accept="image/*" multiple class="nascosto" :disabled="caricandoFoto" @change="aggiungiFoto" />
                    </label>
                </template>
            </div>

            <div class="form-field">
                <label>Tag</label>
                <div style="margin-bottom:6px;">
                    <span v-for="t in verbale.tags" :key="t" class="pill" style="margin:0 4px 4px 0; display:inline-block;">
                        {{ t }}<a v-if="!verbale.readonly" href="#" @click.prevent="rimuoviTag(t)" style="margin-left:4px;">×</a>
                    </span>
                    <span v-if="!verbale.tags.length" class="muted piccolo">Nessun tag.</span>
                </div>
                <div v-if="!verbale.readonly" style="display:flex; gap:8px;">
                    <input v-model="tagInput" @keydown.enter.prevent="aggiungiTag" placeholder="Aggiungi un tag e premi Invio" />
                    <button type="button" class="btn btn-light" @click="aggiungiTag">Aggiungi</button>
                </div>
            </div>

            <!-- A chi è arrivato. Non è la lista di chi *dovrebbe* riceverlo —
                 quella cambia se cambiano i contatti del cantiere — ma quella
                 fissata all'invio: un verbale mandato è un fatto, e sapere a
                 chi è andato fa parte del fatto. -->
            <div v-if="verbale.destinatari?.length" class="form-field">
                <label>Inviato a</label>
                <p class="muted piccolo" style="margin:0 0 6px;">
                    {{ verbale.destinatari.length }}
                    {{ verbale.destinatari.length === 1 ? 'destinatario' : 'destinatari' }}<template
                        v-if="verbale.inviato_at">, il {{ formatDataOra(verbale.inviato_at) }}</template>.
                </p>
                <div>
                    <!-- A chi è andato: da qui si riscrive a uno di loro senza
                         ricopiare l'indirizzo. È uno storico, non un modulo. -->
                    <span v-for="e in verbale.destinatari" :key="e" class="pill"
                          style="margin:0 4px 4px 0; display:inline-block;">
                        <Recapito tipo="email" :valore="e" />
                    </span>
                </div>
            </div>

            <p v-if="errore" class="error">{{ errore }}</p>

            <div class="modal-actions">
                <span v-if="!verbale.readonly && statoAutomatico" class="stato-automatico"
                      :class="{ 'stato-errore': statoAutomatico === 'errore' }"
                      :title="statoAutomatico === 'errore' ? erroreAutomatico : ''">
                    <template v-if="statoAutomatico === 'salvando'">Salvataggio automatico…</template>
                    <template v-else-if="statoAutomatico === 'salvato'">Bozza salvata alle {{ salvatoAlle?.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }) }}</template>
                    <template v-else>Salvataggio automatico non riuscito: {{ erroreAutomatico }}</template>
                </span>
                <!-- «Chiudi» e non «Annulla»: quello che si è scritto è già
                     salvato, o lo si salva chiudendo. -->
                <button type="button" class="btn btn-light" @click="chiudi">Chiudi</button>
                <template v-if="!verbale.readonly">
                    <button type="button" class="btn btn-light" :disabled="salvando || inviando" @click="salvaBozza">
                        {{ salvando ? 'Salvataggio…' : 'Salva' }}
                    </button>
                    <button type="submit" class="btn btn-light" :disabled="salvando || inviando">Salva e chiudi</button>
                    <button type="button" class="btn" :disabled="salvando || inviando" @click="salvaEInvia">
                        {{ inviando ? 'Invio…' : 'Salva e invia' }}
                    </button>
                </template>
            </div>
        </form>
    </div>
</template>

<style scoped>
/* Il salvataggio automatico, accanto ai pulsanti. */
.stato-automatico { margin-right: auto; align-self: center; font-size: .82rem; color: #6b7280; }
.stato-automatico.stato-errore { color: #a5281b; }
/* I provvedimenti del CSE. */
.nome-provvedimento { color: #8a1c12; }
.catena { margin-top: 2px; }
.esito-provvedimento { margin-top: 6px; font-size: .86rem; padding: 4px 8px; border-radius: 6px; background: #e3f4ea; color: #1f6b3d; display: inline-block; }
.esito-provvedimento.negativo { background: #fdecea; color: #a5281b; }
.esito-provvedimento.attesa { background: #fff4e0; color: #8a5a00; }
.esito-modulo { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; align-items: center; }
.esito-modulo select, .esito-modulo input[type=date] { width: auto; }
.esito-modulo input:not([type]) { flex: 1 1 220px; }
.btn-link { background: none; border: 0; padding: 0 0 0 6px; color: var(--primary); text-decoration: underline; cursor: pointer; font: inherit; }
.seguito { margin-top: 6px; }
.avviso-provvedimento { background: #fff4e0; border: 1px solid #f0d49c; border-radius: 8px; padding: 6px 10px; color: #6b4a00; }
.gruppo-inosservanze { margin-bottom: 8px; }
.gruppo-inosservanze .spunta { display: flex; gap: 6px; align-items: flex-start; margin: 3px 0; font-weight: normal; }
/* La riga di una spunta con accanto il segno della scheda. */
.riga-spunta { display: flex; align-items: center; gap: 4px; }
.riga-spunta .spunta { flex: 1; min-width: 0; }

.elenco-verbali { list-style: none; margin: 0; padding: 0; }

.elenco-verbali li {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    padding: 10px 2px;
    border-bottom: 1px solid #f0f2f5;
}

.testa { flex: 1; min-width: 200px; }
.segni { margin-top: 4px; display: flex; flex-wrap: wrap; gap: 4px; }

.piccolo { font-size: .82rem; }
.colonnina { font-size: .8rem; margin-bottom: 4px; }
.due-colonne { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }

.verifica { border-left: 3px solid var(--border); padding: 4px 0 6px 10px; margin-bottom: 8px; }
.verifica-testo { font-size: .9rem; margin-bottom: 4px; }
.esiti { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 4px; }
.esito-btn { background: #fff; color: #44505d; border: 1px solid var(--border); }
.esito-btn.positivo.scelto { background: #eaf6ee; color: #1d6b3a; border-color: #1d6b3a; font-weight: 600; }
.esito-btn.negativo.scelto { background: #fdecea; color: #b42318; border-color: #b42318; font-weight: 600; }
.verifica-commento { margin-top: 2px; }
.esito { font-size: .8rem; font-weight: 600; }
.esito.positivo { color: #1d6b3a; }
.esito.negativo { color: #b42318; }
.pill-negativa { background: #fdecea; color: #b42318; }
.spunta { font-weight: 400; display: flex; align-items: flex-start; gap: 6px; margin: 2px 0; }
.spunta input { width: auto; margin-top: 3px; flex: 0 0 auto; }

/* Un punto ripreso dalle note: la barra sul fianco dice che viene da un'altra
   parte, esattamente come nel PDF. */
.punto { border-left: 3px solid var(--grigio); padding: 2px 0 2px 8px; margin: 0 0 8px; }
.punto-testo { display: block; line-height: 1.45; }
.citati { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px; margin: 6px 0 0; }

.citato-da-aggiungere {
    display: flex; flex-wrap: wrap; align-items: center; gap: 6px;
    margin: 6px 0 0; padding: 6px 10px; border-radius: 6px; background: #fff8e6;
}

.note-scelta { list-style: none; margin: 0; padding: 0; max-height: 220px; overflow-y: auto; }
.note-scelta li { padding: 5px 0; border-bottom: 1px solid #f1f4f7; }

.foto {
    display: flex;
    gap: 10px;
    align-items: flex-start;
    padding: 8px 0;
    border-bottom: 1px solid #f1f4f7;
}

.foto img,
.foto-attesa {
    width: 110px;
    height: 84px;
    object-fit: cover;
    border-radius: 6px;
    border: 1px solid var(--border);
    flex: 0 0 auto;
}

.foto-attesa { display: flex; align-items: center; justify-content: center; color: #9aa3ad; }

/* --- A chi arriva: una riga per soggetto, la domanda solo dove serve --- */
.soggetti { list-style: none; margin: 0; padding: 0; border: 1px solid var(--border); border-radius: 8px; }
.soggetto { padding: 9px 12px; border-bottom: 1px solid #f1f4f7; }
.soggetto:last-child { border-bottom: 0; }
.soggetto-testa { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px; }
.scelta-tutti { display: flex; flex-wrap: wrap; gap: 4px 18px; margin-top: 4px; }
.indirizzi-scelta { display: flex; flex-direction: column; gap: 2px; margin: 4px 0 0 22px; }
.senza-indirizzo { margin: 2px 0 0; color: var(--arancione); }

/* --- La rubrica dei destinatari aggiuntivi --- */

.rubrica { position: relative; }
.riga-rubrica { display: flex; gap: 8px; }
.riga-rubrica input { flex: 1; min-width: 0; }

/* Sopra il resto del modulo e non in mezzo: un elenco che spinge giù i campi
   fa saltare la pagina a ogni lettera battuta. */
.suggerimenti {
    position: absolute;
    z-index: 5;
    left: 0;
    right: 0;
    margin: 2px 0 0;
    padding: 0;
    list-style: none;
    max-height: 220px;
    overflow-y: auto;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 8px;
    box-shadow: 0 6px 18px rgba(15, 25, 40, .12);
}

.suggerimenti li + li { border-top: 1px solid #f1f4f7; }

.suggerimenti button {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    width: 100%;
    padding: 7px 10px;
    border: 0;
    background: none;
    text-align: left;
    cursor: pointer;
    font: inherit;
}

.suggerimenti button:hover:not(:disabled) { background: #f7f9fc; }

.chi { display: flex; flex-direction: column; min-width: 0; }
.chi small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

/* Chi riceve comunque resta in elenco ma spento, con scritto perché: toglierlo
   lascerebbe a chiedersi dove sia finita l'impresa che si vede in anagrafica. */
.suggerimenti .spento button { cursor: default; opacity: .55; }
.perche { flex: 0 0 auto; }

.foto-corpo { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px; }
.foto-azioni { display: flex; gap: 6px; flex-wrap: wrap; }

/* Lo spazio fra i pulsanti lo dà il gap e non il testo fra un tag e l'altro:
   quello Vue lo toglie compilando, e Vedi, PDF ed Elimina restavano attaccati. */
.azioni-verbale { display: inline-flex; gap: 6px; flex-wrap: nowrap; white-space: nowrap; }

/* L'input vero resta nascosto ma raggiungibile: il pulsante è la sua <label>,
   che funziona anche da tastiera senza JavaScript di mezzo. */
.nascosto {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    pointer-events: none;
}

.come-pulsante { cursor: pointer; display: inline-flex; align-items: center; }

@media (max-width: 640px) {
    .due-colonne { grid-template-columns: 1fr; }
}
</style>

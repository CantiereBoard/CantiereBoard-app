<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import QrcodeVue from 'qrcode.vue';
import api from '../lib/api';
import { formatData as fmtData, formatDataOra as fmtDataOra, formatEuro } from '../lib/format';
import StatoDot from '../components/StatoDot.vue';
import ShareModal from '../components/ShareModal.vue';
import { useAuthStore } from '../stores/auth';
import { useRoute, useRouter } from 'vue-router';
import PianificazioneCantiere from './PianificazioneCantiere.vue';
import DisegniCantiere from './DisegniCantiere.vue';
import FiguraCantiere from '../components/FiguraCantiere.vue';
import CoseDaFare from '../components/CoseDaFare.vue';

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
    { chiave: 'maestranze', etichetta: '👷 Maestranze', attiva: true },
    { chiave: 'note', etichetta: '📝 Note', attiva: true },
    { chiave: 'da-fare', etichetta: '✅ Da fare', attiva: true },
    { chiave: 'sicurezza', etichetta: '🦺 Sicurezza', attiva: usa('sicurezza') },
    { chiave: 'pianificazione', etichetta: '📅 Pianificazione', attiva: usa('gantt') },
    { chiave: 'disegni', etichetta: '📐 Disegni', attiva: usa('disegni') },
    { chiave: 'impostazioni', etichetta: '⚙️ Impostazioni', attiva: puoConfigurare.value || puoEliminare.value },
].filter((s) => s.attiva));

// --- Scelta dei moduli usati su questo cantiere ------------------------

const puoConfigurare = computed(() => cantiere.value?.permessi?.configurare === true);
const configurazione = ref(null);   // copia in modifica dell'elenco
const salvandoModuli = ref(false);

/** Solo i moduli che chi sta guardando ha davvero: non si accende l'invisibile. */
const moduliScegliibili = computed(
    () => auth.moduliDettaglio.filter((m) => !m.core)
);

function apriConfigurazione() {
    configurazione.value = [...moduliDelCantiere.value];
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
        });

        cantiere.value.moduli_usati = data.moduli_usati;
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

/** Imprese e artigiani associati, dall'anagrafica e non dalla checklist. */
const impreseAssociate = computed(() => cantiere.value?.imprese ?? []);
const artigianiAssociate = computed(() => cantiere.value?.artigiani ?? []);

// Anagrafiche disponibili per l'associazione
const impreseDisponibili = ref([]);
const artigianiDisponibili = ref([]);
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

/** Colore effettivo di un'associazione: quello del cantiere, o l'anagrafica. */
function coloreDi(riga) {
    return riga.pivot?.colore || riga.colore || '#7a8794';
}

const coloriInUso = computed(() => [
    ...impreseAssociate.value.map(coloreDi),
    ...artigianiAssociate.value.map(coloreDi),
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
    await Promise.all([loadChecklist(), loadVerbali()]);
}

async function loadAnagrafiche() {
    impreseDisponibili.value = (await api.get('/imprese')).data;
    artigianiDisponibili.value = (await api.get('/artigiani')).data;
}

// --- Note del cantiere -------------------------------------------------
//
// Il taccuino della commessa: quello che succede e va ricordato. Non è la
// `descrizione` del cantiere, che dice cos'è e si riscrive di rado — qui si
// aggiunge in fondo, e ogni riga porta una data e un nome.

const note = ref([]);
const nuovaNota = ref('');
const salvandoNota = ref(false);

async function loadNote() {
    note.value = (await api.get(`/cantieri/${props.id}/note`)).data;
}

async function aggiungiNota() {
    const testo = nuovaNota.value.trim();
    if (!testo || salvandoNota.value) return;

    salvandoNota.value = true;

    try {
        const { data } = await api.post(`/cantieri/${props.id}/note`, { testo });
        // In cima: l'elenco è dalla più recente, come lo manda il server.
        note.value.unshift(data);
        nuovaNota.value = '';
    } catch (e) {
        alert(e.response?.data?.message || 'Nota non salvata.');
    } finally {
        salvandoNota.value = false;
    }
}

async function eliminaNota(nota) {
    if (!confirm('Eliminare questa nota?')) return;

    try {
        await api.delete(`/cantieri/${props.id}/note/${nota.id}`);
        note.value = note.value.filter((n) => n.id !== nota.id);
    } catch (e) {
        alert(e.response?.data?.message || 'Nota non eliminata.');
    }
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
        alert(e.response?.data?.message || 'Esportazione non riuscita.');
    } finally {
        esportando.value = false;
    }
}

function quandoNota(iso) {
    return iso ? new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '';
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
        protocollo_comune: '',
        protocollo_suap: '',
        descrizione: '',
    };
}

function apriPratica(p) {
    // Copia e non riferimento: annullando il modulo, le modifiche a metà non
    // devono restare nella riga dell'elenco.
    pratica.value = { ...p };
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
        };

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
        caricaDipendentiDaiModuli(), loadAnagrafiche(), loadNote(), loadPratiche(), loadPreventivi(),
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

// Sottotitolo (descrizione breve) di impresa/artigiano nel cantiere — modifica inline
const editDescr = ref(null);   // chiave "tipo:id" della sezione in modifica
const descrValue = ref('');

function chiaveSezione(sezione) { return `${sezione.tipo}:${sezione.entita.id}`; }
function iniziaDescr(sezione) {
    editDescr.value = chiaveSezione(sezione);
    descrValue.value = sezione.entita.descrizione || '';
}
function annullaDescr() { editDescr.value = null; }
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

async function apriModificaCantiere() {
    // Carica il cantiere completo (i campi email non sono nel payload pubblico).
    const { data: c } = await api.get(`/cantieri/${props.id}`);
    modificaCantiere.value = {
        nome: c.nome, codice: c.codice, indirizzo: c.indirizzo, comune: c.comune,
        committente: c.committente, committente_email: c.committente_email,
        direttore_lavori_nome: c.direttore_lavori_nome, direttore_lavori_email: c.direttore_lavori_email,
        csp_nome: c.csp_nome, csp_email: c.csp_email,
        cse_nome: c.cse_nome, cse_email: c.cse_email,
        descrizione: c.descrizione,
        data_inizio: c.data_inizio ? c.data_inizio.slice(0, 10) : '',
        data_fine_presunta: c.data_fine_presunta ? c.data_fine_presunta.slice(0, 10) : '',
        stato: c.stato,
    };
}

async function salvaCantiere() {
    salvandoCantiere.value = true;
    try {
        await api.put(`/cantieri/${props.id}`, modificaCantiere.value);
        modificaCantiere.value = null;
        await loadChecklist();
    } finally {
        salvandoCantiere.value = false;
    }
}

// ---- Verbali ----
const verbali = ref([]);
const verbale = ref(null);      // form del verbale in modifica/creazione, null = chiuso
const tagInput = ref('');
const emailInput = ref('');
const salvandoVerbale = ref(false);
const inviandoVerbale = ref(false);

// Imprese/artigiani associati al cantiere (opzioni per le presenze)
const impreseDelCantiere = computed(() => (checklist.value?.sezioni || []).filter((s) => s.tipo === 'impresa').map((s) => s.entita));
const artigianiDelCantiere = computed(() => (checklist.value?.sezioni || []).filter((s) => s.tipo === 'artigiano').map((s) => s.entita));

async function loadVerbali() {
    // Come la checklist: serve il modulo sull'utente **e** sul cantiere.
    if (!usa('sicurezza')) {
        verbali.value = [];
        return;
    }

    verbali.value = await senzaVeto(api.get(`/cantieri/${props.id}/verbali`)) ?? [];
}

function blankVerbale() {
    return {
        id: null, data_verbale: new Date().toISOString().slice(0, 10), titolo: '',
        contenuto: '', tags: [], email_extra: [],
        imprese_presenti: [], artigiani_presenti: [], stato: 'bozza', readonly: false,
    };
}

function nuovoVerbale() { tagInput.value = ''; emailInput.value = ''; verbale.value = blankVerbale(); }

function apriVerbale(v, readonly) {
    tagInput.value = ''; emailInput.value = '';
    verbale.value = {
        id: v.id, data_verbale: v.data_verbale, titolo: v.titolo || '',
        contenuto: v.contenuto || '', tags: [...(v.tags || [])], email_extra: [...(v.email_extra || [])],
        imprese_presenti: v.imprese_presenti.map((i) => i.id),
        artigiani_presenti: v.artigiani_presenti.map((a) => a.id),
        stato: v.stato, readonly: readonly || v.stato === 'inviato',
        // Chi l'ha ricevuto davvero: l'elenco lo fissa il server al momento
        // dell'invio, e da lì in poi è un fatto, non una previsione.
        destinatari: [...(v.destinatari || [])],
        inviato_at: v.inviato_at,
    };
}

function aggiungiTag() {
    const t = tagInput.value.trim();
    if (t && !verbale.value.tags.includes(t)) verbale.value.tags.push(t);
    tagInput.value = '';
}
function rimuoviTag(t) { verbale.value.tags = verbale.value.tags.filter((x) => x !== t); }

function aggiungiEmail() {
    const e = emailInput.value.trim();
    if (e && !verbale.value.email_extra.includes(e)) verbale.value.email_extra.push(e);
    emailInput.value = '';
}
function rimuoviEmail(e) { verbale.value.email_extra = verbale.value.email_extra.filter((x) => x !== e); }

function payloadVerbale() {
    const v = verbale.value;
    return {
        data_verbale: v.data_verbale, titolo: v.titolo || null, contenuto: v.contenuto || null,
        tags: v.tags, email_extra: v.email_extra,
        imprese_presenti: v.imprese_presenti, artigiani_presenti: v.artigiani_presenti,
    };
}

async function salvaBozza() {
    salvandoVerbale.value = true;
    try {
        if (verbale.value.id) await api.put(`/verbali/${verbale.value.id}`, payloadVerbale());
        else await api.post(`/cantieri/${props.id}/verbali`, payloadVerbale());
        verbale.value = null;
        await loadVerbali();
    } finally {
        salvandoVerbale.value = false;
    }
}

async function salvaEInvia() {
    if (!confirm('Inviare il verbale? Verrà salvato e inviato ai destinatari, e non sarà più modificabile.')) return;
    inviandoVerbale.value = true;
    try {
        let id = verbale.value.id;
        if (!id) {
            const { data } = await api.post(`/cantieri/${props.id}/verbali`, payloadVerbale());
            id = data.id;
        }
        await api.post(`/verbali/${id}/invia`, payloadVerbale());
        verbale.value = null;
        await loadVerbali();
    } catch (e) {
        alert(e.response?.data?.message || 'Invio non riuscito.');
    } finally {
        inviandoVerbale.value = false;
    }
}

async function eliminaVerbale(v) {
    if (!confirm('Eliminare questo verbale?')) return;
    await api.delete(`/verbali/${v.id}`);
    await loadVerbali();
}

</script>

<template>
    <div v-if="loading" class="empty">Caricamento…</div>
    <div v-else-if="cantiere">
        <router-link :to="{ name: 'cantieri' }" class="muted">← Tutti i cantieri</router-link>
        <div class="toolbar" style="margin-top:8px;">
            <div>
                <h1>{{ cantiere.nome }}</h1>
                <p class="subtitle" style="margin:0;">
                    Stato cantiere: <span class="pill">{{ cantiere.stato }}</span>
                </p>
            </div>
            <div style="display:flex; align-items:center; gap:10px;">
                <template v-if="checklist">
                    <span v-if="checklist.riepilogo.in_regola" class="badge badge-verde">Documentazione in regola</span>
                    <span v-else class="badge badge-rosso">
                        {{ checklist.riepilogo.mancanti_obbligatori }} mancanti · {{ checklist.riepilogo.scaduti }} scaduti
                    </span>
                </template>
                <button class="btn btn-light btn-sm" @click="apriModificaCantiere">Modifica cantiere</button>
                <button class="btn btn-light btn-sm" @click="condividi = true">Condividi cantiere</button>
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
                @click="scheda = s.chiave"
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
                    <button class="btn btn-light btn-sm" @click="apriModificaCantiere">Modifica</button>
                </div>

                <dl class="dati">
                    <div v-if="cantiere.codice"><dt>Codice</dt><dd>{{ cantiere.codice }}</dd></div>
                    <div><dt>Stato</dt><dd><span class="pill">{{ cantiere.stato }}</span></dd></div>
                    <div v-if="cantiere.indirizzo || cantiere.comune">
                        <dt>Indirizzo</dt>
                        <dd>{{ [cantiere.indirizzo, cantiere.comune].filter(Boolean).join(' — ') }}</dd>
                    </div>
                    <div v-if="cantiere.committente">
                        <dt>Committente</dt>
                        <dd>
                            {{ cantiere.committente }}
                            <a v-if="cantiere.committente_email" :href="`mailto:${cantiere.committente_email}`"
                               class="muted">{{ cantiere.committente_email }}</a>
                        </dd>
                    </div>
                    <div v-if="cantiere.direttore_lavori_nome">
                        <dt>Direttore lavori</dt>
                        <dd>
                            {{ cantiere.direttore_lavori_nome }}
                            <a v-if="cantiere.direttore_lavori_email" :href="`mailto:${cantiere.direttore_lavori_email}`"
                               class="muted">{{ cantiere.direttore_lavori_email }}</a>
                        </dd>
                    </div>
                    <div v-if="cantiere.csp_nome">
                        <dt>CSP</dt>
                        <dd>
                            {{ cantiere.csp_nome }}
                            <a v-if="cantiere.csp_email" :href="`mailto:${cantiere.csp_email}`"
                               class="muted">{{ cantiere.csp_email }}</a>
                        </dd>
                    </div>
                    <div v-if="cantiere.cse_nome">
                        <dt>CSE</dt>
                        <dd>
                            {{ cantiere.cse_nome }}
                            <a v-if="cantiere.cse_email" :href="`mailto:${cantiere.cse_email}`"
                               class="muted">{{ cantiere.cse_email }}</a>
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
                        <dt>Descrizione</dt><dd class="testo">{{ cantiere.descrizione }}</dd>
                    </div>
                </dl>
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
                                <td data-label="Prot. Comune">
                                    <span v-if="p.protocollo_comune">{{ p.protocollo_comune }}</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td data-label="Prot. SUAP">
                                    <span v-if="p.protocollo_suap">{{ p.protocollo_suap }}</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td data-label="Descrizione" class="testo">
                                    <span v-if="p.descrizione">{{ p.descrizione }}</span>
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
            <div class="card">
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
                                    <div v-if="p.note" class="muted testo">{{ p.note }}</div>
                                </td>
                                <td data-label="Impresa o artigiano">
                                    <span v-if="p.fornitore.nome">{{ p.fornitore.nome }}</span>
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
                    <button class="btn btn-light btn-sm" @click="condividi = true">Gestisci</button>
                </div>
                <p v-if="!(cantiere.utenti || []).length" class="muted" style="margin:0;">
                    Solo tu. Condividilo per far lavorare qualcun altro su questo cantiere.
                </p>
                <ul v-else class="condivisi">
                    <!-- Chi legge un elenco di persone ci cerca prima sé stesso,
                         e su un cantiere condiviso con omonimi o con indirizzi
                         di servizio il proprio nome non basta a riconoscersi. -->
                    <li v-for="u in cantiere.utenti" :key="u.id">
                        {{ u.name }} <span class="muted">{{ u.email }}</span>
                        <span v-if="u.id === auth.user?.id" class="badge badge-grigio">me stesso</span>
                    </li>
                </ul>
            </div>
        </div>

        <!-- ===================== MAESTRANZE ===================== -->
        <div v-show="scheda === 'maestranze'">
            <div class="card">
                <h3 style="margin-top:0;">Imprese e artigiani del cantiere</h3>

                <p v-if="!impreseAssociate.length && !artigianiAssociate.length" class="muted">
                    Nessuna impresa o artigiano associato. Aggiungili qui sotto: serviranno
                    per i documenti nella scheda Sicurezza e per assegnare le lavorazioni
                    nella scheda Pianificazione.
                </p>

                <ul v-else class="associati">
                    <li v-for="i in impreseAssociate" :key="`impresa-${i.id}`">
                        <!-- Il colore si cambia da qui: è dove si guarda l'elenco
                             delle imprese, ed è lì che ci si accorge che due si
                             confondono nel diagramma. -->
                        <input
                            type="color"
                            class="colore"
                            :value="coloreDi(i)"
                            title="Colore delle sue lavorazioni nel Gantt e nel calendario"
                            @change="salvaColore('imprese', i, $event.target.value)"
                        />
                        <span class="associato-nome">{{ i.ragione_sociale }}</span>
                        <span v-if="i.pivot?.ruolo" class="pill">{{ i.pivot.ruolo }}</span>
                        <span v-if="i.pivot?.descrizione" class="muted">{{ i.pivot.descrizione }}</span>
                        <button class="btn btn-danger btn-sm" @click="rimuoviImpresa(i.id)">Rimuovi</button>
                    </li>
                    <li v-for="a in artigianiAssociate" :key="`artigiano-${a.id}`">
                        <input
                            type="color"
                            class="colore"
                            :value="coloreDi(a)"
                            title="Colore delle sue lavorazioni nel Gantt e nel calendario"
                            @change="salvaColore('artigiani', a, $event.target.value)"
                        />
                        <span class="associato-nome">{{ a.nominativo }}</span>
                        <span class="pill">artigiano</span>
                        <span v-if="a.pivot?.descrizione" class="muted">{{ a.pivot.descrizione }}</span>
                        <button class="btn btn-danger btn-sm" @click="rimuoviArtigiano(a.id)">Rimuovi</button>
                    </li>
                </ul>
            </div>

        <!-- Associazione anagrafiche -->
        <div class="card">
            <h3 style="margin-top:0;">Associa imprese e artigiani</h3>
            <div class="form-row">
                <div>
                    <div style="display:flex; gap:8px; align-items:flex-end;">
                        <div style="flex:1;">
                            <label>Impresa</label>
                            <select v-model="nuovaImpresa.impresa_id">
                                <option value="">— seleziona —</option>
                                <option v-for="i in impreseDisponibili" :key="i.id" :value="i.id">{{ i.ragione_sociale }}</option>
                            </select>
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
                    <input v-model="nuovaImpresa.descrizione" maxlength="50" placeholder="Descrizione breve (facoltativa, max 50)" style="margin-top:8px;" />
                </div>
                <div>
                    <div style="display:flex; gap:8px; align-items:flex-end;">
                        <div style="flex:1;">
                            <label>Artigiano</label>
                            <select v-model="nuovoArtigiano.artigiano_id">
                                <option value="">— seleziona —</option>
                                <option v-for="a in artigianiDisponibili" :key="a.id" :value="a.id">{{ a.cognome }} {{ a.nome }}</option>
                            </select>
                        </div>
                        <div>
                            <label>Colore</label>
                            <input v-model="nuovoArtigiano.colore" type="color" class="colore" />
                        </div>
                        <button class="btn" @click="associaArtigiano">Aggiungi</button>
                    </div>
                    <input v-model="nuovoArtigiano.descrizione" maxlength="50" placeholder="Descrizione breve (facoltativa, max 50)" style="margin-top:8px;" />
                </div>
            </div>
            <p class="muted">
                Le anagrafiche si gestiscono nelle sezioni Imprese e Artigiani. Il colore
                vale <strong>solo su questo cantiere</strong>: è con quello che si vedranno
                le loro lavorazioni nel Gantt e nel calendario, e la stessa impresa può
                averne uno diverso altrove.
            </p>
        </div>
        </div>

        <!-- ======================== NOTE ======================== -->
        <div v-show="scheda === 'note'">
            <div class="card">
                <h3 style="margin-top:0;">Note</h3>
                <p class="muted" style="margin-top:0;">
                    Il taccuino del cantiere: quello che succede e va ricordato. Le vede
                    chiunque abbia accesso al cantiere. Una nota non si modifica — si
                    elimina e se ne scrive un'altra, così la data racconta le cose come
                    sono andate.
                </p>

                <form class="nuova-nota" @submit.prevent="aggiungiNota">
                    <textarea
                        v-model="nuovaNota"
                        rows="2"
                        maxlength="5000"
                        placeholder="Il committente ha chiesto di spostare il ponteggio…"
                    ></textarea>
                    <button class="btn" :disabled="!nuovaNota.trim() || salvandoNota">
                        {{ salvandoNota ? 'Salvataggio…' : 'Aggiungi nota' }}
                    </button>
                </form>

                <p v-if="!note.length" class="muted">Nessuna nota su questo cantiere.</p>

                <ul v-else class="note">
                    <li v-for="n in note" :key="n.id">
                        <div class="nota-testo">{{ n.testo }}</div>
                        <div class="nota-piede">
                            <small class="muted">
                                {{ n.autore ?? 'utente eliminato' }} · {{ quandoNota(n.creata_il) }}
                            </small>
                            <button v-if="n.eliminabile" class="btn btn-danger btn-sm" @click="eliminaNota(n)">
                                Elimina
                            </button>
                        </div>
                    </li>
                </ul>
            </div>
        </div>

        <!-- ====================== DA FARE ======================= -->
        <!-- v-if e non v-show: il componente carica le proprie voci quando
             viene montato, e con v-show le chiederebbe aprendo la scheda anche
             a chi va dritto in Pianificazione. -->
        <CoseDaFare v-if="scheda === 'da-fare'" :cantiere-id="props.id" />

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

                    <div style="display:flex; gap:10px; margin-top:12px;">
                        <button class="btn" :disabled="salvandoModuli" @click="salvaModuli">
                            {{ salvandoModuli ? 'Salvataggio…' : 'Salva' }}
                        </button>
                        <button class="btn btn-light" @click="configurazione = null">Annulla</button>
                    </div>
                </template>
            </div>

            <!-- Prima di archiviare o eliminare: portarsi via tutto. -->
            <div class="card">
                <h3 style="margin-top:0;">Scarica tutto il cantiere</h3>
                <p class="muted" style="margin-top:0;">
                    Un archivio ZIP con dentro la scheda del cantiere, le imprese e gli
                    artigiani, le note, i documenti caricati, i verbali in PDF e la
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
                    <li>i <strong>verbali</strong> di sopralluogo;</li>
                    <li>i <strong>diagrammi di Gantt</strong> con tutte le lavorazioni;</li>
                    <li>le associazioni con imprese e artigiani, e le condivisioni.</li>
                </ul>
                <p class="muted">
                    Restano invece in anagrafica le imprese e gli artigiani, con i loro
                    documenti: perdono solo il riferimento a questo cantiere.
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
                <div v-if="!checklist.cantiere.token_pubblico">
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
                    <button class="btn btn-light btn-sm" @click="generaToken" :disabled="generandoToken">Rigenera</button>
                    <button class="btn btn-danger btn-sm" @click="revocaToken">Revoca</button>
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

        <!-- Verbali -->
        <div class="card">
            <div class="toolbar" style="margin-bottom:10px;">
                <h3 style="margin:0;">Verbali</h3>
                <button class="btn btn-sm" @click="nuovoVerbale">+ Nuovo verbale</button>
            </div>

            <div v-if="!verbali.length" class="muted" style="font-size:.9rem; padding:4px 2px;">
                Nessun verbale. Creane uno per registrare un sopralluogo.
            </div>

            <ul v-else style="list-style:none; margin:0; padding:0;">
                <li v-for="v in verbali" :key="v.id"
                    style="display:flex; align-items:flex-start; justify-content:space-between; gap:10px; flex-wrap:wrap; padding:10px 2px; border-bottom:1px solid #f0f2f5;">
                    <div style="flex:1; min-width:200px;">
                        <strong>{{ fmtData(v.data_verbale) }}</strong>
                        <span v-if="v.titolo"> · {{ v.titolo }}</span>
                        <span :class="v.stato === 'inviato' ? 'badge badge-verde' : 'badge badge-grigio'" style="margin-left:8px;">
                            {{ v.stato === 'inviato' ? 'Inviato' : 'Bozza' }}
                        </span>
                        <div v-if="v.tags && v.tags.length" style="margin-top:4px;">
                            <span v-for="t in v.tags" :key="t" class="pill" style="margin-right:4px;">{{ t }}</span>
                        </div>
                    </div>
                    <div style="white-space:nowrap;">
                        <button v-if="v.stato !== 'inviato'" class="btn btn-light btn-sm" @click="apriVerbale(v, false)">Modifica</button>
                        <button v-else class="btn btn-light btn-sm" @click="apriVerbale(v, true)">Vedi</button>
                        <button class="btn btn-danger btn-sm" @click="eliminaVerbale(v)">Elimina</button>
                    </div>
                </li>
            </ul>
        </div>

        <!-- Sezioni checklist -->
        <div v-for="(sezione, idx) in checklist.sezioni" :key="idx" class="card">
            <div class="toolbar" style="margin-bottom:8px;">
                <div>
                    <h3 style="margin:0;">
                        <span class="pill" style="margin-right:8px;">{{ sezione.tipo }}</span>
                        {{ sezione.entita.label }}
                        <span v-if="sezione.entita.ruolo" class="muted"> · {{ ruoloLabels[sezione.entita.ruolo] }}</span>
                    </h3>
                    <!-- Sottotitolo: descrizione breve dell'impresa/artigiano nel cantiere -->
                    <div v-if="sezione.tipo !== 'cantiere'" style="margin-top:3px;">
                        <span v-if="editDescr === chiaveSezione(sezione)" style="display:inline-flex; align-items:center; gap:6px;">
                            <input v-model="descrValue" maxlength="50" placeholder="Descrizione (max 50)"
                                   @keyup.enter="salvaDescr(sezione)" @keyup.esc="annullaDescr" style="max-width:280px;" />
                            <a href="#" @click.prevent="salvaDescr(sezione)" style="font-size:.82rem;">Salva</a>
                            <a href="#" @click.prevent="annullaDescr" class="muted" style="font-size:.82rem;">✕</a>
                        </span>
                        <span v-else @click="iniziaDescr(sezione)" style="cursor:pointer;" title="Clicca per modificare la descrizione">
                            <span v-if="sezione.entita.descrizione" class="muted" style="font-size:.9rem;">{{ sezione.entita.descrizione }}</span>
                            <span v-else class="muted" style="font-size:.82rem; font-style:italic;">+ aggiungi descrizione</span>
                        </span>
                    </div>
                </div>
                <button v-if="sezione.tipo === 'impresa'" class="btn btn-light btn-sm" @click="rimuoviImpresa(sezione.entita.id)">Rimuovi dal cantiere</button>
                <button v-else-if="sezione.tipo === 'artigiano'" class="btn btn-light btn-sm" @click="rimuoviArtigiano(sezione.entita.id)">Rimuovi dal cantiere</button>
            </div>

            <table>
                <thead>
                    <tr><th style="width:30px;" aria-label="Stato"></th><th>Documento</th><th>File</th><th>Scadenza</th><th aria-label="Azioni"></th></tr>
                </thead>
                <tbody>
                    <tr v-for="casella in sezione.documenti" :key="casella.document_type.id">
                        <td data-label="Stato"><StatoDot :stato="casella.stato" /></td>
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
                                      style="cursor:pointer;" title="Clicca per modificare la scadenza"
                                      :class="casella.documento.data_scadenza && casella.documento.scaduto ? 'badge badge-arancione' : ''">
                                    <template v-if="casella.documento.data_scadenza">{{ fmtData(casella.documento.data_scadenza) }}</template>
                                    <span v-else class="muted">—</span>
                                </span>
                            </template>
                            <span v-else class="muted">—</span>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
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
                    <button class="btn btn-light btn-sm" @click="apriAllegato(sezione)">+ Aggiungi allegato</button>
                </div>
                <table v-if="sezione.allegati && sezione.allegati.length">
                    <tbody>
                        <tr v-for="a in sezione.allegati" :key="a.id">
                            <td><strong>{{ a.titolo }}</strong><div class="muted" v-if="a.note">{{ a.note }}</div></td>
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
                                <span v-else @click="iniziaScad(a)" style="cursor:pointer;" title="Clicca per modificare la scadenza"
                                      :class="a.data_scadenza && a.scaduto ? 'badge badge-arancione' : ''">
                                    <template v-if="a.data_scadenza">{{ fmtData(a.data_scadenza) }}</template>
                                    <span v-else class="muted">—</span>
                                </span>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <button class="btn btn-danger btn-sm" @click="eliminaDocumento(a.id)">Elimina</button>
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
            <DisegniCantiere :id="id" />
        </div>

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

        <!-- Modale verbale (creazione / modifica / sola lettura) -->
        <div v-if="verbale" class="modal-backdrop" @click.self="verbale = null">
            <form class="modal" style="max-width:640px; max-height:90vh; overflow:auto;" @submit.prevent="salvaBozza">
                <h3>{{ verbale.readonly ? 'Verbale' : (verbale.id ? 'Modifica verbale' : 'Nuovo verbale') }}</h3>

                <div class="form-row">
                    <div><label>Data verbale *</label><input type="date" v-model="verbale.data_verbale" :disabled="verbale.readonly" required /></div>
                    <div><label>Titolo (facoltativo)</label><input v-model="verbale.titolo" :disabled="verbale.readonly" placeholder="Es. Sopralluogo settimanale" /></div>
                </div>

                <div class="form-field">
                    <label>Presenti in cantiere</label>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                        <div>
                            <div class="muted" style="font-size:.8rem; margin-bottom:4px;">Imprese</div>
                            <div v-if="!impreseDelCantiere.length" class="muted" style="font-size:.82rem;">Nessuna impresa associata.</div>
                            <label v-for="i in impreseDelCantiere" :key="i.id" style="font-weight:400; display:flex; align-items:center; gap:6px; margin:2px 0;">
                                <input type="checkbox" :value="i.id" v-model="verbale.imprese_presenti" :disabled="verbale.readonly" style="width:auto;" />
                                {{ i.label }}
                            </label>
                        </div>
                        <div>
                            <div class="muted" style="font-size:.8rem; margin-bottom:4px;">Artigiani</div>
                            <div v-if="!artigianiDelCantiere.length" class="muted" style="font-size:.82rem;">Nessun artigiano associato.</div>
                            <label v-for="a in artigianiDelCantiere" :key="a.id" style="font-weight:400; display:flex; align-items:center; gap:6px; margin:2px 0;">
                                <input type="checkbox" :value="a.id" v-model="verbale.artigiani_presenti" :disabled="verbale.readonly" style="width:auto;" />
                                {{ a.label }}
                            </label>
                        </div>
                    </div>
                </div>

                <div class="form-field">
                    <label>Contenuto del verbale</label>
                    <textarea v-model="verbale.contenuto" :disabled="verbale.readonly" rows="7" placeholder="Scrivi qui il verbale…"></textarea>
                </div>

                <div class="form-field">
                    <label>Tag</label>
                    <div style="margin-bottom:6px;">
                        <span v-for="t in verbale.tags" :key="t" class="pill" style="margin:0 4px 4px 0; display:inline-block;">
                            {{ t }}<a v-if="!verbale.readonly" href="#" @click.prevent="rimuoviTag(t)" style="margin-left:4px;">×</a>
                        </span>
                        <span v-if="!verbale.tags.length" class="muted" style="font-size:.82rem;">Nessun tag.</span>
                    </div>
                    <div v-if="!verbale.readonly" style="display:flex; gap:8px;">
                        <input v-model="tagInput" @keydown.enter.prevent="aggiungiTag" placeholder="Aggiungi un tag e premi Invio" />
                        <button type="button" class="btn btn-light" @click="aggiungiTag">Aggiungi</button>
                    </div>
                </div>

                <!-- A chi è arrivato. Non è la lista di chi *dovrebbe*
                     riceverlo — quella cambia se cambiano i contatti del
                     cantiere — ma quella fissata all'invio: un verbale mandato
                     è un fatto, e sapere a chi è andato fa parte del fatto. -->
                <div v-if="verbale.destinatari?.length" class="form-field">
                    <label>Inviato a</label>
                    <p class="muted" style="margin:0 0 6px; font-size:.82rem;">
                        {{ verbale.destinatari.length }}
                        {{ verbale.destinatari.length === 1 ? 'destinatario' : 'destinatari' }}<template
                            v-if="verbale.inviato_at">, il {{ fmtDataOra(verbale.inviato_at) }}</template>.
                    </p>
                    <div>
                        <span v-for="e in verbale.destinatari" :key="e" class="pill"
                              style="margin:0 4px 4px 0; display:inline-block;">{{ e }}</span>
                    </div>
                </div>

                <div v-if="!verbale.readonly" class="form-field">
                    <label>Destinatari aggiuntivi (email)</label>
                    <p class="muted" style="margin:0 0 6px; font-size:.82rem;">
                        Il verbale, all'invio, va a committente, direttore lavori, CSE e imprese presenti. Qui puoi aggiungere altri indirizzi — il CSP, per esempio, che di norma non lo riceve.
                    </p>
                    <div style="margin-bottom:6px;">
                        <span v-for="e in verbale.email_extra" :key="e" class="pill" style="margin:0 4px 4px 0; display:inline-block;">
                            {{ e }}<a v-if="!verbale.readonly" href="#" @click.prevent="rimuoviEmail(e)" style="margin-left:4px;">×</a>
                        </span>
                        <span v-if="!verbale.email_extra.length" class="muted" style="font-size:.82rem;">Nessun indirizzo aggiuntivo.</span>
                    </div>
                    <div v-if="!verbale.readonly" style="display:flex; gap:8px;">
                        <input v-model="emailInput" type="email" @keydown.enter.prevent="aggiungiEmail" placeholder="nome@dominio.it" />
                        <button type="button" class="btn btn-light" @click="aggiungiEmail">Aggiungi</button>
                    </div>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="verbale = null">{{ verbale.readonly ? 'Chiudi' : 'Annulla' }}</button>
                    <template v-if="!verbale.readonly">
                        <button type="submit" class="btn btn-light" :disabled="salvandoVerbale || inviandoVerbale">
                            {{ salvandoVerbale ? 'Salvataggio…' : 'Salva bozza' }}
                        </button>
                        <button type="button" class="btn" @click="salvaEInvia" :disabled="salvandoVerbale || inviandoVerbale">
                            {{ inviandoVerbale ? 'Invio…' : 'Salva e invia' }}
                        </button>
                    </template>
                </div>
            </form>
        </div>

        <!-- Modale modifica dati cantiere -->
        <div v-if="modificaCantiere" class="modal-backdrop" @click.self="modificaCantiere = null">
            <form class="modal" style="max-width:640px; max-height:90vh; overflow:auto;" @submit.prevent="salvaCantiere">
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
                <div class="form-row">
                    <div><label>Committente</label><input v-model="modificaCantiere.committente" /></div>
                    <div><label>Email committente</label><input v-model="modificaCantiere.committente_email" type="email" /></div>
                </div>
                <!-- Le tre figure del cantiere: a mano, o prese da un utente
                     dell'organizzazione. Vedi FiguraCantiere. -->
                <div class="form-row tre">
                    <FiguraCantiere etichetta="Direttore lavori"
                                    v-model:nome="modificaCantiere.direttore_lavori_nome"
                                    v-model:email="modificaCantiere.direttore_lavori_email" />
                    <FiguraCantiere etichetta="CSP — coordinatore per la progettazione"
                                    v-model:nome="modificaCantiere.csp_nome"
                                    v-model:email="modificaCantiere.csp_email" />
                    <FiguraCantiere etichetta="CSE — coordinatore per l'esecuzione"
                                    aiuto="Può essere la stessa persona del CSP."
                                    v-model:nome="modificaCantiere.cse_nome"
                                    v-model:email="modificaCantiere.cse_email" />
                </div>
                <div class="form-row">
                    <div><label>Data inizio</label><input type="date" v-model="modificaCantiere.data_inizio" /></div>
                    <div><label>Fine prevista</label><input type="date" v-model="modificaCantiere.data_fine_presunta" /></div>
                </div>
                <div class="form-field"><label>Descrizione</label><textarea v-model="modificaCantiere.descrizione" rows="2"></textarea></div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="modificaCantiere = null">Annulla</button>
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
                               placeholder="CILA, SCIA, permesso di costruire…" />
                        <datalist id="tipi-pratica">
                            <option v-for="t in TIPI_PRATICA" :key="t" :value="t"></option>
                        </datalist>
                    </div>
                    <div>
                        <label>Data</label>
                        <input v-model="pratica.data" type="date" required />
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

        <ShareModal v-if="condividi" resource="cantieri" :id="id" with-capabilities
                    :title="cantiere.nome" @close="condividi = false" />
    </div>
</template>

<style scoped>
/* Le tre figure del cantiere: in fila su uno schermo largo, in colonna su un
   telefono. Sono tre riquadri di tre campi, affiancarli a forza li renderebbe
   illeggibili. */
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

/* --- Note del cantiere --- */

.nuova-nota {
    display: flex;
    gap: 10px;
    align-items: flex-start;
    margin-bottom: 14px;
}

.nuova-nota textarea {
    flex: 1;
    min-width: 0;
    resize: vertical;
}

/* Su telefono il pulsante accanto al campo lo strozzerebbe: va sotto, largo
   quanto la scheda. */
@media (max-width: 640px) {
    .nuova-nota { flex-direction: column; align-items: stretch; }
}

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

.note {
    list-style: none;
    margin: 0;
    padding: 0;
}

.note li {
    padding: 10px 0;
    border-top: 1px solid var(--border);
}

.note li:last-child { border-bottom: 1px solid var(--border); }

/* Le note si scrivono a capo: gli a capo di chi le ha scritte vanno tenuti. */
.nota-testo { white-space: pre-line; font-size: 14px; line-height: 1.5; }

.nota-piede {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 4px;
}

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

.elenco-perdite {
    margin: 0 0 12px;
    padding-left: 20px;
    line-height: 1.7;
}
</style>

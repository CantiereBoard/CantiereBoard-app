<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import DiagrammaGantt from '../components/DiagrammaGantt.vue';
import CalendarioLavorazioni from '../components/CalendarioLavorazioni.vue';
import ListaLavorazioni from '../components/ListaLavorazioni.vue';
import ImportaComputo from '../components/ImportaComputo.vue';
import NomeAnagrafica from '../components/NomeAnagrafica.vue';
import { formatEuro } from '../lib/format';
import LavorazioneDialog from '../components/LavorazioneDialog.vue';
import {
    costruisciFogliPdf, costruisciSvg, costruisciSvgLegenda, costruisciSvgSpezzato, finestreTrimestrali,
    scaricaPng, scaricaSvg, vociLegenda, VOCE_INTERFERENZE,
} from '../lib/ganttImmagine';
import { rettangoliInterferenze } from '../lib/interferenze';

/**
 * La pianificazione di un cantiere.
 *
 * Vive solo dentro la scheda del cantiere, come linguetta: è un aspetto del
 * cantiere, non un'entità da cercare a parte. Una sezione separata avrebbe
 * costretto a scegliere due volte lo stesso cantiere.
 */
const props = defineProps({
    id: { type: [String, Number], required: true },
});

const auth = useAuthStore();

const cantiere = ref(null);

/**
 * Se su questo cantiere si parla di soldi.
 *
 * Spenta, spariscono gli importi delle lavorazioni e i preventivi a forfait:
 * non tutti i cantieri passano dallo stesso ufficio. La scelta si fa nelle
 * impostazioni del cantiere e vale per tutti quelli con cui è condiviso.
 */
const conEconomia = computed(() => cantiere.value?.gestione_economica !== false);
// I preventivi a forfait del cantiere: servono al dialogo per dire «questa
// lavorazione è compresa in quella cifra» invece di darle un prezzo suo.
const preventivi = ref([]);
// Le pratiche edilizie del cantiere: quelle marcate compaiono nel diagramma
// come milestone. Vengono dalla scheda del cantiere e non da qui — il
// fascicolo amministrativo non è del modulo pianificazione — ma il programma
// lavori si legge molto meglio con dentro le date che lo autorizzano.
const pratiche = ref([]);
const diagrammi = ref([]);
const attivoId = ref(null);
const albero = ref([]);
const caricamento = ref(true);
const caricamentoLavorazioni = ref(false);
// Messaggio effimero sotto il diagramma: dice quante lavorazioni collegate ha
// trascinato con sé l'ultimo spostamento.
const avviso = ref('');

// 'diagramma' | 'lista' | 'calendario' — tre letture dello stesso piano:
// quando, cosa, in che giorno.
const vista = ref('diagramma');
const eventi = ref([]);
const caricamentoCalendario = ref(false);

// Larghezza di un giorno in pixel. Le etichette dicono quanto tempo entra
// grosso modo in una schermata, non il livello di dettaglio: è così che uno
// pensa quando cerca la vista giusta ("fammi vedere l'anno").
const ZOOM = [
    { etichetta: 'Anno', px: 3 },
    { etichetta: '3 mesi', px: 5 },
    { etichetta: 'Mese', px: 8 },
    { etichetta: 'Settimana', px: 16 },
    { etichetta: 'Giorno', px: 30 },
    // Il massimo ingrandimento utile. Non si scende sotto il giorno perché le
    // lavorazioni hanno date e non orari: un asse a ore mostrerebbe una
    // precisione che i dati non hanno. Qui il giorno è largo abbastanza da
    // leggere i nomi dentro le barre e da afferrarne i bordi senza mirare.
    { etichetta: 'Dettaglio', px: 64 },
];
// Si parte da "Settimana": abbastanza fitto da leggere i nomi delle barre,
// abbastanza largo da vedere un mese intero.
const zoom = ref(3);

// Le interferenze sul diagramma: spente di serie, perché su un piano fitto
// le fasce rosse sono ovunque e coprono il resto. Si accendono per guardare.
const mostraInterferenze = ref(false);
// Quante lavorazioni lavorano in compagnia: lo dice il diagramma (null se spento).
const conInterferenze = ref(null);

const dialogo = ref(null);       // { lavorazione, padreIniziale, primaDi }
const rinomina = ref(null);      // diagramma in corso di rinomina
const nuovoResponsabile = ref(null);

/**
 * Se chi guarda può modificare la pianificazione: non basta poter scrivere,
 * serve il permesso sulla pianificazione di questo cantiere, che il
 * proprietario concede a ciascuno dalla condivisione.
 */
const puoModificare = computed(() => auth.canWrite && cantiere.value?.permessi?.pianificazione !== false);

/**
 * A chi si può passare un programma: a chi può modificarlo — il proprietario
 * e chi ha il permesso sulla pianificazione. Passarlo a chi lo legge soltanto
 * gli metterebbe in dashboard ritardi su cui non può fare niente.
 */
const responsabiliPossibili = computed(() => (cantiere.value?.utenti ?? [])
    .filter((u) => u.pivot?.role === 'owner' || (u.pivot?.capabilities ?? []).includes('pianificazione'))
    .map((u) => ({ id: u.id, nome: u.name })));

function apriRinomina(g) {
    caricaDaDefinire();
    // Una copia: le spunte toccate e poi annullate non devono restare sul
    // diagramma, o il resto della pagina crederebbe a un'opzione mai salvata.
    rinomina.value = { ...g };
    nuovoNome.value = g.nome;
    nuovoResponsabile.value = g.responsabile_id ?? null;
}
const nuovoNome = ref('');

// --- Imprese da definire: la sostituzione con quella vera -----------------

/**
 * Le imprese non ancora scelte del cantiere, con quante lavorazioni ciascuna:
 * lette fresche all'apertura delle impostazioni, perché i conteggi valgono
 * per tutti i programmi e non solo per quello aperto.
 */
const daDefinireCantiere = ref([]);
// Per ognuna, l'incaricato vero scelto nel menu: { [id]: "tipo:id" }.
const sceltaVera = ref({});
const sostituendo = ref(null);

async function caricaDaDefinire() {
    try {
        daDefinireCantiere.value = (await api.get(`/cantieri/${props.id}/imprese-da-definire`)).data;
    } catch {
        daDefinireCantiere.value = [];
    }
}

/** Dopo una sostituzione o una pulizia: il nome non va più proposto. */
function dimenticaDaDefinire(id) {
    if (cantiere.value?.imprese_da_definire) {
        cantiere.value.imprese_da_definire = cantiere.value.imprese_da_definire.filter((i) => i.id !== id);
    }
    daDefinireCantiere.value = daDefinireCantiere.value.filter((i) => i.id !== id);
}

/**
 * Passa tutte le lavorazioni di un nome provvisorio all'impresa vera.
 *
 * Si chiede conferma perché tocca anche gli altri programmi del cantiere e
 * non si annulla: il nome provvisorio sparisce, e la storia del Ctrl+Z, che
 * punta ancora a lui, ricomincia da qui.
 */
async function sostituisciDaDefinire(provvisoria) {
    const scelta = sceltaVera.value[provvisoria.id];
    const vera = assegnatari.value.find((a) => `${a.tipo}:${a.id}` === scelta);
    if (!vera) return;

    const quante = provvisoria.lavorazioni_count === 1
        ? 'L\'unica lavorazione di «%s», in tutti i programmi del cantiere, passa'
        : `Le ${provvisoria.lavorazioni_count} lavorazioni di «%s», in tutti i programmi del cantiere, passano`;
    if (!confirm(`${quante.replace('%s', provvisoria.nome)} a «${vera.nome}».\n\n«${provvisoria.nome}» non sarà più proposta. L'operazione non si annulla con Ctrl+Z.`)) return;

    sostituendo.value = provvisoria.id;
    try {
        await api.post(`/cantieri/${props.id}/imprese-da-definire/${provvisoria.id}/sostituisci`, {
            assegnatario_type: vera.tipo,
            assegnatario_id: vera.id,
        });
        dimenticaDaDefinire(provvisoria.id);
        dimenticaStoria();
        await caricaLavorazioni();
    } catch (e) {
        alert(e.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' ') : (e.response?.data?.message || 'Sostituzione non riuscita.'));
    } finally {
        sostituendo.value = null;
    }
}

/** Toglie un nome che non usa più nessuno, perché smetta di essere suggerito. */
async function togliDaDefinire(provvisoria) {
    if (!confirm(`Togliere «${provvisoria.nome}»? Non verrà più proposta fra le imprese da definire.`)) return;

    try {
        await api.delete(`/cantieri/${props.id}/imprese-da-definire/${provvisoria.id}`);
        dimenticaDaDefinire(provvisoria.id);
    } catch (e) {
        alert(e.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' ') : (e.response?.data?.message || 'Non è stato possibile toglierla.'));
    }
}
const nuovo = ref(null);         // form del nuovo diagramma
const fissaggio = ref(false);    // modale "fissa la data di inizio"
const dataInizioScelta = ref('');
const condivisione = ref(false); // modale "condividi questo diagramma"

const attivo = computed(() => diagrammi.value.find((g) => g.id === attivoId.value) ?? null);

/**
 * Chi c'è sul cantiere, normalizzato per il menu di assegnazione.
 *
 * Ci sono anche i **tecnici**: quello che gli si assegna non è una lavorazione
 * vera — è un progetto da consegnare, una pratica da presentare, un collaudo da
 * fissare — ma sul cronoprogramma occupa tempo come le altre, e spesso è quello
 * che tiene ferma la ruspa. Tenerlo fuori dal diagramma vorrebbe dire
 * pianificare solo la metà del lavoro che si vede.
 */
const assegnatari = computed(() => {
    if (!cantiere.value) return [];

    return [
        // Il colore scelto sul cantiere ha la precedenza su quello
        // dell'anagrafica: è quello con cui si vedranno le barre qui.
        ...(cantiere.value.imprese ?? []).map((i) => ({
            tipo: 'impresa', id: i.id, nome: i.ragione_sociale, colore: i.pivot?.colore || i.colore,
        })),
        ...(cantiere.value.artigiani ?? []).map((a) => ({
            tipo: 'artigiano', id: a.id, nome: a.nominativo, colore: a.pivot?.colore || a.colore,
        })),
        ...(cantiere.value.tecnici ?? []).map((t) => ({
            tipo: 'tecnico', id: t.id, nome: t.nominativo_esteso, colore: t.pivot?.colore || t.colore,
        })),
    ];
});

/**
 * Le imprese non ancora scelte che il cantiere conosce, per l'autocompletamento.
 *
 * Quelle arrivate con il cantiere, più quelle che compaiono nel diagramma
 * aperto: una scritta per la prima volta un minuto fa deve già essere
 * proposta alla lavorazione dopo, senza ricaricare la pagina.
 */
const impreseDaDefinire = computed(() => {
    const perId = new Map();

    for (const i of cantiere.value?.imprese_da_definire ?? []) {
        perId.set(i.id, { id: i.id, nome: i.nome, colore: i.colore });
    }
    for (const l of piatte.value) {
        if (l.assegnatario?.tipo === 'da_definire') {
            perId.set(l.assegnatario.id, { id: l.assegnatario.id, nome: l.assegnatario.nome, colore: l.assegnatario.colore });
        }
    }

    return [...perId.values()].sort((a, b) => a.nome.localeCompare(b.nome, 'it'));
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

/**
 * Il colore delle pratiche nel diagramma.
 *
 * Il blu istituzionale dell'applicazione, quello della barra laterale: non e'
 * fra i colori che si assegnano alle imprese, quindi un rombo di questo colore
 * non può essere scambiato per il lavoro di qualcuno. Sta qui, in un posto
 * solo, perché lo schermo e l'immagine esportata lo leggono entrambi.
 */
const COLORE_PRATICA = '#1f3a5f';

/**
 * Le pratiche da disegnare, nella forma di una milestone.
 *
 * Solo su scala reale: in un cronoprogramma a giorni relativi le date sono
 * un'ancora convenzionale, e piantarci dentro la data vera di una CILA
 * mostrerebbe una distanza che non significa niente.
 *
 * L'id è una stringa prefissata: le pratiche e le lavorazioni hanno id che
 * partono entrambi da 1, e nel diagramma convivono.
 */
const praticheDaDisegnare = computed(() => {
    if (!attivo.value || attivo.value.scala === 'relativa') return [];

    return pratiche.value
        .filter((p) => p.mostra_nel_gantt && p.data)
        .map((p) => ({
            id: `pratica-${p.id}`,
            nome: p.tipo,
            tipo: 'milestone',
            // Una milestone dura zero: le due date coincidono, come per quelle
            // del piano.
            data_inizio: p.data,
            data_fine: p.data,
            // Una pratica depositata è un fatto, non una previsione: piena,
            // non tratteggiata.
            confermata: true,
            avanzamento: 0,
            colore: COLORE_PRATICA,
            dettaglio: [
                p.protocollo_comune ? `Comune ${p.protocollo_comune}` : null,
                p.protocollo_suap ? `SUAP ${p.protocollo_suap}` : null,
            ].filter(Boolean).join(' · ') || null,
        }));
});

/**
 * Il diagramma completo per l'immagine esportata: il piano più le pratiche.
 *
 * A schermo sono due elenchi separati perché si comportano in modo diverso —
 * le une si trascinano, le altre no. Sul foglio quella differenza non esiste
 * più, e le pratiche sono righe come le altre.
 */
/**
 * Quante pratiche sono marcate per il diagramma, scala a parte: serve a
 * spiegare l'assenza dei rombi in un cronoprogramma a giorni relativi.
 */
const praticheMarcate = computed(() => pratiche.value.filter((p) => p.mostra_nel_gantt && p.data).length);

const righeConPratiche = computed(() => [
    ...righe.value,
    ...praticheDaDisegnare.value.map((lavorazione) => ({ lavorazione, livello: 0 })),
]);

/**
 * Quanto vale il piano e quanto ne è maturato.
 *
 * «Valore a oggi» ha due risposte legittime e diverse, e mostrarne una sola
 * significherebbe scegliere per l'utente senza dirglielo:
 *
 * - **maturato**: importo per avanzamento dichiarato. È il dato vero, ma vale
 *   quanto vale l'aggiornamento degli avanzamenti;
 * - **atteso**: importo per la quota di tempo trascorsa. Non guarda il
 *   cantiere, guarda il calendario, e serve solo come termine di paragone.
 *
 * Il confronto fra i due è l'informazione utile: maturato molto sotto l'atteso
 * vuol dire che si è indietro — oppure che nessuno aggiorna gli avanzamenti.
 *
 * Le lavorazioni **senza importo** si contano invece di valere zero: un totale
 * che le ignora in silenzio sembra completo e non lo è.
 */
const economia = computed(() => {
    const adesso = new Date();
    const oggi = Date.UTC(adesso.getFullYear(), adesso.getMonth(), adesso.getDate());

    let totale = 0;
    let maturato = 0;
    let atteso = 0;
    let senzaImporto = 0;
    let aForfait = 0;

    for (const l of piatte.value) {
        // Una lavorazione compresa in un forfait non manca di un importo: ce
        // l'ha altrove, e sommarlo qui conterebbe due volte gli stessi soldi.
        // Contarla fra le incomplete farebbe sembrare a metà un piano finito.
        if (l.preventivo) {
            aForfait++;
            continue;
        }

        if (l.importo === null || l.importo === undefined) {
            senzaImporto++;
            continue;
        }

        totale += l.importo;
        maturato += l.importo * (l.avanzamento ?? 0) / 100;
        atteso += l.importo * quotaTrascorsa(l, oggi);
    }

    return { totale, maturato, atteso, senzaImporto, aForfait };
});

const GIORNO_MS = 86_400_000;

/** Data a mezzanotte UTC: evita che il fuso sposti i conti di un giorno. */
function aTempo(data) {
    const [a, m, g] = String(data).slice(0, 10).split('-').map(Number);

    return Date.UTC(a, m - 1, g);
}

/** Quanta parte del periodo di una lavorazione è già passata: da 0 a 1. */
function quotaTrascorsa(l, oggi) {
    if (!l.data_inizio) return 0;

    const inizio = aTempo(l.data_inizio);
    // Una milestone non matura gradualmente: o è passata o no.
    const fine = aTempo(l.data_fine ?? l.data_inizio);

    if (oggi < inizio) return 0;
    if (oggi >= fine) return 1;

    // Estremi inclusi, come ovunque nel diagramma.
    return (oggi - inizio + GIORNO_MS) / (fine - inizio + GIORNO_MS);
}

/**
 * Il valore atteso ha senso solo su un calendario vero. In scala relativa le
 * date sono un'ancora convenzionale — o non ci sono affatto — e confrontarle
 * con oggi darebbe un numero senza significato.
 */
const attesoHaSenso = computed(() => attivo.value?.scala !== 'relativa');

/**
 * Almeno una lavorazione ha un importo.
 *
 * Senza nemmeno uno, tre cifre a zero occupano mezza pagina per non dire
 * niente: il riquadro si riduce a una riga che spiega come farle comparire.
 */
const conImporti = computed(() => conEconomia.value && piatte.value.some(
    (l) => (l.importo !== null && l.importo !== undefined) || l.preventivo
));

const senzaDate = computed(() => piatte.value.filter((l) => !l.data_inizio));

/**
 * I due indirizzi che nascono dalla stessa pubblicazione.
 *
 * Un token solo, due modi di leggerlo: la pagina si apre nel browser, il feed
 * si incolla in un calendario. Tenerli separati vorrebbe dire due interruttori
 * per la stessa informazione, e uno dei due resterebbe acceso per sbaglio.
 */
const urlFeed = computed(() => (
    attivo.value?.token_pubblico
        ? `${window.location.origin}/calendario/${attivo.value.token_pubblico}.ics`
        : null
));

const urlPagina = computed(() => (
    attivo.value?.token_pubblico
        ? `${window.location.origin}/pub/gantt/${attivo.value.token_pubblico}`
        : null
));

async function caricaTutto() {
    caricamento.value = true;
    try {
        const [datiCantiere, datiDiagrammi, datiPratiche] = await Promise.all([
            api.get(`/cantieri/${props.id}`),
            api.get(`/cantieri/${props.id}/gantt`),
            api.get(`/cantieri/${props.id}/pratiche`),
        ]);

        cantiere.value = datiCantiere.data;
        diagrammi.value = datiDiagrammi.data;
        pratiche.value = datiPratiche.data;

        // I preventivi si chiedono **dopo** aver saputo se su questo cantiere
        // si parla di soldi: dove la gestione economica è spenta il server
        // risponde 403, ed è giusto — qui non si chiede nemmeno.
        if (conEconomia.value) {
            const datiPreventivi = await api.get(`/cantieri/${props.id}/preventivi`);

            // Solo l'elenco: il riepilogo degli importi vive nella scheda del
            // cantiere, dove i forfait e le lavorazioni stanno insieme. Qui
            // servono i preventivi come voci di un menu.
            preventivi.value = datiPreventivi.data.preventivi.map((p) => ({
                id: p.id,
                oggetto: p.oggetto,
                importo: p.importo,
                fornitore: p.fornitore.nome,
            }));
        } else {
            preventivi.value = [];
        }

        // Si apre sul primo diagramma: chi entra vuole vedere qualcosa, non
        // dover scegliere.
        if (diagrammi.value.length && !attivoId.value) {
            attivoId.value = diagrammi.value[0].id;
        }
    } finally {
        caricamento.value = false;
    }
}
onMounted(() => {
    caricaTutto();
});


/**
 * Rilegge le lavorazioni del diagramma attivo.
 *
 * «Caricamento…» compare solo cambiando diagramma (`conAttesa`). Dopo un
 * salvataggio il diagramma resta montato e si aggiorna sotto gli occhi: al suo
 * posto, per un attimo, la scritta lo smontava, e rimontandolo si tornava al
 * primo giorno e alla prima lavorazione — con cento righe, ogni modifica
 * voleva dire ricercare il punto in cui si stava lavorando.
 */
async function caricaLavorazioni(conAttesa = false, etichetta = null) {
    if (!attivoId.value) {
        albero.value = [];
        return;
    }

    if (conAttesa) caricamentoLavorazioni.value = true;
    try {
        const [risposta] = await Promise.all([
            api.get(`/gantt/${attivoId.value}/lavorazioni`),
            aggiornaIstantanea(etichetta),
        ]);
        albero.value = risposta.data;
    } finally {
        caricamentoLavorazioni.value = false;
    }
}

// --- Annulla e rifai -----------------------------------------------------
//
// Ogni modifica al programma lascia due istantanee, com'era prima e com'è
// dopo, e Ctrl+Z rimette quella di prima. Non si rifà l'operazione al
// contrario: uno spostamento fa slittare a cascata le lavorazioni collegate,
// un'eliminazione si porta via sotto-lavorazioni e dipendenze, e l'inverso
// giusto lo sa solo chi confronta lo stato intero. Vedi `IstantaneaGantt`.
//
// La storia è di questa pagina e di questo programma: cambiando programma, o
// spostandolo nel tempo con una data di inizio, ricomincia. Se nel frattempo
// un collega ha cambiato il programma, il server non annulla — cancellerebbe
// anche il suo lavoro — e lo dice.

const MASSIMO_STORIA = 50;

const istantanea = ref(null);      // lo stato del programma all'ultima lettura
const annullabili = ref([]);       // { etichetta, prima, dopo }, la più recente in fondo
const ripetibili = ref([]);        // quelle appena annullate, da rifare
const ripristinando = ref(false);

/**
 * Rilegge lo stato del programma e, se arriva da una modifica con un nome,
 * la mette nella storia.
 *
 * Senza `etichetta` è una lettura e basta: aprire un programma non è una
 * modifica da annullare.
 */
async function aggiornaIstantanea(etichetta = null) {
    const prima = istantanea.value;
    const dopo = (await api.get(`/gantt/${attivoId.value}/istantanea`)).data;

    istantanea.value = dopo;

    if (etichetta && prima && prima.impronta !== dopo.impronta) {
        annullabili.value = [...annullabili.value, { etichetta, prima, dopo }].slice(-MASSIMO_STORIA);
        ripetibili.value = [];
    }
}

function dimenticaStoria() {
    annullabili.value = [];
    ripetibili.value = [];
}

/** Il contenuto di un'istantanea da rimandare al server, senza l'impronta. */
function stato(i) {
    return { righe: i.righe, dipendenze: i.dipendenze, promemoria: i.promemoria };
}

async function ripristina(voce, versoIndietro) {
    if (ripristinando.value) return;

    ripristinando.value = true;
    avviso.value = '';

    // Annullando si torna a `prima` aspettandosi di trovare `dopo`; rifacendo
    // il contrario.
    const destinazione = versoIndietro ? voce.prima : voce.dopo;
    const attesa = versoIndietro ? voce.dopo : voce.prima;

    try {
        const { data } = await api.post(`/gantt/${attivoId.value}/ripristina`, {
            istantanea: stato(destinazione),
            attesa: attesa.impronta,
        });
        istantanea.value = data;

        if (versoIndietro) {
            annullabili.value = annullabili.value.slice(0, -1);
            ripetibili.value = [...ripetibili.value, voce];
            avviso.value = `Annullato: ${voce.etichetta}.`;
        } else {
            ripetibili.value = ripetibili.value.slice(0, -1);
            annullabili.value = [...annullabili.value, voce];
            avviso.value = `Rifatto: ${voce.etichetta}.`;
        }
    } catch (e) {
        if (e.response?.status === 409) {
            // Il programma non è più quello della storia: niente di quello che
            // c'è dentro si può più rimettere senza far danni.
            dimenticaStoria();
        }
        avviso.value = e.response?.data?.message || 'Non sono riuscito a ripristinare il programma.';
    } finally {
        ripristinando.value = false;
    }

    await caricaLavorazioni();
    if (vista.value === 'calendario') await caricaCalendario();
}

function annulla() {
    const voce = annullabili.value.at(-1);
    if (voce) ripristina(voce, true);
}

function ripeti() {
    const voce = ripetibili.value.at(-1);
    if (voce) ripristina(voce, false);
}

/**
 * Ctrl+Z annulla, Ctrl+Y o Ctrl+Maiusc+Z rifanno (Cmd sul Mac).
 *
 * Non dentro un campo di testo, dove Ctrl+Z è quello del testo, e non con il
 * pannello di una lavorazione o un dialogo aperto: lì si sta scrivendo una
 * modifica che non c'è ancora, e annullare quella di prima sotto gli occhi
 * sarebbe una sorpresa.
 */
function tastoStoria(evento) {
    if (!(evento.ctrlKey || evento.metaKey) || evento.altKey) return;

    const tasto = evento.key.toLowerCase();
    const indietro = tasto === 'z' && !evento.shiftKey;
    const avanti = tasto === 'y' || (tasto === 'z' && evento.shiftKey);
    if (!indietro && !avanti) return;

    if (evento.target.closest?.('input, textarea, select, [contenteditable="true"]')) return;
    if (dialogo.value || document.querySelector('.modal-backdrop')) return;
    if (!puoModificare.value) return;

    evento.preventDefault();
    if (indietro) annulla();
    else ripeti();
}

window.addEventListener('keydown', tastoStoria);
onBeforeUnmount(() => window.removeEventListener('keydown', tastoStoria));

watch(attivoId, () => {
    istantanea.value = null;
    dimenticaStoria();
    caricaLavorazioni(true);
}, { immediate: true });

function apriCreazione() {
    nuovo.value = {
        nome: diagrammi.value.length ? '' : 'Programma lavori',
        scala: 'reale',
    };
}

const creando = ref(false);

/**
 * Crea il programma e, se richiesto, apre subito il caricamento del computo.
 *
 * Le due strade sono un pulsante ciascuna e non una casella da spuntare: sono
 * due intenzioni diverse — «comincio da zero» e «ho già il computo» — e chi ha
 * il file lo sa prima di aprire il dialogo.
 */
/** Quale dei due pulsanti ha inviato il modulo. */
const conComputo = ref(false);

async function creaDiagramma() {
    if (creando.value) return;

    creando.value = true;

    try {
        const { data } = await api.post(`/cantieri/${props.id}/gantt`, nuovo.value);

        diagrammi.value.push(data);
        attivoId.value = data.id;
        nuovo.value = null;

        // Il programma esiste già: il computo entra dentro questo, che è appena
        // stato creato e quindi è vuoto — nessun rischio di sovrapporlo a un
        // piano scritto a mano.
        importazione.value = conComputo.value;
    } catch (e) {
        // Senza questo il rifiuto del server finiva solo nella console del
        // browser: il dialogo restava aperto, immobile, senza dire perché.
        avviso.value = e.response?.data?.message || 'Non riesco a creare il programma.';
    } finally {
        creando.value = false;
    }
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
        : 'Programma collocato nel tempo.';

    // Le istantanee di prima hanno le date di un altro inizio: rimetterle
    // sposterebbe le lavorazioni senza spostare il programma.
    dimenticaStoria();
    await caricaLavorazioni();
}

async function salvaRinomina() {
    const dati = {
        nome: nuovoNome.value,
        mostra_in_calendario: rinomina.value.mostra_in_calendario,
        imprese_da_definire: !!rinomina.value.imprese_da_definire,
    };
    if (nuovoResponsabile.value) dati.responsabile_id = nuovoResponsabile.value;

    try {
        const { data } = await api.put(`/gantt/${rinomina.value.id}`, dati);
        const originale = diagrammi.value.find((g) => g.id === data.id);
        if (originale) Object.assign(originale, data);
        rinomina.value = null;
    } catch (e) {
        alert(e.response?.data?.errors?.responsabile_id?.[0] || e.response?.data?.message || 'Salvataggio non riuscito.');
    }
}

/**
 * Copia il programma nello stesso cantiere e passa alla copia.
 *
 * La copia nasce fuori dal calendario e senza promemoria: altrimenti ogni
 * lavorazione comparirebbe due volte e ogni avviso partirebbe due volte. Lo si
 * dice subito, perché chi duplica per fare lo scenario buono se lo aspetta.
 */
async function duplicaDiagramma(g) {
    const nome = prompt('Nome della copia:', `${g.nome} (copia)`)?.trim();
    if (!nome) return;

    try {
        const { data } = await api.post(`/gantt/${g.id}/duplica`, { nome });

        diagrammi.value.push(data);
        attivoId.value = data.id;
        avviso.value = `Creata «${data.nome}». La copia non compare nel calendario e non ha promemoria: `
            + 'accendi il calendario dalle Impostazioni quando diventa il programma buono.';
    } catch (e) {
        avviso.value = e.response?.data?.message || 'Non riesco a duplicare il programma.';
    }
}

async function eliminaDiagramma(g) {
    if (!confirm(`Eliminare il programma "${g.nome}" e tutte le sue lavorazioni?`)) return;

    await api.delete(`/gantt/${g.id}`);
    diagrammi.value = diagrammi.value.filter((d) => d.id !== g.id);
    attivoId.value = diagrammi.value[0]?.id ?? null;
}

async function pubblica() {
    const { data } = await api.post(`/gantt/${attivo.value.id}/pubblica`);
    Object.assign(attivo.value, data);
}

async function revoca() {
    if (!confirm('Revocare la pubblicazione? La pagina pubblica smette di funzionare e chi ha sottoscritto il calendario non riceve più aggiornamenti.')) return;

    const { data } = await api.delete(`/gantt/${attivo.value.id}/pubblica`);
    Object.assign(attivo.value, data, { token_pubblico: null });
}

/** Copiato negli appunti, con la conferma accanto al pulsante che si è premuto. */
const copiato = ref('');

function copia(quale, testo) {
    navigator.clipboard?.writeText(testo);
    copiato.value = quale;
    setTimeout(() => { if (copiato.value === quale) copiato.value = ''; }, 2000);
}

/** Somma giorni a una data "YYYY-MM-DD" restando su UTC. */
function sposta(data, giorni) {
    const [a, m, g] = data.split('-').map(Number);
    const quando = new Date(Date.UTC(a, m - 1, g + giorni));

    return quando.toISOString().slice(0, 10);
}

/**
 * Il corpo della `PUT` di una lavorazione, con sopra le sole modifiche.
 *
 * L'API vuole l'oggetto intero e azzera ciò che non le si rimanda indietro:
 * un trascinamento non deve cancellare l'importo, una spunta non deve
 * trasformare una milestone in una lavorazione qualsiasi. Ricostruirlo in un
 * posto solo evita che il prossimo campo del modello venga dimenticato per
 * strada in metà delle chiamate.
 */
function corpoLavorazione(l, modifiche = {}) {
    return {
        nome: l.nome,
        tipo: l.tipo ?? 'lavorazione',
        data_inizio: l.data_inizio,
        data_fine: l.data_fine,
        avanzamento: l.avanzamento ?? 0,
        importo: l.importo ?? null,
        // Il forfait viaggia con tutto il resto: senza, il primo trascinamento
        // scollegherebbe la lavorazione dal preventivo e la sua parte di soldi
        // sparirebbe dai totali senza che nessuno abbia chiesto niente.
        preventivo_id: l.preventivo?.id ?? null,
        note: l.note || null,
        confermata: !!l.confermata,
        parent_id: l.parent_id,
        assegnatario_type: l.assegnatario?.tipo ?? null,
        assegnatario_id: l.assegnatario?.id ?? null,
        // Le interruzioni no, di proposito: assenti vogliono dire «quelle che
        // ha», e il server le fa seguire la barra — spostata, le pause vengono
        // con lei; tirata per il bordo sinistro, restano sul calendario.
        // Rimandarle come date le inchioderebbe dov'erano prima del gesto.
        ...modifiche,
    };
}

/**
 * L'avanzamento com'era prima della spunta, per chi la mette per sbaglio.
 *
 * Dura quanto la pagina: dopo un ricaricamento togliere il segno riporta a
 * zero. È meglio che inventare un valore che nessuno ha più dichiarato, e chi
 * vuole il numero esatto ha comunque il dettaglio.
 */
const avanzamentoPrima = new Map();

/**
 * Segna terminata (o non più terminata) una lavorazione dalla lista o dal
 * diagramma, senza passare dal dettaglio.
 *
 * «Terminata» non è uno stato a parte: è l'avanzamento al 100%, ed è l'unica
 * cosa che cambia. Il salvataggio è ottimistico perché la casella è già
 * disegnata dal browser, e aspettare la risposta la farebbe tornare indietro
 * per un istante ogni volta.
 */
async function segnaTerminata({ lavorazione, terminata }) {
    avviso.value = '';

    const prima = lavorazione.avanzamento ?? 0;
    const dopo = terminata ? 100 : (avanzamentoPrima.get(lavorazione.id) ?? 0);

    if (terminata) avanzamentoPrima.set(lavorazione.id, prima);
    else avanzamentoPrima.delete(lavorazione.id);

    lavorazione.avanzamento = dopo;

    try {
        await api.put(`/lavorazioni/${lavorazione.id}`, corpoLavorazione(lavorazione, { avanzamento: dopo }));
        await aggiornaIstantanea(terminata
            ? `«${lavorazione.nome}» segnata terminata`
            : `«${lavorazione.nome}» di nuovo da terminare`);
    } catch (e) {
        lavorazione.avanzamento = prima;
        avviso.value = e.response?.data?.message || 'Avanzamento non salvato.';
    }
}

/**
 * Salva lo spostamento arrivato dal trascinamento nel diagramma.
 *
 * La `PUT` richiede l'oggetto intero, non solo le date: si ricostruisce dalla
 * lavorazione che abbiamo già in mano. Dopo il salvataggio si ricarica sempre
 * tutto, perché il backend può aver spostato anche altre lavorazioni lungo le
 * dipendenze — quante, lo dice `lavorazioni_spostate`.
 */
async function spostaDaDiagramma({ lavorazione, giorniInizio, giorniFine, date = null }) {
    avviso.value = '';

    try {
        // `date` arriva quando si è mosso un solo pezzo di una lavorazione
        // interrotta: inizio, fine e pause già ricalcolati dal diagramma. Qui
        // le pause si mandano, perché sono proprio loro a essere cambiate.
        const { data } = await api.put(`/lavorazioni/${lavorazione.id}`, corpoLavorazione(lavorazione, date ?? {
            data_inizio: sposta(lavorazione.data_inizio, giorniInizio),
            data_fine: sposta(lavorazione.data_fine, giorniFine),
        }));

        if (data.lavorazioni_spostate > 0) {
            avviso.value = data.lavorazioni_spostate === 1
                ? 'Anche 1 lavorazione collegata è slittata di conseguenza.'
                : `Anche ${data.lavorazioni_spostate} lavorazioni collegate sono slittate di conseguenza.`;
        }
    } catch (e) {
        avviso.value = e.response?.data?.message || 'Spostamento non riuscito.';
    }

    await caricaLavorazioni(false, `spostamento di «${lavorazione.nome}»`);
}

/**
 * Salva il nuovo ordine deciso trascinando.
 *
 * Arriva la sequenza completa già corretta dal diagramma, che è l'unico a
 * sapere cosa si stava trascinando; qui si scrive e si ricarica.
 */
async function riordina(ordine) {
    avviso.value = '';

    try {
        await api.put(`/gantt/${attivoId.value}/ordine`, { ordine });
    } catch (e) {
        avviso.value = e.response?.data?.message || 'Riordino non riuscito.';
    }

    await caricaLavorazioni(false, 'riordino delle lavorazioni');
}

/**
 * Toglie le date e torna a un cronoprogramma a giorni.
 *
 * Le lavorazioni non si spostano: cambia il punto da cui si contano. Si perde
 * però il feed pubblicato, perché un diagramma senza date vere non può
 * alimentare un calendario — e chi l'aveva sottoscritto va avvisato a voce.
 */
async function rendiRelativo() {
    const avvertimento = attivo.value.pubblico
        ? 'Il programma tornerà a contare i giorni dal primo. La pagina pubblica resta allo stesso indirizzo; il calendario pubblico invece si svuota finché non fisserai di nuovo la data di inizio. Le lavorazioni non si spostano. Procedere?'
        : 'Il programma tornerà a contare i giorni dal primo, senza date di calendario. Le lavorazioni non si spostano. Procedere?';

    if (!confirm(avvertimento)) return;

    const { data } = await api.post(`/gantt/${attivo.value.id}/rendi-relativo`);

    Object.assign(attivo.value, data.gantt);
    avviso.value = data.calendario_svuotato
        ? 'Programma riportato a giorni relativi. La pagina pubblica resta; il calendario pubblico si riempirà di nuovo quando fisserai la data di inizio.'
        : 'Programma riportato a giorni relativi.';

    dimenticaStoria();
    await caricaLavorazioni();
}

/**
 * Esportazione come immagine.
 *
 * Non è una fotografia della pagina ma un secondo disegno in SVG fatto dagli
 * stessi dati: vettoriale, stampabile e indipendente da cosa si sta vedendo a
 * schermo. Il PNG è lo stesso SVG rasterizzato.
 */
const esportazione = ref(null);   // { formato, spezza, legenda: 'inclusa' | 'esclusa' | 'sola', interferenze }
const esportando = ref(false);

// Di serie le interferenze si esportano se si stanno guardando: chi le ha
// accese per vederle le vuole quasi sempre anche sul foglio, e viceversa.
function apriEsportazione() {
    esportazione.value = { formato: 'png', spezza: false, legenda: 'inclusa', interferenze: mostraInterferenze.value };
}

/**
 * I rettangoli delle interferenze sull'intero programma, per l'immagine e il
 * PDF. Sull'intero e non foglio per foglio: il PDF spezza le righe, e due
 * lavorazioni che si incontrano a cavallo di due fogli vanno segnate su tutti
 * e due.
 */
const rettangoliDaEsportare = computed(() => rettangoliInterferenze(righeConPratiche.value));

/**
 * Chi esegue cosa, con il suo colore. Senza, un diagramma a colori stampato
 * o allegato non dice di chi è ogni barra: a schermo lo dice il passaggio del
 * mouse, sul foglio niente.
 */
const legenda = computed(() => vociLegenda(righe.value));

/** Quanti fogli produrrebbe la suddivisione trimestrale. */
const fogliPrevisti = computed(() => (attivo.value
    ? finestreTrimestrali({
        righe: righeConPratiche.value,
        scala: attivo.value.scala,
        dataZero: attivo.value.data_zero,
    }).length
    : 0));

function nomeFile() {
    return `gantt-${cantiere.value.nome}-${attivo.value.nome}`
        .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
}

function opzioniDisegno() {
    const conInterferenze = esportazione.value?.interferenze && rettangoliDaEsportare.value.length > 0;

    return {
        righe: righeConPratiche.value,
        legenda: esportazione.value?.legenda === 'inclusa'
            ? [...legenda.value, ...(conInterferenze ? [VOCE_INTERFERENZE] : [])]
            : null,
        interferenze: conInterferenze ? rettangoliDaEsportare.value : null,
        pixelPerGiorno: ZOOM[zoom.value].px,
        scala: attivo.value?.scala,
        dataZero: attivo.value?.data_zero,
        titolo: `${cantiere.value.nome} — ${attivo.value.nome}`,
    };
}

async function esegui() {
    const { formato, spezza } = esportazione.value;
    esportando.value = true;

    try {
        const base = nomeFile();
        const salva = (svg, nome) => (formato === 'svg' ? scaricaSvg(svg, nome) : scaricaPng(svg, nome));

        if (esportazione.value.legenda === 'sola') {
            const svg = costruisciSvgLegenda({
                voci: legenda.value,
                titolo: `${cantiere.value.nome} — ${attivo.value.nome}`,
            });

            if (!svg) {
                avviso.value = 'Nessuna lavorazione ha un\'impresa incaricata: la legenda sarebbe vuota.';
                return;
            }

            await salva(svg, `${base}-legenda`);
            esportazione.value = null;
            return;
        }

        if (!spezza) {
            const svg = costruisciSvg(opzioniDisegno());

            if (!svg) {
                avviso.value = 'Non c\'è ancora niente da esportare: nessuna lavorazione è collocata nel tempo.';
                return;
            }

            await salva(svg, base);
            esportazione.value = null;
            return;
        }

        const fogli = costruisciSvgSpezzato(opzioniDisegno());

        if (!fogli.length) {
            avviso.value = 'Non c\'è ancora niente da esportare: nessuna lavorazione è collocata nel tempo.';
            return;
        }

        for (const foglio of fogli) {
            await salva(foglio.svg, `${base}-${foglio.indice}-di-${foglio.totale}`);

            // I browser bloccano una raffica di download partiti tutti insieme:
            // una pausa fra un foglio e l'altro li fa passare tutti.
            if (foglio.indice < foglio.totale) {
                await new Promise((r) => setTimeout(r, 400));
            }
        }

        avviso.value = `Esportati ${fogli.length} fogli da tre mesi.`;
        esportazione.value = null;
    } catch (e) {
        avviso.value = e.message;
    } finally {
        esportando.value = false;
    }
}

/**
 * Il cronoprogramma in PDF.
 *
 * Il diagramma lo disegna il browser — lo stesso SVG dell'immagine, a fogli di
 * due o tre mesi e con le righe spezzate quando non ci stanno — e il server
 * lo impagina con il cartiglio, la tabella delle lavorazioni e la legenda.
 * Vedi `costruisciFogliPdf` e `StampaGanttController`.
 */
const stampa = ref(null);   // { carta, tabella, legenda: 'piede' | 'pagina' | 'nessuna' | 'sola', interferenze, intestazione, firmaStampa }
const stampando = ref(false);

function apriStampa() {
    stampa.value = {
        carta: 'a3', tabella: true, legenda: 'piede', interferenze: mostraInterferenze.value,
        intestazione: true, firmaStampa: true,
    };
}

/** Il PDF segna le interferenze: chieste, e ce n'è almeno una. */
const stampaConInterferenze = computed(() => Boolean(stampa.value?.interferenze) && rettangoliDaEsportare.value.length > 0);

/** Quanti fogli di diagramma verranno, per dirlo prima di premere. */
const fogliStampa = computed(() => (stampa.value && attivo.value
    ? costruisciFogliPdf({
        righe: righeConPratiche.value,
        scala: attivo.value.scala,
        dataZero: attivo.value.data_zero,
        carta: stampa.value.carta,
        interferenze: stampaConInterferenze.value ? rettangoliDaEsportare.value : null,
    })
    : []));

async function eseguiStampa() {
    const soloLegenda = stampa.value.legenda === 'sola';
    stampando.value = true;
    avviso.value = '';

    try {
        const risposta = await api.post(`/gantt/${attivo.value.id}/pdf`, {
            carta: stampa.value.carta,
            // «Solo la legenda» è il PDF di una pagina: niente tabella né fogli.
            tabella: soloLegenda ? false : stampa.value.tabella,
            legenda: soloLegenda ? 'pagina' : stampa.value.legenda,
            interferenze: !soloLegenda && stampaConInterferenze.value,
            intestazione: stampa.value.intestazione,
            firma_stampa: stampa.value.firmaStampa,
            fogli: soloLegenda ? [] : fogliStampa.value,
        }, { responseType: 'blob' });

        const url = URL.createObjectURL(risposta.data);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${nomeFile()}${soloLegenda ? '-legenda' : ''}.pdf`;
        a.click();
        URL.revokeObjectURL(url);

        stampa.value = null;
    } catch (e) {
        // Con `responseType: 'blob'` anche l'errore arriva come blob: il
        // messaggio va letto da lì, o resterebbe un «[object Blob]».
        let messaggio = 'PDF non riuscito.';
        try {
            messaggio = JSON.parse(await e.response.data.text()).message || messaggio;
        } catch { /* resta il messaggio generico */ }
        avviso.value = messaggio;
        stampa.value = null;
    } finally {
        stampando.value = false;
    }
}

/**
 * Il dialogo di una lavorazione nuova.
 *
 * Senza argomenti la lavorazione va in coda. Il «+» fra due righe passa invece
 * la riga di sotto: la nuova nasce subito prima di lei e allo stesso livello —
 * figlia dello stesso padre, se quella è una sotto-lavorazione.
 */
function apriNuova(primaDi = null) {
    dialogo.value = {
        lavorazione: null,
        padreIniziale: primaDi?.parent_id ?? null,
        primaDi: primaDi?.id ?? null,
    };
}

function apriEsistente(lavorazione) {
    dialogo.value = { lavorazione, padreIniziale: null, primaDi: null };
}

async function dopoSalvataggio() {
    const etichetta = dialogo.value?.lavorazione
        ? `modifica di «${dialogo.value.lavorazione.nome}»`
        : 'nuova lavorazione';
    dialogo.value = null;
    await caricaLavorazioni(false, etichetta);

    // Il calendario attraversa tutti i diagrammi: una modifica qui lo cambia
    // anche se riguarda un altro diagramma.
    if (vista.value === 'calendario') await caricaCalendario();
}

async function dopoEliminazione() {
    const nome = dialogo.value?.lavorazione?.nome;
    dialogo.value = null;
    await caricaLavorazioni(false, `eliminazione di «${nome}»`);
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

// --- Computo metrico ---------------------------------------------------

const importazione = ref(false);

/**
 * Scarica il computo del diagramma attivo.
 *
 * Passa da axios e non da un link perché la rotta è autenticata con un token
 * in un'intestazione: un `<a href>` partirebbe senza e prenderebbe un 401.
 */
async function esportaComputo() {
    try {
        const risposta = await api.get(`/gantt/${attivoId.value}/computo`, { responseType: 'blob' });

        const intestazione = risposta.headers['content-disposition'] ?? '';
        const trovato = /filename[^;=\n]*=(?:UTF-8'')?"?([^";\n]*)"?/i.exec(intestazione);

        const url = URL.createObjectURL(risposta.data);
        const a = document.createElement('a');
        a.href = url;
        a.download = trovato ? decodeURIComponent(trovato[1]) : 'computo.csv';
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    } catch (e) {
        avviso.value = e.response?.data?.message || 'Esportazione non riuscita.';
    }
}

async function computoImportato(esito) {
    // L'importazione accende le imprese da definire sul diagramma quando le
    // usa: il menu delle impostazioni e il dialogo della lavorazione devono
    // saperlo senza ricaricare la pagina.
    if (esito?.imprese_da_definire && attivo.value) attivo.value.imprese_da_definire = true;
    await caricaLavorazioni(false, 'importazione del computo');
}

function cambiaVista(nuova) {
    vista.value = nuova;
    if (nuova === 'calendario') caricaCalendario();
}

// --- Schermo intero ------------------------------------------------------
//
// Il diagramma, e nient'altro: niente menu, niente schede del cantiere,
// niente riepiloghi sopra. Restano la scala, il pulsante per aggiungere,
// annulla e rifai, e l'uscita; le lavorazioni si aprono, si modificano e si
// salvano come sempre — il pannello si apre di fianco, e il diagramma si
// stringe invece di finirci sotto.
//
// Prende **la finestra del browser**, non lo schermo: un riquadro sopra la
// pagina. Lo schermo intero vero nasconde le schede e la barra delle
// applicazioni, e a chi lavora con il programma accanto alla posta o al
// computo serve proprio il contrario.

const schermoIntero = ref(false);

function entraSchermoIntero() {
    schermoIntero.value = true;
    document.body.classList.add('gantt-schermo-intero');
}

function esciSchermoIntero() {
    schermoIntero.value = false;
    document.body.classList.remove('gantt-schermo-intero');
}

// Esc esce, ma non con un pannello o un dialogo aperto: lì Esc chiude quello,
// non tutto.
function tastoSchermoIntero(evento) {
    if (evento.key !== 'Escape' || !schermoIntero.value) return;
    if (dialogo.value || document.querySelector('.modal-backdrop')) return;
    esciSchermoIntero();
}

window.addEventListener('keydown', tastoSchermoIntero);

onBeforeUnmount(() => {
    window.removeEventListener('keydown', tastoSchermoIntero);
    if (schermoIntero.value) esciSchermoIntero();
});

// Lo schermo intero è del diagramma: cambiando vista o programma si torna alla
// pagina, invece di restare in un riquadro con dentro qualcos'altro.
watch(vista, (v) => { if (v !== 'diagramma' && schermoIntero.value) esciSchermoIntero(); });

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
        <div class="toolbar" style="margin-bottom:14px;">
            <p class="subtitle" style="margin:0;">
                I programmi dei lavori di questo cantiere: le lavorazioni con le
                loro date, da guardare come diagramma, elenco o calendario.
            </p>
            <button v-if="puoModificare" class="btn btn-sm" @click="apriCreazione">+ Nuovo programma</button>
        </div>

        <div v-if="!diagrammi.length" class="card empty">
            Questo cantiere non ha ancora un programma dei lavori.
            <template v-if="puoModificare">Creane uno per iniziare a pianificare le lavorazioni.</template>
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
                    <span v-if="g.pubblico" class="pill" title="Pubblicato">🔗</span>
                </button>
            </div>

            <!-- Quanto valgono i lavori, sopra la barra: è un dato del piano,
                 non un comando. Quando nessuna lavorazione ha un importo si
                 riduce a una riga: la funzione deve restare visibile, ma non
                 occupare mezza pagina per dire tre volte «0,00 €». -->
            <template v-if="attivo && piatte.length">
                <div v-if="conImporti" class="card riepilogo-economico">
                    <div class="voce">
                        <span class="etichetta">Valore complessivo</span>
                        <strong>{{ formatEuro(economia.totale) }}</strong>
                        <small v-if="economia.aForfait" class="muted">
                            le sole lavorazioni a prezzo proprio
                        </small>
                    </div>

                    <div class="voce">
                        <span class="etichetta">Maturato a oggi</span>
                        <strong>{{ formatEuro(economia.maturato) }}</strong>
                        <small class="muted">avanzamenti dichiarati</small>
                    </div>

                    <div v-if="attesoHaSenso" class="voce">
                        <span class="etichetta">Atteso a oggi</span>
                        <strong>{{ formatEuro(economia.atteso) }}</strong>
                        <small class="muted">in base al calendario</small>
                    </div>

                    <p v-if="economia.senzaImporto" class="muted avvertenza">
                        {{ economia.senzaImporto }}
                        {{ economia.senzaImporto === 1 ? 'lavorazione non ha' : 'lavorazioni non hanno' }}
                        un importo, quindi non {{ economia.senzaImporto === 1 ? 'è compresa' : 'sono comprese' }}
                        in questi totali.
                    </p>

                    <!-- Le lavorazioni a forfait non sono incomplete: il loro
                         valore è pattuito e sta nel preventivo. Qui si dice
                         dove, invece di lasciar credere che il piano valga
                         meno di quanto vale. -->
                    <p v-if="economia.aForfait" class="muted avvertenza">
                        {{ economia.aForfait }}
                        {{ economia.aForfait === 1 ? 'lavorazione è compresa' : 'lavorazioni sono comprese' }}
                        in un preventivo a forfait: quel valore è pattuito e si legge
                        nell'importo dei lavori, nella scheda del cantiere.
                    </p>
                </div>

                <!-- L'invito a mettere gli importi non compare dove la
                     gestione economica è spenta: sarebbe un consiglio a usare
                     una funzione che qualcuno ha deciso di non usare. -->
                <p v-else-if="conEconomia" class="muted senza-importi">
                    💰 Nessuna lavorazione ha un importo. Indicandolo — aprendo una
                    lavorazione, o importando un computo — qui compaiono il valore
                    complessivo e quello maturato a oggi. In alternativa una lavorazione
                    si può dichiarare compresa in un preventivo a forfait, che si aggiunge
                    dalla scheda del cantiere.
                </p>
            </template>

            <!-- La barra, divisa per ambito: come si guarda, cosa si aggiunge,
                 cosa si porta fuori, cosa si fa al diagramma. Prima era tutto su
                 una riga, e «Elimina» stava a un centimetro da «Rinomina» e a due
                 da «Esporta»: azioni che non hanno niente in comune se non
                 essere pulsanti. -->
            <div v-if="attivo" class="card barra-strumenti">
                <!-- Due righe fisse invece di un'unica fila che va a capo dove
                     capita: sopra come si guarda, sotto cosa si fa. Con la fila
                     unica ogni larghezza di finestra spezzava in un punto
                     diverso, e la barra sembrava montata a caso. -->
                <div class="riga-strumenti">
                <div class="ambito">
                    <span class="titolo-ambito">Vista</span>
                    <div class="zoom">
                        <button class="btn btn-sm" :class="vista === 'diagramma' ? '' : 'btn-light'"
                                @click="cambiaVista('diagramma')">Diagramma</button>
                        <button class="btn btn-sm" :class="vista === 'lista' ? '' : 'btn-light'"
                                @click="cambiaVista('lista')">Lista</button>
                        <button class="btn btn-sm" :class="vista === 'calendario' ? '' : 'btn-light'"
                                @click="cambiaVista('calendario')">Calendario</button>
                        <button v-if="vista === 'diagramma'" class="btn btn-light btn-sm"
                                title="Il diagramma su tutta la finestra, senza il resto della pagina"
                                @click="entraSchermoIntero">⛶ Schermo intero</button>
                    </div>
                </div>

                <div v-if="vista === 'diagramma'" class="ambito">
                    <span class="titolo-ambito">Scala</span>
                    <div class="zoom">
                        <button
                            v-for="(z, i) in ZOOM"
                            :key="z.etichetta"
                            class="btn btn-sm"
                            :class="i === zoom ? '' : 'btn-light'"
                            @click="zoom = i"
                        >{{ z.etichetta }}</button>
                    </div>
                </div>

                <div v-if="vista === 'diagramma'" class="ambito">
                    <span class="titolo-ambito">Evidenzia</span>
                    <div class="zoom">
                        <button class="btn btn-sm" :class="mostraInterferenze ? '' : 'btn-light'"
                                :aria-pressed="mostraInterferenze"
                                title="Segna in rosso i giorni in cui una lavorazione si svolge insieme ad altre"
                                @click="mostraInterferenze = !mostraInterferenze">⚠ Interferenze</button>
                    </div>
                </div>

                </div>

                <div class="riga-strumenti">
                <!-- Da solo: è l'unica cosa qui che si preme ogni giorno, e
                     accanto a un pulsante che si preme di rado si finisce per
                     cercarla fra le altre invece di vederla. -->
                <div v-if="puoModificare" class="ambito">
                    <span class="titolo-ambito">Lavorazioni</span>
                    <div class="zoom">
                        <button class="btn btn-sm" @click="apriNuova()">+ Lavorazione</button>
                        <button class="btn btn-light btn-sm storia" :disabled="!annullabili.length || ripristinando"
                                :title="annullabili.length ? `Annulla: ${annullabili.at(-1).etichetta} (Ctrl+Z)` : 'Niente da annullare'"
                                aria-label="Annulla" @click="annulla">↶</button>
                        <button class="btn btn-light btn-sm storia" :disabled="!ripetibili.length || ripristinando"
                                :title="ripetibili.length ? `Rifai: ${ripetibili.at(-1).etichetta} (Ctrl+Y)` : 'Niente da rifare'"
                                aria-label="Rifai" @click="ripeti">↷</button>
                    </div>
                </div>

                <!-- Solo in uscita. Il computo si carica creando il programma:
                     un file di lavorazioni rovesciato dentro un piano già
                     scritto non è quasi mai quello che si vuole, e averlo qui a
                     portata di clic lo faceva sembrare un'operazione ordinaria. -->
                <div class="ambito">
                    <span class="titolo-ambito">Esporta</span>
                    <div class="zoom">
                        <button v-if="vista === 'diagramma'" class="btn btn-light btn-sm"
                                title="Esporta il diagramma come immagine"
                                @click="apriEsportazione">🖼 Immagine</button>
                        <button class="btn btn-light btn-sm"
                                title="Cronoprogramma da stampare: tabella e diagramma a fogli, con il cartiglio"
                                @click="apriStampa">🖨 PDF</button>
                        <button class="btn btn-light btn-sm"
                                title="Scarica le lavorazioni come computo CSV, reimportabile"
                                @click="esportaComputo">📄 Computo</button>
                    </div>
                </div>

                <!-- In fondo e staccato: «Elimina» non deve stare accanto a
                     qualcosa che si preme spesso. Con lui le altre due cose che
                     si fanno al diagramma nel suo insieme — come si chiama e a
                     chi lo si fa vedere — invece che alle lavorazioni dentro.
                     Responsabile e azioni stanno in un blocco solo: vanno a capo
                     insieme, invece di lasciare il nome su una riga e i
                     pulsanti che lo riguardano sulla successiva. -->
                <div class="programma in-fondo">
                <div class="ambito">
                    <span class="titolo-ambito">Responsabile</span>
                    <span class="responsabile">{{ attivo.responsabile ?? 'il proprietario del cantiere' }}</span>
                </div>

                <div v-if="puoModificare" class="ambito">
                    <span class="titolo-ambito">Questo programma</span>
                    <div class="zoom">
                        <button class="btn btn-light btn-sm"
                                @click="apriRinomina(attivo)">Impostazioni</button>
                        <button class="btn btn-light btn-sm" @click="condivisione = true">
                            🔗 Condividi
                            <span v-if="attivo.pubblico" class="pill">attivo</span>
                        </button>
                        <button class="btn btn-light btn-sm"
                                title="Copia lavorazioni e dipendenze in un nuovo programma dello stesso cantiere"
                                @click="duplicaDiagramma(attivo)">Duplica</button>
                        <button class="btn btn-danger btn-sm" @click="eliminaDiagramma(attivo)">Elimina</button>
                    </div>
                </div>
                </div>
                </div>
            </div>

            <!-- Diagramma -->
            <template v-if="vista === 'diagramma'">
                <div class="area-gantt" :class="{ 'schermo-intero': schermoIntero, 'con-pannello-dentro': schermoIntero && dialogo }">
                <!-- A schermo intero, al posto di tutta la pagina: quello che
                     serve per lavorare sul diagramma, e l'uscita. -->
                <div v-if="schermoIntero" class="barra-schermo-intero">
                    <strong class="nome-programma">{{ attivo.nome }}</strong>
                    <div class="zoom">
                        <button
                            v-for="(z, i) in ZOOM"
                            :key="z.etichetta"
                            class="btn btn-sm"
                            :class="i === zoom ? '' : 'btn-light'"
                            @click="zoom = i"
                        >{{ z.etichetta }}</button>
                    </div>
                    <div class="zoom">
                        <button class="btn btn-sm" :class="mostraInterferenze ? '' : 'btn-light'"
                                :aria-pressed="mostraInterferenze"
                                title="Segna in rosso i giorni in cui una lavorazione si svolge insieme ad altre"
                                @click="mostraInterferenze = !mostraInterferenze">⚠ Interferenze</button>
                    </div>
                    <template v-if="puoModificare">
                        <button class="btn btn-sm" @click="apriNuova()">+ Lavorazione</button>
                        <button class="btn btn-light btn-sm storia" :disabled="!annullabili.length || ripristinando"
                                :title="annullabili.length ? `Annulla: ${annullabili.at(-1).etichetta} (Ctrl+Z)` : 'Niente da annullare'"
                                aria-label="Annulla" @click="annulla">↶</button>
                        <button class="btn btn-light btn-sm storia" :disabled="!ripetibili.length || ripristinando"
                                :title="ripetibili.length ? `Rifai: ${ripetibili.at(-1).etichetta} (Ctrl+Y)` : 'Niente da rifare'"
                                aria-label="Rifai" @click="ripeti">↷</button>
                    </template>
                    <button class="btn btn-light btn-sm esci" title="Torna alla pagina (Esc)" @click="esciSchermoIntero">
                        ✕ Esci
                    </button>
                </div>

                <div v-if="caricamentoLavorazioni" class="empty">Caricamento lavorazioni…</div>
                <DiagrammaGantt
                    v-else
                    :righe="righe"
                    :pratiche="praticheDaDisegnare"
                    :pixel-per-giorno="ZOOM[zoom].px"
                    :modificabile="puoModificare"
                    :scala="attivo.scala"
                    :data-zero="attivo.data_zero"
                    :interferenze="mostraInterferenze"
                    @interferenze="conInterferenze = $event"
                    @apri="apriEsistente"
                    @sposta="spostaDaDiagramma"
                    @riordina="riordina"
                    @nuova="apriNuova()"
                    @inserisci="apriNuova"
                    @termina="segnaTerminata"
                />

                <p v-if="avviso" class="avviso">{{ avviso }}</p>
                </div>
                <!-- Cosa vogliono dire le fasce rosse, e che non sono una
                     sentenza: lo sfasamento spaziale il programma non lo sa. -->
                <p v-if="mostraInterferenze && righe.length" class="muted suggerimento">
                    <template v-if="conInterferenze">
                        ⚠ I rettangoli rossi abbracciano le lavorazioni che lavorano negli
                        stessi giorni ({{ conInterferenze }}
                        {{ conInterferenze === 1 ? 'lavorazione coinvolta' : 'lavorazioni coinvolte' }}):
                        passa sopra una barra per sapere con quali. Le pause non contano,
                        e nemmeno una lavorazione con le sue sotto-lavorazioni. Due lavori
                        contemporanei possono stare in zone diverse del cantiere: le misure
                        di coordinamento si scrivono nel PSC, capitolo Interferenze.
                    </template>
                    <template v-else>
                        ⚠ Nessuna lavorazione si svolge negli stessi giorni di un'altra.
                    </template>
                </p>
                <p v-if="!avviso && puoModificare && righe.length" class="muted suggerimento">
                    Trascina una barra per spostarla nel tempo, i suoi bordi per
                    allungarla o accorciarla: chi dipende da lei slitta di conseguenza.
                    Con la maniglia a sinistra del nome cambi invece l'ordine delle righe,
                    e con la casella a destra segni la lavorazione come terminata.
                    Il bordo tratteggiato indica le lavorazioni da confermare, l'alone
                    viola punteggiato quelle da programmare.
                </p>

                <!-- Da dove escono i rombi blu in fondo, e dove si spengono:
                     chi li trova senza averli messi lui non deve cercarli fra
                     le lavorazioni, dove non sono. -->
                <p v-if="praticheDaDisegnare.length" class="muted suggerimento">
                    ◆ In fondo al diagramma ci sono
                    {{ praticheDaDisegnare.length === 1 ? 'la pratica edilizia' : 'le pratiche edilizie' }}
                    che hai marcato per il Gantt. Si aggiungono e si tolgono dal fascicolo
                    del cantiere, nella scheda generale.
                </p>

                <!-- Un cronoprogramma a giorni non ha un calendario dentro:
                     dirlo evita di andare a cercare la spunta che sembra non
                     aver funzionato. -->
                <p v-else-if="praticheMarcate && attivo?.scala === 'relativa'" class="muted suggerimento">
                    Le pratiche edilizie marcate per il Gantt non compaiono qui: questo
                    diagramma conta i giorni dal primo e non ha date di calendario in cui
                    collocarle. Fissa la data di inizio per vederle.
                </p>
            </template>

            <!-- Lista: l'unica vista che comprende anche le lavorazioni non
                 ancora collocate nel tempo. -->
            <template v-else-if="vista === 'lista'">
                <div v-if="caricamentoLavorazioni" class="empty">Caricamento lavorazioni…</div>
                <ListaLavorazioni
                    v-else
                    :righe="righe"
                    :scala="attivo.scala"
                    :data-zero="attivo.data_zero"
                    :modificabile="puoModificare"
                    :con-importi="conEconomia"
                    @apri="apriEsistente"
                    @inserisci="apriNuova"
                    @termina="segnaTerminata"
                    @sposta="({ lavorazione, giorni }) => spostaDaDiagramma({ lavorazione, giorniInizio: giorni, giorniFine: giorni })"
                />

                <p v-if="avviso" class="avviso">{{ avviso }}</p>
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

            <ImportaComputo
                v-if="importazione"
                :gantt-id="attivoId"
                :con-economia="conEconomia"
                @chiudi="importazione = false"
                @importato="computoImportato"
            />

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
                        <span v-if="l.assegnatario" class="pill">
                            <NomeAnagrafica
                                :tipo="l.assegnatario.tipo"
                                :id="l.assegnatario.id"
                                :nome="l.assegnatario.nome"
                            />
                        </span>
                    </li>
                </ul>
            </div>

            <!-- Diagramma a giorni relativi: collocarlo nel tempo -->
            <div v-if="attivo && attivo.scala === 'relativa' && puoModificare" class="card" style="margin-top:16px;">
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
                    il diagramma avrà date reali e finirà anche nei calendari. La pagina
                    pubblica invece si può condividere già adesso: mostra i giorni contati
                    dal primo.
                </p>
                <button class="btn" @click="fissaggio = true">Fissa la data di inizio</button>
            </div>

            <!-- Tornare a giorni relativi non è condivisione: è un cambio di
                 scala del piano, e resta una scelta a sé. -->
            <div v-if="attivo && puoModificare && attivo.scala !== 'relativa'" class="card" style="margin-top:16px;">
                <p class="muted" style="margin-top:0;">
                    Se la data di apertura salta, o se vuoi riusare questo programma come
                    modello per un altro cantiere, puoi togliere le date e tornare a
                    contare i giorni dal primo. Le lavorazioni non si spostano.
                </p>
                <button class="btn btn-light btn-sm" @click="rendiRelativo">
                    ⏱ Torna a giorni relativi
                </button>
            </div>
        </template>

        <!-- Condivisione: una pubblicazione sola, due indirizzi -->
        <div v-if="condivisione && attivo" class="modal-backdrop" @click.self="condivisione = false">
            <div class="modal">
                <h3>Condividi «{{ attivo.nome }}»</h3>

                <template v-if="!attivo.pubblico">
                    <p v-if="attivo.calendario !== false" class="muted" style="margin-top:0;">
                        Pubblicando il diagramma ottieni due indirizzi che portano allo
                        stesso programma: una <strong>pagina da aprire</strong> e un
                        <strong>calendario da sottoscrivere</strong>. Chi li riceve non deve
                        autenticarsi, e vede solo cosa si fa e quando — non gli importi, non
                        le note, non i promemoria.
                    </p>
                    <!-- A giorni relativi le date non ci sono: la pagina conta i
                         giorni dal primo, il calendario non avrebbe niente da
                         mettere nei giorni veri. -->
                    <p v-else class="muted" style="margin-top:0;">
                        Pubblicando il diagramma ottieni una <strong>pagina da aprire</strong>
                        nel browser, con il programma a giorni contati dall'apertura del
                        cantiere. Chi la riceve non deve autenticarsi, e vede solo cosa si fa
                        e quando — non gli importi, non le note, non i promemoria. Quando
                        fisserai la data di inizio arriverà anche il calendario da
                        sottoscrivere, con lo stesso indirizzo.
                    </p>
                    <p class="muted" style="font-size:.85rem;">
                        Gli indirizzi non sono indovinabili e i motori di ricerca non li
                        indicizzano, ma chiunque li riceva può girarli a qualcun altro.
                    </p>
                    <div class="modal-actions">
                        <button class="btn btn-light" @click="condivisione = false">Chiudi</button>
                        <button class="btn" @click="pubblica">Pubblica</button>
                    </div>
                </template>

                <template v-else>
                    <p class="etichetta-link">Pagina da aprire nel browser</p>
                    <div class="feed">
                        <code>{{ urlPagina }}</code>
                        <button class="btn btn-light btn-sm" @click="copia('pagina', urlPagina)">
                            {{ copiato === 'pagina' ? 'Copiato' : 'Copia' }}
                        </button>
                    </div>
                    <p class="muted nota-link">
                        Il programma in sola lettura, diagramma o lista. È quello che si manda
                        a un'impresa o al committente.
                    </p>

                    <p v-if="attivo.calendario === false" class="muted nota-link" style="margin-top:14px;">
                        📅 Il <strong>calendario da sottoscrivere</strong> arriverà quando fisserai
                        la data di inizio: questo programma conta ancora i giorni dal primo, e un
                        calendario ha bisogno di date vere.
                    </p>

                    <template v-else>
                    <p class="etichetta-link">Calendario da sottoscrivere</p>
                    <div class="feed">
                        <code>{{ urlFeed }}</code>
                        <button class="btn btn-light btn-sm" @click="copia('feed', urlFeed)">
                            {{ copiato === 'feed' ? 'Copiato' : 'Copia' }}
                        </button>
                    </div>
                    <p class="muted nota-link">
                        Da incollare in Nextcloud, iOS, Android, Outlook o Thunderbird: le
                        lavorazioni entrano nel calendario e si aggiornano da sole.
                    </p>
                    </template>

                    <p class="muted" style="font-size:.85rem; border-top:1px solid var(--border); padding-top:12px;">
                        La revoca azzera il token e spegne <strong>tutti gli indirizzi</strong>
                        di questo programma. Chi li aveva non rientra nemmeno ripubblicando: il token
                        nuovo è un altro.
                    </p>

                    <div class="modal-actions">
                        <button class="btn btn-danger btn-sm" @click="revoca">Revoca</button>
                        <button class="btn btn-light" @click="condivisione = false">Chiudi</button>
                    </div>
                </template>
            </div>
        </div>

        <!-- Esportazione come immagine -->
        <div v-if="esportazione" class="modal-backdrop" @click.self="esportazione = null">
            <form class="modal" @submit.prevent="esegui">
                <h3>Esporta il diagramma</h3>

                <div class="form-field">
                    <label>Formato</label>

                    <label class="scelta" :class="{ attiva: esportazione.formato === 'png' }">
                        <input type="radio" value="png" v-model="esportazione.formato" />
                        <span>
                            <strong>🖼 PNG</strong>
                            <small class="muted">
                                Immagine pronta da stampare o da allegare a una relazione.
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: esportazione.formato === 'svg' }">
                        <input type="radio" value="svg" v-model="esportazione.formato" />
                        <span>
                            <strong>📐 SVG</strong>
                            <small class="muted">
                                Vettoriale: si ingrandisce senza sgranare e si può ritoccare
                                con un programma di disegno.
                            </small>
                        </span>
                    </label>
                </div>

                <div class="form-field">
                    <label>Legenda delle imprese</label>

                    <label class="scelta" :class="{ attiva: esportazione.legenda === 'inclusa' }">
                        <input type="radio" value="inclusa" v-model="esportazione.legenda" :disabled="!legenda.length" />
                        <span>
                            <strong>Sotto il diagramma</strong>
                            <small class="muted">
                                Il colore di ogni impresa con il suo nome, in fondo all'immagine
                                (su ogni foglio, se spezzato).
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: esportazione.legenda === 'esclusa' }">
                        <input type="radio" value="esclusa" v-model="esportazione.legenda" />
                        <span>
                            <strong>Senza legenda</strong>
                            <small class="muted">Solo il diagramma.</small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: esportazione.legenda === 'sola' }">
                        <input type="radio" value="sola" v-model="esportazione.legenda" :disabled="!legenda.length" />
                        <span>
                            <strong>Solo la legenda</strong>
                            <small class="muted">
                                Un'immagine a parte con l'elenco delle imprese e dei loro
                                colori, senza il diagramma.
                            </small>
                        </span>
                    </label>

                    <small v-if="!legenda.length" class="muted">
                        Nessuna lavorazione ha un'impresa incaricata: non c'è legenda da mettere.
                    </small>
                </div>


                <!-- Una casella e non due scelte: è un'aggiunta al disegno,
                     come la tabella del PDF. -->
                <label v-if="esportazione.legenda !== 'sola'" style="display:flex; gap:8px; align-items:flex-start; margin:4px 0 10px;">
                    <input v-model="esportazione.interferenze" type="checkbox" style="width:auto; margin-top:3px;" :disabled="!rettangoliDaEsportare.length" />
                    <span>
                        Evidenzia le interferenze
                        <small class="muted" style="display:block;">
                            <template v-if="rettangoliDaEsportare.length">
                                Un rettangolo rosso attorno alle lavorazioni che lavorano negli
                                stessi giorni, come nel diagramma con «⚠ Interferenze» acceso.
                            </template>
                            <template v-else>Nessuna lavorazione si svolge negli stessi giorni di un'altra.</template>
                        </small>
                    </span>
                </label>

                <div v-if="esportazione.legenda !== 'sola'" class="form-field">
                    <label>Suddivisione</label>

                    <label class="scelta" :class="{ attiva: !esportazione.spezza }">
                        <input type="radio" :value="false" v-model="esportazione.spezza" />
                        <span>
                            <strong>Diagramma intero</strong>
                            <small class="muted">
                                Un'immagine sola, larga quanto serve.
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: esportazione.spezza }">
                        <input type="radio" :value="true" v-model="esportazione.spezza" />
                        <span>
                            <strong>Spezzato ogni tre mesi</strong>
                            <small class="muted">
                                Un'immagine per trimestre, ognuna con l'elenco completo delle
                                lavorazioni a sinistra: i fogli si affiancano e si leggono
                                come un unico diagramma.
                                <template v-if="fogliPrevisti">
                                    Ne verranno {{ fogliPrevisti }}.
                                </template>
                            </small>
                        </span>
                    </label>
                </div>

                <p v-if="esportazione.spezza && esportazione.legenda !== 'sola' && fogliPrevisti > 1" class="muted" style="font-size:.85rem;">
                    Il browser potrebbe chiederti il permesso di scaricare più file:
                    è normale, sono i fogli.
                </p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="esportazione = null">Annulla</button>
                    <button class="btn" :disabled="esportando">
                        {{ esportando ? 'Esportazione…' : 'Esporta' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Cronoprogramma in PDF -->
        <div v-if="stampa" class="modal-backdrop" @click.self="stampa = null">
            <form class="modal" @submit.prevent="eseguiStampa">
                <h3>Cronoprogramma in PDF</h3>

                <p class="muted" style="margin-top:-6px;">
                    In testa la tabella delle lavorazioni, poi il diagramma a fogli.
                    Ogni pagina porta il cartiglio con cantiere e programma.
                </p>

                <div class="form-field">
                    <label>Carta</label>

                    <label class="scelta" :class="{ attiva: stampa.carta === 'a3' }">
                        <input type="radio" value="a3" v-model="stampa.carta" />
                        <span>
                            <strong>A3 orizzontale</strong>
                            <small class="muted">
                                Tre mesi per foglio. È il formato da appendere in baracca o
                                da portare in riunione.
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: stampa.carta === 'a4' }">
                        <input type="radio" value="a4" v-model="stampa.carta" />
                        <span>
                            <strong>A4 orizzontale</strong>
                            <small class="muted">
                                Due mesi per foglio, alla stessa grandezza di scrittura: più
                                fogli, ma si stampa con qualunque stampante.
                            </small>
                        </span>
                    </label>
                </div>

                <label v-if="stampa.legenda !== 'sola'" style="display:flex; gap:8px; align-items:center; margin:4px 0 10px;">
                    <input v-model="stampa.tabella" type="checkbox" style="width:auto;" />
                    <span>Comincia con la tabella delle lavorazioni</span>
                </label>

                <!-- Il cartiglio resta su ogni pagina (cantiere e programma);
                     queste due righe si tolgono quando il foglio va a chi non
                     deve vedere lo studio o chi l'ha stampato. -->
                <label style="display:flex; gap:8px; align-items:flex-start; margin:4px 0 10px;">
                    <input v-model="stampa.intestazione" type="checkbox" style="width:auto; margin-top:3px;" />
                    <span>
                        {{ cantiere?.intestazione_personale ? 'Intestazione personale' : 'Intestazione dello studio' }}
                        <small class="muted" style="display:block;">Logo, nome e sottotitolo nel cartiglio.</small>
                    </span>
                </label>

                <label style="display:flex; gap:8px; align-items:flex-start; margin:4px 0 10px;">
                    <input v-model="stampa.firmaStampa" type="checkbox" style="width:auto; margin-top:3px;" />
                    <span>
                        Data e autore della stampa
                        <small class="muted" style="display:block;">La riga «stampato il … da …» nel cartiglio.</small>
                    </span>
                </label>

                <!-- Una casella e non due scelte: è un'aggiunta al disegno,
                     come la tabella del PDF. -->
                <label v-if="stampa.legenda !== 'sola'" style="display:flex; gap:8px; align-items:flex-start; margin:4px 0 10px;">
                    <input v-model="stampa.interferenze" type="checkbox" style="width:auto; margin-top:3px;" :disabled="!rettangoliDaEsportare.length" />
                    <span>
                        Evidenzia le interferenze
                        <small class="muted" style="display:block;">
                            <template v-if="rettangoliDaEsportare.length">
                                Un rettangolo rosso attorno alle lavorazioni che lavorano negli
                                stessi giorni, come nel diagramma con «⚠ Interferenze» acceso.
                            </template>
                            <template v-else>Nessuna lavorazione si svolge negli stessi giorni di un'altra.</template>
                        </small>
                    </span>
                </label>


                <div class="form-field">
                    <label>Legenda delle imprese</label>

                    <label class="scelta" :class="{ attiva: stampa.legenda === 'piede' }">
                        <input type="radio" value="piede" v-model="stampa.legenda" />
                        <span>
                            <strong>In fondo a ogni pagina</strong>
                            <small class="muted">
                                Ogni foglio staccato dice da solo di chi è ogni colore.
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: stampa.legenda === 'pagina' }">
                        <input type="radio" value="pagina" v-model="stampa.legenda" />
                        <span>
                            <strong>Su una pagina a parte, in coda</strong>
                            <small class="muted">
                                Più grande e leggibile, da stampare a sé e appendere accanto
                                ai fogli del diagramma.
                            </small>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: stampa.legenda === 'nessuna' }">
                        <input type="radio" value="nessuna" v-model="stampa.legenda" />
                        <span>
                            <strong>Senza legenda</strong>
                        </span>
                    </label>

                    <label class="scelta" :class="{ attiva: stampa.legenda === 'sola' }">
                        <input type="radio" value="sola" v-model="stampa.legenda" :disabled="!legenda.length" />
                        <span>
                            <strong>Solo la legenda</strong>
                            <small class="muted">
                                Un PDF di una pagina con le imprese e i loro colori, con il
                                cartiglio del cantiere: né tabella né diagramma.
                            </small>
                        </span>
                    </label>

                    <small v-if="!legenda.length" class="muted">
                        Nessuna lavorazione ha un'impresa incaricata: la legenda non ci sarà comunque.
                    </small>
                </div>

                <p v-if="stampa.legenda !== 'sola'" class="muted" style="font-size:.85rem;">
                    <template v-if="fogliStampa.length">
                        Il diagramma occuperà {{ fogliStampa.length }}
                        {{ fogliStampa.length === 1 ? 'foglio' : 'fogli' }}.
                    </template>
                    <template v-else>
                        Nessuna lavorazione ha ancora delle date: ci sarà solo la tabella.
                    </template>
                </p>

                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="stampa = null">Annulla</button>
                    <button class="btn" :disabled="stampando || (stampa.legenda === 'sola' ? !legenda.length : (!fogliStampa.length && !stampa.tabella))">
                        {{ stampando ? 'Preparazione…' : 'Scarica il PDF' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Nuovo programma dei lavori -->
        <div v-if="nuovo" class="modal-backdrop" @click.self="nuovo = null">
            <form class="modal" @submit.prevent="creaDiagramma">
                <h3>Nuovo programma dei lavori</h3>

                <p class="muted" style="margin-top:0;">
                    Le lavorazioni, con le loro date e i loro importi. Lo stesso programma
                    si guarda poi come diagramma, come elenco o sul calendario.
                </p>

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

                <!-- L'importazione sta qui e non fra le opzioni di un programma
                     già fatto: un computo si carica quando si comincia, non a
                     metà. Fra le opzioni restava a portata di clic e invitava a
                     rovesciare un secondo computo dentro un piano già scritto,
                     che non è quasi mai quello che si vuole. -->
                <p class="muted parti-da">
                    Hai il computo in un file CSV? Crea il programma e <strong>importa</strong>
                    il file subito dopo: le lavorazioni vengono create da lì, con le loro
                    date e i loro importi.
                </p>

                <!-- Tutti e due inviano il modulo, e a distinguerli è una
                     bandierina. Il secondo era `type="button"`: saltava la
                     validazione del browser, partiva con il nome vuoto e il
                     server rispondeva 422 — un pulsante che non fa niente e non
                     dice niente. Il campo è `required`, e chi invia lo scopre
                     prima di uscire dalla pagina. -->
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="nuovo = null">Annulla</button>
                    <button type="submit" class="btn btn-light" :disabled="creando"
                            @click="conComputo = true">Crea e importa un computo</button>
                    <button type="submit" class="btn" :disabled="creando"
                            @click="conComputo = false">Crea</button>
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
                <!-- Il programma si scrive spesso prima delle gare: si sa che
                     servirà «l'impresa degli scavi», non chi sarà. -->
                <label class="riga-check">
                    <input v-model="rinomina.imprese_da_definire" type="checkbox" />
                    <span>Permetti di affidare le lavorazioni a imprese non ancora scelte</span>
                </label>
                <small v-if="rinomina.imprese_da_definire" class="muted" style="display:block; margin:-4px 0 0 26px;">
                    Nel dialogo della lavorazione si potrà scrivere il nome di un'impresa che
                    non c'è ancora: il programma le dà un colore suo, e lo stesso nome
                    porta sempre lo stesso colore.
                </small>
                <!-- Chi ne risponde: i ritardi e le lavorazioni da programmare
                     di questo programma vanno nella sua dashboard, e in quella
                     di nessun altro. -->
                <!-- Quando l'impresa vera è stata scelta, si sostituisce qui:
                     tutte le sue lavorazioni in un colpo, invece di riaprirle
                     una a una con il rischio di dimenticarne qualcuna. -->
                <div v-if="daDefinireCantiere.length" class="form-field da-definire-cantiere">
                    <label>Imprese da definire del cantiere</label>
                    <ul>
                        <li v-for="i in daDefinireCantiere" :key="i.id">
                            <span class="nome-provvisorio">
                                <span class="pallino-provvisorio" :style="{ background: i.colore }"></span>{{ i.nome }}
                                <small class="muted">
                                    {{ i.lavorazioni_count === 0 ? 'nessuna lavorazione' : (i.lavorazioni_count === 1 ? '1 lavorazione' : `${i.lavorazioni_count} lavorazioni`) }}
                                </small>
                            </span>
                            <template v-if="i.lavorazioni_count">
                                <select v-model="sceltaVera[i.id]" :aria-label="`Impresa vera al posto di ${i.nome}`">
                                    <option :value="undefined" disabled>Scelta: …</option>
                                    <option v-for="a in assegnatari" :key="`${a.tipo}:${a.id}`" :value="`${a.tipo}:${a.id}`">
                                        {{ a.nome }}{{ a.tipo === 'impresa' ? '' : ` (${a.tipo})` }}
                                    </option>
                                </select>
                                <button type="button" class="btn btn-sm"
                                        :disabled="!sceltaVera[i.id] || sostituendo === i.id"
                                        @click="sostituisciDaDefinire(i)">Sostituisci</button>
                            </template>
                            <button v-else type="button" class="btn btn-sm btn-light" @click="togliDaDefinire(i)">Togli</button>
                        </li>
                    </ul>
                    <small class="muted">
                        Scelta l'impresa vera, le passano tutte le lavorazioni del nome provvisorio,
                        in tutti i programmi del cantiere. Se non è nel menu, aggiungila prima da
                        <em>Chi ci lavora</em>.
                    </small>
                </div>

                <div class="form-field" style="margin-top:12px;">
                    <label>Responsabile</label>
                    <select v-model="nuovoResponsabile">
                        <option :value="null" disabled>— scegli —</option>
                        <option v-for="u in responsabiliPossibili" :key="u.id" :value="u.id">{{ u.nome }}</option>
                    </select>
                    <small class="muted">
                        I ritardi e le lavorazioni da programmare di questo programma compaiono
                        nella sua dashboard. Si può scegliere solo chi può modificare la pianificazione.
                    </small>
                </div>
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
            :prima-di="dialogo.primaDi"
            :altre="piatte"
            :assegnatari="assegnatari"
            :imprese-da-definire="impreseDaDefinire"
            :con-imprese-da-definire="!!attivo?.imprese_da_definire"
            :preventivi="preventivi"
            :con-economia="conEconomia"
            :scala="attivo?.scala"
            :data-zero="attivo?.data_zero"
:sola-lettura="!puoModificare"
            @salvata="dopoSalvataggio"
            @eliminata="dopoEliminazione"
            @chiudi="dialogo = null"
        />
    </div>
</template>

<style scoped>
/* --- Riepilogo economico --- */

.riepilogo-economico {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 32px;
    align-items: flex-end;
    margin-bottom: 16px;
}

.riepilogo-economico .voce { display: flex; flex-direction: column; gap: 2px; }

.riepilogo-economico .etichetta {
    font-size: .78rem;
    letter-spacing: .04em;
    text-transform: uppercase;
    color: #6b7280;
}

.riepilogo-economico strong { font-size: 1.15rem; }
.riepilogo-economico small { font-size: .78rem; }
.riepilogo-economico .avvertenza { flex-basis: 100%; margin: 0; font-size: .85rem; }

/* La versione ridotta: si vede che la funzione esiste, non pretende attenzione. */
.senza-importi {
    margin: 0 0 14px;
    font-size: 13px;
}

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

/* Gruppi affiancati dove c'è spazio, a capo dove non ce n'è: ognuno resta
   intero con la sua etichetta, invece di spezzarsi a metà come faceva la fila
   unica di pulsanti. */
/* Allineati in alto: le etichette dei gruppi stanno tutte sulla stessa linea,
   e sotto i pulsanti, alti tutti uguali, ne formano un'altra. In basso, il
   gruppo del responsabile — un nome e non pulsanti — scivolava giù rispetto
   agli altri. */
.barra-strumenti {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 14px;
    padding: 12px 16px;
    /* La regola di «in-fondo» guarda quanto è larga la barra, non la finestra:
       la barra laterale dell'applicazione si mangia una parte variabile dello
       schermo, e la larghezza della finestra non dice se la riga ci sta. */
    container-type: inline-size;
}

.riga-strumenti {
    display: flex;
    align-items: flex-start;
    gap: 10px 22px;
    flex-wrap: wrap;
}

.ambito { display: flex; flex-direction: column; gap: 4px; }

/* Spinge l'ambito distruttivo a destra quando la riga ha spazio: «Elimina» non
   deve trovarsi sotto il dito di chi cercava «Importa». Solo quando la riga di
   sotto ci sta intera: andato a capo, a destra resterebbe solo e staccato da
   tutto il resto. */
@container (min-width: 880px) {
    .in-fondo { margin-left: auto; }
}

.programma { display: flex; gap: 10px 22px; flex-wrap: wrap; align-items: flex-start; }

.titolo-ambito {
    font-size: .7rem;
    letter-spacing: .06em;
    text-transform: uppercase;
    color: #6b7280;
    font-weight: 700;
}

/* Le sei scale più i tre pulsanti di vista non stanno su una riga di
   telefono: senza `wrap` la barra sfonderebbe la scheda e allargherebbe la
   pagina, che è esattamente ciò che il diagramma evita con cura poche righe
   più sotto. */
.zoom { display: flex; gap: 4px; flex-wrap: wrap; }

/* Alti uguali: un'emoji nel testo allungava il pulsante di un paio di pixel,
   e le file dei gruppi accanto non stavano più sulla stessa linea. */
.barra-strumenti .zoom .btn {
    height: 30px;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

/* Larghezza del pannello (420px) più il suo respiro. */
.con-pannello { padding-right: 440px; }

/* --- Schermo intero --- */

/* Sopra tutta l'applicazione, barra in alto dei telefoni compresa. Il
   pannello della lavorazione e i dialoghi gli stanno sopra a loro volta:
   vedi `gantt-schermo-intero` in bootstrap.css. */
.area-gantt.schermo-intero {
    position: fixed;
    inset: 0;
    z-index: 51;
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 10px 14px 14px;
    background: var(--bg);
    /* Il diagramma prende tutta l'altezza che resta sotto la barra. */
    --gantt-altezza-massima: calc(100dvh - 72px);
}

/* Con il pannello aperto il diagramma si stringe e resta leggibile accanto. */
.area-gantt.schermo-intero.con-pannello-dentro { right: 420px; }

.barra-schermo-intero {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px 14px;
}
.barra-schermo-intero .nome-programma { font-size: 1rem; }
.barra-schermo-intero .esci { margin-left: auto; }

/* Le frecce di annulla e rifai: un segno, non una parola, e abbastanza grandi
   da prenderle al volo. Cosa annullano lo dice il suggerimento. */
.storia { font-size: 1.05rem; line-height: 1; padding-left: 10px; padding-right: 10px; }
.area-gantt.schermo-intero .avviso { margin: 0; }

@media (max-width: 560px) {
    /* Su schermo stretto il pannello è un foglio dal basso: la pagina non si
       stringe, si copre e basta. */
    .con-pannello { padding-right: 0; }
    .area-gantt.schermo-intero.con-pannello-dentro { right: 0; }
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

.etichetta-link {
    margin: 16px 0 6px;
    font-size: 13px;
    font-weight: 600;
}

.etichetta-link:first-of-type { margin-top: 0; }

.nota-link { font-size: .85rem; margin: 6px 0 0; }

.da-definire-cantiere { margin-top: 12px; }
.da-definire-cantiere ul { list-style: none; margin: 0 0 6px; padding: 0; }
.da-definire-cantiere li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 6px 0;
    border-bottom: 1px solid #eef1f4;
}
.da-definire-cantiere select { flex: 1 1 160px; width: auto; min-width: 0; }
.nome-provvisorio { flex: 1 1 100%; display: flex; align-items: center; gap: 6px; font-weight: 600; }
.nome-provvisorio small { font-weight: 400; }
.pallino-provvisorio { display: inline-block; width: 11px; height: 11px; border-radius: 50%; flex: 0 0 auto; }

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
/* Alto quanto una fila di pulsanti, col testo al centro: sta sulla stessa
   linea dei gruppi accanto. */
.responsabile { font-size: .85rem; color: #44505c; min-height: 30px; display: flex; align-items: center; }
</style>

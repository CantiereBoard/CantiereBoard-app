<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { formatData } from '../lib/format';
import { famigliaDi, larghezzaTesto, stileEtichetta } from '../lib/testo';
import { aGiorno, avanzamentoPerPezzo, etichettaTratto, geometriaTratti, interruzioni, modificaTratto, tratti } from '../lib/interruzioni';

/**
 * Diagramma di Gantt disegnato a mano, senza librerie esterne.
 *
 * Il progetto non usa librerie di componenti (vedi CONTRIBUTING.md) e un Gantt
 * di questa portata — barre, annidamento a un livello, frecce di dipendenza —
 * costa meno da scrivere che da domare: le librerie del settore vanno quasi
 * sempre piegate a forza per assegnare colori per impresa e per distinguere le
 * lavorazioni non confermate.
 */
const props = defineProps({
    // Righe già appiattite: { lavorazione, livello } — livello 0 o 1.
    righe: { type: Array, required: true },
    // Larghezza di un giorno in pixel: la decide chi ospita il diagramma.
    pixelPerGiorno: { type: Number, default: 26 },
    // Con false le barre si aprono ma non si trascinano.
    modificabile: { type: Boolean, default: true },
    // 'reale' = asse a date di calendario; 'relativa' = asse a giorni contati
    // da "Giorno 1", per il cronoprogramma preliminare.
    scala: { type: String, default: 'reale' },
    // Il giorno che vale "Giorno 1". Serve solo alla scala relativa.
    dataZero: { type: String, default: null },
    /**
     * Pratiche edilizie da leggere insieme al piano, già nella forma di una
     * lavorazione milestone: { id, nome, data_inizio, data_fine, colore,
     * dettaglio }.
     *
     * Righe a parte e non dentro `righe`: non appartengono al diagramma. Non si
     * trascinano — spostare un permesso di costruire non è una cosa che si fa
     * con il mouse — non si riordinano, non hanno dipendenze e non finiscono
     * nella sequenza che il riordino manda al server. Tenerle fuori da `righe`
     * è il modo di dirlo una volta sola invece di escluderle in ognuna di
     * quelle funzioni.
     */
    pratiche: { type: Array, default: () => [] },
    /**
     * Alto quanto le sue righe invece che quanto la finestra: si scende con la
     * pagina e non dentro il riquadro, che di lato scorre ancora da sé. Vedi
     * "La testata che segue la pagina" qui sotto.
     */
    altezzaLibera: { type: Boolean, default: false },
    /**
     * Segna sulle barre i giorni in cui una lavorazione si svolge insieme ad
     * altre. Si accende e si spegne da fuori: è una lente per guardare il
     * piano, non una sua proprietà.
     */
    interferenze: { type: Boolean, default: false },
});

const emit = defineEmits(['apri', 'sposta', 'riordina', 'nuova', 'inserisci', 'termina', 'interferenze']);

const ALTEZZA_RIGA = 34;

// --- Nomi che non ci stanno ---------------------------------------------
//
// Un nome troncato con i puntini nasconde un'informazione, e nella colonna di
// sinistra è l'unica cosa che identifica la riga. Quando non ci sta: se manca
// poco si rimpicciolisce, se manca tanto va su due righe. La misura la fa un
// canvas, perché il CSS da solo sa solo troncare.

const colonnaNomi = ref(null);
const larghezzaColonna = ref(232);
const famigliaNomi = ref('sans-serif');

let osservatore = null;

onMounted(() => {
    if (colonnaNomi.value === null) return;

    famigliaNomi.value = famigliaDi(colonnaNomi.value);

    // La colonna cambia larghezza sotto i 720px, e la pagina può stringersi
    // quando si apre il pannello di una lavorazione: una misura presa una volta
    // sola sarebbe sbagliata metà del tempo.
    osservatore = new ResizeObserver(([voce]) => {
        larghezzaColonna.value = voce.contentRect.width;
    });

    osservatore.observe(colonnaNomi.value);
});

onBeforeUnmount(() => osservatore?.disconnect());

// --- Spostarsi trascinando lo sfondo --------------------------------------
//
// Un diagramma lungo un anno è largo metri, e la barra di scorrimento è un
// bersaglio sottile in fondo al riquadro. Afferrare lo sfondo vuoto e
// trascinare sposta la vista in tutt'e due le direzioni, come una mappa. Solo
// col mouse: con le dita il diagramma scorre già da sé, e solo sullo sfondo —
// barre e maniglie hanno già un gesto loro, che resta quello.

const scorrimento = ref(null);
const panoramica = ref(null); // { x, y, sinistra, alto } all'inizio del gesto

function avviaPanoramica(evento) {
    if (evento.pointerType !== 'mouse' || evento.button !== 0) return;
    if (evento.target.closest('.gantt-barra, .gantt-maniglia, button, a, input, label')) return;
    if (!scorrimento.value) return;

    panoramica.value = {
        x: evento.clientX,
        y: evento.clientY,
        sinistra: scorrimento.value.scrollLeft,
        alto: scorrimento.value.scrollTop,
    };

    window.addEventListener('pointermove', muoviPanoramica);
    window.addEventListener('pointerup', chiudiPanoramica, { once: true });
    evento.preventDefault();
}

function muoviPanoramica(evento) {
    if (!panoramica.value || !scorrimento.value) return;

    scorrimento.value.scrollLeft = panoramica.value.sinistra - (evento.clientX - panoramica.value.x);
    scorrimento.value.scrollTop = panoramica.value.alto - (evento.clientY - panoramica.value.y);
}

function chiudiPanoramica() {
    panoramica.value = null;
    window.removeEventListener('pointermove', muoviPanoramica);
}

onBeforeUnmount(chiudiPanoramica);

// --- La testata che segue la pagina ----------------------------------------
//
// Con l'altezza libera il riquadro non scorre in verticale, e `sticky` resta
// agganciato a lui: il riquadro scorre comunque di lato, quindi la testata non
// si attacca alla pagina. Si sposta a mano allora, quanto basta perché resti in
// cima alla finestra finché il diagramma è in vista, e non oltre l'ultima riga.

const scesaTestata = ref(0);
let fotogramma = 0;

function seguiPagina() {
    fotogramma = 0;
    if (!scorrimento.value) return;

    const riquadro = scorrimento.value.getBoundingClientRect();
    const massimo = Math.max(0, riquadro.height - altezzaTestata.value - ALTEZZA_RIGA);

    scesaTestata.value = Math.min(Math.max(0, -riquadro.top), massimo);
}

function chiediSeguiPagina() {
    if (!fotogramma) fotogramma = requestAnimationFrame(seguiPagina);
}

const stileScesa = computed(() => (scesaTestata.value
    ? { transform: `translateY(${scesaTestata.value}px)` }
    : {}));

onMounted(() => {
    if (!props.altezzaLibera) return;

    // In cattura: chi scorre può essere la finestra o un contenitore qualsiasi
    // sopra il diagramma, e a tutti e due va dietro allo stesso modo.
    window.addEventListener('scroll', chiediSeguiPagina, { passive: true, capture: true });
    window.addEventListener('resize', chiediSeguiPagina, { passive: true });
    chiediSeguiPagina();
});

onBeforeUnmount(() => {
    window.removeEventListener('scroll', chiediSeguiPagina, { capture: true });
    window.removeEventListener('resize', chiediSeguiPagina);
    if (fotogramma) cancelAnimationFrame(fotogramma);
});

/**
 * Lo spazio che resta al nome, tolto tutto quello che gli sta accanto:
 * la maniglia del riordino, il ramo delle sotto-lavorazioni, il pallino
 * dell'assegnatario, la spunta di «terminata».
 */
function spazioPerNome(riga) {
    let spazio = larghezzaColonna.value - 24;      // il padding orizzontale

    if (props.modificabile) spazio -= 42;          // ⠿ e la spunta
    if (riga.livello > 0) spazio -= 22;            // └─
    if (riga.lavorazione.assegnatario) spazio -= 15; // il pallino

    return spazio;
}

function stileNome(riga) {
    return stileEtichetta(riga.lavorazione.nome, spazioPerNome(riga), {
        corpo: riga.livello > 0 ? 12.5 : 13,
        famiglia: famigliaNomi.value,
        peso: riga.livello > 0 ? 400 : 500,
    });
}

// --- Geometria del tempo -------------------------------------------------

const GIORNO_MS = 86_400_000;

/** Giorno a mezzanotte UTC: evita che il fuso sposti le barre di un giorno. */
function giorno(valore) {
    const [a, m, g] = String(valore).slice(0, 10).split('-').map(Number);
    return Date.UTC(a, m - 1, g);
}

const relativa = computed(() => props.scala === 'relativa');

/**
 * Numero di giorno mostrato all'utente: 1 il giorno di `dataZero`, poi a
 * salire. Nella scala relativa non esistono date, esistono distanze.
 */
function numeroGiorno(tempo) {
    if (!props.dataZero) return 1;

    return Math.round((tempo - giorno(props.dataZero)) / GIORNO_MS) + 1;
}

/**
 * Tutto ciò che è collocato nel tempo, lavorazioni e pratiche insieme.
 *
 * Le pratiche entrano nel calcolo degli estremi: un permesso di costruire
 * rilasciato tre mesi prima dell'apertura del cantiere deve allargare l'asse,
 * non finire fuori dal disegno.
 */
const conDate = computed(() => [
    ...props.righe.map((r) => r.lavorazione),
    ...props.pratiche,
].filter((l) => l.data_inizio && l.data_fine));

/**
 * Estremi del diagramma, con qualche giorno di respiro ai lati perché le barre
 * non finiscano appiccicate al bordo.
 */
const intervallo = computed(() => {
    if (!conDate.value.length) return null;

    const inizi = conDate.value.map((l) => giorno(l.data_inizio));
    const fini = conDate.value.map((l) => giorno(l.data_fine));

    // Due giorni di respiro a sinistra, tre a destra, perché le barre non
    // finiscano appiccicate al bordo.
    let dal = Math.min(...inizi) - 2 * GIORNO_MS;

    // Nella scala relativa l'asse non va mai prima del Giorno 1: il respiro
    // produrrebbe caselle numerate 0 e -1, che in un cronoprogramma non
    // significano niente.
    if (relativa.value && props.dataZero) {
        dal = Math.max(dal, giorno(props.dataZero));
    }

    return { dal, al: Math.max(...fini) + 3 * GIORNO_MS };
});

const totaleGiorni = computed(() => (
    intervallo.value ? Math.round((intervallo.value.al - intervallo.value.dal) / GIORNO_MS) : 0
));

const larghezza = computed(() => totaleGiorni.value * props.pixelPerGiorno);
const altezza = computed(() => (props.righe.length + props.pratiche.length) * ALTEZZA_RIGA);

/** La prima riga delle pratiche: vengono dopo tutte le lavorazioni. */
const primaPratica = computed(() => props.righe.length);

/** Elenco dei giorni, per la griglia e per l'intestazione. */
const giorni = computed(() => {
    if (!intervallo.value) return [];

    return Array.from({ length: totaleGiorni.value }, (_, i) => {
        const tempo = intervallo.value.dal + i * GIORNO_MS;
        const data = new Date(tempo);
        const settimana = data.getUTCDay();
        const relativo = numeroGiorno(tempo);

        return {
            indice: i,
            data,
            relativo,
            numero: relativa.value ? relativo : data.getUTCDate(),
            // Sabato e domenica restano ombreggiati anche nella scala relativa:
            // un cronoprogramma senza date ha comunque una settimana lavorativa,
            // e vederla aiuta a stimare le durate.
            festivo: settimana === 0 || settimana === 6,
            // L'ultimo giorno prima del confine da marcare nella griglia: la
            // fine del mese nella scala reale, la fine di una settimana in
            // quella relativa. L'ultimo e non il primo perché la riga è il
            // bordo destro della colonna, come nell'intestazione: marcando il
            // primo giorno cadeva un giorno più in là del confine disegnato
            // sopra.
            fineBlocco: relativa.value
                ? relativo % 7 === 0
                : new Date(tempo + GIORNO_MS).getUTCDate() === 1,
        };
    });
});

/**
 * Un mese relativo vale quattro settimane.
 *
 * In un cronoprogramma senza date i mesi non esistono davvero: servono solo
 * come scala grossolana per leggere le durate ("finiamo verso il terzo mese").
 * Farli di 28 giorni invece che di 30 li tiene **allineati alle settimane**, e
 * un'intestazione dove le due righe combaciano si legge molto meglio di una
 * dove la settimana 5 sta a cavallo fra due mesi. Lo scarto rispetto a un mese
 * di calendario è di due giorni, irrilevante per una programmazione preliminare.
 */
const GIORNI_PER_MESE_RELATIVO = 28;

/**
 * Accorpa i giorni consecutivi che condividono la stessa etichetta.
 *
 * Serve a entrambe le righe dell'intestazione, e fa sì che un blocco tagliato
 * ai bordi del diagramma resti largo quanto la parte visibile invece che
 * quanto un blocco intero.
 */
function accorpa(etichettaDi) {
    const blocchi = [];

    for (const g of giorni.value) {
        const chiave = etichettaDi(g);
        const ultimo = blocchi[blocchi.length - 1];

        if (ultimo && ultimo.chiave === chiave) {
            ultimo.giorni += 1;
        } else {
            blocchi.push({ chiave, giorni: 1 });
        }
    }

    return blocchi;
}

/**
 * Numera i blocchi mettendo la parola solo sul primo.
 *
 * "Mese 1, 2, 3" invece di "Mese 1, Mese 2, Mese 3": la parola serve una volta
 * sola a dire cosa sono i numeri, ripeterla su ogni casella è rumore che ruba
 * spazio proprio dove ce n'è poco. Il primo blocco visibile porta la parola
 * anche quando non è il numero 1, perché il diagramma può cominciare a metà.
 */
function conLegenda(blocchi, parola) {
    // La parola va sul primo blocco **abbastanza largo da contenerla**, non
    // semplicemente sul primo: ai bordi del diagramma i blocchi sono tagliati,
    // e metterla lì la mostrerebbe come "Sett…". Stima prudente della
    // larghezza del testo.
    const servono = (parola.length + 4) * 7;
    const conLaParola = blocchi.findIndex((b) => b.giorni * props.pixelPerGiorno >= servono);

    return blocchi.map((b, i) => ({
        ...b,
        etichetta: i === conLaParola ? `${parola} ${b.chiave}` : String(b.chiave),
    }));
}

/**
 * Riga superiore dell'intestazione: i mesi.
 *
 * Nella scala reale sono i mesi di calendario, con il nome per esteso; in
 * quella relativa sono blocchi di quattro settimane numerati da 1.
 */
const mesi = computed(() => {
    if (!relativa.value) {
        return accorpa((g) => g.data.toLocaleDateString('it-IT', {
            month: 'long', year: 'numeric', timeZone: 'UTC',
        })).map((b) => ({ ...b, etichetta: b.chiave }));
    }

    const blocchi = accorpa((g) => Math.floor((g.relativo - 1) / GIORNI_PER_MESE_RELATIVO) + 1);

    return conLegenda(blocchi, 'Mese');
});

/**
 * Riga intermedia: le settimane. Solo nella scala relativa — con date vere il
 * numero della settimana dell'anno direbbe poco e l'intestazione ha già il mese
 * e il giorno.
 */
const settimane = computed(() => {
    if (!relativa.value) return [];

    const blocchi = accorpa((g) => Math.floor((g.relativo - 1) / 7) + 1);

    return conLegenda(blocchi, 'Settimana');
});

const mostraGiorni = computed(() => props.pixelPerGiorno >= 18);

// Altezze delle righe dell'intestazione. Calcolate e non fisse perché il
// numero di righe cambia: la scala relativa ne ha una in più, e la riga dei
// giorni sparisce quando le colonne sono troppo strette per leggerli.
const ALTEZZA_MESI = 24;
const ALTEZZA_SETTIMANE = 20;
const ALTEZZA_GIORNI = 22;

const altezzaTestata = computed(() => ALTEZZA_MESI
    + (relativa.value ? ALTEZZA_SETTIMANE : 0)
    + (mostraGiorni.value ? ALTEZZA_GIORNI : 0));

const oggi = computed(() => {
    // In un diagramma a giorni relativi "oggi" non vuol dire niente: il piano
    // non è ancora collocato nel tempo.
    if (!intervallo.value || relativa.value) return null;

    const adesso = new Date();
    const chiave = Date.UTC(adesso.getFullYear(), adesso.getMonth(), adesso.getDate());

    if (chiave < intervallo.value.dal || chiave > intervallo.value.al) return null;

    return ((chiave - intervallo.value.dal) / GIORNO_MS) * props.pixelPerGiorno;
});

function geometria(lavorazione) {
    const dal = giorno(lavorazione.data_inizio);
    const al = giorno(lavorazione.data_fine);

    return {
        // Il giorno di fine è incluso, quindi la barra lo copre per intero.
        sinistra: ((dal - intervallo.value.dal) / GIORNO_MS) * props.pixelPerGiorno,
        larghezza: Math.max(((al - dal) / GIORNO_MS + 1) * props.pixelPerGiorno, 6),
    };
}

/** Il lato del rombo, prima della rotazione. */
const LATO_MILESTONE = 14;
const LATO_MILESTONE_FIGLIA = 11;

function isMilestone(lavorazione) {
    return lavorazione.tipo === 'milestone';
}

/**
 * Il rombo di una milestone: centrato sul giorno, non steso su un intervallo.
 *
 * Una milestone dura zero, quindi una barra la disegnerebbe larga un giorno e
 * la farebbe leggere come una lavorazione di un giorno — che è un'altra cosa.
 * Il rombo dice «istante» senza bisogno di spiegazioni.
 */
function stileMilestone(riga) {
    const { sinistra } = geometria(riga.lavorazione);
    const lato = riga.livello > 0 ? LATO_MILESTONE_FIGLIA : LATO_MILESTONE;
    const scarto = anteprima(riga.lavorazione);
    const colore = coloreMilestone(riga.lavorazione);

    return {
        // Il centro della casella del giorno, non il suo bordo: un rombo
        // appoggiato al bordo sembrerebbe indicare il giorno prima.
        left: `${sinistra + scarto.sinistra + props.pixelPerGiorno / 2 - lato / 2}px`,
        top: `${(ALTEZZA_RIGA - lato) / 2}px`,
        width: `${lato}px`,
        height: `${lato}px`,
        background: riga.lavorazione.confermata ? colore : 'transparent',
        borderColor: colore,
    };
}

/** Gli stati di attesa in coda al suggerimento della barra, uno per riga. */
function statoLeggibile(lavorazione) {
    return (lavorazione.confermata ? '' : '\nDa confermare')
        + (lavorazione.da_programmare ? '\nDa programmare' : '');
}

/**
 * Dove comincia il nome di una milestone: oltre la punta destra del rombo, che
 * girato di 45° sporge di mezza diagonale dal centro del giorno.
 */
function stileNomeMilestone(riga) {
    const { sinistra } = geometria(riga.lavorazione);
    const lato = riga.livello > 0 ? LATO_MILESTONE_FIGLIA : LATO_MILESTONE;
    const scarto = anteprima(riga.lavorazione);
    const centro = sinistra + scarto.sinistra + props.pixelPerGiorno / 2;

    return {
        left: `${centro + (lato * Math.SQRT2) / 2 + 6}px`,
        color: coloreMilestone(riga.lavorazione),
    };
}

/** Il colore della lavorazione: quello dell'assegnatario, o il grigio di serie. */
function coloreDi(lavorazione) {
    return lavorazione.colore ?? lavorazione.assegnatario?.colore ?? '#7a8794';
}

/**
 * Il colore di un rombo. Il `colore` esplicito viene prima dell'assegnatario:
 * le pratiche edilizie non hanno un'impresa incaricata ma un colore proprio,
 * quello con cui l'applicazione parla di amministrazione.
 */
function coloreMilestone(lavorazione) {
    return lavorazione.colore ?? lavorazione.assegnatario?.colore ?? '#4a5563';
}

/**
 * Il nome sta dentro la barra?
 *
 * Se no va scritto **fuori**, a destra, come fa qualunque strumento di
 * pianificazione: una barra di due giorni non può contenere «Rasatura pareti e
 * guaina liquida», e troncarla a «Rasat…» significa che per sapere cos'è quella
 * barra bisogna cercarla nell'elenco a sinistra.
 */
function nomeFuori(riga) {
    if (! intervallo.value) return false;

    // Su una barra interrotta il nome sta nel primo pezzo, o fuori: scritto
    // sopra una pausa sarebbe bianco su bianco.
    const larghezza = interrotta(riga.lavorazione)
        ? pezziBarra(riga).pezzi[0]?.w ?? 0
        : geometria(riga.lavorazione).larghezza;
    const corpo = riga.livello > 0 ? 10.5 : 11.5;

    // 16px: i due padding della barra più un margine di sicurezza.
    return larghezzaTesto(etichettaPrimo(riga), corpo, famigliaNomi.value, 600) > larghezza - 16;
}

/** I nomi dei pezzi di una barra interrotta, come li ha dati chi la pianifica (o null). */
function nomiPezzi(riga) {
    return tratti(vista(riga.lavorazione)).map((t) => t.nome);
}

/**
 * Cosa scrivere nel primo pezzo: il nome della lavorazione, con accanto
 * quello del pezzo se ne ha uno. Senza pause è il nome della lavorazione.
 */
function etichettaPrimo(riga) {
    if (!interrotta(riga.lavorazione)) return riga.lavorazione.nome;

    const lavorazione = vista(riga.lavorazione);

    return etichettaTratto(lavorazione, tratti(lavorazione)[0], 0);
}

/**
 * Il testo della barra. Quando non ci sta nel primo pezzo esce a destra, in
 * fondo alla barra, e lì va il solo nome della lavorazione: «Ponteggio ·
 * Montaggio» scritto dopo l'ultimo pezzo si leggerebbe come il nome della
 * fine. Il nome del primo pezzo, allora, lo scrive il pezzo dentro di sé.
 */
function nomeBarra(riga) {
    return nomeFuori(riga) ? riga.lavorazione.nome : etichettaPrimo(riga);
}

/**
 * Il nome di un pezzo si scrive dentro di lui, se c'è posto: fuori finirebbe
 * sul pezzo dopo. Il primo lo scrive la barra, tranne quando la barra ha
 * dovuto scrivere fuori.
 */
function nomePezzoVisibile(riga, k, pezzo) {
    if (k === 0 && !nomeFuori(riga)) return false;

    return !!nomiPezzi(riga)[k] && pezzo.w > 28;
}

/** Ha delle pause: la barra si disegna a pezzi. */
function interrotta(lavorazione) {
    return interruzioni(lavorazione).length > 0;
}

/**
 * I pezzi e i buchi di una barra interrotta, in pixel dal suo bordo sinistro.
 *
 * Seguono l'anteprima del trascinamento: spostando la barra le pause vengono
 * con lei, tirando il bordo sinistro restano ferme sul calendario — che è
 * quello che farà il server salvando.
 */
function pezziBarra(riga) {
    const lavorazione = vista(riga.lavorazione);
    const { larghezza } = geometria(lavorazione);
    const scarto = anteprima(riga.lavorazione);
    const t = trascinamento.value;
    const scartoInizio = t?.id === riga.lavorazione.id && t.tipo === 'inizio' ? scarto.sinistra : 0;

    return geometriaTratti(
        lavorazione,
        props.pixelPerGiorno,
        Math.max(larghezza + scarto.larghezza, 6),
        scartoInizio,
    );
}

/** Lo stile di un pezzo: quello che la barra intera avrebbe avuto. */
function stilePezzo(riga, pezzo) {
    const colore = coloreDi(riga.lavorazione);

    return {
        // Il mezzo pixel e poco più del bordo della barra: i figli si
        // posizionano dentro il bordo, i pezzi devono combaciare con il fuori.
        left: `${pezzo.x - 1.5}px`,
        width: `${pezzo.w}px`,
        background: riga.lavorazione.confermata ? colore : 'transparent',
        borderColor: colore,
    };
}

/** L'avanzamento, pezzo per pezzo, steso sui soli giorni di lavoro. */
function avanzamentoPezzi(riga) {
    return avanzamentoPerPezzo(pezziBarra(riga).pezzi, riga.lavorazione.avanzamento);
}

function stileBarra(riga) {
    const { sinistra, larghezza: w } = geometria(vista(riga.lavorazione));
    const colore = riga.lavorazione.assegnatario?.colore ?? '#7a8794';
    // Anteprima del trascinamento: la barra segue il puntatore prima che il
    // salvataggio sia partito, così il gesto ha un riscontro immediato.
    const scarto = anteprima(riga.lavorazione);

    return {
        left: `${sinistra + scarto.sinistra}px`,
        width: `${Math.max(w + scarto.larghezza, 6)}px`,
        // Le non confermate sono trasparenti con il bordo tratteggiato: si
        // vedono, ma si vede anche che sono ancora un'ipotesi.
        // Interrotta: la barra resta — è lei che si afferra e che porta il
        // nome — ma il colore lo mettono i pezzi.
        background: interrotta(riga.lavorazione) || !riga.lavorazione.confermata ? 'transparent' : colore,
        borderColor: interrotta(riga.lavorazione) ? 'transparent' : colore,
        color: riga.lavorazione.confermata ? '#fff' : colore,
    };
}

// --- Interferenze ------------------------------------------------------------
//
// Due lavorazioni interferiscono, qui, quando lavorano negli stessi giorni: si
// incrociano i tratti e non le barre intere, come fa la proposta del PSC sul
// server, perché due lavorazioni che si danno il cambio durante una pausa non
// sono contemporanee. Restano fuori le milestone, che non durano, e la coppia
// padre-figlia: il padre contiene le sue sotto-lavorazioni per costruzione.
//
// È un aiuto e non un giudizio: due lavorazioni nello stesso periodo possono
// stare in zone diverse del cantiere, e questo lo sa solo chi pianifica.

/** Per lavorazione: i giorni in comune con altre, in pixel, e con chi. */
const sovrapposizioni = computed(() => {
    const mappa = new Map();

    if (!props.interferenze || !intervallo.value) return mappa;

    const padreDi = new Map();
    const candidate = [];
    let padre = null;

    for (const riga of props.righe) {
        const l = riga.lavorazione;

        if (riga.livello === 0) padre = l.id;
        else padreDi.set(l.id, padre);

        if (!l.data_inizio || !l.data_fine || isMilestone(l)) continue;

        candidate.push({ l, tratti: tratti(l).map((t) => [aGiorno(t.dal), aGiorno(t.al)]) });
    }

    const segna = (l, altra, dal, al) => {
        if (!mappa.has(l.id)) mappa.set(l.id, { giorni: [], compagne: new Set() });

        const voce = mappa.get(l.id);
        voce.giorni.push([dal, al]);
        voce.compagne.add(altra.nome);
    };

    for (let a = 0; a < candidate.length; a++) {
        for (let b = a + 1; b < candidate.length; b++) {
            const A = candidate[a];
            const B = candidate[b];

            if (padreDi.get(A.l.id) === B.l.id || padreDi.get(B.l.id) === A.l.id) continue;

            for (const [da, aa] of A.tratti) {
                for (const [db, ab] of B.tratti) {
                    const dal = Math.max(da, db);
                    const al = Math.min(aa, ab);

                    if (dal > al) continue;

                    segna(A.l, B.l, dal, al);
                    segna(B.l, A.l, dal, al);
                }
            }
        }
    }

    // I giorni in comune con più lavorazioni si fondono in una fascia sola:
    // conta dove si è in compagnia, il con chi lo dice il suggerimento.
    for (const voce of mappa.values()) {
        const fusi = [];

        for (const [dal, al] of voce.giorni.sort((x, y) => x[0] - y[0])) {
            const ultimo = fusi[fusi.length - 1];

            if (ultimo && dal <= ultimo[1] + GIORNO_MS) ultimo[1] = Math.max(ultimo[1], al);
            else fusi.push([dal, al]);
        }

        voce.fasce = fusi.map(([dal, al]) => ({
            x: ((dal - intervallo.value.dal) / GIORNO_MS) * props.pixelPerGiorno,
            w: ((al - dal) / GIORNO_MS + 1) * props.pixelPerGiorno,
        }));
        voce.compagne = [...voce.compagne];
    }

    return mappa;
});

// Quante lavorazioni ne sono toccate: a chi ospita il diagramma serve per dire
// «nessuna» invece di lasciar credere che l'interruttore non funzioni.
watch(
    () => (props.interferenze ? sovrapposizioni.value.size : null),
    (quante) => emit('interferenze', quante),
    { immediate: true },
);

/** Le fasce di una barra, nascoste mentre la si trascina: sarebbero di prima. */
function fasceInterferenza(riga) {
    if (trascinamento.value?.id === riga.lavorazione.id) return [];

    return sovrapposizioni.value.get(riga.lavorazione.id)?.fasce ?? [];
}

/** Con chi lavora insieme, in coda al suggerimento della barra. */
function etichettaInterferenze(lavorazione) {
    const compagne = sovrapposizioni.value.get(lavorazione.id)?.compagne;

    return compagne?.length ? `\nContemporanea a: ${compagne.join(', ')}` : '';
}

/** Posizione verticale del centro di una barra: serve alle frecce. */
function centroRiga(indice) {
    return indice * ALTEZZA_RIGA + ALTEZZA_RIGA / 2;
}

const indicePerId = computed(() => {
    const mappa = new Map();
    props.righe.forEach((r, i) => mappa.set(r.lavorazione.id, i));
    return mappa;
});

/**
 * Frecce delle dipendenze: dalla fine del predecessore all'inizio di chi
 * dipende. Disegnate come spezzate a gomito, che restano leggibili anche
 * quando le due barre sono su righe lontane.
 */
const frecce = computed(() => {
    if (!intervallo.value) return [];

    const risultato = [];

    props.righe.forEach((riga, i) => {
        const { lavorazione } = riga;
        if (!lavorazione.data_inizio) return;

        for (const idPredecessore of lavorazione.dipende_da ?? []) {
            const j = indicePerId.value.get(idPredecessore);
            if (j === undefined) continue;

            const predecessore = props.righe[j].lavorazione;
            if (!predecessore.data_fine) continue;

            const da = geometria(predecessore);
            const a = geometria(lavorazione);

            const x1 = da.sinistra + da.larghezza;
            const y1 = centroRiga(j);
            const x2 = a.sinistra;
            const y2 = centroRiga(i);
            // Gomito a metà strada; se la barra dipendente comincia prima della
            // fine del predecessore, il gomito esce comunque a destra per non
            // sovrapporsi alle barre.
            const xm = x2 > x1 + 12 ? (x1 + x2) / 2 : x1 + 10;

            risultato.push({
                chiave: `${idPredecessore}-${lavorazione.id}`,
                percorso: `M ${x1} ${y1} H ${xm} V ${y2} H ${x2}`,
            });
        }
    });

    return risultato;
});

const evidenziata = ref(null);

/**
 * La riga di pratica sotto il puntatore. Un secondo riferimento e non lo
 * stesso: gli indici delle pratiche e quelli delle lavorazioni partono
 * entrambi da zero, e con una variabile sola passare su una accenderebbe
 * anche l'altra.
 */
const praticaEvidenziata = ref(null);

/** Cosa dice il rombo di una pratica quando ci si passa sopra. */
function titoloPratica(pratica) {
    return [pratica.nome, etichettaPeriodo(pratica), pratica.dettaglio]
        .filter(Boolean)
        .join('\n');
}

function etichettaPeriodo(lavorazione) {
    if (isMilestone(lavorazione)) {
        return relativa.value
            ? `Giorno ${numeroGiorno(giorno(lavorazione.data_inizio))}`
            : formatData(lavorazione.data_inizio);
    }

    if (!relativa.value) {
        return `${formatData(lavorazione.data_inizio)} → ${formatData(lavorazione.data_fine)}`;
    }

    const dal = numeroGiorno(giorno(lavorazione.data_inizio));
    const al = numeroGiorno(giorno(lavorazione.data_fine));
    const durata = al - dal + 1;

    return `Giorno ${dal} → ${al} (${durata} ${durata === 1 ? 'giorno' : 'giorni'})`;
}

/**
 * Le pause, una per riga, da mettere in coda al suggerimento della barra, con
 * i nomi dei pezzi dove ce l'hanno: «prima Montaggio», «poi Smontaggio».
 */
function etichettaPause(lavorazione) {
    const primo = interruzioni(lavorazione).length ? tratti(lavorazione)[0]?.nome : null;

    return (primo ? `\nPrima: ${primo}` : '') + interruzioni(lavorazione)
        .map((p) => (relativa.value
            ? `\nFerma dal giorno ${numeroGiorno(giorno(p.dal))} al ${numeroGiorno(giorno(p.al))}`
            : `\nFerma dal ${formatData(p.dal)} al ${formatData(p.al)}`)
            + (p.nome?.trim() ? `, poi: ${p.nome.trim()}` : ''))
        .join('');
}

// --- Riordino verticale --------------------------------------------------

/**
 * Trascinamento verticale di una riga per cambiarne la posizione.
 *
 * Le regole nascono dalla struttura, non da una scelta di comodo: una
 * sotto-lavorazione si muove solo fra le sorelle, perché fuori da lì
 * cambierebbe padre — che è un'altra operazione, e si fa dal pannello. Una
 * lavorazione di primo livello si muove insieme alle proprie figlie, perché
 * lasciarle indietro le staccherebbe dal padre sullo schermo pur restando
 * legate nei dati.
 */
const riordino = ref(null);

/** I blocchi padre+figlie, che sono l'unità di spostamento delle radici. */
const blocchi = computed(() => {
    const risultato = [];

    props.righe.forEach((riga, indice) => {
        if (riga.livello === 0) {
            risultato.push({ indice, righe: [riga] });
        } else if (risultato.length) {
            risultato[risultato.length - 1].righe.push(riga);
        }
    });

    return risultato;
});

function avviaRiordino(evento, indice) {
    if (!props.modificabile) return;

    evento.preventDefault();
    evento.stopPropagation();

    riordino.value = { indice, yIniziale: evento.clientY, scarto: 0, destinazione: indice };

    window.addEventListener('pointermove', duranteRiordino);
    window.addEventListener('pointerup', concludiRiordino, { once: true });
}

function duranteRiordino(evento) {
    const r = riordino.value;
    if (!r) return;

    r.scarto = evento.clientY - r.yIniziale;

    const passi = Math.round(r.scarto / ALTEZZA_RIGA);
    r.destinazione = destinazioneValida(r.indice, r.indice + passi);
}

/**
 * Corregge la destinazione perché resti dentro i confini consentiti: le
 * sorelle per una sotto-lavorazione, le posizioni di primo livello per una
 * radice.
 */
function destinazioneValida(da, grezza) {
    const riga = props.righe[da];
    if (!riga) return da;

    if (riga.livello > 0) {
        const sorelle = props.righe
            .map((r, i) => ({ r, i }))
            .filter(({ r }) => r.livello > 0 && r.lavorazione.parent_id === riga.lavorazione.parent_id)
            .map(({ i }) => i);

        return Math.min(Math.max(grezza, sorelle[0]), sorelle[sorelle.length - 1]);
    }

    // Una radice atterra su un'altra radice: le posizioni intermedie sono
    // figlie di qualcun altro e non sono un posto dove stare.
    const radici = blocchi.value.map((b) => b.indice);
    const vicina = radici.reduce(
        (migliore, i) => (Math.abs(i - grezza) < Math.abs(migliore - grezza) ? i : migliore),
        radici[0]
    );

    return vicina;
}

function concludiRiordino() {
    window.removeEventListener('pointermove', duranteRiordino);

    const r = riordino.value;
    riordino.value = null;

    if (!r || r.destinazione === r.indice) return;

    emit('riordina', nuovaSequenza(r.indice, r.destinazione));
}

/**
 * L'ordine di visualizzazione completo dopo lo spostamento: è ciò che il
 * backend si aspetta, e lascia a chi disegna la responsabilità di rispettare
 * la struttura ad albero.
 *
 * @returns {number[]} id nell'ordine in cui vanno mostrati
 */
function nuovaSequenza(da, a) {
    const riga = props.righe[da];

    if (riga.livello > 0) {
        // Sposta la sola sotto-lavorazione fra le righe visibili: le sorelle
        // sono contigue, quindi basta togliere e reinserire.
        const lista = props.righe.slice();
        const [mossa] = lista.splice(da, 1);
        lista.splice(a, 0, mossa);

        return lista.map((x) => x.lavorazione.id);
    }

    // Radice: viaggia il blocco intero.
    const indiceBlocco = blocchi.value.findIndex((b) => b.indice === da);
    const indiceTarget = blocchi.value.findIndex((b) => b.indice === a);

    const ordinati = blocchi.value.slice();
    const [mosso] = ordinati.splice(indiceBlocco, 1);
    ordinati.splice(indiceTarget, 0, mosso);

    return ordinati.flatMap((b) => b.righe.map((x) => x.lavorazione.id));
}

/** Scostamento verticale della riga che si sta trascinando. */
function scartoRiordino(indice) {
    const r = riordino.value;

    if (!r) return 0;

    // Il blocco trascinato segue il puntatore; le figlie lo seguono insieme.
    const riga = props.righe[r.indice];
    const coinvolta = indice === r.indice
        || (riga?.livello === 0 && props.righe[indice]?.livello > 0
            && indice > r.indice && indice <= ultimaFiglia(r.indice));

    return coinvolta ? r.scarto : 0;
}

function ultimaFiglia(indiceRadice) {
    let i = indiceRadice;
    while (props.righe[i + 1] && props.righe[i + 1].livello > 0) i++;
    return i;
}

// --- Trascinamento -------------------------------------------------------

/**
 * Lo stato del trascinamento in corso.
 *
 * `tipo` dice quale estremo si muove: 'sposta' trasla entrambi conservando la
 * durata, 'inizio' e 'fine' ne muovono uno solo. La distinzione non è estetica:
 * il backend propaga lungo le dipendenze solo quando cambia la fine, e trascina
 * le sotto-lavorazioni solo quando entrambe le date si sono mosse insieme.
 *
 * `pezzo` è l'indice del pezzo afferrato su una barra interrotta, o null
 * quando il gesto riguarda la lavorazione intera: con un pezzo, `tipo` dice
 * cosa si muove di quel pezzo e le pause attorno cambiano di conseguenza.
 */
const trascinamento = ref(null);

/** Il trascinamento si conferma solo oltre questa soglia: sotto, è un click. */
const SOGLIA_PX = 3;

function avviaTrascinamento(evento, riga, tipo, pezzo = null) {
    if (!props.modificabile || !riga.lavorazione.data_inizio) return;

    evento.preventDefault();
    evento.stopPropagation();

    // Con il tasto Maiuscole un pezzo afferrato sposta la lavorazione intera:
    // la scorciatoia per chi non vuole mirare la pausa fra due pezzi.
    if (pezzo !== null && tipo === 'sposta' && evento.shiftKey) pezzo = null;

    trascinamento.value = {
        id: riga.lavorazione.id,
        tipo,
        pezzo,
        xIniziale: evento.clientX,
        giorni: 0,
        superataSoglia: false,
    };

    window.addEventListener('pointermove', durante);
    window.addEventListener('pointerup', concludi, { once: true });
}

function durante(evento) {
    const t = trascinamento.value;
    if (!t) return;

    const dx = evento.clientX - t.xIniziale;

    if (Math.abs(dx) > SOGLIA_PX) t.superataSoglia = true;

    // L'aggancio alla griglia è implicito: si ragiona in giorni interi, mai in
    // pixel, così una barra non può finire a metà giornata.
    t.giorni = Math.round(dx / props.pixelPerGiorno);
}

function concludi() {
    window.removeEventListener('pointermove', durante);

    const t = trascinamento.value;
    trascinamento.value = null;

    if (!t) return;

    // Movimento troppo piccolo: era un click, e apre il dialogo.
    if (!t.superataSoglia) {
        const riga = props.righe.find((r) => r.lavorazione.id === t.id);
        if (riga) emit('apri', riga.lavorazione);
        return;
    }

    if (t.giorni === 0) return;

    const riga = props.righe.find((r) => r.lavorazione.id === t.id);
    if (!riga) return;

    // Un pezzo solo: le date si mandano già fatte, pause comprese, perché
    // sono le pause a cambiare e il server da solo le farebbe seguire la barra.
    if (t.pezzo !== null) {
        const date = modificaTratto(riga.lavorazione, t.pezzo, t.tipo, t.giorni);
        const prima = modificaTratto(riga.lavorazione, t.pezzo, t.tipo, 0);

        if (JSON.stringify(date) === JSON.stringify(prima)) return;

        emit('sposta', { lavorazione: riga.lavorazione, giorniInizio: 0, giorniFine: 0, date });
        return;
    }

    const giorniInizio = t.tipo === 'fine' ? 0 : t.giorni;
    const giorniFine = t.tipo === 'inizio' ? 0 : t.giorni;

    // Un ridimensionamento non può rovesciare la barra: chi vuole invertire le
    // date lo fa dal dialogo, dove vede cosa sta scrivendo.
    const durata = (giorno(riga.lavorazione.data_fine) - giorno(riga.lavorazione.data_inizio)) / GIORNO_MS;
    if (durata + giorniFine - giorniInizio < 0) return;

    emit('sposta', { lavorazione: riga.lavorazione, giorniInizio, giorniFine });
}

/**
 * Apertura del dialogo quando il diagramma è in sola lettura.
 *
 * Con il trascinamento attivo l'apertura passa da `concludi()`, che sa
 * distinguere un click da un gesto: gestirla anche qui aprirebbe il dialogo
 * due volte.
 */
function clicSenzaTrascinamento(riga) {
    if (!props.modificabile) emit('apri', riga.lavorazione);
}

/**
 * La lavorazione come sarà a gesto concluso, quando si sta tirando un pezzo
 * solo: la barra e i pezzi si ridisegnano da lei invece che dagli scarti in
 * pixel, che non sanno dire come cambiano le pause.
 */
function vista(lavorazione) {
    const t = trascinamento.value;

    if (!t || t.id !== lavorazione.id || t.pezzo === null) return lavorazione;

    return { ...lavorazione, ...modificaTratto(lavorazione, t.pezzo, t.tipo, t.giorni) };
}

/** Scostamento in pixel da applicare alla barra mentre la si trascina. */
function anteprima(lavorazione) {
    const t = trascinamento.value;

    if (!t || t.id !== lavorazione.id || t.pezzo !== null) return { sinistra: 0, larghezza: 0 };

    const passo = t.giorni * props.pixelPerGiorno;

    return {
        sinistra: t.tipo === 'fine' ? 0 : passo,
        larghezza: t.tipo === 'sposta' ? 0 : (t.tipo === 'fine' ? passo : -passo),
    };
}
</script>

<template>
    <div v-if="!righe.length && !pratiche.length" class="empty">Nessuna lavorazione in questo diagramma.</div>

    <div v-else-if="!intervallo" class="empty">
        <template v-if="relativa">
            Nessuna lavorazione è ancora collocata: indica il giorno di inizio e la
            durata per vederle nel diagramma.
        </template>
        <template v-else>
            Nessuna lavorazione ha ancora delle date: assegnale per vederle nel diagramma.
        </template>
    </div>

    <!-- Il diagramma scorre dentro di sé, in tutt'e due le direzioni, e non
         con la pagina: così la barra del tempo resta in alto e i nomi a
         sinistra mentre si scende fra cento lavorazioni, e la barra di
         scorrimento orizzontale sta sempre sul fondo visibile del riquadro
         invece che dopo l'ultima riga, chissà quanto più giù. -->
    <div v-else ref="scorrimento" class="gantt" :class="{ panoramica: panoramica !== null, libera: altezzaLibera }">
        <!-- Colonna dei nomi, fissa -->
        <div ref="colonnaNomi" class="gantt-nomi">
            <div class="gantt-testata-nomi" :style="{ height: `${altezzaTestata}px`, ...stileScesa }">Lavorazione</div>
            <div
                v-for="(riga, i) in righe"
                :key="riga.lavorazione.id"
                class="gantt-nome"
                :class="{
                    figlia: riga.livello > 0,
                    evidenziata: evidenziata === i,
                    'in-riordino': scartoRiordino(i) !== 0,
                    bersaglio: riordino && riordino.destinazione === i && riordino.indice !== i,
                    'non-collocata': !riga.lavorazione.data_inizio,
                }"
                :title="riga.lavorazione.data_inizio
                    ? riga.lavorazione.nome
                    : `${riga.lavorazione.nome} — non ancora collocata nel tempo`"
                :style="{ transform: `translateY(${scartoRiordino(i)}px)` }"
                @mouseenter="evidenziata = i"
                @mouseleave="evidenziata = null"
                @click="emit('apri', riga.lavorazione)"
            >
                <!-- Aggiunge una lavorazione sopra questa riga. Sparisce mentre
                     si riordina: lì il bordo fra le righe è il bersaglio del
                     trascinamento, e due gesti sullo stesso punto si pestano. -->
                <button
                    v-if="modificabile && !riordino"
                    type="button"
                    class="gantt-inserisci"
                    title="Aggiungi una lavorazione qui"
                    @pointerdown.stop
                    @click.stop="emit('inserisci', riga.lavorazione)"
                ><span>+</span></button>

                <!-- La maniglia è l'unico punto da cui si trascina: sul resto
                     della riga il click apre la lavorazione, e le due cose non
                     devono contendersi lo stesso gesto. -->
                <span
                    v-if="modificabile"
                    class="gantt-presa"
                    title="Trascina per cambiare l'ordine"
                    @pointerdown="avviaRiordino($event, i)"
                    @click.stop
                >⠿</span>
                <span v-if="riga.livello > 0" class="gantt-ramo">└─</span>
                <span class="gantt-etichetta" :style="stileNome(riga)">{{ riga.lavorazione.nome }}</span>
                <span
                    v-if="riga.lavorazione.assegnatario"
                    class="gantt-pallino"
                    :style="{ background: riga.lavorazione.assegnatario.colore }"
                    :title="riga.lavorazione.assegnatario.nome"
                ></span>

                <!-- Ultima cosa della riga, contro il diagramma: incolonnate
                     una sotto l'altra le spunte si leggono come un elenco di
                     cose fatte, e non si intromettono fra il nome e il ramo.
                     Il click non deve propagarsi, o segnare una lavorazione
                     aprirebbe anche il suo dialogo. -->
                <label
                    v-if="modificabile"
                    class="gantt-spunta"
                    :title="riga.lavorazione.avanzamento === 100
                        ? 'Togli il segno di terminata'
                        : 'Segna come terminata'"
                    @click.stop
                >
                    <input
                        type="checkbox"
                        :checked="riga.lavorazione.avanzamento === 100"
                        @change="emit('termina', { lavorazione: riga.lavorazione, terminata: $event.target.checked })"
                    />
                </label>
            </div>

            <!-- Le pratiche edilizie, sotto il piano e staccate da una riga:
                 sono un'altra cosa, e mescolarle alle lavorazioni le farebbe
                 leggere come lavori da fare. Nessuna maniglia e nessuna
                 spunta — una pratica non si riordina e non si "termina". -->
            <div
                v-for="(pratica, i) in pratiche"
                :key="pratica.id"
                class="gantt-nome pratica"
                :class="{ evidenziata: praticaEvidenziata === i, 'prima-pratica': i === 0 }"
                :title="titoloPratica(pratica)"
                @mouseenter="praticaEvidenziata = i"
                @mouseleave="praticaEvidenziata = null"
            >
                <span class="gantt-segno-pratica" :style="{ color: pratica.colore }">◆</span>
                <span class="gantt-etichetta">{{ pratica.nome }}</span>
            </div>

            <!-- In fondo all'elenco, dove finisce di leggere chi guarda il
                 piano: è lì che viene in mente la lavorazione che manca, e
                 cercare il pulsante in cima alla pagina è un viaggio. -->
            <button
                v-if="modificabile"
                type="button"
                class="gantt-aggiungi"
                @click="emit('nuova')"
            >+ Nuova lavorazione</button>
        </div>

        <!-- Area temporale, scorrevole -->
        <div class="gantt-scroll">
            <div class="gantt-tela" :style="{ width: `${larghezza}px` }">
                <div class="gantt-testata" :style="{ height: `${altezzaTestata}px`, ...stileScesa }">
                    <div class="gantt-mesi" :style="{ height: `${ALTEZZA_MESI}px` }">
                        <div
                            v-for="(mese, i) in mesi"
                            :key="`mese-${i}`"
                            class="gantt-mese"
                            :style="{ width: `${mese.giorni * pixelPerGiorno}px` }"
                        >{{ mese.etichetta }}</div>
                    </div>

                    <!-- Le settimane solo nella scala relativa: con date vere il
                         numero della settimana dell'anno direbbe poco. -->
                    <div v-if="relativa" class="gantt-settimane" :style="{ height: `${ALTEZZA_SETTIMANE}px` }">
                        <div
                            v-for="(sett, i) in settimane"
                            :key="`sett-${i}`"
                            class="gantt-settimana"
                            :style="{ width: `${sett.giorni * pixelPerGiorno}px` }"
                        >{{ sett.etichetta }}</div>
                    </div>

                    <div v-if="mostraGiorni" class="gantt-giorni" :style="{ height: `${ALTEZZA_GIORNI}px` }">
                        <div
                            v-for="g in giorni"
                            :key="g.indice"
                            class="gantt-giorno"
                            :class="{ festivo: g.festivo }"
                            :style="{ width: `${pixelPerGiorno}px` }"
                        >{{ g.numero }}</div>
                    </div>
                </div>

                <div class="gantt-corpo" :style="{ height: `${altezza}px` }" @pointerdown="avviaPanoramica">
                    <!-- Griglia: colonne dei giorni, con i festivi ombreggiati -->
                    <div class="gantt-griglia">
                        <div
                            v-for="g in giorni"
                            :key="g.indice"
                            class="gantt-colonna"
                            :class="{ festivo: g.festivo, mese: g.fineBlocco }"
                            :style="{ width: `${pixelPerGiorno}px` }"
                        ></div>
                    </div>

                    <div v-if="oggi !== null" class="gantt-oggi" :style="{ left: `${oggi}px` }" title="Oggi"></div>

                    <!-- Le frecce stanno sotto le barre: una freccia che passa
                         sopra a una barra ne renderebbe illeggibile il testo. -->
                    <svg class="gantt-frecce" :width="larghezza" :height="altezza">
                        <defs>
                            <marker id="punta" viewBox="0 0 8 8" refX="7" refY="4"
                                    markerWidth="6" markerHeight="6" orient="auto">
                                <path d="M 0 1 L 7 4 L 0 7 z" fill="#9aa3ad" />
                            </marker>
                        </defs>
                        <path
                            v-for="freccia in frecce"
                            :key="freccia.chiave"
                            :d="freccia.percorso"
                            fill="none"
                            stroke="#9aa3ad"
                            stroke-width="1.4"
                            marker-end="url(#punta)"
                        />
                    </svg>

                    <div
                        v-for="(riga, i) in righe"
                        :key="riga.lavorazione.id"
                        class="gantt-corsia"
                        :class="{
                            evidenziata: evidenziata === i,
                            'in-riordino': scartoRiordino(i) !== 0,
                            'non-collocata': !riga.lavorazione.data_inizio,
                        }"
                        :style="{
                            top: `${i * ALTEZZA_RIGA}px`,
                            height: `${ALTEZZA_RIGA}px`,
                            transform: `translateY(${scartoRiordino(i)}px)`,
                        }"
                        @mouseenter="evidenziata = i"
                        @mouseleave="evidenziata = null"
                    >
                        <!-- Senza date non c'è una barra che porti il segno
                             dello stato, e la corsia rigata da sola le farebbe
                             sembrare tutte uguali: lo stato lo dice una
                             scritta, ferma a sinistra mentre si scorre. -->
                        <div
                            v-if="!riga.lavorazione.data_inizio
                                && (!riga.lavorazione.confermata || riga.lavorazione.da_programmare)"
                            class="gantt-stati"
                        >
                            <span v-if="!riga.lavorazione.confermata" class="gantt-stato provvisoria">da confermare</span>
                            <span v-if="riga.lavorazione.da_programmare" class="gantt-stato da-programmare">da programmare</span>
                        </div>

                        <!-- Le fasce delle interferenze stanno sotto la barra
                             e ne sporgono sopra e sotto: segnano i giorni senza
                             coprire il nome scritto dentro. -->
                        <span
                            v-for="(fascia, f) in fasceInterferenza(riga)"
                            :key="`interferenza-${f}`"
                            class="gantt-interferenza"
                            :class="{ figlia: riga.livello > 0 }"
                            :style="{ left: `${fascia.x}px`, width: `${fascia.w}px` }"
                        ></span>

                        <!-- Una milestone non è una barra corta: è un
                             istante, e si disegna come tale. -->
                        <div
                            v-if="riga.lavorazione.data_inizio && isMilestone(riga.lavorazione)"
                            class="gantt-rombo"
                            :class="{
                                provvisoria: !riga.lavorazione.confermata,
                                'da-programmare': riga.lavorazione.da_programmare,
                                trascinabile: modificabile,
                                'in-movimento': trascinamento?.id === riga.lavorazione.id,
                            }"
                            :style="stileMilestone(riga)"
                            :title="`${riga.lavorazione.nome}\n${etichettaPeriodo(riga.lavorazione)}${statoLeggibile(riga.lavorazione)}`"
                            @pointerdown="avviaTrascinamento($event, riga, 'sposta')"
                            @click="clicSenzaTrascinamento(riga)"
                        ></div>

                        <div
                            v-else-if="riga.lavorazione.data_inizio"
                            class="gantt-barra"
                            :class="{
                                figlia: riga.livello > 0,
                                interrotta: interrotta(riga.lavorazione),
                                provvisoria: !riga.lavorazione.confermata,
                                'da-programmare': riga.lavorazione.da_programmare,
                                trascinabile: modificabile,
                                'in-movimento': trascinamento?.id === riga.lavorazione.id,
                            }"
                            :style="stileBarra(riga)"
                            :title="`${riga.lavorazione.nome}\n${etichettaPeriodo(riga.lavorazione)}${etichettaPause(riga.lavorazione)}${riga.lavorazione.assegnatario ? '\n' + riga.lavorazione.assegnatario.nome : ''}${statoLeggibile(riga.lavorazione)}${etichettaInterferenze(riga.lavorazione)}${modificabile && interrotta(riga.lavorazione) ? '\nTrascina un tratto per spostarlo da solo; una pausa, o un tratto con Maiuscole, per spostare tutto' : ''}`"
                            @pointerdown="avviaTrascinamento($event, riga, 'sposta')"
                            @click="clicSenzaTrascinamento(riga)"
                        >
                            <!-- Interrotta: un pezzo per ogni tratto di lavoro,
                                 e nei buchi un filo che li tiene insieme — è la
                                 stessa lavorazione che si ferma e riprende, non
                                 due lavorazioni che si somigliano. -->
                            <template v-if="interrotta(riga.lavorazione)">
                                <span
                                    v-for="(buco, b) in pezziBarra(riga).buchi"
                                    :key="`buco-${b}`"
                                    class="gantt-ponte"
                                    :style="{ left: `${buco.x - 1.5}px`, width: `${buco.w}px`, borderColor: coloreDi(riga.lavorazione) }"
                                ></span>
                                <!-- Ogni pezzo si afferra da sé: trascinato
                                     sposta solo quel tratto, tirato per un
                                     bordo ne cambia la durata, e le pause
                                     attorno si adattano. La lavorazione intera
                                     si sposta afferrando una pausa, o un pezzo
                                     tenendo premuto Maiuscole. -->
                                <span
                                    v-for="(pezzo, k) in pezziBarra(riga).pezzi"
                                    :key="`pezzo-${k}`"
                                    class="gantt-pezzo"
                                    :style="stilePezzo(riga, pezzo)"
                                    @pointerdown="avviaTrascinamento($event, riga, 'sposta', k)"
                                >
                                    <span
                                        v-if="riga.lavorazione.avanzamento > 0 && avanzamentoPezzi(riga)[k] > 0"
                                        class="gantt-avanzamento"
                                        :style="{ width: `${avanzamentoPezzi(riga)[k]}px` }"
                                    ></span>
                                    <!-- Il nome del pezzo, dentro e troncato se
                                         serve (vedi nomePezzoVisibile). -->
                                    <span
                                        v-if="nomePezzoVisibile(riga, k, pezzo)"
                                        class="gantt-testo-pezzo"
                                    >{{ nomiPezzi(riga)[k] }}</span>
                                    <template v-if="modificabile">
                                        <span class="gantt-maniglia sinistra"
                                              title="Trascina per cambiare l'inizio di questo tratto"
                                              @pointerdown="avviaTrascinamento($event, riga, 'inizio', k)"></span>
                                        <span class="gantt-maniglia destra"
                                              title="Trascina per cambiare la fine di questo tratto"
                                              @pointerdown="avviaTrascinamento($event, riga, 'fine', k)"></span>
                                    </template>
                                </span>
                            </template>
                            <span
                                v-else-if="riga.lavorazione.avanzamento > 0"
                                class="gantt-avanzamento"
                                :style="{ width: `${riga.lavorazione.avanzamento}%` }"
                            ></span>
                            <!-- Fuori dalla barra quando dentro non ci sta: e in
                                 quel caso col colore della lavorazione, perché il
                                 bianco che si legge sul pieno è invisibile sul
                                 fondo della pagina. -->
                            <span
                                class="gantt-testo"
                                :class="{ fuori: nomeFuori(riga) }"
                                :style="nomeFuori(riga)
                                    ? { color: coloreDi(riga.lavorazione) }
                                    : (interrotta(riga.lavorazione) ? { maxWidth: `${pezziBarra(riga).pezzi[0].w - 12}px` } : null)"
                            >{{ nomeBarra(riga) }}</span>

                            <!-- Maniglie: trascinando un estremo si cambia solo
                                 quella data, trascinando la barra si trasla. -->
                            <template v-if="modificabile && !interrotta(riga.lavorazione)">
                                <span class="gantt-maniglia sinistra"
                                      title="Trascina per cambiare l'inizio"
                                      @pointerdown="avviaTrascinamento($event, riga, 'inizio')"></span>
                                <span class="gantt-maniglia destra"
                                      title="Trascina per cambiare la fine"
                                      @pointerdown="avviaTrascinamento($event, riga, 'fine')"></span>
                            </template>
                        </div>

                        <!-- Il nome della milestone, a destra del rombo come
                             quello che non ci sta in una barra corta: dentro un
                             quadrato girato non c'è posto, e senza nome nel
                             diagramma bisognava risalire alla colonna di
                             sinistra per sapere cosa cade quel giorno. -->
                        <span
                            v-if="riga.lavorazione.data_inizio && isMilestone(riga.lavorazione)"
                            class="gantt-testo-milestone"
                            :class="{ figlia: riga.livello > 0 }"
                            :style="stileNomeMilestone(riga)"
                        >{{ riga.lavorazione.nome }}</span>
                    </div>

                    <!-- Le pratiche: rombi come le milestone, perché è ciò che
                         sono — una data che conta, senza durata. Senza maniglie
                         e senza click: da qui si guardano, si cambiano nel
                         fascicolo del cantiere, che è dove stanno di casa. -->
                    <div
                        v-for="(pratica, i) in pratiche"
                        :key="pratica.id"
                        class="gantt-corsia pratica"
                        :class="{ evidenziata: praticaEvidenziata === i, 'prima-pratica': i === 0 }"
                        :style="{
                            top: `${(primaPratica + i) * ALTEZZA_RIGA}px`,
                            height: `${ALTEZZA_RIGA}px`,
                        }"
                        @mouseenter="praticaEvidenziata = i"
                        @mouseleave="praticaEvidenziata = null"
                    >
                        <div
                            v-if="pratica.data_inizio"
                            class="gantt-rombo"
                            :style="stileMilestone({ lavorazione: pratica, livello: 0 })"
                            :title="titoloPratica(pratica)"
                        ></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.gantt {
    --viola-da-programmare: #7c4dbd;
    display: flex;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: #fff;
    /* Scorre lui: vedi il commento nel template. L'altezza la può decidere chi
       lo usa — lo schermo intero gli dà tutto quello che c'è — e di suo è
       quella della finestra meno lo spazio per la barra degli strumenti. */
    overflow: auto;
    max-height: var(--gantt-altezza-massima, max(360px, calc(100dvh - 180px)));
    overscroll-behavior: contain;
}
/* Si scende con la pagina: in verticale non c'è niente da contenere. */
.gantt.libera { max-height: none; overscroll-behavior-y: auto; }

/* Lo sfondo si afferra: lo dice il cursore, appena ci si passa sopra. */
.gantt-corpo { cursor: grab; }
.gantt-corpo .gantt-barra:not(.trascinabile) { cursor: pointer; }
.gantt.panoramica, .gantt.panoramica * { cursor: grabbing !important; user-select: none; }

/* --- Colonna dei nomi --- */

.gantt-nomi {
    flex: 0 0 232px;
    /* Non si comprime: è il riferimento fisso mentre la parte temporale
       scorre. */
    min-width: 232px;
    border-right: 1px solid var(--border);
    background: #fbfcfd;
    /* Ferma a sinistra mentre il tempo scorre di lato, e sopra le barre che
       le passano sotto. */
    position: sticky;
    left: 0;
    z-index: 6;
    /* Alta quanto le sue righe, non quanto il riquadro: stirata, si fermerebbe
       all'altezza visibile, le righe sotto le uscirebbero dal fondo e la sua
       testata smetterebbe di restare in alto dopo la prima schermata. */
    align-self: flex-start;
}

.gantt-testata-nomi {
    /* Ferma in alto come la barra del tempo accanto, con lo stesso fondo. */
    position: sticky;
    top: 0;
    z-index: 7;
    background: #fbfcfd;
    display: flex;
    align-items: flex-end;
    padding: 0 12px 6px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #6b7280;
    border-bottom: 1px solid var(--border);
}

.gantt-nome {
    height: 34px;
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 0 12px;
    font-size: 13px;
    cursor: pointer;
    border-bottom: 1px solid #f1f4f7;
    /* Fa da riferimento al «+» che sta a cavallo del bordo superiore. */
    position: relative;
}

.gantt-nome.figlia { padding-left: 20px; color: #48545f; }

/* Il «+» fra una riga e l'altra: una striscia sottile sul bordo superiore di
   ogni riga, che inserisce la nuova lavorazione proprio lì invece che in coda.
   Il pallino si affaccia appena si passa sulla riga; la linea compare solo
   sulla striscia, per dire esattamente fra quali due righe finirà. */
.gantt-inserisci {
    position: absolute;
    left: 0;
    right: 0;
    top: -6px;
    height: 12px;
    z-index: 4;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: pointer;
}

.gantt-inserisci::before {
    content: '';
    position: absolute;
    left: 20px;
    right: 8px;
    top: 5px;
    height: 2px;
    border-radius: 1px;
    background: var(--primary);
    opacity: 0;
    transition: opacity .12s;
}

.gantt-inserisci span {
    position: absolute;
    left: 4px;
    top: -1px;
    width: 14px;
    height: 14px;
    border-radius: 50%;
    background: var(--primary);
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    line-height: 14px;
    text-align: center;
    opacity: 0;
    transition: opacity .12s;
}

.gantt-nome:hover .gantt-inserisci span { opacity: .45; }
.gantt-inserisci:hover span,
.gantt-inserisci:hover::before,
.gantt-inserisci:focus-visible span,
.gantt-inserisci:focus-visible::before { opacity: 1; }

/* Senza puntatore che passa sopra non c'è niente che lo faccia affacciare:
   sugli schermi tattili il pallino resta sempre lì, discreto. */
@media (hover: none) {
    .gantt-inserisci span { opacity: .45; }
}


/* Una riga senza barra si confonde con una la cui barra è solo fuori dalla
   finestra visibile. Il bordo tratteggiato e il testo attenuato dicono che è
   vuota di proposito: la lavorazione esiste ma non è ancora collocata. */
.gantt-nome.non-collocata {
    color: #98a2ad;
    border-left: 3px dashed var(--grigio);
    padding-left: 9px;
}

.gantt-nome.non-collocata.figlia { padding-left: 17px; }
.gantt-nome.evidenziata { background: #eef4fb; }

/* Le pratiche edilizie: non si aprono e non si trascinano, e il puntatore lo
   dice prima che qualcuno ci provi. Il fondo appena diverso le separa dal
   piano senza bisogno di un titolo di sezione, che a metà diagramma costerebbe
   una riga in più. */
.gantt-nome.pratica {
    cursor: default;
    background: #f7f8fa;
    color: #4a5563;
}

/* Il confine fra il piano e il fascicolo, disegnato una volta sola sulla prima
   pratica: qui finiscono le cose da fare e cominciano le date d'ufficio. */
.gantt-nome.prima-pratica { border-top: 1px solid var(--border); }

.gantt-segno-pratica { font-size: 10px; line-height: 1; }

.gantt-ramo { color: #b6bfc8; font-size: 11px; }

/* Il pulsante non ha l'altezza di una riga: non è una riga, e somigliare a una
   lavorazione che non esiste confonderebbe il conteggio a occhio. */
.gantt-aggiungi {
    display: block;
    width: 100%;
    padding: 9px 12px;
    border: 0;
    border-top: 1px solid #f1f4f7;
    background: transparent;
    color: var(--primary);
    font-size: 13px;
    font-weight: 600;
    text-align: left;
    cursor: pointer;
}

.gantt-aggiungi:hover { background: #eef4fb; }

/* Maniglia del riordino: discreta finché non serve, così non compete con il
   nome della lavorazione per l'attenzione. */
.gantt-presa {
    flex: 0 0 auto;
    color: #c3cad1;
    font-size: 12px;
    line-height: 1;
    cursor: grab;
    letter-spacing: -1px;
    opacity: 0;
    transition: opacity .12s;
}

.gantt-nome:hover .gantt-presa { opacity: 1; }

/* Mentre si trascina, la riga si stacca dalle altre e non intercetta il
   puntatore: altrimenti inciamperebbe su sé stessa. */
.gantt-nome.in-riordino,
.gantt-corsia.in-riordino {
    position: relative;
    z-index: 5;
    background: #fff;
    box-shadow: 0 3px 12px rgba(15, 25, 40, .18);
    pointer-events: none;
}

.gantt-corsia.in-riordino { background: rgba(255, 255, 255, .92); }

/* Dove atterrerà: una riga marcata sopra, che è più leggibile di un'ombra
   quando le righe sono fitte. */
.gantt-nome.bersaglio { box-shadow: inset 0 2px 0 var(--primary); }

.gantt-etichetta {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.gantt-pallino {
    flex: 0 0 auto;
    width: 9px;
    height: 9px;
    border-radius: 50%;
}

/* Sempre visibile, al contrario della maniglia del riordino: la maniglia si
   cerca solo quando si è già deciso di trascinare, la spunta è invece l'unico
   invito a dichiarare finita una lavorazione senza aprirla. */
.gantt-spunta {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    cursor: pointer;
}

.gantt-spunta input {
    margin: 0;
    cursor: pointer;
    accent-color: var(--verde);
}

/* --- Area temporale --- */

/* L'unica area che scorre in orizzontale.
   min-width: 0 le permette di restringersi sotto la larghezza della tela: senza,
   crescerebbe fino a contenerla e a scorrere sarebbe la pagina intera. */
.gantt-scroll {
    /* Larga quanto la tela, e almeno quanto lo spazio che resta: a scorrere è
       il riquadro intero, non più questa colonna. Se scorresse lei, la barra
       del tempo resterebbe agganciata a lei e non si fermerebbe in alto. */
    flex: 1 0 auto;
    min-width: 0;
    align-self: flex-start;
}
.gantt-tela { position: relative; }

.gantt-testata {
    border-bottom: 1px solid var(--border);
    background: #fbfcfd;
    position: sticky;
    top: 0;
    z-index: 3;
}

.gantt-mesi { display: flex; }

/* Riga delle settimane: stesso impianto dei mesi, un gradino più piccola per
   dire a colpo d'occhio che è la scala di dettaglio. */
.gantt-settimane { display: flex; }

.gantt-settimana {
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 10.5px;
    font-weight: 600;
    color: #6b7280;
    border-right: 1px solid var(--border);
    border-bottom: 1px solid #f1f4f7;
    overflow: hidden;
    white-space: nowrap;
}

.gantt-mese {
    display: flex;
    align-items: center;
    padding-left: 8px;
    font-size: 11.5px;
    font-weight: 600;
    color: #48545f;
    border-right: 1px solid var(--border);
    border-bottom: 1px solid #f1f4f7;
    overflow: hidden;
    white-space: nowrap;
    text-transform: capitalize;
}

.gantt-giorni { display: flex; }

.gantt-giorno {
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 10px;
    color: #8b95a1;
}

.gantt-giorno.festivo { background: #f4f6f9; }

.gantt-corpo { position: relative; }

.gantt-griglia { position: absolute; inset: 0; display: flex; }
.gantt-colonna { border-right: 1px solid #f4f6f9; }
.gantt-colonna.festivo { background: #fafbfc; }
.gantt-colonna.mese { border-right-color: var(--border); }

.gantt-oggi {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 2px;
    background: var(--rosso);
    opacity: .55;
    z-index: 2;
}

.gantt-frecce { position: absolute; inset: 0; z-index: 1; pointer-events: none; }

.gantt-corsia {
    position: absolute;
    left: 0;
    right: 0;
    border-bottom: 1px solid #f1f4f7;
    z-index: 2;
}

.gantt-corsia.evidenziata { background: rgba(31, 58, 95, .05); }

/* La corsia di una pratica: lo stesso fondo della sua riga a sinistra, così le
   due metà della riga si leggono come una sola. */
.gantt-corsia.pratica { background: rgba(31, 58, 95, .022); }
.gantt-corsia.pratica.evidenziata { background: rgba(31, 58, 95, .05); }
.gantt-corsia.prima-pratica { border-top: 1px solid var(--border); }
.gantt-corsia.pratica .gantt-rombo { cursor: default; }

/* Rigatura leggerissima sulla corsia: si nota scorrendo il diagramma con la
   coda dell'occhio, senza competere con le barre vere. */
.gantt-corsia.non-collocata {
    background-image: repeating-linear-gradient(
        45deg,
        rgba(154, 163, 173, .12) 0,
        rgba(154, 163, 173, .12) 4px,
        transparent 4px,
        transparent 9px
    );
}

/* Il rombo di una milestone: un quadrato girato di 45°, che è il modo più
   semplice di ottenerne uno senza SVG né maschere. La rotazione è sul
   contenitore perché dentro non c'è niente da tenere dritto: il nome sta in
   un'etichetta a parte, accanto, che resta orizzontale. */
.gantt-rombo {
    position: absolute;
    border: 1.5px solid;
    border-radius: 2px;
    transform: rotate(45deg);
    cursor: pointer;
}

.gantt-rombo.provvisoria { border-style: dashed; }
.gantt-rombo.da-programmare { outline: 2px dotted var(--viola-da-programmare); outline-offset: 3px; }
.gantt-rombo.trascinabile { cursor: grab; }

.gantt-rombo.in-movimento {
    opacity: .75;
    cursor: grabbing;
}

.gantt-barra {
    position: absolute;
    top: 6px;
    height: 22px;
    border: 1.5px solid;
    border-radius: 5px;
    display: flex;
    align-items: center;
    padding: 0 7px;
    font-size: 11.5px;
    font-weight: 600;
    cursor: pointer;
    /* Visibile e non `hidden`: il nome che non ci sta esce a destra invece di
       essere troncato. Quello che prima veniva tagliato dal riquadro — la barra
       di avanzamento — ora si arrotonda da sé. */
    overflow: visible;
}

/* Le sotto-lavorazioni sono più sottili: si distinguono dal padre anche
   guardando solo il diagramma, senza leggere i nomi. */
.gantt-barra.figlia { top: 10px; height: 14px; font-size: 10.5px; }

/* I giorni in compagnia di altre lavorazioni: una fascia rossa rigata dietro
   la barra, che la supera di qualche pixel sopra e sotto. Rossa perché è un
   avviso, rigata perché non si confonda con il colore di un'impresa. */
.gantt-interferenza {
    position: absolute;
    top: 2px;
    height: 30px;
    border-top: 2px solid #d64545;
    border-bottom: 2px solid #d64545;
    background: repeating-linear-gradient(-45deg, rgba(214, 69, 69, .28) 0 4px, rgba(214, 69, 69, .1) 4px 8px);
    pointer-events: none;
}
.gantt-interferenza.figlia { top: 6px; height: 22px; }

.gantt-barra.provvisoria { border-style: dashed; }

/* Da programmare: aspetta una decisione su quando farla. Un alone punteggiato
   attorno alla barra, viola e non arancione — l'arancione nell'applicazione
   vuol già dire «attenzione» — e fuori dal bordo, così si somma al tratteggio
   del «da confermare» invece di contendergli lo stesso segno. */
.gantt-barra.da-programmare { outline: 2px dotted var(--viola-da-programmare); outline-offset: 2px; }

/* Le scritte di stato delle corsie vuote: ferme al bordo sinistro dell'area
   che scorre, perché la corsia è larga quanto tutto il piano e una scritta
   all'inizio della tela sparirebbe al primo scorrimento. */
.gantt-stati {
    position: sticky;
    left: 8px;
    display: inline-flex;
    gap: 6px;
    height: 100%;
    align-items: center;
    pointer-events: none;
}

.gantt-stato {
    font-size: 10.5px;
    font-weight: 600;
    line-height: 1;
    padding: 3px 7px;
    border-radius: 999px;
    background: #fff;
    white-space: nowrap;
}

/* Gli stessi segni delle barre, in piccolo: tratteggio grigio per l'ipotesi,
   puntini viola per la decisione che manca. */
.gantt-stato.provvisoria { border: 1.5px dashed #8b95a1; color: #5f6b77; }
.gantt-stato.da-programmare { border: 2px dotted var(--viola-da-programmare); color: var(--viola-da-programmare); }
.gantt-barra.trascinabile { cursor: grab; }

/* Durante il gesto la barra si stacca dalle altre e ignora il puntatore, così
   il cursore non "inciampa" sulle maniglie mentre la si trascina. */
.gantt-barra.in-movimento {
    cursor: grabbing;
    z-index: 4;
    box-shadow: 0 3px 10px rgba(0, 0, 0, .25);
    opacity: .9;
}

.gantt-maniglia {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 7px;
    cursor: ew-resize;
    /* Invisibile ma afferrabile: un bordo disegnato su barre corte
       occuperebbe metà della barra stessa. */
}

.gantt-maniglia.sinistra { left: 0; }
.gantt-maniglia.destra { right: 0; }

.gantt-barra:hover .gantt-maniglia { background: rgba(255, 255, 255, .45); }
.gantt-barra.provvisoria:hover .gantt-maniglia { background: rgba(0, 0, 0, .08); }

/* Una barra interrotta: il contenitore resta trasparente e senza bordo, e il
   disegno lo fanno i pezzi, con lo stesso bordo e gli stessi angoli della
   barra intera. Il tratteggio del «da confermare» lo ereditano da lei. */
.gantt-barra.interrotta { border-color: transparent; }

.gantt-pezzo {
    position: absolute;
    top: -1.5px;
    bottom: -1.5px;
    border: 1.5px solid;
    border-radius: 5px;
    overflow: hidden;
}

/* Il nome scritto sul primo pezzo non deve rubargli la presa: afferrandolo si
   vuole il pezzo, come altrove si vuole la barra. */
.gantt-barra.interrotta .gantt-testo { pointer-events: none; }

.gantt-barra.provvisoria .gantt-pezzo { border-style: dashed; }
.gantt-barra.figlia .gantt-pezzo { border-radius: 4px; }

/* Il filo nella pausa: sottile e tratteggiato, a metà altezza. Dice «qui è
   ferma» senza farsi leggere come un altro pezzo di lavoro. */
.gantt-ponte {
    position: absolute;
    top: 50%;
    height: 0;
    border-top: 1.5px dashed;
    opacity: .7;
    pointer-events: none;
}

.gantt-avanzamento {
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    background: rgba(0, 0, 0, .22);
    /* Segue l'angolo sinistro della barra: senza il taglio del contenitore, uno
       spigolo vivo sporgerebbe da un bordo arrotondato. */
    border-radius: 3.5px 0 0 3.5px;
}

.gantt-testo {
    position: relative;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* Il nome di un pezzo dopo il primo: come quello della barra, ma dentro il
   pezzo e senza mai uscirne. Non ruba la presa al pezzo. */
.gantt-testo-pezzo {
    position: absolute;
    left: 6px;
    right: 6px;
    top: 50%;
    transform: translateY(-50%);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    pointer-events: none;
}

/* Il nome accanto al rombo: stessa voce del nome scritto fuori da una barra,
   e come quello un'etichetta che non ruba il clic alle barre vicine. */
.gantt-testo-milestone {
    position: absolute;
    top: 0;
    height: 100%;
    display: flex;
    align-items: center;
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
    pointer-events: none;
}

.gantt-testo-milestone.figlia { font-size: 10.5px; }

/* Scritto a destra della barra, con il colore della lavorazione.
   `pointer-events: none` perché è un'etichetta, non un bersaglio: sopra una
   barra vicina non deve rubarle il clic. */
.gantt-testo.fuori {
    position: absolute;
    left: 100%;
    margin-left: 7px;
    overflow: visible;
    pointer-events: none;
}

@media (max-width: 720px) {
    .gantt-nomi { flex-basis: 148px; min-width: 148px; }

    /* In 148px l'etichetta intera andrebbe a capo: un filo più piccola ci sta
       su una riga. */
    .gantt-aggiungi { padding: 8px 10px; font-size: 12px; }
}
</style>

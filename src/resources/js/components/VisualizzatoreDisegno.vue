<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch, nextTick, markRaw, toRaw } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import { registraUscita } from '../lib/uscitaTavola';
import { COLORI_APPUNTI } from '../lib/coloriAppunti';
import { basaleDi, LARGHEZZA_MINIMA, riquadroDi, righeDi } from '../lib/riquadroTesto';
import { tracciato } from '../lib/tracciatoMano';
import { geometriaQuota } from '../lib/segniFoto';
import { DxfViewer } from 'dxf-viewer';
import * as three from 'three';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { PRIORITA, PRIORITA_PREDEFINITA } from '../lib/priorita';
import fontUrl from '../../fonts/LiberationSans-Regular.ttf?url';
import { applicaAspettoDxf, liberaAspetto, MODI_COLORE } from '../lib/aspettoLivelli';
import SceltaInterruttori from './SceltaInterruttori.vue';
import StrisciaFoto from './StrisciaFoto.vue';
import { usaFiltroFoto } from '../lib/filtroFoto';

/**
 * Un disegno da guardare: si sposta, si ingrandisce, e i livelli si accendono.
 *
 * Il DXF non si scarica da un indirizzo statico ma dall'API con il token, come
 * le foto: arriva come blob e diventa un object URL che il visualizzatore
 * legge. È il prezzo di tenere i disegni dietro ai permessi del cantiere.
 *
 * Lo stato dei livelli non sta nel file — il DXF che arriva qui è stato scritto
 * apposta con tutti i livelli accesi, altrimenti quelli congelati non sarebbero
 * nemmeno caricati e non ci sarebbe modo di scongelarli. Lo stato vero arriva
 * dal record del disegno, in `disegno.layers`, e viene applicato qui.
 */
const props = defineProps({
    disegno: { type: Object, required: true },
    // I punti delle fotografie su questa tavola. Null quando il modulo non è
    // in uso: niente pulsante e niente segni, invece di un elenco vuoto.
    puntiFoto: { type: Array, default: null },
    // Il punto da far vedere all'apertura — si arriva dalla cronologia delle
    // foto — e da tenere evidenziato.
    puntoEvidenziato: { type: Number, default: null },
    // I punti comuni con le altre tavole, quando se ne ha il pannello aperto
    // (vedi PuntiComuni.vue): `{ punti, riquadro, daSegnare }`. Con
    // `daSegnare` il prossimo tocco segna quello, e con 'riquadro' si tira un
    // rettangolo. Null quando è chiuso.
    puntiComuni: { type: Object, default: null },
    // Aperto da un link in sola lettura (vedi PubDisegno): `{ stato,
    // interruttori }`, i livelli e l'inquadratura scelti da chi l'ha condiviso
    // e i livelli che chi guarda può accendere e spegnere (con i nomi dati
    // loro da chi manda, `etichette`), e `misura`, se ha
    // il metro. Il visualizzatore diventa un vetro: ci si sposta, e si misura
    // se è concesso — niente pannello dei livelli, niente appunti da
    // accendere, niente da salvare.
    condiviso: { type: Object, default: null },
    // Da dove leggere il file, quando non è quello della versione corrente:
    // una versione precedente, o la rotta pubblica di un link.
    sorgente: { type: String, default: null },
    // Il numero della versione che si sta guardando; null è la corrente.
    versione: { type: Number, default: null },
});

/**
 * Una versione precedente si guarda e basta: la miniatura e il DXF con gli
 * appunti si fanno dal file corrente, e farli partire da qui mescolerebbe due
 * revisioni senza dirlo.
 */
const versioneVecchia = computed(() => props.versione != null && props.versione !== props.disegno.versione);

const emit = defineEmits([
    'salva-gruppo', 'aggiorna-gruppo', 'elimina-gruppo',
    'salva-inquadratura', 'aggiorna-inquadratura', 'elimina-inquadratura',
    'salva-lucido', 'aggiorna-lucido', 'elimina-lucido', 'unisci-lucidi', 'lucido-fresco',
    'imposta-unita', 'imposta-calibrazione',
    'miniatura', 'sfondo',
    'posa-punto-foto', 'apri-punto-foto', 'punto-aggiornato',
    'punti-comuni', 'segna-comune', 'riquadra-comune', 'smetti-comune',
]);

const auth = useAuthStore();

const contenitore = ref(null);
const tela = ref(null);
const pannello = ref(true);
const aSchermoIntero = ref(false);
/** Vero quando la tavola è un riquadro che copre la pagina: lo schermo intero, con o senza quello del browser. */
const inFinestra = ref(false);
/** { tipo: 'gruppo' | 'inquadratura', nome, id } mentre si dà un nome a qualcosa. */
const battesimo = ref(null);

/**
 * Le sezioni del pannello chiuse dal loro titolo: livelli, gruppi,
 * inquadrature, appunti. Con una tavola da cento livelli e molti fogli il
 * pannello diventa una colonna da scorrere, e chi usa solo i gruppi vuole
 * avere davanti quelli. Si ricorda nel browser, per tutte le tavole: è un
 * modo di lavorare, non una proprietà del disegno.
 */
const CHIAVE_COMPRESSE = 'disegno.sezioni-compresse';
const compresse = ref(leggiCompresse());

function leggiCompresse() {
    try {
        const salvate = JSON.parse(window.localStorage.getItem(CHIAVE_COMPRESSE) ?? '[]');

        return Array.isArray(salvate) ? salvate : [];
    } catch {
        return [];
    }
}

function compressa(sezione) {
    return compresse.value.includes(sezione);
}

function commutaSezione(sezione, aperta = compressa(sezione)) {
    compresse.value = aperta
        ? compresse.value.filter((s) => s !== sezione)
        : [...compresse.value, sezione];

    try {
        window.localStorage.setItem(CHIAVE_COMPRESSE, JSON.stringify(compresse.value));
    } catch {
        // Senza localStorage (navigazione privata) vale per questa visita.
    }
}

/** Apre la sezione in cui sta per comparire un modulo, se era chiusa. */
function apriSezione(sezione) {
    if (compressa(sezione)) commutaSezione(sezione, true);
}
const caricamento = ref(false);
const avanzamento = ref('');

/**
 * Da quanti secondi dura la fase in corso.
 *
 * Serve a distinguere «lento» da «fermo», che è la differenza fra aspettare e
 * ricaricare la pagina. Una scritta immobile non dice quale delle due sia, e
 * l'ultima fase — la costruzione della scena — non può avere una percentuale:
 * la libreria non la racconta, si sa solo quando finisce.
 */
const secondiDiFase = ref(0);
let cronometro = 0;

/** Con cosa far scoppiare un caricamento che il lavoratore ha abbandonato. */
let respingiCaricamento = null;
const errore = ref('');
const livelli = ref([]);

/** Il visualizzatore e l'object URL non sono reattivi: nessuno li mostra. */
let vista = null;
let urlDisegno = null;

const spenti = computed(() => livelli.value.filter((l) => !l.acceso).length);

/**
 * Una planimetria PDF, invece di un disegno di CAD.
 *
 * Cambia **chi disegna** — `MotorePdf` al posto di dxf-viewer — e sparisce
 * quello che sul foglio stampato non esiste: l'aggancio del metro agli spigoli,
 * lo spegnimento di un livello toccandolo, l'esportazione in DXF. Tutto il
 * resto — appunti, misure, condivisione, inquadrature — è identico, perché
 * chiede al motore soltanto dove sta un punto sullo schermo.
 */
const ePdf = computed(() => props.disegno.formato === 'pdf');

/**
 * Una pagina per appunti: per il motore è un PDF come gli altri, e lo è
 * davvero — l'ha scritto il server (vedi `FoglioAppunti`). Cambia come la si
 * usa: si apre con la penna in mano e gli appunti accesi, perché su un foglio
 * di appunti gli appunti sono il contenuto e non un di più da cercare; e la
 * carta si cambia dalla barra.
 */
const eFoglio = computed(() => !!props.disegno.sfondo);

/** Le carte fra cui scegliere, con il segno che le fa riconoscere nel menu. */
const SFONDI = [
    { valore: 'bianco', nome: '▭ Foglio bianco' },
    { valore: 'righe', nome: '☰ A righe' },
    { valore: 'quadretti', nome: '▦ A quadretti' },
    { valore: 'puntini', nome: '⠿ A puntini' },
];

// --- Metro -------------------------------------------------------------

/**
 * Lo strumento in mano: null, 'metro' oppure 'spegni'.
 *
 * Uno solo alla volta, e per questo è un valore e non due interruttori: con due
 * booleani il primo clic in modalità metro potrebbe anche spegnere un livello,
 * che è esattamente il genere di sorpresa che fa chiudere un programma.
 */
const strumento = ref(null);
const misurando = computed(() => strumento.value === 'metro');
/** { a, b } in coordinate del disegno; `b` nullo finché il secondo punto non è posato. */
const misura = ref(null);
/** Il vertice a cui il puntatore si aggancerebbe, se ce n'è uno abbastanza vicino. */
const aggancio = ref(null);
/** Dove sta il puntatore, per il tratto che segue il dito prima del secondo clic. */
const cursore = ref(null);
/** Cambia a ogni spostamento della vista: è quello che fa ricalcolare le proiezioni. */
const inquadratura = ref(0);

/**
 * Con che cosa si sta toccando la tavola: 'mouse', 'pen' o 'touch'.
 *
 * Il metro si comporta in tre modi diversi perché le tre cose sono precise in
 * modo diverso. Il mouse e la penna hanno una punta, e si posa il punto dove
 * toccano. Il dito no: copre proprio lo spigolo che si sta cercando, e il punto
 * che il browser ne ricava è il centro di un polpastrello — mezzo centimetro di
 * incertezza, che su una pianta in scala 1:100 è mezzo metro. Per il dito c'è
 * il mirino: vedi `conMirino`.
 *
 * Prima di ogni tocco si indovina dallo schermo: un tablet parte col mirino
 * già pronto, invece di accenderlo al primo tocco andato storto.
 */
const tipoPuntatore = ref(
    typeof window !== 'undefined' && window.matchMedia?.('(pointer: coarse)').matches ? 'touch' : 'mouse',
);

/**
 * Il metro del dito: un mirino fermo in mezzo alla tavola, e la tavola che gli
 * scorre sotto.
 *
 * È il modo in cui si misura col telefono sulle mappe, e per la stessa ragione:
 * il dito sposta il disegno, che è un gesto impreciso ma che si corregge
 * guardando, e il punto lo decide il mirino, che il dito non copre. Un tocco
 * porta il mirino dove si è toccato, il trascinamento lo aggiusta, «Posa il
 * punto» lo fissa.
 *
 * Non c'è mentre si usa la penna: il dito che arriva intanto è il palmo, e non
 * deve mettere punti né cambiare modo (vedi `pennaInUso`). Posata la penna, il
 * primo dito riporta il mirino: prima bastava aver visto una penna una volta
 * perché il dito non misurasse più, fino a ricaricare la pagina.
 */
const conMirino = computed(() => misurando.value && tipoPuntatore.value === 'touch');

/** Quando la penna si è fatta sentire l'ultima volta, appoggiata o sospesa. */
let ultimaPenna = 0;

/**
 * La penna è in mano adesso? Sì se si è fatta sentire da poco.
 *
 * Un secondo e mezzo: abbastanza per coprire il palmo posato un attimo prima
 * della punta, poco perché chi posa la penna e usa il dito non debba aspettare.
 */
function pennaInUso() {
    return performance.now() - ultimaPenna < 1500;
}

/**
 * Le dita appoggiate adesso: con due è un pizzico, non un tocco.
 *
 * Solo le dita: la penna e il mouse non fanno mai un pizzico. Contando anche
 * la penna, il palmo appoggiato mentre si misura faceva di ogni tocco della
 * punta un «secondo dito», e la misura si fermava finché il palmo restava giù.
 */
const appoggiati = new Set();
let gestoMultiplo = false;

/** L'indice dei vertici agganciabili: costruito alla bisogna, non a ogni clic. */
let punti = null;
let celle = null;
let latoCella = 0;
let indiceDaRifare = true;
/**
 * Da dove è cominciato ogni gesto, per puntatore: serve a distinguere un clic
 * da un trascinamento. Uno per puntatore e non uno solo, o il palmo posato
 * dopo la penna si prendeva il punto di partenza della penna, e al rilascio la
 * punta sembrava essersi spostata di mezzo schermo.
 */
const inizioGesto = new Map();

/**
 * Il colore di sfondo è bianco, come un foglio.
 *
 * Nei CAD lo sfondo è nero perché ci si lavora per ore e i colori dei livelli
 * sono pensati per risaltare lì; ma qui il disegno si guarda accanto a
 * documenti e tabelle su fondo chiaro, e soprattutto si stampa con lo schermo
 * davanti. `colorCorrection` scurisce i colori troppo chiari per farli
 * sopravvivere al cambio di sfondo — senza, il giallo su bianco sparisce.
 */
const opzioni = {
    clearColor: new three.Color('#ffffff'),
    autoResize: true,
    colorCorrection: true,
    sceneOptions: { wireframeMesh: true },
    // Serve a esportare gli appunti: senza, la tela WebGL letta da fuori
    // restituisce un rettangolo vuoto, perché il browser butta via il buffer
    // appena l'ha mostrato a schermo. Si paga in memoria — il buffer resta — e
    // in cambio si può portare via quello che si vede.
    preserveDrawingBuffer: true,
};

/**
 * Il lavoratore che legge il DXF, con i suoi guasti sorvegliati da noi.
 *
 * La libreria ascolta `error` sul lavoratore, ma quando arriva non riesce a
 * respingere le richieste in attesa: `Array.from(this.requests.values)` senza
 * le parentesi passa a `Array.from` una funzione invece di un iteratore, e
 * l'elenco che ne esce è vuoto. La promessa di `Load` non si chiude più, e il
 * disegno resta per sempre su «Preparo il disegno…» senza dire niente — che è
 * il modo peggiore di fallire: chi guarda non sa se aspettare o ricaricare.
 *
 * Un lavoratore ucciso dal sistema per memoria esaurita — il caso del tablet
 * con una tavola pesante — spesso non manda nemmeno `error`. Per quello, oltre
 * a questo, c'è il cronometro: vedi `mostraAvanzamento`.
 */
function creaLavoratore() {
    const lavoratore = new Worker(new URL('../lib/dxfWorker.js', import.meta.url), { type: 'module' });

    lavoratore.addEventListener('error', (e) => {
        respingiCaricamento?.(new Error(e.message || 'lavoratore interrotto'));
    });

    // Un messaggio che non si riesce a deserializzare: succede quando la scena
    // è troppo grande per essere trasferita.
    lavoratore.addEventListener('messageerror', () => {
        respingiCaricamento?.(new Error('scena troppo grande da trasferire'));
    });

    return lavoratore;
}

/** Gli ascoltatori della penna, in un posto solo: si tolgono come si mettono. */
const gestoriPenna = [
    ['pointerdown', (e) => penGiu(e)],
    ['pointermove', (e) => penMuovi(e)],
    ['pointerup', (e) => penSu(e)],
    ['pointercancel', (e) => penFuori(e)],
];

onMounted(async () => {
    if (ePdf.value) {
        // Il lettore di PDF si scarica solo per chi apre una planimetria: è
        // un megabyte che non ha senso far arrivare a chi guarda un DXF, e
        // viceversa. Le due strade si dividono qui e mai più: da adesso in poi
        // `vista` risponde alle stesse chiamate.
        const { MotorePdf } = await import('../lib/MotorePdf.js');

        // La pagina per appunti è un foglio che si ripete in tutte le
        // direzioni: si scrive oltre il bordo come su un rotolo.
        vista = new MotorePdf(tela.value, { ...opzioni, infinito: eFoglio.value });
    } else {
        vista = new DxfViewer(tela.value, opzioni);
    }

    // Senza WebGL non c'è niente da fare, e conviene dirlo con parole proprie:
    // succede su qualche tablet vecchio da cantiere e nei browser con
    // l'accelerazione disattivata, e l'errore generico manderebbe a cercare un
    // problema nel disegno, che invece va benissimo.
    if (!vista.HasRenderer()) {
        errore.value = 'Questo browser non riesce a disegnare in 3D (WebGL). '
            + 'Prova con un altro browser, oppure scarica il file originale.';

        return;
    }

    // Il metro ascolta la tela: i punti si posano al rilascio del dito, il
    // tratto segue il puntatore, e ogni spostamento della vista rimanda a
    // schermo il segmento nel posto giusto del disegno.
    vista.Subscribe('pointerdown', iniziaGesto);
    vista.Subscribe('pointerup', chiudiGesto);
    vista.Subscribe('viewChanged', segnaInquadratura);
    vista.GetCanvas().addEventListener('pointermove', seguiPuntatore);
    window.addEventListener('keydown', tastiera);

    // La penna ascolta in cattura sul contenitore della tela, cioè prima che
    // l'evento arrivi al visualizzatore che sta sotto: è l'unico modo perché il
    // trascinamento scriva invece di spostare il disegno. Sul contenitore della
    // tela e non su tutto il visualizzatore, o si mangerebbe anche i clic sulla
    // barra e sul pannello dei livelli, che stanno lì accanto.
    for (const [evento, gestore] of gestoriPenna) {
        tela.value.addEventListener(evento, gestore, true);
    }

    await carica();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', tastiera);
    osservaSopra?.disconnect();

    for (const [evento, gestore] of gestoriPenna) {
        tela.value?.removeEventListener(evento, gestore, true);
    }

    if (!vista) {
        liberaUrl();

        return;
    }

    vista.GetCanvas()?.removeEventListener('pointermove', seguiPuntatore);

    const smonta = () => {
        vista?.Destroy();
        liberaAspetto();
        vista = null;
        liberaUrl();
    };

    // La miniatura di una pagina per appunti si rifà qui, uscendo, e non a
    // ogni salvataggio (vedi `miniaturaDaRifare`). La scena resta in piedi
    // finché la si è composta — è lei che sa disegnare la carta — e si smonta
    // dopo. Il risultato arriva a tavola chiusa: l'evento parte adesso, finché
    // il componente c'è, e porta con sé la promessa della versione nuova.
    if (eFoglio.value && puoFareMiniatura.value && !caricamento.value && foglioCambiato()) {
        const attesa = salvaMiniatura({ automatica: true, sostituisci: true, avvisa: false });

        emit('miniatura', { id: props.disegno.id, attesa });
        attesa.finally(smonta);
    } else {
        smonta();
    }
});

function segnaInquadratura() {
    inquadratura.value++;
    aggiornaMirino();
}

watch(() => props.disegno.id, carica);

function liberaUrl() {
    if (urlDisegno) {
        URL.revokeObjectURL(urlDisegno);
        urlDisegno = null;
    }
}

async function carica() {
    if (!vista) return;

    caricamento.value = true;
    errore.value = '';
    // Il cronometro parte da qui e non dalla prima fase della libreria: prima
    // di lei c'è la nostra richiesta all'API, e se è quella a non tornare
    // l'attesa sarebbe muta.
    avviaCronometro();
    livelli.value = [];
    // I fogli di appunti sono di questa tavola: cambiando disegno se ne vanno
    // con lei, o i tratti della pianta finirebbero sopra la sezione.
    fogli.value = [];
    fermaTrattoVivo();
    azzeraMisura();
    indiceDaRifare = true;

    // Il guasto del lavoratore corre insieme al caricamento: la libreria da sé
    // non lo racconterebbe, e il disegno resterebbe fermo per sempre.
    const guasto = new Promise((_, no) => { respingiCaricamento = no; });

    try {
        liberaUrl();

        // Su una planimetria PDF la vista e l'originale sono lo stesso file:
        // non c'è nessun derivato, e una seconda rotta che restituisse lo
        // stesso byte per byte sarebbe solo un altro posto dove sbagliare i
        // permessi.
        //
        // Una versione precedente, o un link condiviso, dicono loro da dove
        // arriva il file: la rotta sa da sé se servire il DXF o il PDF.
        const dove = props.sorgente ?? (ePdf.value
            ? `/disegni/${props.disegno.id}/originale`
            : `/disegni/${props.disegno.id}/dxf`);

        // Il Blob non si tiene in una variabile: appena diventa un object URL
        // l'unico riferimento è quello, e revocandolo il file si può liberare.
        // Su una tavola da quaranta megabyte tenerne una copia in più decide se
        // un tablet arriva in fondo o viene ucciso a metà.
        urlDisegno = URL.createObjectURL(
            (await api.get(dove, { responseType: 'blob' })).data
        );

        await Promise.race([
            vista.Load({
                url: urlDisegno,
                // Senza un font il testo delle tavole non verrebbe disegnato
                // affatto: quote e cartigli sparirebbero e resterebbero le linee.
                fonts: [fontUrl],
                progressCbk: mostraAvanzamento,
                workerFactory: creaLavoratore,
            }),
            guasto,
        ]);

        componiLivelli();
        // Dopo i livelli: la conversione delle coordinate ha bisogno
        // dell'origine, che esiste solo a geometria in scena.
        componiFogli();

        // La libreria ha appena inquadrato l'ingombro totale. Se il disegno sta
        // tutto in un angolo di quell'ingombro, si riparte da dove sta lui:
        // aprire una tavola e vedere il vuoto è come non averla aperta.
        decidiInquadratura();
        // Da un link si parte da dove guardava chi l'ha mandato: è tutto il
        // senso del link. «⤢ Tutto» resta lì per chi vuole il resto.
        if (props.condiviso) applicaStatoCondiviso();
        else if (disegnoSparso.value) zoomEstensioni();
        // La libreria ricostruisce i propri comandi a ogni caricamento: quello
        // che la penna gli aveva tolto va tolto di nuovo.
        comandiDelVisualizzatore();

        // Una tavola senza miniatura se la fa adesso, con la vista d'insieme
        // che si è appena aperta. Non si aspetta: è un di più, e chi guarda
        // non deve restare dietro il velo per un francobollo. Nella demo solo
        // il superadmin: i visitatori non caricano file, nemmeno questo
        // (ProtezioneDemo).
        if (puoFareMiniatura.value && !props.disegno.miniatura_versione) {
            salvaMiniatura({ automatica: true });
        }

        // Una pagina per appunti nuova si apre per scriverci: la penna è già
        // in mano. Una su cui si è già scritto no: ci si torna di solito per
        // rileggerla o mostrarla, e il primo tocco per spostarsi lascerebbe
        // un segno. Per scrivere la penna si prende, come su una tavola.
        if (eFoglio.value && !props.condiviso && !versioneVecchia.value && strumento.value !== 'penna'
            && !paginaGiaScritta()) {
            prendi('penna');
        }
    } catch (e) {
        // Il guasto vero va in console: il messaggio a schermo è scritto per
        // chi guarda, e a chi deve capire cosa è successo non dice niente. Una
        // planimetria PDF che non si apriva per colpa del server è rimasta
        // nascosta dietro «tavola pesante» proprio perché qui si buttava via.
        console.error('Disegno non aperto:', e);

        if (props.condiviso && e.response?.status === 404) {
            errore.value = 'Questo link non è più attivo.';
        } else if (e.response?.status === 403) {
            errore.value = 'Non hai accesso a questo disegno.';
        } else if (ePdf.value) {
            // La memoria qui non c'entra: un PDF non costruisce una scena. Se
            // non si apre, o il file è rovinato o il lettore non è partito.
            errore.value = 'Non riesco a mostrare questa planimetria PDF. Il file '
                + 'potrebbe essere danneggiato o protetto: prova a scaricare '
                + 'l\'originale e ad aprirlo con un lettore di PDF.';
        } else {
            errore.value = 'Non riesco a mostrare questo disegno. Se è una tavola pesante, '
                + 'questo dispositivo può non avere memoria per aprirla: prova da '
                + 'un computer, o scarica il file originale.';
        }
    } finally {
        respingiCaricamento = null;
        fermaCronometro();
        caricamento.value = false;
        avanzamento.value = '';
    }
}

/**
 * La fase in corso, e da quanto dura.
 *
 * Il cronometro riparte a ogni fase: quello che conta non è quanto è aperta la
 * pagina, ma se la fase in cui si è avanza. La costruzione della scena — la
 * fase «preparo» — è la lunga, e su un tablet con una tavola da studio di
 * progettazione può non finire affatto: allora la scritta lo dice, invece di
 * restare immobile a far credere che il programma sia rotto.
 */
function mostraAvanzamento(fase) {
    avanzamento.value = {
        font: 'Carico i caratteri…',
        fetch: 'Scarico il disegno…',
        parse: 'Leggo il disegno…',
        prepare: 'Preparo il disegno…',
    }[fase] ?? '';

    // Il file è arrivato e la libreria l'ha già letto tutto: il Blob da qui in
    // poi è peso morto, e la fase che comincia adesso è quella che di memoria
    // ne vuole tanta.
    if (fase === 'parse') liberaUrl();

    avviaCronometro();
}

function avviaCronometro() {
    fermaCronometro();
    secondiDiFase.value = 0;

    const inizio = Date.now();

    cronometro = window.setInterval(() => {
        secondiDiFase.value = Math.round((Date.now() - inizio) / 1000);
    }, 1000);
}

function fermaCronometro() {
    window.clearInterval(cronometro);
    cronometro = 0;
    secondiDiFase.value = 0;
}

/**
 * L'elenco dei livelli: quelli che il disegno ha davvero, con lo stato che
 * avevano nel file.
 *
 * Solo i livelli con qualcosa dentro. Un DXF ne porta spesso una ventina
 * ereditati dal modello di studio e mai usati, e una fila di interruttori che
 * non accendono niente fa solo dubitare che funzionino.
 */
function componiLivelli() {
    // Per un DXF lo stato dei livelli l'ha letto il server al caricamento e sta
    // nel database; per un PDF lo conosce solo chi apre il file, e lo dice il
    // motore. È la stessa forma, e da qui in poi la differenza non esiste più.
    const stati = props.disegno.layers ?? vista.StatoIniziale?.() ?? [];
    const nelFile = new Map(stati.map((l) => [l.nome, l]));

    // Come stavano un attimo fa. Serve a «Come nel file», che ricostruisce
    // l'elenco da capo: senza, un livello che l'utente aveva spento e che nel
    // file è acceso risulterebbe acceso nell'elenco e resterebbe spento a
    // schermo — il pulsante direbbe di aver rimesso le cose a posto senza
    // averlo fatto.
    const prima = new Map(livelli.value.map((l) => [l.nome, l.acceso]));

    livelli.value = vista.GetLayers(true)
        .map((l) => {
            const stato = nelFile.get(l.name);

            return {
                nome: l.name,
                etichetta: l.displayName || l.name,
                colore: coloreCss(l.color),
                // Nel file spento e congelato sono due stati distinti, ma
                // davanti agli occhi fanno la stessa identica cosa: qui
                // diventano un interruttore solo, e il livello parte spento se
                // il progettista l'aveva lasciato in uno dei due modi.
                acceso: stato ? stato.acceso && !stato.congelato : true,
                bloccato: stato ? stato.bloccato : false,
                // Percentuale, da 0 (opaco) a 90: vedi `aspetto()`.
                trasparenza: 0,
                // Resta del suo colore quando la tavola è in grigi o monocromo.
                aColori: false,
            };
        })
        .sort((a, b) => a.etichetta.localeCompare(b.etichetta, 'it', { numeric: true }));

    // Solo quelli che **cambiano**: `ShowLayer` ridisegna, e applicarli tutti
    // vorrebbe dire cinquanta ridisegni per non cambiare niente su una tavola
    // con cinquanta livelli. Appena caricata la tavola sono tutti accesi — il
    // DXF derivato è scritto così apposta, e un PDF appena aperto sta come dice
    // il file — quindi chi non compare in `prima` vale acceso.
    livelli.value.filter((l) => l.acceso !== (prima.get(l.nome) ?? true)).forEach(applica);
    // Ricomporre l'elenco vuol dire tornare al disegno come nel file: opaco e
    // con i suoi colori.
    colori.value = 'originali';
    aspetto();
}

function coloreCss(numero) {
    return `#${(numero ?? 0).toString(16).padStart(6, '0')}`;
}

/**
 * Spegnere un livello lo toglie dalla scena, non lo rende soltanto invisibile.
 *
 * È quello che fa un CAD quando congela un livello: smette di rigenerarlo. Su
 * una tavola pesante si sente, e riaccenderlo non costa comunque niente perché
 * la geometria resta in memoria — cambia solo se è appesa alla scena.
 *
 * Il file non si tocca: è un modo di guardare, non una modifica.
 */
function applica(livello) {
    if (!vista) return;

    // Cambia l'insieme dei vertici agganciabili: il metro non deve agganciarsi
    // a uno spigolo appena spento, né ignorarne uno appena riacceso.
    indiceDaRifare = true;

    fuoriDallaScena(livello);
    // ShowLayer resta come rete: se una versione futura della libreria cambiasse
    // la struttura interna, il livello si nasconderebbe comunque.
    vista.ShowLayer(livello.nome, livello.acceso);
}

function fuoriDallaScena(livello) {
    // Qui si tocca la pancia della libreria (`layers`), che non espone un modo
    // pubblico per togliere un livello dalla scena.
    const interno = vista.layers?.get(livello.nome);
    const scena = vista.GetScene();

    if (!interno?.objects || !scena) return;

    for (const oggetto of interno.objects) {
        if (!livello.acceso) {
            scena.remove(oggetto);
        } else if (!oggetto.parent) {
            scena.add(oggetto);
        }
    }
}

function commuta(livello) {
    livello.acceso = !livello.acceso;
    applica(livello);
    vista.Render();
}

/** Tutti accesi: il modo più rapido per ritrovare qualcosa che si è perso. */
function accendiTutti() {
    for (const livello of livelli.value) {
        livello.acceso = true;
        applica(livello);
    }

    vista.Render();
}

// --- Trasparenza e colori -----------------------------------------------

/**
 * Come si colora il disegno: con i colori del file, in scala di grigi o in
 * monocromo. Vale per tutta la tavola, e si salva con il gruppo.
 */
const colori = ref('originali');

/** Il livello di cui si sta regolando la trasparenza, se ce n'è uno. */
const inRegolazione = ref(null);

/**
 * Rimanda al motore la trasparenza di ogni livello e il modo dei colori.
 *
 * Le due strade si dividono qui, come all'apertura: per un DXF si cambiano i
 * materiali della scena (lib/aspettoLivelli.js), per un PDF ci pensa il
 * motore al prossimo ridisegno.
 */
function aspetto() {
    if (!vista) return;

    const trasparenze = new Map(livelli.value.filter((l) => l.trasparenza > 0).map((l) => [l.nome, l.trasparenza]));
    const aColori = new Set(livelli.value.filter((l) => l.aColori).map((l) => l.nome));

    if (ePdf.value) vista.ImpostaAspetto?.(trasparenze, colori.value, aColori);
    else applicaAspettoDxf(vista, trasparenze, colori.value, aColori);

    vista.Render();
}

/**
 * Il cursore della trasparenza ridisegna a ogni scatto, ma non più di una volta
 * per fotogramma: trascinato, ne manda decine al secondo.
 */
let aspettoInArrivo = 0;
function aspettoPresto() {
    if (aspettoInArrivo) return;
    aspettoInArrivo = requestAnimationFrame(() => {
        aspettoInArrivo = 0;
        aspetto();
    });
}

function regolaTrasparenza(livello, valore) {
    livello.trasparenza = Number(valore);
    aspettoPresto();
}

/**
 * Un livello che resta a colori su una tavola in grigi o monocromo: l'impianto
 * che salta all'occhio sulla pianta tutta grigia.
 */
function commutaAColori(livello) {
    livello.aColori = !livello.aColori;
    aspetto();
}

function scegliColori(modo) {
    colori.value = modo;
    aspetto();
}

/** Il disegno come l'ha lasciato chi l'ha fatto. */
function comeNelFile() {
    componiLivelli();
}

/** Isola un livello: quello acceso, gli altri spenti. */
function isola(scelto) {
    mostraSolo([scelto.nome]);
}

/**
 * Lascia accesi i livelli indicati e spegne tutto il resto.
 *
 * È il gesto che stanno sotto sia «solo» sia i gruppi: la differenza è
 * unicamente quanti nomi arrivano.
 */
function mostraSolo(nomi) {
    const elenco = new Set(nomi);

    for (const livello of livelli.value) {
        livello.acceso = elenco.has(livello.nome);
        applica(livello);
    }

    vista.Render();
}

// --- Spegnere toccando --------------------------------------------------

/** L'ultimo livello spento col tocco, per poterlo riaccendere subito. */
const spentoDiRecente = ref(null);

/**
 * Che livello c'è sotto il dito.
 *
 * Non basta cercare il vertice più vicino: un muro lungo dieci metri ha i suoi
 * vertici agli estremi, e chi lo tocca a metà lo tocca lontano da entrambi. Si
 * misura quindi la distanza dai **segmenti**, e per le campiture — che sono
 * triangoli — si guarda se il punto ci sta dentro.
 *
 * Si scorre tutta la geometria a ogni tocco, senza indice. Sono pochi
 * millisecondi su una tavola grande, succede una volta per clic, e un indice in
 * più andrebbe tenuto allineato a ogni accensione di livello.
 */
function livelloSotto(punto, raggio) {
    let migliore = null;
    let minima = raggio * raggio;

    for (const [nome, strato] of vista.layers) {
        for (const oggetto of strato.objects) {
            if (!oggetto.visible || !oggetto.parent) continue;

            const attributi = oggetto.geometry?.attributes;
            const posizione = attributi?.position;

            if (!posizione || posizione.itemSize !== 2) continue;
            // I blocchi ripetuti hanno coordinate locali: quello che si vede a
            // schermo non sta dove dice il buffer.
            if (attributi.instanceTransform || attributi.instanceTransform0) continue;

            const p = posizione.array;
            const indici = oggetto.geometry.index?.array ?? null;

            if (oggetto.isMesh) {
                const quanti = indici ? indici.length : posizione.count;

                for (let i = 0; i + 2 < quanti; i += 3) {
                    const [a, b, c] = indici
                        ? [indici[i] * 2, indici[i + 1] * 2, indici[i + 2] * 2]
                        : [i * 2, (i + 1) * 2, (i + 2) * 2];

                    if (dentroTriangolo(punto, p[a], p[a + 1], p[b], p[b + 1], p[c], p[c + 1])) {
                        return nome;
                    }
                }

                continue;
            }

            const quanti = indici ? indici.length : posizione.count;

            for (let i = 0; i + 1 < quanti; i += 2) {
                const [a, b] = indici ? [indici[i] * 2, indici[i + 1] * 2] : [i * 2, (i + 1) * 2];
                const d = distanzaDaSegmento(punto, p[a], p[a + 1], p[b], p[b + 1]);

                if (d <= minima) {
                    minima = d;
                    migliore = nome;
                }
            }
        }
    }

    return migliore;
}

/** Distanza al quadrato da un segmento: la radice non serve per confrontare. */
function distanzaDaSegmento(p, x1, y1, x2, y2) {
    const dx = x2 - x1;
    const dy = y2 - y1;
    const lunghezza = dx * dx + dy * dy;

    let t = lunghezza > 0 ? ((p.x - x1) * dx + (p.y - y1) * dy) / lunghezza : 0;
    t = Math.max(0, Math.min(1, t));

    const sx = p.x - (x1 + t * dx);
    const sy = p.y - (y1 + t * dy);

    return sx * sx + sy * sy;
}

function dentroTriangolo(p, x1, y1, x2, y2, x3, y3) {
    const segno = (ax, ay, bx, by, cx, cy) => (ax - cx) * (by - cy) - (bx - cx) * (ay - cy);

    const a = segno(p.x, p.y, x1, y1, x2, y2);
    const b = segno(p.x, p.y, x2, y2, x3, y3);
    const c = segno(p.x, p.y, x3, y3, x1, y1);

    return !((a < 0 || b < 0 || c < 0) && (a > 0 || b > 0 || c > 0));
}

function spegniQuelloToccato(punto) {
    // Dodici pixel, come l'aggancio del metro: un dito su un tablet non è
    // preciso, e chiedere di centrare una linea spessa un pixel vorrebbe dire
    // farla sbagliare quasi sempre.
    const nome = livelloSotto(punto, unitaPerPixel() * 12);

    if (!nome) {
        spentoDiRecente.value = { nome: null };

        return;
    }

    const livello = livelli.value.find((l) => l.nome === nome);

    if (!livello) return;

    livello.acceso = false;
    applica(livello);
    vista.Render();

    // Toccare la cosa sbagliata è facile: senza un modo immediato di tornare
    // indietro tocca ritrovare la riga giusta in un elenco di cinquanta.
    spentoDiRecente.value = { nome };
}

function riaccendiUltimo() {
    const livello = livelli.value.find((l) => l.nome === spentoDiRecente.value?.nome);

    if (livello) {
        livello.acceso = true;
        applica(livello);
        vista.Render();
    }

    spentoDiRecente.value = null;
}

// --- Appunti a mano: i lucidi -------------------------------------------

/**
 * Il lucido è il foglio trasparente che si posa sopra una tavola per segnarci
 * sopra senza toccarla, ed è alla lettera quello che succede qui: i tratti
 * stanno in un livello SVG sopra la tela, il DXF non viene mai modificato.
 *
 * Ci sono due tipi di foglio, e quello che cambia è dove finiscono i tratti.
 *
 * Il foglio **di sessione** è quello su cui si comincia a scrivere. Per chi
 * può scrivere sul cantiere **si salva da solo** sulla tavola poco dopo il
 * primo tratto, col nome della data, e da lì è un foglio salvato come gli
 * altri, che si rinomina quando si vuole: prima restava nel browser finché
 * qualcuno non si ricordava di dargli un nome, e chiudendo la scheda se ne
 * andava. Per chi ha la sola lettura resta nel browser, e se ne va chiudendo la
 * scheda: sul cantiere non può scrivere, ma l'appunto per capire — «questi due
 * muri, non quelli» — lo prende lo stesso.
 *
 * I fogli **salvati** stanno sul disegno con un nome e una firma, e li vede
 * chiunque apra la tavola: sono quelli che si lasciano agli altri.
 *
 * In tutti e due i casi si esportano, ed è il punto: un appunto che non si può
 * portare fuori di qui è un appunto che va riscritto in una mail.
 */
const CHIAVE_SESSIONE = 'sessione';

/**
 * Lo stato di salvataggio di un foglio, pulito.
 *
 * `modifiche` conta i cambiamenti fatti qui, `confermate` fin dove il server
 * ha detto di averli: finché sono diversi il foglio è `sporco`. Il contatore e
 * non un sì/no perché si continua a scrivere mentre il salvataggio viaggia, e
 * quei tratti nuovi non devono risultare salvati quando torna la risposta.
 */
const STATO_PULITO = { sporco: false, modifiche: 0, confermate: 0, inViaggio: false, errore: false };

const COLORI = COLORI_APPUNTI;

/**
 * Lo spessore si sceglie in pixel, cioè in quello che si vede mentre si scrive,
 * ma si conserva in unità del disegno: così il tratto resta all'inchiostro
 * quello che era rispetto al disegno, e ingrandendo cresce con lui invece di
 * restare un capello. È l'inchiostro su un foglio vero, non un pennarello che
 * si ridimensiona da solo.
 */
const SPESSORI = [2, 4, 9];

const colore = ref(COLORI[0].valore);
const spessore = ref(4);

/**
 * La grandezza dei caratteri, come lo spessore: si sceglie in pixel di
 * adesso e si conserva in unità del disegno, così il testo cresce con la
 * tavola e resta accanto alla cosa che nomina.
 */
const GRANDEZZE = [
    { nome: 'piccolo', valore: 14 },
    { nome: 'medio', valore: 20 },
    { nome: 'grande', valore: 30 },
];
const grandezza = ref(20);

/**
 * I fogli di questa tavola: il primo è sempre quello di sessione.
 *
 * I tratti stanno in **coordinate del visualizzatore**, quelle traslate vicino
 * allo zero: sono le stesse in cui lavorano il metro e la camera, e tenerle qui
 * evita di riconvertire migliaia di punti a ogni spostamento. L'origine si
 * riaggiunge solo quando il foglio esce di qui — verso il server o verso la
 * sessione — perché fuori valgono le coordinate del CAD, come per le
 * inquadrature.
 */
const fogli = ref([]);
const foglioAttivo = ref(CHIAVE_SESSIONE);
/**
 * Il tratto che si sta tirando adesso, già pronto da disegnare.
 *
 * Contiene il **tracciato** e non i punti, e cambia una volta per fotogramma e
 * non a ogni campione. Uno stilo ne manda anche duecento al secondo: rifare a
 * ognuno la stringa del tracciato — che è lunga quanto il tratto — costa il
 * quadrato dei punti, e su una riga lunga la mano comincia a scattare proprio
 * mentre si scrive. I punti veri stanno in `puntiVivi`, che non è reattivo.
 */
const tratto = ref(null);

/** I campioni del tratto in corso, in coordinate del visualizzatore. */
let puntiVivi = null;
let coloreVivo = null;
let spessoreVivo = 0;
let fotogrammaChiesto = 0;

/**
 * La quota che si sta tirando (`quotaTirata`, già un segno intero) e il gesto
 * che la tira. Stanno qui e non con le funzioni delle quote perché
 * `fermaTrattoVivo` le azzera, e la si chiama anche prima che si arrivi là.
 */
const quotaTirata = ref(null);
let gestoQuota = null;

/**
 * Il rettangolo che si sta tirando attorno a un piano (vedi `zonaGiu`): due
 * angoli in coordinate della scena. Sta qui per la stessa ragione.
 */
const zonaTirata = ref(null);
let gestoZona = null;
/** La misura che si sta scrivendo: `{ foglio, originale, elemento, testo }`, o null. */
const scritturaQuota = ref(null);
const campoQuota = ref(null);
const salvataggio = ref('');
const esportando = ref(false);
const esportandoDxf = ref(false);
const condividendo = ref(false);
/**
 * Il messaggio della condivisione, mostrato **nella barra**.
 *
 * Quello del pannello non basta: sul telefono il pannello dei livelli è quasi
 * sempre chiuso, ed è proprio lì che la condivisione si usa. Si spegne da solo,
 * perché è la cronaca di un gesto e non uno stato.
 */
const annuncio = ref('');

/**
 * Il foglio della condivisione: `null` quando è chiuso.
 *
 * Dentro ci sta **l'immagine composta nel momento in cui si è premuto il
 * pulsante**, non quella di quando si scegliera: la finestra copre la tavola, e
 * ricomporla dopo vorrebbe dire consegnare qualcosa che l'utente non ha più
 * davanti agli occhi. Per questo il foglio la fa anche vedere.
 *
 * `{ immagine, nome, conApp, passo: 'scelta' | 'da-fare' | 'link', compito, statoLink, link, salvando, errore }`
 */
const condivisione = ref(null);

/** Le persone dell'organizzazione: servono solo a chi apre «crea una cosa da fare». */
const utenti = ref([]);

/**
 * Chi scrive, mentre la penna è in mano: il **dito** o lo **stilo**.
 *
 * Sono due modi di stare davanti a una tavola, e su un tablet cambia tutto.
 *
 * Col *dito* scrive qualunque cosa tocchi lo schermo, e per spostarsi si posa
 * la penna: è l'unico modo possibile su un tablet che uno stilo non ce l'ha, e
 * su un portatile col mouse è quello giusto.
 *
 * Con lo *stilo* scrive solo lui, e **il dito non fa più niente**: né segni né
 * spostamenti. Serve a chi appoggia la mano sullo schermo mentre scrive, che è
 * il modo normale di scrivere: il palmo è un dito come un altro per il browser,
 * e senza questa modalità lascia sgorbi. Il tablet dovrebbe scartarlo da sé
 * quando la penna è vicina, ma con le penne compatibili spesso non lo fa.
 *
 * Per spostarsi si usano **due dita**, che nessuno appoggia per sbaglio e che
 * spostano e ingrandiscono insieme; oppure si posa la penna, come nell'altra
 * modalità.
 *
 * Non c'è un'impostazione da trovare: **la prima volta che tocca lo stilo** si
 * passa da soli in questa modalità, perché in quel momento si sa per certo che
 * uno stilo c'è. Il pulsante nella barra dice in quale delle due si è e
 * permette di tornare indietro, che serve a chi lo stilo lo appoggia e continua
 * col dito.
 */
const mano = ref('dito');

/**
 * Questo schermo ha uno stilo? Lo si sa solo quando ne arriva uno.
 *
 * Il pulsante che sceglie chi scrive compare **solo da allora**, e finché non
 * compare scrive tutto quello che tocca. Serve a non restare piantati: su un
 * tablet che uno stilo non ce l'ha — o che ce l'ha capacitivo, di quelli che il
 * browser chiama «dito» come un dito qualsiasi — la modalità stilo sarebbe una
 * penna che non scrive e basta, senza dire perché.
 *
 * Vale anche da diagnosi, ed è il modo più diretto: se il pulsante non compare
 * mai, quello stilo il browser lo sta annunciando come un dito.
 */
const stiloVisto = ref(false);

/** Una scelta fatta a mano non si tocca più: vedi `scegliMano`. */
let manoScelta = false;
let premuto = false;

/**
 * Il puntatore che sta scrivendo, e dove si trova: serve a restituirlo al
 * visualizzatore se diventa metà di un pizzico. Vedi `penGiu`.
 */
let chiScrive = null;
/**
 * La sessione mandata al disegno, finché non torna: il nome, quanti tratti ha
 * il foglio mandato, e quanti di questi venivano dalla sessione. Quelli scritti
 * dopo, mentre il salvataggio viaggiava, non vanno persi: vedi `componiFogli`.
 */
let promessoAlDisegno = null;

/** L'ora dell'ultimo salvataggio riuscito, per l'etichetta in barra. */
const ultimoSalvataggio = ref(null);

const conInchiostro = computed(() => ['penna', 'gomma', 'testo', 'quota'].includes(strumento.value));

/** Si sta per tirare il rettangolo attorno a un piano, dal pannello dei punti comuni. */
const riquadrando = computed(() => strumento.value === 'comune' && props.puntiComuni?.daSegnare === 'riquadro');

/** Il trascinamento è dello strumento in mano, e non deve spostare la tavola. */
const trascinaStrumento = computed(() => conInchiostro.value || riquadrando.value);

/** Gli strumenti della barra degli appunti, nell'ordine in cui ci stanno. */
const STRUMENTI_APPUNTI = [
    { chiave: 'penna', icona: '✏️', nome: 'Penna', titolo: 'Scrivi a mano sopra il disegno' },
    { chiave: 'testo', icona: '🔤', nome: 'Testo', titolo: 'Tocca dove scrivere un testo battuto, o un testo per correggerlo' },
    { chiave: 'quota', icona: '↔', nome: 'Quota', titolo: 'Tira una linea da un punto a un altro e scrivi la misura; tocca una quota per correggerla' },
    { chiave: 'gomma', icona: '🧽', nome: 'Gomma', titolo: 'Tocca un tratto, un testo o una quota per toglierlo' },
];

/**
 * «Appunti» apre la barra con la penna in mano e la chiude con qualunque
 * strumento degli appunti si abbia in mano: chi lo tocca di nuovo vuole
 * smettere di scrivere, non tornare alla penna.
 */
function commutaAppunti() {
    prendi(conInchiostro.value ? strumento.value : 'penna');
}

/**
 * Nella barra degli appunti toccare lo strumento che si ha già in mano non lo
 * posa: la barra se ne andrebbe con lui, e si chiude solo da «Appunti».
 */
function scegliStrumentoAppunti(quale) {
    if (strumento.value !== quale) prendi(quale);
}
const foglioCorrente = computed(() => fogli.value.find((f) => f.chiave === foglioAttivo.value) ?? null);
const conAppunti = computed(() => fogli.value.some((f) => f.visibile && f.tratti.length));

/**
 * Rifà l'elenco dei fogli dopo che la tavola si è aperta.
 *
 * Si chiama a disegno caricato e non prima: la conversione delle coordinate ha
 * bisogno dell'origine, che esiste solo quando la geometria è in scena.
 */
function componiFogli() {
    const origine = vista?.GetOrigin();

    if (!origine) return;

    const visibili = new Map(fogli.value.map((f) => [f.chiave, f.visibile]));
    const eraSessione = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE);

    // L'elenco arriva dal server: qualunque «salvo…» in attesa ha avuto
    // risposta, e lasciarlo scritto farebbe credere a un salvataggio fermo.
    salvataggio.value = '';

    const salvati = (props.disegno.lucidi ?? []).map((l) => ({
        chiave: `salvato:${l.id}`,
        id: l.id,
        nome: l.nome,
        scrittoDa: l.scritto_da ?? null,
        quando: l.updated_at ?? l.created_at ?? null,
        tratti: (l.tratti ?? []).map((t) => versoLocale(t, origine)),
        // Un foglio salvato parte spento: aprendo una tavola si vuole la
        // tavola. Chi cerca gli appunti li accende, e sono lì con un nome.
        // Su una pagina per appunti è il contrario: la tavola *sono* gli
        // appunti, e aprirla per trovarla bianca sembrerebbe averli persi.
        visibile: visibili.get(`salvato:${l.id}`) ?? eFoglio.value,
        ...STATO_PULITO,
    }));

    // I segni che il server ha già: quello che non c'è è scritto qui, ed è
    // quello che si salva su un foglio nuovo se questo lo ha preso un altro
    // (vedi `spostaSuFoglioNuovo`).
    for (const foglio of salvati) foglio.base = markRaw(new Set(foglio.tratti));

    // Le modifiche non ancora salvate non si buttano via perché l'elenco è
    // tornato dal server: torna anche quando si salva *un altro* foglio, e
    // prima un foglio ritoccato perdeva i suoi tratti nuovi così, in silenzio.
    // Si tiene la copia locale finché ha qualcosa che il server non ha
    // confermato — vedi `inviaFoglio`.
    const prima = new Map(fogli.value.filter((f) => f.id).map((f) => [f.id, f]));

    for (const foglio of salvati) {
        const vecchio = prima.get(foglio.id);

        if (!vecchio) continue;

        foglio.modifiche = vecchio.modifiche;
        foglio.confermate = vecchio.confermate;
        foglio.inViaggio = vecchio.inViaggio;
        foglio.errore = vecchio.errore;

        if (vecchio.sporco) {
            foglio.tratti = vecchio.tratti;
            foglio.base = vecchio.base;
            foglio.sporco = true;
        }
    }

    // Da un link gli appunti sono quelli che chi l'ha mandato aveva accesi, e
    // si vedono tutti: sono parte di quello che ha voluto far vedere. Niente
    // foglio di sessione — chi guarda da un link non scrive.
    if (props.condiviso) {
        fogli.value = salvati.map((f) => ({ ...f, visibile: true }));
        foglioAttivo.value = null;

        return;
    }

    // Il foglio di sessione appena salvato sul disegno si svuota: adesso quei
    // tratti hanno un nome e una firma, e lasciarli anche qui li farebbe vedere
    // due volte, uno sopra l'altro. Si aspetta però che sia il server a
    // confermarlo — se il salvataggio fallisce, gli appunti sono ancora lì.
    //
    // Il nome da solo non basta a riconoscerlo: aggiungendo a un foglio che
    // c'era già, il nome è lo stesso di prima, e un elenco tornato per altri
    // motivi (o un salvataggio fallito) svuoterebbe la sessione per niente.
    // Il numero di tratti dice che è proprio la versione appena mandata.
    const arrivato = promessoAlDisegno && salvati.find((s) => s.nome === promessoAlDisegno.nome
        && s.tratti.length === promessoAlDisegno.tratti);

    if (arrivato && eraSessione) {
        // I tratti scritti sulla sessione mentre il salvataggio viaggiava sono
        // il seguito dello stesso foglio: ci vanno in coda, da salvare.
        const avanzati = eraSessione.tratti.slice(promessoAlDisegno.daSessione ?? eraSessione.tratti.length);
        const storiaSessione = storiaDi(eraSessione);
        const primaDellaSessione = promessoAlDisegno.tratti - (promessoAlDisegno.daSessione ?? 0);

        delete storia.value[CHIAVE_SESSIONE];
        promessoAlDisegno = null;
        eraSessione.tratti = [];
        eraSessione.errore = false;
        ricordaSessione(eraSessione);
        arrivato.visibile = true;
        if (foglioAttivo.value === CHIAVE_SESSIONE) foglioAttivo.value = arrivato.chiave;

        if (avanzati.length) {
            arrivato.tratti = [...arrivato.tratti, ...avanzati];
            arrivato.sporco = true;
            arrivato.modifiche++;
            programmaAutosalvataggio();
        }

        passaStoria(storiaSessione, arrivato, primaDellaSessione);
    }

    fogli.value = [
        {
            chiave: CHIAVE_SESSIONE,
            id: null,
            // Per chi scrive non è una sessione: è il foglio che sta per
            // nascere, e fra pochi secondi avrà il nome della data.
            nome: auth.canWrite ? 'Foglio nuovo' : 'Questa sessione',
            scrittoDa: null,
            quando: null,
            tratti: eraSessione ? eraSessione.tratti : riprendiSessione(origine),
            visibile: visibili.get(CHIAVE_SESSIONE) ?? true,
            ...STATO_PULITO,
            // Il foglio si rifà a ogni elenco che torna, anche mentre la
            // sessione sta andando sul disegno: lo stato del viaggio resta.
            inViaggio: eraSessione?.inViaggio ?? false,
            errore: eraSessione?.errore ?? false,
        },
        ...salvati,
    ];

    if (!fogli.value.some((f) => f.chiave === foglioAttivo.value)) {
        foglioAttivo.value = CHIAVE_SESSIONE;
    }
}

// Salvare un foglio, rinominarlo o cancellarlo passa dal padre come per gruppi
// e inquadrature: qui si disegna, di parlare con il server se ne occupa la
// pagina. Quando l'elenco torna indietro i fogli si rifanno da capo.
watch(() => props.disegno.lucidi, componiFogli);

/** Da coordinate del disegno a quelle del visualizzatore, che sono traslate. */
function versoLocale(tratto, origine) {
    if (tratto.tipo === 'testo') return { ...tratto, x: tratto.x - origine.x, y: tratto.y - origine.y };

    const punti = new Array(tratto.punti.length);

    for (let i = 0; i < tratto.punti.length; i += 2) {
        punti[i] = tratto.punti[i] - origine.x;
        punti[i + 1] = tratto.punti[i + 1] - origine.y;
    }

    // Una quota si porta dietro la scritta: misura e grandezza.
    if (tratto.tipo === 'quota') return { ...tratto, punti };

    return { colore: tratto.colore, spessore: tratto.spessore, punti };
}

/** E ritorno: fuori di qui valgono le coordinate del CAD. */
function versoAssoluto(tratto, origine) {
    if (tratto.tipo === 'testo') return { ...tratto, x: tratto.x + origine.x, y: tratto.y + origine.y };

    const punti = new Array(tratto.punti.length);

    for (let i = 0; i < tratto.punti.length; i += 2) {
        punti[i] = tratto.punti[i] + origine.x;
        punti[i + 1] = tratto.punti[i + 1] + origine.y;
    }

    if (tratto.tipo === 'quota') return { ...tratto, punti };

    return { colore: tratto.colore, spessore: tratto.spessore, punti };
}

/**
 * La matrice che porta i tratti dal disegno allo schermo.
 *
 * I punti si scrivono nell'SVG una volta sola, in coordinate del disegno, e a
 * spostarli ci pensa una trasformazione sola sul gruppo: proiettare a mano
 * decine di migliaia di punti a ogni trascinamento farebbe scattare la mano.
 *
 * Si ricava proiettando l'origine e i due versori invece che leggendo la
 * camera: la rotellina cambia lo zoom senza toccare i bordi, e un conto fatto
 * sui bordi sbaglierebbe appena si ingrandisce. Vale anche per lo spessore, che
 * essendo in unità del disegno viene scalato dalla stessa matrice.
 */
const trasformazione = computed(() => {
    inquadratura.value;

    if (!vista?.HasRenderer()) return null;

    const o = versoSchermo({ x: 0, y: 0 });
    const ux = versoSchermo({ x: 1, y: 0 });
    const uy = versoSchermo({ x: 0, y: 1 });

    return `matrix(${ux.x - o.x} ${ux.y - o.y} ${uy.x - o.x} ${uy.y - o.y} ${o.x} ${o.y})`;
});

/**
 * I tratti da disegnare: quelli dei fogli accesi.
 *
 * Il tracciato si compone qui e non nel template perché cambia solo quando
 * cambiano i tratti — non quando ci si sposta sul disegno, che è la cosa che
 * succede in continuazione. Quello **in corso** sta fuori da questo elenco, e
 * si disegna per conto suo: cambia a ogni fotogramma, e rifare per lui anche
 * tutti gli altri sarebbe lavoro buttato proprio mentre la mano si muove.
 */
const trattiVisibili = computed(() => {
    const elenco = [];

    for (const foglio of fogli.value) {
        if (!foglio.visibile) continue;

        foglio.tratti.forEach((t, i) => {
            // Testi e quote si disegnano in pixel dello schermo, a parte.
            if (t.tipo === 'testo' || t.tipo === 'quota') return;

            elenco.push({
                chiave: `${foglio.chiave}:${i}`,
                colore: t.colore,
                spessore: t.spessore,
                tracciato: tracciato(t.punti),
            });
        });
    }

    return elenco;
});

/**
 * Butta via i punti che non cambiano la forma del tratto (Ramer-Douglas-Peucker).
 *
 * Durante il tratto si raccoglie tutto quello che la penna manda, perché è lì
 * che si decide se la curva sarà una curva; ma conservare tutto vorrebbe dire
 * fogli da megabyte per una freccia. Alla fine del tratto si tiene solo quello
 * che sposta la linea più di mezzo pixel: la forma resta identica e i punti
 * diventano una frazione.
 *
 * Iterativo e non ricorsivo: un tratto lungo sono decine di migliaia di punti,
 * e la ricorsione su quelli è un modo di far esplodere la pila.
 */
function semplifica(p, tolleranza) {
    const quanti = p.length / 2;

    if (quanti < 3) return p.slice();

    const tenere = new Uint8Array(quanti);

    tenere[0] = 1;
    tenere[quanti - 1] = 1;

    const pila = [[0, quanti - 1]];
    const soglia = tolleranza * tolleranza;

    while (pila.length) {
        const [da, a] = pila.pop();

        if (a - da < 2) continue;

        const x1 = p[da * 2];
        const y1 = p[da * 2 + 1];
        const dx = p[a * 2] - x1;
        const dy = p[a * 2 + 1] - y1;
        const lunghezza = dx * dx + dy * dy;

        let peggiore = -1;
        let massima = soglia;

        for (let i = da + 1; i < a; i++) {
            const px = p[i * 2] - x1;
            const py = p[i * 2 + 1] - y1;
            // Distanza dal segmento, al quadrato: la radice non serve a
            // confrontare, e su decine di migliaia di punti si sente.
            const t = lunghezza > 0 ? Math.max(0, Math.min(1, (px * dx + py * dy) / lunghezza)) : 0;
            const sx = px - t * dx;
            const sy = py - t * dy;
            const d = sx * sx + sy * sy;

            if (d > massima) {
                massima = d;
                peggiore = i;
            }
        }

        if (peggiore < 0) continue;

        tenere[peggiore] = 1;
        pila.push([da, peggiore], [peggiore, a]);
    }

    const rimasti = [];

    for (let i = 0; i < quanti; i++) {
        if (tenere[i]) rimasti.push(p[i * 2], p[i * 2 + 1]);
    }

    return rimasti;
}

// --- Appunti: la mano che scrive ----------------------------------------

/**
 * La penna intercetta il gesto **in cattura**, prima che arrivi alla tela.
 *
 * Il visualizzatore ascolta la tela e sul trascinamento sposta il disegno:
 * senza fermare l'evento qui sopra, ogni tratto si porterebbe via anche
 * l'inquadratura. Fermarlo in cattura è l'unico modo di avere la precedenza su
 * una libreria che non espone un interruttore per i suoi comandi.
 *
 * Restano invece intatti la rotellina e il pizzico a due dita, che non passano
 * di qui: con la penna in mano ci si può ancora ingrandire. Per spostarsi si
 * posa la penna, e la barra lo dice.
 */
function penGiu(e) {
    if (e.pointerType === 'pen') {
        stiloVisto.value = true;
        ultimaPenna = performance.now();
    }
    // Il metro sceglie il suo modo da qui: vedi `tipoPuntatore`. Il dito che
    // arriva con la penna in mano è il palmo, e il modo non lo cambia.
    if (e.pointerType && !(e.pointerType === 'touch' && pennaInUso())) tipoPuntatore.value = e.pointerType;

    if (!trascinaStrumento.value || !vista?.HasRenderer() || caricamento.value) return;

    // Col tasto destro non scrive nessuno, e sul destro sta il menù del browser.
    if (e.button > 0) return;

    if (e.pointerType === 'pen') {
        // **Lo stilo ha la precedenza su tutto quello che c'è già appoggiato.**
        // Chi scrive su un tablet posa il palmo prima della punta, e il palmo è
        // un dito come un altro: contandolo come primo puntatore, lo stilo
        // arrivava per secondo e veniva scambiato per un pizzico: non scriveva,
        // e non faceva nemmeno scattare la modalità. Sembrava che lo stilo non
        // venisse riconosciuto, e in effetti non veniva guardato.
        //
        // Quello che il palmo aveva cominciato si butta: è l'unico modo di
        // rifiutarlo che non richieda di indovinare quale dei due è il palmo.
        fermaTrattoVivo();
        premuto = false;

        // La modalità scatta da sola una volta sola. Se la scelta l'ha fatta
        // una persona, appoggiare la penna non deve disfarla.
        if (mano.value === 'dito' && !manoScelta) cambiaMano('stilo');
    } else if (premuto) {
        // Un secondo dito mentre si scrive è un pizzico, non un tratto: quello
        // appena cominciato si butta — resterebbe uno sgorbio a ogni
        // ingrandimento — e l'evento prosegue verso il visualizzatore.
        fermaTrattoVivo();
        premuto = false;

        // Il primo dito però il visualizzatore non l'ha mai visto: l'ha
        // fermato la penna. dxf-viewer non se ne accorge, perché il pizzico lo
        // legge dagli eventi touch; il motore dei PDF lo legge dai puntatori e
        // senza il primo vedeva un dito solo — su un tablet, con la penna in
        // mano, due dita non spostavano e non ingrandivano. Glielo si
        // restituisce adesso, prima che arrivi il secondo.
        if (chiScrive) vista?.RestituisciDito?.(chiScrive);
        chiScrive = null;

        return;
    }

    // In modalità stilo tutto il resto — dito, mouse — torna al
    // visualizzatore: non si ferma l'evento e la tavola si sposta come sempre.
    if (!scriveQuesto(e)) return;

    // Il foglio sta arrivando dal server, com'è adesso: scriverci sopra la
    // copia di prima vorrebbe dire salvarla al posto di quella vera. È questione
    // di un attimo, ma il tocco non deve né scrivere né spostare la tavola.
    if (presaInArrivo()) {
        e.stopPropagation();
        e.preventDefault();
        annuncia('Un attimo: prendo il foglio…');

        return;
    }

    // Fermare l'evento qui, prima che arrivi alla tela, è quello che impedisce
    // al trascinamento di portarsi via anche l'inquadratura.
    e.stopPropagation();
    e.preventDefault();
    premuto = true;
    chiScrive = { pointerId: e.pointerId, pointerType: e.pointerType, clientX: e.clientX, clientY: e.clientY };

    // Il dito che esce dalla tela mentre scrive deve continuare a essere
    // seguito: senza, il tratto resterebbe aperto e il rilascio non arriverebbe
    // mai. Gli eventi catturati passano comunque di qui, che è un antenato.
    e.target?.setPointerCapture?.(e.pointerId);

    if (riquadrando.value) {
        zonaGiu(e);

        return;
    }

    if (strumento.value === 'testo') {
        testoGiu(e);

        return;
    }

    if (strumento.value === 'quota') {
        quotaGiu(e);

        return;
    }

    const punto = puntoDaEvento(e);

    if (strumento.value === 'gomma') {
        gommaHaTolto = false;
        cancellaSotto(punto);

        return;
    }

    coloreVivo = colore.value;
    // In unità del disegno: quello che si sceglie sono pixel di adesso.
    spessoreVivo = spessore.value * unitaPerPixel();
    puntiVivi = [punto.x, punto.y];

    disegnaTrattoVivo();
}

function penMuovi(e) {
    // Uno stilo attivo si fa sentire anche mentre sta a mezz'aria: basta questo
    // per sapere che c'è, prima ancora che tocchi.
    if (e.pointerType === 'pen') {
        stiloVisto.value = true;
        ultimaPenna = performance.now();
    }
    // Il dito si muove solo dopo essersi appoggiato, e l'ha già detto penGiu;
    // il mouse e la penna si fanno vedere anche sospesi, prima di toccare.
    if (e.pointerType === 'pen' || e.pointerType === 'mouse') tipoPuntatore.value = e.pointerType;

    if (!trascinaStrumento.value || !premuto || !vista || !scriveQuesto(e)) return;

    e.stopPropagation();

    if (chiScrive?.pointerId === e.pointerId) {
        chiScrive.clientX = e.clientX;
        chiScrive.clientY = e.clientY;
    }

    if (gestoZona) {
        zonaMuovi(e);

        return;
    }

    if (strumento.value === 'gomma') {
        cancellaSotto(puntoDaEvento(e));

        return;
    }

    if (strumento.value === 'testo') {
        testoMuovi(e);

        return;
    }

    if (strumento.value === 'quota') {
        quotaMuovi(e);

        return;
    }

    if (!puntiVivi) return;

    // **I campioni tenuti da parte dal browser.**
    //
    // Uno stilo manda punti molto più in fretta di quanto lo schermo disegni —
    // duecento al secondo contro sessanta — e il browser consegna un evento
    // solo per fotogramma, con dentro gli altri. Senza chiederli si butta via
    // il grosso di quello che la penna ha misurato, e una curva veloce esce
    // come una spezzata: è la differenza fra una penna che «segue» e una che
    // sembra scrivere a scatti.
    const campioni = e.getCoalescedEvents?.() ?? null;
    const passaggi = campioni?.length ? campioni : [e];

    // Solo i campioni troppo vicini per contare: qui si tiene tutto quello che
    // la mano ha fatto davvero, e a sfoltire ci pensa `semplifica` alla fine.
    const minimo = unitaPerPixel() * 0.35;

    for (const passaggio of passaggi) {
        const punto = puntoDaEvento(passaggio);
        const scarto = Math.hypot(
            punto.x - puntiVivi[puntiVivi.length - 2],
            punto.y - puntiVivi[puntiVivi.length - 1],
        );

        if (scarto < minimo) continue;

        puntiVivi.push(punto.x, punto.y);
    }

    disegnaTrattoVivo();
}

/**
 * Rimanda a schermo il tratto in corso, **una volta per fotogramma**.
 *
 * Ricomporlo a ogni campione vorrebbe dire rifare una stringa lunga quanto il
 * tratto duecento volte al secondo, cioè un costo che cresce col quadrato dei
 * punti: su una riga lunga la mano comincia a scattare proprio mentre si
 * scrive. Il browser disegna comunque una volta per fotogramma, quindi tutto il
 * resto sarebbe lavoro buttato.
 */
function disegnaTrattoVivo() {
    if (fotogrammaChiesto) return;

    fotogrammaChiesto = window.requestAnimationFrame(() => {
        fotogrammaChiesto = 0;

        tratto.value = puntiVivi
            ? { colore: coloreVivo, spessore: spessoreVivo, tracciato: tracciato(puntiVivi) }
            : null;
    });
}

function fermaTrattoVivo() {
    if (fotogrammaChiesto) window.cancelAnimationFrame(fotogrammaChiesto);

    fotogrammaChiesto = 0;
    puntiVivi = null;
    tratto.value = null;
    // La quota che si stava tirando fa la stessa fine del tratto: un palmo o
    // un pizzico non la devono lasciare a metà sulla tavola.
    gestoQuota = null;
    quotaTirata.value = null;
    gestoZona = null;
    zonaTirata.value = null;
}

function penSu(e) {
    premuto = false;
    chiScrive = null;

    if (gestoZona) {
        e.stopPropagation();
        zonaSu(e);

        return;
    }

    if (gestoTesto) {
        e.stopPropagation();
        testoSu(e);

        return;
    }

    if (gestoQuota) {
        e.stopPropagation();
        quotaSu(e);

        return;
    }

    if (!puntiVivi) return;

    e.stopPropagation();

    // Mezzo pixel: sotto quello la linea non cambia forma, e i punti che
    // restano sono una frazione di quelli raccolti.
    const punti = semplifica(puntiVivi, unitaPerPixel() * 0.5);
    const colore = coloreVivo;
    const spessore = spessoreVivo;

    fermaTrattoVivo();

    // Un tocco secco resta un punto solo, e si conserva: serve a indicare una
    // cosa, ed è il gesto più naturale che ci sia sopra un disegno.
    aggiungiTratto({ colore, spessore, punti });
}

/** Il dito esce dalla finestra: il tratto si chiude dov'è arrivato. */
function penFuori(e) {
    // Un dito che il browser si è ripreso non arriverà mai al rilascio: senza
    // toglierlo da qui, il metro crederebbe per sempre di essere in un pizzico.
    appoggiati.delete(e.pointerId);
    inizioGesto.delete(e.pointerId);
    if (appoggiati.size === 0) gestoMultiplo = false;

    // Un rettangolo interrotto a metà non è quello che si voleva: si ritira.
    if (gestoZona) fermaTrattoVivo();

    if (premuto) penSu(e);
}

/**
 * Questo gesto scrive, o è del visualizzatore?
 *
 * In modalità stilo scrive solo lo stilo — dito e mouse spostano; col dito
 * scrive qualunque cosa, perché è l'unica che c'è.
 */
function scriveQuesto(e) {
    // Il rettangolo attorno a un piano non è scrittura: lo tira anche il mouse
    // in modalità stilo. Solo il palmo di chi ha la penna in mano resta fuori.
    if (riquadrando.value) return e.pointerType !== 'touch' || !pennaInUso();

    // `stiloVisto` è la rete: se su questo schermo uno stilo non si è mai visto,
    // la modalità stilo non può valere, o non scriverebbe più niente.
    return mano.value === 'stilo' && stiloVisto.value ? e.pointerType === 'pen' : true;
}

/** La scelta fatta col pulsante, che da lì in poi non si cambia da sola. */
function scegliMano(quale) {
    manoScelta = true;
    cambiaMano(quale);
}

function cambiaMano(quale) {
    mano.value = quale;
    // Un tratto in corso non sopravvive al cambio: cambiando chi scrive
    // cambierebbe a metà anche chi lo sta tirando.
    fermaTrattoVivo();
    premuto = false;
    comandiDelVisualizzatore();
}

/**
 * Toglie o restituisce al visualizzatore il gesto a un dito.
 *
 * Serve perché il dito **non passa dagli eventi puntatore**: la libreria lo
 * gestisce con `touchstart`/`touchmove` a parte — `onPointerDown` per il tocco
 * ha un `// TODO touch` e non fa niente — e fermare il puntatore in cattura non
 * ferma quelli. Il risultato, prima di questa riga, era che col dito la penna
 * scriveva *e* la tavola si spostava insieme.
 *
 * Invece di rincorrere anche gli eventi touch si toglie il comando alla
 * libreria: `touches.ONE` con un valore che i suoi `switch` non riconoscono
 * cade nel ramo predefinito, che è «non fare niente». Spegnere i comandi in
 * blocco (`controls.enabled = false`) avrebbe portato via anche la rotella e il
 * pizzico a due dita, che sono proprio i gesti che servono mentre si annota.
 *
 * Il mouse e lo stilo invece passano dagli eventi puntatore, e per loro basta
 * fermare il gesto in cattura: vedi `penGiu`.
 *
 * Va rimesso a ogni caricamento, perché la libreria ricostruisce i comandi
 * insieme alla scena.
 */
function comandiDelVisualizzatore() {
    const comandi = vista?.controls;

    if (!comandi?.touches) return;

    // **In tutte e due le modalità**, non solo quando scrive il dito.
    //
    // Il primo tentativo restituiva il dito al visualizzatore in modalità
    // stilo, perché sembrava il bello della cosa: la penna in una mano, l'altra
    // che sposta il foglio. Ma per il browser il **palmo appoggiato è un dito**
    // come un altro, e la mano di chi scrive sta sullo schermo per tutto il
    // tempo: il risultato era la tavola che scivolava via mentre si scriveva.
    //
    // Restano le due dita, che nessuno appoggia per sbaglio e che spostano e
    // ingrandiscono insieme: è il gesto giusto per riquadrare mentre si annota.
    comandi.touches.ONE = trascinaStrumento.value ? null : three.TOUCH.PAN;
}

function puntoDaEvento(e) {
    const t = vista.GetCanvas();
    const rettangolo = t.getBoundingClientRect();

    return versoDisegno(e.clientX - rettangolo.left, e.clientY - rettangolo.top);
}

function aggiungiTratto(nuovo) {
    const foglio = foglioCorrente.value;

    if (!foglio) return;

    modifica(foglio, () => foglio.tratti.push(nuovo));
    segnaCambiato(foglio);
}

/**
 * La gomma toglie il tratto intero, non il pezzo che sta sotto il dito.
 *
 * Cancellare per pezzi vorrebbe dire spezzare una polilinea in due e ricucire
 * quello che resta: tanto lavoro per una gomma che su un appunto non serve.
 * Quello che si vuole quasi sempre è togliere la freccia sbagliata, e quella se
 * ne va con un tocco.
 */
/**
 * Una passata di gomma è un gesto solo, anche se toglie cinque segni:
 * annullandola tornano tutti insieme. Si azzera a ogni dito appoggiato.
 */
let gommaHaTolto = false;

function cancellaSotto(punto) {
    const foglio = foglioCorrente.value;

    if (!foglio) return;

    // Dodici pixel, la stessa tolleranza dell'aggancio del metro: un dito su un
    // tablet non è preciso.
    const raggio = unitaPerPixel() * 12;

    for (let i = foglio.tratti.length - 1; i >= 0; i--) {
        if (vicinoAlTratto(foglio.tratti[i], punto, raggio)) {
            modifica(foglio, () => foglio.tratti.splice(i, 1), { unisci: gommaHaTolto });
            gommaHaTolto = true;
            segnaCambiato(foglio);

            return;
        }
    }
}

function vicinoAlTratto(t, punto, raggio) {
    if (t.tipo === 'testo') return dentroTesto(t, punto, raggio);

    const p = t.punti;
    // Il tratto è spesso: la tolleranza tiene conto anche di quanto è largo,
    // altrimenti un pennarello grosso si cancellerebbe solo prendendone il
    // filo di mezzo.
    const tolleranza = raggio + t.spessore / 2;

    if (p.length === 2) return Math.hypot(p[0] - punto.x, p[1] - punto.y) <= tolleranza;

    for (let i = 0; i + 3 < p.length; i += 2) {
        if (distanzaDaSegmento(punto, p[i], p[i + 1], p[i + 2], p[i + 3]) <= tolleranza) return true;
    }

    return false;
}

// --- Appunti: il testo battuto ----------------------------------------------

/**
 * Due parole battute invece che scritte a mano: «Spostare il pilastro 40 cm»
 * a dito non si legge, e chi riceve la tavola deve poterlo leggere.
 *
 * Un testo sta sul foglio insieme ai tratti, con `tipo: 'testo'`: il punto in
 * alto a sinistra del suo riquadro, la grandezza dei caratteri e la larghezza
 * in cui va a capo, tutto in unità del disegno. Come l'inchiostro cresce con
 * la tavola invece di restare della stessa grandezza a schermo: è una scritta
 * sul lucido, accanto alla cosa che nomina.
 *
 * Si tocca dove scrivere e il testo si batte nella barra sopra la tavola, che
 * va a capo con Invio; toccare un testo del foglio lo riapre. Il riquadro si
 * sposta trascinandolo e si allarga dal pallino, come sulle foto (vedi
 * `lib/riquadroTesto.js`).
 *
 * **A schermo si disegna in pixel, non dentro la matrice dei tratti.** Un
 * testo alto 0,2 unità ingrandito mille volte da una trasformazione è proprio
 * il caso in cui i browser arrotondano la grandezza dei caratteri e scrivono
 * storto; proiettare l'angolo del riquadro e scalare la grandezza costa poco,
 * perché i testi sono pochi.
 */

/** Il testo che si sta scrivendo: `{ foglio, originale, elemento, testo }`, o null. */
const scrittura = ref(null);
const campoTesto = ref(null);
let gestoTesto = null;

function schermoDaEvento(e) {
    const r = vista.GetCanvas().getBoundingClientRect();

    return { x: e.clientX - r.left, y: e.clientY - r.top };
}

function testoGiu(e) {
    const qui = schermoDaEvento(e);
    const presa = scrittura.value ? presaRiquadro(qui) : null;

    gestoTesto = {
        tipo: presa ?? 'tocco',
        schermo: qui,
        inizio: puntoDaEvento(e),
        elemento: scrittura.value?.elemento ?? null,
    };
}

function testoMuovi(e) {
    if (!gestoTesto || gestoTesto.tipo === 'tocco' || !scrittura.value) return;

    muoviRiquadro(gestoTesto, puntoDaEvento(e));
}

function testoSu(e) {
    const g = gestoTesto;

    gestoTesto = null;

    if (g.tipo !== 'tocco') {
        mettiFuocoTesto();

        return;
    }

    // Un dito che scivola non scrive: col testo in mano il trascinamento non
    // fa niente, e il testo nasce solo da un tocco.
    const qui = schermoDaEvento(e);

    if (Math.hypot(qui.x - g.schermo.x, qui.y - g.schermo.y) > 10) return;

    // Toccare fuori dal riquadro mentre si scrive conferma quello che si è
    // scritto: è il gesto di chi passa alla cosa dopo.
    if (scrittura.value) {
        confermaTesto();

        return;
    }

    const punto = puntoDaEvento(e);
    const foglio = foglioCorrente.value;

    if (!foglio) return;

    const raggio = unitaPerPixel() * 8;

    for (let i = foglio.tratti.length - 1; i >= 0; i--) {
        const t = foglio.tratti[i];

        if (t.tipo === 'testo' && dentroTesto(t, punto, raggio)) {
            scrittura.value = { foglio: foglio.chiave, originale: t, elemento: { ...t }, testo: t.testo };
            mettiFuocoTesto();

            return;
        }
    }

    scrittura.value = { foglio: foglio.chiave, originale: null, elemento: nuovoTesto(punto), testo: '' };
    mettiFuocoTesto();
}

/**
 * Un testo nuovo nel punto toccato. Sulla tavola un bordo vero non c'è, e il
 * riquadro nasce largo una ventina di caratteri, o fino al bordo dello schermo
 * se è più vicino; troppo vicino al bordo si sposta a sinistra quanto basta a
 * tenerci qualche parola.
 */
function nuovoTesto(punto) {
    const k = unitaPerPixel();
    const dimensione = grandezza.value * k;
    const bordo = versoDisegno(vista.GetCanvas().clientWidth - 12, 0).x;
    const minimo = dimensione * 8;
    const x = Math.min(punto.x, bordo - minimo);
    const larghezza = Math.max(Math.min(bordo - x, dimensione * 16), minimo);

    return { tipo: 'testo', colore: colore.value, dimensione, x, y: punto.y, larghezza };
}

/** Il punto `p` sta dentro il riquadro del testo, con un margine di `raggio`? */
function dentroTesto(t, p, raggio) {
    const r = riquadroDi(t);

    // Le y del disegno crescono verso l'alto: il riquadro scende dal suo angolo.
    return p.x >= t.x - raggio && p.x <= t.x + r.l + raggio
        && p.y <= t.y + raggio && p.y >= t.y - r.a - raggio;
}

/** Il testo che si sta scrivendo com'è adesso, per disegnarlo mentre si batte. */
const testoVivo = computed(() => (scrittura.value ? { ...scrittura.value.elemento, testo: scrittura.value.testo } : null));

/** Il riquadro del testo che si sta scrivendo, in pixel dello schermo, con il pallino. */
const riquadroVivo = computed(() => {
    inquadratura.value;

    if (!testoVivo.value || !vista?.HasRenderer()) return null;

    const t = { ...testoVivo.value, testo: testoVivo.value.testo || ' ' };
    const r = riquadroDi(t);
    const k = 1 / unitaPerPixel();
    const o = versoSchermo({ x: t.x, y: t.y });
    const a = Math.max(r.a * k, t.dimensione * k * 1.2);

    return { x: o.x, y: o.y, l: r.l * k, a, maniglia: { x: o.x + r.l * k, y: o.y + a / 2 } };
});

/** Il pallino allarga, il riquadro si trascina; fuori non si è preso niente. */
function presaRiquadro(qui) {
    const r = riquadroVivo.value;

    if (!r) return null;

    if (Math.hypot(qui.x - r.maniglia.x, qui.y - r.maniglia.y) <= 18) return 'allarga';
    if (qui.x >= r.x - 4 && qui.x <= r.x + r.l + 4 && qui.y >= r.y - 4 && qui.y <= r.y + r.a + 4) return 'trascina';

    return null;
}

function muoviRiquadro(g, p) {
    const el = g.elemento;
    const s = scrittura.value;

    if (g.tipo === 'allarga') {
        s.elemento = { ...s.elemento, larghezza: Math.max(p.x - el.x, el.dimensione * LARGHEZZA_MINIMA) };
    } else {
        s.elemento = { ...s.elemento, x: el.x + p.x - g.inizio.x, y: el.y + p.y - g.inizio.y };
    }
}

/** È il testo che si sta correggendo? Allora a schermo c'è già, nel suo riquadro. */
function inCorrezione(t) {
    const o = scrittura.value?.originale;

    return !!o && (t === o || (t.tipo === 'testo' && t.x === o.x && t.y === o.y && t.testo === o.testo));
}

/**
 * Il testo va sul foglio. Uno nuovo va su quello in cui si sta scrivendo
 * adesso — la sessione può essere diventata un foglio con la data mentre lo
 * si batteva; uno corretto torna al suo posto, ritrovato per contenuto perché
 * un elenco tornato dal server rifà gli oggetti.
 */
function confermaTesto() {
    const s = scrittura.value;

    if (!s) return;

    const testo = s.testo.replace(/\s+$/, '').replace(/^\n+/, '');
    const nuovo = { ...s.elemento, testo };
    const foglio = s.originale ? fogli.value.find((f) => f.chiave === s.foglio) : foglioCorrente.value;
    const indice = s.originale && foglio ? foglio.tratti.findIndex(inCorrezione) : -1;

    chiudiTesto();

    if (!foglio) return;

    if (indice < 0 && !testo) return;

    modifica(foglio, () => {
        if (indice < 0) foglio.tratti.push(nuovo);
        else if (!testo) foglio.tratti.splice(indice, 1);
        else foglio.tratti.splice(indice, 1, nuovo);
    });

    foglio.visibile = true;
    segnaCambiato(foglio);
}

function eliminaTesto() {
    if (scrittura.value?.originale) scrittura.value.testo = '';

    confermaTesto();
}

function chiudiTesto() {
    scrittura.value = null;
    gestoTesto = null;
}

function mettiFuocoTesto() {
    nextTick(() => campoTesto.value?.focus());
}

function tastoTesto(e) {
    if (e.key === 'Escape') {
        e.stopPropagation();
        chiudiTesto();
    } else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        confermaTesto();
    }
}

/** Colore e grandezza scelti mentre si scrive valgono per quel testo. */
function scegliColore(valore) {
    colore.value = valore;

    if (scrittura.value) scrittura.value.elemento = { ...scrittura.value.elemento, colore: valore };
    if (scritturaQuota.value) scritturaQuota.value.elemento = { ...scritturaQuota.value.elemento, colore: valore };
}

function scegliGrandezza(valore) {
    grandezza.value = valore;

    if (scrittura.value) {
        scrittura.value.elemento = { ...scrittura.value.elemento, dimensione: valore * unitaPerPixel() };
        mettiFuocoTesto();
    }

    if (scritturaQuota.value) {
        scritturaQuota.value.elemento = { ...scritturaQuota.value.elemento, dimensione: valore * unitaPerPixel() };
        mettiFuocoQuota();
    }
}

/** Lo spessore scelto mentre si scrive una misura vale anche per quella quota. */
function scegliSpessore(valore) {
    spessore.value = valore;

    if (scritturaQuota.value) {
        scritturaQuota.value.elemento = { ...scritturaQuota.value.elemento, spessore: valore * unitaPerPixel() };
        mettiFuocoQuota();
    }
}

// Cambiando strumento, o posando la penna, quello che si stava scrivendo resta.
watch(strumento, () => {
    if (scrittura.value) confermaTesto();
    if (scritturaQuota.value) confermaQuota();
});

/**
 * I testi dei fogli accesi, più quello che si sta scrivendo, in pixel dello
 * schermo: si rifanno a ogni spostamento della vista, e sono pochi.
 */
const testiSchermo = computed(() => {
    inquadratura.value;

    if (!vista?.HasRenderer()) return [];

    const k = 1 / unitaPerPixel();
    const elenco = [];
    const aSchermo = (t, chiave) => {
        const o = versoSchermo({ x: t.x, y: t.y });
        const d = t.dimensione * k;

        elenco.push({
            chiave,
            x: o.x,
            d,
            colore: t.colore,
            righe: righeDi(t).map((testo, j) => ({ testo: testo || ' ', y: o.y + basaleDi(j, d) })),
        });
    };

    for (const foglio of fogli.value) {
        if (!foglio.visibile) continue;

        foglio.tratti.forEach((t, i) => {
            if (t.tipo === 'testo' && !inCorrezione(t)) aSchermo(t, `${foglio.chiave}:${i}`);
        });
    }

    if (testoVivo.value?.testo) aSchermo(testoVivo.value, 'vivo');

    return elenco;
});

// --- Appunti: le quote ------------------------------------------------------

/**
 * Una quota come sulle foto: si tira la linea da un punto a un altro e ci si
 * scrive sopra la misura. Sta sul foglio insieme a tratti e testi, con
 * `tipo: 'quota'`, i due estremi in coordinate del disegno e spessore e
 * grandezza della scritta in unità del disegno, così cresce con la tavola.
 *
 * **La misura la scrive chi quota.** Dove la tavola sa la sua scala — un DXF
 * con l'unità dichiarata, un PDF calibrato — il campo nasce con la lunghezza
 * della linea, già scritta come la scriverebbe il metro: basta un Invio. Ma
 * resta un campo libero, perché la quota di un sopralluogo dice quello che si
 * è misurato sul posto, e il caso interessante è proprio quando non torna con
 * il disegno. Dove la scala non c'è, il campo nasce vuoto: un numero in
 * «punti del foglio» su una quota sarebbe peggio di niente.
 *
 * Gli estremi si agganciano agli spigoli della tavola come il metro: una
 * quota fra due muri va da muro a muro, non da dove è caduto il dito. Su una
 * pagina per appunti no: lì gli spigoli sono i quadretti.
 *
 * A schermo si disegna in pixel, come i testi e per la stessa ragione: la
 * scritta dentro la matrice dei tratti verrebbe arrotondata dal browser.
 */
function quotaGiu(e) {
    gestoQuota = { schermo: schermoDaEvento(e), inizio: estremoQuota(e) };
    quotaTirata.value = null;
}

function quotaMuovi(e) {
    if (!gestoQuota) return;

    const qui = schermoDaEvento(e);

    // Qualche pixel prima di cominciare: un tocco che trema non è una quota.
    if (!quotaTirata.value && Math.hypot(qui.x - gestoQuota.schermo.x, qui.y - gestoQuota.schermo.y) < 8) return;

    quotaTirata.value = nuovaQuota(gestoQuota.inizio, estremoQuota(e));
}

function quotaSu(e) {
    const g = gestoQuota;
    const tirata = quotaTirata.value;

    gestoQuota = null;
    quotaTirata.value = null;

    // Toccare la tavola mentre si scrive una misura la conferma, come per i
    // testi: è il gesto di chi passa alla prossima. Una quota nuova tirata
    // nel frattempo vale come conferma della prima, e poi si apre lei.
    if (scritturaQuota.value) {
        confermaQuota();

        if (!tirata) return;
    }

    if (!tirata) {
        const qui = schermoDaEvento(e);

        if (Math.hypot(qui.x - g.schermo.x, qui.y - g.schermo.y) <= 10) riapriQuota(puntoDaEvento(e));

        return;
    }

    if (!foglioCorrente.value) return;

    scritturaQuota.value = {
        foglio: foglioCorrente.value.chiave,
        originale: null,
        elemento: tirata,
        testo: misuraProposta(tirata),
    };
    mettiFuocoQuota();
}

/** Un estremo della quota: lo spigolo vicino, se c'è, o il punto toccato. */
function estremoQuota(e) {
    const punto = puntoDaEvento(e);

    if (eFoglio.value) return punto;

    return agganciaVicino(punto, unitaPerPixel() * raggioAggancio(e.pointerType)) ?? punto;
}

function nuovaQuota(a, b) {
    const k = unitaPerPixel();

    return {
        tipo: 'quota',
        colore: colore.value,
        spessore: spessore.value * k,
        dimensione: grandezza.value * k,
        punti: [a.x, a.y, b.x, b.y],
        valore: '',
    };
}

/** La lunghezza della linea come la scriverebbe il metro, o niente se la tavola non ha una scala. */
function misuraProposta(q) {
    const [x1, y1, x2, y2] = q.punti;
    const unita = props.disegno.unita;

    if (daCalibrare.value || !unita) return '';

    return lunghezzaScritta(Math.hypot(x2 - x1, y2 - y1) / (props.disegno.calibrazione || 1), unita);
}

/** Toccare una quota la riapre: si corregge la misura, o la si toglie. */
function riapriQuota(punto) {
    const foglio = foglioCorrente.value;

    if (!foglio) return;

    const raggio = unitaPerPixel() * 12;

    for (let i = foglio.tratti.length - 1; i >= 0; i--) {
        const t = foglio.tratti[i];

        if (t.tipo !== 'quota') continue;

        // La linea o la scritta, che le sta sopra a metà.
        const meta = { x: (t.punti[0] + t.punti[2]) / 2, y: (t.punti[1] + t.punti[3]) / 2 };

        if (vicinoAlTratto(t, punto, raggio) || Math.hypot(punto.x - meta.x, punto.y - meta.y) <= raggio + t.dimensione * 1.5) {
            scritturaQuota.value = { foglio: foglio.chiave, originale: t, elemento: { ...t }, testo: t.valore };
            mettiFuocoQuota();

            return;
        }
    }
}

/** È la quota che si sta correggendo? Allora a schermo la disegna il campo. */
function quotaInCorrezione(t) {
    const o = scritturaQuota.value?.originale;

    return !!o && (t === o || (t.tipo === 'quota' && t.valore === o.valore && t.punti.every((v, i) => v === o.punti[i])));
}

/**
 * La quota va sul foglio, come un testo: una nuova su quello in cui si scrive
 * adesso, una corretta al suo posto. Senza misura una quota nuova non resta —
 * è una linea con due frecce che non dice niente — e una vecchia svuotata se
 * ne va, come un testo svuotato.
 */
function confermaQuota() {
    const s = scritturaQuota.value;

    if (!s) return;

    const valore = s.testo.trim();
    const foglio = s.originale ? fogli.value.find((f) => f.chiave === s.foglio) : foglioCorrente.value;
    const indice = s.originale && foglio ? foglio.tratti.findIndex(quotaInCorrezione) : -1;

    chiudiQuota();

    if (!foglio) return;

    if (indice < 0 && (s.originale || !valore)) return;

    modifica(foglio, () => {
        if (indice < 0) foglio.tratti.push({ ...s.elemento, valore });
        else if (!valore) foglio.tratti.splice(indice, 1);
        else foglio.tratti.splice(indice, 1, { ...s.elemento, valore });
    });

    foglio.visibile = true;
    segnaCambiato(foglio);
}

function eliminaQuota() {
    if (scritturaQuota.value?.originale) scritturaQuota.value.testo = '';

    confermaQuota();
}

function chiudiQuota() {
    scritturaQuota.value = null;
}

function mettiFuocoQuota() {
    nextTick(() => {
        campoQuota.value?.focus();
        campoQuota.value?.select();
    });
}

function tastoQuota(e) {
    if (e.key === 'Escape') {
        e.stopPropagation();
        chiudiQuota();
    }
}

/**
 * Le quote dei fogli accesi, più quella che si tira e quella che si scrive,
 * in pixel dello schermo. La forma è quella delle foto (`geometriaQuota`), e
 * le si passano gli estremi già proiettati: lo schermo ha le y in giù come una
 * foto, e così la scritta sta sopra la linea e mai a testa in giù.
 */
const quoteSchermo = computed(() => {
    inquadratura.value;

    if (!vista?.HasRenderer()) return [];

    const k = 1 / unitaPerPixel();
    const elenco = [];
    const aSchermo = (q, chiave) => {
        const g = quotaInPixel(q, versoSchermo, k);

        if (g) elenco.push({ chiave, colore: q.colore, valore: q.valore, ...g });
    };

    for (const foglio of fogli.value) {
        if (!foglio.visibile) continue;

        foglio.tratti.forEach((t, i) => {
            if (t.tipo === 'quota' && !quotaInCorrezione(t)) aSchermo(t, `${foglio.chiave}:${i}`);
        });
    }

    if (scritturaQuota.value) {
        aSchermo({ ...scritturaQuota.value.elemento, valore: scritturaQuota.value.testo || '…' }, 'scrivendo');
    }

    if (quotaTirata.value) aSchermo({ ...quotaTirata.value, valore: misuraProposta(quotaTirata.value) }, 'tirata');

    return elenco;
});

/**
 * La forma di una quota in pixel di una tela: `aPixel` porta un punto del
 * disegno sulla tela, `k` dice quanti pixel vale un'unità.
 */
function quotaInPixel(q, aPixel, k) {
    const a = aPixel({ x: q.punti[0], y: q.punti[1] });
    const b = aPixel({ x: q.punti[2], y: q.punti[3] });
    const spessore = Math.max(q.spessore * k, 1);
    const d = q.dimensione * k;
    const g = geometriaQuota({ punti: [a.x, a.y, b.x, b.y], spessore, dimensione: d });

    return g ? { ...g, a, b, spessore, d } : null;
}

/** Una quota sull'immagine esportata, uguale a come la si vede a schermo. */
function disegnaQuotaSullaTela(pennello, q, aPixel, k) {
    const g = quotaInPixel(q, aPixel, k);

    if (!g) return;

    const linee = new Path2D(g.linee);

    pennello.save();
    pennello.lineCap = 'round';
    pennello.strokeStyle = 'rgba(255, 255, 255, 0.85)';
    pennello.lineWidth = g.spessore * 2.4;
    pennello.stroke(linee);
    pennello.strokeStyle = q.colore;
    pennello.lineWidth = g.spessore;
    pennello.stroke(linee);
    pennello.fillStyle = q.colore;

    for (const f of g.frecce) {
        const v = f.split(' ').map((c) => c.split(',').map(Number));

        pennello.beginPath();
        pennello.moveTo(v[0][0], v[0][1]);
        pennello.lineTo(v[1][0], v[1][1]);
        pennello.lineTo(v[2][0], v[2][1]);
        pennello.closePath();
        pennello.fill();
    }

    if (q.valore) {
        // Lo stesso verso di `geometriaQuota`: mai a testa in giù.
        let angolo = Math.atan2(g.b.y - g.a.y, g.b.x - g.a.x);

        if (angolo >= Math.PI / 2) angolo -= Math.PI;
        else if (angolo < -Math.PI / 2) angolo += Math.PI;

        pennello.translate((g.a.x + g.b.x) / 2, (g.a.y + g.b.y) / 2);
        pennello.rotate(angolo);
        pennello.font = `700 ${g.d}px sans-serif`;
        pennello.textAlign = 'center';
        pennello.textBaseline = 'alphabetic';
        pennello.lineJoin = 'round';
        pennello.lineWidth = g.d * 0.18;
        pennello.strokeStyle = '#ffffff';
        pennello.strokeText(q.valore, 0, g.testoY);
        pennello.fillText(q.valore, 0, g.testoY);
    }

    pennello.restore();
}

// --- Appunti: chi scrive su un foglio ------------------------------------------

/**
 * Un foglio salvato lo scrive una persona alla volta.
 *
 * Salvare riscrive il foglio intero, e con due persone sopra lo stesso foglio
 * vinceva l'ultima: i tratti dell'altra sparivano senza avviso. Adesso chi
 * prende la penna su un foglio salvato lo **prende** dal server
 * (`POST lucidi/{id}/presa`, vedi `PresaFoglio`), e lo rinnova ogni venti
 * secondi finché ci scrive. Se lo tiene un altro lo si dice, e si passa al
 * foglio nuovo: quello che si scrive non va perso, e il foglio dell'altro
 * resta suo.
 *
 * Prendendolo arriva il foglio com'è adesso sul server, e prende il posto
 * della copia che si aveva: chi ha aperto la tavola prima che un collega ci
 * scrivesse ne ha una vecchia, e scriverci sopra la salverebbe al posto di
 * quella nuova. Per questo, finché la risposta non c'è, la penna non scrive.
 *
 * Senza rete la presa non arriva, e non per questo si smette di scrivere: si
 * scrive, e se al salvataggio il foglio risulta preso i tratti nuovi passano
 * al foglio nuovo (`spostaSuFoglioNuovo`).
 *
 * Si lascia posando la penna o passando a un altro foglio, ma solo a
 * salvataggio arrivato: lasciarlo prima vorrebbe dire che un altro lo prende
 * mentre gli ultimi tratti sono ancora per strada. Una scheda chiusa di colpo
 * non lo lascia: scade da solo in un minuto.
 */
const RINNOVO_PRESA = 20000;

/** Il foglio preso, o che si sta prendendo: `{ id, stato: 'chiesta' | 'mia' }`, o null. */
const presa = ref(null);
const daLasciare = new Set();
let timerPresa = 0;

/** Il foglio su cui si vuole scrivere adesso, se è uno salvato. */
function foglioDaPrendere() {
    const foglio = foglioCorrente.value;

    if (!auth.canWrite || props.condiviso || versioneVecchia.value || !conInchiostro.value) return null;

    return foglio?.id ?? null;
}

function presaInArrivo() {
    const id = foglioCorrente.value?.id;

    return !!id && presa.value?.id === id && presa.value.stato === 'chiesta';
}

watch([foglioAttivo, conInchiostro], () => aggiornaPresa());

function aggiornaPresa() {
    const voluto = foglioDaPrendere();

    if (presa.value && presa.value.id !== voluto) lasciaPresa();
    if (voluto && presa.value?.id !== voluto) chiediPresa(voluto);
}

async function chiediPresa(id, { rinnovo = false } = {}) {
    if (!rinnovo) presa.value = { id, stato: 'chiesta' };

    try {
        const { data } = await api.post(`/lucidi/${id}/presa`);

        if (presa.value?.id !== id) return;

        presa.value = { id, stato: 'mia' };
        // La copia fresca va alla pagina, che rifà l'elenco: un foglio con
        // modifiche non ancora salvate tiene le sue (vedi `componiFogli`).
        if (!rinnovo) emit('lucido-fresco', data);
    } catch (e) {
        if (presa.value?.id !== id) return;

        if (e.response?.status === 423) {
            presa.value = null;
            fermaRinnovoPresa();

            const foglio = fogli.value.find((f) => f.id === id);

            if (foglio) spostaSuFoglioNuovo(foglio, e.response.data);

            return;
        }

        // Rete giù o server che non risponde: si scrive lo stesso, e ci
        // pensa il salvataggio a dire se il foglio era di un altro.
        presa.value = { id, stato: 'mia' };
    }

    programmaRinnovoPresa();
}

function programmaRinnovoPresa() {
    fermaRinnovoPresa();

    timerPresa = window.setInterval(() => {
        if (presa.value?.stato === 'mia') chiediPresa(presa.value.id, { rinnovo: true });
    }, RINNOVO_PRESA);
}

function fermaRinnovoPresa() {
    window.clearInterval(timerPresa);
    timerPresa = 0;
}

function lasciaPresa() {
    const id = presa.value?.id;

    presa.value = null;
    fermaRinnovoPresa();

    if (!id) return;

    const foglio = fogli.value.find((f) => f.id === id);

    // Gli ultimi tratti prima: si lascia quando il salvataggio è arrivato.
    if (foglio && (foglio.sporco || foglio.inViaggio)) {
        daLasciare.add(id);

        return;
    }

    api.delete(`/lucidi/${id}/presa`).catch(() => {});
}

function lasciaSeDaLasciare(id) {
    if (!daLasciare.has(id) || presa.value?.id === id) return;

    daLasciare.delete(id);
    api.delete(`/lucidi/${id}/presa`).catch(() => {});
}

/**
 * Il foglio lo tiene un altro: quello che si è scritto e il server non ha va
 * sul foglio nuovo, che si salva da solo col nome della data, e il foglio
 * dell'altro torna com'era. Da lì si continua a scrivere sul foglio nuovo.
 */
function spostaSuFoglioNuovo(foglio, preso) {
    const base = foglio.base ?? new Set();
    const nuovi = foglio.tratti.filter((t) => !base.has(toRaw(t)));
    const sessione = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE);

    foglio.tratti = foglio.tratti.filter((t) => base.has(toRaw(t)));
    foglio.sporco = false;
    foglio.errore = false;
    foglio.modifiche = foglio.confermate;
    daLasciare.delete(foglio.id);

    if (sessione) {
        if (nuovi.length) {
            sessione.tratti.push(...nuovi);
            segnaCambiato(sessione);
        }

        sessione.visibile = true;
        if (foglioAttivo.value === foglio.chiave) foglioAttivo.value = CHIAVE_SESSIONE;
    }

    // Nella barra due parole: una frase intera la farebbe andare a capo, e
    // la tavola sotto scenderebbe. Il perché, per intero, sta nel pannello.
    annuncia(preso?.preso_da ? `✋ Lo sta scrivendo ${preso.preso_da}` : '✋ Lo sta scrivendo un altro');
    salvataggio.value = preso?.message ?? `Su «${foglio.nome}» sta scrivendo un altro: scrivi su un foglio nuovo.`;
}

// --- Annulla e rifai ----------------------------------------------------

/**
 * Annulla e rifai lavorano su istantanee dei segni di un foglio, non sul
 * singolo gesto: tornare indietro dopo la gomma rimette il segno tolto, dopo
 * una correzione rimette il testo com'era, dopo «butta via» rimette tutto. Il
 * vecchio «Annulla» toglieva l'ultimo segno dell'elenco, e dopo la gomma
 * toglieva un altro segno invece di ridare quello cancellato.
 *
 * Un'istantanea è un elenco degli stessi oggetti, non una copia: costa un
 * array per gesto, e un segno rimesso è lo stesso che il server conosce
 * (vedi `base`).
 *
 * La cronologia vale finché il foglio è quello che le si è lasciato. Se i
 * segni sono cambiati da un'altra parte — l'elenco tornato dal server con il
 * lavoro di un altro, il foglio passato su uno nuovo — tornare indietro
 * rimetterebbe una versione che non è più la sua e cancellerebbe quella degli
 * altri: la cronologia si butta. Lo si riconosce dal contenuto (`firmaSegni`)
 * e non dagli oggetti, perché ogni salvataggio automatico fa ricomporre
 * l'elenco con oggetti nuovi uguali ai nostri, e la cronologia sparirebbe
 * dopo tre secondi.
 */
const storia = ref({});
const MASSIMO_STORIA = 100;

function firmaSegni(tratti) {
    // Nove cifre bastano a dire «è lo stesso segno» e assorbono l'andata e
    // ritorno delle coordinate fra locali e assolute.
    return JSON.stringify(toRaw(tratti), (k, v) => (typeof v === 'number' ? Number(v.toPrecision(9)) : v));
}

/** I segni di adesso, fuori dalla reattività: un'istantanea non cambia. */
function istantanea(foglio) {
    return markRaw(toRaw(foglio.tratti).slice());
}

function storiaDi(foglio) {
    const voce = storia.value[foglio.chiave];

    if (voce && voce.firma !== firmaSegni(foglio.tratti)) {
        delete storia.value[foglio.chiave];
        return null;
    }

    return voce ?? null;
}

/**
 * Cambia i segni di un foglio come gesto da poter annullare: `cambia` è il
 * cambiamento, fatto in mezzo fra l'istantanea di prima e la firma di dopo.
 * Rifare quello che si era annullato non si può più dopo un gesto nuovo.
 * Con `unisci` il cambiamento continua il gesto di prima (la gomma trascinata).
 */
function modifica(foglio, cambia, { unisci = false } = {}) {
    const voce = storiaDi(foglio) ?? { indietro: [], avanti: [], firma: '' };

    // Unito al gesto di prima: l'istantanea di prima c'è già.
    if (!unisci || !voce.indietro.length) voce.indietro.push(istantanea(foglio));
    if (voce.indietro.length > MASSIMO_STORIA) voce.indietro.shift();
    voce.avanti = [];

    cambia();

    voce.firma = firmaSegni(foglio.tratti);
    storia.value[foglio.chiave] = voce;
}

/**
 * Il foglio di sessione salvato sulla tavola diventa un foglio con un nome, e
 * la cronologia va con lui: succede da solo pochi secondi dopo il primo segno,
 * e senza questo annullare non avrebbe funzionato quasi mai. Se la sessione è
 * finita in coda a un foglio che c'era già, ogni istantanea si porta davanti
 * i segni che quel foglio aveva prima.
 */
function passaStoria(voce, foglio, primaDellaSessione) {
    if (!voce) return;

    const davanti = toRaw(foglio.tratti).slice(0, primaDellaSessione);
    const conDavanti = (istantanea) => markRaw([...davanti, ...istantanea]);

    storia.value[foglio.chiave] = {
        indietro: voce.indietro.map(conDavanti),
        avanti: voce.avanti.map(conDavanti),
        firma: firmaSegni(foglio.tratti),
    };
}

function percorriStoria(da, a) {
    const foglio = foglioCorrente.value;
    const voce = foglio && storiaDi(foglio);

    if (!voce?.[da].length) return;

    voce[a].push(istantanea(foglio));
    // Una copia: l'istantanea è fuori dalla reattività, e l'elenco del
    // foglio no, o i segni di dopo non si vedrebbero.
    foglio.tratti = voce[da].pop().slice();
    voce.firma = firmaSegni(foglio.tratti);
    foglio.visibile = true;
    segnaCambiato(foglio);
}

function annullaTratto() {
    percorriStoria('indietro', 'avanti');
}

function rifaiTratto() {
    percorriStoria('avanti', 'indietro');
}

const siPuoAnnullare = computed(() => !!storia.value[foglioCorrente.value?.chiave]?.indietro.length);
const siPuoRifare = computed(() => !!storia.value[foglioCorrente.value?.chiave]?.avanti.length);

async function svuotaFoglio(foglio) {
    if (!foglio.tratti.length) return;
    if (!await chiedi(`Butto via tutti gli appunti di «${foglio.nome}»?`, { si: 'Butta via', pericolo: true })) return;

    modifica(foglio, () => { foglio.tratti = []; });
    segnaCambiato(foglio);
}

function segnaCambiato(foglio) {
    salvataggio.value = '';

    if (foglio.chiave === CHIAVE_SESSIONE) {
        // Nella scheda subito, sulla tavola fra poco: un ricaricamento nei
        // tre secondi prima del salvataggio non deve portarsela via.
        ricordaSessione(foglio);
        programmaAutosalvataggio();

        return;
    }

    foglio.sporco = true;
    foglio.modifiche++;
    programmaAutosalvataggio();
}

function scriviSu(foglio) {
    foglioAttivo.value = foglio.chiave;
    // Si scrive su quello che si vede: un foglio spento su cui si annota
    // sarebbe una penna che non lascia il segno.
    foglio.visibile = true;

    if (!conInchiostro.value) prendi('penna');
}

// --- Appunti: dove finiscono --------------------------------------------

/**
 * Il foglio di sessione si ricorda nella scheda del browser, non altrove.
 *
 * `sessionStorage` e non `localStorage` perché è esattamente la durata giusta:
 * gli appunti sono legati al momento in cui si sta guardando la tavola, e
 * sopravvivono a un ricaricamento della pagina — che capita, in cantiere, con
 * la rete che va e viene — ma non alla chiusura. Se il browser non ne vuole
 * sapere (spazio finito, navigazione privata severa) non succede niente di
 * grave: gli appunti restano in memoria per tutto il tempo in cui la pagina
 * resta aperta, che è il caso normale.
 */
function chiaveSessione() {
    return `cantiereboard:appunti:${props.disegno.id}`;
}

function ricordaSessione(foglio) {
    const origine = vista?.GetOrigin();

    if (!origine) return;

    try {
        window.sessionStorage.setItem(
            chiaveSessione(),
            JSON.stringify(foglio.tratti.map((t) => versoAssoluto(t, origine))),
        );
    } catch (e) {
        // Spazio finito o scrittura negata: gli appunti restano comunque a
        // schermo, ed è più utile che fermare la mano di chi sta scrivendo.
    }
}

function togliSessioneDallaScheda() {
    try {
        window.sessionStorage.removeItem(chiaveSessione());
    } catch (e) {
        // Niente da togliere, o il browser non ce lo lascia fare: pazienza.
    }
}

function riprendiSessione(origine) {
    try {
        const salvato = JSON.parse(window.sessionStorage.getItem(chiaveSessione()) ?? '[]');

        return Array.isArray(salvato) ? salvato.map((t) => versoLocale(t, origine)) : [];
    } catch (e) {
        return [];
    }
}

/**
 * Salvare sul disegno: il foglio di sessione diventa un foglio con un nome.
 *
 * È il passaggio da «mi serve adesso» a «lo lascio agli altri», ed è una scelta
 * esplicita proprio per questo. Chi ha la sola lettura non vede il pulsante:
 * sul disegno degli altri non si scrive, ma il suo foglio di sessione resta lì
 * e se lo esporta.
 */
function chiediNomeFoglio(foglio) {
    apriSezione('appunti');
    battesimo.value = {
        tipo: 'lucido',
        id: foglio.id,
        chiave: foglio.chiave,
        nome: foglio.id ? foglio.nome : '',
        // Dove vanno gli appunti della sessione: '' è un foglio nuovo, un id
        // è un foglio già salvato a cui aggiungerli. Capita di prendere
        // appunti, salvarli, e poco dopo averne altri che sono il seguito.
        verso: '',
    };
}

/**
 * Dare un nome a un foglio salvato: quello che si è salvato da solo con la
 * data, quando si sa cosa è diventato. Si apre il pannello, perché il nome si
 * scrive lì e sul telefono il pannello è quasi sempre chiuso.
 */
function rinomina(foglio) {
    if (!foglio?.id) return;

    pannello.value = true;
    chiediNomeFoglio(foglio);
}

// Chiuso il nome della sessione senza salvarla, torna a salvarsi da sola.
watch(battesimo, (adesso) => {
    if (!adesso) programmaAutosalvataggio();
});

/** I fogli già sul disegno a cui si possono aggiungere gli appunti della sessione. */
const fogliSalvati = computed(() => fogli.value.filter((f) => f.id));

/**
 * I fogli nell'elenco del pannello.
 *
 * Per chi può scrivere il foglio di sessione vuoto non si mostra: la sessione
 * diventa da sola un foglio con la data, e la riga restava lì vuota, un
 * secondo foglio senza niente sopra che non si capiva a cosa servisse. Si
 * mostra mentre è quello su cui si scrive o ha tratti che stanno partendo;
 * per il resto c'è «＋ foglio nuovo». Chi ha la sola lettura la tiene sempre:
 * per lui è l'unico foglio suo.
 */
const fogliElencati = computed(() => fogli.value.filter((f) => f.chiave !== CHIAVE_SESSIONE
    || !auth.canWrite || f.tratti.length || f.inViaggio || foglioAttivo.value === CHIAVE_SESSIONE));

/** Il foglio nuovo si può cominciare quando la sua riga non c'è. */
const puoiCominciareFoglio = computed(() => auth.canWrite && !props.condiviso
    && fogli.value.some((f) => f.chiave === CHIAVE_SESSIONE)
    && !fogliElencati.value.some((f) => f.chiave === CHIAVE_SESSIONE));

function cominciaFoglio() {
    const sessione = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE);

    if (sessione) scriviSu(sessione);
}

function salvaFoglio(foglio) {
    if (!foglio.id) {
        chiediNomeFoglio(foglio);

        return;
    }

    inviaFoglio(foglio);
}

// --- Appunti: salvataggio automatico --------------------------------------

/**
 * Un foglio salvato e ritoccato si salva da solo, poco dopo l'ultimo tratto.
 *
 * Tre secondi di pausa e non a ogni tratto: chi annota fa una freccia e la
 * scritta accanto, e due salvataggi per un gesto solo sono rumore. Non parte a
 * tratto in corso, e riparte subito quando si esce, si cambia app o si chiude
 * la pagina (vedi più sotto).
 *
 * Anche il foglio di sessione, per chi può scrivere: diventa un foglio
 * salvato col nome della data (vedi `salvaSessioneDaSola`). Aspetta solo se
 * gli si sta dando un nome, che è il modo di salvarlo con quello giusto.
 */
const ATTESA_AUTOSALVATAGGIO = 3000;
const RIPROVA_AUTOSALVATAGGIO = 15000;
let timerAutosalvataggio = null;


function programmaAutosalvataggio(attesa = ATTESA_AUTOSALVATAGGIO) {
    if (!auth.canWrite || props.condiviso) return;

    clearTimeout(timerAutosalvataggio);
    timerAutosalvataggio = setTimeout(autosalva, attesa);
}

function autosalva() {
    clearTimeout(timerAutosalvataggio);
    timerAutosalvataggio = null;

    if (!auth.canWrite || props.condiviso) return;

    // A metà di un tratto si aspetta che la mano si alzi.
    if (puntiVivi) {
        programmaAutosalvataggio(1000);

        return;
    }

    for (const foglio of fogli.value) {
        if (foglio.id && foglio.sporco && !foglio.inViaggio) inviaFoglio(foglio, { automatico: true });
    }

    const sessione = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE);

    if (sessione?.tratti.length && !sessione.inViaggio && !promessoAlDisegno
        && battesimo.value?.chiave !== CHIAVE_SESSIONE) {
        salvaSessioneDaSola(sessione);
    }
}

/**
 * Il nome di un foglio salvato da solo: la data, che è come lo si cerca dopo
 * («gli appunti di martedì»). Se quel giorno ce n'è già uno si aggiunge l'ora,
 * e dopo un nome rifiutato (un collega ha appena salvato lo stesso) anche i
 * secondi: il nome è unico sulla tavola.
 */
function nomeDelGiorno(tentativo = 0) {
    const adesso = new Date();
    const giorno = adesso.toLocaleDateString('it-IT', { day: '2-digit', month: '2-digit', year: 'numeric' });
    const ora = adesso.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', ...(tentativo > 1 ? { second: '2-digit' } : {}) });
    const presi = new Set(fogli.value.filter((f) => f.id).map((f) => f.nome.toLowerCase()));

    if (!tentativo && !presi.has(giorno.toLowerCase())) return giorno;

    const conOra = `${giorno} ${ora}`;

    return tentativo < 2 && presi.has(conOra.toLowerCase()) ? nomeDelGiorno(2) : conOra;
}

/**
 * La sessione va sul disegno da sola, col nome della data.
 *
 * È lo stesso salvataggio del pulsante, senza chiedere il nome: chi prende
 * appunti non deve ricordarsi di salvarli perché restino, e un nome lo si dà
 * dopo, quando si sa cosa sono diventati. Il foglio salvato prende il posto
 * della sessione come foglio su cui si scrive, e da lì si salva da solo come
 * tutti gli altri.
 */
function salvaSessioneDaSola(sessione) {
    const nome = nomeDelGiorno(sessione.tentativi ?? 0);
    const tratti = trattiDaMandare(sessione);

    promessoAlDisegno = { nome, tratti: tratti.length, daSessione: sessione.tratti.length };
    sessione.inViaggio = true;

    emit('salva-lucido', {
        disegno: props.disegno.id,
        nome,
        tratti,
        automatico: true,
        fatto: (riuscito) => {
            const adesso = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE) ?? sessione;

            adesso.inViaggio = false;

            if (riuscito) {
                adesso.tentativi = 0;
                segnaSalvato();

                // A tavola già chiusa l'elenco non si ricompone, e la copia
                // nella scheda tornerebbe alla prossima apertura come sessione,
                // doppia del foglio appena salvato.
                if (smontato) togliSessioneDallaScheda();
            } else {
                promessoAlDisegno = null;
                adesso.errore = true;
                adesso.tentativi = (adesso.tentativi ?? 0) + 1;
                programmaAutosalvataggio(RIPROVA_AUTOSALVATAGGIO);
            }
        },
    });
}

function segnaSalvato() {
    ultimoSalvataggio.value = new Date();
}

/**
 * Manda un foglio salvato al server, e quando risponde segna fin dove è
 * salvato. Un salvataggio fallito si riprova da solo; quello automatico non
 * lo annuncia con un errore a ogni giro — lo dice l'etichetta in barra.
 */
function inviaFoglio(foglio, { nome = foglio.nome, tratti = trattiDaMandare(foglio), automatico = false } = {}) {
    const generazione = foglio.modifiche;
    const inviati = foglio.tratti.map((t) => toRaw(t));

    foglio.inViaggio = true;
    if (!automatico) salvataggio.value = `Salvo «${nome}»…`;

    emit('aggiorna-lucido', {
        id: foglio.id,
        nome,
        tratti,
        automatico,
        fatto: (riuscito, preso = null) => {
            // Lo stesso oggetto, se c'è ancora: la risposta arriva prima che
            // l'elenco si ricomponga.
            const adesso = fogli.value.find((f) => f.id === foglio.id) ?? foglio;

            adesso.inViaggio = false;

            if (riuscito) {
                adesso.errore = false;
                adesso.confermate = generazione;
                adesso.sporco = adesso.modifiche !== generazione;
                adesso.base = markRaw(new Set(inviati));
                if (adesso.sporco) programmaAutosalvataggio();

                segnaSalvato();
                if (!adesso.sporco) lasciaSeDaLasciare(adesso.id);
            } else if (preso) {
                // Lo ha preso un altro: riprovare fra quindici secondi vorrebbe
                // dire, appena lo lascia, salvarci sopra la copia di prima.
                spostaSuFoglioNuovo(adesso, preso);
            } else {
                adesso.errore = true;
                if (!automatico) salvataggio.value = '';
                programmaAutosalvataggio(RIPROVA_AUTOSALVATAGGIO);
            }
        },
    });
}

const trattiDiSessione = computed(() => fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE)?.tratti.length ?? 0);

/** «15:42»: l'ora dell'ultimo salvataggio, come la si legge su un orologio. */
const oraSalvataggio = computed(() => ultimoSalvataggio.value?.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit' }) ?? null);

/**
 * L'etichetta in barra: si vede anche col pannello chiuso, che sul telefono
 * è il caso normale. Dice se c'è qualcosa che non è sulla tavola, e cosa.
 */
const statoAppunti = computed(() => {
    if (props.condiviso) return null;

    const daSalvare = fogli.value.filter((f) => f.id && f.sporco);
    const sessione = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE);
    const prima = oraSalvataggio.value ? ` L'ultimo salvataggio è delle ${oraSalvataggio.value}.` : '';

    if (fogli.value.some((f) => f.inViaggio)) return { tipo: 'salvo', testo: 'Salvo gli appunti…', titolo: prima.trim() };

    if (daSalvare.some((f) => f.errore) || (auth.canWrite && sessione?.tratti.length && sessione.errore)) {
        return {
            tipo: 'errore',
            testo: '⚠ Appunti non salvati',
            titolo: `Il salvataggio non è riuscito: riprovo da solo fra poco, o tocca per riprovare adesso.${prima}`,
        };
    }

    if (daSalvare.length || (auth.canWrite && trattiDiSessione.value)) {
        return auth.canWrite
            ? { tipo: 'attesa', testo: '● Da salvare', titolo: `Le modifiche si salvano da sole fra pochi secondi.${prima}` }
            : { tipo: 'sessione', testo: '● Modifiche non salvate', titolo: 'Con la sola lettura le modifiche ai fogli salvati restano qui e non si salvano' };
    }

    if (trattiDiSessione.value) {
        const n = trattiDiSessione.value;

        return {
            tipo: 'sessione',
            testo: `● ${n} ${n === 1 ? 'tratto non salvato' : 'tratti non salvati'}`,
            titolo: 'Sono in «Questa sessione»: restano in questa scheda del browser e gli altri non li vedono.'
                + (auth.canWrite ? ' Tocca per salvarli sulla tavola.' : ''),
        };
    }

    // L'ora resta lì finché si sta sulla tavola: chi scrive sa fin dove è
    // al sicuro senza aprire il pannello.
    if (ultimoSalvataggio.value) {
        return {
            tipo: 'ok',
            testo: `✓ Salvati alle ${oraSalvataggio.value}`,
            titolo: `Ultimo salvataggio automatico degli appunti: alle ${ultimoSalvataggio.value.toLocaleTimeString('it-IT')}`,
        };
    }

    return null;
});

function toccaStatoAppunti() {
    const stato = statoAppunti.value;

    if (stato?.tipo === 'errore' || stato?.tipo === 'attesa') {
        autosalva();

        return;
    }

    // Con la sola lettura la sessione non si salva: toccare l'etichetta apre
    // il pannello, dove la si esporta.
    if (stato?.tipo === 'sessione') {
        pannello.value = true;
        apriSezione('appunti');
    }
}

// --- Appunti: prima di lasciare la tavola ---------------------------------

/**
 * Prima che la tavola se ne vada: si salva quello che si può, si aspetta un
 * attimo che arrivi, e si chiede solo se resta qualcosa da perdere.
 *
 * Il foglio di sessione si nomina anche se non si perde uscendo dalla tavola —
 * resta nella scheda del browser — perché non è *sulla tavola*: gli altri non
 * lo vedono, e chiudendo la scheda se ne va. Chi esce deve saperlo.
 */
async function lasciaLaTavola() {
    if (props.condiviso) return true;

    autosalva();

    const limite = Date.now() + 5000;

    while (fogli.value.some((f) => f.inViaggio) && Date.now() < limite) {
        await new Promise((fatto) => { setTimeout(fatto, 150); });
    }

    const restano = fogli.value.filter((f) => f.id && f.sporco);
    const sessione = trattiDiSessione.value;

    if (!restano.length && !sessione) return true;

    const righe = [];

    if (restano.length) {
        const nomi = restano.map((f) => `«${f.nome}»`).join(', ');

        righe.push(auth.canWrite
            ? `${nomi}: le ultime modifiche non sono salvate sulla tavola, il salvataggio non è riuscito. Uscendo si perdono.`
            : `${nomi}: le modifiche fatte qui non si salvano con la sola lettura, e uscendo si perdono.`);
    }

    if (sessione) {
        righe.push(`«${fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE).nome}» ha ${sessione} ${sessione === 1 ? 'tratto che non è' : 'tratti che non sono'} sulla tavola: `
            + (auth.canWrite ? 'il salvataggio non è riuscito, e ' : '')
            + 'restano solo in questa scheda del browser, gli altri non li vedono, e chiudendo la scheda si perdono.');
    }

    return chiedi(`${righe.join('\n\n')}\n\nEsco lo stesso?`, { si: 'Esci lo stesso', pericolo: true });
}

/** Chiudere o ricaricare la pagina: il browser chiede con parole sue. */
function primaDiChiudere(evento) {
    if (props.condiviso) return;

    autosalva();

    if (fogli.value.some((f) => f.id && f.sporco) || trattiDiSessione.value) {
        evento.preventDefault();
        evento.returnValue = '';
    }
}

/**
 * Il telefono passa a un'altra app: può non tornare, si salva adesso. E su
 * una pagina per appunti si rifà la miniatura: chiudendo la scheda, o
 * ricaricando, la tavola non si smonta e quella dell'uscita non parte (vedi
 * `miniaturaDaRifare`). Chi passa a un'altra scheda o a un'altra app è quasi
 * sempre chi sta per chiuderla.
 */
function quandoSiNasconde() {
    if (document.visibilityState !== 'hidden') return;

    // Prima del salvataggio, che mette i fogli in viaggio e li farebbe
    // sembrare cambiati anche quando non lo sono.
    const daRifare = eFoglio.value && puoFareMiniatura.value && !caricamento.value && foglioCambiato();

    autosalva();

    if (daRifare) {
        miniaturaDaRifare = false;
        salvaMiniatura({ automatica: true, sostituisci: true });
    }
}

let togliUscita = null;

onMounted(() => {
    if (props.condiviso) return;

    togliUscita = registraUscita(lasciaLaTavola);
    window.addEventListener('beforeunload', primaDiChiudere);
    document.addEventListener('visibilitychange', quandoSiNasconde);
});

/** La tavola non c'è più: le risposte che arrivano dopo non hanno un elenco da rifare. */
let smontato = false;

onBeforeUnmount(() => {
    // Quello che è ancora da salvare parte adesso: la risposta arriva anche a
    // tavola chiusa, e i tratti sono al sicuro.
    autosalva();
    // Dopo il salvataggio, che lo ha messo in viaggio: lo si lascia quando
    // arriva (vedi `lasciaPresa`).
    lasciaPresa();
    smontato = true;
    clearTimeout(timerAutosalvataggio);
    togliUscita?.();
    window.removeEventListener('beforeunload', primaDiChiudere);
    document.removeEventListener('visibilitychange', quandoSiNasconde);
});

// Uscire dal cantiere, o passare a un altro: stesso controllo. Le sole
// modifiche dell'indirizzo — la linguetta, la tavola aperta — no: chi le fa
// ha già chiesto, o non smonta la tavola.
onBeforeRouteLeave(() => lasciaLaTavola());
onBeforeRouteUpdate((verso, da) => (verso.path === da.path ? true : lasciaLaTavola()));

function trattiDaMandare(foglio) {
    const origine = vista?.GetOrigin() ?? { x: 0, y: 0 };

    return foglio.tratti.map((t) => versoAssoluto(t, origine));
}

async function eliminaGruppo(gruppo) {
    if (!await chiedi(`Elimino il gruppo di livelli «${gruppo.nome}»? Sparisce per chiunque apra questa tavola.`, { si: 'Elimina', pericolo: true })) return;

    emit('elimina-gruppo', gruppo.id);
}

async function eliminaInquadratura(inquadratura) {
    if (!await chiedi(`Elimino l'inquadratura «${inquadratura.nome}»? Sparisce per chiunque apra questa tavola.`, { si: 'Elimina', pericolo: true })) return;

    emit('elimina-inquadratura', inquadratura.id);
}

// --- Appunti: unire più fogli in uno ------------------------------------

/**
 * Il modulo per unire: `{ scelti: [id], nome, nomeScritto }` mentre è aperto.
 *
 * L'ordine dei `scelti` è quello in cui si spuntano, e conta: il primo è il
 * foglio che resta — con il suo nome di base e i link che già lo mostrano — e
 * gli altri gli vanno in coda. Finché non si scrive un nome si propone il suo.
 */
const unione = ref(null);
const moduloUnione = ref(null);

async function apriUnione() {
    apriSezione('appunti');
    battesimo.value = null;
    unione.value = { scelti: [], nome: '', nomeScritto: false };

    // Il modulo nasce in mezzo al pannello e con molti fogli finisce sotto il
    // bordo: lo si porta in vista, pulsante compreso.
    await nextTick();
    moduloUnione.value?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

function commutaUnione(foglio) {
    const u = unione.value;

    u.scelti = u.scelti.includes(foglio.id)
        ? u.scelti.filter((id) => id !== foglio.id)
        : [...u.scelti, foglio.id];

    if (!u.nomeScritto) u.nome = fogli.value.find((f) => f.id === u.scelti[0])?.nome ?? '';
}

async function confermaUnione() {
    const u = unione.value;
    const nome = u?.nome.trim();

    if (!u || u.scelti.length < 2 || !nome) return;

    const scelti = u.scelti.map((id) => fogli.value.find((f) => f.id === id)).filter(Boolean);
    const altri = scelti.slice(1).map((f) => `«${f.nome}»`).join(', ');

    if (!await chiedi(`Unisco ${scelti.length} fogli in «${nome}»? ${altri} ${scelti.length > 2 ? 'spariscono come fogli a sé' : 'sparisce come foglio a sé'}: i tratti restano, nel foglio unito.`, { si: 'Unisci' })) return;
    // Mentre si rispondeva il modulo può essersi chiuso.
    if (unione.value !== u) return;

    // Il foglio che resta si vede se se ne vedeva almeno uno: chi unisce
    // vuole guardare il risultato, e un foglio spento sembrerebbe vuoto.
    if (scelti.some((f) => f.visibile)) scelti[0].visibile = true;

    emit('unisci-lucidi', { lucidi: u.scelti, nome });
    salvataggio.value = `Unisco in «${nome}»…`;
    unione.value = null;
}

async function eliminaFoglio(foglio) {
    if (!await chiedi(`Elimino gli appunti «${foglio.nome}»? Li vedeva chiunque apra questa tavola.`, { si: 'Elimina', pericolo: true })) return;

    emit('elimina-lucido', foglio.id);
}

// --- Appunti: portarseli via --------------------------------------------

/**
 * L'immagine di quello che si sta guardando, tavola più appunti.
 *
 * Si compone su una tela a parte: la scena in WebGL si copia com'è e i tratti
 * si ridisegnano sopra con il pennello del canvas. Ridisegnarli invece di
 * fotografare l'SVG evita il giro da SVG a immagine, che nei browser è pieno di
 * trappole (i font, la sicurezza della tela) per un risultato identico.
 *
 * Il buffer di WebGL si legge nello stesso giro di eventi in cui si disegna:
 * dopo, il browser lo ha già buttato via e resterebbe un rettangolo nero.
 */
function componiImmagine() {
    return componiTela().toDataURL('image/png');
}

/**
 * La tela con sopra tutto: la tavola come si sta guardando e gli appunti accesi.
 *
 * Separata da chi la consegna — un file da scaricare, un allegato da
 * condividere, l'immagine dentro un PDF — perché comporla è la stessa identica
 * cosa in tutti e tre i casi.
 */
function componiTela() {
    vista.Render();

    const tela = vista.GetCanvas();
    const fuori = document.createElement('canvas');

    fuori.width = tela.width;
    fuori.height = tela.height;

    const pennello = fuori.getContext('2d');

    // Il fondo bianco è quello del visualizzatore, ed è anche quello del foglio
    // su cui questo PDF finirà stampato.
    pennello.fillStyle = '#ffffff';
    pennello.fillRect(0, 0, fuori.width, fuori.height);
    pennello.drawImage(tela, 0, 0, fuori.width, fuori.height);

    // La tela ha più pixel di quanti ne mostri: su uno schermo fine il rapporto
    // è due o tre a uno, e i tratti vanno scalati con lui o finirebbero
    // nell'angolo in alto a sinistra.
    const scala = tela.width / tela.clientWidth;

    disegnaAppuntiSu(pennello, (p) => {
        const q = versoSchermo(p);

        return { x: q.x * scala, y: q.y * scala };
    }, scala / unitaPerPixel());

    return fuori;
}

/**
 * Gli appunti accesi su una tela qualunque.
 *
 * `aPixel` porta un punto del disegno in pixel della tela, `k` dice quanti
 * pixel vale un'unità: così la stessa mano serve per quello che si vede e per
 * i fogli interi di una pagina per appunti, che non sono quello che si vede.
 */
function disegnaAppuntiSu(pennello, aPixel, k) {
    pennello.lineCap = 'round';
    pennello.lineJoin = 'round';

    for (const foglio of fogli.value) {
        if (!foglio.visibile) continue;

        for (const t of foglio.tratti) {
            if (t.tipo === 'testo') {
                scriviTestoSullaTela(pennello, t, aPixel, k);

                continue;
            }

            if (t.tipo === 'quota') {
                disegnaQuotaSullaTela(pennello, t, aPixel, k);

                continue;
            }

            pennello.strokeStyle = t.colore;
            pennello.lineWidth = Math.max(t.spessore * k, 1);
            pennello.beginPath();

            // Gli stessi punti di mezzo dell'SVG, o l'immagine esportata
            // uscirebbe spigolosa dove a schermo la curva è tonda.
            const q = [];

            for (let i = 0; i < t.punti.length; i += 2) {
                const p = aPixel({ x: t.punti[i], y: t.punti[i + 1] });

                q.push(p.x, p.y);
            }

            if (q.length === 2) {
                // Un punto solo non disegna niente con lineTo: si fa un tondo.
                pennello.arc(q[0], q[1], pennello.lineWidth / 2, 0, Math.PI * 2);
                pennello.fillStyle = t.colore;
                pennello.fill();
            } else {
                pennello.moveTo(q[0], q[1]);

                for (let i = 2; i + 1 < q.length - 1; i += 2) {
                    pennello.quadraticCurveTo(q[i], q[i + 1], (q[i] + q[i + 2]) / 2, (q[i + 1] + q[i + 3]) / 2);
                }

                pennello.lineTo(q[q.length - 2], q[q.length - 1]);
            }

            pennello.stroke();
        }
    }
}

/**
 * I fogli su cui si è scritto, di una pagina per appunti: il rettangolo del
 * disegno che li comprende tutti, allineato ai bordi degli A4.
 *
 * È la risposta a «cosa si esporta» quando il foglio è infinito: non quello
 * che si vede — un'inquadratura presa a caso — ma tutta la carta usata, a
 * fogli interi, come la si stamperebbe. Il primo foglio c'è sempre, anche
 * vuoto: è la pagina, e una pagina bianca si esporta bianca.
 *
 * @returns {{minX: number, maxX: number, minY: number, maxY: number, colonne: number, righe: number}|null}
 */
function fogliScritti() {
    const limiti = vista?.GetBounds();

    if (!limiti) return null;

    const l = limiti.maxX - limiti.minX;
    const a = limiti.maxY - limiti.minY;
    let minX = limiti.minX;
    let maxX = limiti.maxX;
    let minY = limiti.minY;
    let maxY = limiti.maxY;
    const allarga = (x0, x1, y0, y1) => {
        minX = Math.min(minX, x0);
        maxX = Math.max(maxX, x1);
        minY = Math.min(minY, y0);
        maxY = Math.max(maxY, y1);
    };

    for (const foglio of fogli.value) {
        if (!foglio.visibile) continue;

        for (const t of foglio.tratti) {
            if (t.tipo === 'testo') {
                const r = riquadroDi(t);

                allarga(t.x, t.x + r.l, t.y - r.a, t.y);

                continue;
            }

            // La misura sta sopra la linea, e i trattini ne escono di lato:
            // la grandezza della scritta basta a tenerli dentro.
            const m = t.tipo === 'quota' ? t.spessore * 2 + t.dimensione * 1.5 : t.spessore / 2;

            for (let i = 0; i + 1 < t.punti.length; i += 2) {
                allarga(t.punti[i] - m, t.punti[i] + m, t.punti[i + 1] - m, t.punti[i + 1] + m);
            }
        }
    }

    // Ai bordi dei fogli, con la stessa tolleranza del motore: un tratto che
    // sfiora il bordo non deve tirarsi dietro il foglio accanto.
    const e = 1e-6;
    const i0 = Math.floor((minX - limiti.minX + e) / l);
    const i1 = Math.ceil((maxX - limiti.minX - e) / l);
    const j0 = Math.floor((minY - limiti.minY + e) / a);
    const j1 = Math.ceil((maxY - limiti.minY - e) / a);

    return {
        minX: limiti.minX + i0 * l,
        maxX: limiti.minX + i1 * l,
        minY: limiti.minY + j0 * a,
        maxY: limiti.minY + j1 * a,
        colonne: i1 - i0,
        righe: j1 - j0,
    };
}

/** Quanti pixel per punto tipografico: 150 dpi, che stampato è nitido. */
const PIXEL_PER_PUNTO = 150 / 72;

/**
 * Il lato e l'area più grandi di una tela che i browser danno senza
 * protestare. Safari su iPad è il più stretto: oltre i 16 milioni di pixel
 * restituisce una tela vuota, senza errori.
 */
const TELA_MASSIMA = { lato: 8000, area: 16e6 };

/**
 * Tutti i fogli scritti di una pagina per appunti, carta e appunti.
 *
 * @param {number|null} casella  se c'è, il lato più lungo in pixel (la
 *        miniatura); se no la risoluzione di stampa, ridotta se i fogli sono
 *        tanti da superare quello che il browser regge
 * @returns {Promise<HTMLCanvasElement|null>}
 */
async function componiFoglio(casella = null) {
    const r = fogliScritti();

    if (!r || !vista?.ComponiRiquadro) return null;

    const largo = r.maxX - r.minX;
    const alto = r.maxY - r.minY;
    const k = casella
        ? casella / Math.max(largo, alto)
        : Math.min(
            PIXEL_PER_PUNTO,
            TELA_MASSIMA.lato / Math.max(largo, alto),
            Math.sqrt(TELA_MASSIMA.area / (largo * alto)),
        );

    const tela = await vista.ComponiRiquadro(r.minX, r.maxX, r.minY, r.maxY, k);

    disegnaAppuntiSu(
        tela.getContext('2d'),
        (p) => ({ x: (p.x - r.minX) * k, y: (r.maxY - p.y) * k }),
        k,
    );

    return tela;
}

/** L'immagine da esportare: tutti i fogli scritti, o quello che si vede. */
async function immagineDaEsportare() {
    const tela = eFoglio.value ? await componiFoglio() : null;

    return (tela ?? componiTela()).toDataURL('image/png');
}

/** Un testo sull'immagine esportata, con lo stesso alone bianco che ha a schermo. */
function scriviTestoSullaTela(pennello, t, aPixel, k) {
    const o = aPixel({ x: t.x, y: t.y });
    const d = t.dimensione * k;

    pennello.save();
    pennello.font = `600 ${d}px sans-serif`;
    pennello.textBaseline = 'alphabetic';
    pennello.lineJoin = 'round';
    pennello.lineWidth = d * 0.18;
    pennello.strokeStyle = '#ffffff';
    pennello.fillStyle = t.colore;

    righeDi(t).forEach((riga, j) => {
        const y = o.y + basaleDi(j, d);

        pennello.strokeText(riga, o.x, y);
        pennello.fillText(riga, o.x, y);
    });

    pennello.restore();
}

// --- Miniatura -----------------------------------------------------------

/**
 * La casella in cui sta la miniatura, in pixel.
 *
 * Nell'elenco occupa un quarto di questo lato: il resto è per gli schermi
 * densi e per la scheda dell'archivio, che la mostra più grande.
 */
const MINIATURA = { larghezza: 480, altezza: 360 };

/** Quanto aspettare, al massimo, che una planimetria PDF si disegni per bene. */
const ATTESA_MINIATURA = 8000;

const salvandoMiniatura = ref(false);
let miniaturaInSottofondo = false;

/**
 * Chi può comporre la miniatura: non da un link e non su una versione
 * precedente, e nella demo solo il superadmin — i visitatori non caricano
 * file, nemmeno questo (ProtezioneDemo).
 */
const puoFareMiniatura = computed(() => !props.condiviso && !versioneVecchia.value && auth.canWrite
    && (!auth.user?.demo || auth.isSuperadmin));

/**
 * La tavola come la si sta guardando, ridotta a miniatura.
 *
 * **Solo la tavola**, senza gli appunti e senza il metro: la miniatura serve a
 * riconoscere il disegno nell'elenco, e un cerchio rosso preso durante un
 * sopralluogo ci resterebbe sopra per sempre. I livelli spenti invece restano
 * spenti — è quello che si vede, ed è il modo di scegliere cosa mostrare.
 *
 * Una pagina per appunti invece **con** gli appunti accesi: senza, tutte le
 * pagine a quadretti sarebbero la stessa casella, e quello che le distingue è
 * proprio quello che ci si è scritto sopra.
 *
 * Tiene le proporzioni della tela e non ritaglia: chi ha inquadrato un
 * particolare vuole ritrovare quello, non la sua parte centrale.
 *
 * @returns {Promise<Blob|null>} null se non c'è niente da fotografare
 */
async function componiMiniatura() {
    // Un PDF fra chiedere il disegno e averlo ci mette del tempo: all'apertura
    // la tela è ancora vuota, dopo uno spostamento è l'immagine di prima
    // stirata. Una scena WebGL invece si ridisegna sul momento.
    // Un foglio di appunti si compone a parte (`componiFoglio`), su una tela
    // sua: aspettare quella a schermo non serve, e uscendo non c'è più.
    if (eFoglio.value) {
        // niente da aspettare
    } else if (vista?.quandoNitido) {
        await Promise.race([
            vista.quandoNitido(),
            new Promise((fatto) => window.setTimeout(fatto, ATTESA_MINIATURA)),
        ]);
    } else {
        vista?.Render();
    }

    // Nell'attesa la tavola può essere stata chiusa.
    // Di una pagina per appunti, tutti i fogli su cui si è scritto: la
    // miniatura non deve dipendere da dove si stava guardando.
    const tela = eFoglio.value && vista
        ? await componiFoglio(Math.max(MINIATURA.larghezza, MINIATURA.altezza) * 2)
        : vista?.GetCanvas();

    if (!tela?.width || !tela.height) return null;

    const rapporto = Math.min(MINIATURA.larghezza / tela.width, MINIATURA.altezza / tela.height, 1);
    const larghezza = Math.max(1, Math.round(tela.width * rapporto));
    const altezza = Math.max(1, Math.round(tela.height * rapporto));

    // Si scende a metà per volta. Rimpicciolire di cinque volte in un colpo
    // solo salta dei pixel, e una linea larga un pixel — in WebGL lo sono
    // tutte — compare a tratti invece che più chiara.
    let sorgente = tela;
    let l = tela.width;
    let a = tela.height;

    while (l / 2 >= larghezza && a / 2 >= altezza) {
        l = Math.round(l / 2);
        a = Math.round(a / 2);

        sorgente = ridotta(sorgente, l, a);
    }

    const fuori = ridotta(sorgente, larghezza, altezza);
    const pennello = fuori.getContext('2d');

    // Rimpicciolendo, una linea larga un pixel si stempera nel bianco che ha
    // attorno e la tavola diventa un velo grigio chiaro. Moltiplicare
    // l'immagine per se stessa scurisce i grigi e lascia il bianco bianco: le
    // linee tornano a leggersi senza toccare il fondo. Su un PDF no: lì gli
    // spessori sono quelli veri del foglio, e ricalcarli impasta le scritte.
    if (!ePdf.value) {
        pennello.globalCompositeOperation = 'multiply';
        pennello.drawImage(fuori, 0, 0);
        pennello.drawImage(fuori, 0, 0);
        pennello.globalCompositeOperation = 'source-over';
    }

    // Una tela tutta bianca non è una miniatura: è un disegno che non si è
    // ancora disegnato, o un'inquadratura sul vuoto. Salvarla vorrebbe dire
    // una casella bianca nell'elenco che nessuno rifarebbe più.
    if (tuttaBianca(pennello, larghezza, altezza)) return null;

    return new Promise((fatto) => fuori.toBlob(fatto, 'image/png'));
}

/** Una copia della tela a un'altra misura, su fondo bianco. */
function ridotta(sorgente, larghezza, altezza) {
    const copia = document.createElement('canvas');

    copia.width = larghezza;
    copia.height = altezza;

    const pennello = copia.getContext('2d');

    pennello.fillStyle = '#ffffff';
    pennello.fillRect(0, 0, larghezza, altezza);
    pennello.imageSmoothingQuality = 'high';
    pennello.drawImage(sorgente, 0, 0, larghezza, altezza);

    return copia;
}

function tuttaBianca(pennello, larghezza, altezza) {
    const punti = pennello.getImageData(0, 0, larghezza, altezza).data;

    for (let i = 0; i < punti.length; i += 4) {
        if (punti[i] < 235 || punti[i + 1] < 235 || punti[i + 2] < 235) return false;
    }

    return true;
}

/**
 * Manda la miniatura al disegno.
 *
 * Arriva qui in due modi. **Da sola**, appena aperta una tavola che non ce
 * l'ha: è la vista d'insieme, non dice niente a chi guarda e se non riesce
 * pazienza — ci riproverà la prossima apertura. Il server la prende solo se
 * nel frattempo nessuno ne ha scelta una. Oppure **per scelta**, dal pulsante:
 * si inquadra il pezzo che fa riconoscere la tavola e lo si mette al posto di
 * quella che c'era.
 */
async function salvaMiniatura({ automatica = false, sostituisci = !automatica, avvisa = true } = {}) {
    // Quella automatica non tocca il pulsante: è un lavoro di sottofondo, e un
    // pulsante che si spegne e cambia scritta («Salvo…» è più corto) fa
    // ricomporre la barra sopra la tavola, che si vede sobbalzare.
    const occupata = automatica ? miniaturaInSottofondo : salvandoMiniatura.value;

    if (occupata) return undefined;

    const id = props.disegno.id;

    if (automatica) miniaturaInSottofondo = true;
    else salvandoMiniatura.value = true;

    try {
        const immagine = await componiMiniatura();

        if (!immagine) {
            if (!automatica) annuncia('Qui non c\'è niente da mettere in miniatura.');

            return undefined;
        }

        const modulo = new FormData();

        modulo.append('immagine', immagine, 'miniatura.png');
        if (!sostituisci) modulo.append('solo_se_manca', '1');

        const { data } = await api.post(`/disegni/${id}/miniatura`, modulo);

        if (avvisa) emit('miniatura', { id, versione: data.miniatura_versione });

        if (!automatica) annuncia('Miniatura aggiornata.');

        return data.miniatura_versione;
    } catch (e) {
        if (!automatica) annuncia('Non riesco a salvare la miniatura.');

        return undefined;
    } finally {
        if (automatica) miniaturaInSottofondo = false;
        else salvandoMiniatura.value = false;
    }
}

/**
 * La miniatura di una pagina per appunti segue gli appunti.
 *
 * Su una tavola la miniatura è la tavola, e cambia solo se qualcuno la
 * sceglie. Su un foglio di appunti è quello che ci si è scritto, e la si rifà
 * **uscendo** dalla pagina, una volta sola, se nel frattempo è cambiato
 * qualcosa. Rifarla a ogni salvataggio automatico voleva dire comporre e
 * spedire un'immagine ogni pochi secondi mentre si scrive, per una casella
 * dell'elenco che in quel momento nessuno sta guardando.
 *
 * Cambiato vuol dire: un foglio arrivato salvato dal server (anche uno tolto),
 * o uno che al momento di uscire ha ancora tratti da salvare.
 */
let miniaturaDaRifare = false;

watch(() => props.disegno.lucidi, () => {
    if (!caricamento.value) miniaturaDaRifare = true;
});

/** Su questa pagina c'è già qualcosa: un foglio salvato o la sessione ripresa. */
function paginaGiaScritta() {
    return (props.disegno.lucidi ?? []).some((l) => l.tratti?.length)
        || fogli.value.some((f) => f.tratti?.length);
}

function foglioCambiato() {
    return miniaturaDaRifare || fogli.value.some((f) => f.sporco || f.inViaggio
        || (f.chiave === CHIAVE_SESSIONE && f.tratti.length));
}

const cambiandoSfondo = ref(false);

/**
 * Cambia la carta di una pagina per appunti.
 *
 * Il server riscrive il PDF; qui lo si rilegge e lo si mette al posto di
 * quello aperto **senza ricaricare la tavola** (`MotorePdf.Sostituisci`):
 * ricaricarla riporterebbe la vista a «Tutto» e ricomporrebbe gli appunti,
 * e chi cambia carta a metà di una pagina vuole restare dov'è, con quello che
 * sta scrivendo. La pagina ha la stessa misura, e i tratti restano al loro
 * posto.
 */
async function cambiaSfondo(evento) {
    const sfondo = evento.target.value;
    const id = props.disegno.id;

    if (sfondo === props.disegno.sfondo || cambiandoSfondo.value) return;

    cambiandoSfondo.value = true;

    try {
        const { data } = await api.put(`/disegni/${id}/sfondo`, { sfondo });

        // La miniatura l'ha tolta il server: era sulla carta di prima.
        emit('sfondo', { id, sfondo, dimensione: data.dimensione });
        emit('miniatura', { id, versione: null });

        const url = URL.createObjectURL(
            (await api.get(`/disegni/${id}/originale`, { responseType: 'blob' })).data
        );

        try {
            await vista?.Sostituisci({ url });
        } finally {
            URL.revokeObjectURL(url);
        }

        if (puoFareMiniatura.value) salvaMiniatura({ automatica: true, sostituisci: true });
    } catch (e) {
        // Il menu ha già mostrato la scelta nuova: torna a dire la verità.
        evento.target.value = props.disegno.sfondo;
        annuncia(e.response?.data?.errors?.sfondo?.[0] ?? e.response?.data?.message ?? 'Non riesco a cambiare lo sfondo.');
    } finally {
        cambiandoSfondo.value = false;
    }
}

/**
 * Un'immagine già composta, come file da allegare.
 *
 * **Tutto sincrono, e non è un vezzo.** `navigator.share` vuole essere chiamato
 * mentre il tocco dell'utente vale ancora: basta un `await` di troppo prima —
 * `canvas.toBlob`, per dire, che sarebbe la via naturale — e Safari lo rifiuta
 * dicendo che nessuno gliel'ha chiesto. Decodificare il base64 a mano costa
 * qualche millisecondo su mezzo megabyte e tiene il gesto attaccato al clic.
 */
function fileDaImmagine(immagine, nome) {
    const grezzo = window.atob(immagine.split(',')[1]);
    const byte = Uint8Array.from(grezzo, (c) => c.charCodeAt(0));

    return new File([byte], nome, { type: 'image/png' });
}

/** I nomi dei fogli accesi: finiscono nel cartiglio del PDF. */
function fogliVisibili() {
    return fogli.value.filter((f) => f.visibile && f.tratti.length).map((f) => f.nome);
}

/**
 * Manda l'istantanea alle applicazioni del telefono: mail, WhatsApp, quello
 * che c'è.
 *
 * È quello che serve in cantiere: si inquadra il particolare, ci si scrive
 * sopra e lo si manda all'impresa mentre si è ancora lì davanti. Passare da
 * «scarica» e poi cercare il file nella galleria sono tre passaggi in più con
 * il telefono in una mano sola.
 *
 * Si condivide **quello che si vede**: l'inquadratura corrente e i fogli accesi
 * in questo momento, esattamente come nell'immagine che si scarica.
 */
let spegniAnnuncio = 0;

function annuncia(testo) {
    annuncio.value = testo;
    salvataggio.value = testo;

    window.clearTimeout(spegniAnnuncio);
    spegniAnnuncio = window.setTimeout(() => { annuncio.value = ''; }, 6000);
}

/**
 * Apre il foglio della condivisione.
 *
 * Il pulsante non manda più direttamente alle applicazioni del telefono: da qui
 * quello che si vede può prendere strade diverse — una chat, il disco, o una
 * cosa da fare sul cantiere con l'immagine attaccata — e sono tutti modi di
 * consegnare la stessa istantanea. Sceglierla prima è un tocco in più che
 * evita di scoprire dopo che si voleva l'altra.
 *
 * L'immagine si compone **adesso**, mentre la tavola è ancora quella che
 * l'utente sta guardando: la finestra la copre, e comporla al momento della
 * scelta consegnerebbe qualcosa che non ha più davanti.
 */
function apriCondivisione() {
    if (!vista?.HasRenderer() || condividendo.value) return;

    salvataggio.value = '';
    annuncio.value = '';

    let immagine;

    try {
        immagine = componiImmagine();
    } catch (e) {
        annuncia('Non riesco a comporre l\'immagine.');

        return;
    }

    condivisione.value = {
        immagine,
        nome: nomeSicuro(),
        // Se il dispositivo sa allegare file: su parecchi browser da scrivania
        // `share` esiste ma accetta solo un indirizzo, e lì la voce racconta la
        // verità invece di promettere una cosa che non succede.
        conApp: puoAllegareFile(),
        passo: 'scelta',
        compito: null,
        // Lo stato del link si fotografa adesso, insieme all'immagine e per
        // la stessa ragione: è quello che l'anteprima mostra.
        statoLink: puoCreareLink.value ? statoCondiviso() : null,
        link: null,
        salvando: false,
        errore: '',
    };
}

/**
 * Chi può mandare fuori un link: chi scrive sul cantiere, su una tavola che
 * resta. Un temporaneo sparisce da solo dopo un giorno, e il link con lui.
 */
const puoCreareLink = computed(() => auth.canWrite && !props.disegno.temporaneo && !props.condiviso);

/** Il passo del link: si apre con l'elenco di quelli già mandati. */
async function apriLink() {
    const foglio = condivisione.value;

    if (!foglio) return;

    foglio.passo = 'link';
    foglio.errore = '';
    // Di base la versione che si sta guardando: la corrente vuol dire «sempre
    // l'ultima», che è quasi sempre quello che si intende — chi manda la
    // tavola all'impresa vuole che l'impresa veda la revisione nuova.
    foglio.link = {
        nome: '',
        versione: versioneVecchia.value ? props.versione : null,
        // I livelli che chi riceve potrà accendere e spegnere: nessuno, di
        // base. Il link resta «guarda questo» finché non si sceglie altro.
        interruttori: [],
        // Il nome con cui chi riceve vede ciascun interruttore: livello → nome.
        etichette: {},
        // I livelli che chi riceve vede: di base quelli accesi adesso.
        accesi: livelli.value.filter((l) => l.acceso).map((l) => l.nome),
        // Il metro: spento di base, chi guarda e basta non ne ha bisogno e il
        // pulsante sopra la tavola sarebbe una cosa in più da capire.
        misura: false,
        // Il link di cui si stanno cambiando i livelli: `{ id, interruttori, etichette, accesi, stato }`.
        modifica: null,
        creato: null,
        elenco: null,
        copiato: null,
        aggiornato: null,
    };

    try {
        const { data } = await api.get(`/disegni/${props.disegno.id}/link`);

        if (condivisione.value === foglio) foglio.link.elenco = data;
    } catch (e) {
        if (condivisione.value === foglio) foglio.link.elenco = [];
    }
}

async function creaLink() {
    const foglio = condivisione.value;

    if (!foglio?.link || foglio.salvando || !foglio.statoLink) return;

    foglio.salvando = true;
    foglio.errore = '';

    try {
        const { data } = await api.post(`/disegni/${props.disegno.id}/link`, {
            nome: foglio.link.nome.trim() || null,
            versione: foglio.link.versione,
            interruttori: foglio.link.interruttori,
            etichette: etichettePerIlServer(foglio.link.etichette),
            misura: foglio.link.misura,
            ...statoPerIlServer(foglio.statoLink),
            // I livelli come li ha spuntati, non come stanno a schermo.
            stato: statoConLivelli(foglio.statoLink.stato, foglio.link.accesi),
        });

        foglio.link.creato = data;
        foglio.link.elenco = [data, ...(foglio.link.elenco ?? [])];
    } catch (e) {
        foglio.errore = e.response?.data?.message ?? 'Non riesco a creare il link.';
    } finally {
        foglio.salvando = false;
    }
}

/**
 * Cambia un link già mandato, senza cambiarne l'indirizzo: la versione che
 * mostra, o — con «Come vedo ora» — livelli, inquadratura e fogli.
 */
async function aggiornaLink(link, modifiche, fatto) {
    const foglio = condivisione.value;

    if (!foglio?.link) return false;

    foglio.errore = '';

    try {
        const { data } = await api.put(`/link-disegni/${link.id}`, modifiche);

        foglio.link.elenco = foglio.link.elenco.map((l) => (l.id === data.id ? data : l));
        if (foglio.link.creato?.id === data.id) foglio.link.creato = data;
        foglio.link.aggiornato = { id: data.id, fatto };

        return true;
    } catch (e) {
        foglio.errore = e.response?.data?.message ?? 'Non riesco ad aggiornare il link.';

        return false;
    }
}

/**
 * Apre, sotto la riga del link, la scelta dei livelli che chi l'ha ricevuto
 * vede e di quelli che può accendere e spegnere. Un secondo tocco la richiude
 * senza salvare.
 *
 * Visibile è quello che il link nomina fra gli accesi, nascosto quello che
 * nomina fra gli spenti, e un livello che non nomina — arrivato dopo, con una
 * versione nuova — come nel file: è quello che vede adesso chi ha il link.
 */
function apriInterruttori(link) {
    const foglio = condivisione.value;

    if (!foglio?.link) return;

    if (foglio.link.modifica?.id === link.id) {
        foglio.link.modifica = null;

        return;
    }

    const accesi = new Set(link.stato?.accesi ?? []);
    const spenti = new Set(link.stato?.spenti ?? []);
    const nelFile = statiNelFile();

    foglio.link.modifica = {
        id: link.id,
        interruttori: [...(link.interruttori ?? [])],
        etichette: Object.fromEntries((link.etichette ?? []).map((e) => [e.livello, e.nome])),
        accesi: livelli.value
            .filter((l) => accesi.has(l.nome) || (!spenti.has(l.nome) && (nelFile.get(l.nome) ?? true)))
            .map((l) => l.nome),
        salvando: false,
    };
}

/** Livello → acceso, come nel file della tavola: vedi `componiLivelli()`. */
function statiNelFile() {
    const stati = props.disegno.layers ?? vista?.StatoIniziale?.() ?? [];

    return new Map(stati.map((l) => [l.nome, l.acceso && !l.congelato]));
}

/**
 * Lo stato di un link con i livelli spuntati: accesi quelli visibili, spenti
 * tutti gli altri di questa versione. I livelli che questa versione non ha
 * restano come il link li diceva: la versione che il link mostra può essere
 * un'altra, e lì valgono ancora.
 */
function statoConLivelli(stato, visibili) {
    const qui = new Set(livelli.value.map((l) => l.nome));
    const si = new Set(visibili);

    return {
        ...stato,
        accesi: [
            ...(stato?.accesi ?? []).filter((n) => !qui.has(n)),
            ...livelli.value.filter((l) => si.has(l.nome)).map((l) => l.nome),
        ],
        spenti: [
            ...(stato?.spenti ?? []).filter((n) => !qui.has(n)),
            ...livelli.value.filter((l) => !si.has(l.nome)).map((l) => l.nome),
        ],
    };
}

/**
 * I nomi degli interruttori come li vuole il server: coppie e non un oggetto,
 * perché il livello «0» in PHP diventerebbe una chiave intera. Quelli vuoti
 * o di livelli tolti li scarta lui.
 */
function etichettePerIlServer(etichette) {
    return Object.entries(etichette ?? {}).map(([livello, nome]) => ({ livello, nome }));
}

async function salvaInterruttori(link) {
    const modifica = condivisione.value?.link?.modifica;

    if (!modifica || modifica.id !== link.id || modifica.salvando) return;

    modifica.salvando = true;

    const modifiche = {
        interruttori: modifica.interruttori,
        etichette: etichettePerIlServer(modifica.etichette),
    };

    // Lo stato si manda intero, inquadratura compresa: è quella che il link
    // aveva, cambiano solo i livelli. Un link senza stato non c'è, ma se ci
    // fosse non si inventa un'inquadratura.
    if (link.stato?.vista) modifiche.stato = statoConLivelli(link.stato, modifica.accesi);

    if (await aggiornaLink(link, modifiche, 'interruttori')) {
        if (condivisione.value?.link?.modifica === modifica) condivisione.value.link.modifica = null;
    } else {
        modifica.salvando = false;
    }
}

function versioneDelLink(link, valore) {
    aggiornaLink(link, { versione: valore === '' ? null : Number(valore) }, 'versione');
}

async function comeVedoOra(link) {
    const foglio = condivisione.value;

    if (!foglio?.statoLink) return;
    if (!await chiedi(`Il link${link.nome ? ` «${link.nome}»` : ''} mostrerà livelli, inquadratura e appunti come li vedi adesso. Continuare?`, { si: 'Aggiorna il link' })) return;
    if (condivisione.value !== foglio) return;

    // La scelta aperta sotto il link parlava dei livelli di prima.
    if (foglio.link?.modifica?.id === link.id) foglio.link.modifica = null;

    aggiornaLink(link, statoPerIlServer(foglio.statoLink), 'stato');
}

/** Le versioni fra cui scegliere, dalla più recente: la corrente e le precedenti. */
const versioniPerLink = computed(() => [
    { numero: props.disegno.versione ?? 1, corrente: true },
    ...(props.disegno.versioni ?? []).map((v) => ({ numero: v.numero, corrente: false })),
]);

/** L'indirizzo intero, da incollare in una chat. */
function indirizzoLink(link) {
    return `${window.location.origin}/pub/disegno/${link.token}`;
}

async function copiaLink(link) {
    const foglio = condivisione.value;

    try {
        await navigator.clipboard.writeText(indirizzoLink(link));
        if (foglio?.link) foglio.link.copiato = link.id;
    } catch (e) {
        // Senza appunti (pagina non sicura, permesso negato) resta il campo
        // con l'indirizzo, da selezionare a mano.
        if (foglio) foglio.errore = 'Non riesco a copiare: seleziona l\'indirizzo e copialo a mano.';
    }
}

/**
 * Lo manda con le app del telefono. Un indirizzo, al contrario di un file, lo
 * sanno condividere anche molti browser da scrivania.
 */
function inviaLink(link) {
    navigator.share?.({
        title: nomeSicuro(),
        text: `${nomeSicuro()} — in sola lettura`,
        url: indirizzoLink(link),
    }).catch(() => {});
}

async function revocaLink(link) {
    const foglio = condivisione.value;

    if (!foglio?.link) return;
    if (!await chiedi(`Revocare il link${link.nome ? ` «${link.nome}»` : ''}? Chi l'ha ricevuto non potrà più aprire la tavola.`, { si: 'Revoca', pericolo: true })) return;
    if (condivisione.value !== foglio) return;

    try {
        await api.delete(`/link-disegni/${link.id}`);
        foglio.link.elenco = foglio.link.elenco.filter((l) => l.id !== link.id);
        if (foglio.link.creato?.id === link.id) foglio.link.creato = null;
    } catch (e) {
        foglio.errore = e.response?.data?.message ?? 'Non riesco a revocare il link.';
    }
}

/** Se il browser sa mandare un indirizzo alle app: quasi tutti i telefoni. */
const navigatorConShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

function quandoLink(link) {
    return new Date(link.created_at).toLocaleDateString('it-IT', { day: 'numeric', month: 'short', year: 'numeric' });
}

/**
 * Se questo dispositivo sa condividere un file.
 *
 * La domanda si fa con un file finto di un byte e non con l'immagine vera:
 * serve solo a sapere come etichettare le voci del foglio, e comporre mezzo
 * megabyte per una risposta sì/no sarebbe lavoro buttato.
 */
function puoAllegareFile() {
    try {
        const prova = new File([new Uint8Array(1)], 'prova.png', { type: 'image/png' });

        return navigator.canShare?.({ files: [prova] }) === true;
    } catch (e) {
        return false;
    }
}

/**
 * Manda l'istantanea alle applicazioni del telefono: mail, WhatsApp, quello
 * che c'è.
 *
 * È quello che serve in cantiere: si inquadra il particolare, ci si scrive
 * sopra e lo si manda all'impresa mentre si è ancora lì davanti.
 */
function condividiConApp() {
    const foglio = condivisione.value;

    if (!foglio || condividendo.value) return;

    let file;

    try {
        file = fileDaImmagine(foglio.immagine, `${foglio.nome}.png`);
    } catch (e) {
        foglio.errore = 'Non riesco a preparare il file.';

        return;
    }

    condivisione.value = null;
    condividendo.value = true;

    // Niente `await` fra il clic e qui: vedi `fileDaImmagine`.
    navigator.share({
        files: [file],
        title: foglio.nome,
        // Il testo lo ignorano quasi tutti quando c'è un file, ma dove passa
        // dice di cosa si tratta senza doverlo scrivere a mano.
        text: descrizioneCondivisa(),
    })
        .then(() => { annuncia('Immagine condivisa.'); })
        .catch((e) => {
            // Chi chiude il foglio di condivisione non ha sbagliato niente.
            if (e?.name === 'AbortError') return;

            annuncia('Condivisione non riuscita.');
        })
        .finally(() => { condividendo.value = false; });
}

/** L'immagine sul disco: la strada di sempre dove le applicazioni non ci sono. */
function scaricaDallaCondivisione() {
    const foglio = condivisione.value;

    if (!foglio) return;

    scarica(foglio.immagine, `${foglio.nome}.png`);
    condivisione.value = null;
    annuncia('Immagine scaricata.');
}

/**
 * Passa al secondo passo: la cosa da fare a cui attaccare questa immagine.
 *
 * L'ambito parte da **cantiere**: da una tavola annotata sul posto nasce quasi
 * sempre un controllo da fare lì — «questo parapetto non c'è» — e chi invece
 * sta alla scrivania cambia una casella.
 */
function apriCosaDaFare() {
    const foglio = condivisione.value;

    if (!foglio) return;

    foglio.passo = 'da-fare';
    foglio.errore = '';
    foglio.compito = {
        ambito: 'cantiere',
        testo: '',
        priorita: PRIORITA_PREDEFINITA,
        assegnato_a: '',
    };

    // Assegnata di partenza a chi la scrive, come nelle cose da fare del
    // cantiere: chi la scrive per un altro cambia la scelta.
    const assegnaAMe = () => {
        const io = auth.user?.id;

        if (io && foglio.compito && !foglio.compito.assegnato_a && utenti.value.some((u) => u.id === io)) {
            foglio.compito.assegnato_a = io;
        }
    };

    // Una volta sola: chi apre due volte il foglio non rifà la richiesta.
    if (utenti.value.length) {
        assegnaAMe();
    } else {
        api.get('/users')
            .then(({ data }) => { utenti.value = data; assegnaAMe(); })
            // Senza l'elenco si scrive la voce e non si assegna a nessuno, che
            // è comunque il caso più frequente: non vale un errore in faccia.
            .catch(() => {});
    }
}

/**
 * Crea la cosa da fare con l'immagine allegata.
 *
 * Va sul cantiere della tavola e non su uno scelto a mano: l'immagine è di
 * *questo* disegno, e una voce finita su un altro cantiere sarebbe un errore
 * che nessuno ritrova.
 */
async function creaCosaDaFare() {
    const foglio = condivisione.value;

    if (!foglio?.compito || foglio.salvando) return;

    const testo = foglio.compito.testo.trim();

    if (!testo) return;

    foglio.salvando = true;
    foglio.errore = '';

    try {
        const file = fileDaImmagine(foglio.immagine, `${foglio.nome}.png`);

        // Il limite è quello del server. Meglio dirlo qui, dove si può ancora
        // stringere l'inquadratura, che farsi rifiutare l'invio in inglese.
        if (file.size > 10 * 1024 * 1024) {
            throw new Error('immagine troppo grande');
        }

        const modulo = new FormData();

        modulo.append('testo', testo);
        modulo.append('ambito', foglio.compito.ambito);
        modulo.append('foto', file, file.name);

        // La priorità solo in studio: il server la rifiuta sulle voci di
        // cantiere, e mandarla vuota eviterebbe il rifiuto ma non l'equivoco.
        if (foglio.compito.ambito === 'studio') {
            modulo.append('priorita', foglio.compito.priorita);
        }

        if (foglio.compito.assegnato_a) {
            modulo.append('assegnato_a', foglio.compito.assegnato_a);
        }

        await api.post(`/cantieri/${props.disegno.cantiere_id}/cose-da-fare`, modulo);

        condivisione.value = null;
        annuncia(foglio.compito.ambito === 'studio'
            ? 'Cosa da fare in studio creata, con l\'immagine allegata.'
            : 'Cosa da fare in cantiere creata, con l\'immagine allegata.');
    } catch (e) {
        foglio.errore = e?.message === 'immagine troppo grande'
            ? 'L\'immagine supera i 10 MB: stringi l\'inquadratura e riprova.'
            : (e?.response?.data?.message || 'Non riesco a creare la cosa da fare.');
    } finally {
        foglio.salvando = false;
    }
}

/**
 * Il nome che il file si porta dietro.
 *
 * Il cantiere davanti al nome della tavola, che scaricando non servirebbe — il
 * file finisce accanto al disegno — ma condividendo sì: dall'altra parte arriva
 * in una chat piena di allegati, e «Pianta piano terra» da solo non dice di
 * quale cantiere si parli.
 *
 * Il seguito «appunti» solo se ce ne sono davvero: condividere l'inquadratura
 * nuda è un uso legittimo, e chiamarla appunti sarebbe una bugia piccola ma
 * fastidiosa per chi la riceve.
 */
function nomeSicuro() {
    const parti = [props.disegno.cantiere?.nome, props.disegno.nome].filter(Boolean).join(' - ');
    const pulito = parti.replace(/[\\/:*?"<>|]+/g, '').trim() || 'disegno';

    return fogliVisibili().length ? `${pulito} - appunti` : pulito;
}

function descrizioneCondivisa() {
    const accesi = fogliVisibili();

    return accesi.length
        ? `${props.disegno.nome} — appunti: ${accesi.join(', ')}`
        : props.disegno.nome;
}

/**
 * Scarica il disegno con dentro i fogli accesi, come layer veri.
 *
 * Non è un'immagine: è il DXF, che si riapre in CAD e ha un livello per foglio
 * — «APPUNTI - Sopralluogo 12/09» accanto a MURI e QUOTE. I tratti sono già in
 * coordinate del disegno, quindi finiscono esattamente dove stanno a schermo.
 *
 * Si mandano i fogli invece di lasciarli prendere al server perché quello di
 * **questa sessione** vive solo qui: il server non ce l'ha e non può averlo. È
 * la stessa ragione per cui il PDF degli appunti manda l'immagine.
 *
 * Da un DWG esce comunque un DXF: LibreDWG scrive solo fino a r2000, e
 * retrocedere di vent'anni il disegno di qualcuno per aggiungergli quattro
 * polilinee non è un servizio. L'originale si scarica intatto dall'elenco.
 */
async function esportaDxfConAppunti() {
    if (esportandoDxf.value) return;

    esportandoDxf.value = true;
    salvataggio.value = '';

    try {
        const risposta = await api.post(
            `/disegni/${props.disegno.id}/appunti/dxf`,
            {
                fogli: fogli.value
                    .filter((f) => f.visibile && f.tratti.length)
                    .map((f) => ({ nome: f.nome, tratti: f.tratti })),
            },
            { responseType: 'blob' },
        );

        scarica(URL.createObjectURL(risposta.data), `${props.disegno.nome} - appunti.dxf`, true);
        salvataggio.value = 'DXF con gli appunti scaricato.';
    } catch (e) {
        salvataggio.value = 'Non riesco a comporre il DXF.';
    } finally {
        esportandoDxf.value = false;
    }
}

async function esportaImmagine() {
    if (!vista?.HasRenderer()) return;

    try {
        scarica(await immagineDaEsportare(), `${props.disegno.nome} - appunti.png`);
        salvataggio.value = 'Immagine scaricata.';
    } catch (e) {
        salvataggio.value = 'Non riesco a comporre l\'immagine.';
    }
}

/**
 * Il PDF lo compone il server, che ha il cartiglio: cantiere, tavola, fogli,
 * chi esporta e quando. L'immagine invece può nascere solo qui, perché la
 * tavola la disegna il browser.
 */
async function esportaPdf() {
    if (!vista?.HasRenderer() || esportando.value) return;

    esportando.value = true;
    salvataggio.value = '';

    try {
        const risposta = await api.post(
            `/disegni/${props.disegno.id}/appunti/pdf`,
            { immagine: await immagineDaEsportare(), fogli: fogliVisibili() },
            { responseType: 'blob' },
        );

        scarica(URL.createObjectURL(risposta.data), `${props.disegno.nome} - appunti.pdf`, true);
        salvataggio.value = 'PDF scaricato.';
    } catch (e) {
        salvataggio.value = 'Non riesco a comporre il PDF.';
    } finally {
        esportando.value = false;
    }
}

function scarica(indirizzo, nome, daLiberare = false) {
    const collegamento = document.createElement('a');

    collegamento.href = indirizzo;
    collegamento.download = nome;
    collegamento.click();

    if (daLiberare) URL.revokeObjectURL(indirizzo);
}

// --- Gruppi di livelli --------------------------------------------------

const gruppi = computed(() => props.disegno.gruppi ?? []);
const inquadrature = computed(() => props.disegno.inquadrature ?? []);

/** I livelli accesi in questo momento, in ordine: è quello che si salva. */
const accesi = computed(() => livelli.value.filter((l) => l.acceso).map((l) => l.nome));

/**
 * Il gruppo che si sta guardando, se quello che è acceso combacia con uno.
 *
 * Serve a evidenziarlo: senza, dopo due clic non si sa più se si sta guardando
 * «l'idraulica» o qualcosa che le somiglia. Il confronto ignora i livelli del
 * gruppo che questa tavola non ha — la sezione ha meno roba della pianta, e un
 * gruppo ereditato resta valido lo stesso.
 */
const gruppoAttivo = computed(() => {
    const presenti = new Set(livelli.value.map((l) => l.nome));
    const acceso = new Set(accesi.value);

    return gruppi.value.find((g) => {
        const attesi = g.livelli.filter((n) => presenti.has(n));

        if (attesi.length !== acceso.size || !attesi.every((n) => acceso.has(n))) return false;
        if ((g.colori ?? 'originali') !== colori.value) return false;

        // Le trasparenze contano solo sui livelli accesi: su uno spento non si
        // vedono, e un gruppo non smette di essere «quello» per una cosa che
        // non si vede.
        const salvate = g.trasparenze ?? {};
        // I livelli a colori contano solo se la tavola è convertita: a colori
        // pieni sono tutti a colori, e la scelta non si vede.
        const aColori = new Set(g.livelli_a_colori ?? []);
        const convertita = colori.value !== 'originali';

        return livelli.value
            .filter((l) => l.acceso)
            .every((l) => (salvate[l.nome] ?? 0) === l.trasparenza
                && (!convertita || aColori.has(l.nome) === l.aColori));
    })?.id ?? null;
});

function applicaGruppo(gruppo) {
    mostraSolo(gruppo.livelli);

    // Con le trasparenze e i colori che aveva quando è stato salvato. Un
    // livello che il gruppo non nomina è opaco: il gruppo dice com'è la
    // tavola intera, non solo cosa cambia.
    const trasparenze = gruppo.trasparenze ?? {};

    const aColori = new Set(gruppo.livelli_a_colori ?? []);

    for (const livello of livelli.value) {
        livello.trasparenza = trasparenze[livello.nome] ?? 0;
        livello.aColori = aColori.has(livello.nome);
    }

    colori.value = gruppo.colori ?? 'originali';
    aspetto();
}

/** Le trasparenze di adesso, nella forma in cui si salvano: solo quelle sopra zero. */
const trasparenzeAttuali = computed(() => Object.fromEntries(
    livelli.value.filter((l) => l.trasparenza > 0).map((l) => [l.nome, l.trasparenza]),
));

/**
 * L'esempio nel campo del nome cambia con quello che si sta battezzando: un
 * esempio sbagliato è peggio di nessun esempio, perché fa scrivere la cosa
 * sbagliata.
 */
const segnaposto = computed(() => ({
    gruppo: 'Es. Idraulica',
    inquadratura: 'Es. Bagno primo piano',
    lucido: 'Es. Sopralluogo 12 marzo',
}[battesimo.value?.tipo] ?? ''));

/** Chi ha scritto un foglio e quando: sta nel titolo, non in una riga in più. */
function firmaDi(foglio) {
    if (!foglio.id) {
        return auth.canWrite
            ? 'Appunti nuovi: si salvano da soli sulla tavola col nome della data, che puoi cambiare. Tocca per scriverci.'
            : 'Appunti di questa sessione: restano nel tuo browser. Tocca per scriverci.';
    }

    const quando = foglio.quando ? new Date(foglio.quando).toLocaleDateString('it-IT') : null;
    const firma = [foglio.scrittoDa ?? 'senza firma', quando].filter(Boolean).join(', ');

    return `${firma} — tocca per scriverci`;
}

function chiediNome(tipo, gruppo = null) {
    apriSezione(tipo === 'gruppo' ? 'gruppi' : 'inquadrature');
    battesimo.value = {
        tipo,
        id: gruppo?.id ?? null,
        nome: gruppo?.nome ?? '',
    };
}

function confermaNome() {
    const nome = battesimo.value.nome.trim();
    const destinazione = battesimo.value.tipo === 'lucido' && battesimo.value.verso
        ? fogli.value.find((f) => f.id === battesimo.value.verso)
        : null;

    if (!nome && !destinazione) return;

    if (battesimo.value.tipo === 'lucido') {
        const foglio = fogli.value.find((f) => f.chiave === battesimo.value.chiave);

        if (foglio) {
            if (foglio.id) {
                inviaFoglio(foglio, { nome });
            } else if (destinazione) {
                // In coda a quelli che c'erano, compresi quelli non ancora
                // salvati: il foglio si riscrive intero, e così ci finisce
                // tutto quello che si vede.
                const tratti = [...trattiDaMandare(destinazione), ...trattiDaMandare(foglio)];

                // La sessione si svuota quando il disegno conferma, come per
                // un foglio nuovo: vedi `componiFogli`.
                promessoAlDisegno = { nome: destinazione.nome, tratti: tratti.length, daSessione: foglio.tratti.length };
                inviaFoglio(destinazione, { tratti });
                salvataggio.value = `Aggiungo a «${destinazione.nome}»…`;
            } else {
                // Il foglio di sessione si svuota solo quando il disegno
                // risponde di averlo preso: vedi `componiFogli`.
                promessoAlDisegno = { nome, tratti: foglio.tratti.length, daSessione: foglio.tratti.length };
                foglio.inViaggio = true;
                emit('salva-lucido', {
                    disegno: props.disegno.id,
                    nome,
                    tratti: trattiDaMandare(foglio),
                    fatto: (riuscito) => {
                        const adesso = fogli.value.find((f) => f.chiave === CHIAVE_SESSIONE) ?? foglio;

                        adesso.inViaggio = false;

                        if (riuscito) segnaSalvato();
                        // Un nome rifiutato non deve fermare per sempre il
                        // salvataggio da solo, che aspetta questo.
                        else promessoAlDisegno = null;
                    },
                });
                salvataggio.value = `Salvo «${nome}»…`;
            }
        }
    } else if (battesimo.value.tipo === 'gruppo') {
        // Un gruppo esistente si risalva con i livelli accesi adesso: è il modo
        // in cui si corregge, visto che è così che è nato.
        // Insieme ai livelli accesi, come si stanno guardando: trasparenze e
        // colori. È il gruppo per intero, come lo si vede adesso.
        const aspettoGruppo = {
            trasparenze: trasparenzeAttuali.value,
            colori: colori.value,
            livelli_a_colori: livelli.value.filter((l) => l.aColori).map((l) => l.nome),
        };

        if (battesimo.value.id) emit('aggiorna-gruppo', { id: battesimo.value.id, nome, livelli: accesi.value, ...aspettoGruppo });
        else emit('salva-gruppo', { nome, livelli: accesi.value, ...aspettoGruppo });
    } else if (battesimo.value.id) {
        // Come un gruppo: si risalva con quello che si guarda adesso.
        emit('aggiorna-inquadratura', { id: battesimo.value.id, nome, ...inquadraturaCorrente() });
    } else {
        emit('salva-inquadratura', { nome, ...inquadraturaCorrente() });
    }

    battesimo.value = null;
}

// --- Inquadrature --------------------------------------------------------

/**
 * Il rettangolo che si sta guardando, in coordinate del disegno.
 *
 * L'origine si riaggiunge perché il visualizzatore lavora traslato — sposta
 * tutto vicino allo zero per non perdere precisione sui numeri grandi di un
 * CAD — e quella traslazione dipende dal file. Salvarla renderebbe
 * l'inquadratura inservibile su ogni altra tavola.
 */
function inquadraturaCorrente() {
    const camera = vista.GetCamera();
    const origine = vista.GetOrigin();
    const larghezza = (camera.right - camera.left) / camera.zoom;
    const altezza = (camera.top - camera.bottom) / camera.zoom;

    return {
        min_x: camera.position.x - larghezza / 2 + origine.x,
        max_x: camera.position.x + larghezza / 2 + origine.x,
        min_y: camera.position.y - altezza / 2 + origine.y,
        max_y: camera.position.y + altezza / 2 + origine.y,
    };
}

function applicaInquadratura(inquadratura) {
    const origine = vista?.GetOrigin();

    if (!origine) return;

    // Nessun margine: il rettangolo salvato è già quello che si vuole vedere.
    vista.FitView(
        inquadratura.min_x - origine.x, inquadratura.max_x - origine.x,
        inquadratura.min_y - origine.y, inquadratura.max_y - origine.y,
        0,
    );
    vista.Render();
}

// --- Link in sola lettura ----------------------------------------------

/**
 * Quello che si sta guardando, nella forma in cui il link lo conserva.
 *
 * I livelli si scrivono tutti e due, accesi e spenti: un livello che non c'è
 * in nessuno dei due elenchi — arrivato con una versione nuova della tavola —
 * resta come nel file, invece di sparire perché il link non lo conosceva.
 *
 * I fogli di appunti vanno per riferimento, non per copia: il link li segue,
 * e un foglio corretto o eliminato si vede corretto o sparisce anche da lì.
 * Per la stessa ragione ci vanno solo quelli salvati, e di quelli la versione
 * salvata: il foglio di sessione e le modifiche non ancora salvate il server
 * non li ha, e `avviso` lo dice prima di creare il link.
 *
 * Il rettangolo è quello dello schermo di chi condivide; chi apre il link su
 * un telefono, che è stretto e alto, se lo vede adattato: `FitView` lo fa
 * stare tutto, e intorno c'è un po' di disegno in più.
 */
function statoCondiviso() {
    const visibili = fogli.value.filter((f) => f.visibile && f.tratti.length);
    const fuori = visibili.filter((f) => !f.id || f.sporco);

    return {
        stato: {
            accesi: livelli.value.filter((l) => l.acceso).map((l) => l.nome),
            spenti: livelli.value.filter((l) => !l.acceso).map((l) => l.nome),
            trasparenze: trasparenzeAttuali.value,
            colori: colori.value,
            livelli_a_colori: livelli.value.filter((l) => l.aColori).map((l) => l.nome),
            vista: inquadraturaCorrente(),
        },
        lucidi: visibili.filter((f) => f.id).map((f) => f.id),
        avviso: fuori.length
            ? `${fuori.map((f) => `«${f.nome}»`).join(', ')}: ${fuori.length === 1 ? 'non è salvato' : 'non sono salvati'}`
              + ' sulla tavola, e nel link non ci va' + (fuori.length === 1 ? '' : 'nno') + ' — o ci va l\'ultima versione salvata.'
            : '',
    };
}

/** Lo stato senza l'avviso, che serve a chi condivide e non al server. */
function statoPerIlServer(stato) {
    const { avviso, ...resto } = stato;

    return resto;
}

/**
 * Riapplica lo stato del link, all'apertura e quando chi guarda vuole tornare
 * al punto da cui è partito.
 *
 * Accesi quelli nominati come accesi, spenti quelli nominati come spenti, e
 * gli altri come nel file; poi trasparenze e colori, come per un gruppo.
 */
function applicaStatoCondiviso() {
    const stato = props.condiviso?.stato;

    if (!stato) return;

    if (Array.isArray(stato.accesi)) {
        const accesi = new Set(stato.accesi);
        const spenti = new Set(stato.spenti ?? []);
        const trasparenze = stato.trasparenze ?? {};
        const aColori = new Set(stato.livelli_a_colori ?? []);

        for (const livello of livelli.value) {
            const prima = livello.acceso;

            if (accesi.has(livello.nome)) livello.acceso = true;
            else if (spenti.has(livello.nome)) livello.acceso = false;
            if (livello.acceso !== prima) applica(livello);

            livello.trasparenza = trasparenze[livello.nome] ?? 0;
            livello.aColori = aColori.has(livello.nome);
        }

        colori.value = stato.colori ?? 'originali';
        aspetto();
        vista.Render();
    }

    if (stato.vista) applicaInquadratura(stato.vista);
}

/**
 * I livelli che chi guarda dal link può accendere e spegnere, nell'ordine
 * scelto da chi l'ha mandato. Quelli che la versione mostrata non ha non
 * diventano pulsanti: un interruttore che non fa niente è peggio di nessuno.
 * Ciascuno col nome che gli ha dato chi l'ha mandato, se gliene ha dato uno.
 */
const interruttoriCondivisi = computed(() => {
    const nomi = props.condiviso?.interruttori ?? [];

    if (!nomi.length) return [];

    const perNome = new Map(livelli.value.map((l) => [l.nome, l]));
    const etichette = new Map((props.condiviso?.etichette ?? []).map((e) => [e.livello, e.nome]));

    return nomi
        .filter((n) => perNome.has(n))
        .map((n) => ({ livello: perNome.get(n), etichetta: etichette.get(n) || perNome.get(n).etichetta }));
});

/** La finestra con tutti gli interruttori, per chi non vuole scorrere la riga. */
const interruttoriAperti = ref(false);

// --- Schermo intero ------------------------------------------------------

/**
 * Una tavola sta stretta in mezza pagina, e in cantiere si guarda da un
 * telefono. A schermo intero ci va tutto il visualizzatore — barra e livelli
 * compresi — perché spegnere un livello mentre si guarda un particolare è
 * proprio quello che si fa.
 */
async function commutaSchermoIntero() {
    if (inFinestra.value) return esciFinestra();

    entraFinestra();

    // Su tablet e telefoni lo schermo intero vero nasconde la barra del
    // sistema, e con lei l'ora e la batteria: in cantiere si guardano
    // continuamente, e uscire per vederle è una seccatura. Lì la tavola copre
    // la finestra dell'applicazione e basta — installata, è quasi tutto lo
    // schermo. Vale anche per l'iPhone, che lo schermo intero non lo concede.
    if (window.matchMedia('(pointer: coarse)').matches) return;

    try {
        // Va a schermo intero la pagina, con la tavola che la copre, e non il
        // visualizzatore da solo: il browser mostra soltanto l'elemento
        // ingrandito, e il pannello delle foto — come ogni finestra che vive
        // fuori da qui — resterebbe invisibile dietro.
        await document.documentElement.requestFullscreen();
    } catch (e) {
        // Il browser può non concederlo: la tavola copre comunque la pagina, e
        // non è il caso di spaventare nessuno con un errore.
    }
}

/** Il browser è uscito dallo schermo intero per conto suo: con Esc, di solito. */
function segnaSchermoIntero() {
    if (document.fullscreenElement || !inFinestra.value) return;

    // Con una finestra aperta la tavola resta grande: Chrome esce dallo schermo
    // intero anche solo per scegliere un file o chiedere una conferma, e chi
    // sta aggiungendo una foto non ha chiesto di rimpicciolire il disegno.
    if (document.querySelector('.modal-backdrop')) return;

    esciFinestra();
}

function entraFinestra() {
    inFinestra.value = true;
    aSchermoIntero.value = true;
    document.body.classList.add('disegno-schermo-intero');
}

function esciFinestra() {
    inFinestra.value = false;
    aSchermoIntero.value = false;
    document.body.classList.remove('disegno-schermo-intero');
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
}

// A sé e non con gli altri ascolti della tavola, che si saltano quando il
// disegno non parte: da qui si deve poter uscire comunque.
onMounted(() => document.addEventListener('fullscreenchange', segnaSchermoIntero));
onBeforeUnmount(() => {
    document.removeEventListener('fullscreenchange', segnaSchermoIntero);
    // A schermo intero c'è la pagina, che resta: chiudendo la tavola non si
    // uscirebbe da sé.
    if (inFinestra.value) esciFinestra();
});

/*
 * La barra e le opzioni dello strumento stanno sopra il disegno,
 * sovrapposte — nella pagina come a schermo intero — e quanto scendono cambia di continuo. Il disegno non
 * lo deve sapere — è il motivo per cui sono sovrapposte — ma due cose sì: il
 * pannello dei livelli, che altrimenti avrebbe la testa sotto la barra, e il
 * suggerimento del metro, che sta in cima alla tavola. Si misura qui e si
 * passa in CSS (`--alto-barra`, `--alto-sopra`), in pixel dalla cima della
 * tavola. Cambia solo il riempimento del pannello, che è largo sempre uguale:
 * la tela non si muove.
 */
const barraStrumenti = ref(null);
const opzioniStrumento = ref(null);
const altoBarra = ref(0);
const altoSopra = ref(0);
const largo = ref(0);
let osservaSopra = null;

function misuraSopra() {
    const area = contenitore.value?.querySelector(':scope > .area');
    if (!area || !barraStrumenti.value) return;

    const cima = area.getBoundingClientRect().top;
    const finoBarra = barraStrumenti.value.getBoundingClientRect().bottom;
    const opzioni = opzioniStrumento.value?.getBoundingClientRect();
    // Le opzioni vuote non si vedono e hanno altezza zero: non contano.
    const finoOpzioni = opzioni?.height ? opzioni.bottom : finoBarra;

    // La larghezza della tela e non del visualizzatore: accanto, nella pagina
    // e sugli schermi larghi, c'è il pannello dei livelli, e la barra non deve
    // finirgli sopra. La tela si stringe quando il pannello si apre, e
    // l'osservatore la vede.
    largo.value = tela.value?.clientWidth ?? 0;
    altoBarra.value = Math.max(0, Math.round(finoBarra - cima));
    altoSopra.value = Math.max(0, Math.round(Math.max(finoBarra, finoOpzioni) - cima));
}

onMounted(() => {
    if (!barraStrumenti.value || typeof ResizeObserver === 'undefined') return;

    osservaSopra = new ResizeObserver(misuraSopra);
    osservaSopra.observe(barraStrumenti.value);
    if (tela.value) osservaSopra.observe(tela.value);
    if (opzioniStrumento.value) osservaSopra.observe(opzioniStrumento.value);
    misuraSopra();
});

// Entrando e uscendo dallo schermo intero la barra può restare della stessa
// misura, e l'osservatore allora tace: ma i margini attorno alla tavola sono
// cambiati, e con loro dove finisce la barra rispetto alla cima.
watch(aSchermoIntero, () => nextTick(misuraSopra));

// --- Metro: conversioni, aggancio, misura ------------------------------

/**
 * Da pixel della tela a coordinate del disegno, e ritorno.
 *
 * Passano dalla camera invece che da un conto fatto a mano perché la rotellina
 * cambia `zoom` senza toccare i bordi della camera: un conto basato solo su
 * quelli sbaglierebbe tutto appena si ingrandisce.
 */
function versoDisegno(px, py) {
    const t = vista.GetCanvas();
    const v = new three.Vector3(
        (px / t.clientWidth) * 2 - 1,
        -(py / t.clientHeight) * 2 + 1,
        1,
    ).unproject(vista.GetCamera());

    return { x: v.x, y: v.y };
}

function versoSchermo(punto) {
    const t = vista.GetCanvas();
    const v = new three.Vector3(punto.x, punto.y, 0).project(vista.GetCamera());

    return {
        x: ((v.x + 1) / 2) * t.clientWidth,
        y: ((1 - v.y) / 2) * t.clientHeight,
    };
}

/**
 * L'indice dei vertici a cui il metro si aggancia.
 *
 * Le coordinate si prendono dalla geometria già caricata nella scena, non dal
 * DXF: quello, dopo la lettura, il visualizzatore lo butta via — e tenerlo
 * vorrebbe dire il doppio della memoria per un disegno grande.
 *
 * Restano fuori i blocchi ripetuti (porte, sanitari, arredi): la loro geometria
 * è in coordinate locali e va composta con la trasformazione di ogni copia. Su
 * una pianta l'ossatura — muri, spigoli, polilinee — è quasi sempre geometria
 * piena, e quella si aggancia.
 *
 * Una griglia e non un semplice elenco perché l'aggancio si calcola anche
 * mentre il dito si muove: su una tavola da duecentomila vertici scorrerli
 * tutti a ogni movimento farebbe scattare il puntatore.
 */
function costruisciIndice() {
    const coordinate = [];

    // Anche il livello di riserva della libreria: ci finisce quello che sta su
    // un livello che il file non dichiara, e non è nell'elenco dei livelli.
    // Senza, su quei disegni il metro non si agganciava a niente.
    const strati = [...vista.layers.values()];

    if (vista.defaultLayer && !strati.includes(vista.defaultLayer)) strati.push(vista.defaultLayer);

    for (const strato of strati) {
        for (const oggetto of strato.objects) {
            // Spento o congelato: agganciarsi a uno spigolo che non si vede
            // sarebbe un misura presa alla cieca.
            if (!oggetto.visible || !oggetto.parent) continue;

            const attributi = oggetto.geometry?.attributes;
            const posizione = attributi?.position;

            if (!posizione || posizione.itemSize !== 2) continue;
            if (attributi.instanceTransform || attributi.instanceTransform0) continue;

            const a = posizione.array;
            for (let i = 0; i + 1 < a.length; i += 2) coordinate.push(a[i], a[i + 1]);
        }
    }

    punti = Float64Array.from(coordinate);
    celle = new Map();

    const limiti = vista.GetBounds();
    const diagonale = limiti
        ? Math.hypot(limiti.maxX - limiti.minX, limiti.maxY - limiti.minY)
        : 1;

    latoCella = Math.max(diagonale / 256, Number.MIN_VALUE);

    for (let i = 0; i < punti.length; i += 2) {
        const chiave = `${Math.floor(punti[i] / latoCella)},${Math.floor(punti[i + 1] / latoCella)}`;
        const dentro = celle.get(chiave);

        if (dentro) dentro.push(i);
        else celle.set(chiave, [i]);
    }

    indiceDaRifare = false;
}

/** Il vertice più vicino entro il raggio, oppure null: si misura anche a mano libera. */
function agganciaVicino(punto, raggio) {
    if (indiceDaRifare) costruisciIndice();
    if (!celle || celle.size === 0) return null;

    const passo = Math.max(1, Math.ceil(raggio / latoCella));
    const cx = Math.floor(punto.x / latoCella);
    const cy = Math.floor(punto.y / latoCella);

    let migliore = null;
    let minima = raggio * raggio;

    for (let dx = -passo; dx <= passo; dx++) {
        for (let dy = -passo; dy <= passo; dy++) {
            const dentro = celle.get(`${cx + dx},${cy + dy}`);
            if (!dentro) continue;

            for (const i of dentro) {
                const sx = punti[i] - punto.x;
                const sy = punti[i + 1] - punto.y;
                const d = sx * sx + sy * sy;

                if (d <= minima) {
                    minima = d;
                    migliore = { x: punti[i], y: punti[i + 1] };
                }
            }
        }
    }

    return migliore;
}

/** Quanto vale, in unità del disegno, un pixel dello schermo alla vista corrente. */
function unitaPerPixel() {
    const camera = vista.GetCamera();

    return (camera.right - camera.left) / camera.zoom / vista.GetCanvas().clientWidth;
}

function prendi(quale) {
    strumento.value = strumento.value === quale ? null : quale;

    // Il metro si prende e si posa: posandolo si porta via anche la misura,
    // altrimenti resterebbe disegnata sopra la tavola senza più un modo di
    // toglierla che non sia riaprire il disegno.
    if (strumento.value !== 'metro') azzeraMisura();

    // Un tratto lasciato a metà non sopravvive al cambio di strumento.
    if (!trascinaStrumento.value) {
        fermaTrattoVivo();
        premuto = false;
    }

    // Posando la penna il dito torna a spostare la tavola, e riprendendola no.
    comandiDelVisualizzatore();

    indiceDaRifare = true;
    spentoDiRecente.value = null;

    // Prendere o posare uno strumento ricomincia da zero anche i gesti: un dito
    // rimasto segnato come appoggiato non deve bloccare lo strumento nuovo, e
    // spegnere e riaccendere il metro deve bastare a rimetterlo in piedi.
    appoggiati.clear();
    inizioGesto.clear();
    gestoMultiplo = false;
}

function azzeraMisura() {
    misura.value = null;
    aggancio.value = null;
    cursore.value = null;
    // Col mirino la tavola non si è mossa: lo spigolo sotto c'è ancora.
    aggiornaMirino();
}

/**
 * Quanti pixel attorno al punto il metro cerca uno spigolo.
 *
 * Dodici per il mouse, come sempre. Meno per la penna, che ha una punta vera:
 * con un raggio largo, su una pianta fitta lo spigolo «vicino» è spesso quello
 * accanto a quello voluto. Di più sotto il mirino, che si porta a mano e che
 * deve poter prendere uno spigolo senza inseguirlo al pixel.
 */
function raggioAggancio(tipo) {
    if (tipo === 'pen') return 8;
    if (tipo === 'touch') return 20;

    return 12;
}

function seguiPuntatore(e) {
    if (!(misurando.value || segnandoComune.value) || !vista) return;

    // Col mirino il dito sposta la tavola e basta: il punto è quello in mezzo,
    // e lo rimette a posto `aggiornaMirino` a ogni spostamento.
    if (e.pointerType === 'touch' && conMirino.value) return;

    const t = vista.GetCanvas();
    const rettangolo = t.getBoundingClientRect();
    const punto = versoDisegno(e.clientX - rettangolo.left, e.clientY - rettangolo.top);

    cursore.value = punto;
    aggancio.value = agganciaVicino(punto, unitaPerPixel() * raggioAggancio(e.pointerType));
}

/** Il centro della tavola, in coordinate del disegno: è dove sta il mirino. */
function centroTela() {
    const t = vista.GetCanvas();

    return versoDisegno(t.clientWidth / 2, t.clientHeight / 2);
}

/** Rimette il punto sotto il mirino, dopo che la tavola gli è scivolata sotto. */
function aggiornaMirino() {
    if (!conMirino.value || !vista?.HasRenderer() || caricamento.value) return;

    const centro = centroTela();

    cursore.value = centro;
    aggancio.value = agganciaVicino(centro, unitaPerPixel() * raggioAggancio('touch'));
}

watch(conMirino, (acceso) => {
    if (acceso) aggiornaMirino();
});

// La tavola appena aperta ha già annunciato la sua inquadratura mentre era
// ancora «in caricamento»: il mirino va messo a posto quando finisce.
watch(caricamento, (inCorso) => {
    if (!inCorso) aggiornaMirino();
});

/** Porta un punto del disegno sotto il mirino, senza cambiare ingrandimento. */
function centraSu(punto) {
    const camera = vista.GetCamera();

    vista.SetView(punto, (camera.right - camera.left) / camera.zoom);
    vista.Render();
    aggiornaMirino();
}

/** Il primo estremo, poi il secondo; il terzo ricomincia una misura nuova. */
function posaPunto(punto) {
    // Solo col metro in mano: un punto posato con un altro strumento
    // farebbe comparire una misura che nessuno ha chiesto.
    if (!misurando.value) return;

    if (!misura.value || misura.value.b) misura.value = { a: punto, b: null };
    else misura.value = { a: misura.value.a, b: punto };
}

/** «Posa il punto»: quello sotto il mirino, agganciato se c'è uno spigolo. */
function posaAlMirino() {
    if (!vista?.HasRenderer()) return;

    posaPunto(aggancio.value ?? centroTela());
}

// --- Punti delle fotografie -------------------------------------------

/** I segni dei punti si possono nascondere: su una tavola fitta coprono. */
const mostraPunti = ref(true);

/** Etichette e giorno scelti nella striscia: valgono anche per i segni. */
const filtroFoto = usaFiltroFoto(() => props.puntiFoto);

/** Il punto della foto da cui si è chiesto «sulla tavola», da evidenziare. */
const puntoCercato = ref(null);

function evidenziato(punto) {
    return punto.id === (puntoCercato.value ?? props.puntoEvidenziato);
}

/** Porta la vista sul punto di una foto, all'ingrandimento che c'è già. */
function mostraPuntoDellaFoto(punto) {
    if (!vista?.HasRenderer()) return;

    puntoCercato.value = punto.id;
    centraSu(puntoInScena(punto));
    segnaInquadratura();
}

/** Col filtro acceso il pannello del punto riceve anche quali foto mostrare. */
function apriPuntoFoto(punto) {
    emit('apri-punto-foto', punto, filtroFoto.attivo.value ? filtroFoto.perPunto.value.get(punto.id) ?? [] : null);
}

/**
 * Un punto foto nelle coordinate della scena.
 *
 * Sui disegni di CAD dxf-viewer sottrae a tutto un'origine (vedi
 * `versoLocale`), mentre il punto è salvato nelle coordinate del file: senza
 * il passaggio, le foto dell'app finivano lontano dal disegno. I punti posati
 * dal web prima della correzione (`coordinate_locali`) sono già della scena.
 */
function puntoInScena(punto) {
    if (punto.coordinate_locali) return { x: punto.x, y: punto.y };

    const origine = vista.GetOrigin() ?? { x: 0, y: 0 };

    return { x: punto.x - origine.x, y: punto.y - origine.y };
}

/**
 * I punti, portati a schermo.
 *
 * Non stanno nel gruppo con la matrice come i tratti: sono pulsanti, e un
 * pulsante deve restare grande quanto un dito a qualunque ingrandimento.
 * Si riproiettano quando la vista cambia, cioè a ogni `inquadratura`: sono
 * pochi, e proiettare una decina di punti non costa niente.
 */
const segniPunti = computed(() => {
    inquadratura.value;

    if (!props.puntiFoto || !mostraPunti.value || caricamento.value || !vista?.HasRenderer()) return [];

    const t = vista.GetCanvas();

    const filtrato = filtroFoto.attivo.value;

    return props.puntiFoto
        .filter((punto) => !filtrato || filtroFoto.perPunto.value.has(punto.id))
        .map((punto) => {
            const posto = puntoInScena(punto);
            const s = versoSchermo(posto);
            const quante = filtrato ? filtroFoto.perPunto.value.get(punto.id).length : punto.foto?.length ?? 0;
            return { punto, quante, ...s, cono: conoSchermo(punto, posto, s) };
        })
        .filter((s) => s.x > -LUNGHEZZA_CONO && s.y > -LUNGHEZZA_CONO
            && s.x < t.clientWidth + LUNGHEZZA_CONO && s.y < t.clientHeight + LUNGHEZZA_CONO);
});

// --- Punti comuni con le altre tavole ----------------------------------

/**
 * Vero mentre si segna un punto comune: si aggancia agli spigoli come il
 * metro, perché dallo stesso spigolo si passa sull'altra tavola. Il riquadro
 * no: i suoi angoli stanno nel bianco fra un piano e l'altro.
 */
const segnandoComune = computed(() => strumento.value === 'comune' && !riquadrando.value);

/** Il pannello sceglie cosa segnare, e lo strumento lo segue. */
watch(() => props.puntiComuni?.daSegnare ?? null, (cosa) => {
    if (!!cosa !== (strumento.value === 'comune')) prendi('comune');
    if (!cosa) aggancio.value = null;
});

// Preso un altro strumento, o premuto Esc: il pannello non aspetta più il tocco.
watch(strumento, (adesso, prima) => {
    if (prima === 'comune' && props.puntiComuni?.daSegnare) emit('smetti-comune');
});

// Dal punto C al riquadro lo strumento resta lo stesso, e `prendi` non passa:
// il dito va tolto alla tavola, o restituito, da qui.
watch(riquadrando, () => {
    fermaTrattoVivo();
    premuto = false;
    aggancio.value = null;
    comandiDelVisualizzatore();
});

/**
 * La zona di un piano si tira come la selezione di un CAD: si preme su un
 * angolo, si trascina, si lascia sull'altro.
 *
 * Prima erano due tocchi. Un clic in cui il mouse scivolava di qualche pixel
 * passava per uno spostamento della tavola e l'angolo si perdeva; e del primo
 * angolo, anche preso, a schermo non si vedeva niente.
 */
function zonaGiu(e) {
    gestoZona = { schermo: schermoDaEvento(e), a: puntoDaEvento(e) };
    zonaTirata.value = null;
}

function zonaMuovi(e) {
    zonaTirata.value = { a: gestoZona.a, b: puntoDaEvento(e) };
}

function zonaSu(e) {
    const { schermo, a } = gestoZona;
    const qui = schermoDaEvento(e);
    const b = puntoDaEvento(e);

    gestoZona = null;
    zonaTirata.value = null;

    // Un tocco secco, o una riga: non è una zona, e si resta pronti a tirarla.
    if (Math.min(Math.abs(qui.x - schermo.x), Math.abs(qui.y - schermo.y)) < 8) {
        annuncia('Tieni premuto e trascina fino all\'angolo opposto.');

        return;
    }

    const o = vista.GetOrigin() ?? { x: 0, y: 0 };

    emit('riquadra-comune', {
        min_x: Math.min(a.x, b.x) + o.x, min_y: Math.min(a.y, b.y) + o.y,
        max_x: Math.max(a.x, b.x) + o.x, max_y: Math.max(a.y, b.y) + o.y,
    });
}

/** Il pannello sta nella pagina, sopra la tavola: a schermo intero non si vedrebbe. */
function apriPuntiComuni() {
    if (inFinestra.value) esciFinestra();

    emit('punti-comuni');
}

function segnaComune(posizione, puntatore) {
    const punto = (segnandoComune.value && agganciaVicino(posizione, unitaPerPixel() * raggioAggancio(puntatore))) || posizione;
    const origine = vista.GetOrigin() ?? { x: 0, y: 0 };

    emit('segna-comune', { x: punto.x + origine.x, y: punto.y + origine.y });
}

const segniComuni = computed(() => {
    inquadratura.value;

    if (!props.puntiComuni || caricamento.value || !vista?.HasRenderer()) return null;

    // Mentre se ne tira uno nuovo si vede quello, al posto del vecchio.
    const z = zonaTirata.value;
    const r = props.puntiComuni.riquadro;
    const angoli = z
        ? [z.a, { x: z.b.x, y: z.a.y }, z.b, { x: z.a.x, y: z.b.y }]
        : r && [[r.min_x, r.min_y], [r.max_x, r.min_y], [r.max_x, r.max_y], [r.min_x, r.max_y]]
            .map(([x, y]) => puntoInScena({ x, y }));

    return {
        punti: Object.entries(props.puntiComuni.punti).map(([nome, p]) => ({ nome, ...versoSchermo(puntoInScena(p)) })),
        // Quattro angoli e non un rettangolo: la vista può essere girata.
        riquadro: angoli && angoli
            .map(versoSchermo)
            .map((s) => `${s.x},${s.y}`)
            .join(' '),
    };
});

/** Lo spostamento fra la scena e il file: lo sa solo chi ha la tavola aperta. */
defineExpose({ origine: () => (caricamento.value ? null : vista?.GetOrigin() ?? { x: 0, y: 0 }) });

/** Lunghezza del cono ottico sullo schermo, in pixel: resta uguale a ogni ingrandimento. */
const LUNGHEZZA_CONO = 64;

/**
 * Il cono ottico di un punto, come tracciato SVG in pixel dello schermo.
 *
 * `direzione` è in gradi antiorari dall'asse +X del disegno (la scrive l'app
 * CantiereBoard Foto, la legge Wedge col segno cambiato). Invece di
 * ribaltare l'angolo a mano si proietta un secondo punto lungo la direzione:
 * così il cono resta giusto anche con la vista ruotata.
 */
function conoSchermo(punto, posto, s) {
    if (punto.direzione === null || punto.direzione === undefined) return null;

    const r = (punto.direzione * Math.PI) / 180;
    const avanti = versoSchermo({ x: posto.x + Math.cos(r), y: posto.y + Math.sin(r) });
    const centro = Math.atan2(avanti.y - s.y, avanti.x - s.x);
    const meta = ((punto.apertura || 60) * Math.PI) / 360;
    const a = { x: s.x + LUNGHEZZA_CONO * Math.cos(centro - meta), y: s.y + LUNGHEZZA_CONO * Math.sin(centro - meta) };
    const b = { x: s.x + LUNGHEZZA_CONO * Math.cos(centro + meta), y: s.y + LUNGHEZZA_CONO * Math.sin(centro + meta) };
    const grande = meta * 2 > Math.PI ? 1 : 0;

    return `M ${s.x} ${s.y} L ${a.x} ${a.y} A ${LUNGHEZZA_CONO} ${LUNGHEZZA_CONO} 0 ${grande} 1 ${b.x} ${b.y} Z`;
}

/**
 * Un tocco con lo strumento delle foto: si posa un punto lì.
 *
 * L'anteprima — il pezzo di tavola attorno al punto, con il segno sopra — si
 * fotografa **adesso**, con la vista che chi tocca ha davanti: è quella con
 * cui ha scelto il punto, quindi è anche quella che lo fa riconoscere. La
 * cronologia la mostra accanto alle foto.
 */
async function posaPuntoFoto(punto) {
    const origine = vista.GetOrigin() ?? { x: 0, y: 0 };
    const anteprima = await componiAnteprimaPunto(punto);

    prendi('foto');
    // Col filtro acceso il punto nuovo, ancora vuoto, non si vedrebbe.
    filtroFoto.azzera();
    puntoCercato.value = null;
    // Si salva nelle coordinate del file, non della scena: vedi `puntoInScena`.
    emit('posa-punto-foto', { x: punto.x + origine.x, y: punto.y + origine.y, anteprima });
}

/** Il pezzo di tavola attorno al punto: 4:3, con il segno al suo posto. */
function componiAnteprimaPunto(punto) {
    if (!vista?.HasRenderer()) return Promise.resolve(null);

    vista.Render();

    const tela = vista.GetCanvas();
    const scala = tela.width / tela.clientWidth;
    const centro = versoSchermo(punto);

    // Il ritaglio in pixel della tela: 360×270 a schermo, dentro i bordi.
    const sw = Math.min(360 * scala, tela.width);
    const sh = Math.min(270 * scala, tela.height);
    const sx = Math.min(Math.max(centro.x * scala - sw / 2, 0), tela.width - sw);
    const sy = Math.min(Math.max(centro.y * scala - sh / 2, 0), tela.height - sh);

    const fuori = document.createElement('canvas');
    fuori.width = 320;
    fuori.height = 240;

    const pennello = fuori.getContext('2d');
    pennello.fillStyle = '#ffffff';
    pennello.fillRect(0, 0, 320, 240);
    pennello.imageSmoothingQuality = 'high';
    pennello.drawImage(tela, sx, sy, sw, sh, 0, 0, 320, 240);

    // Come per la miniatura: rimpicciolite, le linee di un DXF si stemperano.
    if (!ePdf.value) {
        pennello.globalCompositeOperation = 'multiply';
        pennello.drawImage(fuori, 0, 0);
        pennello.globalCompositeOperation = 'source-over';
    }

    segnaSuAnteprima(pennello, ((centro.x * scala - sx) / sw) * 320, ((centro.y * scala - sy) / sh) * 240);

    return new Promise((fatto) => fuori.toBlob(fatto, 'image/png'));
}

/** Il segno del punto sull'anteprima, con il cono se si sa dove guardava la foto. */
function segnaSuAnteprima(pennello, mx, my, punto = null) {
    if (punto?.direzione !== null && punto?.direzione !== undefined) {
        // Gradi antiorari con Y in su: sulla tela, che ha Y in giù, il segno si inverte.
        const centro = (-punto.direzione * Math.PI) / 180;
        const meta = ((punto.apertura || 60) * Math.PI) / 360;

        pennello.beginPath();
        pennello.moveTo(mx, my);
        pennello.arc(mx, my, LUNGHEZZA_CONO, centro - meta, centro + meta);
        pennello.closePath();
        pennello.fillStyle = 'rgba(214, 51, 51, .25)';
        pennello.fill();
        pennello.lineWidth = 1.5;
        pennello.strokeStyle = 'rgba(214, 51, 51, .9)';
        pennello.stroke();
    }

    pennello.beginPath();
    pennello.arc(mx, my, 9, 0, Math.PI * 2);
    pennello.fillStyle = 'rgba(214, 51, 51, .9)';
    pennello.fill();
    pennello.lineWidth = 3;
    pennello.strokeStyle = '#ffffff';
    pennello.stroke();
}

/** Quanta planimetria PDF sta in un'anteprima fatta da sé: un terzo della larghezza. */
const PARTE_IN_ANTEPRIMA = 1 / 3;

/** Quanti metri veri stanno in larghezza in quella di un DWG o DXF: la stanza e le sue vicine. */
const METRI_IN_ANTEPRIMA = 10;

const UNITA_PER_METRO = { mm: 1000, cm: 100, m: 1, km: 0.001, in: 39.37, ft: 3.281, yd: 1.094 };

/**
 * Quanto disegno CAD ritrarre attorno a un punto.
 *
 * In metri e non in parte della tavola: un DWG tiene spesso tutti i piani e le
 * sezioni uno accanto all'altro, e un terzo di quello è un francobollo in cui
 * non si riconosce niente. L'unità scritta nel file però mente spesso (il
 * modello in millimetri, il disegno in metri): se con quella i dieci metri
 * vengono fuori di misura rispetto alla tavola, si indovina dalla larghezza.
 */
function larghezzaRitratto(tutto) {
    const dichiarati = METRI_IN_ANTEPRIMA * (UNITA_PER_METRO[props.disegno.unita] ?? 0);

    if (dichiarati >= tutto / 60 && dichiarati <= tutto * 3) return Math.min(dichiarati, tutto / 2);

    const perMetro = tutto < 1000 ? 1 : (tutto < 20000 ? 100 : 1000);

    return Math.min(METRI_IN_ANTEPRIMA * perMetro, tutto / 2);
}

/**
 * Il ritaglio in scala di grigi, perché il segno rosso e il suo cono siano
 * l'unica cosa colorata: i colori dei livelli li coprivano. I grigi si
 * scuriscono, o il giallo e il celeste sparirebbero nel bianco.
 */
function ingrigisci(pennello, larghezza, altezza) {
    const immagine = pennello.getImageData(0, 0, larghezza, altezza);
    const d = immagine.data;

    for (let i = 0; i < d.length; i += 4) {
        const l = 0.2126 * d[i] + 0.7152 * d[i + 1] + 0.0722 * d[i + 2];

        d[i] = d[i + 1] = d[i + 2] = l >= 250 ? 255 : l * 0.65;
    }

    pennello.putImageData(immagine, 0, 0);
}

/**
 * L'anteprima di un punto che non ce l'ha, senza spostare la vista di chi
 * guarda: la tavola potrebbe essere sotto le sue dita.
 *
 * Un PDF si compone su una tela a parte. Una scena WebGL si disegna con una
 * camera sua sulla stessa tela, si copia, e si ridisegna subito com'era: tutto
 * nello stesso giro, quindi a schermo non arriva mai.
 */
async function ritraiPunto(punto) {
    const limiti = estensioniUtili.value ?? vista?.GetBounds();

    if (!limiti || !vista.HasRenderer()) return null;

    const posto = puntoInScena(punto);
    const largo = limiti.maxX - limiti.minX;
    // Le pagine di un PDF stanno in colonna: l'altezza è quella del fascicolo
    // intero e non dice niente della tavola.
    const tutto = ePdf.value ? largo : Math.max(largo, ((limiti.maxY - limiti.minY) * 4) / 3);
    const l = ePdf.value ? tutto * PARTE_IN_ANTEPRIMA : larghezzaRitratto(tutto);
    const a = (l * 3) / 4;

    if (!(l > 0)) return null;

    const fuori = document.createElement('canvas');
    fuori.width = 320;
    fuori.height = 240;

    const pennello = fuori.getContext('2d');
    pennello.fillStyle = '#ffffff';
    pennello.fillRect(0, 0, 320, 240);
    pennello.imageSmoothingQuality = 'high';

    if (ePdf.value) {
        const tela = await vista.ComponiRiquadro(posto.x - l / 2, posto.x + l / 2, posto.y - a / 2, posto.y + a / 2, 640 / l);
        pennello.drawImage(tela, 0, 0, 320, 240);
    } else {
        const tela = vista.GetCanvas();
        // Il pezzo 4:3 al centro della tela, grande quanto l'anteprima: le
        // linee sono larghe un pixel, e rimpicciolendo qualcuna sparirebbe.
        const sw = Math.min(320, tela.width, (tela.height * 4) / 3);
        const sh = (sw * 3) / 4;
        const perPixel = l / sw;
        const camera = vista.GetCamera().clone();

        camera.left = (-tela.width * perPixel) / 2;
        camera.right = (tela.width * perPixel) / 2;
        camera.top = (tela.height * perPixel) / 2;
        camera.bottom = (-tela.height * perPixel) / 2;
        camera.zoom = 1;
        camera.position.set(posto.x, posto.y, 1);
        camera.rotation.set(0, 0, 0);
        camera.updateProjectionMatrix();
        camera.updateMatrixWorld(true);

        vista.renderer.render(vista.GetScene(), camera);
        pennello.drawImage(tela, Math.floor((tela.width - sw) / 2), Math.floor((tela.height - sh) / 2), sw, sh, 0, 0, 320, 240);
        vista.Render();
        ingrigisci(pennello, 320, 240);
    }

    // Un segno sul vuoto non fa riconoscere niente.
    if (tuttaBianca(pennello, 320, 240)) return null;

    segnaSuAnteprima(pennello, 160, 120, punto);

    return new Promise((fatto) => fuori.toBlob(fatto, 'image/png'));
}

/**
 * Le anteprime che mancano, fatte in sottofondo a tavola aperta.
 *
 * Le foto dell'app arrivano senza: il telefono non le compone e il server non
 * sa disegnare un DXF. Le fa quindi chi apre la tavola da qui, per tutti, e
 * anche per le foto che arrivano mentre è aperta. Una per volta, e ogni punto
 * si prova una volta sola finché non si sposta: se non riesce, pazienza.
 * Quelli ancora da posizionare si saltano, perché non sono da nessuna parte.
 */
const anteprimeProvate = new Set();
let anteprimeInCorso = false;

async function faiAnteprimeMancanti() {
    if (anteprimeInCorso || caricamento.value || errore.value || !puoFareMiniatura.value) return;

    const chiave = (p) => [p.id, p.x, p.y, p.direzione, p.apertura].join('|');
    const prossimo = () => props.puntiFoto?.find((p) => !p.anteprima && !p.da_posizionare && !p.riflesso && !anteprimeProvate.has(chiave(p)));

    anteprimeInCorso = true;

    try {
        for (let punto = prossimo(); punto && vista; punto = prossimo()) {
            anteprimeProvate.add(chiave(punto));

            const immagine = await ritraiPunto(punto);

            if (!immagine) continue;

            const modulo = new FormData();
            modulo.append('anteprima', immagine, 'anteprima.png');
            modulo.append('ritratto[x]', punto.x);
            modulo.append('ritratto[y]', punto.y);
            if (punto.direzione !== null) modulo.append('ritratto[direzione]', punto.direzione);

            const { data } = await api.post(`/punti-foto/${punto.id}`, modulo);
            emit('punto-aggiornato', data);
            // Il genitore passa l'elenco nuovo al prossimo giro.
            await nextTick();
        }
    } catch (e) {
        // È un di più: ci riprova chi apre la tavola la prossima volta.
        console.warn('Anteprime dei punti non fatte:', e);
    } finally {
        anteprimeInCorso = false;
    }
}

watch(() => [caricamento.value, props.puntiFoto], faiAnteprimeMancanti);

/**
 * Porta la vista sul punto chiesto, abbastanza vicino da riconoscerlo: un
 * quarto della larghezza dell'inquadratura d'insieme.
 */
function vaiAlPunto(id) {
    const punto = props.puntiFoto?.find((p) => p.id === id);

    if (!punto || !vista?.HasRenderer()) return;

    const camera = vista.GetCamera();
    const larghezza = (camera.right - camera.left) / camera.zoom;

    vista.SetView(puntoInScena(punto), larghezza / 4);
    vista.Render();
    segnaInquadratura();
}

// Si arriva dalla cronologia: aperta la tavola, si va sul punto. Una volta
// sola per punto chiesto, o ogni ricaricamento dei punti riporterebbe lì.
let puntoGiaMostrato = null;

watch(
    () => [caricamento.value, props.puntoEvidenziato, props.puntiFoto?.length],
    async ([inCaricamento, id]) => {
        if (inCaricamento || !id || id === puntoGiaMostrato) return;

        // La vista d'insieme si imposta appena finito il caricamento: si
        // aspetta che sia a posto, o la si sovrascriverebbe.
        await nextTick();
        window.setTimeout(() => {
            if (props.puntiFoto?.some((p) => p.id === id)) {
                puntoGiaMostrato = id;
                vaiAlPunto(id);
            }
        }, 150);
    },
);

function iniziaGesto(e) {
    if (!strumento.value) return;

    const dom = e.detail.domEvent;

    if (dom.pointerType === 'touch') {
        // Il primo dito di un gesto nuovo: le dita che risultano ancora
        // appoggiate sono rimaste indietro da prima — un rilascio che non è
        // arrivato — e farebbero sembrare un pizzico ogni tocco da qui in poi.
        if (dom.isPrimary) {
            appoggiati.clear();
            gestoMultiplo = false;
        }

        appoggiati.add(dom.pointerId);

        // Un secondo dito trasforma il gesto in un pizzico: al rilascio il dito
        // rimasto fermo sembrerebbe un tocco, e metterebbe un punto a caso.
        if (appoggiati.size > 1) gestoMultiplo = true;
    }

    inizioGesto.set(dom.pointerId, { x: dom.clientX, y: dom.clientY });
}

/**
 * Il punto si posa al rilascio e solo se il dito non si è spostato: con il
 * tasto sinistro si trascina anche il disegno, e posare un vertice a ogni
 * spostamento renderebbe impossibile inquadrare mentre si misura.
 */
function chiudiGesto(e) {
    const dom = e.detail.domEvent;
    const inizio = inizioGesto.get(dom.pointerId);

    appoggiati.delete(dom.pointerId);
    inizioGesto.delete(dom.pointerId);

    if (!strumento.value || !inizio) return;

    // Il pizzico è delle dita: la penna posa anche col palmo appoggiato.
    if (dom.pointerType === 'touch' && gestoMultiplo) {
        // Il gesto finisce quando si alza l'ultimo dito, non il primo.
        if (appoggiati.size === 0) gestoMultiplo = false;

        return;
    }

    const spostamento = Math.hypot(dom.clientX - inizio.x, dom.clientY - inizio.y);

    // Un polpastrello si muove di qualche pixel anche quando crede di stare
    // fermo: con la soglia del mouse metà dei tocchi diventavano spostamenti.
    // Anche la punta della penna scivola sul vetro, e con quattro pixel i suoi
    // tocchi si perdevano come trascinamenti: la soglia stretta resta al mouse.
    if (spostamento > (dom.pointerType === 'mouse' ? 4 : 10)) return;

    if (strumento.value === 'spegni') {
        spegniQuelloToccato(e.detail.position);

        return;
    }

    // Il punto delle foto si posa dove si tocca, senza agganci: si indica un
    // posto della tavola, non uno spigolo.
    if (strumento.value === 'foto') {
        if (dom.pointerType === 'touch' && pennaInUso()) return;

        posaPuntoFoto(e.detail.position);

        return;
    }

    if (strumento.value === 'comune') {
        // Il riquadro si tira (vedi `zonaGiu`): qui arriva solo il tasto
        // destro o il palmo, che non segnano niente.
        if (riquadrando.value) return;
        if (dom.pointerType === 'touch' && pennaInUso()) return;

        segnaComune(e.detail.position, dom.pointerType);

        return;
    }

    // Da qui in giù il tocco posa un estremo della misura, e quello è solo del
    // metro. Con la penna, la gomma o il testo in mano il gesto che arriva
    // fin qui non è loro — in modalità stilo è il palmo, che la penna lascia
    // passare al visualizzatore — e cadeva qui: posato appena dopo un secondo
    // e mezzo di penna ferma, faceva partire una misura sopra gli appunti.
    if (!misurando.value) return;

    if (dom.pointerType === 'touch') {
        // Con la penna in mano il dito non posa: è il palmo appoggiato.
        if (pennaInUso()) return;

        // Col mirino un tocco dice «guarda qui», non «misura qui».
        if (conMirino.value) {
            centraSu(e.detail.position);

            return;
        }
    }

    // L'aggancio si cerca **qui**, attorno al punto del rilascio, e non si
    // riprende quello calcolato durante l'ultimo movimento. Col mouse è lo
    // stesso; col dito no: un tocco secco non manda movimenti, e l'aggancio
    // rimasto era quello del gesto prima — il secondo estremo finiva sullo
    // spigolo vicino al primo, o dove si era finito di trascinare.
    posaPunto(agganciaVicino(e.detail.position, unitaPerPixel() * raggioAggancio(dom.pointerType))
        ?? e.detail.position);
}

// --- Domande di conferma -----------------------------------------------

/**
 * La domanda aperta: `{ testo, si, pericolo, risolvi }`.
 *
 * Non `window.confirm`: a schermo intero il browser mostra solo il contenitore
 * del visualizzatore, e la finestrella del sistema resta dietro, invisibile,
 * con la pagina ferma ad aspettare una risposta che non si può dare. Questa
 * sta dentro il contenitore, come il foglio della condivisione.
 */
const domanda = ref(null);
const pulsanteSi = ref(null);

function chiedi(testo, { si = 'Continua', pericolo = false } = {}) {
    domanda.value?.risolvi(false);

    return new Promise((risolvi) => {
        domanda.value = { testo, si, pericolo, risolvi };
        nextTick(() => pulsanteSi.value?.focus());
    });
}

function rispondi(risposta) {
    const d = domanda.value;

    if (!d) return;

    domanda.value = null;
    d.risolvi(risposta);
}

onBeforeUnmount(() => rispondi(false));

function tastiera(e) {
    if (e.key !== 'Escape') return;

    // Esc chiude la domanda e basta: niente strumento posato, niente uscita.
    if (domanda.value) {
        rispondi(false);
        return;
    }

    if (strumento.value) prendi(strumento.value);
    // Esc esce dal riquadro come uscirebbe dallo schermo intero vero, ma non
    // con un dialogo aperto: lì Esc chiude quello.
    else if (inFinestra.value && !document.querySelector('.modal-backdrop')) esciFinestra();
}

/** Il segmento da disegnare sopra la tavola, in pixel. */
const segmento = computed(() => {
    inquadratura.value;

    if (!misura.value || !vista?.HasRenderer()) return null;

    const fine = misura.value.b ?? aggancio.value ?? cursore.value;

    if (!fine) return null;

    const a = versoSchermo(misura.value.a);
    const b = versoSchermo(fine);

    return { a, b, meta: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 } };
});

const segnoAggancio = computed(() => {
    inquadratura.value;

    return (misurando.value || segnandoComune.value) && aggancio.value && vista?.HasRenderer()
        ? versoSchermo(aggancio.value)
        : null;
});

/** La distanza così com'è sul disegno: unità di disegno, o punti del foglio. */
const distanzaGrezza = computed(() => {
    if (!misura.value) return null;

    const fine = misura.value.b ?? aggancio.value ?? cursore.value;

    if (!fine) return null;

    return Math.hypot(fine.x - misura.value.a.x, fine.y - misura.value.a.y);
});

/**
 * La distanza nell'unità della tavola.
 *
 * Su un DXF un'unità di disegno *è* un millimetro o un metro, e la
 * calibrazione non c'è: il rapporto è uno. Su un PDF le coordinate sono punti
 * tipografici — 1/72 di pollice sul foglio stampato — e quanti ne vale un metro
 * dipende dalla scala con cui la tavola è stata stampata: lo si dice una volta
 * misurando qualcosa di noto, e da lì in poi il metro parla in metri.
 */
const distanza = computed(() => {
    const grezza = distanzaGrezza.value;

    if (grezza === null) return null;

    return grezza / (props.disegno.calibrazione || 1);
});

/** Su un PDF senza calibrazione non c'è nessun numero onesto da scrivere. */
const daCalibrare = computed(() => ePdf.value && !props.disegno.calibrazione);

/** Il modulo della calibrazione: `{ valore, unita }` mentre è aperto. */
const calibrazione = ref(null);

function apriCalibrazione() {
    calibrazione.value = { valore: '', unita: props.disegno.unita ?? 'm' };
}

/**
 * Dalla misura appena presa e dalla sua lunghezza vera esce il rapporto.
 *
 * Si calibra **su una distanza già misurata** e non battendo una scala («1:100»)
 * perché la scala nominale di un PDF mente spesso: il file è stato stampato in
 * A3 invece che in A0, ritagliato, o esportato con un margine. Quello che non
 * mente è un muro di cui si conosce la misura.
 */
function salvaCalibrazione() {
    const vera = Number(String(calibrazione.value?.valore).replace(',', '.'));
    const grezza = distanzaGrezza.value;

    if (!(vera > 0) || !grezza) return;

    emit('imposta-unita', calibrazione.value.unita);
    emit('imposta-calibrazione', grezza / vera);
    calibrazione.value = null;
}

/**
 * Le unità fra cui scegliere, con il nome per esteso.
 *
 * Il simbolo da solo non basta in un elenco: «in» e «m» si scambiano con un
 * tocco storto, e su un tablet in cantiere si tocca storto.
 */
const UNITA = [
    { valore: 'mm', nome: 'millimetri (mm)' },
    { valore: 'cm', nome: 'centimetri (cm)' },
    { valore: 'm', nome: 'metri (m)' },
    { valore: 'km', nome: 'chilometri (km)' },
    { valore: 'in', nome: 'pollici (in)' },
    { valore: 'ft', nome: 'piedi (ft)' },
    { valore: 'yd', nome: 'iarde (yd)' },
];

/**
 * La misura scritta come la direbbe una persona.
 *
 * Un disegno in millimetri misura 4500, ma in cantiere quella distanza è
 * «4,50 m»: sotto il metro restano i millimetri, sopra si passa ai metri.
 * Senza unità non si può fare nessuna di queste scelte, e dirlo è più onesto
 * che sceglierne una a caso — ma accanto alla misura c'è l'elenco da cui
 * darla, perché chi il disegno lo conosce quel dato ce l'ha.
 */
const misuraScritta = computed(() => {
    const valore = distanza.value;

    if (valore === null) return '';

    const unita = props.disegno.unita;

    if (daCalibrare.value) return `${numero(valore, 1)} punti del foglio`;
    if (!unita) return `${numero(valore, 2)} unità di disegno`;

    return lunghezzaScritta(valore, unita);
});

/** Una lunghezza nell'unità della tavola, come la scrive il metro (e la quota). */
function lunghezzaScritta(valore, unita) {
    if (unita === 'mm' && valore >= 1000) return `${numero(valore / 1000, 2)} m`;
    if (unita === 'cm' && valore >= 100) return `${numero(valore / 100, 2)} m`;

    return `${numero(valore, unita === 'mm' ? 0 : 2)} ${unita}`;
}

function numero(valore, decimali) {
    return new Intl.NumberFormat('it-IT', {
        minimumFractionDigits: decimali,
        maximumFractionDigits: decimali,
    }).format(valore);
}

// --- Inquadratura ------------------------------------------------------

/**
 * Quanti vertici si guardano per capire dove sta il disegno.
 *
 * Non servono tutti: si cercano i due percentili, e cinquantamila campioni li
 * danno con la stessa precisione di quattro milioni costando un decimo di
 * secondo invece di dieci.
 */
const CAMPIONI = 50000;

/**
 * Quanto dev'essere più grande l'ingombro totale perché valga la pena
 * ignorarne i bordi: tre volte in larghezza o in altezza.
 *
 * Sotto questa soglia il disegno è semplicemente un disegno, e ritagliargli via
 * l'uno per cento vorrebbe dire nascondere roba buona.
 */
const QUANTO_SPARSO = 3;

/** Il rettangolo dove sta davvero il disegno, in coordinate relative all'origine. */
const estensioniUtili = ref(null);

/**
 * Dove sta la geometria, ignorando quello che se ne sta per conto suo lontano.
 *
 * Serve perché capita — ed è successo su una tavola vera — che un modello
 * contenga il fabbricato largo novanta unità e una cornice del foglio a
 * tredicimila unità di distanza. «Inquadra tutto» allora inquadra il vuoto, e
 * il disegno diventa un puntino: si apre la tavola e sembra vuota.
 *
 * Il criterio è il primo e il novantanovesimo percentile dei vertici, non il
 * minimo e il massimo: un pugno di entità sperdute sposta gli estremi e non
 * sposta i percentili. Quello che resta fuori si vede lo stesso, con «tutto il
 * file» — non si nasconde niente, si sceglie da dove cominciare a guardare.
 */
function estensioniDellaGeometria() {
    const scena = vista?.GetScene();

    if (!scena) return null;

    const geometrie = [];
    let vertici = 0;

    scena.traverse((oggetto) => {
        const posizioni = oggetto.geometry?.attributes?.position;

        if (!posizioni || posizioni.itemSize !== 2 || posizioni.count === 0) return;

        geometrie.push(posizioni);
        vertici += posizioni.count;
    });

    if (vertici === 0) return null;

    const passo = Math.max(1, Math.floor(vertici / CAMPIONI));
    const xs = [];
    const ys = [];

    for (const posizioni of geometrie) {
        for (let i = 0; i < posizioni.count; i += passo) {
            xs.push(posizioni.getX(i));
            ys.push(posizioni.getY(i));
        }
    }

    if (xs.length < 20) return null;

    xs.sort((a, b) => a - b);
    ys.sort((a, b) => a - b);

    const basso = Math.floor(xs.length * 0.01);
    const alto = Math.ceil(xs.length * 0.99) - 1;

    return {
        minX: xs[basso], maxX: xs[alto],
        minY: ys[basso], maxY: ys[alto],
    };
}

/**
 * Decide, una volta caricata la tavola, se conviene inquadrare la geometria
 * invece dell'ingombro totale.
 */
function decidiInquadratura() {
    estensioniUtili.value = null;

    const limiti = vista?.GetBounds();
    const origine = vista?.GetOrigin();
    const utili = estensioniDellaGeometria();

    if (!limiti || !origine || !utili) return;

    const tuttoLargo = limiti.maxX - limiti.minX;
    const tuttoAlto = limiti.maxY - limiti.minY;
    const utileLargo = utili.maxX - utili.minX;
    const utileAlto = utili.maxY - utili.minY;

    if (utileLargo <= 0 || utileAlto <= 0) return;

    const sparso = tuttoLargo > utileLargo * QUANTO_SPARSO || tuttoAlto > utileAlto * QUANTO_SPARSO;

    if (sparso) estensioniUtili.value = utili;
}

/** C'è roba lontana dal disegno: allora i due modi di inquadrare sono diversi. */
const disegnoSparso = computed(() => estensioniUtili.value !== null);

function zoomEstensioni() {
    const utili = estensioniUtili.value;

    // Il foglio infinito non ha un «tutto»: si inquadrano i fogli scritti.
    if (eFoglio.value) {
        const r = fogliScritti();

        if (r) {
            vista.FitView(r.minX, r.maxX, r.minY, r.maxY);
            vista.Render();

            return;
        }
    }

    if (utili) {
        vista.FitView(utili.minX, utili.maxX, utili.minY, utili.maxY);
        vista.Render();

        return;
    }

    zoomTuttoIlFile();
}

function zoomTuttoIlFile() {
    const limiti = vista?.GetBounds();
    const origine = vista?.GetOrigin();

    if (!limiti || !origine) return;

    vista.FitView(
        limiti.minX - origine.x, limiti.maxX - origine.x,
        limiti.minY - origine.y, limiti.maxY - origine.y,
    );
    vista.Render();
}

/**
 * I pulsanti dell'ingrandimento esistono per il telefono e per il portatile
 * senza rotellina: con il mouse si usa la rotella, con due dita si pizzica.
 */
function zoom(fattore) {
    const camera = vista?.GetCamera();

    if (!camera) return;

    vista.SetView(
        { x: camera.position.x, y: camera.position.y },
        (camera.right - camera.left) * fattore,
    );
    vista.Render();
}
</script>

<template>
    <div class="visualizzatore" ref="contenitore" :class="{ intero: aSchermoIntero, finestra: inFinestra, condiviso: !!condiviso }"
         :style="{ '--alto-barra': `${altoBarra}px`, '--alto-sopra': `${altoSopra}px`, '--largo': largo ? `${largo}px` : null }">
        <!-- Gli interruttori del link: i livelli che chi l'ha mandato lascia
             accendere e spegnere. Una riga sola, bassa, che scorre di lato:
             sul telefono ogni riga in più sopra la tavola è tavola in meno,
             e una ventina di pulsanti che vanno a capo si mangiavano mezzo
             schermo. «Tutti» li apre in una finestra, per chi cerca quello
             fuori dalla riga senza scorrere. Pieni quando il livello è
             acceso, vuoti e barrati quando è spento. -->
        <div v-if="condiviso && interruttoriCondivisi.length" class="interruttori-condivisi"
             role="group" aria-label="Livelli da accendere e spegnere">
            <button type="button" class="tutti-interruttori" title="Tutti i livelli da accendere e spegnere"
                    aria-haspopup="dialog" @click="interruttoriAperti = true">☰<span class="scritta"> Tutti</span></button>
            <div class="riga-interruttori">
                <button v-for="i in interruttoriCondivisi" :key="i.livello.nome" type="button" class="interruttore-link"
                        :class="{ acceso: i.livello.acceso }" :aria-pressed="i.livello.acceso"
                        :title="(i.livello.acceso ? 'Spegni ' : 'Accendi ') + i.etichetta"
                        :style="{ '--colore-livello': i.livello.colore }" @click="commuta(i.livello)">
                    <span class="spia" aria-hidden="true"></span>
                    <span class="nome">{{ i.etichetta }}</span>
                </button>
            </div>
        </div>

        <!-- La barra non sta sopra la tavola ma **sopra il disegno**,
             sovrapposta, nella pagina come a schermo intero: ogni volta che cambiava altezza — i colori
             della penna che compaiono, la lettura della misura, il pulsante
             che diventa «Condivido…» — la tavola sotto si accorciava e la
             vista saltava. Sovrapposta può cambiare quanto vuole. -->
        <div v-if="!condiviso" class="barra" ref="barraStrumenti">
            <button class="btn btn-light btn-sm" @click="zoomEstensioni"
                    :title="disegnoSparso ? 'Inquadra dove sta il disegno' : 'Inquadra tutto il disegno'"
                    :aria-label="disegnoSparso ? 'Inquadra dove sta il disegno' : 'Inquadra tutto il disegno'">⤢</button>

            <!-- Compare solo quando i due modi danno risultati diversi, cioè
                 quando nel file c'è qualcosa di lontano dal disegno. Averlo
                 sempre lì vorrebbe dire due pulsanti identici in una barra che
                 in cantiere si guarda di sfuggita. Tutti e due senza scritta:
                 sono i pulsanti che si usano di più, e la scritta allargava la
                 barra sopra il disegno; cosa fanno lo dice il mouse. -->
            <button v-if="disegnoSparso" class="btn btn-light btn-sm" @click="zoomTuttoIlFile"
                    title="Inquadra tutto quello che c'è nel file, anche lontano dal disegno"
                    aria-label="Inquadra tutto quello che c'è nel file, anche lontano dal disegno">⤢⤢</button>
            <button class="btn btn-light btn-sm" @click="zoom(1 / 1.4)" title="Ingrandisci">+</button>
            <button class="btn btn-light btn-sm" @click="zoom(1.4)" title="Rimpicciolisci">−</button>

            <button
                class="btn btn-sm"
                :class="strumento === 'metro' ? 'btn-attivo' : 'btn-light'"
                title="Misura una distanza fra due punti"
                @click="prendi('metro')"
            >📏 Misura</button>

            <!-- Toccare un elemento per spegnerne il livello vuole geometria da
                 interrogare, e un PDF è un foglio stampato: il pulsante ci
                 sarebbe solo per non fare mai niente. Gli interruttori dei
                 livelli, quelli, restano. -->
            <button
                v-if="!ePdf"
                class="btn btn-sm"
                :class="strumento === 'spegni' ? 'btn-attivo' : 'btn-light'"
                title="Tocca un elemento del disegno per spegnere il livello a cui appartiene"
                @click="prendi('spegni')"
            >🎯 Spegni layer</button>

            <!-- Apre e chiude la barra degli appunti, con la penna già in mano:
                 gli altri strumenti degli appunti stanno là, non qui. -->
            <button
                class="btn btn-sm"
                :class="conInchiostro ? 'btn-attivo' : 'btn-light'"
                :aria-pressed="conInchiostro"
                :title="conInchiostro ? 'Chiudi gli strumenti degli appunti' : 'Scrivi sopra il disegno: penna, testo, quota, gomma'"
                @click="commutaAppunti"
            >✏️ Appunti</button>

            <!-- La carta della pagina per appunti: si cambia quando si vuole,
                 e quello che ci si è scritto resta dov'è. -->
            <select v-if="eFoglio && auth.canWrite && !versioneVecchia" class="scegli-sfondo"
                    :value="disegno.sfondo" :disabled="cambiandoSfondo"
                    title="Lo sfondo della pagina: gli appunti restano dove sono"
                    aria-label="Sfondo della pagina" @change="cambiaSfondo">
                <option v-for="s in SFONDI" :key="s.valore" :value="s.valore">{{ s.nome }}</option>
            </select>

            <!-- Le fotografie: posare un punto è scrivere sul cantiere, quindi
                 non con la sola lettura e non su una tavola che non si tiene;
                 nascondere i segni invece serve a tutti. -->
            <template v-if="puntiFoto">
                <button
                    v-if="auth.canWrite && !disegno.temporaneo"
                    class="btn btn-sm"
                    :class="strumento === 'foto' ? 'btn-attivo' : 'btn-light'"
                    title="Tocca la tavola nel punto a cui attaccare delle foto"
                    @click="prendi('foto')"
                >📷 Punto foto</button>
                <!-- Colorato quando le foto si vedono, come gli altri strumenti,
                     e con un'icona sola: due emoji hanno larghezze diverse, e
                     a ogni tocco la barra si spostava. -->
                <button
                    v-if="puntiFoto.length"
                    class="btn btn-sm"
                    :class="mostraPunti ? 'btn-attivo' : 'btn-light'"
                    :aria-pressed="mostraPunti"
                    :title="mostraPunti ? 'Nascondi le foto: i punti sulla tavola e la striscia sotto' : 'Mostra le foto: i punti sulla tavola e la striscia sotto'"
                    @click="mostraPunti = !mostraPunti"
                >👁 {{ puntiFoto.length }} {{ puntiFoto.length === 1 ? 'punto' : 'punti' }}</button>
                <button
                    v-if="auth.canWrite && !disegno.temporaneo && !versioneVecchia && !eFoglio"
                    class="btn btn-sm"
                    :class="puntiComuni ? 'btn-attivo' : 'btn-light'"
                    :aria-pressed="!!puntiComuni"
                    title="Segna gli stessi punti su più tavole: le foto di una si vedono anche sulle altre"
                    @click="apriPuntiComuni"
                >🧭 Punti comuni</button>
            </template>

            <!-- Quello che uno strumento apre quando lo si prende: colori,
                 lettura della misura, calibrazione, suggerimenti, il campo del
                 testo. È un riquadro suo, sotto la barra e sempre sopra il
                 disegno, che va e viene senza muovere niente. -->
            <div class="opzioni-strumento" ref="opzioniStrumento">
            <!-- La barra degli appunti, su due righe: in cima tutti i
                 pulsanti — gli strumenti, Annulla, chi scrive — e sotto colori
                 e spessori. Compare con «Appunti» e se ne va con lui: quando
                 non si scrive sono pulsanti e pastiglie che non servono a
                 niente, e tenerli nella barra principale la faceva andare a
                 capo. -->
            <span v-if="conInchiostro" class="penne">
                <span class="strumenti-appunti" role="group" aria-label="Strumenti degli appunti">
                    <button
                        v-for="s in STRUMENTI_APPUNTI"
                        :key="s.chiave"
                        class="btn btn-sm"
                        :class="strumento === s.chiave ? 'btn-attivo' : 'btn-light'"
                        :aria-pressed="strumento === s.chiave"
                        :title="s.titolo"
                        @click="scegliStrumentoAppunti(s.chiave)"
                    >{{ s.icona }} {{ s.nome }}</button>

                    <button class="btn btn-light btn-sm" title="Annulla l'ultima modifica, gomma compresa"
                            aria-label="Annulla" :disabled="!siPuoAnnullare" @click="annullaTratto">↶</button>
                    <button class="btn btn-light btn-sm" title="Rifai la modifica annullata"
                            aria-label="Rifai" :disabled="!siPuoRifare" @click="rifaiTratto">↷</button>

                    <!-- Chi scrive. Compare solo quando uno stilo si è fatto
                         vedere: dove non c'è, scegliere «stilo» vorrebbe dire una
                         penna che non scrive. Dice lo stato e non l'azione — «✋
                         Dito» come pulsante si legge «premi per passare al dito», e
                         davanti a una penna che non scrive si finisce a premerlo
                         avanti e indietro. -->
                    <span v-if="stiloVisto" class="chi-scrive">
                        <span class="muted">Scrive:</span>
                        <button
                            class="btn btn-sm"
                            :class="mano === 'dito' ? 'btn-attivo' : 'btn-light'"
                            title="Scrive tutto quello che tocca lo schermo, dito compreso."
                            @click="scegliMano('dito')"
                        >✋ dito</button>
                        <button
                            class="btn btn-sm"
                            :class="mano === 'stilo' ? 'btn-attivo' : 'btn-light'"
                            title="Scrive solo lo stilo: la mano appoggiata sullo schermo non lascia segni."
                            @click="scegliMano('stilo')"
                        >🖊 solo stilo</button>
                    </span>
                </span>

                <span class="tratto-appunti" role="group" aria-label="Colore e spessore">
                    <button
                        v-for="c in COLORI"
                        :key="c.valore"
                        class="pennarello"
                        :class="{ scelto: colore === c.valore }"
                        :style="{ background: c.valore }"
                        :title="c.nome"
                        @click="scegliColore(c.valore)"
                    ></button>

                    <template v-if="strumento === 'testo' || strumento === 'quota'">
                        <button
                            v-for="g in GRANDEZZE"
                            :key="`g${g.valore}`"
                            class="calibro lettera"
                            :class="{ scelto: grandezza === g.valore }"
                            :title="`Testo ${g.nome}`"
                            :style="{ fontSize: `${g.valore * 0.6}px` }"
                            @click="scegliGrandezza(g.valore)"
                        >A</button>
                    </template>

                    <button
                        v-for="s in (strumento === 'testo' ? [] : SPESSORI)"
                        :key="`s${s}`"
                        class="calibro"
                        :class="{ scelto: spessore === s }"
                        :title="`Tratto ${s === 2 ? 'fine' : s === 4 ? 'medio' : 'grosso'}`"
                        @click="scegliSpessore(s)"
                    ><span :style="{ width: `${s + 6}px`, height: `${s}px` }"></span></button>
                </span>
            </span>

            <!-- Il posto della lettura c'è anche prima della misura, vuoto:
                 comparendo dopo il primo punto rimescolava gli a capo della
                 barra, e la tavola si spostava sotto il dito. -->
            <span v-if="misurando" class="lettura">
                <template v-if="distanza !== null">{{ misuraScritta }}</template>
            </span>
            <!-- Un pulsante vero e non una crocetta: col dito la crocetta non si
                 prendeva, e senza non era chiaro come cominciare da capo. C'è
                 sempre, spento finché non c'è niente da cancellare, per la
                 stessa ragione della lettura: la barra non deve muoversi. -->
            <button v-if="misurando" class="btn btn-light btn-sm"
                    title="Cancella questa misura e comincia la prossima"
                    :disabled="!misura" @click="azzeraMisura">↺ Nuova misura</button>

            <!-- I suggerimenti del metro non stanno qui ma sopra la tavola
                 (vedi `.suggerimento-metro`): una riga di testo che cambia
                 lunghezza fa cambiare altezza alla barra, e la tavola sotto
                 saltava di qualche decina di pixel proprio mentre la penna
                 stava per toccare lo spigolo. -->

            <!-- La calibrazione di una planimetria PDF.
                 Le coordinate di un PDF sono punti del foglio stampato: quanti
                 ne fa un metro dipende dalla scala di stampa, e quella nessuno
                 la sa con certezza — il file è stato rimpicciolito da A0 ad A3,
                 ritagliato, esportato con un margine. Quello che si sa è quanto
                 misura un muro: si misura quello e si dice quant'è. -->
            <form v-if="misurando && ePdf && auth.canWrite && calibrazione" class="calibra"
                  @submit.prevent="salvaCalibrazione">
                <span class="muted">Questa distanza è</span>
                <input v-model="calibrazione.valore" inputmode="decimal" placeholder="es. 4,20"
                       autofocus size="6" />
                <select v-model="calibrazione.unita">
                    <option v-for="u in UNITA" :key="u.valore" :value="u.valore">{{ u.nome }}</option>
                </select>
                <button class="btn btn-sm" :disabled="!distanzaGrezza">Salva</button>
                <button type="button" class="btn btn-light btn-sm" @click="calibrazione = null">✕</button>
            </form>

            <button v-else-if="misurando && ePdf && auth.canWrite" class="btn btn-light btn-sm"
                    :disabled="!distanzaGrezza"
                    :title="distanzaGrezza
                        ? 'Dichiara quanto misura davvero la distanza appena presa'
                        : 'Misura prima qualcosa di cui conosci la lunghezza'"
                    @click="apriCalibrazione">
                {{ disegno.calibrazione ? '📐 Ricalibra' : '📐 Calibra' }}
            </button>

            <span v-else-if="misurando && ePdf && daCalibrare" class="muted separatore">
                Questa planimetria non è calibrata: le misure sono in punti del foglio.
            </span>

            <!-- L'unità sta accanto al metro perché è lì che ci si accorge che
                 manca: la misura dice «4500 unità di disegno» e la si corregge
                 senza andare a cercarla altrove. Resta sulla tavola, quindi la
                 sceglie chi può scrivere sul cantiere. Su un PDF la si dice
                 calibrando, che è l'unico gesto in cui vuol dire qualcosa. -->
            <span v-if="misurando && auth.canWrite && !ePdf" class="unita-misura">
                <select :value="disegno.unita ?? ''" title="In che unità è disegnata questa tavola"
                        @change="emit('imposta-unita', $event.target.value || null)">
                    <option value="">unità di disegno (non dichiarate)</option>
                    <option v-for="u in UNITA" :key="u.valore" :value="u.valore">{{ u.nome }}</option>
                </select>
            </span>

            <span v-else-if="misurando && !disegno.unita && !ePdf" class="muted separatore">
                Il file non dice in che unità è disegnato.
            </span>

            <span v-else-if="strumento === 'spegni' && spentoDiRecente" class="lettura">
                <template v-if="spentoDiRecente.nome">
                    Spento «{{ spentoDiRecente.nome }}»
                    <button class="azzera" title="Riaccendilo" @click="riaccendiUltimo">↩ annulla</button>
                </template>
                <template v-else>Qui non c'è niente da spegnere.</template>
            </span>

            <span v-else-if="strumento === 'comune' && puntiComuni" class="muted separatore">
                <template v-if="puntiComuni.daSegnare === 'riquadro'">Tieni premuto e trascina un rettangolo attorno a questo piano. La rotella o due dita ingrandiscono.</template>
                <template v-else>Tocca il punto <strong>{{ puntiComuni.daSegnare }}</strong><template v-if="puntiComuni.nota"> — {{ puntiComuni.nota }}</template>.</template>
            </span>

            <span v-else-if="strumento === 'foto'" class="muted separatore">
                Tocca il punto della tavola a cui attaccare le foto.
            </span>

            <span v-else-if="strumento === 'spegni'" class="muted separatore">
                Tocca un elemento: si spegne il livello a cui appartiene.
            </span>

            <span v-else-if="conInchiostro" class="muted separatore">
                <template v-if="strumento === 'testo'">Tocca dove scrivere, o un testo per correggerlo. </template>
                <template v-if="strumento === 'quota'">Tira la linea, poi scrivi la misura. </template>
                <template v-if="auth.canWrite && foglioCorrente && !foglioCorrente.id">
                    Scrivi su <strong>un foglio nuovo</strong>: si salva da solo col nome della data.
                </template>
                <template v-else>Scrivi su <strong>{{ foglioCorrente?.nome ?? 'nessun foglio' }}</strong>.</template>
                <button v-if="auth.canWrite && foglioCorrente?.id" class="azzera"
                        title="Dai a questo foglio un nome che dica cosa contiene" @click="rinomina(foglioCorrente)">✎ rinomina</button>
                <template v-if="mano === 'stilo'">
                    La mano appoggiata non lascia segni. Per spostarti, due dita.
                </template>
                <template v-else>
                    Per spostarti, due dita o Esc.
                </template>
            </span>

            <!-- Niente «Trascina per spostarti» quando non c'è uno strumento in
                 mano: è un consiglio per chi arriva, e un riquadro fisso sopra
                 il disegno solo per dirlo è disegno in meno a chi lo sa già. -->

            <!-- Il testo si batte qui, sopra la tavola e fuori dalla tela: dentro,
                 la penna si prenderebbe anche i tocchi sul campo. Sopra e non
                 sotto perché sul telefono la tastiera copre la metà bassa. -->
            <form v-if="scrittura" class="scrittura-testo" @submit.prevent="confermaTesto">
                <textarea
                    ref="campoTesto"
                    v-model="scrittura.testo"
                    rows="2"
                    maxlength="500"
                    placeholder="Cosa scrivere sulla tavola: Invio va a capo, Ctrl+Invio conferma"
                    @keydown="tastoTesto"
                ></textarea>
                <button class="btn btn-sm">Fatto</button>
                <button type="button" class="btn btn-light btn-sm" @click="chiudiTesto">Annulla</button>
                <button v-if="scrittura.originale" type="button" class="btn btn-light btn-sm" title="Togli questo testo"
                        @click="eliminaTesto">🗑</button>
                <small class="muted">Va a capo dentro il riquadro: trascinalo per spostarlo, tira il pallino per allargarlo o stringerlo.</small>
            </form>

            <!-- La misura della quota, nello stesso posto del testo e per le
                 stesse ragioni. Invio conferma: è una riga sola. -->
            <form v-if="scritturaQuota" class="scrittura-testo" @submit.prevent="confermaQuota">
                <label class="muted" for="misura-quota">Misura</label>
                <input
                    id="misura-quota"
                    ref="campoQuota"
                    v-model="scritturaQuota.testo"
                    maxlength="60"
                    placeholder="es. 2,40 m"
                    autocomplete="off"
                    @keydown="tastoQuota"
                />
                <button class="btn btn-sm">Fatto</button>
                <button type="button" class="btn btn-light btn-sm" @click="chiudiQuota">Annulla</button>
                <button v-if="scritturaQuota.originale" type="button" class="btn btn-light btn-sm" title="Togli questa quota"
                        @click="eliminaQuota">🗑</button>
            </form>
            </div>

            <span v-if="annuncio" class="muted annuncio">{{ annuncio }}</span>

            <button class="btn btn-light btn-sm" @click="commutaSchermoIntero"
                    :title="aSchermoIntero ? 'Esci da schermo intero' : 'Schermo intero'">
                {{ aSchermoIntero ? '✕ Riduci' : '⛶ Schermo intero' }}
            </button>
        </div>


        <div class="area" :class="{ 'in-misura': strumento !== null, 'con-penna': conInchiostro }">
            <!-- Il metro di chi guarda da un link, se chi l'ha mandato lo
                 concede: un pulsante in un angolo sopra la tavola e non una
                 barra, che sul telefono porterebbe via una striscia di
                 disegno a chi deve solo guardare. Per spostarsi bastano le
                 dita; una misura nuova comincia al terzo tocco. -->
            <button v-if="condiviso?.misura && !caricamento && !errore" type="button"
                    class="metro-condiviso" :class="{ attivo: misurando }" :aria-pressed="misurando"
                    :title="misurando ? 'Smetti di misurare' : 'Misura una distanza fra due punti'"
                    @click="prendi('metro')">📏</button>
            <!-- Tutto quello che si disegna sopra la tavola sta **dentro la
                 tela**, non accanto: sono elementi posizionati, e un elemento
                 posizionato copre quelli che non lo sono — il pannello dei
                 livelli compreso. Gli appunti finivano sopra gli interruttori.
                 Dentro la tela il ritaglio li tiene dove devono stare, e le
                 coordinate non cambiano: la tela comincia dove comincia la
                 tavola. -->
            <div class="tela" ref="tela">
                <!-- Gli appunti: un SVG sopra la tela, come il metro e per la
                     stessa ragione. I punti sono in coordinate del disegno e a
                     portarli a schermo ci pensa una matrice sola sul gruppo,
                     così trascinare la tavola non rifà il conto su ogni punto. -->
                <svg v-if="(trattiVisibili.length || tratto || testiSchermo.length || riquadroVivo || quoteSchermo.length) && trasformazione" class="lucido">
                    <g :transform="trasformazione">
                        <path
                            v-for="t in trattiVisibili"
                            :key="t.chiave"
                            :d="t.tracciato"
                            :stroke="t.colore"
                            :stroke-width="t.spessore"
                            fill="none"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        />

                        <!-- Il tratto in corso sta fuori dall'elenco: cambia a
                             ogni fotogramma, e rifare per lui anche tutti gli
                             altri sarebbe lavoro buttato mentre la mano si muove. -->
                        <path
                            v-if="tratto"
                            :d="tratto.tracciato"
                            :stroke="tratto.colore"
                            :stroke-width="tratto.spessore"
                            fill="none"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        />
                    </g>

                    <!-- I testi, in pixel dello schermo: vedi `testiSchermo`. -->
                    <text
                        v-for="t in testiSchermo"
                        :key="t.chiave"
                        font-family="sans-serif"
                        font-weight="600"
                        :font-size="t.d"
                        :fill="t.colore"
                        stroke="#ffffff"
                        :stroke-width="t.d * 0.18"
                        stroke-linejoin="round"
                        paint-order="stroke"
                        xml:space="preserve"
                    ><tspan v-for="(riga, j) in t.righe" :key="j" :x="t.x" :y="riga.y">{{ riga.testo }}</tspan></text>

                    <!-- Le quote, in pixel dello schermo: vedi `quoteSchermo`.
                         L'alone bianco sotto la linea la stacca dal disegno,
                         come la scritta. -->
                    <g v-for="q in quoteSchermo" :key="q.chiave">
                        <path :d="q.linee" fill="none" stroke="#ffffff" stroke-opacity="0.85"
                              :stroke-width="q.spessore * 2.4" stroke-linecap="round" />
                        <path :d="q.linee" fill="none" :stroke="q.colore" :stroke-width="q.spessore" stroke-linecap="round" />
                        <polygon v-for="(f, j) in q.frecce" :key="j" :points="f" :fill="q.colore" />
                        <text v-if="q.valore" :transform="q.trasforma" x="0" :y="q.testoY"
                              text-anchor="middle" font-family="sans-serif" font-weight="700" :font-size="q.d"
                              :fill="q.colore" stroke="#ffffff" :stroke-width="q.d * 0.18" stroke-linejoin="round"
                              paint-order="stroke">{{ q.valore }}</text>
                    </g>

                    <!-- Il riquadro del testo che si sta scrivendo: si
                         trascina, e il pallino lo allarga o lo stringe. -->
                    <g v-if="riquadroVivo">
                        <rect :x="riquadroVivo.x" :y="riquadroVivo.y" :width="riquadroVivo.l" :height="riquadroVivo.a"
                              fill="none" stroke="#ffffff" stroke-width="3" />
                        <rect :x="riquadroVivo.x" :y="riquadroVivo.y" :width="riquadroVivo.l" :height="riquadroVivo.a"
                              fill="none" stroke="#2a6fb0" stroke-width="1.5" stroke-dasharray="6 4" />
                        <circle :cx="riquadroVivo.maniglia.x" :cy="riquadroVivo.maniglia.y" r="8"
                                fill="#ffffff" stroke="#2a6fb0" stroke-width="2.5" />
                    </g>
                </svg>

                <!-- I punti delle fotografie: pulsanti sopra la tavola, grandi
                     quanto un dito a qualunque ingrandimento. Il contenitore
                     lascia passare i gesti, i pulsanti no. -->
                <div v-if="segniPunti.length" class="punti-foto">
                    <!-- I coni ottici, sotto i pulsanti: dicono dove guardava la foto. -->
                    <svg class="coni-foto">
                        <path v-for="s in segniPunti.filter((x) => x.cono)" :key="`cono-${s.punto.id}`" :d="s.cono"
                              :class="{ evidenziato: evidenziato(s.punto) }" />
                    </svg>
                    <button
                        v-for="s in segniPunti"
                        :key="s.punto.id"
                        type="button"
                        class="punto-foto"
                        :class="{ evidenziato: evidenziato(s.punto), vuoto: !s.quante, 'da-posizionare': s.punto.da_posizionare, riflesso: s.punto.riflesso }"
                        :style="{ left: `${s.x}px`, top: `${s.y}px` }"
                        :title="`${s.punto.titolo || 'Punto senza titolo'} — ${s.quante} foto${s.punto.riflesso ? `, dalla tavola ${s.punto.riflesso.disegno}` : ''}`"
                        @pointerdown.stop
                        @click.stop="apriPuntoFoto(s.punto)"
                    >📷<span v-if="s.quante" class="quante">{{ s.quante }}</span></button>
                </div>

                <!-- I punti comuni si guardano e basta: si correggono dal pannello. -->
                <div v-if="segniComuni" class="punti-comuni">
                    <svg v-if="segniComuni.riquadro"><polygon :points="segniComuni.riquadro" /></svg>
                    <span v-for="s in segniComuni.punti" :key="s.nome" :style="{ left: `${s.x}px`, top: `${s.y}px` }"><b>{{ s.nome }}</b></span>
                </div>

                <!-- Il metro si disegna sopra la tela, non dentro la scena: in
                     WebGL una linea è spessa un pixel e basta, mentre qui il
                     tratto ha lo spessore che serve e il numero resta leggibile
                     a ogni ingrandimento. -->
                <svg v-if="segmento || segnoAggancio" class="metro">
                    <template v-if="segmento">
                        <line :x1="segmento.a.x" :y1="segmento.a.y" :x2="segmento.b.x" :y2="segmento.b.y"
                              class="tratto-sotto" />
                        <line :x1="segmento.a.x" :y1="segmento.a.y" :x2="segmento.b.x" :y2="segmento.b.y"
                              class="tratto" />
                        <circle :cx="segmento.a.x" :cy="segmento.a.y" r="4" class="estremo" />
                        <circle :cx="segmento.b.x" :cy="segmento.b.y" r="4" class="estremo" />
                    </template>

                    <rect v-if="segnoAggancio" :x="segnoAggancio.x - 5" :y="segnoAggancio.y - 5"
                          width="10" height="10" class="aggancio" />
                </svg>

                <div v-if="segmento && distanza !== null" class="etichetta-misura"
                     :style="{ left: `${segmento.meta.x}px`, top: `${segmento.meta.y}px` }">
                    {{ misuraScritta }}
                </div>

                <!-- Il suggerimento dice anche con cosa il metro crede di essere
                     toccato: chi ha in mano la penna e legge le istruzioni del
                     dito sa che il browser quella penna la vede come un dito —
                     è il caso degli stili passivi, di gomma — e che il mirino è
                     la strada giusta anche per lui. Sparisce al primo punto:
                     da lì la misura che cresce dice da sola cosa fare. -->
                <div v-if="misurando && !misura && !caricamento && !errore" class="suggerimento-metro">
                    <template v-if="conMirino">
                        Porta il mirino sul punto e premi «Posa il punto». Un tocco ce lo porta.
                    </template>
                    <template v-else-if="tipoPuntatore === 'pen'">
                        🖊 Penna: tocca i due punti.
                        <template v-if="!ePdf">Il quadratino mostra lo spigolo a cui si aggancia.</template>
                    </template>
                    <template v-else>
                        Tocca due punti.
                        <template v-if="!ePdf">Vicino a uno spigolo il metro ci si aggancia da sé.</template>
                    </template>
                </div>

                <!-- Il mirino del dito: due tratti con un buco in mezzo, perché
                     lo spigolo da prendere deve restare visibile proprio lì. -->
                <template v-if="conMirino && !caricamento && !errore">
                    <svg class="mirino" viewBox="-30 -30 60 60" aria-hidden="true">
                        <g class="mirino-sotto">
                            <line x1="-26" y1="0" x2="-6" y2="0" /><line x1="6" y1="0" x2="26" y2="0" />
                            <line x1="0" y1="-26" x2="0" y2="-6" /><line x1="0" y1="6" x2="0" y2="26" />
                        </g>
                        <g class="mirino-sopra">
                            <line x1="-26" y1="0" x2="-6" y2="0" /><line x1="6" y1="0" x2="26" y2="0" />
                            <line x1="0" y1="-26" x2="0" y2="-6" /><line x1="0" y1="6" x2="0" y2="26" />
                        </g>
                    </svg>
                    <button type="button" class="btn posa-punto" @click="posaAlMirino">
                        📍 {{ misura && !misura.b ? 'Posa il secondo punto' : 'Posa il punto' }}
                    </button>
                </template>
            </div>

            <div v-if="caricamento || errore" class="velo">
                <span v-if="errore" class="errore">{{ errore }}</span>
                <template v-else>
                    <span class="muted">
                        {{ avanzamento || 'Apro il disegno…' }}
                        <template v-if="secondiDiFase >= 5">{{ secondiDiFase }} s</template>
                    </span>

                    <!-- Una scritta immobile non dice se aspettare o ricaricare.
                         Dopo un po' lo dice lei, e più tardi dice anche cosa
                         fare: una tavola da studio di progettazione su un
                         tablet può non farcela, e saperlo vale più che
                         continuare a fissare la stessa riga. -->
                    <small v-if="secondiDiFase >= 45" class="muted spiega-attesa">
                        Sta durando molto. Se non finisce, questa tavola è troppo pesante per
                        questo dispositivo: provala da un computer, oppure scarica il file
                        originale dall'elenco dei disegni.
                    </small>
                    <small v-else-if="secondiDiFase >= 15" class="muted spiega-attesa">
                        È una tavola pesante: sto ancora lavorando.
                    </small>
                </template>
            </div>

            <!-- Unità che il metro non conosce: da un link non la si può
                 dichiarare, e allora lo si dice, sopra la tavola. -->
            <div v-if="condiviso && misurando && (ePdf ? daCalibrare : !disegno.unita) && !caricamento && !errore"
                 class="nota-metro muted" :class="{ sopra: conMirino }">
                {{ ePdf ? 'Planimetria non calibrata: le misure sono in punti del foglio.' : 'Il file non dice in che unità è disegnato.' }}
            </div>

            <!-- Condividere e rifare la miniatura stanno in una colonna loro,
                 nell'angolo in basso a sinistra del disegno: nella barra in cima
                 le scritte lunghe la facevano andare a capo sopra la tavola.
                 Prima del pannello dei livelli, come lo stato degli appunti,
                 così sul telefono, dove il pannello si sovrappone, ci va sotto. -->
            <div v-if="!condiviso" class="barra-angolo">
                <!-- Sta sopra il disegno e non fra gli scaricamenti del pannello perché
                     in cantiere è l'azione principale, e il pannello sul telefono
                     spesso è chiuso.
                     **C'è sempre**, anche dove il dispositivo non sa allegare file.
                     Il primo tentativo lo nascondeva in quel caso — corretto in
                     teoria, e in pratica un pulsante che non si trova: da un
                     portatile Linux non compariva, e chi lo cercava non aveva modo
                     di sapere perché. Dove condividere non si può, si scarica, e la
                     barra lo dice. -->
                <button
                    class="btn btn-light btn-sm"
                    :disabled="condividendo || caricamento"
                    title="Manda quello che vedi — tavola e appunti accesi — a un'app, sul disco o in una cosa da fare"
                    @click="apriCondivisione"
                >{{ condividendo ? 'Condivido…' : '📤 Condividi' }}</button>

                <!-- La miniatura dell'elenco nasce da sola con la vista
                     d'insieme; da qui la si rifà con quello che si sta guardando,
                     che è il modo di scegliere il particolare — o i livelli — che
                     fa riconoscere la tavola. Su un disegno temporaneo non c'è:
                     non ha una riga in elenco in cui farsi vedere. -->
                <button
                    v-if="auth.canWrite && !disegno.temporaneo && !versioneVecchia"
                    class="btn btn-light btn-sm"
                    :disabled="salvandoMiniatura || caricamento || !!errore"
                    title="Usa quello che vedi adesso — zoom, inquadratura e livelli accesi — come miniatura della tavola nell'elenco"
                    @click="salvaMiniatura()"
                >{{ salvandoMiniatura ? 'Salvo…' : '🖼 Miniatura' }}</button>
            </div>

            <!-- Lo stato degli appunti sta qui, nell'angolo in basso a destra
                 sopra il disegno (a sinistra ci sono Condividi e Miniatura): si vede anche a
                 pannello chiuso, e
                 nella barra cambiava scritta a ogni salvataggio automatico, e
                 la tavola saltava con lui. Prima del pannello dei livelli, così
                 sul telefono, dove il pannello si sovrappone, ci va sotto. -->
            <button v-if="statoAppunti && !condiviso" type="button"
                    class="stato-appunti in-angolo" :class="statoAppunti.tipo"
                    :title="statoAppunti.titolo" @click="toccaStatoAppunti">{{ statoAppunti.testo }}</button>

            <!-- La linguetta sul bordo del pannello lo apre e lo chiude: sta
                 attaccata alla colonna, dove si guarda quando la si vuole
                 togliere, e non ruba posto nella barra, che è già piena. Il
                 pallino dice, a pannello chiuso, che qualche livello è spento:
                 era la pastiglia «N spenti» del vecchio pulsante. -->
            <button v-if="!condiviso" type="button" class="linguetta" :class="{ aperta: pannello }"
                    :aria-expanded="pannello"
                    :title="(pannello ? 'Chiudi i livelli' : 'Apri i livelli') + (spenti ? ` (${spenti} spenti)` : '')"
                    @click="pannello = !pannello">
                <span aria-hidden="true">{{ pannello ? '›' : '‹' }}</span>
                <span v-if="spenti && !pannello" class="spenti" aria-hidden="true"></span>
            </button>

            <aside v-if="!condiviso" v-show="pannello" class="livelli">
                <!-- Inquadrature: i pezzi di disegno a cui si torna. -->
                <div class="scorciatoie">
                    <div class="titoletto">
                        <button type="button" class="titolo-sezione" :aria-expanded="!compressa('inquadrature')"
                                :title="compressa('inquadrature') ? 'Mostra le inquadrature' : 'Nascondi le inquadrature'"
                                @click="commutaSezione('inquadrature')">
                            <span class="freccia" :class="{ chiusa: compressa('inquadrature') }" aria-hidden="true">▾</span>
                            Inquadrature<span v-if="compressa('inquadrature')" class="conteggio-sezione">{{ inquadrature.length }}</span>
                        </button>
                        <button v-if="auth.canWrite" class="aggiungi"
                                title="Salva quello che stai guardando adesso"
                                @click="chiediNome('inquadratura')">+ salva</button>
                    </div>

                    <div v-show="!compressa('inquadrature')">
                        <!-- Il nome si chiede qui, sotto il titolo della sezione a
                             cui appartiene: in fondo al pannello, dopo tre elenchi,
                             non si capisce più che cosa si sta battezzando. -->
                        <form v-if="battesimo?.tipo === 'inquadratura'" class="battesimo" @submit.prevent="confermaNome">
                            <input v-model="battesimo.nome" :placeholder="segnaposto" maxlength="60" autofocus />
                            <button class="btn btn-sm">Salva</button>
                            <button type="button" class="btn btn-light btn-sm" @click="battesimo = null">Annulla</button>
                        </form>

                        <p v-if="!inquadrature.length" class="muted vuoto">
                            Inquadra un particolare e salvalo per ritrovarlo.
                        </p>

                        <div class="pastiglie">
                            <span v-for="i in inquadrature" :key="i.id" class="scorciatoia">
                                <button class="applica" @click="applicaInquadratura(i)">{{ i.nome }}</button>
                                <button v-if="auth.canWrite" class="rifai" title="Risalva con quello che stai guardando adesso"
                                        @click="chiediNome('inquadratura', i)">⟳</button>
                                <button v-if="auth.canWrite" class="togli" title="Elimina l'inquadratura"
                                        @click="eliminaInquadratura(i)">×</button>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Gruppi: la scorciatoia per guardare la tavola da un
                     mestiere alla volta. Applicarli non tocca niente, quindi
                     funzionano anche per chi ha la sola lettura; salvarli e
                     cancellarli no. -->
                <div class="scorciatoie">
                    <div class="titoletto">
                        <button type="button" class="titolo-sezione" :aria-expanded="!compressa('gruppi')"
                                :title="compressa('gruppi') ? 'Mostra i gruppi' : 'Nascondi i gruppi'"
                                @click="commutaSezione('gruppi')">
                            <span class="freccia" :class="{ chiusa: compressa('gruppi') }" aria-hidden="true">▾</span>
                            Gruppi<span v-if="compressa('gruppi')" class="conteggio-sezione">{{ gruppi.length }}</span>
                        </button>
                        <button v-if="auth.canWrite && livelli.length" class="aggiungi"
                                title="Salva i livelli accesi adesso come gruppo"
                                @click="chiediNome('gruppo')">+ salva</button>
                    </div>

                    <div v-show="!compressa('gruppi')">
                        <!-- Il nome si chiede qui, sotto il titolo della sezione a
                             cui appartiene: in fondo al pannello, dopo tre elenchi,
                             non si capisce più che cosa si sta battezzando. -->
                        <form v-if="battesimo?.tipo === 'gruppo'" class="battesimo" @submit.prevent="confermaNome">
                            <input v-model="battesimo.nome" :placeholder="segnaposto" maxlength="60" autofocus />
                            <button class="btn btn-sm">Salva</button>
                            <button type="button" class="btn btn-light btn-sm" @click="battesimo = null">Annulla</button>
                        </form>

                        <p v-if="!gruppi.length" class="muted vuoto">
                            Accendi i livelli che ti servono e salvali con un nome.
                        </p>

                        <div class="pastiglie">
                            <span v-for="g in gruppi" :key="g.id" class="scorciatoia"
                                  :class="{ attiva: gruppoAttivo === g.id }">
                                <button class="applica" :title="g.livelli.join(', ')" @click="applicaGruppo(g)">{{ g.nome }}</button>
                                <button v-if="auth.canWrite" class="rifai" title="Risalva con i livelli accesi adesso"
                                        @click="chiediNome('gruppo', g)">⟳</button>
                                <button v-if="auth.canWrite" class="togli" title="Elimina il gruppo"
                                        @click="eliminaGruppo(g)">×</button>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Appunti: i fogli di lucido posati sopra la tavola. Quello
                     di sessione è sempre il primo e non esce da questo browser;
                     gli altri stanno sul disegno con un nome e una firma. -->
                <div class="scorciatoie">
                    <div class="titoletto">
                        <button type="button" class="titolo-sezione" :aria-expanded="!compressa('appunti')"
                                :title="compressa('appunti') ? 'Mostra gli appunti' : 'Nascondi gli appunti'"
                                @click="commutaSezione('appunti')">
                            <span class="freccia" :class="{ chiusa: compressa('appunti') }" aria-hidden="true">▾</span>
                            Appunti<span v-if="compressa('appunti')" class="conteggio-sezione">{{ fogli.length }}</span>
                        </button>
                        <button v-if="conAppunti" class="aggiungi" title="Scarica quello che vedi, appunti compresi"
                                @click="esportaImmagine">↓ PNG</button>
                        <button v-if="conAppunti" class="aggiungi" title="Un PDF con cantiere, tavola e firma"
                                :disabled="esportando" @click="esportaPdf">↓ PDF</button>
                        <!-- Il disegno vero, non un'immagine: si riapre in CAD e
                             ha un livello per ogni foglio acceso. -->
                        <button v-if="conAppunti && !ePdf && !versioneVecchia" class="aggiungi"
                                title="Il disegno in DXF, con un livello per ogni foglio acceso: si riapre in CAD"
                                :disabled="esportandoDxf" @click="esportaDxfConAppunti">
                            {{ esportandoDxf ? '…' : '↓ DXF' }}
                        </button>
                        <button v-if="auth.canWrite && fogliSalvati.length > 1" class="aggiungi"
                                title="Fai di più fogli salvati un foglio solo"
                                @click="unione ? (unione = null) : apriUnione()">⇊ unisci</button>
                    </div>

                    <div v-show="!compressa('appunti')">
                        <!-- Unire: si spuntano i fogli, il primo spuntato resta.
                             Un foglio con modifiche non salvate non si sceglie: il
                             server unisce quello che ha, e le modifiche
                             sparirebbero senza dirlo. -->
                        <form v-if="unione" ref="moduloUnione" class="unione" @submit.prevent="confermaUnione">
                            <p class="muted vuoto">
                                Spunta i fogli da unire. Il primo che spunti resta: prende i tratti degli altri,
                                e i link che mostravano gli altri mostrano lui.
                            </p>
                            <label v-for="f in fogliSalvati" :key="f.id" class="da-unire"
                                   :class="{ escluso: f.sporco }"
                                   :title="f.sporco ? 'Ha modifiche non salvate: salvale prima di unirlo' : ''">
                                <input type="checkbox" :checked="unione.scelti.includes(f.id)" :disabled="f.sporco"
                                       @change="commutaUnione(f)" />
                                <span class="nome-unire">{{ f.nome }}</span>
                                <small v-if="unione.scelti[0] === f.id" class="resta">resta</small>
                                <small v-else-if="f.sporco" class="muted">da salvare</small>
                                <small class="muted">{{ f.tratti.length }}</small>
                            </label>
                            <input v-model="unione.nome" maxlength="60" placeholder="Nome del foglio unito"
                                   aria-label="Nome del foglio unito" @input="unione.nomeScritto = true" />
                            <div class="azioni-unione">
                                <button class="btn btn-sm" :disabled="unione.scelti.length < 2 || !unione.nome.trim()">
                                    Unisci{{ unione.scelti.length > 1 ? ` ${unione.scelti.length} fogli` : '' }}
                                </button>
                                <button type="button" class="btn btn-light btn-sm" @click="unione = null">Annulla</button>
                            </div>
                        </form>

                        <!-- Il nome si chiede qui, sotto il titolo della sezione a
                             cui appartiene: in fondo al pannello, dopo tre elenchi,
                             non si capisce più che cosa si sta battezzando. -->
                        <form v-if="battesimo?.tipo === 'lucido'" class="battesimo" @submit.prevent="confermaNome">
                            <!-- Gli appunti della sessione possono anche andare in
                                 coda a un foglio già salvato: è il seguito di
                                 quello che si stava annotando poco prima. -->
                            <select v-if="!battesimo.id && fogliSalvati.length" v-model="battesimo.verso"
                                    title="Dove mettere questi appunti">
                                <option value="">In un foglio nuovo</option>
                                <option v-for="f in fogliSalvati" :key="f.id" :value="f.id">Aggiungi a «{{ f.nome }}»</option>
                            </select>
                            <input v-if="!battesimo.verso" v-model="battesimo.nome" :placeholder="segnaposto" maxlength="60" autofocus />
                            <button class="btn btn-sm">{{ battesimo.verso ? 'Aggiungi' : 'Salva' }}</button>
                            <button type="button" class="btn btn-light btn-sm" @click="battesimo = null">Annulla</button>
                        </form>

                        <p v-if="!fogli.length" class="muted vuoto">
                            Apri il disegno per prendere appunti.
                        </p>

                        <div v-for="foglio in fogliElencati" :key="foglio.chiave" class="foglio"
                             :class="{ attivo: foglio.chiave === foglioAttivo }">
                            <button class="interruttore" :title="foglio.visibile ? 'Nascondi il foglio' : 'Mostra il foglio'"
                                    @click="foglio.visibile = !foglio.visibile">{{ foglio.visibile ? '👁' : '🚫' }}</button>

                            <button class="applica" :title="firmaDi(foglio)" @click="scriviSu(foglio)">
                                {{ foglio.nome }}
                            </button>

                            <!-- Un pallino e non una scritta: nella colonna stretta
                                 la scritta schiacciava il nome. La parola intera
                                 sta nell'etichetta in barra. -->
                            <span v-if="foglio.chiave === CHIAVE_SESSIONE && foglio.tratti.length" class="non-salvato"
                                  title="Non salvato: solo in questa scheda del browser, gli altri non lo vedono"
                                  aria-label="non salvato">●</span>
                            <span v-else-if="foglio.id && foglio.sporco" class="non-salvato"
                                  :class="{ errore: foglio.errore, salvo: foglio.inViaggio }"
                                  :title="foglio.inViaggio ? 'Salvo…' : foglio.errore ? 'Non salvato: riprovo fra poco' : 'Da salvare: parte da solo fra pochi secondi'"
                                  :aria-label="foglio.inViaggio ? 'salvo' : 'non salvato'">●</span>

                            <span class="muted quanti" :title="`${foglio.tratti.length} segni fra tratti e testi`">{{ foglio.tratti.length }}</span>

                            <button v-if="foglio.tratti.length" class="rifai" title="Butta via gli appunti di questo foglio"
                                    @click="svuotaFoglio(foglio)">⌫</button>

                            <!-- Salvare sul disegno è una modifica del cantiere:
                                 chi ha la sola lettura tiene il suo foglio di
                                 sessione, che è suo e resta qui. -->
                            <button v-if="auth.canWrite && !foglio.id && foglio.tratti.length" class="rifai"
                                    :title="fogliSalvati.length ? 'Salva questi appunti sul disegno, in un foglio nuovo o in coda a uno salvato' : 'Salva questi appunti sul disegno, con un nome'"
                                    @click="chiediNomeFoglio(foglio)">⤒ salva</button>

                            <button v-if="auth.canWrite && foglio.id && foglio.sporco" class="rifai"
                                    title="Salva le modifiche sul disegno" @click="salvaFoglio(foglio)">⤒ salva</button>

                            <button v-if="auth.canWrite && foglio.id" class="rifai" title="Cambia il nome di questo foglio"
                                    @click="rinomina(foglio)">✎</button>

                            <button v-if="auth.canWrite && foglio.id" class="togli" title="Elimina questi appunti"
                                    @click="eliminaFoglio(foglio)">×</button>
                        </div>

                        <button v-if="puoiCominciareFoglio" class="aggiungi foglio-nuovo"
                                title="Gli appunti da qui in poi vanno in un foglio a parte, che si salva da solo col nome della data"
                                @click="cominciaFoglio">＋ foglio nuovo</button>

                        <p v-if="fogli.length && !fogli.some((f) => f.tratti.length)" class="muted vuoto">
                            Prendi la penna e scrivi sopra il disegno.
                            <template v-if="auth.canWrite">
                                Gli appunti si salvano da soli sulla tavola, col nome della data:
                                puoi cambiarlo quando vuoi.
                            </template>
                            <template v-else>
                                Gli appunti di questa sessione restano nel tuo browser finché non chiudi la scheda.
                            </template>
                        </p>

                        <p v-if="salvataggio" class="muted vuoto">{{ salvataggio }}</p>
                    </div>
                </div>

                <!-- Livelli: in fondo, perché l'elenco è l'unica parte del
                     pannello che si allunga e scorre. Il titolo ha la stessa
                     forma degli altri e chiude tutto quello che riguarda i
                     livelli: i due pulsanti, il modo dei colori e l'elenco. -->
                <div class="scorciatoie sezione-livelli">
                    <div class="titoletto">
                        <button type="button" class="titolo-sezione" :aria-expanded="!compressa('livelli')"
                                :title="compressa('livelli') ? 'Mostra i livelli' : 'Nascondi i livelli'"
                                @click="commutaSezione('livelli')">
                            <span class="freccia" :class="{ chiusa: compressa('livelli') }" aria-hidden="true">▾</span>
                            Livelli<span class="conteggio-sezione">{{ livelli.length }}</span>
                        </button>
                    </div>
                </div>

                <div v-show="!compressa('livelli')" class="livelli-azioni">
                    <button class="btn btn-light btn-sm" @click="accendiTutti">Accendi tutti</button>
                    <button class="btn btn-light btn-sm" title="Livelli, trasparenze e colori come nel file" @click="comeNelFile">Come nel file</button>
                </div>

                <!-- Come si colora tutta la tavola. Si salva con il gruppo. -->
                <div v-show="!compressa('livelli')" class="modo-colori" role="group" aria-label="Colori del disegno">
                    <button v-for="(etichetta, modo) in MODI_COLORE" :key="modo" type="button"
                            :class="{ attivo: colori === modo }" :aria-pressed="colori === modo"
                            :title="{ originali: 'Con i colori del file', grigi: 'In scala di grigi', monocromo: 'Tutto nero, come una stampa monocromatica' }[modo]"
                            @click="scegliColori(modo)">{{ etichetta }}</button>
                </div>

                <!-- Una pagina per appunti non ha livelli e non deve averne:
                     spiegare come esportarli da un CAD sarebbe fuori luogo. -->
                <p v-if="!livelli.length && !caricamento && !eFoglio" v-show="!compressa('livelli')" class="muted vuoto">
                    <template v-if="ePdf">
                        Questa planimetria non porta livelli. Un PDF li ha solo se
                        chi l'ha esportato li ha inclusi: nel CAD è la spunta
                        «esporta i livelli» (o «PDF con layer») al momento della stampa.
                    </template>
                    <template v-else>Questo disegno non ha livelli con qualcosa dentro.</template>
                </p>

                <ul v-show="!compressa('livelli')">
                    <li v-for="livello in livelli" :key="livello.nome" :class="{ nascosto: !livello.acceso }">
                        <button
                            class="interruttore"
                            :title="livello.acceso ? 'Spegni il livello' : 'Accendi il livello'"
                            @click="commuta(livello)"
                        >{{ livello.acceso ? '💡' : '🌑' }}</button>

                        <span class="pastiglia" :style="{ background: livello.colore }"></span>

                        <span class="nome" :title="livello.etichetta">{{ livello.etichetta }}</span>

                        <span v-if="livello.bloccato" class="muted lucchetto" title="Bloccato nel disegno originale">🔒</span>

                        <!-- La trasparenza: la percentuale si vede sempre quando
                             c'è, perché un livello sbiadito senza dire perché
                             sembra un difetto della tavola. -->
                        <button class="trasparenza" :class="{ regolata: livello.trasparenza > 0 }"
                                :title="`Trasparenza ${livello.trasparenza}%: tocca per regolarla`"
                                @click="inRegolazione = inRegolazione === livello.nome ? null : livello.nome">
                            {{ livello.trasparenza > 0 ? `${livello.trasparenza}%` : '◐' }}
                        </button>

                        <!-- Solo quando la tavola è convertita: a colori pieni
                             non c'è niente da escludere. -->
                        <button v-if="colori !== 'originali'" class="a-colori" :class="{ attivo: livello.aColori }"
                                :aria-pressed="livello.aColori"
                                :title="livello.aColori ? 'Resta a colori: tocca per convertirlo come il resto' : 'Lascia questo livello a colori'"
                                @click="commutaAColori(livello)">🎨</button>

                        <button class="solo" title="Mostra solo questo livello" @click="isola(livello)">solo</button>

                        <label v-if="inRegolazione === livello.nome" class="cursore">
                            <span>Trasparenza</span>
                            <input type="range" min="0" max="90" step="10" :value="livello.trasparenza"
                                   @input="regolaTrasparenza(livello, $event.target.value)" />
                            <strong>{{ livello.trasparenza }}%</strong>
                        </label>
                    </li>
                </ul>
            </aside>
        </div>

        <!-- Le foto della tavola: sotto e non sopra il disegno, che resta
             tutto da toccare. Va e viene con i segni dei punti. -->
        <StrisciaFoto
            v-if="mostraPunti && filtroFoto.tutte.value.length"
            :filtro="filtroFoto"
            @vai-al-punto="mostraPuntoDellaFoto"
            @apri-punto="apriPuntoFoto"
            @punto-aggiornato="emit('punto-aggiornato', $event)"
        />

        <!-- Il foglio della condivisione.
             Sta **dentro** il contenitore del visualizzatore e non in fondo
             alla pagina: a schermo intero il browser mostra solo questo
             elemento, e una finestra appesa altrove non comparirebbe. -->
        <!-- Tutti gli interruttori del link, a capo, per chi non vuole
             scorrere la riga. Dentro il contenitore per la stessa ragione
             della condivisione: a schermo intero si vede solo lui. -->
        <div v-if="condiviso && interruttoriAperti" class="modal-backdrop" @click.self="interruttoriAperti = false">
            <div class="modal modal-interruttori" role="dialog" aria-label="Livelli da accendere e spegnere">
                <h3>Livelli</h3>
                <div class="griglia-interruttori">
                    <button v-for="i in interruttoriCondivisi" :key="i.livello.nome" type="button" class="interruttore-link"
                            :class="{ acceso: i.livello.acceso }" :aria-pressed="i.livello.acceso"
                            :title="(i.livello.acceso ? 'Spegni ' : 'Accendi ') + i.etichetta"
                            :style="{ '--colore-livello': i.livello.colore }" @click="commuta(i.livello)">
                        <span class="spia" aria-hidden="true"></span>
                        <span class="nome">{{ i.etichetta }}</span>
                    </button>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn" @click="interruttoriAperti = false">Fatto</button>
                </div>
            </div>
        </div>

        <div v-if="condivisione" class="modal-backdrop" @click.self="condivisione = null">
            <div class="modal">
                <h3>Condividi quello che vedi</h3>

                <!-- L'immagine si fa vedere: la finestra copre la tavola, e
                     senza anteprima si consegnerebbe alla cieca. È anche quella
                     vera — composta premendo il pulsante, non ricomposta ora. -->
                <img :src="condivisione.immagine" class="anteprima-condivisa"
                     alt="L'immagine che stai per condividere" />

                <template v-if="condivisione.passo === 'scelta'">
                    <div class="scelte">
                        <button v-if="condivisione.conApp" type="button" class="scelta" @click="condividiConApp">
                            <strong>📤 Con un'app</strong>
                            <small class="muted">Mail, WhatsApp, quello che hai sul dispositivo.</small>
                        </button>

                        <button type="button" class="scelta" @click="scaricaDallaCondivisione">
                            <strong>⬇ Scarica l'immagine</strong>
                            <small v-if="condivisione.conApp" class="muted">Un PNG, fra i tuoi scaricamenti.</small>
                            <small v-else class="muted">Questo browser non sa allegare file: resta il disco.</small>
                        </button>

                        <!-- Solo a chi può scrivere: una cosa da fare è un dato
                             del cantiere, e il server la nega alla sola lettura. -->
                        <button v-if="auth.canWrite" type="button" class="scelta" @click="apriCosaDaFare">
                            <strong>✅ Crea una cosa da fare</strong>
                            <small class="muted">Su questo cantiere, con l'immagine allegata.</small>
                        </button>

                        <!-- Il link porta la tavola vera, non una foto: chi lo
                             apre si sposta e misura, ma vede quello che vedi tu
                             adesso e non può cambiarlo. -->
                        <button v-if="puoCreareLink && condivisione.statoLink" type="button" class="scelta" @click="apriLink">
                            <strong>🔗 Link in sola lettura</strong>
                            <small class="muted">La tavola vera, da aprire senza account: ci si sposta, si misura e si seguono le modifiche.</small>
                        </button>
                    </div>

                    <div class="modal-actions">
                        <button type="button" class="btn btn-light" @click="condivisione = null">Chiudi</button>
                    </div>
                </template>

                <div v-else-if="condivisione.passo === 'link'" class="link-condiviso">
                    <template v-if="!condivisione.link.creato">
                        <p class="muted spiega-link">
                            Chi apre il link vede questa tavola con i livelli, l'inquadratura e gli
                            appunti che hai accesi adesso, e può spostarsi e, se vuoi, misurare. Non serve un
                            account e non si può cambiare niente. Gli appunti corretti o eliminati
                            si aggiornano anche lì; i livelli e la versione li cambi tu da qui.
                            Vale finché non lo revochi.
                        </p>
                        <p v-if="condivisione.statoLink.avviso" class="avviso-link">⚠ {{ condivisione.statoLink.avviso }}</p>

                        <form class="crea-link" @submit.prevent="creaLink">
                            <label for="link-nome" class="muted">Per chi è <small>(facoltativo)</small></label>
                            <input id="link-nome" v-model="condivisione.link.nome" maxlength="60"
                                   placeholder="Es. Impresa Rossi" />
                            <template v-if="versioniPerLink.length > 1">
                                <label for="link-versione" class="muted">Versione</label>
                                <select id="link-versione" v-model="condivisione.link.versione">
                                    <option :value="null">Sempre l'ultima</option>
                                    <option v-for="v in versioniPerLink" :key="v.numero" :value="v.numero">
                                        Solo la v{{ v.numero }}{{ v.corrente ? ' (attuale)' : '' }}
                                    </option>
                                </select>
                            </template>
                            <!-- Chiusa di base: quasi sempre il link è solo
                                 «guarda questo» come lo vedi adesso, e
                                 l'elenco dei livelli è lungo. -->
                            <details v-if="livelli.length" class="scegli-interruttori"
                                     :open="condivisione.link.interruttori.length > 0">
                                <summary>
                                    Livelli
                                    <small class="muted">({{ condivisione.link.interruttori.length ? `${condivisione.link.interruttori.length} con pulsante` : 'come li vedi adesso, nessun pulsante' }})</small>
                                </summary>
                                <p class="muted spiega-interruttori">
                                    «Vede»: i livelli che compaiono a chi apre il link, di base quelli
                                    accesi adesso. «Pulsante»: fra quelli visibili, quelli che potrà
                                    accendere e spegnere da sé. Puoi dare a ciascun pulsante un nome
                                    più chiaro di quello del livello.
                                </p>
                                <SceltaInterruttori v-model="condivisione.link.interruttori"
                                                    v-model:etichette="condivisione.link.etichette"
                                                    v-model:accesi="condivisione.link.accesi" :livelli="livelli" />
                            </details>
                            <label class="consenti-misura">
                                <input type="checkbox" v-model="condivisione.link.misura" />
                                Può misurare <small class="muted">(un pulsante 📏 in un angolo della tavola)</small>
                            </label>
                            <button class="btn" :disabled="condivisione.salvando">
                                {{ condivisione.salvando ? 'Creo…' : 'Crea il link' }}
                            </button>
                        </form>
                    </template>

                    <div v-else class="link-pronto">
                        <strong>Il link è pronto.</strong>
                        <input :value="indirizzoLink(condivisione.link.creato)" readonly
                               aria-label="Indirizzo del link" @focus="$event.target.select()" />
                        <div class="link-azioni">
                            <button type="button" class="btn" @click="copiaLink(condivisione.link.creato)">
                                {{ condivisione.link.copiato === condivisione.link.creato.id ? '✓ Copiato' : '📋 Copia' }}
                            </button>
                            <button v-if="navigatorConShare" type="button" class="btn btn-light"
                                    @click="inviaLink(condivisione.link.creato)">📤 Invia</button>
                        </div>
                    </div>

                    <p v-if="condivisione.errore" class="error">{{ condivisione.errore }}</p>

                    <!-- Quelli già mandati, per revocarli: un link non ha
                         scadenza, e l'unico modo di chiuderlo è da qui. -->
                    <div v-if="condivisione.link.elenco?.length" class="link-attivi">
                        <div class="titoletto">Link attivi su questa tavola</div>
                        <template v-for="l in condivisione.link.elenco" :key="l.id">
                        <div class="link-attivo">
                            <span class="link-chi">
                                {{ l.nome || 'Senza nome' }}
                                <small class="muted">{{ quandoLink(l) }}<template v-if="l.creato_da"> · {{ l.creato_da }}</template><template v-if="l.interruttori?.length"> · {{ l.interruttori.length }} {{ l.interruttori.length === 1 ? 'interruttore' : 'interruttori' }}</template><template v-if="l.misura"> · misura</template></small>
                            </span>
                            <select v-if="versioniPerLink.length > 1" class="link-versione"
                                    :value="l.versione ?? ''" aria-label="Versione mostrata dal link"
                                    @change="versioneDelLink(l, $event.target.value)">
                                <option value="">Ultima</option>
                                <option v-for="v in versioniPerLink" :key="v.numero" :value="v.numero">v{{ v.numero }}</option>
                            </select>
                            <button v-if="condivisione.statoLink" type="button" class="btn btn-light btn-sm"
                                    title="Livelli, inquadratura e appunti come li vedi adesso"
                                    @click="comeVedoOra(l)">
                                {{ condivisione.link.aggiornato?.id === l.id && condivisione.link.aggiornato.fatto === 'stato' ? '✓' : '⟳' }}<span class="scritta"> Come vedo ora</span>
                            </button>
                            <button type="button" class="btn btn-light btn-sm" title="Copia l'indirizzo" @click="copiaLink(l)">
                                {{ condivisione.link.copiato === l.id ? '✓' : '📋' }}
                            </button>
                            <button v-if="livelli.length" type="button" class="btn btn-sm"
                                    :class="condivisione.link.modifica?.id === l.id ? 'btn-attivo' : 'btn-light'"
                                    title="I livelli che chi ha il link vede, e quelli che può accendere e spegnere"
                                    :aria-expanded="condivisione.link.modifica?.id === l.id"
                                    @click="apriInterruttori(l)">
                                {{ condivisione.link.aggiornato?.id === l.id && condivisione.link.aggiornato.fatto === 'interruttori' ? '✓' : '🎚' }}<span class="scritta"> Livelli</span>
                            </button>
                            <button type="button" class="btn btn-sm" :class="l.misura ? 'btn-attivo' : 'btn-light'"
                                    :aria-pressed="!!l.misura"
                                    :title="l.misura ? 'Chi ha il link può misurare: tocca per togliergli il metro' : 'Chi ha il link non può misurare: tocca per dargli il metro'"
                                    @click="aggiornaLink(l, { misura: !l.misura }, 'misura')">
                                {{ condivisione.link.aggiornato?.id === l.id && condivisione.link.aggiornato.fatto === 'misura' ? '✓' : '📏' }}
                            </button>
                            <a class="btn btn-light btn-sm" :href="indirizzoLink(l)" target="_blank" rel="noopener"
                               title="Apri il link come lo vede chi l'ha ricevuto">↗</a>
                            <button type="button" class="btn btn-light btn-sm" title="Revoca il link" @click="revocaLink(l)">Revoca</button>
                        </div>
                        <div v-if="condivisione.link.modifica?.id === l.id" class="link-interruttori">
                            <p class="muted spiega-interruttori">
                                «Vede»: i livelli che compaiono a chi ha questo link. «Pulsante»: fra
                                quelli visibili, quelli che può accendere e spegnere da sé.
                                L'inquadratura e gli appunti restano quelli del link. Chi ha la
                                pagina aperta vede le modifiche alla prossima ricarica.
                            </p>
                            <SceltaInterruttori v-model="condivisione.link.modifica.interruttori"
                                                v-model:etichette="condivisione.link.modifica.etichette"
                                                v-model:accesi="condivisione.link.modifica.accesi" :livelli="livelli" />
                            <div class="link-azioni">
                                <button type="button" class="btn btn-sm" :disabled="condivisione.link.modifica.salvando"
                                        @click="salvaInterruttori(l)">{{ condivisione.link.modifica.salvando ? 'Salvo…' : 'Salva' }}</button>
                                <button type="button" class="btn btn-light btn-sm" @click="condivisione.link.modifica = null">Annulla</button>
                            </div>
                        </div>
                        </template>
                        <p v-if="condivisione.statoLink?.avviso && condivisione.link.aggiornato?.fatto === 'stato'" class="avviso-link">
                            ⚠ {{ condivisione.statoLink.avviso }}
                        </p>
                    </div>

                    <div class="modal-actions">
                        <button type="button" class="btn btn-light" :disabled="condivisione.salvando"
                                @click="condivisione.passo = 'scelta'">Indietro</button>
                        <button type="button" class="btn btn-light" @click="condivisione = null">Chiudi</button>
                    </div>
                </div>

                <form v-else class="compito" @submit.prevent="creaCosaDaFare">
                    <!-- I due elenchi non si guardano nello stesso momento: uno
                         sul posto col telefono in mano, l'altro alla scrivania.
                         Sono lì entrambi perché da una tavola annotata nasce
                         tanto un controllo in cantiere quanto una telefonata. -->
                    <div class="ambiti">
                        <label class="ambito" :class="{ scelto: condivisione.compito.ambito === 'cantiere' }">
                            <input v-model="condivisione.compito.ambito" type="radio" value="cantiere" />
                            🏗 Da fare in cantiere
                        </label>
                        <label class="ambito" :class="{ scelto: condivisione.compito.ambito === 'studio' }">
                            <input v-model="condivisione.compito.ambito" type="radio" value="studio" />
                            🗂 Da fare in studio
                        </label>
                    </div>

                    <label for="compito-testo" class="muted">Cosa c'è da fare</label>
                    <input id="compito-testo" v-model="condivisione.compito.testo" maxlength="500"
                           :placeholder="condivisione.compito.ambito === 'cantiere'
                               ? 'Controllare il parapetto come nell\'appunto…'
                               : 'Mandare all\'impresa il particolare segnato…'" />

                    <div class="campi">
                        <!-- La priorità solo in studio, come nella scheda del
                             cantiere: sul posto l'ordine lo decide il giro. -->
                        <label v-if="condivisione.compito.ambito === 'studio'" class="campo">
                            <span class="muted">Priorità</span>
                            <select v-model="condivisione.compito.priorita">
                                <option v-for="p in PRIORITA" :key="p.chiave" :value="p.chiave">
                                    {{ p.pallino }} {{ p.nome }}
                                </option>
                            </select>
                        </label>

                        <label class="campo">
                            <span class="muted">Assegna a</span>
                            <select v-model="condivisione.compito.assegnato_a">
                                <option value="">nessuno per ora</option>
                                <option v-for="u in utenti" :key="u.id" :value="u.id">{{ u.name }}</option>
                            </select>
                        </label>
                    </div>

                    <p v-if="condivisione.errore" class="error">{{ condivisione.errore }}</p>

                    <div class="modal-actions">
                        <button type="button" class="btn btn-light" :disabled="condivisione.salvando"
                                @click="condivisione.passo = 'scelta'">Indietro</button>
                        <button class="btn" :disabled="!condivisione.compito.testo.trim() || condivisione.salvando">
                            {{ condivisione.salvando ? 'Creo…' : 'Crea con l\'immagine' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Le domande di conferma: dentro il contenitore per la stessa
             ragione del foglio qui sopra, e dopo di lui per stargli sopra. -->
        <div v-if="domanda" class="modal-backdrop domanda" @click.self="rispondi(false)">
            <div class="modal" role="alertdialog" aria-modal="true">
                <p class="testo-domanda">{{ domanda.testo }}</p>
                <div class="modal-actions">
                    <button type="button" class="btn btn-light" @click="rispondi(false)">Annulla</button>
                    <button ref="pulsanteSi" type="button" class="btn" :class="{ 'btn-danger': domanda.pericolo }"
                            @click="rispondi(true)">{{ domanda.si }}</button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.visualizzatore { display: flex; flex-direction: column; gap: 8px; }

.barra { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.separatore { flex: 1; font-size: .85rem; }

/* Il disegno vuole spazio: su schermo intero prende quasi tutta l'altezza
   utile, sul telefono si accontenta ma resta il pezzo di pagina più grande. */
.area {
    position: relative;
    display: flex;
    height: min(70vh, 720px);
    min-height: 320px;
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
    background: #fff;
}

/* Riferimento per gli strati che ci stanno sopra — appunti, metro, etichetta —
   e ritaglio che impedisce loro di sconfinare sul pannello dei livelli. */
.tela { flex: 1; min-width: 0; position: relative; overflow: hidden; }

/* Il mirino dice che si sta misurando: senza, il primo clic sembra non fare
   niente finché non se ne fa un secondo. */
.area.in-misura .tela { cursor: crosshair; }

/* Col metro in mano il browser non deve prendersi il gesto per scorrere la
   pagina. Col dito ci pensava già la libreria; con la penna no, e il browser
   la trattava come l'inizio di uno scorrimento: annullava il tocco, e la punta
   sembrava non essere nemmeno riconosciuta. */
.area.in-misura .tela,
.area.in-misura :deep(canvas) { touch-action: none; }

.mirino {
    position: absolute;
    left: 50%;
    top: 50%;
    width: 60px;
    height: 60px;
    transform: translate(-50%, -50%);
    z-index: 2;
    pointer-events: none;
}

.mirino line { stroke-linecap: round; }
.mirino-sotto line { stroke: #fff; stroke-width: 5; opacity: .85; }
.mirino-sopra line { stroke: var(--rosso); stroke-width: 2; }

/* In cima alla tavola, sopra il disegno ma senza rubargli il tocco. */
.suggerimento-metro {
    position: absolute;
    top: 10px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 3;
    max-width: calc(100% - 24px);
    padding: 5px 12px;
    border-radius: 8px;
    background: rgba(28, 39, 51, .82);
    color: #fff;
    font-size: .82rem;
    text-align: center;
    pointer-events: none;
}

/* In basso al centro, dove arriva il pollice di chi tiene il tablet. */
.posa-punto {
    position: absolute;
    left: 50%;
    bottom: 14px;
    transform: translateX(-50%);
    z-index: 4;
    padding: 10px 18px;
    font-size: 1rem;
    white-space: nowrap;
    box-shadow: 0 2px 10px rgba(0, 0, 0, .25);
}

/* Gli strati sopra la tavola.
 *
 * Lo `z-index` non è decorativo: la tela di WebGL la crea la libreria e finisce
 * **dopo** questi nell'ordine del documento, quindi senza ci disegna sopra e
 * l'inchiostro sparisce. Il numero della misura sta sopra l'inchiostro, perché
 * è la cosa che si deve leggere. */
.metro {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    z-index: 2;
    /* Non deve rubare il puntatore: sotto ci si sposta e si ingrandisce. */
    pointer-events: none;
}

/* Due tratti sovrapposti: uno bianco più largo sotto, così la misura si legge
   anche sopra un disegno fitto di linee nere. */
.tratto-sotto { stroke: #fff; stroke-width: 5; stroke-linecap: round; opacity: .85; }
.tratto { stroke: var(--rosso); stroke-width: 1.6; stroke-linecap: round; }
.estremo { fill: var(--rosso); stroke: #fff; stroke-width: 1.5; }
.aggancio { fill: none; stroke: var(--rosso); stroke-width: 2; }

.etichetta-misura {
    position: absolute;
    z-index: 3;
    transform: translate(-50%, -140%);
    background: var(--rosso);
    color: #fff;
    padding: 2px 7px;
    border-radius: 6px;
    font-size: .82rem;
    font-weight: 600;
    white-space: nowrap;
    pointer-events: none;
}

.lettura {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex: 1;
    font-weight: 600;
    color: var(--rosso);
}

.azzera {
    border: 0;
    background: none;
    cursor: pointer;
    color: var(--rosso);
    font-size: 1.05rem;
    line-height: 1;
}

/* Le scorciatoie: gruppi e inquadrature. */
.scorciatoie { padding: 6px 12px 0; }

.titoletto {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    font-size: .74rem;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #8b95a1;
    margin-bottom: 4px;
}

/* Il titolo di ogni sezione del pannello la chiude e la riapre. Un pulsante
   vero, non il testo cliccabile: i «+ salva» accanto restano pulsanti a sé e
   non commutano la sezione. */
.titolo-sezione {
    display: inline-flex;
    align-items: baseline;
    gap: 4px;
    border: 0;
    background: none;
    padding: 0;
    cursor: pointer;
    font: inherit;
    color: inherit;
    text-transform: inherit;
    letter-spacing: inherit;
}
.titolo-sezione:hover { color: var(--primary); }
.titolo-sezione .freccia { display: inline-block; font-size: .8em; transition: transform .15s; }
.titolo-sezione .freccia.chiusa { transform: rotate(-90deg); }
.conteggio-sezione { margin-left: 5px; text-transform: none; color: #a3acb5; }

.aggiungi, .rifai, .togli, .applica {
    border: 0;
    background: none;
    cursor: pointer;
    font: inherit;
}

.aggiungi { color: var(--primary); font-size: .78rem; text-transform: none; letter-spacing: 0; }

.pastiglie { display: flex; flex-wrap: wrap; gap: 4px; }

.scorciatoia {
    display: inline-flex;
    align-items: center;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    overflow: hidden;
}

.scorciatoia.attiva { border-color: var(--primary); background: #eef3fa; }

.applica { padding: 2px 8px; font-size: .8rem; color: inherit; }
.scorciatoia.attiva .applica { color: var(--primary); font-weight: 600; }

.rifai, .togli { padding: 2px 5px; font-size: .78rem; color: #8b95a1; }
.rifai:hover, .togli:hover { color: var(--rosso); }

/* --- Appunti ---------------------------------------------------------- */

/* I tratti stanno sopra la tela e sotto il metro, e non rubano il puntatore:
   la penna intercetta i gesti in cattura sul contenitore della tela, non qui,
   perché quando la penna è posata sotto ci si deve poter spostare. */
.lucido {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    z-index: 1;
    pointer-events: none;
}

/* I punti delle fotografie: sopra l'inchiostro e sotto il numero del metro.
   Il contenitore non prende il puntatore, i segni sì. */
.punti-foto {
    position: absolute;
    inset: 0;
    z-index: 2;
    pointer-events: none;
    overflow: hidden;
}

.punto-foto {
    position: absolute;
    transform: translate(-50%, -50%);
    pointer-events: auto;
    display: inline-flex;
    align-items: center;
    gap: 2px;
    padding: 3px 6px;
    border: 2px solid #fff;
    border-radius: 999px;
    background: #d63333;
    color: #fff;
    font-size: 13px;
    line-height: 1;
    box-shadow: 0 1px 4px rgba(0, 0, 0, .35);
    cursor: pointer;
}

.punto-foto .quante { font-size: 11px; font-weight: 700; }
/* Un punto senza foto ancora: segnato prima del giro, si riempirà passando. */
.punto-foto.vuoto { background: #8b95a1; }
.punto-foto.evidenziato { outline: 3px solid #ffbf00; outline-offset: 1px; }
/* Una foto di una serie, appoggiata al centro della sua area finché qualcuno
   dal telefono non la posiziona: si vede subito, ma non dove è stata presa. */
.punto-foto.da-posizionare { background: #7c3aed; border-style: dashed; }

/* Una foto messa su un'altra tavola dello stesso piano: qui il posto è calcolato. */
.punto-foto.riflesso { background: #1f6fb2; }

/* I punti comuni: una croce sul posto esatto, il nome accanto per non coprirlo. */
.punti-comuni, .punti-comuni svg { position: absolute; inset: 0; width: 100%; height: 100%; z-index: 2; pointer-events: none; overflow: hidden; }
.punti-comuni polygon { fill: rgba(15, 138, 95, .06); stroke: #0f8a5f; stroke-width: 1.5; stroke-dasharray: 8 5; }
.punti-comuni span { position: absolute; width: 0; height: 0; }
.punti-comuni span::before, .punti-comuni span::after { content: ''; position: absolute; background: #0f8a5f; box-shadow: 0 0 0 1px #fff; }
.punti-comuni span::before { left: -10px; top: -1px; width: 20px; height: 2px; }
.punti-comuni span::after { left: -1px; top: -10px; width: 2px; height: 20px; }
.punti-comuni b { position: absolute; left: 7px; top: -25px; padding: 1px 6px; border-radius: 4px; background: #0f8a5f; color: #fff; font-size: 13px; }

/* I coni ottici: sotto i pulsanti e senza puntatore, si guardano e basta. */
.coni-foto { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; }
.coni-foto path { fill: rgba(214, 51, 51, .22); stroke: #d63333; stroke-width: 1.5; }
.coni-foto path.evidenziato { fill: rgba(255, 191, 0, .3); stroke: #e0a800; }

/* Con la penna in mano il dito scrive: niente scorrimento della pagina, o il
   primo tratto su un tablet porterebbe via la pagina invece del segno. */
.area.con-penna .tela { cursor: crosshair; touch-action: none; }
.area.con-penna :deep(canvas) { touch-action: none; }

/* L'esito della condivisione si legge nella barra: sul telefono il pannello
   dove sta l'altro messaggio è quasi sempre chiuso. In grigio e non in rosso:
   «immagine scaricata» non è un errore, è quello che è successo. */
.annuncio { font-size: .85rem; max-width: 22ch; }

/* Il modulo della calibrazione sta nella barra, in riga con il resto: è la
   risposta a una misura che si ha davanti, e portarla in una finestra
   coprirebbe proprio la distanza di cui si sta parlando. */
.calibra {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: .8rem;
}

.calibra input, .calibra select {
    padding: 2px 6px;
    font-size: .8rem;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: #fff;
}

.calibra select { max-width: 160px; }

.scegli-sfondo {
    flex: none;
    width: auto;
    padding: 4px 6px;
    font-size: .82rem;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: #fff;
    min-height: 30px;
}

.unita-misura select {
    padding: 2px 6px;
    font-size: .8rem;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: #fff;
    max-width: 220px;
}

/* Due righe: i pulsanti, poi colori e spessori. Prende la riga intera delle
   opzioni, e il suggerimento va sotto. */
.penne { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; flex-basis: 100%; }
.strumenti-appunti { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
.tratto-appunti { display: flex; flex-wrap: wrap; align-items: center; gap: 3px; }

/* Due posizioni affiancate, non un interruttore che cambia scritta: quale
   delle due è accesa si vede senza doverlo interpretare. */
.chi-scrive { display: inline-flex; align-items: center; gap: 3px; margin-left: 4px; }
.chi-scrive .muted { font-size: .78rem; }

.pennarello {
    width: 18px;
    height: 18px;
    border: 2px solid transparent;
    border-radius: 50%;
    padding: 0;
    cursor: pointer;
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .7);
}

.pennarello.scelto { border-color: var(--testo, #1c2733); }

.calibro.lettera { font-weight: 700; line-height: 1; color: var(--testo, #1c2733); }

.scrittura-testo {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin: 0 0 6px;
}

.scrittura-testo textarea, .scrittura-testo input {
    flex: 1;
    min-width: 200px;
    font: inherit;
    padding: 6px 8px;
    border: 1px solid var(--border);
    border-radius: 6px;
    resize: vertical;
}

.scrittura-testo small { flex-basis: 100%; }

.calibro {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 18px;
    border: 1px solid var(--border);
    border-radius: 4px;
    background: #fff;
    padding: 0;
    cursor: pointer;
}

.calibro.scelto { border-color: var(--primary); background: #eef3fa; }
.calibro span { display: block; background: #44505d; border-radius: 999px; }

/* Un foglio per riga, non una pastiglia: qui ci sono un interruttore, un nome,
   quanti tratti e due o tre comandi, che in fila su una pastiglia non ci
   stanno. Sono anche pochi, mentre i gruppi sono tanti e corti. */
.foglio {
    display: flex;
    align-items: center;
    gap: 2px;
    padding: 2px 0;
    border-bottom: 1px solid #f1f3f6;
}

.foglio:last-of-type { border-bottom: 0; }
.foglio.attivo .applica { color: var(--primary); font-weight: 600; }
/* Il nome si accorcia con i puntini invece di andare a capo: una riga alta il
   doppio delle altre fa perdere l'elenco. */
.foglio .applica {
    flex: 1;
    min-width: 0;
    text-align: left;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.foglio .quanti { font-size: .72rem; }
.foglio-nuovo { margin-top: 4px; }
.foglio .interruttore { font-size: .8rem; }

/* --- Il foglio della condivisione ------------------------------------- */

/* L'anteprima: alta quanto basta a riconoscere l'inquadratura, non a studiarla
   — la tavola vera sta dietro, e questa serve solo a confermare che si sta
   consegnando quello che si crede. */
.anteprima-condivisa {
    display: block;
    width: 100%;
    max-height: 220px;
    object-fit: contain;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 8px;
    margin-bottom: 14px;
}

.scelte { display: flex; flex-direction: column; gap: 8px; }

/* Voci alte e con la loro spiegazione sotto, non pulsanti in fila: si scelgono
   col dito in cantiere, e «Con un'app» accanto a «Crea una cosa da fare» sono
   due cose troppo diverse per stare su una riga sola. */
.scelta {
    display: flex;
    flex-direction: column;
    gap: 2px;
    width: 100%;
    padding: 11px 13px;
    text-align: left;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 10px;
    cursor: pointer;
    font: inherit;
}

.scelta:hover { border-color: var(--primary); background: #f7f9fc; }
.scelta strong { font-size: .95rem; }
.scelta small { font-size: .8rem; }

.compito { display: flex; flex-direction: column; gap: 8px; }
.compito > input { width: 100%; }

.ambiti { display: flex; flex-wrap: wrap; gap: 8px; }

.ambito {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 12px;
    border: 1px solid var(--border);
    border-radius: 999px;
    cursor: pointer;
    font-size: .88rem;
    /* La pastiglia non si spezza in tre righe: se non ci sta, va a capo
       intera. `flex-wrap` sul contenitore fa il resto sul telefono. */
    white-space: nowrap;
    flex: 0 0 auto;
}

/* Lo scelto si vede senza dover cercare quale pallino è pieno. */
.ambito.scelto { border-color: var(--primary); background: #eef3fa; font-weight: 600; }

.campi { display: flex; flex-wrap: wrap; gap: 12px; }
.campo { display: flex; align-items: center; gap: 6px; }
.campo select { width: auto; min-width: 150px; }

/* La spiegazione dell'attesa sotto la fase, non accanto: è una frase, e di
   fianco a «Preparo il disegno…» spingerebbe tutto fuori dal velo. */
.spiega-attesa { display: block; max-width: 34em; margin-top: 8px; text-align: center; line-height: 1.45; }

.battesimo { display: flex; gap: 4px; padding: 4px 0 6px; }
.battesimo input { flex: 1; min-width: 0; padding: 4px 7px; font-size: .82rem; }
/* La scelta della destinazione prende la riga intera: con i nomi dei fogli
   dentro, accanto al campo non ci starebbe. */
.battesimo:has(select) { flex-wrap: wrap; }
.battesimo select { flex: 1 0 100%; min-width: 0; padding: 4px 7px; font-size: .82rem; }

/* Da un link: il visualizzatore è la pagina. Prende l'altezza che gli dà
   chi lo contiene, senza cornice e senza barra. */
.visualizzatore.condiviso { height: 100%; gap: 0; }
.visualizzatore.condiviso .area {
    flex: 1;
    height: auto;
    min-height: 0;
    border: 0;
    border-radius: 0;
}
/* La pagina non deve prendersi il pizzico o lo scorrimento: sulla tavola i
   gesti sono tutti del disegno. */
.visualizzatore.condiviso .tela,
.visualizzatore.condiviso :deep(canvas) { touch-action: none; }

/* Il metro di chi guarda da un link: in un angolo sopra la tavola. Bianco
   velato quando è a riposo, perché il disegno sotto si intraveda; pieno
   quando misura, come gli strumenti della barra normale. */
.metro-condiviso {
    position: absolute;
    top: 8px;
    right: 8px;
    z-index: 4;
    width: 42px;
    height: 42px;
    padding: 0;
    border: 1px solid rgba(0, 0, 0, .18);
    border-radius: 10px;
    background: rgba(255, 255, 255, .9);
    box-shadow: 0 1px 6px rgba(0, 0, 0, .18);
    font-size: 1.25rem;
    line-height: 1;
    cursor: pointer;
    -webkit-tap-highlight-color: transparent;
}
.metro-condiviso.attivo { background: var(--primary); border-color: var(--primary); }
.metro-condiviso:focus-visible { outline: 3px solid #4a90d9; outline-offset: 1px; }
/* Il suggerimento del metro sta in alto al centro: sul telefono è largo
   quasi quanto la tavola, e andrebbe sotto il pulsante. */
.visualizzatore.condiviso .suggerimento-metro { top: 58px; }

.nota-metro {
    position: absolute;
    left: 8px;
    bottom: 8px;
    z-index: 2;
    max-width: calc(100% - 16px);
    padding: 4px 8px;
    border-radius: 6px;
    background: rgba(255, 255, 255, .92);
    font-size: .8rem;
    pointer-events: none;
}
/* Col mirino in fondo c'è «Posa il punto»: la nota gli sta sopra. */
.nota-metro.sopra { bottom: 72px; left: 50%; transform: translateX(-50%); text-align: center; }

/* Gli interruttori di chi guarda da un link: una riga bassa che scorre di
   lato, con «Tutti» fermo a sinistra per aprirli in una finestra. */
.interruttori-condivisi {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 4px 0 4px 6px;
    border-bottom: 1px solid var(--border);
    background: #f6f8fa;
}
.riga-interruttori {
    flex: 1;
    min-width: 0;
    display: flex;
    gap: 5px;
    overflow-x: auto;
    padding-right: 6px;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
}
.riga-interruttori::-webkit-scrollbar { display: none; }
.riga-interruttori .interruttore-link { flex: none; max-width: 60vw; }
.tutti-interruttori {
    flex: none;
    min-height: 30px;
    padding: 2px 9px;
    border: 1px solid var(--border);
    border-radius: 15px;
    background: #fff;
    color: #1f2d3a;
    font-size: .8rem;
    font-weight: 600;
    cursor: pointer;
}
@media (max-width: 480px) {
    .tutti-interruttori .scritta { display: none; }
}
.griglia-interruttori { display: flex; flex-wrap: wrap; gap: 6px; }
.modal-interruttori h3 { margin-top: 0; }
.interruttore-link {
    --colore-livello: #607080;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    min-height: 30px;
    max-width: 100%;
    padding: 2px 10px 2px 6px;
    border: 2px solid var(--colore-livello);
    border-radius: 15px;
    /* Un livello bianco o giallo chiaro sparirebbe sul bianco: un filo
       intorno lo tiene sempre visibile. */
    box-shadow: 0 0 0 1px rgba(0, 0, 0, .15);
    background: #fff;
    color: #6b7785;
    font-size: .8rem;
    font-weight: 600;
    cursor: pointer;
    -webkit-tap-highlight-color: transparent;
}
.interruttore-link .nome { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; text-decoration: line-through; }
.interruttore-link .spia {
    flex: none;
    width: 11px;
    height: 11px;
    border-radius: 50%;
    border: 2px solid var(--colore-livello);
    background: transparent;
}
.interruttore-link.acceso { background: #1f2d3a; border-color: #1f2d3a; color: #fff; }
.interruttore-link.acceso .nome { text-decoration: none; }
.interruttore-link.acceso .spia { background: var(--colore-livello); border-color: #fff; }
.interruttore-link:focus-visible { outline: 3px solid #4a90d9; outline-offset: 1px; }

/* Il passo del link nel foglio della condivisione. */
.spiega-link { font-size: .88rem; margin: 0 0 10px; }
.crea-link { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.crea-link label { flex: 1 0 100%; font-size: .85rem; }
.crea-link input { flex: 1; min-width: 0; }
.link-pronto { display: flex; flex-direction: column; gap: 6px; }
.link-pronto input { width: 100%; font-family: monospace; font-size: .82rem; }
.link-azioni { display: flex; gap: 6px; }
.link-attivi { margin-top: 14px; border-top: 1px solid var(--border); padding-top: 8px; }
.link-attivi .titoletto { font-size: .82rem; font-weight: 600; margin-bottom: 4px; }
.link-attivo { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 4px 0; }
/* A capo, sopra i pulsanti, quando non ci sta: il nome spezzato su quattro
   righe non lo legge nessuno. */
.link-chi { flex: 1 0 140px; min-width: 0; display: flex; flex-direction: column; font-size: .88rem; }
.link-chi small { font-size: .75rem; }
.stato-appunti {
    border: 1px solid transparent;
    border-radius: 999px;
    padding: 3px 10px;
    font-size: .8rem;
    font-weight: 600;
    white-space: nowrap;
    cursor: pointer;
    background: #eef1f5;
    color: #4a5562;
}
.stato-appunti.attesa, .stato-appunti.sessione { background: #fff3d6; color: #8a5a00; border-color: #f0d9a0; }
.stato-appunti.errore { background: #fde8e8; color: #b42318; border-color: #f5b5b5; }
.stato-appunti.ok { background: #e7f6ec; color: #1e7b3c; cursor: default; }
.non-salvato { flex: none; font-size: .75rem; line-height: 1; color: #d99100; }
.non-salvato.errore { color: #b42318; }
.non-salvato.salvo { color: #9aa3ad; }
.unione { display: flex; flex-direction: column; gap: 4px; margin: 4px 0 8px; padding: 6px 8px; border: 1px solid var(--border); border-radius: 6px; }
.unione .vuoto { margin: 0 0 2px; }
.da-unire { display: flex; align-items: center; gap: 6px; font-size: .85rem; cursor: pointer; }
.da-unire input { width: auto; }
.da-unire.escluso { opacity: .55; cursor: not-allowed; }
.nome-unire { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.resta { color: var(--primary, #1d3557); font-weight: 600; }
.azioni-unione { display: flex; gap: 6px; }
.link-attivo .link-versione { width: auto; font-size: .8rem; padding: 2px 4px; }
.crea-link select { flex: 1; min-width: 0; }
.crea-link .consenti-misura { display: flex; align-items: center; gap: 6px; color: inherit; }
.crea-link .consenti-misura input { flex: none; width: auto; }
.scegli-interruttori { flex: 1 0 100%; font-size: .88rem; }
.scegli-interruttori summary { cursor: pointer; padding: 4px 0; }
.spiega-interruttori { font-size: .82rem; margin: 2px 0 6px; }
.link-interruttori { padding: 6px 0 10px 8px; border-left: 3px solid var(--border); margin-bottom: 4px; display: flex; flex-direction: column; gap: 6px; }
.avviso-link { font-size: .82rem; color: #8a5a00; background: #fff6e0; border-radius: 6px; padding: 6px 8px; margin: 0 0 8px; }
@media (max-width: 480px) {
    .link-attivo { flex-wrap: wrap; }
    .link-attivo .scritta { display: none; }
}

/* Schermo intero: il visualizzatore prende tutto, e la tela con lui. */
.visualizzatore.intero {
    background: #fff;
    padding: 10px;
    height: 100vh;
    box-sizing: border-box;
}

/* `min-height: 0`: su un telefono di traverso la striscia delle foto deve
   poterla stringere, o finirebbe fuori dallo schermo. */
.visualizzatore.intero .area { height: 100%; flex: 1; min-height: 0; }

/* Lo schermo intero è un riquadro sopra tutta l'applicazione: sui tablet solo
   quello, che lascia al sistema la sua barra con l'ora e la batteria; sul
   computer va a schermo intero anche la pagina che copre. I dialoghi che
   stanno fuori, come il pannello delle foto, gli vanno sopra: vedi
   `disegno-schermo-intero` in bootstrap.css. */
.visualizzatore.intero.finestra {
    position: fixed;
    inset: 0;
    z-index: 51;
    height: auto;
    display: flex;
    flex-direction: column;
    padding-top: max(10px, env(safe-area-inset-top));
    padding-bottom: max(10px, env(safe-area-inset-bottom));
    --cima: max(10px, env(safe-area-inset-top));
}

/* Barra e opzioni stanno **sopra il disegno**, sovrapposte, nella pagina come
   a schermo intero: cambino quanto vogliono, il disegno sotto non si
   ridimensiona e la vista non salta. Larghe quanto serve, non tutta la riga,
   così accanto resta disegno da vedere. `--cima` e `--lato` sono il margine
   fra il visualizzatore e la tavola, che a schermo intero c'è. `--largo` è la
   larghezza della tela, misurata dallo script: barra e opzioni non escono
   dal disegno e non vanno sopra il pannello dei livelli che gli sta accanto. */
.visualizzatore { position: relative; --cima: 0px; --lato: 0px; }
.visualizzatore.intero { --cima: 10px; --lato: 10px; }

.barra {
    position: absolute;
    top: calc(var(--cima) + 8px);
    left: calc(var(--lato) + 8px);
    max-width: calc(var(--largo, 100%) - 16px);
    z-index: 5;
}

.barra,
.opzioni-strumento {
    padding: 6px 8px;
    border-radius: 10px;
    background: rgba(255, 255, 255, .94);
    box-shadow: 0 2px 10px rgba(15, 34, 49, .18);
}

/* Le opzioni si aprono separate, appena sotto la barra: sono dello strumento
   e non della barra, e vanno via con lui. */
.opzioni-strumento {
    position: absolute;
    top: calc(100% + 6px);
    left: 0;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    width: max-content;
    max-width: min(720px, calc(var(--largo, 100vw) - 16px));
}

.opzioni-strumento:empty { display: none; }
.opzioni-strumento .separatore,
.opzioni-strumento .lettura { flex: none; }
.opzioni-strumento .scrittura-testo { flex-basis: 100%; margin: 0; }

/* Sul telefono il pannello dei livelli si sovrappone alla tela (vedi in fondo),
   e lì la barra gli passa sopra: comincia sotto di lei, o ne avrebbe la testa
   coperta. Sugli schermi larghi il pannello sta accanto alla tela e la barra
   non ci arriva. Cambia il riempimento e non la larghezza: la tela resta
   ferma. */
@media (max-width: 720px) {
    .livelli { padding-top: var(--alto-barra, 0px); }
}

/* Il suggerimento del metro sta in cima alla tavola: lì ora c'è la barra. */
.visualizzatore .suggerimento-metro { top: calc(var(--alto-sopra, 0px) + 10px); }

/* Condividi e Miniatura: una colonna nell'angolo in basso a sinistra della
   tela. */
.barra-angolo {
    position: absolute;
    left: 10px;
    bottom: 10px;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 6px;
    padding: 6px;
    border-radius: 10px;
    background: rgba(255, 255, 255, .94);
    box-shadow: 0 2px 10px rgba(15, 34, 49, .18);
}
.barra-angolo .btn { white-space: nowrap; }

/* Lo stato degli appunti, nell'angolo in basso a destra della tela. `--largo`
   è la larghezza della tela, che sugli schermi larghi si ferma prima del
   pannello dei livelli; senza, l'area intera. */
.stato-appunti.in-angolo {
    position: absolute;
    left: calc(var(--largo, 100%) - 10px);
    bottom: 10px;
    transform: translateX(-100%);
    max-width: calc(var(--largo, 100%) - 20px);
    z-index: 3;
    box-shadow: 0 2px 8px rgba(15, 34, 49, .16);
}

/* La domanda di conferma sta sopra il foglio della condivisione, da cui spesso
   nasce, anche a schermo intero (lì le modali salgono a 53). */
.modal-backdrop.domanda { z-index: 60; }
.domanda .modal { max-width: 440px; }
.testo-domanda { margin: 0; white-space: pre-line; }

/* Il pulsante del metro quando è preso in mano. */
.btn-attivo {
    background: var(--rosso);
    border-color: var(--rosso);
    color: #fff;
}

.velo {
    position: absolute;
    inset: 0;
    display: flex;
    /* In colonna: sotto la fase ci va la spiegazione dell'attesa, e in riga
       spingerebbe la fase fuori dal velo su uno schermo stretto. */
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 0 16px;
    text-align: center;
    background: rgba(255, 255, 255, .85);
    pointer-events: none;
}

.errore { color: var(--rosso); }

.livelli {
    width: 260px;
    flex: none;
    border-left: 1px solid var(--border);
    background: #fcfcfd;
    display: flex;
    flex-direction: column;
    /* Scorre tutta la colonna quando non ci sta: gruppi, inquadrature e
       appunti hanno la loro altezza, e con molti fogli — o con il modulo per
       unirli aperto — andavano oltre il fondo, tagliati e irraggiungibili. */
    overflow-y: auto;
    overscroll-behavior: contain;
}

/* La prima sezione non ha più sopra la testa del pannello: un po' d'aria in
   cima al posto suo. */
.livelli > .scorciatoie:first-child { padding-top: 12px; }

/* I livelli in fondo, staccati da quello che c'è sopra: le altre sezioni sono
   elenchi corti di nomi, questa è una colonna intera. */
.sezione-livelli { margin-top: 6px; }

.livelli-azioni { display: flex; gap: 6px; padding: 4px 12px 8px; flex-wrap: wrap; }

.vuoto { padding: 0 12px; font-size: .88rem; }

.livelli ul { list-style: none; margin: 0; padding: 0 4px 8px; overflow-y: auto; flex: 1 1 auto; min-height: 160px; }

/* Nella colonna del pannello si restringe solo l'elenco dei livelli, che
   scorre. Tutto il resto tiene la sua altezza: con quaranta livelli la
   colonna è piena, e i comandi sopra — il selettore dei colori per primo —
   venivano schiacciati fino a tagliare le scritte. L'elenco però non scende
   sotto qualche riga: quando sopra c'è troppo, scorre la colonna intera. */
.livelli > :not(ul) { flex: none; }

.livelli li {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 3px 6px;
    border-radius: 6px;
}

.livelli li:hover { background: #eef1f5; }
.livelli li.nascosto .nome { color: #9aa3ad; text-decoration: line-through; }

.interruttore {
    border: 0;
    background: none;
    cursor: pointer;
    font-size: .95rem;
    line-height: 1;
    padding: 3px;
}

.pastiglia {
    width: 10px;
    height: 10px;
    border-radius: 2px;
    border: 1px solid rgba(0, 0, 0, .25);
    flex: none;
}

.nome {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: .86rem;
}

.lucchetto { font-size: .75rem; }

.solo {
    border: 0;
    background: none;
    color: var(--primary);
    cursor: pointer;
    font-size: .75rem;
    opacity: 0;
}

.livelli li:hover .solo, .solo:focus { opacity: 1; }

/* Il riga va a capo per il cursore della trasparenza, che prende tutta la
   larghezza sotto il nome. */
.livelli li { flex-wrap: wrap; }

/* I comandi di riga hanno un'area da toccare di 28 px anche se il segno è
   piccolo: in cantiere il pannello si usa col dito. */
.trasparenza, .a-colori {
    min-width: 28px;
    min-height: 28px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.trasparenza {
    border: 0;
    background: none;
    cursor: pointer;
    font-size: .85rem;
    color: #6b7785;
    padding: 2px 4px;
    opacity: .45;
}

.livelli li:hover .trasparenza, .trasparenza:focus, .trasparenza.regolata { opacity: 1; }
.trasparenza.regolata { color: var(--primary); font-weight: 600; }

.cursore {
    flex-basis: 100%;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 2px 4px 4px 26px;
    font-size: .78rem;
    color: #44505d;
}

.cursore input { flex: 1; min-width: 0; }
.cursore strong { width: 34px; text-align: right; }

.modo-colori {
    display: flex;
    margin: 0 12px 8px;
    border: 1px solid var(--border);
    border-radius: 7px;
    overflow: hidden;
}

.modo-colori button {
    flex: 1;
    border: 0;
    background: #fff;
    /* Abbastanza alto da prenderlo col dito: in cantiere il disegno si
       guarda dal telefono. */
    min-height: 34px;
    padding: 6px 0;
    font-size: .88rem;
    cursor: pointer;
    color: #44505d;
}

.modo-colori button + button { border-left: 1px solid var(--border); }

.a-colori {
    border: 1px solid transparent;
    background: none;
    cursor: pointer;
    font-size: .95rem;
    line-height: 1;
    padding: 2px 4px;
    border-radius: 6px;
    filter: grayscale(1);
    opacity: .45;
}

.livelli li:hover .a-colori, .a-colori:focus { opacity: .8; }
.a-colori.attivo { filter: none; opacity: 1; border-color: var(--border); background: #fff; }
.modo-colori button.attivo { background: var(--primary); color: #fff; }

/* La linguetta che apre e chiude il pannello: a metà altezza, dove la barra
   sopra il disegno non arriva, appoggiata al bordo sinistro della colonna o,
   a pannello chiuso, al bordo destro della tavola. */
.linguetta {
    position: absolute;
    top: 50%;
    right: 0;
    transform: translateY(-50%);
    z-index: 4;
    width: 18px;
    height: 56px;
    padding: 0;
    border: 1px solid var(--border);
    border-right: 0;
    border-radius: 8px 0 0 8px;
    background: #fcfcfd;
    color: #44505d;
    font-size: 1.1rem;
    line-height: 1;
    cursor: pointer;
    box-shadow: -2px 0 6px rgba(0, 0, 0, .06);
}
.linguetta:hover { color: var(--primary); background: #fff; }
.linguetta.aperta { right: 260px; }
.linguetta .spenti {
    position: absolute;
    top: 6px;
    left: 50%;
    width: 6px;
    height: 6px;
    margin-left: -3px;
    border-radius: 50%;
    background: var(--primary);
}

/* Sul telefono il pannello dei livelli non può stare accanto al disegno:
   toglierebbe metà della tavola. Si sovrappone, e si chiude quando serve. */
@media (max-width: 720px) {
    .linguetta.aperta { right: min(78%, 300px); }

    .livelli {
        position: absolute;
        top: 0;
        right: 0;
        bottom: 0;
        width: 78%;
        max-width: 300px;
        box-shadow: -6px 0 16px rgba(0, 0, 0, .12);
        z-index: 3;
    }

    .solo { opacity: 1; }
}
</style>

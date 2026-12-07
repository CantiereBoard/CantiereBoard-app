<script setup>
import { ref, computed, onMounted } from 'vue';
import Avviso from './Avviso.vue';
import api from '../lib/api';
import { formatEuro } from '../lib/format';

const props = defineProps({
    ganttId: { type: Number, required: true },
    // Chi non può modificare la pianificazione apre la lavorazione per
    // leggerla: i campi restano visibili ma spenti, e mancano Salva ed Elimina.
    solaLettura: { type: Boolean, default: false },
    // null = nuova lavorazione
    lavorazione: { type: Object, default: null },
    // Lavorazioni già presenti nel diagramma: servono per il padre e per le
    // dipendenze. Sono le radici e le figlie, appiattite.
    altre: { type: Array, default: () => [] },
    // Imprese, artigiani e tecnici associati al cantiere, già normalizzati in
    // { tipo, id, nome, colore }.
    assegnatari: { type: Array, default: () => [] },
    // Le imprese non ancora scelte già scritte sul cantiere: { id, nome,
    // colore }. Servono all'autocompletamento del nome.
    impreseDaDefinire: { type: Array, default: () => [] },
    // Se il diagramma consente di scriverne di nuove.
    conImpreseDaDefinire: { type: Boolean, default: false },
    // I preventivi a forfait del cantiere: { id, oggetto, importo, fornitore }.
    // Servono a dire «questa lavorazione è già dentro quella cifra» invece di
    // darle un prezzo che sarebbe contato due volte.
    preventivi: { type: Array, default: () => [] },
    // Se valorizzato, la nuova lavorazione nasce figlia di questa.
    padreIniziale: { type: Number, default: null },
    // Se valorizzato, la nuova lavorazione si inserisce subito prima di questa
    // invece di andare in coda.
    primaDi: { type: Number, default: null },
    // 'reale' oppure 'relativa': decide se si chiedono date o giorni.
    scala: { type: String, default: 'reale' },
    // Il giorno che vale "Giorno 1", per tradurre giorni in date e viceversa.
    dataZero: { type: String, default: null },
    // Se su questo cantiere si parla di soldi. Spenta, il modulo non chiede né
    // l'importo né il forfait: sono la stessa scelta, e mostrarne uno solo
    // lascerebbe metà della questione aperta.
    conEconomia: { type: Boolean, default: true },
});

const emit = defineEmits(['salvata', 'eliminata', 'chiudi']);

const nuova = computed(() => props.lavorazione === null);
const salvando = ref(false);
const errore = ref('');

const form = ref({
    nome: '',
    // 'lavorazione' | 'milestone'
    tipo: 'lavorazione',
    data_inizio: '',
    data_fine: '',
    avanzamento: 0,
    importo: '',
    preventivo_id: null,
    note: '',
    // Si inserisce quello che si è deciso di fare: l'incertezza è l'eccezione
    // da segnalare, non la regola da smentire a ogni riga.
    confermata: true,
    // Aspetta una decisione: compare nella dashboard fra le lavorazioni da
    // programmare finché non la si toglie.
    da_programmare: false,
    parent_id: null,
    assegnatario: '',   // "tipo:id", stringa unica per il menu a tendina
    // Con `assegnatario` uguale a DA_DEFINIRE: il nome scritto a mano.
    nomeDaDefinire: '',
});

/** Il valore del menu che apre il campo per scrivere un'impresa non ancora scelta. */
const DA_DEFINIRE = 'da_definire';

/**
 * Un nome ridotto a come lo confronta il database: la collation
 * `utf8mb4_unicode_ci` non distingue maiuscole né accenti, e spazi doppi o in
 * coda il server li toglie. Se qui il confronto fosse più severo, il dialogo
 * direbbe «nuova» a un'impresa che il server riconosce come già esistente.
 */
function chiaveNome(nome) {
    return (nome ?? '')
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .toLowerCase().replace(/\s+/g, ' ').trim();
}

/** Quante lettere vanno cambiate, tolte o aggiunte per passare da a a b. */
function distanza(a, b) {
    let prima = Array.from({ length: b.length + 1 }, (_, j) => j);

    for (let i = 1; i <= a.length; i++) {
        const riga = [i];
        for (let j = 1; j <= b.length; j++) {
            riga[j] = Math.min(prima[j] + 1, riga[j - 1] + 1, prima[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
        }
        prima = riga;
    }

    return prima[b.length];
}

const daDefinire = computed(() => form.value.assegnatario === DA_DEFINIRE);

/**
 * Se il campo del nome l'ha aperto il dialogo da sé, su una lavorazione senza
 * nessuno: sul diagramma che consente le imprese da definire è quasi sempre lì
 * che si vuole scrivere. Ma riaprire la barra per cambiarle una data non deve
 * obbligare a scegliere «nessuno»: lasciato vuoto, il campo vale nessuno.
 */
const daDefinireAperto = ref(false);

/** Il campo è aperto ma nessuno ci ha scritto: si salva come «nessuno». */
const daDefinireVuoto = computed(() => daDefinire.value && !form.value.nomeDaDefinire.trim());

/**
 * Se si possono offrire le imprese da definire: sul diagramma che le consente,
 * oppure su una lavorazione che ne ha già una — spegnere l'opzione non deve
 * far sparire dal menu l'impresa che la barra porta.
 */
const offreDaDefinire = computed(() => props.conImpreseDaDefinire || props.lavorazione?.assegnatario?.tipo === 'da_definire');

/** L'impresa già scritta sul cantiere con questo nome, se c'è. */
const daDefinireUguale = computed(() => {
    const chiave = chiaveNome(form.value.nomeDaDefinire);
    return chiave ? props.impreseDaDefinire.find((i) => chiaveNome(i.nome) === chiave) ?? null : null;
});

/**
 * Un nome nuovo che somiglia troppo a uno già usato: quasi certamente una
 * lettera sbagliata, che darebbe alla stessa impresa un secondo colore. Lo si
 * fa notare e si offre quello giusto; scriverlo comunque resta possibile,
 * perché «Scavi» e «Scavi 2» possono essere davvero due imprese.
 */
const daDefinireSimile = computed(() => {
    const chiave = chiaveNome(form.value.nomeDaDefinire);
    if (!chiave || daDefinireUguale.value) return null;

    let migliore = null;
    for (const i of props.impreseDaDefinire) {
        const altra = chiaveNome(i.nome);
        const d = distanza(chiave, altra);
        // Due lettere su un nome lungo, una su uno corto: sotto le quattro
        // lettere ogni nome somiglia a tutti gli altri.
        const soglia = Math.min(chiave.length, altra.length) >= 8 ? 2 : 1;
        if (Math.min(chiave.length, altra.length) >= 4 && d <= soglia && (!migliore || d < migliore.d)) {
            migliore = { d, impresa: i };
        }
    }

    return migliore?.impresa ?? null;
});

/** Il nome scritto non si può cambiare: l'opzione è spenta e se ne tiene una già data. */
const nomeDaDefinireBloccato = computed(() => !props.conImpreseDaDefinire);

/**
 * Nella scala relativa non si chiedono date ma un giorno di inizio e una
 * durata: è così che si ragiona quando la data di apertura non si conosce
 * ancora. La conversione da e verso le date vere avviene qui, e il resto
 * dell'applicazione non deve saperne nulla.
 */
/**
 * L'interfaccia chiede "da confermare", il modello memorizza "confermata":
 * la casella deve segnalare l'eccezione, e una casella che nasce già spuntata
 * si legge come un'imposizione da smentire.
 */
const daConfermare = computed({
    get: () => !form.value.confermata,
    set: (valore) => { form.value.confermata = !valore; },
});

/**
 * Una milestone è una data che conta — consegna, collaudo, fine ponteggi —
 * senza durata. Non è una lavorazione corta: è un istante, e nel diagramma si
 * legge come un rombo invece che come una barra.
 *
 * Da qui in avanti la fine non si chiede più: coincide sempre con l'inizio.
 */
const milestone = computed({
    get: () => form.value.tipo === 'milestone',
    set: (valore) => { form.value.tipo = valore ? 'milestone' : 'lavorazione'; },
});

/**
 * Le due strade per dare un prezzo a una lavorazione, e sono alternative.
 *
 * - **proprio**: questa lavorazione costa questa cifra;
 * - **forfait**: è compresa in un preventivo già pattuito, e una cifra sua non
 *   ce l'ha per costruzione — i suoi soldi sono già contati là.
 *
 * Un interruttore e non due campi da compilare a piacere: riempirli entrambi
 * conterebbe due volte gli stessi soldi, ed è un errore che nel totale non si
 * vede. Il server lo rifiuta comunque; qui non si riesce nemmeno a scriverlo.
 */
const modoPrezzo = ref('proprio');   // 'proprio' | 'forfait'

const aForfait = computed(() => modoPrezzo.value === 'forfait');

function scegliModoPrezzo(modo) {
    modoPrezzo.value = modo;

    // Il campo che non è più in uso si svuota subito: lasciarlo pieno vorrebbe
    // dire salvare un dato che l'utente non vede più.
    if (modo === 'proprio') {
        form.value.preventivo_id = null;
    } else {
        form.value.importo = '';
    }
}

/** Il preventivo scelto, per scriverne accanto la cifra e il fornitore. */
const preventivoScelto = computed(
    () => props.preventivi.find((p) => p.id === form.value.preventivo_id) ?? null
);

const relativa = computed(() => props.scala === 'relativa');

/**
 * Una nuova lavorazione in scala relativa nasce già collocata al Giorno 1.
 *
 * In un diagramma senza date non c'è motivo di lasciarla in sospeso: il giorno
 * di inizio è un numero che si sposta poi trascinando la barra, mentre lasciarlo
 * vuoto la farebbe sparire dal diagramma proprio nel momento in cui la si sta
 * creando per vederla. Nella scala reale invece le date restano facoltative:
 * lì "non so ancora quando" è un'informazione vera.
 */
const giorni = ref({ inizio: 1, durata: 1 });

const GIORNO_MS = 86_400_000;

function aTempo(data) {
    const [a, m, g] = String(data).slice(0, 10).split('-').map(Number);
    return Date.UTC(a, m - 1, g);
}

function aData(tempo) {
    return new Date(tempo).toISOString().slice(0, 10);
}

const dipendeDa = ref([]);

/**
 * Le interruzioni: i periodi in cui la lavorazione si ferma e poi riprende,
 * sulla stessa riga del diagramma.
 *
 * Nella scala reale sono due date; in quella relativa un giorno e quanti
 * giorni, come il resto del modulo. Si scrivono nel modo in cui le si pensa e
 * si mandano sempre come date, come le date della lavorazione.
 */
const pause = ref([]);   // [{ dal, al, nome }] oppure [{ giorno, giorni, nome }]

/**
 * Il nome del primo pezzo. Quelli degli altri stanno nelle pause — `nome` è il
 * lavoro con cui si riprende — così restano attaccati alla pausa giusta anche
 * quando le pause si scrivono in disordine: è il server a metterle in fila.
 */
const nomePrimo = ref('');

function aggiungiPausa() {
    const { inizio, fine } = dateEffettive.value;

    if (relativa.value) {
        const primo = Number(giorni.value.inizio) || 1;
        pause.value.push({ giorno: primo + 1, giorni: 1, nome: '' });
        return;
    }

    // La proposta è il giorno dopo l'inizio, o dopo la fine dell'ultima
    // pausa: un campo vuoto costringerebbe ad aprire il calendario da capo
    // ogni volta, partendo da oggi.
    const ultima = pause.value[pause.value.length - 1];
    const da = ultima?.al ? piuGiorni(ultima.al, 2) : (inizio ? piuGiorni(inizio, 1) : '');

    pause.value.push({ dal: da, al: da && fine && da < fine ? da : '', nome: '' });
}

function togliPausa(i) {
    if (!confirm("Togliere questa interruzione?")) return;
    pause.value.splice(i, 1);
}

/** Le pause come le vuole il server: date vere, estremi compresi. */
const pauseInDate = computed(() => {
    if (relativa.value) {
        if (!props.dataZero) return [];

        return pause.value
            .filter((p) => Number(p.giorno) > 0)
            .map((p) => {
                const dal = aTempo(props.dataZero) + (Number(p.giorno) - 1) * GIORNO_MS;

                return {
                    dal: aData(dal),
                    al: aData(dal + (Math.max(1, Number(p.giorni) || 1) - 1) * GIORNO_MS),
                    nome: p.nome?.trim() || null,
                };
            });
    }

    return pause.value
        .filter((p) => p.dal)
        .map((p) => ({ dal: p.dal, al: p.al && p.al >= p.dal ? p.al : p.dal, nome: p.nome?.trim() || null }));
});

/**
 * Le pause che non stanno dentro la lavorazione. Il server le rifiuta comunque;
 * dirlo qui accanto al campo evita di scoprirlo solo premendo Salva.
 */
const pauseFuori = computed(() => {
    const { inizio, fine } = dateEffettive.value;

    if (!inizio || !fine) return [];

    return pauseInDate.value
        .map((p, i) => (p.dal <= inizio || p.al >= fine ? i : null))
        .filter((i) => i !== null);
});

/** Giorni di lavoro e giorni fermi, per il riassunto sotto l'elenco. */
const conteggioPause = computed(() => {
    const { inizio, fine } = dateEffettive.value;

    if (!inizio || !fine) return null;

    const totale = Math.round((aTempo(fine) - aTempo(inizio)) / GIORNO_MS) + 1;
    const giorniSet = new Set();

    pauseInDate.value.forEach((p) => {
        for (let t = aTempo(p.dal); t <= aTempo(p.al); t += GIORNO_MS) {
            if (t > aTempo(inizio) && t < aTempo(fine)) giorniSet.add(t);
        }
    });

    return { lavoro: totale - giorniSet.size, fermi: giorniSet.size };
});

const promemoria = ref({
    attivo: false,
    notifica_il: '',
    nota: '',
    destinatari: 'autore',
});

onMounted(() => {
    if (props.lavorazione) {
        const l = props.lavorazione;
        form.value = {
            nome: l.nome,
            tipo: l.tipo ?? 'lavorazione',
            data_inizio: l.data_inizio ?? '',
            data_fine: l.data_fine ?? '',
            avanzamento: l.avanzamento ?? 0,
            importo: l.importo ?? '',
            preventivo_id: l.preventivo?.id ?? null,
            note: l.note ?? '',
            confermata: !!l.confermata,
            da_programmare: !!l.da_programmare,
            parent_id: l.parent_id,
            assegnatario: !l.assegnatario
                ? ''
                : (l.assegnatario.tipo === 'da_definire' ? DA_DEFINIRE : `${l.assegnatario.tipo}:${l.assegnatario.id}`),
            nomeDaDefinire: l.assegnatario?.tipo === 'da_definire' ? l.assegnatario.nome : '',
        };
        dipendeDa.value = [...(l.dipende_da ?? [])];

        pause.value = (l.interruzioni ?? []).map((p) => (relativa.value && props.dataZero
            ? {
                giorno: Math.round((aTempo(p.dal) - aTempo(props.dataZero)) / GIORNO_MS) + 1,
                giorni: Math.round((aTempo(p.al) - aTempo(p.dal)) / GIORNO_MS) + 1,
                nome: p.nome ?? '',
            }
            : { dal: p.dal, al: p.al, nome: p.nome ?? '' }));
        nomePrimo.value = l.nome_primo_tratto ?? '';

        if (l.preventivo) {
            modoPrezzo.value = 'forfait';
        }

        if (!relativa.value && l.data_inizio && l.data_fine) {
            durataGiorni.value = Math.round(
                (aTempo(l.data_fine) - aTempo(l.data_inizio)) / GIORNO_MS
            ) + 1;
        }

        if (relativa.value) {
            if (l.data_inizio && props.dataZero) {
                const dal = aTempo(l.data_inizio);
                const al = aTempo(l.data_fine);

                giorni.value = {
                    inizio: Math.round((dal - aTempo(props.dataZero)) / GIORNO_MS) + 1,
                    durata: Math.round((al - dal) / GIORNO_MS) + 1,
                };
            } else {
                // Lavorazione esistente non ancora collocata: il campo resta
                // vuoto, così riaprirla non la sposta al Giorno 1 di nascosto.
                giorni.value = { inizio: null, durata: 1 };
            }
        }

        if (l.promemoria) {
            promemoria.value = {
                attivo: true,
                // datetime-local vuole "YYYY-MM-DDTHH:MM" senza fuso.
                notifica_il: String(l.promemoria.notifica_il ?? '').slice(0, 16),
                nota: l.promemoria.nota ?? '',
                destinatari: l.promemoria.destinatari ?? 'autore',
            };
        }
    } else if (props.padreIniziale) {
        form.value.parent_id = props.padreIniziale;
    }

    if (props.conImpreseDaDefinire && !props.solaLettura && !form.value.assegnatario) {
        form.value.assegnatario = DA_DEFINIRE;
        daDefinireAperto.value = true;
    }
});

/** Possibili padri: solo lavorazioni di primo livello, e mai sé stessa. */
const possibiliPadri = computed(() => props.altre.filter(
    (l) => l.parent_id === null && l.id !== props.lavorazione?.id
));

/**
 * Possibili dipendenze: tutte tranne sé stessa. I cicli li rifiuta il backend,
 * che conosce l'intero grafo; qui filtrare oltre darebbe l'illusione di
 * un controllo completo che il frontend non può fare.
 */
const possibiliDipendenze = computed(() => props.altre.filter((l) => l.id !== props.lavorazione?.id));

/**
 * Le dipendenze si aggiungono da una tendina e si tolgono una per una.
 *
 * Prima era un `<select multiple>`: per **togliere** una dipendenza bisognava
 * sapere che si fa con Ctrl+clic, e su un telefono non si faceva affatto. Un
 * campo da cui non si può tornare indietro è un campo rotto, anche quando
 * scrivere il valore giusto funziona.
 */
const daAggiungere = ref('');

const dipendenzeScelte = computed(() => (
    dipendeDa.value
        .map((id) => possibiliDipendenze.value.find((l) => l.id === id))
        .filter(Boolean)
));

/** Nella tendina restano solo quelle non ancora scelte. */
const dipendenzeAggiungibili = computed(() => (
    possibiliDipendenze.value.filter((l) => !dipendeDa.value.includes(l.id))
));

function aggiungiDipendenza(evento) {
    const id = Number(evento.target.value);

    if (id) dipendeDa.value = [...dipendeDa.value, id];

    // La tendina torna sull'invito: è un pulsante che aggiunge, non un campo
    // che conserva l'ultima scelta.
    daAggiungere.value = '';
}

function togliDipendenza(id) {
    if (!confirm('Togliere questa dipendenza?')) return;
    dipendeDa.value = dipendeDa.value.filter((d) => d !== id);
}

/** Le sotto-lavorazioni non possono averne altre: niente scelta del padre. */
const puoAvereFiglie = computed(() => props.lavorazione === null || !props.lavorazione.parent_id
    || possibiliPadri.value.length > 0);

/**
 * Come si indica quando finisce: con la data, oppure con quanti giorni dura.
 *
 * Sono due modi di dire la stessa cosa, e quale sia comodo dipende da come uno
 * ha la testa in quel momento: «finisce il 12» oppure «sono cinque giorni».
 * Chiedere sempre e solo la data costringe a fare i conti a mente.
 */
const modoFine = ref('data');   // 'data' | 'durata'
const durataGiorni = ref(1);

/**
 * Manca solo l'inizio: una data di fine senza inizio non vuol dire niente.
 * Il contrario invece è legittimo — senza fine la lavorazione dura un giorno.
 */
const dateIncomplete = computed(() => {
    if (relativa.value) return false;

    return !form.value.data_inizio && !!form.value.data_fine;
});

/** Somma giorni a una data restando su UTC. */
function piuGiorni(data, quanti) {
    const [a, m, g] = String(data).slice(0, 10).split('-').map(Number);

    return new Date(Date.UTC(a, m - 1, g + quanti)).toISOString().slice(0, 10);
}

/**
 * Sposta tutta la lavorazione di un giorno, avanti o indietro, senza
 * cambiarne la durata: inizio, fine e interruzioni scivolano insieme.
 *
 * È il ritocco più frequente — «la gru arriva domani» — e farlo sui due
 * calendari voleva dire quattro clic e il rischio di spostarne uno solo.
 * Cambia il modulo e non salva: il pannello resta quello che si conferma con
 * Salva, e intanto si vede dove va a finire.
 */
function spostaDiUnGiorno(verso) {
    if (relativa.value) {
        const inizio = Number(giorni.value.inizio);

        if (!inizio) return;
        giorni.value.inizio = Math.max(1, inizio + verso);
        // Al Giorno 1 non si va più indietro: le pause restano dove sono.
        if (giorni.value.inizio === inizio) return;
        pause.value.forEach((p) => { p.giorno = Math.max(1, Number(p.giorno) + verso); });
        return;
    }

    if (!form.value.data_inizio) return;

    form.value.data_inizio = piuGiorni(form.value.data_inizio, verso);
    if (form.value.data_fine) form.value.data_fine = piuGiorni(form.value.data_fine, verso);
    pause.value.forEach((p) => {
        if (p.dal) p.dal = piuGiorni(p.dal, verso);
        if (p.al) p.al = piuGiorni(p.al, verso);
    });
}

const spostabile = computed(() => !props.solaLettura
    && (relativa.value ? !!Number(giorni.value.inizio) : !!form.value.data_inizio));

/** La fine effettiva: quella scritta, oppure quella che deriva dalla durata. */
const fineCalcolata = computed(() => {
    if (!form.value.data_inizio) return null;

    // Una milestone finisce il giorno in cui comincia, sempre: è quello che la
    // rende un istante invece di un intervallo.
    if (milestone.value) return form.value.data_inizio;

    if (modoFine.value === 'durata') {
        return piuGiorni(form.value.data_inizio, Math.max(1, Number(durataGiorni.value) || 1) - 1);
    }

    // Senza data di fine la lavorazione dura un giorno: è il caso più comune
    // fra quelli brevi, e obbligare a ripetere la stessa data è un attrito
    // inutile.
    return form.value.data_fine || form.value.data_inizio;
});

/**
 * Le due date da mandare al backend, che ragiona sempre in date vere anche
 * quando l'interfaccia mostra giorni.
 */
const dateEffettive = computed(() => {
    if (!relativa.value) {
        // Stringa vuota e null significano la stessa cosa per chi compila, ma
        // solo null supera la validazione 'nullable|date'.
        return {
            inizio: form.value.data_inizio || null,
            fine: fineCalcolata.value,
        };
    }

    const inizio = Number(giorni.value.inizio);
    const durata = milestone.value ? 1 : Math.max(1, Number(giorni.value.durata) || 1);

    // Senza giorno di inizio la lavorazione resta non collocata, esattamente
    // come una senza date nella scala reale.
    if (!inizio || !props.dataZero) return { inizio: null, fine: null };

    const dal = aTempo(props.dataZero) + (inizio - 1) * GIORNO_MS;

    return { inizio: aData(dal), fine: aData(dal + (durata - 1) * GIORNO_MS) };
});

function payloadLavorazione() {
    // `tipoAssegnatario` e non `tipo`: quest'ultimo è il tipo della
    // lavorazione, e due nomi uguali per due cose diverse qui sono un bug in
    // attesa.
    const [tipoAssegnatario, id] = !form.value.assegnatario || daDefinire.value
        ? [null, null]
        : form.value.assegnatario.split(':');
    const conNomeDaDefinire = daDefinire.value && !daDefinireVuoto.value;

    return {
        nome: form.value.nome,
        tipo: form.value.tipo,
        data_inizio: dateEffettive.value.inizio,
        data_fine: dateEffettive.value.fine,
        // Sempre presenti, anche vuote: è il dialogo a sapere quali pause ci
        // sono, e una lista vuota è il modo di toglierle tutte.
        interruzioni: milestone.value ? [] : pauseInDate.value,
        nome_primo_tratto: milestone.value || !pauseInDate.value.length ? null : (nomePrimo.value.trim() || null),
        avanzamento: Number(form.value.avanzamento) || 0,
        // Campo vuoto = «non lo so ancora», che è diverso da zero. A forfait
        // resta null per forza: il valore sta nel preventivo.
        importo: aForfait.value || form.value.importo === '' || form.value.importo === null
            ? null
            : Number(form.value.importo),
        preventivo_id: aForfait.value ? form.value.preventivo_id : null,
        note: form.value.note || null,
        confermata: form.value.confermata,
        da_programmare: form.value.da_programmare,
        parent_id: form.value.parent_id || null,
        ...(conNomeDaDefinire
            // Per nome: è il nome che decide quale impresa è, e il server la
            // crea la prima volta che lo vede. L'id della vecchia accompagna,
            // così a opzione spenta si può tenere quella che c'era.
            ? {
                assegnatario_type: 'da_definire',
                assegnatario_id: props.lavorazione?.assegnatario?.tipo === 'da_definire' ? props.lavorazione.assegnatario.id : null,
                assegnatario_nome: form.value.nomeDaDefinire.trim(),
            }
            : {
                assegnatario_type: tipoAssegnatario,
                assegnatario_id: id ? Number(id) : null,
            }),
    };
}

async function salva() {
    if (props.solaLettura) return;
    if (dateIncomplete.value) {
        errore.value = 'Indica entrambe le date oppure nessuna delle due.';
        return;
    }

    // Una lavorazione può restare non collocata; una milestone no: senza la
    // data non resta niente di lei.
    if (milestone.value && !dateEffettive.value.inizio) {
        errore.value = relativa.value
            ? 'Una milestone è un giorno preciso: indica quale.'
            : 'Una milestone è una data: indica quando cade.';
        return;
    }

    // «A forfait» senza dire quale non dice niente: la lavorazione resterebbe
    // senza prezzo credendo di averne uno.
    if (aForfait.value && !form.value.preventivo_id) {
        errore.value = 'Scegli in quale preventivo a forfait è compresa, oppure indica un importo.';
        return;
    }

    if (daDefinireVuoto.value && !daDefinireAperto.value) {
        errore.value = 'Scrivi il nome dell\'impresa da definire, o scegli «nessuno».';
        return;
    }

    salvando.value = true;
    errore.value = '';

    try {
        let id = props.lavorazione?.id;

        if (nuova.value) {
            const { data } = await api.post(`/gantt/${props.ganttId}/lavorazioni`, {
                ...payloadLavorazione(),
                prima_di: props.primaDi,
            });
            id = data.id;
        } else {
            await api.put(`/lavorazioni/${id}`, payloadLavorazione());
        }

        // Dipendenze e promemoria hanno rotte proprie: si salvano dopo, quando
        // la lavorazione ha certamente un id.
        await api.put(`/lavorazioni/${id}/dipendenze`, { dipende_da: dipendeDa.value });
        await salvaPromemoria(id);

        emit('salvata');
    } catch (e) {
        const errs = e.response?.data?.errors;
        errore.value = errs
            ? Object.values(errs).flat().join(' ')
            : (e.response?.data?.message || 'Salvataggio non riuscito.');
    } finally {
        salvando.value = false;
    }
}

async function salvaPromemoria(id) {
    const eraAttivo = !!props.lavorazione?.promemoria;

    if (promemoria.value.attivo && promemoria.value.notifica_il) {
        await api.put(`/lavorazioni/${id}/promemoria`, {
            notifica_il: promemoria.value.notifica_il,
            nota: promemoria.value.nota || null,
            destinatari: promemoria.value.destinatari,
        });
    } else if (eraAttivo) {
        await api.delete(`/lavorazioni/${id}/promemoria`);
    }
}

async function elimina() {
    const figlie = props.altre.filter((l) => l.parent_id === props.lavorazione.id).length;
    const avviso = figlie
        ? `Eliminare "${props.lavorazione.nome}" e le sue ${figlie} sotto-lavorazioni?`
        : `Eliminare "${props.lavorazione.nome}"?`;

    if (!confirm(avviso)) return;

    await api.delete(`/lavorazioni/${props.lavorazione.id}`);
    emit('eliminata');
}
</script>

<template>
    <!--
        Pannello laterale e non finestra sopra la pagina: mentre si inserisce
        una lavorazione serve poter continuare a leggere le altre e il
        diagramma. Per lo stesso motivo non c'è nessuno sfondo che intercetta i
        click: dietro si resta liberi di scorrere e cliccare.
    -->
    <!-- L'errore sta sopra tutto: in fondo a un pannello che scorre finiva
         fuori vista proprio quando serviva. -->
    <Avviso v-if="errore" :testo="errore" @chiudi="errore = ''" />

    <aside class="pannello" role="dialog" aria-label="Lavorazione">
        <form class="pannello-form" @submit.prevent="salva">
            <header class="pannello-testata">
                <h3>{{ nuova ? 'Nuova lavorazione' : (solaLettura ? 'Lavorazione' : 'Modifica lavorazione') }}</h3>
                <button type="button" class="chiudi" aria-label="Chiudi" @click="emit('chiudi')">×</button>
            </header>

            <div class="pannello-corpo">
            <fieldset :disabled="solaLettura" class="campi">
            <p v-if="solaLettura" class="muted" style="margin-top:0;">
                Puoi leggerla ma non modificarla: la pianificazione di questo cantiere la
                cambia chi ne ha il permesso.
            </p>
            <div class="form-field">
                <label>Nome *</label>
                <input v-model="form.nome" required autofocus />
            </div>

            <label class="riga-check">
                <input v-model="milestone" type="checkbox" />
                <span>
                    È una milestone
                    <small class="muted">
                        Una data che conta e non dura: consegna, collaudo, fine ponteggi.
                        Nel diagramma è un rombo, non una barra.
                    </small>
                </span>
            </label>

            <!-- Scala relativa: giorno di inizio e durata, non date. -->
            <div v-if="relativa" class="griglia-due">
                <div class="form-field">
                    <label>{{ milestone ? 'Cade il giorno' : 'Comincia il giorno' }}</label>
                    <input v-model.number="giorni.inizio" type="number" min="1" step="1" placeholder="1" />
                </div>
                <div v-if="!milestone" class="form-field">
                    <label>Durata (giorni)</label>
                    <input v-model.number="giorni.durata" type="number" min="1" step="1" />
                </div>
            </div>

            <div v-else class="griglia-due">
                <div class="form-field">
                    <label>{{ milestone ? 'Data' : 'Inizio' }}</label>
                    <input v-model="form.data_inizio" type="date" />
                </div>

                <div v-if="!milestone" class="form-field">
                    <!-- Data di fine o durata: due modi di dire la stessa cosa,
                         e quale sia comodo dipende da come uno ha la testa in
                         quel momento. -->
                    <label class="etichetta-scelta">
                        <button type="button" class="commuta" :class="{ attivo: modoFine === 'data' }"
                                @click="modoFine = 'data'">Fine</button>
                        <button type="button" class="commuta" :class="{ attivo: modoFine === 'durata' }"
                                @click="modoFine = 'durata'">Durata</button>
                    </label>

                    <input v-if="modoFine === 'data'" v-model="form.data_fine" type="date" />
                    <input v-else v-model.number="durataGiorni" type="number" min="1" step="1" />
                </div>
            </div>

            <!-- Lo spostamento rapido: tutta la lavorazione un giorno prima o
                 dopo, la durata resta quella. -->
            <div v-if="spostabile" class="sposta-giorno">
                <button type="button" class="btn btn-sm btn-light" title="Inizio e fine un giorno prima"
                        :disabled="relativa && Number(giorni.inizio) <= 1"
                        @click="spostaDiUnGiorno(-1)">◀ Anticipa di un giorno</button>
                <button type="button" class="btn btn-sm btn-light" title="Inizio e fine un giorno dopo"
                        @click="spostaDiUnGiorno(1)">Posticipa di un giorno ▶</button>
            </div>

            <p v-if="milestone" class="muted" style="margin-top:-6px;">
                Una milestone non ha durata: occupa il giorno in cui cade, e
                <strong>la data è obbligatoria</strong> — senza, non resterebbe niente
                di lei.
            </p>
            <p v-else-if="relativa" class="muted" style="margin-top:-6px;">
                Il giorno 1 è l'apertura del cantiere. Lascia vuoto per tenere la
                lavorazione nell'elenco senza collocarla ancora.
            </p>
            <p v-else-if="dateIncomplete" class="muted" style="margin-top:-6px;">
                Manca la data di inizio: una fine senza inizio non colloca niente.
            </p>
            <p v-else class="muted" style="margin-top:-6px;">
                <template v-if="form.data_inizio && modoFine === 'durata'">
                    Finisce il <strong>{{ fineCalcolata }}</strong>, estremi inclusi.
                </template>
                <template v-else-if="form.data_inizio && !form.data_fine">
                    Senza data di fine dura <strong>un giorno solo</strong>.
                </template>
                <template v-else-if="!form.data_inizio">
                    Senza date la lavorazione resta nell'elenco ma non compare nel
                    diagramma.
                </template>
            </p>

            <!-- Interruzioni: la lavorazione si ferma e riprende, e resta
                 sulla stessa riga. Solo quando ha delle date e una durata:
                 una milestone non si interrompe. -->
            <div v-if="!milestone && dateEffettive.inizio" class="pause">
                <!-- Ogni pezzo può avere un nome suo: il primo qui, gli altri
                     accanto alla pausa dopo cui ripartono. Facoltativi: senza,
                     la barra porta il nome della lavorazione come sempre. -->
                <div v-if="pause.length" class="pausa">
                    <span>Si comincia con</span>
                    <input v-model="nomePrimo" type="text" class="nome-tratto" maxlength="255"
                           placeholder="nome del primo pezzo (facoltativo)" :disabled="solaLettura" />
                </div>
                <div v-for="(p, i) in pause" :key="i" class="pausa" :class="{ fuori: pauseFuori.includes(i) }">
                    <template v-if="relativa">
                        <span>Ferma dal giorno</span>
                        <input v-model.number="p.giorno" type="number" min="1" step="1" :disabled="solaLettura" />
                        <span>per</span>
                        <input v-model.number="p.giorni" type="number" min="1" step="1" :disabled="solaLettura" />
                        <span>{{ p.giorni === 1 ? 'giorno' : 'giorni' }}</span>
                    </template>
                    <template v-else>
                        <span>Ferma dal</span>
                        <input v-model="p.dal" type="date" :disabled="solaLettura" />
                        <span>al</span>
                        <input v-model="p.al" type="date" :min="p.dal" :disabled="solaLettura" />
                    </template>
                    <button v-if="!solaLettura" type="button" class="btn btn-sm btn-light" title="Togli l'interruzione"
                            @click="togliPausa(i)">✕</button>
                    <span class="pausa-poi">
                        <span>poi si riprende con</span>
                        <input v-model="p.nome" type="text" class="nome-tratto" maxlength="255"
                               placeholder="nome del pezzo (facoltativo)" :disabled="solaLettura" />
                    </span>
                </div>

                <p v-if="pauseFuori.length" class="muted pausa-avviso">
                    Un'interruzione sta dentro la lavorazione: il primo e l'ultimo
                    giorno sono di lavoro. Allunga le date o sposta la pausa.
                </p>
                <p v-else-if="pause.length && conteggioPause" class="muted pausa-avviso">
                    <strong>{{ conteggioPause.lavoro }}</strong> giorni di lavoro,
                    <strong>{{ conteggioPause.fermi }}</strong> fermi. Spostando la barra
                    le interruzioni vengono con lei.
                </p>

                <button v-if="!solaLettura" type="button" class="btn btn-sm btn-light" @click="aggiungiPausa">
                    ⏸ {{ pause.length ? 'Un\'altra interruzione' : 'Si interrompe e poi riprende' }}
                </button>
            </div>

            <div class="griglia-due">
                <div class="form-field">
                    <label>Assegnata a</label>
                    <select v-model="form.assegnatario">
                        <option value="">— nessuno —</option>
                        <option v-for="a in assegnatari" :key="`${a.tipo}:${a.id}`" :value="`${a.tipo}:${a.id}`">
                            {{ a.nome }}{{ a.tipo === 'impresa' ? '' : ` (${a.tipo})` }}
                        </option>
                        <option v-if="offreDaDefinire" :value="DA_DEFINIRE">✎ Da definire…</option>
                    </select>
                    <small v-if="!assegnatari.length && !offreDaDefinire" class="muted">
                        Nessuna impresa, artigiano o tecnico associato al cantiere.
                    </small>

                </div>

                <div class="form-field">
                    <label>Avanzamento: {{ form.avanzamento }}%</label>
                    <input v-model.number="form.avanzamento" type="range" min="0" max="100" step="5" />
                </div>
            </div>

            <!-- Il nome di un'impresa non ancora scelta. Il datalist
                 propone quelle già scritte sul cantiere: la stessa
                 impresa con una lettera diversa avrebbe un altro
                 colore, ed è proprio quello che il colore deve
                 evitare. -->
            <div v-if="daDefinire" class="form-field">
                <label>Nome dell'impresa da definire</label>
                <div class="da-definire">
                    <span
                        class="pallino-da-definire"
                        :class="{ vuoto: !daDefinireUguale }"
                        :style="daDefinireUguale ? { background: daDefinireUguale.colore } : null"
                    ></span>
                    <input
                        v-model="form.nomeDaDefinire"
                        :list="`imprese-da-definire-${ganttId}`"
                        maxlength="255"
                        placeholder="Es. Impresa scavi"
                        autocomplete="off"
                        :disabled="nomeDaDefinireBloccato"
                    />
                    <datalist :id="`imprese-da-definire-${ganttId}`">
                        <option v-for="i in impreseDaDefinire" :key="i.id" :value="i.nome" />
                    </datalist>
                </div>
                <small v-if="nomeDaDefinireBloccato" class="muted">
                    Le imprese da definire sono spente per questo diagramma: puoi tenere
                    questa o scegliere un'impresa vera.
                </small>
                <small v-else-if="daDefinireUguale" class="muted">
                    Già in programma: stessa impresa, stesso colore.
                </small>
                <small v-else-if="daDefinireSimile" class="avviso-simile">
                    Forse intendevi
                    <button type="button" class="link-simile" @click="form.nomeDaDefinire = daDefinireSimile.nome">
                        <span class="pallino-da-definire" :style="{ background: daDefinireSimile.colore }"></span>{{ daDefinireSimile.nome }}
                    </button>?
                    Con un nome diverso sarebbe un'altra impresa, con un altro colore.
                </small>
                <small v-else-if="form.nomeDaDefinire.trim()" class="muted">
                    Nuova: il programma le darà un colore suo.
                </small>
            </div>

            <!-- Prezzo: o suo, o dentro un forfait. Un interruttore e non due
                 campi, perché compilarli tutti e due conterebbe due volte gli
                 stessi soldi — e nel totale non si vedrebbe.

                 Tutto il blocco sparisce dove la gestione economica del
                 cantiere è spenta: lì di soldi non si parla, e un campo vuoto
                 che nessuno compilerà è solo una domanda in più. -->
            <div v-if="conEconomia" class="form-field">
                <label class="con-commuta">
                    <span>Importo <span class="muted">(facoltativo)</span></span>
                    <span v-if="preventivi.length">
                        <button type="button" class="commuta" :class="{ attivo: !aForfait }"
                                @click="scegliModoPrezzo('proprio')">Importo proprio</button>
                        <button type="button" class="commuta" :class="{ attivo: aForfait }"
                                @click="scegliModoPrezzo('forfait')">A forfait</button>
                    </span>
                </label>

                <template v-if="!aForfait">
                    <input v-model="form.importo" type="number" min="0" step="0.01" placeholder="0,00" />
                    <small class="muted">
                        Quanto vale questa lavorazione, in euro. Lasciandolo vuoto resta
                        <strong>non definito</strong> — che è diverso da zero: i riepiloghi
                        contano a parte le lavorazioni senza importo, così si vede sempre
                        quanto manca al totale.
                        <template v-if="puoAvereFiglie">
                            Se la scomponi in sotto-lavorazioni con un importo loro, i totali
                            sommano tutto: metti qui solo la parte non già ripartita.
                        </template>
                        <template v-if="!preventivi.length">
                            I preventivi a forfait si aggiungono nella scheda del cantiere: da
                            lì una lavorazione può essere dichiarata compresa in una cifra già
                            pattuita, invece di averne una sua.
                        </template>
                    </small>
                </template>

                <template v-else>
                    <select v-model.number="form.preventivo_id">
                        <option :value="null">— scegli il preventivo —</option>
                        <option v-for="p in preventivi" :key="p.id" :value="p.id">
                            {{ p.oggetto }}{{ p.fornitore ? ` — ${p.fornitore}` : '' }}
                            ({{ formatEuro(p.importo) }})
                        </option>
                    </select>
                    <small class="muted">
                        Questa lavorazione è compresa
                        <template v-if="preventivoScelto">
                            nei <strong>{{ formatEuro(preventivoScelto.importo) }}</strong> del
                            preventivo «{{ preventivoScelto.oggetto }}»
                        </template>
                        <template v-else>nel preventivo che scegli</template>
                        e non ha un importo suo. Il totale del cantiere non cambia
                        aggiungendone altre allo stesso forfait: la cifra è pattuita, non si
                        ricalcola.
                    </small>
                </template>
            </div>

            <div v-if="puoAvereFiglie" class="form-field">
                <label>Sotto-lavorazione di</label>
                <select v-model="form.parent_id">
                    <option :value="null">— è una lavorazione principale —</option>
                    <option v-for="p in possibiliPadri" :key="p.id" :value="p.id">{{ p.nome }}</option>
                </select>
                <small class="muted">L'annidamento è di un solo livello.</small>
            </div>

            <div class="form-field">
                <label>Dipende da <span class="muted">(inizia dopo che queste sono finite)</span></label>

                <ul v-if="dipendenzeScelte.length" class="dipendenze">
                    <li v-for="d in dipendenzeScelte" :key="d.id">
                        <span class="nome">{{ d.nome }}</span>
                        <button type="button" class="togli" :aria-label="`Togli ${d.nome}`"
                                @click="togliDipendenza(d.id)">×</button>
                    </li>
                </ul>
                <p v-else class="muted senza-dipendenze">
                    Nessuna dipendenza: comincia quando vuoi tu.
                </p>

                <select
                    v-if="dipendenzeAggiungibili.length"
                    :value="daAggiungere"
                    @change="aggiungiDipendenza"
                >
                    <option value="">
                        {{ dipendenzeScelte.length ? '+ aggiungi un\'altra dipendenza…' : '+ aggiungi una dipendenza…' }}
                    </option>
                    <option v-for="d in dipendenzeAggiungibili" :key="d.id" :value="d.id">{{ d.nome }}</option>
                </select>

                <button
                    v-if="dipendenzeScelte.length"
                    type="button"
                    class="btn btn-light btn-sm senza"
                    @click="dipendeDa = []"
                >
                    Nessuna dipendenza
                </button>

                <small class="muted">
                    Spostando la fine di una di queste, questa lavorazione slitta della
                    stessa quantità.
                </small>
            </div>

            <div class="form-field">
                <label>Note</label>
                <textarea v-model="form.note" rows="2"></textarea>
            </div>

            <!-- La spunta segnala l'eccezione, non la regola: la casella è
                 "da confermare" e nasce vuota. -->
            <label class="riga-check">
                <input v-model="daConfermare" type="checkbox" />
                <span>
                    <strong>Da confermare</strong>
                    <small class="muted">
                        Nel diagramma e nel calendario resta tratteggiata e trasparente,
                        per distinguerla da ciò che è già deciso.
                    </small>
                </span>
            </label>

            <!-- Promemoria -->
            <fieldset class="promemoria">
                <legend>Promemoria e cose da definire</legend>

                <!-- Non è un promemoria — quello è una data in cui farsi
                     avvisare, questo è uno stato — ma sta qui perché è qui che
                     uno lo cerca: sono le due cose che si fanno su una
                     lavorazione per non perderla di vista. -->
                <label class="riga-check">
                    <input v-model="form.da_programmare" type="checkbox" />
                    <span>
                        <strong>Da programmare</strong>
                        <small class="muted">
                            Aspetta una decisione — un preventivo, una pratica, il committente —
                            e finché è spuntata compare nella dashboard fra le lavorazioni da
                            programmare.
                        </small>
                    </span>
                </label>

                <label class="riga-check">
                    <input v-model="promemoria.attivo" type="checkbox" />
                    <span>Avvisami su questa lavorazione</span>
                </label>

                <template v-if="promemoria.attivo">
                    <div class="griglia-due">
                        <div class="form-field">
                            <label>Quando *</label>
                            <input v-model="promemoria.notifica_il" type="datetime-local" :required="promemoria.attivo" />
                        </div>
                        <div class="form-field">
                            <label>A chi</label>
                            <select v-model="promemoria.destinatari">
                                <option value="autore">Solo a me</option>
                                <option value="cantiere">A tutti quelli del cantiere</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-field">
                        <label>Nota</label>
                        <input v-model="promemoria.nota" placeholder="Cosa ricordare" />
                    </div>

                    <!-- Qui c'era la spunta «manda anche una email», che si
                         sovrapponeva alla scelta dei canali e faceva arrivare
                         un'email anche quando era tolta. La forma della
                         notifica non è una scelta di chi scrive il promemoria:
                         dove riceverla lo decide chi la riceve. -->
                    <p class="muted dove-arriva">
                        Arriva nella campanella e su tutti i canali di notifica attivi di
                        chi la riceve — email, ntfy, Telegram, push — con cantiere, date,
                        avanzamento e questa nota. Ognuno sceglie i propri da
                        <router-link :to="{ name: 'impostazioni' }">Impostazioni</router-link>.
                    </p>

                    <p v-if="lavorazione?.promemoria?.inviato" class="muted" style="margin-bottom:0;">
                        Questo promemoria è già stato spedito: salvando con una data futura
                        verrà rimesso in coda.
                    </p>
                </template>
            </fieldset>
            </fieldset>

            </div>

            <!-- I comandi restano ancorati in fondo: il modulo è lungo e il
                 pulsante Salva non deve finire fuori vista. -->
            <footer class="pannello-piede">
                <template v-if="solaLettura">
                    <button type="button" class="btn btn-light" @click="emit('chiudi')">Chiudi</button>
                </template>
                <template v-else>
                    <button v-if="!nuova" type="button" class="btn btn-danger" style="margin-right:auto;" @click="elimina">
                        Elimina
                    </button>
                    <button type="button" class="btn btn-light" @click="emit('chiudi')">Annulla</button>
                    <button class="btn" :disabled="salvando">{{ salvando ? 'Salvataggio…' : 'Salva' }}</button>
                </template>
            </footer>
        </form>
    </aside>
</template>

<style scoped>
/* --- Impresa da definire --- */

.da-definire { display: flex; align-items: center; gap: 8px; }
.da-definire input { flex: 1 1 auto; min-width: 0; }

.pallino-da-definire {
    display: inline-block;
    flex: 0 0 auto;
    width: 12px;
    height: 12px;
    margin-right: 4px;
    border-radius: 50%;
    vertical-align: -1px;
}
/* Ancora senza colore: lo sceglierà il programma al salvataggio. */
.pallino-da-definire.vuoto { border: 1.5px dashed #9aa5b1; }

.avviso-simile { display: block; color: #8a5a00; line-height: 1.45; }
.link-simile {
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    font-weight: 600;
    text-decoration: underline;
    cursor: pointer;
}

/* La riga che dice dove finisce l'avviso: una spiegazione, non un comando. */
.dove-arriva { margin: 10px 0 0; font-size: .86rem; line-height: 1.45; }

/* --- Dipendenze --- */

.dipendenze {
    list-style: none;
    margin: 0 0 8px;
    padding: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.dipendenze li {
    display: flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    padding: 4px 6px 4px 10px;
    background: #eef4fb;
    border: 1px solid #d4e2f2;
    border-radius: 999px;
    font-size: 13px;
}

.dipendenze .nome { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.togli {
    flex: 0 0 auto;
    /* Bersaglio comodo anche su un telefono, senza gonfiare la pastiglia. */
    width: 22px;
    height: 22px;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: #5d6873;
    font-size: 16px;
    line-height: 1;
    cursor: pointer;
}

.togli:hover { background: #d4e2f2; color: var(--rosso); }

.senza-dipendenze { margin: 0 0 8px; font-size: 13px; }
.senza { margin-top: 8px; }

/* Su schermo tattile la × dev'essere un bersaglio, non una decorazione: la
   pastiglia cresce quanto basta perché il dito la prenda al primo colpo. */
@media (max-width: 640px) {
    .dipendenze li { padding: 6px 8px 6px 12px; font-size: 14px; }
    .togli { width: 28px; height: 28px; font-size: 18px; }
}

.pannello {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: 420px;
    max-width: 100%;
    background: #fff;
    border-left: 1px solid var(--border);
    box-shadow: -6px 0 24px rgba(15, 25, 40, .14);
    z-index: 40;
    display: flex;
}

.pannello-form {
    display: flex;
    flex-direction: column;
    width: 100%;
    /* min-height:0 è ciò che permette al corpo di scorrere invece di
       spingere il piede fuori dallo schermo. */
    min-height: 0;
}

.pannello-testata {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border);
}

.pannello-testata h3 { margin: 0; font-size: 1.05rem; }

.chiudi {
    background: none;
    border: 0;
    font-size: 24px;
    line-height: 1;
    color: #7a8794;
    cursor: pointer;
    padding: 0 4px;
}

.chiudi:hover { color: var(--rosso); }

/* Il contenitore che spegne tutti i campi in sola lettura: senza bordi né
   rientri, il modulo resta disegnato com'era. */
fieldset.campi { border: 0; padding: 0; margin: 0; min-width: 0; }

/* Le interruzioni: una riga per pausa, i campi in fila come si leggono —
   «ferma dal … al …» — e a capo quando lo schermo è stretto. */
.pause { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; margin: -4px 0 14px; }
.pausa { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 13px; }
.pausa input[type="date"] { width: 9.5em; padding-left: 8px; padding-right: 6px; }
.pausa input[type="number"] { width: 4.5em; }
.pausa input.nome-tratto { width: 15em; max-width: 100%; }
/* Il nome del pezzo che riprende va a capo sotto le date, rientrato: si legge
   «ferma dal … al …» e sotto «poi si riprende con …». */
.pausa-poi { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; flex-basis: 100%; padding-left: 14px; }
.pausa.fuori input { border-color: var(--rosso, #c0392b); }
.pausa-avviso { margin: 0; font-size: 12px; }

.sposta-giorno { display: flex; flex-wrap: wrap; gap: 6px; margin: -4px 0 12px; }

.pannello-corpo {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 16px 20px 4px;
}

.pannello-piede {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    padding: 14px 20px;
    border-top: 1px solid var(--border);
    background: #fbfcfd;
}

.griglia-due {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0 14px;
}

.etichetta-scelta {
    display: flex;
    gap: 4px;
    margin-bottom: 4px;
}

/* Due parole cliccabili invece di un menu: si vede subito quale delle due si
   sta usando, e si passa all'altra con un colpo solo. */
.commuta {
    background: none;
    border: 0;
    padding: 0 2px;
    font: inherit;
    font-size: .85rem;
    font-weight: 600;
    color: #9aa5b1;
    cursor: pointer;
}

.commuta.attivo { color: var(--primary); text-decoration: underline; }

/* L'etichetta tiene il nome del campo a sinistra e l'interruttore a destra:
   qui il nome serve — «Importo» — e le due parole cliccabili dicono in quale
   dei due modi lo si sta dando. */
.con-commuta {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
}

.riga-check {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    margin: 8px 0 12px;
    font-weight: 400;
    cursor: pointer;
}

.riga-check input { width: auto; margin-top: 3px; }
.riga-check small { display: block; }

.promemoria {
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 12px 14px 4px;
    margin: 6px 0 4px;
}

.promemoria legend {
    padding: 0 6px;
    font-size: .82rem;
    font-weight: 600;
    color: #5d6873;
}

@media (max-width: 560px) {
    .griglia-due { grid-template-columns: 1fr; }

    /* Su schermo stretto il pannello diventa un foglio che sale dal basso:
       affiancarlo non lascerebbe spazio né a lui né alla pagina. */
    .pannello {
        top: auto;
        left: 0;
        height: 88vh;
        width: 100%;
        border-left: 0;
        border-top: 1px solid var(--border);
        border-radius: 14px 14px 0 0;
        box-shadow: 0 -6px 24px rgba(15, 25, 40, .18);
    }
}
</style>

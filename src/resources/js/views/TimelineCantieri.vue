<script setup>
import { ref, computed, watch, onMounted, nextTick } from 'vue';
import { useRouter } from 'vue-router';
import api from '../lib/api';
import { formatData } from '../lib/format';
import FiltroOrganizzazione from '../components/FiltroOrganizzazione.vue';
import { filtraPerOrganizzazione } from '../lib/filtroSuperadmin';

/**
 * Lo storico dei lavori dello studio su un'unica linea del tempo.
 *
 * Una riga per cantiere, una barra per il tempo in cui è stato aperto. Non è un
 * diagramma di Gantt e non vuole diventarlo: qui non ci sono lavorazioni,
 * dipendenze né avanzamenti — c'è **quando** e **quanto**, che sono le due cose
 * che dalla scheda di un cantiere alla volta non si riescono a vedere.
 *
 * ## Le date che potrebbero essere sbagliate
 *
 * Molti cantieri, soprattutto i vecchi, la data di inizio sulla scheda non ce
 * l'hanno. Per quelli si guarda nei cronoprogrammi e si prende il primo e
 * l'ultimo giorno pianificato — ma è una **deduzione**, e un diagramma può
 * essere un preventivo mai partito o una fase sola di un lavoro più lungo.
 *
 * Una data dedotta quindi si vede che è dedotta: la barra è rigata invece che
 * piena, il bordo del lato incerto è tratteggiato, e il periodo scritto accanto
 * al nome porta la tilde. Il dettaglio di quale delle due date sia dedotta, e
 * da dove, sta nel suggerimento della barra. Il colore invece non lo si usa per
 * questo: dice lo stato del cantiere, e caricarlo di due significati
 * insieme renderebbe illeggibili tutti e due.
 */
const router = useRouter();

const GIORNO_MS = 86_400_000;
const MESI_BREVI = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];

const righe = ref([]);
const ganttDisponibile = ref(false);
const caricamento = ref(true);

// --- Filtri ---------------------------------------------------------------
// Gli archiviati ci sono di default: sono lo storico, non un residuo.
const ricerca = ref('');
const testoRicerca = ref('');
const stato = ref('');
const conArchiviati = ref(true);
// Larghezza della linea del tempo in percentuale del riquadro: 100 = tutto lo
// storico entra senza scorrere, il resto ingrandisce e fa scorrere.
const zoom = ref(100);
const dalPiuRecente = ref(false);

let attesa = null;
watch(testoRicerca, (valore) => {
    clearTimeout(attesa);
    attesa = setTimeout(() => { ricerca.value = valore.trim(); }, 300);
});

async function carica() {
    caricamento.value = true;
    try {
        const { data } = await api.get('/timeline-cantieri', {
            params: {
                q: ricerca.value || undefined,
                stato: stato.value || undefined,
                archiviati: conArchiviati.value ? 1 : 0,
            },
        });
        righe.value = data.cantieri;
        ganttDisponibile.value = data.gantt_disponibile;
    } finally {
        caricamento.value = false;
    }
}

watch([ricerca, stato, conArchiviati], carica);
onMounted(carica);

// --- Dal calendario ai millisecondi ---------------------------------------

/** Mezzanotte UTC del giorno indicato: le date qui non hanno un'ora. */
function giorno(valore) {
    const [a, m, g] = String(valore).slice(0, 10).split('-').map(Number);
    return Date.UTC(a, m - 1, g);
}

const oggi = (() => {
    const d = new Date();
    return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate());
})();

// --- Le righe da disegnare -------------------------------------------------

// Il taglio del superadmin, prima di tutto il resto: qui le barre di studi
// diversi finirebbero altrimenti mescolate sulla stessa linea del tempo, che è
// esattamente il confronto che non vuol dire niente. Il proprietario non c'è:
// lo storico è dello studio, e la riga non lo porta.
const organizzazioneScelta = ref(null);

const visibili = computed(() => filtraPerOrganizzazione(righe.value, organizzazioneScelta.value));

/** Chi ha almeno la data di inizio ha un posto nel tempo. */
const datate = computed(() => {
    const con = visibili.value.filter((r) => r.inizio);
    return dalPiuRecente.value ? [...con].reverse() : con;
});

/** Chi non ce l'ha resta in un elenco a parte, sotto la linea del tempo. */
const senzaDate = computed(() => visibili.value.filter((r) => !r.inizio));

/**
 * L'arco di tempo da disegnare, allargato agli estremi del mese.
 *
 * Sotto l'anno la linea si allarga comunque a dodici mesi: due cantieri di
 * tre settimane, disegnati sul loro arco esatto, riempirebbero tutta la
 * larghezza e sembrerebbero lunghi un anno.
 */
const arco = computed(() => {
    if (!datate.value.length) return null;

    let min = Infinity;
    let max = -Infinity;

    for (const r of datate.value) {
        const dal = giorno(r.inizio);
        const al = r.fine ? giorno(r.fine) : dal;
        if (dal < min) min = dal;
        if (al > max) max = al;
    }

    const da = new Date(min);
    const a = new Date(max);
    let inizio = Date.UTC(da.getUTCFullYear(), da.getUTCMonth(), 1);
    // Fino al primo giorno del mese successivo: l'ultimo mese si vede intero.
    let fine = Date.UTC(a.getUTCFullYear(), a.getUTCMonth() + 1, 1);

    const minimo = 365 * GIORNO_MS;
    if (fine - inizio < minimo) {
        const manca = minimo - (fine - inizio);
        const meta = new Date(inizio - manca / 2);
        inizio = Date.UTC(meta.getUTCFullYear(), meta.getUTCMonth(), 1);
        const coda = new Date(inizio + minimo);
        fine = Date.UTC(coda.getUTCFullYear(), coda.getUTCMonth() + 1, 1);
    }

    return { inizio, fine, durata: fine - inizio };
});

/** Da un istante alla sua posizione sulla linea, in percentuale. */
function posizione(tempo) {
    if (!arco.value) return 0;
    return ((tempo - arco.value.inizio) / arco.value.durata) * 100;
}

/**
 * Le tacche dell'asse: mesi, trimestri o anni secondo quanto tempo c'è da
 * mostrare e quanto è ingrandito.
 *
 * La larghezza vera del riquadro qui non si conosce, e misurarla costringerebbe
 * a ridisegnare a ogni ridimensionamento: la stima di 760 pixel è quella di uno
 * schermo da ufficio con il menu aperto, e sbagliarla di poco sposta solo il
 * momento in cui le etichette diventano trimestrali.
 */
const tacche = computed(() => {
    if (!arco.value) return [];

    const primo = new Date(arco.value.inizio);
    const ultimo = new Date(arco.value.fine);
    const mesi = (ultimo.getUTCFullYear() - primo.getUTCFullYear()) * 12
        + (ultimo.getUTCMonth() - primo.getUTCMonth());

    const posti = Math.max(4, Math.floor((760 * zoom.value / 100) / 58));
    const passo = mesi <= posti ? 1 : (Math.ceil(mesi / 3) <= posti ? 3 : 12);

    const risultato = [];

    for (let i = 0; i < mesi; i += passo) {
        const t = Date.UTC(primo.getUTCFullYear(), primo.getUTCMonth() + i, 1);
        const d = new Date(t);
        const gennaio = d.getUTCMonth() === 0;

        risultato.push({
            tempo: t,
            sinistra: posizione(t),
            // Sull'asse annuale l'anno è già scritto nella riga sopra: qui
            // resterebbe scritto due volte.
            etichetta: passo === 12 ? '' : MESI_BREVI[d.getUTCMonth()],
            forte: gennaio,
        });
    }

    return risultato;
});

/** Gli anni attraversati, con l'inizio e la larghezza del loro tratto. */
const anni = computed(() => {
    if (!arco.value) return [];

    const primo = new Date(arco.value.inizio).getUTCFullYear();
    const ultimo = new Date(arco.value.fine - 1).getUTCFullYear();
    const risultato = [];

    for (let a = primo; a <= ultimo; a += 1) {
        const da = Math.max(Date.UTC(a, 0, 1), arco.value.inizio);
        const al = Math.min(Date.UTC(a + 1, 0, 1), arco.value.fine);

        risultato.push({
            anno: a,
            sinistra: posizione(da),
            larghezza: posizione(al) - posizione(da),
        });
    }

    return risultato;
});

/**
 * Il riquadro che scorre: ingrandendo va tenuto fermo quello che si sta
 * guardando.
 *
 * Senza, passare a 4× riporta all'inizio dello storico — spesso un anno vuoto —
 * e tocca riscorrere fino al punto in cui si era. Si conserva il **centro**
 * della finestra: è dov'è l'attenzione di chi ingrandisce.
 */
const scorrimento = ref(null);

function cambiaZoom(valore) {
    const box = scorrimento.value;

    if (!box) {
        zoom.value = valore;
        return;
    }

    // Vale anche quando lo storico ci stava tutto: allora il centro della
    // finestra è la metà dell'arco, ed è da lì che si ingrandisce.
    const centro = (box.scrollLeft + box.clientWidth / 2) / box.scrollWidth;
    const precedente = zoom.value;

    zoom.value = valore;

    nextTick(() => {
        if (!scorrimento.value || precedente === valore) return;
        const b = scorrimento.value;
        b.scrollLeft = Math.max(0, centro * b.scrollWidth - b.clientWidth / 2);
    });
}

const posizioneOggi = computed(() => (
    arco.value && oggi >= arco.value.inizio && oggi <= arco.value.fine ? posizione(oggi) : null
));

// --- Come si disegna una riga ---------------------------------------------

function stileBarra(r) {
    const dal = giorno(r.inizio);
    // Fino a fine giornata dell'ultimo giorno: la fine è inclusa, e una barra
    // che si ferma alla sua mezzanotte mostrerebbe un giorno in meno.
    const al = r.fine ? giorno(r.fine) + GIORNO_MS : dal + GIORNO_MS;

    return {
        left: `${posizione(dal)}%`,
        width: `${Math.max(posizione(al) - posizione(dal), 0)}%`,
    };
}

const ORIGINI = {
    anagrafica: 'dalla scheda del cantiere',
    gantt: 'dedotta dal cronoprogramma',
    archivio: "dedotta dalla data di archiviazione",
};

/** Il suggerimento della barra: dice per ogni estremo da dove viene. */
function descrizione(r) {
    const parti = [r.nome];

    parti.push(`Inizio ${formatData(r.inizio)} — ${ORIGINI[r.inizio_da]}`);
    parti.push(r.fine
        ? `Fine ${formatData(r.fine)} — ${ORIGINI[r.fine_da]}`
        : 'Fine non nota');

    if (r.durata_giorni) parti.push(`Durata ${durata(r)}`);
    if (r.incerta) {
        parti.push('');
        parti.push('Almeno una delle due date non è scritta sulla scheda del cantiere: potrebbe essere sbagliata.');
    }

    return parti.join('\n');
}

/** Quanto è durato, nell'unità con cui uno lo direbbe a voce. */
function durata(r) {
    const g = r.durata_giorni;
    if (!g) return null;
    if (g < 45) return `${g} ${g === 1 ? 'giorno' : 'giorni'}`;

    const mesi = Math.round(g / 30.44);
    if (mesi < 24) return `${mesi} mesi`;

    const anni = Math.floor(mesi / 12);
    const resto = mesi % 12;
    return resto ? `${anni} anni e ${resto} mesi` : `${anni} anni`;
}

/** Il periodo scritto accanto al nome: «mar 2023 → set 2023». */
function periodo(r) {
    const etichetta = (v) => {
        const d = new Date(giorno(v));
        return `${MESI_BREVI[d.getUTCMonth()]} ${d.getUTCFullYear()}`;
    };

    const dal = etichetta(r.inizio);
    if (!r.fine) return `da ${dal}`;

    const al = etichetta(r.fine);
    return dal === al ? dal : `${dal} → ${al}`;
}

const STATI = { progettazione: 'In progettazione', esecuzione: 'In esecuzione', chiuso: 'Chiuso' };

// --- Riepilogo -------------------------------------------------------------

const riepilogo = computed(() => {
    const conDate = datate.value;
    const incerte = visibili.value.filter((r) => r.incerta).length;

    if (!conDate.length) return { incerte };

    const primo = Math.min(...conDate.map((r) => giorno(r.inizio)));
    const ultimo = Math.max(...conDate.map((r) => giorno(r.fine || r.inizio)));

    return {
        incerte,
        dal: new Date(primo).getUTCFullYear(),
        al: new Date(ultimo).getUTCFullYear(),
    };
});

function apri(r) {
    router.push({ name: 'cantiere', params: { id: r.id } });
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Storico cantieri</h1>
                <p class="subtitle" style="margin:0;">
                    Tutti i lavori dello studio su una linea del tempo: quando sono stati
                    fatti e quanto sono durati. Gli archiviati sono compresi.
                </p>
            </div>
        </div>

        <div class="card filtri">
            <div class="riga-cerca">
                <input v-model="testoRicerca" type="search"
                       placeholder="Cerca per nome, codice, comune, committente…" />
                <select v-model="stato">
                    <option value="">Tutti gli stati</option>
                    <option value="progettazione">In progettazione</option>
                    <option value="esecuzione">In esecuzione</option>
                    <option value="chiuso">Chiusi</option>
                </select>
                <label class="interruttore">
                    <input type="checkbox" v-model="conArchiviati" />
                    Archiviati
                </label>
            </div>

            <FiltroOrganizzazione v-model="organizzazioneScelta" :voci="righe" class="filtro-studio" />

            <div class="riga-vista">
                <span class="muted etichetta">Scala</span>
                <div class="gruppo-bottoni">
                    <button v-for="z in [100, 200, 400, 800]" :key="z"
                            class="tag" :class="{ attivo: zoom === z }" @click="cambiaZoom(z)">
                        {{ z === 100 ? 'Adatta' : `${z / 100}×` }}
                    </button>
                </div>
                <span class="muted etichetta">Ordine</span>
                <div class="gruppo-bottoni">
                    <button class="tag" :class="{ attivo: !dalPiuRecente }" @click="dalPiuRecente = false">
                        Dal più vecchio
                    </button>
                    <button class="tag" :class="{ attivo: dalPiuRecente }" @click="dalPiuRecente = true">
                        Dal più recente
                    </button>
                </div>
            </div>

            <p class="muted riepilogo">
                <template v-if="riepilogo.dal">
                    {{ datate.length }} {{ datate.length === 1 ? 'cantiere collocato' : 'cantieri collocati' }}
                    nel tempo, dal {{ riepilogo.dal }} al {{ riepilogo.al }}.
                </template>
                <template v-if="senzaDate.length">
                    {{ senzaDate.length }} senza nessuna data.
                </template>
                <template v-if="riepilogo.incerte">
                    <strong>{{ riepilogo.incerte }}</strong>
                    con date dedotte, da prendere con le molle.
                </template>
            </p>
        </div>

        <p v-if="caricamento" class="empty">Caricamento…</p>

        <template v-else>
            <div v-if="datate.length" class="card storico">
                <div ref="scorrimento" class="scorrimento">
                    <div class="tabella" :style="{ width: `${zoom}%` }">
                        <!-- Asse: gli anni sopra, le tacche sotto. -->
                        <div class="testata">
                            <div class="intestazione-nome">Cantiere</div>
                            <div class="asse">
                                <div class="anni">
                                    <div v-for="a in anni" :key="a.anno" class="anno"
                                         :style="{ left: `${a.sinistra}%`, width: `${a.larghezza}%` }">
                                        <span>{{ a.anno }}</span>
                                    </div>
                                </div>
                                <div class="mesi">
                                    <div v-for="t in tacche" :key="t.tempo" class="tacca"
                                         :class="{ forte: t.forte }" :style="{ left: `${t.sinistra}%` }">
                                        <span v-if="t.etichetta">{{ t.etichetta }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="corpo">
                            <!-- Griglia e linea di oggi: dietro alle barre, e
                                 sotto alla colonna dei nomi, che resta ferma. -->
                            <div class="griglia">
                                <div v-for="t in tacche" :key="t.tempo" class="linea"
                                     :class="{ forte: t.forte }" :style="{ left: `${t.sinistra}%` }"></div>
                                <div v-if="posizioneOggi !== null" class="linea-oggi"
                                     :style="{ left: `${posizioneOggi}%` }"></div>
                            </div>

                            <div v-for="r in datate" :key="r.id" class="riga"
                                 :class="{ archiviato: r.archiviato }" @click="apri(r)">
                                <div class="nome">
                                    <div class="nome-riga">
                                        <strong>{{ r.nome }}</strong>
                                        <span v-if="r.archiviato" class="pill">archiviato</span>
                                    </div>
                                    <div class="muted periodo">
                                        <span v-if="r.incerta" class="incerto-segno" title="Date dedotte: potrebbero essere sbagliate">~</span>{{ periodo(r) }}
                                        <template v-if="durata(r)"> · {{ durata(r) }}</template>
                                    </div>
                                </div>

                                <div class="traccia">
                                    <div
                                        class="barra"
                                        :class="[
                                            `stato-${r.stato}`,
                                            {
                                                incerta: r.incerta,
                                                'apertura-incerta': r.inizio_da !== 'anagrafica',
                                                'chiusura-incerta': r.fine && r.fine_da !== 'anagrafica',
                                                aperta: !r.fine,
                                            },
                                        ]"
                                        :style="stileBarra(r)"
                                        :title="descrizione(r)"
                                    >
                                        <span class="barra-testo">{{ r.nome }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- La legenda non è un ornamento: senza, una barra rigata è
                     solo una barra disegnata in modo strano. -->
                <div class="legenda">
                    <span class="voce"><i class="campione stato-progettazione"></i> In progettazione</span>
                    <span class="voce"><i class="campione stato-esecuzione"></i> In esecuzione</span>
                    <span class="voce"><i class="campione stato-chiuso"></i> Chiuso</span>
                    <span class="voce"><i class="campione stato-esecuzione incerta"></i>
                        Date dedotte<template v-if="ganttDisponibile"> dai cronoprogrammi</template>
                        o dall'archiviazione: potrebbero essere sbagliate
                    </span>
                    <span class="voce"><i class="campione campione-aperto"></i> Fine non nota</span>
                    <span class="voce"><i class="campione campione-oggi"></i> Oggi</span>
                </div>
            </div>

            <p v-else class="empty">Nessun cantiere con una data da collocare nel tempo.</p>

            <!-- Fuori dalla linea del tempo, ma non spariti: sono i cantieri a
                 cui manca la data di inizio, ed è da qui che si va a metterla. -->
            <div v-if="senzaDate.length" class="card senza-date">
                <h3>Senza date</h3>
                <p class="muted">
                    Non hanno una data di inizio sulla scheda
                    <template v-if="ganttDisponibile">né lavorazioni datate nei cronoprogrammi</template>:
                    non si possono collocare nel tempo. Si aggiunge dalla scheda del cantiere.
                </p>
                <ul>
                    <li v-for="r in senzaDate" :key="r.id" @click="apri(r)">
                        <strong>{{ r.nome }}</strong>
                        <span v-if="r.comune" class="muted"> · {{ r.comune }}</span>
                        <span class="pill">{{ STATI[r.stato] || r.stato }}</span>
                        <span v-if="r.archiviato" class="pill">archiviato</span>
                    </li>
                </ul>
            </div>
        </template>
    </div>
</template>

<style scoped>
/* Il filtro degli studi sta dentro la card dei filtri e non è una card a sé:
   il componente ne porta la classe, qui gliela si toglie. */
.filtro-studio { border: 0; box-shadow: none; padding: 0 0 10px; }

/* Larghezza della colonna dei nomi: la usano la testata, la griglia e le
   righe, e devono restare allineate al pixel. */
.storico { --colonna: 240px; padding: 0; overflow: hidden; }

.filtri { padding: 14px 16px; }
.riga-cerca { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.riga-cerca input[type="search"] { flex: 1; min-width: 220px; }
.riga-cerca select { width: auto; }

.interruttore { display: inline-flex; align-items: center; gap: 6px; font-size: .9rem; white-space: nowrap; }
.interruttore input { width: auto; margin: 0; }

.riga-vista { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 12px; }
.gruppo-bottoni { display: flex; gap: 6px; flex-wrap: wrap; }

.etichetta {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
}

.tag {
    padding: 4px 11px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: #fff;
    font-size: 12.5px;
    color: #44505d;
    cursor: pointer;
}

.tag:hover { border-color: var(--primary); }
.tag.attivo { background: var(--primary); border-color: var(--primary); color: #fff; font-weight: 600; }

.riepilogo { margin: 10px 0 0; font-size: 12.5px; }

/* La linea del tempo scorre in orizzontale quando è ingrandita; la colonna dei
   nomi resta ferma, altrimenti scorrendo non si sa più di chi è la riga. */
.scorrimento { overflow-x: auto; }
.tabella { min-width: 100%; }

.testata { display: flex; position: sticky; top: 0; z-index: 4; background: #fbfcfd; border-bottom: 1px solid var(--border); }

.intestazione-nome {
    flex: 0 0 var(--colonna);
    position: sticky;
    left: 0;
    z-index: 2;
    background: #fbfcfd;
    border-right: 1px solid var(--border);
    padding: 8px 12px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #6b7280;
    display: flex;
    align-items: flex-end;
}

.asse { flex: 1; position: relative; height: 46px; }

.anni { position: absolute; inset: 0 0 auto 0; height: 24px; }

.anno {
    position: absolute;
    top: 0;
    height: 24px;
    border-left: 1px solid var(--border);
    display: flex;
    align-items: center;
    padding-left: 6px;
    font-size: 12px;
    font-weight: 700;
    color: #44505d;
    overflow: hidden;
}

.anno span { white-space: nowrap; }

.mesi { position: absolute; inset: 24px 0 0 0; }

.tacca {
    position: absolute;
    top: 0;
    bottom: 0;
    border-left: 1px solid #eef1f5;
    padding-left: 4px;
    font-size: 10.5px;
    color: #8b959f;
    white-space: nowrap;
}

.tacca.forte { border-left-color: var(--border); color: #6b7280; }

.corpo { position: relative; }

.griglia { position: absolute; top: 0; bottom: 0; left: var(--colonna); right: 0; z-index: 0; }
.griglia .linea { position: absolute; top: 0; bottom: 0; border-left: 1px solid #f3f5f8; }
.griglia .linea.forte { border-left-color: #e7ebf0; }

/* Oggi è l'unica riga rossa della pagina: è il riferimento rispetto a cui si
   legge tutto il resto — cosa è passato e cosa deve ancora succedere. */
.linea-oggi { position: absolute; top: 0; bottom: 0; border-left: 2px dashed var(--rosso); opacity: .65; }

.riga { display: flex; align-items: stretch; border-bottom: 1px solid #f1f4f7; cursor: pointer; position: relative; z-index: 1; }
.riga:hover { background: rgba(31, 58, 95, .04); }
.riga:last-child { border-bottom: 0; }

/* Archiviato non è un altro stato: è lo stesso cantiere, messo da parte. Si
   smorza invece di cambiare colore, così la barra dice ancora com'è finito. */
.riga.archiviato { background: #fbfcfd; }
.riga.archiviato .barra { opacity: .55; }
.riga.archiviato:hover .barra { opacity: .8; }

.nome {
    flex: 0 0 var(--colonna);
    position: sticky;
    left: 0;
    z-index: 2;
    background: inherit;
    border-right: 1px solid var(--border);
    padding: 8px 12px;
    overflow: hidden;
}

/* `background: inherit` sulla riga non colorata resta trasparente e lascerebbe
   passare le barre sotto al nome mentre si scorre. */
.riga:not(.archiviato) .nome { background: #fff; }
.riga.archiviato .nome { background: #fbfcfd; }
.riga:hover .nome { background: #f3f6fa; }

.nome-riga { display: flex; align-items: center; gap: 6px; }
.nome-riga strong { font-size: .92rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.periodo { font-size: 11.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

/* La tilde davanti al periodo dice «più o meno» con un carattere solo, e vale
   anche su un telefono dove la barra è larga pochi millimetri. */
.incerto-segno { font-weight: 700; color: var(--arancione); margin-right: 2px; }

.traccia { flex: 1; position: relative; min-height: 44px; }

.barra {
    position: absolute;
    top: 12px;
    height: 20px;
    min-width: 4px;
    border-radius: 4px;
    border: 1.5px solid;
    display: flex;
    align-items: center;
    padding: 0 6px;
    font-size: 11px;
    font-weight: 600;
    color: #fff;
    overflow: hidden;
}

.barra-testo { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

.stato-progettazione { background: #e8870b; border-color: #c47209; }
.stato-esecuzione { background: #1aa251; border-color: #158140; }
.stato-chiuso { background: #7a8794; border-color: #626e79; }

/* Una barra rigata si riconosce anche di sbieco e anche stampata in bianco e
   nero, che è più di quanto faccia un colore più chiaro.

   La stessa regola vale per il campione della legenda: se là fosse una barra
   piena, la legenda spiegherebbe un disegno che non è quello che si vede. Le
   righe sono più fitte perché il campione è largo un quinto di una barra. */
.barra.incerta {
    background-image: repeating-linear-gradient(
        45deg,
        rgba(255, 255, 255, .45) 0 5px,
        rgba(255, 255, 255, 0) 5px 10px
    );
}

.campione.incerta {
    background-image: repeating-linear-gradient(
        45deg,
        rgba(255, 255, 255, .6) 0 2px,
        rgba(255, 255, 255, 0) 2px 4px
    );
    border-style: dashed;
}

/* Il lato tratteggiato è quello dell'estremo dedotto: dice *quale* delle due
   date è incerta senza bisogno di aprire il suggerimento. */
.barra.apertura-incerta { border-left-style: dashed; border-left-width: 2px; }
.barra.chiusura-incerta { border-right-style: dashed; border-right-width: 2px; }

/* Fine non nota: la barra è larga un giorno e sfuma verso destra, invece di
   fermarsi con un bordo netto che prometterebbe una data che non c'è. */
.barra.aperta {
    min-width: 14px;
    border-right: 0;
    border-top-right-radius: 0;
    border-bottom-right-radius: 0;
    -webkit-mask-image: linear-gradient(to right, #000 60%, transparent);
    mask-image: linear-gradient(to right, #000 60%, transparent);
}

.legenda {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 18px;
    padding: 10px 16px;
    border-top: 1px solid var(--border);
    background: #fbfcfd;
    font-size: 12px;
    color: #5d6873;
}

.voce { display: inline-flex; align-items: center; gap: 6px; }

.campione {
    width: 22px;
    height: 12px;
    border-radius: 3px;
    border: 1.5px solid;
    flex: none;
}

.campione-aperto {
    background: #7a8794;
    border-color: #626e79;
    -webkit-mask-image: linear-gradient(to right, #000 45%, transparent);
    mask-image: linear-gradient(to right, #000 45%, transparent);
}

.campione-oggi { width: 0; height: 14px; border: 0; border-left: 2px dashed var(--rosso); border-radius: 0; }

.senza-date { margin-top: 16px; }
.senza-date h3 { margin-top: 0; }
.senza-date ul { list-style: none; padding: 0; margin: 12px 0 0; }

.senza-date li {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    padding: 8px 10px;
    border-radius: 8px;
    cursor: pointer;
}

.senza-date li:hover { background: #f3f6fa; }

@media (max-width: 640px) {
    .storico { --colonna: 150px; }
    .nome-riga strong { font-size: .85rem; }
    .periodo { font-size: 10.5px; }
    .barra-testo { display: none; }
}
</style>

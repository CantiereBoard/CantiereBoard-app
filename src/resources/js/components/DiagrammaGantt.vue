<script setup>
import { computed, ref } from 'vue';
import { formatData } from '../lib/format';

/**
 * Diagramma di Gantt disegnato a mano, senza librerie esterne.
 *
 * Il progetto non usa librerie di componenti (vedi CONTRIBUTING.md) e un Gantt
 * di questa portata — barre, annidamento a un livello, frecce di dipendenza —
 * costa meno da scrivere che da domare: le librerie del settore vanno quasi
 * sempre piegate a forza per assegnare colori per impresa e per distinguere le
 * lavorazioni non confermate.
 *
 * Lo spostamento delle barre non si fa trascinando ma dal dialogo: l'API lo
 * supporterebbe già, ma il trascinamento ben fatto (griglia, vincoli, annulla)
 * è un lavoro a sé che merita il suo turno.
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
});

const emit = defineEmits(['apri', 'sposta']);

const ALTEZZA_RIGA = 34;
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

const conDate = computed(() => props.righe.filter((r) => r.lavorazione.data_inizio && r.lavorazione.data_fine));

/**
 * Estremi del diagramma, con qualche giorno di respiro ai lati perché le barre
 * non finiscano appiccicate al bordo.
 */
const intervallo = computed(() => {
    if (!conDate.value.length) return null;

    const inizi = conDate.value.map((r) => giorno(r.lavorazione.data_inizio));
    const fini = conDate.value.map((r) => giorno(r.lavorazione.data_fine));

    return {
        dal: Math.min(...inizi) - 2 * GIORNO_MS,
        al: Math.max(...fini) + 3 * GIORNO_MS,
    };
});

const totaleGiorni = computed(() => (
    intervallo.value ? Math.round((intervallo.value.al - intervallo.value.dal) / GIORNO_MS) : 0
));

const larghezza = computed(() => totaleGiorni.value * props.pixelPerGiorno);
const altezza = computed(() => props.righe.length * ALTEZZA_RIGA);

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
            // Apre un blocco nell'intestazione superiore: il primo del mese
            // nella scala reale, l'inizio di una settimana in quella relativa.
            primoDelMese: relativa.value
                ? (relativo - 1) % 7 === 0
                : data.getUTCDate() === 1,
        };
    });
});

/**
 * Blocchi dell'intestazione superiore.
 *
 * Nella scala reale sono i mesi; in quella relativa le settimane, che sono
 * l'unità con cui si ragiona in un cronoprogramma ("la posa comincia la terza
 * settimana"). In entrambi i casi si accorpano i giorni con la stessa
 * etichetta, così un blocco tagliato ai bordi resta della larghezza giusta.
 */
const mesi = computed(() => {
    const blocchi = [];

    for (const g of giorni.value) {
        const etichetta = relativa.value
            ? `Settimana ${Math.floor((g.relativo - 1) / 7) + 1}`
            : g.data.toLocaleDateString('it-IT', { month: 'long', year: 'numeric', timeZone: 'UTC' });

        const ultimo = blocchi[blocchi.length - 1];

        if (ultimo && ultimo.etichetta === etichetta) {
            ultimo.giorni += 1;
        } else {
            blocchi.push({ etichetta, giorni: 1 });
        }
    }

    return blocchi;
});

/** Mostra il numero del giorno solo se c'è spazio per leggerlo. */
const mostraGiorni = computed(() => props.pixelPerGiorno >= 18);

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

function stileBarra(riga) {
    const { sinistra, larghezza: w } = geometria(riga.lavorazione);
    const colore = riga.lavorazione.assegnatario?.colore ?? '#7a8794';
    // Anteprima del trascinamento: la barra segue il puntatore prima che il
    // salvataggio sia partito, così il gesto ha un riscontro immediato.
    const scarto = anteprima(riga.lavorazione);

    return {
        left: `${sinistra + scarto.sinistra}px`,
        width: `${Math.max(w + scarto.larghezza, 6)}px`,
        // Le non confermate sono trasparenti con il bordo tratteggiato: si
        // vedono, ma si vede anche che sono ancora un'ipotesi.
        background: riga.lavorazione.confermata ? colore : 'transparent',
        borderColor: colore,
        color: riga.lavorazione.confermata ? '#fff' : colore,
    };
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

function etichettaPeriodo(lavorazione) {
    if (!relativa.value) {
        return `${formatData(lavorazione.data_inizio)} → ${formatData(lavorazione.data_fine)}`;
    }

    const dal = numeroGiorno(giorno(lavorazione.data_inizio));
    const al = numeroGiorno(giorno(lavorazione.data_fine));
    const durata = al - dal + 1;

    return `Giorno ${dal} → ${al} (${durata} ${durata === 1 ? 'giorno' : 'giorni'})`;
}

// --- Trascinamento -------------------------------------------------------

/**
 * Lo stato del trascinamento in corso.
 *
 * `tipo` dice quale estremo si muove: 'sposta' trasla entrambi conservando la
 * durata, 'inizio' e 'fine' ne muovono uno solo. La distinzione non è estetica:
 * il backend propaga lungo le dipendenze solo quando cambia la fine, e trascina
 * le sotto-lavorazioni solo quando entrambe le date si sono mosse insieme.
 */
const trascinamento = ref(null);

/** Il trascinamento si conferma solo oltre questa soglia: sotto, è un click. */
const SOGLIA_PX = 3;

function avviaTrascinamento(evento, riga, tipo) {
    if (!props.modificabile || !riga.lavorazione.data_inizio) return;

    evento.preventDefault();
    evento.stopPropagation();

    trascinamento.value = {
        id: riga.lavorazione.id,
        tipo,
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

/** Scostamento in pixel da applicare alla barra mentre la si trascina. */
function anteprima(lavorazione) {
    const t = trascinamento.value;

    if (!t || t.id !== lavorazione.id) return { sinistra: 0, larghezza: 0 };

    const passo = t.giorni * props.pixelPerGiorno;

    return {
        sinistra: t.tipo === 'fine' ? 0 : passo,
        larghezza: t.tipo === 'sposta' ? 0 : (t.tipo === 'fine' ? passo : -passo),
    };
}
</script>

<template>
    <div v-if="!righe.length" class="empty">Nessuna lavorazione in questo diagramma.</div>

    <div v-else-if="!intervallo" class="empty">
        <template v-if="relativa">
            Nessuna lavorazione è ancora collocata: indica il giorno di inizio e la
            durata per vederle nel diagramma.
        </template>
        <template v-else>
            Nessuna lavorazione ha ancora delle date: assegnale per vederle nel diagramma.
        </template>
    </div>

    <div v-else class="gantt">
        <!-- Colonna dei nomi, fissa -->
        <div class="gantt-nomi">
            <div class="gantt-testata-nomi">Lavorazione</div>
            <div
                v-for="(riga, i) in righe"
                :key="riga.lavorazione.id"
                class="gantt-nome"
                :class="{ figlia: riga.livello > 0, evidenziata: evidenziata === i }"
                @mouseenter="evidenziata = i"
                @mouseleave="evidenziata = null"
                @click="emit('apri', riga.lavorazione)"
            >
                <span v-if="riga.livello > 0" class="gantt-ramo">└─</span>
                <span class="gantt-etichetta">{{ riga.lavorazione.nome }}</span>
                <span
                    v-if="riga.lavorazione.assegnatario"
                    class="gantt-pallino"
                    :style="{ background: riga.lavorazione.assegnatario.colore }"
                    :title="riga.lavorazione.assegnatario.nome"
                ></span>
            </div>
        </div>

        <!-- Area temporale, scorrevole -->
        <div class="gantt-scroll">
            <div class="gantt-tela" :style="{ width: `${larghezza}px` }">
                <div class="gantt-testata">
                    <div class="gantt-mesi">
                        <div
                            v-for="mese in mesi"
                            :key="mese.etichetta"
                            class="gantt-mese"
                            :style="{ width: `${mese.giorni * pixelPerGiorno}px` }"
                        >{{ mese.etichetta }}</div>
                    </div>
                    <div v-if="mostraGiorni" class="gantt-giorni">
                        <div
                            v-for="g in giorni"
                            :key="g.indice"
                            class="gantt-giorno"
                            :class="{ festivo: g.festivo }"
                            :style="{ width: `${pixelPerGiorno}px` }"
                        >{{ g.numero }}</div>
                    </div>
                </div>

                <div class="gantt-corpo" :style="{ height: `${altezza}px` }">
                    <!-- Griglia: colonne dei giorni, con i festivi ombreggiati -->
                    <div class="gantt-griglia">
                        <div
                            v-for="g in giorni"
                            :key="g.indice"
                            class="gantt-colonna"
                            :class="{ festivo: g.festivo, mese: g.primoDelMese }"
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
                        :class="{ evidenziata: evidenziata === i }"
                        :style="{ top: `${i * ALTEZZA_RIGA}px`, height: `${ALTEZZA_RIGA}px` }"
                        @mouseenter="evidenziata = i"
                        @mouseleave="evidenziata = null"
                    >
                        <div
                            v-if="riga.lavorazione.data_inizio"
                            class="gantt-barra"
                            :class="{
                                figlia: riga.livello > 0,
                                provvisoria: !riga.lavorazione.confermata,
                                trascinabile: modificabile,
                                'in-movimento': trascinamento?.id === riga.lavorazione.id,
                            }"
                            :style="stileBarra(riga)"
                            :title="`${riga.lavorazione.nome}\n${etichettaPeriodo(riga.lavorazione)}${riga.lavorazione.assegnatario ? '\n' + riga.lavorazione.assegnatario.nome : ''}`"
                            @pointerdown="avviaTrascinamento($event, riga, 'sposta')"
                            @click="clicSenzaTrascinamento(riga)"
                        >
                            <span
                                v-if="riga.lavorazione.avanzamento > 0"
                                class="gantt-avanzamento"
                                :style="{ width: `${riga.lavorazione.avanzamento}%` }"
                            ></span>
                            <span class="gantt-testo">{{ riga.lavorazione.nome }}</span>

                            <!-- Maniglie: trascinando un estremo si cambia solo
                                 quella data, trascinando la barra si trasla. -->
                            <template v-if="modificabile">
                                <span class="gantt-maniglia sinistra"
                                      title="Trascina per cambiare l'inizio"
                                      @pointerdown="avviaTrascinamento($event, riga, 'inizio')"></span>
                                <span class="gantt-maniglia destra"
                                      title="Trascina per cambiare la fine"
                                      @pointerdown="avviaTrascinamento($event, riga, 'fine')"></span>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.gantt {
    display: flex;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: #fff;
    overflow: hidden;
}

/* --- Colonna dei nomi --- */

.gantt-nomi {
    flex: 0 0 232px;
    border-right: 1px solid var(--border);
    background: #fbfcfd;
}

.gantt-testata-nomi {
    height: 46px;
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
}

.gantt-nome.figlia { padding-left: 20px; color: #48545f; }
.gantt-nome.evidenziata { background: #eef4fb; }

.gantt-ramo { color: #b6bfc8; font-size: 11px; }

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

/* --- Area temporale --- */

.gantt-scroll { flex: 1; overflow-x: auto; }
.gantt-tela { position: relative; }

.gantt-testata {
    height: 46px;
    border-bottom: 1px solid var(--border);
    background: #fbfcfd;
    position: sticky;
    top: 0;
    z-index: 3;
}

.gantt-mesi { display: flex; height: 24px; }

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

.gantt-giorni { display: flex; height: 22px; }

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
    overflow: hidden;
}

/* Le sotto-lavorazioni sono più sottili: si distinguono dal padre anche
   guardando solo il diagramma, senza leggere i nomi. */
.gantt-barra.figlia { top: 10px; height: 14px; font-size: 10.5px; }

.gantt-barra.provvisoria { border-style: dashed; }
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

.gantt-avanzamento {
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    background: rgba(0, 0, 0, .22);
}

.gantt-testo {
    position: relative;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

@media (max-width: 720px) {
    .gantt-nomi { flex-basis: 148px; }
}
</style>
